<?php

namespace Bluepulse\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/unlocked.php';

/** 무엇을 세고 무엇을 세지 않는지. 원천 테이블은 쓰는 열만 만든다. */
final class collect_test extends TestCase
{
    private const KIM = 2;
    private const LEE = 3;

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
            [1, '대표', 'boss@x.kr', null, null], [self::KIM, '김', 'Kim@x.kr', null, 'kim@gmail.com'], [self::LEE, '이', 'lee@naddle.net', null, null]]);
        $this->period = (int)$this->call('POST', 'periods', ['title' => '4분기', 'start_date' => '2026-10-01', 'end_date' => '2026-12-31'])['data']['id'];
        $this->call('PUT', "periods/{$this->period}/members", ['ids' => [self::KIM, self::LEE]]);
    }

    private function table(string $name, string $cols, array $rows): void
    {
        $this->pdo->exec("CREATE TABLE `$name` ($cols)");
        $names = array_map(static fn ($c) => strtok(trim($c), ' '), preg_split('/,(?![^(]*\))/', $cols));
        foreach ($rows as $r) {
            $into = implode(',', array_map(static fn ($c) => "`$c`", array_slice($names, 0, count($r))));
            $this->pdo->prepare("INSERT INTO `$name` ($into) VALUES (" . bpulse_marks($r) . ')')->execute($r);
        }
    }

    private function call(string $method, string $path, array $body = []): array
    {
        $session = unlocked_session($this->pdo, 1);
        return bpulse_handle(['pdo' => $this->pdo, 'session' => &$session, 'host' => '', 'identity' => ['id' => 1, 'email' => 'boss@x.kr', 'name' => '', 'owner' => true]],
            ['method' => $method, 'seg' => explode('/', $path), 'body' => $body, 'xhr' => true]);
    }

    private function ind(int $uid, string $code): array
    {
        $res = $this->call('GET', "periods/{$this->period}/results/$uid");
        $this->assertSame(200, $res['status']);
        $row = array_column($res['data']['indicators'], null, 'code')[$code];
        $this->assertEqualsWithDelta($row['amount'], array_sum(array_column($row['evidence'], 'amount')), 0.06, '근거의 합이 실적과 다르다');
        return $row;
    }

    private function enable(string $code): void
    {
        $this->pdo->exec("UPDATE bpulse_indicator SET enabled = 1 WHERE code = '$code'");
    }

    public function test_missing_modules_are_not_zero(): void
    {
        $res = $this->call('GET', "periods/{$this->period}/results")['data'];
        $this->assertSame(['김', '이'], array_column($res, 'name'));
        $this->assertNull($res[0]['score']);
        $this->assertTrue($res[0]['held']);
        $this->assertNull($this->ind(self::KIM, 'W1')['score']);
        $this->assertArrayNotHasKey('evidence', $res[0]['indicators'][0]);
        $this->assertNotContains('I1', array_column($res[0]['indicators'], 'code'));
    }

    public function test_workhub(): void
    {
        $this->table('requests', 'id VARCHAR(32), title VARCHAR(500), asg_id VARCHAR(255), asg VARCHAR(255), done DATE, list_id VARCHAR(32), status VARCHAR(60), updated INT, closed INT DEFAULT NULL, closed_est INT DEFAULT 0', [
            ['r1', '혼자', 'U1', '김', '2026-10-01', 'F1', '완료', 0], ['r2', '둘이', 'U1,U9', '김,외부', '2026-12-31', 'F1', '완료', 0],
            ['r3', '기간 밖', 'U1', '김', '2026-09-30', 'F1', '완료', strtotime('2026-10-05')], ['r4', '진행 중', 'U1', '김', null, 'F1', '진행중', strtotime('2026-10-05')], ['r5', '남의 것', 'U9', '외부', '2026-11-01', 'F1', '완료', 0]]);
        $this->assertNull($this->ind(self::KIM, 'W1')['score']);   // 이름이 같아도 저장 전에는 세지 않는다

        $people = array_column($this->call('GET', 'slack-map')['data'], null, 'slack_id');
        $this->assertSame([self::KIM, false, 4], [$people['U1']['suggest'], $people['U1']['saved'], $people['U1']['tickets']]);
        $this->assertNull($people['U9']['suggest']);
        $this->assertSame(422, $this->call('PUT', 'slack-map', ['map' => ['U1' => 99]])['status']);
        $this->assertSame(200, $this->call('PUT', 'slack-map', ['map' => ['U1' => self::KIM, 'U9' => null]])['status']);

        $row = $this->ind(self::KIM, 'W1');
        $this->assertSame([1.5, 1.9], [$row['amount'], $row['score']]);
        $this->assertSame(['혼자', '둘이'], array_column($row['evidence'], 'title'));
        $this->assertNotNull($this->ind(self::LEE, 'W1')['na']);
    }

    public function test_workhub_estimates_missing_done_date(): void
    {
        $rows = [['a', '첫날', 'U1', null, 'F1', '완료', strtotime('2026-10-01 00:00:00')], ['b', '끝날', 'U1', null, 'F1', '완료', strtotime('2026-12-31 23:59:59')],
                 ['c', '기간 밖', 'U1', null, 'F1', '완료', strtotime('2026-09-30 23:59:59')], ['d', '담당자 없음', null, null, 'F1', '완료', strtotime('2026-10-02')]];
        // 29건은 보통 날, 30건은 묶음 수정이다. 담당자가 누구든 함께 센다
        for ($i = 0; $i < 29; $i++) $rows[] = ["e$i", '29건', $i ? 'U9' : 'U1', null, 'F1', '완료', strtotime('2026-11-01 10:00')];
        for ($i = 0; $i < 30; $i++) $rows[] = ["f$i", '30건', $i ? 'U9' : 'U1', null, 'F1', '완료', strtotime('2026-11-02 10:00')];
        $rows[] = ['g', '완료일 있음', 'U1', '2026-11-02', 'F1', '완료', strtotime('2026-11-02 10:00')];
        $this->table('requests', 'id VARCHAR(32), title VARCHAR(500), asg_id VARCHAR(255), done DATE, list_id VARCHAR(32), status VARCHAR(60), updated INT, closed INT DEFAULT NULL, closed_est INT DEFAULT 0', $rows);
        $this->pdo->exec("INSERT INTO bpulse_slack_map (slack_id, user_id) VALUES ('U1', " . self::KIM . ")");

        $this->assertSame([['2026-10-01', '첫날 (추정 완료일)'], ['2026-11-01', '29건 (추정 완료일)'], ['2026-11-02', '완료일 있음'], ['2026-12-31', '끝날 (추정 완료일)']],
            array_map(static fn ($e) => [$e['date'], $e['title']], $this->ind(self::KIM, 'W1')['evidence']));
    }

    public function test_workhub_uses_recorded_close_time(): void
    {
        $at = static fn ($s) => strtotime($s);
        $this->table('requests', 'id VARCHAR(32), title VARCHAR(500), asg_id VARCHAR(255), done DATE, list_id VARCHAR(32), status VARCHAR(60), updated INT, closed INT, closed_est INT', [
            ['a', '기록', 'U1', null, 'F1', '완료', $at('2027-01-05'), $at('2026-12-20'), 0],          // 나중에 고쳐도 4분기다
            ['b', '추정', 'U1', null, 'F1', '완료', $at('2027-01-05'), $at('2026-12-21'), 1],
            ['c', '사람이 적음', 'U1', '2026-12-22', 'F1', '완료', $at('2027-01-05'), $at('2027-01-04'), 0],
            ['d', '앞 분기 완료', 'U1', null, 'F1', '완료', $at('2026-10-05'), $at('2026-09-20'), 0]]);
        $this->pdo->exec("INSERT INTO bpulse_slack_map (slack_id, user_id) VALUES ('U1', " . self::KIM . ")");

        $this->assertSame([['2026-12-20', '기록'], ['2026-12-21', '추정 (추정 완료일)'], ['2026-12-22', '사람이 적음']],
            array_map(static fn ($e) => [$e['date'], $e['title']], $this->ind(self::KIM, 'W1')['evidence']));
    }

    public function test_tasks_count_first_done_only(): void
    {
        $this->enable('W2');
        $this->table('bs_member', 'id INT, user_id VARCHAR(64)', [[20, 'kim@x.kr'], [30, 'lee@naddle.net']]);
        $this->table('bs_allocation', 'id INT, status VARCHAR(20)', [[1, 'proposed']]);
        $this->table('bs_allocation_item', 'allocation_id INT, member_id INT', [[1, 30]]);
        $this->table('bs_project', 'id INT, name VARCHAR(200), project_type VARCHAR(20)', [[1, 'P', 'project'], [2, 'R', 'rnd']]);
        $this->table('bs_task', 'id INT, project_id INT, title VARCHAR(300)', [[1, 1, 'T1'], [2, 2, '연구'], [3, 1, 'T3']]);
        $this->table('bs_progress', 'id INT, task_id INT, member_id INT, status VARCHAR(20), worked_on DATE, created_at DATETIME', [
            [1, 1, 20, 'doing', '2026-10-02', '2026-10-02 09:00:00'], [2, 1, 20, 'done', '2026-10-05', '2026-10-06 09:00:00'],
            [3, 1, 20, 'done', '2026-10-09', '2026-10-09 09:00:00'], [4, 2, 20, 'done', '2026-10-09', '2026-10-09 09:00:00'],
            [5, 3, 20, 'done', '2026-09-01', '2026-09-01 09:00:00'], [6, 3, 20, 'done', '2026-10-20', '2026-10-20 09:00:00']]);

        $row = $this->ind(self::KIM, 'W2');
        $this->assertSame([['2026-10-05', 'P — T1']], array_map(static fn ($e) => [$e['date'], $e['title']], $row['evidence']));
        $this->assertNotNull($this->ind(self::LEE, 'W2')['na']);   // 제안만 된 배정안은 배정이 아니다
    }

    public function test_mail(): void
    {
        $t = static fn ($s) => strtotime($s);
        $this->table('gmail_mails', 'account VARCHAR(190), uid INT, thrid INT, sender VARCHAR(300), subject VARCHAR(500), udate INT', [
            ['kim@gmail.com', 1, 11, '고객 <a@naddle.net>', '비밀제목', $t('2026-10-02 10:00')],
            ['kim@gmail.com', 2, 11, '고객 <a@naddle.net>', '비밀제목', $t('2026-10-03 10:00')],
            ['kim@gmail.com', 3, 12, 'a@naddle.net', '답장 안 함', $t('2026-10-02 10:00')],
            ['kim@gmail.com', 4, 13, '이 <Lee@naddle.net>', '동료', $t('2026-10-02 10:00')],
            ['kim@gmail.com', 5, 14, '"a@naddle.net" <x@evil.com>', '가짜', $t('2026-10-02 10:00')],
            ['kim@gmail.com', 6, 15, 'a@naddle.net', '내가 먼저 보냄', $t('2026-10-09 10:00')],
            ['kim@gmail.com', 7, 16, 'a@naddle.net.evil.com', '가짜', $t('2026-10-02 10:00')]]);
        $this->table('gmail_sent', 'account VARCHAR(190), uid INT, thrid INT, udate INT', [
            ['kim@gmail.com', 1, 11, $t('2026-10-02 11:00')], ['kim@gmail.com', 2, 11, $t('2026-10-03 11:00')],
            ['kim@gmail.com', 3, 13, $t('2026-10-02 11:00')], ['kim@gmail.com', 4, 14, $t('2026-10-02 11:00')],
            ['kim@gmail.com', 5, 15, $t('2026-10-08 11:00')], ['kim@gmail.com', 6, 16, $t('2026-10-02 11:00')]]);

        $row = $this->ind(self::KIM, 'W3');
        $this->assertSame(['2026-10-02'], array_column($row['evidence'], 'date'));
        $this->assertStringNotContainsString('비밀제목', json_encode($row, JSON_UNESCAPED_UNICODE));
        $this->assertNotNull($this->ind(self::LEE, 'W3')['na']);
    }

    public function test_playbooks_and_coach(): void
    {
        $this->table('slackai_events', 'id INT, actor VARCHAR(190), type VARCHAR(40), detail TEXT', [
            [1, 'kim@x.kr', 'playbook.saved', '{"id":1}'], [2, 'lee@naddle.net', 'playbook.saved', '{"id":1}'],
            [3, 'ai', 'playbook.saved', '{"id":2}'], [4, 'kim@x.kr', 'playbook.saved', '{"id":2}'],
            [5, 'kim@x.kr', 'playbook.saved', '{"id":3}'], [6, 'kim@x.kr', 'playbook.saved', '{"id":4}']]);
        $at = '2026-11-01 09:00:00';
        $this->table('slackai_results', 'id INT, playbook_id INT, playbook_name VARCHAR(190), mode VARCHAR(10), ok INT, created_at DATETIME', [
            [1, 1, '첫째', 'auto', 1, $at], [2, 1, '첫째', 'manual', 1, $at], [3, 2, 'AI 초안', 'auto', 1, $at],
            [4, 3, '시험만', 'test', 1, $at], [5, 4, '실패', 'auto', 0, $at]]);
        $this->table('slackai_coach_runs', 'id INT, user_id INT, title VARCHAR(300), handling VARCHAR(20), wrong INT, created_at DATETIME', [
            [1, self::KIM, '좋음', 'data', 0, '2026-12-31 23:00:00'], [2, self::KIM, '미해결', 'unknown', 0, $at], [3, self::KIM, '틀림', 'data', 1, $at]]);

        $this->assertCount(1, $this->ind(self::KIM, 'AX1')['evidence']);
        $this->assertSame([], $this->ind(self::LEE, 'AX1')['evidence']);
        $this->assertSame(0.0, $this->ind(self::LEE, 'AX1')['score']);   // 대상인데 기록이 없으면 0점
        $this->assertSame(['좋음'], array_column($this->ind(self::KIM, 'AX2')['evidence'], 'title'));
    }

    public function test_learn_needs_certificate_and_counts_once(): void
    {
        $this->enable('AX3');
        $this->enable('G1');
        $this->table('learn_requests', 'id INT, title VARCHAR(500), category_large VARCHAR(150), category_medium VARCHAR(150), applicant_email VARCHAR(190), duration_min INT, rejected_at VARCHAR(19)', [
            [1, 'AI', 'AI 기술', '', 'kim@x.kr', 300, ''], [2, 'AI 코딩', '개발 · 프로그래밍', 'AI 코딩', 'kim@x.kr', 60, ''],
            [3, '마케팅', 'AI/업무생산성', '마케팅', 'kim@x.kr', 120, ''], [4, '이수증 없음', 'AI 기술', '', 'kim@x.kr', 600, ''],
            [5, '반려', 'AI 기술', '', 'kim@x.kr', 600, '2026-10-01 00:00:00']]);
        $this->table('learn_certs', 'id INT, request_id INT, created_at VARCHAR(19)', [
            [1, 1, '2026-10-10 00:00:00'], [2, 1, '2026-10-11 00:00:00'], [3, 2, '2026-10-10 00:00:00'], [4, 3, '2026-10-10 00:00:00'], [5, 5, '2026-10-10 00:00:00']]);

        $this->assertEqualsWithDelta(6.0, $this->ind(self::KIM, 'AX3')['amount'], 0.01);
        $this->assertEqualsWithDelta(2.0, $this->ind(self::KIM, 'G1')['amount'], 0.01);
        $this->pdo->exec("UPDATE bpulse_indicator SET enabled = 0 WHERE code = 'AX3'");
        $this->assertEqualsWithDelta(8.0, $this->ind(self::KIM, 'G1')['amount'], 0.01);
    }

    public function test_magazine_counts_once(): void
    {
        $this->table('dti_topics', 'id INT, title VARCHAR(500), field VARCHAR(150), keywords VARCHAR(1000), requirement VARCHAR(20)', [
            [1, '생성형 도구', '', '', 'required'], [2, '필수 주제', '교육', '', 'required'], [3, 'MAIL 과 RAIN', '교육', '', 'normal']]);
        $this->table('dti_presentations', 'id INT, topic_id INT, presenter_email VARCHAR(190), done_date VARCHAR(10)', [
            [1, 1, 'kim@x.kr', '2026-10-10'], [2, 2, 'kim@x.kr', '2026-10-11'], [3, 3, 'kim@x.kr', '2026-10-12'], [4, 3, 'kim@x.kr', '']]);
        $this->table('dti_materials', 'id INT, topic_id INT, slot VARCHAR(10)', [[1, 2, 'material'], [2, 2, 'material'], [3, 3, 'scan']]);

        $this->assertSame(['생성형 도구'], array_column($this->ind(self::KIM, 'AX4')['evidence'], 'title'));
        $row = $this->ind(self::KIM, 'K1');
        $this->assertEquals([18, 10], array_column($row['evidence'], 'amount'));
        $this->assertSame(100.0, $row['score']);   // 기준량을 넘어도 100
    }

    public function test_ideas_never_reveal_anonymous_author(): void
    {
        $this->enable('I1');
        $this->enable('I2');
        $at = '2026-10-10 00:00:00';
        $this->table('bs_idea', 'id INT, author_id VARCHAR(64), title VARCHAR(200), status VARCHAR(20), is_anonymous INT, deleted_at DATETIME, duplicate_of INT, created_at DATETIME', [
            [1, 'kim@x.kr', '공개', 'open', 0, null, null, $at], [2, 'kim@x.kr', '채택', 'adopted', 0, null, null, $at],
            [3, 'kim@x.kr', '익명글', 'adopted', 1, null, null, $at], [4, 'kim@x.kr', '지움', 'open', 0, $at, null, $at], [5, 'kim@x.kr', '중복', 'open', 0, null, 1, $at]]);
        $this->table('bs_project', 'id INT, project_type VARCHAR(20), deleted_at DATETIME', [[1, 'rnd', null], [2, 'project', null]]);
        $this->table('bs_rnd_output', 'id INT, project_id INT, title VARCHAR(300), created_by VARCHAR(64), created_at DATETIME', [[1, 1, '보고서', 'kim@x.kr', $at], [2, 2, '아님', 'kim@x.kr', $at]]);

        $row = $this->ind(self::KIM, 'I1');
        $this->assertSame(5.0, (float)$row['amount']);
        $this->assertStringNotContainsString('익명글', json_encode($row, JSON_UNESCAPED_UNICODE));
        $this->assertSame(['보고서'], array_column($this->ind(self::KIM, 'I2')['evidence'], 'title'));
    }

    public function test_builds_count_by_how_much_they_are_used(): void
    {
        $base = "periods/{$this->period}/results/" . self::KIM;
        $good = ['kind' => 'skill', 'title' => '티켓 분석', 'url' => 'https://x.kr/a', 'made_on' => '2026-10-01', 'level' => 2];
        foreach ([['kind' => 'x'], ['kind' => ['skill']], ['level' => 0], ['level' => 4], ['level' => '2'], ['title' => ' '], ['title' => str_repeat('가', 151)],
            ['made_on' => '2026-09-30'], ['made_on' => '2027-01-01'], ['made_on' => ''], ['url' => 'javascript:alert(1)'], ['url' => ['x']]] as $bad) {
            $this->assertSame(422, $this->call('POST', "$base/builds", $bad + $good)['status'], json_encode($bad));
        }
        $this->assertSame(404, $this->call('POST', "periods/{$this->period}/results/1/builds", $good)['status']);
        $this->assertSame(200, $this->call('POST', "$base/builds", $good)['status']);
        $this->assertSame(200, $this->call('POST', "$base/builds", ['kind' => 'artifact', 'title' => '보고서', 'made_on' => '2026-12-31', 'level' => 1, 'url' => ''])['status']);

        $row = $this->ind(self::KIM, 'AX6');
        $this->assertSame([3.0, 75.0], [$row['amount'], $row['score']]);
        $this->assertSame('스킬·플러그인 — 티켓 분석 (다른 구성원도 씀)', $row['evidence'][0]['title']);
        $this->assertSame(0.0, $this->ind(self::LEE, 'AX6')['score']);
        $id = $row['evidence'][0]['build_id'];
        $this->assertSame(404, $this->call('DELETE', "periods/{$this->period}/results/" . self::LEE . "/builds/$id")['status']);
        $this->assertSame(200, $this->call('DELETE', "$base/builds/$id")['status']);
        $this->assertSame(25.0, $this->ind(self::KIM, 'AX6')['score']);
    }

    /** AX6·R1 이 없던 때의 기간으로 되돌린다 */
    private function before_new_indicators(array $weights = []): void
    {
        $this->pdo->exec("DELETE FROM bpulse_indicator WHERE code IN ('AX6', 'R1')");
        foreach ($weights + BPULSE_WEIGHTS_V1 as $code => $w) $this->pdo->exec("UPDATE bpulse_indicator SET weight = $w WHERE code = '$code'");
    }

    public function test_old_period_with_default_weights_moves_to_the_new_ones(): void
    {
        $this->before_new_indicators();
        $this->pdo->exec("UPDATE bpulse_indicator SET target = 77, enabled = 0 WHERE code = 'AX2'");
        bpulse_migrate($this->pdo);
        bpulse_migrate($this->pdo);
        $got = array_column($this->call('GET', "periods/{$this->period}")['data']['indicators'], null, 'code');
        foreach (BPULSE_INDICATORS as $code => $d) $this->assertSame($d['weight'], $got[$code]['weight'], $code);
        $this->assertTrue($got['AX6']['enabled']);
        $this->assertSame([77.0, false], [$got['AX2']['target'], $got['AX2']['enabled']]);   // 비중 말고는 건드리지 않는다
    }

    public function test_old_period_with_edited_weights_keeps_its_scores(): void
    {
        $this->before_new_indicators(['W1' => 30]);
        $inds = fn () => array_column($this->call('GET', "periods/{$this->period}")['data']['indicators'], null, 'code');
        $before = $inds();
        bpulse_migrate($this->pdo);
        $after = $inds();
        $this->assertSame([0, false], [$after['AX6']['weight'], $after['AX6']['enabled']]);
        $this->assertSame([0, false], [$after['R1']['weight'], $after['R1']['enabled']]);
        unset($after['AX6'], $after['R1']);
        $this->assertSame($before, $after);

        // 다른 지표를 고쳐 저장할 수 있고, 켜려면 비중을 정해야 한다
        $this->assertSame(200, $this->call('PUT', "periods/{$this->period}/indicators", $this->settings(['K1' => ['weight' => 12]]))['status']);
        $this->assertSame(422, $this->call('PUT', "periods/{$this->period}/indicators", $this->settings(['AX6' => ['enabled' => true]]))['status']);
        $this->assertSame(200, $this->call('PUT', "periods/{$this->period}/indicators", $this->settings(['AX6' => ['enabled' => true, 'weight' => 9]]))['status']);
    }

    public function test_recognition(): void
    {
        $base = "periods/{$this->period}/results/" . self::KIM;
        $this->assertSame(422, $this->call('POST', "$base/recognitions", ['grade' => 4, 'reason' => 'x'])['status']);
        $this->assertSame(422, $this->call('POST', "$base/recognitions", ['grade' => 2, 'reason' => ' '])['status']);
        $this->assertSame(404, $this->call('POST', "periods/{$this->period}/results/1/recognitions", ['grade' => 2, 'reason' => 'x'])['status']);
        $this->assertSame(200, $this->call('POST', "$base/recognitions", ['grade' => 2, 'reason' => '플러그인 개발'])['status']);
        $this->assertStringNotContainsString('플러그인', $this->pdo->query('SELECT reason_enc FROM bpulse_recognition')->fetchColumn());

        $row = $this->ind(self::KIM, 'AX5');
        $this->assertSame([66.7, '플러그인 개발'], [$row['score'], $row['evidence'][0]['reason']]);
        $rid = $row['evidence'][0]['recognition_id'];
        $this->assertSame(404, $this->call('DELETE', "periods/{$this->period}/results/" . self::LEE . "/recognitions/$rid")['status']);
        $this->assertSame(200, $this->call('DELETE', "$base/recognitions/$rid")['status']);
        $this->assertSame(0.0, $this->ind(self::KIM, 'AX5')['score']);
    }

    public function test_skip(): void
    {
        $base = "periods/{$this->period}/results/" . self::KIM;
        $this->assertSame(422, $this->call('PUT', "$base/skips", ['codes' => ['ZZ']])['status']);
        $this->assertSame(['AX5'], $this->call('PUT', "$base/skips", ['codes' => ['AX5']])['data']['skips']);
        $this->assertNull($this->ind(self::KIM, 'AX5')['score']);
        $this->assertSame(0.0, $this->ind(self::LEE, 'AX5')['score']);
        $this->assertSame([], $this->call('PUT', "$base/skips", ['codes' => []])['data']['skips']);
    }

    public function test_score_math(): void
    {
        $inds = [];
        foreach (BPULSE_INDICATORS as $code => $d) $inds[] = ['code' => $code, 'enabled' => (bool)$d['enabled']] + $d;
        $all = static fn (float $rate) => array_map(static fn ($d) => [['amount' => $d['target'] * $rate]], BPULSE_INDICATORS);

        $this->assertSame(100.0, bpulse_score($inds, $all(5), [], 1.0)['score']);
        $this->assertSame(50.0, bpulse_score($inds, $all(0.5), [], 1.0)['score']);
        $this->assertSame(25.0, bpulse_score($inds, $all(0.5), ['R1' => 'x'], 2.0)['score']);
        // 리더 평가는 쌓이는 양이 아니라서 기간이 길어도 그대로다
        $this->assertSame(50.0, array_column(bpulse_score($inds, $all(0.5), [], 2.0)['indicators'], 'score', 'code')['R1']);
        // 해당 없음은 점수를 깎지 않고, AX 의 몫도 키우지 않는다
        $res = bpulse_score($inds, $all(0.5), ['W1' => 'x', 'K1' => 'x'], 1.0);
        $this->assertSame(50.0, $res['score']);
        $this->assertEqualsWithDelta(25.0, array_sum(array_column(array_filter($res['indicators'], static fn ($i) => $i['area'] === 'AX'), 'weight')), 0.2);
        $this->assertTrue(bpulse_score($inds, $all(1), ['W1' => 'x', 'W2' => 'x', 'W3' => 'x', 'K1' => 'x'], 1.0)['held']);
    }

    public function test_no_work_record_is_held(): void
    {
        $inds = [];
        foreach (BPULSE_INDICATORS as $code => $d) $inds[$code] = ['code' => $code, 'enabled' => (bool)$d['enabled']] + $d;
        $k1 = ['K1' => [['amount' => 99]]];

        $res = bpulse_score(array_values($inds), $k1, ['W1' => 'x', 'W3' => 'x'], 1.0);
        $this->assertSame([null, true], [$res['score'], $res['held']]);
        $this->assertFalse(bpulse_score(array_values($inds), $k1, ['W1' => 'x'], 1.0)['held']);   // 하나라도 있으면 낸다
        foreach (['W1', 'W2', 'W3'] as $code) $inds[$code]['enabled'] = false;
        $this->assertFalse(bpulse_score(array_values($inds), $k1, [], 1.0)['held']);   // 대표가 끈 것
    }

    /** 저장된 설정을 화면이 보내는 모양으로. $change 는 지표 → 바꿀 칸 */
    private function settings(array $change = []): array
    {
        $rows = $this->call('GET', "periods/{$this->period}")['data']['indicators'];
        return ['indicators' => array_map(static fn ($i) => ($change[$i['code']] ?? []) + array_intersect_key($i, array_flip(['code', 'enabled', 'weight', 'target'])), $rows)];
    }

    public function test_preview_does_not_save(): void
    {
        $this->table('slackai_coach_runs', 'id INT, user_id INT, title VARCHAR(300), handling VARCHAR(20), wrong INT, created_at DATETIME',
            [[1, self::KIM, '하나', 'data', 0, '2026-11-01 09:00:00']]);
        $before = $this->settings();
        $body = $this->settings(['AX2' => ['target' => 2.04, 'weight' => 9], 'AX4' => ['enabled' => false]]);

        $res = $this->call('POST', "periods/{$this->period}/preview", $body);
        $this->assertSame(200, $res['status']);
        $kim = array_column($res['data']['results'][0]['indicators'], null, 'code');
        $this->assertSame(50.0, $kim['AX2']['score']);
        $this->assertArrayNotHasKey('AX4', $kim);
        $this->assertArrayNotHasKey('evidence', $kim['AX2']);
        $this->assertEqualsWithDelta(100, array_sum(array_column($res['data']['indicators'], 'effective')), 0.5);
        $this->assertSame($before, $this->settings());

        $this->assertSame(200, $this->call('PUT', "periods/{$this->period}/indicators", $body)['status']);
        $saved = array_column($this->settings()['indicators'], null, 'code');
        $this->assertSame([2.0, 9, true, false], [$saved['AX2']['target'], $saved['AX2']['weight'], $saved['AX2']['enabled'], $saved['AX4']['enabled']]);
        // 저장하면 미리 본 점수와 같다
        $this->assertSame($res['data']['results'], $this->call('GET', "periods/{$this->period}/results")['data']);
    }

    public function test_settings_stay_in_their_period(): void
    {
        $other = $this->call('POST', 'periods', ['title' => '1분기', 'start_date' => '2027-01-01', 'end_date' => '2027-03-31'])['data'];
        $this->call('PUT', "periods/{$this->period}/indicators", $this->settings(['W1' => ['weight' => 33]]));
        $this->assertSame($other, $this->call('GET', "periods/{$other['id']}")['data']);
    }

    public function test_wrong_settings_are_refused(): void
    {
        $before = $this->settings();
        $off = ['enabled' => false];
        $bad = [
            $this->settings(['AX1' => $off, 'AX2' => $off, 'AX3' => $off, 'AX4' => $off, 'AX5' => $off, 'AX6' => $off]),
            [], ['indicators' => 'x'], ['indicators' => ['x']], ['indicators' => array_slice($before['indicators'], 1)],
            ['indicators' => [...$before['indicators'], $before['indicators'][0]]],
        ];
        foreach ([['weight' => 0], ['weight' => 101], ['weight' => 1.5], ['weight' => null], ['target' => 0], ['target' => 0.04], ['target' => 10000],
                  ['target' => '50'], ['target' => null], ['enabled' => 1], ['code' => 'ZZ']] as $c) $bad[] = $this->settings(['W1' => $c]);
        foreach ($bad as $k => $body) {
            foreach (['POST' => 'preview', 'PUT' => 'indicators'] as $method => $path) {
                $this->assertSame(422, $this->call($method, "periods/{$this->period}/$path", $body)['status'], "$k $path");
            }
        }
        $this->assertSame($before, $this->settings());
        $this->assertSame(404, $this->call('PUT', 'periods/999/indicators', $before)['status']);
        $only = $this->settings(['AX1' => $off, 'AX2' => $off, 'AX3' => $off, 'AX4' => $off, 'AX6' => $off]);
        $this->assertSame(200, $this->call('PUT', "periods/{$this->period}/indicators", $only)['status']);
    }

    public function test_period_factor(): void
    {
        foreach ([['2026-01-01', '2026-03-31', 1.0], ['2026-07-01', '2026-09-30', 1.0], ['2026-07-01', '2026-12-31', 2.0], ['2026-11-01', '2026-11-30', 0.3]] as [$a, $b, $want]) {
            $this->assertSame($want, bpulse_period_factor(['start_date' => $a, 'end_date' => $b]));
        }
    }
}
