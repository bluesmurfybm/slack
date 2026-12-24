<?php
/**
 * ClusterAgent — 실패한 작업 다시 시도(POST 전용).
 */
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/layout.php';
require_once BCL_PORTAL_ROOT . '/core/board.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib/repo.php';

$me = bcl_require_login();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

$job_key = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
if (!bcl_csrf_valid(is_string($_POST['_csrf'] ?? null) ? $_POST['_csrf'] : '')) {
    $error = '요청이 만료되었습니다. 새로고침 후 다시 시도하세요.';
} else {
    try {
        bcl_job_retry(bcl_db(), $job_key, $me['email'], board_is_admin($me['email']));
        header('Location: view.php?id=' . urlencode($job_key));
        exit;
    } catch (InvalidArgumentException) {
        $error = '다시 시도할 수 없습니다. 실패한 작업이 아니거나 권한이 없습니다.';
    }
}

http_response_code(400);
bcl_page_head($me, '다시 시도 · ClusterAgent');
?>
<div class="wrap narrow">
  <div class="banner bad" role="alert"><span><?= h($error) ?></span></div>
  <p><a href="view.php?id=<?= h(urlencode($job_key)) ?>">← 작업으로</a></p>
</div>
<?php
bcl_page_foot();
