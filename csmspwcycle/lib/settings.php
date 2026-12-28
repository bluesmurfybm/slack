<?php

/**
 * @return array
 */
function pwc_settings_defaults() {
    return [
        'enabled' => false,
        'interval_months' => PWC_INTERVAL_DEFAULT,
        'next_run_at' => '',
        'worker_seen_at' => '',
        'worker_host' => '',
        'seeded' => false,
    ];
}

/**
 * @param PDO $pdo
 * @return array
 */
function pwc_settings_get($pdo) {
    $out = pwc_settings_defaults();
    foreach ($pdo->query("SELECT k, v FROM csmspwcycle_settings") as $r) {
        if (array_key_exists($r['k'], $out)) $out[$r['k']] = json_decode($r['v'], true);
    }
    $out['enabled'] = (bool)$out['enabled'];
    $out['interval_months'] = max(1, min(PWC_INTERVAL_MAX, (int)$out['interval_months']));
    $out['next_run_at'] = (string)$out['next_run_at'];

    return $out;
}

/**
 * @param array $ctx
 * @param array $values k => v
 */
function pwc_settings_put($ctx, $values) {
    $st = $ctx['pdo']->prepare("INSERT INTO csmspwcycle_settings (k, v, updated_by, updated_at) VALUES (?, ?, ?, ?)
                                ON DUPLICATE KEY UPDATE v = VALUES(v), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)");
    $by = $ctx['identity']['name'] ?? '';
    foreach ($values as $k => $v) {
        $st->execute([$k, json_encode($v, JSON_UNESCAPED_UNICODE), $by, pwc_now($ctx)]);
    }
}

/**
 * 기준 시각에 N개월을 더한다. 31일 → 다음 달에 그 날짜가 없으면 말일.
 * @param string $from 'Y-m-d H:i:s'
 * @param int $months
 * @return string
 */
function pwc_add_months($from, $months) {
    $d = new DateTimeImmutable($from);
    $day = (int)$d->format('j');
    $first = $d->modify('first day of this month')->modify("+{$months} month");
    $last = (int)$first->format('t');

    return $first->setDate((int)$first->format('Y'), (int)$first->format('n'), min($day, $last))->format('Y-m-d H:i:s');
}

/**
 * 화면용 설정 + 작업기 상태.
 * @param array $ctx
 * @return array
 */
function pwc_settings_view($ctx) {
    $s = pwc_settings_get($ctx['pdo']);
    $seen = $s['worker_seen_at'];
    $alive = $seen !== '' && strtotime(pwc_now($ctx)) - strtotime($seen) <= PWC_WORKER_ALIVE_SEC;

    return [
        'enabled' => $s['enabled'],
        'interval_months' => $s['interval_months'],
        'next_run_at' => $s['next_run_at'],
        'worker' => ['alive' => $alive, 'seen_at' => $seen, 'host' => (string)$s['worker_host']],
        'now' => pwc_now($ctx),
    ];
}

/**
 * @param array $ctx
 * @param array $body enabled, interval_months, next_run_at
 * @return array
 */
function pwc_settings_update($ctx, $body) {
    $cur = pwc_settings_get($ctx['pdo']);
    $put = [];

    if (array_key_exists('interval_months', $body)) {
        $m = (int)$body['interval_months'];
        if ($m < 1 || $m > PWC_INTERVAL_MAX) throw new PwcError('주기는 1~' . PWC_INTERVAL_MAX . '개월로 정하세요', 422);
        $put['interval_months'] = $cur['interval_months'] = $m;
    }
    if (array_key_exists('next_run_at', $body)) {
        $raw = trim((string)$body['next_run_at']);
        if ($raw !== '') {
            // 날짜만 오면 그날 새벽이 아니라 업무 시간에 돌게 09시로 둔다
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) $raw .= ' 09:00:00';
            $t = strtotime($raw);
            if ($t === false) throw new PwcError('다음 실행일을 읽을 수 없습니다', 422);
            $raw = date('Y-m-d H:i:s', $t);
        }
        $put['next_run_at'] = $cur['next_run_at'] = $raw;
    }
    if (array_key_exists('enabled', $body)) {
        $put['enabled'] = $cur['enabled'] = (bool)$body['enabled'];
    }
    // 켰는데 다음 실행일이 없으면 지금부터 한 주기 뒤 — 켜는 순간 전체 대학이 바뀌는 일이 없게 한다
    if ($cur['enabled'] && $cur['next_run_at'] === '') {
        $put['next_run_at'] = pwc_add_months(pwc_now($ctx), $cur['interval_months']);
    }
    if ($put) pwc_settings_put($ctx, $put);

    return pwc_settings_view($ctx);
}

