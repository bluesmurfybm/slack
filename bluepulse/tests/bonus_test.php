<?php

namespace Bluepulse\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/unlocked.php';

/** 성과급: 나누는 셈과, 저장·확정·내려받기 흐름 */
final class bonus_test extends TestCase
{
    private \PDO $pdo;
    private int $period;

    /* ── 셈 ── */

    private function person(int $id, ?float $score, ?string $dept = null, ?array $worked = null): array
    {
        return ['id' => $id, 'name' => "사람$id", 'dept' => $dept, 'score' => $score, 'worked' => $worked];
    }

    private function mine(int $id, array $over): array
    {
        return $over + ['id' => $id, 'mult' => 1.0, 'keep_leave' => false, 'amount' => null, 'reason' => ''];
    }

    private function finals(array $plan, array $people): array
    {
        return array_column(bpulse_bonus_calc($plan + bpulse_bonus_default(), $people)['people'], 'final', 'id');
    }

    private function three(): array
    {
        return [$this->person(1, 80), $this->person(2, 60), $this->person(3, 40)];
    }

    public function test_three_methods_on_the_same_people(): void
    {
        foreach (['score' => [8000000, 6000000, 4000000], 'group' => [9750000, 5250000, 3000000], 'mix' => [7000000, 6000000, 5000000]] as $method => $want) {
            $got = bpulse_bonus_calc(['total' => 18000000, 'method' => $method] + bpulse_bonus_default(), $this->three());
            $this->assertSame($want, array_column($got['people'], 'final'), $method);
            $this->assertSame([18000000, 0, []], [$got['used'], $got['left'], $got['blockers']]);
            foreach ($want as $k => $v) $this->assertSame($v, $got['people'][$k]['drafts'][$method]);
        }
        $this->assertSame(['A', 'C', 'D'], array_column($got['people'], 'group'));
    }

    public function test_groups_go_by_the_place_between_the_lowest_and_the_highest(): void
    {
        $place = static fn (array $people) => array_map(static fn ($p) => [$p['pos'], $p['group']], bpulse_bonus_calc(['total' => 1000000] + bpulse_bonus_default(), $people)['people']);
        // 모두 40점 아래여도 A 부터 D 까지 나뉜다. 판단 보류는 최저점이 되지 않는다
        $this->assertSame([[100.0, 'A'], [80.0, 'A'], [79.7, 'B'], [40.0, 'C'], [0.0, 'D'], [null, null]],
            $place([$this->person(1, 35.0), $this->person(2, 29.0), $this->person(3, 28.9), $this->person(4, 17.0), $this->person(5, 5.0), $this->person(6, null)]));
        $this->assertSame([[100.0, 'A'], [100.0, 'A']], $place([$this->person(1, 12.3), $this->person(2, 12.3)]));
        $this->assertSame([[null, null]], $place([$this->person(1, null)]));
    }

    public function test_time_and_personal_multiplier_scale_the_amount_once(): void
    {
        $half = ['joined' => null, 'leave' => 50, 'days' => 50, 'total' => 100];
        $people = [$this->person(1, 60), $this->person(2, 60, null, $half)];
        foreach (['score', 'group', 'mix'] as $method) {
            $this->assertSame([1 => 2000000, 2 => 1000000], $this->finals(['total' => 3000000, 'method' => $method], $people), $method);
        }
        // 휴직만큼 줄이지 않기로 한 사람
        $this->assertSame([1 => 1500000, 2 => 1500000], $this->finals(['total' => 3000000, 'people' => [$this->mine(2, ['keep_leave' => true])]], $people));
        $this->assertSame([1 => 1500000, 2 => 1500000], $this->finals(['total' => 3000000, 'people' => [$this->mine(2, ['mult' => 2.0])]], $people));
        // 배수 0 은 하한이 있어도 받지 않는다
        $this->assertSame([1 => 3000000, 2 => 0], $this->finals(['total' => 3000000, 'min' => 100000, 'people' => [$this->mine(2, ['mult' => 0.0])]], $people));
    }

