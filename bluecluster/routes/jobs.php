<?php
/**
 * /jobs 경로.
 */

/**
 * @param array $ctx
 * @param array $req ['method' => 메서드, 'seg' => 경로 태스크, 'body' => 본문, 'raw' => 본문 원문]
 * @return array 응답 본문
 * @throws BclApiError
 */
function bcl_route_jobs($ctx, $req)
{
    $seg = $req['seg'];
    $shape = $seg;
    if (isset($shape[1]) && $shape !== ['jobs', 'open']) $shape[1] = '{id}';
    if (isset($shape[3]) && $shape[2] === 'pieces' && array_slice($shape, 3) !== ['revise']) $shape[3] = '{pid}';
    $id = $seg[1] ?? '';
    $pid = $seg[3] ?? '';
    $body = $req['body'];

    return match ($req['method'] . ' /' . implode('/', $shape)) {
        'POST /jobs' => bcl_route_job_create($ctx, $body),
        'GET /jobs/open' => bcl_route_jobs_open($ctx),
        'GET /jobs/{id}' => bcl_route_job_get($ctx, $id),
        'GET /jobs/{id}/result' => bcl_job_result($ctx['pdo'], $ctx['files_dir'], $id),
        'POST /jobs/{id}/claim' => bcl_route_job_claim($ctx, $id, $body),
        'POST /jobs/{id}/lease' => bcl_route_job_lease($ctx, $id, $body),
        'POST /jobs/{id}/pieces' => bcl_route_job_pieces($ctx, $id, $body),
        'POST /jobs/{id}/pieces/revise' => bcl_route_job_revise($ctx, $id, $body),
        'POST /jobs/{id}/finish' => bcl_route_job_finish($ctx, $id, $body),
        'POST /jobs/{id}/fail' => bcl_route_job_fail($ctx, $id, $body),
        'POST /jobs/{id}/pieces/{pid}/start' => bcl_route_piece_start($ctx, $id, $pid, $body),
        'POST /jobs/{id}/pieces/{pid}/progress' => bcl_route_piece_progress($ctx, $id, $pid, $body),
        'POST /jobs/{id}/pieces/{pid}/finish' => bcl_route_piece_finish($ctx, $id, $pid, $req),
        'GET /jobs/{id}/pieces/{pid}/result' => bcl_route_piece_result($ctx, $id, $pid),
        'POST /jobs/{id}/pieces/{pid}/close' => bcl_route_piece_close($ctx, $id, $pid, $body),
        default => throw new BclApiError(404, '없는 경로'),
    };
}

/**
 * @param array $ctx
 * @param array|null $body
 * @return array
 */
function bcl_route_job_create($ctx, $body)
{
    bcl_api_require($body, ['title', 'instructions']);
    try {
        // 등록자는 본문이 아니라 토큰 주인으로 남긴다. repos 는 생략하면 지시만 있는 작업이다
        return ['job_id' => bcl_job_create($ctx['pdo'], $body['title'], $ctx['user']['email'], array_key_exists('repos', $body) ? $body['repos'] : [], $body['instructions'],
            array_key_exists('model', $body) ? $body['model'] : BCL_MODEL_DEFAULT, array_key_exists('effort', $body) ? $body['effort'] : BCL_EFFORT_DEFAULT)];
    } catch (InvalidArgumentException $e) {
        throw new BclApiError(400, $e->getMessage());
    }
}

/**
 * @param array $ctx
 * @return array
 */
function bcl_route_jobs_open($ctx)
{
    $live = bcl_route_via_token($ctx) ? bcl_node_ids_live_of($ctx['pdo'], $ctx['user']['email'], $ctx['now']) : [];
    $jobs = array_map(
        fn($job) => ['pieces' => bcl_pieces_in_plan($job['pieces'])] + $job + ['peer_key' => $live ? bcl_job_ensure_peer_key($ctx['pdo'], $job['job_id']) : null],
        bcl_jobs_open($ctx['pdo'], $ctx['now'])
    );

    return ['jobs' => $jobs];
}

/**
 * @param array $ctx
 * @param string $id
 * @return array
 * @throws BclApiError 등록되지 않은 작업
 */
function bcl_route_job_get($ctx, $id)
{
    $job = bcl_job_get($ctx['pdo'], $id) ?? throw new BclApiError(404, '등록되지 않은 작업');
    $secrets = bcl_route_via_token($ctx)
        ? bcl_job_secrets($ctx['pdo'], $job, $ctx['user']['email'], $ctx['now'])
        : ['peer_key' => null, 'bot_token' => null];

    return ['pieces' => bcl_pieces_in_plan($job['pieces'])] + $job + $secrets;
}

/**
 * 요청이 Bearer 토큰으로 들어왔는가.
 * @param array $ctx
 * @return bool
 */
