<?php
/**
 * 화면 머리·꼬리.
 */

/**
 * @param array $me 로그인 사용자
 * @param string $title 화면 제목
 */
function bcl_page_head($me, $title)
{
    ?><!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($title) ?> · blue-iWorks</title>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/bluecluster.svg">
<?php require_once BCL_PORTAL_ROOT . '/core/pwa.php'; echo pwa_head_tags('../'); ?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">
<link rel="stylesheet" href="../styles/topbar.css?v=<?= (int)@filemtime(BCL_PORTAL_ROOT . '/styles/topbar.css') ?>">
<link rel="stylesheet" href="assets/bluecluster.css?v=<?= bcl_asset_v('assets/bluecluster.css') ?>">
</head>
<body>
<div class="topbar">
  <div class="topbar-in">
    <a class="logo" href="../index.php" style="text-decoration:none"><b>blue</b><span class="dash">-</span>iWorks</a>
    <div class="top-right">
      <?= work_systems_bell('../', BCL_MODULE_KEY) ?>
      <?= portal_user_menu('../', BCL_MODULE_KEY) ?>
    </div>
  </div>
</div>
<?php
}

/**
 * 태스크 진행 막대.
 * @param array{total: int, succeeded: int, failed: int, running: int} $progress
 * @return string HTML
 */
function bcl_progress_html($progress)
{
    if (!$progress['total']) return '<span class="prog-none">나누기 전</span>';

    $parts = ['ok' => $progress['succeeded'], 'bad' => $progress['failed'], 'run' => $progress['running']];
    $title = "성공 {$progress['succeeded']} · 실패 {$progress['failed']} · 실행 중 {$progress['running']} · 전체 {$progress['total']}";
    $html = '<span class="prog" title="' . h($title) . '"><span class="prog-track">';
    foreach ($parts as $class => $n) {
        if ($n) $html .= '<i class="' . $class . '" style="width:' . round($n * 100 / $progress['total'], 2) . '%"></i>';
    }

    return $html . '</span><span class="prog-n">' . ($progress['succeeded'] + $progress['failed']) . '/' . $progress['total'] . '</span></span>';
}

function bcl_page_foot()
{
    ?>
<script src="assets/bluecluster.js?v=<?= bcl_asset_v('assets/bluecluster.js') ?>"></script>
</body>
</html>
<?php
}
