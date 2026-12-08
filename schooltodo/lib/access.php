<?php

require_once __DIR__ . '/../../core/bot.php';

/**
 * @param array $identity
 * @return int portal_users.id, 없으면 0
 */
function schooltodo_my_id($identity) {
    return (int)($identity['id'] ?? 0);
}

/**
 * @param PDO $pdo
 * @param array $identity
 * @param array $sheet schooltodo_sheets 행
 * @return bool
 */
function schooltodo_can_view($pdo, $identity, $sheet) {
    if ($sheet['visibility'] !== 'members') return true;
    if (!empty($identity['admin'])) return true;

    $userId = schooltodo_my_id($identity);
    if ($userId <= 0) return false;
    if ((int)$sheet['created_uid'] === $userId) return true;

    $st = $pdo->prepare("SELECT 1 FROM schooltodo_sheet_viewers WHERE sheet_id = ? AND user_id = ?");
    $st->execute([$sheet['id'], $userId]);
    return (bool)$st->fetchColumn();
}

/**
 * @param PDO $pdo
 * @param int $sheetId
 * @return array[] email, name 이름순
 */
function schooltodo_viewers($pdo, $sheetId) {
    $st = $pdo->prepare("SELECT u.email, u.name
                         FROM schooltodo_sheet_viewers v
                         JOIN portal_users u ON u.id = v.user_id
                         WHERE v.sheet_id = ?
                         ORDER BY u.name, u.email");
    $st->execute([$sheetId]);
    return array_map(fn($r) => ['email' => (string)$r['email'], 'name' => (string)$r['name']], $st->fetchAll());
}

/**
 * @param mixed $value
 * @return string
 */
function schooltodo_want_visibility($value) {
    if (!in_array($value, SCHOOLTODO_VISIBILITIES, true)) {
        throw new SchooltodoError('visibility 는 ' . implode(', ', SCHOOLTODO_VISIBILITIES) . ' 중 하나여야 합니다', 422);
    }
    return $value;
}

/**
 * @param PDO $pdo
 * @param mixed $value 이메일 목록
 * @return int[] portal_users.id, 중복 제거
 */
function schooltodo_want_viewers($pdo, $value) {
    if (!is_array($value) || !array_is_list($value)) throw new SchooltodoError('viewers 는 목록이어야 합니다', 422);
    if (!$value) return [];

    $emails = array_map(fn($email) => is_string($email) ? strtolower(trim($email)) : '', $value);
    $unique = array_values(array_unique($emails));
    $st = $pdo->prepare("SELECT email, id FROM portal_users WHERE email IN (" . implode(',', array_fill(0, count($unique), '?')) . ") ORDER BY id DESC");
    $st->execute($unique);
    $ids = [];
    foreach ($st->fetchAll() as $r) $ids[strtolower($r['email'])] = (int)$r['id'];

    foreach ($emails as $i => $email) {
        if ($email === '' || !isset($ids[$email])) throw new SchooltodoError("viewers[{$i}]: 없는 계정입니다", 422);
    }
    return array_values(array_unique(array_map(fn($email) => $ids[$email], $emails)));
}

/**
 * 명단 전체를 $userIds 로 바꾼다.
 * @param array $ctx
 * @param array $sheet schooltodo_sheets 행
 * @param int[] $userIds
 */
function schooltodo_viewers_save($ctx, $sheet, $userIds) {
    $pdo = $ctx['pdo'];
    $pdo->prepare("DELETE FROM schooltodo_sheet_viewers WHERE sheet_id = ?")->execute([$sheet['id']]);

    $insert = $pdo->prepare("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id, added_by, added_at) VALUES (?, ?, ?, ?)");
    foreach (array_unique($userIds) as $userId) {
        $insert->execute([$sheet['id'], $userId, (string)($ctx['identity']['name'] ?? ''), date('Y-m-d H:i:s')]);
    }
}

/**
 * 공개 범위에 맞춰 명단을 저장한다.
 * @param array $ctx
 * @param array $sheet schooltodo_sheets 행
 * @param string $visibility 저장한 뒤의 visibility
 * @param int[]|null $viewers 보낸 명단, 안 보냈으면 null
 */
function schooltodo_access_apply($ctx, $sheet, $visibility, $viewers) {
    if ($visibility === 'members') {
        $st = $ctx['pdo']->prepare("SELECT user_id FROM schooltodo_sheet_viewers WHERE sheet_id = ?");
        $st->execute([$sheet['id']]);
        $userIds = $viewers ?? array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $userIds[] = schooltodo_my_id($ctx['identity']);
        $userIds[] = (int)$sheet['created_uid'];
        schooltodo_viewers_save($ctx, $sheet, array_filter($userIds, fn($id) => $id > 0));
    } elseif ($viewers !== null) {
        schooltodo_viewers_save($ctx, $sheet, $viewers);
    }
}

/**
 * @param PDO $pdo
 * @param int $userId
 * @return int[] 즐겨찾기한 시트 id
 */
function schooltodo_favorite_ids($pdo, $userId) {
    $st = $pdo->prepare("SELECT sheet_id FROM schooltodo_favorites WHERE user_id = ?");
    $st->execute([$userId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * @param array $ctx
 * @param int $id
 * @param array $body ['favorite' => 켜면 true, 끄면 false]
 * @return array ['id' => 시트 id, 'favorite' => 즐겨찾기 여부]
 */
function schooltodo_favorite_set($ctx, $id, $body) {
    $pdo = $ctx['pdo'];
    $userId = schooltodo_my_id($ctx['identity']);
    if ($userId <= 0) throw new SchooltodoError('로그인이 필요합니다', 401);

    $sheet = schooltodo_sheet_find($ctx, $id);
    $favorite = $body['favorite'] ?? null;
    if (!is_bool($favorite)) throw new SchooltodoError('favorite 는 true/false 여야 합니다', 422);

    if ($favorite) {
        $pdo->prepare("INSERT IGNORE INTO schooltodo_favorites (user_id, sheet_id, created_at) VALUES (?, ?, ?)")
            ->execute([$userId, $sheet['id'], date('Y-m-d H:i:s')]);
    } else {
        $pdo->prepare("DELETE FROM schooltodo_favorites WHERE user_id = ? AND sheet_id = ?")->execute([$userId, $sheet['id']]);
    }
    return ['id' => (int)$sheet['id'], 'favorite' => $favorite];
}

/**
 * @param PDO $pdo
 * @return array[] email, name, bot 이름순
 */
function schooltodo_members($pdo) {
    $out = [];
    foreach ($pdo->query("SELECT email, name FROM portal_users WHERE email <> '' ORDER BY name, email") as $r) {
        $out[] = ['email' => (string)$r['email'], 'name' => (string)$r['name'], 'bot' => portal_bot_is_email($r['email'])];
    }
    return $out;
}
