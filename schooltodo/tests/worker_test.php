<?php

namespace Schooltodo\Tests;

use Schooltodo\Tests\Support\TestCase;

require_once __DIR__ . '/Support/TestCase.php';

final class worker_test extends TestCase
{
    /** schooltodo_worker_enqueue: on.sheets, on.status 에 맞는 변경의 일감 저장 */
    public function test_enqueue_on_status(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title) VALUES (10, 'sec2'), (11, 'jQuery')");
        $this->pdo->exec("INSERT INTO schooltodo_cells (sheet_id, school_id, status, note) VALUES (10, 1, '개발반영', '메모')");
        $config = ['workers' => [['name' => 'report', 'script' => 'report.py', 'on' => ['sheets' => ['sec2'], 'status' => '운영반영']]]] + $this->config;

        schooltodo_handle(
            ['config' => $config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10', 'cells'], 'body' => ['items' => [['school_id' => 1, 'status' => '운영반영']]], 'query' => []]
        );

        $jobs = $this->pdo->query("SELECT worker, sheet_id, school_id, old_status, old_note, status, note, changed_by, state, attempts FROM schooltodo_worker_jobs")->fetchAll();
        $this->assertSame([[
            'worker' => 'report', 'sheet_id' => 10, 'school_id' => 1, 'old_status' => '개발반영', 'old_note' => '메모',
            'status' => '운영반영', 'note' => '메모', 'changed_by' => '사용자', 'state' => 'pending', 'attempts' => 0,
        ]], $jobs);
    }

    /** schooltodo_worker_enqueue: on.status 가 아닌 status 제외 */
    public function test_enqueue_다른_status_제외(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title) VALUES (10, 'sec2')");
        $config = ['workers' => [['name' => 'report', 'script' => 'report.py', 'on' => ['sheets' => ['sec2'], 'status' => '운영반영']]]] + $this->config;

        schooltodo_handle(
            ['config' => $config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10', 'cells'], 'body' => ['items' => [['school_id' => 1, 'status' => '개발반영']]], 'query' => []]
        );

        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_worker_jobs")->fetchColumn());
    }

    /** schooltodo_worker_enqueue: 이미 on.status 인 칸의 note 변경 제외 */
    public function test_enqueue_같은_status_제외(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title) VALUES (10, 'sec2')");
        $this->pdo->exec("INSERT INTO schooltodo_cells (sheet_id, school_id, status, note) VALUES (10, 1, '운영반영', '')");
        $config = ['workers' => [['name' => 'report', 'script' => 'report.py', 'on' => ['sheets' => ['sec2'], 'status' => '운영반영']]]] + $this->config;

        schooltodo_handle(
            ['config' => $config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10', 'cells'], 'body' => ['items' => [['school_id' => 1, 'note' => '메모']]], 'query' => []]
        );

        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_worker_jobs")->fetchColumn());
    }

    /** schooltodo_worker_enqueue: on.sheets 밖 sheet 제외 */
    public function test_enqueue_다른_sheet_제외(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title) VALUES (11, 'jQuery')");
        $config = ['workers' => [['name' => 'report', 'script' => 'report.py', 'on' => ['sheets' => ['sec2'], 'status' => '운영반영']]]] + $this->config;

