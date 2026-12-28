<?php
/**
 * SiteQuote — 견적 목록. 신규 견적(홈페이지 수신·직접 등록, AI 초안)과 유지보수 견적(SiteHub 직전 계약)을 두 탭으로 나눠 본다.
 * 스타일 뼈대는 sitehub(dti) 의 style.css 를 그대로 불러 쓰고 이 모듈 것만 styles/style.css 에 더한다.
 */
require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/../core/worksystems.php';
$me = bq_require_login();
sitehub_session_release();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
$h = 'sitehub_h';
?>
<!DOCTYPE html>
<html lang="ko">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>SiteQuote (초안)</title>
  <link rel="icon" type="image/svg+xml" href="../styles/favicons/sitequote.svg">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">
  <link rel="stylesheet" href="../styles/topbar.css">
  <link rel="stylesheet" href="../sitehub/<?= sitehub_asset('styles/style.css') ?>">
  <link rel="stylesheet" href="<?= bq_asset('styles/style.css') ?>">
</head>

<body data-page="sitequote">
  <div class="topbar">
    <div class="topbar-in">
      <a class="logo" href="../index.php" style="text-decoration:none"><b>blue</b><span class="dash">-</span>iWorks</a>
      <div class="top-right">
        <?= work_systems_bell('../', 'sitequote') ?>
        <div class="user-menu" id="hdrUserMenu">
          <div class="user-chip" onclick="toggleUserMenu(event)" title="메뉴">
            <span class="avatar" style="background:<?= $h(user_color($me)) ?>"><?= $h(mb_substr($me['name'], 0, 1)) ?></span>
            <span class="nm"><?= $h($me['name']) ?></span>
            <span class="user-caret">▾</span>
          </div>
          <div class="dd-menu" id="hdrUserDd">
            <a href="../index.php?view=profile">👤 마이페이지</a>
            <div class="dd-sep"></div>
            <?= work_systems_menu('../', 'sitequote') ?>
            <div class="dd-sep"></div>
            <a href="../api/logout.php">🚪 로그아웃</a>
          </div>
        </div>
      </div>
    </div>
  </div>
  <script>
    function toggleUserMenu(e) { if (e) e.stopPropagation(); document.getElementById("hdrUserMenu").classList.toggle("open"); }
    document.addEventListener("click", function (e) {
      var um = document.getElementById("hdrUserMenu");
      if (um && !um.contains(e.target)) um.classList.remove("open");
    });
  </script>
  <header class="site">
    <div class="site-inner">
      <div class="brand">
        <span class="eyebrow">BlueLab</span>
        <h1>SiteQuote (초안)</h1>
        <p class="lede">신규 견적은 AI 초안으로, 유지보수 견적은 직전 계약과 이전 견적서로 만듭니다</p>
      </div>
      <div class="site-act">
        <button class="btn-new" type="button" id="btnMake" onclick="makeQuote()">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
          <span id="btnMakeLabel">신규 견적</span>
        </button>
      </div>
    </div>
  </header>

  <main class="wrap">
    <div class="bq-inbound-note" id="inboundNote" hidden>
      홈페이지 문의 수신이 꺼져 있습니다 — <code>config.local.php</code> 에 <code>siteblog_api_secret</code> 을 넣으면 켜집니다 (sitequote/README.md).
    </div>
    <div class="bq-tabs" role="tablist" aria-label="견적 종류" id="tabs">
      <button type="button" role="tab" data-tab="new" onclick="setTab('new')" title="진행 중인 견적 수">신규 견적 <b></b></button>
      <button type="button" role="tab" data-tab="renew" onclick="setTab('renew')" title="진행 중인 견적 수">유지보수 견적 <b></b></button>
    </div>
    <p class="bq-tabnote" id="tabNote"></p>
    <div class="bq-due" id="renewDue" hidden></div>
    <div class="toolbar">
      <div class="search">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
          <circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>
        <input id="q" type="text" autocomplete="off" aria-label="견적 검색" placeholder="업체 · 건명 · 견적번호 · 담당자를 입력하세요">
        <button type="button" class="sh-qclear" data-clear title="검색어 지우기" aria-label="검색어 지우기">×</button>
      </div>
      <div class="bq-chips" id="chips" aria-label="상태로 거르기"></div>
    </div>

    <div class="ledger-head">
      <span class="title" id="listTitle">견적</span>
      <span class="count" id="count"></span>
    </div>
    <div class="bq-table-wrap">
      <table class="bq-table">
        <thead id="thead"></thead>
        <tbody id="rows"><tr><td colspan="9" class="bq-empty">불러오는 중…</td></tr></tbody>
      </table>
    </div>
  </main>

  <div class="overlay" id="overlay" onclick="if(isBackdropClick(event))closeSheet()">
    <div class="sheet" id="sheet"></div>
  </div>
  <div class="overlay" id="askOverlay" onclick="if(isBackdropClick(event))closeAsk(false)">
    <div class="cdialog">
      <h3 id="askTitle"></h3>
      <p id="askText"></p>
      <div class="row-btn">
        <button class="btn-ghost" type="button" onclick="closeAsk(false)">취소</button>
        <button class="btn-submit" type="button" id="askOk" onclick="closeAsk(true)">확인</button>
      </div>
    </div>
  </div>
  <div class="toast" id="toast"></div>

  <script>
    const BQ = {
      types: <?= json_encode(BQ_TYPES, JSON_UNESCAPED_UNICODE) ?>,
      statuses: <?= json_encode(BQ_STATUSES, JSON_UNESCAPED_UNICODE) ?>,
      contractStates: <?= json_encode(BQ_CONTRACT_STATES, JSON_UNESCAPED_UNICODE) ?>,
      me: <?= json_encode(['name' => $me['name'], 'email' => strtolower($me['email'])], JSON_UNESCAPED_UNICODE) ?>,
    };
  </script>
  <script src="../sitehub/<?= sitehub_asset('static/backdrop.js') ?>"></script>
  <script src="../sitehub/<?= sitehub_asset('static/search.js') ?>"></script>
  <script src="<?= bq_asset('static/app.js') ?>"></script>
</body>

</html>
