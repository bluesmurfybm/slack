<?php

namespace Bluecluster\Tests;

use Bluecluster\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/Support/TestCase.php';
require_once __DIR__ . '/../lib/http.php';
require_once __DIR__ . '/../lib/files.php';
require_once __DIR__ . '/../lib/cluster.php';
require_once __DIR__ . '/../routes/jobs.php';
require_once __DIR__ . '/../routes/nodes.php';

final class api_test extends TestCase
{
    /** @var string 테스트마다 새로 쓰는 결과 폴더 */
    private $filesDir;

    /**
     * 목록에 없는 model·effort 값.
     * @return array[]
     */
    public static function bad_targets()
    {
        return [
            '모르는 이름' => ['gpt'],
            '대문자' => ['Opus'],
            '빈 문자열' => [''],
            'null' => [null],
            '숫자' => [3],
        ];
    }

    /**
     * 목록에 없는 model_used·effort_used 값과 오류 사유에 붙는 표기.
     * @return array[]
     */
    public static function bad_used()
    {
        return [
            '모르는 이름' => ['gpt', 'gpt'],
            '대문자' => ['Opus', 'Opus'],
            '빈 문자열' => ['', ''],
            'null' => [null, 'null'],
            '숫자' => [3, '3'],
        ];
    }

    /**
     * 문자열 목록이 아닌 after 값.
     * @return array<string, array{mixed}>
     */
    public static function bad_after()
    {
        return [
            '문자열' => ['a'],
            '숫자 원소' => [[1]],
        ];
    }

    /**
     * finish 의 ok 값.
     * @return array<string, array{bool}>
     */
    public static function ok_values()
    {
        return [
            'true' => [true],
            'false' => [false],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->filesDir = sys_get_temp_dir() . '/bcl_api_test_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (is_file($this->filesDir)) unlink($this->filesDir);
        if (is_dir($this->filesDir)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->filesDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->filesDir);
        }
    }

    /** api.php: Authorization 없으면 401 JSON reason 인증 필요 */
    public function testApiWithoutTokenReturns401Json()
    {
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:18083', '-t', dirname(__DIR__, 2)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 50 && !($sock = @fsockopen('127.0.0.1', 18083)); $i++) {
                usleep(100000);
            }
            $this->assertNotFalse($sock, 'PHP 내장 서버가 뜨지 않았습니다');
            fclose($sock);

