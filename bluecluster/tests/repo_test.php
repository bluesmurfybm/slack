<?php

namespace Bluecluster\Tests;

use Bluecluster\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/Support/TestCase.php';

final class repo_test extends TestCase
{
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

    /** bcl_migrate: model·effort·fail_reason·peer_key·leader_user·model_used·effort_used 가 없던 테이블에 열 추가, 이전 작업은 sonnet/medium·fail_reason null·peer_key null, 이전 시도는 null */
    public function test_migrate_열_추가()
    {
        // INSTANT 로 지우면 지운 열이 행에 남아 돌릴 때마다 쌓이다가 Row size too large 가 난다. MariaDB 는 INPLACE 도 INSTANT 로 처리하므로 COPY 로 테이블을 다시 짓게 한다
        $this->pdo->exec("ALTER TABLE bcl_jobs DROP COLUMN model, DROP COLUMN effort, DROP COLUMN fail_reason, DROP COLUMN peer_key, DROP COLUMN leader_user, ALGORITHM=COPY");
        $this->pdo->exec("ALTER TABLE bcl_attempts DROP COLUMN model_used, DROP COLUMN effort_used, ALGORITHM=COPY");
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-old', '옛 작업', 'a@bluesoft.co.kr', '[]', '지시', 100)");
        $jobid = (int)$this->pdo->query("SELECT id FROM bcl_jobs WHERE job_key = 'job-old'")->fetchColumn();
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) VALUES ({$jobid}, 'p1', '', '태스크')");
        $pid = (int)$this->pdo->query("SELECT id FROM bcl_pieces WHERE piece_key = 'p1'")->fetchColumn();
        $this->pdo->exec("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started)
            VALUES ({$pid}, 1, 'n1', 'acct1', 'running', 100)");

        bcl_migrate($this->pdo);
        bcl_migrate($this->pdo);

        $job = bcl_job_get($this->pdo, 'job-old');
        $this->assertSame(['auto', 'auto', null], [$job['model'], $job['effort'], $job['fail_reason']]);
        $attempt = $job['pieces'][0]['attempts'][0];
        $this->assertSame([null, null], [$attempt['model_used'], $attempt['effort_used']]);
        $this->assertNull($this->pdo->query("SELECT peer_key FROM bcl_jobs WHERE job_key = 'job-old'")->fetchColumn());
        $comments = $this->pdo->query("SELECT column_name, column_comment FROM information_schema.columns
            WHERE table_schema = DATABASE() AND column_name IN ('model', 'effort', 'fail_reason', 'peer_key', 'leader_user', 'model_used', 'effort_used')
            AND table_name IN ('bcl_jobs', 'bcl_attempts') ORDER BY column_name")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame(['effort', 'effort_used', 'fail_reason', 'leader_user', 'model', 'model_used', 'peer_key'], array_keys($comments));
        $this->assertNotContains('', $comments);
    }

    /** bcl_migrate: bcl_pieces.after_keys, bcl_attempts.ok 가 없던 테이블에 열 추가, 이전 태스크는 after [], 이전 시도는 ok null */
    public function test_migrate_after_ok_열_추가()
    {
        $this->pdo->exec("ALTER TABLE bcl_pieces DROP COLUMN after_keys, ALGORITHM=COPY");
        $this->pdo->exec("ALTER TABLE bcl_attempts DROP COLUMN ok, ALGORITHM=COPY");
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-old', '옛 작업', 'a@bluesoft.co.kr', '[]', '지시', 100)");
        $jobid = (int)$this->pdo->query("SELECT id FROM bcl_jobs WHERE job_key = 'job-old'")->fetchColumn();
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) VALUES ({$jobid}, 'p1', '', '태스크')");
        $pid = (int)$this->pdo->query("SELECT id FROM bcl_pieces WHERE piece_key = 'p1'")->fetchColumn();
        $this->pdo->exec("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started)
            VALUES ({$pid}, 1, 'n1', 'acct1', 'done', 100)");

        bcl_migrate($this->pdo);
        bcl_migrate($this->pdo);

        $piece = bcl_job_get($this->pdo, 'job-old')['pieces'][0];
        $this->assertSame([[], null, null], [$piece['after'], $piece['ok'], $piece['attempts'][0]['ok']]);
        $comments = $this->pdo->query("SELECT column_name, column_comment FROM information_schema.columns
            WHERE table_schema = DATABASE() AND column_name IN ('after_keys', 'ok')
            AND table_name IN ('bcl_pieces', 'bcl_attempts') ORDER BY column_name")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame(['after_keys', 'ok'], array_keys($comments));
        $this->assertNotContains('', $comments);
    }

    /** bcl_migrate: 봇 표 portal_bot·portal_api_temp_token·portal_api_temp_token_log 도 만듦 */
    public function test_migrate_봇_표()
    {
        $this->pdo->exec("DROP TABLE IF EXISTS portal_bot, portal_api_temp_token, portal_api_temp_token_log");

        bcl_migrate($this->pdo);

        $tables = $this->pdo->query("SELECT table_name FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name IN ('portal_bot', 'portal_api_temp_token', 'portal_api_temp_token_log')
            ORDER BY table_name")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['portal_api_temp_token', 'portal_api_temp_token_log', 'portal_bot'], $tables);
    }

    /** bcl_job_create: peer_key 는 16진수 64자, 작업마다 다름 */
    public function test_job_create_peer_key()
    {
        $first = bcl_job_create($this->pdo, '제목1', 'a@bluesoft.co.kr', [], '지시1');
        $second = bcl_job_create($this->pdo, '제목2', 'a@bluesoft.co.kr', [], '지시2');

        $keys = $this->pdo->query("SELECT job_key, peer_key FROM bcl_jobs")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $keys[$first]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $keys[$second]);
        $this->assertNotSame($keys[$first], $keys[$second]);
    }

    /** bcl_job_ensure_peer_key: peer_key 가 null 인 작업은 16진수 64자로 채우고, 다시 불러도 같은 값 */
    public function test_job_ensure_peer_key_채움()
    {
        $this->pdo->exec("INSERT INTO bcl_jobs (job_key, title, submitter, repos, instructions, created_at)
            VALUES ('job-old', '옛 작업', 'a@bluesoft.co.kr', '[]', '지시', 100)");

        $first = bcl_job_ensure_peer_key($this->pdo, 'job-old');
        $second = bcl_job_ensure_peer_key($this->pdo, 'job-old');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $first);
        $this->assertSame($first, $second);
        $this->assertSame($first, $this->pdo->query("SELECT peer_key FROM bcl_jobs WHERE job_key = 'job-old'")->fetchColumn());
    }

    /** bcl_job_ensure_peer_key: 이미 있는 peer_key 는 바꾸지 않음 */
    public function test_job_ensure_peer_key_있음()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', [], '지시');
        $stored = $this->pdo->query("SELECT peer_key FROM bcl_jobs WHERE job_key = '{$key}'")->fetchColumn();

        $this->assertSame($stored, bcl_job_ensure_peer_key($this->pdo, $key));
    }

    /** bcl_job_ensure_peer_key: peer_key 가 있으면 다른 연결이 작업 행을 잠가 둬도 기다리지 않고 읽음 */
    public function test_job_ensure_peer_key_잠금_없이_읽음()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', [], '지시');
        $stored = $this->pdo->query("SELECT peer_key FROM bcl_jobs WHERE job_key = '{$key}'")->fetchColumn();
        $other = bcl_connect($this->db);
        $other->beginTransaction();
        $other->prepare("SELECT id FROM bcl_jobs WHERE job_key = ? FOR UPDATE")->execute([$key]);
        $this->pdo->exec("SET SESSION innodb_lock_wait_timeout = 1");
        try {
            $read = bcl_job_ensure_peer_key($this->pdo, $key);
        } finally {
            $other->rollBack();
            $this->pdo->exec("SET SESSION innodb_lock_wait_timeout = DEFAULT");
        }

        $this->assertSame($stored, $read);
    }

