<?php
/**
 * 로그인 여부를 서버에서 먼저 판단해 화면을 그린다.
 *  - 클라이언트에서 /api/me.php 를 fetch 해서 뒤늦게 전환하면, 이미 로그인된 사용자에게도
 *    로그인 화면이 한 번 번쩍였다가 대시보드로 바뀌는 깜빡임이 생긴다. 그걸 없애기 위해
 *    PHP가 세션을 먼저 확인하고 처음부터 올바른 화면 상태로 HTML을 내려준다.
 */
require_once __DIR__ . '/core/auth.php';
require_once __DIR__ . '/core/pwa.php';
// 로그인 상태에 따라 매번 다르게 그려지는 페이지라 브라우저/중간 캐시에 절대 남으면 안 됨.
// 캐시된 옛 버전이 남아 있으면 "저장 후 대시보드로 안 돌아간다"/"그리드가 가끔 안 보인다" 처럼
// 예전 코드가 실행되는 것처럼 보이는 현상이 생긴다.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

$__u = current_portal_user();
$__current = $__u ? [
    'name'        => $__u['name'],
    'email'       => $__u['email'],
    'has_token'   => !empty($__u['slack_token_enc']),
    'slack_email' => $__u['slack_email'] ?? null,
    'gmail_user'  => $__u['gmail_user'] ?? null,
    'has_gmail_pass' => !empty($__u['gmail_pass_enc']),
    'needs_setup' => needs_setup($__u),
    'color'       => user_color($__u),
] : null;
require_once __DIR__ . '/core/worksystems.php';
require_once __DIR__ . '/core/board.php';
// 공지·일정을 등록할 수 있는 사람인지 서버가 먼저 판정한다. 화면을 그린 뒤
// 자바스크립트가 버튼을 붙였다 떼면 한 번 번쩍인다.
$__isAdmin = $__u ? board_is_admin($__u['email']) : false;
// 사용자 메뉴의 '서버 일괄 배포 허용'·'포털 관리' 를 보일지는 core/usermenu.php 가 정한다(모든 모듈 공통).
// 화면에 적는 첨부 한계는 php.ini 를 반영한 실제 값이어야 한다.
// 20MB 라 적어 놓고 2MB 에서 막히면 "왜 안 되지" 가 된다.
$__uploadMax = board_max_upload_label();
// 날씨는 브라우저가 Open-Meteo 에서 직접 받는다. 서버는 좌표만 알려 준다.
$__weather = board_office_weather();
// 배경 설정은 서버가 먼저 내려 줘야 화면이 한 번 번쩍이지 않는다.
$__bgPref  = board_bg_pref($__u);
// 대시보드 타일도 상단바 드롭다운과 같은 목록(worksystems.php)을 쓴다 — 한쪽만 늘어나는 일이 없게.
// 예전에는 url 만 뽑아 넘겼는데, 정작 타일 일곱 개가 손으로 적혀 있어서 json 에
// 시스템을 더해도 드롭다운에만 생기고 타일은 안 생겼다. 목록을 통째로 넘겨
// 타일도 이 목록에서 그린다 — 이제 json 만 고치면 양쪽이 같이 늘어난다.
// 카드 순서는 사람마다 다르다. 끌어 놓은 순서가 있으면 그대로, 없으면 제목순.
$__systems = board_sort_tiles(work_systems(), $__u['tile_order'] ?? null);
// 카드가 열 개를 넘기면서 한 판에 늘어놓는 것만으로 찾기 어려워졌다. 관리자가
// 묶음을 만들어 나눠 담는다. 묶음과 소속은 전사 공통, 묶음 **안의** 순서는
// 위에서 정한 사람별 순서를 그대로 따른다.
// 묶음이 하나도 없으면 빈 배열이고, 화면은 지금까지처럼 한 판에 그린다.
//
// 카드를 묶음별로 **가르는 일은 화면이 한다.** 서버는 묶음 목록과 소속만
// 준다 — 순서의 원본을 $__systems 하나로 두기 위해서다. 서버에서 미리
// 갈라 보내면 '기본 순서로' 를 눌렀을 때 화면이 다시 가르는 규칙을 따로
// 가져야 하고, 그 둘이 어긋나면 새로고침해야 제자리를 찾는다.
$__tileGroups = $__u ? board_tile_groups() : [];
$__tileAssign = $__u ? board_tile_assignments() : [];
// 접어 둔 묶음도 사람마다 다르다.
$__collapsed = array_values(array_filter(array_map(
    'intval',
    explode(',', (string)($__u['tile_collapsed'] ?? ''))
)));
// 보기 방식과 즐겨찾기도 사람마다 다르다.
$__tileView = board_tile_view($__u);
$__tileFavs = board_tile_favs($__u, $__systems);
// 카드 배지(안 읽은 알림 수). 처음부터 그려야 숫자가 뒤늦게 튀어나오지 않는다.
// 어느 카드에 붙일지는 worksystems.json 의 "badge" — core/push.php::push_tile_badges.
require_once __DIR__ . '/core/push.php';
$__tileBadges = $__u ? push_tile_badges((int)$__u['id'], $__systems) : [];
// 배지 툴팁에 띄울 최근 제목 (2026-11-02) — 숫자만으로는 열어 볼지 판단이 안 선다.
$__tilePreviews = $__u ? push_tile_previews((int)$__u['id'], $__systems) : [];
// 모듈이 미로그인 사용자를 되돌려보낼 때 ?need_login=<key> 를 붙인다 — 왜 튕겼는지 알려줘야 한다.
$__notice = need_login_notice(isset($_GET['need_login']) ? (string)$_GET['need_login'] : null);
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>blue-iWorks</title>
<link rel="icon" href="styles/favicon.ico">
<?= pwa_head_tags('') ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">
<script src="https://cdn.jsdelivr.net/npm/marked@15/marked.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/dompurify@3/dist/purify.min.js"></script>
<link rel="stylesheet" href="styles/topbar.css?v=<?= (int)@filemtime(__DIR__ . '/styles/topbar.css') ?>">
<link rel="stylesheet" href="styles/default.css?v=<?= (int)@filemtime(__DIR__ . '/styles/default.css') ?>">
<link rel="stylesheet" href="styles/chatbot.css">
<link rel="stylesheet" href="styles/board.css?v=<?= (int)@filemtime(__DIR__ . '/styles/board.css') ?>">
<link rel="stylesheet" href="styles/wxfx.css">
</head>
<body data-bg="<?= htmlspecialchars($__bgPref, ENT_QUOTES, 'UTF-8') ?>">

<!-- 날씨에 따라 움직이는 배경. body 뒤(z-index:-1)라 글자 위로는 아무것도
     지나가지 않는다. 어느 층을 켤지는 body[data-wx] 가 정하고(styles/wxfx.css),
     껍데기는 늘 여기 있다 — 날씨가 바뀔 때 DOM 을 다시 만들지 않는다. -->
<div class="wx-fx" aria-hidden="true">
  <i class="s1"></i><i class="s2"></i><i class="s3"></i>
  <i class="r1"></i><i class="r2"></i><i class="d1"></i><i class="d2"></i>
  <i class="p1 band"></i><i class="p2 band"></i>
  <i class="c1 band"></i><i class="c2 band"></i><i class="c3 band"></i>
  <i class="f1 band"></i><i class="f2 band"></i>
  <i class="m1"></i><i class="st"></i><i class="st2"></i>
  <u class="sun"></u><u class="rays"></u><u class="moon"></u>
  <u class="fl"></u><u class="b1"></u><u class="b2"></u>
</div>

<!-- ================= LOGIN ================= -->
<section id="login" class="<?= $__current ? 'hidden' : '' ?>">
  <div class="login-x">X</div>
  <div class="login-card">
    <div class="logo"><b>blue</b><span class="dash">-</span>iWorks</div>
    <div class="login-tag">Bluesoft e<em>X</em>perience · 사내 업무 포털</div>
    <div class="fld">
      <label>이메일</label>
      <input id="lg-email" type="email" placeholder="name@bluesoft.co.kr" autocomplete="username">
    </div>
    <div class="fld">
      <label>비밀번호</label>
      <input id="lg-pw" type="password" placeholder="비밀번호" autocomplete="current-password"
        onkeydown="if(event.key==='Enter')doLogin()">
    </div>
    <div class="login-opts">
      <label><input id="lg-save-id" type="checkbox"> 아이디 저장</label>
      <label><input id="lg-remember" type="checkbox"> 자동 로그인</label>
    </div>
    <button class="btn-primary" onclick="doLogin()">로그인</button>
  </div>
</section>

<!-- ================= APP (dashboard + profile) ================= -->
<div id="app" class="<?= $__current ? '' : 'hidden' ?>">
  <div class="topbar">
    <div class="topbar-in">
      <div class="logo" style="cursor:pointer" onclick="showDash()"><b>blue</b><span class="dash">-</span>iWorks</div>
      <div class="top-right">
<?php if ($__current): ?>
        <!-- 대시보드 배경을 날씨에 맞출지 고르는 단추. 고른 값은 계정에 남는다. -->
        <button type="button" class="bg-btn" id="bgBtn" onclick="toggleBg()"
                title="대시보드 배경" aria-label="대시보드 배경 바꾸기"></button>
<?php endif; ?>
        <!-- 알림함. 안 읽은 수는 오른쪽 위 숫자.
             배경 단추와 달리 로그인 전에도 그려 둔다 — 로그인 직후(홈 화면 앱은 늘 이 경로) renderShell 이 보이게 한다. -->
        <button type="button" class="bg-btn nf-btn<?= $__current ? '' : ' hidden' ?>" id="nfBtn"
                onclick="showNotifs()" title="알림" aria-label="알림">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
          <span class="nf-badge hidden" id="nf-badge"></span>
        </button>
        <!-- 사용자 메뉴는 모든 모듈과 같은 것(core/usermenu.php). 여기서는 화면을 갈아 끼운다 — 아래 USER_MENU_ACTIONS -->
        <?= portal_user_menu('', '', ['portal' => true]) ?>
      </div>
    </div>
  </div>

  <!-- dashboard -->
  <div id="view-dash" class="wrap">
    <div class="hero">
      <h1 id="hero-hi">환영합니다</h1>
    </div>

    <!-- 알림판 — 타일보다 위. 공지와 다가오는 일정은 들어오자마자 봐야 하는 것들이다. -->
    <div class="board">
      <section class="panel">
        <div class="panel-head">
          <h2>Notice</h2>
          <span class="slide-nav no-more" id="nt-nav">
            <button type="button" data-dir="-1" title="이전 공지" aria-label="이전 공지"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 15 6-6 6 6"/></svg></button>
            <span class="pos" aria-live="off"></span>
            <button type="button" data-dir="1" title="다음 공지" aria-label="다음 공지"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>
          </span>
          <span class="sp"></span>
<?php if ($__isAdmin): ?>
          <button class="panel-act add" onclick="openNoticeDrawer(0)">+ 새 공지</button>
<?php endif; ?>
          <button class="panel-act" onclick="showNotices(1)">전체 보기 →</button>
        </div>
        <div class="panel-body">
          <div class="slide-win" id="board-notices">
            <div class="slide-track"><div class="panel-empty">불러오는 중…</div></div>
          </div>
        </div>
      </section>

      <section class="panel">
        <div class="panel-head">
          <h2>Schedule</h2>
          <span class="slide-nav no-more" id="ev-nav">
            <button type="button" data-dir="-1" title="이전 일정" aria-label="이전 일정"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 15 6-6 6 6"/></svg></button>
            <span class="pos" aria-live="off"></span>
            <button type="button" data-dir="1" title="다음 일정" aria-label="다음 일정"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>
          </span>
          <span class="sp"></span>
<?php if ($__isAdmin): ?>
          <button class="panel-act add" onclick="openEventModal(0)">+ 등록</button>
          <button class="panel-act" onclick="showManage('events')">관리</button>
<?php endif; ?>
        </div>
        <div class="panel-body" id="board-events">
          <div class="panel-empty">불러오는 중…</div>
        </div>
      </section>

      <!-- 날씨. 제목 줄 없이 그림과 숫자만 두어 위젯처럼 보이게 한다. -->
      <aside class="wx" id="wx" aria-label="사무실 날씨">
        <div class="wx-load">…</div>
      </aside>
    </div>

    <!-- 알림판과 타일은 하는 일이 다르다(읽는 곳 / 가는 곳). 구역 이름과
         가는 선 하나로 경계를 준다 — 색을 더 쓰면 화면이 시끄러워진다. -->
    <div class="sec sec--tiles">
      <h2>업무 시스템</h2>
      <span class="sec-hint">카드를 끌어 순서를 바꿀 수 있습니다</span>
      <div class="tile-tools">
        <label class="tile-find">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 11a7 7 0 1 0 14 0a7 7 0 1 0-14 0M20 20l-4-4"/></svg>
          <input type="search" id="tileFind" autocomplete="off" placeholder="이름이나 하는 일"
                 aria-label="업무 시스템 찾기" oninput="filterTiles()">
        </label>
        <button type="button" class="tile-reset" id="tileResetBtn" onclick="resetTileOrder()"
                data-tip="기본 순서로" aria-label="카드 순서를 기본 순서로 되돌리기"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5v5h5M4.6 10a8 8 0 1 1-.4 4.5"/></svg></button>
        <div class="tile-views" role="group" aria-label="보기 방식">
<?php foreach ([
    'card'  => ['카드', 'M5 4h5v6H5z M14 4h5v6h-5z M5 14h5v6H5z M14 14h5v6h-5z'],
    'mini'  => ['작은 카드', 'M3.5 6h7v4h-7z M13.5 6h7v4h-7z M3.5 14h7v4h-7z M13.5 14h7v4h-7z'],
    'icon'  => ['아이콘', 'M4 4h2v2h-2z M11 4h2v2h-2z M18 4h2v2h-2z M4 11h2v2h-2z M11 11h2v2h-2z M18 11h2v2h-2z M4 18h2v2h-2z M11 18h2v2h-2z M18 18h2v2h-2z'],
    'list'  => ['목록', 'M4 6h.01 M4 12h.01 M4 18h.01 M9 6h11 M9 12h11 M9 18h11'],
    'board' => ['묶음판', 'M4 5h4v14H4z M10 5h4v9h-4z M16 5h4v6h-4z'],
] as $__k => [$__label, $__path]): ?>
          <button type="button" data-view="<?= $__k ?>" onclick="setTileView('<?= $__k ?>')"
                  data-tip="<?= $__label ?>" aria-label="<?= $__label ?>"
                  aria-pressed="<?= $__k === $__tileView ? 'true' : 'false' ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="<?= $__path ?>"/></svg></button>
<?php endforeach; ?>
        </div>
      </div>
    </div>
    <div id="tiles"></div>
    <p class="tile-none" id="tileNone" role="status" hidden>찾는 말에 맞는 시스템이 없습니다. 다른 말로 찾아보세요.</p>
  </div>

  <!-- 공지 목록 -->
  <div id="view-notices" class="wrap hidden">
    <div class="page-head">
      <h1>공지사항</h1>
      <span style="flex:1"></span>
<?php if ($__isAdmin): ?>
      <button class="btn-sm" onclick="openNoticeDrawer(0)">+ 새 공지</button>
