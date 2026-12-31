<?php
$__bwCurrent = 'slack';
require_once __DIR__ . '/auth.php';
require_login();
$me = current_user();
// Gmail 탭은 마이페이지에 Gmail 주소·앱 비밀번호를 등록한 사람만 쓸 수 있다
$__pu = current_portal_user();
$gmailReady = $__pu && !empty($__pu['gmail_user']) && !empty($__pu['gmail_pass_enc']);
session_release();   // 세션 잠금 즉시 해제(서브 AJAX 동시요청 경합 방지)
$cfg = require __DIR__ . '/../config.php';
$listUrl = $cfg['list_url'] ?? '';

// 캐시 방지: 코드 수정(색상 등)이 새로고침 시 바로 반영되도록
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
// 동기화는 화면 JS가 fetch('sync.php')로 백그라운드 호출 → 콘솔창 안 뜸
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Coursemos WorkHub</title>
<script>(function(){var t=localStorage.getItem("ui_theme");if(t)document.documentElement.classList.add(t);})();</script>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/slack.svg">
<?php require_once __DIR__ . '/../core/pwa.php'; echo pwa_head_tags('../'); ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet" media="print" onload="this.media='all'">   <!-- 제목 글꼴뿐 — 늦어도 화면을 막지 않게 -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">
<link rel="stylesheet" href="styles/header.css?v=<?= filemtime(__DIR__ . '/styles/header.css') ?>">
<link rel="stylesheet" href="styles/common.css?v=<?= filemtime(__DIR__ . '/styles/common.css') ?>">
<link rel="stylesheet" href="styles/lists.css?v=<?= filemtime(__DIR__ . '/styles/lists.css') ?>">
<link rel="stylesheet" href="styles/lists-dti.css?v=<?= filemtime(__DIR__ . '/styles/lists-dti.css') ?>">   <!-- dti(BlueMagazine) 디자인 레이어 -->
</head>
<body>
<?php include __DIR__ . '/header.php'; ?>
<div class="wrap">
  <div class="head">
    <h1>Coursemos WorkHub <span class="badge" id="count"></span></h1>
    <span id="clock" title="현재 시각"></span>
    <span id="daemonDot" class="tip" data-tip="동기화 상태 확인 중…">●</span>
    <div class="filters iconbar">
      <button id="dueBtn" type="button" class="txtbtn dueBtn" hidden title="예상완료일 초과 항목만 보기">⚠️ 지연 <span id="dueCnt">0</span></button>
      <button id="toggleUn" type="button" class="txtbtn iconable" title="미지정 숨기기"><span class="bico">👥</span><span class="btxt">미지정 숨기기</span></button>
      <button id="toggleArch" type="button" class="txtbtn iconable" title="보관 보기"><span class="bico">🗄️</span><span class="btxt">보관 보기</span></button>
      <button id="toggleHidden" type="button" class="tip" data-tip="숨김 보기"><span class="ico hid-ico" id="hidIco"><svg class="ico" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.73 5.08A10.74 10.74 0 0 1 21.94 11.65a1 1 0 0 1 0 .7 10.75 10.75 0 0 1-1.44 2.49"/><path d="M14.08 14.16a3 3 0 0 1-4.24-4.24"/><path d="M17.48 17.5a10.75 10.75 0 0 1-15.42-5.15 1 1 0 0 1 0-.7 10.75 10.75 0 0 1 4.45-5.14"/><path d="m2 2 20 20"/></svg></span><span class="cnt" id="hidCnt"></span></button>
      <button id="schoolBtn" type="button" class="tip" data-tip="학교 검색">🏫</button>
      <div class="dropdown" id="recentDd">
        <button type="button" class="ddBtn tip" data-tip="최근 본 항목" id="recentBtn">🕘<span class="caret">▾</span></button>
        <div class="ddmenu" id="recentMenu"></div>
      </div>
      <div class="dropdown" id="analyzeDd">
        <button type="button" class="ddBtn tip" data-tip="분석 도구" id="analyzeBtn">📈<span class="caret">▾</span></button>
        <div class="ddmenu">
          <a href="difficulty/difficulty.php">⭐ 난이도 분석</a>
          <a href="category/category.php">📊 카테고리 분석</a>
          <a href="similar/similar.php">🔍 유사 이력</a>
        </div>
      </div>
      <button id="sync" class="tip" data-tip="동기화"><span class="ico">🔄</span></button>
      <button id="themeBtn" type="button" class="tip" data-tip="다크/라이트 전환">🌓</button>
      <a href="logout.php" id="logoutBtn"><button type="button" class="tip" data-tip="로그아웃"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M12 3v8"/><path d="M17.7 7.3a8 8 0 1 1-11.4 0"/></svg></button></a>
    </div>
  </div>
  <div class="toolbar">
    <div class="btabs" id="btabs"></div>
    <!-- Gmail 탭: 업무 탭(전체/유비온/와이오즈)과 묶지 않은 별도 버튼. 누르면 Gmail 페이지로 -->
    <button type="button" id="gmailTab" class="gtab<?= $gmailReady ? '' : ' off' ?>" title="<?= $gmailReady ? 'Gmail 받은편지함' : 'Gmail 미등록 — 마이페이지에서 등록' ?>"<?= $gmailReady ? '' : ' aria-disabled="true"' ?>><svg class="gtab-ic" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg><span>Gmail</span><span class="btab-n" id="gmailCnt" hidden></span></button>
    <span class="who"><?= htmlspecialchars($me['name'], ENT_QUOTES) ?> 님</span>
    <span class="search-wrap"><input id="search" type="text" placeholder="검색…"><button id="searchClear" type="button" class="search-x" hidden title="검색 지우기">✕</button></span>
    <div class="ms" id="msPriority"></div>
    <div class="ms" id="msTeam"></div>
    <div class="ms" id="msKind"></div>
    <div class="ms" id="msStatus"></div>
    <div class="ms" id="msAsg"></div>
    <button id="reset" type="button">필터 초기화</button>
    <span class="preset-box">
      <button id="presetToggle" type="button" class="preset-toggle" title="필터 세트 저장·불러오기" aria-label="필터 세트"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg></button>
      <span class="preset-wrap" id="presetWrap" hidden>
        <div class="pw-head"><span class="ic">⚙️</span> 설정</div>
        <div class="pw-sec">
          <div class="pw-title">필터 설정</div>
          <div class="pw-row">
            <select id="presetSel" title="저장된 필터 세트 적용"><option value="">필터 선택</option></select>
            <button id="presetSave" type="button" title="현재 필터 조합을 세트로 저장">＋저장</button>
            <button id="presetDel" type="button" class="preset-del" title="선택한 세트 삭제" hidden>🗑</button>
          </div>
        </div>
        <div class="pw-sec">
          <div class="pw-title">헤더 버튼 <span class="pw-hint">클릭=표시, 드래그=순서</span></div>
          <div class="pw-toggles" id="hdrToggles"></div>
        </div>
        <div class="pw-sec">
          <label class="pw-line"><input type="checkbox" id="uiCompact"> 컴팩트 모드</label>
          <label class="pw-line"><span>정렬</span>
            <select id="uiSort">
              <option value="unread">안읽음 우선 + 최신순</option>
              <option value="recent">최신순</option>
              <option value="priority">우선순위(긴급 먼저)</option>
              <option value="due">마감 임박순</option>
              <option value="diff">난이도(어려운순)</option>
            </select>
          </label>
          <label class="pw-line"><span>자동 새로고침</span>
            <select id="uiRefresh">
              <option value="30000">30초</option>
              <option value="60000">1분</option>
              <option value="300000">5분</option>
              <option value="0">끄기</option>
            </select>
          </label>
          <label class="pw-line"><span>글자 크기</span>
            <select id="uiFont">
              <option value="sm">작게</option>
              <option value="md">보통</option>
              <option value="lg">크게</option>
            </select>
          </label>
          <label class="pw-line"><span>상세 보기</span>
            <select id="uiDetailView">
              <option value="slide">슬라이드(아래 펼침)</option>
              <option value="modal">모달(팝업 크게)</option>
              <option value="drawer">우측 슬라이드(옆에서)</option>
              <option value="drawerLeft">좌측 슬라이드(옆에서)</option>
            </select>
          </label>
          <label class="pw-line" id="drawerPctRow"><span>슬라이드 폭</span>
            <span style="display:inline-flex;align-items:center;gap:4px"><input id="uiDrawerPct" type="number" min="20" max="100" step="5" style="width:62px"> % (화면 비율)</span>
          </label>
          <label class="pw-line"><input type="checkbox" id="uiAutoRead"> 열면 자동 읽음 처리</label>
          <label class="pw-line"><input type="checkbox" id="uiAsgLink"> 담당자: 유비온·와이오즈 동일 선택</label>
          <div class="pw-subtitle">목록 컬럼 표시</div>
          <div class="pw-toggles" id="colToggles"></div>
        </div>
      </span>
    </span>
  </div>
  <div class="cols">
    <div class="col" id="unpanel">
      <div class="listhead"><b>미지정 담당자</b> <span id="uncount"></span></div>
      <div id="unlist" class="listbox"></div>
    </div>
    <div class="col">
      <div class="listhead">
        <input type="checkbox" id="selAll" class="chk">
        <span id="selInfo">전체 선택</span>
        <span id="selActions" class="sel-actions" hidden>
          <button id="readSel" type="button" class="primary">읽음</button>
          <button id="unreadSel" type="button">안읽음</button>
          <button id="clearSel" type="button">선택 해제</button>
        </span>
      </div>
      <div id="list" class="listbox">불러오는 중…</div>
    </div>
  </div>
  <div id="updated"></div>
</div>

<!-- 학교 사이트 검색 모달 -->
<div id="schoolModal" class="sm-overlay" hidden>
  <div class="sm-box">
    <div class="sm-head"><span>🏫 학교 사이트 검색 <span class="sm-count" id="smCount"></span></span>
      <span><a href="schools/schools_admin.php" target="_blank" rel="noopener" class="sm-manage">⚙️ 관리</a><button id="smClose" class="sm-x" type="button">✕</button></span></div>
    <div class="sm-tools">
      <input id="smSearch" type="text" placeholder="대학명 검색…">
      <div class="sm-vers" id="smVers"></div>
    </div>
    <div class="sm-list" id="smList"></div>
  </div>
</div>

<script>
const LIST_URL = <?= json_encode($listUrl) ?>;
const ME = <?= json_encode($me['name']) ?>;   // 낙관적 댓글 표시용 본인 이름
const ME_ID = <?= json_encode($me['id'] ?? '') ?>;   // 사용자별 로컬 저장 키용
const GMAIL_READY = <?= $gmailReady ? 'true' : 'false' ?>;   // 마이페이지에 Gmail 을 등록했는지
let SCHOOLS = null;   // schools.php(DB)에서 최초 조회 후 캐시
const PALETTE = {
  "등록":            {bg:"#eef0f2", fg:"#555c66"},
  "공수산정요청":    {bg:"#faeeda", fg:"#633806"},
  "진행중":          {bg:"#9b7d55", fg:"#ffefdb"},
  "확인요청(검토완료)":     {bg:"#e7d2bb", fg:"#683d00"},
  "확인요청(개발서버반영)": {bg:"#e0f2f1", fg:"#00695c"},
  "확인요청(운영서버반영)": {bg:"#e0f2f1", fg:"#00695c"},
  "운영배포요청":    {bg:"#fff0e0", fg:"#a85b00"},
  "완료":            {bg:"#e4f3e7", fg:"#1b5e20"},
  "보류":            {bg:"#f1efe8", fg:"#6b6b6b"},
  "처리불가":        {bg:"#f3e6e6", fg:"#9b2c2c"},
  "시작 전":         {bg:"#eef0f2", fg:"#555c66"},
  "상세설명필요":     {bg:"#e6f1fb", fg:"#0c447c"},
  "재확인필요":       {bg:"#faeeda", fg:"#633806"},
  "작업불가":         {bg:"#f3e6e6", fg:"#9b2c2c"},
  "기타":            {bg:"#f1efe8", fg:"#444441"}
};
const PRIORITY = {
  "긴급": {bg:"#fbe4e4", fg:"#b91c1c"},
  "중요": {bg:"#fff0e0", fg:"#a85b00"},
  "일반": {bg:"#e6f1fb", fg:"#0c447c"}
};
function priColor(s){ return PRIORITY[s] || PRIORITY["일반"]; }
const TEAM = {
  "블루소프트": {bg:"#e6f1fb", fg:"#0c447c"},
  "와이오즈":   {bg:"#e0f2f1", fg:"#00695c"},
  "시스템개발": {bg:"#eeedfe", fg:"#3c3489"},
  "달빛소프트": {bg:"#ede7f6", fg:"#5e35b1"},
  "프레임":     {bg:"#fff0e0", fg:"#a85b00"},
  "미지정":     {bg:"#eceff1", fg:"#455a64"}
};
function teamColor(s){ return TEAM[s] || {bg:"#eceff1", fg:"#455a64"}; }
let DATA = [], openId = null, filter = "";
let openIn = null;       // 상세를 그릴 목록("list"/"unlist") — 미지정 항목은 두 목록에 다 있어서 누른 쪽 한 곳에만 그린다
let fboardTab = "all";   // 상단 리스트 탭 (all/블루소프트/와이오즈)
let archivedMode = false, archPage = 0, archPageSize = 300, archTotal = 0, archLoading = false;   // 보관 보기(페이지네이션)
const BOARDS_F = ["블루소프트","와이오즈"];
const BOARD_LABEL = { "블루소프트":"유비온", "와이오즈":"와이오즈" };   // 화면 표시용(내부값은 유지)
function boardLabel(b){ return BOARD_LABEL[b] || b; }
// 보드별 독립 필터: 블루소프트/와이오즈 값이 달라 각자 체크·적용
function emptyFilt(){ return {"블루소프트":new Set(), "와이오즈":new Set()}; }
let FILT = { priority:emptyFilt(), team:emptyFilt(), kind:emptyFilt(), status:emptyFilt(), asg:emptyFilt() };
let selected = new Set();                // 체크박스 선택 항목
let splitOn = true;                       // 미지정 리스트 2분할 표시 여부(기본 표시)
let cmtCache = {};                        // 레코드별 댓글 캐시(렌더 깜빡임 방지)
let showCmts = true;                      // 상세에서 댓글 패널(우측) 표시 여부(기본 표시)
let showHidden = false;                   // 숨김 항목 표시 여부(기본: 숨김)

