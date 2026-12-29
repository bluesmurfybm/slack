<?php
/**
 * 성과급 산정안. 평가 점수로 안을 계산하고, 금액은 대표가 확정해야 정해진다. 전부 대표 전용이며 공유(shares.php)에는 나가지 않는다.
 * 금액과 사유는 암호화해 둔다. 급여는 받지 않는다 — 사람마다 다르게 할 때는 개인별 배수를 쓴다.
 */

const BPULSE_BONUS_METHODS = ['score' => '개별 비례', 'group' => 'A~D 그룹', 'mix' => '기본 + 성과'];
const BPULSE_BONUS_GROUPS = ['A', 'B', 'C', 'D'];
const BPULSE_BONUS_UNITS = [1000, 10000, 100000];
const BPULSE_BONUS_MAX = 99_999_999_999;

function bpulse_bonus_default(): array {
    return ['total' => 0, 'depts' => null, 'method' => 'mix', 'base' => 50,
        'groups' => [['min' => 80.0, 'mult' => 1.3], ['min' => 60.0, 'mult' => 1.0], ['min' => 40.0, 'mult' => 0.7], ['min' => 0.0, 'mult' => 0.4]],
        'unit' => 10000, 'min' => null, 'max' => null, 'spread' => true, 'people' => []];
}

/**
 * 화면에서 보낸 설정을 확인한다. 대상에서 빠진 사람의 값은 버린다.
 *
 * @param array $in {total, depts: null|[{name, amount}], method, base: 기본 몫 %, groups: [{min: 환산 %, mult}] A~D 순, unit, min, max,
 *                   spread: 직접 넣은 금액을 뺀 나머지를 다시 나눈다, people: [{id, mult, keep_leave: 휴직만큼 줄이지 않는다, amount: null|원, reason}]}
 * @param int[] $memberIds
 */
