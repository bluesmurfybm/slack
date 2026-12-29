<?php
/** WorkHub 담당자(슬랙 ID) ↔ 포털 계정. 이름이 같으면 추천만 하고, 대표가 저장해야 쓰인다. */

function bpulse_slack_people(PDO $pdo): array {
    $saved = [];
    $main = bpulse_alias_map($pdo);
    foreach (bpulse_rows($pdo, "SELECT slack_id, user_id FROM bpulse_slack_map") as $r) {
        $saved[$r['slack_id']] = $r['user_id'] === null ? null : $main[$r['user_id']] ?? (int)$r['user_id'];
    }
    $byName = [];
    foreach (bpulse_candidates($pdo) as $u) $byName[$u['name']][] = (int)$u['id'];

    try {
        $rows = bpulse_rows($pdo, "SELECT asg_id, asg, COUNT(*) AS n FROM requests WHERE asg_id IS NOT NULL AND asg_id <> '' GROUP BY asg_id, asg");
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02' && !str_contains($e->getMessage(), 'no such table')) throw $e;
        return [];
    }
    $people = [];
    foreach ($rows as $r) {
        $ids = array_map('trim', explode(',', $r['asg_id']));
        $names = array_map('trim', explode(',', (string)$r['asg']));
        foreach ($ids as $k => $id) {
            if ($id === '') continue;
            $people[$id] ??= ['slack_id' => $id, 'name' => '', 'tickets' => 0];
            $people[$id]['tickets'] += (int)$r['n'];
            if ($people[$id]['name'] === '' && count($ids) === count($names)) $people[$id]['name'] = $names[$k];
        }
    }
    foreach ($people as $id => &$p) {
        $same = $byName[$p['name']] ?? [];
        $p['saved'] = array_key_exists($id, $saved);
        $p['user_id'] = $saved[$id] ?? null;
        $p['suggest'] = count($same) === 1 ? $same[0] : null;   // 동명이인이면 추천하지 않는다
    }
    unset($p);
    usort($people, static fn ($a, $b) => [$b['tickets'], $a['name']] <=> [$a['tickets'], $b['name']]);
    return $people;
}

/** @param mixed $map 슬랙 ID → portal_users.id. null 은 구성원이 아닌 담당자다 */
function bpulse_slack_save(PDO $pdo, mixed $map): void {
    if (!is_array($map) || !$map) throw new BpulseError('저장할 연결이 없습니다', 422);
    $known = array_map('intval', array_column(bpulse_candidates($pdo), 'id'));
    foreach ($map as $sid => $uid) {
        if (!preg_match('/^[A-Za-z0-9]{1,32}$/', (string)$sid)) throw new BpulseError('슬랙 ID 가 올바르지 않습니다', 422);
        if ($uid !== null && !in_array($uid, $known, true)) throw new BpulseError('포털 계정에 없는 사람이 있습니다', 422);
    }
    $pdo->beginTransaction();
    try {
        $del = $pdo->prepare("DELETE FROM bpulse_slack_map WHERE slack_id = ?");
        $ins = $pdo->prepare("INSERT INTO bpulse_slack_map (slack_id, user_id) VALUES (?, ?)");
        foreach ($map as $sid => $uid) {
            $del->execute([(string)$sid]);
            $ins->execute([(string)$sid, $uid]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
