<?php
/** 기간 · 대상자 · 지표 설정. 전부 대표 전용이다(권한은 bpulse_route 가 막는다). */

function bpulse_periods(PDO $pdo): array {
    return $pdo->query("SELECT p.id, p.title, p.start_date, p.end_date,
                               (SELECT COUNT(*) FROM bpulse_member m WHERE m.period_id = p.id) AS members
                          FROM bpulse_period p ORDER BY p.start_date DESC, p.id DESC")->fetchAll(PDO::FETCH_ASSOC);
}

function bpulse_period(PDO $pdo, int $id): array {
    $st = $pdo->prepare("SELECT id, title, start_date, end_date FROM bpulse_period WHERE id = ?");
    $st->execute([$id]);
    $period = $st->fetch(PDO::FETCH_ASSOC);
    if (!$period) throw new BpulseError('없는 기간입니다', 404);

    $st = $pdo->prepare("SELECT code, enabled, weight, target, cap FROM bpulse_indicator WHERE period_id = ?");
    $st->execute([$id]);
    $set = array_column($st->fetchAll(PDO::FETCH_ASSOC), null, 'code');
    $period['indicators'] = [];
    foreach (BPULSE_INDICATORS as $code => $def) {
        if (!isset($set[$code])) continue;
        $period['indicators'][] = [
            'code' => $code, 'area' => $def['area'], 'name' => $def['name'], 'unit' => $def['unit'],
            'enabled' => (bool)$set[$code]['enabled'],
            'weight' => (int)$set[$code]['weight'],
            'target' => (float)$set[$code]['target'],
        ] + (isset($def['cap']) ? ['cap' => $set[$code]['cap'] === null ? null : (int)$set[$code]['cap']] : []);   // 건수를 제한할 수 있는 지표에만 cap 이 있다
    }
    $period['indicators'] = bpulse_with_effective($period['indicators']);

    $st = $pdo->prepare("SELECT u.id, u.name, u.email FROM bpulse_member m
                           JOIN portal_users u ON u.id = m.user_id WHERE m.period_id = ? ORDER BY u.name, u.id");
    $st->execute([$id]);
    $period['members'] = $st->fetchAll(PDO::FETCH_ASSOC);
    return $period;
}

function bpulse_with_effective(array $indicators): array {
    $effective = bpulse_effective_weights($indicators);
    return array_map(static fn ($i) => ['effective' => round($effective[$i['code']] ?? 0, 1)] + $i, $indicators);
}

/**
 * 화면에서 보낸 지표 설정을 확인해 그 기간의 설정에 덮어쓴 모양으로 돌려준다. 저장하지 않는다.
 *
 * @param mixed $in [{code, enabled, weight, target, cap?: 정수|null(모두)}] — 그 기간의 지표가 빠짐없이 한 번씩
 */
function bpulse_indicators_want(array $indicators, mixed $in): array {
    $codes = array_column($indicators, 'code');
    $got = is_array($in) ? array_column(array_filter($in, 'is_array'), null, 'code') : [];
    if (!is_array($in) || count($in) !== count($codes) || array_diff($codes, array_keys($got))) {
        throw new BpulseError('지표 목록이 올바르지 않습니다. 화면을 새로 고쳐 주세요', 422);
    }
    foreach ($indicators as &$i) {
        $new = $got[$i['code']];
        $weight = $new['weight'] ?? null;
        $target = $new['target'] ?? null;
        if (!is_bool($new['enabled'] ?? null)) throw new BpulseError("{$i['name']}: 켜짐 여부가 올바르지 않습니다", 422);
        // 비중을 고친 옛 기간에는 AX6 이 비중 0 으로 꺼져 들어온다. 켜려면 비중을 정해야 한다
        if (!is_int($weight) || $weight < ($new['enabled'] ? 1 : 0) || $weight > 100) throw new BpulseError("{$i['name']}: 비중은 1~100 사이의 정수로 적어 주세요", 422);
        $target = is_int($target) || is_float($target) ? round($target, 1) : 0;
        if ($target < 0.1 || $target > 9999) throw new BpulseError("{$i['name']}: 기준량은 0.1~9999 사이로 적어 주세요", 422);
        if (array_key_exists('cap', $i) && array_key_exists('cap', $new)) {
            if ($new['cap'] !== null && (!is_int($new['cap']) || $new['cap'] < 1 || $new['cap'] > 999)) throw new BpulseError("{$i['name']}: 인정 건수는 1~999 사이의 정수로 적거나 비워 주세요", 422);
            $i['cap'] = $new['cap'];
        }
        $i = ['enabled' => $new['enabled'], 'weight' => $weight, 'target' => (float)$target] + $i;
    }
    unset($i);
    if (!array_filter($indicators, static fn ($i) => $i['area'] === 'AX' && $i['enabled'])) {
        throw new BpulseError('AX 기여도 지표는 하나 이상 켜 두어야 합니다', 422);
    }
    return bpulse_with_effective($indicators);
}

function bpulse_indicators_save(PDO $pdo, int $periodId, mixed $in): void {
    $want = bpulse_indicators_want(bpulse_period($pdo, $periodId)['indicators'], $in);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("UPDATE bpulse_indicator SET enabled = ?, weight = ?, target = ?, cap = ? WHERE period_id = ? AND code = ?");
        foreach ($want as $i) $st->execute([(int)$i['enabled'], $i['weight'], $i['target'], $i['cap'] ?? null, $periodId, $i['code']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** 이름·시작일·종료일을 확인한다. */
function bpulse_period_want(array $in): array {
    $title = is_string($in['title'] ?? null) ? trim($in['title']) : '';
    if ($title === '' || mb_strlen($title) > 100) throw new BpulseError('평가 이름을 100자 안으로 적어 주세요', 422);
    $start = bpulse_want_date($in['start_date'] ?? null, '시작일');
    $end = bpulse_want_date($in['end_date'] ?? null, '종료일');
    if ($end < $start) throw new BpulseError('종료일이 시작일보다 빠릅니다', 422);
    return [$title, $start, $end];
}

/** @param array $in {title, start_date, end_date, ids?: 평가 대상} */
function bpulse_period_create(PDO $pdo, array $in): int {
    [$title, $start, $end] = bpulse_period_want($in);
    $ids = isset($in['ids']) ? bpulse_members_want($pdo, $in['ids']) : [];

    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO bpulse_period (title, start_date, end_date, created_at) VALUES (?, ?, ?, ?)")
            ->execute([$title, $start, $end, date('Y-m-d H:i:s')]);
        $id = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare("INSERT INTO bpulse_indicator (period_id, code, enabled, weight, target, cap) VALUES (?, ?, ?, ?, ?, ?)");
        foreach (BPULSE_INDICATORS as $code => $def) {
            $ins->execute([$id, $code, $def['enabled'], $def['weight'], $def['target'], $def['cap'] ?? null]);
        }
        bpulse_members_put($pdo, $id, $ids);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $id;
}

/** 기본 정보를 고친다. 보낸 칸만 바뀐다. 지표 설정과 답변은 그대로다. */
function bpulse_period_save(PDO $pdo, int $id, array $in): void {
    $now = bpulse_period($pdo, $id);
    [$title, $start, $end] = bpulse_period_want($in + $now);
    $ids = isset($in['ids']) ? bpulse_members_want($pdo, $in['ids']) : null;
    if ([$start, $end] !== [$now['start_date'], $now['end_date']]) {
        // 공유한 점수는 고정본이라, 날짜만 바뀌면 받은 사람에게 그 기간의 점수가 아닌 것이 보인다
        if (bpulse_period_contents($pdo, $id)['shares']) throw new BpulseError('공유 중인 결과가 있어 날짜를 바꿀 수 없습니다. 권한 설정에서 비공개로 바꾼 뒤 고쳐 주세요', 409);
        $out = (int)bpulse_rows($pdo, 'SELECT COUNT(*) AS n FROM bpulse_build WHERE period_id = ? AND (made_on < ? OR made_on > ?)', [$id, $start, $end])[0]['n'];
        if ($out) throw new BpulseError("새 날짜를 벗어나는 AI 개발 실적이 {$out}건 있습니다. 결과 화면에서 먼저 정리해 주세요", 409);
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE bpulse_period SET title = ?, start_date = ?, end_date = ? WHERE id = ?')->execute([$title, $start, $end, $id]);
        if ($ids !== null) bpulse_members_put($pdo, $id, $ids);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** 기간을 지우면 함께 사라지는 것. 지우기 전에 보여 준다. */
function bpulse_period_contents(PDO $pdo, int $id): array {
    bpulse_period($pdo, $id);
    $count = static fn (string $from): int => (int)bpulse_rows($pdo, "SELECT COUNT(*) AS n FROM $from", [$id])[0]['n'];
    return [
        'members' => $count('bpulse_member WHERE period_id = ?'),
        'recognitions' => $count('bpulse_recognition WHERE period_id = ?'),
        'builds' => $count('bpulse_build WHERE period_id = ?'),
        'sheets' => $count('bpulse_review_sheet WHERE period_id = ?'),
        'shares' => $count('bpulse_share WHERE period_id = ? AND revoked_at IS NULL'),
        'bonus' => $count('bpulse_bonus WHERE period_id = ?'),
    ];
}

/** 기간과 딸린 자료를 모두 지운다. $seen 은 화면이 보여 준 내용이다. 그 뒤에 답변이 더 들어왔으면 지우지 않는다. */
function bpulse_period_delete(array $ctx, int $id, mixed $seen): void {
    $pdo = $ctx['pdo'];
    $period = bpulse_period($pdo, $id);
    $pdo->beginTransaction();
    try {
        if ($seen != bpulse_period_contents($pdo, $id)) {
            throw new BpulseError('그 사이 내용이 바뀌었습니다. 지울 내용을 다시 확인해 주세요', 409);
        }
        $pdo->prepare('DELETE FROM bpulse_share_viewer WHERE share_id IN (SELECT id FROM bpulse_share WHERE period_id = ?)')->execute([$id]);
        $pdo->prepare('DELETE FROM bpulse_build_source WHERE build_id IN (SELECT id FROM bpulse_build WHERE period_id = ?)')->execute([$id]);
        foreach (['bonus', 'share', 'review_sheet', 'review_item', 'review_person', 'review', 'build', 'recognition', 'member_skip', 'member', 'indicator'] as $t) {
            $pdo->prepare("DELETE FROM bpulse_$t WHERE period_id = ?")->execute([$id]);
        }
        $pdo->prepare('DELETE FROM bpulse_period WHERE id = ?')->execute([$id]);
        bpulse_lock_log($ctx, 'period_delete', "{$period['title']} ({$period['start_date']} ~ {$period['end_date']})");
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function bpulse_members_want(PDO $pdo, mixed $ids): array {
    if (!is_array($ids)) throw new BpulseError('대상자 목록이 없습니다', 422);
    $known = array_map('intval', array_column(bpulse_candidates($pdo), 'id'));
    $want = [];
    foreach ($ids as $id) {
        if (!is_int($id) || !in_array($id, $known, true)) throw new BpulseError('포털 계정에 없는 대상자가 있습니다', 422);
        $want[$id] = $id;
    }
    return $want;
}

function bpulse_members_put(PDO $pdo, int $periodId, array $ids): void {
    $pdo->prepare("DELETE FROM bpulse_member WHERE period_id = ?")->execute([$periodId]);
    $ins = $pdo->prepare("INSERT INTO bpulse_member (period_id, user_id) VALUES (?, ?)");
    foreach ($ids as $id) $ins->execute([$periodId, $id]);
}

/** 대상자로 고를 수 있는 포털 계정. 봇 계정과, 다른 계정에 합친 계정은 뺀다. */
function bpulse_candidates(PDO $pdo): array {
    $rows = $pdo->query("SELECT u.id, u.name, u.email, b.joined_on, d.name AS dept FROM portal_users u
                          LEFT JOIN bpulse_person b ON b.user_id = u.id LEFT JOIN bpulse_dept d ON d.user_id = u.id ORDER BY u.name, u.id")->fetchAll(PDO::FETCH_ASSOC);
    $merged = bpulse_alias_map($pdo);
    return array_values(array_filter($rows, static fn (array $u) => !portal_bot_is_email($u['email']) && !isset($merged[$u['id']])));
}

/** 입사일을 저장한다. 보낸 사람만 바뀌고, 빈 값이면 지운다. @param mixed $in {portal_users.id: 'YYYY-MM-DD'|null} */
function bpulse_joined_save(PDO $pdo, mixed $in): void {
    if (!is_array($in)) throw new BpulseError('입사일 목록이 없습니다', 422);
    $names = array_column(bpulse_candidates($pdo), 'name', 'id');
    foreach ($in as $id => $date) {
        if (!isset($names[$id])) throw new BpulseError('포털 계정에 없는 사람이 있습니다', 422);
        if ($date !== null) bpulse_want_date($date, "{$names[$id]} 님의 입사일");
    }
    $pdo->beginTransaction();
    try {
        foreach ($in as $id => $date) {
            $pdo->prepare('DELETE FROM bpulse_person WHERE user_id = ?')->execute([$id]);
            if ($date !== null) $pdo->prepare('INSERT INTO bpulse_person (user_id, joined_on) VALUES (?, ?)')->execute([$id, $date]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** 휴직 기간. 최근 것부터 */
function bpulse_leaves(PDO $pdo): array {
    return array_map(static fn ($l) => ['id' => (int)$l['id'], 'user_id' => (int)$l['user_id']] + $l,
        bpulse_rows($pdo, 'SELECT l.id, l.user_id, u.name, l.start_on, l.end_on FROM bpulse_leave l JOIN portal_users u ON u.id = l.user_id ORDER BY l.start_on DESC, l.id DESC'));
}

/** @param array $in {user_id, start_on, end_on: 'YYYY-MM-DD' | null(아직 휴직 중)} */
function bpulse_leave_add(PDO $pdo, array $in): void {
    $uid = $in['user_id'] ?? null;
    if (!is_int($uid) || !in_array($uid, array_map('intval', array_column(bpulse_candidates($pdo), 'id')), true)) throw new BpulseError('누구의 휴직인지 골라 주세요', 422);
    $start = bpulse_want_date($in['start_on'] ?? null, '휴직 시작일');
    $end = ($in['end_on'] ?? null) === null ? null : bpulse_want_date($in['end_on'], '휴직 종료일');
    if ($end !== null && $end < $start) throw new BpulseError('휴직 종료일이 시작일보다 빠릅니다', 422);
    foreach (bpulse_leaves($pdo) as $l) {
        if ($l['user_id'] === $uid && ($end === null || $l['start_on'] <= $end) && ($l['end_on'] === null || $l['end_on'] >= $start)) {
            throw new BpulseError('이미 적은 휴직 기간과 겹칩니다. 먼저 적은 것을 지우고 다시 적어 주세요', 409);
        }
    }
    $pdo->prepare('INSERT INTO bpulse_leave (user_id, start_on, end_on) VALUES (?, ?, ?)')->execute([$uid, $start, $end]);
}

function bpulse_leave_delete(PDO $pdo, int $id): void {
    $st = $pdo->prepare('DELETE FROM bpulse_leave WHERE id = ?');
    $st->execute([$id]);
    if (!$st->rowCount()) throw new BpulseError('없는 휴직 기록입니다', 404);
}

function bpulse_want_date(mixed $value, string $label): string {
    $d = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
    if (!$d || $d->format('Y-m-d') !== $value) throw new BpulseError("{$label}을 YYYY-MM-DD 로 적어 주세요", 422);
    return $value;
}
