<?php
/**
 * 스키마 준비(CREATE TABLE·ALTER TABLE)를 요청마다가 아니라 "코드가 바뀐 뒤 한 번" 만 돌리기 위한 표시.
 *
 *  db()·portal_db() 는 접속할 때마다 DDL 을 수십 개씩 돌려 요청 하나에 50~100ms 씩 더 걸렸다.
 *  화면 하나가 요청을 열 개쯤 보내고 2초마다 상태를 물으므로 그대로 체감 속도가 됐다.
 *
 *  스키마를 적은 파일의 내용으로 표시를 만든다 — 버전 번호를 손으로 올릴 필요가 없다.
 *  컬럼을 더해 배포하면 표시가 달라져 다음 요청이 마이그레이션을 다시 돈다.
 *  표를 손으로 지웠다면: DELETE FROM sync_meta WHERE k LIKE 'schema:%'
 */

/** 스키마 파일들의 내용 표시 */
function schema_sig(array $files) {
    return md5(implode('', array_map('md5_file', $files)));
}

/** 이 표시로 이미 준비를 마쳤는가. sync_meta 가 아직 없는 새 DB 면 false */
function schema_is_ready($pdo, $name, $sig) {
    try {
        $st = $pdo->prepare("SELECT v FROM sync_meta WHERE k = ?");
        $st->execute(['schema:' . $name]);
        return $st->fetchColumn() === $sig;
    } catch (PDOException $e) {
        return false;
    }
}

/** 준비를 끝까지 마친 뒤에 부른다 — 중간에 실패하면 표시가 남지 않아 다음 요청이 다시 돈다 */
function schema_mark_ready($pdo, $name, $sig) {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `sync_meta` (
            `k` VARCHAR(64)  NOT NULL,
            `v` TEXT         NULL,
            PRIMARY KEY (`k`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdo->prepare("INSERT INTO sync_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")
        ->execute(['schema:' . $name, $sig]);
}