    /** bcl_job_ensure_peer_key: 없는 작업은 빈 문자열 */
    public function test_job_ensure_peer_key_없는_작업()
    {
        $this->assertSame('', bcl_job_ensure_peer_key($this->pdo, 'job-999999'));
    }

    /** bcl_bot_token_ref: bluecluster:<job_id> */
    public function test_bot_token_ref()
    {
        $this->assertSame('bluecluster:job-7', bcl_bot_token_ref('job-7'));
    }

    /** bcl_node_ids_live_of: 그 token_user 의 last_seen 이 now - BCL_NODE_TTL_S 안인 노드만 */
    public function test_node_ids_live_of()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen) VALUES
            ('pc-b', 'acct', 'a@bluesoft.co.kr', '', 1, 1, 0, '[]', 970),
            ('pc-a', 'acct', 'a@bluesoft.co.kr', '', 1, 1, 0, '[]', 1000),
            ('pc-old', 'acct', 'a@bluesoft.co.kr', '', 1, 1, 0, '[]', 969),
            ('pc-other', 'acct', 'b@bluesoft.co.kr', '', 1, 1, 0, '[]', 1000)");

        $this->assertSame(['pc-a', 'pc-b'], bcl_node_ids_live_of($this->pdo, 'a@bluesoft.co.kr', 1000));
        $this->assertSame([], bcl_node_ids_live_of($this->pdo, 'c@bluesoft.co.kr', 1000));
    }

    /** bcl_migrate: 두 번 불러도 오류 없이 테이블 4개 유지 */
    public function test_migrate_두_번()
    {
        bcl_migrate($this->pdo);
        bcl_migrate($this->pdo);

        $tables = $this->pdo->query("SELECT table_name FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name LIKE 'bcl\\_%' ORDER BY table_name")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['bcl_attempts', 'bcl_jobs', 'bcl_nodes', 'bcl_pieces'], $tables);
    }

    /** bcl_job_create: job_key 가 job-<id> 이고 두 번째는 다른 키 */
    public function test_job_create_job_key()
    {
        $first = bcl_job_create($this->pdo, '제목1', 'a@bluesoft.co.kr', ['repo-a'], '지시1');
        $second = bcl_job_create($this->pdo, '제목2', 'a@bluesoft.co.kr', ['repo-a'], '지시2');

        $id = (int)$this->pdo->query("SELECT id FROM bcl_jobs WHERE title = '제목1'")->fetchColumn();
        $this->assertSame('job-' . $id, $first);
        $this->assertNotSame($first, $second);
    }

    /** bcl_job_get: 규약 job 모양(title, submitter, repos, instructions, model, effort, state, leader, epoch, lease_until, summary, fail_reason, pieces), model·effort 생략은 sonnet/medium */
    public function test_job_get_모양()
    {
        $key = bcl_job_create($this->pdo, '출석부 수정', 'ljy@bluesoft.co.kr', ['lms-a', 'lms-b'], '결석 표시를 고친다');

        $job = bcl_job_get($this->pdo, $key);

        $this->assertSame([
            'job_id' => $key,
            'title' => '출석부 수정',
            'submitter' => 'ljy@bluesoft.co.kr',
            'repos' => ['lms-a', 'lms-b'],
            'instructions' => '결석 표시를 고친다',
            'model' => 'auto',
            'effort' => 'auto',
            'state' => 'open',
            'leader' => null,
            'epoch' => 0,
            'lease_until' => 0,
            'summary' => null,
            'fail_reason' => null,
            'pieces' => [],
        ], $job);
    }

    /** bcl_job_create: model·effort 저장 */
    public function test_job_create_model_effort()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', [], '지시', 'fable', 'max');

        $job = bcl_job_get($this->pdo, $key);

        $this->assertSame(['fable', 'max'], [$job['model'], $job['effort']]);
    }

    /** bcl_job_create: model 이 목록에 없으면 오류 */
    #[DataProvider('bad_targets')]
    public function test_job_create_model_값_오류($model)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('model 값 오류');

        bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', [], '지시', $model, 'medium');
    }

    /** bcl_job_create: effort 가 목록에 없으면 오류 */
    #[DataProvider('bad_targets')]
    public function test_job_create_effort_값_오류($effort)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('effort 값 오류');

        bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', [], '지시', 'sonnet', $effort);
    }

    /** bcl_job_get: 없는 job_key 는 null */
    public function test_job_get_없는_키()
    {
        $this->assertNull(bcl_job_get($this->pdo, 'job-999999'));
    }

    /** bcl_job_get: 저장된 after_keys 가 문자열 목록이 아니면 after [] */
    public function test_job_get_손상된_after_keys()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $jobid = (int)$this->pdo->query("SELECT id FROM bcl_jobs WHERE job_key = '{$key}'")->fetchColumn();
        $stored = ['s' => '"a"', 'o' => '{"x":"a"}', 'm' => '[1,"a"]', 'bad' => '{not json', 'n' => null];
        $insert = $this->pdo->prepare("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc, after_keys, state)
            VALUES (?, ?, 'lms-a', '태스크', ?, 'pending')");
        foreach ($stored as $piece => $after) {
            $insert->execute([$jobid, $piece, $after]);
        }

        $job = bcl_job_get($this->pdo, $key);

        $after = array_column($job['pieces'], 'after', 'piece_id');
        $this->assertSame(['s' => [], 'o' => [], 'm' => ['a'], 'bad' => [], 'n' => []], $after);
    }

    /** bcl_job_get: pieces 와 attempts 모양, 끝나기 전 attempt 의 null 값 */
    public function test_job_get_태스크와_시도()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $jobid = (int)$this->pdo->query("SELECT id FROM bcl_jobs WHERE job_key = '{$key}'")->fetchColumn();
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc, after_keys, state)
            VALUES ({$jobid}, 'p1', 'lms-a', '첫 태스크', NULL, 'done'), ({$jobid}, 'p2', 'lms-a', '둘째 태스크', '[\"p1\"]', 'running')");
        $p1 = (int)$this->pdo->query("SELECT id FROM bcl_pieces WHERE piece_key = 'p1'")->fetchColumn();
        $p2 = (int)$this->pdo->query("SELECT id FROM bcl_pieces WHERE piece_key = 'p2'")->fetchColumn();
        $this->pdo->exec("INSERT INTO bcl_attempts
            (piece_id, attempt_no, node_id, account, token_user, status, started, ended, result_path, patch_path, log_path, redactions, closed_by, model_used, effort_used, ok)
            VALUES
            ({$p1}, 1, 'n1', 'acct1', 'a@bluesoft.co.kr', 'lost', 100, 105, NULL, NULL, NULL, NULL, 'n2', NULL, NULL, 1),
            ({$p1}, 2, 'n2', 'acct2', 'b@bluesoft.co.kr', 'done', 110, 120, '/f/p1-2.result.txt', '/f/p1-2.patch', '/f/p1-2.log.json', '{\"secret_assign\":2}', NULL, 'opus', 'high', 0),
            ({$p2}, 1, 'n1', 'acct1', 'a@bluesoft.co.kr', 'running', 130, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL)");

        $job = bcl_job_get($this->pdo, $key);

        $this->assertSame([
            [
                'piece_id' => 'p1',
                'repo' => 'lms-a',
                'desc' => '첫 태스크',
                'after' => [],
                'model' => null,
                'effort' => null,
                'state' => 'done',
                'ok' => false,
                'attempts' => [
                    [
                        'attempt_no' => 1,
                        'node_id' => 'n1',
                        'account' => 'acct1',
                        'status' => 'lost',
                        'started' => 100,
                        'ended' => 105,
                        'result_path' => null,
                        'patch_path' => null,
                        'log_path' => null,
                        'redactions' => null,
                        'closed_by' => 'n2',
                        'model_used' => null,
                        'effort_used' => null,
                        'ok' => true,
                    ],
                    [
                        'attempt_no' => 2,
                        'node_id' => 'n2',
                        'account' => 'acct2',
                        'status' => 'done',
                        'started' => 110,
                        'ended' => 120,
                        'result_path' => '/f/p1-2.result.txt',
                        'patch_path' => '/f/p1-2.patch',
                        'log_path' => '/f/p1-2.log.json',
                        'redactions' => ['secret_assign' => 2],
                        'closed_by' => null,
                        'model_used' => 'opus',
                        'effort_used' => 'high',
                        'ok' => false,
                    ],
                ],
            ],
            [
                'piece_id' => 'p2',
                'repo' => 'lms-a',
                'desc' => '둘째 태스크',
                'after' => ['p1'],
                'model' => null,
                'effort' => null,
                'state' => 'running',
                'ok' => null,
                'attempts' => [
                    [
                        'attempt_no' => 1,
                        'node_id' => 'n1',
                        'account' => 'acct1',
                        'status' => 'running',
                        'started' => 130,
                        'ended' => null,
                        'result_path' => null,
                        'patch_path' => null,
                        'log_path' => null,
                        'redactions' => null,
                        'closed_by' => null,
                        'model_used' => null,
                        'effort_used' => null,
                        'ok' => null,
                    ],
                ],
            ],
        ], $job['pieces']);
    }

    /** bcl_job_get: attempts.redactions '{}' 는 JSON 으로 다시 내보내도 {} */
    public function test_job_get_redactions_빈_객체()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $jobid = (int)$this->pdo->query("SELECT id FROM bcl_jobs WHERE job_key = '{$key}'")->fetchColumn();
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc, state)
            VALUES ({$jobid}, 'p1', 'lms-a', '태스크', 'done')");
        $pid = (int)$this->pdo->query("SELECT id FROM bcl_pieces WHERE piece_key = 'p1'")->fetchColumn();
        $this->pdo->exec("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, status, started, ended, redactions)
            VALUES ({$pid}, 1, 'n1', 'acct1', 'done', 100, 110, '{}')");

        $job = bcl_job_get($this->pdo, $key);

        $this->assertSame('{}', json_encode($job['pieces'][0]['attempts'][0]['redactions']));
    }

    /** bcl_job_create: title 없음 */
    public function test_job_create_title_없음()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('필수 값 없음: title');

        bcl_job_create($this->pdo, '', 'a@bluesoft.co.kr', ['lms-a'], '지시');
    }

    /** bcl_job_create: submitter 없음 */
    public function test_job_create_submitter_없음()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('필수 값 없음: submitter');

        bcl_job_create($this->pdo, '제목', '', ['lms-a'], '지시');
    }

    /** bcl_job_create: repos 빈 목록은 [] 로 저장 */
    public function test_job_create_repos_빈_목록()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', [], '지시');

        $this->assertSame([], bcl_job_get($this->pdo, $key)['repos']);
    }

    /** bcl_job_create: repos 가 목록이 아니면 오류 */
    public function test_job_create_repos_목록_아님()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('repos 값 오류');

        bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', 'lms-a', '지시');
    }

    /** bcl_job_create: repos 에 빈 문자열이 있으면 오류 */
    public function test_job_create_repos_빈_문자열_원소()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('repos 값 오류');

        bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a', ''], '지시');
    }

    /** bcl_job_create: repos 에 문자열이 아닌 원소가 있으면 오류 */
    public function test_job_create_repos_문자열_아닌_원소()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('repos 값 오류');

        bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a', 5], '지시');
    }

    /** bcl_job_create: repos 가 null 이면 오류 */
    public function test_job_create_repos_null()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('repos 값 오류');

        bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', null, '지시');
    }

    /** bcl_jobs_shape: repo 가 빈 태스크도 repo "" 로 조회 */
    public function test_jobs_shape_repo_빈_태스크()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', [], '지시');
        $id = (int)$this->pdo->query("SELECT id FROM bcl_jobs WHERE job_key = '{$key}'")->fetchColumn();
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc) VALUES ({$id}, 'p1', '', '설명')");

        $pieces = bcl_job_get($this->pdo, $key)['pieces'];

        $this->assertSame('', $pieces[0]['repo']);
    }

    /** bcl_job_create: instructions 없음 */
    public function test_job_create_instructions_없음()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('필수 값 없음: instructions');

        bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '');
    }

    /** bcl_jobs_open: leader null 인 open 작업 */
    public function test_jobs_open_leader_없음()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');

        $jobs = bcl_jobs_open($this->pdo, 1000);

        $this->assertSame([$key], array_column($jobs, 'job_id'));
    }

    /** bcl_jobs_open: leader 있고 lease_until 이 now 보다 큰 작업 제외 */
    public function test_jobs_open_리스_유효()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET leader = 'n1', epoch = 1, lease_until = 1001 WHERE job_key = '{$key}'");

        $this->assertSame([], bcl_jobs_open($this->pdo, 1000));
    }

    /** bcl_jobs_open: leader 있고 lease_until 이 now 와 같으면 리스 끝 */
    public function test_jobs_open_리스_경계()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET leader = 'n1', epoch = 1, lease_until = 1000 WHERE job_key = '{$key}'");

        $jobs = bcl_jobs_open($this->pdo, 1000);

        $this->assertSame([$key], array_column($jobs, 'job_id'));
        $this->assertSame('n1', $jobs[0]['leader']);
        $this->assertSame(1000, $jobs[0]['lease_until']);
    }

    /** bcl_jobs_open: state done 작업 제외 */
    public function test_jobs_open_done()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET state = 'done', leader = NULL WHERE job_key = '{$key}'");

        $this->assertSame([], bcl_jobs_open($this->pdo, 1000));
    }

    /** bcl_jobs_open: state failed 작업 제외 */
    public function test_jobs_open_failed_제외()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET state = 'failed', leader = NULL WHERE job_key = '{$key}'");

        $this->assertSame([], bcl_jobs_open($this->pdo, 1000));
    }

    /** bcl_jobs_list: state open */
    public function test_jobs_list_open()
    {
        $open = bcl_job_create($this->pdo, '열린 것', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $done = bcl_job_create($this->pdo, '끝난 것', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET state = 'done' WHERE job_key = '{$done}'");

        $jobs = bcl_jobs_list($this->pdo, 'open');

        $this->assertSame([$open], array_column($jobs, 'job_id'));
    }

    /** bcl_jobs_list: closed 는 state done 포함, open 제외 */
    public function test_jobs_list_closed()
    {
        $open = bcl_job_create($this->pdo, '열린 것', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $done = bcl_job_create($this->pdo, '끝난 것', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET state = 'done' WHERE job_key = '{$done}'");

        $jobs = bcl_jobs_list($this->pdo, 'closed');

        $this->assertSame([$done], array_column($jobs, 'job_id'));
    }

    /** bcl_jobs_list: closed 는 state failed 포함, open 은 failed 제외 */
    public function test_jobs_list_closed_failed_포함()
    {
        $open = bcl_job_create($this->pdo, '열린 것', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $failed = bcl_job_create($this->pdo, '실패한 것', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET state = 'failed' WHERE job_key = '{$failed}'");

        $closed = bcl_jobs_list($this->pdo, 'closed');
        $opened = bcl_jobs_list($this->pdo, 'open');

        $this->assertSame([$failed], array_column($closed, 'job_id'));
        $this->assertSame([$open], array_column($opened, 'job_id'));
    }

    /** bcl_jobs_list: 최근 등록 순 */
    public function test_jobs_list_정렬()
    {
        $first = bcl_job_create($this->pdo, '먼저', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $second = bcl_job_create($this->pdo, '나중', 'a@bluesoft.co.kr', ['lms-a'], '지시');

        $jobs = bcl_jobs_list($this->pdo, 'open');

        $this->assertSame([$second, $first], array_column($jobs, 'job_id'));
    }

    /** bcl_nodes_live: last_seen 이 now 보다 BCL_NODE_TTL_S 앞이면 생존 */
    public function test_nodes_live_경계()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen)
            VALUES ('n-edge', 'acct1', 'a@bluesoft.co.kr', '10.0.0.1:9000', 2.5, 4096, 1, '[\"job-1/p1/1\"]', 970)");

        $nodes = bcl_nodes_live($this->pdo, 1000);

        $this->assertSame([[
            'node_id' => 'n-edge',
            'account' => 'acct1',
            'addr' => '10.0.0.1:9000',
            'free_cpu' => 2.5,
            'free_mem' => 4096,
            'running' => 1,
            'attempts' => ['job-1/p1/1'],
            'last_seen' => 970,
        ]], $nodes);
    }

    /** bcl_nodes_live: last_seen 이 now 보다 BCL_NODE_TTL_S 넘게 앞이면 제외 */
    public function test_nodes_live_만료()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen)
            VALUES ('n-old', 'acct1', 'a@bluesoft.co.kr', '10.0.0.1:9000', 2, 4096, 0, '[]', 969)");

        $this->assertSame([], bcl_nodes_live($this->pdo, 1000));
    }

    /** bcl_nodes_live: node_id 순 */
    public function test_nodes_live_정렬()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen)
            VALUES ('n-b', 'acct1', 'a@bluesoft.co.kr', '10.0.0.2:9000', 1, 1024, 0, '[]', 1000),
                   ('n-a', 'acct2', 'b@bluesoft.co.kr', '10.0.0.3:9000', 1, 1024, 0, '[]', 1000)");

        $nodes = bcl_nodes_live($this->pdo, 1000);

        $this->assertSame(['n-a', 'n-b'], array_column($nodes, 'node_id'));
    }

    /** BCL_LEASE_S: 30초 */
    public function test_settings_lease_s()
    {
        $this->assertSame(30, BCL_LEASE_S);
    }

    /** BCL_NODE_TTL_S: 30초 */
    public function test_settings_node_ttl_s()
    {
        $this->assertSame(30, BCL_NODE_TTL_S);
    }

    /** bcl_nodes_live: last_seen 이 now - 30 인 노드 포함 */
    public function test_nodes_live_30초_전()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen)
            VALUES ('n-30', 'acct1', 'a@bluesoft.co.kr', '10.0.0.1:9000', 1, 1024, 0, '[]', 970)");

        $nodes = bcl_nodes_live($this->pdo, 1000);

        $this->assertSame(['n-30'], array_column($nodes, 'node_id'));
    }

    /** bcl_nodes_live: last_seen 이 now - 31 인 노드 제외 */
    public function test_nodes_live_31초_전()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen)
            VALUES ('n-31', 'acct1', 'a@bluesoft.co.kr', '10.0.0.1:9000', 1, 1024, 0, '[]', 969)");

        $this->assertSame([], bcl_nodes_live($this->pdo, 1000));
    }

    /** bcl_nodes_recent: 살아 있는 PC 먼저(live true), 꺼진 PC 는 뒤(live false), 10분 넘은 PC 제외 */
    public function test_nodes_recent_live_먼저()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen) VALUES
            ('PC-B', 'acct1', 'a@bluesoft.co.kr', '', 1, 1024, 0, '[]', 999),
            ('PC-A', 'acct1', 'a@bluesoft.co.kr', '', 1, 1024, 0, '[]', 700),
            ('PC-C', 'acct1', 'a@bluesoft.co.kr', '', 1, 1024, 0, '[]', 300)");

        $nodes = bcl_nodes_recent($this->pdo, 1000);

        $this->assertSame(['PC-B', 'PC-A'], array_column($nodes, 'node_id'));
        $this->assertSame([true, false], array_column($nodes, 'live'));
    }

    /** bcl_nodes_recent: 같은 live 안에서는 node_id 순 */
    public function test_nodes_recent_node_id_순()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen) VALUES
            ('PC-Z', 'acct1', 'a@bluesoft.co.kr', '', 1, 1024, 0, '[]', 999),
            ('PC-A', 'acct1', 'a@bluesoft.co.kr', '', 1, 1024, 0, '[]', 999)");

        $this->assertSame(['PC-A', 'PC-Z'], array_column(bcl_nodes_recent($this->pdo, 1000), 'node_id'));
    }

    /** bcl_nodes_recent: last_seen 이 now - 600 이면 포함, now - 601 이면 제외 */
    public function test_nodes_recent_경계()
    {
        $this->pdo->exec("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen) VALUES
            ('n-600', 'acct1', 'a@bluesoft.co.kr', '', 1, 1024, 0, '[]', 400),
            ('n-601', 'acct1', 'a@bluesoft.co.kr', '', 1, 1024, 0, '[]', 399)");

        $this->assertSame(['n-600'], array_column(bcl_nodes_recent($this->pdo, 1000), 'node_id'));
    }

    /** bcl_jobs_led_by_node: 열려 있고 리스가 남은 작업만 leader 별로 */
    public function test_jobs_led_by_node_열린_작업만()
    {
        $open = bcl_job_create($this->pdo, '열림', 'a@bluesoft.co.kr', [], '지시');
        $done = bcl_job_create($this->pdo, '끝남', 'a@bluesoft.co.kr', [], '지시');
        $expired = bcl_job_create($this->pdo, '리스 지남', 'a@bluesoft.co.kr', [], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET leader = 'PC-A', epoch = 1, lease_until = 1010 WHERE job_key = '{$open}'");
        $this->pdo->exec("UPDATE bcl_jobs SET leader = 'PC-A', epoch = 1, lease_until = 1010, state = 'done' WHERE job_key = '{$done}'");
        $this->pdo->exec("UPDATE bcl_jobs SET leader = 'PC-B', epoch = 1, lease_until = 999 WHERE job_key = '{$expired}'");

        $this->assertSame(['PC-A' => [$open]], bcl_jobs_led_by_node($this->pdo, 1000));
    }

    /** bcl_jobs_led_by_node: lease_until 이 now 와 같으면 포함 */
    public function test_jobs_led_by_node_리스_경계()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', [], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET leader = 'PC-A', epoch = 1, lease_until = 1000 WHERE job_key = '{$key}'");

        $this->assertSame(['PC-A' => [$key]], bcl_jobs_led_by_node($this->pdo, 1000));
    }

    /** bcl_pieces_count_open: 열린 작업의 running·pending 태스크 수와 열린 작업 수 */
    public function test_pieces_count_open()
    {
        $open = bcl_job_create($this->pdo, '열림', 'a@bluesoft.co.kr', [], '지시');
        $closed = bcl_job_create($this->pdo, '끝남', 'a@bluesoft.co.kr', [], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET state = 'done' WHERE job_key = '{$closed}'");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc, state)
            SELECT id, 'a', 'r', 'd', 'running' FROM bcl_jobs WHERE job_key = '{$open}'");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc, state)
            SELECT id, 'b', 'r', 'd', 'pending' FROM bcl_jobs WHERE job_key = '{$open}'");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc, state)
            SELECT id, 'c', 'r', 'd', 'pending' FROM bcl_jobs WHERE job_key = '{$open}'");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc, state)
            SELECT id, 'd', 'r', 'd', 'done' FROM bcl_jobs WHERE job_key = '{$open}'");
        $this->pdo->exec("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc, state)
            SELECT id, 'e', 'r', 'd', 'pending' FROM bcl_jobs WHERE job_key = '{$closed}'");

        $this->assertSame(['running' => 1, 'pending' => 2, 'open_jobs' => 1], bcl_pieces_count_open($this->pdo));
    }

    /** bcl_pieces_count_open: 열린 작업이 없으면 0 */
    public function test_pieces_count_open_없음()
    {
        $this->assertSame(['running' => 0, 'pending' => 0, 'open_jobs' => 0], bcl_pieces_count_open($this->pdo));
    }

    /** bcl_job_cancel: 등록한 사람이 open 작업을 취소하면 failed, fail_reason 취소됨, finished_at now */
    public function test_job_cancel_등록자()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');

        bcl_job_cancel($this->pdo, $key, 'a@bluesoft.co.kr', false, 1000);

        $job = bcl_job_get($this->pdo, $key);
        $this->assertSame(['failed', '취소됨'], [$job['state'], $job['fail_reason']]);
        $this->assertSame(1000, (int)$this->pdo->query("SELECT finished_at FROM bcl_jobs WHERE job_key = '{$key}'")->fetchColumn());
    }

    /** bcl_job_cancel: 취소하면 그 작업의 봇 임시 토큰 행을 지우고 다른 작업의 행은 그대로 */
    public function test_job_cancel_토큰_삭제()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $other = bcl_job_create($this->pdo, '다른 작업', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        portal_api_temp_token_issue($this->pdo, 900, 'bluecluster:' . $key, 43200, 1000);
        portal_api_temp_token_issue($this->pdo, 900, 'bluecluster:' . $other, 43200, 1000);

        bcl_job_cancel($this->pdo, $key, 'a@bluesoft.co.kr', false, 1001);

        $this->assertFalse(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $key));
        $this->assertTrue(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $other));
    }

    /** bcl_job_cancel: 취소할 수 없으면 봇 임시 토큰 행 그대로 */
    public function test_job_cancel_거절_토큰_그대로()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        portal_api_temp_token_issue($this->pdo, 900, 'bluecluster:' . $key, 43200, 1000);

        try {
            bcl_job_cancel($this->pdo, $key, 'b@bluesoft.co.kr', false, 1001);
            $this->fail('예외가 나지 않음');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('작업을 취소할 수 없음', $e->getMessage());
        }

        $this->assertTrue(portal_api_temp_token_exists($this->pdo, 'bluecluster:' . $key));
    }

    /** bcl_job_retry: failed 작업의 state open, fail_reason·finished_at null, lease_until 0 */
    public function test_job_retry_등록자()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET state = 'failed', fail_reason = '태스크 p1 3번 실패', finished_at = 1000, lease_until = 900 WHERE job_key = '{$key}'");

        bcl_job_retry($this->pdo, $key, 'a@bluesoft.co.kr', false);

        $row = $this->pdo->query("SELECT state, fail_reason, finished_at, lease_until FROM bcl_jobs WHERE job_key = '{$key}'")->fetch();
        $this->assertSame(['open', null, null, 0], [$row['state'], $row['fail_reason'], $row['finished_at'], (int)$row['lease_until']]);
    }

    /** bcl_job_retry: done 이 아닌 태스크의 lost 시도만 closed_by (재시도) */
    public function test_job_retry_closed_by()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $job_id = (int)$this->pdo->query("SELECT id FROM bcl_jobs WHERE job_key = '{$key}'")->fetchColumn();
        $this->pdo->exec("UPDATE bcl_jobs SET state = 'failed' WHERE id = {$job_id}");
        $this->pdo->exec("INSERT INTO bcl_pieces (id, job_id, piece_key, repo, piece_desc, state) VALUES (501, {$job_id}, 'p1', 'lms-a', 'd', 'pending'), (502, {$job_id}, 'p2', 'lms-a', 'd', 'done')");
        $this->pdo->exec("INSERT INTO bcl_attempts (id, piece_id, attempt_no, node_id, account, status, started, closed_by) VALUES
            (601, 501, 1, 'PC-A', 'acc', 'lost', 1, NULL),
            (602, 501, 2, 'PC-A', 'acc', 'lost', 2, 'PC-B'),
            (603, 501, 3, 'PC-A', 'acc', 'stopped_by_owner', 3, NULL),
            (604, 502, 1, 'PC-A', 'acc', 'lost', 1, NULL),
            (605, 502, 2, 'PC-A', 'acc', 'done', 2, NULL)");

        bcl_job_retry($this->pdo, $key, 'a@bluesoft.co.kr', false);

        $closed = $this->pdo->query("SELECT id, closed_by FROM bcl_attempts ORDER BY id")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame([601 => '(재시도)', 602 => 'PC-B', 603 => null, 604 => null, 605 => null], $closed);
    }

    /** bcl_job_retry: 포털 관리자는 다른 사람의 failed 작업도 다시 시도 */
    public function test_job_retry_관리자()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET state = 'failed' WHERE job_key = '{$key}'");

        bcl_job_retry($this->pdo, $key, 'admin@bluesoft.co.kr', true);

        $this->assertSame('open', bcl_job_get($this->pdo, $key)['state']);
    }

    /**
     * bcl_job_retry: 다시 시도할 수 없는 작업 거절
     * @dataProvider retry_rejected
     */
    public function test_job_retry_거절($state, $email)
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET state = '{$state}' WHERE job_key = '{$key}'");

        try {
            bcl_job_retry($this->pdo, $key, $email, false);
            $this->fail('예외가 나지 않음');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('작업을 다시 시도할 수 없음', $e->getMessage());
        }

        $this->assertSame($state, bcl_job_get($this->pdo, $key)['state']);
    }

    public static function retry_rejected()
    {
        return [
            'open' => ['open', 'a@bluesoft.co.kr'],
            'done' => ['done', 'a@bluesoft.co.kr'],
            '다른 사용자' => ['failed', 'b@bluesoft.co.kr'],
        ];
    }

    /** bcl_job_retry: 없는 job_key 거절 */
    public function test_job_retry_없는_작업()
    {
        $this->expectExceptionMessage('등록되지 않은 작업');

        bcl_job_retry($this->pdo, 'job-999999', 'a@bluesoft.co.kr', false);
    }

    /** bcl_job_cancel: 포털 관리자는 다른 사람의 open 작업도 취소 */
    public function test_job_cancel_관리자()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');

        bcl_job_cancel($this->pdo, $key, 'admin@bluesoft.co.kr', true, 1000);

        $job = bcl_job_get($this->pdo, $key);
        $this->assertSame(['failed', '취소됨'], [$job['state'], $job['fail_reason']]);
    }

    /** bcl_job_cancel: 등록한 사람도 관리자도 아니면 예외, state open 그대로 */
    public function test_job_cancel_다른_사람()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');

        try {
            bcl_job_cancel($this->pdo, $key, 'b@bluesoft.co.kr', false, 1000);
            $this->fail('예외가 나지 않음');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('작업을 취소할 수 없음', $e->getMessage());
        }

        $job = bcl_job_get($this->pdo, $key);
        $this->assertSame(['open', null], [$job['state'], $job['fail_reason']]);
    }

    /** bcl_job_cancel: state done 작업은 등록한 사람이라도 예외, state done 그대로 */
    public function test_job_cancel_done()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET state = 'done' WHERE job_key = '{$key}'");

        try {
            bcl_job_cancel($this->pdo, $key, 'a@bluesoft.co.kr', true, 1000);
            $this->fail('예외가 나지 않음');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('작업을 취소할 수 없음', $e->getMessage());
        }

        $job = bcl_job_get($this->pdo, $key);
        $this->assertSame(['done', null], [$job['state'], $job['fail_reason']]);
    }

    /** bcl_job_cancel: state failed 작업은 예외, fail_reason 그대로 */
    public function test_job_cancel_failed()
    {
        $key = bcl_job_create($this->pdo, '제목', 'a@bluesoft.co.kr', ['lms-a'], '지시');
        $this->pdo->exec("UPDATE bcl_jobs SET state = 'failed', fail_reason = '태스크 나누기 실패' WHERE job_key = '{$key}'");

        try {
            bcl_job_cancel($this->pdo, $key, 'a@bluesoft.co.kr', true, 1000);
            $this->fail('예외가 나지 않음');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('작업을 취소할 수 없음', $e->getMessage());
        }

        $job = bcl_job_get($this->pdo, $key);
        $this->assertSame(['failed', '태스크 나누기 실패'], [$job['state'], $job['fail_reason']]);
    }

    /** bcl_job_cancel: 없는 job_key 는 예외 */
    public function test_job_cancel_없는_작업()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('등록되지 않은 작업');

        bcl_job_cancel($this->pdo, 'job-999999', 'a@bluesoft.co.kr', true, 1000);
    }

    /**
     * open 작업에서 요청자 이메일·관리자 여부와 취소 가능 여부.
     * @return array[]
     */
    public static function open_cancelers()
    {
        return [
            '등록한 사람' => ['a@bluesoft.co.kr', false, true],
            '대소문자만 다른 등록한 사람' => ['A@Bluesoft.co.kr', false, true],
            '관리자' => ['admin@bluesoft.co.kr', true, true],
            '다른 사람' => ['b@bluesoft.co.kr', false, false],
        ];
    }

    /** bcl_job_cancelable: open 작업은 등록한 사람(이메일 대소문자 무시)이나 관리자만 */
    #[DataProvider('open_cancelers')]
    public function test_job_cancelable_open($email, $is_admin, $expected)
    {
        $this->assertSame($expected, bcl_job_cancelable(['state' => 'open', 'submitter' => 'a@bluesoft.co.kr'], $email, $is_admin));
    }

    /** bcl_job_cancelable: open 이 아닌 작업은 등록한 사람·관리자라도 거짓 */
    #[DataProvider('closed_states')]
    public function test_job_cancelable_open_아님($state)
    {
        $this->assertFalse(bcl_job_cancelable(['state' => $state, 'submitter' => 'a@bluesoft.co.kr'], 'a@bluesoft.co.kr', true));
    }

    /**
     * open 이 아닌 작업 state.
     * @return array[]
     */
    public static function closed_states()
    {
        return ['done' => ['done'], 'failed' => ['failed']];
    }
}
