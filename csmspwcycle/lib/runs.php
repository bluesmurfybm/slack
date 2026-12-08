<?php

/**
 * @param string $kind
 * @param string $env dev|ops|both
 * @param string $now
 * @return string
 */
function pwc_run_title($kind, $env, $now) {
    $t = strtotime($now);
    $scope = $env === 'both' ? '' : ' ' . PWC_ENV_LABEL[$env];
    if ($kind === PWC_KIND_AUTO) return date('Y-m-d', $t) . ' 자동';
    $label = $kind === PWC_KIND_CHECK ? '점검' : '수동';

    return date('n/j H:i', $t) . ' ' . $label . $scope;
}

/**
 * 회차를 만든다 — 사용 중인 대학 × 접속 정보의 계정 × 환경마다 한 줄.
 * @param array $ctx
 * @param string $kind auto|manual|check
 * @param string $env dev|ops|both
 * @param int[]|null $schoolIds 고른 대학만. null 이면 사용 중인 대학 전부
 * @param array|null $only "school_id:access_id:env" => true 인 줄만 (사전 점검에서 변경 가능했던 곳)
 * @return array 회차 요약
 */
function pwc_run_create($ctx, $kind, $env, $schoolIds = null, $only = null) {
    $pdo = $ctx['pdo'];
    if (!in_array($kind, PWC_KINDS, true)) throw new PwcError('회차 종류가 올바르지 않습니다', 422);
    if (!in_array($env, ['dev', 'ops', 'both'], true)) throw new PwcError('대상 환경이 올바르지 않습니다', 422);
    $envs = $env === 'both' ? PWC_ENVS : [$env];
    $now = pwc_now($ctx);
    $excluded = pwc_exclude_map($pdo);

    $where = 'WHERE active = 1';
    $args = [];
    if ($schoolIds !== null) {
        if (!$schoolIds) throw new PwcError('대학을 고르세요', 422);
        $where .= ' AND id IN (' . implode(',', array_fill(0, count($schoolIds), '?')) . ')';
        $args = $schoolIds;
    }
    $st = $pdo->prepare("SELECT id, name, ver, dev, ops FROM schools {$where} ORDER BY name, id");
    $st->execute($args);

    $items = [];
    foreach ($st->fetchAll() as $s) {
        $sid = (int)$s['id'];
        $rows = pwc_access_rows($pdo, $sid);
        $firstAccess = $rows[0]['access_id'] ?? 0;
        $base = ['school_id' => $sid, 'school_name' => (string)$s['name'], 'ver' => (string)$s['ver']];

        foreach ($envs as $e) {
            $url = trim((string)$s[$e]);
            if (isset($excluded[$sid])) {
                $items[] = $base + ['access_id' => $firstAccess, 'env' => $e, 'status' => PWC_ST_EXCLUDED, 'code' => '', 'reason' => $excluded[$sid]];
                continue;
            }
            if ($url === '' || pwc_host($url) === '') {
                $items[] = $base + ['access_id' => $firstAccess, 'env' => $e, 'status' => PWC_ST_NA, 'code' => '', 'reason' => '사이트 주소 없음'];
                continue;
            }
            if ($e === 'dev' && pwc_host($url) === pwc_host($s['ops'])) {
                $items[] = $base + ['access_id' => $firstAccess, 'env' => $e, 'status' => PWC_ST_NA, 'code' => '', 'reason' => '운영과 같은 사이트'];
                continue;
            }
            // 같은 계정을 두 줄에 적어 둔 대학은 한 번만 바꾼다(저장할 때 두 줄을 같이 고친다)
            $seen = [];
            foreach ($rows as $r) {
                $a = $r[$e];
                if ($a['pw'] === '' || isset($seen[$a['id'] . "\0" . $a['pw']])) continue;
                $seen[$a['id'] . "\0" . $a['pw']] = true;
                $multi = count(array_filter(array_map('trim', explode("\n", $a['pw'])), 'strlen')) > 1;
                $items[] = $base + ['access_id' => $r['access_id'], 'env' => $e]
                    + ($multi ? ['status' => PWC_ST_FAIL, 'code' => 'multi_account', 'reason' => 'EnvHub 비밀번호 칸이 여러 줄입니다. 한 줄로 정리한 뒤 다시 시도하세요']
                              : ['status' => PWC_ST_WAIT, 'code' => '', 'reason' => '']);
            }
            if (!$seen) {
                $items[] = $base + ['access_id' => $firstAccess, 'env' => $e, 'status' => PWC_ST_FAIL, 'code' => 'no_password',
                                    'reason' => 'EnvHub 에 ' . PWC_ENV_LABEL[$e] . ' 관리자 비밀번호가 없습니다'];
            }
        }
    }
    if ($only !== null) {
        $items = array_values(array_filter($items, fn($it) => isset($only["{$it['school_id']}:{$it['access_id']}:{$it['env']}"])));
    }
    if (!$items) throw new PwcError('대상 대학이 없습니다', 422);

    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO csmspwcycle_runs (kind, env, title, created_by, created_at) VALUES (?, ?, ?, ?, ?)")
            ->execute([$kind, $env, pwc_run_title($kind, $env, $now), $kind === PWC_KIND_AUTO ? '자동' : ($ctx['identity']['name'] ?? ''), $now]);
        $runId = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare("INSERT INTO csmspwcycle_items
            (run_id, school_id, access_id, env, school_name, ver, status, reason_code, reason, finished_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($items as $it) {
            $ins->execute([$runId, $it['school_id'], $it['access_id'], $it['env'], $it['school_name'], $it['ver'],
                           $it['status'], $it['code'], $it['reason'], $it['status'] === PWC_ST_WAIT ? '' : $now]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    pwc_run_refresh($ctx, $runId);

    return pwc_run_summary($pdo, $runId);
}

/**
 * 사전 점검에서 변경 가능했던 곳만 실제 변경 회차로 만든다.
 * @param array $ctx
 * @param int $checkRunId
 * @return array
 */
function pwc_run_from_check($ctx, $checkRunId) {
    $pdo = $ctx['pdo'];
    $run = pwc_run_row($pdo, $checkRunId);
    if ($run['kind'] !== PWC_KIND_CHECK) throw new PwcError('사전 점검 회차가 아닙니다', 422);

    $st = $pdo->prepare("SELECT school_id, access_id, env FROM csmspwcycle_items WHERE run_id = ? AND status = 'ok'");
    $st->execute([$checkRunId]);
    $only = [];
    $schools = [];
    foreach ($st as $r) {
        $only["{$r['school_id']}:{$r['access_id']}:{$r['env']}"] = true;
        $schools[(int)$r['school_id']] = (int)$r['school_id'];
    }
    if (!$only) throw new PwcError('변경 가능한 곳이 없습니다', 422);

    return pwc_run_create($ctx, PWC_KIND_MANUAL, $run['env'], array_values($schools), $only);
}

/**
 * @param PDO $pdo
 * @param int $id
 * @return array
 */
function pwc_run_row($pdo, $id) {
    $st = $pdo->prepare("SELECT * FROM csmspwcycle_runs WHERE id = ?");
    $st->execute([$id]);
    $run = $st->fetch();
    if (!$run) throw new PwcError('없는 회차입니다', 404);

    return $run;
}

/**
 * @param array $run
 * @param array $counts status => n
 * @return array
 */
function pwc_run_shape($run, $counts) {
    $counts += array_fill_keys([PWC_ST_WAIT, PWC_ST_RUNNING, PWC_ST_OK, PWC_ST_FAIL, PWC_ST_EXCLUDED, PWC_ST_NA], 0);
    $active = $counts[PWC_ST_WAIT] + $counts[PWC_ST_RUNNING];

    return [
        'id' => (int)$run['id'],
        'kind' => $run['kind'],
        'env' => $run['env'],
        'title' => $run['title'],
        'created_by' => $run['created_by'],
        'created_at' => $run['created_at'],
        'finished_at' => $run['finished_at'],
        'archived_at' => $run['archived_at'],
        'archived_by' => $run['archived_by'],
        'counts' => $counts,
        'target' => $active + $counts[PWC_ST_OK] + $counts[PWC_ST_FAIL],
        'done' => $counts[PWC_ST_OK],
        'active' => $active,
    ];
}

/**
 * @param PDO $pdo
 * @param int $id
 * @return array
 */
function pwc_run_summary($pdo, $id) {
    $st = $pdo->prepare("SELECT status, COUNT(*) AS n FROM csmspwcycle_items WHERE run_id = ? GROUP BY status");
    $st->execute([$id]);
    $counts = [];
    foreach ($st as $r) $counts[$r['status']] = (int)$r['n'];

    return pwc_run_shape(pwc_run_row($pdo, $id), $counts);
}

/**
 * 회차 목록 — 최신이 앞. 보관한 회차도 같이 준다(화면이 보관함으로 나눠 보인다).
 * @param PDO $pdo
 * @return array
 */
function pwc_runs_all($pdo) {
    $counts = [];
    foreach ($pdo->query("SELECT run_id, status, COUNT(*) AS n FROM csmspwcycle_items GROUP BY run_id, status") as $r) {
        $counts[(int)$r['run_id']][$r['status']] = (int)$r['n'];
    }
    $out = [];
    foreach ($pdo->query("SELECT * FROM csmspwcycle_runs ORDER BY id DESC LIMIT 300") as $run) {
        $out[] = pwc_run_shape($run, $counts[(int)$run['id']] ?? []);
    }
    return $out;
}

/**
 * 모든 줄이 끝났으면 끝난 시각을 적고, 다시 시도로 줄이 살아났으면 비운다.
 * @param array $ctx
 * @param int $runId
 */
function pwc_run_refresh($ctx, $runId) {
    $pdo = $ctx['pdo'];
    $st = $pdo->prepare("SELECT COUNT(*) FROM csmspwcycle_items WHERE run_id = ? AND status IN ('wait', 'running')");
    $st->execute([$runId]);
    $active = (int)$st->fetchColumn();
    if ($active) {
        $pdo->prepare("UPDATE csmspwcycle_runs SET finished_at = '' WHERE id = ? AND finished_at <> ''")->execute([$runId]);
    } else {
        $pdo->prepare("UPDATE csmspwcycle_runs SET finished_at = ? WHERE id = ? AND finished_at = ''")->execute([pwc_now($ctx), $runId]);
    }
}

/**
 * 작업기가 가져간 채 오래 멈춘 줄을 실패로 돌린다. 사이트가 바뀌었는지 알 수 없어 자동으로 다시 돌리지 않는다.
 * @param array $ctx
 */
function pwc_stale_sweep($ctx) {
    $pdo = $ctx['pdo'];
    $now = pwc_now($ctx);
    $limit = date('Y-m-d H:i:s', strtotime($now) - PWC_STALE_SEC);
    $st = $pdo->prepare("SELECT DISTINCT run_id FROM csmspwcycle_items WHERE status = 'running' AND claimed_at < ?");
    $st->execute([$limit]);
    $runs = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$runs) return;

    $pdo->prepare("UPDATE csmspwcycle_items SET status = 'fail', reason_code = 'worker_lost',
                          reason = '작업 중 작업기가 멈췄습니다. 사이트에서 로그인되는 비밀번호를 확인한 뒤 다시 시도하세요', finished_at = ?
                   WHERE status = 'running' AND claimed_at < ?")->execute([$now, $limit]);
    foreach ($runs as $id) pwc_run_refresh($ctx, (int)$id);
}

/** 여러 줄인 칸에서 보여 줄 상태 — 나쁜 쪽이 앞 */
const PWC_STATUS_RANK = [PWC_ST_FAIL, PWC_ST_RUNNING, PWC_ST_WAIT, PWC_ST_OK, PWC_ST_EXCLUDED, PWC_ST_NA];

/**
 * 회차 + 대학별 행. 테스트·운영을 한 줄에 같이 둔다.
 * 회차에 줄이 없는 대학(회차 뒤에 추가됐거나 고르지 않은 대학)은 칸 상태가 none(대상 없음)이다.
 * @param array $ctx
 * @param int $id
 * @return array
 */
function pwc_run_detail($ctx, $id) {
    $pdo = $ctx['pdo'];
    $out = pwc_run_summary($pdo, $id);

    $rows = [];
    foreach ($pdo->query("SELECT id, name, ver FROM schools WHERE active = 1 ORDER BY name, id") as $s) {
        $rows[(int)$s['id']] = ['school_id' => (int)$s['id'], 'name' => (string)$s['name'], 'ver' => (string)$s['ver'],
                                'dev' => ['status' => PWC_ST_NONE, 'items' => []], 'ops' => ['status' => PWC_ST_NONE, 'items' => []]];
    }
    $st = $pdo->prepare("SELECT id, school_id, access_id, env, school_name, ver, status, reason_code, reason, id_before, id_after,
                                pw_done, attempt, claimed_at, finished_at
                         FROM csmspwcycle_items WHERE run_id = ? ORDER BY school_id, env, id");
    $st->execute([$id]);
    foreach ($st as $it) {
        $sid = (int)$it['school_id'];
        // 그 뒤로 사용 안 함이 된 대학도 이 회차의 기록은 보인다
        if (!isset($rows[$sid])) {
            $rows[$sid] = ['school_id' => $sid, 'name' => (string)$it['school_name'], 'ver' => (string)$it['ver'],
                           'dev' => ['status' => PWC_ST_NONE, 'items' => []], 'ops' => ['status' => PWC_ST_NONE, 'items' => []]];
        }
        $rows[$sid][$it['env']]['items'][] = [
            'id' => (int)$it['id'],
            'access_id' => (int)$it['access_id'],
            'status' => $it['status'],
            'reason_code' => $it['reason_code'],
            'reason_label' => PWC_REASONS[$it['reason_code']] ?? '',
            'reason' => $it['reason'],
            'id_before' => $it['id_before'],
            'id_after' => $it['id_after'],
            'pw_done' => (bool)$it['pw_done'],
            'attempt' => (int)$it['attempt'],
            'at' => $it['finished_at'] !== '' ? $it['finished_at'] : $it['claimed_at'],
        ];
    }
    foreach ($rows as &$row) {
        foreach (PWC_ENVS as $e) {
            $have = array_column($row[$e]['items'], 'status');
            foreach (PWC_STATUS_RANK as $s) {
                if (in_array($s, $have, true)) { $row[$e]['status'] = $s; break; }
            }
        }
    }
    unset($row);
    $out['rows'] = array_values($rows);

    return $out;
}

/**
 * 실패한 줄을 다시 대기로 돌린다.
 * @param array $ctx
 * @param int $runId
 * @param int[]|null $itemIds null 이면 실패한 줄 전부
 * @return array
 */
function pwc_run_retry($ctx, $runId, $itemIds) {
    $pdo = $ctx['pdo'];
    pwc_run_row($pdo, $runId);
    $sql = "UPDATE csmspwcycle_items SET status = 'wait', attempt = attempt + 1, reason_code = '', reason = '',
                   claimed_at = '', finished_at = ''
            WHERE run_id = ? AND status = 'fail'";
    $args = [$runId];
    if ($itemIds !== null) {
        if (!$itemIds) throw new PwcError('다시 시도할 줄을 고르세요', 422);
        $sql .= ' AND id IN (' . implode(',', array_fill(0, count($itemIds), '?')) . ')';
        $args = array_merge($args, $itemIds);
    }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $n = $st->rowCount();
    pwc_run_refresh($ctx, $runId);

    return ['retried' => $n] + pwc_run_summary($pdo, $runId);
}

/**
 * 아직 시작하지 않은 줄을 취소한다. 진행 중인 줄은 건드리지 않는다.
 * @param array $ctx
 * @param int $runId
 * @return array
 */
function pwc_run_cancel($ctx, $runId) {
    $pdo = $ctx['pdo'];
    pwc_run_row($pdo, $runId);
    $st = $pdo->prepare("UPDATE csmspwcycle_items SET status = 'fail', reason_code = 'canceled', reason = ?, finished_at = ?
                         WHERE run_id = ? AND status = 'wait'");
    $st->execute([($ctx['identity']['name'] ?? '') . ' 님이 취소', pwc_now($ctx), $runId]);
    $n = $st->rowCount();
    pwc_run_refresh($ctx, $runId);

    return ['canceled' => $n] + pwc_run_summary($pdo, $runId);
}

/**
 * 회차를 보관하거나 보관을 푼다. 보관한 회차는 탭에서 빠지고 보관함에서만 보인다(기록은 그대로).
 * @param array $ctx
 * @param int $runId
 * @param bool $on
 * @return array
 */
function pwc_run_archive($ctx, $runId, $on) {
    $pdo = $ctx['pdo'];
    $run = pwc_run_summary($pdo, $runId);
    if ($on && $run['active']) throw new PwcError('진행 중인 회차입니다. 끝나거나 취소한 뒤 보관하세요', 409);
    $pdo->prepare("UPDATE csmspwcycle_runs SET archived_at = ?, archived_by = ? WHERE id = ?")
        ->execute($on ? [pwc_now($ctx), $ctx['identity']['name'] ?? '', $runId] : ['', '', $runId]);

    return pwc_run_summary($pdo, $runId);
}

/**
 * 회차와 그 결과를 지운다. 되돌릴 수 없다.
 * 새 비밀번호가 아직 EnvHub 에 저장되지 않은 줄이 있으면 지우지 않는다 — 그 값이 여기에만 남아 있다.
 * @param array $ctx
 * @param int $runId
 */
function pwc_run_delete($ctx, $runId) {
    $pdo = $ctx['pdo'];
    $run = pwc_run_summary($pdo, $runId);
    if ($run['active']) throw new PwcError('진행 중인 회차입니다. 취소한 뒤 지우세요', 409);
    $st = $pdo->prepare("SELECT COUNT(*) FROM csmspwcycle_items WHERE run_id = ? AND pending_pw IS NOT NULL AND pending_pw <> ''");
    $st->execute([$runId]);
    $pending = (int)$st->fetchColumn();
    if ($pending) {
        throw new PwcError("사이트에 들어갔을 수 있는 새 비밀번호가 EnvHub 에 저장되지 않은 곳이 {$pending}곳 있어 지울 수 없습니다. "
            . '다시 시도로 마무리하거나, 지우지 말고 보관하세요', 409);
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM csmspwcycle_items WHERE run_id = ?")->execute([$runId]);
        $pdo->prepare("DELETE FROM csmspwcycle_runs WHERE id = ?")->execute([$runId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
