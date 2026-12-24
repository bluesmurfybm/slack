<?php
/**
 * 작업·태스크·시도·노드 조회와 작업 등록.
 */

/**
 * 작업을 등록한다.
 * @param PDO $pdo
 * @param string $title
 * @param string $submitter 포털 이메일
 * @param string[] $repos 비어 있으면 지시만 있는 작업
 * @param string $instructions
 * @param string $model 목표 모델
 * @param string $effort 목표 추론 깊이
 * @return string job_key
 * @throws InvalidArgumentException 필수 값이 없거나 repos·model·effort 가 잘못됐을 때
 */
function bcl_job_create($pdo, $title, $submitter, $repos, $instructions, $model = BCL_MODEL_DEFAULT, $effort = BCL_EFFORT_DEFAULT)
{
    foreach (['title' => $title, 'submitter' => $submitter, 'instructions' => $instructions] as $field => $value) {
        if (trim((string)$value) === '') throw new InvalidArgumentException('필수 값 없음: ' . $field);
    }
    // repos 는 비어 있어도 된다(지시만 있는 작업)
    if (!is_array($repos) || array_filter($repos, fn($repo) => !is_string($repo) || $repo === '')) {
        throw new InvalidArgumentException('repos 값 오류');
    }
    if (!in_array($model, [BCL_AUTO, ...BCL_MODELS], true)) throw new InvalidArgumentException('model 값 오류');
    if (!in_array($effort, [BCL_AUTO, ...BCL_EFFORTS], true)) throw new InvalidArgumentException('effort 값 오류');

    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO bcl_jobs (title, submitter, repos, instructions, model, effort, peer_key, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$title, $submitter, json_encode(array_values($repos), JSON_UNESCAPED_UNICODE), $instructions, $model, $effort, bin2hex(random_bytes(32)), time()]);
        $id = (int)$pdo->lastInsertId();
        $key = 'job-' . $id;
        $pdo->prepare("UPDATE bcl_jobs SET job_key = ? WHERE id = ?")->execute([$key, $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return $key;
}

/**
 * 작업 하나를 태스크·시도와 함께 가져온다.
 * @param PDO $pdo
 * @param string $job_key
 * @return array|null
 */
function bcl_job_get($pdo, $job_key)
{
    $st = $pdo->prepare("SELECT * FROM bcl_jobs WHERE job_key = ?");
    $st->execute([$job_key]);
    $rows = $st->fetchAll();

    return $rows ? bcl_jobs_shape($pdo, $rows)[0] : null;
}

/**
 * 리더가 필요한 작업 목록.
 * @param PDO $pdo
 * @param int $now
 * @return array[]
 */
function bcl_jobs_open($pdo, $now)
{
    $st = $pdo->prepare("SELECT * FROM bcl_jobs
                         WHERE state = 'open' AND (leader IS NULL OR lease_until <= ?) ORDER BY id");
    $st->execute([$now]);

    return bcl_jobs_shape($pdo, $st->fetchAll());
}

/**
 * 화면용 작업 목록. 최근에 등록한 것이 먼저다.
 * @param PDO $pdo
 * @param string $state open|closed(끝난 작업)
 * @return array[]
 */
function bcl_jobs_list($pdo, $state)
{
    $where = $state === 'closed' ? "state IN ('done', 'failed')" : "state = 'open'";

    return bcl_jobs_shape($pdo, $pdo->query("SELECT * FROM bcl_jobs WHERE {$where} ORDER BY id DESC")->fetchAll());
}

/**
 * 이 사용자가 작업을 취소할 수 있는지.
 * @param array $job 작업
 * @param string $email 포털 이메일
 * @param bool $is_admin 포털 관리자인지
 * @return bool
 */
function bcl_job_cancelable($job, $email, $is_admin)
{
    return $job['state'] === 'open' && ($is_admin || strtolower($job['submitter']) === strtolower($email));
}

/**
 * 화면에서 작업을 취소한다.
 * @param PDO $pdo
 * @param string $job_key
 * @param string $email 포털 이메일
 * @param bool $is_admin 포털 관리자인지
 * @param int $now
 * @throws InvalidArgumentException 없는 작업이거나 취소할 수 없을 때
 */
function bcl_job_cancel($pdo, $job_key, $email, $is_admin, $now)
{
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT id, state, submitter FROM bcl_jobs WHERE job_key = ? FOR UPDATE");
        $st->execute([$job_key]);
        $job = $st->fetch();
        if (!$job) throw new InvalidArgumentException('등록되지 않은 작업');
        if (!bcl_job_cancelable($job, $email, $is_admin)) throw new InvalidArgumentException('작업을 취소할 수 없음');

        $pdo->prepare("UPDATE bcl_jobs SET state = 'failed', fail_reason = ?, finished_at = ? WHERE id = ?")
            ->execute([BCL_CANCEL_REASON, $now, $job['id']]);
        portal_api_temp_token_delete($pdo, bcl_bot_token_ref($job_key));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * 다시 시도할 수 있는 작업인지.
 * @param array{state: string, submitter: string} $job
 * @param string $email 포털 이메일
 * @param bool $is_admin 포털 관리자인지
 * @return bool
 */
function bcl_job_retryable($job, $email, $is_admin)
{
    return $job['state'] === 'failed' && ($is_admin || strtolower($job['submitter']) === strtolower($email));
}

/**
 * 실패한 작업을 다시 시도한다.
 * @param PDO $pdo
 * @param string $job_key
 * @param string $email 포털 이메일
 * @param bool $is_admin 포털 관리자인지
 * @throws InvalidArgumentException 없는 작업이거나 다시 시도할 수 없을 때
 */
function bcl_job_retry($pdo, $job_key, $email, $is_admin)
{
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT id, state, submitter FROM bcl_jobs WHERE job_key = ? FOR UPDATE");
        $st->execute([$job_key]);
        $job = $st->fetch();
        if (!$job) throw new InvalidArgumentException('등록되지 않은 작업');
        if (!bcl_job_retryable($job, $email, $is_admin)) throw new InvalidArgumentException('작업을 다시 시도할 수 없음');

        $pdo->prepare("UPDATE bcl_jobs SET state = 'open', fail_reason = NULL, finished_at = NULL, lease_until = 0 WHERE id = ?")
            ->execute([$job['id']]);
        $pdo->prepare("UPDATE bcl_attempts a JOIN bcl_pieces p ON p.id = a.piece_id SET a.closed_by = ?
                        WHERE p.job_id = ? AND p.state <> 'done' AND a.status = 'lost' AND a.closed_by IS NULL")
            ->execute([BCL_RETRY_CLOSED_BY, $job['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * 작업 봇 임시 토큰의 ref.
 * @param string $job_key
 * @return string
 */
function bcl_bot_token_ref($job_key)
{
    return BCL_BOT_TOKEN_REF_PREFIX . $job_key;
}

/**
 * 작업의 peer_key. 없던 작업은 새로 채운다.
 * @param PDO $pdo
 * @param string $job_key
 * @return string 없는 작업이면 ''
 */
function bcl_job_ensure_peer_key($pdo, $job_key)
{
    $st = $pdo->prepare("SELECT peer_key FROM bcl_jobs WHERE job_key = ?");
    $st->execute([$job_key]);
    $peer_key = $st->fetchColumn();
    if ($peer_key !== null) return (string)$peer_key;

    // 동시에 채우는 요청이 있어도 먼저 쓴 값 하나만 남게 비어 있을 때만 쓰고 다시 읽는다
    $pdo->prepare("UPDATE bcl_jobs SET peer_key = ? WHERE job_key = ? AND peer_key IS NULL")->execute([bin2hex(random_bytes(32)), $job_key]);
    $st->execute([$job_key]);

    return (string)$st->fetchColumn();
}

/**
 * 그 사용자의 살아 있는 노드 이름.
 * @param PDO $pdo
 * @param string $email 토큰 주인 이메일
 * @param int $now
 * @return string[]
 */
function bcl_node_ids_live_of($pdo, $email, $now)
{
    $st = $pdo->prepare("SELECT node_id FROM bcl_nodes WHERE token_user = ? AND last_seen >= ? ORDER BY node_id");
    $st->execute([$email, $now - BCL_NODE_TTL_S]);

    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * 요청한 토큰 주인에게 줄 작업 비밀값.
 * @param PDO $pdo
 * @param array $job 규약 job 모양
 * @param string $email 토큰 주인 이메일
 * @param int $now
 * @return array ['peer_key' => string|null, 'bot_token' => string|null]
 */
function bcl_job_secrets($pdo, $job, $email, $now)
{
    $live = bcl_node_ids_live_of($pdo, $email, $now);
    if (!$live) return ['peer_key' => null, 'bot_token' => null];

    $peer_key = bcl_job_ensure_peer_key($pdo, $job['job_id']);
    if (!bcl_job_is_led_by($pdo, $job['job_id'], $email, $live) && !bcl_job_has_running_attempt_of($pdo, $job['job_id'], $email, $live)) {
        return ['peer_key' => $peer_key, 'bot_token' => null];
    }
    $token = portal_api_temp_token_get($pdo, bcl_bot_token_ref($job['job_id']), $now);

    return ['peer_key' => $peer_key, 'bot_token' => $token === '' ? null : $token];
}

/**
 * 그 사용자가 그 노드들 중 하나로 차지한 리더인가.
 * @param PDO $pdo
 * @param string $job_key
 * @param string $email 토큰 주인 이메일
 * @param string[] $node_ids
 * @return bool
 */
function bcl_job_is_led_by($pdo, $job_key, $email, $node_ids)
{
    $st = $pdo->prepare("SELECT leader, leader_user FROM bcl_jobs WHERE job_key = ?");
    $st->execute([$job_key]);
    $job = $st->fetch();

    return $job && in_array($job['leader'], $node_ids, true) && strtolower((string)$job['leader_user']) === strtolower($email);
}

/**
 * 그 사용자가 시작한 시도가 그 노드들 중 하나에서 실행 중인가.
 * @param PDO $pdo
 * @param string $job_key
 * @param string $email 토큰 주인 이메일
 * @param string[] $node_ids
 * @return bool
 */
function bcl_job_has_running_attempt_of($pdo, $job_key, $email, $node_ids)
{
    if (!$node_ids) return false;

    $in = implode(',', array_fill(0, count($node_ids), '?'));
    $st = $pdo->prepare("SELECT 1 FROM bcl_attempts a JOIN bcl_pieces p ON p.id = a.piece_id JOIN bcl_jobs j ON j.id = p.job_id
                         WHERE j.job_key = ? AND a.status = 'running' AND a.token_user = ? AND a.node_id IN ({$in}) LIMIT 1");
    $st->execute(array_merge([$job_key, $email], $node_ids));

    return $st->fetchColumn() !== false;
}

/**
 * 살아 있는 노드 목록.
 * @param PDO $pdo
 * @param int $now
 * @return array[]
 */
function bcl_nodes_live($pdo, $now)
{
    $st = $pdo->prepare("SELECT * FROM bcl_nodes WHERE last_seen >= ? ORDER BY node_id");
    $st->execute([$now - BCL_NODE_TTL_S]);

    return array_map('bcl_node_shape', $st->fetchAll());
}

/**
 * 노드 행을 규약의 node 모양으로 바꾼다.
 * @param array $row bcl_nodes 행
 * @return array{node_id: string, account: string, addr: string, free_cpu: float, free_mem: int, running: int, attempts: mixed, last_seen: int}
 */
function bcl_node_shape($row)
{
    return [
        'node_id' => $row['node_id'],
        'account' => $row['account'],
        'addr' => $row['addr'],
        'free_cpu' => (float)$row['free_cpu'],
        'free_mem' => (int)$row['free_mem'],
        'running' => (int)$row['running'],
        'attempts' => json_decode($row['attempts'], true),
        'last_seen' => (int)$row['last_seen'],
    ];
}

/**
 * 최근에 신호가 있던 노드 목록.
 * @param PDO $pdo
 * @param int $now
 * @return array{node_id: string, account: string, addr: string, free_cpu: float, free_mem: int, running: int, attempts: mixed, last_seen: int, live: bool}[]
 */
function bcl_nodes_recent($pdo, $now)
{
    $st = $pdo->prepare("SELECT * FROM bcl_nodes WHERE last_seen >= ?
                         ORDER BY (last_seen >= ?) DESC, node_id");
    $st->execute([$now - BCL_NODE_RECENT_S, $now - BCL_NODE_TTL_S]);

    return array_map(function ($row) use ($now) {
        return bcl_node_shape($row) + ['live' => (int)$row['last_seen'] >= $now - BCL_NODE_TTL_S];
    }, $st->fetchAll());
}

/**
 * 노드별로 리더를 맡고 있는 열린 작업 번호.
 * @param PDO $pdo
 * @param int $now
 * @return array<string, string[]>
 */
function bcl_jobs_led_by_node($pdo, $now)
{
    $st = $pdo->prepare("SELECT leader, job_key FROM bcl_jobs
                         WHERE state = 'open' AND leader IS NOT NULL AND lease_until >= ? ORDER BY id");
    $st->execute([$now]);

    $led = [];
    foreach ($st->fetchAll() as $row) $led[$row['leader']][] = $row['job_key'];

    return $led;
}

/**
 * 열린 작업의 실행 중·대기 태스크 수와 열린 작업 수.
 * @param PDO $pdo
 * @return array{running: int, pending: int, open_jobs: int}
 */
function bcl_pieces_count_open($pdo)
{
    $counts = ['running' => 0, 'pending' => 0, 'open_jobs' => (int)$pdo->query("SELECT COUNT(*) FROM bcl_jobs WHERE state = 'open'")->fetchColumn()];

    $rows = $pdo->query("SELECT p.state, COUNT(*) AS n FROM bcl_pieces p JOIN bcl_jobs j ON j.id = p.job_id
                         WHERE j.state = 'open' AND p.state IN ('running', 'pending') GROUP BY p.state")->fetchAll();
    foreach ($rows as $row) $counts[$row['state']] = (int)$row['n'];

    return $counts;
}

/**
 * 저장된 after_keys 값을 문자열 목록으로 푼다.
 * @param string|null $json after_keys 열 값
 * @return string[]
 */
function bcl_after_keys_decode($json)
{
    $keys = json_decode((string)$json, true);
    if (!is_array($keys) || !array_is_list($keys)) return [];

    return array_values(array_filter($keys, 'is_string'));
}

/**
 * 뺀 태스크를 걸러 낸다.
 * @param array[] $pieces
 * @return array[]
 */
function bcl_pieces_in_plan($pieces)
{
    return array_values(array_filter($pieces, fn($piece) => $piece['state'] !== 'removed'));
}

/**
 * 작업 행들을 규약의 job 모양으로 바꾼다.
 * @param PDO $pdo
 * @param array[] $jobs bcl_jobs 행
 * @return array[]
 */
function bcl_jobs_shape($pdo, $jobs)
{
    if (!$jobs) return [];

    $job_ids = array_column($jobs, 'id');
    $in = implode(',', array_fill(0, count($job_ids), '?'));
    $st = $pdo->prepare("SELECT * FROM bcl_pieces WHERE job_id IN ({$in}) ORDER BY id");
    $st->execute($job_ids);
    $piece_rows = $st->fetchAll();

    $attempts_by_piece = [];
    if ($piece_rows) {
        $piece_ids = array_column($piece_rows, 'id');
        $in = implode(',', array_fill(0, count($piece_ids), '?'));
        $st = $pdo->prepare("SELECT * FROM bcl_attempts WHERE piece_id IN ({$in}) ORDER BY piece_id, attempt_no");
        $st->execute($piece_ids);
        foreach ($st->fetchAll() as $row) {
            $attempts_by_piece[$row['piece_id']][] = [
                'attempt_no' => (int)$row['attempt_no'],
                'node_id' => $row['node_id'],
                'account' => $row['account'],
                'status' => $row['status'],
                'started' => (int)$row['started'],
                'ended' => $row['ended'] === null ? null : (int)$row['ended'],
                'result_path' => $row['result_path'],
                'patch_path' => $row['patch_path'],
                'log_path' => $row['log_path'],
                'redactions' => $row['redactions'] === null ? null : (json_decode($row['redactions'], true) ?: new stdClass()),
                'closed_by' => $row['closed_by'],
                'model_used' => $row['model_used'],
                'effort_used' => $row['effort_used'],
                'ok' => $row['ok'] === null ? null : (bool)$row['ok'],
            ];
        }
    }

    $pieces_by_job = [];
    foreach ($piece_rows as $row) {
        $attempts = $attempts_by_piece[$row['id']] ?? [];
        $done = array_filter($attempts, function ($attempt) {
            return $attempt['status'] === 'done';
        });
        $pieces_by_job[$row['job_id']][] = [
            'piece_id' => $row['piece_key'],
            'repo' => $row['repo'],
            'desc' => $row['piece_desc'],
            'after' => bcl_after_keys_decode($row['after_keys']),
            'model' => $row['model'],
            'effort' => $row['effort'],
            'state' => $row['state'],
            'ok' => $done ? end($done)['ok'] : null,
            'attempts' => $attempts,
        ];
    }

    return array_map(function ($row) use ($pieces_by_job) {
        return [
            'job_id' => $row['job_key'],
            'title' => $row['title'],
            'submitter' => $row['submitter'],
            'repos' => json_decode($row['repos'], true),
            'instructions' => $row['instructions'],
            'model' => $row['model'],
            'effort' => $row['effort'],
            'state' => $row['state'],
            'leader' => $row['leader'],
            'epoch' => (int)$row['epoch'],
            'lease_until' => (int)$row['lease_until'],
            'summary' => $row['summary'],
            'fail_reason' => $row['fail_reason'],
            'pieces' => $pieces_by_job[$row['id']] ?? [],
        ];
    }, $jobs);
}