function bpulse_bonus_want(array $in, array $memberIds): array {
    $won = static function (mixed $v, string $label): int {
        if (!is_int($v) || $v < 0 || $v > BPULSE_BONUS_MAX) throw new BpulseError("{$label}은 0원 이상의 원 단위 숫자로 적어 주세요", 422);
        return $v;
    };
    $number = static function (mixed $v, float $max, string $label): float {
        if ((!is_int($v) && !is_float($v)) || $v < 0 || $v > $max) throw new BpulseError("{$label}은 0~{$max} 사이로 적어 주세요", 422);
        return round((float)$v, 2);
    };
    $list = static function (mixed $v, string $label): array {
        if (!is_array($v) || array_filter($v, static fn ($x) => !is_array($x))) throw new BpulseError("{$label}이 올바르지 않습니다. 화면을 새로 고쳐 주세요", 422);
        return array_values($v);
    };

    $out = ['total' => $won($in['total'] ?? null, '총액'), 'depts' => null];
    if (($in['depts'] ?? null) !== null) {
        $out['depts'] = [];
        foreach ($list($in['depts'], '부서별 금액') as $d) {
            $name = bpulse_dept_want($d['name'] ?? null);
            if (in_array($name, array_column($out['depts'], 'name'), true)) throw new BpulseError("{$name} 부서가 두 번 들어 있습니다", 422);
            $out['depts'][] = ['name' => $name, 'amount' => $won($d['amount'] ?? null, "{$name} 금액")];
        }
    }
    $out['method'] = $in['method'] ?? null;
    if (!is_string($out['method']) || !isset(BPULSE_BONUS_METHODS[$out['method']])) throw new BpulseError('산정 방식을 골라 주세요', 422);
    $out['base'] = $in['base'] ?? null;
    if (!is_int($out['base']) || $out['base'] < 0 || $out['base'] > 100) throw new BpulseError('기본 몫은 0~100 사이의 정수로 적어 주세요', 422);

    $groups = $list($in['groups'] ?? null, '그룹 설정');
    if (count($groups) !== count(BPULSE_BONUS_GROUPS)) throw new BpulseError('그룹 설정이 올바르지 않습니다. 화면을 새로 고쳐 주세요', 422);
    $out['groups'] = [];
    foreach ($groups as $k => $g) {
        $label = BPULSE_BONUS_GROUPS[$k] . ' 그룹';
        $out['groups'][] = ['min' => $number($g['min'] ?? null, 100, "$label 기준 %"), 'mult' => $number($g['mult'] ?? null, 10, "$label 배수")];
        if ($k && $out['groups'][$k]['min'] >= $out['groups'][$k - 1]['min']) throw new BpulseError("$label 기준 %는 앞 그룹보다 낮아야 합니다", 422);
        if ($k && $out['groups'][$k]['mult'] > $out['groups'][$k - 1]['mult']) throw new BpulseError("$label 배수가 앞 그룹보다 큽니다", 422);
    }
    if ($out['groups'][3]['min'] != 0) throw new BpulseError('D 그룹은 0%부터여야 합니다', 422);

    $out['unit'] = $in['unit'] ?? null;
    if (!in_array($out['unit'], BPULSE_BONUS_UNITS, true)) throw new BpulseError('금액 단위를 골라 주세요', 422);
    foreach (['min' => '하한', 'max' => '상한'] as $k => $label) {
        $out[$k] = ($in[$k] ?? null) === null ? null : $won($in[$k], $label);
        if ($out[$k] !== null && $out[$k] % $out['unit']) throw new BpulseError("{$label}은 " . number_format($out['unit']) . '원 단위로 적어 주세요', 422);
    }
    if ($out['max'] !== null && $out['max'] < ($out['min'] ?? 0)) throw new BpulseError('상한이 하한보다 작습니다', 422);
    if (!is_bool($in['spread'] ?? null)) throw new BpulseError('남은 금액을 나누는 방법이 올바르지 않습니다', 422);
    $out['spread'] = $in['spread'];

    $out['people'] = [];
    foreach ($list($in['people'] ?? null, '개인별 값') as $p) {
        $id = $p['id'] ?? null;
        $reason = is_string($p['reason'] ?? '') ? trim($p['reason'] ?? '') : null;
        if (!is_int($id) || !is_bool($p['keep_leave'] ?? null)) throw new BpulseError('개인별 값이 올바르지 않습니다. 화면을 새로 고쳐 주세요', 422);
        if ($reason === null || mb_strlen($reason) > 500) throw new BpulseError('사유를 500자 안으로 적어 주세요', 422);
        if (!in_array($id, $memberIds, true)) continue;
        $out['people'][$id] = ['id' => $id, 'mult' => $number($p['mult'] ?? null, 10, '개인별 배수'), 'keep_leave' => $p['keep_leave'],
            'amount' => ($p['amount'] ?? null) === null ? null : $won($p['amount'], '직접 넣은 금액'), 'reason' => $reason];
    }
    $out['people'] = array_values($out['people']);
    return $out;
}

/**
 * 예산 하나를 나눈다. 단위 아래는 버리므로 합계가 예산을 넘지 않는다(하한의 합이 예산보다 클 때만 넘는다).
 *
 * @param array<int, float> $w     사람 → 기본 몫의 무게(개인별 배수 × 일한 비율). 0 이면 받지 않는다
 * @param array<int, float> $merit 사람 → 성과 몫의 무게
 * @param float $base 똑같이 나누는 몫(0~1)
 * @return array<int, int>
 */
