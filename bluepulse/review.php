<?php
/** 평가위원 화면. 대표가 고른 위원에게만 열린다. 종합 점수나 다른 위원의 답변은 이 화면에 오지 않는다. */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../core/worksystems.php';

$me = bpulse_identity();
if (!$me) {
    header('Location: ../index.php');
    exit;
}
bpulse_migrate(portal_db());
if (!bpulse_review_mine(portal_db(), $me['id'])) {
    http_response_code(404);
    exit('Not Found');
}
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="ko">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex">
  <title>리더 평가</title>
  <?php require_once __DIR__ . '/../core/pwa.php'; echo pwa_head_tags('../'); ?>
  <link rel="stylesheet"
    href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">
  <link rel="stylesheet" href="../styles/topbar.css?v=<?= (int)@filemtime(__DIR__ . '/../styles/topbar.css') ?>">
  <link rel="stylesheet" href="<?= bpulse_asset('styles/style.css') ?>">
</head>

<body>
  <div class="topbar">
    <div class="topbar-in">
      <a class="logo" href="../" style="text-decoration:none"><b>blue</b><span class="dash">-</span>iWorks</a>
      <div class="top-right"><?= portal_user_menu('../', '') ?></div>
    </div>
  </div>

  <main class="wrap">
    <h1>리더 평가</h1>
    <p class="lock">평가위원으로 선정된 분만 볼 수 있습니다. 위원별 답변과 의견은 대표님만 봅니다.</p>
    <div id="rounds" class="chips"></div>
    <p id="due" class="hint"></p>
    <div id="targets" class="chips targets"></div>
    <form id="sheet" class="card" hidden></form>
    <p id="msg" role="status"></p>
  </main>

  <script src="<?= bpulse_asset('static/common.js') ?>"></script>
  <script src="<?= bpulse_asset('static/judge.js') ?>"></script>
</body>

</html>
