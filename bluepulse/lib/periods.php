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

    $st = $pdo->prepare("SELECT code, enabled, weight, target FROM bpulse_indicator WHERE period_id = ?");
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
        ];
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
 * @param mixed $in [{code, enabled, weight, target}] — 그 기간의 지표가 빠짐없이 한 번씩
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
        $st = $pdo->prepare("UPDATE bpulse_indicator SET enabled = ?, weight = ?, target = ? WHERE period_id = ? AND code = ?");
        foreach ($want as $i) $st->execute([(int)$i['enabled'], $i['weight'], $i['target'], $periodId, $i['code']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function bpulse_period_create(PDO $pdo, array $in): int {
    $title = is_string($in['title'] ?? null) ? trim($in['title']) : '';
    if ($title === '' || mb_strlen($title) > 100) throw new BpulseError('기간 이름을 100자 안으로 적어 주세요', 422);
    $start = bpulse_want_date($in['start_date'] ?? null, '시작일');
    $end = bpulse_want_date($in['end_date'] ?? null, '종료일');
    if ($end < $start) throw new BpulseError('종료일이 시작일보다 빠릅니다', 422);

    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO bpulse_period (title, start_date, end_date, created_at) VALUES (?, ?, ?, ?)")
            ->execute([$title, $start, $end, date('Y-m-d H:i:s')]);
        $id = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare("INSERT INTO bpulse_indicator (period_id, code, enabled, weight, target) VALUES (?, ?, ?, ?, ?)");
        foreach (BPULSE_INDICATORS as $code => $def) {
            $ins->execute([$id, $code, $def['enabled'], $def['weight'], $def['target']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $id;
}

function bpulse_members_save(PDO $pdo, int $periodId, mixed $ids): void {
    bpulse_period($pdo, $periodId);
    if (!is_array($ids)) throw new BpulseError('대상자 목록이 없습니다', 422);
    $known = array_map('intval', array_column(bpulse_candidates($pdo), 'id'));
    $want = [];
    foreach ($ids as $id) {
        if (!is_int($id) || !in_array($id, $known, true)) throw new BpulseError('포털 계정에 없는 대상자가 있습니다', 422);
        $want[$id] = $id;
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM bpulse_member WHERE period_id = ?")->execute([$periodId]);
        $ins = $pdo->prepare("INSERT INTO bpulse_member (period_id, user_id) VALUES (?, ?)");
        foreach ($want as $id) $ins->execute([$periodId, $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** 대상자로 고를 수 있는 포털 계정. 봇 계정은 뺀다. */
function bpulse_candidates(PDO $pdo): array {
    $rows = $pdo->query("SELECT id, name, email FROM portal_users ORDER BY name, id")->fetchAll(PDO::FETCH_ASSOC);
    return array_values(array_filter($rows, static fn (array $u) => !portal_bot_is_email($u['email'])));
}

function bpulse_want_date(mixed $value, string $label): string {
    $d = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
    if (!$d || $d->format('Y-m-d') !== $value) throw new BpulseError("{$label}을 YYYY-MM-DD 로 적어 주세요", 422);
    return $value;
}
