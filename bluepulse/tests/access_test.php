<?php

namespace Bluepulse\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/unlocked.php';

/** 비공개가 지켜지는지. 실제 DB 를 건드리지 않도록 메모리 SQLite 로 돈다. */
final class access_test extends TestCase
{
    private const OWNER = 1;
    private const KIM = 2;
    private const LEE = 3;
    private const PARK = 4;

    private \PDO $pdo;

    protected function setUp(): void
    {
        $dsn = getenv('BPULSE_TEST_DSN');
        $opt = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC];
        $this->pdo = $dsn
            ? new \PDO($dsn, 'root', '', $opt + [\PDO::ATTR_EMULATE_PREPARES => false])
            : new \SqliteCompatPdo('sqlite::memory:', null, null, $opt);
        if ($dsn) {
            foreach (['period', 'indicator', 'member', 'member_skip', 'slack_map', 'recognition', 'build', 'review', 'review_person', 'review_item', 'review_sheet', 'share', 'share_viewer', 'passkey', 'lock_log'] as $t) {
                $this->pdo->exec("DROP TABLE IF EXISTS `bpulse_$t`");
            }
            $this->pdo->exec('DROP TABLE IF EXISTS `portal_users`');
        }
        $this->pdo->exec("CREATE TABLE `portal_users` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `name` VARCHAR(60) NOT NULL, `email` VARCHAR(190) NOT NULL, PRIMARY KEY (`id`))");
        $ins = $this->pdo->prepare('INSERT INTO portal_users (id, name, email) VALUES (?, ?, ?)');
        foreach ([self::OWNER => '대표', self::KIM => '김', self::LEE => '이', self::PARK => '박'] as $id => $name) {
            $ins->execute([$id, $name, "u$id@example.com"]);
        }
        bpulse_migrate($this->pdo);
        bpulse_migrate($this->pdo);
    }

    private function call(int $uid, string $method, string $path, array $body = [], bool $xhr = true): array
    {
        $session = unlocked_session($this->pdo, $uid);
        return bpulse_handle(
            ['pdo' => $this->pdo, 'identity' => $this->who($uid), 'session' => &$session, 'host' => ''],
            ['method' => $method, 'seg' => explode('/', $path), 'body' => $body, 'xhr' => $xhr]
        );
    }

    private function who(int $uid): array
    {
        return ['id' => $uid, 'email' => "u$uid@example.com", 'name' => '', 'owner' => $uid === self::OWNER];
    }

    private function period(): int
    {
        $res = $this->call(self::OWNER, 'POST', 'periods', ['title' => '4분기', 'start_date' => '2026-10-01', 'end_date' => '2026-12-31']);
        $this->assertSame(201, $res['status']);
        return (int)$res['data']['id'];
    }

    private function share(int $period, int $subject, string $audience, string $depth = 'total', int $reason = 0, array $viewers = []): int
    {
        $snap = json_encode(['score' => 61.9, 'secret' => '내부값', 'indicators' => [[
            'code' => 'AX5', 'name' => '대표 인정 기여', 'score' => 33, 'weight' => 6,
            'evidence' => [['date' => '2026-11-01', 'title' => '플러그인', 'url' => '', 'reason' => '비밀사유']],
        ]]], JSON_UNESCAPED_UNICODE);
        $this->pdo->prepare('INSERT INTO bpulse_share (period_id, subject_id, audience, depth, show_reason, snapshot_enc, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$period, $subject, $audience, $depth, $reason, enc_token($snap), '2026-12-28 00:00:00']);
        $id = (int)$this->pdo->lastInsertId();
        foreach ($viewers as $v) {
            $this->pdo->prepare('INSERT INTO bpulse_share_viewer (share_id, user_id) VALUES (?, ?)')->execute([$id, $v]);
        }
        return $id;
    }

    /** 보이는 결과의 대상자 이름 */
    private function sees(int $uid): array
    {
        return array_column($this->call($uid, 'GET', 'shared')['data'], 'name');
    }

    public function test_new_period_is_private(): void
    {
        $id = $this->period();
        $this->call(self::OWNER, 'PUT', "periods/$id", ['ids' => [self::KIM, self::LEE]]);

        $this->assertTrue(bpulse_can_enter($this->pdo, $this->who(self::OWNER)));
        foreach ([self::KIM, self::LEE, self::PARK] as $uid) {
            $this->assertSame([], $this->sees($uid));
            $this->assertFalse(bpulse_can_enter($this->pdo, $this->who($uid)));
        }
        $this->assertFalse(bpulse_can_enter($this->pdo, null));
    }

    public static function ownerOnlyPaths(): array
    {
        return [
            ['GET', 'periods'], ['POST', 'periods'], ['GET', 'periods/1'], ['PUT', 'periods/1'],
            ['PUT', 'periods/1/indicators'], ['POST', 'periods/1/preview'],
            ['GET', 'candidates'], ['GET', 'slack-map'], ['PUT', 'slack-map'], ['GET', 'periods/1/results'], ['GET', 'periods/1/results/2'],
            ['PUT', 'periods/1/results/2/skips'], ['POST', 'periods/1/results/2/recognitions'], ['POST', 'periods/1/results/2/builds'], ['GET', 'periods/1/contents'], ['DELETE', 'periods/1'], ['GET', 'periods/1/review'], ['PUT', 'periods/1/review'], ['PUT', 'periods/1/review/open'], ['DELETE', 'periods/1/review/sheets'],
            ['GET', 'review'], ['PUT', 'review'], ['GET', 'review/1'], ['DELETE', 'periods/1/results/2/builds/1'], ['POST', 'shared'], ['GET', 'shared/1'], ['GET', 'nothing'],
        ];
    }

    #[DataProvider('ownerOnlyPaths')]
    public function test_others_get_the_same_answer_as_a_missing_path(string $method, string $path): void
    {
        $this->share($this->period(), self::KIM, 'all', 'evidence', 1);   // 공유를 받은 사람이어도 막힌다
        $res = $this->call(self::KIM, $method, $path, ['title' => 'x', 'ids' => [self::KIM]]);

        $this->assertSame(404, $res['status']);
        $this->assertSame(['detail' => '없는 API 입니다'], $res['data']);
    }

    public function test_login_required(): void
    {
        $res = bpulse_handle(['pdo' => $this->pdo, 'identity' => null], ['method' => 'GET', 'seg' => ['shared'], 'body' => [], 'xhr' => true]);
        $this->assertSame(401, $res['status']);
    }

    public function test_audience(): void
    {
        $id = $this->period();
        $this->share($id, self::KIM, 'self');
        $this->share($id, self::LEE, 'users', 'total', 0, [self::PARK]);

        $this->assertSame(['김'], $this->sees(self::KIM));
        $this->assertSame([], $this->sees(self::LEE));   // 자기 결과라도 지정되지 않으면 모른다
        $this->assertSame(['이'], $this->sees(self::PARK));

        $this->share($id, self::PARK, 'all');
        foreach ([self::KIM, self::LEE, self::PARK] as $uid) $this->assertContains('박', $this->sees($uid));
    }

    public function test_unknown_audience_stays_private(): void
    {
        $this->share($this->period(), self::KIM, 'typo', 'total', 0, [self::LEE]);
        foreach ([self::KIM, self::LEE] as $uid) $this->assertSame([], $this->sees($uid));
    }

    public function test_revoked_share_disappears(): void
    {
        $share = $this->share($this->period(), self::KIM, 'all');
        $this->pdo->exec("UPDATE bpulse_share SET revoked_at = '2026-12-28 01:00:00' WHERE id = $share");
        $this->assertSame([], $this->sees(self::KIM));
        $this->assertFalse(bpulse_can_enter($this->pdo, $this->who(self::KIM)));
    }

    public function test_depth_limits_what_is_sent(): void
    {
        $id = $this->period();
        $cases = [['total', 1], ['typo', 1], ['indicators', 1], ['evidence', 0], ['evidence', 1]];
        foreach ($cases as [$depth, $reason]) {
            $this->pdo->exec('DELETE FROM bpulse_share');
            $this->share($id, self::KIM, 'self', $depth, $reason);
            $row = $this->call(self::KIM, 'GET', 'shared')['data'][0];
            $json = json_encode($row, JSON_UNESCAPED_UNICODE);

            $this->assertSame(61.9, $row['score']);
            $this->assertStringNotContainsString('내부값', $json);
            $this->assertSame(in_array($depth, ['indicators', 'evidence'], true), isset($row['indicators']), $depth);
            $this->assertSame($depth === 'evidence', str_contains($json, '플러그인'), $depth);
            $this->assertSame($depth === 'evidence' && $reason === 1, str_contains($json, '비밀사유'), $depth);
        }
    }

    public function test_snapshot_is_not_stored_in_plain_text(): void
    {
        $this->share($this->period(), self::KIM, 'self', 'evidence', 1);
        $this->assertStringNotContainsString('비밀사유', $this->pdo->query('SELECT snapshot_enc FROM bpulse_share')->fetchColumn());
    }

    public function test_write_needs_own_header(): void
    {
        $body = ['title' => '4분기', 'start_date' => '2026-10-01', 'end_date' => '2026-12-31'];
        $this->assertSame(403, $this->call(self::OWNER, 'POST', 'periods', $body, false)['status']);
        $this->assertSame([], $this->call(self::OWNER, 'GET', 'periods')['data']);
    }

    public function test_period_and_members(): void
    {
        $id = $this->period();
        $res = $this->call(self::OWNER, 'PUT', "periods/$id", ['ids' => [self::KIM, self::LEE, self::KIM]]);
        $this->assertSame(['김', '이'], array_column($res['data']['members'], 'name'));
        $this->assertSame(422, $this->call(self::OWNER, 'PUT', "periods/$id", ['ids' => [999]])['status']);
        $this->assertCount(2, $this->call(self::OWNER, 'GET', "periods/$id")['data']['members']);
        $this->assertSame(422, $this->call(self::OWNER, 'POST', 'periods', ['title' => 'x', 'start_date' => '2026-02-30', 'end_date' => '2026-03-01'])['status']);
        $this->assertSame(422, $this->call(self::OWNER, 'POST', 'periods', ['title' => 'x', 'start_date' => '2026-03-02', 'end_date' => '2026-03-01'])['status']);
    }

    public function test_default_weights(): void
    {
        $inds = array_column($this->call(self::OWNER, 'GET', 'periods/' . $this->period())['data']['indicators'], null, 'code');
        $area = [];
        foreach ($inds as $i) $area[$i['area']] = ($area[$i['area']] ?? 0) + $i['weight'];

        $this->assertSame(['W' => 40, 'AX' => 25, 'K' => 10, 'G' => 5, 'I' => 5, 'R' => 15], $area);
        $this->assertSame(['W2', 'AX3', 'G1', 'I1', 'I2'], array_keys(array_filter($inds, static fn ($i) => !$i['enabled'])));
    }
}
