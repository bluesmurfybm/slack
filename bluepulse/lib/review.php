<?php
/**
 * 리더 평가(R1) — 대표가 고른 평가위원이 대상자마다 문항에 답한다.
 *
 * 위원은 자기 답변만 본다. 위원별 점수와 의견은 대표만 보고, 점수 근거와 공유에는 분류별 평균만 나간다.
 * 답변은 한 사람에 대한 한 위원의 것을 통째로 암호화해 둔다: {scores: {문항 id: 점수 | null}, comment}
 */

const BPULSE_REVIEW_SCALES = [5, 10];
const BPULSE_REVIEW_ITEMS = [
    ['업무 성과', '맡은 일을 기한 안에 끝낸다'],
    ['업무 성과', '결과물의 완성도가 높다'],
    ['전문성', '업무에 필요한 지식과 기술을 갖추고 있다'],
    ['전문성', '문제의 원인을 찾아 스스로 해결한다'],
    ['협업·소통', '진행 상황과 문제를 제때 공유한다'],
    ['협업·소통', '동료의 요청에 협조적이다'],
    ['책임감·태도', '맡은 일을 끝까지 책임진다'],
    ['책임감·태도', '규칙과 약속을 지킨다'],
    ['성장·AI 활용', '새로운 것을 배워 업무에 적용한다'],
    ['성장·AI 활용', 'AI를 활용해 일하는 방식을 개선한다'],
];