    public function test_direct_amount_is_kept_and_the_rest_is_shared_again(): void
    {
        $fix = ['total' => 18000000, 'method' => 'score', 'people' => [$this->mine(1, ['amount' => 10000001])]];
        $got = bpulse_bonus_calc($fix + bpulse_bonus_default(), $this->three());
        $this->assertSame([10000001, 4790000, 3190000], array_column($got['people'], 'final'));
        $this->assertSame([8000000, 6000000, 4000000], array_column($got['people'], 'draft'));   // 산정안은 그대로 보인다
        $this->assertSame([], $got['blockers']);

        $got = bpulse_bonus_calc(['spread' => false] + $fix + bpulse_bonus_default(), $this->three());
        $this->assertSame([10000001, 6000000, 4000000], array_column($got['people'], 'final'));
        $this->assertSame(-2000001, $got['left']);
        $this->assertStringContainsString('2,000,001원 많습니다', $got['blockers'][0]);

        // 직접 넣은 금액만으로 총액을 넘으면 나머지는 0원이다
        $got = bpulse_bonus_calc(['people' => [$this->mine(1, ['amount' => 20000000])]] + $fix + bpulse_bonus_default(), $this->three());
        $this->assertSame([20000000, 0, 0], array_column($got['people'], 'final'));
        $this->assertCount(1, $got['blockers']);
    }

    public function test_held_people_need_an_amount(): void
    {
        $people = [$this->person(1, 80), $this->person(2, null)];
        $got = bpulse_bonus_calc(['total' => 1000000] + bpulse_bonus_default(), $people);
        $this->assertSame([1000000, null], array_column($got['people'], 'final'));
        $this->assertStringContainsString('사람2 (판단 보류)', $got['blockers'][0]);
        $got = bpulse_bonus_calc(['total' => 1000000, 'people' => [$this->mine(2, ['amount' => 0])]] + bpulse_bonus_default(), $people);
        $this->assertSame([1000000, 0], array_column($got['people'], 'final'));
        $this->assertSame([], $got['blockers']);
    }

    public function test_floor_and_ceiling_move_money_to_the_others(): void
    {
        $this->assertSame([1 => 7000000, 2 => 6600000, 3 => 4400000], $this->finals(['total' => 18000000, 'method' => 'score', 'max' => 7000000], $this->three()));
        $this->assertSame([1 => 7420000, 2 => 5570000, 3 => 5000000], $this->finals(['total' => 18000000, 'method' => 'score', 'min' => 5000000], $this->three()));
        $all = bpulse_bonus_calc(['total' => 18000000, 'max' => 5000000] + bpulse_bonus_default(), $this->three());
        $this->assertSame([5000000, 5000000, 5000000], array_column($all['people'], 'final'));
        $this->assertSame(3000000, $all['left']);
        $over = bpulse_bonus_calc(['total' => 1000000, 'min' => 500000] + bpulse_bonus_default(), $this->three());
        $this->assertStringContainsString('500,000원 많습니다', $over['blockers'][0]);
    }

    /** 어떤 조합에서도 예산을 넘지 않고, 단위와 상한·하한을 지키며, 남는 돈은 사람마다 한 단위보다 적다 */
    public function test_split_never_breaks_the_budget(): void
    {
        mt_srand(7);
        for ($n = 0; $n < 2000; $n++) {
            $w = $m = [];
            foreach (range(1, mt_rand(1, 15)) as $id) {
                $w[$id] = mt_rand(1, 200) / 100;
                $m[$id] = $w[$id] * mt_rand(1, 1000) / 10;
            }
            $unit = [1000, 10000, 100000][mt_rand(0, 2)];
            $budget = mt_rand(count($w), 3000) * 100000;
            $min = mt_rand(0, 1) ? intdiv(intdiv($budget, count($w) + mt_rand(0, 9)), $unit) * $unit : null;
            $max = mt_rand(0, 1) ? ($min ?? 0) + mt_rand(1, 200) * $unit : null;
            $got = bpulse_bonus_split($budget, $w, $m, mt_rand(0, 100) / 100, $unit, $min, $max);
            $why = json_encode([$n, $budget, $w, $m, $unit, $min, $max, $got]);
            $this->assertLessThanOrEqual($budget, array_sum($got), $why);
            foreach ($got as $v) $this->assertTrue($v % $unit === 0 && $v >= ($min ?? 0) && $v <= ($max ?? PHP_INT_MAX), $why);
            if ($max === null || min($got) < $max) $this->assertLessThan($unit * count($w), $budget - array_sum($got), $why);
        }
    }

