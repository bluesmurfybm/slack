<?php

namespace Bluepulse\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/unlocked.php';

/** 같은 사람의 두 계정을 한 사람으로 세는지. 이 = 지금 계정(3), 이2 = 예전 계정(4) */
final class alias_test extends TestCase
{
    private const KIM = 2;
    private const LEE = 3;
    private const OLD = 4;

    private \PDO $pdo;
    private int $period;

    protected function setUp(): void
    {
        // BPULSE_TEST_DSN 을 주면 그 MySQL 로 돈다. 그 DB 의 테이블을 모두 지우므로 시험 전용이어야 한다
        $dsn = getenv('BPULSE_TEST_DSN');
        $opt = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC];
        $this->pdo = $dsn
            ? new \PDO($dsn, 'root', '', $opt + [\PDO::ATTR_EMULATE_PREPARES => false])
            : new \SqliteCompatPdo('sqlite::memory:', null, null, $opt);
        if ($dsn) {
            $this->assertStringContainsString('test', $this->pdo->query('SELECT DATABASE()')->fetchColumn());
            foreach ($this->pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $t) $this->pdo->exec("DROP TABLE `$t`");
        }
        bpulse_migrate($this->pdo);
        $this->table('portal_users', 'id INT, name VARCHAR(60), email VARCHAR(190), slack_email VARCHAR(190), gmail_user VARCHAR(190)', [
            [1, '대표', 'boss@x.kr', null, null], [self::KIM, '김', 'kim@x.kr', null, null],
            [self::LEE, '이', 'lee@x.kr', null, null], [self::OLD, '이', 'Old@x.kr', null, 'old@gmail.com']]);
        $this->period = (int)$this->call('POST', 'periods', ['title' => '4분기', 'start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'ids' => [self::KIM, self::LEE]])['data']['id'];
    }

    private function table(string $name, string $cols, array $rows): void
    {
        $this->pdo->exec("CREATE TABLE `$name` ($cols)");
        foreach ($rows as $r) $this->pdo->prepare("INSERT INTO `$name` VALUES (" . bpulse_marks($r) . ')')->execute($r);
    }

    private function call(string $method, string $path, array $body = [], int $as = 1): array
    {
        $session = $as === 1 ? unlocked_session($this->pdo, 1) : [];
        return bpulse_handle(['pdo' => $this->pdo, 'session' => &$session, 'host' => '', 'identity' => ['id' => $as, 'email' => "u$as@x.kr", 'name' => '', 'owner' => $as === 1]],
            ['method' => $method, 'seg' => explode('/', $path), 'body' => $body, 'xhr' => true]);
    }

    private function join(int $main = self::LEE, int $alias = self::OLD): array
    {
        return $this->call('POST', 'aliases', ['user_id' => $main, 'alias_id' => $alias]);
    }

    private function amounts(int $uid = self::LEE): array
    {
        $res = $this->call('GET', "periods/{$this->period}/results/$uid");
        $this->assertSame(200, $res['status']);
        return array_map(static fn ($i) => $i['na'] === null ? (float)$i['amount'] : null, array_column($res['data']['indicators'], null, 'code'));
    }

    public function test_records_of_both_accounts_are_counted_once_each(): void
    {
        $this->pdo->exec("UPDATE bpulse_indicator SET enabled = 1 WHERE code IN ('W2', 'G1', 'I1', 'I2')");
        $at = '2026-11-01 09:00:00';
        $this->table('dti_topics', 'id INT, title VARCHAR(500), field VARCHAR(150), keywords VARCHAR(1000), requirement VARCHAR(20)', [[1, '가', '', '', 'normal'], [2, '나', '', '', 'normal'], [3, 'AI 활용', '', '', 'normal']]);
        $this->table('dti_presentations', 'id INT, topic_id INT, presenter_email VARCHAR(190), done_date VARCHAR(10)', [[1, 1, 'lee@x.kr', '2026-10-10'], [2, 2, 'old@x.kr', '2026-10-11'], [3, 3, 'OLD@x.kr', '2026-10-12']]);
        $this->table('dti_materials', 'id INT, topic_id INT, slot VARCHAR(10)', []);
        $this->table('requests', 'id VARCHAR(32), title VARCHAR(500), asg_id VARCHAR(255), asg VARCHAR(255), done DATE, list_id VARCHAR(32), status VARCHAR(60), updated INT, closed INT, closed_est INT', [
            ['r1', '새', 'U1', '이', '2026-10-05', 'F1', '완료', 0, null, 0], ['r2', '옛', 'U2', '이', '2026-10-06', 'F1', '완료', 0, null, 0], ['r3', '함께', 'U1,U2', '이,이', '2026-10-07', 'F1', '완료', 0, null, 0]]);
        $this->pdo->exec('INSERT INTO bpulse_slack_map (slack_id, user_id) VALUES (\'U1\', ' . self::LEE . '), (\'U2\', ' . self::OLD . ')');
        $this->table('slackai_coach_runs', 'id INT, user_id INT, title VARCHAR(300), handling VARCHAR(20), wrong INT, created_at DATETIME', [[1, self::LEE, '하나', 'data', 0, $at], [2, self::OLD, '둘', 'data', 0, $at]]);
        $this->table('gmail_mails', 'account VARCHAR(190), thrid BIGINT, sender VARCHAR(300), udate INT', [['old@gmail.com', 7, 'a@naddle.net', strtotime($at)]]);
        $this->table('gmail_sent', 'account VARCHAR(190), thrid BIGINT, uid INT, udate INT', [['old@gmail.com', 7, 1, strtotime($at) + 60]]);
        $this->table('bs_member', 'id INT, user_id VARCHAR(64)', [[1, 'old@x.kr']]);
        $this->table('bs_allocation', 'id INT, status VARCHAR(20)', []);
        $this->table('bs_allocation_item', 'allocation_id INT, member_id INT', []);
        $this->table('bs_project', 'id INT, name VARCHAR(100), project_type VARCHAR(20), deleted_at DATETIME', [[1, '가', 'project', null], [2, '나', 'rnd', null]]);
        $this->table('bs_task', 'id INT, project_id INT, title VARCHAR(100)', [[1, 1, '일']]);
        $this->table('bs_progress', 'id INT, task_id INT, member_id INT, status VARCHAR(20), worked_on DATE, created_at DATETIME', [[1, 1, 1, 'done', '2026-11-01', $at]]);
        $this->table('bs_idea', 'id INT, author_id VARCHAR(64), title VARCHAR(200), status VARCHAR(20), is_anonymous INT, deleted_at DATETIME, duplicate_of INT, created_at DATETIME', [[1, 'old@x.kr', '공개', 'open', 0, null, null, $at], [2, 'old@x.kr', '익명', 'open', 1, null, null, $at]]);
        $this->table('bs_rnd_output', 'id INT, project_id INT, title VARCHAR(300), created_by VARCHAR(64), created_at DATETIME', [[1, 2, '보고서', 'old@x.kr', $at]]);
        $this->call('POST', "periods/{$this->period}/results/" . self::LEE . '/recognitions', ['grade' => 2, 'reason' => '도움']);

        $before = $this->amounts();
        $kim = $this->amounts(self::KIM);
        $this->assertSame([10.0, 0.0, 1.5, 1.0, null, null, 2.0], array_values(array_map(static fn ($c) => $before[$c], ['K1', 'AX4', 'W1', 'AX2', 'W3', 'W2', 'AX5'])));

        $this->assertSame(201, $this->join()['status']);
        $after = $this->amounts();
        $this->assertSame([20.0, 1.0, 3.0, 2.0, 1.0, 1.0, 2.0, 1.0, 1.0], array_values(array_map(static fn ($c) => $after[$c], ['K1', 'AX4', 'W1', 'AX2', 'W3', 'W2', 'AX5', 'I1', 'I2'])));
        $this->assertSame($kim, $this->amounts(self::KIM));

        // 담당자 연결 화면을 그대로 저장해도 예전 계정에 이어 둔 것이 풀리지 않는다
        $slack = array_column($this->call('GET', 'slack-map')['data'], null, 'slack_id');
        $this->assertSame([self::LEE, true], [$slack['U2']['user_id'], $slack['U2']['saved']]);

        $this->assertSame([], $this->call('DELETE', 'aliases/' . self::OLD)['data']);
        $this->assertSame($before, $this->amounts());
        $this->assertSame(404, $this->call('DELETE', 'aliases/' . self::OLD)['status']);
    }

    public function test_leader_review_is_not_doubled(): void
    {
        $this->join();
        $p = "periods/{$this->period}";
        $set = $this->call('PUT', "$p/review", ['scale' => 10, 'due_on' => date('Y-m-d', time() + 86400), 'judges' => [self::KIM], 'targets' => [self::LEE], 'items' => [['area' => '협업', 'question' => '돕는가']]]);
        $this->assertSame(200, $set['status']);
        $this->call('PUT', "$p/review/open", ['open' => true]);
        $item = $set['data']['items'][0]['id'];
        $this->assertSame(200, $this->call('PUT', 'review', ['period' => $this->period, 'target' => self::LEE, 'scores' => [$item => 7], 'comment' => ''], self::KIM)['status']);
        $this->assertSame(70.0, $this->amounts()['R1']);
    }

    public function test_merged_account_leaves_lists_and_logs_in_as_the_same_person(): void
    {
        $p = "periods/{$this->period}";
        $share = ['subjects' => [self::LEE], 'audience' => 'self', 'viewers' => [], 'depth' => 'total', 'show_reason' => false];
        $digest = $this->call('POST', "$p/shares/preview", $share)['data']['digest'];
        $this->assertSame(201, $this->call('POST', "$p/shares", $share + ['digest' => $digest])['status']);
        $this->call('PUT', "$p/review", ['scale' => 5, 'due_on' => date('Y-m-d', time() + 86400), 'judges' => [self::LEE], 'targets' => [self::KIM], 'items' => [['area' => '협업', 'question' => '돕는가']]]);
        $this->call('PUT', "$p/review/open", ['open' => true]);
        $this->assertSame([], $this->call('GET', 'shared', [], self::OLD)['data']);
        $this->assertSame(404, $this->call('GET', 'review', [], self::OLD)['status']);

        $this->join();
        $this->assertSame([1, self::KIM, self::LEE], array_map('intval', $this->sorted(array_column($this->call('GET', 'candidates')['data'], 'id'))));
        $this->assertSame(422, $this->call('PUT', $p, ['ids' => [self::OLD]])['status']);
        $this->assertCount(1, $this->call('GET', 'shared', [], self::OLD)['data']);
        $review = $this->call('GET', 'review', [], self::OLD)['data'][0];
        $this->call('PUT', 'review', ['period' => $this->period, 'target' => self::KIM, 'scores' => [$review['items'][0]['id'] => 4], 'comment' => ''], self::OLD);
        $this->assertNotNull($this->call('GET', 'review', [], self::LEE)['data'][0]['targets'][0]['mine']);   // 어느 계정으로 내도 답변은 하나다
        $this->assertSame([], $this->call('GET', 'shared', [], self::KIM)['data']);
        $this->assertSame(404, $this->call('GET', 'aliases', [], self::OLD)['status']);

        $this->call('DELETE', 'aliases/' . self::OLD);
        $this->assertSame([], $this->call('GET', 'shared', [], self::OLD)['data']);
        $this->assertSame(404, $this->call('GET', 'review', [], self::OLD)['status']);
    }

    private function sorted(array $ids): array
    {
        sort($ids);
        return $ids;
    }

    public function test_wrong_links_are_refused(): void
    {
        foreach ([[self::LEE, self::LEE], [self::LEE, 99], [99, self::OLD]] as [$a, $b]) $this->assertSame(422, $this->join($a, $b)['status']);
        $this->assertSame(422, $this->call('POST', 'aliases', ['user_id' => (string)self::LEE, 'alias_id' => self::OLD])['status']);

        // 평가 대상인 계정을 합치면 그 결과가 사라진다. 무엇이 걸리는지 알린다
        $res = $this->join(self::OLD, self::LEE);
        $this->assertSame(409, $res['status']);
        $this->assertStringContainsString("'4분기' 평가 대상", $res['data']['detail']);

        $this->call('POST', 'leaves', ['user_id' => self::OLD, 'start_on' => '2026-10-01', 'end_on' => '2026-10-05']);
        $this->call('PUT', 'candidates', ['depts' => [self::OLD => '개발', self::LEE => '개발']]);
        $this->call('PUT', 'candidates', ['joined' => [self::OLD => '2026-01-01']]);
        $detail = $this->join()['data']['detail'];
        $this->assertStringContainsString('휴직 기간, 입사일.', $detail);   // 부서는 같으니 걸리지 않는다
        $this->call('DELETE', 'leaves/' . $this->call('GET', 'leaves')['data'][0]['id']);
        $this->call('PUT', 'candidates', ['joined' => [self::OLD => null]]);

        $this->assertSame(201, $this->join()['status']);
        $this->assertSame(422, $this->join()['status']);            // 이미 합쳤다
        $this->assertSame(422, $this->join(self::OLD, 1)['status']);   // 합친 계정에 또 잇기
        $this->assertSame(409, $this->join(1, self::LEE)['status']);   // 사슬
    }

    public function test_repository_account_follows_the_link(): void
    {
        $add = $this->pdo->prepare("INSERT INTO bpulse_cand (ckey, repo, kind, title, detail, author, author_name, made_on, info) VALUES (?, 'r', 'skill', ?, '', ?, '이', '2026-11-01', '{\"people\":[],\"commits\":1}')");
        $add->execute(['r:a', '하나', 'old@x.kr']);
        $path = "periods/{$this->period}/candidates";
        $this->call('PUT', "$path/authors", ['map' => ['old@x.kr' => self::OLD]]);
        $this->assertTrue($this->call('GET', $path)['data']['items'][0]['out']);

        $this->join();
        $got = $this->call('GET', $path)['data'];
        $this->assertSame([false, self::LEE, self::LEE], [$got['items'][0]['out'], $got['authors'][0]['user_id'], $got['authors'][0]['suggest']]);
        $this->assertSame(200, $this->call('POST', "$path/register", ['keys' => ['r:a'], 'level' => 2, 'bundle' => false])['status']);
        $this->assertSame(2.0, $this->amounts()['AX6']);
    }
}
