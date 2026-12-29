<?php

/** 기준량은 분기 기준이다. 기간이 다르면 일수에 맞춘다. 분기는 90~92일이라 반올림해 모두 1.0 이 된다. */
function bpulse_factor(int $days): float {
    return max(0.1, round($days / 91.25, 1));
}

/** 두 날을 모두 넣어 센 일수. 끝이 앞서면 0 */
function bpulse_days(string $start, string $end): int {
    return $end < $start ? 0 : (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days + 1;
}

const BPULSE_WORKED_MIN = 30;   // 평가 기간 안에서 이만큼은 일해야 점수를 낸다. 더 짧으면 기준량이 작아져 몇 건으로도 100점이 된다

/**
 * 평가 기간 가운데 실제로 일한 날. 중간 입사도 휴직도 없으면 null.
 *
 * @param array<array{start_on: string, end_on: ?string}> $leaves 서로 겹치지 않는다(bpulse_leave_add 가 막는다)
 * @return ?array{joined: ?string, leave: int, days: int, total: int, short: bool}
 */
function bpulse_worked(array $period, ?string $joinedOn, array $leaves): ?array {
    $joined = $joinedOn !== null && $joinedOn > $period['start_date'] ? $joinedOn : null;
    $from = $joined ?? $period['start_date'];
    $leave = 0;
    foreach ($leaves as $l) $leave += bpulse_days(max($from, $l['start_on']), min($period['end_date'], $l['end_on'] ?? $period['end_date']));
    if (!$joined && !$leave) return null;
    $days = bpulse_days($from, $period['end_date']) - $leave;
    return ['joined' => $joined, 'leave' => $leave, 'days' => $days, 'total' => bpulse_days($period['start_date'], $period['end_date']), 'short' => $days < BPULSE_WORKED_MIN];
}

/** 큰 것부터 $cap 건만 남기고, 넘은 것에는 over 를 단다. 크기가 같으면 먼저 적힌 것을 남긴다. 순서는 그대로 둔다. */
function bpulse_cap(array $events, ?int $cap): array {
    if ($cap === null || count($events) <= $cap) return $events;
    $order = array_keys($events);
    usort($order, static fn ($a, $b) => [$events[$b]['amount'], $a] <=> [$events[$a]['amount'], $b]);
    foreach (array_slice($order, $cap) as $k) $events[$k]['over'] = true;
    return $events;
}

/**
 * 한 사람의 점수.
 *
 * @param array $indicators bpulse_period()['indicators']
 * @param array<string, array> $events 지표 → 근거
 * @param array<string, string> $na 지표 → 해당 없음인 까닭
 * @return array{score: ?float, held: bool, indicators: array}
 */
function bpulse_score(array $indicators, array $events, array $na, float $factor): array {
    $applied = array_map(static fn ($i) => ['enabled' => $i['enabled'] && !isset($na[$i['code']])] + $i, $indicators);
    $effective = bpulse_effective_weights($applied);

    $sum = 0.0;
    $on = $missing = 0;
    $rows = [];
    foreach ($applied as $k => $i) {
        if (!$indicators[$k]['enabled']) continue;
        $code = $i['code'];
        $on += $i['weight'];
        $target = $i['target'] * (empty(BPULSE_INDICATORS[$code]['fixed']) ? $factor : 1);
        $list = bpulse_cap($events[$code] ?? [], $i['cap'] ?? null);
        $amount = array_sum(array_column(array_filter($list, static fn ($e) => empty($e['over'])), 'amount'));
        $score = null;
        if (isset($na[$code])) {
            $missing += $i['weight'];
        } else {
            $score = $target > 0 ? min(100.0, $amount / $target * 100) : 0.0;
            $sum += $score * ($effective[$code] ?? 0) / 100;
        }
        $rows[] = [
            'code' => $code, 'area' => $i['area'], 'name' => $i['name'], 'unit' => $i['unit'],
            'weight' => round($effective[$code] ?? 0, 1),
            'target' => round($target, 1),
            'amount' => round($amount, 1),
            'score' => $score === null ? null : round($score, 1),
            'na' => $na[$code] ?? null,
            'evidence' => $list,
            'cap' => $i['cap'] ?? null,
        ];
    }
    // 절반 넘게 비어 있으면 남은 몇 개로 그 사람을 말하게 된다. 숫자를 내지 않는다
    // 업무 지표가 모두 해당 없음이어도 같다. 발표 몇 건이 점수 대부분을 정하게 된다. 대표가 업무 지표를 모두 끈 것은 다르다
    $work = array_filter($rows, static fn ($r) => $r['area'] === 'W');
    $noWork = $work && !array_filter($work, static fn ($r) => $r['na'] === null);
    $held = $on === 0 || $missing * 2 > $on || $noWork;
    return ['score' => $held ? null : round($sum, 1), 'held' => $held, 'indicators' => $rows];
}

/**
 * 기간의 대상자 모두(이름순). $only 를 주면 그 사람만. 근거는 $only 를 주거나 $evidence 가 참일 때만 담는다.
 * $indicators 를 주면 저장된 설정 대신 그것으로 계산한다(미리보기).
 */
function bpulse_results(PDO $pdo, int $periodId, ?int $only = null, ?array $indicators = null, bool $evidence = false): array {
    $period = bpulse_period($pdo, $periodId);
    if ($indicators !== null) $period['indicators'] = $indicators;
    $users = bpulse_rows($pdo, "SELECT u.id, u.name, u.email, u.slack_email, u.gmail_user, b.joined_on FROM bpulse_member m
                                  JOIN portal_users u ON u.id = m.user_id LEFT JOIN bpulse_person b ON b.user_id = u.id WHERE m.period_id = ? ORDER BY u.name, u.id", [$periodId]);
    if ($only !== null) {
        $users = array_values(array_filter($users, static fn ($u) => (int)$u['id'] === $only));
        if (!$users) throw new BpulseError('이 기간의 대상자가 아닙니다', 404);
    }

    $codes = array_column(array_filter($period['indicators'], static fn ($i) => $i['enabled']), 'code');
    $got = bpulse_collect($pdo, $period, $users, $codes);
    $skips = [];
    foreach (bpulse_rows($pdo, "SELECT user_id, code FROM bpulse_member_skip WHERE period_id = ?", [$periodId]) as $s) {
        $skips[(int)$s['user_id']][$s['code']] = '대표가 해당 없음으로 지정했습니다';
    }

    $total = bpulse_days($period['start_date'], $period['end_date']);
    $leaves = [];
    foreach (bpulse_leaves($pdo) as $l) $leaves[$l['user_id']][] = $l;
    $out = [];
    foreach ($users as $u) {
        $uid = (int)$u['id'];
        $mine = $skips[$uid] ?? [];
        $events = $got['events'][$uid];
        $worked = bpulse_worked($period, $u['joined_on'], $leaves[$uid] ?? []);
        if ($worked && $worked['joined']) {
            // 줄인 기준량과 짝이 맞도록 입사 전 날짜의 기록은 뺀다. 몇 건을 뺐는지 알린다.
            // 휴직 중 날짜는 빼지 않는다 — 대표 인정과 리더 평가는 쉬는 사이에도 등록된다
            $kept = array_map(static fn ($list) => array_values(array_filter($list, static fn ($e) => $e['date'] >= $worked['joined'])), $events);
            $worked['dropped'] = array_sum(array_map('count', $events)) - array_sum(array_map('count', $kept));
            $events = $kept;
        }
        $row = ['id' => $uid, 'name' => $u['name'], 'skips' => array_map('strval', array_keys($mine))]
            + bpulse_score($period['indicators'], $events, $mine + $got['na'][$uid],
                bpulse_factor($worked['days'] ?? $total));
        $row['worked'] = $worked;
        if ($worked && $worked['short']) $row = ['score' => null, 'held' => true] + $row;
        if ($only === null && !$evidence) foreach ($row['indicators'] as &$i) unset($i['evidence']);
        unset($i);
        $out[] = $row;
    }
    return $out;
}

/** 대표가 해당 없음으로 둔 지표를 통째로 바꾼다. */
function bpulse_skips_save(PDO $pdo, int $periodId, int $userId, mixed $codes): void {
    bpulse_want_member($pdo, $periodId, $userId);
    if (!is_array($codes) || array_filter($codes, static fn ($c) => !is_string($c) || !isset(BPULSE_INDICATORS[$c]))) {
        throw new BpulseError('없는 지표가 있습니다', 422);
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM bpulse_member_skip WHERE period_id = ? AND user_id = ?")->execute([$periodId, $userId]);
        $ins = $pdo->prepare("INSERT INTO bpulse_member_skip (period_id, user_id, code) VALUES (?, ?, ?)");
        foreach (array_unique($codes) as $code) $ins->execute([$periodId, $userId, $code]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function bpulse_recognition_add(PDO $pdo, int $periodId, int $userId, array $in): void {
    bpulse_want_member($pdo, $periodId, $userId);
    $grade = $in['grade'] ?? null;
    $reason = is_string($in['reason'] ?? null) ? trim($in['reason']) : '';
    if (!is_int($grade) || !isset(BPULSE_GRADES[$grade])) throw new BpulseError('등급을 골라 주세요', 422);
    if ($reason === '' || mb_strlen($reason) > 1000) throw new BpulseError('사유를 1000자 안으로 적어 주세요', 422);
    $pdo->prepare("INSERT INTO bpulse_recognition (period_id, user_id, grade, reason_enc, created_at) VALUES (?, ?, ?, ?, ?)")
        ->execute([$periodId, $userId, $grade, enc_token($reason), date('Y-m-d H:i:s')]);
}

function bpulse_recognition_delete(PDO $pdo, int $periodId, int $userId, int $id): void {
    $st = $pdo->prepare("DELETE FROM bpulse_recognition WHERE id = ? AND period_id = ? AND user_id = ?");
    $st->execute([$id, $periodId, $userId]);
    if (!$st->rowCount()) throw new BpulseError('없는 기록입니다', 404);
}

function bpulse_want_member(PDO $pdo, int $periodId, int $userId): void {
    if (!bpulse_rows($pdo, "SELECT 1 FROM bpulse_member WHERE period_id = ? AND user_id = ?", [$periodId, $userId])) {
        throw new BpulseError('이 기간의 대상자가 아닙니다', 404);
    }
}