    public function test_departments_share_only_their_own_money(): void
    {
        $people = [$this->person(1, 80, '개발'), $this->person(2, 40, '개발'), $this->person(3, 40, '기획'), $this->person(4, 90)];
        $plan = ['total' => 10000000, 'method' => 'score', 'depts' => [['name' => '개발', 'amount' => 6000000], ['name' => '기획', 'amount' => 3000000]]];
        $got = bpulse_bonus_calc($plan + bpulse_bonus_default(), $people);
        $this->assertSame([4000000, 2000000, 3000000, null], array_column($got['people'], 'final'));
        $this->assertSame([['name' => '개발', 'amount' => 6000000, 'count' => 2, 'used' => 6000000], ['name' => '기획', 'amount' => 3000000, 'count' => 1, 'used' => 3000000]], $got['depts']);
        $this->assertStringContainsString('사람4 (부서 없음)', $got['blockers'][0]);

        // 한 부서에서 직접 넣은 금액은 그 부서 안에서만 메운다
        $plan['people'] = [$this->mine(1, ['amount' => 5000000]), $this->mine(4, ['amount' => 1000000])];
        $got = bpulse_bonus_calc($plan + bpulse_bonus_default(), $people);
        $this->assertSame([5000000, 1000000, 3000000, 1000000], array_column($got['people'], 'final'));
        $this->assertSame([], $got['blockers']);

        $plan['people'][0]['amount'] = 7000000;
        $plan['depts'][1]['amount'] = 5000000;
        $stop = implode(' ', bpulse_bonus_calc($plan + bpulse_bonus_default(), $people)['blockers']);
        foreach (['부서별 금액의 합이 총액보다 1,000,000원', '개발 지급 합계가 부서 금액보다 1,000,000원', '지급 합계가 총액보다 3,000,000원'] as $want) $this->assertStringContainsString($want, $stop);
        // 이름이 숫자뿐인 부서
        $this->assertSame([1 => 500000], $this->finals(['total' => 500000, 'depts' => [['name' => '100', 'amount' => 500000]]], [$this->person(1, 10, '100')]));
    }

    /* ── 저장·확정 ── */

