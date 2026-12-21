<?php
/**
 * ClusterAgent — 시도의 실시간 출력 이어 받기(JSON).
 */

require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib/repo.php';
require_once __DIR__ . '/lib/files.php';
require_once __DIR__ . '/lib/pages.php';

bcl_require_login();
// 세션 잠금을 쥐고 있으면 같은 사용자의 다른 화면이 이 요청을 기다린다
session_write_close();

$live = bcl_page_live(bcl_db(), (int)($_GET['attempt'] ?? 0), (int)($_GET['from'] ?? 0));

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if ($live === null) http_response_code(404);
echo json_encode($live ?? ['error' => '시도를 찾을 수 없습니다'], JSON_UNESCAPED_UNICODE);