<?php endif; ?>
      <button class="btn-sm" onclick="showDash()">대시보드</button>
    </div>
    <div class="list-card" id="nl-list"></div>
    <div class="pager" id="nl-pager"></div>
  </div>

  <!-- 알림함 — 받은 알림. 원본은 portal_notification(core/push.php), API 는 api/notifications.php -->
  <div id="view-notifs" class="wrap hidden">
    <div class="page-head">
      <h1>알림</h1>
      <span class="nf-count" id="nf-count"></span>
      <span style="flex:1"></span>
      <label class="check"><input type="checkbox" id="nf-only-unread" onchange="showNotifs()"> 안 읽은 것만</label>
      <button class="btn-sm" onclick="readAllNotifs()">모두 읽음</button>
      <button class="btn-sm danger" onclick="deleteReadNotifs()">읽은 알림 지우기</button>
      <button class="btn-sm" onclick="showDash()">대시보드</button>
    </div>
    <div class="list-card" id="nf-list"></div>
    <div class="pager" id="nf-pager"></div>
  </div>

  <!-- 서버 일괄 배포 허용 — 배포 가능 사용자가 직접 켜고 끈다. API 는 api/deploy.php -->
  <div id="view-deploy" class="wrap hidden">
    <div class="page-head">
      <h1>서버 일괄 배포 허용</h1>
      <span style="flex:1"></span>
      <button class="btn-sm" onclick="showDash()">대시보드</button>
    </div>
    <div id="dp-body"></div>
  </div>

  <!-- 포털 관리 -->
  <div id="view-manage" class="wrap hidden">
    <div class="page-head">
      <h1>포털 관리</h1>
      <span style="flex:1"></span>
      <button class="btn-sm" onclick="showDash()">대시보드</button>
    </div>
    <div class="tabs" role="tablist">
      <button role="tab" data-mtab="events"   aria-selected="true"  onclick="showManage('events')">중요 일정</button>
      <button role="tab" data-mtab="notices"  aria-selected="false" onclick="showManage('notices')">공지</button>
      <button role="tab" data-mtab="tiles"    aria-selected="false" onclick="showManage('tiles')">카드 묶음</button>
      <button role="tab" data-mtab="admins"   aria-selected="false" onclick="showManage('admins')">관리자</button>
      <button role="tab" data-mtab="deploy"   aria-selected="false" onclick="showManage('deploy')">일괄 배포</button>
      <button role="tab" data-mtab="bot" aria-selected="false" onclick="showManage('bot')">봇 권한</button>
    </div>
    <div id="mg-body"></div>
  </div>

  <!-- 공지 상세 — 가운데 팝업. 읽기만 하는 화면이라 굳이 화면을 옮기지 않는다. -->
  <div class="modal modal--center hidden" id="nd-modal">
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="nd-modal-title">
      <div class="modal-head">
        <h3 id="nd-modal-title">공지사항</h3>
        <button class="modal-x" onclick="closeNoticeModal()" aria-label="닫기">&times;</button>
      </div>
      <div class="modal-body">
        <div class="detail-card" id="nd-card"></div>
      </div>
      <div class="modal-foot">
        <span class="left" id="nd-admin-btns"></span>
        <button class="btn-sm" onclick="closeNoticeModal();showNotices(1)">전체보기 페이지로 이동</button>
        <button class="btn-primary" style="width:auto;padding:9px 20px;margin:0" onclick="closeNoticeModal()">닫기</button>
      </div>
    </div>
  </div>

  <!-- 공지 작성 / 수정 — 오른쪽 드로어 -->
  <div class="modal modal--right hidden" id="ne-modal">
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="ne-title">
      <div class="modal-head">
        <h3 id="ne-title">새 공지</h3>
        <button class="modal-x" onclick="closeNoticeDrawer()" aria-label="닫기">&times;</button>
      </div>
      <div class="modal-body">
        <div class="err hidden" id="ne-err"></div>
        <div class="edit-card" style="border:0;padding:0;max-width:none">
          <div class="fld">
            <label>제목</label>
            <input type="text" id="ne-subject" maxlength="200" placeholder="예) 9월 전사 워크숍 안내">
          </div>
          <div class="fld">
            <label>내용</label>
            <textarea id="ne-body" maxlength="20000" placeholder="쓴 그대로 보입니다. 줄바꿈은 살아 있고, 주소는 자동으로 링크가 됩니다."></textarea>
          </div>
          <div class="two">
            <div class="fld">
              <label>노출 시작일 <span style="font-weight:400">· 비우면 바로</span></label>
              <input type="date" id="ne-from">
            </div>
            <div class="fld">
              <label>노출 종료일 <span style="font-weight:400">· 비우면 계속</span></label>
              <input type="date" id="ne-to">
            </div>
          </div>
          <div class="fld">
            <label>첨부파일</label>
            <input type="file" id="ne-files" multiple>
            <div class="hintline">한 건에 10개, 파일당 <?= htmlspecialchars($__uploadMax, ENT_QUOTES, 'UTF-8') ?> 까지. 이미지·PDF·문서·압축파일만 올라갑니다.</div>
            <div class="files" id="ne-filelist" style="border:0;padding:0;margin-top:10px"></div>
          </div>
          <div class="fld">
            <label class="check"><input type="checkbox" id="ne-important"> 중요 공지</label>
            <div class="hintline">목록에서 제목 앞에 중요 표시가 붙습니다. 순서는 바뀌지 않습니다.</div>
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button class="btn-ghost" onclick="closeNoticeDrawer()">취소</button>
        <button class="btn-primary" id="ne-save" style="width:auto;padding:10px 20px;margin:0" onclick="saveNotice()">저장</button>
      </div>
    </div>
  </div>

  <!-- 일정 분류 낱말 설정 — 오른쪽 드로어 -->
  <div class="modal modal--right hidden" id="kw-modal">
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="kw-title">
      <div class="modal-head">
        <h3 id="kw-title">일정 분류 설정</h3>
        <button class="modal-x" onclick="closeKwModal()" aria-label="닫기">&times;</button>
      </div>
      <div class="modal-body">
        <div class="err hidden" id="kw-err"></div>

        <p class="kw-help">
          일정 이름에 아래 낱말이 있으면 그 종류로 분류되어 아이콘과 색이 붙습니다.
          <b>쉼표로 나눠</b> 적으세요. 위에 있는 종류가 먼저 걸립니다 —
          조사가 맨 위라야 ‘부친상’ 에 축하 색이 붙지 않습니다.<br>
          낱말 뒤 빈칸이 뜻을 가질 때는 <code>"축 "</code> 처럼 따옴표로 감싸세요.
          그래야 ‘축구 대회’ 가 경사로 걸리지 않습니다.
        </p>
        <div id="kw-list"></div>
      </div>
      <div class="modal-foot">
        <button class="btn-ghost" onclick="closeKwModal()">취소</button>
        <button class="btn-primary" id="kw-save" style="width:auto;padding:10px 20px;margin:0" onclick="saveKwWords()">저장</button>
      </div>
    </div>
  </div>

  <!-- 일정 등록 / 수정 — 오른쪽 드로어 -->
  <div class="modal modal--right hidden" id="ev-modal">
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="ev-title">
      <div class="modal-head">
        <h3 id="ev-title">일정 등록</h3>
        <button class="modal-x" onclick="closeEventModal()" aria-label="닫기">&times;</button>
      </div>
      <div class="modal-body">
        <div class="err hidden" id="ev-err"></div>
        <div class="edit-card" style="border:0;padding:0;max-width:none">
          <div class="fld">
            <label>일정 이름</label>
            <input type="text" id="ev-name" maxlength="200" placeholder="예) 전사 워크숍">
          </div>
          <div class="two">
            <div class="fld">
              <label>시작일 (D-day 기준)</label>
              <input type="date" id="ev-start">
            </div>
            <div class="fld">
              <label>종료일 <span style="font-weight:400">· 하루짜리면 비워 두세요</span></label>
              <input type="date" id="ev-end">
            </div>
          </div>
          <div class="fld">
            <label>장소</label>
            <input type="text" id="ev-place" maxlength="120" placeholder="예) 본사 대회의실">
          </div>
          <div class="fld">
            <label>메모</label>
            <input type="text" id="ev-memo" maxlength="500" placeholder="한 줄 설명 (선택)">
          </div>

          <h4 class="kw-sec" style="margin-top:20px">D-day 색</h4>
          <div class="ev-sws" id="ev-sws" role="radiogroup" aria-label="D-day 색"></div>
          <div class="kw-note ev-sw-note" id="ev-sw-note"></div>

          <h4 class="kw-sec" style="margin-top:20px">축하 폭죽</h4>
          <div class="fld kw-opt">
            <label for="ev-cheer">그날 들어오면 폭죽 쏘기</label>
            <select id="ev-cheer" onchange="syncEvCheer()">
              <option value="0">아니오</option>
              <option value="1">예</option>
            </select>
            <span class="kw-note">
              일정 이름이 함께 뜹니다. 경사뿐 아니라 공휴일·회식에도 쓸 수 있고,
              문구는 종류에 따라 달라집니다. 조사에는 켜도 터지지 않습니다.
            </span>
          </div>
          <div class="fld kw-opt" id="ev-early-row">
            <label for="ev-cheer-early">주말·공휴일이면 미리 축하</label>
            <select id="ev-cheer-early">
              <option value="1">예</option>
              <option value="0">아니오</option>
            </select>
            <span class="kw-note">
              토요일 일정은 금요일에 터집니다. ‘아니오’ 면 당일에만 터집니다.
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button class="btn-ghost" onclick="closeEventModal()">취소</button>
        <button class="btn-primary" id="ev-save" style="width:auto;padding:10px 20px;margin:0" onclick="saveEvent()">저장</button>
      </div>
    </div>
  </div>

  <!-- profile -->
  <div id="view-profile" class="wrap hidden">
    <div class="page-head">
      <h1>마이페이지</h1>
    </div>
    <div class="form-card">
      <div class="fld">
        <label>이름</label>
        <input id="pf-name" type="text" disabled>
      </div>
      <div class="fld">
        <label>이메일</label>
        <input id="pf-email" type="email" disabled>
      </div>
      <div class="fld">
        <label>고유 색상</label>
        <div class="color-row">
          <input id="pf-color" type="color" value="#1C5DE5" oninput="buildSwatches(this.value)" disabled>
          <div class="swatches" id="pf-swatches"></div>
        </div>
        <div class="hintline">아바타·뱃지에 표시되는 색상입니다.</div>
      </div>
      <div class="fld">
        <label>새 비밀번호</label>
        <div class="pw-wrap">
          <input id="pf-pw" type="password" placeholder="변경하려면 입력 (비우면 유지)" disabled>
          <button class="eye" onclick="toggleEye('pf-pw',this)" title="표시/숨김"></button>
        </div>
        <div class="hintline">초기 비밀번호는 blue$123 입니다.</div>
      </div>

      <!-- 슬랙 알림을 받을 계정. 슬랙 연동 토큰과는 쓰임이 다르다 —
           토큰은 slack 모듈을 쓰는 사람만 필요하지만 이 칸은 전원 대상이라
           토큰 안내(민감정보 경고) 위에 따로 둔다. -->
      <div class="fld">
        <label>슬랙 계정 이메일</label>
        <input id="pf-slackmail" type="email" placeholder="회사 메일과 같으면 비워 두세요" disabled>
        <div class="hintline">
          슬랙 알림(개인 DM)을 보낼 때 씁니다. <b>슬랙 계정 이메일이 위 이메일과 다른 분만</b> 적어 주세요.
          슬랙 → 본인 프로필에서 확인할 수 있습니다. 비우고 저장하면 등록이 지워집니다.
        </div>
      </div>

      <!-- 웹 푸시 알림. 위 칸들과 달리 '수정/저장' 을 거치지 않고 누르는 즉시 저장한다.
           기기 구독은 브라우저 권한 창이 뜨는 일이라 '취소' 로 되돌릴 수 없기 때문이다.
           종류 목록의 원본은 core/push_kinds.json, 저장은 api/push.php. -->
      <div class="fld hidden" id="pf-push">
        <label>알림</label>
        <div class="push-device">
          <button type="button" class="btn-ghost" id="pf-push-btn" onclick="togglePushDevice()">이 기기에서 알림 받기</button>
          <span class="hintline" id="pf-push-state"></span>
        </div>
        <div class="push-devices" id="pf-push-devices"></div>
        <div class="push-kinds" id="pf-push-kinds"></div>
        <div class="hintline" id="pf-push-hint">
          종류별 설정은 누르는 즉시 저장됩니다. 알림은 기기마다 따로 받습니다 — PC·휴대폰에서 각각 "알림 받기" 를 눌러 주세요.
        </div>
      </div>

      <div class="fld" id="pf-apitoken">
        <label>API 토큰 (blue-aidd 등 도구용)</label>
        <div id="pf-apitoken-body"></div>
        <div class="hintline">* 갱신하면 이전 토큰을 쓰던 PC는 새 값을 넣어야 합니다.</div>
        <div class="hintline">* 토큰으로 부를 수 있는 API 는 <a href="apidocs/" target="_blank" rel="noopener">API 문서</a>에 있습니다.</div>
      </div>

      <div class="token-note">
        🔒 <b>슬랙 연동 토큰</b>은 민감정보입니다. 본인만 입력·수정하며, 저장 후에는 화면에 원문이 다시 표시되지 않습니다.
        토큰이 유출되면 즉시 재발급하세요.
      </div>
      <div class="fld">
        <label>슬랙 연동 토큰</label>
        <div class="pw-wrap">
          <input id="pf-token" type="password" placeholder="xoxp-... (본인 토큰 붙여넣기)" disabled>
          <button class="eye" onclick="toggleEye('pf-token',this)" title="표시/숨김"></button>
        </div>
      </div>

      <!-- Gmail 연동(slack/gmail). 앱 비밀번호도 슬랙 토큰과 같이 암호화 저장하고 다시 보여 주지 않는다. -->
      <div class="token-note">
        📧 <b>Gmail 연동</b>은 본인 메일함을 업무 화면에서 보기 위한 설정입니다. 비밀번호 칸에는 로그인 비밀번호가 아니라
        <b>Google 앱 비밀번호</b>(16자리)를 넣으세요 — Google 계정 → 보안 → 2단계 인증 → 앱 비밀번호에서 만들 수 있습니다.
        암호화해 저장하며, 저장 후에는 화면에 다시 표시되지 않습니다.
      </div>
      <div class="fld">
        <label>Gmail 주소</label>
        <input id="pf-gmail" type="email" placeholder="example@gmail.com" autocomplete="off" disabled>
        <div class="hintline">비우고 저장하면 연동이 해제되고 저장된 앱 비밀번호도 지워집니다.</div>
      </div>
      <div class="fld">
        <label>Gmail 앱 비밀번호</label>
        <div class="pw-wrap">
          <input id="pf-gmailpw" type="password" placeholder="abcd efgh ijkl mnop" autocomplete="new-password" disabled>
          <button class="eye" onclick="toggleEye('pf-gmailpw',this)" title="표시/숨김"></button>
        </div>
      </div>

      <div class="form-actions">
        <button class="btn-primary" id="pf-editbtn" style="width:auto;padding:11px 22px;margin:0" onclick="startEditProfile()">수정</button>
        <button class="btn-ghost hidden" id="pf-cancel" onclick="cancelEditProfile()">취소</button>
        <button class="btn-primary hidden" id="pf-save" style="width:auto;padding:11px 22px;margin:0" onclick="saveProfile()">저장</button>
      </div>
    </div>
  </div>

  <!-- chatbot -->
  <div id="chat-panel" class="chat-panel hidden">
    <div class="chat-head">
      <span class="bot-av" id="chat-botav"></span>
      <div class="tt">
        <h3 id="chat-title">blue chatbot</h3>
        <div class="st" id="chat-st">데모 챗봇입니다. 무엇이든 물어보세요</div>
      </div>
      <div class="chat-bots">
        <button type="button" class="chat-bot on" data-bot="iworks" onclick="selectBot('iworks')">iworks</button>
        <button type="button" class="chat-bot" data-bot="blui" onclick="selectBot('blui')">블리</button>
      </div>
      <button class="chat-x" onclick="closeChat()" title="닫기">&times;</button>
    </div>
    <div class="chat-log" id="chat-log"></div>
    <div class="chat-form">
      <textarea id="chat-input" rows="1" placeholder="메시지를 입력하세요"
        onkeydown="chatKeydown(event)" oninput="chatGrow(this)"></textarea>
      <button class="chat-send" id="chat-send" onclick="sendChat()" title="보내기"></button>
    </div>
  </div>
  <button id="chat-fab" class="chat-fab hidden" onclick="toggleChat()" title="챗봇"></button>
</div>

<div class="toast" id="toast"></div>