function bpulse_bonus_split(int $budget, array $w, array $merit, float $base, int $unit, ?int $min, ?int $max): array {
    $out = array_fill_keys(array_keys($w), 0);
    $free = array_keys(array_filter($w, static fn ($v) => $v > 0));
    $left = $budget;
    while ($free) {
        $sumW = array_sum(array_intersect_key($w, array_flip($free)));
        $sumM = array_sum(array_intersect_key($merit, array_flip($free)));
        $low = $high = [];
        $raw = [];
        $gap = 0.0;
        foreach ($free as $id) {
            $raw[$id] = max(0, $left) * ($base * $w[$id] / $sumW + ($sumM > 0 ? (1 - $base) * $merit[$id] / $sumM : 0));
            if ($min !== null && $raw[$id] < $min) { $low[] = $id; $gap += $min - $raw[$id]; }
            elseif ($max !== null && $raw[$id] > $max) { $high[] = $id; $gap -= $raw[$id] - $max; }
        }
        if (!$low && !$high) {
            foreach ($free as $id) $out[$id] = (int)floor($raw[$id] / $unit + 1e-9) * $unit;
            break;
        }
        // 모자란 쪽이 크면 하한을, 남는 쪽이 크면 상한을 먼저 굳히고 나머지를 다시 나눈다. 한꺼번에 굳히면 예산과 어긋난다
        foreach ($gap >= 0 && $low ? $low : $high as $id) {
            $out[$id] = $low && $gap >= 0 ? $min : $max;
            $left -= $out[$id];
            $free = array_values(array_diff($free, [$id]));
        }
    }
    return $out;
}

/** 대상자마다 계산에 쓰는 값 */
function bpulse_bonus_people(PDO $pdo, int $periodId): array {
    $depts = array_column(bpulse_rows($pdo, 'SELECT user_id, name FROM bpulse_dept'), 'name', 'user_id');
    return array_map(static fn ($r) => ['id' => $r['id'], 'name' => $r['name'], 'dept' => $depts[$r['id']] ?? null, 'score' => $r['score'],
        'worked' => $r['worked'] ? array_intersect_key($r['worked'], array_flip(['joined', 'leave', 'days', 'total'])) : null],
        bpulse_results($pdo, $periodId));
}

/**
 * 그룹은 점수가 아니라 환산 %로 나눈다. 평가 대상 가운데 최고점을 100%, 최저점을 0%로 놓은 위치다(부서로 나눠도 전체에서 잰다).
 * 판단 보류인 사람은 빼고 재며, 모두 같은 점수면 모두 100%다.
 *
 * @return array{people: array, range: ?array{low: float, high: float}, depts: ?array, used: int, left: int, blockers: string[], digest: string}
 */
