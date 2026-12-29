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
        $this->ok('PUT', "periods/{$this->period}", ['ids' => [self::KIM, self::LEE]]);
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

    public function test_deleting_a_period_takes_everything_with_it_and_nothing_else(): void
    {
        $tables = ['period', 'indicator', 'member', 'member_skip', 'recognition', 'build', 'review', 'review_person', 'review_item', 'review_sheet', 'share'];
        $left = fn (int $id) => array_map(fn ($t) => (int)bpulse_rows($this->pdo, "SELECT COUNT(*) AS n FROM bpulse_$t WHERE " . ($t === 'period' ? 'id' : 'period_id') . ' = ?', [$id])[0]['n'], $tables);
        $fill = function (int $id): void {
            foreach (['member_skip (period_id, user_id, code) VALUES (?, 2, \'W1\')',
                "build (period_id, user_id, kind, title, made_on, level, created_at) VALUES (?, 2, 'app', '도구', '2026-10-02', 1, '2026-10-02')",
                "review (period_id, scale, due_on) VALUES (?, 5, '2026-12-31')", "review_person (period_id, user_id, role) VALUES (?, 4, 'judge')",
                "review_item (period_id, area, question) VALUES (?, '태도', '질문')",
                "review_sheet (period_id, judge_id, target_id, body_enc, submitted_at) VALUES (?, 4, 2, 'x', '2026-10-02')"] as $sql) {
                $this->pdo->prepare("INSERT INTO bpulse_$sql")->execute([$id]);
            }
        };
        $gone = $this->period;
        $this->ok('PUT', "periods/{$this->period}", ['ids' => [self::KIM, self::LEE]]);
        $want = $this->body([self::KIM], 'users', 'total', [self::PARK]);
        $this->ok('POST', $this->at('shares'), $want + ['digest' => $this->ok('POST', $this->at('shares/preview'), $want)['digest']], 201);
        $fill($gone);
        $keep = (int)$this->ok('POST', 'periods', ['title' => '4분기', 'start_date' => '2026-10-01', 'end_date' => '2026-12-31'], 201)['id'];
        $this->period = $keep;
        $this->ok('PUT', "periods/{$this->period}", ['ids' => [self::KIM]]);
        $this->recognize(self::KIM, 1, '사유');
        $this->ok('POST', $this->at('shares'), $want + ['digest' => $this->ok('POST', $this->at('shares/preview'), $want)['digest']], 201);
        $fill($keep);
        $before = $left($keep);
        $this->assertNotContains(0, $before);
        $this->assertCount(2, $this->call(self::PARK, 'GET', 'shared')['data']);

        $seen = $this->ok('GET', "periods/$gone/contents");
        $this->assertSame(['members' => 2, 'recognitions' => 2, 'builds' => 1, 'sheets' => 1, 'shares' => 1, 'bonus' => 0], $seen);
        // 본 것과 다르면 아무것도 지우지 않는다
        foreach ([[], ['contents' => null], ['contents' => ['sheets' => 0] + $seen]] as $body) {
            $this->assertSame(409, $this->call(self::OWNER, 'DELETE', "periods/$gone", $body)['status']);
        }
        $this->assertNotContains(0, $left($gone));

        $this->assertSame([$keep], array_map('intval', array_column($this->ok('DELETE', "periods/$gone", ['contents' => $seen]), 'id')));
        $this->assertSame(array_fill(0, count($tables), 0), $left($gone));
        $this->assertSame($before, $left($keep));
        $this->assertCount(1, bpulse_rows($this->pdo, 'SELECT * FROM bpulse_share_viewer'));
        $this->assertCount(1, $this->call(self::PARK, 'GET', 'shared')['data']);
        $this->assertCount(1, bpulse_rows($this->pdo, "SELECT * FROM bpulse_lock_log WHERE kind = 'period_delete'"));
        $this->assertSame(404, $this->call(self::OWNER, 'DELETE', "periods/$gone", ['contents' => $seen])['status']);
    }

    public function test_basic_info_can_be_changed_safely(): void
    {
        $path = "periods/{$this->period}";
        $got = $this->ok('PUT', $path, ['title' => ' 하반기 ', 'start_date' => '2026-07-01', 'end_date' => '2026-12-31', 'ids' => [self::KIM]]);
        $this->assertSame(['하반기', '2026-07-01', [self::KIM]], [$got['title'], $got['start_date'], array_map('intval', array_column($got['members'], 'id'))]);
        // 보내지 않은 칸은 그대로다
        $got = $this->ok('PUT', $path, ['title' => '하반기 평가']);
        $this->assertSame(['2026-07-01', 1], [$got['start_date'], count($got['members'])]);
        foreach ([['title' => ' '], ['title' => str_repeat('가', 101)], ['end_date' => '2026-06-30'], ['start_date' => '2026-02-30'], ['ids' => [99]], ['ids' => 'x', 'title' => '바뀌면 안 됨']] as $bad) {
            $this->assertSame(422, $this->call(self::OWNER, 'PUT', $path, $bad)['status'], json_encode($bad));
        }
        $this->assertSame('하반기 평가', $this->ok('GET', $path)['title']);
        $this->assertSame(404, $this->call(self::OWNER, 'PUT', 'periods/99', ['title' => 'x'])['status']);

        $this->ok('POST', $this->at('results/' . self::KIM . '/builds'), ['kind' => 'app', 'title' => '도구', 'made_on' => '2026-08-01', 'level' => 1]);
        $this->assertSame(409, $this->call(self::OWNER, 'PUT', $path, ['start_date' => '2026-10-01'])['status']);
        // 공유 중이면 이름은 바꿀 수 있어도 날짜는 바꿀 수 없다
        $want = $this->body([self::KIM], 'self');
        $this->ok('POST', $this->at('shares'), $want + ['digest' => $this->ok('POST', $this->at('shares/preview'), $want)['digest']], 201);
        $this->assertSame(409, $this->call(self::OWNER, 'PUT', $path, ['start_date' => '2026-06-01'])['status']);
        $this->ok('PUT', $path, ['title' => '새 이름', 'start_date' => '2026-07-01', 'ids' => [self::KIM, self::LEE]]);
        $this->ok('PUT', $this->at('shares/private'), ['subjects' => [self::KIM]]);
        $this->ok('PUT', $path, ['start_date' => '2026-06-01']);

        $made = $this->ok('POST', 'periods', ['title' => '새 평가', 'start_date' => '2027-01-01', 'end_date' => '2027-03-31', 'ids' => [self::LEE]], 201);
        $this->assertSame([self::LEE], array_map('intval', array_column($made['members'], 'id')));
        $this->assertSame(422, $this->call(self::OWNER, 'POST', 'periods', ['title' => 'x', 'start_date' => '2027-01-01', 'end_date' => '2027-03-31', 'ids' => [99]])['status']);
        $this->assertCount(2, $this->ok('GET', 'periods'));
    }

    public function test_join_date_shrinks_the_target_only_for_that_person(): void
    {
        $path = "periods/{$this->period}";
        $this->ok('PUT', $path, ['start_date' => '2026-01-01']);
        $set = array_map(static fn ($i) => ['code' => $i['code'], 'enabled' => in_array($i['code'], ['AX6', 'R1'], true), 'weight' => $i['weight'], 'target' => $i['target']],
            $this->ok('GET', $path)['indicators']);
        $this->ok('PUT', $this->at('indicators'), ['indicators' => $set]);
        $build = fn (int $uid, string $on) => $this->ok('POST', $this->at("results/$uid/builds"), ['kind' => 'app', 'title' => $on, 'made_on' => $on, 'level' => 2]);
        foreach ([self::KIM, self::LEE] as $uid) {
            $build($uid, '2026-03-01');
            $build($uid, '2026-08-01');
        }
        $row = function (int $uid): array {
            $all = array_column($this->ok('GET', $this->at('results')), null, 'id');
            $one = $this->ok('GET', $this->at("results/$uid"));
            $this->assertSame([$one['score'], $one['worked']], [$all[$uid]['score'], $all[$uid]['worked']]);
            return $one + ['AX6' => array_column($one['indicators'], null, 'code')['AX6'], 'R1' => array_column($one['indicators'], null, 'code')['R1']];
        };
        $lee = $row(self::LEE);
        $this->assertSame([16.0, 4.0, 25.0, null], [$lee['AX6']['target'], $lee['AX6']['amount'], $lee['AX6']['score'], $lee['worked']]);

        $got = array_column($this->ok('PUT', 'candidates', ['joined' => [self::KIM => '2026-07-01']]), 'joined_on', 'id');
        $this->assertSame(['2026-07-01', null], [$got[self::KIM], $got[self::LEE]]);
        $kim = $row(self::KIM);
        // 절반만 일했으니 기준량도 절반. 입사 전 날짜의 기록은 빼고 알린다
        $this->assertSame([8.0, 2.0, 25.0], [$kim['AX6']['target'], $kim['AX6']['amount'], $kim['AX6']['score']]);
        $this->assertSame(['joined' => '2026-07-01', 'leave' => 0, 'days' => 184, 'total' => 365, 'short' => false, 'dropped' => 1], $kim['worked']);
        $this->assertSame(100.0, $kim['R1']['target']);
        $this->assertSame($lee, $row(self::LEE));

        // 첫날이거나 그 전에 입사했으면 그대로다
        foreach (['2026-01-01', '2019-03-02'] as $on) {
            $this->ok('PUT', 'candidates', ['joined' => [self::KIM => $on]]);
            $this->assertSame([16.0, null], [$row(self::KIM)['AX6']['target'], $row(self::KIM)['worked']]);
        }
        foreach (['2026-12-02' => null, '2026-12-03' => true, '2027-02-01' => true] as $on => $short) {
            $this->ok('PUT', 'candidates', ['joined' => [self::KIM => $on]]);
            $kim = $row(self::KIM);
            $this->assertSame((bool)$short, $kim['worked']['short'], $on);
            if ($short) $this->assertSame([null, true], [$kim['score'], $kim['held']]);
        }
        $this->assertSame(0, $row(self::KIM)['worked']['days']);

        foreach ([null, 'x', [99 => '2026-07-01'], [self::LEE => '2026-02-30'], [self::LEE => ''], [self::LEE => 5]] as $bad) {
            $this->assertSame(422, $this->call(self::OWNER, 'PUT', 'candidates', ['joined' => $bad])['status'], json_encode($bad));
        }
        $this->ok('PUT', 'candidates', ['joined' => [self::KIM => null]]);
        $this->assertNull($row(self::KIM)['worked']);
        $this->assertSame(404, $this->call(self::KIM, 'PUT', 'candidates', ['joined' => []])['status']);
        $this->assertSame(404, $this->call(self::OWNER, 'DELETE', 'candidates')['status']);
    }

    public function test_join_date_does_not_leave_with_a_share(): void
    {
        $this->ok('PUT', 'candidates', ['joined' => [self::KIM => '2026-11-01']]);
        $want = $this->body([self::KIM], 'self', 'evidence');
        $this->ok('POST', $this->at('shares'), $want + ['digest' => $this->ok('POST', $this->at('shares/preview'), $want)['digest']], 201);
        $seen = json_encode($this->call(self::KIM, 'GET', 'shared')['data'], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('joined', $seen);
        $this->assertStringNotContainsString('2026-11-01', $seen);
    }

    public function test_leave_shrinks_the_target_and_keeps_records(): void
    {
        $path = "periods/{$this->period}";
        $this->ok('PUT', $path, ['start_date' => '2026-01-01']);
        $amount = fn (): array => array_intersect_key(array_column($this->ok('GET', $this->at('results/' . self::KIM))['indicators'], null, 'code')['AX5'], ['target' => 1, 'amount' => 1]);
        $worked = fn (): ?array => $this->ok('GET', $this->at('results/' . self::KIM))['worked'];
        $add = fn (string $from, ?string $to, int $uid = self::KIM) => $this->call(self::OWNER, 'POST', 'leaves', ['user_id' => $uid, 'start_on' => $from, 'end_on' => $to]);
        $full = $amount();
        $this->assertSame(12.0, $full['target']);

        // 기간에 걸친 만큼만 센다. 다른 사람과 기간 밖의 휴직은 영향이 없다
        $this->assertSame(201, $add('2025-11-01', '2026-01-31')['status']);
        $this->assertSame(['joined' => null, 'leave' => 31, 'days' => 334, 'total' => 365, 'short' => false], $worked());
        $this->assertSame(201, $add('2026-04-01', '2026-07-31')['status']);
        $this->assertSame(201, $add('2027-01-01', '2027-02-01')['status']);
        $this->assertSame(201, $add('2026-01-01', '2026-06-30', self::LEE)['status']);
        $this->assertSame([153, 212], [$worked()['leave'], $worked()['days']]);
        $this->assertSame(['target' => 6.9, 'amount' => $full['amount']], $amount());

        // 입사 전 날짜와 겹친 휴직은 두 번 빼지 않는다
        $this->ok('PUT', 'candidates', ['joined' => [self::KIM => '2026-07-01']]);
        $this->assertSame([31, 153], [$worked()['leave'], $worked()['days']]);
        $this->ok('PUT', 'candidates', ['joined' => [self::KIM => null]]);

        foreach ([['2026-07-31', null], ['2026-03-01', '2026-04-01'], ['2026-05-01', '2026-05-02'], ['2025-01-01', '2028-01-01']] as [$a, $b]) $this->assertSame(409, $add($a, $b)['status'], "$a $b");
        foreach ([['2026-09-02', '2026-09-01'], ['2026-02-30', null], ['2026-09-01', 'x'], ['2026-09-01', '']] as [$a, $b]) $this->assertSame(422, $add($a, $b)['status'], "$a $b");
        $this->assertSame(422, $add('2026-09-01', null, 99)['status']);

        // 아직 휴직 중이면 평가 종료일까지 쉰 것으로 본다. 대표 인정은 쉬는 사이에 등록해도 남는다
        foreach ($this->ok('GET', 'leaves') as $l) $this->ok('DELETE', "leaves/{$l['id']}");
        $this->assertNull($worked());
        $this->assertSame(201, $add('2026-01-31', null)['status']);
        $this->assertSame([335, 30, false], [$worked()['leave'], $worked()['days'], $worked()['short']]);
        $this->assertSame($full['amount'], $amount()['amount']);
        $this->ok('DELETE', 'leaves/' . $this->ok('GET', 'leaves')[0]['id']);
        $add('2026-01-01', null);
        $got = $this->ok('GET', $this->at('results/' . self::KIM));
        $this->assertSame([0, null, true], [$got['worked']['days'], $got['score'], $got['held']]);

        // 공유로 나가지 않고, 다른 사람은 볼 수 없다
        $want = $this->body([self::KIM], 'self', 'evidence');
        $this->ok('POST', $this->at('shares'), $want + ['digest' => $this->ok('POST', $this->at('shares/preview'), $want)['digest']], 201);
        $this->assertStringNotContainsString('leave', json_encode($this->call(self::KIM, 'GET', 'shared')['data']));
        foreach ([['GET', 'leaves'], ['POST', 'leaves'], ['DELETE', 'leaves/1']] as [$m, $p]) $this->assertSame(404, $this->call(self::KIM, $m, $p)['status']);
        foreach ([['PUT', 'leaves'], ['DELETE', 'leaves/99'], ['GET', 'leaves/1']] as [$m, $p]) $this->assertSame(404, $this->call(self::OWNER, $m, $p)['status']);
    }
}
