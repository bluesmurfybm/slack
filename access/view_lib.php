<?php
/**
 * 최근 본 학교 기록.
 * school_access_view 에는 FK 를 걸지 않는다. schools_import.php 가 schools 를 TRUNCATE 하기 때문이다.
 */

/**
 * school_access_view 테이블이 없으면 만든다.
 * @param PDO $pdo
 * @return void
 */
function access_view_ensure($pdo) {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `school_access_view` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `school_id` INT UNSIGNED NOT NULL COMMENT 'schools.id (마스터)',
            `last_viewed_at` DATETIME NOT NULL COMMENT '마지막으로 본 시각',
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_user_school` (`user_id`, `school_id`),
            KEY `ix_user_last` (`user_id`, `last_viewed_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

/**
 * 학교를 본 시각을 남긴다.
 * @param PDO $pdo
 * @param int $uid portal_users.id
 * @param int $schoolId schools.id
 * @return void
 */
function access_view_touch($pdo, $uid, $schoolId) {
    if ($uid <= 0 || $schoolId <= 0) return;
    $pdo->prepare("INSERT INTO school_access_view (user_id, school_id, last_viewed_at)
                   SELECT ?, s.id, NOW() FROM schools s WHERE s.id = ?
                   ON DUPLICATE KEY UPDATE last_viewed_at = NOW()")
        ->execute([$uid, $schoolId]);
}

/**
 * 삭제 요청의 school_id 를 읽는다.
 * @param array<string, mixed> $in 요청 본문
 * @return int 지울 schools.id. 0 이면 전체
 * @throws InvalidArgumentException school_id 가 양의 정수가 아닐 때
 */
function access_view_clear_school_id($in) {
    if (!array_key_exists('school_id', $in)) return 0;
    $v = $in['school_id'];
    if (is_int($v) && $v > 0) return $v;
    if (is_string($v) && preg_match('/^[1-9][0-9]{0,9}\z/', $v)) return (int)$v;
    throw new InvalidArgumentException('school_id 가 올바르지 않습니다');
}

/**
 * 최근 본 학교를 최신순으로 돌려준다.
 * @param PDO $pdo
 * @param int $uid portal_users.id
 * @param int $limit 최대 건수
 * @return array{school_id: int, name: string, ver: string, active: int, last_viewed_at: string}[]
 */
function access_view_list($pdo, $uid, $limit) {
    if ($uid <= 0 || $limit <= 0) return [];
    $st = $pdo->prepare("SELECT s.id AS school_id, s.name, s.ver, s.active, v.last_viewed_at
                         FROM school_access_view v
                         JOIN schools s ON s.id = v.school_id
                         WHERE v.user_id = ?
                         ORDER BY v.last_viewed_at DESC, v.id DESC
                         LIMIT " . (int)$limit);
    $st->execute([$uid]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['school_id'] = (int)$r['school_id'];
        $r['active'] = (int)$r['active'];
    }
    unset($r);
    return $rows;
}

/**
 * 최근 본 학교 기록을 지운다.
 * @param PDO $pdo
 * @param int $uid portal_users.id
 * @param int $schoolId schools.id. 0 이면 전체
 * @return void
 */
function access_view_clear($pdo, $uid, $schoolId) {
    if ($uid <= 0 || $schoolId < 0) return;
    if ($schoolId > 0) {
        $pdo->prepare("DELETE FROM school_access_view WHERE user_id = ? AND school_id = ?")->execute([$uid, $schoolId]);
        return;
    }
    $pdo->prepare("DELETE FROM school_access_view WHERE user_id = ?")->execute([$uid]);
}
