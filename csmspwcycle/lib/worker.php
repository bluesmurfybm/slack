<?php
/**
 * 사무실에서 도는 작업기(worker/worker.py)가 부르는 쪽.
 *   poll   — 살아 있음을 알리고, 주기가 됐으면 자동 회차를 만든다
 *   claim  — 대기 중인 줄을 가져간다(현재 계정 + 새 비밀번호)
 *   report — 단계별 결과. 사이트에서 바뀐 값은 여기서 school_access 에 쓴다
 */

/**
 * @param array $ctx
 * @param array $body host
 * @return array
 */
function pwc_worker_poll($ctx, $body) {
    $pdo = $ctx['pdo'];
    pwc_settings_put($ctx, [
        'worker_seen_at' => pwc_now($ctx),
        'worker_host' => pwc_want_text($body['host'] ?? '', 'host', 100),
    ]);
    pwc_stale_sweep($ctx);

    $created = null;
    if (pwc_due($ctx)) {
        $s = pwc_settings_get($pdo);
        // 다음 실행일은 지난 예정일에서 주기만큼 — 작업기가 며칠 꺼져 있었어도 날짜가 밀리지 않는다
        $next = $s['next_run_at'];
        do {
            $next = pwc_add_months($next, $s['interval_months']);
        } while (strtotime($next) <= strtotime(pwc_now($ctx)));
        pwc_settings_put($ctx, ['next_run_at' => $next]);
        try {
            $created = pwc_run_create($ctx, PWC_KIND_AUTO, 'both')['id'];
        } catch (PwcError $e) {
            $created = null;   // 대상 대학이 하나도 없다
        }
    }
    $pending = (int)$pdo->query("SELECT COUNT(*) FROM csmspwcycle_items WHERE status = 'wait'")->fetchColumn();

    return ['pending' => $pending, 'created_run' => $created, 'now' => pwc_now($ctx)];
}

/**
 * @param array $ctx
 * @param array $body limit
 * @return array jobs
 */
