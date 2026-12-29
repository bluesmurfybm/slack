<?php
/**
 * 같은 사람의 포털 계정 잇기. 메일을 새로 등록해 계정이 둘이 된 사람의 기록을 한 사람 것으로 센다.
 * 원천 기록은 고치지 않고 셀 때만 합치므로, 연결을 끊으면 그대로 돌아온다.
 */

/** @return array<int, int> 합친 계정 → 평가에 쓰는 계정(portal_users.id) */
function bpulse_alias_map(PDO $pdo): array {
    return array_map('intval', array_column(bpulse_rows($pdo, 'SELECT alias_id, user_id FROM bpulse_alias'), 'user_id', 'alias_id'));
}

/** 합친 계정으로 로그인해도 평가에 쓰는 계정과 같은 사람으로 본다. */
function bpulse_main_id(PDO $pdo, int $userId): int {
    return bpulse_alias_map($pdo)[$userId] ?? $userId;
}

function bpulse_aliases(PDO $pdo): array {
    return array_map(static fn ($r) => ['alias_id' => (int)$r['alias_id'], 'user_id' => (int)$r['user_id']] + $r,
        bpulse_rows($pdo, 'SELECT a.alias_id, a.user_id, u.name, u.email, o.name AS alias_name, o.email AS alias_email FROM bpulse_alias a
                             JOIN portal_users u ON u.id = a.user_id JOIN portal_users o ON o.id = a.alias_id ORDER BY u.name, u.id, o.id'));
}

/** @param array $in {user_id: 평가에 쓸 계정, alias_id: 합칠 계정} */
function bpulse_alias_add(PDO $pdo, array $in): void {
    $people = array_column(bpulse_candidates($pdo), null, 'id');   // 이미 합친 계정은 여기에 없다
    $main = $in['user_id'] ?? null;
    $alias = $in['alias_id'] ?? null;
    if (!is_int($main) || !is_int($alias) || !isset($people[$main], $people[$alias])) throw new BpulseError('두 계정을 모두 골라 주세요', 422);
    if ($main === $alias) throw new BpulseError('서로 다른 계정을 골라 주세요', 422);
    if (in_array($alias, bpulse_alias_map($pdo), true)) throw new BpulseError('합칠 계정에 이미 다른 계정이 연결되어 있습니다. 그 연결을 먼저 끊어 주세요', 409);
    if ($used = bpulse_alias_used($pdo, $people[$alias], $people[$main])) {
        throw new BpulseError("합칠 계정({$people[$alias]['email']})을 이미 쓰고 있습니다: " . implode(', ', $used)
            . '. 두 계정을 서로 바꿔 고르거나, 이 내용을 먼저 정리해 주세요', 409);
    }
    $pdo->prepare('INSERT INTO bpulse_alias (alias_id, user_id) VALUES (?, ?)')->execute([$alias, $main]);
}

/** 합치면 보이지 않게 될 내용. 남아 있으면 잇지 않는다. */
function bpulse_alias_used(PDO $pdo, array $alias, array $main): array {
    $id = (int)$alias['id'];
    $used = [];
    foreach (bpulse_rows($pdo, 'SELECT p.title FROM bpulse_member m JOIN bpulse_period p ON p.id = m.period_id WHERE m.user_id = ? ORDER BY p.id', [$id]) as $p) {
        $used[] = "'{$p['title']}' 평가 대상";
    }
    foreach (bpulse_rows($pdo, "SELECT p.title FROM bpulse_review_person x JOIN bpulse_period p ON p.id = x.period_id WHERE x.user_id = ? AND x.role = 'judge' ORDER BY p.id", [$id]) as $p) {
        $used[] = "'{$p['title']}' 평가위원";
    }
    if (bpulse_rows($pdo, 'SELECT 1 FROM bpulse_share s WHERE s.revoked_at IS NULL AND (s.subject_id = ?
                             OR EXISTS (SELECT 1 FROM bpulse_share_viewer v WHERE v.share_id = s.id AND v.user_id = ?)) LIMIT 1', [$id, $id])) $used[] = '공유 중인 결과';
    if (bpulse_rows($pdo, 'SELECT 1 FROM bpulse_leave WHERE user_id = ? LIMIT 1', [$id])) $used[] = '휴직 기간';
    if ($alias['joined_on'] !== null && $alias['joined_on'] !== $main['joined_on']) $used[] = '입사일';
    if ($alias['dept'] !== null && $alias['dept'] !== $main['dept']) $used[] = '부서';
    return $used;
}

function bpulse_alias_delete(PDO $pdo, int $aliasId): void {
    $st = $pdo->prepare('DELETE FROM bpulse_alias WHERE alias_id = ?');
    $st->execute([$aliasId]);
    if (!$st->rowCount()) throw new BpulseError('없는 연결입니다', 404);
}
