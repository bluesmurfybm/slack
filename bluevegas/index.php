<?php
/**
 * BlueVegas — 사다리·돌림판·뽑기 놀이로 간식·선물을 나누거나 내기를 한다.
 * 화면은 이 한 장이고, 데이터는 api.php 가 준다. 포털 로그인 없이 들어오면 포털 로그인 화면으로 보낸다.
 *
 *   index.php          판 목록
 *   index.php?g=<id>   그 판을 바로 연다(알림에서 넘어오는 주소)
 *
 * 화면 틀은 dti·learn·sitehub 와 같다 — 공통 상단바, 머리말(header.site), 오른쪽에서 밀려 나오는
 * 드로어(.drawer + .scrim), 확인창(.overlay > .cdialog), 토스트. 판 만들기도 팝업이 아니라 드로어다.
 */
require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/../core/worksystems.php';   // 끝에서 usermenu.php 도 싣는다
$u = bv_require_page_login();
if (isset($_GET['g'])) {
    require_once __DIR__ . '/lib/notify.php';
    bv_notice_seen((int)$u['id'], (string)$_GET['g']);
}
$csrf = bv_csrf_token();
header('Cache-Control: no-store');
$v = fn($f) => (int)@filemtime(__DIR__ . '/' . $f);
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="<?= htmlspecialchars($csrf) ?>">
<title>BlueVegas</title>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/bluevegas.svg">
<?php require_once __DIR__ . '/../core/pwa.php'; echo pwa_head_tags('../'); ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">
<link rel="stylesheet" href="../styles/topbar.css?v=<?= (int)@filemtime(__DIR__ . '/../styles/topbar.css') ?>">
<link rel="stylesheet" href="styles/play.css?v=<?= $v('styles/play.css') ?>">
</head>
<body data-page="bluevegas">
<div class="topbar">
  <div class="topbar-in">
    <a class="logo" href="../index.php" style="text-decoration:none"><b>blue</b><span class="dash">-</span>iWorks</a>
    <div class="top-right">
      <?= work_systems_bell('../', BV_MODULE_KEY) ?>
      <?= portal_user_menu('../', BV_MODULE_KEY) ?>
    </div>
  </div>
</div>

<header class="site">
  <div class="site-inner">
    <div class="brand">
      <span class="eyebrow">BlueFun</span>
      <h1>BlueVegas</h1>
      <p class="lede">사다리 · 돌림판 · 뽑기 놀이와 실시간 가위바위보 · OX 퀴즈 · 장애물 레이스 · 박 터트리기로 간식과 선물을 나누고 내기를 합니다. 혼자서도 할 수 있습니다</p>
    </div>
    <div class="site-act">
      <button class="btn-ghost snd-top" type="button" id="btnSound" data-sound title="효과음 켜기·끄기" aria-label="효과음 켜기·끄기">🔊</button>
      <button class="btn-new" type="button" id="btnNew">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 5v14M5 12h14"/></svg>
        새 판 만들기
      </button>
    </div>
  </div>
</header>

<main class="wrap" id="main">
  <!-- ① 목록·통계 -->
  <section id="viewList">
    <div class="hero" id="hero"></div>
    <div class="tabs" role="tablist" aria-label="화면 전환">
      <button role="tab" data-tab="list" aria-selected="true">판 목록</button>
      <button role="tab" data-tab="stats" aria-selected="false">통계</button>
    </div>
    <div class="toolbar">
      <div class="chips" id="filterChips" aria-label="판 걸러 보기">
        <button class="chip on" data-filter="all">전체</button>
        <button class="chip" data-filter="ready">대기</button>
        <button class="chip" data-filter="done">끝남</button>
        <button class="chip" data-filter="mine">내가 낀 판</button>
      </div>
      <span class="grow"></span>
      <div class="filters"><select id="yearSel" aria-label="통계 연도" hidden></select></div>
    </div>
    <div id="listPane"><div class="grid" id="gameGrid"></div></div>
    <div id="statsPane" hidden></div>
  </section>

  <!-- ② 판 하나 -->
  <section id="viewGame" hidden>
    <div class="ghead">
      <button class="btn-back" id="btnBack" type="button" title="판 목록으로 돌아갑니다">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>
        목록으로
      </button>
      <span class="grow"></span>
      <div class="gactions" id="gActions"></div>
    </div>
    <div class="gtitle">
      <span class="gthumb" id="gThumb"></span>
      <div class="gtitle-in">
        <h2 id="gTitle"></h2>
        <div class="ginfo" id="gInfo"></div>
      </div>
    </div>
    <div class="panel stagepanel">
      <div class="stagebar" id="stageBar"></div>
      <div class="stage" id="stage"></div>
    </div>
    <div class="panel" id="resultBox"></div>
  </section>