function pwc_worker_claim($ctx, $body) {
    $pdo = $ctx['pdo'];
    $limit = max(1, min(PWC_CLAIM_MAX, (int)($body['limit'] ?? 4)));
    $now = pwc_now($ctx);

    $pdo->beginTransaction();
    try {
        // 같은 대학의 다른 줄이 돌고 있으면 그 대학은 건너뛴다(테스트·운영을 동시에 바꾸지 않는다)
        $rows = $pdo->query("SELECT i.id FROM csmspwcycle_items i
                             WHERE i.status = 'wait'
                               AND NOT EXISTS (SELECT 1 FROM (SELECT school_id FROM csmspwcycle_items WHERE status = 'running') x
                                               WHERE x.school_id = i.school_id)
                             ORDER BY i.run_id, i.school_id, i.env, i.id
                             LIMIT {$limit} FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
        if ($rows) {
            $in = implode(',', array_map('intval', $rows));
            $pdo->prepare("UPDATE csmspwcycle_items SET status = 'running', claimed_at = ? WHERE id IN ({$in})")->execute([$now]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $jobs = [];
    $touched = [];
    foreach ($rows as $id) {
        $item = pwc_item_row($pdo, (int)$id);
        $touched[(int)$item['run_id']] = true;
        $job = pwc_worker_job($ctx, $item);
        if ($job) $jobs[] = $job;
    }
    foreach (array_keys($touched) as $runId) pwc_run_refresh($ctx, $runId);

    return ['jobs' => $jobs];
}

/**
 * @param PDO $pdo
 * @param int $id
 * @return array
 */
function pwc_item_row($pdo, $id) {
    $st = $pdo->prepare("SELECT i.*, r.kind FROM csmspwcycle_items i JOIN csmspwcycle_runs r ON r.id = i.run_id WHERE i.id = ?");
    $st->execute([$id]);
    $item = $st->fetch();
    if (!$item) throw new PwcError('없는 줄입니다', 404);

    return $item;
}

/**
 * 줄을 실패로 끝낸다.
 * @param array $ctx
 * @param int $itemId
 * @param string $code
 * @param string $reason
 * @param bool $dropPending 새 비밀번호를 버린다(사이트가 안 바뀐 것이 확실할 때만)
 */
function pwc_item_fail($ctx, $itemId, $code, $reason, $dropPending = false) {
    $sql = "UPDATE csmspwcycle_items SET status = 'fail', reason_code = ?, reason = ?, finished_at = ?"
         . ($dropPending ? ", pending_pw = NULL" : "") . " WHERE id = ?";
    $ctx['pdo']->prepare($sql)->execute([isset(PWC_REASONS[$code]) ? $code : 'error', mb_substr($reason, 0, 500), pwc_now($ctx), $itemId]);
}

/**
 * 가져간 줄 하나를 작업기에 줄 일감으로 만든다. 계정이 없거나 주소가 사라졌으면 바로 실패로 끝내고 null.
 * @param array $ctx
 * @param array $item
 * @return array|null
 */
function pwc_worker_job($ctx, $item) {
    $pdo = $ctx['pdo'];
    $id = (int)$item['id'];
    $env = $item['env'];
    $st = $pdo->prepare("SELECT name, dev, ops FROM schools WHERE id = ?");
    $st->execute([(int)$item['school_id']]);
    $school = $st->fetch();
    $url = trim((string)($school[$env] ?? ''));
    if (!$school || pwc_host($url) === '') {
        pwc_item_fail($ctx, $id, 'login_form', '사이트 주소가 없습니다', true);
        return null;
    }
    $access = null;
    foreach (pwc_access_rows($pdo, (int)$item['school_id']) as $row) {
        if ($row['access_id'] === (int)$item['access_id']) $access = $row;
    }
    $acct = $access[$env] ?? ['id' => '', 'pw' => ''];
    if ($acct['pw'] === '') {
        pwc_item_fail($ctx, $id, 'no_password', 'EnvHub 에 ' . PWC_ENV_LABEL[$env] . ' 관리자 비밀번호가 없습니다');
        return null;
    }
    if (count(array_filter(array_map('trim', explode("\n", $acct['pw'])), 'strlen')) > 1) {
        pwc_item_fail($ctx, $id, 'multi_account', 'EnvHub 비밀번호 칸이 여러 줄입니다. 한 줄로 정리한 뒤 다시 시도하세요');
        return null;
    }

    $check = $item['kind'] === PWC_KIND_CHECK;
    $pwDone = (bool)$item['pw_done'];
    $new = '';
    $hadPending = false;
    if (!$check && !$pwDone) {
        $new = access_dec((string)$item['pending_pw']);
        $hadPending = $new !== '';
        if ($new === '') {
            // 사이트에 넣기 전에 먼저 적어 둔다 — 응답을 못 받고 끊겨도 새 비밀번호를 잃지 않는다
            $new = pwc_make_password(pwc_name_part($access['repo'] ?? '', $url));
            $pdo->prepare("UPDATE csmspwcycle_items SET pending_pw = ? WHERE id = ?")->execute([access_enc($new), $id]);
        }
    }

    return [
        'item_id' => $id,
        'run_id' => (int)$item['run_id'],
        'school_id' => (int)$item['school_id'],
        'school' => (string)$school['name'],
        'mode' => $check ? 'check' : 'change',
        'env' => $env,
        'url' => $url,
        'ids' => $acct['id'] !== '' ? [$acct['id']] : PWC_BLANK_IDS[$env],
        'password' => $acct['pw'],
        'new_password' => $new,
        // 앞선 시도에서 사이트에 넣었을 수도 있는 새 비밀번호다 — 현재 값으로 로그인이 안 되면 이 값으로 한 번 확인한다
        'had_pending' => $hadPending,
        'pw_done' => $pwDone,
        'rename_from' => $env === 'ops' ? PWC_OPS_ID_FROM : '',
        'rename_to' => $env === 'ops' ? PWC_OPS_ID_TO : '',
    ];
}

/**
 * @param array $ctx
 * @param array $body item_id, event(password_changed|username_changed|done|failed), …
 * @return array ok
 */
function pwc_worker_report($ctx, $body) {
    $pdo = $ctx['pdo'];
    $item = pwc_item_row($pdo, (int)($body['item_id'] ?? 0));
    $id = (int)$item['id'];
    if ($item['status'] !== PWC_ST_RUNNING) throw new PwcError('진행 중인 줄이 아닙니다', 409);
    $env = $item['env'];
    $sid = (int)$item['school_id'];
    $aid = (int)$item['access_id'];
    $loginId = pwc_want_text($body['login_id'] ?? '', 'login_id', 100);
    $event = (string)($body['event'] ?? '');

    $current = ['id' => '', 'pw' => ''];
    foreach (pwc_access_rows($pdo, $sid) as $row) {
        if ($row['access_id'] === $aid) $current = $row[$env];
    }
    $out = ['ok' => true];

    if ($event === 'password_changed') {
        if ($item['kind'] === PWC_KIND_CHECK) throw new PwcError('사전 점검 회차에서는 값을 바꾸지 않습니다', 409);
        $new = access_dec((string)$item['pending_pw']);
        if ($new === '') throw new PwcError('저장할 새 비밀번호가 없습니다', 409);
        $write = ['pw' => $new];
        // 아이디 칸이 비어 있던 곳은 실제로 로그인된 아이디로 채운다
        if ($current['id'] === '' && $loginId !== '') $write['id'] = $loginId;
        $saved = false;
        try {
            $saved = pwc_access_write($pdo, $sid, $aid, $env, $current, $write);
        } catch (Throwable $e) {
            error_log('[csmspwcycle] school_access 저장 실패 item=' . $id . ' ' . get_class($e));
        }
        if (!$saved) {
            // 사이트는 이미 새 비밀번호다 — 새 비밀번호(pending_pw)를 지우지 않고 남겨 다시 시도 때 저장부터 한다
            pwc_item_fail($ctx, $id, 'save_failed', '사이트 비밀번호는 바뀌었지만 EnvHub 저장에 실패했습니다. 다시 시도하면 저장부터 합니다');
            $out = ['ok' => false, 'detail' => 'EnvHub 저장 실패'];
        } else {
            $pdo->prepare("UPDATE csmspwcycle_items SET pw_done = 1, pending_pw = NULL, id_before = ? WHERE id = ?")
                ->execute([$loginId !== '' ? $loginId : $current['id'], $id]);
        }
    } elseif ($event === 'username_changed') {
        if ($item['kind'] === PWC_KIND_CHECK) throw new PwcError('사전 점검 회차에서는 값을 바꾸지 않습니다', 409);
        $newId = pwc_want_text($body['new_id'] ?? '', 'new_id', 100);
        if (!preg_match('/^[a-z][a-z0-9_]{2,30}$/', $newId)) throw new PwcError('새 아이디 형식이 맞지 않습니다', 422);
        $saved = false;
        try {
            $saved = pwc_access_write($pdo, $sid, $aid, $env, $current, ['id' => $newId]);
        } catch (Throwable $e) {
            error_log('[csmspwcycle] school_access 저장 실패 item=' . $id . ' ' . get_class($e));
        }
        if (!$saved) {
            pwc_item_fail($ctx, $id, 'save_failed', "사이트 아이디는 {$newId} 로 바뀌었지만 EnvHub 저장에 실패했습니다. EnvHub 아이디 칸을 {$newId} 로 고쳐 주세요");
            $out = ['ok' => false, 'detail' => 'EnvHub 저장 실패'];
        } else {
            $pdo->prepare("UPDATE csmspwcycle_items SET id_after = ? WHERE id = ?")->execute([$newId, $id]);
        }
    } elseif ($event === 'done') {
        if ($item['kind'] !== PWC_KIND_CHECK && !$item['pw_done']) throw new PwcError('비밀번호 저장이 끝나지 않은 줄입니다', 409);
        $sql = "UPDATE csmspwcycle_items SET status = 'ok', reason_code = '', reason = ?, finished_at = ?";
        $args = [pwc_want_text($body['note'] ?? '', 'note', 500), pwc_now($ctx)];
        if ($loginId !== '') { $sql .= ", id_before = ?"; $args[] = $loginId; }
        // 사전 점검은 바꿀 예정인 아이디를 같이 적어 둔다
        if ($item['kind'] === PWC_KIND_CHECK) { $sql .= ", id_after = ?"; $args[] = pwc_want_text($body['plan_id'] ?? '', 'plan_id', 100); }
        $args[] = $id;
        $pdo->prepare($sql . " WHERE id = ?")->execute($args);
    } elseif ($event === 'failed') {
        $code = (string)($body['code'] ?? 'error');
        $detail = pwc_want_text($body['detail'] ?? '', 'detail', 500);
        if ($item['pw_done'] && $item['kind'] !== PWC_KIND_CHECK) $detail = '비밀번호는 변경·저장됨. ' . $detail;
        // 사이트가 안 바뀐 것이 확인됐을 때만 새 비밀번호를 버린다
        $drop = ($body['pw_state'] ?? '') === 'unchanged' && !$item['pw_done'];
        pwc_item_fail($ctx, $id, $code, $detail, $drop);
        if ($loginId !== '') $pdo->prepare("UPDATE csmspwcycle_items SET id_before = ? WHERE id = ?")->execute([$loginId, $id]);
    } else {
        throw new PwcError('없는 event 입니다', 422);
    }
    pwc_run_refresh($ctx, (int)$item['run_id']);

    return $out;
}
