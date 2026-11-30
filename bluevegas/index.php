<?php
/**
 * BlueVegas — 사다리·돌림판·카드 뽑기로 간식·선물을 나누거나 내기를 한다.
 * 화면은 이 한 장이고, 데이터는 api.php 가 준다. 포털 로그인 없이 들어오면 포털 로그인 화면으로 보낸다.
 *
 *   index.php          판 목록
 *   index.php?g=<id>   그 판을 바로 연다(알림에서 넘어오는 주소)
 */
require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/../core/worksystems.php';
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
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+KR:wght@400;500;600;700&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">
<link rel="stylesheet" href="../styles/topbar.css">
<link rel="stylesheet" href="styles/play.css?v=<?= $v('styles/play.css') ?>">
</head>
<body>
<div class="topbar">
  <div class="topbar-in">
    <a class="logo" href="../index.php" style="text-decoration:none"><b>blue</b><span class="dash">-</span>iWorks</a>
    <div class="top-right">
      <?= work_systems_bell('../', BV_MODULE_KEY) ?>
      <div class="user-menu" id="hdrUserMenu">
        <div class="user-chip" id="hdrChip" title="메뉴">
          <span class="avatar" style="background:<?= htmlspecialchars(user_color($u)) ?>"><?= htmlspecialchars(mb_substr($u['name'], 0, 1)) ?></span>
          <span class="nm"><?= htmlspecialchars($u['name']) ?></span>
          <span class="user-caret">▾</span>
        </div>
        <div class="dd-menu">
          <a href="../index.php?view=profile">👤 마이페이지</a>
          <div class="dd-sep"></div>
          <?= work_systems_menu('../', BV_MODULE_KEY) ?>
          <div class="dd-sep"></div>
          <a href="../api/logout.php">🚪 로그아웃</a>
        </div>
      </div>
    </div>
  </div>
</div>

<header class="bv">
  <h1>BlueVegas <small>사다리 · 돌림판 · 뽑기 놀이</small></h1>
  <span class="hspace"></span>
  <button class="btn primary" id="btnNew">＋ 새 판 만들기</button>
</header>

<main id="main">
  <!-- ① 목록·통계 -->
  <section id="viewList">
    <div class="bar">
      <div class="seg" role="tablist" aria-label="화면 전환">
        <button role="tab" data-tab="list" aria-selected="true">판 목록</button>
        <button role="tab" data-tab="stats" aria-selected="false">통계</button>
      </div>
      <div class="chips" id="filterChips" aria-label="판 걸러 보기">
        <button class="chip on" data-filter="all">전체</button>
        <button class="chip" data-filter="ready">대기</button>
        <button class="chip" data-filter="done">끝남</button>
        <button class="chip" data-filter="mine">내가 낀 판</button>
      </div>
      <span class="hspace"></span>
      <select class="btn" id="yearSel" aria-label="통계 연도" hidden></select>
    </div>
    <div id="listPane"><div class="grid" id="gameGrid"></div></div>
    <div id="statsPane" hidden></div>
  </section>

  <!-- ② 판 하나 -->
  <section id="viewGame" hidden>
    <div class="ghead">
      <button class="btn ghost" id="btnBack">← 목록</button>
      <h2 id="gTitle"></h2>
      <span class="hspace"></span>
      <div class="gactions" id="gActions"></div>
    </div>
    <div class="ginfo" id="gInfo"></div>
    <div class="panel stagepanel">
      <div class="stagebar" id="stageBar"></div>
      <div class="stage" id="stage"></div>
    </div>
    <div class="panel" id="resultBox"></div>
  </section>
</main>

