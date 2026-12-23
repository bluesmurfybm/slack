<?php
/**
 * 유지보수 재계약 보드 API (임시) — 지정 계정만(renew_lib.php sitehub_can_renew), 그 외 403.
 *   GET  ?board=1                         → 사이트별 재계약 진행
 *   GET  ?file=<id>                       → 올린 파일 내려받기
 *   GET  ?qfile=<견적 id>&kind=quote|contract → SiteQuote 가 만든 견적서·계약서 내려받기
 *   POST {action:save, site_id, contract_id, quote_made?, quote_sent?, contract_sent?, signed?, note?}  (날짜 YYYY-MM-DD, 빈값=지움)
 *   POST multipart {action:upload, site_id, contract_id, kind:quote|contract, file}
 *   POST {action:file_delete, id}
 */
require_once __DIR__ . '/renew_lib.php';

function renew_out(array $o, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$me = current_portal_user();
if (!$me) renew_out(['ok' => false, 'error' => '로그인이 필요합니다'], 401);
if (!sitehub_can_renew($me)) renew_out(['ok' => false, 'error' => '재계약 보드는 지정된 계정만 볼 수 있습니다'], 403);
sitehub_session_release();

try {
    $pdo = sitehub_db();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (isset($_GET['file'])) {
            $f = sitehub_renew_file($pdo, (int)$_GET['file']);
            sitehub_renew_send(sitehub_renew_dir() . '/' . basename($f['stored']), $f['name']);
        }
        if (isset($_GET['qfile'])) {
            [$path, $name] = sitehub_renew_quote_file($pdo, (int)$_GET['qfile'], (string)($_GET['kind'] ?? ''));
            sitehub_renew_send($path, $name);
        }
        renew_out(['ok' => true] + sitehub_renew_board($pdo));
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') renew_out(['ok' => false, 'error' => '지원하지 않는 요청입니다'], 405);
    // 다른 사이트에서 보낸 요청은 받지 않는다
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''))) {
        renew_out(['ok' => false, 'error' => '허용되지 않는 요청입니다'], 403);
    }
    if (($_POST['action'] ?? '') === 'upload') {
        sitehub_renew_upload($pdo, $me, $_POST, $_FILES['file'] ?? []);
    } else {
        $in = json_decode(file_get_contents('php://input'), true);
        if (!is_array($in)) renew_out(['ok' => false, 'error' => '요청을 읽지 못했습니다'], 400);
        switch ((string)($in['action'] ?? '')) {
            case 'save':        sitehub_renew_save($pdo, $me, $in); break;
            case 'file_delete': sitehub_renew_file_delete($pdo, (int)($in['id'] ?? 0)); break;
            default: renew_out(['ok' => false, 'error' => '알 수 없는 요청입니다'], 400);
        }
    }
    renew_out(['ok' => true] + sitehub_renew_board($pdo));
} catch (PDOException $e) {
    error_log('[sitehub renew] ' . $e->getMessage());
    renew_out(['ok' => false, 'error' => 'DB 오류가 났습니다'], 500);
} catch (Exception $e) {
    renew_out(['ok' => false, 'error' => $e->getMessage()], 400);
}