    private function open(): void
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
        foreach ([1 => '대표', 2 => '김', 3 => '=이', 4 => '박'] as $id => $name) {
            $this->pdo->prepare('INSERT INTO portal_users (id, name, email) VALUES (?, ?, ?)')->execute([$id, $name, "u$id@x.kr"]);
        }
        bpulse_migrate($this->pdo);
        $made = $this->ok('POST', 'periods', ['title' => '4/4분기', 'start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'ids' => [2, 3]], 201);
        $this->period = (int)$made['id'];
        $this->ok('PUT', "periods/{$this->period}/indicators", ['indicators' => array_map(static fn ($i) => ['code' => $i['code'], 'enabled' => $i['code'] === 'AX5',
            'weight' => $i['weight'], 'target' => $i['code'] === 'AX5' ? 4 : $i['target']], $made['indicators'])]);
        $this->praise(2);
        $this->praise(3);
    }

    private function praise(int $uid): void
    {
        $this->ok('POST', "periods/{$this->period}/results/$uid/recognitions", ['grade' => 1, 'reason' => '까닭']);
    }

    private function call(string $method, string $path, array $body = [], int $uid = 1): array
    {
        $session = $uid === 1 ? unlocked_session($this->pdo, $uid) : [];
        return bpulse_handle(['pdo' => $this->pdo, 'session' => &$session, 'host' => '', 'identity' => ['id' => $uid, 'email' => '', 'name' => '', 'owner' => $uid === 1]],
            ['method' => $method, 'seg' => explode('/', $path), 'body' => $body, 'xhr' => true]);
    }

    private function ok(string $method, string $path, array $body = [], int $status = 200): array
    {
        $res = $this->call($method, $path, $body);
        $this->assertSame($status, $res['status'], json_encode($res['data'], JSON_UNESCAPED_UNICODE));
        return $res['data'];
    }

    private function at(string $tail = ''): string
    {
        return "periods/{$this->period}/bonus$tail";
    }

    public function test_save_confirm_freeze_and_reopen(): void
    {
        $this->open();
        $new = $this->ok('GET', $this->at());
        $this->assertFalse($new['saved']);
        $this->assertSame(409, $this->call('POST', $this->at('/confirm'), ['digest' => $new['result']['digest']])['status']);

        $plan = ['total' => 1000000, 'people' => [$this->mine(2, ['amount' => 700000, 'reason' => '비밀 까닭'])]] + bpulse_bonus_default();
        $seen = $this->ok('POST', $this->at('/preview'), $plan);
        $this->assertFalse($this->ok('GET', $this->at())['saved']);
        $got = $this->ok('PUT', $this->at(), $plan);
        $this->assertSame($seen['digest'], $got['result']['digest']);
        $this->assertSame([300000, 700000], array_column($got['result']['people'], 'final'));
        $raw = json_encode($this->pdo->query('SELECT * FROM bpulse_bonus')->fetchAll(\PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('700000', $raw);
        $this->assertStringNotContainsString('비밀', $raw);

        // 화면을 본 뒤 점수가 바뀌면 확정하지 않는다
        $this->praise(3);
        $this->assertSame(409, $this->call('POST', $this->at('/confirm'), ['digest' => $got['result']['digest']])['status']);
        $this->assertSame(409, $this->call('POST', $this->at('/confirm'))['status']);
        $done = $this->ok('POST', $this->at('/confirm'), ['digest' => $this->ok('GET', $this->at())['result']['digest']]);
        $this->assertNotNull($done['confirmed_at']);
        $this->assertSame([], $done['changed']);
        $this->assertSame(409, $this->call('PUT', $this->at(), $plan)['status']);
        $this->assertSame(409, $this->call('POST', $this->at('/confirm'), ['digest' => $done['result']['digest']])['status']);

        // 확정한 뒤에는 점수가 바뀌어도 금액은 그대로고, 누가 바뀌었는지만 알린다
        $this->praise(3);
        $later = $this->ok('GET', $this->at());
        $this->assertEquals($done['result'], $later['result']);
        $this->assertSame(['=이'], $later['changed']);
        $this->ok('PUT', "periods/{$this->period}", ['ids' => [2]]);
        $this->assertSame(['=이'], $this->ok('GET', $this->at())['changed']);

        $open = $this->ok('DELETE', $this->at('/confirm'));
        $this->assertNull($open['confirmed_at']);
        $this->assertSame([700000], array_column($open['result']['people'], 'final'));
        $this->assertSame(409, $this->call('DELETE', $this->at('/confirm'))['status']);
        $kinds = $this->pdo->query("SELECT kind FROM bpulse_lock_log WHERE kind LIKE 'bonus%' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['bonus_confirm', 'bonus_reopen'], $kinds);
    }

    public function test_cannot_confirm_over_the_budget(): void
    {
        $this->open();
        $got = $this->ok('PUT', $this->at(), ['total' => 1000000, 'people' => [$this->mine(2, ['amount' => 1000001])]] + bpulse_bonus_default());
        $res = $this->call('POST', $this->at('/confirm'), ['digest' => $got['result']['digest']]);
        $this->assertSame(409, $res['status']);
        $this->assertStringContainsString('총액보다', $res['data']['detail']);
    }

    public function test_bad_values_are_refused(): void
    {
        $this->open();
        $groups = bpulse_bonus_default()['groups'];
        $bad = [['total' => -1], ['total' => '1000'], ['total' => 1.5], ['total' => null], ['method' => 'rank'], ['method' => null], ['base' => 101], ['base' => 1.5], ['unit' => 1],
            ['unit' => 0], ['min' => 5], ['min' => 20000, 'max' => 10000], ['spread' => null], ['groups' => []], ['groups' => [$groups[1], $groups[0], $groups[2], $groups[3]]],
            ['groups' => [$groups[0], $groups[1], $groups[2], ['min' => 1, 'mult' => 0.1]]], ['groups' => [['min' => 80, 'mult' => 0.5]] + $groups], ['depts' => 'x'], ['depts' => [['name' => '', 'amount' => 1]]],
            ['depts' => [['name' => 'a', 'amount' => 1], ['name' => 'a', 'amount' => 1]]], ['people' => null], ['people' => [$this->mine(2, ['mult' => -1])]], ['people' => [$this->mine(2, ['mult' => null])]],
            ['people' => [$this->mine(2, ['amount' => '백만'])]], ['people' => [$this->mine(2, ['reason' => str_repeat('가', 501)])]], ['people' => [$this->mine(2, ['reason' => []])]]];
        foreach ($bad as $b) $this->assertSame(422, $this->call('PUT', $this->at(), $b + bpulse_bonus_default())['status'], json_encode($b, JSON_UNESCAPED_UNICODE));
        $this->assertFalse($this->ok('GET', $this->at())['saved']);
        $this->assertSame(404, $this->call('GET', 'periods/999/bonus')['status']);
        $this->assertSame(404, $this->call('PUT', 'periods/999/bonus', bpulse_bonus_default())['status']);
    }

    public function test_export_is_logged_and_safe_to_open(): void
    {
        $this->open();
        $this->assertSame(409, $this->call('POST', $this->at('/export'))['status']);
        $this->ok('PUT', $this->at(), ['total' => 1000000, 'people' => [$this->mine(2, ['reason' => "@SUM(1)\"\n다음"])]] + bpulse_bonus_default());
        $file = $this->ok('POST', $this->at('/export'));
        $this->assertSame('성과급_4_4분기_안.csv', $file['name']);
        $this->assertStringStartsWith("\u{FEFF}\"이름\"", $file['csv']);
        $this->assertStringContainsString("\"'=이\"", $file['csv']);
        $this->assertStringContainsString("\"'@SUM(1)\"\"\n다음\"", $file['csv']);
        $this->assertStringContainsString('"합계","","","","","","","","1000000"', $file['csv']);
        $this->assertSame('4/4분기 (안)', $this->pdo->query("SELECT detail FROM bpulse_lock_log WHERE kind = 'bonus_export'")->fetchColumn());
    }

    public function test_departments_are_saved_and_leave_the_joined_date_alone(): void
    {
        $this->open();
        $this->ok('PUT', 'candidates', ['joined' => [2 => '2026-01-02']]);
        $got = array_column($this->ok('PUT', 'candidates', ['depts' => [2 => ' 개발 ', 3 => null]]), null, 'id');
        $this->assertSame(['개발', '2026-01-02', null], [$got[2]['dept'], $got[2]['joined_on'], $got[3]['dept']]);
        $this->assertSame('개발', $this->ok('GET', $this->at())['result']['people'][0]['dept'] ?? $this->ok('GET', $this->at())['result']['people'][1]['dept']);
        $this->assertNull(array_column($this->ok('PUT', 'candidates', ['depts' => [2 => null]]), 'dept', 'id')[2]);
        foreach ([['depts' => [99 => 'x']], ['depts' => [2 => '  ']], ['depts' => [2 => str_repeat('가', 41)]], ['depts' => 'x']] as $b) $this->assertSame(422, $this->call('PUT', 'candidates', $b)['status']);
    }

    public function test_only_the_owner_and_never_in_a_share(): void
    {
        $this->open();
        $this->ok('PUT', $this->at(), ['total' => 7654321] + bpulse_bonus_default());
        $missing = $this->call('GET', 'nothing', [], 2);
        foreach ([['GET', ''], ['PUT', ''], ['POST', '/preview'], ['POST', '/confirm'], ['DELETE', '/confirm'], ['POST', '/export']] as [$m, $p]) $this->assertSame($missing, $this->call($m, $this->at($p), [], 2));
        $share = ['subjects' => [2], 'audience' => 'self', 'depth' => 'evidence', 'viewers' => [], 'show_reason' => true];
        $rows = $this->ok('POST', "periods/{$this->period}/shares/preview", $share)['rows'];
        $this->assertDoesNotMatchRegularExpression('/bonus|7654321|draft|final/', json_encode($rows));
    }

    public function test_deleting_the_evaluation_deletes_the_bonus(): void
    {
        $this->open();
        $this->ok('PUT', $this->at(), ['total' => 1] + bpulse_bonus_default());
        $seen = $this->ok('GET', "periods/{$this->period}/contents");
        $this->assertSame(1, $seen['bonus']);
        $this->ok('DELETE', "periods/{$this->period}", ['contents' => $seen]);
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM bpulse_bonus')->fetchColumn());
    }
}
