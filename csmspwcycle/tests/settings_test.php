<?php

namespace Csmspwcycle\Tests;

use Csmspwcycle\Tests\Support\TestCase;

require_once __DIR__ . '/Support/TestCase.php';

final class settings_test extends TestCase
{
    /** pwc_add_months: 다음 달에 그 날짜가 없으면 말일 */
    public function test_개월_더하기(): void
    {
        $this->assertSame('2027-02-27 10:00:00', pwc_add_months('2026-11-27 10:00:00', 3));
        $this->assertSame('2027-02-28 09:00:00', pwc_add_months('2026-11-30 09:00:00', 3));
        $this->assertSame('2026-12-31 00:00:00', pwc_add_months('2026-10-31 00:00:00', 2));
    }

    /** 기본은 꺼짐·3개월. 켜면 다음 실행일이 한 주기 뒤로 잡힌다(켜자마자 돌지 않는다) */
    public function test_설정(): void
    {
        $s = $this->call('GET', '/settings')['data'];
        $this->assertFalse($s['enabled']);
        $this->assertSame(3, $s['interval_months']);
        $this->assertSame('', $s['next_run_at']);
        $this->assertFalse($s['worker']['alive']);

        $s = $this->call('PUT', '/settings', ['enabled' => true])['data'];
        $this->assertTrue($s['enabled']);
        $this->assertSame('2027-02-27 10:00:00', $s['next_run_at']);

        $s = $this->call('PUT', '/settings', ['interval_months' => 6, 'next_run_at' => '2027-01-15'])['data'];
        $this->assertSame(6, $s['interval_months']);
        $this->assertSame('2027-01-15 09:00:00', $s['next_run_at']);

        $this->assertSame(422, $this->call('PUT', '/settings', ['interval_months' => 0])['status']);
        $this->assertSame(422, $this->call('PUT', '/settings', ['interval_months' => 99])['status']);
    }

    /** poll: 작업기 접속을 적고, 주기가 됐을 때만 자동 회차를 만들고 다음 실행일을 민다 */
    public function test_자동_회차(): void
    {
        $this->school(1, '가대');
        $this->school(2, '나대');
        $this->pdo->exec("INSERT INTO csmspwcycle_exclude (school_id, reason) VALUES (2, '제외')");
        $this->call('PUT', '/settings', ['enabled' => true, 'next_run_at' => '2026-12-01 09:00:00']);

        $poll = $this->call('POST', '/worker/poll', ['host' => 'office-pc'])['data'];
        $this->assertNull($poll['created_run']);                             // 아직 주기 전
        $s = $this->call('GET', '/settings')['data'];
        $this->assertTrue($s['worker']['alive']);
        $this->assertSame('office-pc', $s['worker']['host']);

        // 작업기가 며칠 꺼져 있다가 뜬 경우 — 바로 만들고, 다음 실행일은 원래 예정일 기준
        $late = $this->ctx('2026-12-05 08:00:00');
        $poll = $this->call('POST', '/worker/poll', ['host' => 'office-pc'], $late)['data'];
        $this->assertNotNull($poll['created_run']);
        $this->assertSame(2, $poll['pending']);                              // 가대 테스트·운영
        $run = $this->call('GET', '/runs', [], $late)['data'];
        $this->assertSame('auto', $run['runs'][0]['kind']);
        $this->assertSame('2026-12-05 자동', $run['runs'][0]['title']);
        $this->assertSame(2, $run['runs'][0]['counts']['excluded']);
        $this->assertSame('2027-03-01 09:00:00', $run['settings']['next_run_at']);

        // 같은 주기에 다시 만들지 않는다
        $this->assertNull($this->call('POST', '/worker/poll', [], $late)['data']['created_run']);
    }

    /** 꺼져 있으면 주기가 지나도 만들지 않는다. 실제 변경 회차가 돌고 있으면 겹쳐 만들지 않는다 */
    public function test_자동_안함(): void
    {
        $this->school(1, '가대');
        $this->call('PUT', '/settings', ['enabled' => false, 'next_run_at' => '2026-11-01 09:00:00']);
        $this->assertNull($this->call('POST', '/worker/poll')['data']['created_run']);

        $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'dev']);
        $this->call('PUT', '/settings', ['enabled' => true]);
        $this->assertNull($this->call('POST', '/worker/poll')['data']['created_run']);
        $this->assertSame('2026-11-01 09:00:00', $this->call('GET', '/settings')['data']['next_run_at']);
    }

    /** 작업기가 오래 조용하면 응답 없음 */
    public function test_작업기_상태(): void
    {
        $this->call('POST', '/worker/poll', ['host' => 'pc']);
        $this->assertTrue($this->call('GET', '/settings', [], $this->ctx('2026-11-27 10:04:00'))['data']['worker']['alive']);
        $this->assertFalse($this->call('GET', '/settings', [], $this->ctx('2026-11-27 10:06:00'))['data']['worker']['alive']);
    }

    /** 변경 제외 대학: 통째로 바꾸고, 대학 목록에 표시된다 */
    public function test_제외_대학(): void
    {
        $this->school(1, '가대', ['ver' => '3.9']);
        $this->school(2, '나대', ['dev' => '']);
        $this->school(3, '다대', ['active' => 0]);

        $res = $this->call('PUT', '/exclude', ['excluded' => [['school_id' => 1, 'reason' => '고객 요청'], ['school_id' => 2, 'reason' => '']]]);
        $this->assertSame(200, $res['status']);
        $this->call('PUT', '/exclude', ['excluded' => [['school_id' => 1, 'reason' => '고객 요청(재확인)']]]);

        $list = $this->call('GET', '/schools')['data']['schools'];
        $this->assertCount(2, $list);                                        // 사용 안 함은 없다
        $this->assertSame(['school_id' => 1, 'name' => '가대', 'ver' => '3.9', 'dev' => true, 'ops' => true, 'excluded' => true, 'reason' => '고객 요청(재확인)'], $list[0]);
        $this->assertFalse($list[1]['excluded']);
        $this->assertFalse($list[1]['dev']);
        $this->assertSame(422, $this->call('PUT', '/exclude', [])['status']);
    }

    /** pwc_exclude_seed: 손으로 돌리던 도구의 제외 규칙을 한 번만 넣는다 */
    public function test_제외_초기값(): void
    {
        $this->school(1, 'K-MOOC 강좌');
        $this->school(2, '가대');
        pwc_exclude_seed($this->ctx());
        $this->assertSame([1], array_keys(pwc_exclude_map($this->pdo)));

        $this->pdo->exec("DELETE FROM csmspwcycle_exclude");
        pwc_exclude_seed($this->ctx());                                      // 지운 것을 다시 넣지 않는다
        $this->assertSame([], pwc_exclude_map($this->pdo));
    }
}