function pal(s){ return PALETTE[s] || PALETTE["기타"]; }
function pad2(n){ return n<10 ? "0"+n : ""+n; }
function fmtDate(ts){   // yyyy.mm.dd
  if(!ts) return "";
  const d=new Date(ts*1000);
  return d.getFullYear()+"."+pad2(d.getMonth()+1)+"."+pad2(d.getDate());
}
function fmtDT(ts){     // yyyy.mm.dd hh:mm
  if(!ts) return "—";
  const d=new Date(ts*1000);
  return d.getFullYear()+"."+pad2(d.getMonth()+1)+"."+pad2(d.getDate())+" "+pad2(d.getHours())+":"+pad2(d.getMinutes());
}
function fmtYmd(s){ return (s||"").replace(/-/g,"."); }   // "2026-06-17" -> "2026.06.17"
function esc(s){ return (s??"").toString().replace(/[&<>]/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;"}[c])); }
function escAttr(s){ return esc(s).replace(/"/g,"&quot;"); }
/* Slack 은 텍스트의 & < > 를 &amp; &lt; &gt; 로 인코딩해 보냄. esc() 후 이중 이스케이프된 걸 1단계 복원 */
function unslack(s){ return s.replace(/&amp;(amp|lt|gt|quot|#39|#x27);/g,"&$1;"); }
/* 자주 쓰는 Slack 이모지 :shortcode: → 유니코드 */
const EMOJI = {
  smile:"😄",smiley:"😃",grinning:"😀",grin:"😁",joy:"😂",rofl:"🤣",sweat_smile:"😅",laughing:"😆",satisfied:"😆",
  wink:"😉",blush:"😊",slightly_smiling_face:"🙂",upside_down_face:"🙃",relaxed:"☺️",yum:"😋",sunglasses:"😎",
  heart_eyes:"😍",kissing_heart:"😘",thinking_face:"🤔",hugging_face:"🤗",neutral_face:"😐",expressionless:"😑",
  no_mouth:"😶",smirk:"😏",unamused:"😒",roll_eyes:"🙄",grimacing:"😬",sweat:"😓",pensive:"😔",confused:"😕",
  worried:"😟",confounded:"😖",persevere:"😣",disappointed:"😞",tired_face:"😫",weary:"😩",cry:"😢",sob:"😭",
  angry:"😠",rage:"😡",sleepy:"😪",mask:"😷",dizzy_face:"😵",astonished:"😲",scream:"😱",flushed:"😳",
  fearful:"😨",cold_sweat:"😰",open_mouth:"😮",hushed:"😯",sleeping:"😴",zzz:"💤",exploding_head:"🤯",
  star_struck:"🤩",partying_face:"🥳",pleading_face:"🥺",smiling_face_with_tear:"🥲",
  "+1":"👍",thumbsup:"👍","-1":"👎",thumbsdown:"👎",ok_hand:"👌",punch:"👊",fist:"✊",fist_raised:"✊",
  v:"✌️",wave:"👋",raised_hands:"🙌",pray:"🙏",clap:"👏",muscle:"💪",raised_hand:"✋",
  point_up:"☝️",point_down:"👇",point_left:"👈",point_right:"👉",ok_woman:"🙆",bow:"🙇",see_no_evil:"🙈",
  heart:"❤️",broken_heart:"💔",two_hearts:"💕",sparkling_heart:"💖",blue_heart:"💙",green_heart:"💚",
  yellow_heart:"💛",purple_heart:"💜",heavy_heart_exclamation:"❣️",
  fire:"🔥",star:"⭐",star2:"🌟",sparkles:"✨",zap:"⚡",boom:"💥",collision:"💥",tada:"🎉",confetti_ball:"🎊",
  gift:"🎁",balloon:"🎈","100":"💯",
  white_check_mark:"✅",heavy_check_mark:"✔️",ballot_box_with_check:"☑️",x:"❌",o:"⭕",heavy_multiplication_x:"✖️",
  warning:"⚠️",exclamation:"❗",heavy_exclamation_mark:"❗",question:"❓",grey_question:"❔",bangbang:"‼️",
  bulb:"💡",rocket:"🚀",eyes:"👀",ok:"🆗","new":"🆕",
  hourglass:"⏳",hourglass_flowing_sand:"⏳",alarm_clock:"⏰",clock:"🕐",calendar:"📅",date:"📆",
  memo:"📝",pencil:"✏️",pencil2:"✏️",pushpin:"📌",round_pushpin:"📍",paperclip:"📎",link:"🔗",
  mag:"🔍",lock:"🔒",unlock:"🔓",key:"🔑",bell:"🔔",email:"✉️",envelope:"✉️",phone:"📞",telephone:"☎️",
  computer:"💻",desktop_computer:"🖥️",hammer:"🔨",wrench:"🔧",gear:"⚙️",package:"📦",
  chart_with_upwards_trend:"📈",chart_with_downwards_trend:"📉",bar_chart:"📊",clipboard:"📋",
  coffee:"☕",beer:"🍺",beers:"🍻",cake:"🍰",pizza:"🍕",rice:"🍚",
  sob_:"😭",sweat_drops:"💦",dash:"💨",poop:"💩",hankey:"💩",check:"✔️",
  smiling_imp:"😈",ghost:"👻",skull:"💀",alien:"👽",robot_face:"🤖",
  raising_hand:"🙋",man_bowing:"🙇‍♂️",woman_bowing:"🙇‍♀️",speech_balloon:"💬",thought_balloon:"💭"
};
/* 멘션 ID → 이름 맵 (DATA 의 요청자/담당자로 시드, 댓글 응답·lazy 해석으로 보강) */
const MENTION_NAMES = {};
function mnSeed(){
  DATA.forEach(r=>{
    if(r.req_id && r.req && r.req!=="—") MENTION_NAMES[r.req_id]=r.req;
    asgPairs(r).forEach(([id,name])=>{ MENTION_NAMES[id]=name; });
  });
}
/* 이름 미해석 멘션(…) 을 서버에서 일괄 해석해 채움 */
async function resolveMentions(scope){
  const els=[...(scope||document).querySelectorAll('.mention[data-unres]')];
  if(!els.length) return;
  const ids=[...new Set(els.map(e=>e.dataset.uid))];
  try{
    const j = await (await fetch("user_info.php?ids="+ids.join(","))).json();
    Object.assign(MENTION_NAMES, j.users||{});
    els.forEach(e=>{ const n=MENTION_NAMES[e.dataset.uid]; if(n){ e.textContent="@"+n; e.removeAttribute("data-unres"); } });
  }catch(e){ /* 다음 렌더에서 재시도 */ }
}
/* 아이콘+텍스트 버튼 라벨 세팅 (좁은 화면에선 CSS 가 텍스트를 숨기고 아이콘만 표시) */
function setBtnLabel(id, icon, text){
  const b = document.getElementById(id);
  if(!b) return;
  b.innerHTML = '<span class="bico">'+icon+'</span><span class="btxt">'+esc(text)+'</span>';
  b.title = text;
}
/* Slack mrkdwn → HTML (굵게/기울임/취소선/코드/코드블록/링크/줄바꿈) */
function mrkdwn(t){
  if(!t) return '';
  var ph=[]; var stash=function(h){ ph.push(h); return ''+(ph.length-1)+''; };
  t = t.replace(/```([\s\S]*?)```/g,function(m,c){ return stash('<pre>'+unslack(esc(c.replace(/^\n|\n$/g,'')))+'</pre>'); });
  t = t.replace(/`([^`\n]+)`/g,function(m,c){ return stash('<code>'+unslack(esc(c))+'</code>'); });
  t = t.replace(/<((?:https?:\/\/|tel:|mailto:)[^|>]+)\|([^>]+)>/g,function(m,u,l){ return stash('<a href="'+unslack(escAttr(u))+'" target="_blank" rel="noopener">'+unslack(esc(l))+'</a>'); });
  t = t.replace(/<((?:https?:\/\/|tel:|mailto:)[^>]+)>/g,function(m,u){ return stash('<a href="'+unslack(escAttr(u))+'" target="_blank" rel="noopener">'+unslack(esc(u.replace(/^(?:tel|mailto):/,'')))+'</a>'); });
  // 마크업 없이 그대로 붙여넣은 URL 도 클릭 가능하게 (끝 문장부호는 링크에서 제외)
  t = t.replace(/https?:\/\/[^\s<>]+/g,function(u){
    // 끝의 문장부호 + 마크다운 마커(* _ ~ `)는 링크에서 제외(볼드/기울임 닫기와 충돌 방지)
    var tail=''; var mt=u.match(/[*_~`)\]}.,;:!?]+$/); if(mt){ tail=mt[0]; u=u.slice(0,-tail.length); }
    return stash('<a href="'+unslack(escAttr(u))+'" target="_blank" rel="noopener">'+unslack(esc(u))+'</a>')+tail;
  });
  // @멘션: <@UID> → 파란 멘션 배지 (클릭 = 프로필 팝업). 이름 미해석분은 표시 후 lazy 해석
  t = t.replace(/<@([UW][A-Z0-9]+)>/g,function(m,id){
    var nm = MENTION_NAMES[id];
    return stash('<span class="mention m-view" data-uid="'+escAttr(id)+'"'+(nm?'':' data-unres="1"')+'>@'+esc(nm||'…')+'</span>');
  });
  t = unslack(esc(t));
  // Slack 처럼 "단어 경계" 에서만 서식 적용 — 식별자 중간의 _ / * (예: set_course_add_v2)가 서식으로 먹히지 않게
  t = t.replace(/(?<![\w가-힣*])\*(?!\s)([^*\n]+?)\*(?!\w)/g,'<b>$1</b>');
  t = t.replace(/(?<![\w가-힣_])_(?!\s)([^_\n]+?)_(?!\w)/g,'<i>$1</i>');
  t = t.replace(/(?<![\w가-힣~])~(?!\s)([^~\n]+?)~(?!\w)/g,'<s>$1</s>');
  t = t.replace(/:skin-tone-[2-6]:/g,'');
  // 표준 맵 → 커스텀 이미지(emoji_meta) → 미해석은 원문 유지 (반응 칩 emjHtml 과 동일 소스)
  t = t.replace(/:([a-z0-9_+가-힣-]+):/g,function(m,n){
    if(EMOJI[n]) return EMOJI[n];
    var u=(_EM && _EM.custom || {})[n];
    return u ? '<img class="cemoji" src="'+escAttr(u)+'" alt=":'+escAttr(n)+':">' : m;
  });
  t = quoteBlocks(t);
  t = t.replace(/\n/g,'<br>');
  t = t.replace(/(\d+)/g,function(m,i){ return ph[+i]; });
  return t;
}
/* 줄 앞의 > (esc 후 &gt;) 연속 라인을 Slack 처럼 인용(blockquote)으로 묶음 */
function quoteBlocks(txt){
  var lines=txt.split('\n'), out=[], buf=[];
  function flush(){ if(buf.length){ out.push('<blockquote>'+buf.join('<br>')+'</blockquote>'); buf=[]; } }
  for(var k=0;k<lines.length;k++){
    var mq=lines[k].match(/^\s*&gt;\s?(.*)$/);
    if(mq){ buf.push(mq[1]); } else { flush(); out.push(lines[k]); }
  }
  flush();
  return out.join('\n');
}
/* 텍스트영역 선택영역을 pre/post 로 감싸기 */
/* 리치 에디터(contenteditable) HTML → Slack mrkdwn 텍스트로 변환 (전송용) */
function htmlToMrkdwn(root){
  function walk(node){
    let out="";
    node.childNodes.forEach(n=>{
      if(n.nodeType===3){ out += n.nodeValue; return; }      // 텍스트
      if(n.nodeType!==1) return;
      if(n.classList && n.classList.contains("mention")){ out += "<@"+(n.dataset.uid||"")+">"; return; }   // @멘션 → Slack ID
      const tag=n.tagName.toLowerCase(), inner=walk(n);
      if(tag==="b"||tag==="strong")           out += "*"+inner+"*";
      else if(tag==="i"||tag==="em")          out += "_"+inner+"_";
      else if(tag==="s"||tag==="strike"||tag==="del") out += "~"+inner+"~";
      else if(tag==="code")                   out += "`"+inner+"`";
      else if(tag==="a"){ const h=n.getAttribute("href")||""; out += h ? (h===inner ? "<"+h+">" : "<"+h+"|"+inner+">") : inner; }
      else if(tag==="br")                     out += "\n";
      else if(tag==="div"||tag==="p")         out += (out && !out.endsWith("\n") ? "\n" : "") + inner;
      else if(tag==="span"){                  // CSS 서식 폴백
        const fw=n.style.fontWeight, fs=n.style.fontStyle, td=(n.style.textDecoration||n.style.textDecorationLine||"");
        let s=inner;
        if(fw==="bold"||parseInt(fw,10)>=600) s="*"+s+"*";
        if(fs==="italic") s="_"+s+"_";
        if(/line-through/.test(td)) s="~"+s+"~";
        out += s;
      }
      else out += inner;
    });
    return out;
  }
  return walk(root);
}
function snip(b){ return (b||"").replace(/\s+/g," ").trim().slice(0,90); }

/* ===== @멘션 자동완성 (요청/담당 이력 사용자 기반) ===== */
let _mMenu=null, _mMatches=[], _mActive=0, _mAnchor=null;
let _mUsers=null;
function mentionUsers(){                     // {id, name} 목록 (요청자+담당자 distinct) — 캐시
  if(_mUsers) return _mUsers;
  const m={};
  DATA.forEach(r=>{
    if(r.req_id && r.req && r.req!=='—') m[r.req_id]=r.req;
    asgPairs(r).forEach(([id,name])=>{ m[id]=name; });
  });
  return _mUsers=Object.entries(m).map(([id,name])=>({id,name}));
}
function _mEnsure(){ if(!_mMenu){ _mMenu=document.createElement('div'); _mMenu.className='mention-menu'; _mMenu.hidden=true; document.body.appendChild(_mMenu); } return _mMenu; }
function hideMention(){ if(_mMenu) _mMenu.hidden=true; _mMatches=[]; _mAnchor=null; }
function mentionActive(){ return _mMenu && !_mMenu.hidden && _mMatches.length; }
function onCmtInput(ed){
  const sel=window.getSelection(); if(!sel.rangeCount){ return hideMention(); }
  const range=sel.getRangeAt(0), node=range.startContainer;
  if(node.nodeType!==3){ return hideMention(); }
  const before=node.nodeValue.slice(0, range.startOffset);
  const at=before.match(/@([^\s@]*)$/);           // @ 뒤 공백 없는 글자열
  if(!at){ return hideMention(); }
  const q=at[1].toLowerCase();
  _mMatches=mentionUsers().filter(u=>u.name.toLowerCase().includes(q)).slice(0,8);
  if(!_mMatches.length){ return hideMention(); }
  _mActive=0; _mAnchor={node, start:range.startOffset-at[0].length, end:range.startOffset};
  const menu=_mEnsure();
  menu.innerHTML=_mMatches.map((u,i)=>`<div class="mi2 ${i===_mActive?'on':''}" data-i="${i}">${esc(u.name)}</div>`).join("");
  let rect=range.getBoundingClientRect();
  if(!rect || (!rect.left && !rect.top)) rect=ed.getBoundingClientRect();
  menu.style.left=Math.round(rect.left)+"px"; menu.style.top=Math.round(rect.bottom+4)+"px";
  menu.hidden=false;
  menu.querySelectorAll(".mi2").forEach(el=>el.addEventListener("mousedown", e=>{ e.preventDefault(); pickMention(+el.dataset.i); }));
}
function mentionNavActive(){ if(_mMenu) _mMenu.querySelectorAll(".mi2").forEach((el,i)=>el.classList.toggle("on", i===_mActive)); }
function pickMention(i){
  const u=_mMatches[i]; if(!u || !_mAnchor){ return; }
  const {node,start,end}=_mAnchor;
  const r=document.createRange(); r.setStart(node,start); r.setEnd(node,end); r.deleteContents();
  const span=document.createElement('span');
  span.className='mention'; span.setAttribute('contenteditable','false'); span.dataset.uid=u.id; span.textContent='@'+u.name;
  r.insertNode(span);
  const sp=document.createTextNode(' '); span.after(sp);
  const sel=window.getSelection(), nr=document.createRange(); nr.setStartAfter(sp); nr.collapse(true); sel.removeAllRanges(); sel.addRange(nr);
  hideMention();
}
document.addEventListener("mousedown", e=>{ if(mentionActive() && !_mMenu.contains(e.target)) hideMention(); });

/* 보드별 독립 필터 통과 여부: 해당 보드의 그 차원 Set 이 비면 미적용, 있으면 포함(OR) */
function selPass(dim, field, r){ const s = FILT[dim][r.board]; return !s || s.size === 0 || s.has(r[field]); }
function matchBase(r, withStatus){   // 검색 + (보드별)우선순위/담당팀 + 선택적으로 진행상태
  return (!filter || (r.title + r.body + r.req + r.asg).toLowerCase().includes(filter)) &&
         (archivedMode || fboardTab === "all" || r.board === fboardTab) &&
         selPass('priority','priority', r) &&
         selPass('team','team', r) &&
         selPass('kind','kind', r) &&
         (withStatus === false || selPass('status','status', r));
}
function visible(r){ return showHidden || !r.is_hidden; }   // 숨김 항목은 '숨김 보기'에서만
/* 예상완료일(eta) 초과 일수. 완료/보관/미설정이면 0 */
let dueOnly = false;
function overdueDays(r){
  if(!r.eta || r.done || r.archived) return 0;
  if((r.status||"").includes("완료")) return 0;
  if((r.status||"").includes("확인요청")) return 0;   // 확인요청 = 처리 끝나고 회신 대기 → 지연 아님
  const d=new Date(), t=d.getFullYear()+"-"+pad2(d.getMonth()+1)+"-"+pad2(d.getDate());
  if(r.eta >= t) return 0;
  return Math.max(1, Math.round((new Date(t) - new Date(r.eta)) / 86400000));
}
function filteredItems(){   return DATA.filter(r => visible(r) && matchBase(r, true) && asgPass(r) && (!dueOnly || overdueDays(r) > 0)); }
// 미지정 패널: 담당자·진행상태 필터는 적용하지 않음(항상 미지정 + 상태 '등록'만)
const INIT_STATUS = { "블루소프트":"등록", "와이오즈":"시작 전" };   // 보드별 '미지정 대상' 초기상태
function unassignedItems(){ return DATA.filter(r => visible(r) && matchBase(r, false) && (!r.asg || r.asg === '—') && r.status === (INIT_STATUS[r.board] || '등록')); }

function rowHtml(r, detailId){   // detailId = 이 목록에서 상세를 펼칠 항목(없으면 null)
  const p = pal(r.status), open = detailId === r.id, unread = !r.is_read;
  const row = `
    <div class="row${unread?' unread':' read'}${r.is_pinned?' pinned':''}${r.is_hidden?' hid':''}${open?' open':''}" data-id="${esc(r.id)}" ${open?'style="background:var(--bg2)"':''}>
      <input type="checkbox" class="chk" data-id="${esc(r.id)}" ${selected.has(r.id)?'checked':''}>
      <div class="pinBtn doPin${r.is_pinned?' on':''}" data-id="${esc(r.id)}" data-pin="${r.is_pinned?0:1}" title="${r.is_pinned?'고정 해제':'상단 고정'}">📌</div>
      <div class="names">${esc(r.req||'—')}${(()=>{ const a=asgNames(r); if(!a.length) return ''; const d = a.length<=2 ? a.join(', ') : a.slice(0,2).join(', ')+'…'; return `, ${esc(d)}`; })()}</div>
      ${!archivedMode && fboardTab==="all" && r.board ? `<span class="bdot ${r.board==='와이오즈'?'w':'b'}" title="${esc(boardLabel(r.board))}">${r.board==='와이오즈'?'W':'U'}</span>` : ''}
      <div style="flex:1;min-width:0">
        <div style="display:flex;align-items:center;gap:8px">
          ${r.priority?`<span class="st col-pri" style="flex:none;background:${priColor(r.priority).bg};color:${priColor(r.priority).fg}">${esc(r.priority)}</span>`:''}
          <span class="twrap"><span class="title">${esc(r.title)}</span><button type="button" class="copyTitle tip" data-tip="제목복사" data-id="${esc(r.id)}" data-list="${esc(r.list_id||'')}" data-title="${escAttr(r.title)}">📋</button></span>
          ${r.status?`<span class="st col-status" style="background:${p.bg};color:${p.fg}">${esc(r.status)}</span>`:''}
          ${r.team?`<span class="st col-team" style="background:${teamColor(r.team).bg};color:${teamColor(r.team).fg}">${esc(r.team)}</span>`:''}
          ${r.archived?'<span class="st" style="background:#e5e7eb;color:#4b5563">🗄️ 보관</span>':''}
          ${r.locked?'<span class="lock">✏️수정됨</span>':''}
        </div>
        <div class="snipline">
          ${r.cmt_count>0?`<span class="cmtcnt">💬 +${r.cmt_count}</span>`:''}
          <div class="snip">${esc(snip(r.body))}</div>
        </div>
      </div>
      <div class="date">${(od=>od?`<span class="due" title="예상완료일 ${esc(r.eta||'')} — ${od}일 초과">⚠️ D+${od}</span> `:"")(overdueDays(r))}${fmtDate(r.created)}</div>
    </div>`;
  if(!open) return row;
  return row + `
    <div class="detail${showCmts?' with-cmts':''}">
      <div class="detail-main">
        <div class="meta">
          ${loadUi().detailView!=="slide" ? metaItem('요청자', r.req||'—') : ''}
          ${r.archived
            ? metaItem('진행상태', r.status||'—')
            : `<div class="mi"><span class="ml">진행상태</span><select class="edit-status" data-id="${esc(r.id)}">${statusEditOptions(r.status, r.board)}</select></div>`}
          ${r.archived
            ? metaItem('담당자', r.asg||'—')
            : `<div class="mi asg-mi"><span class="ml">처리담당자</span>${asgMultiEditor(r)}</div>`}
          ${metaItem('요청일', r.date?fmtYmd(r.date):fmtDate(r.created))}
          ${(!r.archived && r.board!=="와이오즈")?`<div class="mi"><span class="ml">예상완료일</span><input type="date" class="edit-eta" data-id="${esc(r.id)}" value="${esc(r.eta||'')}"></div>`:''}
          ${r.done?metaItem('완료일', fmtYmd(r.done)):''}
          ${metaItem('갱신', fmtDT(r.updated))}
          ${r.edited_by?metaItem('최종수정', r.edited_by):''}
        </div>
        <div class="body-card">${mrkdwn(r.body)}</div>
        ${attHtml(r.attachments)}
        <div class="links">
          ${LIST_URL?`<button type="button" class="slack-link copyLink" data-url="${esc(LIST_URL)}?record_id=${esc(r.id)}">링크 복사</button>`:''}
          ${r.lms?`<a href="${esc(r.lms)}" target="_blank" rel="noopener">LMS 링크</a>`:''}
          ${accessSchoolsFor(r.lms).length?`<button type="button" class="accBtn" data-lms="${escAttr(r.lms)}">🔑 접속정보</button>`:''}
          <a href="similar/similar.php?id=${encodeURIComponent(r.id)}" target="_blank" rel="noopener">🔍 유사 이력</a>
          <button type="button" class="rdBtn" data-id="${esc(r.id)}" data-read="${r.is_read?0:1}">${r.is_read?'안읽음으로':'읽음으로'}</button>
          <button type="button" class="doHide" data-id="${esc(r.id)}" data-hide="${r.is_hidden?0:1}">${r.is_hidden ? ICON.eye+'숨김 해제' : ICON.eyeOff+'숨기기'}</button>
          <button type="button" class="cmtToggle ${showCmts?'on':''}">💬 댓글${r.cmt_count>0?` ${r.cmt_count}`:''}${showCmts?' 닫기':''}</button>
        </div>
      </div>
      ${showCmts?`
      <div class="detail-cmts">
        <div class="cmts-title">💬 댓글${r.cmt_count>0?` <span class="cmts-n">${r.cmt_count}</span>`:''}</div>
        <div class="cmts" id="cmts-${esc(r.id)}">${cmtCache[r.id]!==undefined ? cmtHtml(cmtCache[r.id]) : '<div class="cmt-loading">댓글 불러오는 중…</div>'}</div>
        <div class="cmt-form">
          <div class="cmt-tb">
            <button type="button" class="tb" data-id="${esc(r.id)}" data-act="b" title="굵게"><b>B</b></button>
            <button type="button" class="tb" data-id="${esc(r.id)}" data-act="i" title="기울임"><i>I</i></button>
            <button type="button" class="tb" data-id="${esc(r.id)}" data-act="s" title="취소선"><s>S</s></button>
            <button type="button" class="tb" data-id="${esc(r.id)}" data-act="code" title="코드">&lt;/&gt;</button>
            <button type="button" class="tb" data-id="${esc(r.id)}" data-act="link" title="링크">${ICON.link}</button>
            <button type="button" class="tb cmt-att" data-id="${esc(r.id)}" title="파일 첨부">${ICON.clip}</button>
          </div>
          <input type="file" class="cmt-file" id="cfile-${esc(r.id)}" multiple style="display:none">
          <div class="cmt-input" id="cin-${esc(r.id)}" contenteditable="true" data-ph="댓글 입력… (Ctrl+Enter 전송 · 파일 📎/Ctrl+V/드래그)"></div>
          <div class="cmt-pend" id="cpend-${esc(r.id)}" style="display:none"></div>
          <div class="cmt-actions"><button type="button" class="cmt-send" data-id="${esc(r.id)}">작성</button></div>
        </div>
      </div>`:''}
    </div>`;
}

function metaItem(label, val){
  return `<div class="mi"><span class="ml">${esc(label)}</span><span class="mv">${esc(val)}</span></div>`;
}
/* 진행상태 옵션은 리스트(board)마다 다름 */
const BLUE_STATUS = ["등록","공수산정요청","진행중","확인요청(검토완료)","확인요청(개발서버반영)","확인요청(운영서버반영)","운영배포요청","완료","보류","처리불가"];
const YOZ_STATUS  = ["시작 전","진행중","완료","보류","상세설명필요","작업불가","재확인필요"];
function statusEditOptions(cur, board){
  let list = (board === "와이오즈") ? YOZ_STATUS : BLUE_STATUS;
  if(cur && !list.includes(cur)) list = [cur, ...list];   // 현재값이 목록에 없으면 유지
  return list.map(s=>`<option${s===cur?' selected':''}>${esc(s)}</option>`).join("");
}
/* 한 레코드의 담당자 [ [id,name], ... ] (콤마구분 다중) */
function asgPairs(r){
  if(!r || !r.asg_id || !r.asg || r.asg==="—") return [];
  const ids=String(r.asg_id).split(","), nms=String(r.asg).split(/,\s*/);
  const out=[]; ids.forEach((id,i)=>{ id=id.trim(); if(id) out.push([id, (nms[i]||id).trim()]); });
  return out;
}
function asgNames(r){ return asgPairs(r).map(p=>p[1]); }   // 이름 배열
function asgUsers(){   // 데이터에서 distinct 담당자 {id:name}
  const m={};
  DATA.forEach(r=>{ asgPairs(r).forEach(([id,name])=>{ m[id]=name; }); });
  return Object.entries(m).sort((a,b)=>String(a[1]).localeCompare(String(b[1]),'ko'));
}
/* 담당자 필터: 선택된 이름 중 하나라도 이 레코드 담당자에 포함되면 통과 */
function asgPass(r){ const s=FILT.asg[r.board]; if(!s || s.size===0) return true; return asgNames(r).some(n=>s.has(n)); }
/* 담당자 후보(요청자+담당자 distinct). 아래 팀원은 상단에 지정 순서로 표시 */
const ASG_TOP = ["김아랑","김호영","박성철","박화랑","안정민","유병문","유승인","이준영","조성훈"];
function userCandidates(){
  const m={};
  DATA.forEach(r=>{ if(r.req_id && r.req && r.req!=='—') m[r.req_id]=r.req; asgPairs(r).forEach(([id,name])=>{ m[id]=name; }); });
  Object.entries(MENTION_NAMES).forEach(([id,n])=>{ if(ASG_TOP.includes(n)) m[id]=n; });   // 지정 팀원은 멘션 해석분도 후보 포함
  return Object.entries(m).filter(([id,n])=>n && n!=='—').sort((a,b)=>{
    const ia=ASG_TOP.indexOf(a[1]), ib=ASG_TOP.indexOf(b[1]);
    if(ia!==-1 || ib!==-1){ if(ia===-1) return 1; if(ib===-1) return -1; return ia-ib; }   // 팀원 우선(지정 순서)
    return String(a[1]).localeCompare(String(b[1]),'ko');                                    // 나머지 가나다
  });
}
function asgChipsHtml(cur){
  return (cur.length ? cur.map(([id,name])=>`<span class="asg-chip">${esc(name)}<button type="button" class="asg-x" data-uid="${escAttr(id)}" title="제거">✕</button></span>`).join("")
                     : '<span class="asg-empty">미지정</span>')
    + '<button type="button" class="asg-add" title="담당자 추가">＋</button>';
}
/* 슬랙식 다중 담당자 에디터 (칩 + 드롭다운 체크) */
function asgMultiEditor(r){
  const cur=asgPairs(r), curIds=new Set(cur.map(p=>p[0]));
  const opts=userCandidates().map(([id,name])=>`<label class="asg-opt"><input type="checkbox" value="${escAttr(id)}" ${curIds.has(id)?'checked':''}><span>${esc(name)}</span></label>`).join("") || '<div class="ms-empty">사용자 없음</div>';
  return `<div class="asg-box" data-id="${escAttr(r.id)}">
    <div class="asg-chips">${asgChipsHtml(cur)}</div>
    <div class="asg-menu" hidden><input type="text" class="asg-search" placeholder="이름 검색"><div class="asg-opts">${opts}</div></div>
  </div>`;
}
function asgEditOptions(curId){
  let h=`<option value=""${!curId?' selected':''}>미지정</option>`;
  let found=false;
  h+=asgUsers().map(([id,name])=>{ if(id===curId)found=true; return `<option value="${esc(id)}"${id===curId?' selected':''}>${esc(name)}</option>`; }).join("");
  return h;
}
async function updateField(id, field, value){
  const r0 = DATA.find(x=>x.id===id);
  // 사용자가 '본' 값(변경 전) — 서버가 Slack 현재값과 비교해 동시편집 감지
  const expect = r0 ? (field==="status" ? (r0.status||"") : field==="asg" ? (r0.asg_id||"") : (r0.eta||"")) : "";
  try{
    const j = await (await fetch("update.php", {
      method:"POST", headers:{"Content-Type":"application/json"},
      body: JSON.stringify({request_id:id, field, value, expect})
    })).json();
    if(j.conflict){                              // 다른 사람이 먼저 변경함 → 덮어쓰지 않고 최신값 반영
      const r = DATA.find(x=>x.id===id);
      if(r){
        if(field==="status"){ r.status=j.current; r.status_id=j.current_id; }
        else if(field==="asg"){ r.asg_id=j.current_id||null; r.asg=j.current; }
      }
      render();
      alert("⚠️ 다른 사람이 이미 변경했습니다.\n현재 값: " + (j.current || "—") + "\n\n최신 상태로 갱신했습니다. 그래도 바꾸려면 다시 선택하세요.");
      return;
    }
    if(!j.ok) throw new Error(j.error || "실패");
    const r = DATA.find(x=>x.id===id);
    if(r){
      if(field==="status"){ r.status=j.value; r.status_id=j.status_id; }
      else if(field==="eta"){ r.eta=j.eta||null; }
      else { r.asg_id=j.asg_id||null; r.asg=j.asg; }
    }
    render();
  }catch(err){ alert("수정 실패: " + err.message); }
}
/* 다중 담당자: 체크/칩 변경 시 칩 즉시 갱신 + 디바운스 저장(메뉴 유지) */
let _asgT=null;
function applyAsg(bx, id){
  const checked=[...bx.querySelectorAll(".asg-opt input:checked")];
  const cur=checked.map(i=>[i.value, i.parentElement.querySelector("span").textContent]);
  bx.querySelector(".asg-chips").innerHTML = asgChipsHtml(cur);
  clearTimeout(_asgT); _asgT=setTimeout(()=>saveAsg(id, cur.map(p=>p[0])), 500);
}
async function saveAsg(id, ids){
  const r0=DATA.find(x=>x.id===id); const expect=r0?(r0.asg_id||""):"";
  try{
    const j=await (await fetch("update.php",{method:"POST",headers:{"Content-Type":"application/json"},
      body:JSON.stringify({request_id:id, field:"asg", value:ids.join(","), expect})})).json();
    if(j.conflict){ const r=DATA.find(x=>x.id===id); if(r){ r.asg_id=j.current_id||null; r.asg=j.current; } render(); alert("⚠️ 다른 사람이 이미 담당자를 변경했습니다.\n현재: "+(j.current||"—")+"\n최신 상태로 갱신했습니다."); return; }
    if(!j.ok) throw new Error(j.error||"실패");
    const r=DATA.find(x=>x.id===id); if(r){ r.asg_id=j.asg_id||null; r.asg=j.asg; }   // DATA 동기화(목록/필터 반영은 다음 렌더)
  }catch(err){ alert("담당자 수정 실패: "+err.message); }
}
function cmtInitial(n){ return (n||"?").trim().slice(0,1) || "?"; }
function authorColor(name){            // 작성자 이름 → 고유 색상(HSL 해시)
  let h=0; const s=(name||"?");
  for(let i=0;i<s.length;i++) h=(h*31 + s.charCodeAt(i))>>>0;
  const hue=h%360;
  return { bg:`hsl(${hue} 68% 92%)`, fg:`hsl(${hue} 45% 35%)` };
}
/* UI 아이콘: 이모지 폰트 미탑재 환경에서도 안 깨지도록 인라인 SVG(currentColor 상속) */
const ICON = {
  link:  '<svg class="ico" viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true"><path d="M3.9 12a3.1 3.1 0 0 1 3.1-3.1h4V7H7a5 5 0 0 0 0 10h4v-1.9H7A3.1 3.1 0 0 1 3.9 12zM8 13h8v-2H8v2zm9-6h-4v1.9h4a3.1 3.1 0 0 1 0 6.2h-4V17h4a5 5 0 0 0 0-10z"/></svg>',
  clip:  '<svg class="ico" viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true"><path d="M16.5 6v11.5a4.5 4.5 0 0 1-9 0V5a3 3 0 0 1 6 0v10.5a1.5 1.5 0 0 1-3 0V6H10v9.5a3 3 0 0 0 6 0V5a4.5 4.5 0 0 0-9 0v12.5a6 6 0 0 0 12 0V6h-1.5z"/></svg>',
  doc:   '<svg class="ico" viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z"/></svg>',
  sheet: '<svg class="ico" viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"><path d="M4 4h16v16H4V4zm2 2v3h5V6H6zm7 0v3h5V6h-5zm-7 5v3h5v-3H6zm7 0v3h5v-3h-5zm-7 5v2h5v-2H6zm7 0v2h5v-2h-5z"/></svg>',
  edit:  '<svg class="ico" viewBox="0 0 24 24" width="13" height="13" fill="currentColor" aria-hidden="true"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1 1 0 0 0 0-1.41l-2.34-2.34a1 1 0 0 0-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/></svg>',
  eye:   '<svg class="ico" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.06 12.35a1 1 0 0 1 0-.7 10.75 10.75 0 0 1 19.88 0 1 1 0 0 1 0 .7 10.75 10.75 0 0 1-19.88 0"/><circle cx="12" cy="12" r="3"/></svg>',     // 숨김 해제 / 숨김 보는 중
  eyeOff:'<svg class="ico" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.73 5.08A10.74 10.74 0 0 1 21.94 11.65a1 1 0 0 1 0 .7 10.75 10.75 0 0 1-1.44 2.49"/><path d="M14.08 14.16a3 3 0 0 1-4.24-4.24"/><path d="M17.48 17.5a10.75 10.75 0 0 1-15.42-5.15 1 1 0 0 1 0-.7 10.75 10.75 0 0 1 4.45-5.14"/><path d="m2 2 20 20"/></svg>',  // 숨기기 / 숨김 가려짐
  trash: '<svg class="ico" viewBox="0 0 24 24" width="13" height="13" fill="currentColor" aria-hidden="true"><path d="M6 19a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>',
};
function fmtSize(n){ if(!n) return ""; if(n<1024) return n+"B"; if(n<1048576) return Math.round(n/1024)+"KB"; return (n/1048576).toFixed(1)+"MB"; }
function fileExt(n){ const m=(n||"").match(/\.([a-z0-9]+)$/i); return m?m[1].toUpperCase():"FILE"; }
const _pf = u => "file.php?u="+encodeURIComponent(u);
/* 앱 내 뷰어로 볼 수 있는 문서 종류: pdf(iframe) / sheet(엑셀·csv, SheetJS) */
function docType(name){
  const e=((name||"").split(".").pop()||"").toLowerCase();
  if(e==="pdf") return "pdf";
  if(e==="xlsx"||e==="xls"||e==="csv") return "sheet";
  return "";
}
/* 동영상 판별: mime 또는 확장자. (전송본 mp4 필드가 없어도 원본으로 재생) */
function isVideo(f){
  const e=((f.name||"").split(".").pop()||"").toLowerCase();
  return (f.mime||"").indexOf("video/")===0 || ["mp4","mov","webm","m4v","ogv","avi","mkv"].includes(e);
}
/* 첨부파일 1개 → HTML. 이미지/동영상/문서(pdf·엑셀 등)/기타 파일 구분 렌더.
   imgCls: 이미지 썸네일에 붙일 클래스(본문=att-img, 댓글=cmt-img) */
function fileHtml(f, imgCls){
  const dl = _pf(f.download||f.url)+"&dl=1&name="+encodeURIComponent(f.name);
  // 동영상: 포스터 + 재생버튼 → 클릭 시 라이트박스에서 재생
  // 전송본(mp4) 있으면 우선, 없으면 원본(download)으로 브라우저 재생
  if(isVideo(f)){
    const vsrc = _pf(f.mp4 || f.download || f.url);
    const poster = f.thumb_video ? _pf(f.thumb_video) : (f.is_image && f.thumb ? _pf(f.thumb) : "");
    return `<div class="media-video lb" data-type="video" data-src="${escAttr(vsrc)}" data-dl="${escAttr(dl)}" data-name="${escAttr(f.name)}" title="${escAttr(f.name)}">`
      + (poster ? `<img src="${poster}" alt="${escAttr(f.name)}" loading="lazy">` : `<div class="media-noposter">🎬</div>`)
      + `<span class="media-play">▶</span></div>`;
  }
  // 이미지: 썸네일 → 라이트박스 원본
  if(f.is_image && f.thumb){
    return `<img class="${imgCls} lb" src="${_pf(f.thumb)}" data-full="${escAttr(_pf(f.url))}" data-dl="${escAttr(dl)}" data-name="${escAttr(f.name)}" alt="${escAttr(f.name)}" loading="lazy" title="${escAttr(f.name)}">`;
  }
  // pdf/엑셀: 앱 내 라이트박스에서 바로 보기(pdf=iframe, 엑셀=표)
  const dt = docType(f.name);
  if(dt){
    const src=escAttr(_pf(f.url)), badge=esc(fileExt(f.name));
    if(f.thumb_pdf){
      return `<div class="media-doc lb" data-type="${dt}" data-src="${src}" data-dl="${escAttr(dl)}" data-name="${escAttr(f.name)}" title="${escAttr(f.name)}">`
        + `<img src="${_pf(f.thumb_pdf)}" alt="${escAttr(f.name)}" loading="lazy">`
        + `<span class="media-doc-badge">${badge}</span></div>`;
    }
    // 썸네일이 없으면 아이콘 타일
    return `<div class="media-doc media-doc--noimg lb" data-type="${dt}" data-src="${src}" data-dl="${escAttr(dl)}" data-name="${escAttr(f.name)}" title="${escAttr(f.name)}">`
      + `<span class="media-doc-ic">${dt==="sheet"?ICON.sheet:ICON.doc}</span>`
      + `<span class="media-doc-nm">${esc(f.name)}</span><span class="media-doc-badge">${badge}</span></div>`;
  }
  // 그 외 문서(doc/ppt 등): 첫 페이지 미리보기 → 클릭 시 원본 새 탭
  if(f.thumb_pdf){
    return `<a class="media-doc" href="${_pf(f.url)}" target="_blank" rel="noopener" title="${escAttr(f.name)}">`
      + `<img src="${_pf(f.thumb_pdf)}" alt="${escAttr(f.name)}" loading="lazy">`
      + `<span class="media-doc-badge">${esc(fileExt(f.name))}</span></a>`;
  }
  // 기타: 다운로드 링크
  return `<a class="att-file" href="${dl}" rel="noopener">${ICON.clip}<span>${esc(f.name)}</span>${f.size?`<span class="sz">${fmtSize(f.size)}</span>`:""}</a>`;
}
/* 상세 본문 첨부파일: 이미지/동영상/문서 미리보기, 그 외 다운로드 링크 */
function attHtml(list){
  if(!list || !list.length) return "";
  const items = list.map(f=>fileHtml(f, "att-img")).join("");
  return `<div class="atts"><div class="atts-title">${ICON.clip} 첨부파일 ${list.length}</div><div class="atts-list">${items}</div></div>`;
}
const cmtEditing = new Set();   // 인라인 수정 중인 댓글 ts (ts 는 메시지별 고유)
function cmtHtml(list){
  if(!list || !list.length) return '<div class="cmt-empty">아직 댓글이 없습니다.</div>';
  return list.map(c=>{
    const col = authorColor(c.author_name);
    if(c.mine && c.ts && cmtEditing.has(c.ts)){   // 인라인 편집 모드 (contenteditable: 멘션/서식 그대로)
      return `
      <div class="cmt">
        <div class="cmt-av" style="background:${col.bg};color:${col.fg}">${esc(cmtInitial(c.author_name))}</div>
        <div class="cmt-bub"><div class="cme" data-ts="${escAttr(c.ts)}">
          <div class="cme-inp cmt-input" contenteditable="true">${mrkdwn(c.body||"")}</div>
          <div class="cme-btns"><button type="button" class="cme-cancel" data-ts="${escAttr(c.ts)}">취소</button><button type="button" class="cme-save" data-ts="${escAttr(c.ts)}">저장</button></div>
        </div></div>
      </div>`;
    }
    return `
    <div class="cmt">
      <div class="cmt-av" style="background:${col.bg};color:${col.fg}">${esc(cmtInitial(c.author_name))}</div>
      <div class="cmt-bub">
        <div class="cmt-h"><b style="color:${col.fg}">${esc(c.author_name)}</b><span class="cmt-t">${esc(c.created_at)}</span></div>
        ${c.body ? `<div class="cmt-b">${mrkdwn(c.body)}</div>` : ''}
        ${(c.files&&c.files.length) ? `<div class="cmt-files">${c.files.map(f=>fileHtml(f, "cmt-img")).join("")}</div>` : ''}
        ${reactHtml(c)}
      </div>
    </div>`;
  }).join("");
}
/* 댓글 렌더 + 이벤트 바인딩 일괄 */
function renderCmts(id){
  const box=document.getElementById("cmts-"+id); if(!box) return;
  box.innerHTML = cmtHtml(cmtCache[id]||[]); bindLightbox(box); bindReacts(box, id); resolveMentions(box); bindCmtTools(box);
}
function _cmtRid(el){ const b=el.closest(".cmts"); return b ? b.id.replace("cmts-","") : ""; }
function bindCmtTools(scope){
  scope.querySelectorAll(".cmt-edit").forEach(el=>el.addEventListener("click", e=>{ e.stopPropagation(); cmtEditStart(el); }));
  scope.querySelectorAll(".cmt-del").forEach(el=>el.addEventListener("click", e=>{ e.stopPropagation(); cmtDelete(el); }));
  scope.querySelectorAll(".cme-save").forEach(el=>el.addEventListener("click", e=>{ e.stopPropagation(); cmtEditSave(el); }));
  scope.querySelectorAll(".cme-cancel").forEach(el=>el.addEventListener("click", e=>{ e.stopPropagation(); cmtEditCancel(el); }));
  scope.querySelectorAll(".cme-inp").forEach(el=>{
    el.addEventListener("click", e=>e.stopPropagation());
    el.addEventListener("keydown", e=>{
      if(e.key==="Enter" && (e.ctrlKey||e.metaKey)){ e.preventDefault(); const b=el.closest(".cme").querySelector(".cme-save"); if(b) cmtEditSave(b); }
      else if(e.key==="Escape"){ const b=el.closest(".cme").querySelector(".cme-cancel"); if(b) cmtEditCancel(b); }
    });
  });
}
function cmtEditStart(btn){
  const ts=btn.dataset.ts, id=_cmtRid(btn); if(!id) return;
  cmtEditing.add(ts); renderCmts(id);
  const box=document.getElementById("cmts-"+id);
  const ta=box && box.querySelector('.cme[data-ts="'+ts+'"] .cme-inp');
  if(ta){ ta.focus(); const r=document.createRange(); r.selectNodeContents(ta); r.collapse(false); const sel=getSelection(); sel.removeAllRanges(); sel.addRange(r); }   // 캐럿 끝으로
}
function cmtEditCancel(btn){ cmtEditing.delete(btn.dataset.ts); const id=_cmtRid(btn); if(id) renderCmts(id); }
async function cmtEditSave(btn){
  const ts=btn.dataset.ts, id=_cmtRid(btn); if(!id) return;
  const box=document.getElementById("cmts-"+id);
  const ta=box && box.querySelector('.cme[data-ts="'+ts+'"] .cme-inp'); if(!ta) return;
  const text=htmlToMrkdwn(ta).trim(); if(!text){ alert("내용을 입력하세요."); return; }   // 청크 멘션/서식 → Slack 원문
  try{
    const j=await (await fetch("comments.php",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({action:"edit",request_id:id,ts,text})})).json();
    if(!j.ok) throw new Error(j.error||"실패");
    const c=(cmtCache[id]||[]).find(x=>x.ts===ts); if(c) c.body=text;   // 낙관적 반영
    cmtEditing.delete(ts); renderCmts(id);
    loadComments(id);   // 서버 재동기화
  }catch(e){ alert("수정 실패: "+e.message); }
}
async function cmtDelete(btn){
  const ts=btn.dataset.ts, id=_cmtRid(btn); if(!id) return;
  if(!confirm("이 댓글을 삭제할까요?")) return;
  try{
    const j=await (await fetch("comments.php",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({action:"delete",request_id:id,ts})})).json();
    if(!j.ok) throw new Error(j.error||"실패");
    cmtCache[id]=(cmtCache[id]||[]).filter(x=>x.ts!==ts); cmtEditing.delete(ts); renderCmts(id);
    loadComments(id);   // 서버 재동기화
  }catch(e){ alert("삭제 실패: "+e.message); }
}
/* 댓글 이모지 반응: 칩(내가 누른 건 강조) + ➕ 추가 피커. 클릭 = Slack 반응 토글
   피커 목록은 사용자 토큰 기준: 자주 사용(내 반응 이력 집계) + 워크스페이스 커스텀 이모지 */
const QUICK_REACTS_DEFAULT = ["white_check_mark","+1","pray","joy","heart","eyes","tada"];
let _EM = null;                                            // {frequent:[], custom:{name:url}}
async function emojiMeta(){
  if(_EM) return _EM;
  try{ _EM = await (await fetch("emoji_meta.php")).json(); }catch(e){ _EM = {frequent:[], custom:{}}; }
  if(!_EM || !_EM.ok) _EM = {frequent:[], custom:{}};
  return _EM;
}
emojiMeta();   // 페이지 로드 시 미리 받아두기 (커스텀 이모지 칩 렌더용)
/* 최근 사용 반응 (사용자별 로컬 저장) — 방금 누른 이모지가 자주 사용 목록 맨 앞에 즉시 반영.
   서버 집계(reactions.list, 1시간 캐시)와 합쳐서 Slack 의 '자주 사용' 갱신 감각을 재현 */
const RECENT_KEY = "slackapi_recent_reacts_" + (ME_ID || "me");
function recentReacts(){
  try{ return JSON.parse(localStorage.getItem(RECENT_KEY) || "[]"); }catch(e){ return []; }
}
function pushRecentReact(name){
  const list = [name, ...recentReacts().filter(n => n !== name)].slice(0, 20);
  localStorage.setItem(RECENT_KEY, JSON.stringify(list));
}
/* 스코프 부족 공통 안내 */
function scopeAlert(){
  alert("Slack 앱 권한(스코프)이 부족해 이 기능을 사용할 수 없습니다.\n\n"
      + "관리자에게 요청하거나 아래 절차로 추가해 주세요:\n"
      + "1. api.slack.com/apps → 앱 선택\n"
      + "2. OAuth & Permissions → User Token Scopes 에 추가\n"
      + "   • reactions:write  (이모지 반응 남기기)\n"
      + "   • emoji:read       (커스텀 이모지 표시)\n"
      + "3. Reinstall to Workspace → 발급된 새 토큰으로 재로그인");
}
/* 이모지 이름 → 표시 HTML (표준 맵 → 커스텀 이미지 → 이름 배지 폴백)
   이미지 URL 이 없는 커스텀(emoji:read 스코프 전)은 :name: 대신 작은 이름 배지로 깔끔하게 */
function emjHtml(n){
  if(EMOJI[n]) return EMOJI[n];
  const u = (_EM && _EM.custom || {})[n];
  if(u) return `<img class="cemoji" src="${escAttr(u)}" alt=":${escAttr(n)}:">`;
  const short = n.length > 8 ? n.slice(0,7)+"…" : n;
  return `<span class="ename" title=":${escAttr(n)}:">${esc(short)}</span>`;
}
function reactHtml(c){
  if(!c.ts) return '';
  // 모든 댓글에 hover 툴바 (자주 사용 3개 + 피커, Slack 식). 반응 있으면 하단 칩 줄도 함께.
  const freq=[...new Set([...recentReacts(), ...((_EM&&_EM.frequent)||[]), ...QUICK_REACTS_DEFAULT])].slice(0,3);
  // 내 댓글이면 수정/삭제 버튼을 같은 호버 툴바에 통합(반응 툴바와 겹치지 않게)
  const mineTools = (c.mine && c.ts)
    ? `<span class="cmt-hov-sep"></span>`
      + `<button type="button" class="cmt-hov-btn cmt-edit" data-ts="${escAttr(c.ts)}" title="수정">${ICON.edit}</button>`
      + `<button type="button" class="cmt-hov-btn cmt-del del" data-ts="${escAttr(c.ts)}" title="삭제">${ICON.trash}</button>`
    : '';
  const hov = `<div class="cmt-hov" data-ts="${escAttr(c.ts)}">`
    + freq.map(n=>`<button type="button" class="qr" data-name="${escAttr(n)}" title=":${escAttr(n)}:">${emjHtml(n)}</button>`).join("")
    + `<button type="button" class="qr qr-add" title="반응 추가">☺<i class="pp">+</i></button>`
    + mineTools + `</div>`;
  if(!(c.reactions||[]).length) return hov;
  const chips=(c.reactions||[]).map(r=>
    `<button type="button" class="rct${r.me?' me':''}" data-ts="${escAttr(c.ts)}" data-name="${escAttr(r.name)}" data-me="${r.me?1:0}" data-who="${escAttr(JSON.stringify(r.who||[]))}" data-count="${r.count}">${emjHtml(r.name)} <span class="rc">${r.count}</span></button>`
  ).join("");
  return hov + `<div class="rcts">${chips}<button type="button" class="rct-add" data-ts="${escAttr(c.ts)}" title="반응 추가">☺<i class="pp">+</i></button></div>`;
}
/* Slack 식 반응 툴팁: 큰 이모지 + "OOO님이 :name: 이모티콘으로 반응했습니다." */
function _rtip(){ let el=document.getElementById("rtip"); if(!el){ el=document.createElement("div"); el.id="rtip"; el.hidden=true; document.body.appendChild(el); } return el; }
function showReactTip(el){
  const name=el.dataset.name, count=+el.dataset.count||0;
  let who=[]; try{ who=JSON.parse(el.dataset.who||"[]"); }catch(e){}
  const more=Math.max(0, count-who.length);
  let names;
  if(!who.length) names = count+"명";
  else if(more>0) names = who.join(", ")+" 외 "+more+"명";
  else if(who.length>1) names = who.slice(0,-1).join(", ")+" 및 "+who[who.length-1];
  else names = who[0];
  const tip=_rtip();
  tip.innerHTML = `<div class="rt-emj">${emjHtml(name)}</div>`
    + `<div class="rt-txt"><b>${esc(names)}</b>님이 :${esc(name)}: 이모티콘으로 반응했습니다.</div>`;
  tip.hidden=false;
  const r=el.getBoundingClientRect();
  tip.style.left=Math.max(8, Math.min(r.left + r.width/2 - tip.offsetWidth/2, innerWidth - tip.offsetWidth - 8))+"px";
  tip.style.top=(r.top - tip.offsetHeight - 8 > 4 ? r.top - tip.offsetHeight - 8 : r.bottom + 8)+"px";
}
function hideReactTip(){ const t=document.getElementById("rtip"); if(t) t.hidden=true; }
function bindReacts(box, id){
  box.querySelectorAll(".rct").forEach(el=>{
    el.addEventListener("mouseenter", ()=>showReactTip(el));
    el.addEventListener("mouseleave", hideReactTip);
    el.addEventListener("click", async e=>{
      hideReactTip();
      e.stopPropagation();
      const on = el.dataset.me !== "1";
      // 낙관적 표시
      el.dataset.me = on ? "1" : "0";
      el.classList.toggle("me", on);
      const parts = el.textContent.trim().split(" ");
      const n = Math.max(0, parseInt(parts.pop()||"0") + (on?1:-1));
      el.textContent = parts.join(" ") + " " + n;
      if(n === 0) el.remove();
      try{
        const j = await (await fetch("react.php", {method:"POST", headers:{"Content-Type":"application/json"},
          body: JSON.stringify({request_id:id, ts:el.dataset.ts, name:el.dataset.name, on})})).json();
        if(!j.ok){ String(j.error||"").includes("missing_scope") ? scopeAlert() : alert("반응 실패: " + (j.error||"?")); }
        else if(on) pushRecentReact(el.dataset.name);      // 자주 사용 목록 즉시 갱신
      }catch(e){}
      loadComments(id);   // 서버 기준 재동기화
    });
  });
  box.querySelectorAll(".rct-add").forEach(el=>{
    el.addEventListener("click", e=>{ e.stopPropagation(); openReactPicker(el, id, el.dataset.ts); });
  });
  // 반응 없는 댓글의 hover 툴바: 자주 사용 3개(바로 반응) + 피커
  box.querySelectorAll(".cmt-hov").forEach(hv=>{
    const ts = hv.dataset.ts;
    hv.querySelectorAll(".qr:not(.qr-add)").forEach(b=>b.addEventListener("click", async e=>{
      e.stopPropagation();
      try{
        const j = await (await fetch("react.php", {method:"POST", headers:{"Content-Type":"application/json"},
          body: JSON.stringify({request_id:id, ts, name:b.dataset.name, on:true})})).json();
        if(!j.ok){
          const err = String(j.error||"");
          if(err.includes("missing_scope")) scopeAlert();
          else if(!err.includes("already_reacted")) alert("반응 실패: " + (j.error||"?"));   // 이미 반응한 건 조용히 무시
        }
        else pushRecentReact(b.dataset.name);              // 자주 사용 목록 즉시 갱신
      }catch(e){}
      loadComments(id);   // 서버 기준 재동기화
    }));
    const add = hv.querySelector(".qr-add");
    if(add) add.addEventListener("click", e=>{ e.stopPropagation(); openReactPicker(add, id, ts); });
  });
}
/* 반응 피커: 자주 사용(사용자별) + 검색(표준+커스텀) + 커스텀 전체 */
async function openReactPicker(anchor, id, ts){
  const old=document.getElementById("rctMenu"); if(old) old.remove();
  const meta = await emojiMeta();
  const menu=document.createElement("div"); menu.id="rctMenu";
  // 자주 사용 = 로컬 최근 사용(즉시 갱신) + 서버 집계(내 반응 이력) + 기본값, 중복 제거
  const freq = [...new Set([...recentReacts(), ...(meta.frequent||[]), ...QUICK_REACTS_DEFAULT])].slice(0,16);
  const customNames = Object.keys(meta.custom||{});
  const btn = n => `<button type="button" class="re" data-name="${escAttr(n)}" title=":${escAttr(n)}:">${emjHtml(n)}</button>`;
  menu.innerHTML =
    (meta.custom_missing_scope ? `<div class="rm-warn">⚠️ 커스텀 이모지 표시는 Slack 앱에 <b>emoji:read</b> 스코프 추가 후 재로그인이 필요합니다. <a href="javascript:void(0)" class="rm-warn-more">방법 보기</a></div>` : "")
    + `<input type="text" class="rm-q" placeholder="이모지 검색…">`
    + `<div class="rm-body">`
    +   `<div class="rm-sec">자주 사용</div><div class="rm-grid">${freq.map(btn).join("")}</div>`
    +   (customNames.length ? `<div class="rm-sec">커스텀 (${customNames.length})</div><div class="rm-grid rm-custom">${customNames.slice(0,120).map(btn).join("")}</div>` : "")
    + `</div>`;
  document.body.appendChild(menu);
  const r=anchor.getBoundingClientRect();
  menu.style.left=Math.min(r.left, innerWidth-menu.offsetWidth-10)+"px";
  menu.style.top=(r.top - menu.offsetHeight - 6 > 0 ? r.top - menu.offsetHeight - 6 : r.bottom + 6)+"px";
  const send = async name => {
    menu.remove();
    try{
      const j = await (await fetch("react.php", {method:"POST", headers:{"Content-Type":"application/json"},
        body: JSON.stringify({request_id:id, ts, name, on:true})})).json();
      if(!j.ok){ String(j.error||"").includes("missing_scope") ? scopeAlert() : alert("반응 실패: " + (j.error||"?")); }
      else pushRecentReact(name);                          // 자주 사용 목록 즉시 갱신
    }catch(e){}
    loadComments(id);
  };
  const bindBtns = scope => scope.querySelectorAll(".re").forEach(b=>b.addEventListener("click", ev=>{ ev.stopPropagation(); send(b.dataset.name); }));
  bindBtns(menu);
  const warnMore = menu.querySelector(".rm-warn-more");
  if(warnMore) warnMore.addEventListener("click", ev=>{ ev.stopPropagation(); scopeAlert(); });
  // 검색: 표준 EMOJI 이름 + 커스텀 이름 통합
  const q = menu.querySelector(".rm-q");
  q.addEventListener("input", ()=>{
    const body = menu.querySelector(".rm-body");
    const kw = q.value.trim().toLowerCase();
    if(!kw){
      body.innerHTML = `<div class="rm-sec">자주 사용</div><div class="rm-grid">${freq.map(btn).join("")}</div>`
        + (customNames.length ? `<div class="rm-sec">커스텀 (${customNames.length})</div><div class="rm-grid rm-custom">${customNames.slice(0,120).map(btn).join("")}</div>` : "");
    } else {
      const std = Object.keys(EMOJI).filter(n=>n.includes(kw)).slice(0,40);
      const cus = customNames.filter(n=>n.includes(kw)).slice(0,60);
      body.innerHTML = `<div class="rm-grid">${std.concat(cus).map(btn).join("") || '<div class="rm-none">검색 결과 없음</div>'}</div>`;
    }
    bindBtns(body);
  });
  q.focus();
  const close=ev=>{ if(!menu.contains(ev.target)){ menu.remove(); document.removeEventListener("mousedown",close);} };
  document.addEventListener("mousedown", close);
}
function renderCmtsBox(id){   // cmtCache[id] 기준으로 댓글 박스 다시 그림 + 최신 댓글로 스크롤
  const box = document.getElementById("cmts-"+id);
  if(!box) return;
  renderCmts(id);                                        // 렌더 + 이벤트 바인딩(공용)
  box.scrollTop = box.scrollHeight;                      // 최신 댓글(맨 아래) 바로 보이게
  setTimeout(()=>{ box.scrollTop = box.scrollHeight; }, 150);   // 이미지 로드 등 늦은 레이아웃 보정
}
async function loadComments(id){
  try{
    const j = await (await fetch("comments.php?request_id="+encodeURIComponent(id), {cache:"no-store"})).json();
    cmtCache[id] = j.comments || [];
    Object.assign(MENTION_NAMES, j.users || {});   // 댓글 멘션 이름 맵 병합
  }catch(e){ cmtCache[id] = []; }
  renderCmtsBox(id);
}
/* 작성 직후: Slack 스레드에 반영될 때까지(파일은 인덱싱이 늦음) 재시도.
   서버 목록이 기대 개수 이상이 될 때만 낙관적 항목을 서버값으로 교체 → 작성 내용이 사라지지 않음 */
async function reloadCommentsUntil(id, expectMin, tries){
  for(let k=0; k<(tries||6); k++){
    await new Promise(r=>setTimeout(r, k===0 ? 400 : 1100));
    try{
      const j = await (await fetch("comments.php?request_id="+encodeURIComponent(id), {cache:"no-store"})).json();
      const arr = j.comments || [];
      Object.assign(MENTION_NAMES, j.users || {});
      if(arr.length >= expectMin){ cmtCache[id] = arr; renderCmtsBox(id); return true; }   // 반영 확인 → 확정 렌더
    }catch(e){ /* 일시 오류: 낙관적 표시 유지하고 재시도 */ }
  }
  return false;   // 끝내 미반영이어도 낙관적 표시는 유지(다음 새로고침/폴링 때 정정)
}
function _nowStr(){ const d=new Date(); return d.getFullYear()+"-"+pad2(d.getMonth()+1)+"-"+pad2(d.getDate())+" "+pad2(d.getHours())+":"+pad2(d.getMinutes()); }
/* ===== 댓글 첨부파일 (📎 / Ctrl+V / 드래그) — 레코드 id 별 대기 목록 ===== */
const cmtPend = {};
function addCmtFiles(id, list){
  cmtPend[id] = cmtPend[id] || [];
  for(let f of list){
    if(!f) continue;
    if(!f.name){ const ext=((f.type||"").split("/")[1]||"bin"); f=new File([f], "pasted-"+Date.now()+"."+ext, {type:f.type}); }
    cmtPend[id].push(f);
  }
  renderCmtPend(id);
}
function renderCmtPend(id){
  const box = document.getElementById("cpend-"+id); if(!box) return;
  const list = cmtPend[id] || [];
  if(!list.length){ box.style.display="none"; box.innerHTML=""; return; }
  box.style.display="";
  box.innerHTML = list.map((f,i)=>{
    const isImg=(f.type||"").indexOf("image/")===0;
    const inner = isImg ? `<img src="${URL.createObjectURL(f)}" alt="">`
                        : `<span class="pf-ic">${ICON.clip}</span><span class="pf-nm">${esc(f.name)}</span>`;
    return `<div class="pf">${inner}<button type="button" class="pf-x" data-i="${i}" title="제거">✕</button></div>`;
  }).join("");
  box.querySelectorAll(".pf-x").forEach(b=>b.addEventListener("click",e=>{ e.stopPropagation(); cmtPend[id].splice(+b.dataset.i,1); renderCmtPend(id); }));
}
async function postComment(id){
  const ed = document.getElementById("cin-"+id);
  const text = ed ? htmlToMrkdwn(ed).trim() : "";
  const files = (cmtPend[id]||[]).slice();
  if(!text && !files.length) return;
  const box = document.getElementById("cmts-"+id);
  // 낙관적 표시: Slack 응답 기다리지 않고 즉시 화면에 추가 (렉 체감 제거)
  if(ed) ed.innerHTML = "";
  cmtPend[id] = []; renderCmtPend(id);
  cmtCache[id] = cmtCache[id] || [];
  const baseCount = cmtCache[id].length;                 // 전송 전 개수(반영 확인용)
  const sentCount = files.length ? files.length : 1;     // 새로 생기는 Slack 메시지 수(텍스트는 첫 파일에 포함)
  cmtCache[id].push({ author_name: ME, body: text || (files.length?`_(파일 ${files.length}개 전송 중…)_`:""), created_at: _nowStr(), files: [] });
  renderCmtsBox(id);   // 즉시 반영(모달/드로어/인라인 모두 같은 노드)
  // 실제 전송은 백그라운드 → 완료되면 Slack 기준으로 재동기화
  try{
    if(files.length){                      // 파일: 건당 업로드(첫 파일에 텍스트 코멘트)
      for(let i=0;i<files.length;i++){
        const fd=new FormData();
        fd.append("request_id", id);
        if(i===0 && text) fd.append("text", text);
        fd.append("file", files[i]);
        const j=await (await fetch("comments.php",{method:"POST",body:fd})).json();
        if(!j.ok) throw new Error(j.error==="missing_scope" ? "권한 부족(files:write 스코프 필요)" : (j.error||"실패"));
      }
    } else {
      const j = await (await fetch("comments.php", {
        method:"POST", headers:{"Content-Type":"application/json"},
        body: JSON.stringify({request_id:id, text})
      })).json();
      if(!j.ok) throw new Error(j.error || "실패");
    }
    reloadCommentsUntil(id, baseCount + sentCount, 8);   // Slack 반영될 때까지 재시도(낙관적 표시 유지)
  }catch(err){
    alert("댓글 작성 실패: " + err.message);
    loadComments(id);   // 실패 시 서버 기준으로 정리
  }
}

/* 상세 열 때 해당 항목의 진행상태/담당자/완료예정일을 Slack 최신값으로 새로고침(동시편집 대비) */
async function refreshItem(id){
  try{
    const j = await (await fetch("itemfresh.php?id="+encodeURIComponent(id), {cache:"no-store"})).json();
    if(!j.ok) return;
    const r = DATA.find(x=>x.id===id); if(!r) return;
    const changed = (r.status!==j.status) || ((r.asg_id||"")!==(j.asg_id||"")) || ((r.eta||"")!==(j.eta||""));
    r.status=j.status; r.status_id=j.status_id; r.asg_id=j.asg_id||null; r.asg=j.asg; r.eta=j.eta||null;
    if(changed && openId===id) render();   // 값이 바뀌었고 아직 열려 있으면 상세 갱신
  }catch(e){ /* 무시 */ }
}
function bindRows(box){
  box.querySelectorAll(".row").forEach(el=>{
    el.addEventListener("click",()=>{
      const id = el.dataset.id;
      const opening = (openId !== id);
      openId = opening ? id : null;
      openIn = box.id === "unlist" ? "unlist" : "list";
      if(opening){
        const r = DATA.find(x=>x.id===id);   // 댓글 패널 상태는 마지막 값 유지(showCmts)
        if(r && !r.is_read && loadUi().autoRead!==false) markRead(id, 1, false);   // 설정: 열면 자동 읽음
        pushRecent(r);   // 최근 본 항목 기록
        if(!archivedMode) refreshItem(id);   // 진행상태/담당자 최신값으로 갱신(동시편집 대비)
      }
      render();
      if(opening && showCmts) loadComments(id);   // 열 때 최신 댓글 자동 로드
    });
  });
  box.querySelectorAll(".cmtToggle").forEach(el=>{
    el.addEventListener("click", e=>{
      e.stopPropagation();
      showCmts = !showCmts;
      saveView();                                    // 열기/닫기 상태 저장
      render();
      if(showCmts && openId) loadComments(openId);   // 열 때 최신 댓글 로드
    });
  });
  box.querySelectorAll(".rdBtn").forEach(el=>{
    el.addEventListener("click",(e)=>{ e.stopPropagation(); markRead(el.dataset.id, +el.dataset.read, true); });
  });
  box.querySelectorAll(".doPin").forEach(el=>{
    el.addEventListener("click",(e)=>{ e.stopPropagation(); markPin(el.dataset.id, +el.dataset.pin); });
  });
  box.querySelectorAll(".doHide").forEach(el=>{
    el.addEventListener("click",(e)=>{ e.stopPropagation(); markHide(el.dataset.id, +el.dataset.hide); });
  });
  box.querySelectorAll(".copyLink").forEach(el=>{
    el.addEventListener("click", async e=>{
      e.stopPropagation();
      const url = el.dataset.url, old = el.textContent;
      try{ await navigator.clipboard.writeText(url); }
      catch(_){ const ta=document.createElement("textarea"); ta.value=url; document.body.appendChild(ta); ta.select(); document.execCommand("copy"); ta.remove(); }
      el.textContent = "복사됨!";
      setTimeout(()=>{ el.textContent = old; }, 1200);
    });
  });
  // 제목+슬랙링크 복사 (보드별 list_id 로 permalink 구성)
  box.querySelectorAll(".copyTitle").forEach(el=>{
    el.addEventListener("click", async e=>{
      e.stopPropagation();
      const base = el.dataset.list ? LIST_URL.replace(/[^\/]+$/, el.dataset.list) : LIST_URL;
      const text = el.dataset.title + "\n" + base + "?record_id=" + el.dataset.id;
      try{ await navigator.clipboard.writeText(text); }
      catch(_){ const ta=document.createElement("textarea"); ta.value=text; document.body.appendChild(ta); ta.select(); document.execCommand("copy"); ta.remove(); }
      const old = el.textContent;
      el.textContent = "✅";
      setTimeout(()=>{ el.textContent = old; }, 1200);
    });
  });
  box.querySelectorAll(".chk").forEach(el=>{
    el.addEventListener("click", e=>e.stopPropagation());
    el.addEventListener("change", e=>{
      if(e.target.checked) selected.add(e.target.dataset.id);
      else selected.delete(e.target.dataset.id);
      updateSelUI();   // 체크 즉시 액션 버튼 노출/숨김
    });
  });
  box.querySelectorAll(".edit-status").forEach(el=>{
    el.addEventListener("click", e=>e.stopPropagation());
    el.addEventListener("change", e=>{ e.stopPropagation(); updateField(el.dataset.id,"status",e.target.value); });
  });
  box.querySelectorAll(".asg-box").forEach(bx=>{
    const id=bx.dataset.id, menu=bx.querySelector(".asg-menu");
    bx.addEventListener("click", e=>{
      const add=e.target.closest(".asg-add");
      if(add){ e.stopPropagation(); menu.hidden=!menu.hidden; const s=bx.querySelector(".asg-search"); if(!menu.hidden && s) setTimeout(()=>s.focus(),0); return; }
      const x=e.target.closest(".asg-x");
      if(x){ e.stopPropagation(); const cb=[...bx.querySelectorAll(".asg-opt input")].find(i=>i.value===x.dataset.uid); if(cb) cb.checked=false; applyAsg(bx,id); return; }
    });
    menu.addEventListener("click", e=>e.stopPropagation());
    bx.addEventListener("change", e=>{ if(e.target.matches(".asg-opt input")){ e.stopPropagation(); applyAsg(bx,id); } });
    const sr=bx.querySelector(".asg-search");
    if(sr) sr.addEventListener("input", ()=>{ const q=sr.value.toLowerCase(); bx.querySelectorAll(".asg-opt").forEach(o=>{ o.style.display=o.textContent.toLowerCase().includes(q)?'':'none'; }); });
  });
  box.querySelectorAll(".edit-eta").forEach(el=>{
    el.addEventListener("click", e=>e.stopPropagation());
    el.addEventListener("change", e=>{ e.stopPropagation(); updateField(el.dataset.id,"eta",e.target.value); });
  });
  box.querySelectorAll(".cmt-input").forEach(el=>{
    el.addEventListener("click", e=>e.stopPropagation());
    el.addEventListener("input", ()=>onCmtInput(el));
    el.addEventListener("blur", ()=>setTimeout(hideMention, 150));
    el.addEventListener("keydown", e=>{
      if(mentionActive()){   // 자동완성 열림: 방향키/Enter/Tab/Esc 로 선택
        if(e.key==="ArrowDown"){ e.preventDefault(); _mActive=(_mActive+1)%_mMatches.length; mentionNavActive(); return; }
        if(e.key==="ArrowUp"){   e.preventDefault(); _mActive=(_mActive-1+_mMatches.length)%_mMatches.length; mentionNavActive(); return; }
        if(e.key==="Enter"||e.key==="Tab"){ e.preventDefault(); pickMention(_mActive); return; }
        if(e.key==="Escape"){ e.preventDefault(); hideMention(); return; }
      }
      if(e.key==="Enter" && (e.ctrlKey||e.metaKey)){ e.preventDefault(); postComment(el.id.replace("cin-","")); }   // Ctrl/Cmd+Enter 전송
    });
    el.addEventListener("paste", e=>{                            // Ctrl+V: 클립보드 파일/이미지 첨부
      const items=(e.clipboardData||{}).items||[], files=[];
      for(const it of items){ if(it.kind==="file"){ const f=it.getAsFile(); if(f) files.push(f); } }
      if(files.length){ e.preventDefault(); e.stopPropagation(); addCmtFiles(el.id.replace("cin-",""), files); }
    });
  });
  box.querySelectorAll(".tb").forEach(el=>{
    el.addEventListener("mousedown", e=>e.preventDefault());   // 클릭해도 에디터 선택 유지
    el.addEventListener("click", e=>{
      e.stopPropagation();
      const ed=document.getElementById("cin-"+el.dataset.id), a=el.dataset.act;
      if(!ed) return; ed.focus();
      try{ document.execCommand('styleWithCSS', false, null); }catch(_){}
      if(a==="b") document.execCommand('bold');
      else if(a==="i") document.execCommand('italic');
      else if(a==="s") document.execCommand('strikeThrough');
      else if(a==="code"){ const t=(window.getSelection().toString()||'코드'); document.execCommand('insertHTML', false, '<code>'+t.replace(/[&<>]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;'}[c]))+'</code>'); }
      else if(a==="link"){ const u=prompt("링크 URL:"); if(u) document.execCommand('createLink', false, u); }
    });
  });
  box.querySelectorAll(".cmt-send").forEach(el=>{
    el.addEventListener("click", e=>{ e.stopPropagation(); postComment(el.dataset.id); });
  });
  box.querySelectorAll(".cmt-att").forEach(el=>{                 // 📎 버튼 → 파일 선택창
    el.addEventListener("click", e=>{ e.stopPropagation(); const fi=document.getElementById("cfile-"+el.dataset.id); if(fi) fi.click(); });
  });
  box.querySelectorAll(".cmt-file").forEach(el=>{
    el.addEventListener("change", e=>{ e.stopPropagation(); const id=el.id.replace("cfile-",""); if(el.files.length){ addCmtFiles(id, [...el.files]); el.value=""; } });
  });
  box.querySelectorAll(".cmt-form").forEach(el=>{               // 폼 위로 드래그드롭
    const id = (el.querySelector(".cmt-input")||{}).id?.replace("cin-","");
    if(!id) return;
    el.addEventListener("dragover", e=>{ e.preventDefault(); e.stopPropagation(); el.classList.add("cmt-drag"); });
    el.addEventListener("dragleave", e=>{ if(e.target===el) el.classList.remove("cmt-drag"); });
    el.addEventListener("drop", e=>{ e.preventDefault(); e.stopPropagation(); el.classList.remove("cmt-drag");
      const fs=[...((e.dataTransfer&&e.dataTransfer.files)||[])]; if(fs.length) addCmtFiles(id, fs); });
  });
  bindCmtTools(box);   // 내 댓글 수정/삭제 (초기 캐시 렌더분)
  bindLightbox(box);
}

/* 이미지 클릭 → 라이트박스 열기 (같은 묶음 내 이미지들로 슬라이드) */
function bindLightbox(scope){
  scope.querySelectorAll(".lb").forEach(el=>{
    el.addEventListener("click", e=>{
      e.stopPropagation();
      const group = el.closest(".atts-list, .cmt-files") || scope;
      const nodes = [...group.querySelectorAll(".lb")];
      const imgs = nodes.map(x=>({ type:x.dataset.type||"image", full:x.dataset.full, src:x.dataset.src,
                                   name:x.dataset.name||"", dl:x.dataset.dl||x.dataset.full }));
      lbOpen(imgs, Math.max(0, nodes.indexOf(el)));
    });
  });
}

/* 화면 밖 행은 CSS(content-visibility)가 계산을 건너뛰고 --rowh 높이로 자리만 잡는다.
   글자 크기·컴팩트 설정과 글꼴에 따라 달라지므로 앞쪽 몇 행을 실제로 재서 정한다.
   all: 이미 그려진 행의 모양이 바뀔 때(설정 변경) — 건너뛴 행은 옛 높이를 물고 있어 한 번 전부 다시 잰다 */
function fitRowH(all){
  const rows = [...document.querySelectorAll(all ? ".cols .listbox > .row" : "#list > .row")].slice(0, all ? undefined : 30);
  if(!rows.length) return;
  rows.forEach(r=>{ r.style.contentVisibility = "visible"; r.style.minHeight = "0"; });
  const h = Math.max(...rows.map(r=>r.getBoundingClientRect().height));
  rows.forEach(r=>{ r.style.contentVisibility = r.style.minHeight = ""; });
  if(h > 0) document.querySelector(".cols").style.setProperty("--rowh", h + "px");
}
if(document.fonts) document.fonts.addEventListener("loadingdone", ()=>fitRowH());   // 웹폰트가 늦게 적용되면 다시 잰다

function paint(box, items, detailId){
  if(items.length === 0){ box.innerHTML = '<div class="err">표시할 항목이 없습니다.</div>'; return; }
  box.innerHTML = items.map(r => rowHtml(r, detailId)).join("");
  bindRows(box);
  resolveMentions(box);   // 본문 멘션 이름 해석
}

/* ---------- 댓글 영역 크기 조절(드래그) + 크기 기억 ---------- */
const CMT_W_KEY="slackapi_cmt_w", CMT_H_KEY="slackapi_cmt_h", CMT_IN_H_KEY="slackapi_cmt_input_h";
function applyCmtSize(){
  const panel=document.querySelector(".detail-cmts");
  if(!panel) return;                       // 댓글 패널이 열려있을 때만
  const list=panel.querySelector(".cmts");
  const input=panel.querySelector(".cmt-input");
  const w=localStorage.getItem(CMT_W_KEY); if(w) panel.style.width=w+"px";
  const h=localStorage.getItem(CMT_H_KEY); if(list&&h) list.style.height=h+"px";
  const ih=localStorage.getItem(CMT_IN_H_KEY); if(input&&ih) input.style.height=ih+"px";   // 입력창 높이 복원
  // 드래그로 크기 바꾸면(마우스 놓을 때) 기록
  panel.addEventListener("mouseup",()=>localStorage.setItem(CMT_W_KEY, Math.round(panel.getBoundingClientRect().width)));
  if(list) list.addEventListener("mouseup",()=>localStorage.setItem(CMT_H_KEY, Math.round(list.getBoundingClientRect().height)));
  if(input) input.addEventListener("mouseup",()=>localStorage.setItem(CMT_IN_H_KEY, Math.round(input.getBoundingClientRect().height)));   // 입력창 높이 저장
}

/* 선택 UI만 갱신(리스트 재렌더 없이) — 체크 즉시 액션 버튼 노출 */
function updateSelUI(items){
  items = items || filteredItems();
  const selAll = document.getElementById("selAll");
  if(selAll) selAll.checked = items.length>0 && items.every(r=>selected.has(r.id));
  const info = document.getElementById("selInfo");
  if(info) info.textContent = selected.size>0 ? `${selected.size}개 선택됨` : "전체 선택";
  const acts = document.getElementById("selActions");
  if(acts) acts.hidden = selected.size === 0;
}

/* 상단 리스트 탭 (전체/블루소프트/와이오즈) */
/* ===== Gmail 탭 — 업무 탭과 별개인 버튼. 누르면 Gmail 페이지(gmail/ = gmail/index.php)로 간다.
   Gmail 페이지는 이 화면과 같은 머리말(제목·업무 탭·Gmail 탭)을 갖고, 업무 탭을 누르면 그 보드로 돌아온다(?board=).
   예전엔 이 화면 안에 Gmail 화면을 끼워 넣었는데, 주소가 늘 lists.php 라 새로고침·뒤로가기·페이지 이동이 어긋나고
   Gmail 만 볼 때도 업무 목록 데이터를 계속 받아서 별도 페이지로 바꿨다.
   배지 = 안 읽은 대화 수(Gmail 받은편지함 숫자와 같은 기준).
   숫자는 DB 기준이라, 새 메일을 DB 에 넣는 동기화가 멈춰 있으면(Gmail 감시 데몬 없음 + Gmail 화면 안 열림)
   이 화면에서 대신 동기화를 돌린다 — Gmail 화면의 '3분 넘게 멈추면 브라우저가 대신' 과 같은 방식.
   여러 곳에서 동시에 돌려도 서버가 계정별로 잠가 한 번만 돈다(gmail_sync.php). ===== */
const GMAIL_POLL_MS = 20000, GMAIL_STALE_SEC = 120;
let gmailPollTimer = null, gmailSyncing = false;
async function pollGmailUnread(){
  clearTimeout(gmailPollTimer);
  const el = document.getElementById("gmailCnt");
  try{
    const j = await (await fetch("gmail/index.php?ping=1&unread=1", {cache:"no-store"})).json();
    const ok = j && j.ok && j.configured;
    const n = ok ? (j.unread || 0) : 0;
    el.textContent = n > 999 ? "999+" : String(n);
    el.hidden = n <= 0;
    if(ok && j.sync_age > GMAIL_STALE_SEC && !gmailSyncing){
      gmailSyncing = true;
      fetch("gmail/gmail_sync.php", {cache:"no-store"}).then(r => r.json()).catch(() => null)
        .then(s => {
          gmailSyncing = false; pollGmailUnread();                      // 끝나면 바로 숫자 다시
          if(s && s.body_left > 0) fetch("gmail/gmail_sync.php?warm=1", {cache:"no-store"}).catch(() => null);   // 본문 미리 받기 1회(십여 초) — Gmail 화면에서 열 때 기다리지 않게
        });
    }
  }catch(e){ /* 배지는 부가 정보 — 실패하면 다음 주기에 */ }
  gmailPollTimer = setTimeout(pollGmailUnread, GMAIL_POLL_MS);
}
document.getElementById("gmailTab").addEventListener("click", ()=>{
  if(!GMAIL_READY){
    alert("Gmail 연동 정보가 없습니다.\n마이페이지에서 Gmail 주소와 앱 비밀번호를 등록하면 사용할 수 있습니다.\n\n확인을 누르면 마이페이지로 이동합니다.");
    location.href = "../index.php?view=profile&focus=gmail";
    return;
  }
  location.href = "gmail/";
});

function renderBTabs(){
  const box0 = document.getElementById("btabs");
  if(archivedMode){ if(box0) box0.style.display="none"; return; }   // 보관은 전부 유비온 → 탭 숨김
  if(box0) box0.style.display="";
  const counts = { all: DATA.length };
  DATA.forEach(r=>counts[r.board] = (counts[r.board]||0) + 1);
  const tabs = [["all","전체"], ["블루소프트","유비온"], ["와이오즈","와이오즈"]];
  const box = document.getElementById("btabs");
  if(!box) return;
  box.innerHTML = tabs.map(([v,l])=>
    `<button type="button" class="btab${v===fboardTab?' on':''}" data-b="${escAttr(v)}">${esc(l)} <span class="btab-n">${counts[v]||0}</span></button>`).join("");
  box.querySelectorAll(".btab").forEach(t=>t.addEventListener("click", ()=>{
    fboardTab = t.dataset.b; clearPresetSel(); saveFilters(); openId = null; buildAllMS();
    if(archivedMode) loadArchived(0); else render();
  }));
}
function render(){
  mnSeed();   // 멘션 이름 맵 최신화
  const items = filteredItems();
  document.getElementById("count").textContent = items.length + "건";
  // 마감 지연 배지 (활성 목록 기준, 숨김 제외)
  const dueN = DATA.filter(r=>!r.is_hidden && overdueDays(r)>0).length;
  const dueBtn = document.getElementById("dueBtn");
  if(dueBtn){
    dueBtn.hidden = dueN===0 && !dueOnly;
    document.getElementById("dueCnt").textContent = dueN;
    dueBtn.classList.toggle("on", dueOnly);
  }
  renderBTabs();
  const hc = DATA.filter(r=>r.is_hidden).length;   // 숨김 개수 → 토글 버튼에 표시
  document.getElementById("toggleHidden").dataset.tip = (showHidden?"숨김 가리기":"숨김 보기") + (hc?` (${hc})`:"");
  document.getElementById("hidCnt").textContent = hc || "";
  document.getElementById("hidIco").innerHTML = showHidden ? ICON.eye : ICON.eyeOff;   // 숨김 보는 중 = 뜬 눈
  // 탭 제목 배지: 안읽음 개수(숨김 제외)
  const uc = DATA.filter(r=>!r.is_read && !r.is_hidden).length;
  document.title = (uc>0 ? `(${uc}) ` : "") + "유지보수 요청";
  updateSelUI(items);   // 선택 개수/액션 버튼/전체선택 체크 상태 갱신
  const showUn = splitOn && !archivedMode;      // 미지정 패널(좌측) — 보관 모드에선 숨김
  const un = showUn ? unassignedItems() : [];
  // 미지정 항목은 전체 목록과 미지정 패널 양쪽에 있다. 상세를 두 곳에 그리면 모달 뒤 목록도 같이 펼쳐지고,
  // 댓글 영역 id(cmts-…)가 겹쳐 댓글이 안 보이는 쪽에 채워진다(모달은 '불러오는 중'에서 멈춤) → 누른 쪽 한 곳에만
  const inList = !!openId && items.some(r=>r.id===openId), inUn = !!openId && un.some(r=>r.id===openId);
  const detailIn = inUn && (openIn==="unlist" || !inList) ? "unlist" : (inList ? "list" : null);
  paint(document.getElementById("list"), items, detailIn==="list" ? openId : null);

  if(showUn){
    document.getElementById("uncount").textContent = un.length + "건";
    paint(document.getElementById("unlist"), un, detailIn==="unlist" ? openId : null);
  }
  fitRowH();        // 행 높이 통일(화면 밖 행 건너뛰기용)
  applyCmtSize();   // 댓글 영역 사용자 지정 크기 복원
  placeDetail();    // 상세 보기: 모달 모드면 상세를 팝업으로 이동
}

/* ===== 상세 보기 모달 (설정에서 슬라이드/모달 선택) — 렌더된 .detail 노드를 팝업으로 이동(바인딩 유지) ===== */
document.body.insertAdjacentHTML("beforeend", `
  <div id="detailModal" class="detail-modal" hidden>
    <div class="dm-panel">
      <div class="dm-head"><span class="dm-title" id="dmTitle"></span><button type="button" id="dmCopy" class="dm-copy tip" data-tip="제목복사" title="제목복사">📋</button></div>
      <button type="button" id="dmClose" class="dm-close" title="닫기 (Esc)">✕</button>
      <div class="dm-body"></div>
    </div>
  </div>`);
function placeDetail(){
  const modal=document.getElementById("detailModal"); if(!modal) return;
  const body=modal.querySelector(".dm-body");
  const dv=loadUi().detailView;
  if((dv==="modal" || dv==="drawer" || dv==="drawerLeft") && openId){
    modal.classList.toggle("as-drawer", dv==="drawer" || dv==="drawerLeft");   // 좌/우 슬라이드(드로어)
    modal.classList.toggle("as-drawer-left", dv==="drawerLeft");
    const det=document.querySelector("#list .detail") || document.querySelector("#unlist .detail");
    if(det){
      body.innerHTML=""; body.appendChild(det); modal.hidden=false; applyCmtSize();   // 상세를 팝업/드로어로 이동
      const r=DATA.find(x=>x.id===openId), t=document.getElementById("dmTitle"); if(t) t.textContent = r ? (r.title||"") : "";   // 상단 제목
    }
    else { modal.hidden=true; body.innerHTML=""; }
  } else if(!modal.hidden){ modal.hidden=true; body.innerHTML=""; }
  applyDrawerWidth();   // 좌/우 슬라이드 폭(화면 비율) 적용
  document.body.classList.toggle("modal-open", !modal.hidden);   // 열렸을 때 배경 스크롤 잠금
}
/* 드로어(좌/우)일 때만 폭 = 화면 비율(%) 적용. 모달/슬라이드는 CSS 기본 */
function applyDrawerWidth(){
  const modal=document.getElementById("detailModal"); if(!modal || modal.hidden) return;
  const panel=modal.querySelector(".dm-panel"); if(!panel) return;
  panel.style.width = modal.classList.contains("as-drawer") ? (Math.max(20,Math.min(100, loadUi().drawerPct||60))+"vw") : "";
}
/* '슬라이드 폭' 설정 줄은 좌/우 슬라이드 모드에서만 노출 */
function toggleDrawerPctRow(){
  const row=document.getElementById("drawerPctRow"); if(!row) return;
  const dv=loadUi().detailView;
  row.style.display = (dv==="drawer" || dv==="drawerLeft") ? "" : "none";
}
function closeDetailModal(){ if(openId){ openId=null; render(); } }
document.getElementById("dmClose").addEventListener("click", e=>{ e.stopPropagation(); closeDetailModal(); });
document.getElementById("dmCopy").addEventListener("click", async e=>{   // 모달/드로어 제목 복사(리스트 제목복사와 동일)
  e.stopPropagation();
  const r=DATA.find(x=>String(x.id)===String(openId)); if(!r) return;
  const base = r.list_id ? LIST_URL.replace(/[^\/]+$/, r.list_id) : LIST_URL;
  const text = (r.title||"") + "\n" + base + "?record_id=" + r.id;
  try{ await navigator.clipboard.writeText(text); }
  catch(_){ const ta=document.createElement("textarea"); ta.value=text; document.body.appendChild(ta); ta.select(); document.execCommand("copy"); ta.remove(); }
  const b=document.getElementById("dmCopy"), old=b.textContent; b.textContent="✅"; setTimeout(()=>{ b.textContent=old; }, 1200);
});
document.getElementById("detailModal").addEventListener("click", e=>{ if(e.target.id==="detailModal") closeDetailModal(); });
document.addEventListener("keydown", e=>{   // ESC → 상세(모달/드로어/인라인) 닫기. 단, 입력·편집 중엔 무시
  if(e.key!=="Escape" || !openId) return;
  const t=e.target;
  if(t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName||""))) return;
  closeDetailModal();
});

/* ===== Slack 리스트 링크 → 화면 안 팝업 =====
   본문·댓글의 coursemos.slack.com/lists/…?record_id=Rec… 링크는 Slack 으로 보내지 않고 이 화면에서 그 요청을 띄운다
   (coursemos 계정이 아니면 Slack 링크로 들어갈 수 없다). 상세 모달 위에 뜨고, 머리글을 끌어 옮기고 오른쪽 아래 모서리로 크기를 바꾼다.
   Ctrl/Shift+클릭은 원래대로 새 탭(Slack). 위치·크기는 기억한다. */
const REC_LINK_RE = /^https:\/\/[\w-]+\.slack\.com\/lists\/[^?#]+\?(?:[^#]*&)?record_id=(Rec[0-9A-Za-z]+)/;
const RECPOP_KEY = "slackapi_recpop";
document.body.insertAdjacentHTML("beforeend", `
  <div id="recPop" class="rec-pop" role="dialog" hidden>
    <div class="rp-head" title="끌어서 옮기기">
      <span class="rp-title"></span>
      <button type="button" class="rp-main" title="이 요청을 목록에서 열기">목록에서 열기</button>
      <a class="rp-slack" target="_blank" rel="noopener" title="Slack 에서 열기">Slack</a>
      <button type="button" class="rp-close" title="닫기 (Esc)">✕</button>
    </div>
    <div class="rp-body"></div>
  </div>`);
const recPop = document.getElementById("recPop");
let recPopSeq = 0;   // 팝업 안에서 다른 링크를 연달아 누르면 늦게 온 이전 응답은 버린다
function placeRecPop(){
  let s = {}; try{ s = JSON.parse(localStorage.getItem(RECPOP_KEY)||"{}")||{}; }catch(e){}
  const w = Math.min(s.w||760, innerWidth-16), h = Math.min(s.h||Math.round(innerHeight*0.78), innerHeight-16);
  const x = s.x!=null ? s.x : Math.round((innerWidth-w)/2)+40, y = s.y!=null ? s.y : 56;
  Object.assign(recPop.style, { width:w+"px", height:h+"px",
    left:Math.max(0, Math.min(x, innerWidth-w))+"px", top:Math.max(0, Math.min(y, innerHeight-48))+"px" });
}
function saveRecPop(){
  const b = recPop.getBoundingClientRect();
  try{ localStorage.setItem(RECPOP_KEY, JSON.stringify({x:Math.round(b.left), y:Math.round(b.top), w:Math.round(b.width), h:Math.round(b.height)})); }catch(e){}
}
function closeRecPop(){ recPopSeq++; recPop.hidden = true; recPop.querySelector(".rp-body").innerHTML = ""; }
async function openRecPop(id, href){
  const seq = ++recPopSeq, body = recPop.querySelector(".rp-body"), title = recPop.querySelector(".rp-title");
  recPop.dataset.id = id;
  Object.assign(recPop.querySelector(".rp-slack"), { href, textContent:"Slack", title:"Slack 에서 열기" });
  recPop.querySelector(".rp-main").hidden = true;
  title.textContent = "불러오는 중…";
  body.innerHTML = '<div class="cmt-loading">불러오는 중…</div>';
  if(recPop.hidden){ recPop.hidden = false; placeRecPop(); }
  let r = DATA.find(x=>x.id===id);
  if(!r){   // 지금 목록에 없는 요청(보관·다른 탭 등) → 서버에서 1건
    try{ r = ((await (await fetch("data.php?id="+encodeURIComponent(id), {cache:"no-store"})).json()).rows||[])[0]; }catch(e){}
  }
  if(seq!==recPopSeq) return;
  if(!r){
    title.textContent = "찾을 수 없는 요청";
    body.innerHTML = '<div class="cmt-empty">이 화면에 없는 요청입니다 (다른 리스트이거나 아직 동기화 전). 위의 Slack 링크로 열어 보세요.</div>';
    return;
  }
  title.textContent = r.title || "";
  recPop.querySelector(".rp-main").hidden = !DATA.some(x=>x.id===id) || archivedMode !== !!r.archived;
  body.innerHTML = `
    <div class="meta">${metaItem('요청자', r.req||'—')}${metaItem('진행상태', r.status||'—')}${metaItem('처리담당자', r.asg||'—')}
      ${metaItem('요청일', r.date?fmtYmd(r.date):fmtDate(r.created))}${r.done?metaItem('완료일', fmtYmd(r.done)):''}${metaItem('갱신', fmtDT(r.updated))}${r.archived?metaItem('구분', '🗄️ 보관'):''}</div>
    <div class="body-card">${mrkdwn(r.body)}</div>
    ${attHtml(r.attachments)}
    <div class="rp-cmts-title">💬 댓글${r.cmt_count>0?` <span class="cmts-n">${r.cmt_count}</span>`:''}</div>
    <div class="rp-cmts"><div class="cmt-loading">댓글 불러오는 중…</div></div>`;
  bindLightbox(body); resolveMentions(body);
  let html;
  try{
    const j = await (await fetch("comments.php?request_id="+encodeURIComponent(id), {cache:"no-store"})).json();
    Object.assign(MENTION_NAMES, j.users || {});
    html = cmtHtml(j.comments || []);
  }catch(e){ html = '<div class="cmt-empty">댓글을 불러오지 못했습니다.</div>'; }
  if(seq!==recPopSeq) return;
  const box = body.querySelector(".rp-cmts"); box.innerHTML = html; bindLightbox(box); resolveMentions(box);
}
document.addEventListener("click", e=>{   // 캡처 단계: 행 클릭 등 다른 처리보다 먼저 가로챈다
  const a = e.target.closest && e.target.closest("a[href]"); if(!a || a.classList.contains("rp-slack")) return;
  const m = REC_LINK_RE.exec(a.href); if(!m) return;
  if(e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
  e.preventDefault(); e.stopPropagation();
  openRecPop(m[1], a.href);
}, true);
recPop.querySelector(".rp-close").addEventListener("click", closeRecPop);

/* ===== 접속정보(EnvHub) 팝업 =====
   상세의 LMS 링크 도메인이 EnvHub(access/access.php)에 등록된 학교 운영 주소(schools.ops)와 같으면 '🔑 접속정보' 버튼을 붙이고,
   누르면 그 학교 접속 정보를 위의 같은 팝업(끌어서 이동)으로 띄운다.
   처음엔 학교별 운영 주소만 받고(비밀값 없음), 비밀번호가 든 정보는 버튼을 누를 때 그 학교 것만 받는다. */
var ACCESS_HOSTS = null;   // 호스트 → [{school_id, name}]. var: 위쪽 rowHtml 이 이 줄보다 먼저 불려도 오류 없이 null
const hostOf = u => { try{ return new URL(/^[a-z]+:\/\//i.test(u) ? u : "http://"+u).hostname.toLowerCase().replace(/^www\./, ""); }catch(e){ return ""; } };
function accessSchoolsFor(lms){ const h = lms && ACCESS_HOSTS ? hostOf(lms) : ""; return (h && ACCESS_HOSTS[h]) || []; }
async function loadAccessHosts(){
  try{
    const j = await (await fetch("../access/access_api.php?hosts=1", {cache:"no-store"})).json();
    if(!j || !j.ok) return;
    const m = {};
    (j.rows||[]).forEach(s=>{ const h = hostOf(s.ops); if(h) (m[h] = m[h] || []).push(s); });
    ACCESS_HOSTS = m;
    if(openId) render();   // 이미 열린 상세에 버튼 붙이기
  }catch(e){ /* 접속정보는 부가 기능 — 실패하면 버튼만 안 보인다 */ }
}
loadAccessHosts();
/* EnvHub 서식 칸(Editor.js JSON) → 평문 */
function accText(v){
  v = (v||"").trim();
  if(v.charAt(0)!=="{") return v;
  let d; try{ d = JSON.parse(v); }catch(e){ return v; }
  if(!d || !Array.isArray(d.blocks)) return v;
  const strip = h=>{ const x=document.createElement("div"); x.innerHTML=h||""; return (x.textContent||"").replace(/ /g," "); };
  const item = it => typeof it==="string" ? strip(it) : [strip(it&&it.content), ...((it&&it.items)||[]).map(item)].filter(Boolean).join("\n");
  return d.blocks.map(b=>{ const t=(b&&b.data)||{}; return b&&b.type==="list" ? (t.items||[]).map(it=>"• "+item(it)).join("\n") : strip(t.text); })
    .join("\n").replace(/\n{3,}/g,"\n\n").trim();
}
async function copyTxt(text, btn){
  try{ await navigator.clipboard.writeText(text); }
  catch(_){ const ta=document.createElement("textarea"); ta.value=text; ta.style.cssText="position:fixed;opacity:0"; document.body.appendChild(ta); ta.select(); document.execCommand("copy"); ta.remove(); }
  if(btn){ const o=btn.textContent; btn.textContent="✅"; setTimeout(()=>{ btn.textContent=o; }, 1000); }
}
async function openAccessPop(lms){
  const schools = accessSchoolsFor(lms); if(!schools.length) return;
  const seq = ++recPopSeq, body = recPop.querySelector(".rp-body"), title = recPop.querySelector(".rp-title");
  title.textContent = "🔑 " + schools.map(s=>s.name).join(", ") + " 접속정보";
  recPop.querySelector(".rp-main").hidden = true;
  Object.assign(recPop.querySelector(".rp-slack"), { href:"../access/access.php", textContent:"EnvHub", title:"EnvHub 에서 열기(수정은 여기서)" });
  body.innerHTML = '<div class="cmt-loading">불러오는 중…</div>';
  if(recPop.hidden){ recPop.hidden = false; placeRecPop(); }
  const parts = [];
  for(const s of schools){
    try{
      const j = await (await fetch("../access/access_api.php?school_id="+encodeURIComponent(s.school_id), {cache:"no-store"})).json();
      if(!j.ok) throw new Error(j.error||"실패");
      (j.rows||[]).forEach(row=>parts.push(accessHtml(row, j.groups||[], schools.length>1 || j.rows.length>1)));
    }catch(e){ parts.push(`<div class="cmt-empty">${esc(s.name)}: 접속정보를 불러오지 못했습니다 (${esc(e.message)})</div>`); }
  }
  if(seq!==recPopSeq) return;
  body.innerHTML = parts.join("") || '<div class="cmt-empty">등록된 접속정보가 없습니다.</div>';
}
function accessHtml(row, groups, withName){
  if(!row.access_id) return `<div class="acc-blk">${withName?`<div class="acc-nm">${esc(row.name)}</div>`:''}<div class="cmt-empty">아직 접속정보가 등록되지 않았습니다.</div></div>`;
  const cell = f=>{
    if(f.type==="check" || f.key==="name") return "";
    const raw = f.type==="rich" ? accText(row[f.key]) : String(row[f.key]||"").trim();
    if(!raw) return "";
    const pw = f.type==="pw";
    const shown = f.type==="url" ? `<a href="${escAttr(raw)}" target="_blank" rel="noopener">${esc(raw)}</a>`
                : pw ? `<span class="acc-pw" data-v="${escAttr(raw)}">••••••••</span>` : esc(raw);
    return `<div class="acc-row"><div class="acc-k">${esc(f.label)}</div><div class="acc-v">${shown}</div>
      <div class="acc-btns">${pw?'<button type="button" class="acc-eye" title="보기">보기</button>':''}${(pw||f.copy||f.type==="url"||f.key.endsWith("_id"))?`<button type="button" class="acc-cp" data-cp="${escAttr(raw)}">복사</button>`:''}</div></div>`;
  };
  return `<div class="acc-blk">${withName?`<div class="acc-nm">${esc(row.name)}${row.ver?` <span class="acc-ver">${esc(row.ver)}</span>`:''}</div>`:''}
    ${groups.map(g=>{ const rows = g.fields.map(cell).join(""); return rows ? `<div class="acc-sec">${esc(g.title)}</div>${rows}` : ""; }).join("")}</div>`;
}
document.addEventListener("click", e=>{
  const b = e.target.closest && e.target.closest(".accBtn, .acc-cp, .acc-eye"); if(!b) return;
  e.stopPropagation();
  if(b.classList.contains("accBtn")) openAccessPop(b.dataset.lms);
  else if(b.classList.contains("acc-cp")) copyTxt(b.dataset.cp, b);
  else { const v = b.closest(".acc-row").querySelector(".acc-pw"); const show = v.textContent.startsWith("•");
         v.textContent = show ? v.dataset.v : "••••••••"; b.textContent = show ? "숨기기" : "보기"; }
});
recPop.querySelector(".rp-main").addEventListener("click", ()=>{ const id = recPop.dataset.id; closeRecPop(); openRecent(id); });
recPop.addEventListener("mouseup", saveRecPop);   // 모서리로 크기 바꾼 뒤 기억
(function(){   // 머리글 끌어서 옮기기
  const head = recPop.querySelector(".rp-head"); let sx, sy, ox, oy;
  head.addEventListener("pointerdown", e=>{
    if(e.button !== 0 || e.target.closest("button, a")) return;
    const b = recPop.getBoundingClientRect(); sx = e.clientX; sy = e.clientY; ox = b.left; oy = b.top;
    head.setPointerCapture(e.pointerId); head.classList.add("dragging");
  });
  head.addEventListener("pointermove", e=>{
    if(!head.hasPointerCapture(e.pointerId)) return;
    const w = recPop.offsetWidth;
    recPop.style.left = Math.max(-w+80, Math.min(innerWidth-80, ox + e.clientX - sx)) + "px";   // 머리글 일부는 항상 화면 안
    recPop.style.top  = Math.max(0, Math.min(innerHeight-40, oy + e.clientY - sy)) + "px";
  });
  const end = e=>{ if(head.hasPointerCapture(e.pointerId)){ head.releasePointerCapture(e.pointerId); head.classList.remove("dragging"); saveRecPop(); } };
  head.addEventListener("pointerup", end); head.addEventListener("pointercancel", end);
})();
document.addEventListener("keydown", e=>{   // ESC → 팝업 먼저 닫기(상세 모달은 그대로). 사진 보기·입력 중엔 양보
  if(e.key !== "Escape" || recPop.hidden) return;
  if(document.getElementById("lightbox").classList.contains("open")) return;
  const t = e.target; if(t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName||""))) return;
  e.stopImmediatePropagation(); closeRecPop();
}, true);

/* 선택 항목 일괄 읽음/안읽음 */
async function bulkRead(read){
  const ids = [...selected];
  if(!ids.length){ alert("선택된 항목이 없습니다."); return; }
  try{
    const j = await (await fetch("read.php", {
      method:"POST", headers:{"Content-Type":"application/json"},
      body: JSON.stringify({ids, read})
    })).json();
    if(!j.ok) throw new Error(j.error || "실패");
    ids.forEach(id=>{ const r=DATA.find(x=>x.id===id); if(r) r.is_read = read?1:0; });
    selected.clear();
    render();
  }catch(err){ alert("처리 실패: " + err.message); }
}

/* 읽음/안읽음 처리: 로컬 즉시 반영(재정렬 안 함) + 서버 저장 */
function markRead(id, read, doRender){
  const r = DATA.find(x=>x.id===id);
  if(r) r.is_read = read ? 1 : 0;
  dataTag = "";   // 저장이 실패했을 수도 있으니 다음 갱신은 서버 값으로 다시 그린다
  fetch("read.php", {
    method:"POST", headers:{"Content-Type":"application/json"},
    body: JSON.stringify({request_id:id, read})
  }).catch(()=>{});
  if(doRender) render();
}

/* 정렬: 고정은 항상 최상단, 그 다음 사용자 지정 정렬(설정) */
function sortData(){
  const mode = (loadUi().sort) || "unread";
  const recent = (a,b)=> b.created - a.created;
  DATA.sort((a,b)=>{
    if(a.is_pinned!==b.is_pinned) return b.is_pinned - a.is_pinned;   // 고정 먼저
    if(mode==="recent")   return recent(a,b);
    if(mode==="priority"){ const pa=(a.priority==="긴급")?0:1, pb=(b.priority==="긴급")?0:1; return (pa-pb) || recent(a,b); }
    if(mode==="due"){      const oa=overdueDays(a), ob=overdueDays(b); return (ob-oa) || recent(a,b); }
    if(mode==="diff"){     const da=a.ai_stars||0, db=b.ai_stars||0; return (db-da) || recent(a,b); }
    return (a.is_read - b.is_read) || recent(a,b);   // 기본: 안읽음 우선 + 최신순
  });
}
/* 고정/해제: 로컬 즉시 반영 + 재정렬(상단 이동) + 서버 저장 */
function markPin(id, pin){
  const r = DATA.find(x=>x.id===id);
  if(r) r.is_pinned = pin ? 1 : 0;
  dataTag = "";
  fetch("pin.php", {
    method:"POST", headers:{"Content-Type":"application/json"},
    body: JSON.stringify({request_id:id, pin})
  }).catch(()=>{});
  sortData();
  render();
}
/* 숨김/해제: 로컬 즉시 반영 + 서버 저장 */
function markHide(id, hide){
  const r = DATA.find(x=>x.id===id);
  if(r) r.is_hidden = hide ? 1 : 0;
  dataTag = "";
  fetch("hide.php", {
    method:"POST", headers:{"Content-Type":"application/json"},
    body: JSON.stringify({request_id:id, hide})
  }).catch(()=>{});
  if(hide && !showHidden) openId = null;   // 숨기면 목록에서 사라지므로 상세 닫기
  render();
}

/* ---------- 헤더 다중선택 필터 드롭다운 (보드별 섹션) ---------- */
let asgLink = false;   // 담당자 '양쪽 보드 동일 적용' — 설정(uiprefs)에서 제어. applyUi() 에서 최신화

const MS = [
  { id:'msPriority', label:'우선순위', dim:'priority', field:'priority' },
  { id:'msTeam',     label:'담당팀',   dim:'team',     field:'team' },
  { id:'msKind',     label:'접수분류', dim:'kind',     field:'kind', boards:["블루소프트"] },   // 유비온 리스트에만 있는 컬럼
  { id:'msStatus',   label:'진행상태', dim:'status',   field:'status' },
  { id:'msAsg',      label:'담당자',   dim:'asg',      field:'asg' },
];
// 진행상태·우선순위는 보드별 고정 목록(기존 방식 유지), 담당팀·담당자는 데이터 기반
const CANON = {
  priority: { "블루소프트":["긴급","일반"], "와이오즈":["긴급","중요","일반"] },
  kind:     { "블루소프트":["유지보수","오류","오류-LXP","유지보수-LXP"] },
  status:   { "블루소프트":BLUE_STATUS,       "와이오즈":YOZ_STATUS },
};
function dimValues(field, board){
  if(CANON[field] && CANON[field][board]) return CANON[field][board];   // 고정 목록
  if(field==='asg'){   // 담당자는 개별 이름으로 분해
    const set=new Set(); DATA.filter(r=>r.board===board).forEach(r=>asgNames(r).forEach(n=>set.add(n)));
    return [...set].sort((a,b)=>a.localeCompare(b,'ko'));
  }
  return [...new Set(DATA.filter(r=>r.board===board).map(r=>r[field]).filter(v=>v && v!=="—"))].sort((a,b)=>a.localeCompare(b,'ko'));
}
function dimSelCount(dim){ return FILT[dim]["블루소프트"].size + FILT[dim]["와이오즈"].size; }
function closeAllMS(){ document.querySelectorAll(".ms-menu").forEach(m=>m.hidden=true); }
function msBtnInner(cfg){ const n=dimSelCount(cfg.dim); return `${esc(cfg.label)}${n?` <span class="ms-n">${n}</span>`:''} <span class="ms-ar">▾</span>`; }
function updateMSBtn(cfg){
  const btn=document.querySelector("#"+cfg.id+" .ms-btn"); if(!btn) return;
  btn.innerHTML=msBtnInner(cfg); btn.classList.toggle("active", dimSelCount(cfg.dim)>0);
}
function buildMS(cfg){
  const cont=document.getElementById(cfg.id); if(!cont) return;
  let menu="";
  const boards = (archivedMode ? ["블루소프트"] : ((fboardTab === "all") ? BOARDS_F : [fboardTab]))   // 보관=유비온만, 그 외 활성 탭 기준
    .filter(b => !cfg.boards || cfg.boards.includes(b));                                               // 특정 보드 전용 필터
  cont.hidden = !boards.length;   // 해당 보드가 없는 탭(예: 와이오즈)에선 버튼 숨김
  boards.forEach(board=>{
    const set=FILT[cfg.dim][board], vals=dimValues(cfg.field, board);
    menu += `<div class="ms-sec">${esc(boardLabel(board))}</div>`;
    menu += vals.length
      ? vals.map(v=>`<label class="ms-item"><input type="checkbox" data-b="${escAttr(board)}" value="${escAttr(v)}" ${set.has(v)?'checked':''}><span>${esc(v)}</span></label>`).join("")
      : '<div class="ms-empty">항목 없음</div>';
  });
  cont.innerHTML =
    `<button type="button" class="ms-btn${dimSelCount(cfg.dim)?' active':''}">${msBtnInner(cfg)}</button>`+
    `<div class="ms-menu" hidden>${menu}</div>`;
  const btn=cont.querySelector(".ms-btn"), menuEl=cont.querySelector(".ms-menu");
  btn.addEventListener("click", e=>{ e.stopPropagation(); const willOpen=menuEl.hidden; closeAllMS(); menuEl.hidden=!willOpen; });
  menuEl.addEventListener("click", e=>e.stopPropagation());
  // 항목 체크박스(data-b) 변경
  menuEl.querySelectorAll("input[data-b]").forEach(inp=>inp.addEventListener("change", ()=>{
    const val=inp.value;
    if(cfg.dim==='asg' && asgLink){                 // 동일 적용: 양쪽 보드에 함께 반영
      BOARDS_F.forEach(b=>{ const s=FILT.asg[b]; if(inp.checked) s.add(val); else s.delete(val); });
      menuEl.querySelectorAll("input[data-b]").forEach(o=>{ if(o.value===val) o.checked=inp.checked; });  // 반대편 체크박스도 시각 반영
    } else {
      const set=FILT[cfg.dim][inp.dataset.b];
      if(inp.checked) set.add(inp.value); else set.delete(inp.value);
    }
    clearPresetSel();   // 수동 변경 → 프리셋 선택 해제
    updateMSBtn(cfg); saveFilters(); openId=null; render();
  }));
}
function buildAllMS(){ MS.forEach(buildMS); }
document.addEventListener("click", closeAllMS);   // 바깥 클릭 시 메뉴 닫기
document.addEventListener("click", ()=>{ document.querySelectorAll(".asg-menu").forEach(m=>m.hidden=true); });   // 담당자 드롭다운 닫기

/* ---------- 필터 상태 저장/복원 (새로고침에도 유지) ---------- */
const FILTER_KEY = "slackapi_filters";   // 운영 lists.php 와 별도 키
const _DIMS = ["priority","team","kind","status","asg"];
function saveFilters(){
  const dump={}; _DIMS.forEach(d=>dump[d]={"블루소프트":[...FILT[d]["블루소프트"]], "와이오즈":[...FILT[d]["와이오즈"]]});
  const state = { filt:dump, fboardTab, search: document.getElementById("search").value, ts: Date.now() };
  localStorage.setItem(FILTER_KEY, JSON.stringify(state));   // 캐시(즉시·동기 → 새로고침 복원의 정본)
  pushFiltersToServer(state);                                // DB(사용자별) — 브라우저 바뀌어도 유지
}
let _filtPushTimer=null, _filtPending=null;
function pushFiltersToServer(state){   // 잦은 호출(키 입력 등) 방지용 디바운스
  _filtPending = state;
  clearTimeout(_filtPushTimer);
  _filtPushTimer = setTimeout(()=>{
    fetch("prefs.php", {method:"POST", headers:{"Content-Type":"application/json"}, body: JSON.stringify({key:"filters", value:_filtPending})}).catch(()=>{});
    _filtPending = null;
  }, 700);
}
/* 새로고침/이탈 직전, 대기 중인 DB 저장을 확실히 전송(디바운스 유실 방지) */
function flushFilters(){
  if(!_filtPending) return;
  clearTimeout(_filtPushTimer);
  try{ navigator.sendBeacon("prefs.php", new Blob([JSON.stringify({key:"filters", value:_filtPending})], {type:"application/json"})); }catch(e){}
  _filtPending = null;
}
window.addEventListener("pagehide", flushFilters);
document.addEventListener("visibilitychange", ()=>{ if(document.visibilityState==="hidden") flushFilters(); });
/* 진입 시 DB에서 내 필터 선택을 받아 적용. DB가 로컬보다 최신일 때만 채택(새로고침 시 로컬 우선). */
async function syncFiltersFromServer(){
  try{
    let localTs = 0; try{ localTs = (JSON.parse(localStorage.getItem(FILTER_KEY)||"{}").ts)||0; }catch(e){}
    const j = await (await fetch("prefs.php?key=filters", {cache:"no-store"})).json();
    if(!j || !j.ok) return;
    if(j.value && j.value.filt){
      if((j.value.ts||0) > localTs) applyFilterState(j.value);   // DB가 더 최신(다른 브라우저에서 변경)일 때만 채택
    } else {
      saveFilters();                                             // 서버 비었으면 현재값을 DB로 이관
    }
  }catch(e){}
}
function restoreFilters(){
  let s = {};
  try { s = JSON.parse(localStorage.getItem(FILTER_KEY) || "{}"); } catch(e){}
  const f = s.filt || {};
  _DIMS.forEach(d=>{ FILT[d] = {"블루소프트":new Set((f[d]&&f[d]["블루소프트"])||[]), "와이오즈":new Set((f[d]&&f[d]["와이오즈"])||[])}; });
  // 구버전(단일 Set: fpri/fteam/fstat/fasg) 저장값 → 블루소프트 필터로 이관(기존 선택 유지)
  if(!s.filt && (s.fpri||s.fteam||s.fstat||s.fasg)){
    FILT.priority["블루소프트"] = new Set(s.fpri||[]);
    FILT.team["블루소프트"]     = new Set(s.fteam||[]);
    FILT.status["블루소프트"]   = new Set(s.fstat||[]);
    FILT.asg["블루소프트"]      = new Set(s.fasg||[]);
  }
  fboardTab = s.fboardTab || "all";
  const sv = s.search || "";
  document.getElementById("search").value = sv;
  filter = sv.toLowerCase().trim();
}

/* ---------- 필터 세트(프리셋): 여러 필터 조합을 이름 붙여 저장 → 선택 시 한 번에 적용 ---------- */
const PRESET_KEY = "slackapi_filter_presets_" + (ME_ID || "me");   // 로컬 캐시(빠른 표시용). 실제 저장소는 DB(prefs.php)
function loadPresets(){ try{ return JSON.parse(localStorage.getItem(PRESET_KEY)||"[]")||[]; }catch(e){ return []; } }
function storePresets(list){
  localStorage.setItem(PRESET_KEY, JSON.stringify(list));   // 캐시 갱신(즉시 반영)
  // DB에 사용자별 저장 → 브라우저/기기 바뀌어도 유지
  fetch("prefs.php", {method:"POST", headers:{"Content-Type":"application/json"}, body: JSON.stringify({key:"filter_presets", value:list})}).catch(()=>{});
}
/* 서버(DB)에서 내 프리셋을 받아 캐시에 반영. 서버가 비어있고 로컬에만 있으면 1회 이관. */
async function syncPresetsFromServer(){
  try{
    const j = await (await fetch("prefs.php?key=filter_presets", {cache:"no-store"})).json();
    if(!j || !j.ok) return;
    if(Array.isArray(j.value)){
      localStorage.setItem(PRESET_KEY, JSON.stringify(j.value));   // 서버값을 정본으로 채택
    } else if(j.value == null){
      const local = loadPresets();
      if(local.length) storePresets(local);   // 서버 비었고 로컬에 있으면 DB로 이관
    }
    renderPresetSelect();
  }catch(e){}
}
/* 현재 필터 상태 스냅샷(= saveFilters 가 저장하는 것과 동일 형태) */
function currentFilterState(){
  const dump={}; _DIMS.forEach(d=>dump[d]={"블루소프트":[...FILT[d]["블루소프트"]], "와이오즈":[...FILT[d]["와이오즈"]]});
  return { filt:dump, fboardTab, search: document.getElementById("search").value };
}
/* 스냅샷을 현재 필터에 적용(모든 차원+보드탭+검색 동시 반영) */
function applyFilterState(st){
  const f = st.filt || {};
  _DIMS.forEach(d=>{ FILT[d] = {"블루소프트":new Set((f[d]&&f[d]["블루소프트"])||[]), "와이오즈":new Set((f[d]&&f[d]["와이오즈"])||[])}; });
  fboardTab = st.fboardTab || "all";
  const sv = st.search || "";
  document.getElementById("search").value = sv;
  document.getElementById("searchClear").hidden = !sv;
  filter = sv.toLowerCase().trim();
  openId = null;
  saveFilters();      // 적용값을 현재 상태로 저장(새로고침에도 유지)
  buildAllMS();       // 필터 버튼/체크 갱신(보드탭 반영)
  render();           // renderBTabs() 로 보드탭 활성표시까지 갱신
}
/* 선택된 프리셋(드롭다운 값)도 새로고침에 유지 — 이름으로 저장(순서 바뀌어도 안전) */
const PRESET_SEL_KEY = "slackapi_preset_sel_" + (ME_ID || "me");
function saveSelectedPreset(name){ try{ localStorage.setItem(PRESET_SEL_KEY, name||""); }catch(e){} }
function loadSelectedPreset(){ try{ return localStorage.getItem(PRESET_SEL_KEY)||""; }catch(e){ return ""; } }
/* 수동으로 필터를 바꾸면 프리셋 선택 표시 해제(더 이상 그 프리셋이 아님) */
function clearPresetSel(){
  saveSelectedPreset("");
  const sel=document.getElementById("presetSel");
  if(sel){ sel.value=""; const d=document.getElementById("presetDel"); if(d) d.hidden=true; }
}
function renderPresetSelect(selectIdx){
  const list = loadPresets();
  const sel = document.getElementById("presetSel");
  sel.innerHTML = `<option value="">필터 선택</option>` + list.map((p,i)=>`<option value="${i}">${esc(p.name)}</option>`).join("");
  let idx = "";
  if(selectIdx!==undefined && selectIdx!=="" && +selectIdx < list.length){
    idx = String(selectIdx);
  } else {                                   // 저장해 둔 선택 프리셋 이름으로 복원
    const nm = loadSelectedPreset();
    const found = nm ? list.findIndex(p=>p.name===nm) : -1;
    idx = found>=0 ? String(found) : "";
  }
  sel.value = idx;
  saveSelectedPreset(idx==="" ? "" : (list[+idx] && list[+idx].name));
  document.getElementById("presetDel").hidden = (sel.value==="");
}
/* 진입 시 저장된 프리셋이 선택돼 있으면 그 필터를 그대로 적용 */
function applySelectedPresetOnLoad(){
  const nm = loadSelectedPreset(); if(!nm) return;
  const p = loadPresets().find(x=>x.name===nm);
  if(p){ applyFilterState(p.state); saveSelectedPreset(nm); renderPresetSelect(); }
}

/* ---------- 헤더 버튼 표시/숨김 (DB 사용자별 저장 + 로컬 캐시) ---------- */
const HDRBTN_KEY = "slackapi_hdrbtns_" + (ME_ID || "me");
const HEADER_BTNS = [
  {id:"dueBtn",       label:"지연"},
  {id:"toggleUn",     label:"미지정"},
  {id:"toggleArch",   label:"보관"},
  {id:"toggleHidden", label:"숨김"},
  {id:"recentDd",     label:"최근"},
  {id:"schoolBtn",    label:"학교"},
  {id:"analyzeDd",    label:"분석"},
  {id:"sync",         label:"동기화"},
  {id:"themeBtn",     label:"테마"},
  {id:"logoutBtn",    label:"로그아웃"},
];
const HDR_IDS = HEADER_BTNS.map(b=>b.id);
const HDR_LABEL = {}; HEADER_BTNS.forEach(b=>HDR_LABEL[b.id]=b.label);
function loadHdrRaw(){ try{ return JSON.parse(localStorage.getItem(HDRBTN_KEY)||"{}")||{}; }catch(e){ return {}; } }
/* 저장 포맷: {order:[id...], hidden:{id:true}}  (구포맷 {id:false} 도 호환) */
function loadHdr(){
  const raw = loadHdrRaw();
  let hidden = {};
  if(raw.hidden && typeof raw.hidden==="object") hidden = {...raw.hidden};
  else for(const k in raw){ if(raw[k]===false) hidden[k]=true; }   // 구포맷 이관
  let order = Array.isArray(raw.order) ? raw.order.filter(id=>HDR_IDS.includes(id)) : [];
  HDR_IDS.forEach(id=>{ if(!order.includes(id)) order.push(id); });   // 누락분은 기본 순서로 뒤에 추가
  return { order, hidden };
}
function saveHdr(state){
  localStorage.setItem(HDRBTN_KEY, JSON.stringify(state));   // 캐시(즉시)
  fetch("prefs.php", {method:"POST", headers:{"Content-Type":"application/json"}, body: JSON.stringify({key:"hdrbtns", value:state})}).catch(()=>{});  // DB(사용자별)
}
/* 표시/숨김 + 실제 헤더 버튼 순서 재배치 */
function applyHdrBtns(){
  const st=loadHdr(), bar=document.querySelector(".filters.iconbar");
  st.order.forEach(id=>{
    const el=document.getElementById(id); if(!el) return;
    el.style.display = st.hidden[id] ? "none" : "";
    if(bar && el.parentNode===bar) bar.appendChild(el);   // order 순서대로 뒤에 재배치
  });
}
function buildHdrToggles(){
  const st=loadHdr(), box=document.getElementById("hdrToggles"); if(!box) return;
  box.innerHTML = st.order.map(id=>`<button type="button" class="pw-tg${st.hidden[id]?'':' on'}" data-id="${id}" draggable="true">${esc(HDR_LABEL[id]||id)}</button>`).join("");
  box.querySelectorAll(".pw-tg").forEach(el=>{
    el.addEventListener("click", e=>{           // 클릭 = 표시/숨김 토글
      e.stopPropagation();
      const id=el.dataset.id, s=loadHdr();
      if(s.hidden[id]) delete s.hidden[id]; else s.hidden[id]=true;
      saveHdr(s); el.classList.toggle("on", !s.hidden[id]); applyHdrBtns();
    });
    el.addEventListener("dragstart", e=>{ e.stopPropagation(); e.dataTransfer.setData("text/plain", el.dataset.id); e.dataTransfer.effectAllowed="move"; el.classList.add("drag"); });
    el.addEventListener("dragend", ()=>el.classList.remove("drag"));
    el.addEventListener("dragover", e=>{ e.preventDefault(); e.dataTransfer.dropEffect="move"; });
    el.addEventListener("drop", e=>{            // 드롭 = 순서 변경
      e.preventDefault(); e.stopPropagation();
      const from=e.dataTransfer.getData("text/plain"), to=el.dataset.id;
      if(!from || from===to) return;
      const s=loadHdr(); const arr=s.order;
      arr.splice(arr.indexOf(from), 1);
      arr.splice(arr.indexOf(to), 0, from);      // from 을 to 앞자리에 삽입
      saveHdr(s); buildHdrToggles(); applyHdrBtns();
    });
  });
}
async function syncHdrBtnsFromServer(){
  try{
    const j = await (await fetch("prefs.php?key=hdrbtns", {cache:"no-store"})).json();
    if(!j || !j.ok) return;
    if(j.value && typeof j.value==="object" && (Array.isArray(j.value.order) || (j.value.hidden && typeof j.value.hidden==="object") || Object.keys(j.value).length)){
      localStorage.setItem(HDRBTN_KEY, JSON.stringify(j.value));   // 서버값 채택
      applyHdrBtns(); buildHdrToggles();
    } else {
      const raw=loadHdrRaw(); if(Object.keys(raw).length) saveHdr(loadHdr());   // 서버 비었으면 로컬 이관(정규화)
    }
  }catch(e){}
}

/* ---------- 화면 설정: 컴팩트/정렬/자동새로고침 (DB 사용자별) ---------- */
const UIPREF_KEY = "slackapi_uipref_" + (ME_ID || "me");
const UI_DEFAULT = { compact:false, sort:"unread", refresh:60000, font:"md", autoRead:true, asgLink:false, detailView:"slide", drawerPct:60, cols:{} };
const LIST_COLS = [
  {id:"pri",    label:"우선순위"},
  {id:"status", label:"상태"},
  {id:"team",   label:"담당팀"},
  {id:"date",   label:"날짜"},
  {id:"snip",   label:"본문요약"},
];
function loadUi(){ let s={}; try{ s=JSON.parse(localStorage.getItem(UIPREF_KEY)||"{}")||{}; }catch(e){} return {...UI_DEFAULT, ...s, cols:{...(s.cols||{})}}; }
function saveUi(s){
  localStorage.setItem(UIPREF_KEY, JSON.stringify(s));
  fetch("prefs.php", {method:"POST", headers:{"Content-Type":"application/json"}, body: JSON.stringify({key:"uiprefs", value:s})}).catch(()=>{});
}
let _refreshTimer=null;
function refreshTick(){
  bgSync();                                // 데몬 정체 시 폴백 서버 동기화
  if(openId || archivedMode) return;       // 상세 열림/보관 모드에선 목록 갱신 보류
  const y = window.scrollY;                // 스크롤 위치 보존
  load().then(drawn=>{ if(drawn) window.scrollTo(0, y); }).catch(()=>{});
}
function setRefreshInterval(ms){
  if(_refreshTimer){ clearInterval(_refreshTimer); _refreshTimer=null; }
  ms = +ms||0;
  if(ms>0) _refreshTimer = setInterval(refreshTick, ms);   // 주기마다 목록 자동 새로고침
}
function applyUi(){
  const u=loadUi();
  const wrap=document.querySelector(".wrap"); if(!wrap){ setRefreshInterval(u.refresh); return; }
  wrap.classList.toggle("compact", !!u.compact);
  wrap.classList.remove("fs-sm","fs-lg");
  if(u.font==="sm") wrap.classList.add("fs-sm"); else if(u.font==="lg") wrap.classList.add("fs-lg");
  LIST_COLS.forEach(c=> wrap.classList.toggle("hide-"+c.id, u.cols && u.cols[c.id]===false));
  fitRowH(true);           // 글자 크기·컴팩트에 따라 행 높이가 달라진다
  asgLink = !!u.asgLink;   // 담당자 양쪽 보드 동일 적용
  setRefreshInterval(u.refresh);
}
function buildUiControls(){
  const u=loadUi();
  const c=document.getElementById("uiCompact");
  if(c){ c.checked=!!u.compact; c.onchange=()=>{ const s=loadUi(); s.compact=c.checked; saveUi(s); applyUi(); }; }
  const so=document.getElementById("uiSort");
  if(so){ so.value=u.sort; so.onclick=e=>e.stopPropagation(); so.onchange=()=>{ const s=loadUi(); s.sort=so.value; saveUi(s); sortData(); openId=null; render(); }; }
  const rf=document.getElementById("uiRefresh");
  if(rf){ rf.value=String(u.refresh); rf.onclick=e=>e.stopPropagation(); rf.onchange=()=>{ const s=loadUi(); s.refresh=+rf.value; saveUi(s); setRefreshInterval(s.refresh); }; }
  const ft=document.getElementById("uiFont");
  if(ft){ ft.value=u.font; ft.onclick=e=>e.stopPropagation(); ft.onchange=()=>{ const s=loadUi(); s.font=ft.value; saveUi(s); applyUi(); }; }
  const dv=document.getElementById("uiDetailView");
  if(dv){ dv.value=u.detailView||"slide"; dv.onclick=e=>e.stopPropagation(); dv.onchange=()=>{ const s=loadUi(); s.detailView=dv.value; saveUi(s); toggleDrawerPctRow(); render(); }; }
  const dp=document.getElementById("uiDrawerPct");
  if(dp){ dp.value=u.drawerPct||60; dp.onclick=e=>e.stopPropagation();
    dp.onchange=()=>{ let v=Math.max(20,Math.min(100,+dp.value||60)); dp.value=v; const s=loadUi(); s.drawerPct=v; saveUi(s); applyDrawerWidth(); }; }
  toggleDrawerPctRow();
  const ar=document.getElementById("uiAutoRead");
  if(ar){ ar.checked=(u.autoRead!==false); ar.onchange=()=>{ const s=loadUi(); s.autoRead=ar.checked; saveUi(s); }; }
  const al=document.getElementById("uiAsgLink");
  if(al){ al.checked=!!u.asgLink; al.onchange=()=>{
    const s=loadUi(); s.asgLink=al.checked; saveUi(s); asgLink=al.checked;
    if(asgLink){                                   // 켤 때: 현재 담당자 선택을 양쪽 보드 합집합으로 통일
      const union=new Set([...FILT.asg["블루소프트"], ...FILT.asg["와이오즈"]]);
      FILT.asg["블루소프트"]=new Set(union); FILT.asg["와이오즈"]=new Set(union);
      clearPresetSel(); saveFilters();
    }
    buildAllMS(); openId=null; render();
  }; }
  buildColToggles();
}
function buildColToggles(){
  const u=loadUi(), box=document.getElementById("colToggles"); if(!box) return;
  box.innerHTML = LIST_COLS.map(c=>`<button type="button" class="pw-tg${(u.cols&&u.cols[c.id]===false)?'':' on'}" data-col="${c.id}">${esc(c.label)}</button>`).join("");
  box.querySelectorAll(".pw-tg").forEach(el=>el.addEventListener("click", e=>{
    e.stopPropagation();
    const id=el.dataset.col, s=loadUi(); s.cols=s.cols||{};
    if(s.cols[id]!==false) s.cols[id]=false; else delete s.cols[id];   // 토글(표시↔숨김)
    saveUi(s); el.classList.toggle("on", s.cols[id]!==false); applyUi();
  }));
}
async function syncUiFromServer(){
  try{
    const j = await (await fetch("prefs.php?key=uiprefs", {cache:"no-store"})).json();
    if(!j || !j.ok) return;
    if(j.value && typeof j.value==="object" && Object.keys(j.value).length){
      const next = JSON.stringify({...UI_DEFAULT, ...j.value});
      if(next === localStorage.getItem(UIPREF_KEY)) return;   // 이미 적용된 값 → 목록을 다시 그리지 않는다
      localStorage.setItem(UIPREF_KEY, next);   // 서버값 채택
      applyUi(); buildUiControls(); sortData(); render();
    } else {
      const raw=(()=>{try{return JSON.parse(localStorage.getItem(UIPREF_KEY)||"{}");}catch(e){return {};}})();
      if(Object.keys(raw).length) saveUi(loadUi());   // 서버 비었으면 로컬 이관
    }
  }catch(e){}
}
function initPresets(){
  renderPresetSelect();          // 캐시로 즉시 표시(+저장된 선택 복원)
  applySelectedPresetOnLoad();   // 선택돼 있던 프리셋의 필터를 그대로 적용
  syncPresetsFromServer();       // DB(사용자별)와 동기화 → 브라우저 바뀌어도 유지
  applyHdrBtns(); buildHdrToggles(); syncHdrBtnsFromServer();   // 헤더 버튼 표시/숨김(DB 사용자별)
  applyUi(); buildUiControls(); syncUiFromServer();             // 화면 설정(컴팩트/정렬/새로고침, DB 사용자별)
  // 톱니 버튼 클릭 시에만 세트 팝오버 표시
  const pToggle=document.getElementById("presetToggle"), pWrap=document.getElementById("presetWrap");
  pToggle.addEventListener("click", e=>{
    e.stopPropagation();
    const willOpen = pWrap.hidden;
    closeAllMS();                 // 다른 다중선택 메뉴는 닫기
    pWrap.hidden = !willOpen;
    pToggle.classList.toggle("on", willOpen);
  });
  pWrap.addEventListener("click", e=>e.stopPropagation());   // 팝오버 내부 클릭은 유지
  document.addEventListener("click", ()=>{ pWrap.hidden=true; pToggle.classList.remove("on"); });  // 바깥 클릭 닫기
  document.getElementById("presetSel").addEventListener("change", e=>{
    const i = e.target.value;
    document.getElementById("presetDel").hidden = (i==="");
    if(i===""){ saveSelectedPreset(""); return; }
    const p = loadPresets()[+i];
    if(p){ saveSelectedPreset(p.name); applyFilterState(p.state); }
  });
  document.getElementById("presetSave").addEventListener("click", ()=>{
    const name = (prompt("필터 이름:", "") || "").trim();
    if(!name) return;
    const list = loadPresets();
    const ex = list.findIndex(p=>p.name===name);
    if(ex>=0){ if(!confirm(`"${name}" 세트를 덮어쓸까요?`)) return; list[ex].state = currentFilterState(); }
    else list.push({ name, state: currentFilterState() });
    storePresets(list);
    saveSelectedPreset(name);                       // 저장한 세트를 선택 상태로
    renderPresetSelect(ex>=0 ? ex : list.length-1);
  });
  document.getElementById("presetDel").addEventListener("click", ()=>{
    const sel = document.getElementById("presetSel"), i = sel.value;
    if(i==="") return;
    const list = loadPresets(), p = list[+i];
    if(!p || !confirm(`"${p.name}" 세트를 삭제할까요?`)) return;
    list.splice(+i, 1); storePresets(list); saveSelectedPreset(""); renderPresetSelect();
  });
}

/* ---------- 뷰 토글(미지정 분할/숨김 보기) 저장·복원 ---------- */
const VIEW_KEY = "slackapi_view";
function saveView(){ localStorage.setItem(VIEW_KEY, JSON.stringify({ splitOn, showHidden, showCmts, archivedMode, archPageSize })); }
function restoreView(){
  let v = {};
  try { v = JSON.parse(localStorage.getItem(VIEW_KEY) || "{}"); } catch(e){}
  if(typeof v.splitOn === "boolean")    splitOn = v.splitOn;
  if(typeof v.showHidden === "boolean") showHidden = v.showHidden;
  if(typeof v.showCmts === "boolean")   showCmts = v.showCmts;   // 댓글 패널 열기/닫기 상태 복원
  if(typeof v.archivedMode === "boolean") archivedMode = v.archivedMode;   // 보관 보기 상태 복원
  if(v.archPageSize === 'all' || typeof v.archPageSize === 'number') archPageSize = v.archPageSize;
  // 버튼/패널 UI 에 반영 (toggleHidden 텍스트+개수는 render() 에서 갱신)
  document.getElementById("unpanel").style.display = (splitOn && !archivedMode) ? "" : "none";
  setBtnLabel("toggleUn", "👥", splitOn ? "미지정 숨기기" : "미지정 리스트 표시");
  document.getElementById("toggleHidden").classList.toggle("primary", showHidden);
  const ab=document.getElementById("toggleArch");
  ab.classList.toggle("primary", archivedMode);
  setBtnLabel("toggleArch", "🗄️", archivedMode ? "보관 닫기" : "보관 보기");
}

/* ---------- 브라우저 알림 ---------- */
let prevSeen = null;   // id -> cmt_count 스냅샷 (새 요청/새 댓글 비교용)
function notify(title, body){
  if(!("Notification" in window) || Notification.permission!=="granted") return;
  try{ const n=new Notification(title, {body, tag:"slackapi", renotify:true}); n.onclick=()=>{ window.focus(); n.close(); }; }catch(e){}
}
function detectAndNotify(){
  const cur = new Map(DATA.map(r=>[r.id, r.cmt_count]));
  if(prevSeen){   // 최초 로드는 기준값만 잡고 알림 안 함
    const fresh = DATA.filter(r=>!prevSeen.has(r.id) && !r.is_hidden);
    const newc  = DATA.filter(r=>prevSeen.has(r.id) && r.cmt_count > prevSeen.get(r.id) && !r.is_hidden);
    if(fresh.length===1) notify("🆕 새 유지보수 요청", fresh[0].title);
    else if(fresh.length>1) notify("🆕 새 유지보수 요청", fresh.length+"건 등록됨");
    if(newc.length===1) notify("💬 새 댓글", newc[0].title);
    else if(newc.length>1) notify("💬 새 댓글", newc.length+"건에 댓글");
  }
  prevSeen = cur;
}
// 첫 클릭(사용자 제스처) 때 알림 권한 요청 (브라우저 정책상 제스처 필요)
document.addEventListener("click", ()=>{ if("Notification" in window && Notification.permission==="default") Notification.requestPermission(); }, {once:true});

/* ---------- 첨부 썸네일 프리페치 (백그라운드·저동시성) ----------
   목록 로드 후 유휴 시간에 이미지 썸네일을 미리 받아 file.php 디스크 캐시 +
   브라우저 캐시를 워밍한다. 상세를 열 때 이미 캐시돼 즉시 표시됨. */
const PREFETCH_ROWS = 150;   // 목록 위쪽(고정·안읽음·최신)만. 전부 받으면 첫 방문에 천 장이 넘어 상세·댓글 요청이 밀린다
const _prefetched = new Set();
function prefetchThumbs(){
  const urls = [];
  DATA.slice(0, PREFETCH_ROWS).forEach(r=>{
    (r.attachments||[]).forEach(f=>{
      if(f.is_image && f.thumb && !_prefetched.has(f.thumb)){
        _prefetched.add(f.thumb);
        urls.push("file.php?u="+encodeURIComponent(f.thumb));
      }
    });
  });
  if(!urls.length) return;
  let i = 0; const CONC = 4;                 // 동시 4개까지만(서버·네트워크 부담 최소화)
  const next = ()=>{
    if(i >= urls.length) return;
    const img = new Image();
    img.onload = img.onerror = next;         // 하나 끝나면 다음 장
    try{ img.fetchPriority = "low"; }catch(_){}
    img.src = urls[i++];
  };
  for(let k=0; k<CONC; k++) next();
}
const _idle = window.requestIdleCallback || (cb=>setTimeout(cb, 300));

/* ---------- 데이터 로드 / 동기화 ---------- */
let dataTag = "";   // 지금 그려진 목록의 서버 표시(ETag). 날짜를 붙여 자정이 지나면 지연(D+n) 표시를 다시 그린다
/* 돌려주는 값: 목록을 새로 그렸으면 true. 서버 데이터가 그대로면(304) 그리지 않고 false */
async function load(){
  const ab=document.getElementById("archBar"); if(ab) ab.remove();   // 활성 모드: 보관 바 제거
  try {
    const today = new Date().toDateString(), [tag, day] = dataTag.split("|");
    const res = await fetch("data.php", { cache:"no-store", headers: tag && day===today ? {"If-None-Match":tag} : {} });
    if(res.status === 304){
      document.getElementById("updated").textContent = "마지막 갱신: " + new Date().toLocaleTimeString("ko-KR");
      return false;
    }
    const json = await res.json();
    if(json.error){
      dataTag = "";
      document.getElementById("list").innerHTML = '<div class="err">에러: ' + esc(json.error) + '</div>';
      return;
    }
    DATA = json.rows || [];
    dataTag = res.headers.get("ETag") ? res.headers.get("ETag") + "|" + today : "";
    _mUsers = null;   // 멘션 후보 캐시 무효화(데이터 갱신)
    sortData();     // 고정 우선 정렬(서버 정렬과 동일하게 보정)
    detectAndNotify();   // 새 요청/새 댓글 브라우저 알림
    buildAllMS();   // 담당자 옵션 등 갱신(데이터 기반), 선택값 유지
    render();
    _idle(prefetchThumbs);   // 유휴 시간에 첨부 썸네일 미리 로드(캐시 워밍)
    document.getElementById("updated").textContent = "마지막 갱신: " + new Date().toLocaleTimeString("ko-KR");
    return true;
  } catch(e){
    dataTag = "";
    document.getElementById("list").innerHTML = '<div class="err">불러오기 실패</div>';
  }
}

/* 분석 도구 드롭다운 */
(function(){
  const dd=document.getElementById("analyzeDd");
  document.getElementById("analyzeBtn").addEventListener("click", e=>{ e.stopPropagation(); dd.classList.toggle("open"); });
  document.addEventListener("click", e=>{ if(!dd.contains(e.target)) dd.classList.remove("open"); });
})();

/* ---------- 최근 본 항목 ---------- */
const RECENTV_KEY = "slackapi_recentview_" + (ME_ID || "me");
function loadRecent(){ try{ return JSON.parse(localStorage.getItem(RECENTV_KEY)||"[]")||[]; }catch(e){ return []; } }
function pushRecent(r){
  if(!r) return;
  let list = loadRecent().filter(x=>x.id!==r.id);
  list.unshift({ id:r.id, title:r.title, board:r.board });
  localStorage.setItem(RECENTV_KEY, JSON.stringify(list.slice(0,15)));   // 최근 15개
  buildRecentMenu();
}
function buildRecentMenu(){
  const box=document.getElementById("recentMenu"); if(!box) return;
  const list=loadRecent();
  box.innerHTML = list.length
    ? list.map(x=>`<a href="#" class="recent-item" data-id="${escAttr(x.id)}" title="${escAttr(x.title||x.id)}">${esc(x.title||x.id)}</a>`).join("")
        + `<a href="#" class="recent-clear" style="color:var(--hint);border-top:1px solid var(--line);margin-top:4px">🧹 기록 지우기</a>`
    : `<div style="padding:10px 12px;font-size:12px;color:var(--hint)">최근 본 항목 없음</div>`;
  box.querySelectorAll(".recent-item").forEach(a=>a.addEventListener("click", e=>{ e.preventDefault(); e.stopPropagation(); openRecent(a.dataset.id); }));
  const cl=box.querySelector(".recent-clear");
  if(cl) cl.addEventListener("click", e=>{ e.preventDefault(); e.stopPropagation(); localStorage.setItem(RECENTV_KEY,"[]"); buildRecentMenu(); });
}
function openRecent(id){
  document.getElementById("recentDd").classList.remove("open");
  const r = DATA.find(x=>x.id===id);
  if(!r){ alert("목록에 없는 항목입니다. 동기화 후 다시 시도하세요."); return; }
  openId = id; openIn = "list";   // 미지정 항목이어도 전체 목록 쪽에 펼친다
  // 현재 필터/탭/검색에 안 보이면 필터를 풀어 강제로 보이게
  if(!filteredItems().some(x=>x.id===id)){
    FILT = { priority:emptyFilt(), team:emptyFilt(), kind:emptyFilt(), status:emptyFilt(), asg:emptyFilt() };
    fboardTab="all"; filter=""; dueOnly=false;
    document.getElementById("search").value=""; document.getElementById("searchClear").hidden=true;
    if(r.is_hidden) showHidden = true;   // 숨김 항목이면 숨김 보기 켜기
    clearPresetSel(); saveFilters(); buildAllMS();
  }
  if(r && !r.is_read && loadUi().autoRead!==false) markRead(id, 1, false);
  render();
  if(showCmts) loadComments(id);
  setTimeout(()=>{ const sel='.row[data-id="'+(window.CSS&&CSS.escape?CSS.escape(id):id)+'"]';
    const el=document.querySelector(sel+'.open') || document.querySelector(sel); if(el) el.scrollIntoView({behavior:"smooth", block:"center"}); }, 60);   // 상세가 펼쳐진 쪽 행으로
}
(function(){
  const dd=document.getElementById("recentDd");
  document.getElementById("recentBtn").addEventListener("click", e=>{ e.stopPropagation(); buildRecentMenu(); dd.classList.toggle("open"); });
  document.addEventListener("click", e=>{ if(!dd.contains(e.target)) dd.classList.remove("open"); });
  buildRecentMenu();
})();

document.getElementById("sync").addEventListener("click", async ()=>{
  const btn = document.getElementById("sync"); btn.disabled = true; btn.classList.add("syncing"); btn.dataset.tip = "동기화 중…";
  try{
    const res = await fetch("sync.php", { cache:"no-store" });
    const j = await res.json();
    if(!j.ok) throw new Error(j.error || "동기화 실패");
    await load();
    if(j.skipped === 'locked'){
      alert("다른 동기화가 진행 중입니다. 잠시 후 자동 반영됩니다.");
    } else {
      let msg = `동기화 완료 (${j.mode==='full'?'전체':'증분'})\n스캔 ${j.scanned} · 변경 ${j.changed}건 (신규 ${j.inserted} · 갱신 ${j.updated} · 보존 ${j.skipped})`;
      if(j.errors && Object.keys(j.errors).length) msg += "\n⚠️ " + Object.keys(j.errors).map(k=>`${k}(${j.errors[k]})`).join(", ");
      alert(msg);
    }
  }catch(err){ alert("동기화 실패: " + err.message); }
  finally{ btn.disabled = false; btn.classList.remove("syncing"); btn.dataset.tip = "동기화"; }
});

document.getElementById("search").addEventListener("input",e=>{
  filter=e.target.value.toLowerCase().trim();
  document.getElementById("searchClear").hidden = !e.target.value;
  clearPresetSel();   // 수동 검색 → 프리셋 선택 해제
  saveFilters(); openId=null; render();
});
document.getElementById("searchClear").addEventListener("click",()=>{
  const s=document.getElementById("search");
  s.value=""; filter=""; document.getElementById("searchClear").hidden=true;
  clearPresetSel();
  saveFilters(); openId=null; render(); s.focus();
});
document.getElementById("reset").addEventListener("click",()=>{
  FILT = { priority:emptyFilt(), team:emptyFilt(), kind:emptyFilt(), status:emptyFilt(), asg:emptyFilt() };
  fboardTab = "all"; filter = "";
  document.getElementById("search").value = "";
  document.getElementById("searchClear").hidden = true;
  saveFilters();        // 비운 상태 저장
  buildAllMS();         // 버튼 카운트/체크 초기화
  clearPresetSel();     // 프리셋 선택 해제(저장값 포함)
  openId = null; render();
});
document.getElementById("readSel").addEventListener("click",()=>bulkRead(1));
document.getElementById("unreadSel").addEventListener("click",()=>bulkRead(0));
document.getElementById("clearSel").addEventListener("click",()=>{ selected.clear(); render(); });
document.getElementById("toggleUn").addEventListener("click",()=>{
  splitOn = !splitOn;
  document.getElementById("unpanel").style.display = splitOn ? "" : "none";
  setBtnLabel("toggleUn", "👥", splitOn ? "미지정 숨기기" : "미지정 리스트 표시");
  saveView();
  render();
});
document.getElementById("toggleHidden").addEventListener("click",()=>{
  showHidden = !showHidden;
  document.getElementById("toggleHidden").classList.toggle("primary", showHidden);
  saveView();
  openId = null; render();
});
/* ---------- 보관 보기 (archived, 300건씩 무한 스크롤) ---------- */
document.getElementById("toggleArch").addEventListener("click",()=>{
  archivedMode = !archivedMode;
  const b=document.getElementById("toggleArch");
  b.classList.toggle("primary", archivedMode);
  setBtnLabel("toggleArch", "🗄️", archivedMode ? "보관 닫기" : "보관 보기");
  document.getElementById("unpanel").style.display = (!archivedMode && splitOn) ? "" : "none";   // 보관 모드엔 미지정 분할 숨김
  saveView();   // 새로고침해도 유지
  buildAllMS();   // 필터 섹션 재구성(보관=유비온만)
  openId = null;
  if(archivedMode) loadArchived(0); else load();
});
async function loadArchived(page){
  if(archLoading) return;
  archLoading = true;
  archPage = Math.max(0, page||0);
  document.getElementById("list").innerHTML = "불러오는 중…";
  try{
    const all = (archPageSize === 'all');
    const limit = all ? 'all' : archPageSize;
    const offset = all ? 0 : archPage*archPageSize;
    const url = "data.php?archived=1&limit="+limit+"&offset="+offset;   // 보관은 전부 유비온 → 보드 구분 없음
    const j = await (await fetch(url,{cache:"no-store"})).json();
    DATA = j.rows||[]; dataTag = "";   // 활성 목록으로 돌아가면 다시 받아 그린다
    archTotal = (typeof j.total==='number') ? j.total : DATA.length;
    buildAllMS();   // 로드된 보관 데이터 기준으로 필터(담당팀 등) 재구성
    render();
    renderArchBar();
    window.scrollTo(0,0);
    _idle(prefetchThumbs);
  }catch(e){ document.getElementById("list").innerHTML='<div class="err">보관 목록 불러오기 실패</div>'; }
  finally{ archLoading=false; }
}
/* 보관 모드 페이지네이션/개수 선택 바 */
function renderArchBar(){
  let bar = document.getElementById("archBar");
  if(!archivedMode){ if(bar) bar.remove(); return; }
  if(!bar){
    bar=document.createElement("div"); bar.id="archBar"; bar.className="arch-bar";
    const head = document.getElementById("selAll").closest(".listhead");   // '전체 선택' 헤더 위로
    (head || document.getElementById("list")).before(bar);
  }
  const all = (archPageSize==='all');
  const pages = all ? 1 : Math.max(1, Math.ceil(archTotal/archPageSize));
  const cur = all ? 1 : Math.min(archPage+1, pages);
  const sizes=[100,200,300,500,1000,'all'];
  bar.innerHTML =
    `<span class="arch-total">보관 <b>${archTotal}</b>건</span>`+
    `<label class="arch-size">페이지당 <select id="archSize">`+
      sizes.map(s=>`<option value="${s}" ${String(s)===String(archPageSize)?'selected':''}>${s==='all'?'모두':s}</option>`).join("")+
    `</select></label>`+
    (all ? '' :
      `<span class="arch-pg"><button type="button" id="archPrev" ${archPage<=0?'disabled':''}>‹ 이전</button>`+
      `<span class="arch-cur">${cur} / ${pages}</span>`+
      `<button type="button" id="archNext" ${cur>=pages?'disabled':''}>다음 ›</button></span>`);
  document.getElementById("archSize").addEventListener("change", e=>{
    archPageSize = (e.target.value==='all') ? 'all' : (+e.target.value);
    saveView(); loadArchived(0);
  });
  const pv=document.getElementById("archPrev"), nx=document.getElementById("archNext");
  if(pv) pv.addEventListener("click", ()=>loadArchived(archPage-1));
  if(nx) nx.addEventListener("click", ()=>loadArchived(archPage+1));
}
document.getElementById("selAll").addEventListener("change", e=>{
  if(e.target.checked) filteredItems().forEach(r=>selected.add(r.id));  // 보이는 항목 전체 선택
  else selected.clear();
  render();
});

/* ---------- 백그라운드 동기화 감지 → 화면 리로드 없이 목록만 자동 갱신 ---------- */
let lastChanged = null;
let lastSyncedAt = 0;   // 서버측 마지막 동기화 시각 — 데몬 생존 판단용
async function pollStatus(){
  try{
    const s = await (await fetch("status.php", { cache:"no-store" })).json();
    lastSyncedAt = s.synced_at || 0;
    // 서버 동기화(데몬) 상태 표시등: 60초 내 동기화 = 정상(초록)
    const dot = document.getElementById("daemonDot");
    if(dot){
      const age = Math.round(Date.now()/1000 - lastSyncedAt);
      const ok = age < 60;
      dot.style.color = ok ? "#1e8e3e" : "#d93025";
      dot.dataset.tip = ok ? `서버 동기화 정상 (${age}초 전)` : `서버 동기화 정체 (${age}초 전) — slack_watch 데몬 확인`;
    }
    if(lastChanged === null){ lastChanged = s.changed_at; return; }   // 최초 호출은 기준값만
    if(s.changed_at > lastChanged){                                   // 변경된 동기화 완료 감지
      if(openId || archivedMode){ return; }                           // 상세 펼침/보관 모드에선 보류
      lastChanged = s.changed_at;
      const y = window.scrollY;                                       // 자동 갱신 시 스크롤 위치 보존(화면 안 튐)
      if(await load()) window.scrollTo(0, y);                         // DOM만 조용히 갱신(페이지 리로드 X) 후 원래 위치로 복원
    }
  }catch(e){ /* 무시하고 다음 폴링 */ }
}
setInterval(pollStatus, 2000);   // 2초마다 가볍게 상태 확인(DB 1행 조회, ~1ms)

/* ---------- 백그라운드 동기화 (JS fetch → 콘솔창 없음) ----------
   서버 감시 데몬(slack_watch.php)이 15초마다 통합 동기화하므로,
   브라우저는 서버 동기화가 끊겼을 때(90초 이상 정체)만 폴백으로 대신 실행.
   → 사용자 10명이 열어놔도 Slack API 호출은 서버 1곳에서만 발생 */
async function bgSync(){
  if (lastSyncedAt && (Date.now() / 1000 - lastSyncedAt) < 90) return;   // 데몬 살아있음 → 브라우저는 안 함
  try{ await fetch("sync.php", { cache:"no-store" }); }catch(e){}
  // 결과 반영은 pollStatus 가 changed_at 변화를 감지해 자동 처리
}
setRefreshInterval(loadUi().refresh);   // 자동 새로고침 주기(설정값, 기본 1분)

/* ===== 이미지 라이트박스(모달 슬라이드) ===== */
document.body.insertAdjacentHTML("beforeend", `
  <div id="lightbox" role="dialog" aria-modal="true">
    <button id="lb-close" title="닫기 (Esc)">✕</button>
    <button class="lb-btn" id="lb-prev" title="이전 (←)"><svg viewBox="0 0 24 24" width="38" height="38" fill="currentColor" aria-hidden="true"><path d="M15.41 7.41 14 6l-6 6 6 6 1.41-1.41L10.83 12z"/></svg></button>
    <button class="lb-btn" id="lb-next" title="다음 (→)"><svg viewBox="0 0 24 24" width="38" height="38" fill="currentColor" aria-hidden="true"><path d="M10 6 8.59 7.41 13.17 12l-4.58 4.59L10 18l6-6z"/></svg></button>
    <div class="lb-stage">
      <div id="lb-loading"><span class="lb-spin"></span>불러오는 중…</div>
      <img id="lb-img" src="" alt="">
      <video id="lb-video" controls playsinline preload="metadata" style="display:none"></video>
      <iframe id="lb-frame" title="문서 미리보기" style="display:none"></iframe>
      <div id="lb-sheet" style="display:none"></div>
      <div class="lb-bar"><span id="lb-count"></span><span id="lb-name"></span>
        <span class="lb-zoom">
          <button id="lb-zout" type="button" title="축소 (−)">−</button>
          <span id="lb-zval">100%</span>
          <button id="lb-zin" type="button" title="확대 (+)">＋</button>
          <button id="lb-zreset" type="button" title="원본 크기 (0)">1:1</button>
        </span>
        <a id="lb-dl" href="#" title="원본 다운로드">⬇️ 다운로드</a></div>
    </div>
  </div>`);
let lbImgs=[], lbIdx=0;
const _lb=()=>document.getElementById("lightbox");
function lbOpen(imgs, idx){ lbImgs=imgs||[]; lbIdx=idx||0; if(!lbImgs.length) return; lbRender(); _lb().classList.add("open"); }
function lbRender(){
  const c=lbImgs[lbIdx]; if(!c) return;
  const img=document.getElementById("lb-img"), vid=document.getElementById("lb-video");
  const frm=document.getElementById("lb-frame"), sht=document.getElementById("lb-sheet");
  const t=c.type||"image";
  const isVid=t==="video", isPdf=t==="pdf", isSheet=t==="sheet", isImg=!isVid&&!isPdf&&!isSheet;
  img.style.display=isImg?"":"none";
  vid.style.display=isVid?"":"none";
  frm.style.display=isPdf?"":"none";
  sht.style.display=isSheet?"":"none";
  const zoom=document.querySelector("#lightbox .lb-zoom"); if(zoom) zoom.style.display=isImg?"":"none";
  // 이전 컨텐츠 정리
  if(!isVid){ vid.pause?.(); vid.removeAttribute("src"); vid.load?.(); }
  if(!isPdf) frm.removeAttribute("src");
  if(!isSheet) sht.innerHTML="";
  const loading=document.getElementById("lb-loading");
  loading.style.display="none"; img.classList.remove("lb-dim");
  if(isVid){ vid.src=c.src||""; vid.play?.().catch(()=>{}); }        // 자동재생(권한 없으면 컨트롤로 재생)
  else if(isPdf){ frm.src=c.src||""; }                              // 브라우저 내장 PDF 뷰어
  else if(isSheet){ sht.innerHTML='<div class="lb-sheet-load">불러오는 중…</div>'; renderSheet(sht, c.src, c.name); }
  else {
    // 이미지 전환: 로드 완료까지 이전 이미지 흐림 + 스피너 → "이전 사진이 그대로 보이는" 혼동 방지
    if(img.getAttribute("src") !== c.full){
      img.classList.add("lb-dim");
      loading.style.display="flex";
      img.onload = img.onerror = () => { img.classList.remove("lb-dim"); loading.style.display="none"; };
      img.src=c.full;
    }
    img.alt=c.name||"";
    // 이웃 이미지 미리 받기 → 다음/이전 넘길 때 즉시 표시
    [lbIdx+1, lbIdx-1].forEach(i=>{
      const n=lbImgs[(i+lbImgs.length)%lbImgs.length];
      if(n && (!n.type || n.type==="image") && n.full){ const p=new Image(); p.src=n.full; }
    });
  }
  document.getElementById("lb-count").textContent = lbImgs.length>1 ? ((lbIdx+1)+" / "+lbImgs.length) : "";
  document.getElementById("lb-name").textContent = c.name||"";
  document.getElementById("lb-dl").href = c.dl||c.full||c.src;
  const multi=lbImgs.length>1;
  document.getElementById("lb-prev").style.display = multi?"":"none";
  document.getElementById("lb-next").style.display = multi?"":"none";
  if(isImg) lbZoomReset();   // 새 이미지로 바뀌면 확대 상태 초기화
}
/* ---- 엑셀(SheetJS) 로컬 번들 지연 로드 + 표 렌더 ---- */
let _xlsxP=null;
function loadXLSX(){
  if(window.XLSX) return Promise.resolve(window.XLSX);
  if(_xlsxP) return _xlsxP;
  _xlsxP=new Promise((res,rej)=>{
    const s=document.createElement("script");
    s.src="vendor/xlsx.full.min.js";
    s.onload=()=>res(window.XLSX); s.onerror=()=>rej(new Error("xlsx load fail"));
    document.head.appendChild(s);
  });
  return _xlsxP;
}
async function renderSheet(box, url, name){
  try{
    const XLSX=await loadXLSX();
    const buf=await (await fetch(url,{cache:"force-cache"})).arrayBuffer();
    const wb=XLSX.read(buf,{type:"array"});
    const names=wb.SheetNames; let cur=0;
    const draw=()=>{
      const html=XLSX.utils.sheet_to_html(wb.Sheets[names[cur]], {editable:false, header:"", footer:""});
      const tabs = names.length>1
        ? `<div class="lb-sheet-tabs">${names.map((n,i)=>`<button class="${i===cur?'on':''}" data-i="${i}">${esc(n)}</button>`).join("")}</div>` : "";
      box.innerHTML = tabs + `<div class="lb-sheet-body">${html}</div>`;
      box.querySelectorAll(".lb-sheet-tabs button").forEach(b=>b.addEventListener("click",()=>{ cur=+b.dataset.i; draw(); }));
    };
    draw();
  }catch(e){
    box.innerHTML='<div class="lb-sheet-load">엑셀을 표시할 수 없습니다. 아래 다운로드를 이용하세요.</div>';
  }
}
function lbNav(d){ if(lbImgs.length<2) return; lbIdx=(lbIdx+d+lbImgs.length)%lbImgs.length; lbRender(); }
function lbClose(){ const v=document.getElementById("lb-video"); if(v){ v.pause?.(); v.removeAttribute("src"); v.load?.(); }
  const f=document.getElementById("lb-frame"); if(f) f.removeAttribute("src");
  const s=document.getElementById("lb-sheet"); if(s) s.innerHTML="";
  _lb().classList.remove("open"); }
document.getElementById("lb-prev").addEventListener("click", e=>{ e.stopPropagation(); lbNav(-1); });
document.getElementById("lb-next").addEventListener("click", e=>{ e.stopPropagation(); lbNav(1); });
document.getElementById("lb-close").addEventListener("click", e=>{ e.stopPropagation(); lbClose(); });
document.getElementById("lb-dl").addEventListener("click", e=>e.stopPropagation());
document.getElementById("lb-img").addEventListener("click", e=>e.stopPropagation());
_lb().addEventListener("click", e=>{ if(e.target.id==="lightbox") lbClose(); });

/* ---- 라이트박스 확대/축소 + 패닝 ---- */
let lbScale=1, lbTx=0, lbTy=0, lbDrag=null;
const LB_MIN=1, LB_MAX=8;
function lbImg(){ return document.getElementById("lb-img"); }
function lbApply(){
  const img=lbImg();
  img.style.transform = `translate(${lbTx}px, ${lbTy}px) scale(${lbScale})`;
  img.classList.toggle("zoomed", lbScale>1);
  const zv=document.getElementById("lb-zval"); if(zv) zv.textContent = Math.round(lbScale*100)+"%";
}
function lbZoomReset(){ lbScale=1; lbTx=0; lbTy=0; lbApply(); }
function lbZoomAt(newScale, cx, cy){                 // 커서(cx,cy) 지점을 기준으로 확대/축소
  newScale = Math.min(LB_MAX, Math.max(LB_MIN, newScale));
  const rect=lbImg().getBoundingClientRect();
  const layoutCX=rect.left+rect.width/2-lbTx, layoutCY=rect.top+rect.height/2-lbTy;   // 변형 전 중심
  const relX=cx-layoutCX, relY=cy-layoutCY, k=newScale/lbScale;
  lbTx = relX - (relX - lbTx)*k;
  lbTy = relY - (relY - lbTy)*k;
  lbScale = newScale;
  if(lbScale<=LB_MIN){ lbTx=0; lbTy=0; }             // 100% 로 돌아오면 위치도 초기화
  lbApply();
}
function lbZoomStep(factor){                          // 버튼/키: 화면 중앙 기준
  const rect=lbImg().getBoundingClientRect();
  lbZoomAt(lbScale*factor, rect.left+rect.width/2, rect.top+rect.height/2);
}
// 마우스 휠 확대/축소(커서 기준)
lbImg().addEventListener("wheel", e=>{
  e.preventDefault(); e.stopPropagation();
  lbZoomAt(lbScale*(e.deltaY<0 ? 1.15 : 1/1.15), e.clientX, e.clientY);
}, {passive:false});
// 더블클릭: 1x ↔ 2x 토글
lbImg().addEventListener("dblclick", e=>{
  e.preventDefault(); e.stopPropagation();
  if(lbScale>1) lbZoomReset(); else lbZoomAt(2, e.clientX, e.clientY);
});
// 확대 상태에서 드래그로 이동(pan)
lbImg().addEventListener("mousedown", e=>{
  if(lbScale<=1) return;
  e.preventDefault();
  lbDrag={x:e.clientX, y:e.clientY, tx:lbTx, ty:lbTy};
  lbImg().classList.add("dragging");
});
window.addEventListener("mousemove", e=>{
  if(!lbDrag) return;
  lbTx=lbDrag.tx+(e.clientX-lbDrag.x); lbTy=lbDrag.ty+(e.clientY-lbDrag.y); lbApply();
});
window.addEventListener("mouseup", ()=>{ if(lbDrag){ lbDrag=null; lbImg().classList.remove("dragging"); } });
// 줌 버튼
document.getElementById("lb-zin").addEventListener("click", e=>{ e.stopPropagation(); lbZoomStep(1.25); });
document.getElementById("lb-zout").addEventListener("click", e=>{ e.stopPropagation(); lbZoomStep(1/1.25); });
document.getElementById("lb-zreset").addEventListener("click", e=>{ e.stopPropagation(); lbZoomReset(); });

document.addEventListener("keydown", e=>{
  if(!_lb().classList.contains("open")) return;
  if(e.key==="Escape") lbClose();
  else if(e.key==="ArrowLeft") lbNav(-1);
  else if(e.key==="ArrowRight") lbNav(1);
  else if(e.key==="+"||e.key==="=") { e.preventDefault(); lbZoomStep(1.25); }
  else if(e.key==="-"||e.key==="_") { e.preventDefault(); lbZoomStep(1/1.25); }
  else if(e.key==="0") lbZoomReset();
});

/* ===== 학교 사이트 검색 모달 ===== */
let smVer = "all";
function smBuildVers(){
  const uniq = [...new Set((SCHOOLS||[]).map(s=>s.ver).filter(Boolean))].sort((a,b)=>parseFloat(a)-parseFloat(b));
  const vers = [["all","전체"], ...uniq.map(v=>[v,v])];
  const box = document.getElementById("smVers");
  box.innerHTML = vers.map(([v,l])=>`<button type="button" class="sm-chip${v===smVer?' on':''}" data-v="${v}">${l}</button>`).join("");
  box.querySelectorAll(".sm-chip").forEach(b=>b.addEventListener("click", ()=>{ smVer=b.dataset.v; smBuildVers(); smRender(); }));
}
async function smLoad(force){
  if(SCHOOLS && !force) return;
  try{ SCHOOLS = (await (await fetch("schools/schools.php", {cache:"no-store"})).json()).rows || []; }
  catch(e){ SCHOOLS = []; }
}
function smRender(){
  if(!SCHOOLS){ return; }
  const q = document.getElementById("smSearch").value.trim().toLowerCase();
  const list = SCHOOLS.filter(s => (smVer==="all" || s.ver===smVer) && (!q || s.name.toLowerCase().includes(q)));
  document.getElementById("smCount").textContent = list.length + "개";
  const box = document.getElementById("smList");
  if(!list.length){ box.innerHTML = '<div class="sm-empty">검색 결과가 없습니다.</div>'; return; }
  box.innerHTML = list.map(s=>`
    <div class="sm-row">
      <div class="sm-name">${esc(s.name)}<span class="sm-ver">${esc(s.ver)}</span></div>
      <div class="sm-btns">
        ${s.dev?`<a class="sm-link dev" href="${escAttr(s.dev)}" target="_blank" rel="noopener">개발</a>`:`<span class="sm-link off">개발</span>`}
        ${s.ops?`<a class="sm-link ops" href="${escAttr(s.ops)}" target="_blank" rel="noopener">운영</a>`:`<span class="sm-link off">운영</span>`}
      </div>
    </div>`).join("");
}
async function smOpen(){
  document.getElementById("schoolModal").hidden=false;
  document.getElementById("smList").innerHTML='<div class="sm-empty">불러오는 중…</div>';
  await smLoad(true);          // 모달 열 때마다 최신 DB 반영
  smBuildVers();               // 로드된 데이터 기준으로 버전 칩 생성(2.9/3.2/3.5/3.9/4.5)
  smRender();
  const i=document.getElementById("smSearch"); i.focus(); i.select();
}
function smClose(){ document.getElementById("schoolModal").hidden=true; }
document.getElementById("schoolBtn").addEventListener("click", smOpen);
document.getElementById("smClose").addEventListener("click", smClose);
document.getElementById("schoolModal").addEventListener("click", e=>{ if(e.target.id==="schoolModal") smClose(); });
document.getElementById("smSearch").addEventListener("input", smRender);
document.addEventListener("keydown", e=>{ if(e.key==="Escape" && !document.getElementById("schoolModal").hidden) smClose(); });

restoreFilters();  // 새로고침 전 필터 복원 (localStorage)
(function(){       // Gmail 페이지의 업무 탭에서 넘어온 경우(?board=) — 그 보드를 선택하고 주소는 깔끔하게
  const qb = new URLSearchParams(location.search).get("board");
  if(qb && ["all","블루소프트","와이오즈"].includes(qb)){ fboardTab = qb; saveFilters(); }
  if(qb !== null) history.replaceState(null, "", location.pathname);
})();
document.getElementById("searchClear").hidden = !document.getElementById("search").value;   // 복원된 검색어 있으면 ✕ 표시
restoreView();     // 미지정 분할/숨김 보기 토글 상태 복원
buildAllMS();      // 헤더 다중선택 필터 생성 — 복원된 선택값 반영
if(GMAIL_READY) pollGmailUnread();   // 미등록이면 안 읽은 수를 묻지 않는다
initPresets();     // 필터 세트(프리셋) 드롭다운 초기화
syncFiltersFromServer();   // DB(사용자별) 필터 선택 반영 → 브라우저 바뀌어도 유지
if(archivedMode) loadArchived(0); else load();   // 보관 보기 상태면 보관 목록으로 시작
pollStatus().then(bgSync);   // 기준값 설정 → 서버 동기화가 멈춰 있을 때만 브라우저가 대신(상태를 먼저 알아야 판단할 수 있다). 바뀐 것은 pollStatus 가 감지해 반영

/* ---- @멘션 프로필 팝업 (Slack users.info) ---- */
const PROFILE_CACHE = {};
function _prof(){ let el=document.getElementById("uprof"); if(!el){ el=document.createElement("div"); el.id="uprof"; el.hidden=true; document.body.appendChild(el); } return el; }
function _profPlace(card, x, y){
  card.style.left = Math.min(x, innerWidth - card.offsetWidth - 16) + "px";
  card.style.top  = Math.min(y + 12, innerHeight - card.offsetHeight - 16) + "px";
}
async function showProfile(uid, x, y){
  const card = _prof();
  card.innerHTML = '<div class="up-load">프로필 불러오는 중…</div>';
  card.hidden = false; _profPlace(card, x, y);
  let p = PROFILE_CACHE[uid];
  if(!p){
    try{ p = await (await fetch("user_info.php?id="+encodeURIComponent(uid))).json(); }catch(e){ p=null; }
    if(!p || !p.ok){ card.innerHTML = '<div class="up-load">프로필을 불러오지 못했습니다</div>'; return; }
    PROFILE_CACHE[uid] = p;
  }
  const tm = (LIST_URL||"").match(/\/(T[A-Z0-9]+)\//);
  card.innerHTML = `
    <div class="up-h">
      ${p.image ? `<img src="${escAttr(p.image)}" alt="">` : `<div class="up-noimg">👤</div>`}
      <div class="up-hh">
        <div class="up-name">${esc(p.name||"")}</div>
        ${p.real_name && p.real_name!==p.name ? `<div class="up-real">${esc(p.real_name)}</div>` : ""}
        ${p.title ? `<div class="up-title">${esc(p.title)}</div>` : ""}
      </div>
    </div>
    ${p.status ? `<div class="up-row">💬 ${esc(p.status)}</div>` : ""}
    ${p.phone ? `<div class="up-row">📞 <a href="tel:${escAttr(p.phone)}">${esc(p.phone)}</a></div>` : ""}
    ${p.email ? `<div class="up-row">✉️ <a href="mailto:${escAttr(p.email)}">${esc(p.email)}</a></div>` : ""}
    ${tm ? `<div class="up-row up-slack"><a href="slack://user?team=${tm[1]}&id=${escAttr(uid)}">Slack 에서 열기 ↗</a></div>` : ""}`;
  _profPlace(card, x, y);
}
document.addEventListener("click", e=>{
  const card = document.getElementById("uprof");
  const m = e.target.closest(".mention");
  if(m && m.dataset.uid && !m.closest("[contenteditable]")){   // 에디터 안 멘션은 제외
    e.stopPropagation();
    showProfile(m.dataset.uid, e.clientX, e.clientY);
    return;
  }
  if(card && !card.hidden && !card.contains(e.target)) card.hidden = true;
});
document.addEventListener("keydown", e=>{ if(e.key==="Escape"){ const c=document.getElementById("uprof"); if(c) c.hidden=true; } });

/* ---- 마감 지연 필터 토글 ---- */
document.getElementById("dueBtn").addEventListener("click", ()=>{ dueOnly = !dueOnly; openId = null; render(); });

/* ---- 다크/라이트 수동 전환 (OS 설정보다 우선, localStorage 공유) ---- */
document.getElementById("themeBtn").addEventListener("click", ()=>{
  const el = document.documentElement;
  const isDark = el.classList.contains("dark")
    || (!el.classList.contains("light") && matchMedia("(prefers-color-scheme: dark)").matches);
  el.classList.remove("dark","light");
  el.classList.add(isDark ? "light" : "dark");
  localStorage.setItem("ui_theme", isDark ? "light" : "dark");
});

/* ---- 상단 현재 시각 (1초 갱신) ---- */
(function(){
  const el = document.getElementById("clock");
  if (!el) return;
  const D = ["일","월","화","수","목","금","토"];
  const tick = () => {
    const d = new Date();
    el.textContent = d.getFullYear() + "-" + pad2(d.getMonth()+1) + "-" + pad2(d.getDate())
                   + " (" + D[d.getDay()] + ") " + pad2(d.getHours()) + ":" + pad2(d.getMinutes()) + ":" + pad2(d.getSeconds());
  };
  tick();
  setInterval(tick, 1000);
})();
</script>
</body>
</html>