/**
 * 자동 회차를 만들 때가 됐는가.
 * @param array $ctx
 * @return bool
 */
function pwc_due($ctx) {
    $s = pwc_settings_get($ctx['pdo']);
    if (!$s['enabled'] || $s['next_run_at'] === '') return false;
    if (strtotime(pwc_now($ctx)) < strtotime($s['next_run_at'])) return false;

    // 실제 변경 회차가 아직 돌고 있으면 겹쳐 만들지 않는다
    $n = (int)$ctx['pdo']->query("SELECT COUNT(*) FROM csmspwcycle_items i JOIN csmspwcycle_runs r ON r.id = i.run_id
                                  WHERE r.kind <> 'check' AND i.status IN ('wait', 'running')")->fetchColumn();
    return $n === 0;
}

/* ─────────── 변경 제외 대학 ─────────── */

/**
 * @param PDO $pdo
 * @return array school_id => reason
 */
function pwc_exclude_map($pdo) {
    $out = [];
    foreach ($pdo->query("SELECT school_id, reason FROM csmspwcycle_exclude") as $r) {
        $out[(int)$r['school_id']] = (string)$r['reason'];
    }
    return $out;
}

/**
 * 처음 한 번 — 손으로 돌리던 도구(admin_rename)의 제외 규칙을 옮겨 넣는다.
 * 로컬 DB 와 운영 DB 는 schools.id 가 달라 id 가 아니라 이름으로 찾는다.
 * @param array $ctx
 */
function pwc_exclude_seed($ctx) {
    $pdo = $ctx['pdo'];
    if (pwc_settings_get($pdo)['seeded']) return;

    $ins = $pdo->prepare("INSERT IGNORE INTO csmspwcycle_exclude (school_id, reason, created_by, created_at) VALUES (?, ?, ?, ?)");
    foreach ($pdo->query("SELECT id, name FROM schools") as $s) {
        $key = strtolower(preg_replace('/[\s\-_]/u', '', (string)$s['name']));
        $reason = '';
        if (str_contains($key, 'kmooc')) $reason = 'K-MOOC 는 바꾸지 않는다';
        elseif ($key === 'saasrun') $reason = 'SaaS 베이스 소스와 같은 사이트라 한 번만 처리한다';
        if ($reason !== '') $ins->execute([(int)$s['id'], $reason, '초기값', pwc_now($ctx)]);
    }
    pwc_settings_put($ctx, ['seeded' => true]);
}

/**
 * 제외 설정 화면용 — 사용 중인 대학 전부.
 * @param PDO $pdo
 * @return array
 */
function pwc_schools_list($pdo) {
    $ex = pwc_exclude_map($pdo);
    $rows = [];
    foreach ($pdo->query("SELECT id, name, ver, dev, ops FROM schools WHERE active = 1 ORDER BY name, id") as $s) {
        $id = (int)$s['id'];
        $rows[] = [
            'school_id' => $id,
            'name' => (string)$s['name'],
            'ver' => (string)$s['ver'],
            'dev' => trim((string)$s['dev']) !== '',
            'ops' => trim((string)$s['ops']) !== '',
            'excluded' => isset($ex[$id]),
            'reason' => $ex[$id] ?? '',
        ];
    }
    return $rows;
}

/**
 * 제외 목록을 통째로 바꾼다.
 * @param array $ctx
 * @param array $body {excluded: [{school_id, reason}]}
 * @return array
 */
function pwc_exclude_replace($ctx, $body) {
    $pdo = $ctx['pdo'];
    if (!is_array($body['excluded'] ?? null)) throw new PwcError('excluded 목록이 필요합니다', 422);

    $want = [];
    foreach ($body['excluded'] as $it) {
        $id = (int)($it['school_id'] ?? 0);
        if ($id > 0) $want[$id] = pwc_want_text($it['reason'] ?? '', '사유', 500);
    }
    $old = pwc_exclude_map($pdo);

    $pdo->beginTransaction();
    try {
        foreach (array_diff_key($old, $want) as $id => $_) {
            $pdo->prepare("DELETE FROM csmspwcycle_exclude WHERE school_id = ?")->execute([$id]);
        }
        $ins = $pdo->prepare("INSERT INTO csmspwcycle_exclude (school_id, reason, created_by, created_at) VALUES (?, ?, ?, ?)");
        $upd = $pdo->prepare("UPDATE csmspwcycle_exclude SET reason = ? WHERE school_id = ?");
        foreach ($want as $id => $reason) {
            if (!isset($old[$id])) $ins->execute([$id, $reason, $ctx['identity']['name'] ?? '', pwc_now($ctx)]);
            elseif ($old[$id] !== $reason) $upd->execute([$reason, $id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return ['schools' => pwc_schools_list($pdo)];
}