<script>
/* ===== 타일 링크 ===== */
/* config.php 의 links 설정을 그대로 씀(서버가 단일 소스) */
const SYSTEMS = <?= json_encode($__systems, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
// 카드 순서를 직접 정해 둔 사람인지. '기본 순서로' 단추를 누를 수 있는지가 갈린다.
let TILE_ORDERED = <?= json_encode(!empty($__u['tile_order'])) ?>;
// 카드 묶음 [{id, name, sort_no}, …]. 위에서 아래 순.
// **빈 배열이면 묶음을 안 쓴다는 뜻**이라 화면은 지금까지처럼 한 판에 그린다.
let TILE_GROUPS = <?= json_encode($__tileGroups, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
// { 카드key: 안 읽은 알림 수 }. 알림함 숫자가 바뀔 때마다 paintTileBadges() 가 갈아 끼운다.
let TILE_BADGES = <?= json_encode($__tileBadges ?: new stdClass()) ?>;
// { 카드key: [최근 안 읽은 알림 제목, …] } — 배지 툴팁 (core/push.php::push_tile_previews)
let TILE_PREVIEWS = <?= json_encode($__tilePreviews ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
// { 카드key: 묶음id }. 여기 없는 카드는 '기타' 로 간다.
let TILE_ASSIGN = <?= json_encode($__tileAssign ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
// 접어 둔 묶음 id. 사람마다 다르다.
let TILE_COLLAPSED = <?= json_encode($__collapsed) ?>;
// 보기 방식(card|mini|icon|list|board)과 즐겨찾는 카드 key 목록. 둘 다 사람마다 다르다.
let TILE_VIEW = <?= json_encode($__tileView) ?>;
let TILE_FAVS = <?= json_encode($__tileFavs) ?>;

/* 모듈에서 미로그인으로 튕겨 온 경우에만 채워진다(?need_login=<key>) */
const NOTICE = <?= json_encode($__notice, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;

/* 공지·일정을 등록할 수 있는 사람인가. 화면을 숨기는 용도일 뿐이고,
   실제 차단은 api/*.php 가 board_require_admin() 으로 다시 한다. */
const IS_ADMIN = <?= $__isAdmin ? 'true' : 'false' ?>;

/* 사무실 좌표. 자료는 브라우저가 Open-Meteo 에서 직접 받는다 —
   서버가 밖으로 못 나가는 곳에서도 날씨가 뜨게 하려는 것이다. */
const OFFICE = <?= json_encode($__weather, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;

let current = <?= $__current ? json_encode($__current, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) : 'null' ?>; // {name, email, has_token, needs_setup}

function avatarColor(name){
  let h=0; for(const ch of (name||"?")) h=(h*31+ch.charCodeAt(0))%360;
  return `hsl(${h},58%,52%)`;
}
const esc=s=>(s||"").replace(/[&<>"]/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;"}[c]));

/* ---- 아이디 저장: 저장된 이메일 있으면 로그인 폼에 미리 채워둠 ---- */
const SAVED_EMAIL_KEY="blueiwork_saved_email";
(function(){
  const saved=localStorage.getItem(SAVED_EMAIL_KEY);
  if(saved){
    document.getElementById("lg-email").value=saved;
    document.getElementById("lg-save-id").checked=true;
  }
})();

/* ---- login ---- */
async function doLogin(){
  const email=document.getElementById("lg-email").value.trim();
  const pw=document.getElementById("lg-pw").value;
  const saveId=document.getElementById("lg-save-id").checked;
  const remember=document.getElementById("lg-remember").checked;
  try{
    const r=await fetch("api/login.php",{method:"POST",headers:{"Content-Type":"application/json"},
      body:JSON.stringify({email,password:pw,remember})});
    if(!r.ok) throw 0;
    if(saveId) localStorage.setItem(SAVED_EMAIL_KEY,email);
    else localStorage.removeItem(SAVED_EMAIL_KEY);
    // 카드 순서·묶음·즐겨찾기 같은 개인 설정은 서버가 페이지에 실어 준다. 로그인 전에 받은
    // 페이지에는 비어 있으므로 새로 읽는다 — 빈 값 위에서 별을 누르면 저장해 둔 것을 덮어쓴다.
    location.reload();
  }catch(e){ toast("이메일 또는 비밀번호가 올바르지 않습니다"); }
}

/* 로그인 직후/세션 복원 직후 공통 진입 로직 */
function enterApp(){
  // 초기 비밀번호를 안 바꿨으면 다른 건 다 무시하고 무조건 정보수정으로 — 대시보드/book/slack 전부 막힘
  if(current.needs_setup){
    showProfile("초기 비밀번호를 변경해야 계속 사용할 수 있습니다");
    return;
  }
  const params=new URLSearchParams(location.search);
  if(params.has("need_token")){
    history.replaceState(null,"",location.pathname);
    showProfile("슬랙 연동 토큰을 먼저 등록해야 업무현황판을 사용할 수 있습니다", true);
    return;
  }
  if(params.get("view")==="profile"){
    const focus = params.get("focus");
    history.replaceState(null,"",location.pathname);
    if(focus==="gmail"){                     // 업무 현황판 Gmail 탭에서 '미등록' 으로 넘어온 경우 — 바로 입력할 수 있게
      showProfile("Gmail 주소와 앱 비밀번호를 등록해 주세요", true);
      const g=document.getElementById("pf-gmail");
      g.scrollIntoView({block:"center"}); g.focus();
      return;
    }
    showProfile();
    return;
  }
  // 모듈의 사용자 메뉴(core/usermenu.php)에서 넘어온 경우 — 메인에서 고른 것과 같은 화면을 연다
  const jump={deploy:()=>showDeploy(), notices:()=>showNotices(1), manage:()=>showManage("events")}[params.get("view")];
  if(jump){
    history.replaceState(null,"",location.pathname);
    jump();
    return;
  }
  showDash();
}

async function logout(){
  try{ await fetch("api/logout.php",{method:"POST"}); }catch(e){}
  current=null;
  document.getElementById("lg-pw").value="";
  closeChat();
  chatReady=null;
  document.getElementById("chat-log").innerHTML="";
  document.getElementById("app").classList.add("hidden");
  document.getElementById("login").classList.remove("hidden");
}

function renderShell(){
  const first=current.name.slice(0,1);
  const av=document.querySelector("#hdrUserMenu .avatar");
  av.textContent=first; av.style.background=current.color||avatarColor(current.name);
  document.querySelector("#hdrUserMenu .nm").textContent=current.name;
  document.getElementById("hero-hi").textContent=`${current.name}님, 환영합니다`;
  // 로그인 직후에도 맞게 — 서버가 그린 값은 로그인 전 상태일 수 있다
  const nfBtn=document.getElementById("nfBtn");
  if(nfBtn) nfBtn.classList.remove("hidden");
  refreshNotifBadge();
}

/* 사용자 메뉴 — 마크업과 여닫기는 core/usermenu.php. 모듈에서는 같은 항목이 ?view=… 로
   넘어오지만(enterApp), 여기서는 새로 읽지 않고 화면만 갈아 끼운다. */
const USER_MENU_ACTIONS={
  profile:()=>showProfile(),
  deploy: ()=>showDeploy(),
  notices:()=>showNotices(1),
  manage: ()=>showManage("events"),
  logout: ()=>logout(),
};
document.addEventListener("click",(e)=>{
  const a=e.target.closest("#hdrUserMenu a[data-um]");
  const act=a && USER_MENU_ACTIONS[a.dataset.um];
  if(!act) return;
  e.preventDefault();
  act();
});

/* ---- views ---- */
/* 화면이 늘어나면서 "이것만 보이고 나머지는 숨긴다"를 한 곳에서 처리한다.
   화면마다 서로를 숨기게 두면 하나 추가할 때마다 빠뜨리는 곳이 생긴다. */
const VIEWS=["view-dash","view-profile","view-notices","view-notifs","view-manage","view-deploy"];
function showView(id){
  VIEWS.forEach(v=>{
    const el=document.getElementById(v);
    if(el) el.classList.toggle("hidden", v!==id);
  });
  setChatVisible(id==="view-dash");
  window.scrollTo(0,0);
}

function showDash(){
  // 초기 비밀번호 미변경 상태면 대시보드로 못 나감 — 토큰 미등록만으로는 막지 않음(book은 접근 가능해야 함)
  if(current && current.needs_setup){
    showProfile("초기 비밀번호를 변경해야 계속 사용할 수 있습니다");
    return;
  }
  showView("view-dash");
  renderTiles();
  loadBoard();
  loadWeather();
}
const SWATCH_COLORS=["#B6574A","#BA7D4D","#A58838","#818C46","#548058","#458278","#457797","#5A64AD","#8164AB","#9B5797","#B25D7E","#8C7055","#606D79"];
function hexOrDefault(c){ return /^#[0-9a-fA-F]{6}$/.test(c||"") ? c : "#1C5DE5"; }
let profileEditing=false;
function buildSwatches(selected){
  document.getElementById("pf-swatches").innerHTML=SWATCH_COLORS.map(c=>
    `<button type="button" class="swatch${c.toLowerCase()===selected.toLowerCase()?" on":""}" style="background:${c}" onclick="pickSwatch('${c}')" title="${c}"${profileEditing?"":" disabled"}></button>`
  ).join("");
}
function pickSwatch(c){
  if(!profileEditing) return;
  document.getElementById("pf-color").value=c;
  buildSwatches(c);
}

/* 마이페이지: 기본은 보기 전용, "수정" 눌러야 입력칸이 활성화된다.
   단, 초기 비번 미변경/토큰 요구 상황이면 볼 것도 없이 바로 수정 모드로 연다. */
function setProfileMode(editing){
  profileEditing=editing;
  ["pf-name","pf-email","pf-color","pf-pw","pf-slackmail","pf-token","pf-gmail","pf-gmailpw"].forEach(id=>{
    document.getElementById(id).disabled=!editing;
  });
  buildSwatches(document.getElementById("pf-color").value);
  document.getElementById("pf-editbtn").classList.toggle("hidden", editing);
  document.getElementById("pf-cancel").classList.toggle("hidden", !editing);
  document.getElementById("pf-save").classList.toggle("hidden", !editing);
  if(editing) document.getElementById("pf-cancel").disabled = !!(current && current.needs_setup);
}
function startEditProfile(){ setProfileMode(true); }
function cancelEditProfile(){
  document.getElementById("pf-name").value=current.name;
  document.getElementById("pf-email").value=current.email;
  document.getElementById("pf-pw").value="";
  document.getElementById("pf-color").value=hexOrDefault(current.color);
  document.getElementById("pf-slackmail").value=current.slack_email||"";
  document.getElementById("pf-token").value="";
  fillGmailFields();
  setProfileMode(false);
}

/* Gmail 연동 칸: 주소는 그대로 보여 주고, 앱 비밀번호는 저장 여부만 알린다(원문은 서버도 안 내려 준다) */
function fillGmailFields(){
  document.getElementById("pf-gmail").value=current.gmail_user||"";
  const pw=document.getElementById("pf-gmailpw");
  pw.value="";
  pw.placeholder = current.has_gmail_pass ? "저장됨 · 변경하려면 새 앱 비밀번호 입력" : "abcd efgh ijkl mnop";
}

function showProfile(alertMsg, forceEdit){
  showView("view-profile");
  document.getElementById("pf-name").value=current.name;
  document.getElementById("pf-email").value=current.email;
  document.getElementById("pf-pw").value="";
  document.getElementById("pf-color").value=hexOrDefault(current.color);
  document.getElementById("pf-slackmail").value=current.slack_email||"";
  const tokenEl=document.getElementById("pf-token");
  tokenEl.value="";
  tokenEl.placeholder = current.has_token ? "저장됨 · 변경하려면 새 토큰 입력" : "xoxp-... (본인 토큰 붙여넣기)";
  fillGmailFields();
  setProfileMode(!!(current && current.needs_setup) || !!forceEdit);
  if(alertMsg) toast(alertMsg);
  loadPushPanel();
  loadApiToken();
}

/* ---- 알림함 ----
   서버는 api/notifications.php. 알림을 눌러 열면 sw.js 가 읽음으로 바꾸고,
   여기서 누르면 읽음으로 바꾼 뒤 그 주소로 간다. */
let nfItems=[], nfMore=false;
async function refreshNotifBadge(){
  if(!current) return;
  try{
    const d=await bapi("api/notifications.php?count=1");
    if (d.previews) TILE_PREVIEWS = d.previews;
    paintNotifBadge(d.unread, d.tiles);
  }catch(e){}
}
function paintNotifBadge(n, tiles){
  paintTileBadges(tiles);
  const b=document.getElementById("nf-badge"), btn=document.getElementById("nfBtn");
  b.textContent = n>99 ? "99+" : String(n||0);
  b.classList.toggle("hidden", !n);
  btn.classList.toggle("on", !!n);
  btn.title = n ? `알림 — 안 읽음 ${n}` : "알림";
  const c=document.getElementById("nf-count");
  if(c) c.textContent = n ? `안 읽음 ${n}` : "";
}
// 다른 탭·앱에서 읽었거나 새 알림이 왔을 수 있다 — 돌아올 때 다시 센다
document.addEventListener("visibilitychange", ()=>{ if(!document.hidden) refreshNotifBadge(); });

async function showNotifs(more){
  if(!more){ showView("view-notifs"); nfItems=[]; }
  const list=document.getElementById("nf-list");
  if(!more) list.innerHTML=`<div class="panel-empty">불러오는 중…</div>`;
  const only=document.getElementById("nf-only-unread").checked ? "&unread=1" : "";
  const before=more && nfItems.length ? `&before=${nfItems[nfItems.length-1].id}` : "";
  try{
    const d=await bapi(`api/notifications.php?limit=30${only}${before}`);
    nfItems=nfItems.concat(d.items);
    nfMore=d.has_more;
    paintNotifBadge(d.unread, d.tiles);
    renderNotifs();
  }catch(e){
    list.innerHTML=`<div class="panel-empty">${esc(e.message)}</div>`;
  }
}
function renderNotifs(){
  const list=document.getElementById("nf-list");
  if(!nfItems.length){
    list.innerHTML=`<div class="panel-empty">받은 알림이 없습니다.</div>`;
    document.getElementById("nf-pager").innerHTML="";
    return;
  }
  list.innerHTML=nfItems.map(n=>`
    <div class="nf-row${n.read_at?"":" unread"}" onclick="openNotif(${n.id})">
      <span class="nf-ic">${esc(n.sys_emoji)||"🔔"}</span>
      <span class="nf-main">
        <span class="nf-meta">${esc(n.kind_label)} · ${esc(fmtNotifTime(n.created_at))}</span>
        <span class="nf-title">${esc(n.title)}</span>
        ${n.body?`<span class="nf-body">${esc(n.body)}</span>`:""}
      </span>
      <button type="button" class="nf-del" title="지우기" aria-label="지우기" onclick="event.stopPropagation();deleteNotif(${n.id})">&times;</button>
    </div>`).join("");
  document.getElementById("nf-pager").innerHTML = nfMore
    ? `<button class="btn-sm" onclick="showNotifs(true)">더 보기</button>` : "";
}
/* 오늘이면 시각만, 아니면 날짜 */
function fmtNotifTime(s){
  const d=new Date((s||"").replace(" ","T"));
  if(isNaN(d)) return s||"";
  const now=new Date();
  const p=n=>String(n).padStart(2,"0");
  if(d.toDateString()===now.toDateString()) return `오늘 ${p(d.getHours())}:${p(d.getMinutes())}`;
  return `${d.getFullYear()}.${p(d.getMonth()+1)}.${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}
async function openNotif(id){
  const n=nfItems.find(x=>x.id===id);
  if(!n) return;
  if(!n.read_at){
    try{ const d=await bapi("api/notifications.php",{method:"POST",body:JSON.stringify({read:[id]})}); paintNotifBadge(d.unread, d.tiles); }catch(e){}
    n.read_at="now";
  }
  const url=(n.url||"").trim();
  // 주소가 없거나 포털 첫 화면이면 목록에 머문다. 다른 사이트 주소는 새 탭으로 연다
  if(!url || url==="./" || url==="index.php"){ renderNotifs(); return; }
  if(/^https?:\/\//i.test(url) && !url.startsWith(location.origin)) window.open(url,"_blank","noopener");
  else location.href=url;
}
async function deleteNotif(id){
  try{
    const d=await bapi("api/notifications.php",{method:"DELETE",body:JSON.stringify({ids:[id]})});
    nfItems=nfItems.filter(x=>x.id!==id);
    paintNotifBadge(d.unread, d.tiles);
    renderNotifs();
  }catch(e){ toast(e.message); }
}
async function readAllNotifs(){
  try{
    const d=await bapi("api/notifications.php",{method:"POST",body:JSON.stringify({read_all:true})});
    paintNotifBadge(d.unread, d.tiles);
    showNotifs();
  }catch(e){ toast(e.message); }
}
async function deleteReadNotifs(){
  if(!confirm("읽은 알림을 모두 지울까요?")) return;
  try{
    const d=await bapi("api/notifications.php",{method:"DELETE",body:JSON.stringify({read:true})});
    paintNotifBadge(d.unread, d.tiles);
    showNotifs();
  }catch(e){ toast(e.message); }
}

/* ---- 개인 API 토큰 (마이페이지) ---- */
let apiToken=null, apiTokenShown=false;
async function loadApiToken(){
  const el=document.getElementById("pf-apitoken-body");
  try{
    apiToken=await bapi("api/token.php");
  }catch(e){
    el.textContent="API 토큰을 불러오지 못했습니다: "+e.message;
    return;
  }
  apiTokenShown=false;
  renderApiToken();
}
function renderApiToken(){
  const el=document.getElementById("pf-apitoken-body");
  if(!apiToken.has){
    el.innerHTML=`<div class="push-dev-empty">발급한 토큰이 없습니다. 도구에서 iWorks 를 쓰려면 발급해 주세요.</div>
      <button type="button" class="btn-ghost" onclick="apiTokenAction('ensure')">발급</button>`;
    return;
  }
  const t=apiToken.token;
  const shown = apiTokenShown ? t : t.slice(0,4)+"•".repeat(24)+t.slice(-4);
  const used = apiToken.last_used_at ? `${esc(apiToken.last_used_at.slice(0,16))} (${esc(apiToken.last_used_ip||"")})` : "-";
  el.innerHTML=`<div class="push-dev">
      <code class="push-dev-nm" style="word-break:break-all">${esc(shown)}</code>
      <button type="button" class="btn-sm" onclick="toggleApiToken()">${apiTokenShown?"가리기":"보기"}</button>
      <button type="button" class="btn-sm" onclick="copyApiToken()">복사</button>
    </div>
    <div class="hintline">발급 ${fmtDateDot(apiToken.created_at)} · 마지막 갱신 ${apiToken.rotated_at?fmtDateDot(apiToken.rotated_at):"-"} · 마지막 사용 ${used}</div>
    <div class="push-device">
      <button type="button" class="btn-sm" onclick="apiTokenAction('rotate')">갱신</button>
      <button type="button" class="btn-sm danger" onclick="apiTokenAction('delete')">폐기</button>
    </div>`;
}
function toggleApiToken(){
  apiTokenShown=!apiTokenShown;
  renderApiToken();
}
async function copyApiToken(){
  try{
    await navigator.clipboard.writeText(apiToken.token);
    toast("API 토큰을 복사했습니다");
  }catch(e){
    // https 가 아닌 주소에서는 브라우저가 클립보드를 막는다
    toast("복사하지 못했습니다. [보기]를 눌러 직접 복사해 주세요");
  }
}
const API_TOKEN_ACTIONS={
  ensure: {req:{method:"POST",body:JSON.stringify({action:"ensure"})}, done:"API 토큰을 발급했습니다"},
  rotate: {req:{method:"POST",body:JSON.stringify({action:"rotate"})}, done:"새 토큰으로 바꿨습니다",
           ask:"갱신하면 지금 토큰을 쓰는 PC는 새 값을 넣어야 합니다. 갱신할까요?"},
  delete: {req:{method:"DELETE"}, done:"API 토큰을 폐기했습니다",
           ask:"폐기하면 이 토큰을 쓰는 도구가 모두 멈춥니다. 폐기할까요?"},
};
async function apiTokenAction(action){
  const a=API_TOKEN_ACTIONS[action];
  if(a.ask && !confirm(a.ask)) return;
  try{
    await bapi("api/token.php", a.req);
    toast(a.done);
  }catch(e){
    toast(e.message);
  }
  await loadApiToken();
}

/* ---- 웹 푸시 알림 (마이페이지) ----
   서버는 api/push.php, 브라우저 쪽 구독은 pwa.js 의 window.bluePush. */
let pushInfo=null;
async function loadPushPanel(){
  const box=document.getElementById("pf-push");
  // pwa.js 는 defer 라 이 화면 스크립트보다 늦게 돈다. 첫 화면이 곧바로 마이페이지면
  // (초기 비번, ?view=profile) 아직 bluePush 가 없다 — 다 불러온 뒤 다시 그린다.
  if(!window.bluePush && document.readyState!=="complete"){
    window.addEventListener("load", loadPushPanel, {once:true});
    return;
  }
  const can=!!window.bluePush;
  box.classList.toggle("hidden", !can);
  if(!can) return;
  try{
    pushInfo=await bapi("api/push.php");
  }catch(e){
    document.getElementById("pf-push-state").textContent="알림 설정을 불러오지 못했습니다: "+e.message;
    return;
  }
  renderPushKinds();
  await renderPushDevice();
}
function renderPushKinds(){
  const el=document.getElementById("pf-push-kinds");
  let lastSys="";
  el.innerHTML=pushInfo.kinds.map(k=>{
    const head = k.sys!==lastSys ? `<div class="push-sys">${esc(k.sys_emoji)} ${esc(k.sys_label)}</div>` : "";
    lastSys=k.sys;
    return head+`<label class="check push-kind" title="${esc(k.desc)}">
      <input type="checkbox" data-kind="${esc(k.key)}" ${k.enabled?"checked":""} onchange="setPushKind(this)">
      <span>${esc(k.label)} <small>${esc(k.desc)}</small></span></label>`;
  }).join("");
}
async function setPushKind(input){
  input.disabled=true;
  try{
    pushInfo=await bapi("api/push.php",{method:"PUT",body:JSON.stringify({kind:input.dataset.kind,enabled:input.checked})});
    toast(input.checked ? "알림을 켰습니다" : "알림을 껐습니다");
  }catch(e){
    input.checked=!input.checked;
    toast(e.message);
  }finally{
    input.disabled=false;
  }
}
async function renderPushDevice(){
  const btn=document.getElementById("pf-push-btn");
  const st=document.getElementById("pf-push-state");
  // 이 브라우저가 알림을 못 받아도(iOS Safari 탭 등) 다른 기기를 지울 수는 있어야 한다
  renderPushDevices(null);
  if(!bluePush.supported()){
    btn.disabled=true;
    const ios=/iPhone|iPad|iPod/.test(navigator.userAgent) && !navigator.standalone;
    st.textContent = ios
      ? "iOS 는 공유 → '홈 화면에 추가' 한 뒤 그 아이콘으로 열어야 알림을 받을 수 있습니다."
      : "이 브라우저(또는 https 가 아닌 주소)에서는 알림을 받을 수 없습니다.";
    return;
  }
  if(bluePush.permission()==="denied"){
    btn.disabled=true;
    st.textContent="브라우저에서 이 사이트 알림이 차단되어 있습니다. 주소창 왼쪽 자물쇠에서 허용으로 바꿔 주세요.";
    return;
  }
  // 브라우저에 구독이 남아 있어도 서버 목록에서 지워졌으면(다른 기기에서 삭제) 받지 않는 것이다
  let myHash=null;
  try{ myHash=await bluePush.endpointHash(); }catch(e){}
  const on = !!myHash && (pushInfo.device_list||[]).some(d=>d.hash===myHash);
  btn.disabled=false;
  btn.textContent = on ? "이 기기 알림 끄기" : "이 기기에서 알림 받기";
  btn.dataset.on = on ? "1" : "";
  st.textContent = on ? "이 기기에서 받는 중" : "이 기기는 받지 않음";
  renderPushDevices(myHash);
}
/* 알림 받는 기기 목록. 다른 기기에서 받던 것도 여기서 끊을 수 있다(잃어버린 휴대폰 등). */
function renderPushDevices(myHash){
  const el=document.getElementById("pf-push-devices");
  const list=(pushInfo && pushInfo.device_list)||[];
  if(!list.length){ el.innerHTML=`<div class="push-dev-empty">알림을 받는 기기가 없습니다.</div>`; return; }
  el.innerHTML=`<div class="push-sys">알림 받는 기기 ${list.length}대</div>`+list.map(d=>{
    const mine = myHash && d.hash===myHash;
    return `<div class="push-dev">
      <span class="push-dev-nm">${esc(d.label)}${mine?` <span class="push-dev-me">이 기기</span>`:""}</span>
      <span class="push-dev-dt">등록 ${fmtDateDot(d.created_at)}${d.last_ok_at?` · 마지막 수신 ${fmtDateDot(d.last_ok_at)}`:""}</span>
      <button type="button" class="btn-sm danger" onclick="deletePushDevice(${d.id}, ${mine?"true":"false"})">삭제</button>
    </div>`;
  }).join("");
}
async function deletePushDevice(id, mine){
  if(!confirm(mine ? "이 기기에서 알림을 그만 받을까요?" : "이 기기를 목록에서 지울까요? 그 기기로는 더 이상 알림이 가지 않습니다.")) return;
  try{
    if(mine){
      // 브라우저 구독까지 끊는다. 서버 줄만 지우면 이 기기는 받는다고 착각한다
      pushInfo=(await bluePush.unsubscribe()) || pushInfo;
    }else{
      pushInfo=await bapi("api/push.php",{method:"DELETE",body:JSON.stringify({id})});
    }
    toast("기기를 지웠습니다");
  }catch(e){
    toast(e.message);
  }
  await renderPushDevice();
}
async function togglePushDevice(){
  const btn=document.getElementById("pf-push-btn");
  btn.disabled=true;
  try{
    if(btn.dataset.on){
      pushInfo=(await bluePush.unsubscribe()) || pushInfo;
      toast("이 기기에서 알림을 끊었습니다");
    }else{
      pushInfo=await bluePush.subscribe(pushInfo.public_key);
      toast("이 기기에서 알림을 받습니다");
    }
  }catch(e){
    toast(e.message);
  }
  await renderPushDevice();
}

const starIcon=`<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-2.9-5.6 2.9 1.1-6.2L3 9.6l6.2-.9z"/></svg>`;
const plusIcon=`<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>`;


// key → 아이콘. 그림은 styles/icons/<key>.svg 에 두고 이름·설명·색은 worksystems.json 에 둔다.
// 모르는 key 가 오면 plusIcon 으로 그려 타일이 통째로 사라지지는 않게 한다.
const ICONS = <?= json_encode(work_system_icons(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;

/* 카드 한 장. 보기 방식이 달라도 마크업은 하나고, 모양은 #tiles 의 v-* 클래스가 정한다
   (styles/default.css '보기 방식'). 별은 링크 안에 둘 수 없어 링크와 나란히 놓는다. */
function tileHTML(s){
  const fav = TILE_FAVS.includes(s.key);
  // 묶음 하나가 전부 'Coursemos …' 라 앞말이 이름을 가린다. 촘촘한 보기에서 흐리게 하려고 가른다.
  const pre = s.label.startsWith("Coursemos ") ? "Coursemos " : "";
  return `
    <div class="tile" data-key="${esc(s.key)}">
      <a class="tile-link" href="${esc(s.url)}" target="_blank" rel="noopener" draggable="false">
        <span class="ic" style="background:${esc(s.color || "#5A667F")}">${s.icon || ICONS[s.key] || plusIcon}${s.badge ? tileBadgeHTML(TILE_BADGES[s.key], s.key) : ""}</span>
        <div class="tile-tx"><h3>${pre ? `<span class="tile-pre">${pre}</span>` : ""}${esc(s.label.slice(pre.length))}</h3><p data-label="${esc(s.label)}">${esc(s.desc || "")}</p></div>
      </a>
      <button type="button" class="tile-star" aria-pressed="${fav}" onclick="toggleTileFav(this)"
              title="${fav ? "즐겨찾기 해제" : "즐겨찾기에 추가"}"
              aria-label="${esc(s.label)} ${fav ? "즐겨찾기 해제" : "즐겨찾기에 추가"}">${starIcon}</button>
    </div>`;
}

/* 카드 아이콘 오른쪽 위 숫자 — 그 시스템에서 온 안 읽은 알림 수.
   worksystems.json 에 "badge" 를 단 카드에만 자리를 만들어 둔다. */
function tileBadgeHTML(n, key){
  n = n|0;
  return `<span class="tile-badge"${n ? "" : " hidden"} title="${esc(tileTip(n, key))}">${n>99 ? "99+" : n}</span>`;
}
/* 배지 툴팁 — 숫자 아래에 최근 제목 몇 줄. core/push.php::push_tile_tip 과 같은 모양 */
function tileTip(n, key){
  return `안 읽은 알림 ${n}건` + ((TILE_PREVIEWS[key] || []).map(t => "\n· " + t).join(""));
}
function paintTileBadges(tiles){
  if(!tiles) return;
  TILE_BADGES = tiles;
  document.querySelectorAll(".tile[data-key] .tile-badge").forEach(b => {
    const key = b.closest(".tile").dataset.key;
    const n = TILE_BADGES[key] | 0;
    b.textContent = n>99 ? "99+" : String(n);
    b.title = tileTip(n, key);
    b.hidden = !n;
  });
  // 상단바 드롭다운의 같은 숫자(core/worksystems.php::work_systems_menu)도 같이 갈아 끼운다
  document.querySelectorAll(".dd-menu a[data-key] .dd-badge").forEach(b => {
    const key = b.closest("a").dataset.key;
    const n = TILE_BADGES[key] | 0;
    b.textContent = n>99 ? "99+" : String(n);
    b.title = tileTip(n, key);
    b.hidden = !n;
  });
}

const soonHTML = `
    <div class="tile soon">
      <span class="badge-soon">준비중</span>
      <div class="tile-link">
        <span class="ic">${plusIcon}</span>
        <div><h3>추가 예정</h3><p>새로운 사내 시스템이 이 자리에 추가됩니다.</p></div>
      </div>
    </div>`;

/*
 * 카드를 묶음별로 가른다.
 *
 * **순서의 원본은 SYSTEMS 하나다.** 여기서는 그 상대 순서를 건드리지 않고
 * 나누기만 한다 — 각자 정해 둔 순서가 묶음 안에서 그대로 보인다.
 * 어느 묶음에도 안 든 카드는 맨 끝 '기타' 로 모은다. 없애면 관리자가
 * 새 카드를 넣어 주기 전까지 그 카드로 갈 길이 사라진다.
 *
 * 즐겨찾기(id "fav")는 맨 앞에 **한 번 더** 보여 준다. 원래 묶음에서 빼지 않는다 —
 * 빼면 늘 있던 자리에서 카드가 사라져 찾게 된다.
 */
function groupedTiles(){
  const buckets = TILE_GROUPS.map(g => ({ id:g.id, name:g.name, items:[] }));
  const byId = {};
  buckets.forEach(b => byId[b.id] = b);
  const rest = [];
  SYSTEMS.forEach(s => {
    const b = byId[TILE_ASSIGN[s.key]];
    (b ? b.items : rest).push(s);
  });
  if(rest.length) buckets.push({ id:null, name:TILE_GROUPS.length ? "기타" : "전체", items:rest });
  const favs = TILE_FAVS.map(k => SYSTEMS.find(s => s.key === k)).filter(Boolean);
  if(favs.length) buckets.unshift({ id:"fav", name:"즐겨찾기", items:favs });
  return buckets;
}

// 즐겨찾기·기타는 묶음 id 가 없어 계정에 남기지 않는다. 이 화면에 있는 동안만 기억한다.
const TILE_CLOSED_HERE = new Set();
function isTileGroupClosed(gid){
  return /^\d+$/.test(gid) ? TILE_COLLAPSED.includes(+gid) : TILE_CLOSED_HERE.has(gid);
}

function renderTiles(){
  const box = document.getElementById("tiles");
  const groups = groupedTiles();
  // 묶음도 즐겨찾기도 안 쓰면 제목 줄 없이 예전처럼 한 판에 늘어놓는다.
  const plain = !TILE_GROUPS.length && groups.length < 2;

  box.className = "tilegroups";
  box.innerHTML = groups.map(g => {
    const gid = g.id === null ? "" : String(g.id);
    const off = !plain && isTileGroupClosed(gid);
    return `
    <section class="tg${off ? " collapsed" : ""}" data-gid="${esc(gid)}">
      ${plain ? "" : `<button type="button" class="tg-head" onclick="toggleTileGroup(this)"
              aria-expanded="${off ? "false" : "true"}">
        ${g.id === "fav" ? `<span class="tg-star">${starIcon}</span>` : ""}
        <span class="tg-name">${esc(g.name)}</span>
        <span class="tg-count">${g.items.length}</span>
        <span class="tg-caret"></span>
      </button>`}
      <div class="grid tg-grid">${g.items.map(tileHTML).join("")}${plain ? soonHTML : ""}</div>
    </section>`;
  }).join("");

  // 끌어 놓기는 **묶음 안에서만** 된다. 상자마다 따로 걸면 그 상자 밖으로는
  // 자리표시가 넘어가지 않는다(enableTileReorder 가 box 안만 본다).
  // 다른 묶음으로 옮기는 것은 전사 배치라 관리 화면에서 관리자만 한다.
  box.querySelectorAll(".tg-grid").forEach(enableTileReorder);
  paintTileReset();
  paintTileView();
  filterTiles();
}

/* 묶음 접기. 사람마다 다른 값이라 계정에 남긴다. */
function toggleTileGroup(btn){
  const sec = btn.closest(".tg");
  const gid = sec.dataset.gid;
  const off = sec.classList.toggle("collapsed");
  btn.setAttribute("aria-expanded", off ? "false" : "true");
  layoutTileBoard();
  if(!/^\d+$/.test(gid)){                        // 즐겨찾기·기타
    off ? TILE_CLOSED_HERE.add(gid) : TILE_CLOSED_HERE.delete(gid);
    return;
  }
  TILE_COLLAPSED = off
    ? TILE_COLLAPSED.concat([+gid])
    : TILE_COLLAPSED.filter(x => x !== +gid);
  // 접는 것은 되돌리기 쉬운 일이라 실패해도 조용히 둔다. 화면은 이미 접혔다.
  bapi("api/me.php", {method:"PUT", body:JSON.stringify({tile_collapsed:TILE_COLLAPSED})})
    .catch(() => {});
}

// ---- 보기 방식 · 찾기 · 즐겨찾기 ---------------------------------------
function paintTileView(){
  const box = document.getElementById("tiles");
  box.className = box.className.replace(/\s*\bv-\w+/g, "") + " v-" + TILE_VIEW;
  document.querySelectorAll(".tile-views button").forEach(b =>
    b.setAttribute("aria-pressed", b.dataset.view === TILE_VIEW ? "true" : "false"));
  // 아이콘·묶음판은 설명을 우리 말풍선(CSS)으로 띄운다. title 까지 두면 두 개가 겹쳐 뜬다.
  const bubble = TILE_VIEW === "icon" || TILE_VIEW === "board";
  box.querySelectorAll(".tile[data-key]").forEach(t => {
    const p = t.querySelector("p"), a = t.querySelector(".tile-link");
    if(bubble) a.removeAttribute("title");
    else a.title = p.dataset.label + (p.textContent ? "\n" + p.textContent : "");
  });
}
/* 묶음판의 열 수. 가장 긴 묶음 높이에 맞춰 앞에서부터 채웠을 때 필요한 만큼만 쓴다 —
   화면 너비만 보고 정하면 짧은 묶음들이 한 열에 모이면서 오른쪽 열이 통째로 빈다.
   좁은 화면에서 열을 줄이는 일은 CSS(column-width)가 한다. */
function layoutTileBoard(){
  const box = document.getElementById("tiles");
  const sizes = [...box.querySelectorAll(".tg:not([hidden])")].map(sec =>
    1.5 + (sec.classList.contains("collapsed") && !box.classList.contains("searching")
      ? 0 : sec.querySelectorAll(".tile:not([hidden]):not(.soon)").length));
  const max = Math.max(...sizes, 0);
  let cols = 1, h = 0;
  sizes.forEach(n => { if(h && h + n > max){ cols++; h = 0; } h += n; });
  box.style.setProperty("--board-cols", cols);
}
function setTileView(v){
  if(v === TILE_VIEW) return;
  TILE_VIEW = v;
  paintTileView();
  bapi("api/me.php", {method:"PUT", body:JSON.stringify({tile_view:v})})
    .catch(() => toast("보기 방식을 저장하지 못했습니다"));
}

/* 찾기. 카드를 다시 그리지 않고 가리기만 한다. 찾는 동안에는 접어 둔 묶음도 펼쳐
   보이고, 같은 카드가 두 번 나오지 않게 즐겨찾기 묶음은 숨긴다. */
function filterTiles(){
  const q = document.getElementById("tileFind").value.trim().toLowerCase();
  const box = document.getElementById("tiles");
  box.classList.toggle("searching", !!q);
  let total = 0;
  box.querySelectorAll(".tg").forEach(sec => {
    let n = 0;
    sec.querySelectorAll(".tile:not(.soon)").forEach(t => {
      const s = SYSTEMS.find(x => x.key === t.dataset.key);
      const hit = !q || (s.label + " " + (s.desc || "")).toLowerCase().includes(q);
      t.hidden = !hit;
      if(hit) n++;
    });
    sec.hidden = !!q && (!n || sec.dataset.gid === "fav");
    const count = sec.querySelector(".tg-count");
    if(count) count.textContent = n;
    if(!sec.hidden) total += n;
  });
  document.getElementById("tileNone").hidden = !q || total > 0;
  box.hidden = !!q && !total;
  layoutTileBoard();
}

function toggleTileFav(btn){
  const tile = btn.closest(".tile"), key = tile.dataset.key;
  const inFav = tile.closest(".tg").dataset.gid === "fav";
  const top = tile.getBoundingClientRect().top;
  const next = TILE_FAVS.includes(key) ? TILE_FAVS.filter(k => k !== key) : TILE_FAVS.concat([key]);
  saveTileFavs(next);
  if(inFav) return;
  // 맨 앞에 즐겨찾기 줄이 생기거나 사라져도 방금 누른 카드가 제자리에 보이게 한다.
  const again = document.querySelector(`#tiles .tg:not([data-gid="fav"]) .tile[data-key="${key}"]`);
  if(!again) return;
  window.scrollBy(0, again.getBoundingClientRect().top - top);
  again.querySelector(".tile-star").focus({preventScroll:true});
}
async function saveTileFavs(next){
  const before = TILE_FAVS;
  TILE_FAVS = next;
  renderTiles();
  try{
    await bapi("api/me.php", {method:"PUT", body:JSON.stringify({tile_favs:next})});
  }catch(e){
    toast("즐겨찾기를 저장하지 못했습니다");
    if(TILE_FAVS === next){ TILE_FAVS = before; renderTiles(); }
  }
}

// ---- 카드 순서 바꾸기 --------------------------------------------------
// HTML5 드래그는 링크를 끌면 주소가 끌려 나오고 터치에서 아예 안 된다.
// 포인터 이벤트로 직접 다루면 마우스와 터치가 같은 길을 탄다.
function enableTileReorder(box){
  // renderTiles() 는 여러 번 불린다(대시보드로 돌아올 때마다). 상자는 그대로라
  // 그때마다 붙이면 리스너가 쌓인다 — 한 번만 붙인다.
  if(box.dataset.reorderOn) return;
  box.dataset.reorderOn = "1";

  // 카드가 <a> 라 누르고 움직이면 브라우저가 먼저 '링크 끌기'를 시작한다.
  // 그러면 포인터 이벤트가 pointercancel 로 끊겨 아래 코드가 돌지 못한다.
  // 마크업의 draggable="false" 와 함께 여기서도 막아 둔다.
  box.addEventListener("dragstart", e => e.preventDefault());

  let drag=null, moved=false, startX=0, startY=0, justDragged=false;
  let ph=null, grabX=0, grabY=0;     // 놓일 자리 · 카드 안에서 쥔 지점

  // 끌고 난 직후 올라오는 click 한 번은 막는다. 안 막으면 새 탭이 열린다.
  // 끌기 뒤에 click 이 아예 안 오는 경우도 있어서, 한 번만 듣는 리스너 대신
  // 깃발을 세웠다 내린다 — 안 그러면 그 리스너가 남아 다음 클릭을 먹는다.
  box.addEventListener("click", ev => {
    if(!justDragged) return;
    ev.preventDefault(); ev.stopPropagation();
  }, true);

  box.addEventListener("pointerdown", e => {
    const tile = e.target.closest(".tile:not(.soon)");
    if(!tile || e.button !== 0 || e.target.closest(".tile-star")) return;
    // 찾는 중에는 가려진 카드가 있어 어디에 놓이는지 알 수 없다.
    if(document.getElementById("tiles").classList.contains("searching")) return;
    drag = tile; moved = false; startX = e.clientX; startY = e.clientY;
  });

  box.addEventListener("pointermove", e => {
    if(!drag) return;
    // 살짝 흔들린 것과 끄는 것을 가른다. 6px 넘어야 끌기로 본다.
    if(!moved){
      if(Math.abs(e.clientX-startX) < 6 && Math.abs(e.clientY-startY) < 6) return;
      moved = true;
      // 캡처는 카드가 아니라 상자에 건다. 카드는 순서를 바꾸며 DOM 에서
      // 뽑았다 꽂히는데, 그때 캡처가 풀려 끌기가 중간에 끊긴다.
      box.setPointerCapture(e.pointerId);
      box.classList.add("reordering");
      // 커서는 body 에 걸어야 카드 바깥으로 나가도 '옮기는 중' 이 유지된다.
      document.body.classList.add("tile-dragging");

      // 들기 직전 크기와 자리를 재 둔다. 자리표시를 꽂으면 배치가 바뀌므로
      // 반드시 꽂기 전에 재야 한다.
      const r0 = drag.getBoundingClientRect();
      grabX = e.clientX - r0.left;
      grabY = e.clientY - r0.top;

      ph = document.createElement("div");
      ph.className = "tile-ph";
      ph.style.height = r0.height + "px";
      box.insertBefore(ph, drag);

      // 카드를 흐름에서 빼 손에 들린 상태로 만든다. 폭·높이를 고정해 두지
      // 않으면 흐름에서 빠지는 순간 제 크기를 잃는다.
      drag.style.width  = r0.width + "px";
      drag.style.height = r0.height + "px";
      drag.style.left   = r0.left + "px";
      drag.style.top    = r0.top + "px";
      drag.classList.add("dragging");
    }

    // 카드는 포인터를 따라오고, 자리표시만 카드들 사이를 오간다.
    drag.style.left = (e.clientX - grabX) + "px";
    drag.style.top  = (e.clientY - grabY) + "px";

    // 포인터가 놓인 카드를 찾아 그 앞뒤로 자리표시를 옮긴다.
    // 들린 카드는 pointer-events 가 꺼져 있고 자리도 떠 있어 후보에서 뺀다.
    const over = [...box.querySelectorAll(".tile:not(.soon)")].find(t => {
      if(t === drag) return false;
      const r = t.getBoundingClientRect();
      return e.clientX >= r.left && e.clientX <= r.right
          && e.clientY >= r.top  && e.clientY <= r.bottom;
    });
    if(!over) return;
    const r = over.getBoundingClientRect();
    // 한 줄에 하나씩 서는 보기(목록·묶음판)는 위아래로 가른다.
    const after = TILE_VIEW === "list" || TILE_VIEW === "board"
      ? (e.clientY - r.top) > r.height/2
      : (e.clientX - r.left) > r.width/2;
    const ref = after ? over.nextSibling : over;
    if(ref !== ph) box.insertBefore(ph, ref);
  });

  const finish = save => {
    if(!drag) return;
    const wasMoved = moved;
    // 들고 있던 카드를 자리표시가 있던 칸에 내려놓는다. 여기서 정해지는
    // DOM 순서가 곧 저장될 순서다.
    if(ph){
      box.insertBefore(drag, ph);
      ph.remove();
      ph = null;
    }
    drag.classList.remove("dragging");
    drag.removeAttribute("style");     // 들면서 준 width/height/left/top 을 걷는다
    box.classList.remove("reordering");
    document.body.classList.remove("tile-dragging");
    drag = null; moved = false;
    if(!wasMoved) return;              // 그냥 눌렀다 뗀 것 — 링크가 열리게 둔다
    justDragged = true;
    setTimeout(() => { justDragged = false; }, 100);
    if(!save) return;
    if(box.closest(".tg").dataset.gid === "fav"){
      saveTileFavs([...box.querySelectorAll(".tile")].map(t => t.dataset.key));
    }else saveTileOrder();
  };
  box.addEventListener("pointerup", () => finish(true));
  // 끌기가 중간에 끊긴 것(창 밖으로 나감 등)은 저장하지 않는다.
  box.addEventListener("pointercancel", () => finish(false));
}

async function saveTileOrder(){
  // 즐겨찾기에 한 번 더 나온 카드는 뺀다. 그 순서는 saveTileFavs() 가 따로 남긴다.
  const keys = [...document.querySelectorAll('#tiles .tg:not([data-gid="fav"]) .tile:not(.soon)')]
                 .map(t => t.dataset.key);
  // 바꾼 순서를 SYSTEMS 에도 반영한다. 끌어 놓기는 DOM 만 바꾸는데, 이 화면은
  // 로그인·대시보드·마이페이지가 한 페이지라 renderTiles() 가 다시 불릴 일이
  // 많다(로그아웃 후 재로그인, 마이페이지 갔다 오기). SYSTEMS 를 그대로 두면
  // 그때 서버가 처음 준 순서로 되돌아가, DB 는 맞는데 화면만 되돌아간다.
  const at = k => keys.indexOf(k);
  SYSTEMS.sort((a, b) => at(a.key) - at(b.key));
  try{
    await bapi("api/me.php", {method:"PUT", body:JSON.stringify({tile_order:keys})});
    TILE_ORDERED = keys.length > 0;
    paintTileReset();
  }catch(e){
    toast("카드 순서를 저장하지 못했습니다");
  }
}

/* '기본 순서로' 는 늘 보인다. 순서를 바꾼 적이 없으면 흐리게 두고 까닭을 말풍선에 적는다 —
   숨기면 있던 단추가 없어진 것처럼 보인다. */
function paintTileReset(){
  const b = document.getElementById("tileResetBtn");
  b.setAttribute("aria-disabled", TILE_ORDERED ? "false" : "true");
  b.dataset.tip = TILE_ORDERED ? "기본 순서로" : "지금 기본 순서입니다";
}
async function resetTileOrder(){
  if(!TILE_ORDERED) return;
  try{
    await bapi("api/me.php", {method:"PUT", body:JSON.stringify({tile_order:[]})});
  }catch(e){
    toast("되돌리지 못했습니다"); return;
  }
  // 제목순은 서버(board_sort_tiles)가 정하는 규칙이라 같은 기준으로 맞춘다.
  // 거기서 strcmp 를 쓰므로 여기서도 코드포인트 순으로 비교한다 — localeCompare 를
  // 쓰면 브라우저마다 달라져 새로고침했을 때 순서가 바뀌어 보인다.
  SYSTEMS.sort((a,b) => a.label < b.label ? -1 : a.label > b.label ? 1 : 0);
  TILE_ORDERED = false;
  renderTiles();
  toast("카드를 기본 순서로 되돌렸습니다");
}

/* ---- profile save ---- */
function toggleEye(id,btn){
  const el=document.getElementById(id);
  el.type = el.type==="password" ? "text" : "password";
}
async function saveProfile(){
  function v(id){ return document.getElementById(id).value.trim(); }
  const wasForced=!!(current && current.needs_setup);   // 강제 진입(초기 비번 미변경) 상태였는지
  const name=v("pf-name"), email=v("pf-email");
  if(!name){toast("이름을 입력하세요");return;}
  if(!email){toast("이메일을 입력하세요");return;}

  const body={ name, email, color:document.getElementById("pf-color").value };
  const pw=v("pf-pw"); if(pw) body.password=pw;
  const tk=v("pf-token"); if(tk) body.slack_token=tk; // 빈칸이면 미전송=기존 토큰 유지
  // 슬랙 계정 이메일은 빈칸도 보낸다. 토큰과 달리 화면에 원문이 보이므로
  // 비운 것은 '지우기' 라는 뜻이다. 회사 메일과 같으면 서버가 비워서 저장한다.
  body.slack_email=v("pf-slackmail");
  // Gmail: 주소는 빈칸도 보낸다(= 연동 해제). 앱 비밀번호는 빈칸이면 기존 값 유지.
  const gm=v("pf-gmail"), gp=v("pf-gmailpw");
  const gmChanged = gm.toLowerCase() !== (current.gmail_user||"").toLowerCase();
  if(gm && !gp && (gmChanged || !current.has_gmail_pass)){ toast("Gmail 앱 비밀번호도 입력하세요"); return; }
  body.gmail_user=gm;
  if(gp) body.gmail_pass=gp;

  const r=await fetch("api/me.php",{method:"PUT",headers:{"Content-Type":"application/json"},
    body:JSON.stringify(body)});
  if(!r.ok){ toast("저장 실패"); return; }
  current=await r.json();
  renderShell();
  if(current.needs_setup){
    // 아직도 초기 비번 그대로 — 수정 모드 유지하고 계속 안내
    setProfileMode(true);
    toast("초기 비밀번호를 변경해야 계속 사용할 수 있습니다");
  }else if(wasForced){
    // 강제 진입 상태를 막 해소함 — 대시보드로 보내줌
    toast("회원정보가 저장되었습니다");
    showDash();
  }else{
    // 마이페이지에 자발적으로 들어와 수정한 경우 — 보기 모드로 돌아가 그대로 머무름
    setProfileMode(false);
    toast("회원정보가 저장되었습니다");
  }
}

/* =====================================================================
   알림판 — 주요 공지 / 중요 일정
   서버는 api/notices.php, api/notice_file.php, api/events.php, api/admins.php.
   관리자만 쓰는 버튼은 화면에서도 감추지만, 막는 쪽은 언제나 서버다.
   ===================================================================== */

/** JSON 주고받기 한 곳. 서버가 준 error 문구를 그대로 띄운다. */
async function bapi(url, opt){
  const o=Object.assign({headers:{}}, opt||{});
  if(o.body && typeof o.body==="string") o.headers["Content-Type"]="application/json";
  const r=await fetch(url,o);
  let data=null;
  try{ data=await r.json(); }catch(e){}
  if(!r.ok) throw new Error((data&&data.error)||`요청에 실패했습니다 (HTTP ${r.status})`);
  return data;
}

function fmtDate(s){ return (s||"").slice(0,10); }
function fmtDateDot(s){ return fmtDate(s).replace(/-/g,"."); }
function fmtSize(n){
  n=+n||0;
  if(n<1024) return n+"B";
  if(n<1048576) return Math.round(n/1024)+"KB";
  return (n/1048576).toFixed(1)+"MB";
}
/* 본문은 일반 텍스트다. 이스케이프를 먼저 하고, 그 결과에서 주소만 링크로 바꾼다.
   순서를 뒤집으면 만들어 둔 <a> 까지 이스케이프돼 그대로 글자로 보인다. */
function linkify(text){
  return esc(text).replace(/https?:\/\/[^\s<]+/g, u=>
    `<a href="${u}" target="_blank" rel="noopener noreferrer">${u}</a>`);
}
/* 요일까지 붙여 준다. 일정은 "몇 일" 보다 "무슨 요일" 이 먼저 궁금하다. */
const WEEKDAYS=["일","월","화","수","목","금","토"];
function fmtWhen(e){
  const d=new Date(e.starts_on+"T00:00:00");
  let out=`${fmtDateDot(e.starts_on)}(${WEEKDAYS[d.getDay()]})`;
  if(e.ends_on && e.ends_on!==e.starts_on) out+=` ~ ${fmtDateDot(e.ends_on)}`;
  return out;
}

/* ---- 대시보드 위 두 칸 ---- */
let boardTotal=0;
async function loadBoard(){
  try{
    // 칸 안에서 스크롤되므로 몇 건을 받아도 바깥 높이는 그대로다.
    const d=await bapi("api/notices.php?size=20&page=1");
    boardTotal=d.total;
    renderBoardNotices(d.rows);
  }catch(e){
    document.getElementById("board-notices").innerHTML=
      `<div class="panel-empty">공지를 불러오지 못했습니다.<br>${esc(e.message)}</div>`;
  }
  try{
    // 카드가 한 장씩 돌아가므로 넉넉히 받아 둔다. 칸 높이는 그대로다.
    const d=await bapi("api/events.php?scope=upcoming&limit=12");
    renderBoardEvents(d.rows);
  }catch(e){
    document.getElementById("board-events").innerHTML=
      `<div class="panel-empty">일정을 불러오지 못했습니다.<br>${esc(e.message)}</div>`;
  }
}

/* 중요 표시. 맨 위 고정을 없앴으니 순서는 그대로 두고 눈에만 띄게 한다.
   경고 삼각형은 "문제가 생겼다" 로 읽혀서 공지에는 별이 맞다. */
const IMP_ICON=`<svg class="nt-imp" viewBox="0 0 24 24" width="14" height="14" fill="currentColor" role="img" aria-label="중요"><path d="M12 1.8l3.1 6.3 6.9 1-5 4.9 1.2 6.9-6.2-3.3-6.2 3.3L7 14l-5-4.9 6.9-1z"/></svg>`;
/* 첨부 표시. 이모지는 기기마다 모양이 달라 클립을 직접 그린다. */
function clipTag(n){
  if(!n) return "";
  return `<span class="clip" title="첨부 ${n}개">`+
    `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21.4 11.05 12.3 20.2a5.5 5.5 0 0 1-7.8-7.8l9.2-9.2a3.7 3.7 0 0 1 5.2 5.2l-9.1 9.2a1.8 1.8 0 0 1-2.6-2.6l8.5-8.5"/></svg>`+
    `${n}</span>`;
}

function noticeRow(n){
  return `<button class="nt-row${n.is_important?" imp":""}" onclick="openNotice(${n.id})">
      ${n.is_important?IMP_ICON:""}
      <span class="tt" title="${esc(n.title)}">${esc(n.title)}</span>
      ${clipTag(n.file_count)}
      ${n.is_new?`<span class="nt-new">NEW</span>`:""}
      <span class="dt">${fmtDateDot(n.created_at)}</span>
    </button>`;
}

function renderBoardNotices(rows){
  const win=document.getElementById("board-notices");
  if(!rows.length){
    win.innerHTML=`<div class="slide-track"><div class="panel-empty">아직 올라온 공지가 없습니다.</div></div>`;
    noticeSlider.stop();
    return;
  }
  win.innerHTML=`<div class="slide-track">`+rows.map(noticeRow).join("")+`</div>`;
  noticeSlider.reset();
}

/* ---- 자동 세로 슬라이딩 ----
   맨 윗줄을 한 칸 위로 밀어 올린 뒤 맨 아래로 옮겨 붙인다. 목록을 복제하지
   않으므로 줄이 늘어도 DOM 이 두 배가 되지 않는다.

   한 칸 옮기는 일이 끝났는지는 transitionend 로 알지만, 그것만 믿으면 안 된다.
   창이 숨어 있으면(다른 화면에 가 있을 때) 전이가 아예 시작되지 않아 이벤트가
   영영 안 오고, 그러면 busy 가 풀리지 않아 슬라이더가 멎는다. 시간 제한을 같이 건다. */
const SLIDE_MS=550;
function makeSlider(winId, interval, navId, onMove){
  let timer=null, busy=false, paused=false, pos=0;
  const calm=window.matchMedia("(prefers-reduced-motion: reduce)");

  const win  =()=>document.getElementById(winId);
  const track=()=>{ const w=win(); return w && w.querySelector(".slide-track"); };
  const nav  =()=>navId ? document.getElementById(navId) : null;

  /** 읽는 중에 바뀌면 안 된다 — 올려 두거나 초점이 들어오면 멈춘다.
      목록을 다시 그릴 때마다 창이 새로 생길 수 있어 그때마다 걸어 준다.
      이동 단추는 머리말에 붙박이라 한 번만 걸면 된다. */
  function bind(){
    const w=win();
    if(w && !w.dataset.slideBound){
      w.dataset.slideBound="1";
      ["mouseenter","focusin"].forEach(ev=>w.addEventListener(ev,()=>{paused=true;}));
      ["mouseleave","focusout"].forEach(ev=>w.addEventListener(ev,()=>{paused=false;}));
    }
    const n=nav();
    if(n && !n.dataset.slideBound){
      n.dataset.slideBound="1";
      n.querySelectorAll("[data-dir]").forEach(b=>
        b.addEventListener("click",()=>manual(parseInt(b.dataset.dir,10))));
      ["mouseenter","focusin"].forEach(ev=>n.addEventListener(ev,()=>{paused=true;}));
      ["mouseleave","focusout"].forEach(ev=>n.addEventListener(ev,()=>{paused=false;}));
    }
  }

  function count(){ const t=track(); return t ? t.children.length : 0; }
  function hasMore(){
    const w=win(), t=track();
    return !!(w && t && t.scrollHeight - w.clientHeight > 2);
  }

  /** 지금 맨 위에 있는 게 몇 번째인지 보여 준다. 다 보이면 단추째 감춘다. */
  function paint(){
    // 창 바깥에 따로 그려 두는 것(일정 점판)이 있으면 먼저 알린다.
    if(onMove) onMove(pos);
    const n=nav();
    if(!n) return;
    // 넘길 게 없으면 화살표와 숫자만 감춘다. 칸 자체를 숨기면 안 된다 —
    // 일정 위젯은 이 요소가 곧 칸이다.
    const many = hasMore() && count() > 1;
    n.classList.toggle("no-more", !many);
    const label=n.querySelector(".pos");
    if(label) label.textContent = many ? (pos+1)+" / "+count() : "";
  }

  /**
   * 한 칸 옮긴다. dir 이 1 이면 다음, -1 이면 이전.
   *
   * 다음은 맨 윗줄을 위로 민 뒤 맨 뒤로 옮겨 붙이고,
   * 이전은 맨 뒷줄을 먼저 앞에 붙여 놓고 위로 밀린 상태에서 제자리로 내린다.
   * 어느 쪽이든 목록을 복제하지 않는다.
   */
  function move(dir){
    const w=win(), t=track();
    if(busy || !w || !t || t.children.length<2) return;
    if(w.offsetParent===null) return;   // 숨어 있으면 건너뛴다
    if(!hasMore()) return;              // 다 보이면 옮길 것도 없다

    busy=true;
    moveSlide(t, dir);

    const n=count();
    pos=((pos + dir) % n + n) % n;
    paint();
  }

  /** 한 줄씩 위로 밀어 올린다(공지). */
  function moveSlide(t, dir){
    const gap=parseFloat(getComputedStyle(t).rowGap)||0;
    const ease=`transform ${SLIDE_MS}ms cubic-bezier(.4,0,.2,1)`;

    let settled=false, fin;
    const finish=(moveFirstToEnd)=>()=>{
      if(settled) return;
      settled=true;
      t.removeEventListener("transitionend",fin);
      t.style.transition="none";
      t.style.transform="none";
      if(moveFirstToEnd) t.appendChild(moveFirstToEnd);
      void t.offsetHeight;   // 되돌린 위치를 즉시 반영(깜빡임 방지)
      busy=false;
    };

    if(dir > 0){
      const first=t.children[0];
      const h=first.getBoundingClientRect().height+gap;
      fin=finish(first);
      t.addEventListener("transitionend",fin);
      setTimeout(fin, SLIDE_MS+250);     // 전이가 안 와도 반드시 풀린다
      t.style.transition=ease;
      t.style.transform=`translateY(-${h}px)`;
    }else{
      const last=t.children[t.children.length-1];
      t.insertBefore(last, t.children[0]);
      const h=last.getBoundingClientRect().height+gap;
      t.style.transition="none";
      t.style.transform=`translateY(-${h}px)`;
      void t.offsetHeight;               // 밀린 상태를 먼저 확정한 뒤 되돌려야 움직인다
      fin=finish(null);
      t.addEventListener("transitionend",fin);
      setTimeout(fin, SLIDE_MS+250);
      t.style.transition=ease;
      t.style.transform="none";
    }
  }

  /** 시계가 부르는 쪽. 마우스를 올려 두면 건너뛴다. */
  function tick(){ if(!paused) move(1); }

  /** 사람이 누른 쪽. 올려 둔 상태여도 움직이고, 타이머를 다시 센다 —
      누르자마자 자동으로 또 넘어가면 두 칸이 지나간 것처럼 보인다. */
  function manual(dir){ move(dir); start(); }

  function start(){
    stop();
    if(calm.matches) return;   // 움직임을 줄여 달라고 했으면 자동으로는 돌리지 않는다
    timer=setInterval(tick, interval);
  }
  function stop(){ if(timer){ clearInterval(timer); timer=null; } }

  return {
    reset(){
      bind();
      const t=track();
      if(t){ t.style.transition="none"; t.style.transform="none"; }
      busy=false; paused=false; pos=0;
      paint();
      start();
    },
    stop(){ stop(); const n=nav(); if(n) n.classList.add("no-more"); }
  };
}
const noticeSlider=makeSlider("board-notices", 3600, "nt-nav");
const eventSlider =makeSlider("board-events-list", 4200, "ev-nav", paintPix);

/* 한 번에 한 건씩, 크게 보여 준다. 왼쪽 D-day 는 달력 한 장 모양으로 두르고
   (위쪽 굵은 띠 + 고리 두 개) 오른쪽에 제목과 날짜를 놓는다.
   카드로 감싸지는 않는다 — 바탕을 깔면 그 칸만 무겁게 튄다. */
/* D-day 를 통째로 점으로 찍는다(3×5 픽셀 글자).

   판은 다섯 글자 자리로 붙박이다 — D-3 이든 D-128 이든 점 개수와 판 크기가
   같아서, 넘어갈 때 글자만 바뀌고 판은 그대로 있는 것처럼 보인다.
   켜진 점만 일정 종류 색을 입고 꺼진 점은 언제나 같은 색이라, 색이 바뀌는 것이
   곧 '무슨 일정인지' 가 된다. */
/* 3칸 × 7줄 픽셀 글자. 5줄짜리보다 세로로 길어 판을 꽉 채운다. */
const PIX_FONT={
  "0":"111101101101101101111","1":"010110010010010010111","2":"111001001111100100111",
  "3":"111001001111001001111","4":"101101101111001001001","5":"111100100111001001111",
  "6":"111100100111101101111","7":"111001001001001001001","8":"111101101111101101111",
  "9":"111101101111001001111",
  "D":"110101101101101101110","A":"010101101111101101101","Y":"101101101010010010010",
  "N":"101101111111111101101","O":"111101101101101101111","W":"101101101101111111101",
  "-":"000000000111000000000","+":"000000010111010000000"," ":"000000000000000000000"
};
/* 판은 점으로만 이루어진 네모다 — 테두리도 고리도 없다.
   글자가 놓이는 칸 바깥에도 꺼진 점을 깔아 판 전체를 채운다. */
const PIX_GW=3, PIX_GH=7;                  // 글자 한 자의 칸 수
const PIX_CELLS=5;                         // 글자 자리 수(붙박이)
// 여백은 위아래·좌우 한 줄씩만. 나머지는 글자가 차지한다.
const PIX_PAD_X=1, PIX_PAD_Y=1;
const PIX_W=PIX_CELLS*(PIX_GW+1)-1+PIX_PAD_X*2;
const PIX_H=PIX_GH+PIX_PAD_Y*2;

/** 점으로 찍을 수 있는 글자로 바꾼다. 한글은 못 찍으므로 짧은 말로 옮긴다. */
function pixText(label){
  if(label==="진행중") return "NOW";
  const t=String(label).toUpperCase().replace(/[^0-9A-Z+-]/g,"");
  return t.slice(0, PIX_CELLS) || "?";
}

/* 점 하나하나는 한 번만 그려 두고, 일정이 바뀌면 켜짐/꺼짐만 갈아 끼운다.
   DOM 을 새로 만들지 않으므로 판은 그 자리에 가만히 있고 글자만 바뀐다.
   fill 에 전이를 걸어 뒀으니 바뀌는 점만 스르르 물든다. */
function pixSkeleton(){
  let dots="";
  for(let y=0;y<PIX_H;y++) for(let x=0;x<PIX_W;x++){
    dots+=`<rect class="off" x="${x+0.12}" y="${y+0.12}" `+
          `width="0.76" height="0.76" rx="0.16"/>`;
  }
  return `<svg class="pix" viewBox="0 0 ${PIX_W} ${PIX_H}" aria-hidden="true">${dots}</svg>`;
}

/** 글자 덩어리의 가로 자리 — 가운데에 놓였을 때의 왼쪽 끝과 폭(점 칸) */
function pixSpan(txt){
  // 글자 수가 아니라 '점 칸' 으로 가운데를 잡는다. 칸 단위로 맞추면
  // D-43 처럼 네 글자일 때 한쪽으로 한 칸 치우친다.
  const cols=txt.length*(PIX_GW+1)-1;                 // 글자 3칸 + 사이 1칸
  const x0=PIX_PAD_X+Math.round((PIX_CELLS*(PIX_GW+1)-1-cols)/2);
  return {x0, cols};
}

/** 켜야 할 점의 자리(판 전체를 훑은 일련번호).
    shift 만큼 가운데에서 옆으로 민다 — 판 밖으로 나간 점은 버린다. */
function pixOnMap(label, shift=0){
  const txt=pixText(label);
  const {x0}=pixSpan(txt);
  const on=new Set();
  for(let c=0;c<txt.length;c++){
    const g=PIX_FONT[txt[c]]||PIX_FONT[" "];
    for(let i=0;i<PIX_GW*PIX_GH;i++){
      if(g[i]!=="1") continue;
      const x=i%PIX_GW, y=(i-x)/PIX_GW;
      const px=x0+c*(PIX_GW+1)+x+shift;
      if(px<0 || px>=PIX_W) continue;
      on.add((y+PIX_PAD_Y)*PIX_W + px);
    }
  }
  return on;
}

/* 전광판처럼 글자가 오른쪽 밖에서 흘러 들어와 가운데에 멈추고,
   잠시 머문 뒤 왼쪽으로 빠져나갔다가 다시 들어온다.
   한 칸씩 끊어 움직인다 — 매끄럽게 미끄러지면 점판이 아니라 그림처럼 보인다.
   움직임을 줄여 달라고 했으면 흐르지 않고 가운데에 바로 찍는다. */
const PIX_STEP_MS=70, PIX_HOLD_MS=3000;
const pixCalm=window.matchMedia("(prefers-reduced-motion: reduce)");
let pixTimer=null;
function pixRun(box, label){
  clearTimeout(pixTimer);
  const rects=box.querySelectorAll("rect");
  const draw=s=>{
    const on=pixOnMap(label, s);
    for(let k=0;k<rects.length;k++) rects[k].setAttribute("class", on.has(k) ? "on" : "off");
  };
  if(pixCalm.matches){ draw(0); return; }
  box.classList.add("marquee");
  const {x0, cols}=pixSpan(pixText(label));
  const from=PIX_W-x0, to=-(x0+cols);   // 오른쪽 끝 바로 밖 → 왼쪽 끝 바로 밖
  let s=from;
  const step=()=>{
    draw(s);
    const wait = s===0 ? PIX_HOLD_MS : PIX_STEP_MS;
    s = s===to ? from : s-1;
    pixTimer=setTimeout(step, wait);
  };
  step();
}

/** 지금 보고 있는 일정에 맞춰 판을 다시 칠한다. */
let evRows=[];
function paintPix(i){
  const e=evRows[i], box=document.getElementById("ev-pix");
  if(!e || !box) return;
  box.className="ev-pix k-"+(e.color||e.kind.key)+(e.heat==="today" ? " today" : "");
  box.setAttribute("aria-label", e.dday_label);
  pixRun(box, e.dday_label);
}

function renderBoardEvents(rows){
  const box=document.getElementById("board-events");
  if(!rows.length){
    box.innerHTML=`<div class="panel-empty">다가오는 일정이 없습니다.</div>`;
    clearTimeout(pixTimer);
    eventSlider.stop();
    return;
  }
  // 점판은 칸 바깥에 고정해 두고 글자만 창 안에서 넘어간다.
  evRows=rows;
  box.innerHTML=
    `<div class="ev-wrap">`+
      `<div class="ev-pix" id="ev-pix" role="img">${pixSkeleton()}</div>`+
      `<div class="slide-win" id="board-events-list"><div class="slide-track">`+
        rows.map(e=>`
          <div class="ev-text">
            <div class="nm" title="${esc(e.title)}"><i class="ki" title="${esc(e.kind.label)}">${e.kind.icon}</i>${esc(e.title)}</div>
            <div class="sub" title="${esc(fmtWhen(e))}${e.place?" | "+esc(e.place):""}">${esc(fmtWhen(e))}${e.place?` <em>|</em> `+esc(e.place):""}</div>
          </div>`).join("")+
      `</div></div>`+
    `</div>`;
  eventSlider.reset();
  maybeCelebrate(rows);
}

/* =====================================================================
   오늘 경사 일정이 있으면 들어올 때 한 번 폭죽을 터뜨린다.

   한 번 터지고 끝나므로 canvas 를 써도 화면에 부담이 남지 않는다 —
   마지막 알갱이가 사라지면 canvas 를 지우고 리스너까지 뗀다.
   날씨 배경(.wx-fx)과 달리 계속 도는 것이 아니라서 canvas 를 골랐다.
   CSS 로는 알갱이 200개를 각각 다른 포물선으로 던질 수 없다.
   ===================================================================== */
const BOOM_COLORS = ["#FF5E8A", "#FFC24B", "#5FD8A2", "#79B0FF", "#C98FE8", "#FF9457"];

/* 무엇을 축하하는지 함께 띄운다. 폭죽만 터지면 왜 터지는지 모른다.
   여러 건이면 두 줄까지 보여 주고 나머지는 '외 N건' 으로 줄인다. */
function hailCard(titles, cap){
  if(!titles.length) return null;
  const box = document.createElement("div");
  box.className = "fx-hail";
  const rest = titles.length - 2;
  box.innerHTML =
    `<div class="fx-card" role="status">` +
      `<span class="fx-cap">${esc(cap || "🎉 축하합니다")}</span>` +
      titles.slice(0, 2).map(t => `<strong>${esc(t)}</strong>`).join("") +
      (rest > 0 ? `<span class="fx-more">외 ${rest}건</span>` : "") +
    `</div>`;
  document.body.appendChild(box);
  setTimeout(() => box.remove(), 3600);
  return box;
}

function celebrate(titles, cap){
  hailCard(titles || [], cap);
  // 움직임을 줄여 달라고 한 사람에게는 알림 카드만 띄우고 폭죽은 건너뛴다.
  if(window.matchMedia("(prefers-reduced-motion: reduce)").matches) return;

  const cv = document.createElement("canvas");
  cv.className = "fx-boom";
  cv.setAttribute("aria-hidden", "true");
  document.body.appendChild(cv);

  const ctx = cv.getContext("2d");
  const dpr = Math.min(window.devicePixelRatio || 1, 2);
  function size(){
    cv.width  = innerWidth  * dpr;
    cv.height = innerHeight * dpr;
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
  }
  size();
  addEventListener("resize", size);

  const P = [];            // 불꽃 알갱이
  const C = [];            // 색종이
  const G = 0.00042;       // 중력 (px/ms²)
  const pick = () => BOOM_COLORS[(Math.random() * BOOM_COLORS.length) | 0];

  function burst(x, y, n, spd){
    for(let i = 0; i < n; i++){
      const a = Math.random() * Math.PI * 2;
      const v = spd * (0.35 + Math.random() * 0.65);
      P.push({x, y, vx: Math.cos(a) * v, vy: Math.sin(a) * v, c: pick(),
              r: 1.2 + Math.random() * 2.0, life: 950 + Math.random() * 750, age: 0});
    }
  }
  function confetti(n){
    for(let i = 0; i < n; i++){
      C.push({x: Math.random() * innerWidth, y: -20 - Math.random() * 240,
              vx: (Math.random() - .5) * 0.05, vy: 0.07 + Math.random() * 0.09,
              w: 4 + Math.random() * 5, h: 7 + Math.random() * 7, c: pick(),
              rot: Math.random() * Math.PI, vr: (Math.random() - .5) * 0.006,
              life: 3400, age: 0});
    }
  }

  // 세 번에 나눠 터뜨린다. 한꺼번에 터뜨리면 '펑' 한 번으로 끝나 심심하다.
  const H = Math.min(innerHeight * 0.42, 300);
  burst(innerWidth * 0.26, H,        74, 0.42);
  setTimeout(() => burst(innerWidth * 0.72, H * 0.82, 66, 0.38), 360);
  setTimeout(() => burst(innerWidth * 0.49, H * 1.10, 80, 0.45), 760);
  confetti(90);

  let prev = performance.now();
  (function tick(now){
    const dt = Math.min(now - prev, 48);      // 탭을 다녀오면 dt 가 튄다
    prev = now;
    ctx.clearRect(0, 0, innerWidth, innerHeight);

    for(let i = P.length - 1; i >= 0; i--){
      const p = P[i];
      p.age += dt;
      if(p.age > p.life){ P.splice(i, 1); continue; }
      p.vy += G * dt;  p.vx *= 0.995;  p.vy *= 0.995;
      p.x  += p.vx * dt;  p.y += p.vy * dt;
      // 알갱이 하나를 점이 아니라 짧은 꼬리로 긋는다. 점만 찍으면 흩뿌린
      // 색종이처럼 보이고, 꼬리가 있어야 터져 나가는 불꽃으로 읽힌다.
      ctx.globalAlpha = Math.max(0, 1 - p.age / p.life);
      ctx.strokeStyle = p.c;
      ctx.lineWidth = p.r * 1.7;
      ctx.lineCap = "round";
      ctx.beginPath();
      ctx.moveTo(p.x - p.vx * 26, p.y - p.vy * 26);
      ctx.lineTo(p.x, p.y);
      ctx.stroke();
    }
    for(let i = C.length - 1; i >= 0; i--){
      const c = C[i];
      c.age += dt;
      if(c.age > c.life || c.y > innerHeight + 40){ C.splice(i, 1); continue; }
      c.vy += G * dt * 0.25;
      c.x  += c.vx * dt + Math.sin((c.age + i * 90) / 420) * 0.35;   // 좌우로 나풀
      c.y  += c.vy * dt;
      c.rot += c.vr * dt;
      ctx.globalAlpha = Math.min(1, Math.max(0, (c.life - c.age) / 700));
      ctx.save(); ctx.translate(c.x, c.y); ctx.rotate(c.rot);
      ctx.fillStyle = c.c; ctx.fillRect(-c.w / 2, -c.h / 2, c.w, c.h); ctx.restore();
    }

    if(P.length || C.length) requestAnimationFrame(tick);
    else { removeEventListener("resize", size); cv.remove(); }
  })(prev);
}

/* 들어올 때 한 번만. 화면 안을 돌아다니다 대시보드로 돌아와도, 새로고침을
   해도 다시 터지지 않게 이 창(sessionStorage)에 오늘 날짜로 표를 남긴다.
   창을 새로 열거나 다시 로그인하면 그날 처음으로 치고 한 번 더 보여 준다. */
function maybeCelebrate(rows){
  // 터뜨릴 날인지는 서버가 정해서 cheer 로 실어 준다(board_decorate_event).
  //   today = 바로 오늘 / early = 그날이 주말·공휴일이라 오늘 미리
  const hits = rows.filter(e => e.cheer === "today" || e.cheer === "early");
  if(!hits.length) return;
  // 여러 건이면 첫 건의 문구를 쓴다. 종류가 섞이는 날은 드물고,
  // 문구를 여러 줄 쌓으면 정작 일정 이름이 눈에 안 들어온다.
  const cap = hits[0].cheer_cap;

  const d = new Date();                       // 현지 날짜로 잡는다.
  const key = "iw-boom-" + d.getFullYear() + "-" +
              String(d.getMonth() + 1).padStart(2, "0") + "-" +
              String(d.getDate()).padStart(2, "0");
  try{
    if(sessionStorage.getItem(key)) return;
    sessionStorage.setItem(key, "1");
  }catch(_){ /* 저장을 못 하는 창이어도 한 번은 보여 준다 */ }

  // 화면이 자리 잡은 뒤에
  setTimeout(() => celebrate(hits.map(e => e.title), cap), 450);
}

/* ---- 공지 목록 ---- */
let nlPage=1;
async function showNotices(page){
  nlPage=page||1;
  showView("view-notices");
  const list=document.getElementById("nl-list");
  list.innerHTML=`<div class="panel-empty">불러오는 중…</div>`;
  document.getElementById("nl-pager").innerHTML="";
  try{
    const d=await bapi(`api/notices.php?size=10&page=${nlPage}`);
    if(!d.rows.length){
      list.innerHTML=`<div class="panel-empty">아직 올라온 공지가 없습니다.</div>`;
      return;
    }
    list.innerHTML=d.rows.map(n=>`
      <button class="nl${n.is_important?" imp":""}" onclick="openNotice(${n.id})">
        ${n.is_important?IMP_ICON:""}
        <span class="tt">${esc(n.title)}</span>
        ${clipTag(n.file_count)}
        ${n.is_new?`<span class="nt-new">NEW</span>`:""}
        <span class="who">${esc(n.author_name)}</span>
        <span class="dt">${fmtDateDot(n.created_at)}</span>
        <span class="vw">${n.view_count}회</span>
      </button>`).join("");

    const pages=Math.max(1,Math.ceil(d.total/d.size));
    document.getElementById("nl-pager").innerHTML=
      `<button class="btn-sm" onclick="showNotices(${nlPage-1})"${nlPage<=1?" disabled":""}>이전</button>`+
      `<span>${nlPage} / ${pages} · 전체 ${d.total}건</span>`+
      `<button class="btn-sm" onclick="showNotices(${nlPage+1})"${nlPage>=pages?" disabled":""}>다음</button>`;
  }catch(e){
    list.innerHTML=`<div class="panel-empty">${esc(e.message)}</div>`;
  }
}

/* ---- 공지 상세 — 가운데 팝업 ---- */
let ndId=0;
function closeNoticeModal(){ document.getElementById("nd-modal").classList.add("hidden"); }

async function openNotice(id){
  ndId=id;
  document.getElementById("nd-modal").classList.remove("hidden");
  document.getElementById("nd-admin-btns").innerHTML="";
  const card=document.getElementById("nd-card");
  card.innerHTML=`<div class="panel-empty">불러오는 중…</div>`;
  try{
    const d=await bapi(`api/notices.php?id=${id}`);
    const n=d.notice;
    card.innerHTML=`
      <h2>${n.is_important?IMP_ICON+" ":""}${esc(n.title)}</h2>
      <div class="detail-meta">
        <span>${esc(n.author_name)}</span>
        <span>${esc(n.created_at)}</span>
        ${n.updated_at?`<span>수정 ${esc(n.updated_at)}</span>`:""}
        <span>조회 ${n.view_count}</span>
        ${n.window.label?`<span class="win win-${n.window.state}">${esc(n.window.label)}</span>`:""}
      </div>
      <div class="detail-body">${linkify(n.body)}</div>
      ${n.files.length?`
        <div class="files">
          <h3>첨부파일 ${n.files.length}개</h3>
          ${n.files.map(f=>`
            <a class="file" href="api/notice_file.php?id=${f.id}" target="_blank" rel="noopener">
              <span>📎</span><span>${esc(f.orig_name)}</span>
              <span class="sz">${fmtSize(f.file_size)}</span>
            </a>`).join("")}
        </div>`:""}`;
    if(d.can_edit){
      document.getElementById("nd-admin-btns").innerHTML=
        `<button class="btn-sm" onclick="openNoticeDrawer(${n.id})">수정</button> `+
        `<button class="btn-sm danger" onclick="deleteNotice(${n.id})">삭제</button> `;
    }
  }catch(e){
    card.innerHTML=`<div class="panel-empty">${esc(e.message)}</div>`;
  }
}

async function deleteNotice(id){
  if(!confirm("이 공지를 삭제할까요? 첨부파일도 함께 지워지고 되돌릴 수 없습니다.")) return;
  try{
    await bapi(`api/notices.php?id=${id}`,{method:"DELETE"});
    closeNoticeModal();
    toast("공지를 삭제했습니다");
    refreshAfterNotice();
  }catch(e){ toast(e.message); }
}

/* ---- 공지 작성 / 수정 ---- */
let neId=0;          // 0 이면 새 글
let nePending=[];    // 아직 서버로 안 보낸 파일(새 글일 때는 저장 후에 올린다)

function openNoticeDrawer(id){
  neId=id||0;
  nePending=[];
  // 상세 팝업 위에 드로어가 겹치면 어지럽다. 수정으로 들어오면 팝업은 닫는다.
  closeNoticeModal();
  document.getElementById("ne-modal").classList.remove("hidden");
  document.getElementById("ne-err").classList.add("hidden");
  document.getElementById("ne-title").textContent=neId?"공지 수정":"새 공지";
  document.getElementById("ne-files").value="";

  if(!neId){
    ["ne-subject","ne-body","ne-from","ne-to"].forEach(k=>document.getElementById(k).value="");
    document.getElementById("ne-important").checked=false;
    renderNeFiles([]);
    document.getElementById("ne-subject").focus();
    return;
  }
  bapi(`api/notices.php?id=${neId}`).then(d=>{
    const n=d.notice;
    document.getElementById("ne-subject").value=n.title;
    document.getElementById("ne-body").value=n.body;
    document.getElementById("ne-from").value=n.starts_on||"";
    document.getElementById("ne-to").value=n.ends_on||"";
    document.getElementById("ne-important").checked=n.is_important;
    renderNeFiles(n.files);
  }).catch(e=>toast(e.message));
}

function closeNoticeDrawer(){
  document.getElementById("ne-modal").classList.add("hidden");
}

/** 공지를 고친 뒤 지금 보고 있는 화면만 다시 그린다. */
function refreshAfterNotice(){
  const manage=!document.getElementById("view-manage").classList.contains("hidden");
  const list  =!document.getElementById("view-notices").classList.contains("hidden");
  if(manage)     showManage("notices");
  else if(list)  showNotices(nlPage);
  else           loadBoard();
}

/* 저장된 첨부(지울 수 있음)와 아직 안 올린 파일(뺄 수 있음)을 한 줄씩 보여 준다. */
function renderNeFiles(saved){
  document.getElementById("ne-filelist").innerHTML=
    saved.map(f=>`
      <div class="file">
        <span>📎</span><span>${esc(f.orig_name)}</span>
        <span class="sz">${fmtSize(f.file_size)}</span>
        <button class="rm" onclick="deleteNoticeFile(${f.id})" title="삭제">&times;</button>
      </div>`).join("")+
    nePending.map((f,i)=>`
      <div class="file" style="border-style:dashed">
        <span>📎</span><span>${esc(f.name)}</span>
        <span class="sz">${fmtSize(f.size)} · 저장 시 올라감</span>
        <button class="rm" onclick="dropPendingFile(${i})" title="빼기">&times;</button>
      </div>`).join("");
}

function dropPendingFile(i){
  nePending.splice(i,1);
  if(neId) bapi(`api/notices.php?id=${neId}`).then(d=>renderNeFiles(d.notice.files));
  else renderNeFiles([]);
}

document.getElementById("ne-files").addEventListener("change", function(){
  nePending=nePending.concat(Array.prototype.slice.call(this.files));
  this.value="";
  if(neId) bapi(`api/notices.php?id=${neId}`).then(d=>renderNeFiles(d.notice.files));
  else renderNeFiles([]);
});

async function deleteNoticeFile(fileId){
  if(!confirm("첨부파일을 삭제할까요?")) return;
  try{
    await bapi(`api/notice_file.php?id=${fileId}`,{method:"DELETE"});
    const d=await bapi(`api/notices.php?id=${neId}`);
    renderNeFiles(d.notice.files);
    toast("첨부파일을 삭제했습니다");
  }catch(e){ toast(e.message); }
}

async function saveNotice(){
  const err=document.getElementById("ne-err");
  const btn=document.getElementById("ne-save");
  err.classList.add("hidden");
  btn.disabled=true;
  try{
    const body=JSON.stringify({
      title:document.getElementById("ne-subject").value.trim(),
      body:document.getElementById("ne-body").value.trim(),
      starts_on:document.getElementById("ne-from").value,
      ends_on:document.getElementById("ne-to").value,
      is_important:document.getElementById("ne-important").checked
    });
    // 새 글은 먼저 저장해 번호를 받은 뒤 파일을 붙인다. 업로드가 실패해도 글은 남는다.
    const res=neId
      ? await bapi(`api/notices.php?id=${neId}`,{method:"PUT",body})
      : await bapi("api/notices.php",{method:"POST",body});
    const id=res.id;

    // 첨부가 실패해도 글은 이미 저장됐다. 그때는 드로어를 닫지 않고
    // 그 글의 수정 상태로 남겨 이유를 보여 준다 — 토스트는 2초면 사라져서
    // "첨부가 왜 안 되지" 로 끝나 버린다.
    if(nePending.length){
      const fd=new FormData();
      nePending.forEach(f=>fd.append("files[]",f));
      let up;
      try{
        up=await bapi(`api/notice_file.php?notice_id=${id}`,{method:"POST",body:fd});
      }catch(upErr){
        neId=id;
        document.getElementById("ne-title").textContent="공지 수정";
        err.textContent="글은 저장했지만 첨부에 실패했습니다.\n"+upErr.message;
        err.classList.remove("hidden");
        refreshAfterNotice();
        return;
      }
      if(up.errors && up.errors.length){
        neId=id;
        document.getElementById("ne-title").textContent="공지 수정";
        err.textContent="글은 저장했지만 일부 첨부에 실패했습니다.\n"+up.errors.join("\n");
        err.classList.remove("hidden");
        nePending=[];
        renderNeFiles(up.files||[]);
        refreshAfterNotice();
        return;
      }
    }
    nePending=[];
    closeNoticeDrawer();
    toast(neId?"공지를 수정했습니다":"공지를 등록했습니다");
    refreshAfterNotice();
    openNotice(id);
  }catch(e){
    err.textContent=e.message;
    err.classList.remove("hidden");
  }finally{
    btn.disabled=false;
  }
}

/* ---- 포털 관리 ---- */
function showManage(tab){
  showView("view-manage");
  document.querySelectorAll("[data-mtab]").forEach(b=>
    b.setAttribute("aria-selected", String(b.dataset.mtab===tab)));
  const box=document.getElementById("mg-body");
  box.innerHTML=`<div class="panel-empty">불러오는 중…</div>`;
  if(tab==="events")  return renderManageEvents(box);
  if(tab==="notices") return renderManageNotices(box);
  if(tab==="tiles")   return renderManageTiles(box);
  if(tab==="deploy")  return renderManageDeploy(box);
  if(tab==="bot") return renderManageBot(box);
  return renderManageAdmins(box);
}

async function renderManageEvents(box){
  try{
    const d=await bapi("api/events.php?scope=all");
    box.innerHTML=
      `<div class="page-head" style="padding:0 0 14px">
         <span style="flex:1"></span>
         <button class="btn-sm" onclick="openEventModal(0)">+ 일정 등록</button>
         <button class="btn-sm" onclick="openKwModal()">설정</button>
       </div>`+
      (d.rows.length?`<div class="list-card">`+d.rows.map(e=>`
        <div class="mrow">
          <span class="dday heat-${e.heat}" style="min-width:64px;text-align:center">${esc(e.dday_label)}</span>
          <span class="tt">
            <div class="nm">${esc(e.title)}</div>
            <div class="sub">${esc(fmtWhen(e))}${e.place?" · "+esc(e.place):""}${e.memo?" · "+esc(e.memo):""}</div>
          </span>
          <span class="btns">
            <button class="btn-sm" onclick="openEventModal(${e.id})">수정</button>
            <button class="btn-sm danger" onclick="deleteEvent(${e.id})">삭제</button>
          </span>
        </div>`).join("")+`</div>`
      :`<div class="list-card"><div class="panel-empty">등록된 일정이 없습니다.</div></div>`);
  }catch(e){ box.innerHTML=`<div class="panel-empty">${esc(e.message)}</div>`; }
}

async function renderManageNotices(box){
  try{
    // 관리 화면에서만 예약·종료된 공지까지 본다.
    const d=await bapi("api/notices.php?scope=manage&size=50&page=1");
    box.innerHTML=
      `<div class="page-head" style="padding:0 0 14px">
         <span style="flex:1"></span>
         <button class="btn-sm" onclick="openNoticeDrawer(0)">+ 새 공지</button>
       </div>`+
      (d.rows.length?`<div class="list-card">`+d.rows.map(n=>`
        <div class="mrow${n.window.state==='ended'?" dim":""}">
          <span class="tt">
            <div class="nm${n.is_important?" imp":""}">${n.is_important?IMP_ICON+" ":""}${esc(n.title)}
              ${n.window.label?`<span class="win win-${n.window.state}">${esc(n.window.label)}</span>`:""}</div>
            <div class="sub">${esc(n.author_name)} · ${fmtDateDot(n.created_at)} · 조회 ${n.view_count}${n.file_count?` · 첨부 ${n.file_count}`:""}</div>
          </span>
          <span class="btns">
            <button class="btn-sm" onclick="openNotice(${n.id})">보기</button>
            <button class="btn-sm" onclick="openNoticeDrawer(${n.id})">수정</button>
            <button class="btn-sm danger" onclick="deleteNotice(${n.id})">삭제</button>
          </span>
        </div>`).join("")+`</div>`
      :`<div class="list-card"><div class="panel-empty">등록된 공지가 없습니다.</div></div>`);
  }catch(e){ box.innerHTML=`<div class="panel-empty">${esc(e.message)}</div>`; }
}

/* ===================================================================
 * 카드 묶음 관리 (관리자)
 *
 * 여기서 바꾸는 것은 **전사 공통**이다 — 묶음, 묶음 순서, 카드 소속.
 * 묶음 안에서 카드를 늘어놓는 순서는 사람마다 다르고 대시보드에서 정한다.
 * 두 축을 한 화면에 섞지 않는다. 섞으면 관리자가 자기 순서를 고치려다
 * 전 직원의 배치를 바꾼다.
 *
 * 끌어 놓기는 여기서는 HTML5 draggable 을 쓴다. 대시보드 카드가 <a> 라
 * 포인터 이벤트로 직접 다뤄야 했던 것과 달리, 여기 줄은 그냥 <div> 라
 * 브라우저가 해 주는 것을 그대로 쓰는 편이 코드가 훨씬 적다.
 * =================================================================== */
let TG = null;      // { groups, assign, systems, default_name }

async function renderManageTiles(box){
  try{
    TG = await bapi("api/tile_groups.php");
  }catch(e){ box.innerHTML = `<div class="panel-empty">${esc(e.message)}</div>`; return; }
  drawManageTiles(box);
}

function drawManageTiles(box){
  const byKey = {};
  TG.systems.forEach(s => byKey[s.key] = s);

  const chip = k => {
    const s = byKey[k];
    if(!s) return "";
    return `<div class="tgm-chip" draggable="true" data-key="${esc(k)}">
              <i style="background:${esc(s.color || "#5A667F")}"></i>${esc(s.label)}
            </div>`;
  };

  const inGroup = gid => TG.systems.filter(s => (TG.assign[s.key] || null) === gid).map(s => s.key);
  const ungrouped = TG.systems.filter(s => !TG.assign[s.key]).map(s => s.key);

  box.innerHTML =
    `<div class="hintline" style="margin-bottom:14px">
       여기서 바꾼 묶음은 <b>모든 사람의 첫 화면</b>에 그대로 보입니다.
       묶음 안에서 카드를 늘어놓는 순서는 사람마다 달라서, 각자 대시보드에서 끌어 정합니다.
     </div>
     <div class="tgm" id="tgm">` +
    TG.groups.map(g => `
      <section class="tgm-g" data-gid="${g.id}" draggable="true">
        <div class="tgm-ghead">
          <span class="tgm-grip" title="끌어서 묶음 순서를 바꿉니다">⠿</span>
          <input class="tgm-name" value="${esc(g.name)}" maxlength="40"
                 onchange="renameTileGroup(${g.id}, this.value)"
                 title="이름을 고치고 Enter 또는 다른 곳을 누르면 저장됩니다">
          <button class="btn-sm danger" onclick="deleteTileGroup(${g.id})">묶음 지우기</button>
        </div>
        <div class="tgm-drop" data-gid="${g.id}">${inGroup(g.id).map(chip).join("")
          || `<span class="tgm-empty">여기로 카드를 끌어다 놓으세요</span>`}</div>
      </section>`).join("") +
    `<section class="tgm-g tgm-g--rest">
       <div class="tgm-ghead"><span class="tgm-name as-text">기타 — 아직 묶지 않은 카드</span></div>
       <div class="tgm-drop" data-gid="">${ungrouped.map(chip).join("")
         || `<span class="tgm-empty">모든 카드가 묶음에 들어 있습니다</span>`}</div>
     </section>
     </div>
     <div style="margin-top:14px">
       <button class="btn-sm" onclick="createTileGroup()">묶음 만들기</button>
       <span class="hintline" style="margin-left:8px">기본 이름은 <b>${esc(TG.default_name)}</b> 이고 만든 뒤 고칠 수 있습니다.</span>
     </div>`;

  wireTileGroupDnd(box);
}

/* 끌어 놓기 둘 — 묶음끼리 자리 바꾸기, 카드를 묶음에 떨구기. */
function wireTileGroupDnd(box){
  const wrap = box.querySelector("#tgm");
  let dragChip = null, dragSec = null;

  wrap.addEventListener("dragstart", e => {
    const c = e.target.closest(".tgm-chip");
    if(c){ dragChip = c; dragSec = null; e.dataTransfer.effectAllowed = "move"; 
           // 끌 때 묶음까지 같이 끌리지 않게 한다.
           e.stopPropagation(); return; }
    const g = e.target.closest(".tgm-g");
    if(g && !g.classList.contains("tgm-g--rest")){ dragSec = g; dragChip = null; }
  });

  wrap.addEventListener("dragover", e => {
    if(dragChip){
      const d = e.target.closest(".tgm-drop");
      if(!d) return;
      e.preventDefault();
      wrap.querySelectorAll(".tgm-drop.over").forEach(x => x.classList.remove("over"));
      d.classList.add("over");
      return;
    }
    if(dragSec){
      const over = e.target.closest(".tgm-g");
      if(!over || over === dragSec || over.classList.contains("tgm-g--rest")) return;
      e.preventDefault();
      const r = over.getBoundingClientRect();
      wrap.insertBefore(dragSec, (e.clientY - r.top) > r.height/2 ? over.nextSibling : over);
    }
  });

  wrap.addEventListener("drop", async e => {
    e.preventDefault();
    wrap.querySelectorAll(".tgm-drop.over").forEach(x => x.classList.remove("over"));

    if(dragChip){
      const d = e.target.closest(".tgm-drop");
      const key = dragChip.dataset.key;
      dragChip = null;
      if(!d) return;
      const gid = d.dataset.gid === "" ? null : parseInt(d.dataset.gid, 10);
      if((TG.assign[key] || null) === gid) return;    // 제자리면 아무 일도 안 한다
      await tgPut({ sys_key:key, group_id:gid });
      return;
    }
    if(dragSec){
      dragSec = null;
      const order = [...wrap.querySelectorAll(".tgm-g[data-gid]")]
                      .map(x => parseInt(x.dataset.gid, 10))
                      .filter(x => !isNaN(x));
      await tgPut({ order });
    }
  });

  wrap.addEventListener("dragend", () => {
    dragChip = null; dragSec = null;
    wrap.querySelectorAll(".tgm-drop.over").forEach(x => x.classList.remove("over"));
  });
}

/* 서버가 바뀐 전체를 돌려주므로 받은 것으로 다시 그린다 — 화면과 DB 가 어긋나지 않는다. */
async function tgPut(body){
  try{
    TG = await bapi("api/tile_groups.php", {method:"PUT", body:JSON.stringify(body)});
    drawManageTiles(document.getElementById("mg-body"));
    toast("저장했습니다");
  }catch(e){
    toast(e.message || "저장하지 못했습니다");
    renderManageTiles(document.getElementById("mg-body"));   // 서버 쪽 진짜 상태로 되돌린다
  }
}

async function createTileGroup(){
  const name = prompt("묶음 이름", TG ? TG.default_name : "새 묶음");
  if(name === null) return;
  try{
    TG = await bapi("api/tile_groups.php", {method:"POST", body:JSON.stringify({name})});
    drawManageTiles(document.getElementById("mg-body"));
  }catch(e){ toast(e.message || "만들지 못했습니다"); }
}

async function renameTileGroup(id, name){
  await tgPut({ id, name });
}

async function deleteTileGroup(id){
  const g = TG.groups.find(x => x.id === id);
  const n = TG.systems.filter(s => TG.assign[s.key] === id).length;
  if(!confirm(`'${g ? g.name : id}' 묶음을 지울까요?

`
            + `· 카드는 지워지지 않습니다. ${n}장이 '기타' 로 갑니다
`
            + `· 모든 사람의 첫 화면이 바뀝니다`)) return;
  try{
    TG = await bapi("api/tile_groups.php?id=" + id, {method:"DELETE"});
    drawManageTiles(document.getElementById("mg-body"));
    toast("묶음을 지웠습니다");
  }catch(e){ toast(e.message || "지우지 못했습니다"); }
}

async function renderManageAdmins(box){
  try{
    const d=await bapi("api/admins.php");
    const picked=d.rows.map(r=>r.email.toLowerCase());
    const opts=d.members.filter(m=>!picked.includes(m.email.toLowerCase()))
      .map(m=>`<option value="${esc(m.email)}">${esc(m.name)} · ${esc(m.email)}</option>`).join("");
    box.innerHTML=
      `<div class="list-card" style="margin-bottom:16px">`+d.rows.map(r=>`
        <div class="mrow">
          <span class="tt">
            <div class="nm">${esc(r.name)} ${r.is_owner?`<span class="tag-owner">고정</span>`:""}</div>
            <div class="sub">${esc(r.email)}</div>
          </span>
          <span class="btns">
            <button class="btn-sm danger" onclick="removeAdmin('${esc(r.email)}')"${r.is_owner?" disabled title='고정 관리자는 뺄 수 없습니다'":""}>빼기</button>
          </span>
        </div>`).join("")+`</div>`+
      (opts?`<div class="mrow" style="background:var(--card);border:1px solid var(--line);border-radius:16px">
         <span class="tt"><select id="mg-newadmin" style="width:100%;font-family:var(--sans);font-size:14px;padding:9px 11px;border:1.5px solid var(--line);border-radius:10px;background:#FBFCFF">${opts}</select></span>
         <span class="btns"><button class="btn-sm" onclick="addAdmin()">관리자로 추가</button></span>
       </div>`
      :`<div class="panel-empty">포털 계정 전원이 이미 관리자입니다.</div>`)+
      `<div class="hintline" style="margin-top:12px">관리자는 공지와 중요 일정을 등록·수정·삭제할 수 있습니다. '고정' 은 코드에 박아 둔 사람이라 화면에서 뺄 수 없습니다.</div>`;
  }catch(e){ box.innerHTML=`<div class="panel-empty">${esc(e.message)}</div>`; }
}

/* ---- 서버 일괄 배포 ----
   blue-app 의 deploy-svn-projects 스킬은 api/deploy.php 의 allowed 가 true 일 때만 돈다.
   관리자는 '누가 할 수 있는지' 만 정하고, 켜고 끄는 것은 본인이 한다. */
async function renderManageDeploy(box){
  try{
    const d=await bapi("api/deploy_users.php");
    const picked=d.rows.map(r=>r.email.toLowerCase());
    const opts=d.members.filter(m=>!picked.includes(m.email.toLowerCase()))
      .map(m=>`<option value="${esc(m.email)}">${esc(m.name)} · ${esc(m.email)}</option>`).join("");
    box.innerHTML=
      (d.rows.length?`<div class="list-card" style="margin-bottom:16px">`+d.rows.map(r=>`
        <div class="mrow">
          <span class="tt">
            <div class="nm">${esc(r.name)} ${r.allowed?`<span class="tag-owner">허용 중 · ${esc((r.until||"").slice(11,16))} 까지</span>`:""}</div>
            <div class="sub">${esc(r.email)}</div>
          </span>
          <span class="btns">
            <button class="btn-sm danger" onclick="removeDeployUser('${esc(r.email)}')">빼기</button>
          </span>
        </div>`).join("")+`</div>`
      :`<div class="panel-empty" style="margin-bottom:16px">일괄 배포 가능 사용자가 없습니다.</div>`)+
      (opts?`<div class="mrow" style="background:var(--card);border:1px solid var(--line);border-radius:16px">
         <span class="tt"><select id="mg-newdeploy" style="width:100%;font-family:var(--sans);font-size:14px;padding:9px 11px;border:1.5px solid var(--line);border-radius:10px;background:#FBFCFF">${opts}</select></span>
         <span class="btns"><button class="btn-sm" onclick="addDeployUser()">배포 가능 사용자로 추가</button></span>
       </div>`:"")+
      `<div class="hintline" style="margin-top:12px">여기에 넣은 사람에게만 사용자 메뉴에 '서버 일괄 배포 허용' 이 보이고, 이 사람들만 허용을 켜고 끌 수 있습니다. 이 중 한 사람이라도 켜 두면 그동안 포털에 로그인한 팀원 누구나 일괄 배포를 실행할 수 있습니다(팀원을 여기에 넣을 필요는 없습니다). 켠 뒤 ${esc(String(d.hours))}시간이 지나면 저절로 꺼집니다.</div>`;
  }catch(e){ box.innerHTML=`<div class="panel-empty">${esc(e.message)}</div>`; }
}

async function addDeployUser(){
  const sel=document.getElementById("mg-newdeploy");
  if(!sel || !sel.value) return;
  try{
    await bapi("api/deploy_users.php",{method:"POST",body:JSON.stringify({email:sel.value})});
    toast("배포 가능 사용자로 추가했습니다");
    showManage("deploy");
  }catch(e){ toast(e.message); }
}

async function removeDeployUser(email){
  if(!confirm(`${email} 를 일괄 배포 가능 사용자에서 뺄까요?`)) return;
  try{
    await bapi(`api/deploy_users.php?email=${encodeURIComponent(email)}`,{method:"DELETE"});
    toast("배포 가능 사용자에서 뺐습니다");
    showManage("deploy");
  }catch(e){ toast(e.message); }
}

/* ---- 봇 권한 ---- */
const BOT_ENVHUB_WARN="envhub.read 를 켜면 실행 중인 모든 ClusterAgent 작업이 모든 사이트 서버의 접속 비밀번호를 복호화된 값으로 받아 갈 수 있습니다.";
let botSavedScopes=[];
async function renderManageBot(box){
  try{
    const d=await bapi("api/bot.php");
    const hint=`<div class="hintline" style="margin-top:12px">봇 권한은 작업을 올릴 수 있는 모든 사람의 권한이 됩니다. 작업에 참여 중인 PC의 주인은 그 작업의 봇 토큰을 직접 꺼낼 수 있습니다. envhub.read 는 서버 접속 정보(비밀번호 포함)를 엽니다.</div>`;
    if(!d.bot){
      const defaults=d.scopes.filter(s=>s.default).map(s=>s.name).join(", ");
      box.innerHTML=
        `<div class="mrow" style="background:var(--card);border:1px solid var(--line);border-radius:16px">
           <span class="tt"><div class="nm">봇 계정이 없습니다</div><div class="sub">만들면 ${esc(defaults)} 만 켜진 채로 만들어집니다.</div></span>
           <span class="btns"><button class="btn-sm" onclick="createBot()">봇 계정 만들기</button></span>
         </div>`+hint;
      return;
    }
    botSavedScopes=d.bot.scopes;
    box.innerHTML=
      `<div class="list-card" style="margin-bottom:16px">
        <div class="mrow"><span class="tt"><div class="nm">${esc(d.bot.name)}</div><div class="sub">${esc(d.bot.email)}</div></span></div>`+
      d.scopes.map(s=>`
        <div class="mrow">
          <span class="tt">
            <label class="check"><input type="checkbox" data-bot-scope="${esc(s.name)}"${d.bot.scopes.includes(s.name)?" checked":""}> ${esc(s.name)}</label>
            <div class="sub">${esc(s.label)}</div>
            ${s.name==="envhub.read"?`<div class="err" style="margin:8px 0 0">${esc(BOT_ENVHUB_WARN)} 켤 때 한 번 더 확인합니다.</div>`:""}
          </span>
        </div>`).join("")+`</div>
      <div style="display:flex;justify-content:flex-end"><button class="btn-sm" onclick="saveBotScopes()">저장</button></div>`+hint;
  }catch(e){ box.innerHTML=`<div class="panel-empty">${esc(e.message)}</div>`; }
}

async function createBot(){
  try{
    await bapi("api/bot.php",{method:"POST",body:JSON.stringify({action:"create"})});
    toast("봇 계정을 만들었습니다");
    showManage("bot");
  }catch(e){ toast(e.message); }
}

async function saveBotScopes(){
  const scopes=[...document.querySelectorAll("[data-bot-scope]")].filter(i=>i.checked).map(i=>i.dataset.botScope);
  const body={action:"scopes",scopes};
  if(scopes.includes("envhub.read") && !botSavedScopes.includes("envhub.read")){
    if(!confirm(BOT_ENVHUB_WARN+"\n\n정말 켤까요?")) return;
    body.confirm=true;
  }
  try{
    await bapi("api/bot.php",{method:"POST",body:JSON.stringify(body)});
    toast("봇 권한을 저장했습니다");
    showManage("bot");
  }catch(e){ toast(e.message); }
}

/* 내 허용 상태 화면 */
async function showDeploy(){
  showView("view-deploy");
  const box=document.getElementById("dp-body");
  box.innerHTML=`<div class="panel-empty">불러오는 중…</div>`;
  try{ renderDeploy(await bapi("api/deploy.php")); }
  catch(e){ box.innerHTML=`<div class="panel-empty">${esc(e.message)}</div>`; }
}
function renderDeploy(d){
  const box=document.getElementById("dp-body");
  if(!d.member){
    box.innerHTML=`<div class="panel-empty">일괄 배포 가능 사용자가 아닙니다. 포털 관리자에게 요청하세요.</div>`;
    return;
  }
  // own = 내가 켜 둔 상태, allowed = 누군가(나 또는 다른 배포 가능 사용자) 켜 두어 팀원이 실행할 수 있는 상태
  const others=d.allowed && !d.own;
  box.innerHTML=`<div class="list-card"><div class="mrow">
      <span class="tt">
        <div class="nm">${d.own?`허용 중 — ${esc((d.own_until||"").slice(0,16))} 까지`:"미허용"}</div>
        <div class="sub">${d.own?"이 시각이 지나면 저절로 꺼집니다. 배포가 끝나면 바로 꺼 주세요."
          :others?`지금은 ${esc(d.by||"다른 사용자")} 님이 켜 두어 ${esc((d.until||"").slice(0,16))} 까지 일괄 배포를 실행할 수 있습니다.`
          :"꺼져 있는 동안에는 일괄 배포 스킬이 실행되지 않습니다."}</div>
      </span>
      <span class="btns">
        <label class="check"><input type="checkbox" ${d.own?"checked":""} onchange="setDeployAllowed(this)"> <span>허용</span></label>
        ${d.own?`<button class="btn-sm" onclick="extendDeployAllowed()">${esc(String(d.hours))}시간 연장</button>`:""}
      </span>
    </div></div>
    <div class="hintline" style="margin-top:12px">blue-app 의 일괄 배포 스킬(<b>deploy-svn-projects</b>·<b>deploy-lxp-projects</b>, 여러 대학 운영 서버에 소스를 한꺼번에 올림)을 실행할 수 있게 합니다. <b>켜 두는 동안에는 포털에 로그인한 팀원 누구나 실행할 수 있습니다.</b> 켜면 ${esc(String(d.hours))}시간 동안만 허용됩니다.</div>`;
}
async function setDeployAllowed(input){
  input.disabled=true;
  try{
    renderDeploy(await bapi("api/deploy.php",{method:"PUT",body:JSON.stringify({enabled:input.checked})}));
    toast(input.checked ? "일괄 배포를 허용했습니다" : "일괄 배포 허용을 껐습니다");
  }catch(e){
    input.checked=!input.checked;
    input.disabled=false;
    toast(e.message);
  }
}
async function extendDeployAllowed(){
  try{
    renderDeploy(await bapi("api/deploy.php",{method:"PUT",body:JSON.stringify({enabled:true})}));
    toast("허용 시간을 연장했습니다");
  }catch(e){ toast(e.message); }
}

async function addAdmin(){
  const sel=document.getElementById("mg-newadmin");
  if(!sel || !sel.value) return;
  try{
    await bapi("api/admins.php",{method:"POST",body:JSON.stringify({email:sel.value})});
    toast("관리자로 추가했습니다");
    showManage("admins");
  }catch(e){ toast(e.message); }
}

async function removeAdmin(email){
  if(!confirm(`${email} 를 관리자에서 뺄까요?`)) return;
  try{
    await bapi(`api/admins.php?email=${encodeURIComponent(email)}`,{method:"DELETE"});
    toast("관리자에서 뺐습니다");
    showManage("admins");
  }catch(e){ toast(e.message); }
}

/* ---- 일정 분류 낱말 설정 ----
   소스를 고치지 않고 낱말만 늘리고 줄일 수 있게 한 화면이다.
   종류의 순서(우선순위)와 아이콘은 코드가 쥐고 있고, 여기서는 낱말만 만진다.
   폭죽을 쏠지는 일정마다 고른다 — 여기가 아니라 일정 등록 창에 있다. */
async function openKwModal(){
  const err=document.getElementById("kw-err");
  const list=document.getElementById("kw-list");
  err.classList.add("hidden");
  list.innerHTML=`<div class="panel-empty">불러오는 중…</div>`;
  document.getElementById("kw-modal").classList.remove("hidden");
  try{
    const d=await bapi("api/event_words.php");
    list.innerHTML=d.rows.map(r=>`
      <div class="fld kw-row">
        <label>
          <i class="ki">${r.icon}</i>${esc(r.label)}
          ${r.overriden?`<em class="kw-tag">고침</em>`:""}
          <button type="button" class="kw-reset" onclick="resetKwWords('${r.kind}')"
            title="코드 기본값으로 되돌립니다">기본값</button>
        </label>
        <textarea id="kw-${r.kind}" rows="2"
          data-default="${esc(r.default)}">${esc(r.words)}</textarea>
      </div>`).join("");
  }catch(e){ list.innerHTML=`<div class="panel-empty">${esc(e.message)}</div>`; }
}

function closeKwModal(){
  document.getElementById("kw-modal").classList.add("hidden");
}

/* 되돌리기는 저장까지 하지 않고 칸만 기본값으로 채운다 —
   저장을 눌러야 바뀌는 편이 취소할 여지가 있어 안전하다. */
function resetKwWords(kind){
  const ta=document.getElementById("kw-"+kind);
  if(ta) ta.value=ta.dataset.default;
}

async function saveKwWords(){
  const err=document.getElementById("kw-err");
  const btn=document.getElementById("kw-save");
  err.classList.add("hidden");
  btn.disabled=true;
  try{
    const body={};
    document.querySelectorAll("#kw-list textarea").forEach(ta=>{
      body[ta.id.replace(/^kw-/,"")]=ta.value;
    });
    await bapi("api/event_words.php",{method:"PUT",body:JSON.stringify(body)});
    closeKwModal();
    toast("일정 분류 낱말을 저장했습니다");
    // 이미 등록된 일정의 아이콘·색이 그 자리에서 바뀌어야 납득이 된다
    showManage("events");
    loadBoard();
  }catch(e){
    err.textContent=e.message; err.classList.remove("hidden");
  }finally{ btn.disabled=false; }
}

/* ---- 일정 등록 / 수정 ---- */
let evId=0;
function openEventModal(id){
  evId=id||0;
  const err=document.getElementById("ev-err");
  err.classList.add("hidden");
  document.getElementById("ev-title").textContent=evId?"일정 수정":"일정 등록";
  document.getElementById("ev-modal").classList.remove("hidden");

  const set=(k,v)=>{document.getElementById(k).value=v||"";};
  if(!evId){
    set("ev-name",""); set("ev-start",""); set("ev-end",""); set("ev-place",""); set("ev-memo","");
    set("ev-cheer","0"); set("ev-cheer-early","1"); syncEvCheer();
    evColorPick=null; evSuggestColor();
    document.getElementById("ev-name").focus();
    return;
  }
  // 목록 전체를 받아 그중 하나를 고른다. 일정은 많아야 수십 건이라 따로 단건 API 를 두지 않았다.
  bapi("api/events.php?scope=all").then(d=>{
    const e=d.rows.find(x=>x.id===evId);
    if(!e){ toast("일정을 찾을 수 없습니다"); closeEventModal(); return; }
    set("ev-name",e.title); set("ev-start",e.starts_on); set("ev-end",e.ends_on);
    set("ev-place",e.place); set("ev-memo",e.memo);
    set("ev-cheer",String(e.cheer_on||0)); set("ev-cheer-early",String(e.cheer_early ?? 1));
    syncEvCheer();
    evColorPick=e.color_kind||null; evSuggestColor();
  }).catch(e=>toast(e.message));
}

/* ---- D-day 색 ----
   평소에는 제목·메모의 낱말로 고른 종류 색이 '자동' 으로 켜져 있다. 글을 고치면
   따라 바뀐다. 칸을 누르면 그 색으로 굳고(evColorPick), 더는 글을 따라가지 않는다.
   '자동으로' 를 누르면 다시 글을 따라간다. 낱말 판정은 서버가 한다. */
let evColorPick=null, evColorAuto="etc", evColors=[], evColorSeq=0, evColorTimer=null;
async function evSuggestColor(){
  const seq=++evColorSeq;
  const text=document.getElementById("ev-name").value+" "+document.getElementById("ev-memo").value;
  try{
    const d=await bapi("api/events.php?scope=kind&text="+encodeURIComponent(text.trim()));
    if(seq!==evColorSeq) return;           // 늦게 온 옛 응답은 버린다
    evColors=d.colors; evColorAuto=d.kind.key;
  }catch(e){ if(seq!==evColorSeq) return; }
  paintEvColors();
}
function evColorInput(){
  clearTimeout(evColorTimer);
  evColorTimer=setTimeout(evSuggestColor, 250);
}
function paintEvColors(){
  const now=evColorPick||evColorAuto;
  document.getElementById("ev-sws").innerHTML=evColors.map(c=>
    `<button type="button" role="radio" class="ev-sw k-${c.key}${c.key===now?" on":""}"
       aria-checked="${c.key===now}" title="${esc(c.label)}" onclick="pickEvColor('${c.key}')">
       <i></i><span>${esc(c.label)}</span></button>`).join("");
  const auto=evColors.find(c=>c.key===evColorAuto);
  const name=auto?auto.label:"일정";
  document.getElementById("ev-sw-note").innerHTML=evColorPick
    ? `직접 고른 색입니다. <a href="javascript:void(0)" onclick="pickEvColor(null)">자동으로 (${esc(name)})</a>`
    : `제목·메모를 보고 ‘${esc(name)}’ 색을 골랐습니다. 다른 색을 누르면 그 색으로 바뀝니다.`;
}
function pickEvColor(key){
  evColorPick=key;
  paintEvColors();
}
document.getElementById("ev-name").addEventListener("input", evColorInput);
document.getElementById("ev-memo").addEventListener("input", evColorInput);

/* 폭죽을 끄면 '미리 축하' 는 물어볼 것이 없다. 감추지 않고 잠그기만 한다 —
   사라지면 그런 설정이 있었다는 것도 모른다. */
function syncEvCheer(){
  const on=document.getElementById("ev-cheer").value==="1";
  document.getElementById("ev-early-row").classList.toggle("off", !on);
  document.getElementById("ev-cheer-early").disabled=!on;
}

function closeEventModal(){
  document.getElementById("ev-modal").classList.add("hidden");
}

async function saveEvent(){
  const err=document.getElementById("ev-err");
  const btn=document.getElementById("ev-save");
  err.classList.add("hidden");
  btn.disabled=true;
  try{
    const body=JSON.stringify({
      title:document.getElementById("ev-name").value.trim(),
      starts_on:document.getElementById("ev-start").value,
      ends_on:document.getElementById("ev-end").value,
      place:document.getElementById("ev-place").value.trim(),
      memo:document.getElementById("ev-memo").value.trim(),
      cheer_on:document.getElementById("ev-cheer").value,
      cheer_early:document.getElementById("ev-cheer-early").value,
      color_kind:evColorPick||""
    });
    if(evId) await bapi(`api/events.php?id=${evId}`,{method:"PUT",body});
    else     await bapi("api/events.php",{method:"POST",body});
    closeEventModal();
    toast(evId?"일정을 수정했습니다":"일정을 등록했습니다");
    refreshAfterEvent();
  }catch(e){
    err.textContent=e.message;
    err.classList.remove("hidden");
  }finally{
    btn.disabled=false;
  }
}

async function deleteEvent(id){
  if(!confirm("이 일정을 삭제할까요?")) return;
  try{
    await bapi(`api/events.php?id=${id}`,{method:"DELETE"});
    toast("일정을 삭제했습니다");
    refreshAfterEvent();
  }catch(e){ toast(e.message); }
}

/** 일정을 고친 뒤 지금 보고 있는 화면만 다시 그린다. */
function refreshAfterEvent(){
  if(!document.getElementById("view-manage").classList.contains("hidden")) showManage("events");
  else loadBoard();
}

/* 겹쳐 뜬 창은 바깥을 누르거나 Esc 로 닫는다.
   여러 겹이면 맨 위 하나만 닫는다 — 상세를 보다 수정을 열었을 때
   Esc 한 번에 둘 다 닫히면 당황스럽다. */
const OVERLAYS=[
  ["ne-modal", closeNoticeDrawer],
  ["ev-modal", closeEventModal],
  ["nd-modal", closeNoticeModal]
];
OVERLAYS.forEach(([id,close])=>{
  document.getElementById(id).addEventListener("click",e=>{ if(e.target.id===id) close(); });
});
document.addEventListener("keydown",e=>{
  if(e.key!=="Escape") return;
  for(const [id,close] of OVERLAYS){
    if(!document.getElementById(id).classList.contains("hidden")){ close(); return; }
  }
});

/* =====================================================================
   날씨 위젯 + 대시보드 배경

   Open-Meteo 는 열쇠 없이 쓰는 무료 서비스이고 CORS 를 열어 두어서
   브라우저가 바로 부를 수 있다. 서버를 거치지 않으므로 사내망이 밖으로
   못 나가도 각자의 브라우저에서는 뜬다.
   ===================================================================== */

/* WMO 날씨 코드 → 우리가 쓰는 갈래.
   https://open-meteo.com/en/docs 의 weather_code 표를 묶은 것이다. */
function wxKind(code, isDay){
  if(code===0)                      return isDay ? "clear" : "night";
  if(code===1||code===2)            return isDay ? "partly" : "night";
  if(code===3)                      return "cloud";
  if(code===45||code===48)          return "fog";
  if(code>=51&&code<=57)            return "drizzle";
  if(code>=61&&code<=67)            return "rain";
  if(code>=71&&code<=77)            return "snow";
  if(code>=80&&code<=82)            return "rain";
  if(code===85||code===86)          return "snow";
  if(code>=95)                      return "storm";
  return "cloud";
}
const WX_TEXT={clear:"맑음",night:"맑은 밤",partly:"구름 조금",cloud:"흐림",
               fog:"안개",drizzle:"이슬비",rain:"비",snow:"눈",storm:"뇌우"};

/* 그림은 선으로만 그린다 — 이모지는 기기마다 모양이 달라 위젯이 들쭉날쭉해진다. */
const WX_ICON={
  clear:`<circle cx="12" cy="12" r="4.6"/><path d="M12 2.4v2.2M12 19.4v2.2M2.4 12h2.2M19.4 12h2.2M5.2 5.2l1.6 1.6M17.2 17.2l1.6 1.6M18.8 5.2l-1.6 1.6M6.8 17.2l-1.6 1.6"/>`,
  night:`<path d="M20 14.6A8.4 8.4 0 0 1 9.4 4 8.4 8.4 0 1 0 20 14.6z"/>`,
  partly:`<circle cx="8.4" cy="8.4" r="3.4"/><path d="M8.4 1.8v1.7M1.8 8.4h1.7M3.9 3.9l1.2 1.2M12.9 3.9l-1.2 1.2"/><path d="M17.6 20.5H9.1a3.9 3.9 0 0 1-.4-7.8 5.3 5.3 0 0 1 10.1 1.2 3.4 3.4 0 0 1-1.2 6.6z"/>`,
  cloud:`<path d="M17.6 19.5H8.4a4.2 4.2 0 0 1-.4-8.4 5.7 5.7 0 0 1 10.9 1.3 3.7 3.7 0 0 1-1.3 7.1z"/>`,
  fog:`<path d="M17 13.5H8.2a3.9 3.9 0 0 1-.4-7.8 5.3 5.3 0 0 1 10.1 1.2 3.4 3.4 0 0 1-.9 6.6z"/><path d="M4 17.5h16M6.5 21h11"/>`,
  drizzle:`<path d="M17.2 14.4H8.4a3.9 3.9 0 0 1-.4-7.8 5.3 5.3 0 0 1 10.1 1.2 3.4 3.4 0 0 1-.9 6.6z"/><path d="M9.2 18v1.6M13 17.6v2.2M16.8 18v1.6"/>`,
  rain:`<path d="M17.2 13.6H8.4A3.9 3.9 0 0 1 8 5.8a5.3 5.3 0 0 1 10.1 1.2 3.4 3.4 0 0 1-.9 6.6z"/><path d="M8.8 16.6 7.6 20M13 16.6 11.8 20M17.2 16.6 16 20"/>`,
  snow:`<path d="M17.2 13.6H8.4A3.9 3.9 0 0 1 8 5.8a5.3 5.3 0 0 1 10.1 1.2 3.4 3.4 0 0 1-.9 6.6z"/><path d="M9 17.6v.02M13 17v.02M17 17.6v.02M11 20.4v.02M15 20.4v.02"/>`,
  storm:`<path d="M17.2 13.2H8.4A3.9 3.9 0 0 1 8 5.4a5.3 5.3 0 0 1 10.1 1.2 3.4 3.4 0 0 1-.9 6.6z"/><path d="m12.6 15.4-2.4 3.6h3l-2 3.4"/>`
};

function wxSvg(kind){
  return `<svg viewBox="0 0 24 24" aria-hidden="true">${WX_ICON[kind]||WX_ICON.cloud}</svg>`;
}

let wxKindNow="";
async function loadWeather(){
  const box=document.getElementById("wx");
  if(!box) return;
  const url="https://api.open-meteo.com/v1/forecast"+
    `?latitude=${OFFICE.lat}&longitude=${OFFICE.lon}`+
    "&current=temperature_2m,apparent_temperature,weather_code,is_day"+
    "&daily=temperature_2m_max,temperature_2m_min"+
    "&timezone=Asia%2FSeoul&forecast_days=1";
  try{
    const r=await fetch(url);
    if(!r.ok) throw new Error("HTTP "+r.status);
    const w=await r.json();
    const c=w.current, dmax=w.daily.temperature_2m_max[0], dmin=w.daily.temperature_2m_min[0];
    const kind=wxKind(c.weather_code, c.is_day===1);
    wxKindNow=kind;
    box.className="wx wx-"+kind;
    box.innerHTML=
      `<div class="wx-ic">${wxSvg(kind)}</div>`+
      `<div class="wx-t">${Math.round(c.temperature_2m)}<span>°</span></div>`+
      `<div class="wx-s">${esc(WX_TEXT[kind]||"")}</div>`+
      `<div class="wx-b"><span>${esc(OFFICE.label)}</span>`+
        `<span class="wx-mm">${Math.round(dmin)}° / ${Math.round(dmax)}°</span></div>`;
    applyBg();
  }catch(e){
    // 날씨는 있으면 좋은 것이라 실패해도 화면을 막지 않는다. 칸만 조용히 비운다.
    box.className="wx wx-off";
    box.innerHTML=`<div class="wx-ic">${wxSvg("cloud")}</div>`+
                  `<div class="wx-s">날씨를 불러오지 못했습니다</div>`;
  }
}

/* ---- 대시보드 배경 ---- */
function applyBg(){
  const on = document.body.dataset.bg !== "plain";
  document.body.classList.toggle("bg-on", on && !!wxKindNow);
  document.body.dataset.wx = on ? (wxKindNow||"") : "";
  paintBgBtn();
}

const BG_ICON={
  weather:`<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 3v2M12 19v2M3 12h2M19 12h2M5.6 5.6 7 7M17 17l1.4 1.4M18.4 5.6 17 7M7 17l-1.4 1.4"/></svg>`,
  plain:`<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="5" width="17" height="14" rx="3"/><path d="M3.5 15.5 9 11l4 3.2 3.2-2.4 4.3 3.4"/></svg>`
};
function paintBgBtn(){
  const b=document.getElementById("bgBtn");
  if(!b) return;
  const on = document.body.dataset.bg !== "plain";
  b.innerHTML = on ? BG_ICON.weather : BG_ICON.plain;
  b.classList.toggle("on", on);
  b.title = on ? "배경: 날씨에 따라 — 눌러서 끄기" : "배경: 기본 — 눌러서 날씨에 맞추기";
  b.setAttribute("aria-pressed", String(on));
}

async function toggleBg(){
  const next = document.body.dataset.bg === "plain" ? "weather" : "plain";
  document.body.dataset.bg = next;
  applyBg();
  try{
    await bapi("api/me.php",{method:"PUT",body:JSON.stringify({bg_pref:next})});
    toast(next==="plain" ? "기본 배경으로 두었습니다" : "배경을 날씨에 맞춥니다");
  }catch(e){
    toast("설정을 저장하지 못했습니다: "+e.message);
  }
}

let toastT;
function toast(m){const el=document.getElementById("toast");el.textContent=m;el.classList.add("show");
  clearTimeout(toastT);toastT=setTimeout(()=>el.classList.remove("show"),2200);}

/* eye icon inject */
document.querySelectorAll('.eye').forEach(b=>{
  b.innerHTML=`<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/></svg>`;
});

/* ---- 챗봇 ---- */
// 맨 URL 은 URL 문자(ASCII)까지만 링크로 잡는다. 기본은 공백 전까지라 "…request.php에서" 의 조사까지 딸려 간다
if(window.marked) marked.use({tokenizer:{url(src){
  const m=/^https?:\/\/[A-Za-z0-9\-._~:\/?#\[\]@!$&'()*+,;=%]+/.exec(src);
  if(!m) return false;
  let href=m[0].replace(/[.,;:!?]+$/, "");
  if(href.endsWith(")") && !href.includes("(")) href=href.slice(0, -1);
  return {type:"link", raw:href, text:href, href, tokens:[{type:"text", raw:href, text:href}]};
}}});
// nginx 가 접두사별로 넘긴다. /chatapi 는 chatbot 서버(8003), /bluiapi 는 blui 서버(8004)
const CHAT_BOTS={
  iworks:{api:"/chatapi", start:"GET", title:"blue chatbot", st:"데모 챗봇입니다. 무엇이든 물어보세요",
    greet:()=>`${current?current.name+"님, ":""}무엇을 도와드릴까요?`, renew:"대화가 만료되어 새로 시작했습니다."},
  blui:{api:"/bluiapi", start:"POST", title:"블리", st:"홈페이지 상담 챗봇입니다. 블루소프트 서비스에 관해 물어보세요",
    greet:()=>"안녕하세요, 상담에이전트 블리예요.\n무엇을 도와드릴까요?",
    renew:"대화가 길어져 새로 시작했습니다.",
    starters:[
      ["제작 비용", "홈페이지 제작 비용이 궁금해요."],
      ["쇼핑몰 제작", "쇼핑몰을 제작하고 싶어요."],
      ["제작 사례", "제작 사례를 보고 싶어요."],
      ["견적 문의", "견적 문의를 남기고 싶어요."],
    ]},
};
let chatBot="iworks";
let chatBusy=false;

/* POST /ask 는 GET /conversations 가 발급한 쿠키를 요구한다. 부트스트랩 약속을
   하나만 들고 있다가 열기·보내기가 같이 기다리게 해서, 패널을 열기 전에 친 첫
   메시지가 404 로 튕기거나 두 번 열었을 때 이력이 겹쳐 그려지는 일을 막는다. */
let chatReady=null;

function chatBootstrap(){
  if(!chatReady) chatReady=chatLoadConversation().catch(e=>{ chatReady=null; throw e; });
  return chatReady;
}
async function chatLoadConversation(){
  const bot=CHAT_BOTS[chatBot];
  const r=await fetch(`${bot.api}/conversations`,{method:bot.start,credentials:"same-origin"});
  if(!r.ok) throw new Error(`대화를 시작하지 못했습니다. (HTTP ${r.status})`);
  const d=await r.json().catch(()=>({}));
  chatRestore(d.messages || []);
}
function chatRestore(messages){
  document.getElementById("chat-log").innerHTML="";
  for(const m of messages) chatAppend(m.role==="user" ? "me" : "bot", m.content);
  if(!messages.length){ chatAppend("bot", CHAT_BOTS[chatBot].greet()); chatStartersOn(); }
}
/* 온보딩 카드. 이력이 없는 새 대화에서만 인사말 아래에 깔리고, 누르면 그 문장을 그대로 질문으로 보낸다.
   사용자 메시지가 하나라도 붙으면(chatAppend "me") 걷어낸다 — 카드로 보냈든 직접 쳤든 온보딩은 끝난 것이다. */
function chatStartersOn(){
  const starters=CHAT_BOTS[chatBot].starters;
  if(!starters || !starters.length) return;
  const log=document.getElementById("chat-log");
  const box=document.createElement("div");
  box.className="chat-starters"; box.id="chat-starters";
  for(const [label, question] of starters){
    const b=document.createElement("button");
    b.type="button"; b.className="chat-starter";
    const t=document.createElement("b"); t.textContent=label;
    const q=document.createElement("span"); q.textContent=question;
    b.append(t, q);
    b.onclick=()=>sendChat(question);
    box.appendChild(b);
  }
  log.appendChild(box);
  log.scrollTop=log.scrollHeight;
}
function chatStartersOff(){
  const el=document.getElementById("chat-starters");
  if(el) el.remove();
}

function setChatVisible(on){
  document.getElementById("chat-fab").classList.toggle("hidden", !on);
  if(!on) closeChat();
}
function openChat(){
  document.getElementById("chat-panel").classList.remove("hidden");
  document.getElementById("chat-fab").classList.add("open");
  chatBootstrap().catch(e=>chatAppend("err", e.message)); // 실패해도 보낼 때 다시 시도한다
  document.getElementById("chat-input").focus();
}
function closeChat(){
  document.getElementById("chat-panel").classList.add("hidden");
  document.getElementById("chat-fab").classList.remove("open");
}
function toggleChat(){
  if(document.getElementById("chat-panel").classList.contains("hidden")) openChat();
  else closeChat();
}
function selectBot(name){
  if(name===chatBot || chatBusy) return;
  chatBot=name;
  const bot=CHAT_BOTS[name];
  document.getElementById("chat-title").textContent=bot.title;
  document.getElementById("chat-st").textContent=bot.st;
  document.querySelectorAll(".chat-bot").forEach(b=>b.classList.toggle("on", b.dataset.bot===name));
  document.getElementById("chat-log").innerHTML="";
  chatReady=null;
  chatBootstrap().catch(e=>chatAppend("err", e.message));
}

function chatAppend(cls, text){
  if(cls==="me") chatStartersOff();
  const log=document.getElementById("chat-log");
  const el=document.createElement("div");
  el.className="chat-msg "+cls;
  if(cls==="bot" && window.marked && window.DOMPurify){
    el.classList.add("md");
    el.innerHTML=chatMarkdown(text);
  }else{
    el.textContent=text; // 서버가 준 문자열이라 HTML 로 해석시키지 않는다
  }
  log.appendChild(el);
  log.scrollTop=log.scrollHeight;
}
function chatMarkdown(text){
  const box=document.createElement("div");
  box.innerHTML=DOMPurify.sanitize(marked.parse(text, {gfm:true, breaks:true}),
    {ALLOWED_TAGS:["p","br","strong","em","del","a","ul","ol","li","code","pre","blockquote","h1","h2","h3","h4","hr"], ALLOWED_ATTR:["href"]});
  box.querySelectorAll("a").forEach(a=>{ a.target="_blank"; a.rel="noopener"; });
  return box.innerHTML;
}
function chatTypingOn(){
  const log=document.getElementById("chat-log");
  const el=document.createElement("div");
  el.className="chat-typing"; el.id="chat-typing";
  el.innerHTML="<i></i><i></i><i></i>";
  log.appendChild(el);
  log.scrollTop=log.scrollHeight;
}
function chatTypingOff(){
  const el=document.getElementById("chat-typing");
  if(el) el.remove();
}

function chatGrow(el){
  el.style.height="auto";
  el.style.height=Math.min(el.scrollHeight,96)+"px";
}
function chatKeydown(e){
  if(e.key==="Enter" && !e.shiftKey){ e.preventDefault(); sendChat(); }
}

async function sendChat(preset){ // preset 은 온보딩 카드가 넘기는 문장. 없으면 입력창 내용을 보낸다
  if(chatBusy) return;
  const box=document.getElementById("chat-input");
  const fromCard=typeof preset==="string";
  const text=(fromCard ? preset : box.value).trim();
  if(!text) return;
  chatBusy=true;
  document.getElementById("chat-send").disabled=true;
  try{
    await chatBootstrap(); // 쿠키가 있어야 /ask 가 받는다. 실패하면 입력은 남겨 둔다
    if(!fromCard){ box.value=""; chatGrow(box); }
    chatAppend("me", text);
    chatTypingOn();
    chatAppend("bot", await askBot(text));
  }catch(e){
    chatAppend("err", e.message || "답변을 가져오지 못했습니다. 잠시 후 다시 시도해 주세요.");
  }finally{
    chatTypingOff();
    chatBusy=false;
    document.getElementById("chat-send").disabled=false;
    box.focus();
  }
}

async function askBot(text, retried){
  const r=await fetch(`${CHAT_BOTS[chatBot].api}/ask`,{method:"POST",credentials:"same-origin",
    headers:{"Content-Type":"application/json"},body:JSON.stringify({question:text})});
  const d=await r.json().catch(()=>({}));
  if(r.ok){
    if(!d.content) throw new Error("답변이 비어 있습니다.");
    return d.content; // matched_id 도 함께 오지만 화면에는 쓰지 않는다
  }
  /* 대화가 없거나(404) 만료됐으면(409) 새 대화를 발급받아 딱 한 번만 다시 보낸다.
     chatBootstrap 이 로그를 비우고 다시 그리므로 안내와 질문은 그 뒤에 얹는다. */
  if((r.status===404 || r.status===409) && !retried){
    chatTypingOff();
    chatReady=null;
    await chatBootstrap();
    if(r.status===409) chatAppend("err", CHAT_BOTS[chatBot].renew);
    chatAppend("me", text);
    chatTypingOn();
    return askBot(text, true);
  }
  // 새 대화로도 안 되면 서버 안내문(개발자용 문구)을 그대로 보여주지 않는다
  if(r.status===404 || r.status===409) throw new Error("대화를 이어갈 수 없습니다. 페이지를 새로고침해 주세요.");
  const detail=typeof d.detail==="string" ? d.detail : null; // 422 의 detail 은 배열이다
  if(r.status===429){
    const after=parseInt(r.headers.get("retry-after"), 10);
    throw new Error(after>0 ? `요청이 많습니다. ${after}초 후에 다시 시도해 주세요.`
      : detail || "요청이 많습니다. 잠시 후 다시 시도해 주세요.");
  }
  throw new Error(detail || `답변을 가져오지 못했습니다. (HTTP ${r.status})`);
}

(function(){
  document.getElementById("chat-botav").innerHTML=`<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="8" width="16" height="12" rx="3"/><path d="M12 4v4M9 14h.01M15 14h.01"/></svg>`;
  document.getElementById("chat-fab").innerHTML=
    `<span class="ic-open"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.4 8.4 0 0 1-8.5 8.5 8.6 8.6 0 0 1-3.9-.9L3 21l1.9-5.6A8.4 8.4 0 0 1 12.5 3 8.4 8.4 0 0 1 21 11.5z"/></svg></span>`+
    `<span class="ic-close"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg></span>`;
  document.getElementById("chat-send").innerHTML=`<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 19V5M5 12l7-7 7 7"/></svg>`;
})();

/* ---- 로그인 여부는 PHP가 이미 판단해서 화면/현재사용자(current)를 내려줬다 ----
   반드시 스크립트의 모든 선언(const/let/function) 다음, 맨 마지막에 실행해야 한다.
   위쪽에서 실행하면 아직 초기화 안 된 뒤쪽의 const/let(starIcon, toastT 등)을
   먼저 참조하게 돼 TDZ ReferenceError로 스크립트 전체가 죽는다. */
/* 모듈에서 미로그인으로 튕겨 왔으면 왜 튕겼는지 알린다. need_login 만 지운다 —
   pathname 으로 싹 지우면 enterApp() 이 읽는 need_token/view=profile 까지 날아간다. */
if(NOTICE){
  const p=new URLSearchParams(location.search);
  p.delete("need_login");
  history.replaceState(null,"",location.pathname+(p.toString()?"?"+p:""));
  toast(NOTICE);
}
if(current){ renderShell(); paintBgBtn(); enterApp(); }
</script>
</body>
</html>
