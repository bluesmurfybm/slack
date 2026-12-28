<?php

namespace Bluecluster\Tests;

use Bluecluster\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/Support/TestCase.php';
require_once __DIR__ . '/../lib/files.php';
require_once __DIR__ . '/../lib/pages.php';

final class page_test extends TestCase
{
    /** @var string 테스트마다 새로 만드는 files_dir */
    private $filesDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->filesDir = sys_get_temp_dir() . '/bcl_page_test_' . bin2hex(random_bytes(4));
        mkdir($this->filesDir . '/job-1', 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->filesDir . '/job-1/*') ?: [] as $file) unlink($file);
        @rmdir($this->filesDir . '/job-1');
        @rmdir($this->filesDir);
        @unlink(sys_get_temp_dir() . '/bcl_page_outside.txt');
        parent::tearDown();
    }

    /** bcl_page_submit: title 없으면 오류, 작업 만들지 않음 */
    public function test_submit_title_없음()
    {
        $result = bcl_page_submit($this->pdo, 'a@bluesoft.co.kr', ['title' => '  ', 'repos' => "repo-a\n", 'instructions' => '지시']);

        $this->assertNull($result['job_key']);
        $this->assertSame(['제목을 입력하세요.'], $result['errors']);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_page_submit: repos 가 빈 줄뿐이면 repos [] 로 저장(지시만 있는 작업) */
    public function test_submit_repos_비어있음()
    {
        $result = bcl_page_submit($this->pdo, 'a@bluesoft.co.kr', ['title' => '제목', 'repos' => " \r\n\n  ", 'instructions' => '지시']);

        $this->assertSame([], $result['errors']);
        $this->assertSame([], bcl_job_get($this->pdo, $result['job_key'])['repos']);
    }

    /** bcl_page_submit: repos 입력 자체가 없어도 repos [] 로 저장 */
    public function test_submit_repos_입력_없음()
    {
        $result = bcl_page_submit($this->pdo, 'a@bluesoft.co.kr', ['title' => '제목', 'instructions' => '지시']);

        $this->assertSame([], $result['errors']);
        $this->assertSame([], bcl_job_get($this->pdo, $result['job_key'])['repos']);
    }

    /** bcl_page_submit: instructions 없으면 오류 */
    public function test_submit_instructions_없음()
    {
        $result = bcl_page_submit($this->pdo, 'a@bluesoft.co.kr', ['title' => '제목', 'repos' => 'repo-a', 'instructions' => '']);

        $this->assertNull($result['job_key']);
        $this->assertSame(['지시를 입력하세요.'], $result['errors']);
    }

    /** bcl_page_submit: 모두 없으면 오류 3개 */
    public function test_submit_입력_없음()
    {
        $result = bcl_page_submit($this->pdo, 'a@bluesoft.co.kr', []);

        $this->assertNull($result['job_key']);
        $this->assertSame(['제목을 입력하세요.', '지시를 입력하세요.'], $result['errors']);
    }

    /** bcl_page_submit: 정상이면 repos 를 줄 단위로 나눠 공백·빈 줄 없이 submitter 와 함께 저장 */
    public function test_submit_정상()
    {
        $result = bcl_page_submit($this->pdo, 'ljy@bluesoft.co.kr', [
            'title' => ' 출석부 수정 ',
            'repos' => "lms-a\r\n\n  lms-b  \n",
            'instructions' => '결석 표시를 고친다',
        ]);

        $this->assertSame([], $result['errors']);
        $job = bcl_job_get($this->pdo, $result['job_key']);
        $this->assertSame('출석부 수정', $job['title']);
        $this->assertSame('ljy@bluesoft.co.kr', $job['submitter']);
        $this->assertSame(['lms-a', 'lms-b'], $job['repos']);
        $this->assertSame('결석 표시를 고친다', $job['instructions']);
    }

    /** bcl_page_submit: model·effort 저장 */
    public function test_submit_model_effort()
    {
        $result = bcl_page_submit($this->pdo, 'a@bluesoft.co.kr', ['title' => '제목', 'instructions' => '지시', 'model' => 'opus', 'effort' => 'xhigh']);

        $this->assertSame([], $result['errors']);
        $job = bcl_job_get($this->pdo, $result['job_key']);
        $this->assertSame(['opus', 'xhigh'], [$job['model'], $job['effort']]);
    }

    /** bcl_page_submit: model·effort 입력이 없으면 auto */
    public function test_submit_model_effort_입력_없음()
    {
        $result = bcl_page_submit($this->pdo, 'a@bluesoft.co.kr', ['title' => '제목', 'instructions' => '지시']);

        $job = bcl_job_get($this->pdo, $result['job_key']);
        $this->assertSame(['auto', 'auto'], [$job['model'], $job['effort']]);
    }

    /** bcl_page_submit: model 이 목록에 없으면 오류, 작업 만들지 않음 */
    public function test_submit_model_값_오류()
    {
        $result = bcl_page_submit($this->pdo, 'a@bluesoft.co.kr', ['title' => '제목', 'instructions' => '지시', 'model' => 'gpt', 'effort' => 'medium']);

        $this->assertNull($result['job_key']);
        $this->assertSame(['모델을 목록에서 고르세요.'], $result['errors']);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_page_submit: effort 가 목록에 없으면 오류, 작업 만들지 않음 */
    public function test_submit_effort_값_오류()
    {
        $result = bcl_page_submit($this->pdo, 'a@bluesoft.co.kr', ['title' => '제목', 'instructions' => '지시', 'model' => 'sonnet', 'effort' => 'huge']);

        $this->assertNull($result['job_key']);
        $this->assertSame(['추론 깊이를 목록에서 고르세요.'], $result['errors']);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_page_lowered: model_used·effort_used 가 목표와 같으면 false */
    public function test_lowered_목표와_같음()
    {
        $this->assertFalse(bcl_page_lowered(['model' => 'opus', 'effort' => 'high'], ['model_used' => 'opus', 'effort_used' => 'high']));
    }

    /** bcl_page_lowered: 목표가 auto 면 false */
    public function test_lowered_auto()
    {
        $this->assertFalse(bcl_page_lowered(['model' => 'auto', 'effort' => 'auto'], ['model_used' => 'opus', 'effort_used' => 'high']));
    }

    /** bcl_page_piece_target: auto 인 축만 태스크의 값 */
    public function test_page_piece_target()
    {
        $piece = ['model' => 'opus', 'effort' => 'high'];

        $this->assertSame(['model' => 'opus', 'effort' => 'high'], bcl_page_piece_target(['model' => 'auto', 'effort' => 'auto'], $piece));
        $this->assertSame(['model' => 'sonnet', 'effort' => 'high'], bcl_page_piece_target(['model' => 'sonnet', 'effort' => 'auto'], $piece));
        $this->assertSame(['model' => 'opus', 'effort' => 'low'], bcl_page_piece_target(['model' => 'auto', 'effort' => 'low'], $piece));
        $this->assertSame(['model' => 'auto', 'effort' => 'auto'], bcl_page_piece_target(['model' => 'auto', 'effort' => 'auto'], ['model' => null, 'effort' => null]));
    }

    /** bcl_page_lowered: model_used 가 목표보다 낮으면 true */
    public function test_lowered_model_낮음()
    {
        $this->assertTrue(bcl_page_lowered(['model' => 'fable', 'effort' => 'high'], ['model_used' => 'opus', 'effort_used' => 'high']));
    }

    /** bcl_page_lowered: effort_used 가 목표보다 낮으면 true */
    public function test_lowered_effort_낮음()
    {
        $this->assertTrue(bcl_page_lowered(['model' => 'sonnet', 'effort' => 'max'], ['model_used' => 'sonnet', 'effort_used' => 'high']));
    }

    /** bcl_page_lowered: model_used·effort_used 가 null(기록 없음)이면 false */
    public function test_lowered_기록_없음()
    {
        $this->assertFalse(bcl_page_lowered(['model' => 'fable', 'effort' => 'max'], ['model_used' => null, 'effort_used' => null]));
    }

    /** bcl_page_jobs: state open 은 open 작업만 */
    public function test_jobs_open_탭()
    {
        $open = bcl_job_create($this->pdo, '열림', 'a@bluesoft.co.kr', ['r'], '지시');
        $done = bcl_job_create($this->pdo, '끝남', 'a@bluesoft.co.kr', ['r'], '지시');
        $this->pdo->prepare("UPDATE bcl_jobs SET state = 'done', finished_at = 1700000500 WHERE job_key = ?")->execute([$done]);

        $jobs = bcl_page_jobs($this->pdo, 'open');

        $this->assertSame([$open], array_column($jobs, 'job_id'));
    }

    /** bcl_page_jobs: closed 는 done·failed 작업, created_at·finished_at 포함 */
    public function test_jobs_closed_탭()
    {
        bcl_job_create($this->pdo, '열림', 'a@bluesoft.co.kr', ['r'], '지시');
        $done = bcl_job_create($this->pdo, '끝남', 'a@bluesoft.co.kr', ['r'], '지시');
        $failed = bcl_job_create($this->pdo, '실패', 'a@bluesoft.co.kr', ['r'], '지시');
        $this->pdo->prepare("UPDATE bcl_jobs SET state = 'done', finished_at = 1700000500 WHERE job_key = ?")->execute([$done]);
        $this->pdo->prepare("UPDATE bcl_jobs SET state = 'failed', finished_at = 1700000600 WHERE job_key = ?")->execute([$failed]);

        $jobs = bcl_page_jobs($this->pdo, 'closed');

        $this->assertSame([$failed, $done], array_column($jobs, 'job_id'));
        $this->assertSame([1700000600, 1700000500], array_column($jobs, 'finished_at'));
        $this->assertGreaterThan(0, $jobs[0]['created_at']);
    }

    /**
     * 목록 탭 입력값과 그 탭.
     * @return array[]
     */
    public static function tab_values()
    {
        return [
            'closed' => ['closed', 'closed'],
            '옛 값 done' => ['done', 'closed'],
            'open' => ['open', 'open'],
            '모르는 값' => ['all', 'open'],
            '대문자' => ['Closed', 'open'],
            'null' => [null, 'open'],
        ];
    }

    /** bcl_page_tab: closed·done 은 closed, 나머지는 open */
    #[DataProvider('tab_values')]
    public function test_page_tab_closed($raw, $tab)
    {
        $this->assertSame($tab, bcl_page_tab($raw));
    }

    public static function attempt_tab_values()
    {
        return [
            'live' => ['live', 'live'],
            'result' => ['result', 'result'],
            'chat' => ['chat', 'chat'],
            'remote' => ['remote', 'remote'],
            'patch' => ['patch', 'patch'],
            '모르는 값' => ['log', 'result'],
            '대문자' => ['Chat', 'result'],
            '배열' => [['chat'], 'result'],
            'null' => [null, 'result'],
        ];
    }

    /** bcl_page_attempt_tab: running 이고 tab 이 없으면 live */
    public function test_page_attempt_tab_running()
    {
        $this->assertSame('live', bcl_page_attempt_tab(null, true));
    }

    /** bcl_page_attempt_tab: running 이어도 고른 tab 은 그대로 */
    public function test_page_attempt_tab_running_고른_탭()
    {
        $this->assertSame('patch', bcl_page_attempt_tab('patch', true));
    }

    /** bcl_page_live: from 뒤쪽 text 와 next, running */
    public function test_page_live_이어_받기()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['r'], '지시');
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = '{$key}'");
        $this->pdo->exec("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, token_user, status, started)
            SELECT id, 1, 'pc-1', 'acc', 'a@bluesoft.co.kr', 'running', 1700000000 FROM bcl_pieces WHERE piece_key = 'p1'");
        $this->pdo->exec("UPDATE bcl_jobs SET job_key = 'job-1' WHERE job_key = '{$key}'");
        $attempt_id = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();
        file_put_contents($this->filesDir . '/job-1/p1-1.live.txt', "첫 줄\n둘째 줄\n");

        $live = bcl_page_live($this->pdo, $attempt_id, strlen("첫 줄\n"), $this->filesDir);

        $this->assertSame(['text' => "둘째 줄\n", 'next' => strlen("첫 줄\n둘째 줄\n"), 'running' => true], $live);
    }

    /** bcl_page_live: 파일이 없으면 빈 text, next 0 */
    public function test_page_live_파일_없음()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['r'], '지시');
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = '{$key}'");
        $this->pdo->exec("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, token_user, status, started, ended)
            SELECT id, 1, 'pc-1', 'acc', 'a@bluesoft.co.kr', 'done', 1700000000, 1700000100 FROM bcl_pieces WHERE piece_key = 'p1'");
        $attempt_id = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();

        $live = bcl_page_live($this->pdo, $attempt_id, 0, $this->filesDir);

        $this->assertSame(['text' => '', 'next' => 0, 'running' => false], $live);
    }

    /** bcl_page_live: from 이 파일보다 크면 끝에서부터 */
    public function test_page_live_from_넘침()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['r'], '지시');
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = '{$key}'");
        $this->pdo->exec("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, token_user, status, started)
            SELECT id, 1, 'pc-1', 'acc', 'a@bluesoft.co.kr', 'running', 1700000000 FROM bcl_pieces WHERE piece_key = 'p1'");
        $this->pdo->exec("UPDATE bcl_jobs SET job_key = 'job-1' WHERE job_key = '{$key}'");
        $attempt_id = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();
        file_put_contents($this->filesDir . '/job-1/p1-1.live.txt', "abc\n");

        $live = bcl_page_live($this->pdo, $attempt_id, 999, $this->filesDir);

        $this->assertSame(['text' => '', 'next' => 4, 'running' => true], $live);
    }

    /** bcl_page_running_attempts: status 가 running 이고 attempt_id 가 있는 시도만 */
    public function test_page_running_attempts()
    {
        $job = ['pieces' => [
            ['piece_id' => 'p1', 'attempts' => [
                ['status' => 'lost', 'attempt_id' => 1, 'node_id' => 'pc-1'],
                ['status' => 'running', 'attempt_id' => 2, 'node_id' => 'pc-2'],
            ]],
            ['piece_id' => 'p2', 'attempts' => [['status' => 'running', 'attempt_id' => null, 'node_id' => 'pc-3']]],
            ['piece_id' => 'p3', 'attempts' => []],
        ]];

        $this->assertSame([['piece_id' => 'p1', 'node_id' => 'pc-2', 'attempt_id' => 2]], bcl_page_running_attempts($job));
    }

    /**
     * bcl_page_duration: from 부터 to 까지를 초, 분 초, 시간 분으로
     * @dataProvider durations
     */
    public function test_page_duration($from, $to, $expected)
    {
        $this->assertSame($expected, bcl_page_duration($from, $to));
    }

    public static function durations()
    {
        return [
            'from 없음' => [null, 1000, '-'],
            '초' => [1000, 1059, '59초'],
            '분 초' => [1000, 1000 + 3599, '59분 59초'],
            '시간 분' => [1000, 1000 + 3600 + 125, '1시간 2분'],
            'to 가 앞섬' => [1000, 990, '0초'],
        ];
    }

    /** bcl_page_md_src: 줄 처음의 [제목] 을 #### 제목 줄로, 같은 줄 내용은 다음 줄로 */
    public function test_page_md_src_제목()
    {
        $md = bcl_page_md_src("[목표] 확인한다.\n[범위 - 하는 것]\n- 대상: 전부");

        $this->assertSame("#### 목표\n확인한다.\n#### 범위 - 하는 것\n- 대상: 전부", $md);
    }

    /** bcl_page_md_src: 줄 가운데의 [값] 과 제목 없는 글은 그대로 */
    public function test_page_md_src_그대로()
    {
        $md = bcl_page_md_src("목표: 표를 만든다.\n- 값은 [확인불가] 로 적는다");

        $this->assertSame("목표: 표를 만든다.\n- 값은 [확인불가] 로 적는다", $md);
    }

    /** bcl_page_md_src: 줄 처음의 [글](주소) 링크는 그대로 */
    public function test_page_md_src_링크()
    {
        $md = bcl_page_md_src("[보고서](https://example.com/r)\n[검증] 끝");

        $this->assertSame("[보고서](https://example.com/r)\n#### 검증\n끝", $md);
    }

    /** bcl_page_job_sig: 시도 status 가 바뀌면 값이 달라짐 */
    public function test_page_job_sig_시도_상태()
    {
        $running = ['state' => 'open', 'leader' => 'pc-1', 'pieces' => [['piece_id' => 'p1', 'state' => 'running', 'ok' => null, 'attempts' => [['status' => 'running']]]]];
        $done = ['state' => 'open', 'leader' => 'pc-1', 'pieces' => [['piece_id' => 'p1', 'state' => 'done', 'ok' => true, 'attempts' => [['status' => 'done']]]]];

        $this->assertNotSame(bcl_page_job_sig($running), bcl_page_job_sig($done));
    }

    /** bcl_page_job_sig: 같은 상태면 같은 값 */
    public function test_page_job_sig_같은_상태()
    {
        $job = ['state' => 'open', 'leader' => 'pc-1', 'pieces' => [['piece_id' => 'p1', 'state' => 'running', 'ok' => null, 'attempts' => [['status' => 'running']]]]];

        $this->assertSame(bcl_page_job_sig($job), bcl_page_job_sig($job + ['title' => '바뀐 제목']));
    }

    /** bcl_page_live: 없는 attempt_id 는 null */
    public function test_page_live_없는_시도()
    {
        $this->assertNull(bcl_page_live($this->pdo, 12345, 0, $this->filesDir));
    }

    /** bcl_page_attempt_tab: result·chat·remote·patch 는 그대로, 나머지는 result */
    #[DataProvider('attempt_tab_values')]
    public function test_page_attempt_tab($raw, $tab)
    {
        $this->assertSame($tab, bcl_page_attempt_tab($raw));
    }

    /** bcl_page_job_state_label: open 진행 중, done 완료, failed 실패, 모르는 값 그대로 */
    public function test_job_state_label()
    {
        $this->assertSame('진행 중', bcl_page_job_state_label('open'));
        $this->assertSame('완료', bcl_page_job_state_label('done'));
        $this->assertSame('실패', bcl_page_job_state_label('failed'));
        $this->assertSame('other', bcl_page_job_state_label('other'));
    }

    /** bcl_page_job: 시도에 attempt_id·token_user·내려받을 수 있는 files 포함 */
    public function test_job_시도_정보()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['r'], '지시');
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = '{$key}'");
        $result = $this->filesDir . '/job-1/p1-1.result.txt';
        file_put_contents($result, '결과');
        $this->pdo->prepare("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, token_user, status, started, result_path, patch_path)
            SELECT id, 1, 'pc-1', 'acc', 'owner@bluesoft.co.kr', 'done', 1700000000, ?, ? FROM bcl_pieces WHERE piece_key = 'p1'")
            ->execute([$result, $this->filesDir . '/job-1/없는파일.patch']);

        $job = bcl_page_job($this->pdo, $key, $this->filesDir);

        $attempt = $job['pieces'][0]['attempts'][0];
        $this->assertSame('owner@bluesoft.co.kr', $attempt['token_user']);
        $this->assertGreaterThan(0, $attempt['attempt_id']);
        $this->assertSame(['result'], $attempt['files']);
        $this->assertGreaterThan(0, $job['created_at']);
    }

    /** bcl_page_job: 시도 여러 건의 files 가 시도마다 존재하는 files_dir 안 파일만 */
    public function test_job_시도_여러_건_files()
    {
        $dir = $this->filesDir . '/job-1';
        $outside = sys_get_temp_dir() . '/bcl_page_outside.txt';
        file_put_contents($outside, '비밀');
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['r'], '지시');
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = '{$key}'");
        $insert = $this->pdo->prepare("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started, result_path, patch_path, log_path)
            SELECT id, ?, 'pc-1', 'acc', 'done', 1700000000, ?, ?, ? FROM bcl_pieces WHERE piece_key = 'p1'");
        file_put_contents("{$dir}/p1-1.result.txt", 'x');
        file_put_contents("{$dir}/p1-1.patch", 'x');
        file_put_contents("{$dir}/p1-2.log.json", 'x');
        $insert->execute([1, "{$dir}/p1-1.result.txt", "{$dir}/p1-1.patch", null]);
        $insert->execute([2, null, $outside, "{$dir}/p1-2.log.json"]);
        $insert->execute([3, "{$dir}/../../bcl_page_outside.txt", "{$dir}/없음.patch", null]);

        $job = bcl_page_job($this->pdo, $key, $this->filesDir);

        $attempts = $job['pieces'][0]['attempts'];
        $this->assertSame(['result', 'patch'], $attempts[0]['files']);
        $this->assertSame(['log'], $attempts[1]['files']);
        $this->assertSame([], $attempts[2]['files']);
    }

    /** bcl_page_job_merge: extra·times 에 시도·작업이 없어도 빈 값으로 만들어짐 */
    public function test_job_merge_extra_없음()
    {
        $job = [
            'job_id' => 'job-9',
            'pieces' => [['piece_id' => 'p1', 'attempts' => [['attempt_no' => 1]]]],
        ];

        $merged = bcl_page_job_merge($job, [], [], $this->filesDir);

        $attempt = $merged['pieces'][0]['attempts'][0];
        $this->assertNull($attempt['attempt_id']);
        $this->assertSame('', $attempt['token_user']);
        $this->assertSame([], $attempt['files']);
        $this->assertNull($merged['created_at']);
        $this->assertNull($merged['finished_at']);
    }

    /** bcl_page_job: 없는 job_key 는 null */
    public function test_job_없는_키()
    {
        $this->assertNull(bcl_page_job($this->pdo, 'job-999999', $this->filesDir));
    }

    /** bcl_page_redactions: null, 빈 객체, 빈 배열은 마스킹 없음 / 종류별 횟수 */
    public function test_redactions_세_모양()
    {
        $this->assertSame('마스킹 없음', bcl_page_redactions(null));
        $this->assertSame('마스킹 없음', bcl_page_redactions(new \stdClass()));
        $this->assertSame('마스킹 없음', bcl_page_redactions([]));
        $this->assertSame('secret_assign 2, email 1', bcl_page_redactions(['secret_assign' => 2, 'email' => 1]));
    }

    /** bcl_page_status_label: 시도·태스크 상태 한글 */
    public function test_status_label()
    {
        $this->assertSame('대기', bcl_page_status_label('pending'));
        $this->assertSame('실행 중', bcl_page_status_label('running'));
        $this->assertSame('완료', bcl_page_status_label('done'));
        $this->assertSame('주인 중지', bcl_page_status_label('stopped_by_owner'));
        $this->assertSame('유실', bcl_page_status_label('lost'));
        $this->assertSame('other', bcl_page_status_label('other'));
    }

    /** bcl_page_api_log: ref bluecluster:<job_id> 인 기록만 최신 먼저, created_at·method·path·scope·result */
    public function test_page_api_log_이_작업만()
    {
        portal_api_temp_token_log($this->pdo, ['ref' => 'bluecluster:job-1', 'user_id' => 900, 'scope' => 'me', 'result' => 'ok'], 'GET', '/api/me.php', '10.0.0.1', 1700000000);
        portal_api_temp_token_log($this->pdo, ['ref' => 'bluecluster:job-10', 'user_id' => 900, 'scope' => 'me', 'result' => 'ok'], 'GET', '/api/me.php', '10.0.0.1', 1700000001);
        portal_api_temp_token_log($this->pdo, ['ref' => 'bluecluster:job-1', 'user_id' => 900, 'scope' => '', 'result' => 'scope'], 'POST', '/bluecluster/api.php?p=/jobs', '10.0.0.1', 1700000002);
        portal_api_temp_token_log($this->pdo, ['ref' => 'bluecluster:job-2', 'user_id' => 900, 'scope' => 'me', 'result' => 'expired'], 'GET', '/api/me.php', '10.0.0.1', 1700000003);

        $rows = bcl_page_api_log($this->pdo, 'job-1');

        $this->assertSame([
            ['created_at' => portal_bot_datetime(1700000002), 'method' => 'POST', 'path' => '/bluecluster/api.php?p=/jobs', 'scope' => '', 'result' => 'scope'],
            ['created_at' => portal_bot_datetime(1700000000), 'method' => 'GET', 'path' => '/api/me.php', 'scope' => 'me', 'result' => 'ok'],
        ], $rows);
    }

    /** bcl_page_api_log: 최근 200줄까지만 */
    public function test_page_api_log_200줄()
    {
        for ($i = 1; $i <= 201; $i++) {
            portal_api_temp_token_log($this->pdo, ['ref' => 'bluecluster:job-1', 'user_id' => 900, 'scope' => 'me', 'result' => 'ok'], 'GET', '/api/me.php?n=' . $i, '10.0.0.1', 1700000000 + $i);
        }

        $rows = bcl_page_api_log($this->pdo, 'job-1');

        $this->assertCount(200, $rows);
        $this->assertSame('/api/me.php?n=201', $rows[0]['path']);
        $this->assertSame('/api/me.php?n=2', $rows[199]['path']);
    }

    /** bcl_page_api_log: path 에 든 iwk_ 토큰은 iwk_*** 로 가림 */
    public function test_page_api_log_토큰_가림()
    {
        $token = 'iwk_' . str_repeat('ab', 32);
        portal_api_temp_token_log($this->pdo, ['ref' => 'bluecluster:job-1', 'user_id' => 900, 'scope' => 'me', 'result' => 'ok'], 'GET', '/api/me.php?t=' . $token . '&x=1', '10.0.0.1', 1700000000);

        $rows = bcl_page_api_log($this->pdo, 'job-1');

        $this->assertSame('/api/me.php?t=iwk_***&x=1', $rows[0]['path']);
    }

    /** bcl_page_api_result_label: 봇 API 기록 결과 한글 */
    public function test_page_api_result_label()
    {
        $this->assertSame('허용', bcl_page_api_result_label('ok'));
        $this->assertSame('묶음 없음', bcl_page_api_result_label('scope'));
        $this->assertSame('만료', bcl_page_api_result_label('expired'));
        $this->assertSame('other', bcl_page_api_result_label('other'));
    }

    /**
     * 봇 API 기록을 보는 사람과 볼 수 있는지.
     * @return array[]
     */
    public static function api_log_viewers()
    {
        return [
            '등록한 사람' => ['a@bluesoft.co.kr', false, true],
            '대소문자만 다른 등록한 사람' => ['A@Bluesoft.co.kr', false, true],
            '관리자' => ['admin@bluesoft.co.kr', true, true],
            '다른 사람' => ['b@bluesoft.co.kr', false, false],
        ];
    }

    /** bcl_page_api_log_visible: 등록한 사람(이메일 대소문자 무시)과 관리자만, 끝난 작업도 같음 */
    #[DataProvider('api_log_viewers')]
    public function test_page_api_log_visible($email, $is_admin, $expected)
    {
        $this->assertSame($expected, bcl_page_api_log_visible(['state' => 'open', 'submitter' => 'a@bluesoft.co.kr'], $email, $is_admin));
        $this->assertSame($expected, bcl_page_api_log_visible(['state' => 'done', 'submitter' => 'a@bluesoft.co.kr'], $email, $is_admin));
    }

    /** bcl_page_time: unix 를 Asia/Seoul Y-m-d H:i:s 로, null 은 - */
    public function test_time()
    {
        $this->assertSame('2023-11-15 07:13:20', bcl_page_time(1700000000));
        $this->assertSame('-', bcl_page_time(null));
    }

    /**
     * 지난 초와 그 표기.
     * @return array<string, array{0: int|null, 1: string}>
     */
    public static function ago_values()
    {
        return [
            '미래' => [1700000000 + 30, '방금'],
            '59초' => [1700000000 - 59, '방금'],
            '60초' => [1700000000 - 60, '1분 전'],
            '59분' => [1700000000 - 3599, '59분 전'],
            '1시간' => [1700000000 - 3600, '1시간 전'],
            '23시간' => [1700000000 - 86399, '23시간 전'],
            '1일' => [1700000000 - 86400, '1일 전'],
            '3일' => [1700000000 - 86400 * 3 - 5, '3일 전'],
            'null' => [null, '-'],
        ];
    }

    /**
     * 사용률과 그 부하 단계.
     * @return array<string, array{0: int, 1: string}>
     */
    public static function load_level_values()
    {
        return [
            '0' => [0, 'lo'],
            '59' => [59, 'lo'],
            '60' => [60, 'mid'],
            '84' => [84, 'mid'],
            '85' => [85, 'hi'],
            '100' => [100, 'hi'],
        ];
    }

    /** bcl_page_load_level: used 값마다 lo·mid·hi */
    #[DataProvider('load_level_values')]
    public function test_page_load_level($used, $expected)
    {
        $this->assertSame($expected, bcl_page_load_level($used));
    }

    /** bcl_page_ago: 지난 시간을 방금·분·시간·일 전으로, null 은 - */
    #[DataProvider('ago_values')]
    public function test_page_ago($ts, $expected)
    {
        $this->assertSame($expected, bcl_page_ago($ts, 1700000000));
    }

    /**
     * 태스크 목록과 상태별 개수.
     * @return array<string, array{0: array{state: string, ok: bool|null}, 1: array{total: int, succeeded: int, failed: int, running: int}}>
     */
    public static function piece_progress_values()
    {
        return [
            'pending' => [['state' => 'pending', 'ok' => null], ['total' => 1, 'succeeded' => 0, 'failed' => 0, 'running' => 0]],
            'running' => [['state' => 'running', 'ok' => null], ['total' => 1, 'succeeded' => 0, 'failed' => 0, 'running' => 1]],
            'done ok true' => [['state' => 'done', 'ok' => true], ['total' => 1, 'succeeded' => 1, 'failed' => 0, 'running' => 0]],
            'done ok false' => [['state' => 'done', 'ok' => false], ['total' => 1, 'succeeded' => 0, 'failed' => 1, 'running' => 0]],
            'done ok null' => [['state' => 'done', 'ok' => null], ['total' => 1, 'succeeded' => 1, 'failed' => 0, 'running' => 0]],
        ];
    }

    /** bcl_page_piece_progress: state·ok 값마다 succeeded·failed·running 수 */
    #[DataProvider('piece_progress_values')]
    public function test_page_piece_progress($piece, $expected)
    {
        $this->assertSame($expected, bcl_page_piece_progress([$piece]));
    }

    /** bcl_page_piece_progress: 여러 태스크를 합친 total */
    public function test_page_piece_progress_여러_태스크()
    {
        $pieces = [
            ['state' => 'done', 'ok' => true],
            ['state' => 'done', 'ok' => false],
            ['state' => 'running', 'ok' => null],
            ['state' => 'pending', 'ok' => null],
        ];

        $this->assertSame(['total' => 4, 'succeeded' => 1, 'failed' => 1, 'running' => 1], bcl_page_piece_progress($pieces));
    }

    /** bcl_page_piece_progress: removed 태스크는 total 에서 뺌 */
    public function test_page_piece_progress_removed()
    {
        $pieces = [['state' => 'done', 'ok' => true], ['state' => 'removed', 'ok' => null], ['state' => 'removed', 'ok' => false]];

        $this->assertSame(['total' => 1, 'succeeded' => 1, 'failed' => 0, 'running' => 0], bcl_page_piece_progress($pieces));
    }

    /** bcl_page_job_graph: removed 태스크는 그래프에 없음 */
    public function test_page_job_graph_removed()
    {
        $piece = ['repo' => '', 'desc' => 'd', 'after' => [], 'state' => 'pending', 'ok' => null, 'attempts' => []];

        $graph = bcl_page_job_graph(['state' => 'open', 'pieces' => [
            ['piece_id' => 'a'] + $piece, ['piece_id' => 'b', 'state' => 'removed'] + $piece, ['piece_id' => 'c'] + $piece,
        ]], sys_get_temp_dir());

        $this->assertSame(['a', 'c'], array_column($graph['pieces'], 'id'));
    }

    /** bcl_page_download_path: files_dir 안의 result·patch·log 경로를 돌려줌 */
    public function test_download_kind_세_가지()
    {
        $dir = $this->filesDir . '/job-1';
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-1', '제목', 'a@bluesoft.co.kr', '[\"r\"]', '지시', 1700000000)");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = 'job-1'");
        $this->pdo->prepare("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started, result_path, patch_path, log_path)
            SELECT id, 1, 'pc-1', 'acc', 'done', 1700000000, ?, ?, ? FROM bcl_pieces WHERE piece_key = 'p1'")
            ->execute(["{$dir}/p1-1.result.txt", "{$dir}/p1-1.patch", "{$dir}/p1-1.log.json"]);
        $attemptId = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();
        foreach (['p1-1.result.txt', 'p1-1.patch', 'p1-1.log.json'] as $name) file_put_contents("{$dir}/{$name}", 'x');

        $this->assertSame(realpath("{$dir}/p1-1.result.txt"), bcl_page_download_path($this->pdo, $attemptId, 'result', $this->filesDir));
        $this->assertSame(realpath("{$dir}/p1-1.patch"), bcl_page_download_path($this->pdo, $attemptId, 'patch', $this->filesDir));
        $this->assertSame(realpath("{$dir}/p1-1.log.json"), bcl_page_download_path($this->pdo, $attemptId, 'log', $this->filesDir));
    }

    /** bcl_page_download_path: 알 수 없는 kind 는 null */
    public function test_download_알_수_없는_kind()
    {
        $dir = $this->filesDir . '/job-1';
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-1', '제목', 'a@bluesoft.co.kr', '[\"r\"]', '지시', 1700000000)");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = 'job-1'");
        $this->pdo->prepare("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started, result_path)
            SELECT id, 1, 'pc-1', 'acc', 'done', 1700000000, ? FROM bcl_pieces WHERE piece_key = 'p1'")
            ->execute(["{$dir}/p1-1.result.txt"]);
        $attemptId = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();
        file_put_contents("{$dir}/p1-1.result.txt", 'x');

        $this->assertNull(bcl_page_download_path($this->pdo, $attemptId, 'result_path', $this->filesDir));
        $this->assertNull(bcl_page_download_path($this->pdo, $attemptId, '', $this->filesDir));
    }

    /** bcl_page_download_path: 없는 attempt 와 저장 경로 없음은 null */
    public function test_download_없는_시도_없는_경로()
    {
        $dir = $this->filesDir . '/job-1';
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-1', '제목', 'a@bluesoft.co.kr', '[\"r\"]', '지시', 1700000000)");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = 'job-1'");
        $this->pdo->prepare("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started, result_path)
            SELECT id, 1, 'pc-1', 'acc', 'done', 1700000000, ? FROM bcl_pieces WHERE piece_key = 'p1'")
            ->execute(["{$dir}/p1-1.result.txt"]);
        $attemptId = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();
        file_put_contents("{$dir}/p1-1.result.txt", 'x');

        $this->assertNull(bcl_page_download_path($this->pdo, 999999, 'result', $this->filesDir));
        $this->assertNull(bcl_page_download_path($this->pdo, $attemptId, 'patch', $this->filesDir));
    }

    /** bcl_page_download_path: 파일이 없으면 null */
    public function test_download_파일_없음()
    {
        $dir = $this->filesDir . '/job-1';
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-1', '제목', 'a@bluesoft.co.kr', '[\"r\"]', '지시', 1700000000)");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = 'job-1'");
        $this->pdo->prepare("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started, result_path)
            SELECT id, 1, 'pc-1', 'acc', 'done', 1700000000, ? FROM bcl_pieces WHERE piece_key = 'p1'")
            ->execute(["{$dir}/없음.txt"]);
        $attemptId = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();

        $this->assertNull(bcl_page_download_path($this->pdo, $attemptId, 'result', $this->filesDir));
    }

    /** bcl_page_download_path: files_dir 밖을 가리키는 ../ 경로와 절대 경로는 null */
    public function testDownloadRejectsPathOutsideFilesDir()
    {
        $dir = $this->filesDir . '/job-1';
        $outside = sys_get_temp_dir() . '/bcl_page_outside.txt';
        file_put_contents($outside, '비밀');
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-1', '제목', 'a@bluesoft.co.kr', '[\"r\"]', '지시', 1700000000)");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = 'job-1'");
        $this->pdo->prepare("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started, result_path, patch_path, log_path)
            SELECT id, 1, 'pc-1', 'acc', 'done', 1700000000, ?, ?, ? FROM bcl_pieces WHERE piece_key = 'p1'")
            ->execute(["{$dir}/../../bcl_page_outside.txt", $outside, "{$dir}/../../../../etc/hostname"]);
        $attemptId = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();

        $this->assertNull(bcl_page_download_path($this->pdo, $attemptId, 'result', $this->filesDir));
        $this->assertNull(bcl_page_download_path($this->pdo, $attemptId, 'patch', $this->filesDir));
        $this->assertNull(bcl_page_download_path($this->pdo, $attemptId, 'log', $this->filesDir));
    }

    /** bcl_page_download_path: files_dir 이름으로 시작하는 형제 폴더는 null */
    public function test_download_형제_폴더()
    {
        $sibling = $this->filesDir . '-evil';
        mkdir($sibling);
        file_put_contents($sibling . '/x.txt', 'x');
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-1', '제목', 'a@bluesoft.co.kr', '[\"r\"]', '지시', 1700000000)");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = 'job-1'");
        $this->pdo->prepare("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started, result_path)
            SELECT id, 1, 'pc-1', 'acc', 'done', 1700000000, ? FROM bcl_pieces WHERE piece_key = 'p1'")
            ->execute([$sibling . '/x.txt']);
        $attemptId = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();

        $this->assertNull(bcl_page_download_path($this->pdo, $attemptId, 'result', $this->filesDir));

        unlink($sibling . '/x.txt');
        rmdir($sibling);
    }

    /** bcl_page_download_name: kind 별 확장자를 붙인 파일 이름 */
    public function test_download_name()
    {
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-1', '제목', 'a@bluesoft.co.kr', '[\"r\"]', '지시', 1700000000)");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p/1 ../x', 'r', 'd' FROM bcl_jobs WHERE job_key = 'job-1'");
        $this->pdo->exec("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started)
            SELECT id, 2, 'pc-1', 'acc', 'done', 1700000000 FROM bcl_pieces");
        $attemptId = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();

        $this->assertSame('job-1-p_1_.._x-2.result.txt', bcl_page_download_name($this->pdo, $attemptId, 'result'));
        $this->assertSame('job-1-p_1_.._x-2.patch', bcl_page_download_name($this->pdo, $attemptId, 'patch'));
        $this->assertSame('job-1-p_1_.._x-2.log.json', bcl_page_download_name($this->pdo, $attemptId, 'log'));
    }

    /** bcl_page_read_text: max 이하면 전체, cut false */
    public function test_read_text_전체()
    {
        file_put_contents($this->filesDir . '/job-1/a.txt', "# 결과\n본문");

        $this->assertSame(['text' => "# 결과\n본문", 'cut' => false], bcl_page_read_text($this->filesDir . '/job-1/a.txt', 100));
    }

    /** bcl_page_read_text: max 를 넘으면 UTF-8 글자 경계까지만, cut true */
    public function test_read_text_max_초과()
    {
        file_put_contents($this->filesDir . '/job-1/a.txt', '가나다');

        $this->assertSame(['text' => '가', 'cut' => true], bcl_page_read_text($this->filesDir . '/job-1/a.txt', 5));
    }

    /** bcl_page_conversation: t·from·to·text 목록 */
    public function test_conversation_정상()
    {
        $json = '[{"t":1700000000.5,"from":"pc-1","to":"pc-2","text":"질문"},{"t":1700000001,"from":"pc-2","to":"pc-1","text":"답"}]';

        $this->assertSame([
            ['t' => 1700000000, 'from' => 'pc-1', 'to' => 'pc-2', 'text' => '질문'],
            ['t' => 1700000001, 'from' => 'pc-2', 'to' => 'pc-1', 'text' => '답'],
        ], bcl_page_conversation($json));
    }

    /** bcl_page_split_conversation: to 가 remote: 면 remote, 나머지는 chat */
    public function test_split_conversation()
    {
        $this->assertSame([
            'chat' => [
                ['t' => 1, 'from' => 'pc-1', 'to' => 'pc-1', 'text' => '질문'],
                ['t' => 3, 'from' => 'pc-1', 'to' => 'pc-1', 'text' => '답'],
            ],
            'remote' => [
                ['t' => 2, 'target' => '딥코/dev', 'command' => "cd /data\nls", 'outcome' => '종료 코드 0, 0.5초, 10.0.0.1'],
            ],
        ], bcl_page_split_conversation([
            ['t' => 1, 'from' => 'pc-1', 'to' => 'pc-1', 'text' => '질문'],
            ['t' => 2, 'from' => 'pc-1', 'to' => 'remote:딥코/dev', 'text' => "$ cd /data\nls\n종료 코드 0, 0.5초, 10.0.0.1"],
            ['t' => 3, 'from' => 'pc-1', 'to' => 'pc-1', 'text' => '답'],
        ]));
    }

    /** bcl_page_conversation: 빈 배열은 [] */
    public function test_conversation_빈_배열()
    {
        $this->assertSame([], bcl_page_conversation('[]'));
    }

    /** bcl_page_conversation: 깨진 JSON·목록 아닌 값은 null */
    public function test_conversation_읽을_수_없음()
    {
        $this->assertNull(bcl_page_conversation('[{"t":1,'));
        $this->assertNull(bcl_page_conversation('{"t":1,"text":"x"}'));
        $this->assertNull(bcl_page_conversation('"text"'));
    }

    /** bcl_page_conversation: text 없는 원소는 건너뛰고 t·from·to 가 없으면 null·'' */
    public function test_conversation_빠진_필드()
    {
        $json = '[{"from":"pc-1"},"줄",{"text":"답만"}]';

        $this->assertSame([['t' => null, 'from' => '', 'to' => '', 'text' => '답만']], bcl_page_conversation($json));
    }

    /** bcl_page_patch_lines: 줄마다 file·hunk·add·del·ctx */
    public function test_patch_lines_종류()
    {
        $patch = "diff --git a/x b/x\n--- a/x\n+++ b/x\n@@ -1,2 +1,2 @@\n 같음\n-옛줄\n+새줄\n";

        $this->assertSame([
            ['kind' => 'file', 'text' => 'diff --git a/x b/x'],
            ['kind' => 'file', 'text' => '--- a/x'],
            ['kind' => 'file', 'text' => '+++ b/x'],
            ['kind' => 'hunk', 'text' => '@@ -1,2 +1,2 @@'],
            ['kind' => 'ctx', 'text' => ' 같음'],
            ['kind' => 'del', 'text' => '-옛줄'],
            ['kind' => 'add', 'text' => '+새줄'],
        ], bcl_page_patch_lines($patch));
    }

    /** bcl_page_patch_lines: 빈 패치는 [] */
    public function test_patch_lines_빈_패치()
    {
        $this->assertSame([], bcl_page_patch_lines(''));
    }

    /** bcl_page_attempt: 시도 정보와 result·log 내용, 파일 없는 patch 는 null */
    public function test_attempt_정상()
    {
        $dir = $this->filesDir . '/job-1';
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-1', '제목', 'a@bluesoft.co.kr', '[\"r\"]', '지시', 1700000000)");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = 'job-1'");
        $this->pdo->prepare("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started, ended, closed_by, redactions, result_path, patch_path, log_path, model_used, effort_used)
            SELECT id, 2, 'pc-1', 'acc', 'done', 1700000000, 1700000100, 'pc-leader', '{\"email\":1}', ?, ?, ?, 'opus', 'high' FROM bcl_pieces WHERE piece_key = 'p1'")
            ->execute(["{$dir}/p1-2.result.txt", "{$dir}/p1-2.patch", "{$dir}/p1-2.log.json"]);
        $attemptId = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();
        file_put_contents("{$dir}/p1-2.result.txt", '# 결과');
        file_put_contents("{$dir}/p1-2.log.json", '[]');

        $this->assertSame([
            'attempt_id' => $attemptId,
            'job_id' => 'job-1',
            'job_title' => '제목',
            'piece_id' => 'p1',
            'attempt_no' => 2,
            'node_id' => 'pc-1',
            'account' => 'acc',
            'status' => 'done',
            'model_used' => 'opus',
            'effort_used' => 'high',
            'started' => 1700000000,
            'ended' => 1700000100,
            'closed_by' => 'pc-leader',
            'redactions' => ['email' => 1],
            'files' => ['result', 'log'],
            'result' => ['text' => '# 결과', 'cut' => false],
            'patch' => null,
            'log' => ['text' => '[]', 'cut' => false],
        ], bcl_page_attempt($this->pdo, $attemptId, $this->filesDir));
    }

    /** bcl_page_attempt: 진행 중 시도는 ended null, 파일 없음 */
    public function test_attempt_진행_중()
    {
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-1', '제목', 'a@bluesoft.co.kr', '[\"r\"]', '지시', 1700000000)");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = 'job-1'");
        $this->pdo->exec("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started)
            SELECT id, 1, 'pc-1', 'acc', 'running', 1700000000 FROM bcl_pieces WHERE piece_key = 'p1'");
        $attemptId = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();

        $attempt = bcl_page_attempt($this->pdo, $attemptId, $this->filesDir);

        $this->assertSame('running', $attempt['status']);
        $this->assertNull($attempt['ended']);
        $this->assertNull($attempt['model_used']);
        $this->assertNull($attempt['closed_by']);
        $this->assertSame([], $attempt['redactions']);
        $this->assertSame([], $attempt['files']);
        $this->assertNull($attempt['result']);
        $this->assertNull($attempt['patch']);
        $this->assertNull($attempt['log']);
    }

    /** bcl_page_attempt: files_dir 밖 경로는 읽지 않음 */
    public function test_attempt_files_dir_밖()
    {
        file_put_contents(sys_get_temp_dir() . '/bcl_page_outside.txt', '비밀');
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-1', '제목', 'a@bluesoft.co.kr', '[\"r\"]', '지시', 1700000000)");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) SELECT id, 'p1', 'r', 'd' FROM bcl_jobs WHERE job_key = 'job-1'");
        $this->pdo->prepare("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started, result_path)
            SELECT id, 1, 'pc-1', 'acc', 'done', 1700000000, ? FROM bcl_pieces WHERE piece_key = 'p1'")
            ->execute([sys_get_temp_dir() . '/bcl_page_outside.txt']);
        $attemptId = (int)$this->pdo->query("SELECT id FROM bcl_attempts")->fetchColumn();

        $attempt = bcl_page_attempt($this->pdo, $attemptId, $this->filesDir);

        $this->assertSame([], $attempt['files']);
        $this->assertNull($attempt['result']);
    }

    /** bcl_page_attempt: 없는 attempt 는 null */
    public function test_attempt_없음()
    {
        $this->assertNull(bcl_page_attempt($this->pdo, 999999, $this->filesDir));
    }

    /** bcl_page_job_graph: 태스크가 하나면 null */
    public function test_bcl_page_job_graph_태스크_하나()
    {
        $job = ['job_id' => 'job-1', 'state' => 'open', 'pieces' => [
            ['piece_id' => 'a', 'after' => [], 'state' => 'pending', 'ok' => null, 'attempts' => []],
        ]];

        $this->assertNull(bcl_page_job_graph($job, $this->filesDir));
    }

    /** bcl_page_job_graph: 태스크마다 상태·PC·시도 수·걸린 시간·after */
    public function test_bcl_page_job_graph_태스크_정보()
    {
        $job = ['job_id' => 'job-1', 'state' => 'open', 'pieces' => [
            ['piece_id' => 'a', 'after' => [], 'state' => 'done', 'ok' => true, 'attempts' => [
                ['attempt_no' => 1, 'node_id' => 'PC-X', 'status' => 'lost', 'started' => 1700000000, 'ended' => 1700000005, 'result_path' => null, 'attempt_id' => 1],
                ['attempt_no' => 2, 'node_id' => 'PC-A', 'status' => 'done', 'started' => 1700000100, 'ended' => 1700000160, 'result_path' => null, 'attempt_id' => 2],
            ]],
            ['piece_id' => 'b', 'after' => ['a'], 'state' => 'running', 'ok' => null, 'attempts' => [
                ['attempt_no' => 1, 'node_id' => 'PC-B', 'status' => 'running', 'started' => 1700000200, 'ended' => null, 'result_path' => null, 'attempt_id' => 3],
            ]],
        ]];

        $graph = bcl_page_job_graph($job, $this->filesDir);

        $this->assertSame('succeeded', $graph['pieces'][0]['state']);
        $this->assertSame('성공', $graph['pieces'][0]['label']);
        $this->assertSame('PC-A', $graph['pieces'][0]['pc']);
        $this->assertSame(2, $graph['pieces'][0]['attempts']);
        $this->assertSame(60, $graph['pieces'][0]['seconds']);
        $this->assertSame('running', $graph['pieces'][1]['state']);
        $this->assertSame(['a'], $graph['pieces'][1]['after']);
        $this->assertNull($graph['pieces'][1]['seconds']);
        $this->assertCount(2, $graph['layout']['nodes']);
    }

    /** bcl_page_job_graph: 앞 태스크가 끝나지 않았으면 waits 와 label */
    public function test_bcl_page_job_graph_blocked_waits()
    {
        $job = ['job_id' => 'job-1', 'state' => 'open', 'pieces' => [
            ['piece_id' => 'a', 'after' => [], 'state' => 'running', 'ok' => null, 'attempts' => []],
            ['piece_id' => 'b', 'after' => ['a'], 'state' => 'pending', 'ok' => null, 'attempts' => []],
        ]];

        $graph = bcl_page_job_graph($job, $this->filesDir);

        $this->assertSame(['a'], $graph['pieces'][1]['waits']);
        $this->assertSame('앞 태스크 대기', $graph['pieces'][1]['label']);
        $this->assertSame([], $graph['pieces'][0]['waits']);
    }

    /** bcl_page_job_graph: 결과 파일 5,000바이트는 4,000바이트 이하로 자르고 result_more */
    public function test_bcl_page_job_graph_result_앞부분()
    {
        $path = $this->filesDir . '/job-1/a-1.result.txt';
        file_put_contents($path, str_repeat('가', 1667));
        $job = ['job_id' => 'job-1', 'state' => 'open', 'pieces' => [
            ['piece_id' => 'a', 'after' => [], 'state' => 'done', 'ok' => true, 'attempts' => [
                ['attempt_no' => 1, 'node_id' => 'PC-A', 'status' => 'done', 'started' => 1700000000, 'ended' => 1700000010, 'result_path' => $path, 'attempt_id' => 7],
            ]],
            ['piece_id' => 'b', 'after' => ['a'], 'state' => 'pending', 'ok' => null, 'attempts' => []],
        ]];

        $graph = bcl_page_job_graph($job, $this->filesDir);

        $this->assertLessThanOrEqual(4000, strlen($graph['pieces'][0]['result']));
        $this->assertTrue($graph['pieces'][0]['result_more']);
        $this->assertSame('attempt.php?id=7', $graph['pieces'][0]['attempt_url']);
        $this->assertSame('', $graph['pieces'][1]['result']);
        $this->assertFalse($graph['pieces'][1]['result_more']);
    }

    /** bcl_page_graph_json: 결과 파일에 깨진 UTF-8 바이트가 있어도 JSON 이 만들어짐 */
    public function test_bcl_page_graph_json_깨진_글자()
    {
        $path = $this->filesDir . '/job-1/a-1.result.txt';
        file_put_contents($path, "결과\xFF끝");
        $job = ['job_id' => 'job-1', 'state' => 'open', 'pieces' => [
            ['piece_id' => 'a', 'after' => [], 'state' => 'done', 'ok' => true, 'attempts' => [
                ['attempt_no' => 1, 'node_id' => "PC-\xC3", 'status' => 'done', 'started' => 1700000000, 'ended' => 1700000010, 'result_path' => $path, 'attempt_id' => 7],
            ]],
            ['piece_id' => 'b', 'after' => ['a'], 'state' => 'pending', 'ok' => null, 'attempts' => []],
        ]];

        $json = bcl_page_graph_json(bcl_page_job_graph($job, $this->filesDir));

        $this->assertIsString($json);
        $this->assertSame('a', json_decode($json, true)['pieces'][0]['id']);
    }

    /** bcl_page_job_graph: attempt_url 은 결과를 가져온 마지막 done 시도 */
    public function test_bcl_page_job_graph_attempt_url_done_시도()
    {
        $job = ['job_id' => 'job-1', 'state' => 'open', 'pieces' => [
            ['piece_id' => 'a', 'after' => [], 'state' => 'running', 'ok' => null, 'attempts' => [
                ['attempt_no' => 1, 'node_id' => 'PC-A', 'status' => 'done', 'started' => 1700000000, 'ended' => 1700000010, 'result_path' => null, 'attempt_id' => 7],
                ['attempt_no' => 2, 'node_id' => 'PC-B', 'status' => 'running', 'started' => 1700000100, 'ended' => null, 'result_path' => null, 'attempt_id' => 8],
            ]],
            ['piece_id' => 'b', 'after' => ['a'], 'state' => 'pending', 'ok' => null, 'attempts' => []],
        ]];

        $graph = bcl_page_job_graph($job, $this->filesDir);

        $this->assertSame('attempt.php?id=7', $graph['pieces'][0]['attempt_url']);
    }

    /** bcl_page_job_graph: 지난 시도만 있는 pending 태스크는 pc·started·ended 가 비고, running 태스크는 값 유지 */
    public function test_bcl_page_job_graph_지난_시도_숨김()
    {
        $job = ['job_id' => 'job-1', 'state' => 'open', 'pieces' => [
            ['piece_id' => 'a', 'after' => [], 'state' => 'pending', 'ok' => null, 'attempts' => [
                ['attempt_no' => 1, 'node_id' => 'PC-A', 'status' => 'lost', 'started' => 1700000000, 'ended' => 1700000005, 'result_path' => null, 'attempt_id' => 1],
            ]],
            ['piece_id' => 'b', 'after' => [], 'state' => 'running', 'ok' => null, 'attempts' => [
                ['attempt_no' => 1, 'node_id' => 'PC-B', 'status' => 'running', 'started' => 1700000200, 'ended' => null, 'result_path' => null, 'attempt_id' => 2],
            ]],
        ]];

        $graph = bcl_page_job_graph($job, $this->filesDir);

        $this->assertSame('waiting', $graph['pieces'][0]['state']);
        $this->assertSame('', $graph['pieces'][0]['pc']);
        $this->assertSame('', $graph['pieces'][0]['started']);
        $this->assertSame('', $graph['pieces'][0]['ended']);
        $this->assertSame('PC-B', $graph['pieces'][1]['pc']);
        $this->assertSame(bcl_page_time(1700000200), $graph['pieces'][1]['started']);
    }

    /** bcl_page_piece_ok_label: done 일 때만 성공·실패 */
    #[DataProvider('okLabelCases')]
    public function test_bcl_page_piece_ok_label_값마다($piece, $expected)
    {
        $this->assertSame($expected, bcl_page_piece_ok_label($piece));
    }

    /** bcl_page_attempt_key: "<job_id>/<piece_id>/<attempt_no>" 풀기 */
    public function test_bcl_page_attempt_key_풀기()
    {
        $this->assertSame(['job_id' => 'job-7', 'piece_id' => 'recon'], bcl_page_attempt_key('job-7/recon/1'));
    }

    /** bcl_page_attempt_key: 점이 든 piece_id */
    public function test_bcl_page_attempt_key_점_있는_이름()
    {
        $this->assertSame('a.b-c', bcl_page_attempt_key('job-7/a.b-c/12')['piece_id']);
    }

    /** bcl_page_attempt_key: 모양이 아니면 null */
    #[DataProvider('attemptKeyBadCases')]
    public function test_bcl_page_attempt_key_모양_아님($key)
    {
        $this->assertNull(bcl_page_attempt_key($key));
    }

    public static function attemptKeyBadCases()
    {
        return ['슬래시 없음' => ['x'], '번호 없음' => ['job-7/recon'], '번호가 숫자 아님' => ['job-7/recon/x']];
    }

    /** bcl_page_cluster: tiles 의 live_nodes, running_pieces, pending_pieces, open_jobs */
    public function test_bcl_page_cluster_타일()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen) VALUES
            ('PC-A', 'acct1', 'a@bluesoft.co.kr', '', 50, 50, 0, '[]', 1000),
            ('PC-B', 'acct1', 'a@bluesoft.co.kr', '', 50, 50, 0, '[]', 990),
            ('PC-C', 'acct1', 'a@bluesoft.co.kr', '', 50, 50, 0, '[]', 900)");
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', [], '지시');
        foreach (['a' => 'running', 'b' => 'pending', 'c' => 'pending'] as $piece => $state) {
            $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc, state)
                SELECT id, '{$piece}', 'r', 'd', '{$state}' FROM bcl_jobs WHERE job_key = '{$key}'");
        }

        $cluster = bcl_page_cluster($this->pdo, 1000);

        $this->assertSame(['live_nodes' => 2, 'running_pieces' => 1, 'pending_pieces' => 2, 'open_jobs' => 1], $cluster['tiles']);
    }

    /** bcl_page_cluster: cards 의 leading, pieces, used_cpu, used_mem, idle, live, account, last_seen */
    public function test_bcl_page_cluster_카드()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen)
            VALUES ('PC-A', 'acct1', 'a@bluesoft.co.kr', '', 40, 60, 1, '[\"job-1/recon/1\"]', 1000)");
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', [], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET leader = 'PC-A', epoch = 1, lease_until = 1030 WHERE job_key = '{$key}'");

        $cards = bcl_page_cluster($this->pdo, 1000)['cards'];

        $this->assertCount(1, $cards);
        $card = $cards[0];
        $this->assertSame('PC-A', $card['node_id']);
        $this->assertSame('acct1', $card['account']);
        $this->assertSame('', $card['addr']);
        $this->assertTrue($card['live']);
        $this->assertSame([$key], $card['leading']);
        $this->assertSame([['job_id' => 'job-1', 'piece_id' => 'recon']], $card['pieces']);
        $this->assertSame(60, $card['used_cpu']);
        $this->assertSame(40, $card['used_mem']);
        $this->assertSame(bcl_page_time(1000), $card['last_seen']);
        $this->assertFalse($card['idle']);
    }

    /** bcl_page_cluster: attempts 가 비고 리더도 아닌 살아 있는 PC 는 idle */
    public function test_bcl_page_cluster_쉬는_PC()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen)
            VALUES ('PC-A', 'acct1', 'a@bluesoft.co.kr', '', 40, 60, 0, '[]', 1000)");

        $card = bcl_page_cluster($this->pdo, 1000)['cards'][0];

        $this->assertTrue($card['idle']);
    }

    /** bcl_page_cluster: 리더이면 attempts 가 비어도 idle 아님 */
    public function test_bcl_page_cluster_리더면_쉬지_않음()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen)
            VALUES ('PC-A', 'acct1', 'a@bluesoft.co.kr', '', 40, 60, 0, '[]', 1000)");
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', [], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET leader = 'PC-A', epoch = 1, lease_until = 1030 WHERE job_key = '{$key}'");

        $card = bcl_page_cluster($this->pdo, 1000)['cards'][0];

        $this->assertFalse($card['idle']);
    }

    /** bcl_page_cluster: 꺼진 PC 는 마지막 하트비트의 attempts 가 있어도 pieces 가 비고, 켜진 PC 는 유지 */
    public function test_bcl_page_cluster_꺼진_PC_pieces()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen) VALUES
            ('PC-A', 'acct1', 'a@bluesoft.co.kr', '', 40, 60, 1, '[\"job-1/recon/1\"]', 900),
            ('PC-B', 'acct1', 'a@bluesoft.co.kr', '', 40, 60, 1, '[\"job-1/recon/2\"]', 1000)");

        $cards = array_column(bcl_page_cluster($this->pdo, 1000)['cards'], null, 'node_id');

        $this->assertFalse($cards['PC-A']['live']);
        $this->assertSame([], $cards['PC-A']['pieces']);
        $this->assertSame([['job_id' => 'job-1', 'piece_id' => 'recon']], $cards['PC-B']['pieces']);
    }

    /** bcl_page_cluster: TTL 밖의 PC 는 live false, idle false */
    public function test_bcl_page_cluster_꺼진_PC()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen)
            VALUES ('PC-A', 'acct1', 'a@bluesoft.co.kr', '', 40, 60, 0, '[]', 900)");

        $card = bcl_page_cluster($this->pdo, 1000)['cards'][0];

        $this->assertFalse($card['live']);
        $this->assertFalse($card['idle']);
    }

    /** bcl_page_cluster: 모양이 아닌 attempts 원소는 pieces 에서 뺀다 */
    public function test_bcl_page_cluster_모양_아닌_attempt()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen)
            VALUES ('PC-A', 'acct1', 'a@bluesoft.co.kr', '', 40, 60, 1, '[\"x\", \"job-1/recon/1\"]', 1000)");

        $card = bcl_page_cluster($this->pdo, 1000)['cards'][0];

        $this->assertSame([['job_id' => 'job-1', 'piece_id' => 'recon']], $card['pieces']);
    }

    public static function okLabelCases()
    {
        return [
            'done true' => [['state' => 'done', 'ok' => true], '성공'],
            'done false' => [['state' => 'done', 'ok' => false], '실패'],
            'done null' => [['state' => 'done', 'ok' => null], ''],
            'pending' => [['state' => 'pending', 'ok' => null], ''],
        ];
    }
}
