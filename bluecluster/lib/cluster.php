<?php
/**
 * 리더·태스크·시도·노드 상태 바꾸기.
 */

/**
 * 작업 행을 잠근 트랜잭션 안에서 $fn 을 실행한다.
 * @param PDO $pdo
 * @param string $job_key
 * @param callable $fn function (array $job) 작업 행을 받아 응답을 돌려준다
 * @return array
 * @throws BclApiError 등록되지 않은 작업
 */
function bcl_with_job_lock($pdo, $job_key, $fn)
{
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM bcl_jobs WHERE job_key = ? FOR UPDATE");
        $st->execute([$job_key]);
        $job = $st->fetch();
        if (!$job) throw new BclApiError(404, '등록되지 않은 작업');
        $out = $fn($job);
        $pdo->commit();
        return $out;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * 요청자가 작업의 현재 리더인가.
 * @param array $job bcl_jobs 행
 * @param mixed $node_id
 * @param mixed $epoch
 * @param string $token_user 요청한 토큰의 주인 이메일
 * @return bool
 */
function bcl_is_leader($job, $node_id, $epoch, $token_user)
{
    return $job['leader'] !== null && $job['leader'] === $node_id && $epoch === (int)$job['epoch']
        && strtolower((string)$job['leader_user']) === strtolower($token_user);
}

/**
 * 요청자가 끝나지 않은 작업의 현재 리더인가.
 * @param array $job bcl_jobs 행
 * @param mixed $node_id
 * @param mixed $epoch
 * @param string $token_user 요청한 토큰의 주인 이메일
 * @return bool
 */
function bcl_is_open_leader($job, $node_id, $epoch, $token_user)
{
    return $job['state'] === 'open' && bcl_is_leader($job, $node_id, $epoch, $token_user);
}

/**
 * 그 노드가 그 사용자의 살아 있는 노드인가.
 * @param PDO $pdo
 * @param string $node_id
 * @param string $token_user 토큰 주인 이메일
 * @param int $now
 * @return bool
 */
function bcl_node_is_live_of($pdo, $node_id, $token_user, $now)
{
    return in_array($node_id, bcl_node_ids_live_of($pdo, $token_user, $now), true);
}

/**
 * @param PDO $pdo
 * @param array $job bcl_jobs 행
 * @param string $piece_key
 * @return array bcl_pieces 행
 * @throws BclApiError 없는 태스크
 */
function bcl_piece_row($pdo, $job, $piece_key)
{
    $st = $pdo->prepare("SELECT * FROM bcl_pieces WHERE job_id = ? AND piece_key = ?");
    $st->execute([$job['id'], $piece_key]);
    $piece = $st->fetch();
    if (!$piece) throw new BclApiError(404, '없는 태스크');
    return $piece;
}

/**
 * @param PDO $pdo
 * @param array $piece bcl_pieces 행
 * @param mixed $attempt_no
 * @return array bcl_attempts 행
 * @throws BclApiError 없는 시도
 */
function bcl_attempt_row($pdo, $piece, $attempt_no)
{
    $st = $pdo->prepare("SELECT * FROM bcl_attempts WHERE piece_id = ? AND attempt_no = ?");
    $st->execute([$piece['id'], is_int($attempt_no) ? $attempt_no : 0]);
    $attempt = $st->fetch();
    if (!$attempt) throw new BclApiError(404, '없는 시도');
    return $attempt;
}

/**
 * 시도를 끝낸다.
 * @param PDO $pdo
 * @param array $piece bcl_pieces 행
 * @param array $attempt bcl_attempts 행
 * @param string $status
 * @param int $now
 */
function bcl_attempt_end($pdo, $piece, $attempt, $status, $now)
{
    $pdo->prepare("UPDATE bcl_attempts SET status = ?, ended = ? WHERE id = ?")->execute([$status, $now, $attempt['id']]);

    // 지난 시도가 늦게 끝나도 지금 실행 중인 시도의 태스크 상태는 건드리지 않는다
    $st = $pdo->prepare("SELECT MAX(attempt_no) FROM bcl_attempts WHERE piece_id = ?");
    $st->execute([$piece['id']]);
    if ((int)$st->fetchColumn() !== (int)$attempt['attempt_no']) return;

    $pdo->prepare("UPDATE bcl_pieces SET state = ? WHERE id = ?")->execute([$status === 'done' ? 'done' : 'pending', $piece['id']]);
}

/**
 * 리더 자리를 차지한다.
 * @param PDO $pdo
 * @param string $job_key
 * @param string $node_id
 * @param string $token_user 요청한 토큰의 주인 이메일
 * @param int $now
 * @return array ['ok' => bool, 'leader' => 리더, 'epoch' => int]
 */
function bcl_job_claim($pdo, $job_key, $node_id, $token_user, $now)
{
    return bcl_with_job_lock($pdo, $job_key, function ($job) use ($pdo, $node_id, $token_user, $now) {
        $held = $job['leader'] !== null && $now < (int)$job['lease_until'];
        if ($job['state'] !== 'open' || $held || !bcl_node_is_live_of($pdo, $node_id, $token_user, $now)) {
            return ['ok' => false, 'leader' => $job['leader'], 'epoch' => (int)$job['epoch']];
        }

        $epoch = (int)$job['epoch'] + 1;
        $pdo->prepare("UPDATE bcl_jobs SET leader = ?, leader_user = ?, epoch = ?, lease_until = ? WHERE id = ?")
            ->execute([$node_id, $token_user, $epoch, $now + BCL_LEASE_S, $job['id']]);
        bcl_bot_token_issue_once($pdo, $job['job_key'], $now);
        return ['ok' => true, 'leader' => $node_id, 'epoch' => $epoch];
    });
}

/**
 * 작업 봇 임시 토큰을 작업마다 한 번만 발급한다.
 * @param PDO $pdo
 * @param string $job_key
 * @param int $now
 */
function bcl_bot_token_issue_once($pdo, $job_key, $now)
{
    $ref = bcl_bot_token_ref($job_key);
    // 만료된 토큰도 작업이 끝날 때까지 행이 남아 있어 다시 발급되지 않는다
    if (portal_api_temp_token_exists($pdo, $ref)) return;
    $bot = portal_bot_user_id($pdo);
    if ($bot === null) return;

    portal_api_temp_token_issue($pdo, $bot, $ref, BCL_BOT_TOKEN_TTL_S, $now);
}

/**
 * 리더 리스를 늘린다.
 * @param PDO $pdo
 * @param string $job_key
 * @param string $node_id
 * @param int $epoch
 * @param string $token_user 요청한 토큰의 주인 이메일
 * @param int $now
 * @return array ['ok' => bool]
 */
function bcl_job_lease($pdo, $job_key, $node_id, $epoch, $token_user, $now)
{
    return bcl_with_job_lock($pdo, $job_key, function ($job) use ($pdo, $node_id, $epoch, $token_user, $now) {
        if (!bcl_is_open_leader($job, $node_id, $epoch, $token_user)) return ['ok' => false];

        $pdo->prepare("UPDATE bcl_jobs SET lease_until = ? WHERE id = ?")->execute([$now + BCL_LEASE_S, $job['id']]);
        return ['ok' => true];
    });
}

/**
 * 태스크 목록을 한 번만 등록한다.
 * @param PDO $pdo
 * @param string $job_key
 * @param string $node_id
 * @param int $epoch
 * @param string $token_user 요청한 토큰의 주인 이메일
 * @param array{piece_id: string, repo: string, desc: string, after?: string[]}[] $pieces
 * @return array ['ok' => bool]
 */
function bcl_job_pieces($pdo, $job_key, $node_id, $epoch, $token_user, $pieces)
{
    return bcl_with_job_lock($pdo, $job_key, function ($job) use ($pdo, $node_id, $epoch, $token_user, $pieces) {
        if (!bcl_is_open_leader($job, $node_id, $epoch, $token_user)) return ['ok' => false];

        $st = $pdo->prepare("SELECT COUNT(*) FROM bcl_pieces WHERE job_id = ?");
        $st->execute([$job['id']]);
        if ((int)$st->fetchColumn() > 0) return ['ok' => true];

        bcl_pieces_insert($pdo, $job, $pieces);
        return ['ok' => true];
    });
}

/**
 * 태스크들의 after 에서 문제를 찾는다. 이름은 대소문자를 구분한다.
 * @param array[] $pieces piece_id 가 올바른 태스크들
 * @return string|null 문제가 없으면 null, 있으면 400 에 실을 문구
 */
function bcl_pieces_after_error($pieces)
{
    $names = array_column($pieces, 'piece_id');
    $graph = [];
    foreach ($pieces as $piece) {
        $key = $piece['piece_id'];
        $after = $piece['after'] ?? [];
        if (!is_array($after) || !array_is_list($after) || array_filter($after, 'is_string') !== $after) {
            return 'after 값 오류: ' . json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $duplicates = array_diff_assoc($after, array_unique($after));
        if ($duplicates) return 'after 중복: ' . reset($duplicates);
        if (in_array($key, $after, true)) return 'after 에 자기 자신: ' . $key;
        $unknown = array_diff($after, $names);
        if ($unknown) return 'after 에 없는 태스크: ' . reset($unknown);
        $graph[$key] = $after;
    }

    $state = [];
    $visit = function ($key, $path) use (&$visit, &$state, $graph) {
        if (($state[$key] ?? 0) === 2) return null;
        if (($state[$key] ?? 0) === 1) return 'after 순환: ' . implode(' -> ', array_merge(array_slice($path, array_search($key, $path, true)), [$key]));
        $state[$key] = 1;
        foreach ($graph[$key] as $before) {
            $cycle = $visit($before, array_merge($path, [$key]));
            if ($cycle !== null) return $cycle;
        }
        $state[$key] = 2;
        return null;
    };
    foreach (array_keys($graph) as $key) {
        $cycle = $visit((string)$key, []);
        if ($cycle !== null) return $cycle;
    }
    return null;
}

/**
 * 진행 중인 작업의 태스크 구성을 바꾼다.
 * @param PDO $pdo
 * @param string $job_key
 * @param string $node_id
 * @param int $epoch
 * @param string $token_user 요청한 토큰의 주인 이메일
 * @param array{add: array{piece_id: string, repo: string, desc: string, after?: string[]}[], remove: string[], after: array<string, string[]>} $change
 * @return array{ok: bool}
 * @throws BclApiError 바꿀 수 없는 구성일 때
 */
function bcl_job_revise($pdo, $job_key, $node_id, $epoch, $token_user, $change)
{
    return bcl_with_job_lock($pdo, $job_key, function ($job) use ($pdo, $node_id, $epoch, $token_user, $change) {
        if (!bcl_is_open_leader($job, $node_id, $epoch, $token_user)) return ['ok' => false];

        $rows = bcl_jobs_shape($pdo, [$job])[0]['pieces'];
        bcl_revise_check($rows, $change);

        $update = $pdo->prepare("UPDATE bcl_pieces SET state = 'removed' WHERE job_id = ? AND piece_key = ?");
        foreach ($change['remove'] as $key) $update->execute([$job['id'], $key]);
        $update = $pdo->prepare("UPDATE bcl_pieces SET after_keys = ? WHERE job_id = ? AND piece_key = ?");
        foreach ($change['after'] as $key => $after) $update->execute([json_encode($after), $job['id'], $key]);
        bcl_pieces_insert($pdo, $job, $change['add']);
        return ['ok' => true];
    });
}

/**
 * 바꾸려는 태스크 구성이 올바른지 확인한다.
 * @param array[] $pieces 작업의 지금 태스크
 * @param array{add: array[], remove: string[], after: array<string, string[]>} $change
 * @throws BclApiError
 */
function bcl_revise_check($pieces, $change)
{
    // 결과 폴더는 Windows 에 있어 대소문자만 다른 이름도 겹친다
    $names = array_map('strtolower', array_merge(array_column($pieces, 'piece_id'), array_column($change['add'], 'piece_id')));
    if (count($names) > BCL_JOB_PIECES_MAX) throw new BclApiError(400, '태스크 수 초과');
    $duplicates = array_diff_assoc($names, array_unique($names));
    if ($duplicates) throw new BclApiError(400, 'piece_id 중복: ' . reset($duplicates));

    $left = array_column(bcl_pieces_in_plan($pieces), null, 'piece_id');
    foreach ($change['remove'] as $key) {
        $state = $left[$key]['state'] ?? '';
        $failed = $state === 'done' && $left[$key]['ok'] === false;
        if ($state !== 'pending' && !$failed) throw new BclApiError(400, '뺄 수 없는 태스크: ' . $key);
        unset($left[$key]);
    }
    foreach ($change['after'] as $key => $after) {
        if (($left[$key]['state'] ?? '') !== 'pending') throw new BclApiError(400, '순서를 바꿀 수 없는 태스크: ' . $key);
        $left[$key]['after'] = $after;
    }

    $planned = array_merge(array_values($left), $change['add']);
    if (!$planned) throw new BclApiError(400, '남는 태스크 없음');
    $after_error = bcl_pieces_after_error($planned);
    if ($after_error !== null) throw new BclApiError(400, $after_error);
}

/**
 * @param PDO $pdo
 * @param array $job bcl_jobs 행
 * @param array{piece_id: string, repo: string, desc: string, after?: string[]}[] $pieces
 */
function bcl_pieces_insert($pdo, $job, $pieces)
{
    $insert = $pdo->prepare("INSERT INTO bcl_pieces (job_id, piece_key, repo, piece_desc, after_keys, model, effort) VALUES (?, ?, ?, ?, ?, ?, ?)");
    foreach ($pieces as $piece) {
        $insert->execute([$job['id'], $piece['piece_id'], $piece['repo'], $piece['desc'], json_encode($piece['after'] ?? []), $piece['model'] ?? null, $piece['effort'] ?? null]);
    }
}

/**
 * 태스크 시도를 시작한다.
 * @param PDO $pdo
 * @param string $files_dir
 * @param string $job_key
 * @param string $piece_key
 * @param string $node_id
 * @param string $account
 * @param string $token_user 요청한 토큰의 주인 이메일
 * @param int $now
 * @return array ['ok' => bool, 'attempt_no' => int|null]
 */
function bcl_piece_start($pdo, $files_dir, $job_key, $piece_key, $node_id, $account, $token_user, $now)
{
    return bcl_with_job_lock($pdo, $job_key, function ($job) use ($pdo, $files_dir, $piece_key, $node_id, $account, $token_user, $now) {
        $piece = bcl_piece_row($pdo, $job, $piece_key);
        // 끝내도 결과를 저장할 수 없는 시도는 만들지 않는다
        if ($job['state'] !== 'open' || $piece['state'] !== 'pending' || !bcl_node_is_live_of($pdo, $node_id, $token_user, $now)
            || !bcl_files_prepare_dir($files_dir)) {
            return ['ok' => false, 'attempt_no' => null];
        }

        $st = $pdo->prepare("SELECT COALESCE(MAX(attempt_no), 0) + 1 FROM bcl_attempts WHERE piece_id = ?");
        $st->execute([$piece['id']]);
        $attempt_no = (int)$st->fetchColumn();
        $pdo->prepare("INSERT INTO bcl_attempts (piece_id, attempt_no, node_id, account, token_user, started) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$piece['id'], $attempt_no, $node_id, $account, $token_user, $now]);
        $pdo->prepare("UPDATE bcl_pieces SET state = 'running' WHERE id = ?")->execute([$piece['id']]);
        return ['ok' => true, 'attempt_no' => $attempt_no];
    });
}

/**
 * 끝난 태스크의 결과 본문을 준다.
 * @param PDO $pdo
 * @param string $files_dir
 * @param string $job_key
 * @param string $piece_key
 * @param string $email 요청한 토큰 주인 이메일
 * @param int $now
 * @return array{piece_id: string, attempt_no: int, ok: bool|null, result: string, truncated: bool}
 * @throws BclApiError 없는 작업·태스크, 볼 수 없는 주인, 끝난 시도 없음
 */
function bcl_piece_result($pdo, $files_dir, $job_key, $piece_key, $email, $now)
{
    $st = $pdo->prepare("SELECT * FROM bcl_jobs WHERE job_key = ?");
    $st->execute([$job_key]);
    $job = $st->fetch() ?: throw new BclApiError(404, '등록되지 않은 작업');
    $piece = bcl_piece_row($pdo, $job, $piece_key);

    $live = bcl_node_ids_live_of($pdo, $email, $now);
    if (!bcl_job_is_led_by($pdo, $job_key, $email, $live) && !bcl_job_has_running_attempt_of($pdo, $job_key, $email, $live)) {
        throw new BclApiError(403, '결과를 볼 수 없음');
    }

    $st = $pdo->prepare("SELECT attempt_no, ok, result_path FROM bcl_attempts WHERE piece_id = ? AND status = 'done' ORDER BY attempt_no DESC LIMIT 1");
    $st->execute([$piece['id']]);
    $attempt = $st->fetch() ?: throw new BclApiError(404, '끝난 시도 없음');

    return [
        'piece_id' => $piece['piece_key'],
        'attempt_no' => (int)$attempt['attempt_no'],
        'ok' => $attempt['ok'] === null ? null : (bool)$attempt['ok'],
    ] + bcl_result_body($files_dir, $attempt['result_path']);
}

/**
 * 저장된 결과 본문.
 * @param string $files_dir
 * @param string|null $stored 저장된 경로
 * @return array{result: string, truncated: bool}
 */
function bcl_result_body($files_dir, $stored)
{
    $path = bcl_files_safe_path($stored, realpath($files_dir));
    $tail = bcl_files_tail($path === null ? '' : (string)file_get_contents($path), BCL_RESULT_MAX_BYTES);

    return ['result' => $tail['text'], 'truncated' => $tail['truncated']];
}

/**
 * 작업의 결과.
 * @param PDO $pdo
 * @param string $files_dir
 * @param string $job_key
 * @return array{job_id: string, title: string, submitter: string, state: string, fail_reason: string|null, summary: string|null, pieces: array{piece_id: string, state: string, ok: bool|null, desc: string, attempt_no: int|null, result: string|null, truncated: bool}[]}
 * @throws BclApiError 등록되지 않은 작업
 */
function bcl_job_result($pdo, $files_dir, $job_key)
{
    $job = bcl_job_get($pdo, $job_key) ?? throw new BclApiError(404, '등록되지 않은 작업');
    $pieces = array_map(function ($piece) use ($files_dir) {
        $done = array_filter($piece['attempts'], fn($attempt) => $attempt['status'] === 'done');
        $last = end($done) ?: null;

        return array_intersect_key($piece, array_flip(['piece_id', 'state', 'ok', 'desc']))
            + ['attempt_no' => $last['attempt_no'] ?? null]
            + ($last ? bcl_result_body($files_dir, $last['result_path']) : ['result' => null, 'truncated' => false]);
    }, bcl_pieces_in_plan($job['pieces']));

    return array_intersect_key($job, array_flip(['job_id', 'title', 'submitter', 'state', 'fail_reason', 'summary'])) + ['pieces' => $pieces];
}

/**
 * 노드가 태스크 시도를 끝낸다.
 * @param PDO $pdo
 * @param string $files_dir
 * @param string $job_key
 * @param string $piece_key
 * @param array $finish ['node_id' => 노드, 'token_user' => 요청한 토큰의 주인 이메일, 'attempt_no' => 시도 번호, 'status' => 상태, 'result' => 결과, 'patch' => 패치, 'log_json' => 로그 JSON, 'redactions_json' => 가린 횟수 JSON, 'model_used' => 실제 모델|null, 'effort_used' => 실제 추론 깊이|null, 'ok' => 성공 여부|null]
 * @param int $now
 * @return array ['ok' => bool]
 * @throws BclApiError 다른 사용자의 시도
 */
function bcl_piece_finish($pdo, $files_dir, $job_key, $piece_key, $finish, $now)
{
    return bcl_with_job_lock($pdo, $job_key, function ($job) use ($pdo, $files_dir, $piece_key, $finish, $now) {
        $piece = bcl_piece_row($pdo, $job, $piece_key);
        $attempt = bcl_attempt_row($pdo, $piece, $finish['attempt_no']);
        if ($attempt['token_user'] !== $finish['token_user']) throw new BclApiError(403, '다른 사용자의 시도');
        if ($attempt['status'] !== 'running' || $attempt['node_id'] !== $finish['node_id']) return ['ok' => false];

        $paths = bcl_files_save_attempt($files_dir, $job['job_key'], $piece['piece_key'], (int)$attempt['attempt_no'],
            $finish['result'], $finish['patch'], $finish['log_json']);
        $pdo->prepare("UPDATE bcl_attempts SET result_path = ?, patch_path = ?, log_path = ?, redactions = ?, model_used = ?, effort_used = ?, ok = ? WHERE id = ?")
            ->execute([$paths['result_path'], $paths['patch_path'], $paths['log_path'], $finish['redactions_json'], $finish['model_used'], $finish['effort_used'],
                $finish['ok'] === null ? null : (int)$finish['ok'], $attempt['id']]);
        bcl_attempt_end($pdo, $piece, $attempt, $finish['status'], $now);
        return ['ok' => true];
    });
}

/**
 * 실행 중인 시도의 실시간 출력을 이어 받는다.
 * @param PDO $pdo
 * @param string $files_dir
 * @param string $job_key
 * @param string $piece_key
 * @param array{node_id: string, token_user: string, attempt_no: int, offset: int, text: string} $progress
 * @return array{ok: bool, size: int, full: bool}
 * @throws BclApiError 받을 수 없는 시도일 때
 */
function bcl_piece_progress($pdo, $files_dir, $job_key, $piece_key, $progress)
{
    return bcl_with_job_lock($pdo, $job_key, function ($job) use ($pdo, $files_dir, $piece_key, $progress) {
        $piece = bcl_piece_row($pdo, $job, $piece_key);
        $attempt = bcl_attempt_row($pdo, $piece, $progress['attempt_no']);
        if ($attempt['token_user'] !== $progress['token_user']) throw new BclApiError(403, '다른 사용자의 시도');
        if ($attempt['status'] !== 'running' || $attempt['node_id'] !== $progress['node_id']) throw new BclApiError(409, '실행 중인 시도가 아님');

        $path = bcl_files_live_path($files_dir, $job['job_key'], $piece['piece_key'], (int)$attempt['attempt_no']);
        return ['ok' => true] + bcl_files_live_append($path, $progress['offset'], $progress['text']);
    });
}

/**
 * 리더가 태스크 시도를 닫는다.
 * @param PDO $pdo
 * @param string $job_key
 * @param string $piece_key
 * @param string $node_id
 * @param int $epoch
 * @param int $attempt_no
 * @param string $status
 * @param string $token_user 요청한 토큰의 주인 이메일
 * @param int $now
 * @return array ['ok' => bool]
 */
function bcl_piece_close($pdo, $job_key, $piece_key, $node_id, $epoch, $attempt_no, $status, $token_user, $now)
{
    return bcl_with_job_lock($pdo, $job_key, function ($job) use ($pdo, $piece_key, $node_id, $epoch, $attempt_no, $status, $token_user, $now) {
        $piece = bcl_piece_row($pdo, $job, $piece_key);
        $attempt = bcl_attempt_row($pdo, $piece, $attempt_no);
        if (!bcl_is_leader($job, $node_id, $epoch, $token_user) || $attempt['status'] !== 'running') return ['ok' => false];

        $pdo->prepare("UPDATE bcl_attempts SET closed_by = ? WHERE id = ?")->execute([$node_id, $attempt['id']]);
        bcl_attempt_end($pdo, $piece, $attempt, $status, $now);
        return ['ok' => true];
    });
}

/**
 * 작업을 끝낸다.
 * @param PDO $pdo
 * @param string $job_key
 * @param string $node_id
 * @param int $epoch
 * @param string $summary
 * @param string $token_user 요청한 토큰의 주인 이메일
 * @param int $now
 * @return array ['ok' => bool]
 */
function bcl_job_finish($pdo, $job_key, $node_id, $epoch, $summary, $token_user, $now)
{
    return bcl_with_job_lock($pdo, $job_key, function ($job) use ($pdo, $node_id, $epoch, $summary, $token_user, $now) {
        if (!bcl_is_open_leader($job, $node_id, $epoch, $token_user)) return ['ok' => false];

        $pdo->prepare("UPDATE bcl_jobs SET state = 'done', summary = ?, finished_at = ? WHERE id = ?")->execute([$summary, $now, $job['id']]);
        portal_api_temp_token_delete($pdo, bcl_bot_token_ref($job['job_key']));
        return ['ok' => true];
    });
}

/**
 * 리더가 작업을 실패로 끝낸다.
 * @param PDO $pdo
 * @param string $job_key
 * @param string $node_id
 * @param int $epoch
 * @param string $reason
 * @param string $token_user 요청한 토큰의 주인 이메일
 * @param int $now
 * @return array ['ok' => bool]
 */
function bcl_job_fail($pdo, $job_key, $node_id, $epoch, $reason, $token_user, $now)
{
    return bcl_with_job_lock($pdo, $job_key, function ($job) use ($pdo, $node_id, $epoch, $reason, $token_user, $now) {
        if (!bcl_is_open_leader($job, $node_id, $epoch, $token_user)) return ['ok' => false];

        $pdo->prepare("UPDATE bcl_jobs SET state = 'failed', fail_reason = ?, finished_at = ? WHERE id = ?")->execute([$reason, $now, $job['id']]);
        portal_api_temp_token_delete($pdo, bcl_bot_token_ref($job['job_key']));
        return ['ok' => true];
    });
}

/**
 * 노드 하트비트를 기록한다.
 * @param PDO $pdo
 * @param array $beat 하트비트 본문
 * @param string $token_user 요청한 토큰의 주인 이메일
 * @param int $now
 * @throws BclApiError 다른 사용자의 노드
 */
function bcl_node_heartbeat($pdo, $beat, $token_user, $now)
{
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT token_user, last_seen FROM bcl_nodes WHERE node_id = ? FOR UPDATE");
        $st->execute([$beat['node_id']]);
        $node = $st->fetch();
        // 꺼진 노드의 이름은 다른 사용자가 넘겨받을 수 있다
        if ($node && $node['token_user'] !== $token_user && (int)$node['last_seen'] >= $now - BCL_NODE_TTL_S) {
            throw new BclApiError(403, '다른 사용자의 노드');
        }

        $pdo->prepare("INSERT INTO bcl_nodes (node_id, account, token_user, addr, free_cpu, free_mem, running, attempts, last_seen)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE account = VALUES(account), token_user = VALUES(token_user), addr = VALUES(addr),
                           free_cpu = VALUES(free_cpu), free_mem = VALUES(free_mem), running = VALUES(running),
                           attempts = VALUES(attempts), last_seen = VALUES(last_seen)")
            ->execute([
                $beat['node_id'], $beat['account'], $token_user, $beat['addr'], $beat['free_cpu'], $beat['free_mem'], $beat['running'],
                json_encode($beat['attempts'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $now,
            ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
