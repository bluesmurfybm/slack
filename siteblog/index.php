<?php
/**
 * SiteBlog — 블루소프트 홈페이지 블로그 글을 사진과 주제로 AI 초안을 만들고, 고쳐서 홈페이지에 등록한다.
 * 스타일 뼈대는 sitehub(dti) 의 style.css 를 그대로 불러 쓰고 이 모듈 것만 styles/style.css 에 더한다.
 */
require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/../core/worksystems.php';
$me = sb_require_login();
sitehub_session_release();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
$h = 'sitehub_h';
$noSecret = strlen((string)sb_local('siteblog_api_secret', '')) < 32;
?>
<!DOCTYPE html>
<html lang="ko">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>SiteBlog</title>
  <link rel="icon" type="image/svg+xml" href="../styles/favicons/siteblog.svg">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">
  <link rel="stylesheet" href="../styles/topbar.css">
  <link rel="stylesheet" href="../sitehub/<?= sitehub_asset('styles/style.css') ?>">
  <link rel="stylesheet" href="<?= sb_asset('styles/style.css') ?>">
</head>

<body data-page="siteblog">
  <div class="topbar">
    <div class="topbar-in">
      <a class="logo" href="../index.php" style="text-decoration:none"><b>blue</b><span class="dash">-</span>iWorks</a>
      <div class="top-right">
        <?= work_systems_bell('../', 'siteblog') ?>
        <div class="user-menu" id="hdrUserMenu">
          <div class="user-chip" onclick="toggleUserMenu(event)" title="메뉴">
            <span class="avatar" style="background:<?= $h(user_color($me)) ?>"><?= $h(mb_substr($me['name'], 0, 1)) ?></span>
            <span class="nm"><?= $h($me['name']) ?></span>
            <span class="user-caret">▾</span>
          </div>
          <div class="dd-menu" id="hdrUserDd">
            <a href="../index.php?view=profile">👤 마이페이지</a>
            <div class="dd-sep"></div>
            <?= work_systems_menu('../', 'siteblog') ?>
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
        <h1>SiteBlog</h1>
        <p class="lede">사진과 주제를 넣으면 기존 글의 말투와 모양으로 초안을 쓰고, 고쳐서 홈페이지 블로그에 등록합니다</p>
      </div>
      <div class="site-act">
        <button class="btn-new" type="button" onclick="openPost(0)">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
          <span>새 글</span>
        </button>
      </div>
    </div>
  </header>

  <main class="wrap">
    <?php if ($noSecret && sb_can_print($me)): $key = bin2hex(random_bytes(32)); ?>
    <div class="sb-setup">
      <b>홈페이지 연결이 아직 없습니다</b> — 아래 두 곳에 같은 비밀키를 넣고 새로 고침해 주세요. 이 키는 화면을 열 때마다 새로 만든 것이라 한 번에 양쪽에 붙여야 합니다.
      <p>① iworks 의 <code>config.local.php</code> 배열 안에</p>
      <pre>'siteblog_site_url'   => '<?= $h(SB_SITE_DEFAULT) ?>',   // 로컬 홈페이지로 시험할 때는 http://blue.pink
'siteblog_api_secret' => '<?= $key ?>',</pre>
      <p>② 홈페이지 루트에 새 파일 <code>config.blog_api.php</code></p>
      <pre>&lt;?php return ['secret' => '<?= $key ?>'];</pre>
    </div>
    <?php elseif ($noSecret): ?>
    <div class="sb-setup">홈페이지 연결이 아직 없습니다 — 관리 계정이 <code>config.local.php</code> 의 <code>siteblog_api_secret</code> 을 넣어야 초안과 등록을 쓸 수 있습니다.</div>
    <?php endif; ?>
    <div class="toolbar">
      <div class="search">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
          <circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>
        <input id="q" type="text" autocomplete="off" aria-label="글 검색" placeholder="제목 · 주제 · 만든 사람을 입력하세요">
        <button type="button" class="sh-qclear" data-clear title="검색어 지우기" aria-label="검색어 지우기">×</button>
      </div>
      <span class="sb-home" id="homeState" role="status"></span>
    </div>
    <div class="ledger-head"><span class="title">글</span><span class="count" id="count"></span></div>
    <div class="sb-list" id="rows"><p class="sb-empty">불러오는 중…</p></div>
  </main>

  <div class="overlay" id="overlay"><div class="sheet sb-full" id="sheet" role="dialog" aria-modal="true" aria-label="블로그 글"></div></div>
  <div class="overlay" id="editOverlay">
    <div class="cdialog sb-edit" role="dialog" aria-modal="true" aria-labelledby="edTitle">
      <h3 id="edTitle">사진 보정</h3>
      <p>사진 위를 끌어 남길 곳을 정합니다. 기울기는 격자에 수평선 · 기둥을 맞춥니다. 보정은 늘 원본에서 다시 만들어 여러 번 고쳐도 화질이 깎이지 않습니다.</p>
      <div class="sb-edit-stage"><canvas id="edCanvas" aria-label="보정 미리 보기"></canvas></div>
      <div class="sb-edit-tools">
        <button type="button" class="btn-mini" onclick="edRotate(-90)">↺ 왼쪽으로</button>
        <button type="button" class="btn-mini" onclick="edRotate(90)">↻ 오른쪽으로</button>
        <span class="sb-edit-gap"></span>
        <span class="fhint">자르기</span>
        <button type="button" class="btn-mini" onclick="edCrop(0)">전체</button>
        <button type="button" class="btn-mini" onclick="edCrop(4/3)">4:3</button>
        <button type="button" class="btn-mini" onclick="edCrop(16/9)">16:9</button>
        <button type="button" class="btn-mini" onclick="edCrop(1)">1:1</button>
        <button type="button" class="btn-mini" onclick="edCrop(3/4)">3:4</button>
      </div>
      <div class="sb-edit-sliders">
        <label>기울기 <input type="range" id="ed_t" min="-15" max="15" step="0.5" value="0"><output></output></label>
        <label>밝기 <input type="range" id="ed_b" min="50" max="150" value="100"><output></output></label>
        <label>대비 <input type="range" id="ed_c" min="50" max="150" value="100"><output></output></label>
        <label>채도 <input type="range" id="ed_s" min="0" max="200" value="100"><output></output></label>
      </div>
      <div class="row-btn">
        <button class="btn-ghost sb-edit-reset" type="button" onclick="edReset()">원본으로</button>
        <button class="btn-ghost" type="button" onclick="closeEdit()">취소</button>
        <button class="btn-submit" type="button" onclick="edApply()">적용</button>
      </div>
    </div>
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
  <div class="toast" id="toast" role="status"></div>

  <script src="../sitehub/<?= sitehub_asset('static/backdrop.js') ?>"></script>
  <script src="../sitehub/<?= sitehub_asset('static/search.js') ?>"></script>
  <script src="<?= sb_asset('static/app.js') ?>"></script>
</body>

</html>