function bcl_route_via_token($ctx)
{
    return !empty($ctx['via_token']);
}

/**
 * @param array $ctx
 * @param string $id
 * @param array|null $body
 * @return array
 */
function bcl_route_job_claim($ctx, $id, $body)
{
    bcl_api_require($body, ['node_id']);
    bcl_api_check_node_id($body['node_id']);
    return bcl_job_claim($ctx['pdo'], $id, $body['node_id'], $ctx['user']['email'], $ctx['now']);
}

/**
 * @param array $ctx
 * @param string $id
 * @param array|null $body
 * @return array
 */
function bcl_route_job_lease($ctx, $id, $body)
{
    bcl_api_require($body, ['node_id', 'epoch']);
    bcl_api_check_node_id($body['node_id']);
    return bcl_job_lease($ctx['pdo'], $id, $body['node_id'], $body['epoch'], $ctx['user']['email'], $ctx['now']);
}

/**
 * @param array $ctx
 * @param string $id
 * @param array|null $body
 * @return array
 */
function bcl_route_job_pieces($ctx, $id, $body)
{
    bcl_api_require($body, ['node_id', 'epoch', 'pieces']);
    bcl_api_check_node_id($body['node_id']);
    bcl_route_pieces_check($body['pieces']);
    return bcl_job_pieces($ctx['pdo'], $id, $body['node_id'], $body['epoch'], $ctx['user']['email'], $body['pieces']);
}

/**
 * @param array $ctx
 * @param string $id
 * @param array|null $body
 * @return array{ok: bool}
 * @throws BclApiError
 */
function bcl_route_job_revise($ctx, $id, $body)
{
    bcl_api_require($body, ['node_id', 'epoch', 'add', 'remove', 'after']);
    bcl_api_check_node_id($body['node_id']);
    foreach (['add', 'remove', 'after'] as $field) {
        if (!is_array($body[$field])) throw bcl_api_bad_value($field, $body[$field]);
    }
    array_walk($body['add'], 'bcl_route_piece_check');
    if (array_filter($body['remove'], 'is_string') !== $body['remove']) throw bcl_api_bad_value('remove', $body['remove']);

    return bcl_job_revise($ctx['pdo'], $id, $body['node_id'], $body['epoch'], $ctx['user']['email'], $body);
}

/**
 * 등록할 태스크 하나가 올바른지 확인한다.
 * @param mixed $piece
 * @throws BclApiError
 */
function bcl_route_piece_check($piece)
{
    bcl_api_require($piece, ['piece_id', 'repo', 'desc']);
    $key = $piece['piece_id'];
    // piece_id 가 결과 파일 이름이 된다
    if (!is_string($key) || !preg_match(BCL_PIECE_ID_PATTERN, $key) || preg_match(BCL_RESERVED_NAME_PATTERN, $key)) {
        throw bcl_api_bad_value('piece_id', $key);
    }
    foreach (['model' => BCL_MODELS, 'effort' => BCL_EFFORTS] as $field => $allowed) {
        if (isset($piece[$field]) && !in_array($piece[$field], $allowed, true)) throw bcl_api_bad_value($field, $piece[$field]);
    }
}

/**
 * 등록할 태스크 목록이 올바른지 확인한다.
 * @param mixed $pieces
 * @throws BclApiError
 */
function bcl_route_pieces_check($pieces)
{
    if (!is_array($pieces)) throw bcl_api_bad_value('pieces', $pieces);
    array_walk($pieces, 'bcl_route_piece_check');

    $keys = array_column($pieces, 'piece_id');
    $duplicates = array_diff_assoc($keys, array_unique($keys));
    if ($duplicates) throw new BclApiError(400, 'piece_id 중복: ' . reset($duplicates));

    $after_error = bcl_pieces_after_error($pieces);
    if ($after_error !== null) throw new BclApiError(400, $after_error);
}

/**
 * @param array $ctx
 * @param string $id
 * @param array|null $body
 * @return array
 */
function bcl_route_job_finish($ctx, $id, $body)
{
    bcl_api_require($body, ['node_id', 'epoch', 'summary']);
    bcl_api_check_node_id($body['node_id']);
    return bcl_job_finish($ctx['pdo'], $id, $body['node_id'], $body['epoch'], $body['summary'], $ctx['user']['email'], $ctx['now']);
}

/**
 * @param array $ctx
 * @param string $id
 * @param array|null $body
 * @return array
 */
function bcl_route_job_fail($ctx, $id, $body)
{
    bcl_api_require($body, ['node_id', 'epoch', 'reason']);
    bcl_api_check_node_id($body['node_id']);
    $reason = $body['reason'];
    if (!is_string($reason) || trim($reason) === '' || mb_strlen($reason) > BCL_FAIL_REASON_MAX) throw bcl_api_bad_value('reason', $reason);
    return bcl_job_fail($ctx['pdo'], $id, $body['node_id'], $body['epoch'], $reason, $ctx['user']['email'], $ctx['now']);
}