function bpulse_bonus_calc(array $plan, array $people): array {
    $set = array_column($plan['people'], null, 'id');
    $pools = $plan['depts'] === null ? ['' => $plan['total']] : array_column($plan['depts'], 'amount', 'name');
    $scores = array_filter(array_column($people, 'score'), static fn ($v) => $v !== null);
    $range = $scores ? ['low' => min($scores), 'high' => max($scores)] : null;
    $rows = [];
    foreach ($people as $p) {
        $mine = $set[$p['id']] ?? ['mult' => 1.0, 'keep_leave' => false, 'amount' => null, 'reason' => ''];
        $work = $p['worked'];
        // 점수는 일한 기간에 맞춰 낸 '비율'이라 일한 날을 한 번 더 곱해야 한 달 일한 사람이 1년치를 받지 않는다
        $time = $work ? ($work['days'] + ($mine['keep_leave'] ? $work['leave'] : 0)) / $work['total'] : 1.0;
        $pos = $p['score'] === null ? null : ($range['high'] > $range['low'] ? round(($p['score'] - $range['low']) / ($range['high'] - $range['low']) * 100, 1) : 100.0);
        $group = null;
        foreach ($pos === null ? [] : $plan['groups'] as $k => $g) if ($pos >= $g['min']) { $group = $k; break; }
        $pool = $plan['depts'] === null ? '' : $p['dept'];
        $need = $p['score'] === null ? '판단 보류' : ($pool === null ? '부서 없음' : (!isset($pools[$pool]) ? '부서 금액 없음' : null));
        $rows[$p['id']] = $p + ['mult' => $mine['mult'], 'keep_leave' => $mine['keep_leave'], 'fixed' => $mine['amount'], 'reason' => $mine['reason'],
            'time' => round($time * 100, 1), 'pos' => $pos, 'group' => $group === null ? null : BPULSE_BONUS_GROUPS[$group], 'need' => $need,
            '_pool' => $pool, '_w' => $mine['mult'] * $time, '_rate' => $group === null ? 0 : $plan['groups'][$group]['mult']];
    }

    $split = static function (string $method, bool $fixed) use ($plan, $pools, $rows): array {
        $out = [];
        foreach ($pools as $name => $budget) {
            $w = $merit = [];
            foreach ($rows as $id => $r) {
                if ($r['_pool'] === null || (string)$r['_pool'] !== (string)$name) continue;
                if ($fixed && $r['fixed'] !== null) { $budget -= $r['fixed']; continue; }
                if ($r['need']) continue;
                $w[$id] = $r['_w'];
                $merit[$id] = $r['_w'] * ($method === 'group' ? $r['_rate'] : $r['score']);
            }
            $out += bpulse_bonus_split($budget, $w, $merit, $method === 'mix' ? $plan['base'] / 100 : 0.0, $plan['unit'], $plan['min'], $plan['max']);
        }
        return $out;
    };
    $drafts = [];
    foreach (BPULSE_BONUS_METHODS as $m => $_) $drafts[$m] = $split($m, false);
    $auto = $plan['spread'] ? $split($plan['method'], true) : $drafts[$plan['method']];

    $used = 0;
    $byDept = [];
    $missing = [];
    foreach ($rows as $id => &$r) {
        foreach ($drafts as $m => $d) $r['drafts'][$m] = $d[$id] ?? null;
        $r['draft'] = $r['drafts'][$plan['method']];
        $r['final'] = $r['fixed'] ?? $auto[$id] ?? null;
        if ($r['final'] === null) $missing[$r['need']][] = $r['name'];
        $used += $r['final'] ?? 0;
        $byDept[$r['dept'] ?? ''] = ['count' => ($byDept[$r['dept'] ?? '']['count'] ?? 0) + 1, 'used' => ($byDept[$r['dept'] ?? '']['used'] ?? 0) + ($r['final'] ?? 0)];
        unset($r['_pool'], $r['_w'], $r['_rate']);
    }
    unset($r);

    $stop = [];
    if (!$rows) $stop[] = '평가 대상이 없습니다.';
    if ($plan['total'] <= 0) $stop[] = '총액을 넣어 주세요.';
    foreach ($missing as $why => $names) {
        $stop[] = implode(', ', $names) . " ({$why}): " . ($why === '판단 보류' ? '금액을 직접 넣어 주세요. 지급하지 않으면 0을 넣습니다.' : '부서와 부서별 금액을 정하거나 금액을 직접 넣어 주세요.');
    }
    if ($used > $plan['total'] && $plan['total'] > 0) $stop[] = '지급 합계가 총액보다 ' . number_format($used - $plan['total']) . '원 많습니다.';
    $depts = null;
    if ($plan['depts'] !== null) {
        $sum = array_sum($pools);
        if ($sum > $plan['total']) $stop[] = '부서별 금액의 합이 총액보다 ' . number_format($sum - $plan['total']) . '원 많습니다.';
        $depts = [];
        foreach ($pools as $name => $amount) {
            $use = $byDept[$name]['used'] ?? 0;
            $depts[] = ['name' => (string)$name, 'amount' => $amount, 'count' => $byDept[$name]['count'] ?? 0, 'used' => $use];
            if ($use > $amount) $stop[] = "{$name} 지급 합계가 부서 금액보다 " . number_format($use - $amount) . '원 많습니다.';
        }
    }
    $out = ['people' => array_values($rows), 'range' => $range, 'depts' => $depts, 'used' => $used, 'left' => $plan['total'] - $used, 'blockers' => $stop];
    return $out + ['digest' => hash('sha256', json_encode([$plan, $out], JSON_UNESCAPED_UNICODE))];
}

/** @return ?array{plan: array, done: ?array, confirmed_at: ?string} */
function bpulse_bonus_row(PDO $pdo, int $periodId): ?array {
    $row = bpulse_rows($pdo, 'SELECT plan_enc, done_enc, confirmed_at FROM bpulse_bonus WHERE period_id = ?', [$periodId])[0] ?? null;
    if (!$row) return null;
    $read = static fn (string $enc): array => json_decode(dec_token($enc), true, 512, JSON_THROW_ON_ERROR);
    return ['plan' => $read($row['plan_enc']), 'done' => $row['done_enc'] === null ? null : $read($row['done_enc']), 'confirmed_at' => $row['confirmed_at']];
}

