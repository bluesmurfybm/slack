<?php

namespace Csmspwcycle\Tests;

use Csmspwcycle\Tests\Support\TestCase;

require_once __DIR__ . '/Support/TestCase.php';

final class run_test extends TestCase
{
    private function rowOf(array $detail, int $schoolId): array
    {
        foreach ($detail['rows'] as $r) {
            if ($r['school_id'] === $schoolId) return $r;
        }
        $this->fail("대학 {$schoolId} 행이 없습니다");
    }

    /** pwc_make_password: Csms + 이름 3자 + 무작위 12자, 대·소·숫자 1자 이상, 특수문자 2자 이상 */
    public function test_비밀번호_규칙(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $pw = pwc_make_password('gcu');
            $this->assertSame(19, strlen($pw));
            $this->assertStringStartsWith('Csmsgcu', $pw);
            $tail = substr($pw, 7);
            $this->assertMatchesRegularExpression('/[A-Z]/', $tail);
            $this->assertMatchesRegularExpression('/[a-z]/', $tail);
            $this->assertMatchesRegularExpression('/[0-9]/', $tail);
            $this->assertGreaterThanOrEqual(2, strlen(preg_replace('/[^!@#%^*]/', '', $tail)));
            $this->assertDoesNotMatchRegularExpression('/[IlO01]/', $tail);
        }
    }

    /** pwc_name_part: 저장소 프로젝트명의 앞 영문 3자, 저장소가 없으면 사이트 주소에서 */
    public function test_이름_부분(): void
    {
        $this->assertSame('gcu', pwc_name_part('svn://svn.example.co.kr/gcucyber_cm3/trunk', 'https://dev.x.ac.kr'));
        $this->assertSame('knu', pwc_name_part('https://git.example.co.kr/lxp/knu_lxp.git', ''));
        $this->assertSame('dev', pwc_name_part('', 'https://dev.x.ac.kr/login.php'));
        $this->assertSame('lms', pwc_name_part('', ''));
    }

    /** pwc_run_create: 테스트·운영 줄을 만들고, 제외·주소 없음·같은 주소·비밀번호 없음을 가른다 */
    public function test_회차_생성(): void
    {
        $this->school(1, '가대');
        $this->school(2, '나대', ['dev' => '']);                                   // 테스트 주소 없음
        $this->school(3, '다대', ['dev' => 'http://lms3.example.ac.kr/login']);    // 테스트 = 운영
        $this->school(4, '라대', ['ops_pw' => '']);                                // 운영 비밀번호 없음
        $this->school(5, '마대');
        $this->school(6, '바대', ['active' => 0]);
        $this->pdo->exec("INSERT INTO csmspwcycle_exclude (school_id, reason) VALUES (5, '고객 요청')");

        $res = $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'both', 'school_ids' => null]);
        $this->assertSame(201, $res['status']);
        $run = $res['data'];
        $this->assertSame('manual', $run['kind']);
        $this->assertSame(5, $run['counts']['wait']);       // 가 2, 나 운영, 다 운영, 라 테스트
        $this->assertSame(1, $run['counts']['fail']);       // 라 운영: 비밀번호 없음
        $this->assertSame(2, $run['counts']['na']);         // 나 테스트, 다 테스트
        $this->assertSame(2, $run['counts']['excluded']);   // 마 테스트·운영
        $this->assertSame(6, $run['target']);

        $detail = $this->call('GET', "/runs/{$run['id']}")['data'];
        $this->assertCount(5, $detail['rows']);             // 사용 안 함(바대)은 없다
        $this->assertSame('na', $this->rowOf($detail, 2)['dev']['status']);
        $this->assertSame('운영과 같은 사이트', $this->rowOf($detail, 3)['dev']['items'][0]['reason']);
        $this->assertSame('no_password', $this->rowOf($detail, 4)['ops']['items'][0]['reason_code']);
        $this->assertSame('excluded', $this->rowOf($detail, 5)['ops']['status']);
        $this->assertSame('고객 요청', $this->rowOf($detail, 5)['ops']['items'][0]['reason']);
    }

    /** pwc_run_detail: 회차 뒤에 추가한 대학, 고르지 않은 대학은 대상 없음(none) */
    public function test_대상_없음(): void
    {
        $this->school(1, '가대');
        $this->school(2, '나대');
        $run = $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'dev', 'school_ids' => [1]])['data'];
        $this->school(3, '신규대');

        $detail = $this->call('GET', "/runs/{$run['id']}")['data'];
        $this->assertSame('wait', $this->rowOf($detail, 1)['dev']['status']);
        $this->assertSame('none', $this->rowOf($detail, 1)['ops']['status']);   // 테스트만 돌린 회차
        foreach ([2, 3] as $sid) {
            $row = $this->rowOf($detail, $sid);
            $this->assertSame('none', $row['dev']['status']);
            $this->assertSame('none', $row['ops']['status']);
            $this->assertSame([], $row['dev']['items']);
        }
        $this->assertSame(1, $detail['target']);
    }

    /** pwc_run_create: 같은 계정을 두 줄에 적어 둔 대학은 한 번만, 비밀번호가 여러 줄이면 실패로 */
    public function test_접속정보_여러줄(): void
    {
        $this->school(1, '가대');
        $this->pdo->prepare("INSERT INTO school_access (id, school_id, login_dev_id, login_dev, login_ops_id, login_ops) VALUES (11, 1, 'csmsdev', ?, 'admin', ?)")
            ->execute([access_enc('devpw1'), access_enc("a\nb")]);

        $run = $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'both'])['data'];
        $detail = $this->call('GET', "/runs/{$run['id']}")['data'];
        $row = $this->rowOf($detail, 1);
        $this->assertCount(1, $row['dev']['items']);            // 두 줄이 같은 계정
        $this->assertCount(2, $row['ops']['items']);
        $this->assertSame('fail', $row['ops']['status']);       // 나쁜 쪽이 보인다
        $this->assertSame('multi_account', $row['ops']['items'][1]['reason_code']);
    }

    /** pwc_run_retry / pwc_run_cancel / pwc_run_delete */
    public function test_재시도_취소_삭제(): void
    {
        $this->school(1, '가대');
        $this->school(2, '나대');
        $run = $this->call('POST', '/runs', ['kind' => 'check', 'env' => 'dev'])['data'];
        $id = $run['id'];

        $res = $this->call('POST', "/runs/{$id}/cancel")['data'];
        $this->assertSame(2, $res['canceled']);
        $this->assertSame(2, $res['counts']['fail']);
        $this->assertNotSame('', $res['finished_at']);

        $items = $this->pdo->query("SELECT id FROM csmspwcycle_items WHERE run_id = {$id} ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        $res = $this->call('POST', "/runs/{$id}/retry", ['item_ids' => [(int)$items[0]]])['data'];
        $this->assertSame(1, $res['retried']);
        $this->assertSame(1, $res['counts']['wait']);
        $this->assertSame('', $res['finished_at']);
        $this->assertSame(1, (int)$this->item((int)$items[0])['attempt']);

        $this->assertSame(409, $this->call('DELETE', "/runs/{$id}")['status']);     // 대기 줄이 있다
        $this->call('POST', "/runs/{$id}/cancel");
        $this->assertSame(200, $this->call('DELETE', "/runs/{$id}")['status']);
        $this->assertSame(404, $this->call('GET', "/runs/{$id}")['status']);

        // 실제 변경 회차도 끝났으면 지울 수 있다
        $real = $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'dev'])['data'];
        $this->call('POST', "/runs/{$real['id']}/cancel");
        $this->assertSame(200, $this->call('DELETE', "/runs/{$real['id']}")['status']);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM csmspwcycle_items WHERE run_id = {$real['id']}")->fetchColumn());
    }

    /** 저장 안 된 새 비밀번호가 남은 회차는 지우지 못한다 — 보관은 된다 */
    public function test_삭제_막기(): void
    {
        $this->school(1, '가대');
        $run = $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'dev'])['data'];
        $id = $run['id'];
        $this->call('POST', "/runs/{$id}/cancel");
        $this->pdo->prepare("UPDATE csmspwcycle_items SET pending_pw = ? WHERE run_id = ?")->execute([access_enc('NewPw!1'), $id]);

        $res = $this->call('DELETE', "/runs/{$id}");
        $this->assertSame(409, $res['status']);
        $this->assertSame(200, $this->call('GET', "/runs/{$id}")['status']);
        $this->assertSame(200, $this->call('POST', "/runs/{$id}/archive")['status']);
    }

    /** pwc_run_archive — 보관·보관 해제, 진행 중이면 409 */
    public function test_보관(): void
    {
        $this->school(1, '가대');
        $run = $this->call('POST', '/runs', ['kind' => 'manual', 'env' => 'dev'])['data'];
        $id = $run['id'];
        $this->assertSame('', $run['archived_at']);
        $this->assertSame(409, $this->call('POST', "/runs/{$id}/archive")['status']);   // 대기 줄이 있다

        $this->call('POST', "/runs/{$id}/cancel");
        $res = $this->call('POST', "/runs/{$id}/archive")['data'];
        $this->assertSame(self::NOW, $res['archived_at']);
        $this->assertSame('사용자', $res['archived_by']);

        // 목록에는 그대로 있고(보관함) 결과도 읽힌다
        $runs = $this->call('GET', '/runs')['data']['runs'];
        $this->assertSame(self::NOW, $runs[0]['archived_at']);
        $this->assertCount(1, $this->call('GET', "/runs/{$id}")['data']['rows']);

        $res = $this->call('POST', "/runs/{$id}/archive", ['on' => false])['data'];
        $this->assertSame('', $res['archived_at']);
        $this->assertSame('', $res['archived_by']);
    }

    /** 로그인 없이는 401 */
    public function test_로그인_필요(): void
    {
        $ctx = $this->ctx();
        $ctx['identity'] = null;
        $this->assertSame(401, $this->call('GET', '/runs', [], $ctx)['status']);
        $this->assertSame(401, $this->call('POST', '/worker/claim', [], $ctx)['status']);
    }
}
