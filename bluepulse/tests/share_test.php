<?php

namespace Bluepulse\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/unlocked.php';

/** 대표가 공유하고 거두는 흐름. 원천 테이블 없이 돌도록 '대표 인정 기여'만 켠다. */
final class share_test extends TestCase
{
    private const OWNER = 1;
    private const KIM = 2;
    private const LEE = 3;
    private const PARK = 4;

    private \PDO $pdo;
    private int $period;

    protected function setUp(): void
    {
        $dsn = getenv('BPULSE_TEST_DSN');
        $opt = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC];
        $this->pdo = $dsn
            ? new \PDO($dsn, 'root', '', $opt + [\PDO::ATTR_EMULATE_PREPARES => false])
            : new \SqliteCompatPdo('sqlite::memory:', null, null, $opt);
        if ($dsn) {
            $this->assertStringContainsString('test', $this->pdo->query('SELECT DATABASE()')->fetchColumn());
            foreach ($this->pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $t) $this->pdo->exec("DROP TABLE `$t`");
        }
        $this->pdo->exec('CREATE TABLE portal_users (id INT, name VARCHAR(60), email VARCHAR(190), slack_email VARCHAR(190), gmail_user VARCHAR(190))');
        foreach ([self::OWNER => '대표', self::KIM => '김', self::LEE => '이', self::PARK => '박'] as $id => $name) {
            $this->pdo->prepare('INSERT INTO portal_users (id, name, email) VALUES (?, ?, ?)')->execute([$id, $name, "u$id@x.kr"]);
        }
        bpulse_migrate($this->pdo);
        $made = $this->ok('POST', 'periods', ['title' => '4분기', 'start_date' => '2026-10-01', 'end_date' => '2026-12-31'], 201);
        $this->period = (int)$made['id'];
        $this->ok('PUT', $this->at('members'), ['ids' => [self::KIM, self::LEE]]);
        $this->ok('PUT', $this->at('indicators'), ['indicators' => array_map(static fn ($i) => ['code' => $i['code'], 'enabled' => $i['code'] === 'AX5',
            'weight' => $i['weight'], 'target' => $i['target']], $made['indicators'])]);
        $this->recognize(self::KIM, 1, '김의 비밀사유');
        $this->recognize(self::LEE, 2, '이의 비밀사유');
    }

    private function at(string $tail): string
    {
        return "periods/{$this->period}/$tail";
    }

    private function call(int $uid, string $method, string $path, array $body = []): array
    {
        $session = $uid === self::OWNER ? unlocked_session($this->pdo, $uid) : [];
        return bpulse_handle(['pdo' => $this->pdo, 'session' => &$session, 'host' => '',
            'identity' => ['id' => $uid, 'email' => '', 'name' => '', 'owner' => $uid === self::OWNER]],
            ['method' => $method, 'seg' => explode('/', $path), 'body' => $body, 'xhr' => true]);
    }

    private function ok(string $method, string $path, array $body = [], int $status = 200): array
    {
        $res = $this->call(self::OWNER, $method, $path, $body);
        $this->assertSame($status, $res['status'], json_encode($res['data'], JSON_UNESCAPED_UNICODE));
        return $res['data'];
    }

    private function recognize(int $uid, int $grade, string $reason): void
    {
        $this->ok('POST', $this->at("results/$uid/recognitions"), ['grade' => $grade, 'reason' => $reason]);
    }

    private function body(array $subjects, string $audience, string $depth = 'total', array $viewers = [], bool $reason = false): array
    {
        return ['subjects' => $subjects, 'audience' => $audience, 'depth' => $depth, 'viewers' => $viewers, 'show_reason' => $reason];
    }

    /** 확인하고 공유한다 */
    private function share(mixed ...$args): array
    {
        $body = $this->body(...$args);
        return $this->ok('POST', $this->at('shares'), $body + ['digest' => $this->ok('POST', $this->at('shares/preview'), $body)['digest']], 201);
    }

    private function seen(int $uid): array
    {
        return $this->call($uid, 'GET', 'shared')['data'];
    }

    public function test_preview_is_exactly_what_the_receiver_gets_and_saves_nothing(): void
    {
        foreach ([['total', false], ['indicators', false], ['evidence', false], ['evidence', true]] as [$depth, $reason]) {
            $rows = $this->ok('POST', $this->at('shares/preview'), $this->body([self::KIM, self::LEE], 'users', $depth, [self::PARK], $reason))['rows'];
            $this->share([self::KIM, self::LEE], 'users', $depth, [self::PARK], $reason);
            $this->assertEquals($rows, $this->seen(self::PARK), $depth);
            $this->assertSame($reason, str_contains(json_encode($rows, JSON_UNESCAPED_UNICODE), '비밀사유'));
        }
        $this->ok('POST', $this->at('shares/preview'), $this->body([self::KIM], 'all'));
        $this->assertSame([], $this->seen(self::KIM));
    }

    public function test_self_share_shows_each_person_only_their_own(): void
    {
        $this->share([self::KIM, self::LEE], 'self', 'evidence');
        $this->assertSame(['김'], array_column($this->seen(self::KIM), 'name'));
        $this->assertSame(['이'], array_column($this->seen(self::LEE), 'name'));
        $this->assertSame([], $this->seen(self::PARK));
    }

    public function test_snapshot_does_not_follow_later_changes(): void
    {
        $this->share([self::KIM], 'self');
        $before = $this->seen(self::KIM);
        $this->recognize(self::KIM, 2, '추가');
        $this->assertSame($before, $this->seen(self::KIM));
        $this->assertNotSame($before[0]['score'], array_column($this->ok('GET', $this->at('results')), 'score', 'id')[self::KIM]);
    }

    public function test_cannot_share_what_was_not_confirmed(): void
    {
        $body = $this->body([self::KIM], 'self');
        $digest = $this->ok('POST', $this->at('shares/preview'), $body)['digest'];
        $tries = [$body, $body + ['digest' => ['x']], ['audience' => 'all', 'digest' => $digest] + $body, ['depth' => 'evidence', 'digest' => $digest] + $body,
            ['subjects' => [self::KIM, self::LEE], 'digest' => $digest] + $body];
        foreach ($tries as $t) $this->assertSame(409, $this->call(self::OWNER, 'POST', $this->at('shares'), $t)['status']);

        $this->recognize(self::KIM, 1, '그 사이 바뀜');
        $this->assertSame(409, $this->call(self::OWNER, 'POST', $this->at('shares'), $body + ['digest' => $digest])['status']);
        $this->assertSame([], $this->ok('GET', $this->at('shares')));
    }

    public function test_bad_requests(): void
    {
        $good = $this->body([self::KIM], 'users', 'total', [self::PARK]);
        foreach ([['subjects' => []], ['subjects' => 'x'], ['subjects' => ['2']], ['subjects' => [self::PARK]], ['audience' => 'everyone'], ['audience' => null],
            ['depth' => 'all'], ['viewers' => []], ['viewers' => [99]]] as $bad) {
            $this->assertSame(422, $this->call(self::OWNER, 'POST', $this->at('shares/preview'), $bad + $good)['status'], json_encode($bad));
        }
        $this->assertSame(404, $this->call(self::OWNER, 'POST', 'periods/99/shares/preview', $good)['status']);
        $this->assertSame(404, $this->call(self::OWNER, 'GET', 'periods/99/shares')['status']);
    }

    public function test_sharing_again_replaces_and_can_narrow(): void
    {
        foreach (['self', 'all'] as $audience) {
            $this->share([self::KIM], $audience, 'evidence', [], true);
            $this->share([self::KIM], $audience, 'total');
            $this->assertArrayNotHasKey('indicators', $this->seen(self::KIM)[0], $audience);
            $this->assertCount(1, array_filter($this->ok('GET', $this->at('shares')), static fn ($s) => $s['audience'] === $audience));
        }
    }

    public function test_sharing_again_with_some_viewers_keeps_the_others(): void
    {
        $this->share([self::KIM], 'users', 'evidence', [self::LEE, self::PARK]);
        $list = $this->share([self::KIM], 'users', 'total', [self::PARK]);
        $this->assertSame([['이'], ['박']], array_column($list, 'viewers'));
        $this->assertArrayHasKey('indicators', $this->seen(self::LEE)[0]);
        $this->assertArrayNotHasKey('indicators', $this->seen(self::PARK)[0]);
        $this->assertCount(1, $this->share([self::KIM], 'users', 'total', [self::LEE, self::PARK]));
    }

    public function test_same_result_by_two_ways_shows_once_in_more_detail(): void
    {
        $this->share([self::KIM], 'self', 'evidence');
        $this->share([self::KIM, self::LEE], 'all');
        $mine = $this->seen(self::KIM);
        $this->assertSame(['김', '이'], array_column($mine, 'name'));
        $this->assertArrayHasKey('indicators', $mine[0]);
        $this->assertArrayNotHasKey('indicators', $this->seen(self::PARK)[0]);
    }

    public function test_revoke_hides_and_erases(): void
    {
        $id = $this->share([self::KIM], 'all', 'evidence', [], true)[0]['id'];
        $other = (int)$this->ok('POST', 'periods', ['title' => '다른 기간', 'start_date' => '2026-07-01', 'end_date' => '2026-09-30'], 201)['id'];
        $this->assertSame(404, $this->call(self::OWNER, 'DELETE', "periods/$other/shares/$id")['status']);
        $this->assertSame([], $this->ok('DELETE', $this->at("shares/$id")));
        $this->assertSame([], $this->seen(self::PARK));
        $this->assertFalse(bpulse_can_enter($this->pdo, ['id' => self::PARK, 'owner' => false]));
        $this->assertSame('', $this->pdo->query('SELECT snapshot_enc FROM bpulse_share')->fetchColumn());
        $this->assertSame(404, $this->call(self::OWNER, 'DELETE', $this->at("shares/$id"))['status']);
    }

    public function test_private_takes_back_every_share_of_the_chosen_people(): void
    {
        $this->share([self::KIM, self::LEE], 'self', 'evidence');
        $this->share([self::KIM, self::LEE], 'all');
        $this->share([self::KIM], 'users', 'total', [self::PARK]);
        foreach ([[], null, ['2']] as $bad) $this->assertSame(422, $this->call(self::OWNER, 'PUT', $this->at('shares/private'), ['subjects' => $bad])['status']);

        $left = $this->ok('PUT', $this->at('shares/private'), ['subjects' => [self::KIM]]);
        $this->assertSame(['이', '이'], array_column($left, 'name'));
        foreach ([self::KIM, self::PARK] as $uid) $this->assertSame(['이'], array_column($this->seen($uid), 'name'));
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM bpulse_share WHERE subject_id = 2 AND snapshot_enc <> ''")->fetchColumn());
        $this->assertSame(404, $this->call(self::KIM, 'PUT', $this->at('shares/private'), ['subjects' => [self::LEE]])['status']);
    }

    public function test_reason_and_evidence_are_not_even_stored_unless_shared(): void
    {
        $stored = fn () => dec_token($this->pdo->query('SELECT snapshot_enc FROM bpulse_share WHERE revoked_at IS NULL')->fetchColumn());
        $this->share([self::KIM], 'self', 'evidence');
        $this->assertStringContainsString('대표 인정', $stored());
        $this->assertStringNotContainsString('비밀사유', $stored());
        $this->share([self::KIM], 'self', 'total', [], true);
        $this->assertSame(['score'], array_keys(json_decode($stored(), true)));
    }

    public function test_receivers_cannot_reach_the_sharing_paths(): void
    {
        $id = $this->share([self::KIM], 'all')[0]['id'];
        foreach ([['GET', 'shares'], ['POST', 'shares'], ['POST', 'shares/preview'], ['DELETE', "shares/$id"]] as [$m, $p]) {
            $this->assertSame(404, $this->call(self::KIM, $m, $this->at($p), $this->body([self::LEE], 'all'))['status']);
        }
        $this->assertCount(1, $this->seen(self::KIM));
    }
}