        schooltodo_handle(
            ['config' => $config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '11', 'cells'], 'body' => ['items' => [['school_id' => 1, 'status' => '운영반영']]], 'query' => []]
        );

        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_worker_jobs")->fetchColumn());
    }

    /** schooltodo_worker_enqueue: on.status 없는 워커의 note 변경 일감 저장 */
    public function test_enqueue_on_status_없으면_note_변경도(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title) VALUES (10, 'sec2')");
        $config = ['workers' => [['name' => 'mirror', 'script' => 'mirror.py', 'on' => ['sheets' => ['sec2']]]]] + $this->config;

        schooltodo_handle(
            ['config' => $config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10', 'cells'], 'body' => ['items' => [['school_id' => 1, 'note' => '메모']]], 'query' => []]
        );

        $this->assertSame([['worker' => 'mirror', 'old_note' => '', 'note' => '메모']], $this->pdo->query("SELECT worker, old_note, note FROM schooltodo_worker_jobs")->fetchAll());
    }

    /** schooltodo_worker_enqueue: 값이 같은 요청 제외 */
    public function test_enqueue_같은_값_제외(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title) VALUES (10, 'sec2')");
        $this->pdo->exec("INSERT INTO schooltodo_cells (sheet_id, school_id, status, note) VALUES (10, 1, '진행중', '메모')");
        $config = ['workers' => [['name' => 'mirror', 'script' => 'mirror.py', 'on' => ['sheets' => ['sec2']]]]] + $this->config;

        schooltodo_handle(
            ['config' => $config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10', 'cells'], 'body' => ['items' => [['school_id' => 1, 'status' => '진행중', 'note' => '메모']]], 'query' => []]
        );

        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_worker_jobs")->fetchColumn());
    }

    /** schooltodo_worker_enqueue: 워커 identity 가 바꾼 변경은 그 워커 제외 */
    public function test_enqueue_자기_변경_제외(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title) VALUES (10, 'sec2')");
        $config = ['key' => 'k1', 'workers' => [
            ['name' => 'mirror', 'script' => 'mirror.py', 'on' => ['sheets' => ['sec2']]],
            ['name' => 'report', 'script' => 'report.py', 'on' => ['sheets' => ['sec2']]],
        ]] + $this->config;

        $res = schooltodo_handle(
            ['config' => $config, 'pdo' => $this->pdo, 'identity' => schooltodo_worker_identity('k1', schooltodo_worker_token('k1', 'mirror', 2000), 1000)],
            ['method' => 'PUT', 'seg' => ['sheets', '10', 'cells'], 'body' => ['items' => [['school_id' => 1, 'note' => '기록함']]], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame('worker:mirror', $res['data']['rows'][0]['updated_by']);
        $this->assertSame([['worker' => 'report', 'changed_by' => 'worker:mirror']], $this->pdo->query("SELECT worker, changed_by FROM schooltodo_worker_jobs")->fetchAll());
    }

    /** schooltodo_worker_identity: 유효한 token 의 identity */
    public function test_identity(): void
    {
        $identity = schooltodo_worker_identity('k1', schooltodo_worker_token('k1', 'mirror', 2000), 2000);

        $this->assertSame(['id' => 0, 'email' => '', 'name' => 'worker:mirror', 'color' => '', 'admin' => true], $identity);
    }

    /** schooltodo_worker_identity: expires 지난 token 거절 */
    public function test_identity_만료(): void
    {
        $this->assertNull(schooltodo_worker_identity('k1', schooltodo_worker_token('k1', 'mirror', 2000), 2001));
    }

    /** schooltodo_worker_identity: 다른 key 로 만든 token 거절 */
    public function test_identity_다른_key(): void
    {
        $this->assertNull(schooltodo_worker_identity('k1', schooltodo_worker_token('k2', 'mirror', 2000), 1000));
    }

    /** schooltodo_worker_identity: name 을 바꿔 넣은 token 거절 */
    public function test_identity_name_변조(): void
    {
        $token = str_replace(bin2hex('mirror'), bin2hex('report'), schooltodo_worker_token('k1', 'mirror', 2000));

        $this->assertNull(schooltodo_worker_identity('k1', $token, 1000));
    }

    /** schooltodo_worker_identity: key 가 빈 설정에서 거절 */
    public function test_identity_key_없음(): void
    {
        $this->assertNull(schooltodo_worker_identity('', schooltodo_worker_token('', 'mirror', 2000), 1000));
    }

    /** schooltodo_worker_identity: 워커 token 이 아닌 값 거절 */
    public function test_identity_다른_형식(): void
    {
        $this->assertNull(schooltodo_worker_identity('k1', 'iwk_' . str_repeat('a', 64), 1000));
    }

    /** schooltodo_workers_tick: change 일감의 입력과 done 저장 */
    public function test_tick_change(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, dev, ops, active) VALUES (1, '가대', '3.5', 'https://dev.ga.ac.kr', 'https://lms.ga.ac.kr', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title) VALUES (10, 'sec2')");
        $this->pdo->exec("INSERT INTO schooltodo_worker_jobs (id, worker, sheet_id, school_id, old_status, old_note, status, note, changed_by, created_at)
                          VALUES (1, 'report', 10, 1, '개발반영', '', '운영반영', '반영', '사용자', '2026-12-07 10:00:00')");
        $config = ['key' => 'k1', 'api_url' => 'https://iworks.test/schooltodo/api.php', 'workers' => [
            ['name' => 'report', 'script' => 'report.py', 'on' => ['sheets' => ['sec2'], 'status' => '운영반영']],
        ]] + $this->config;
        $calls = [];

        $counts = schooltodo_workers_tick(
            ['config' => $config, 'pdo' => $this->pdo],
            function ($worker, $input) use (&$calls) {
                $calls[] = [$worker['script'], $input];
            },
            '2026-12-07 10:01:00'
        );

        $this->assertSame(['done' => 1, 'pending' => 0, 'failed' => 0], $counts);
        $this->assertSame([['report.py', [
            'trigger' => 'change',
            'change' => [
                'sheet_id' => 10,
                'sheet' => 'sec2',
                'school' => ['school_id' => 1, 'name' => '가대', 'ver' => '3.5', 'dev' => 'https://dev.ga.ac.kr', 'ops' => 'https://lms.ga.ac.kr'],
                'old_status' => '개발반영', 'old_note' => '', 'status' => '운영반영', 'note' => '반영', 'by' => '사용자', 'at' => '2026-12-07 10:00:00',
            ],
            'api' => [
                'url' => 'https://iworks.test/schooltodo/api.php',
                'token' => schooltodo_worker_token('k1', 'report', strtotime('2026-12-07 10:01:00') + 150),
            ],
        ]]], $calls);
        $this->assertSame([['state' => 'done', 'attempts' => 1, 'error' => '', 'ran_at' => '2026-12-07 10:01:00']], $this->pdo->query("SELECT state, attempts, error, ran_at FROM schooltodo_worker_jobs")->fetchAll());
    }

    /** schooltodo_workers_tick: 실패한 일감의 error 저장과 재시도 */
    public function test_tick_실패_재시도(): void
    {
        $this->pdo->exec("INSERT INTO schooltodo_worker_jobs (id, worker, created_at) VALUES (1, 'requests', '2026-12-07 10:00:00')");
        $config = ['workers' => [['name' => 'requests', 'script' => 'requests.py', 'every_minutes' => 10]]] + $this->config;

        $counts = schooltodo_workers_tick(
            ['config' => $config, 'pdo' => $this->pdo],
            fn($worker, $input) => throw new \RuntimeException('종료코드 1: 시트를 읽지 못했습니다'),
            '2026-12-07 10:01:00'
        );

        $this->assertSame(['done' => 0, 'pending' => 1, 'failed' => 0], $counts);
        $this->assertSame([['state' => 'pending', 'attempts' => 1, 'error' => '종료코드 1: 시트를 읽지 못했습니다']], $this->pdo->query("SELECT state, attempts, error FROM schooltodo_worker_jobs")->fetchAll());
    }

    /** schooltodo_workers_tick: attempts 가 SCHOOLTODO_WORKER_ATTEMPTS_MAX 에 닿으면 failed */
    public function test_tick_실패_한도(): void
    {
        $this->pdo->exec("INSERT INTO schooltodo_worker_jobs (id, worker, created_at, attempts) VALUES (1, 'requests', '2026-12-07 10:00:00', 4)");
        $config = ['workers' => [['name' => 'requests', 'script' => 'requests.py', 'every_minutes' => 10]]] + $this->config;

        $counts = schooltodo_workers_tick(
            ['config' => $config, 'pdo' => $this->pdo],
            fn($worker, $input) => throw new \RuntimeException('종료코드 1'),
            '2026-12-07 10:01:00'
        );

        $this->assertSame(['done' => 0, 'pending' => 0, 'failed' => 1], $counts);
        $this->assertSame([['state' => 'failed', 'attempts' => 5]], $this->pdo->query("SELECT state, attempts FROM schooltodo_worker_jobs")->fetchAll());
    }

    /** schooltodo_workers_tick: workers 에 없는 worker 의 일감 실패 */
    public function test_tick_없는_worker(): void
    {
        $this->pdo->exec("INSERT INTO schooltodo_worker_jobs (id, worker, created_at) VALUES (1, 'gone', '2026-12-07 10:00:00')");

        $counts = schooltodo_workers_tick(
            ['config' => $this->config, 'pdo' => $this->pdo],
            fn($worker, $input) => null,
            '2026-12-07 10:01:00'
        );

        $this->assertSame(['done' => 0, 'pending' => 1, 'failed' => 0], $counts);
        $this->assertSame('없는 워커입니다 (gone)', $this->pdo->query("SELECT error FROM schooltodo_worker_jobs")->fetchColumn());
    }

    /** schooltodo_workers_schedule: every_minutes 가 지난 워커의 schedule 일감 실행 */
    public function test_tick_schedule(): void
    {
        $this->pdo->exec("INSERT INTO schooltodo_worker_jobs (id, worker, created_at, state) VALUES (1, 'requests', '2026-12-07 09:50:00', 'done')");
        $config = ['workers' => [['name' => 'requests', 'script' => 'requests.py', 'every_minutes' => 10]]] + $this->config;
        $inputs = [];

        $counts = schooltodo_workers_tick(
            ['config' => $config, 'pdo' => $this->pdo],
            function ($worker, $input) use (&$inputs) {
                $inputs[] = $input['trigger'];
            },
            '2026-12-07 10:00:00'
        );

        $this->assertSame(['done' => 1, 'pending' => 0, 'failed' => 0], $counts);
        $this->assertSame(['schedule'], $inputs);
        $this->assertSame(['2026-12-07 09:50:00', '2026-12-07 10:00:00'], $this->pdo->query("SELECT created_at FROM schooltodo_worker_jobs ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** schooltodo_workers_schedule: every_minutes 가 지나지 않은 워커 제외 */
    public function test_tick_schedule_아직(): void
    {
        $this->pdo->exec("INSERT INTO schooltodo_worker_jobs (id, worker, created_at, state) VALUES (1, 'requests', '2026-12-07 09:51:00', 'done')");
        $config = ['workers' => [['name' => 'requests', 'script' => 'requests.py', 'every_minutes' => 10]]] + $this->config;

        $counts = schooltodo_workers_tick(
            ['config' => $config, 'pdo' => $this->pdo],
            fn($worker, $input) => null,
            '2026-12-07 10:00:00'
        );

        $this->assertSame(['done' => 0, 'pending' => 0, 'failed' => 0], $counts);
        $this->assertSame(1, (int)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_worker_jobs")->fetchColumn());
    }

    /** schooltodo_workers_tick: SCHOOLTODO_WORKER_KEEP_DAYS 지난 done 일감 삭제 */
    public function test_tick_오래된_done_삭제(): void
    {
        $this->pdo->exec("INSERT INTO schooltodo_worker_jobs (id, worker, sheet_id, created_at, state) VALUES
            (1, 'report', 10, '2026-11-07 09:59:59', 'done'), (2, 'report', 10, '2026-11-07 10:00:00', 'done'), (3, 'report', 10, '2026-11-01 10:00:00', 'failed')");

        schooltodo_workers_tick(
            ['config' => $this->config, 'pdo' => $this->pdo],
            fn($worker, $input) => null,
            '2026-12-07 10:00:00'
        );

        $this->assertSame([2, 3], $this->pdo->query("SELECT id FROM schooltodo_worker_jobs ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** schooltodo_workers_load: workers.json 의 script 파일 존재 */
    public function test_workers_json(): void
    {
        $dir = __DIR__ . '/../workers';

        $workers = schooltodo_workers_load($dir . '/workers.json');

        $this->assertSame([], array_values(array_filter($workers, fn($w) => !is_file($dir . '/' . $w['script']))));
    }
}
