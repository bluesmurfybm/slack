<?php

namespace Csmspwcycle\Tests;

use Csmspwcycle\Tests\Support\TestCase;

require_once __DIR__ . '/Support/TestCase.php';

final class worker_test extends TestCase
{
    private function claim(int $limit = 8): array
    {
        return $this->call('POST', '/worker/claim', ['limit' => $limit])['data']['jobs'];
    }

    private function report(array $body): array
    {
        return $this->call('POST', '/worker/report', $body);
    }

    /** 실제 변경: 새 비밀번호를 미리 적어 두고, 확인 보고가 오면 school_access 에 쓰고 지운다 */
    public function test_변경_흐름(): void
    {
        $this->school(1, '가대');
        $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'both']);

        $jobs = $this->claim();
        $this->assertCount(2, $jobs);
        [$dev, $ops] = $jobs;
        $this->assertSame(['dev', 'ops'], [$dev['env'], $ops['env']]);     // 한 대학은 테스트 → 운영 순서
        $this->assertSame('change', $dev['mode']);
        $this->assertSame(['csmsdev'], $dev['ids']);
        $this->assertSame('devpw1', $dev['password']);
        $this->assertStringStartsWith('Csmsuni', $dev['new_password']);
        $this->assertFalse($dev['had_pending']);
        $this->assertSame('', $dev['rename_to']);
        $this->assertSame('csmsathena', $ops['rename_to']);
        $this->assertNotSame($dev['new_password'], $ops['new_password']);
        // 사이트에 넣기 전에 암호문으로 적혀 있다
        $pending = $this->item($dev['item_id'])['pending_pw'];
        $this->assertStringStartsWith('enc:v1:', $pending);
        $this->assertSame([], $this->claim());                              // 이미 가져간 줄

        // 테스트: 비밀번호만
        $this->assertTrue($this->report(['item_id' => $dev['item_id'], 'event' => 'password_changed', 'login_id' => 'csmsdev'])['data']['ok']);
        $acct = $this->account(10, 'dev');
        $this->assertSame($dev['new_password'], $acct['pw']);
        $this->assertStringStartsWith('enc:v1:', $acct['raw']);             // 표에는 암호문
        $this->assertSame('csmsdev', $acct['id']);
        $this->assertNull($this->item($dev['item_id'])['pending_pw']);
        $this->report(['item_id' => $dev['item_id'], 'event' => 'done', 'login_id' => 'csmsdev']);
        $this->assertSame('ok', $this->item($dev['item_id'])['status']);

        // 운영: 비밀번호 + 아이디 admin → csmsathena
        $this->report(['item_id' => $ops['item_id'], 'event' => 'password_changed', 'login_id' => 'admin']);
        $this->assertSame(['id' => 'admin', 'pw' => $ops['new_password']], array_slice($this->account(10, 'ops'), 0, 2));
        $this->report(['item_id' => $ops['item_id'], 'event' => 'username_changed', 'new_id' => 'csmsathena']);
        $this->assertSame('csmsathena', $this->account(10, 'ops')['id']);
        $this->report(['item_id' => $ops['item_id'], 'event' => 'done', 'login_id' => 'admin']);
        $it = $this->item($ops['item_id']);
        $this->assertSame(['ok', 'admin', 'csmsathena'], [$it['status'], $it['id_before'], $it['id_after']]);

        $run = $this->call('GET', '/runs')['data']['runs'][0];
        $this->assertSame(2, $run['done']);
        $this->assertNotSame('', $run['finished_at']);
        // 끝난 줄에는 더 보고할 수 없다
        $this->assertSame(409, $this->report(['item_id' => $ops['item_id'], 'event' => 'done'])['status']);
    }

    /** 아이디 칸이 빈 곳: 후보를 내려 주고, 로그인된 아이디로 채운다 */
    public function test_빈_아이디(): void
    {
        $this->school(1, '가대', ['dev_id' => '', 'ops_id' => '']);
        $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'both']);
        [$dev, $ops] = $this->claim();
        $this->assertSame(['csmsdev', 'admin', 'csmsathena'], $dev['ids']);
        $this->assertSame(['admin', 'csmsathena'], $ops['ids']);

        $this->report(['item_id' => $dev['item_id'], 'event' => 'password_changed', 'login_id' => 'admin']);
        $this->assertSame('admin', $this->account(10, 'dev')['id']);
    }

    /** 실패 보고: 사이트가 안 바뀐 것이 확실하면 새 비밀번호를 버리고, 모르면 남겨 다시 시도 때 같은 값을 쓴다 */
    public function test_실패와_재시도(): void
    {
        $this->school(1, '가대');
        $this->school(2, '나대');
        $run = $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'dev'])['data'];
        [$a, $b] = $this->claim();

        $this->report(['item_id' => $a['item_id'], 'event' => 'failed', 'code' => 'login_failed', 'detail' => '로그인하지 못했습니다', 'pw_state' => 'unchanged']);
        $this->report(['item_id' => $b['item_id'], 'event' => 'failed', 'code' => 'pw_unverified', 'detail' => '확인 실패', 'pw_state' => 'unknown', 'login_id' => 'csmsdev']);
        $ia = $this->item($a['item_id']);
        $ib = $this->item($b['item_id']);
        $this->assertSame(['fail', 'login_failed'], [$ia['status'], $ia['reason_code']]);
        $this->assertNull($ia['pending_pw']);
        $this->assertNotNull($ib['pending_pw']);
        $this->assertSame('devpw1', $this->account(10, 'dev')['pw']);       // EnvHub 는 그대로

        $this->call('POST', "/runs/{$run['id']}/retry", ['item_ids' => null]);
        $again = [];
        foreach ($this->claim() as $j) $again[$j['item_id']] = $j;
        $this->assertFalse($again[$a['item_id']]['had_pending']);
        $this->assertNotSame($a['new_password'], $again[$a['item_id']]['new_password']);
        $this->assertTrue($again[$b['item_id']]['had_pending']);
        $this->assertSame($b['new_password'], $again[$b['item_id']]['new_password']);   // 사이트에 들어갔을 수 있는 값을 잃지 않는다
    }

    /** 비밀번호는 끝났고 아이디 변경만 실패한 줄: 다시 시도하면 비밀번호는 건너뛴다 */
    public function test_아이디만_실패(): void
    {
        $this->school(1, '가대');
        $run = $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'ops'])['data'];
        [$ops] = $this->claim();
        $this->report(['item_id' => $ops['item_id'], 'event' => 'password_changed', 'login_id' => 'admin']);
        $this->report(['item_id' => $ops['item_id'], 'event' => 'failed', 'code' => 'id_exists', 'detail' => 'csmsathena 가 이미 있습니다', 'pw_state' => 'changed', 'login_id' => 'admin']);

        $it = $this->item($ops['item_id']);
        $this->assertSame(['fail', 'id_exists', '1'], [$it['status'], $it['reason_code'], (string)$it['pw_done']]);
        $this->assertStringStartsWith('비밀번호는 변경·저장됨', $it['reason']);
        $this->assertSame($ops['new_password'], $this->account(10, 'ops')['pw']);
        $this->assertSame('admin', $this->account(10, 'ops')['id']);

        $this->call('POST', "/runs/{$run['id']}/retry", ['item_ids' => [$ops['item_id']]]);
        [$again] = $this->claim();
        $this->assertTrue($again['pw_done']);
        $this->assertSame('', $again['new_password']);
        $this->assertSame($ops['new_password'], $again['password']);       // 지금 비밀번호 = 저장된 새 값
    }

    /** 사전 점검: 새 비밀번호를 만들지 않고 school_access 를 건드리지 않는다. 변경 가능한 곳만 실제 변경으로 */
    public function test_사전_점검(): void
    {
        $this->school(1, '가대');
        $this->school(2, '나대');
        $check = $this->call('POST', '/runs', ['kind' => 'check', 'env' => 'ops'])['data'];
        $before = $this->pdo->query("SELECT id, login_ops, login_ops_id FROM school_access ORDER BY id")->fetchAll();

        [$a, $b] = $this->claim();
        $this->assertSame('check', $a['mode']);
        $this->assertSame('', $a['new_password']);
        $this->assertNull($this->item($a['item_id'])['pending_pw']);
        $this->assertSame(409, $this->report(['item_id' => $a['item_id'], 'event' => 'password_changed', 'login_id' => 'admin'])['status']);

        $this->report(['item_id' => $a['item_id'], 'event' => 'done', 'login_id' => 'admin', 'plan_id' => 'csmsathena', 'note' => '비밀번호 + 아이디 admin → csmsathena']);
        $this->report(['item_id' => $b['item_id'], 'event' => 'failed', 'code' => 'extra_confirm', 'detail' => '추가 확인 화면', 'pw_state' => 'unchanged']);
        $this->assertSame($before, $this->pdo->query("SELECT id, login_ops, login_ops_id FROM school_access ORDER BY id")->fetchAll());
        $it = $this->item($a['item_id']);
        $this->assertSame(['ok', 'admin', 'csmsathena'], [$it['status'], $it['id_before'], $it['id_after']]);

        $real = $this->call('POST', '/runs', ['from_check' => $check['id']]);
        $this->assertSame(201, $real['status']);
        $this->assertSame('manual', $real['data']['kind']);
        $this->assertSame(1, $real['data']['target']);                      // 변경 가능했던 가대만
        $jobs = $this->claim();
        $this->assertCount(1, $jobs);
        $this->assertSame('가대', $jobs[0]['school']);
        $this->assertSame('change', $jobs[0]['mode']);
    }

    /** 가져간 채 오래 멈춘 줄은 작업기 중단으로 돌리고 새 비밀번호는 남긴다 */
    public function test_작업기_중단(): void
    {
        $this->school(1, '가대');
        $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'dev']);
        [$job] = $this->claim();

        $this->call('POST', '/worker/poll', ['host' => 'pc'], $this->ctx('2026-11-27 10:20:00'));
        $this->assertSame('running', $this->item($job['item_id'])['status']);
        $this->call('POST', '/worker/poll', ['host' => 'pc'], $this->ctx('2026-11-27 10:31:00'));
        $it = $this->item($job['item_id']);
        $this->assertSame(['fail', 'worker_lost'], [$it['status'], $it['reason_code']]);
        $this->assertNotNull($it['pending_pw']);
    }

    /** 같은 계정을 두 줄에 적어 둔 대학: 저장할 때 두 줄을 같이 고친다 */
    public function test_같은_계정_두줄(): void
    {
        $this->school(1, '가대');
        $this->pdo->prepare("INSERT INTO school_access (id, school_id, login_dev_id, login_dev) VALUES (11, 1, 'csmsdev', ?)")->execute([access_enc('devpw1')]);
        $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'dev']);
        $jobs = $this->claim();
        $this->assertCount(1, $jobs);
        $this->report(['item_id' => $jobs[0]['item_id'], 'event' => 'password_changed', 'login_id' => 'csmsdev']);
        $this->assertSame($jobs[0]['new_password'], $this->account(10, 'dev')['pw']);
        $this->assertSame($jobs[0]['new_password'], $this->account(11, 'dev')['pw']);
    }
}
