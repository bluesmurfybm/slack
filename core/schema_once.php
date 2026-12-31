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
    $sig = md5(implode('', array_map('md5_file', $files)));
    $GLOBALS['schema_sig_files'][$sig] = $files;           // schema_mark_ready() 가 이 파일들의 수정 시각을 본다
    return $sig;
}

/**
 * 지금 돌고 있는 코드가 디스크의 이 파일들과 같은가.
 *  배포 직후 몇 초 동안은 opcache 가 옛 코드를 그대로 돌리고(revalidate_freq, 기본 2초), 상시 도는 감시 데몬은
 *  다시 켤 때까지 옛 코드다. 이때 디스크 내용으로 '준비 끝' 을 남기면 새 컬럼이 안 생긴 채 완료로 남는다.
 *  → 이 요청(데몬은 프로세스)이 시작하기 전에 이미 바뀌어 있던 파일일 때만 같다고 본다.
 */
function schema_code_is_current(array $files) {
    $margin = 1;
    if (ini_get('opcache.enable') && PHP_SAPI !== 'cli') {
        if (!ini_get('opcache.validate_timestamps')) return false;   // 언제 읽은 코드인지 알 수 없다 → 매번 준비를 돌린다(느리지만 안전)
        $margin += (int)ini_get('opcache.revalidate_freq');
    }
    clearstatcache();
    foreach ($files as $f) if ((int)filemtime($f) >= (int)$_SERVER['REQUEST_TIME'] - $margin) return false;
    return true;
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

/** 준비를 끝까지 마친 뒤에 부른다 — 중간에 실패하면 표시가 남지 않아 다음 요청이 다시 돈다.
 *  옛 코드로 돌았을 수 있으면 남기지 않는다(배포 뒤 몇 초간의 요청) — 다음 요청이 다시 돌고 그때 남긴다. */
function schema_mark_ready($pdo, $name, $sig) {
    if (!schema_code_is_current($GLOBALS['schema_sig_files'][$sig] ?? [])) return;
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