/** 평가 설정. 저장한 적이 없으면 기본 문항을 담아 준다. */
function bpulse_review(PDO $pdo, int $periodId): array {
    bpulse_period($pdo, $periodId);
    $row = bpulse_rows($pdo, 'SELECT scale, due_on, opened_at FROM bpulse_review WHERE period_id = ?', [$periodId])[0] ?? null;
    $people = ['judge' => [], 'target' => []];
    // 평가 대상에서 빠진 사람은 여기서도 빠진다. 다시 넣으면 답변도 되살아난다
    foreach (bpulse_rows($pdo, "SELECT p.role, u.id, u.name FROM bpulse_review_person p JOIN portal_users u ON u.id = p.user_id
                                 WHERE p.period_id = ? AND (p.role = 'judge' OR EXISTS (SELECT 1 FROM bpulse_member m WHERE m.period_id = p.period_id AND m.user_id = p.user_id))
                                 ORDER BY u.name, u.id", [$periodId]) as $p) {
        $people[$p['role']][] = ['id' => (int)$p['id'], 'name' => $p['name']];
    }
    $items = array_map(static fn ($i) => ['id' => (int)$i['id'], 'area' => $i['area'], 'question' => $i['question']],
        bpulse_rows($pdo, 'SELECT id, area, question FROM bpulse_review_item WHERE period_id = ? ORDER BY id', [$periodId]));
    return [
        'saved' => $row !== null,
        'scale' => (int)($row['scale'] ?? 5),
        'due_on' => $row['due_on'] ?? null,
        'opened' => ($row['opened_at'] ?? null) !== null,
        'judges' => $people['judge'],
        'targets' => $people['target'],
        'items' => $row ? $items : array_map(static fn ($i) => ['id' => 0, 'area' => $i[0], 'question' => $i[1]], BPULSE_REVIEW_ITEMS),
    ];
}

/** 지금의 위원이 지금의 대상자에게 낸 답변. [대상자 => [위원 => {scores, comment, submitted_at}]] */
function bpulse_review_sheets(PDO $pdo, int $periodId, array $review): array {
    $judges = array_column($review['judges'], 'id');
    $targets = array_column($review['targets'], 'id');
    $out = [];
    foreach (bpulse_rows($pdo, 'SELECT judge_id, target_id, body_enc, submitted_at FROM bpulse_review_sheet WHERE period_id = ? ORDER BY judge_id', [$periodId]) as $s) {
        if (!in_array((int)$s['judge_id'], $judges, true) || !in_array((int)$s['target_id'], $targets, true)) continue;
        $out[(int)$s['target_id']][(int)$s['judge_id']] = (json_decode(dec_token($s['body_enc']), true) ?: ['scores' => [], 'comment' => ''])
            + ['submitted_at' => $s['submitted_at']];
    }
    return $out;
}

/** 분류별 평균. '판단하기 어려움'은 뺀다. 답이 하나도 없는 분류는 빠진다. */
function bpulse_review_averages(array $items, array $sheets): array {
    $got = [];
    foreach ($sheets as $s) {
        foreach ($items as $i) {
            $v = $s['scores'][$i['id']] ?? null;
            if ($v !== null) $got[$i['area']][] = $v;
        }
    }
    return array_map(static fn ($list) => array_sum($list) / count($list), $got);
}

/** 근거 한 줄 = 분류 하나. 분류마다 같은 몫이라 더하면 100점으로 바꾼 점수가 된다. */
function bpulse_from_review(PDO $pdo, array $period, array $users, array $want): array {
    $review = bpulse_review($pdo, (int)$period['id']);
    $sheets = bpulse_review_sheets($pdo, (int)$period['id'], $review);
    $events = $na = [];
    foreach ($users as $u) {
        $uid = (int)$u['id'];
        $mine = $sheets[$uid] ?? [];
        $areas = bpulse_review_averages($review['items'], $mine);
        if (!$areas) {
            $na[$uid] = '리더 평가를 받지 않았습니다';
            continue;
        }
        $day = max(array_column($mine, 'submitted_at'));
        foreach ($areas as $area => $avg) {
            $events[] = [$uid, 'R1', bpulse_event($day, "$area — 평균 " . round($avg, 1) . " / {$review['scale']}", $avg / $review['scale'] * 100 / count($areas))];
        }
    }
    return ['events' => $events, 'na' => $na];
}

/** 대표 화면: 설정 + 제출 현황 + 위원별 결과 */
function bpulse_review_admin(PDO $pdo, int $periodId): array {
    $review = bpulse_review($pdo, $periodId);
    $sheets = bpulse_review_sheets($pdo, $periodId, $review);
    $round = static fn (array $areas) => array_map(static fn ($v) => round($v, 1), $areas);
    $results = [];
    foreach ($review['targets'] as $t) {
        $mine = $sheets[$t['id']] ?? [];
        $rows = [];
        foreach ($review['judges'] as $j) {
            if (isset($mine[$j['id']])) $rows[] = ['judge' => $j['name'], 'areas' => (object)$round(bpulse_review_averages($review['items'], [$mine[$j['id']]])),
                'comment' => $mine[$j['id']]['comment'], 'submitted_at' => $mine[$j['id']]['submitted_at']];
        }
        $results[] = ['id' => $t['id'], 'name' => $t['name'], 'areas' => (object)$round(bpulse_review_averages($review['items'], $mine)), 'sheets' => $rows];
    }
    $done = static fn (int $judge) => count(array_filter($sheets, static fn ($s) => isset($s[$judge])));
    return $review + [
        'locked' => bpulse_review_locked($pdo, $periodId),
        'progress' => array_map(static fn ($j) => ['name' => $j['name'], 'done' => $done($j['id'])], $review['judges']),
        'results' => $results,
    ];
}

/** 답변이 하나라도 있으면 문항과 척도를 바꿀 수 없다. 이미 낸 답의 뜻이 달라진다. */
function bpulse_review_locked(PDO $pdo, int $periodId): bool {
    return bpulse_rows($pdo, 'SELECT 1 FROM bpulse_review_sheet WHERE period_id = ? LIMIT 1', [$periodId]) !== [];
}

function bpulse_review_save(PDO $pdo, int $periodId, array $in): void {
    $now = bpulse_review($pdo, $periodId);
    $ids = static function (mixed $list, array $known, string $what): array {
        if (!is_array($list)) throw new BpulseError("$what 목록이 없습니다", 422);
        foreach ($list as $id) if (!is_int($id) || !in_array($id, $known, true)) throw new BpulseError("{$what}에 고를 수 없는 사람이 있습니다", 422);
        return array_values(array_unique($list));
    };
    $judges = $ids($in['judges'] ?? null, array_map('intval', array_column(bpulse_candidates($pdo), 'id')), '평가위원');
    $targets = $ids($in['targets'] ?? null, array_map('intval', array_column(bpulse_period($pdo, $periodId)['members'], 'id')), '평가받을 사람');
    if (array_intersect($judges, $targets)) throw new BpulseError('평가위원과 평가받을 사람에 함께 고른 사람이 있습니다', 422);
    if (!in_array($in['scale'] ?? null, BPULSE_REVIEW_SCALES, true)) throw new BpulseError('척도를 골라 주세요', 422);
    $due = bpulse_want_date($in['due_on'] ?? null, '마감일');

    $items = [];
    if (!is_array($in['items'] ?? null) || !$in['items'] || count($in['items']) > 40) throw new BpulseError('문항은 1~40개로 적어 주세요', 422);
    foreach ($in['items'] as $i) {
        $area = is_string($i['area'] ?? null) ? trim($i['area']) : '';
        $question = is_string($i['question'] ?? null) ? trim($i['question']) : '';
        if ($area === '' || mb_strlen($area) > 30) throw new BpulseError('분류 이름을 30자 안으로 적어 주세요', 422);
        if ($question === '' || mb_strlen($question) > 200) throw new BpulseError('문항을 200자 안으로 적어 주세요', 422);
        $items[] = ['area' => $area, 'question' => $question];
    }
    $had = array_map(static fn ($i) => ['area' => $i['area'], 'question' => $i['question']], $now['items']);
    $newItems = !$now['saved'] || $items !== $had;

    $pdo->beginTransaction();
    try {
        if (($newItems || $in['scale'] !== $now['scale']) && bpulse_review_locked($pdo, $periodId)) {
            throw new BpulseError('답변이 들어와 문항과 척도는 바꿀 수 없습니다. 바꾸려면 답변을 먼저 모두 지워 주세요', 409);
        }
        if ($now['saved']) {
            $pdo->prepare('UPDATE bpulse_review SET scale = ?, due_on = ? WHERE period_id = ?')->execute([$in['scale'], $due, $periodId]);
        } else {
            $pdo->prepare('INSERT INTO bpulse_review (period_id, scale, due_on) VALUES (?, ?, ?)')->execute([$periodId, $in['scale'], $due]);
        }
        if ($newItems) {
            $pdo->prepare('DELETE FROM bpulse_review_item WHERE period_id = ?')->execute([$periodId]);
            $ins = $pdo->prepare('INSERT INTO bpulse_review_item (period_id, area, question) VALUES (?, ?, ?)');
            foreach ($items as $i) $ins->execute([$periodId, $i['area'], $i['question']]);
        }
        $pdo->prepare('DELETE FROM bpulse_review_person WHERE period_id = ?')->execute([$periodId]);
        $ins = $pdo->prepare('INSERT INTO bpulse_review_person (period_id, user_id, role) VALUES (?, ?, ?)');
        foreach ($judges as $id) $ins->execute([$periodId, $id, 'judge']);
        foreach ($targets as $id) $ins->execute([$periodId, $id, 'target']);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** 평가위원에게 열거나 닫는다. */
function bpulse_review_open(PDO $pdo, int $periodId, mixed $open): void {
    $r = bpulse_review($pdo, $periodId);
    if (!$r['saved']) throw new BpulseError('평가 설정을 먼저 저장해 주세요', 409);
    if ($open === true) {
        if (!$r['judges'] || !$r['targets']) throw new BpulseError('평가위원과 평가받을 사람을 먼저 골라 저장해 주세요', 409);
        if ($r['due_on'] < date('Y-m-d')) throw new BpulseError('마감일이 지났습니다. 마감일을 고쳐 저장해 주세요', 409);
    }
    $pdo->prepare('UPDATE bpulse_review SET opened_at = ? WHERE period_id = ?')->execute([$open === true ? date('Y-m-d H:i:s') : null, $periodId]);
}

function bpulse_review_clear(PDO $pdo, int $periodId): void {
    bpulse_period($pdo, $periodId);
    $pdo->prepare('DELETE FROM bpulse_review_sheet WHERE period_id = ?')->execute([$periodId]);
}

/** 이 사람이 평가위원이고 지금 열려 있는 평가. 없으면 그 사람에게는 이 기능이 없는 것과 같다. */
function bpulse_review_mine(PDO $pdo, int $userId): array {
    $userId = bpulse_main_id($pdo, $userId);
    $out = [];
    foreach (bpulse_rows($pdo, "SELECT p.id, p.title FROM bpulse_review r JOIN bpulse_period p ON p.id = r.period_id
                                  JOIN bpulse_review_person x ON x.period_id = r.period_id AND x.role = 'judge' AND x.user_id = ?
                                 WHERE r.opened_at IS NOT NULL ORDER BY p.start_date DESC, p.id DESC", [$userId]) as $p) {
        $r = bpulse_review($pdo, (int)$p['id']);
        $sheets = bpulse_review_sheets($pdo, (int)$p['id'], $r);
        $out[] = ['period' => (int)$p['id'], 'title' => $p['title'], 'due_on' => $r['due_on'], 'closed' => $r['due_on'] < date('Y-m-d'),
            'scale' => $r['scale'], 'items' => $r['items'],
            'targets' => array_map(static fn ($t) => $t + ['mine' => isset($sheets[$t['id']][$userId])
                ? ['scores' => (object)$sheets[$t['id']][$userId]['scores'], 'comment' => $sheets[$t['id']][$userId]['comment']] : null], $r['targets'])];
    }
    return $out;
}

/** 위원의 답변 저장. 다시 내면 바뀐다. */
function bpulse_review_submit(PDO $pdo, int $judgeId, array $in): void {
    $judgeId = bpulse_main_id($pdo, $judgeId);
    $review = array_column(bpulse_review_mine($pdo, $judgeId), null, 'period')[is_int($in['period'] ?? null) ? $in['period'] : 0] ?? null;
    if (!$review) throw new BpulseError('열려 있지 않은 평가입니다', 409);
    if ($review['closed']) throw new BpulseError('마감일이 지나 저장할 수 없습니다', 409);
    if (!in_array($in['target'] ?? null, array_column($review['targets'], 'id'), true)) throw new BpulseError('평가 대상이 아닙니다', 422);
    $comment = is_string($in['comment'] ?? null) ? trim($in['comment']) : '';
    if (mb_strlen($comment) > 1000) throw new BpulseError('의견은 1000자 안으로 적어 주세요', 422);

    $given = is_array($in['scores'] ?? null) ? $in['scores'] : [];
    $scores = [];
    foreach ($review['items'] as $i) {
        if (!array_key_exists($i['id'], $given)) throw new BpulseError('답하지 않은 문항이 있거나 문항이 바뀌었습니다. 모두 답했다면 화면을 새로 고쳐 주세요', 422);
        $v = $given[$i['id']];
        if ($v !== null && (!is_int($v) || $v < 1 || $v > $review['scale'])) throw new BpulseError('점수가 올바르지 않습니다', 422);
        $scores[$i['id']] = $v;
    }
    $body = enc_token(json_encode(['scores' => $scores, 'comment' => $comment], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $key = [$review['period'], $judgeId, $in['target']];
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM bpulse_review_sheet WHERE period_id = ? AND judge_id = ? AND target_id = ?')->execute($key);
        $pdo->prepare('INSERT INTO bpulse_review_sheet (period_id, judge_id, target_id, body_enc, submitted_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([...$key, $body, date('Y-m-d H:i:s')]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
