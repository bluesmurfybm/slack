<?php
/**
 * 봇 계정과 그 묶음 권한.
 *
 *   GET   봇 계정 + 묶음 목록                         관리자
 *   POST  { action: create }                          관리자
 *         { action: scopes, scopes: [...], confirm }  관리자
 */
require_once __DIR__ . '/../core/board.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$u = require_session_login();
$method = $_SERVER['REQUEST_METHOD'];

try {
    board_require_admin($u);

    if ($method === 'GET') {
        echo json_encode(portal_bot_admin_view(portal_db()), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($method === 'POST') {
        // 다른 사이트의 폼은 JSON 본문을 사전 요청 없이 보낼 수 없다. SameSite 세션 쿠키와 함께 CSRF 를 막는다
        if (!portal_request_is_json($_SERVER)) {
            throw new BoardError('JSON 으로 보내야 합니다', 415);
        }
        $body = json_decode(file_get_contents('php://input'), true);
        echo json_encode(portal_bot_admin_post(portal_db(), is_array($body) ? $body : [], $u['email'], time()), JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(405);
    echo json_encode(['error' => 'method not allowed'], JSON_UNESCAPED_UNICODE);

} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (BoardError $e) {
    http_response_code($e->getCode());
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[bot] ' . basename(__FILE__) . ': ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => '처리 중 오류가 났습니다'], JSON_UNESCAPED_UNICODE);
}