<!-- 판 만들기·고치기 -->
<dialog id="formDlg" aria-labelledby="formTitle">
  <form method="dialog" id="form" autocomplete="off" onsubmit="return false">
    <div class="dh"><h2 id="formTitle">새 판 만들기</h2><button type="button" class="x" id="formX" aria-label="닫기">×</button></div>
    <div class="db">
      <label class="f"><span class="req">판 이름</span><input id="fTitle" maxlength="80" placeholder="예: 금요일 간식 사다리"></label>

      <div class="f"><span>놀이</span>
        <div class="seg pick wrap" id="fKind">
          <button type="button" data-v="ladder" title="가로줄을 타고 내려가 아래 상품에 닿는다">🪜 사다리</button>
          <button type="button" data-v="wheel" title="한 사람씩 판을 돌린다">🎡 돌림판</button>
          <button type="button" data-v="card" title="뒤집힌 카드를 한 장씩 고른다">🃏 카드 뽑기</button>
          <button type="button" data-v="race" title="모두 한꺼번에 달려 들어온 순서대로 좋은 것을 받는다">🏁 달리기 경주</button>
          <button type="button" data-v="plinko" title="구슬이 못에 튕기며 떨어져 아래 칸에 들어간다">🔮 구슬 떨어뜨리기</button>
          <button type="button" data-v="slot" title="레버를 당기면 그림판이 돌다가 멈춘다">🎰 슬롯머신</button>
          <button type="button" data-v="balloon" title="풍선을 하나씩 골라 터뜨린다">🎈 풍선 터뜨리기</button>
        </div>
      </div>
      <div class="frow">
        <div class="f"><span>구분</span>
          <div class="seg pick" id="fPurpose">
            <button type="button" data-v="gift" title="뽑힌 사람이 받는다 — 간식·선물">🎁 받기</button>
            <button type="button" data-v="pay" title="뽑힌 사람이 낸다 — 커피 내기·당번">💸 내기</button>
          </div>
        </div>
      </div>

      <fieldset>
        <legend>참가자 <b id="fPlayerCount">0명</b></legend>
        <div class="minirow">
          <button type="button" class="btn sm" id="fAll">전체 선택</button>
          <button type="button" class="btn sm" id="fNone">모두 해제</button>
          <span class="hint">이름을 눌러 넣고 뺍니다</span>
        </div>
        <div class="chips wrap" id="fMembers"></div>
        <div class="minirow">
          <input id="fGuest" maxlength="30" placeholder="포털에 없는 사람 이름 (쉼표로 여러 명)">
          <button type="button" class="btn sm" id="fGuestAdd">추가</button>
        </div>
        <div class="chips wrap" id="fGuests"></div>
      </fieldset>

      <fieldset>
        <legend>금액·꽝</legend>
        <div class="frow three">
          <label class="f"><span>전체금액</span><input id="fBudget" class="num" inputmode="numeric" placeholder="제한 없음"></label>
          <label class="f"><span>1인 상한액</span><input id="fCap" class="num" inputmode="numeric" placeholder="제한 없음"></label>
          <label class="f"><span id="fBlankLab">꽝 갯수</span><input id="fBlank" class="num" inputmode="numeric" value="0"></label>
        </div>
        <div class="splitbox">
          <span class="hint">전체금액을 당첨자 수만큼 나눠 아래 목록을 채웁니다.</span>
          <select id="fUnit" class="btn sm" aria-label="금액 단위">
            <option value="100">100원 단위</option><option value="500">500원 단위</option>
            <option value="1000" selected>1,000원 단위</option><option value="5000">5,000원 단위</option><option value="10000">10,000원 단위</option>
          </select>
          <button type="button" class="btn sm" id="fSplitRandom">🎲 무작위로 나누기</button>
          <button type="button" class="btn sm" id="fSplitEqual">똑같이 나누기</button>
        </div>
      </fieldset>

      <fieldset>
        <legend id="fPrizeLegend">상품</legend>
        <label class="ck"><input type="checkbox" id="fPriceOnly"> <span>가격으로만 표시 <span class="hint">(상품 이름 대신 금액만 보여 줍니다 — 사다리·돌림판·카드·결과 모두)</span></span></label>
        <div class="prows" id="fPrizes"></div>
        <div class="minirow">
          <button type="button" class="btn sm" id="fPrizeAdd">＋ 줄 추가</button>
          <button type="button" class="btn sm" id="fFit" title="참가자 수에서 상품 갯수를 뺀 만큼을 꽝으로 둡니다">남는 자리 꽝으로 채우기</button>
        </div>
        <div class="check" id="fCheck" role="status"></div>
      </fieldset>

      <label class="ck" id="fPickRow"><input type="checkbox" id="fPick"> <span>번호 고르기 <span class="hint">(사다리 위쪽에 이름 대신 번호를 두고, 추첨 전에 각자 번호를 고릅니다. 포털에 없는 사람 몫은 만든 사람이 골라 줍니다)</span></span></label>
      <label class="ck"><input type="checkbox" id="fHide"> <span>뽑힐 때까지 상품을 가린다 <span class="hint">(화면에 ? 로 보입니다)</span></span></label>
      <label class="f"><span>메모</span><input id="fMemo" maxlength="300" placeholder="예: 당첨자는 금요일 3시에 탕비실로"></label>
    </div>
    <div class="df">
      <span class="hint">추첨은 서버가 무작위로 하며, 한 번 하면 되돌릴 수 없습니다.</span>
      <button type="button" class="btn" id="formCancel">닫기</button>
      <button type="button" class="btn primary" id="formSave">저장</button>
    </div>
  </form>
</dialog>

<canvas id="confetti" aria-hidden="true"></canvas>
<div class="toast" id="toast" role="status"></div>

<script>window.BV_OPEN = <?= json_encode((string)($_GET['g'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<!-- 주소에 파일 수정 시각을 붙여, 고치고 배포하면 브라우저가 옛 사본 대신 새 파일을 받게 한다 -->
<script src="static/play.js?v=<?= $v('static/play.js') ?>"></script>
</body>
</html>