/** 화면에 보일 것. 확정했으면 그때의 점수와 금액을 그대로 보이고, 그 뒤 점수가 달라진 사람을 알린다. */
function bpulse_bonus(PDO $pdo, int $periodId): array {
    bpulse_period($pdo, $periodId);
    $row = bpulse_bonus_row($pdo, $periodId);
    $now = bpulse_bonus_people($pdo, $periodId);
    if (!$row || !$row['done']) {
        $plan = $row['plan'] ?? bpulse_bonus_default();
        $ids = array_column($now, 'id');
        $plan['people'] = array_values(array_filter($plan['people'], static fn ($p) => in_array($p['id'], $ids, true)));
        return ['plan' => $plan, 'result' => bpulse_bonus_calc($plan, $now), 'confirmed_at' => null, 'changed' => [], 'saved' => $row !== null];
    }
    $key = static fn (array $p) => json_encode([(float)$p['score'], $p['score'] === null, $p['worked']['days'] ?? null, $p['dept']]);
    $was = array_column($row['done']['people'], null, 'id');
    $is = array_column($now, null, 'id');
    $changed = [];
    foreach ($was + $is as $id => $p) if (!isset($was[$id], $is[$id]) || $key($was[$id]) !== $key($is[$id])) $changed[] = $p['name'];
    return ['plan' => $row['plan'], 'result' => $row['done'], 'confirmed_at' => $row['confirmed_at'], 'changed' => $changed, 'saved' => true];
}

function bpulse_bonus_preview(PDO $pdo, int $periodId, array $in): array {
    $people = bpulse_bonus_people($pdo, $periodId);
    return bpulse_bonus_calc(bpulse_bonus_want($in, array_column($people, 'id')), $people);
}