</main>

<!-- 판 만들기·고치기 — 오른쪽 드로어 -->
<div class="scrim" id="scrim"></div>
<aside class="drawer" id="drawer" aria-hidden="true" aria-labelledby="formTitle">
  <header>
    <div class="d-head">
      <div class="d-tags"><span class="badge b-brand" id="formKind">새 판</span></div>
      <h3 id="formTitle">새 판 만들기</h3>
    </div>
    <button type="button" class="x" id="formX" aria-label="닫기">×</button>
  </header>
  <div class="d-body" id="form">
    <div class="d-sec">
      <h4>어떤 놀이로 할까요</h4>
      <div class="kinds" id="fKind">
        <button type="button" data-v="ladder"><b>사다리</b><i>가로줄을 타고 내려갑니다</i></button>
        <button type="button" data-v="wheel"><b>돌림판</b><i>한 사람씩 판을 돌립니다</i></button>
        <button type="button" data-v="card"><b>카드 뽑기</b><i>뒤집힌 카드를 고릅니다</i></button>
        <button type="button" data-v="race"><b>달리기 경주</b><i>먼저 들어온 순서대로</i></button>
        <button type="button" data-v="plinko"><b>구슬 떨어뜨리기</b><i>못에 튕기며 칸에 들어갑니다</i></button>
        <button type="button" data-v="slot"><b>슬롯머신</b><i>레버를 당겨 멈춥니다</i></button>
        <button type="button" data-v="balloon"><b>풍선 터뜨리기</b><i>눌러서, 또는 다트를 던져 터뜨립니다</i></button>
        <button type="button" data-v="rps"><b>가위바위보 <em>실시간</em></b><i>각자 화면에서 직접 냅니다</i></button>
        <button type="button" data-v="ox"><b>OX 퀴즈 <em>실시간</em></b><i>상식 문제로 한 명이 남을 때까지</i></button>
        <button type="button" data-v="dash"><b>장애물 레이스 <em>실시간</em></b><i>방향키로 피하며 직접 달립니다</i></button>
        <button type="button" data-v="bak"><b>박 터트리기 <em>실시간</em></b><i>팀끼리 콩주머니를 던져 먼저 터트립니다</i></button>
      </div>
    </div>

    <!-- 실시간 놀이(가위바위보·OX·장애물 레이스·박 터트리기)에서만 보인다 — static/play.js 의 renderLiveOpts 가 채운다 -->
    <div class="d-sec" id="fLive" hidden></div>

    <div class="d-sec">
      <h4>기본</h4>
      <div class="field"><label for="fTitle">판 이름 <em>*</em></label><input type="text" id="fTitle" maxlength="80" placeholder="예: 금요일 간식 사다리"></div>
      <div class="field"><label>구분</label>
        <div class="seg" id="fPurpose">
          <button type="button" data-v="gift" title="뽑힌 사람이 받는다 — 간식·선물">🎁 받기</button>
          <button type="button" data-v="pay" title="뽑힌 사람이 낸다 — 커피 내기·당번">💸 내기</button>
        </div>
      </div>
    </div>

    <div class="d-sec">
      <h4>참가자 <b class="cnt" id="fPlayerCount">0명</b></h4>
      <div class="minirow">
        <button type="button" class="btn-mini" id="fAll">전체 선택</button>
        <button type="button" class="btn-mini" id="fNone">모두 해제</button>
        <button type="button" class="btn-mini" id="fSolo" title="나 혼자 하는 판 — 자리는 몇 개든 되고 그 가운데 하나를 받습니다">나 혼자</button>
        <span class="muted">이름을 눌러 넣고 뺍니다</span>
      </div>
      <div class="chips wrap" id="fMembers"></div>
      <div class="minirow">
        <input type="text" id="fGuest" maxlength="30" placeholder="포털에 없는 사람 이름 (쉼표로 여러 명)">
        <button type="button" class="btn-mini" id="fGuestAdd">추가</button>
      </div>
      <div class="chips wrap" id="fGuests"></div>
    </div>

    <div class="d-sec">
      <h4>금액 · 꽝</h4>
      <div class="triple3">
        <div class="field"><label for="fBudget">전체금액</label><input type="text" id="fBudget" class="num" inputmode="numeric" placeholder="제한 없음"></div>
        <div class="field"><label for="fCap">1인 상한액</label><input type="text" id="fCap" class="num" inputmode="numeric" placeholder="제한 없음"></div>
        <div class="field"><label for="fBlank" id="fBlankLab">꽝 갯수</label><input type="text" id="fBlank" class="num" inputmode="numeric" value="0"></div>
      </div>
      <div class="splitbox">
        <span class="muted">전체금액을 당첨자 수만큼 나눠 아래 목록을 채웁니다.</span>
        <select id="fUnit" aria-label="금액 단위">
          <option value="100">100원 단위</option><option value="500">500원 단위</option>
          <option value="1000" selected>1,000원 단위</option><option value="5000">5,000원 단위</option><option value="10000">10,000원 단위</option>
        </select>
        <button type="button" class="btn-mini" id="fSplitRandom">🎲 무작위로 나누기</button>
        <button type="button" class="btn-mini" id="fSplitEqual">똑같이 나누기</button>
      </div>
      <!-- 순위가 나오는 놀이에서만 보인다 — 1등부터 한 줄씩 상품 목록을 채운다(static/play.js 의 doRank) -->
      <div class="splitbox" id="fRankBox" hidden>
        <span class="muted">등수별 상품 — 1등부터 차례로 한 줄씩 채웁니다. 전체금액을 적어 두었으면 등수가 높을수록 많이 나누고, 나머지 사람은 꽝이 됩니다. 채운 뒤 이름(금·은·동 등)과 금액은 고칠 수 있습니다.</span>
        <label class="rankn">상을 줄 등수 <input type="text" id="fRankN" class="num" inputmode="numeric" maxlength="2" value="3" aria-label="상을 줄 등수"> 등까지</label>
        <button type="button" class="btn-mini" id="fRankFill">🥇 등수별로 채우기</button>
      </div>
    </div>

    <div class="d-sec">
      <h4 id="fPrizeLegend">상품</h4>
      <label class="ck"><input type="checkbox" id="fPriceOnly"> <span>가격으로만 표시 <span class="muted">— 상품 이름 대신 금액만 보여 줍니다</span></span></label>
      <div class="prows" id="fPrizes"></div>
      <div class="minirow">
        <button type="button" class="btn-mini" id="fPrizeAdd">＋ 줄 추가</button>
        <button type="button" class="btn-mini" id="fFit" title="참가자 수에서 상품 갯수를 뺀 만큼을 꽝으로 둡니다">남는 자리 꽝으로 채우기</button>
      </div>
      <div class="check" id="fCheck" role="status"></div>
    </div>

    <div class="d-sec">
      <h4>옵션</h4>
      <label class="ck" id="fPickRow"><input type="checkbox" id="fPick"> <span>번호 고르기 <span class="muted">— 사다리 위쪽에 이름 대신 번호를 두고, 추첨 전에 각자 번호를 고릅니다</span></span></label>
      <label class="ck"><input type="checkbox" id="fHide"> <span>뽑힐 때까지 상품을 가린다 <span class="muted">— 화면에 ? 로 보입니다</span></span></label>
      <div class="field"><label for="fMemo">메모</label><input type="text" id="fMemo" maxlength="300" placeholder="예: 당첨자는 금요일 3시에 탕비실로"></div>
    </div>
    <p class="note">추첨은 서버가 무작위로 하며, 한 번 하면 되돌릴 수 없습니다.</p>
  </div>
  <footer>
    <span class="grow"></span>
    <button type="button" class="btn-ghost" id="formCancel">닫기</button>
    <button type="button" class="btn-submit" id="formSave">저장</button>
  </footer>
