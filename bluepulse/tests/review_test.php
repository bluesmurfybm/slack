<?php

namespace Bluepulse\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/unlocked.php';

/** 리더 평가. 1 대표, 2·3 평가위원, 4·5 평가받는 사람, 6 관계없는 사람 */
final class review_test extends TestCase
{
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
        foreach ([1 => '대표', 2 => '위원가', 3 => '위원나', 4 => '김', 5 => '이', 6 => '박'] as $id => $name) {
            $this->pdo->prepare('INSERT INTO portal_users (id, name, email) VALUES (?, ?, ?)')->execute([$id, $name, "u$id@x.kr"]);
        }
        bpulse_migrate($this->pdo);
        $made = $this->ok('POST', 'periods', ['title' => '4분기', 'start_date' => '2026-10-01', 'end_date' => '2026-12-31'], 201);
        $this->period = (int)$made['id'];
        $this->ok('PUT', "periods/{$this->period}", ['ids' => [4, 5]]);
        $this->ok('PUT', $this->at('indicators'), ['indicators' => array_map(static fn ($i) => ['code' => $i['code'], 'enabled' => in_array($i['code'], ['AX5', 'R1'], true),
            'weight' => $i['weight'], 'target' => $i['target']], $made['indicators'])]);
    }

    private function at(string $tail): string
    {
        return "periods/{$this->period}/$tail";
    }

    private function call(int $uid, string $method, string $path, array $body = [], bool $xhr = true): array
    {
        $session = $uid === 1 ? unlocked_session($this->pdo, 1) : [];
        return bpulse_handle(['pdo' => $this->pdo, 'session' => &$session, 'host' => '',
            'identity' => ['id' => $uid, 'email' => '', 'name' => '', 'owner' => $uid === 1]],
            ['method' => $method, 'seg' => explode('/', $path), 'body' => $body, 'xhr' => $xhr]);
    }

    private function ok(string $method, string $path, array $body = [], int $status = 200): array
    {
        $res = $this->call(1, $method, $path, $body);
        $this->assertSame($status, $res['status'], json_encode($res['data'], JSON_UNESCAPED_UNICODE));
        return $res['data'];
    }

    private function setting(array $change = []): array
    {
        return $change + ['scale' => 5, 'due_on' => date('Y-m-d', time() + 86400), 'judges' => [2, 3], 'targets' => [4, 5],
            'items' => [['area' => '성과', 'question' => '가'], ['area' => '성과', 'question' => '나'], ['area' => '협업', 'question' => '다']]];
    }

    private function start(array $change = []): array
    {
        $this->ok('PUT', $this->at('review'), $this->setting($change));
        return $this->ok('PUT', $this->at('review/open'), ['open' => true]);
    }

    /** $values 는 문항 순서대로 */
    private function answer(int $judge, int $target, array $values, string $comment = ''): array
    {
        $ids = array_column($this->ok('GET', $this->at('review'))['items'], 'id');
        return $this->call($judge, 'PUT', 'review', ['period' => $this->period, 'target' => $target, 'scores' => array_combine($ids, $values), 'comment' => $comment]);
    }

    private function r1(int $uid): array
    {
        return array_column($this->ok('GET', $this->at("results/$uid"))['indicators'], null, 'code')['R1'];
    }

    public function test_default_items_are_offered_before_anything_is_saved(): void
    {
        $r = $this->ok('GET', $this->at('review'));
        $this->assertSame([false, false, 5, 10], [$r['saved'], $r['locked'], $r['scale'], count($r['items'])]);
        $this->assertCount(5, array_unique(array_column($r['items'], 'area')));
        $this->assertSame(409, $this->call(1, 'PUT', $this->at('review/open'), ['open' => true])['status']);
    }

    public function test_only_chosen_judges_and_only_while_open(): void
    {
        $missing = $this->call(6, 'GET', 'nothing');
        $this->ok('PUT', $this->at('review'), $this->setting());
        foreach ([2, 4, 6] as $uid) $this->assertSame($missing, $this->call($uid, 'GET', 'review'));   // 열기 전에는 위원에게도 없다
        $this->ok('PUT', $this->at('review/open'), ['open' => true]);
        $this->assertSame(200, $this->call(2, 'GET', 'review')['status']);
        foreach ([4, 6] as $uid) {
            foreach (['GET', 'PUT', 'POST', 'DELETE'] as $m) $this->assertSame($missing, $this->call($uid, $m, 'review', [], false));
        }
        $this->assertSame(403, $this->call(2, 'PUT', 'review', [], false)['status']);
        foreach ([['GET', $this->at('review')], ['PUT', $this->at('review')], ['GET', $this->at('results')], ['GET', 'periods']] as [$m, $p]) {
            $this->assertSame($missing, $this->call(2, $m, $p));
        }
        $this->assertFalse(bpulse_can_enter($this->pdo, ['id' => 2, 'owner' => false]));   // 결과 화면은 위원에게도 없다
        $this->ok('PUT', $this->at('review/open'), ['open' => false]);
        $this->assertSame($missing, $this->call(2, 'GET', 'review'));
    }

    public function test_judge_sees_only_own_answers(): void
    {
        $this->start();
        $this->assertSame(200, $this->answer(2, 4, [5, 3, null], '위원가의 의견')['status']);
        $this->assertSame(200, $this->answer(3, 4, [1, 1, 2], '위원나의 의견')['status']);
        $json = json_encode($mine = $this->call(2, 'GET', 'review')['data'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('위원가의 의견', $json);
        foreach (['위원나', '성과 — 평균', '"score"'] as $hidden) $this->assertStringNotContainsString($hidden, $json);
        $this->assertSame([5, 3, null], array_values((array)$mine[0]['targets'][0]['mine']['scores']));
        $this->assertNull($mine[0]['targets'][1]['mine']);
    }

    public function test_score_is_the_average_of_area_averages(): void
    {
        $this->start();
        $this->assertSame('리더 평가를 받지 않았습니다', $this->r1(4)['na']);
        $this->answer(2, 4, [5, 3, null]);   // 성과 4
        $this->assertSame([80.0, 80.0], [$this->r1(4)['score'], $this->r1(4)['amount']]);
        $this->answer(3, 4, [2, 2, 5]);      // 성과 (5+3+2+2)/4 = 3, 협업 5
        $row = $this->r1(4);
        $this->assertSame(80.0, $row['score']);   // (60 + 100) / 2
        $this->assertSame(['성과 — 평균 3 / 5', '협업 — 평균 5 / 5'], array_column($row['evidence'], 'title'));
        $this->answer(3, 4, [2, 2, 3]);      // 고치면 갈음한다
        $this->assertSame(60.0, $this->r1(4)['score']);
        $this->answer(2, 5, [null, null, null]);
        $this->assertNull($this->r1(5)['score']);
    }

    public function test_ten_point_scale_and_period_length_does_not_matter(): void
    {
        $year = $this->ok('POST', 'periods', ['title' => '올해', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'], 201);
        $this->period = (int)$year['id'];
        $this->ok('PUT', "periods/{$this->period}", ['ids' => [4]]);
        $this->ok('PUT', $this->at('indicators'), ['indicators' => array_map(static fn ($i) => ['code' => $i['code'], 'enabled' => in_array($i['code'], ['AX5', 'R1'], true),
            'weight' => $i['weight'], 'target' => $i['target']], $year['indicators'])]);
        $this->start(['scale' => 10, 'targets' => [4]]);
        $this->assertSame(422, $this->answer(2, 4, [11, 1, 1])['status']);
        $this->answer(2, 4, [10, 8, 5]);
        $this->assertSame(70.0, $this->r1(4)['score']);
    }

    public function test_bad_answers(): void
    {
        $this->start();
        foreach ([[0, 1, 1], [6, 1, 1], ['3', 1, 1], [2.5, 1, 1], [true, 1, 1]] as $bad) $this->assertSame(422, $this->answer(2, 4, $bad)['status']);
        $this->assertSame(422, $this->answer(2, 4, [1, 1, 1], str_repeat('가', 1001))['status']);
        foreach ([2, 3, 6] as $target) $this->assertSame(422, $this->answer(2, $target, [1, 1, 1])['status']);
        $this->assertSame(422, $this->call(2, 'PUT', 'review', ['period' => $this->period, 'target' => 4, 'scores' => []])['status']);
        $this->assertSame(409, $this->call(2, 'PUT', 'review', ['period' => 99, 'target' => 4, 'scores' => []])['status']);
        $this->pdo->exec("UPDATE bpulse_review SET due_on = '2026-01-01'");
        $this->assertTrue($this->call(2, 'GET', 'review')['data'][0]['closed']);
        $this->assertSame(409, $this->answer(2, 4, [1, 1, 1])['status']);
        $this->assertSame(409, $this->call(1, 'PUT', $this->at('review/open'), ['open' => true])['status']);
    }

    public function test_items_are_locked_once_answered(): void
    {
        $this->start();
        $this->ok('PUT', $this->at('review'), $this->setting(['items' => [['area' => '새 분류', 'question' => '새 문항'], ...$this->setting()['items']]]));
        $this->assertTrue($this->ok('PUT', $this->at('review'), $this->setting())['opened']);   // 설정을 고쳐도 열린 채로 있다
        $this->answer(2, 4, [5, 5, 5]);
        foreach ([['scale' => 10], ['items' => [['area' => '성과', 'question' => '가']]]] as $change) {
            $this->assertSame(409, $this->call(1, 'PUT', $this->at('review'), $this->setting($change))['status']);
        }
        // 위원과 대상자는 바꿀 수 있다. 뺀 위원의 답변은 계산에서 빠지고 다시 넣으면 돌아온다
        $this->ok('PUT', $this->at('review'), $this->setting(['judges' => [3]]));
        $this->assertNull($this->r1(4)['score']);
        $this->assertSame(404, $this->call(2, 'GET', 'review')['status']);
        $this->ok('PUT', $this->at('review'), $this->setting());
        $this->assertSame(100.0, $this->r1(4)['score']);

        $this->assertFalse($this->ok('DELETE', $this->at('review/sheets'))['locked']);
        $this->ok('PUT', $this->at('review'), $this->setting(['scale' => 10]));
    }

    public function test_bad_settings(): void
    {
        foreach ([['judges' => [4]], ['judges' => [99]], ['judges' => null], ['targets' => [6]], ['targets' => ['4']], ['scale' => 7], ['scale' => '5'], ['due_on' => 'x'], ['items' => []],
            ['items' => 'x'], ['items' => ['x']], ['items' => [['area' => ' ', 'question' => '가']]], ['items' => [['area' => '성과', 'question' => '']]],
            ['items' => array_fill(0, 41, ['area' => '성과', 'question' => '가'])]] as $bad) {
            $this->assertSame(422, $this->call(1, 'PUT', $this->at('review'), $this->setting($bad))['status'], json_encode($bad));
        }
        $this->assertFalse($this->ok('GET', $this->at('review'))['saved']);
        $this->ok('PUT', $this->at('review'), $this->setting(['judges' => []]));
        $this->assertSame(409, $this->call(1, 'PUT', $this->at('review/open'), ['open' => true])['status']);
    }

    public function test_owner_sees_each_judge_and_a_share_does_not(): void
    {
        $this->start();
        $this->answer(2, 4, [5, 3, 4], '비밀의견');
        $this->answer(3, 4, [1, 1, 2]);
        $r = $this->ok('GET', $this->at('review'));
        $this->assertSame([1, 1], array_column($r['progress'], 'done'));
        $this->assertSame(['위원가', '위원나'], array_column($r['results'][0]['sheets'], 'judge'));
        $this->assertSame('비밀의견', $r['results'][0]['sheets'][0]['comment']);

        $body = ['subjects' => [4], 'audience' => 'self', 'depth' => 'evidence', 'viewers' => [], 'show_reason' => true];
        $this->ok('POST', $this->at('shares'), $body + ['digest' => $this->ok('POST', $this->at('shares/preview'), $body)['digest']], 201);
        $json = json_encode($this->call(4, 'GET', 'shared')['data'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('성과 — 평균 2.5', $json);
        foreach (['위원가', '위원나', '비밀의견'] as $hidden) $this->assertStringNotContainsString($hidden, $json);
    }

    public function test_answers_are_not_stored_in_plain_text(): void
    {
        $this->start();
        $this->answer(2, 4, [5, 3, 4], '비밀의견');
        $raw = $this->pdo->query('SELECT body_enc FROM bpulse_review_sheet')->fetchColumn();
        $this->assertStringNotContainsString('비밀의견', $raw);
        $this->assertStringNotContainsString('scores', $raw);
    }

    public function test_person_removed_from_the_period_drops_out(): void
    {
        $this->start();
        $this->answer(2, 5, [5, 5, 5]);
        $this->ok('PUT', "periods/{$this->period}", ['ids' => [4]]);
        $this->assertSame(['김'], array_column($this->call(2, 'GET', 'review')['data'][0]['targets'], 'name'));
        $this->ok('PUT', "periods/{$this->period}", ['ids' => [4, 5]]);
        $this->assertSame(100.0, $this->r1(5)['score']);
    }
}