            $raw = file_get_contents('http://127.0.0.1:18083/bluecluster/api.php?p=/jobs/open', false, stream_context_create(['http' => [
                'ignore_errors' => true,
                'follow_location' => 0,
            ]]));
            $headers = $http_response_header;
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        $this->assertMatchesRegularExpression('~^HTTP/\S+ 401~', $headers[0]);
        $this->assertContains('Content-Type: application/json; charset=utf-8', $headers);
        $this->assertSame([], preg_grep('~^Location:~i', $headers));
        $this->assertSame('{"reason":"인증 필요"}', $raw);
    }

    /** api.php: form 으로 보낸 POST 는 415 JSON reason */
    public function testApiFormPostReturns415Json()
    {
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:18084', '-t', dirname(__DIR__, 2)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 50 && !($sock = @fsockopen('127.0.0.1', 18084)); $i++) {
                usleep(100000);
            }
            $this->assertNotFalse($sock, 'PHP 내장 서버가 뜨지 않았습니다');
            fclose($sock);

            $raw = file_get_contents('http://127.0.0.1:18084/bluecluster/api.php?p=/jobs', false, stream_context_create(['http' => [
                'method' => 'POST',
                'header' => 'Content-Type: application/x-www-form-urlencoded',
                'content' => 'title=t',
                'ignore_errors' => true,
                'follow_location' => 0,
            ]]));
            $headers = $http_response_header;
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        $this->assertMatchesRegularExpression('~^HTTP/\S+ 415~', $headers[0]);
        $this->assertContains('Content-Type: application/json; charset=utf-8', $headers);
        $this->assertSame('{"reason":"Content-Type 은 application/json 이어야 함"}', $raw);
    }

    /** bcl_api_handle: user 가 null 이면 401 reason 인증 필요 */
    public function testHandleWithoutUser401()
    {
        $res = bcl_api_handle(['pdo' => $this->pdo, 'user' => null, 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'], 'GET', '/jobs/open', '');

        $this->assertSame(['status' => 401, 'data' => ['reason' => '인증 필요']], $res);
    }

    /** bcl_api_handle: 없는 경로는 404 reason 없는 경로 */
    public function testUnknownPath404()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $this->assertSame(['status' => 404, 'data' => ['reason' => '없는 경로']], bcl_api_handle($ctx, 'GET', '/nope', ''));
        $this->assertSame(['status' => 404, 'data' => ['reason' => '없는 경로']], bcl_api_handle($ctx, 'GET', '', ''));
    }

    /** bcl_api_handle: 경로는 있지만 method 가 다르면 404 reason 없는 경로 */
    public function testWrongMethod404()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job . '/claim', '');

        $this->assertSame(['status' => 404, 'data' => ['reason' => '없는 경로']], $res);
    }

    /** bcl_api_handle: 본문이 JSON 이 아니면 400 reason JSON 형식 오류 */
    public function testBadJson400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'JSON 형식 오류']], bcl_api_handle($ctx, 'POST', '/jobs', '{"title":'));
        $this->assertSame(['status' => 400, 'data' => ['reason' => 'JSON 형식 오류']], bcl_api_handle($ctx, 'POST', '/jobs', '"title"'));
    }

    /** bcl_api_handle: POST content_type text/plain 은 415, 작업을 만들지 않음 */
    public function testPostTextPlain415()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'text/plain'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'repos' => ['r'], 'instructions' => 'i']));

        $this->assertSame(['status' => 415, 'data' => ['reason' => 'Content-Type 은 application/json 이어야 함']], $res);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_api_handle: POST content_type 이 비면 415 */
    public function testPostWithoutContentType415()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => ''];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'repos' => ['r'], 'instructions' => 'i']));

        $this->assertSame(['status' => 415, 'data' => ['reason' => 'Content-Type 은 application/json 이어야 함']], $res);
    }

    /** bcl_api_handle: POST content_type 은 대소문자와 charset 에 상관없이 application/json 이면 받음 */
    public function testPostJsonWithCharset()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'Application/JSON; charset=utf-8'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'repos' => ['r'], 'instructions' => 'i']));

        $this->assertSame(200, $res['status']);
    }

    /** bcl_api_handle: GET 은 content_type 이 비어도 받음 */
    public function testGetWithoutContentType()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => ''];

        $res = bcl_api_handle($ctx, 'GET', '/jobs/open', '');

        $this->assertSame(['status' => 200, 'data' => ['jobs' => []]], $res);
    }

    /** bcl_api_handle: 본문이 없으면 첫 필수 값 title 이 없는 400 */
    public function testPostWithoutBody400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', '');

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: title']], $res);
    }

    /** bcl_route_job_create: submitter 는 본문 값이 아니라 user email, 응답은 job_id 만 */
    public function testPostJobsSubmitterIsUser()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode([
            'title' => '출석부 수정', 'submitter' => 'other@bluesoft.co.kr', 'repos' => ['lms-a'], 'instructions' => '결석 표시를 고친다',
        ]));

        $this->assertSame(200, $res['status']);
        $this->assertSame(['job_id'], array_keys($res['data']));
        $job = bcl_api_handle($ctx, 'GET', '/jobs/' . $res['data']['job_id'], '');
        $this->assertSame(200, $job['status']);
        $this->assertSame([$res['data']['job_id'], '출석부 수정', 'user1@bluesoft.co.kr', ['lms-a'], '결석 표시를 고친다', 'open', null, 0, []], [
            $job['data']['job_id'], $job['data']['title'], $job['data']['submitter'], $job['data']['repos'],
            $job['data']['instructions'], $job['data']['state'], $job['data']['leader'], $job['data']['epoch'], $job['data']['pieces'],
        ]);
    }

    /** bcl_route_job_create: title 없음 */
    public function testPostJobsWithoutTitle400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['repos' => ['r'], 'instructions' => 'i']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: title']], $res);
    }

    /** bcl_route_job_create: repos 없으면 repos [] 로 등록 */
    public function testPostJobsWithoutRepos()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'instructions' => 'i']));

        $this->assertSame(200, $res['status']);
        $this->assertSame([], bcl_job_get($this->pdo, $res['data']['job_id'])['repos']);
    }

    /** bcl_route_job_create: instructions 없음 */
    public function testPostJobsWithoutInstructions400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'repos' => ['r']]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: instructions']], $res);
    }

    /** bcl_route_job_create: 빈 title 은 400, 작업을 만들지 않음 */
    public function testPostJobsEmptyTitle400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => ' ', 'repos' => ['r'], 'instructions' => 'i']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: title']], $res);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_route_job_create: 빈 repos 는 repos [] 로 등록 */
    public function testPostJobsEmptyRepos()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'repos' => [], 'instructions' => 'i']));

        $this->assertSame(200, $res['status']);
        $this->assertSame([], bcl_job_get($this->pdo, $res['data']['job_id'])['repos']);
    }

    /** bcl_route_job_create: repos 가 목록이 아니면 400, 작업을 만들지 않음 */
    public function testPostJobsReposNotList400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'repos' => 'r', 'instructions' => 'i']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'repos 값 오류']], $res);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_route_job_create: repos 에 빈 문자열 원소가 있으면 400 */
    public function testPostJobsReposEmptyStringItem400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'repos' => ['r', ''], 'instructions' => 'i']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'repos 값 오류']], $res);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_route_job_create: repos 에 문자열이 아닌 원소가 있으면 400 */
    public function testPostJobsReposNonStringItem400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'repos' => [5], 'instructions' => 'i']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'repos 값 오류']], $res);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_route_job_create: repos null 은 400 */
    public function testPostJobsReposNull400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'repos' => null, 'instructions' => 'i']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'repos 값 오류']], $res);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_route_job_create: model·effort 를 등록하고 GET /jobs/{id} 로 조회 */
    public function testPostJobsModelEffort()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'instructions' => 'i', 'model' => 'haiku', 'effort' => 'xhigh']));

        $job = bcl_api_handle($ctx, 'GET', '/jobs/' . $res['data']['job_id'], '');
        $this->assertSame(['haiku', 'xhigh'], [$job['data']['model'], $job['data']['effort']]);
    }

    /** bcl_route_job_create: model·effort 생략은 auto */
    public function testPostJobsWithoutModelEffort()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'instructions' => 'i']));

        $job = bcl_api_handle($ctx, 'GET', '/jobs/' . $res['data']['job_id'], '');
        $this->assertSame(['auto', 'auto'], [$job['data']['model'], $job['data']['effort']]);
    }

    /** bcl_route_job_create: model 이 목록에 없으면 400, 작업을 만들지 않음 */
    #[DataProvider('bad_targets')]
    public function testPostJobsBadModel400($model)
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'instructions' => 'i', 'model' => $model]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'model 값 오류']], $res);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_route_job_create: effort 가 목록에 없으면 400, 작업을 만들지 않음 */
    #[DataProvider('bad_targets')]
    public function testPostJobsBadEffort400($effort)
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs', json_encode(['title' => 't', 'instructions' => 'i', 'effort' => $effort]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'effort 값 오류']], $res);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_job_pieces: pieces 항목의 repo 가 빈 문자열이어도 등록 */
    public function testPiecesItemEmptyRepo()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => '', 'desc' => '지시만']],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $this->assertSame([['piece_id' => 'p1', 'repo' => '', 'desc' => '지시만', 'after' => [], 'model' => null, 'effort' => null, 'state' => 'pending', 'ok' => null, 'attempts' => []]],
            bcl_job_get($this->pdo, $job)['pieces']);
    }

    /** bcl_route_jobs: GET 미등록 작업 404 */
    public function testGetUnregisteredJob404()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'GET', '/jobs/nope', '');

        $this->assertSame(['status' => 404, 'data' => ['reason' => '등록되지 않은 작업']], $res);
    }

    /** bcl_job_claim: 먼저 온 node_id 가 leader, epoch 1, lease_until now + BCL_LEASE_S */
    public function testClaimFirstWins()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));

        $a = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        $b = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-B']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true, 'leader' => 'PC-A', 'epoch' => 1]], $a);
        $this->assertSame(['status' => 200, 'data' => ['ok' => false, 'leader' => 'PC-A', 'epoch' => 1]], $b);
        $this->assertSame(1030, bcl_job_get($this->pdo, $job)['lease_until']);
    }

    /** bcl_job_claim: lease_until 전에는 거절, lease_until 부터 다른 node_id 가 epoch 2 leader */
    public function testClaimAfterLeaseExpiry()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $ctx['now'] = 1029;
        $held = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-B']));
        $ctx['now'] = 1030;
        $expired = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-B']));

        $this->assertSame(['ok' => false, 'leader' => 'PC-A', 'epoch' => 1], $held['data']);
        $this->assertSame(['ok' => true, 'leader' => 'PC-B', 'epoch' => 2], $expired['data']);
    }

    /** bcl_job_claim: state done 작업은 리스가 끝나도 거절 */
    public function testClaimDoneJobRejected()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/finish', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'summary' => 's']));

        $ctx['now'] = 1037;
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-B']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false, 'leader' => 'PC-A', 'epoch' => 1]], $res);
    }

    /** bcl_job_claim: 미등록 작업 404 */
    public function testClaimUnregisteredJob404()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs/nope/claim', json_encode(['node_id' => 'PC-A']));

        $this->assertSame(['status' => 404, 'data' => ['reason' => '등록되지 않은 작업']], $res);
    }

    /** bcl_job_claim: node_id 없음 */
    public function testClaimWithoutNodeId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(new \stdClass()));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: node_id']], $res);
    }

    /** bcl_route_job_claim: 문자열이 아닌 node_id 는 400 */
    public function testClaimNumberNodeId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 5]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'node_id 값 오류: 5']], $res);
        $this->assertNull(bcl_job_get($this->pdo, $job)['leader']);
    }

    /** bcl_route_job_claim: 빈 node_id 는 400 */
    public function testClaimEmptyNodeId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => '']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'node_id 값 오류: ']], $res);
    }

    /** bcl_route_job_claim: 앞에 공백이 있는 node_id 는 400 */
    public function testClaimLeadingSpaceNodeId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => ' PC-A']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'node_id 값 오류:  PC-A']], $res);
    }

    /** bcl_route_job_claim: 뒤에 공백이 있는 node_id 는 400 */
    public function testClaimTrailingSpaceNodeId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => "PC-A\t"]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => "node_id 값 오류: PC-A\t"]], $res);
    }

    /** bcl_route_job_claim: node_id 는 BCL_NODE_ID_MAX(80) 글자까지, 81 글자는 400 */
    public function testClaimNodeIdLength()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => str_repeat('가', 80), 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        $long = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => str_repeat('가', 81)]));
        $fit = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => str_repeat('가', 80)]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'node_id 값 오류: ' . str_repeat('가', 81)]], $long);
        $this->assertSame(['status' => 200, 'data' => ['ok' => true, 'leader' => str_repeat('가', 80), 'epoch' => 1]], $fit);
    }

    /** bcl_job_claim: 다른 연결의 claim 이 commit 되기 전에 들어온 claim 은 기다렸다가 ok false */
    public function testClaimConcurrentOnlyOneWins()
    {
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        $first = bcl_connect($this->db);
        $first->beginTransaction();
        try {
            $first->prepare("SELECT id FROM bcl_jobs WHERE job_key = ? FOR UPDATE")->execute([$job]);
            $first->prepare("UPDATE bcl_jobs SET leader = 'PC-A', epoch = 1, lease_until = 1030 WHERE job_key = ?")->execute([$job]);

            // 두 번째 claim 은 다른 프로세스의 다른 연결에서 실제로 동시에 부른다
            $child = proc_open([PHP_BINARY, '-r', '
                $root = $argv[1];
                foreach (["inc/settings.php", "db.php", "lib/http.php", "lib/files.php", "lib/repo.php", "lib/cluster.php"] as $file) require $root . "/" . $file;
                $in = json_decode(stream_get_contents(STDIN), true);
                echo json_encode(bcl_job_claim(bcl_connect($in["db"]), $in["job"], "PC-B", "user1@bluesoft.co.kr", 1000));
            ', dirname(__DIR__)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            fwrite($pipes[0], json_encode(['db' => $this->db, 'job' => $job]));
            fclose($pipes[0]);
            for ($i = 0; $i < 50; $i++) {
                $waiting = (int)$this->pdo->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT' AND trx_query LIKE '%bcl_jobs%'")->fetchColumn();
                if ($waiting) break;
                usleep(100000);
            }
            $first->commit();
            $second = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            proc_close($child);
        } finally {
            if ($first->inTransaction()) $first->rollBack();
        }

        $this->assertSame(1, $waiting);
        $this->assertSame('', $errors);
        $this->assertSame('{"ok":false,"leader":"PC-A","epoch":1}', $second);
        $after = bcl_job_get($this->pdo, $job);
        $this->assertSame(['PC-A', 1], [$after['leader'], $after['epoch']]);
    }

    /** bcl_job_lease: 갱신하면 lease_until 이 now + BCL_LEASE_S 로 늘어 다른 node_id 의 claim 거절 */
    public function testLeaseRenewExtends()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $ctx['now'] = 1002;
        $renewed = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/lease', json_encode(['node_id' => 'PC-A', 'epoch' => 1]));
        $ctx['now'] = 1031;
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        $b = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-B']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $renewed);
        $this->assertSame(1032, bcl_job_get($this->pdo, $job)['lease_until']);
        $this->assertFalse($b['data']['ok']);
    }

    /** bcl_job_lease: 리스가 끝났어도 다른 claim 전이면 같은 leader·epoch 는 ok true */
    public function testLeaseAfterExpiryBeforeOtherClaim()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $ctx['now'] = 1037;
        $renewed = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/lease', json_encode(['node_id' => 'PC-A', 'epoch' => 1]));

        $this->assertSame(['ok' => true], $renewed['data']);
        $this->assertSame(1067, bcl_job_get($this->pdo, $job)['lease_until']);
    }

    /** bcl_job_lease: 다른 epoch 는 ok false, lease_until 그대로 */
    public function testLeaseWrongEpoch()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $ctx['now'] = 1002;
        $renewed = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/lease', json_encode(['node_id' => 'PC-A', 'epoch' => 0]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $renewed);
        $this->assertSame(1030, bcl_job_get($this->pdo, $job)['lease_until']);
    }

    /** bcl_job_lease: leader 가 아닌 node_id 는 ok false */
    public function testLeaseWrongNode()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $renewed = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/lease', json_encode(['node_id' => 'pc-a', 'epoch' => 1]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $renewed);
    }

    /** bcl_job_lease: epoch 없음 */
    public function testLeaseWithoutEpoch400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/lease', json_encode(['node_id' => 'PC-A']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: epoch']], $res);
    }

    /** bcl_route_job_lease: node_id 형식 오류 */
    public function testLeaseBadNodeId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/lease', json_encode(['node_id' => 'PC-A ', 'epoch' => 1]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'node_id 값 오류: PC-A ']], $res);
    }

    /** bcl_jobs_open: leader 없는 작업과 lease_until 이 지난 작업, state done 제외 */
    public function testOpenJobsExcludesLedAndDone()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $free = bcl_job_create($this->pdo, 'free', 'user1@bluesoft.co.kr', ['r'], 'i');
        $led = bcl_job_create($this->pdo, 'led', 'user1@bluesoft.co.kr', ['r'], 'i');
        $done = bcl_job_create($this->pdo, 'done', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $led . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $done . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $done . '/finish', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'summary' => 's']));

        $before = bcl_api_handle($ctx, 'GET', '/jobs/open', '');
        $ctx['now'] = 1030;
        $after = bcl_api_handle($ctx, 'GET', '/jobs/open', '');

        $this->assertSame(200, $before['status']);
        $this->assertSame([$free], array_column($before['data']['jobs'], 'job_id'));
        $this->assertSame([$free, $led], array_column($after['data']['jobs'], 'job_id'));
    }

    /** bcl_jobs_open: 작업마다 model·effort 포함 */
    public function testOpenJobsIncludeModelEffort()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i', 'opus', 'low');

        $res = bcl_api_handle($ctx, 'GET', '/jobs/open', '');

        $this->assertSame([['opus', 'low']], array_map(fn($job) => [$job['model'], $job['effort']], $res['data']['jobs']));
    }

    /** bcl_job_pieces: 두 번째 등록은 ok true 이지만 pieces 변경 없음, 등록 직후 state pending */
    public function testPiecesRegisteredOnce()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $first = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => '첫째']],
        ]));
        $second = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p2', 'repo' => 'r', 'desc' => '둘째']],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $first);
        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $second);
        $this->assertSame([['piece_id' => 'p1', 'repo' => 'r', 'desc' => '첫째', 'after' => [], 'model' => null, 'effort' => null, 'state' => 'pending', 'ok' => null, 'attempts' => []]],
            bcl_job_get($this->pdo, $job)['pieces']);
    }

    /** bcl_job_pieces: leader 가 아니면 ok false, pieces 없음 */
    public function testPiecesFromNonLeaderRejected()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-B', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $this->assertSame([], bcl_job_get($this->pdo, $job)['pieces']);
    }

    /** bcl_job_pieces: pieces 없음 */
    public function testPiecesWithoutPieces400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode(['node_id' => 'PC-A', 'epoch' => 1]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: pieces']], $res);
    }

    /** bcl_route_job_pieces: node_id 형식 오류 */
    public function testPiecesBadNodeId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => ['PC-A'], 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'node_id 값 오류: ["PC-A"]']], $res);
    }

    /** bcl_job_pieces: pieces 가 배열이 아니면 400 */
    public function testPiecesNotArray400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'pieces' => 'p1']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'pieces 값 오류: p1']], $res);
    }

    /** bcl_job_pieces: pieces 항목에 desc 없음 */
    public function testPiecesItemWithoutDesc400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: desc']], $res);
    }

    /** bcl_job_pieces: pieces 항목이 객체가 아니면 piece_id 없음 */
    public function testPiecesItemNotObject400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'pieces' => ['p1']]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: piece_id']], $res);
    }

    /** bcl_job_pieces: piece_id 에 / 가 있으면 400, pieces 없음 */
    public function testPiecesSlashInPieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => '../p1', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: ../p1']], $res);
        $this->assertSame([], bcl_job_get($this->pdo, $job)['pieces']);
    }

    /** bcl_job_pieces: 역슬래시가 있는 piece_id 는 400 */
    public function testPiecesBackslashInPieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a\\b', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: a\\b']], $res);
    }

    /** bcl_job_pieces: 빈 piece_id 는 400 */
    public function testPiecesEmptyPieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => '', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: ']], $res);
    }

    /** bcl_job_pieces: NUL 이 있는 piece_id 는 400 */
    public function testPiecesNulInPieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => "a\u{0000}b", 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => "piece_id 값 오류: a\u{0000}b"]], $res);
    }

    /** bcl_job_pieces: 문자열이 아닌 piece_id 는 400 */
    public function testPiecesNumberPieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 5, 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: 5']], $res);
    }

    /** bcl_job_pieces: piece_id 는 80 글자까지 등록, 81 글자는 400 */
    public function testPiecesPieceIdLength()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $long = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => str_repeat('a', 81), 'repo' => 'r', 'desc' => 'd']],
        ]));
        $fit = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => str_repeat('a', 80), 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: ' . str_repeat('a', 81)]], $long);
        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $fit);
        $this->assertSame([str_repeat('a', 80)], array_column(bcl_job_get($this->pdo, $job)['pieces'], 'piece_id'));
    }

    /** bcl_job_pieces: 영문·숫자 밖의 글자가 든 piece_id 는 400 */
    public function testPiecesKoreanPieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => '태스크1', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: 태스크1']], $res);
    }

    /** bcl_job_pieces: piece_id .. 는 400 */
    public function testPiecesDotDotPieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => '..', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: ..']], $res);
    }

    /** bcl_job_pieces: 드라이브 문자가 든 piece_id C:x 는 400 */
    public function testPiecesDrivePieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'C:x', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: C:x']], $res);
    }

    /** bcl_job_pieces: Windows 예약 이름 piece_id CON 은 400 */
    public function testPiecesReservedPieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'CON', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: CON']], $res);
    }

    /** bcl_job_pieces: 확장자가 붙은 소문자 예약 이름 piece_id con.txt 는 400 */
    public function testPiecesReservedWithExtensionPieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'con.txt', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: con.txt']], $res);
    }

    /** bcl_job_pieces: 예약 이름 COM1·LPT9 도 400, COM10 은 등록 */
    public function testPiecesReservedComLptPieceId()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $com = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'com1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        $lpt = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'LPT9.log', 'repo' => 'r', 'desc' => 'd']],
        ]));
        $fit = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'COM10', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: com1']], $com);
        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: LPT9.log']], $lpt);
        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $fit);
    }

    /** bcl_job_pieces: 점으로 끝나는 piece_id 는 400 */
    public function testPiecesTrailingDotPieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1.', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: p1.']], $res);
    }

    /** bcl_job_pieces: - 로 시작하는 piece_id 는 400 */
    public function testPiecesLeadingDashPieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => '-p1', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 값 오류: -p1']], $res);
    }

    /** bcl_job_pieces: 줄바꿈으로 끝나는 piece_id 는 400 */
    public function testPiecesTrailingNewlinePieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => "p1\n", 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => "piece_id 값 오류: p1\n"]], $res);
    }

    /** bcl_job_pieces: 영문·숫자·. _ - 로 된 piece_id 와 한 글자 piece_id 는 등록 */
    public function testPiecesValidPieceId()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1,
            'pieces' => [['piece_id' => 'Lms-a.part_2', 'repo' => 'r', 'desc' => 'd'], ['piece_id' => '7', 'repo' => 'r', 'desc' => 'e']],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $this->assertSame(['Lms-a.part_2', '7'], array_column(bcl_job_get($this->pdo, $job)['pieces'], 'piece_id'));
    }

    /** bcl_job_pieces: 다른 epoch 는 ok false, pieces 없음 */
    public function testPiecesWrongEpochRejected()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 2, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $this->assertSame([], bcl_job_get($this->pdo, $job)['pieces']);
    }

    /** bcl_job_pieces: 같은 piece_id 가 두 번 오면 400, pieces 없음 */
    public function testPiecesDuplicatePieceId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1,
            'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd'], ['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'e']],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'piece_id 중복: p1']], $res);
        $this->assertSame([], bcl_job_get($this->pdo, $job)['pieces']);
    }

    /** bcl_job_pieces: 대소문자만 다른 piece_id 는 다른 태스크, start 도 그 태스크만 */
    public function testPiecesCaseSensitivePieceId()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1,
            'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => '소문자'], ['piece_id' => 'P1', 'repo' => 'r', 'desc' => '대문자']],
        ]));
        $started = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/P1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $this->assertSame(['status' => 200, 'data' => ['ok' => true, 'attempt_no' => 1]], $started);
        $pieces = bcl_job_get($this->pdo, $job)['pieces'];
        $this->assertSame([['p1', 'pending'], ['P1', 'running']], array_map(fn($piece) => [$piece['piece_id'], $piece['state']], $pieces));
    }

    /** bcl_piece_start: attempt_no 1, 태스크 running, attempt status running·started now, token_user 는 user email */
    public function testStartRecordsTokenUser()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $ctx['now'] = 1001;
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true, 'attempt_no' => 1]], $res);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame('running', $piece['state']);
        $this->assertSame([[
            'attempt_no' => 1, 'node_id' => 'PC-B', 'account' => 'acc', 'status' => 'running', 'started' => 1001, 'ended' => null,
            'result_path' => null, 'patch_path' => null, 'log_path' => null, 'redactions' => null, 'closed_by' => null,
            'model_used' => null, 'effort_used' => null, 'ok' => null,
        ]], $piece['attempts']);
        $this->assertSame('user1@bluesoft.co.kr', $this->pdo->query("SELECT token_user FROM bcl_attempts")->fetchColumn());
    }

    /** bcl_piece_start: 없는 태스크 404 */
    public function testStartUnknownPiece404()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p9/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $this->assertSame(['status' => 404, 'data' => ['reason' => '없는 태스크']], $res);
    }

    /** bcl_piece_start: account 없음 */
    public function testStartWithoutAccount400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: account']], $res);
    }

    /** bcl_route_piece_start: node_id 형식 오류 */
    public function testStartBadNodeId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => ' PC-B', 'account' => 'acc']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'node_id 값 오류:  PC-B']], $res);
    }

    /** bcl_piece_start: running 태스크는 ok false, attempt_no null, 시도 추가 없음 */
    public function testStartRejectedWhenRunning()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-C', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $first = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        $second = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-C', 'account' => 'acc']));

        $this->assertSame(['ok' => true, 'attempt_no' => 1], $first['data']);
        $this->assertSame(['status' => 200, 'data' => ['ok' => false, 'attempt_no' => null]], $second);
        $this->assertSame(['PC-B'], array_column(bcl_job_get($this->pdo, $job)['pieces'][0]['attempts'], 'node_id'));
    }

    /** bcl_piece_start: done 태스크는 ok false, 시도 추가 없음 */
    public function testStartRejectedWhenDone()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-C', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $again = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-C', 'account' => 'acc']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false, 'attempt_no' => null]], $again);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame('done', $piece['state']);
        $this->assertCount(1, $piece['attempts']);
    }

    /** bcl_piece_start: state done 작업의 pending 태스크도 ok false, 시도 추가 없음 */
    public function testStartRejectedWhenJobDone()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/finish', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'summary' => 's']));

        $started = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false, 'attempt_no' => null]], $started);
        $this->assertSame([], bcl_job_get($this->pdo, $job)['pieces'][0]['attempts']);
    }

    /** bcl_piece_start: files_dir 에 쓸 수 없으면 ok false, attempt_no null, 시도 추가 없음 */
    public function testStartRejectedWhenFilesDirNotWritable()
    {
        file_put_contents($this->filesDir, 'x');
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir . '/sub', 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false, 'attempt_no' => null]], $res);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame(['pending', []], [$piece['state'], $piece['attempts']]);
    }

    /** bcl_piece_finish: 1 MB 넘는 result·patch·log 원본 파일 저장, attempt 에는 result_path·patch_path·log_path 만 */
    public function testFinishSavesOriginalFiles()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        $result = str_repeat("첫 줄\n\"둘째\" 줄\r\n끝\u{0000}\\", 60000);
        $patch = str_repeat("--- a/x\n+++ b/x\n@@ -1 +1 @@\n-\"a\"\n+'b'\r\n", 30000);

        $ctx['now'] = 1005;
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => $result, 'patch' => $patch,
            'log' => [['role' => 'user', 'text' => "줄바꿈\n따옴표\"", 'input' => new \stdClass(), 'score' => 1.0, 'path' => 'a/b']],
        ], JSON_PRESERVE_ZERO_FRACTION));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $this->assertGreaterThan(1024 * 1024, strlen($result));
        $this->assertGreaterThan(1024 * 1024, strlen($patch));
        $this->assertSame($result, file_get_contents($this->filesDir . '/' . $job . '/p1-1.result.txt'));
        $this->assertSame($patch, file_get_contents($this->filesDir . '/' . $job . '/p1-1.patch'));
        $this->assertSame('[{"role":"user","text":"줄바꿈\n따옴표\"","input":{},"score":1.0,"path":"a/b"}]',
            file_get_contents($this->filesDir . '/' . $job . '/p1-1.log.json'));
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame('done', $piece['state']);
        $attempt = $piece['attempts'][0];
        $this->assertSame(['attempt_no', 'node_id', 'account', 'status', 'started', 'ended', 'result_path', 'patch_path', 'log_path', 'redactions', 'closed_by', 'model_used', 'effort_used', 'ok'],
            array_keys($attempt));
        $this->assertSame(['done', 1005], [$attempt['status'], $attempt['ended']]);
        $this->assertSame([
            $this->filesDir . '/' . $job . '/p1-1.result.txt',
            $this->filesDir . '/' . $job . '/p1-1.patch',
            $this->filesDir . '/' . $job . '/p1-1.log.json',
        ], [$attempt['result_path'], $attempt['patch_path'], $attempt['log_path']]);
    }

    /** bcl_piece_finish: 작업 폴더에 쓸 수 없으면 경로 없는 500 reason, 경로는 error_log, attempt 는 running 그대로 */
    public function testFinishNotWritable500()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        file_put_contents($this->filesDir . '/' . $job, 'x');
        $log = $this->filesDir . '/error.log';
        $previous = ini_set('error_log', $log);

        try {
            $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
                'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => 'r', 'patch' => 'p', 'log' => [],
            ]));
        } finally {
            ini_set('error_log', $previous);
        }

        $this->assertSame(['status' => 500, 'data' => ['reason' => '결과 파일을 저장하지 못했습니다']], $res);
        $this->assertStringContainsString($this->filesDir . '/' . $job, file_get_contents($log));
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame(['running', 'running', null], [$piece['state'], $piece['attempts'][0]['status'], $piece['attempts'][0]['result_path']]);
    }

    /** bcl_piece_finish: status lost 는 태스크 pending, attempt lost */
    public function testFinishLostReturnsToPending()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'lost', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $this->assertSame(['ok' => true], $res['data']);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame(['pending', 'lost'], [$piece['state'], $piece['attempts'][0]['status']]);
    }

    /** bcl_piece_finish: status stopped_by_owner 는 태스크 pending, attempt stopped_by_owner */
    public function testFinishStoppedByOwnerReturnsToPending()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'stopped_by_owner', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $this->assertSame(['ok' => true], $res['data']);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame(['pending', 'stopped_by_owner'], [$piece['state'], $piece['attempts'][0]['status']]);
    }

    /** bcl_piece_finish: 시도의 node_id 가 아니면 ok false, 태스크·attempt running 그대로 */
    public function testFinishFromOtherNodeRejected()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-C', 'attempt_no' => 1, 'status' => 'lost', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame(['running', 'running'], [$piece['state'], $piece['attempts'][0]['status']]);
        $this->assertFalse(is_dir($this->filesDir . '/' . $job));
    }

    /** bcl_piece_finish: 시도의 token_user 가 아닌 user 는 403, 태스크·attempt running, 파일 없음 */
    public function testFinishFromOtherUser403()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $ctx['user'] = ['email' => 'user2@bluesoft.co.kr'];
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => 'r', 'patch' => 'p', 'log' => [],
        ]));

        $this->assertSame(['status' => 403, 'data' => ['reason' => '다른 사용자의 시도']], $res);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame(['running', 'running'], [$piece['state'], $piece['attempts'][0]['status']]);
        $this->assertFalse(is_dir($this->filesDir . '/' . $job));
    }

    /** bcl_piece_finish: 이미 끝난 시도는 ok false, attempt status 그대로 */
    public function testFinishEndedAttemptRejected()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'lost', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame(['pending', 'lost'], [$piece['state'], $piece['attempts'][0]['status']]);
    }

    /** bcl_piece_finish: 현재(마지막)가 아닌 attempt 는 attempt 만 done, 태스크 running 그대로 */
    public function testFinishNonCurrentAttemptKeepsPiece()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-C', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        $this->pdo->exec("UPDATE bcl_pieces SET state = 'pending'");
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-C', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame('running', $piece['state']);
        $this->assertSame(['done', 'running'], array_column($piece['attempts'], 'status'));
    }

    /** bcl_piece_finish: redactions 를 그대로 기록, 끝나기 전에는 null */
    public function testFinishStoresRedactions()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        $before = bcl_job_get($this->pdo, $job)['pieces'][0]['attempts'][0]['redactions'];

        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
            'redactions' => ['secret_assign' => 2, 'owner_path' => 1],
        ]));

        $this->assertNull($before);
        $this->assertSame(['secret_assign' => 2, 'owner_path' => 1], bcl_job_get($this->pdo, $job)['pieces'][0]['attempts'][0]['redactions']);
    }

    /** bcl_piece_finish: redactions 가 없으면 '{}' 로 기록해 {} 로 나감 */
    public function testFinishWithoutRedactions()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $this->assertSame('{}', $this->pdo->query("SELECT redactions FROM bcl_attempts")->fetchColumn());
        $this->assertSame('{}', json_encode(bcl_job_get($this->pdo, $job)['pieces'][0]['attempts'][0]['redactions']));
    }

    /** bcl_piece_finish: 빈 redactions {} 도 '{}' 로 기록 */
    public function testFinishEmptyRedactions()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [], 'redactions' => new \stdClass(),
        ]));

        $this->assertSame('{}', $this->pdo->query("SELECT redactions FROM bcl_attempts")->fetchColumn());
    }

    /** bcl_piece_finish: model_used·effort_used 기록 */
    public function testFinishRecordsModelUsed()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i', 'fable', 'max');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
            'model_used' => 'opus', 'effort_used' => 'high',
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $attempt = bcl_job_get($this->pdo, $job)['pieces'][0]['attempts'][0];
        $this->assertSame(['opus', 'high'], [$attempt['model_used'], $attempt['effort_used']]);
    }

    /** bcl_piece_finish: model_used·effort_used 가 없으면 null 로 기록 */
    public function testFinishWithoutModelUsed()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $attempt = bcl_job_get($this->pdo, $job)['pieces'][0]['attempts'][0];
        $this->assertSame([null, null], [$attempt['model_used'], $attempt['effort_used']]);
    }

    /** bcl_route_piece_finish: model_used 가 목록에 없으면 400, 시도는 running 그대로 */
    #[DataProvider('bad_used')]
    public function testFinishBadModelUsed400($model, $shown)
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
            'model_used' => $model, 'effort_used' => 'high',
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'model_used 값 오류: ' . $shown]], $res);
        $this->assertSame('running', bcl_job_get($this->pdo, $job)['pieces'][0]['attempts'][0]['status']);
    }

    /** bcl_route_piece_finish: effort_used 가 목록에 없으면 400, 시도는 running 그대로 */
    #[DataProvider('bad_used')]
    public function testFinishBadEffortUsed400($effort, $shown)
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
            'model_used' => 'opus', 'effort_used' => $effort,
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'effort_used 값 오류: ' . $shown]], $res);
        $this->assertSame('running', bcl_job_get($this->pdo, $job)['pieces'][0]['attempts'][0]['status']);
    }

    /** bcl_piece_finish: status 값 오류 */
    public function testFinishWrongStatus400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'running', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'status 값 오류: running']], $res);
    }

    /** bcl_piece_finish: result 가 문자열이 아니면 400 */
    public function testFinishResultNotString400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => 5, 'patch' => '', 'log' => [],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'result 값 오류: 5']], $res);
    }

    /** bcl_piece_finish: patch 가 문자열이 아니면 400 */
    public function testFinishPatchNotString400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => ['x'], 'log' => [],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'patch 값 오류: ["x"]']], $res);
    }

    /** bcl_piece_finish: log 없음 */
    public function testFinishWithoutLog400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '',
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: log']], $res);
    }

    /** bcl_route_piece_finish: node_id 형식 오류 */
    public function testFinishBadNodeId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => '', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'node_id 값 오류: ']], $res);
    }

    /** bcl_piece_finish: 없는 시도 404 */
    public function testFinishUnknownAttempt404()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $this->assertSame(['status' => 404, 'data' => ['reason' => '없는 시도']], $res);
    }

    /** bcl_piece_close: leader 가 닫으면 태스크 pending, attempt lost, closed_by leader node_id, ended now, redactions null */
    public function testCloseByLeader()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $ctx['now'] = 1005;
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/close', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'attempt_no' => 1, 'status' => 'lost',
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame('pending', $piece['state']);
        $this->assertSame(['lost', 'PC-A', 1005, null], [
            $piece['attempts'][0]['status'], $piece['attempts'][0]['closed_by'], $piece['attempts'][0]['ended'], $piece['attempts'][0]['redactions'],
        ]);
    }

    /** bcl_piece_close: leader 가 아니면 ok false, 태스크·attempt running, closed_by null */
    public function testCloseRejectedFromNonLeader()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/close', json_encode([
            'node_id' => 'PC-C', 'epoch' => 1, 'attempt_no' => 1, 'status' => 'lost',
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame(['running', 'running', null], [$piece['state'], $piece['attempts'][0]['status'], $piece['attempts'][0]['closed_by']]);
    }

    /** bcl_piece_close: 같은 leader 라도 지난 epoch 는 ok false */
    public function testCloseRejectedWithOldEpoch()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        $ctx['now'] = 1031;
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/close', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'attempt_no' => 1, 'status' => 'lost',
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $after = bcl_job_get($this->pdo, $job);
        $this->assertSame([2, 'running'], [$after['epoch'], $after['pieces'][0]['attempts'][0]['status']]);
    }

    /** bcl_piece_close: status 는 lost 만, done 은 400 */
    public function testCloseWrongStatus400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/close', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'attempt_no' => 1, 'status' => 'done',
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'status 값 오류: done']], $res);
    }

    /** bcl_piece_close: attempt_no 없음 */
    public function testCloseWithoutAttemptNo400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/close', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'status' => 'lost',
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: attempt_no']], $res);
    }

    /** bcl_route_piece_close: node_id 형식 오류 */
    public function testCloseBadNodeId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/close', json_encode([
            'node_id' => null, 'epoch' => 1, 'attempt_no' => 1, 'status' => 'lost',
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'node_id 값 오류: null']], $res);
    }

    /** bcl_piece_close: 없는 시도 404 */
    public function testCloseUnknownAttempt404()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/close', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'attempt_no' => 1, 'status' => 'lost',
        ]));

        $this->assertSame(['status' => 404, 'data' => ['reason' => '없는 시도']], $res);
    }

    /** bcl_piece_close: 이미 끝난 시도는 ok false, 태스크·attempt done, closed_by null */
    public function testCloseEndedAttemptRejected()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/close', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'attempt_no' => 1, 'status' => 'lost',
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame(['done', 'done', null], [$piece['state'], $piece['attempts'][0]['status'], $piece['attempts'][0]['closed_by']]);
    }

    /** bcl_piece_close: 현재(마지막)가 아닌 attempt 는 attempt 만 lost, 태스크 running 그대로 */
    public function testCloseNonCurrentAttemptKeepsPiece()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-C', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        $this->pdo->exec("UPDATE bcl_pieces SET state = 'pending'");
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-C', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/close', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'attempt_no' => 1, 'status' => 'lost',
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame('running', $piece['state']);
        $this->assertSame(['lost', 'running'], array_column($piece['attempts'], 'status'));
    }

    /** bcl_job_finish: leader 가 끝내면 state done, summary 기록, finished_at now */
    public function testJobFinishByLeader()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $ctx['now'] = 1002;
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/finish', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'summary' => '태스크 1개 완료']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $after = bcl_job_get($this->pdo, $job);
        $this->assertSame(['done', '태스크 1개 완료'], [$after['state'], $after['summary']]);
        $this->assertSame(1002, (int)$this->pdo->query("SELECT finished_at FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_job_finish: 지난 epoch 는 ok false, state open */
    public function testJobFinishWrongEpochRejected()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/finish', json_encode(['node_id' => 'PC-A', 'epoch' => 2, 'summary' => 's']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $this->assertSame('open', bcl_job_get($this->pdo, $job)['state']);
    }

    /** bcl_job_finish: leader 가 아닌 node_id 는 ok false, state open */
    public function testJobFinishWrongNodeRejected()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/finish', json_encode(['node_id' => 'PC-B', 'epoch' => 1, 'summary' => 's']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $this->assertSame('open', bcl_job_get($this->pdo, $job)['state']);
    }

    /** bcl_job_finish: summary 없음 */
    public function testJobFinishWithoutSummary400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/finish', json_encode(['node_id' => 'PC-A', 'epoch' => 1]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: summary']], $res);
    }

    /** bcl_route_job_finish: node_id 형식 오류 */
    public function testJobFinishBadNodeId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/finish', json_encode(['node_id' => "PC-A\n", 'epoch' => 1, 'summary' => 's']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => "node_id 값 오류: PC-A\n"]], $res);
    }

    /** bcl_job_finish: state failed 작업은 리더라도 ok false, state failed·summary null 그대로 */
    public function test_job_finish_failed()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => '태스크 나누기 실패']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/finish', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'summary' => 's']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $after = bcl_job_get($this->pdo, $job);
        $this->assertSame(['failed', null], [$after['state'], $after['summary']]);
    }

    /** bcl_job_fail: 리더가 실패로 닫으면 ok true, state failed, finished_at now */
    public function test_job_fail_상태()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $ctx['now'] = 1002;
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => '태스크 나누기 실패']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $this->assertSame('failed', bcl_job_get($this->pdo, $job)['state']);
        $this->assertSame(1002, (int)$this->pdo->query("SELECT finished_at FROM bcl_jobs")->fetchColumn());
    }

    /** bcl_job_fail: reason 은 200 글자까지 fail_reason 에 그대로 */
    public function test_job_fail_이유()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => str_repeat('가', 200)]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $this->assertSame(str_repeat('가', 200), bcl_job_get($this->pdo, $job)['fail_reason']);
    }

    /** bcl_job_fail: leader 가 아닌 node_id 는 ok false, state open·fail_reason null */
    public function test_job_fail_리더_아님()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-B', 'epoch' => 1, 'reason' => 'r']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $after = bcl_job_get($this->pdo, $job);
        $this->assertSame(['open', null], [$after['state'], $after['fail_reason']]);
    }

    /** bcl_job_fail: 같은 leader 라도 다른 epoch 는 ok false, state open */
    public function test_job_fail_epoch_다름()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 2, 'reason' => 'r']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $this->assertSame('open', bcl_job_get($this->pdo, $job)['state']);
    }

    /** bcl_job_fail: state done 작업은 리더라도 ok false, state done·fail_reason null 그대로 */
    public function test_job_fail_done_작업()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/finish', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'summary' => 's']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => 'r']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $after = bcl_job_get($this->pdo, $job);
        $this->assertSame(['done', null], [$after['state'], $after['fail_reason']]);
    }

    /** bcl_route_job_fail: reason 없음 */
    public function test_job_fail_이유_없음()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: reason']], $res);
    }

    /** bcl_route_job_fail: reason 이 201 글자면 400, state open */
    public function test_job_fail_이유_201자()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => str_repeat('가', 201)]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'reason 값 오류: ' . str_repeat('가', 201)]], $res);
        $this->assertSame('open', bcl_job_get($this->pdo, $job)['state']);
    }

    /**
     * 받지 않는 reason 값과 오류 사유에 붙는 표기.
     * @return array[]
     */
    public static function bad_reasons()
    {
        return [
            '빈 문자열' => ['', ''],
            '공백뿐' => ['  ', '  '],
            'null' => [null, 'null'],
            '숫자' => [3, '3'],
            '목록' => [['r'], '["r"]'],
        ];
    }

    /** bcl_route_job_fail: reason 이 비었거나 공백뿐이거나 문자열이 아니면 400 */
    #[DataProvider('bad_reasons')]
    public function test_job_fail_이유_값_오류($reason, $shown)
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => $reason]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'reason 값 오류: ' . $shown]], $res);
        $this->assertSame('open', bcl_job_get($this->pdo, $job)['state']);
    }

    /** bcl_route_job_fail: epoch 없음 */
    public function test_job_fail_epoch_없음()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'reason' => 'r']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: epoch']], $res);
    }

    /** bcl_route_job_fail: node_id 형식 오류 */
    public function test_job_fail_node_id_형식_오류()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => ' PC-A', 'epoch' => 1, 'reason' => 'r']));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'node_id 값 오류:  PC-A']], $res);
    }

    /** bcl_job_fail: 미등록 작업 404 */
    public function test_job_fail_없는_작업()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/jobs/nope/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => 'r']));

        $this->assertSame(['status' => 404, 'data' => ['reason' => '등록되지 않은 작업']], $res);
    }

    /** bcl_job_claim: state failed 작업은 리스가 끝나도 ok false */
    public function test_job_claim_failed()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => 'r']));

        $ctx['now'] = 1030;
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-B']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false, 'leader' => 'PC-A', 'epoch' => 1]], $res);
    }

    /** bcl_job_lease: state failed 작업은 리더라도 ok false, lease_until 그대로 */
    public function test_job_lease_failed()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => 'r']));

        $ctx['now'] = 1002;
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/lease', json_encode(['node_id' => 'PC-A', 'epoch' => 1]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $this->assertSame(1030, bcl_job_get($this->pdo, $job)['lease_until']);
    }

    /** bcl_job_pieces: state failed 작업은 리더라도 ok false, 태스크 등록 없음 */
    public function test_job_pieces_failed()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => 'r']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $this->assertSame([], bcl_job_get($this->pdo, $job)['pieces']);
    }

    /** bcl_piece_start: state failed 작업의 pending 태스크는 ok false, 시도 추가 없음 */
    public function test_piece_start_failed()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => 'r']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false, 'attempt_no' => null]], $res);
        $this->assertSame([], bcl_job_get($this->pdo, $job)['pieces'][0]['attempts']);
    }

    /** bcl_piece_finish: state failed 작업의 실행 중 시도도 finish 는 ok true, 시도 lost 기록 */
    public function test_piece_finish_failed_작업_기록()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => 'r']));

        $ctx['now'] = 1005;
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'lost', 'result' => '작업 취소', 'patch' => '', 'log' => [],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $after = bcl_job_get($this->pdo, $job);
        $attempt = $after['pieces'][0]['attempts'][0];
        $this->assertSame(['failed', 'lost', 1005], [$after['state'], $attempt['status'], $attempt['ended']]);
        $this->assertSame('작업 취소', file_get_contents($attempt['result_path']));
    }

    /** bcl_route_pieces_check: after 의 이름은 그 태스크 뒤에 와도 됨, 조회에 after 가 그대로 나옴 */
    public function test_job_pieces_after_저장()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [
                ['piece_id' => 'a', 'repo' => 'r', 'desc' => 'd'],
                ['piece_id' => 'b', 'repo' => 'r', 'desc' => 'd', 'after' => ['a']],
            ],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $pieces = bcl_job_get($this->pdo, $job)['pieces'];
        $this->assertSame([[], ['a']], [$pieces[0]['after'], $pieces[1]['after']]);
    }

    /** bcl_route_pieces_check: after 키가 없는 태스크는 200, 조회의 after 는 [] */
    public function test_job_pieces_after_없음()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => 'r', 'desc' => 'd']],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $this->assertSame([], bcl_job_get($this->pdo, $job)['pieces'][0]['after']);
    }

    /** bcl_route_pieces_check: after 에 등록하지 않은 태스크 이름이 있으면 400, 태스크 등록 없음 */
    public function test_job_pieces_after_없는_이름()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [
                ['piece_id' => 'a', 'repo' => 'r', 'desc' => 'd'],
                ['piece_id' => 'b', 'repo' => 'r', 'desc' => 'd', 'after' => ['x']],
            ],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'after 에 없는 태스크: x']], $res);
        $this->assertSame([], bcl_job_get($this->pdo, $job)['pieces']);
    }

    /** bcl_route_pieces_check: after 에 자기 자신이 있으면 400 */
    public function test_job_pieces_after_자기_자신()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => 'r', 'desc' => 'd', 'after' => ['a']]],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'after 에 자기 자신: a']], $res);
    }

    /** bcl_route_pieces_check: after 가 돌고 돌면 400, 사유는 after 순환: 으로 시작 */
    public function test_job_pieces_after_순환()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [
                ['piece_id' => 'a', 'repo' => 'r', 'desc' => 'd', 'after' => ['b']],
                ['piece_id' => 'b', 'repo' => 'r', 'desc' => 'd', 'after' => ['a']],
            ],
        ]));

        $this->assertSame(400, $res['status']);
        $this->assertStringStartsWith('after 순환: ', $res['data']['reason']);
    }

    /** bcl_route_pieces_check: after 에 같은 이름이 두 번 있으면 400 */
    public function test_job_pieces_after_중복()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [
                ['piece_id' => 'a', 'repo' => 'r', 'desc' => 'd'],
                ['piece_id' => 'b', 'repo' => 'r', 'desc' => 'd', 'after' => ['a', 'a']],
            ],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'after 중복: a']], $res);
    }

    /** bcl_route_pieces_check: after 의 이름은 대소문자를 구분 */
    public function test_job_pieces_after_대소문자()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [
                ['piece_id' => 'a', 'repo' => 'r', 'desc' => 'd'],
                ['piece_id' => 'b', 'repo' => 'r', 'desc' => 'd', 'after' => ['A']],
            ],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'after 에 없는 태스크: A']], $res);
    }

    /**
     * bcl_route_pieces_check: after 가 문자열 목록이 아니면 400
     * @param mixed $after
     */
    #[DataProvider('bad_after')]
    public function test_job_pieces_after_형식($after)
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => 'r', 'desc' => 'd', 'after' => $after]],
        ]));

        $this->assertSame(400, $res['status']);
        $this->assertSame([], bcl_job_get($this->pdo, $job)['pieces']);
    }

    /**
     * bcl_piece_finish: ok 를 태스크와 시도 모두에 기록
     * @param bool $ok
     */
    #[DataProvider('ok_values')]
    public function test_piece_finish_ok_저장($ok)
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [], 'ok' => $ok,
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame([$ok, $ok], [$piece['ok'], $piece['attempts'][0]['ok']]);
    }

    /** bcl_piece_finish: ok 가 없으면 태스크와 시도 모두 null */
    public function test_piece_finish_ok_없음()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame([null, null], [$piece['ok'], $piece['attempts'][0]['ok']]);
    }

    /** bcl_route_piece_finish: ok 가 bool 이 아니면 400, 시도는 running 그대로 */
    public function test_piece_finish_ok_형식()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [], 'ok' => 'yes',
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'ok 값 오류: yes']], $res);
        $this->assertSame('running', bcl_job_get($this->pdo, $job)['pieces'][0]['attempts'][0]['status']);
    }

    /** bcl_jobs_shape: 태스크의 ok 는 마지막 done 시도의 값, lost 시도의 ok 는 쓰지 않음 */
    public function test_job_get_ok_마지막_done_시도()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'lost', 'result' => '', 'patch' => '', 'log' => [], 'ok' => true,
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 2, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [], 'ok' => false,
        ]));

        $piece = bcl_job_get($this->pdo, $job)['pieces'][0];
        $this->assertSame(['lost', 'done'], [$piece['attempts'][0]['status'], $piece['attempts'][1]['status']]);
        $this->assertFalse($piece['ok']);
    }

    /** bcl_node_heartbeat: 같은 node_id 는 마지막 하트비트로 바뀌고 token_user 는 user email */
    public function testHeartbeatRecordsTokenUser()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 1, 'attempts' => ['job-1/p1/1'],
        ]));

        $ctx['now'] = 1001;
        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc2', 'addr' => '127.0.0.1:2', 'free_cpu' => 40, 'free_mem' => 30, 'running' => 0, 'attempts' => [],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $this->assertSame([[
            'node_id' => 'PC-A', 'account' => 'acc2', 'addr' => '127.0.0.1:2', 'free_cpu' => 40.0, 'free_mem' => 30, 'running' => 0, 'attempts' => [], 'last_seen' => 1001,
        ]], bcl_nodes_live($this->pdo, 1001));
        $this->assertSame(['user1@bluesoft.co.kr'], $this->pdo->query("SELECT token_user FROM bcl_nodes")->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** bcl_node_heartbeat: 살아 있는 다른 token_user 의 node_id 는 403, 노드 그대로 */
    public function testHeartbeatOtherUserLiveNode403()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));

        $ctx['now'] = 1030;
        $ctx['user'] = ['email' => 'user2@bluesoft.co.kr'];
        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc2', 'addr' => '10.0.0.9:1', 'free_cpu' => 40, 'free_mem' => 30, 'running' => 0, 'attempts' => [],
        ]));

        $this->assertSame(['status' => 403, 'data' => ['reason' => '다른 사용자의 노드']], $res);
        $this->assertSame([['user1@bluesoft.co.kr', '127.0.0.1:1', 1000]], array_map(
            fn($row) => [$row['token_user'], $row['addr'], (int)$row['last_seen']],
            $this->pdo->query("SELECT token_user, addr, last_seen FROM bcl_nodes")->fetchAll()
        ));
    }

    /** bcl_node_heartbeat: last_seen 이 BCL_NODE_TTL_S 보다 오래된 다른 token_user 의 node_id 는 넘겨받음 */
    public function testHeartbeatOtherUserStaleNodeTakenOver()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));

        $ctx['now'] = 1031;
        $ctx['user'] = ['email' => 'user2@bluesoft.co.kr'];
        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc2', 'addr' => '10.0.0.9:1', 'free_cpu' => 40, 'free_mem' => 30, 'running' => 0, 'attempts' => [],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $this->assertSame([['user2@bluesoft.co.kr', '10.0.0.9:1', 1031]], array_map(
            fn($row) => [$row['token_user'], $row['addr'], (int)$row['last_seen']],
            $this->pdo->query("SELECT token_user, addr, last_seen FROM bcl_nodes")->fetchAll()
        ));
    }

    /** bcl_node_heartbeat: 대소문자만 다른 node_id 는 다른 노드 */
    public function testHeartbeatCaseSensitiveNodeId()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'pc-a', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:2', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $this->assertSame([['PC-A', '127.0.0.1:2'], ['pc-a', '127.0.0.1:1']],
            array_map(fn($node) => [$node['node_id'], $node['addr']], bcl_nodes_live($this->pdo, 1000)));
    }

    /** bcl_nodes_live: last_seen 이 BCL_NODE_TTL_S 안인 노드만, attempts 포함 */
    public function testLiveNodesTtl()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 1, 'attempts' => ['job-1/p1/1'],
        ]));

        $live = bcl_api_handle($ctx, 'GET', '/nodes/live', '');
        $ctx['now'] = 1031;
        $gone = bcl_api_handle($ctx, 'GET', '/nodes/live', '');

        $this->assertSame(200, $live['status']);
        $this->assertSame(['PC-A'], array_column($live['data']['nodes'], 'node_id'));
        $this->assertSame(['job-1/p1/1'], $live['data']['nodes'][0]['attempts']);
        $this->assertSame(['status' => 200, 'data' => ['nodes' => []]], $gone);
    }

    /** bcl_node_heartbeat: attempts 없음 */
    public function testHeartbeatWithoutAttempts400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0,
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => '필수 값 없음: attempts']], $res);
    }

    /** bcl_route_heartbeat: node_id 형식 오류, 노드 기록 없음 */
    public function testHeartbeatBadNodeId400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A ', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'node_id 값 오류: PC-A ']], $res);
        $this->assertSame([], bcl_nodes_live($this->pdo, 1000));
    }

    /** bcl_route_heartbeat: 문자열이 아닌 account 는 400 */
    public function testHeartbeatAccountNotString400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => ['acc'], 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'account 값 오류: ["acc"]']], $res);
    }

    /** bcl_route_heartbeat: 문자열이 아닌 addr 는 400 */
    public function testHeartbeatAddrNotString400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => 8080, 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'addr 값 오류: 8080']], $res);
    }

    /** bcl_route_heartbeat: 숫자가 아닌 free_cpu 는 400 */
    public function testHeartbeatFreeCpuNotNumber400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => '50', 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'free_cpu 값 오류: 50']], $res);
    }

    /** bcl_route_heartbeat: true 인 free_mem 은 400 */
    public function testHeartbeatFreeMemBool400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => true, 'running' => 0, 'attempts' => [],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'free_mem 값 오류: 1']], $res);
    }

    /** bcl_route_heartbeat: null 인 running 은 400 */
    public function testHeartbeatRunningNull400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => 50, 'running' => null, 'attempts' => [],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'running 값 오류: null']], $res);
    }

    /** bcl_route_heartbeat: 빈 addr(태스크를 받지 않는 대기 노드)도 받아 그대로 기록 */
    public function test_heartbeat_빈_addr()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $this->assertSame([['PC-A', '']], array_map(fn($node) => [$node['node_id'], $node['addr']], bcl_nodes_live($this->pdo, 1000)));
    }

    /** bcl_route_heartbeat: 소수 free_cpu·free_mem 은 받음 */
    public function testHeartbeatFloatNumbers()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 12.5, 'free_mem' => 40.4, 'running' => 0, 'attempts' => [],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $live = bcl_nodes_live($this->pdo, 1000);
        $this->assertSame([12.5, 40], [$live[0]['free_cpu'], $live[0]['free_mem']]);
    }

    /** bcl_route_heartbeat: 목록이 아닌 attempts 는 400, 노드 기록 없음 */
    public function testHeartbeatAttemptsNotList400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => ['a' => 'job-1/p1/1'],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'attempts 값 오류: {"a":"job-1/p1/1"}']], $res);
        $this->assertSame([], bcl_nodes_live($this->pdo, 1000));
    }

    /** bcl_route_heartbeat: 문자열 목록이 아닌 attempts 는 400 */
    public function testHeartbeatAttemptsItemNotString400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => ['job-1/p1/1', 7],
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'attempts 값 오류: ["job-1/p1/1",7]']], $res);
    }

    /** bcl_route_heartbeat: 문자열인 attempts 는 400 */
    public function testHeartbeatAttemptsString400()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $res = bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '127.0.0.1:1', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => 'job-1/p1/1',
        ]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => 'attempts 값 오류: job-1/p1/1']], $res);
    }

    /**
     * 끝난 시도의 status.
     * @return array[]
     */
    public static function ended_statuses()
    {
        return ['done' => ['done'], 'lost' => ['lost']];
    }

    /** bcl_route_job_get: 요청자의 살아 있는 노드가 있으면 peer_key 는 그 작업의 값, bot_token 키는 null */
    public function test_job_get_peer_key_살아_있는_노드()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'other@bluesoft.co.kr', [], 'i');

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job, '');

        $this->assertSame(200, $res['status']);
        $this->assertSame($this->pdo->query("SELECT peer_key FROM bcl_jobs WHERE job_key = '{$job}'")->fetchColumn(), $res['data']['peer_key']);
        $this->assertArrayHasKey('bot_token', $res['data']);
        $this->assertNull($res['data']['bot_token']);
    }

    /** bcl_route_job_get: 요청자의 노드가 없으면 다른 사용자의 노드가 살아 있어도 peer_key·bot_token null */
    public function test_job_get_peer_key_노드_없음()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $other = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($other, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job, '');

        $this->assertSame([null, null], [$res['data']['peer_key'], $res['data']['bot_token']]);
    }

    /** bcl_route_job_get: 요청자의 노드 last_seen 이 now - BCL_NODE_TTL_S 이면 peer_key, 1초 더 지나면 null */
    public function test_job_get_peer_key_TTL_지남()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');

        $ctx['now'] = 1030;
        $live = bcl_api_handle($ctx, 'GET', '/jobs/' . $job, '');
        $ctx['now'] = 1031;
        $gone = bcl_api_handle($ctx, 'GET', '/jobs/' . $job, '');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $live['data']['peer_key']);
        $this->assertNull($gone['data']['peer_key']);
    }

    /** bcl_route_job_get: 토큰이 아닌 로그인 세션 요청은 살아 있는 리더 노드의 주인이라도 peer_key·bot_token null */
    public function test_job_get_세션_요청()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => false];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job, '');

        $this->assertTrue(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $job));
        $this->assertSame([null, null], [$res['data']['peer_key'], $res['data']['bot_token']]);
    }

    /** bcl_route_job_get: 요청자의 살아 있는 노드가 리더면 bot_token 은 그 작업의 임시 토큰 */
    public function test_job_get_bot_token_리더()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'other@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job, '');

        $this->assertMatchesRegularExpression('/^iwk_[0-9a-f]{64}$/D', $res['data']['bot_token']);
        $this->assertSame(portal_api_temp_token_get($this->pdo, 'bluecluster:' . $job, 1000), $res['data']['bot_token']);
    }

    /** bcl_route_job_get: 요청자가 시작한 running 시도가 요청자의 살아 있는 노드에 있으면 리더가 아니어도 bot_token */
    public function test_job_get_bot_token_running_시도()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $leader = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $worker = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($leader, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($worker, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '10.0.0.2:47800', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        bcl_api_handle($worker, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($worker, 'GET', '/jobs/' . $job, '');

        $this->assertMatchesRegularExpression('/^iwk_[0-9a-f]{64}$/D', $res['data']['bot_token']);
        $this->assertSame(portal_api_temp_token_get($this->pdo, 'bluecluster:' . $job, 1000), $res['data']['bot_token']);
    }

    /** bcl_route_job_get: 요청자의 살아 있는 노드에서 도는 시도라도 token_user 가 다른 사용자면 bot_token null */
    public function test_job_get_bot_token_다른_주인_running()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $leader = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $owner = ['pdo' => $this->pdo, 'user' => ['email' => 'user3@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($leader, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($owner, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-C', 'account' => 'acc', 'addr' => '10.0.0.3:47800', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $this->pdo->exec("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, token_user, status, started)
            SELECT id, 1, 'PC-C', 'acc', 'user2@bluesoft.co.kr', 'running', 1000 FROM bcl_pieces WHERE piece_key = 'p1'");

        $res = bcl_api_handle($owner, 'GET', '/jobs/' . $job, '');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $res['data']['peer_key']);
        $this->assertNull($res['data']['bot_token']);
    }

    /** bcl_route_job_get: 요청자의 시도가 done·lost 로 끝났으면 bot_token null */
    #[DataProvider('ended_statuses')]
    public function test_job_get_bot_token_시도_끝남($status)
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $leader = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $worker = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($leader, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($worker, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '10.0.0.2:47800', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        bcl_api_handle($worker, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        $finished = bcl_api_handle($worker, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => $status, 'result' => 'r', 'patch' => '', 'log' => [],
        ]));

        $res = bcl_api_handle($worker, 'GET', '/jobs/' . $job, '');

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $finished);
        $this->assertNull($res['data']['bot_token']);
    }

    /** bcl_route_job_get: 리더도 시도도 아닌 살아 있는 노드의 주인은 peer_key 만 받고 bot_token null */
    public function test_job_get_bot_token_참여_안_함()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $leader = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $other = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($leader, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($other, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '10.0.0.2:47800', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));

        $res = bcl_api_handle($other, 'GET', '/jobs/' . $job, '');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $res['data']['peer_key']);
        $this->assertNull($res['data']['bot_token']);
    }

    /** bcl_route_job_get: 봇 계정이 없으면 리더가 되어도 임시 토큰 행이 없고 bot_token null */
    public function test_job_get_bot_token_봇_없음()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        $claim = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job, '');

        $this->assertSame(['ok' => true, 'leader' => 'PC-A', 'epoch' => 1], $claim['data']);
        $this->assertFalse(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $job));
        $this->assertNull($res['data']['bot_token']);
    }

    /** bcl_route_job_get: 리더 노드의 last_seen 이 BCL_NODE_TTL_S 를 넘으면 bot_token null, 토큰 행은 그대로 */
    public function test_job_get_bot_token_리더_노드_죽음()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $ctx['now'] = 1031;
        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job, '');

        $this->assertNull($res['data']['bot_token']);
        $this->assertTrue(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $job));
    }

    /** bcl_job_claim: 리스가 끝나 다른 노드가 리더가 되어도 같은 임시 토큰, 행 하나 */
    public function test_job_claim_재선출_같은_토큰()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        $before = portal_api_temp_token_get($this->pdo, 'bluecluster:' . $job, 1000);

        $ctx['now'] = 1030;
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $claim = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-B']));
        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job, '');

        $this->assertSame(['ok' => true, 'leader' => 'PC-B', 'epoch' => 2], $claim['data']);
        $this->assertMatchesRegularExpression('/^iwk_[0-9a-f]{64}$/D', $before);
        $this->assertSame($before, $res['data']['bot_token']);
        $this->assertSame(1, (int)$this->pdo->query("SELECT COUNT(*) FROM portal_api_temp_token")->fetchColumn());
    }

    /** bcl_job_claim: 임시 토큰은 봇 계정 user_id, ref bluecluster:<job_id>, 만료 now + BCL_BOT_TOKEN_TTL_S(43200) */
    public function test_job_claim_만료_시각()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));

        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $row = $this->pdo->query("SELECT user_id, ref, created_at, expires_at FROM portal_api_temp_token")->fetch();
        $this->assertSame(
            ['user_id' => 900, 'ref' => 'bluecluster:' . $job, 'created_at' => portal_bot_datetime(1000), 'expires_at' => portal_bot_datetime(1000 + 43200)],
            ['user_id' => (int)$row['user_id'], 'ref' => $row['ref'], 'created_at' => $row['created_at'], 'expires_at' => $row['expires_at']]
        );
    }

    /** bcl_job_claim: 임시 토큰이 만료된 뒤 다른 노드가 리더가 되어도 다시 발급하지 않고 bot_token null */
    public function test_job_claim_만료_뒤_재선출()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        $hash = $this->pdo->query("SELECT token_hash FROM portal_api_temp_token")->fetchColumn();

        $ctx['now'] = 1000 + 43200;
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $claim = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-B']));
        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job, '');

        $this->assertSame(['ok' => true, 'leader' => 'PC-B', 'epoch' => 2], $claim['data']);
        $this->assertNull($res['data']['bot_token']);
        $this->assertSame([$hash], $this->pdo->query("SELECT token_hash FROM portal_api_temp_token")->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** bcl_job_claim: 거절된 claim 은 발급하지 않고, 행이 없는 작업은 다음에 성공한 claim 에서 발급 */
    public function test_job_claim_거절_발급_안_함()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");

        $ctx['now'] = 1001;
        $held = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-B']));
        $issuedWhenHeld = portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $job);
        $ctx['now'] = 1030;
        $won = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-B']));

        $this->assertSame([false, true], [$held['data']['ok'], $won['data']['ok']]);
        $this->assertFalse($issuedWhenHeld);
        $this->assertTrue(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $job));
    }

    /** bcl_job_finish: 작업을 끝내면 그 작업의 임시 토큰 행을 지움 */
    public function test_job_finish_토큰_삭제()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/finish', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'summary' => 's']));

        $this->assertSame(['ok' => true], $res['data']);
        $this->assertFalse(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $job));
    }

    /** bcl_job_finish: 거절된 finish 는 임시 토큰 행 그대로 */
    public function test_job_finish_거절_토큰_그대로()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/finish', json_encode(['node_id' => 'PC-B', 'epoch' => 1, 'summary' => 's']));

        $this->assertSame(['ok' => false], $res['data']);
        $this->assertTrue(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $job));
    }

    /** bcl_job_fail: 작업을 실패로 닫으면 그 작업의 임시 토큰 행을 지움 */
    public function test_job_fail_토큰_삭제()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => '태스크 나누기 실패']));

        $this->assertSame(['ok' => true], $res['data']);
        $this->assertFalse(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $job));
    }

    /** bcl_job_cancel: claim 때 발급된 임시 토큰 행을 화면 취소가 지움 */
    public function test_job_cancel_발급된_토큰_삭제()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        $issued = portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $job);

        bcl_job_cancel($this->pdo, $job, 'user1@bluesoft.co.kr', false, 1001);

        $this->assertTrue($issued);
        $this->assertFalse(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $job));
    }

    /** bcl_job_claim: 다른 사용자의 살아 있는 node_id 로는 ok false, leader null, epoch 0 그대로 */
    public function test_job_claim_다른_사용자_노드()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $other = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($other, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-B']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false, 'leader' => null, 'epoch' => 0]], $res);
        $this->assertSame([null, 0], [bcl_job_get($this->pdo, $job)['leader'], bcl_job_get($this->pdo, $job)['epoch']]);
    }

    /** bcl_job_claim: last_seen 이 now - BCL_NODE_TTL_S 보다 오래된 자기 node_id 는 ok false */
    public function test_job_claim_죽은_노드()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');

        $ctx['now'] = 1031;
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $this->assertSame(['ok' => false, 'leader' => null, 'epoch' => 0], $res['data']);
    }

    /** bcl_job_claim: 하트비트를 보낸 적 없는 node_id 는 ok false, 임시 토큰 발급 안 함 */
    public function test_job_claim_하트비트_없는_노드()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-Z']));

        $this->assertSame(['ok' => false, 'leader' => null, 'epoch' => 0], $res['data']);
        $this->assertFalse(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $job));
    }

    /** bcl_job_claim: 성공하면 leader_user 가 요청자, 다른 사용자가 다시 차지하면 그 사용자로 바뀜 */
    public function test_job_claim_leader_user()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $other = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        bcl_api_handle($other, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');

        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        $first = $this->pdo->query("SELECT leader_user FROM bcl_jobs WHERE job_key = '{$job}'")->fetchColumn();
        $other['now'] = 1030;
        $claim = bcl_api_handle($other, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-B']));
        $second = $this->pdo->query("SELECT leader_user FROM bcl_jobs WHERE job_key = '{$job}'")->fetchColumn();

        $this->assertTrue($claim['data']['ok']);
        $this->assertSame(['user1@bluesoft.co.kr', 'user2@bluesoft.co.kr'], [$first, $second]);
    }

    /** bcl_job_lease: 현재 리더 node_id·epoch 라도 leader_user 가 아닌 사용자면 ok false, lease_until 그대로 */
    public function test_job_lease_리더_주인_아님()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $other = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1010, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($other, 'POST', '/jobs/' . $job . '/lease', json_encode(['node_id' => 'PC-A', 'epoch' => 1]));

        $this->assertSame(['ok' => false], $res['data']);
        $this->assertSame(1030, bcl_job_get($this->pdo, $job)['lease_until']);
    }

    /** bcl_job_pieces: 현재 리더 node_id·epoch 라도 leader_user 가 아닌 사용자면 ok false, 태스크 없음 */
    public function test_job_pieces_리더_주인_아님()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $other = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($other, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => '', 'desc' => 'd']],
        ]));

        $this->assertSame(['ok' => false], $res['data']);
        $this->assertSame([], bcl_job_get($this->pdo, $job)['pieces']);
    }

    /** bcl_job_finish: 현재 리더 node_id·epoch 라도 leader_user 가 아닌 사용자면 ok false, state open */
    public function test_job_finish_리더_주인_아님()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $other = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($other, 'POST', '/jobs/' . $job . '/finish', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'summary' => 's']));

        $this->assertSame(['ok' => false], $res['data']);
        $this->assertSame('open', bcl_job_get($this->pdo, $job)['state']);
    }

    /** bcl_job_fail: 현재 리더 node_id·epoch 라도 leader_user 가 아닌 사용자면 ok false, state open */
    public function test_job_fail_리더_주인_아님()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $other = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $res = bcl_api_handle($other, 'POST', '/jobs/' . $job . '/fail', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'reason' => 'r']));

        $this->assertSame(['ok' => false], $res['data']);
        $this->assertSame('open', bcl_job_get($this->pdo, $job)['state']);
    }

    /** bcl_piece_close: 현재 리더 node_id·epoch 라도 leader_user 가 아닌 사용자면 ok false, 시도 running 그대로 */
    public function test_piece_close_리더_주인_아님()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $other = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-A', 'account' => 'acc']));

        $res = bcl_api_handle($other, 'POST', '/jobs/' . $job . '/pieces/p1/close', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'attempt_no' => 1, 'status' => 'lost']));

        $this->assertSame(['ok' => false], $res['data']);
        $this->assertSame('running', bcl_job_get($this->pdo, $job)['pieces'][0]['attempts'][0]['status']);
    }

    /** bcl_piece_start: 다른 사용자의 살아 있는 node_id 로는 ok false, attempt_no null, 시도 없음 */
    public function test_piece_start_다른_사용자_노드()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $starter = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $owner = ['pdo' => $this->pdo, 'user' => ['email' => 'user3@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        bcl_api_handle($owner, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-C', 'account' => 'acc', 'addr' => '10.0.0.3:47800', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => '', 'desc' => 'd']],
        ]));

        $res = bcl_api_handle($starter, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-C', 'account' => 'acc']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false, 'attempt_no' => null]], $res);
        $this->assertSame(['pending', []], [bcl_job_get($this->pdo, $job)['pieces'][0]['state'], bcl_job_get($this->pdo, $job)['pieces'][0]['attempts']]);
    }

    /** bcl_piece_start: last_seen 이 now - BCL_NODE_TTL_S 보다 오래된 자기 node_id 는 ok false, attempt_no null */
    public function test_piece_start_죽은_노드()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $worker = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 990, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($worker, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '10.0.0.2:47800', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => '', 'desc' => 'd']],
        ]));

        $worker['now'] = 1021;
        $res = bcl_api_handle($worker, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $this->assertSame(['ok' => false, 'attempt_no' => null], $res['data']);
    }

    /** bcl_route_job_get: 죽은 리더 node_id 를 다른 사용자가 하트비트로 넘겨받아도 leader_user 가 아니라 bot_token null */
    public function test_job_get_bot_token_리더_이름_넘겨받음()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $taker = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1031, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $beat = bcl_api_handle($taker, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $res = bcl_api_handle($taker, 'GET', '/jobs/' . $job, '');

        $this->assertSame(['ok' => true], $beat['data']);
        $this->assertSame('PC-A', $res['data']['leader']);
        $this->assertNull($res['data']['bot_token']);
    }

    /** bcl_route_job_get: 요청자의 running 시도 노드 PC-B 가 죽으면 다른 살아 있는 노드 PC-C 가 있어도 bot_token null */
    public function test_job_get_bot_token_시도_노드_죽음()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $leader = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $worker = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($leader, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        bcl_api_handle($worker, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '10.0.0.2:47800', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => '', 'desc' => 'd']],
        ]));
        $start = bcl_api_handle($worker, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $worker['now'] = 1031;
        bcl_api_handle($worker, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-C', 'account' => 'acc', 'addr' => '10.0.0.3:47800', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $res = bcl_api_handle($worker, 'GET', '/jobs/' . $job, '');

        $this->assertSame(['ok' => true, 'attempt_no' => 1], $start['data']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $res['data']['peer_key']);
        $this->assertNull($res['data']['bot_token']);
    }

    /** bcl_route_job_get: 다른 작업 X 에 running 시도가 있어도 작업 Y 의 bot_token 은 null */
    public function test_job_get_bot_token_다른_작업_시도()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $leader = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $worker = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($leader, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        bcl_api_handle($worker, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '10.0.0.2:47800', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $x = bcl_job_create($this->pdo, 'x', 'user1@bluesoft.co.kr', [], 'i');
        $y = bcl_job_create($this->pdo, 'y', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($leader, 'POST', '/jobs/' . $x . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($leader, 'POST', '/jobs/' . $y . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($leader, 'POST', '/jobs/' . $x . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => '', 'desc' => 'd']],
        ]));
        $start = bcl_api_handle($worker, 'POST', '/jobs/' . $x . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($worker, 'GET', '/jobs/' . $y, '');

        $this->assertSame(['ok' => true, 'attempt_no' => 1], $start['data']);
        $this->assertTrue(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $y));
        $this->assertNull($res['data']['bot_token']);
    }

    /** bcl_route_job_get: running 시도의 살아 있는 노드라도 임시 토큰이 만료되면 bot_token null */
    public function test_job_get_bot_token_시도_만료()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $leader = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $worker = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($leader, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        bcl_api_handle($worker, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '10.0.0.2:47800', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($worker, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        $before = bcl_api_handle($worker, 'GET', '/jobs/' . $job, '');

        $worker['now'] = 1000 + 43200;
        bcl_api_handle($worker, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-B', 'account' => 'acc', 'addr' => '10.0.0.2:47800', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 1, 'attempts' => [],
        ]));
        $res = bcl_api_handle($worker, 'GET', '/jobs/' . $job, '');

        $this->assertMatchesRegularExpression('/^iwk_[0-9a-f]{64}$/D', $before['data']['bot_token']);
        $this->assertNull($res['data']['bot_token']);
    }

    /** bcl_route_jobs_open: 요청자의 살아 있는 노드가 있으면 작업마다 peer_key, 비어 있던 작업은 채움 */
    public function test_jobs_open_peer_key()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-old', '옛 작업', 'a@bluesoft.co.kr', '[]', '지시', 100)");

        $res = bcl_api_handle($ctx, 'GET', '/jobs/open', '');

        $stored = $this->pdo->query("SELECT job_key, peer_key FROM bcl_jobs")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame([$job => $stored[$job], 'job-old' => $stored['job-old']], array_column($res['data']['jobs'], 'peer_key', 'job_id'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $stored['job-old']);
    }

    /** bcl_route_jobs_open: 요청자의 살아 있는 노드가 없으면 작업마다 peer_key null */
    public function test_jobs_open_peer_key_노드_없음()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');

        $res = bcl_api_handle($ctx, 'GET', '/jobs/open', '');

        $this->assertSame([$job => null], array_column($res['data']['jobs'], 'peer_key', 'job_id'));
    }

    /** bcl_route_jobs_open: 토큰이 아닌 로그인 세션 요청은 살아 있는 노드의 주인이라도 peer_key null */
    public function test_jobs_open_세션_요청()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => false];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');

        $res = bcl_api_handle($ctx, 'GET', '/jobs/open', '');

        $this->assertSame([$job => null], array_column($res['data']['jobs'], 'peer_key', 'job_id'));
    }

    /** bcl_route_jobs_open: 리더 노드의 주인이 불러도 작업에 bot_token 키가 없음 */
    public function test_jobs_open_bot_token_없음()
    {
        $this->pdo->exec("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (900, 'me,tasksheet.read', 'admin@bluesoft.co.kr', '2026-11-30 00:00:00')");
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode([
            'node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => [],
        ]));
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        $ctx['now'] = 1030;
        $res = bcl_api_handle($ctx, 'GET', '/jobs/open', '');

        $this->assertSame([$job], array_column($res['data']['jobs'], 'job_id'));
        $this->assertArrayNotHasKey('bot_token', $res['data']['jobs'][0]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $res['data']['jobs'][0]['peer_key']);
    }

    /** bcl_route_piece_result: 실행 중인 시도가 있는 주인은 끝난 태스크의 결과 본문 조회 */
    public function test_piece_result_실행_중인_주인()
    {
        $leader = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $worker = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($leader, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => '', 'desc' => 'd'], ['piece_id' => 'b', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($worker, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($worker, 'POST', '/jobs/' . $job . '/pieces/a/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        bcl_api_handle($worker, 'POST', '/jobs/' . $job . '/pieces/a/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '가나다', 'patch' => '', 'log' => [], 'ok' => true,
        ]));
        bcl_api_handle($worker, 'POST', '/jobs/' . $job . '/pieces/b/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($worker, 'GET', '/jobs/' . $job . '/pieces/a/result', '');

        $this->assertSame(200, $res['status']);
        $this->assertSame(['piece_id' => 'a', 'attempt_no' => 1, 'ok' => true, 'result' => '가나다', 'truncated' => false], $res['data']);
    }

    /** bcl_route_piece_result: 리더 주인도 결과 본문 조회 */
    public function test_piece_result_리더()
    {
        $leader = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $worker = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($leader, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($worker, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($worker, 'POST', '/jobs/' . $job . '/pieces/a/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        bcl_api_handle($worker, 'POST', '/jobs/' . $job . '/pieces/a/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => 'abc', 'patch' => '', 'log' => [],
        ]));

        $res = bcl_api_handle($leader, 'GET', '/jobs/' . $job . '/pieces/a/result', '');

        $this->assertSame(200, $res['status']);
        $this->assertSame(['piece_id' => 'a', 'attempt_no' => 1, 'ok' => null, 'result' => 'abc', 'truncated' => false], $res['data']);
    }

    /** bcl_route_piece_result: 살아 있는 노드가 있어도 리더도 아니고 실행 중인 시도도 없는 주인은 403 */
    public function test_piece_result_다른_주인()
    {
        $leader = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $other = ['pdo' => $this->pdo, 'user' => ['email' => 'user3@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($leader, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/pieces/a/start', json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/pieces/a/finish', json_encode([
            'node_id' => 'PC-A', 'attempt_no' => 1, 'status' => 'done', 'result' => 'abc', 'patch' => '', 'log' => [],
        ]));
        bcl_api_handle($other, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-C', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));

        $res = bcl_api_handle($other, 'GET', '/jobs/' . $job . '/pieces/a/result', '');

        $this->assertSame(['status' => 403, 'data' => ['reason' => '결과를 볼 수 없음']], $res);
    }

    /** bcl_route_piece_result: 토큰이 아닌 로그인 세션 요청은 리더 주인이라도 403 */
    public function test_piece_result_세션_요청()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/a/start', json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/a/finish', json_encode([
            'node_id' => 'PC-A', 'attempt_no' => 1, 'status' => 'done', 'result' => 'abc', 'patch' => '', 'log' => [],
        ]));

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job . '/pieces/a/result', '');

        $this->assertSame(['status' => 403, 'data' => ['reason' => '결과를 볼 수 없음']], $res);
    }

    /** bcl_route_piece_result: done 시도가 없는 pending 태스크는 404 */
    public function test_piece_result_끝난_시도_없음()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => '', 'desc' => 'd']],
        ]));

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job . '/pieces/a/result', '');

        $this->assertSame(['status' => 404, 'data' => ['reason' => '끝난 시도 없음']], $res);
    }

    /** bcl_route_piece_result: 없는 태스크는 404 없는 태스크 */
    public function test_piece_result_없는_태스크()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job . '/pieces/zz/result', '');

        $this->assertSame(['status' => 404, 'data' => ['reason' => '없는 태스크']], $res);
    }

    /** bcl_route_piece_result: 없는 작업은 404 */
    public function test_piece_result_없는_작업()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];

        $res = bcl_api_handle($ctx, 'GET', '/jobs/nojob/pieces/a/result', '');

        $this->assertSame(404, $res['status']);
    }

    /** bcl_route_piece_result: done 시도가 여럿이거나 lost 가 섞이면 attempt_no 가 가장 큰 done 시도 */
    public function test_piece_result_마지막_done_시도()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/a/start', json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/a/finish', json_encode([
            'node_id' => 'PC-A', 'attempt_no' => 1, 'status' => 'lost', 'result' => 'x', 'patch' => '', 'log' => [],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/a/start', json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/a/finish', json_encode([
            'node_id' => 'PC-A', 'attempt_no' => 2, 'status' => 'done', 'result' => 'y', 'patch' => '', 'log' => [],
        ]));

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job . '/pieces/a/result', '');

        $this->assertSame(200, $res['status']);
        $this->assertSame(['y', 2], [$res['data']['result'], $res['data']['attempt_no']]);
    }

    /** bcl_route_piece_result: 결과가 빈 글이어도 200 */
    public function test_piece_result_빈_결과()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/a/start', json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/a/finish', json_encode([
            'node_id' => 'PC-A', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job . '/pieces/a/result', '');

        $this->assertSame(200, $res['status']);
        $this->assertSame(['', false], [$res['data']['result'], $res['data']['truncated']]);
    }

    /** bcl_route_piece_result: 결과 파일이 지워졌으면 빈 글 */
    public function test_piece_result_파일_없음()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/a/start', json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/a/finish', json_encode([
            'node_id' => 'PC-A', 'attempt_no' => 1, 'status' => 'done', 'result' => 'abc', 'patch' => '', 'log' => [],
        ]));
        unlink($this->filesDir . '/' . $job . '/a-1.result.txt');

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job . '/pieces/a/result', '');

        $this->assertSame(200, $res['status']);
        $this->assertSame(['', false], [$res['data']['result'], $res['data']['truncated']]);
    }

    /** bcl_route_piece_result: 상한을 넘는 결과는 뒤쪽 BCL_RESULT_MAX_BYTES 바이트만 */
    public function test_piece_result_상한_넘음()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => '', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/a/start', json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/a/finish', json_encode([
            'node_id' => 'PC-A', 'attempt_no' => 1, 'status' => 'done', 'result' => str_repeat('가', 30000), 'patch' => '', 'log' => [],
        ]));

        $res = bcl_api_handle($ctx, 'GET', '/jobs/' . $job . '/pieces/a/result', '');

        $this->assertSame(200, $res['status']);
        $this->assertTrue($res['data']['truncated']);
        $this->assertSame(str_repeat('가', 21845), $res['data']['result']);
    }

    /** bcl_files_tail: 상한 안의 글은 그대로 */
    public function test_bcl_files_tail_상한_안()
    {
        $this->assertSame(['text' => 'abc', 'truncated' => false], bcl_files_tail('abc', 3));
    }

    /** bcl_files_tail: 상한을 넘으면 뒤쪽을 남김 */
    public function test_bcl_files_tail_뒤쪽_남김()
    {
        $this->assertSame(['text' => 'cdef', 'truncated' => true], bcl_files_tail('abcdef', 4));
    }

    /** bcl_files_tail: 글자 중간에서 자르지 않음 */
    public function test_bcl_files_tail_글자_경계()
    {
        $this->assertSame(['text' => '다', 'truncated' => true], bcl_files_tail('가나다', 4));
    }

    /** bcl_files_dir: config 의 bluecluster.files_dir */
    public function testFilesDirFromConfig()
    {
        $this->assertSame('/data/bcl', bcl_files_dir(['bluecluster' => ['files_dir' => '/data/bcl/']]));
    }

    /** bcl_files_dir: bluecluster.files_dir 가 없으면 /var/www/iworks-data/bluecluster */
    /** bcl_route_job_pieces: 태스크의 model·effort 를 저장하고 revise 로 더한 태스크도 저장 */
    public function test_pieces_model_effort()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));

        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => '', 'desc' => 'd', 'model' => 'opus', 'effort' => 'high']]]));
        bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/revise", json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'add' => [['piece_id' => 'b', 'repo' => '', 'desc' => 'd', 'model' => 'haiku', 'effort' => 'low']], 'remove' => [], 'after' => []]));

        $pieces = bcl_api_handle($ctx, 'GET', '/jobs/' . $job, '')['data']['pieces'];
        $this->assertSame([['opus', 'high'], ['haiku', 'low']], array_map(fn($piece) => [$piece['model'], $piece['effort']], $pieces));
    }

    /** bcl_route_piece_check: 목록에 없는 태스크 model·effort 는 400 */
    #[DataProvider('bad_piece_choices')]
    public function test_pieces_model_effort_값_오류($choice, $reason)
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', [], 'i');

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'a', 'repo' => '', 'desc' => 'd'] + $choice]]));

        $this->assertSame(['status' => 400, 'data' => ['reason' => $reason]], $res);
    }

    public static function bad_piece_choices()
    {
        return [
            'model 모르는 이름' => [['model' => 'gpt'], 'model 값 오류: gpt'],
            'model auto' => [['model' => 'auto'], 'model 값 오류: auto'],
            'effort 모르는 이름' => [['effort' => 'huge'], 'effort 값 오류: huge'],
            'effort auto' => [['effort' => 'auto'], 'effort 값 오류: auto'],
        ];
    }

    /** bcl_job_result: 노드가 없는 직원의 summary·태스크별 마지막 done 시도 결과 조회 */
    public function test_job_result()
    {
        $leader = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $reader = ['pdo' => $this->pdo, 'user' => ['email' => 'user2@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json', 'via_token' => true];
        $job = bcl_job_create($this->pdo, '제목', 'user1@bluesoft.co.kr', [], 'i');
        bcl_api_handle($leader, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($leader, 'POST', '/jobs/' . $job . '/pieces', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [
            ['piece_id' => 'a', 'repo' => '', 'desc' => 'da'], ['piece_id' => 'b', 'repo' => '', 'desc' => 'db'], ['piece_id' => 'c', 'repo' => '', 'desc' => 'dc'],
        ]]));
        bcl_api_handle($leader, 'POST', "/jobs/{$job}/pieces/a/start", json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
        bcl_api_handle($leader, 'POST', "/jobs/{$job}/pieces/a/finish", json_encode(['node_id' => 'PC-A', 'attempt_no' => 1, 'status' => 'lost', 'result' => '시간 초과', 'patch' => '', 'log' => []]));
        bcl_api_handle($leader, 'POST', "/jobs/{$job}/pieces/a/start", json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
        bcl_api_handle($leader, 'POST', "/jobs/{$job}/pieces/a/finish", json_encode(['node_id' => 'PC-A', 'attempt_no' => 2, 'status' => 'done', 'result' => '가나다', 'patch' => '', 'log' => [], 'ok' => true]));
        bcl_api_handle($leader, 'POST', "/jobs/{$job}/pieces/revise", json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'add' => [], 'remove' => ['c'], 'after' => []]));
        bcl_api_handle($leader, 'POST', "/jobs/{$job}/finish", json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'summary' => '## 결론']));

        $res = bcl_api_handle($reader, 'GET', "/jobs/{$job}/result", '');

        $this->assertSame(['status' => 200, 'data' => [
            'job_id' => $job, 'title' => '제목', 'submitter' => 'user1@bluesoft.co.kr', 'state' => 'done', 'summary' => '## 결론', 'fail_reason' => null,
            'pieces' => [
                ['piece_id' => 'a', 'desc' => 'da', 'state' => 'done', 'ok' => true, 'attempt_no' => 2, 'result' => '가나다', 'truncated' => false],
                ['piece_id' => 'b', 'desc' => 'db', 'state' => 'pending', 'ok' => null, 'attempt_no' => null, 'result' => null, 'truncated' => false],
            ],
        ]], $res);
    }

    /** bcl_job_result: 없는 작업은 404 */
    public function test_job_result_없는_작업()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $this->assertSame(['status' => 404, 'data' => ['reason' => '등록되지 않은 작업']], bcl_api_handle($ctx, 'GET', '/jobs/job-999999/result', ''));
    }

    /** bcl_job_result: 로그인하지 않은 요청은 401 */
    public function test_job_result_로그인_안_함()
    {
        $ctx = ['pdo' => null, 'user' => null, 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];

        $this->assertSame(401, bcl_api_handle($ctx, 'GET', '/jobs/job-1/result', '')['status']);
    }

    /** bcl_job_revise: pending·실패한 태스크를 빼고 새 태스크를 더하며 after 를 바꿈 */
    public function test_job_revise_나누기()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [
            ['piece_id' => 'done', 'repo' => '', 'desc' => 'd'],
            ['piece_id' => 'failed', 'repo' => '', 'desc' => 'd'],
            ['piece_id' => 'running', 'repo' => '', 'desc' => 'd'],
            ['piece_id' => 'big', 'repo' => '', 'desc' => 'd', 'after' => ['done']],
            ['piece_id' => 'last', 'repo' => '', 'desc' => 'd', 'after' => ['big']],
        ]]));
        foreach (['done' => true, 'failed' => false] as $piece => $ok) {
            bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/{$piece}/start", json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
            bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/{$piece}/finish", json_encode(['node_id' => 'PC-A', 'attempt_no' => 1, 'status' => 'done', 'result' => 'x', 'patch' => '', 'log' => [], 'ok' => $ok]));
        }
        bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/running/start", json_encode(['node_id' => 'PC-A', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/revise", json_encode(['node_id' => 'PC-A', 'epoch' => 1,
            'add' => [['piece_id' => 'big-1', 'repo' => '', 'desc' => '앞 절반', 'after' => ['done']], ['piece_id' => 'big-2', 'repo' => '', 'desc' => '뒤 절반', 'after' => ['done']]],
            'remove' => ['big', 'failed'], 'after' => ['last' => ['big-1', 'big-2']],
        ]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true]], $res);
        $pieces = bcl_api_handle($ctx, 'GET', '/jobs/' . $job, '')['data']['pieces'];
        $this->assertSame(['done' => [], 'running' => [], 'last' => ['big-1', 'big-2'], 'big-1' => ['done'], 'big-2' => ['done']], array_column($pieces, 'after', 'piece_id'));
        $states = array_column(bcl_job_get($this->pdo, $job)['pieces'], 'state', 'piece_id');
        $this->assertSame(['removed', 'removed'], [$states['big'], $states['failed']]);
    }

    /** bcl_job_revise: 뺀 태스크는 start 할 수 없음 */
    public function test_job_revise_뺀_태스크_시작()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [
            ['piece_id' => 'done', 'repo' => '', 'desc' => 'd'],
            ['piece_id' => 'failed', 'repo' => '', 'desc' => 'd'],
            ['piece_id' => 'running', 'repo' => '', 'desc' => 'd'],
            ['piece_id' => 'big', 'repo' => '', 'desc' => 'd', 'after' => ['done']],
            ['piece_id' => 'last', 'repo' => '', 'desc' => 'd', 'after' => ['big']],
        ]]));
        foreach (['done' => true, 'failed' => false] as $piece => $ok) {
            bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/{$piece}/start", json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
            bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/{$piece}/finish", json_encode(['node_id' => 'PC-A', 'attempt_no' => 1, 'status' => 'done', 'result' => 'x', 'patch' => '', 'log' => [], 'ok' => $ok]));
        }
        bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/running/start", json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/revise", json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'add' => [], 'remove' => ['big', 'last'], 'after' => []]));

        $res = bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/big/start", json_encode(['node_id' => 'PC-A', 'account' => 'acc']));

        $this->assertSame(['ok' => false, 'attempt_no' => null], $res['data']);
    }

    /** bcl_job_revise: 리더가 아닌 epoch 이면 ok false, 태스크 그대로 */
    public function test_job_revise_옛_epoch()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [
            ['piece_id' => 'done', 'repo' => '', 'desc' => 'd'],
            ['piece_id' => 'failed', 'repo' => '', 'desc' => 'd'],
            ['piece_id' => 'running', 'repo' => '', 'desc' => 'd'],
            ['piece_id' => 'big', 'repo' => '', 'desc' => 'd', 'after' => ['done']],
            ['piece_id' => 'last', 'repo' => '', 'desc' => 'd', 'after' => ['big']],
        ]]));
        foreach (['done' => true, 'failed' => false] as $piece => $ok) {
            bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/{$piece}/start", json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
            bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/{$piece}/finish", json_encode(['node_id' => 'PC-A', 'attempt_no' => 1, 'status' => 'done', 'result' => 'x', 'patch' => '', 'log' => [], 'ok' => $ok]));
        }
        bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/running/start", json_encode(['node_id' => 'PC-A', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/revise", json_encode(['node_id' => 'PC-A', 'epoch' => 0, 'add' => [], 'remove' => ['last'], 'after' => []]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => false]], $res);
        $this->assertSame('pending', array_column(bcl_job_get($this->pdo, $job)['pieces'], 'state', 'piece_id')['last']);
    }

    /** bcl_job_revise: 받을 수 없는 변경이면 400, 아무것도 바꾸지 않음 */
    #[DataProvider('bad_revisions')]
    public function test_job_revise_거절($change, $reason)
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode(['node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [
            ['piece_id' => 'done', 'repo' => '', 'desc' => 'd'],
            ['piece_id' => 'failed', 'repo' => '', 'desc' => 'd'],
            ['piece_id' => 'running', 'repo' => '', 'desc' => 'd'],
            ['piece_id' => 'big', 'repo' => '', 'desc' => 'd', 'after' => ['done']],
            ['piece_id' => 'last', 'repo' => '', 'desc' => 'd', 'after' => ['big']],
        ]]));
        foreach (['done' => true, 'failed' => false] as $piece => $ok) {
            bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/{$piece}/start", json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
            bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/{$piece}/finish", json_encode(['node_id' => 'PC-A', 'attempt_no' => 1, 'status' => 'done', 'result' => 'x', 'patch' => '', 'log' => [], 'ok' => $ok]));
        }
        bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/running/start", json_encode(['node_id' => 'PC-A', 'account' => 'acc']));
        $before = bcl_job_get($this->pdo, $job)['pieces'];

        $res = bcl_api_handle($ctx, 'POST', "/jobs/{$job}/pieces/revise", json_encode(['node_id' => 'PC-A', 'epoch' => 1] + $change + ['add' => [], 'remove' => [], 'after' => []]));

        $this->assertSame(400, $res['status']);
        $this->assertStringContainsString($reason, $res['data']['reason']);
        $this->assertEquals($before, bcl_job_get($this->pdo, $job)['pieces']);
    }

    public static function bad_revisions()
    {
        return [
            '성공한 태스크 빼기' => [['remove' => ['done']], '뺄 수 없는 태스크: done'],
            '실행 중인 태스크 빼기' => [['remove' => ['running']], '뺄 수 없는 태스크: running'],
            '없는 태스크 빼기' => [['remove' => ['none']], '뺄 수 없는 태스크: none'],
            '남은 태스크가 기다리는 태스크 빼기' => [['remove' => ['big']], 'after 에 없는 태스크: big'],
            '실행 중인 태스크 순서' => [['after' => ['running' => ['done']]], '순서를 바꿀 수 없는 태스크: running'],
            '빼는 태스크 순서' => [['remove' => ['last'], 'after' => ['last' => []]], '순서를 바꿀 수 없는 태스크: last'],
            '순환' => [['after' => ['big' => ['last']]], 'after 순환'],
            '대소문자만 다른 이름' => [['add' => [['piece_id' => 'BIG', 'repo' => '', 'desc' => 'd']]], 'piece_id 중복: big'],
            '이름 형식' => [['add' => [['piece_id' => '../x', 'repo' => '', 'desc' => 'd']]], 'piece_id'],
            '30개 초과' => [['add' => array_map(fn($n) => ['piece_id' => 'n' . $n, 'repo' => '', 'desc' => 'd'], range(1, 26))], '태스크 수 초과'],
            'remove 형식' => [['remove' => [1]], 'remove'],
            'add 형식' => [['add' => 'x'], 'add'],
        ];
    }

    /** bcl_piece_progress: offset 이 맞으면 text 를 붙이고 size 를 돌려줌 */
    public function test_piece_progress_붙이기()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/progress', json_encode(['node_id' => 'PC-B', 'attempt_no' => 1, 'offset' => 0, 'text' => "가\n"]));
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/progress', json_encode(['node_id' => 'PC-B', 'attempt_no' => 1, 'offset' => 4, 'text' => "b\n"]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true, 'size' => 6, 'full' => false]], $res);
        $this->assertSame("가\nb\n", file_get_contents($this->filesDir . '/' . $job . '/p1-1.live.txt'));
    }

    /** bcl_piece_progress: offset 이 어긋나면 붙이지 않고 지금 size 만 돌려줌 */
    public function test_piece_progress_offset_어긋남()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/progress', json_encode(['node_id' => 'PC-B', 'attempt_no' => 1, 'offset' => 0, 'text' => "a\n"]));
        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/progress', json_encode(['node_id' => 'PC-B', 'attempt_no' => 1, 'offset' => 0, 'text' => "a\n"]));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true, 'size' => 2, 'full' => false]], $res);
        $this->assertSame("a\n", file_get_contents($this->filesDir . '/' . $job . '/p1-1.live.txt'));
    }

    /** bcl_piece_progress: BCL_LIVE_MAX_BYTES 에 차면 full, 넘는 text 는 버림 */
    public function test_piece_progress_한도()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        mkdir($this->filesDir . '/' . $job, 0775, true);
        file_put_contents($this->filesDir . '/' . $job . '/p1-1.live.txt', str_repeat('x', BCL_LIVE_MAX_BYTES - 2));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/progress', json_encode(['node_id' => 'PC-B', 'attempt_no' => 1, 'offset' => BCL_LIVE_MAX_BYTES - 2, 'text' => 'abcd']));

        $this->assertSame(['status' => 200, 'data' => ['ok' => true, 'size' => BCL_LIVE_MAX_BYTES, 'full' => true]], $res);
    }

    /** bcl_piece_progress: 다른 node_id 의 시도면 409 */
    public function test_piece_progress_다른_노드()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/progress', json_encode(['node_id' => 'PC-A', 'attempt_no' => 1, 'offset' => 0, 'text' => 'a']));

        $this->assertSame(409, $res['status']);
        $this->assertFileDoesNotExist($this->filesDir . '/' . $job . '/p1-1.live.txt');
    }

    /** bcl_piece_progress: 끝난 시도면 409 */
    public function test_piece_progress_끝난_시도()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/finish', json_encode([
            'node_id' => 'PC-B', 'attempt_no' => 1, 'status' => 'done', 'result' => '', 'patch' => '', 'log' => [],
        ]));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/progress', json_encode(['node_id' => 'PC-B', 'attempt_no' => 1, 'offset' => 0, 'text' => 'a']));

        $this->assertSame(409, $res['status']);
    }

    /** bcl_piece_progress: 다른 토큰 주인이면 403 */
    public function test_piece_progress_다른_사용자()
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));
        $other = ['user' => ['email' => 'user2@bluesoft.co.kr']] + $ctx;

        $res = bcl_api_handle($other, 'POST', '/jobs/' . $job . '/pieces/p1/progress', json_encode(['node_id' => 'PC-B', 'attempt_no' => 1, 'offset' => 0, 'text' => 'a']));

        $this->assertSame(403, $res['status']);
    }

    /**
     * bcl_route_piece_progress: offset·text 가 틀리면 400
     * @param mixed $offset
     * @param mixed $text
     */
    #[DataProvider('bad_progress')]
    public function test_piece_progress_형식($offset, $text)
    {
        $ctx = ['pdo' => $this->pdo, 'user' => ['email' => 'user1@bluesoft.co.kr'], 'now' => 1000, 'files_dir' => $this->filesDir, 'content_type' => 'application/json'];
        $job = bcl_job_create($this->pdo, 't', 'user1@bluesoft.co.kr', ['r'], 'i');
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-A', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/nodes/heartbeat', json_encode(['node_id' => 'PC-B', 'account' => 'acc', 'addr' => '', 'free_cpu' => 50, 'free_mem' => 50, 'running' => 0, 'attempts' => []]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/claim', json_encode(['node_id' => 'PC-A']));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces', json_encode([
            'node_id' => 'PC-A', 'epoch' => 1, 'pieces' => [['piece_id' => 'p1', 'repo' => 'r', 'desc' => 'd']],
        ]));
        bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/start', json_encode(['node_id' => 'PC-B', 'account' => 'acc']));

        $res = bcl_api_handle($ctx, 'POST', '/jobs/' . $job . '/pieces/p1/progress', json_encode(['node_id' => 'PC-B', 'attempt_no' => 1, 'offset' => $offset, 'text' => $text]));

        $this->assertSame(400, $res['status']);
    }

    /**
     * 받지 않는 offset·text 값.
     * @return array<string, array{mixed, mixed}>
     */
    public static function bad_progress()
    {
        return [
            'offset 음수' => [-1, 'a'],
            'offset 문자열' => ['0', 'a'],
            'text 빈 문자열' => [0, ''],
            'text 숫자' => [0, 1],
            'text 한도 초과' => [0, str_repeat('x', BCL_LIVE_CHUNK_MAX_BYTES + 1)],
        ];
    }

    public function testFilesDirDefault()
    {
        $this->assertSame('/var/www/iworks-data/bluecluster', bcl_files_dir(['db' => []]));
    }
}