</aside>

<!-- 확인창 -->
<div class="overlay" id="askOverlay">
  <div class="cdialog" role="alertdialog" aria-modal="true" aria-labelledby="askTitle">
    <h3 id="askTitle"></h3>
    <p id="askBody"></p>
    <div class="row-btn">
      <button type="button" class="btn-ghost" id="askNo">취소</button>
      <button type="button" class="btn-submit" id="askYes">확인</button>
    </div>
  </div>
</div>

<canvas id="confetti" aria-hidden="true"></canvas>
<div class="toast" id="toast" role="status"></div>

<script>window.BV_OPEN = <?= json_encode((string)($_GET['g'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<!-- 주소에 파일 수정 시각을 붙여, 고치고 배포하면 브라우저가 옛 사본 대신 새 파일을 받게 한다 -->
<script src="static/art.js?v=<?= $v('static/art.js') ?>"></script>
<script src="static/sfx.js?v=<?= $v('static/sfx.js') ?>"></script>
<script src="static/dash.js?v=<?= $v('static/dash.js') ?>"></script>
<script src="static/bak.js?v=<?= $v('static/bak.js') ?>"></script>
<script src="static/darts.js?v=<?= $v('static/darts.js') ?>"></script>
<script src="static/play.js?v=<?= $v('static/play.js') ?>"></script>
</body>
</html>