function bpulse_bonus_save(PDO $pdo, int $periodId, array $in): void {
    $ids = array_map('intval', array_column(bpulse_period($pdo, $periodId)['members'], 'id'));
    $plan = enc_token(json_encode(bpulse_bonus_want($in, $ids), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $pdo->beginTransaction();
    try {
        $row = bpulse_rows($pdo, 'SELECT confirmed_at FROM bpulse_bonus WHERE period_id = ?', [$periodId])[0] ?? null;
        if ($row && $row['confirmed_at'] !== null) throw new BpulseError('이미 확정했습니다. 고치려면 확정을 먼저 취소해 주세요', 409);
        $pdo->prepare($row ? 'UPDATE bpulse_bonus SET plan_enc = ?, updated_at = ? WHERE period_id = ? AND confirmed_at IS NULL' : 'INSERT INTO bpulse_bonus (plan_enc, updated_at, period_id) VALUES (?, ?, ?)')
            ->execute([$plan, date('Y-m-d H:i:s'), $periodId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** 화면에서 본 금액 그대로일 때만 확정한다. @param mixed $digest 화면이 받은 result.digest */
function bpulse_bonus_confirm(array $ctx, int $periodId, mixed $digest): void {
    $pdo = $ctx['pdo'];
    $title = bpulse_period($pdo, $periodId)['title'];
    if (!bpulse_bonus_row($pdo, $periodId)) throw new BpulseError('저장한 성과급 안이 없습니다', 409);
    $now = bpulse_bonus($pdo, $periodId);
    if ($now['confirmed_at'] !== null) throw new BpulseError('이미 확정했습니다', 409);
    if ($digest !== $now['result']['digest']) throw new BpulseError('그 사이 점수나 설정이 바뀌어 금액이 달라졌습니다. 다시 확인한 뒤 확정해 주세요', 409);
    if ($now['result']['blockers']) throw new BpulseError($now['result']['blockers'][0], 409);
    $pdo->prepare('UPDATE bpulse_bonus SET plan_enc = ?, done_enc = ?, confirmed_at = ? WHERE period_id = ?')->execute([
        enc_token(json_encode($now['plan'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        enc_token(json_encode($now['result'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), date('Y-m-d H:i:s'), $periodId]);
    bpulse_lock_log($ctx, 'bonus_confirm', $title);
}

function bpulse_bonus_reopen(array $ctx, int $periodId): void {
    $title = bpulse_period($ctx['pdo'], $periodId)['title'];
    $st = $ctx['pdo']->prepare('UPDATE bpulse_bonus SET done_enc = NULL, confirmed_at = NULL WHERE period_id = ? AND confirmed_at IS NOT NULL');
    $st->execute([$periodId]);
    if (!$st->rowCount()) throw new BpulseError('확정한 성과급이 없습니다', 409);
    bpulse_lock_log($ctx, 'bonus_reopen', $title);
}

/** 엑셀에서 여는 CSV. 받은 기록을 남긴다. @return array{name: string, csv: string} */
function bpulse_bonus_export(array $ctx, int $periodId): array {
    $title = bpulse_period($ctx['pdo'], $periodId)['title'];
    if (!bpulse_bonus_row($ctx['pdo'], $periodId)) throw new BpulseError('저장한 성과급 안이 없습니다', 409);
    $b = bpulse_bonus($ctx['pdo'], $periodId);
    $state = $b['confirmed_at'] === null ? '안' : '확정';
    $rows = [['이름', '부서', '종합 점수', '환산(%)', '그룹', '개인별 배수', '일한 기간(%)', '산정안', '지급액(세전)', '직접 입력', '사유']];
    foreach ($b['result']['people'] as $p) {
        $rows[] = [$p['name'], $p['dept'] ?? '', $p['score'] ?? '판단 보류',
            ...($b['plan']['method'] === 'group' ? [$p['pos'] ?? '', $p['group'] ?? ''] : ['', '']), $p['mult'], $p['time'],
            $p['draft'] ?? '', $p['final'] ?? '', $p['fixed'] === null ? '' : '예', $p['reason']];
    }
    $rows[] = ['합계', '', '', '', '', '', '', '', $b['result']['used'], '', ''];
    // 글자가 = + - @ 로 시작하면 엑셀이 수식으로 읽는다
    $cell = static fn ($v) => '"' . str_replace('"', '""', is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'$v" : (string)$v) . '"';
    $csv = "\u{FEFF}" . implode('', array_map(static fn ($r) => implode(',', array_map($cell, $r)) . "\r\n", $rows));
    bpulse_lock_log($ctx, 'bonus_export', "$title ($state)");
    return ['name' => preg_replace('#[\\\\/:*?"<>|\x00-\x1f]#u', '_', "성과급_{$title}_{$state}.csv"), 'csv' => $csv];
}

function bpulse_dept_want(mixed $name): string {
    $name = is_string($name) ? trim($name) : '';
    if ($name === '' || mb_strlen($name) > 40) throw new BpulseError('부서 이름을 40자 안으로 적어 주세요', 422);
    return $name;
}

/** 부서를 저장한다. 보낸 사람만 바뀌고, 빈 값이면 지운다. @param mixed $in {portal_users.id: 부서 이름|null} */
function bpulse_depts_save(PDO $pdo, mixed $in): void {
    if (!is_array($in)) throw new BpulseError('부서 목록이 없습니다', 422);
    $known = array_column(bpulse_candidates($pdo), 'id', 'id');
    foreach ($in as $id => $name) {
        if (!isset($known[$id])) throw new BpulseError('포털 계정에 없는 사람이 있습니다', 422);
        if ($name !== null) $in[$id] = bpulse_dept_want($name);
    }
    $pdo->beginTransaction();
    try {
        foreach ($in as $id => $name) {
            $pdo->prepare('DELETE FROM bpulse_dept WHERE user_id = ?')->execute([$id]);
            if ($name !== null) $pdo->prepare('INSERT INTO bpulse_dept (user_id, name) VALUES (?, ?)')->execute([$id, $name]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