/**
 * @param array $ctx
 * @param string $id
 * @param string $pid
 * @param array|null $body
 * @return array
 */
function bcl_route_piece_start($ctx, $id, $pid, $body)
{
    bcl_api_require($body, ['node_id', 'account']);
    bcl_api_check_node_id($body['node_id']);
    return bcl_piece_start($ctx['pdo'], $ctx['files_dir'], $id, $pid, $body['node_id'], $body['account'], $ctx['user']['email'], $ctx['now']);
}

/**
 * @param array $ctx
 * @param string $id
 * @param string $pid
 * @param array|null $body
 * @return array
 */
function bcl_route_piece_progress($ctx, $id, $pid, $body)
{
    bcl_api_require($body, ['node_id', 'attempt_no', 'offset', 'text']);
    bcl_api_check_node_id($body['node_id']);
    if (!is_int($body['offset']) || $body['offset'] < 0) throw bcl_api_bad_value('offset', $body['offset']);
    if (!is_string($body['text']) || $body['text'] === '' || strlen($body['text']) > BCL_LIVE_CHUNK_MAX_BYTES) throw bcl_api_bad_value('text', '');

    return bcl_piece_progress($ctx['pdo'], $ctx['files_dir'], $id, $pid, [
        'node_id' => $body['node_id'],
        'token_user' => $ctx['user']['email'],
        'attempt_no' => $body['attempt_no'],
        'offset' => $body['offset'],
        'text' => $body['text'],
    ]);
}

/**
 * @param array $ctx
 * @param string $id
 * @param string $pid
 * @param array $req
 * @return array
 */
function bcl_route_piece_finish($ctx, $id, $pid, $req)
{
    $body = $req['body'];
    bcl_api_require($body, ['node_id', 'attempt_no', 'status', 'result', 'patch', 'log']);
    bcl_api_check_node_id($body['node_id']);
    if (!in_array($body['status'], BCL_FINISH_STATUSES, true)) throw bcl_api_bad_value('status', $body['status']);
    foreach (['result', 'patch'] as $field) {
        if (!is_string($body[$field])) throw bcl_api_bad_value($field, $body[$field]);
    }
    foreach (['model_used' => BCL_MODELS, 'effort_used' => BCL_EFFORTS] as $field => $allowed) {
        if (array_key_exists($field, $body) && !in_array($body[$field], $allowed, true)) throw bcl_api_bad_value($field, $body[$field]);
    }
    if (array_key_exists('ok', $body) && !is_bool($body['ok'])) throw bcl_api_bad_value('ok', $body['ok']);

    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
    // 연관 배열로 읽은 본문은 빈 객체 {} 가 [] 로 바뀌므로 log 는 객체로 다시 읽는다
    $log = json_decode($req['raw'])->log;

    return bcl_piece_finish($ctx['pdo'], $ctx['files_dir'], $id, $pid, [
        'node_id' => $body['node_id'],
        'token_user' => $ctx['user']['email'],
        'attempt_no' => $body['attempt_no'],
        'status' => $body['status'],
        'result' => $body['result'],
        'patch' => $body['patch'],
        'log_json' => json_encode($log, $flags),
        'redactions_json' => empty($body['redactions']) ? '{}' : json_encode($body['redactions'], $flags),
        'model_used' => $body['model_used'] ?? null,
        'effort_used' => $body['effort_used'] ?? null,
        'ok' => $body['ok'] ?? null,
    ], $ctx['now']);
}

/**
 * @param array $ctx
 * @param string $id
 * @param string $pid
 * @return array
 * @throws BclApiError 토큰 요청이 아닐 때
 */
function bcl_route_piece_result($ctx, $id, $pid)
{
    if (!bcl_route_via_token($ctx)) throw new BclApiError(403, '결과를 볼 수 없음');
    return bcl_piece_result($ctx['pdo'], $ctx['files_dir'], $id, $pid, $ctx['user']['email'], $ctx['now']);
}

/**
 * @param array $ctx
 * @param string $id
 * @param string $pid
 * @param array|null $body
 * @return array
 */
function bcl_route_piece_close($ctx, $id, $pid, $body)
{
    bcl_api_require($body, ['node_id', 'epoch', 'attempt_no', 'status']);
    bcl_api_check_node_id($body['node_id']);
    if (!in_array($body['status'], BCL_CLOSE_STATUSES, true)) throw bcl_api_bad_value('status', $body['status']);
    return bcl_piece_close($ctx['pdo'], $id, $pid, $body['node_id'], $body['epoch'], $body['attempt_no'], $body['status'], $ctx['user']['email'], $ctx['now']);
}
