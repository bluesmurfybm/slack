<?php
/**
 * AI 개발 실적(AX6) — 스킬·에이전트·AI 프로그램·아티팩트. 직접 적거나, 저장소 기록에서 모은 후보(cands.php)에서 골라 대표가 등록한다.
 * 만든 개수가 아니라 얼마나 쓰이는지로 점수를 준다.
 */

const BPULSE_BUILD_KINDS = ['skill' => '스킬·플러그인', 'agent' => '에이전트·자동화', 'app' => 'AI 기반 프로그램', 'artifact' => '아티팩트', 'etc' => '기타'];
/** 활용 수준. 숫자가 곧 점수다. */
const BPULSE_BUILD_LEVELS = [1 => '본인이 업무에 씀', 2 => '다른 구성원도 씀', 3 => '팀 업무 방식이 바뀌거나 시간이 크게 줄어듦'];

function bpulse_build_add(PDO $pdo, int $periodId, int $userId, array $in): int {
    $period = bpulse_period($pdo, $periodId);
    bpulse_want_member($pdo, $periodId, $userId);
    $kind = $in['kind'] ?? null;
    $level = $in['level'] ?? null;
    $title = is_string($in['title'] ?? null) ? trim($in['title']) : '';
    $url = is_string($in['url'] ?? '') ? trim($in['url'] ?? '') : 'x';
    if (!is_string($kind) || !isset(BPULSE_BUILD_KINDS[$kind])) throw new BpulseError('종류를 골라 주세요', 422);
    if (!is_int($level) || !isset(BPULSE_BUILD_LEVELS[$level])) throw new BpulseError('활용 수준을 골라 주세요', 422);
    if ($title === '' || mb_strlen($title) > 150) throw new BpulseError('이름을 150자 안으로 적어 주세요', 422);
    $made = bpulse_want_date($in['made_on'] ?? null, '날짜');
    if ($made < $period['start_date'] || $made > $period['end_date']) throw new BpulseError('날짜가 평가 기간 밖입니다', 422);
    if ($url !== '' && (!preg_match('#^https?://\S+$#i', $url) || mb_strlen($url) > 500)) throw new BpulseError('링크는 http 로 시작하는 주소로 적어 주세요', 422);

    $pdo->prepare('INSERT INTO bpulse_build (period_id, user_id, kind, title, url, made_on, level, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$periodId, $userId, $kind, $title, $url, $made, $level, date('Y-m-d H:i:s')]);
    return (int)$pdo->lastInsertId();
}

function bpulse_build_delete(PDO $pdo, int $periodId, int $userId, int $id): void {
    $st = $pdo->prepare('DELETE FROM bpulse_build WHERE id = ? AND period_id = ? AND user_id = ?');
    $st->execute([$id, $periodId, $userId]);
    if (!$st->rowCount()) throw new BpulseError('없는 기록입니다', 404);
    $pdo->prepare('DELETE FROM bpulse_build_source WHERE build_id = ?')->execute([$id]);   // 후보로 되돌아간다
}

/** 등록한 실적의 활용 수준을 한꺼번에 바꾼다. level 이 null 이면 등록을 취소한다. @param array $in {builds: [번호], level: 1|2|3|null} */
function bpulse_builds_change(PDO $pdo, int $periodId, array $in): void {
    $ids = $in['builds'] ?? null;
    $level = $in['level'] ?? null;
    if (!is_array($ids) || !$ids || array_filter($ids, static fn ($i) => !is_int($i))) throw new BpulseError('실적을 먼저 골라 주세요', 422);
    if (!array_key_exists('level', $in) || ($level !== null && (!is_int($level) || !isset(BPULSE_BUILD_LEVELS[$level])))) throw new BpulseError('활용 수준을 골라 주세요', 422);
    $pdo->beginTransaction();
    try {
        foreach (array_unique($ids) as $id) {
            $row = bpulse_rows($pdo, 'SELECT user_id FROM bpulse_build WHERE id = ? AND period_id = ?', [$id, $periodId])[0] ?? null;
            if (!$row) throw new BpulseError('없는 실적이 있습니다. 화면을 새로 고쳐 주세요', 404);
            if ($level === null) bpulse_build_delete($pdo, $periodId, (int)$row['user_id'], $id);
            else $pdo->prepare('UPDATE bpulse_build SET level = ? WHERE id = ?')->execute([$level, $id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function bpulse_from_builds(PDO $pdo, array $period, array $users, array $want): array {
    $events = [];
    foreach (bpulse_rows($pdo, 'SELECT * FROM bpulse_build WHERE period_id = ? ORDER BY made_on, id', [$period['id']]) as $r) {
        $title = (BPULSE_BUILD_KINDS[$r['kind']] ?? '') . " — {$r['title']} (" . BPULSE_BUILD_LEVELS[(int)$r['level']] . ')';
        $events[] = [(int)$r['user_id'], 'AX6', bpulse_event($r['made_on'], $title, (int)$r['level'], $r['url']) + ['build_id' => (int)$r['id'], 'level' => (int)$r['level']]];
    }
    return ['events' => $events];
}
