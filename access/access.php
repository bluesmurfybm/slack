<?php
/**
 * Coursemos EnvHub (access 모듈) — 목록 + 상세 + 편집 한 화면.
 *  - 마스터는 slack 모듈의 schools 테이블, 접속·배포 상세는 school_access. (access/db.php 참고)
 *  - 원본 엑셀: SVN_배포_디비정보(블루내부공유).xlsx
 */
require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/db.php';
access_require_login();   // 포털 로그인만 확인(표시할 사용자 정보는 공통 상단바가 그린다)
access_session_release();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// 공통 상단바(slack/header.php)는 "포털 루트까지 되짚는 접두사"를 $__bwBase 로 받는다.
// access/ 에서 그 파일을 그대로 쓰려면 파일 위치(slack/) 기준으로 잡아줘야 링크가 안 깨진다.
$__bwBase = '../slack/';
$__bwCurrent = 'access';
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Coursemos EnvHub</title>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/access.svg">
<?php require_once __DIR__ . '/../core/pwa.php'; echo pwa_head_tags('../'); ?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">
<!-- ?v=수정시각: 안 붙이면 브라우저가 예전 CSS 를 계속 써서 새 규칙(.hid 등)이 안 먹는다 -->
<link rel="stylesheet" href="../slack/styles/header.css?v=<?= filemtime(__DIR__ . '/../slack/styles/header.css') ?>">
<link rel="stylesheet" href="../slack/styles/common.css?v=<?= filemtime(__DIR__ . '/../slack/styles/common.css') ?>">
<link rel="stylesheet" href="styles/access.css?v=<?= filemtime(__DIR__ . '/styles/access.css') ?>">
<!-- Editor.js: 설명성 칸의 서식(굵기·색·취소선·목록) 편집용. 버전을 못 박아 둔다.
     색상은 외부 플러그인을 쓰지 않는다 — 아래 ColorTool 주석 참고. -->
<script src="https://cdn.jsdelivr.net/npm/@editorjs/editorjs@2.30.7/dist/editorjs.umd.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@editorjs/list@1.10.0/dist/list.umd.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@sotaproject/strikethrough@1.0.1/dist/bundle.min.js"></script>
</head>
<body>
<?php include __DIR__ . '/../slack/header.php'; ?>

<aside class="rv" id="rv" aria-label="최근 본 학교">
  <div class="rv-head"><span>최근 본 학교</span><button id="rvClose" type="button" title="닫기" aria-label="닫기">✕</button></div>
  <div class="rv-list" id="rvList"></div>
  <div class="rv-foot"><button id="rvClear" type="button">전체 지우기</button></div>
</aside>
<button class="rv-handle" id="rvHandle" type="button" title="최근 본 학교" aria-label="최근 본 학교 열기/닫기" aria-expanded="false">›</button>
<div class="rv-back" id="rvBack"></div>

<div class="wrap">
  <div class="head">
    <h1>🔑 Coursemos EnvHub <span class="badge" id="count"></span></h1>
  </div>

  <!-- 이 화면에서 제일 많이 쓰는 동작이라 검색을 맨 위 눈에 띄는 자리에 둔다 -->
  <div class="hero">
    <div class="hero-in">
      <svg class="hero-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
        <circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
      <input id="search" type="text" autocomplete="off"
             placeholder="학교명을 입력하세요 — 주소 · 계정 · DB 정보도 함께 찾습니다">
      <button id="searchClear" class="hero-clear" type="button" title="지우기" hidden>✕</button>
    </div>
    <div id="vers" class="hero-chips"></div>
    <div id="oss" class="hero-chips os"></div>
    <div id="opsoss" class="hero-chips os"></div>
  </div>

  <div class="tools">
    <span class="spacer"></span>
    <select id="fvpn" title="VPN 프로그램으로 거르기"></select>
    <select id="fsso" title="운영 SSO 제품으로 거르기"></select>
    <label class="fchk"><input type="checkbox" id="onlyMissing"> 접속정보 없는 곳만</label>
    <label class="fchk"><input type="checkbox" id="showOff"> 미사용 대학 포함</label>
    <button id="btnNew" class="primary" type="button">+ 대학 추가</button>
    <button id="btnImport" type="button">엑셀 가져오기</button>
    <div class="viewtog" id="viewtog">
      <button type="button" data-view="list" title="리스트 보기" aria-label="리스트 보기">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
          <path d="M4 6h16M4 12h16M4 18h16"/></svg></button>
      <button type="button" data-view="card" title="카드 보기" aria-label="카드 보기">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/>
          <rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/></svg></button>
    </div>
  </div>

  <div class="box"><div id="list"><div class="empty">불러오는 중…</div></div></div>
  <p class="foot">· 대학명·버전·개발/운영 URL은
     <a href="../slack/schools/schools_admin.php">학교 사이트 관리</a>와 같은 데이터를 씁니다.</p>
</div>

<!-- 엑셀 업로드 -->
<div class="modal" id="mImport" hidden>
  <div class="modal-in">
    <h2>엑셀 가져오기</h2>
    <p class="mdesc">SVN_배포_디비정보 엑셀을 올리면 5개 시트(3.5 이하 / 3.9 / 3.9-saas / 4.5 / 그 외)를
       읽어 접속 정보를 채웁니다. 엑셀에 있는데 학교 목록에 없는 곳은 새로 등록되고,
       이미 있는 학교의 이름·URL은 덮어쓰지 않습니다.</p>
    <input type="file" id="fXlsx" accept=".xlsx">
    <label class="fchk"><input type="checkbox" id="fForce"> 기존 접속정보 덮어쓰기</label>
    <div class="modal-act">
      <button type="button" data-close>취소</button>
      <button type="button" class="primary" id="doImport">가져오기</button>
    </div>
  </div>
</div>

<!-- 편집 -->
<div class="modal" id="mEdit" hidden>
  <div class="modal-in wide">
    <h2 id="eTitle">접속 정보 수정</h2>
    <p class="mdesc" id="eHint"></p>
    <div class="egrid" id="eGrid"></div>
    <div class="modal-act">
      <button type="button" data-close>취소</button>
      <button type="button" class="primary" id="doSave">저장</button>
    </div>
  </div>
</div>

<div class="toast" id="toast" hidden></div>
<!-- SSO 제품 자동 완성 후보 — buildSsoFilter 가 채운다 -->
<datalist id="dl-ops_sso"></datalist>
<datalist id="dl-dev_db_ver"></datalist>
<datalist id="dl-ops_db_ver"></datalist>

<script>
/* 상세/편집 화면 구성(공통 / 테스트 서버 / 운영 서버)은 PHP 에서 내려받아 한 곳에서만 관리한다 */
const GROUPS = <?= json_encode(access_field_groups(), JSON_UNESCAPED_UNICODE) ?>;
const ALLF = GROUPS.flatMap(g => g.fields);
/* 서식(Editor.js)으로 편집하는 칸. 나머지는 예전처럼 평문이다. */
const RICH = new Set(<?= json_encode(access_rich_cols(), JSON_UNESCAPED_UNICODE) ?>);
/* 편집 화면에서 가려 놓을 칸(비밀번호). 눈 아이콘으로 잠깐 열어 본다. */
const PWCOLS = new Set(<?= json_encode(access_password_cols(), JSON_UNESCAPED_UNICODE) ?>);
/* input 은 줄바꿈을 못 담는다. 화면에는 한 줄로 펴서 보여 주고, 손대지 않은 칸은
   저장할 때 원본으로 되돌린다(save 참고) — 안 건드린 값이 조용히 잘리면 안 되니까. */
const flatPw = s => (s || "").replace(/\s*\n+\s*/g, " ");
/* 필터는 버전(schools.ver) 기준. 한 학교에 접속정보가 두 벌인 경우가 있어서
   행 식별자는 school_id 가 아니라 접속정보 id 다(아래 rowKey 참고). */

/* 한 학교가 시트별로 여러 행을 가질 수 있어서 행 식별자는 school_id 가 아니다.
   접속정보가 있으면 그 id, 아직 없으면 학교 id 로 구분한다. */
const rowKey = r => (r.access_id ? "a" + r.access_id : "s" + r.school_id);

let DATA = [], fver = "all", fvpn = "all", fsso = "all", openKey = "";
/* 리스트/카드 보기. 취향 문제라 이 브라우저에만 남긴다(읽기 실패해도 리스트로 동작). */
let view = "list";
try { if (localStorage.getItem("access_view") === "card") view = "card"; } catch (e) {}
/* 편집·추가가 같은 모달을 쓴다. formRow 가 기존 행이면 수정, school_id 가 0 이면 신규. */
let formRow = null;
const $ = id => document.getElementById(id);
const esc  = s => (s ?? "").toString().replace(/[&<>]/g, c => ({"&":"&amp;","<":"&lt;",">":"&gt;"}[c]));
const escA = s => esc(s).replace(/"/g, "&quot;");

/* ── 클립보드 ────────────────────────────────────────────────
   개발 URL이 http:// 라 포털도 http 로 열어 두는 경우가 많다. 그때는 보안 컨텍스트가
   아니어서 navigator.clipboard 가 아예 없으므로 execCommand 폴백이 반드시 필요하다. */
async function copyText(txt, btn) {
  if (!txt) return;
  let ok = false;
  if (navigator.clipboard && window.isSecureContext) {
    try { await navigator.clipboard.writeText(txt); ok = true; } catch (e) { ok = false; }
  }
  if (!ok) {
    const ta = document.createElement("textarea");
    ta.value = txt;
    ta.setAttribute("readonly", "");
    ta.style.cssText = "position:fixed;top:0;left:0;width:1px;height:1px;opacity:0";
    document.body.appendChild(ta);
    ta.select(); ta.setSelectionRange(0, ta.value.length);
    try { ok = document.execCommand("copy"); } catch (e) { ok = false; }
    document.body.removeChild(ta);
  }
  if (btn) {
    const old = btn.textContent;
    btn.classList.add(ok ? "done" : "fail");
    btn.textContent = ok ? "완료" : "실패";
    setTimeout(() => { btn.classList.remove("done", "fail"); btn.textContent = old; }, 900);
  }
  toast(ok ? "복사했습니다" : "복사하지 못했습니다. 직접 선택해 주세요.");
}
let toastT = null;
function toast(msg) {
  const t = $("toast");
  t.textContent = msg; t.hidden = false;
  clearTimeout(toastT);
  toastT = setTimeout(() => { t.hidden = true; }, 1800);
}

/* ── Editor.js 값 ────────────────────────────────────────────
   저장값은 Editor.js 의 블록 JSON 이다. 다만 엑셀에서 가져온 273행은 전부 평문이라
   "JSON 으로 안 읽히면 평문" 으로 보고 양쪽을 다 받는다. 서식이 필요 없던 칸을
   그대로 두는 것도 같은 이유 — 마이그레이션 없이 섞여 있어도 동작한다. */
function ejParse(v) {
  v = (v || "").trim();
  if (v.charAt(0) !== "{") return null;
  try {
    const d = JSON.parse(v);
    return Array.isArray(d.blocks) ? d : null;
  } catch (e) { return null; }
}

/* 태그를 걷어낸 순수 텍스트 — 복사 버튼과 검색이 쓴다 */
function stripTags(html) {
  const d = document.createElement("div");
  d.innerHTML = html || "";
  return (d.textContent || "").replace(/\u00a0/g, " ");
}

/* 목록 항목은 문자열이거나 {content, items} 중첩 구조다(@editorjs/list 1.x) */
function ejItemText(it) {
  if (typeof it === "string") return stripTags(it);
  const own = stripTags((it && it.content) || "");
  const sub = ((it && it.items) || []).map(ejItemText).filter(Boolean);
  return sub.length ? own + "\n" + sub.join("\n") : own;
}

function ejToText(v) {
  const d = ejParse(v);
  if (!d) return v || "";
  const out = [];
  for (const b of d.blocks) {
    const t = b && b.type, dat = (b && b.data) || {};
    if (t === "list") (dat.items || []).forEach(it => { const s = ejItemText(it); if (s) out.push(s); });
    else out.push(stripTags(dat.text || ""));
  }
  return out.join("\n").replace(/\n{3,}/g, "\n\n").trim();
}

/* 화면에 그릴 때 쓰는 새니타이저. 서식 태그만 남기고 속성은 색상 style 만 통과시킨다 —
   저장값이 결국 남이 쓴 HTML 이므로 그대로 innerHTML 에 넣지 않는다. */
/* FONT 가 들어 있는 이유: 글자 색을 <font style="color:…"> 로 감싸기 때문이다(아래 ColorTool).
   빼 두면 저장은 되는데 화면에 그릴 때 태그가 벗겨져 색이 사라진다. MARK 는 형광펜용. */
const EJ_TAGS = { B: 1, STRONG: 1, I: 1, EM: 1, U: 1, S: 1, STRIKE: 1, MARK: 1, SPAN: 1, FONT: 1, BR: 1, UL: 1, OL: 1, LI: 1 };
// 이 태그들은 껍데기만 벗기면 안에 있던 코드가 글자로 남는다 — 통째로 버린다
const EJ_DROP = { SCRIPT: 1, STYLE: 1, IFRAME: 1, OBJECT: 1, EMBED: 1, LINK: 1, META: 1, TEMPLATE: 1, NOSCRIPT: 1 };
function ejSanitize(html) {
  const root = document.createElement("div");
  root.innerHTML = html || "";
  (function walk(node) {
    Array.prototype.slice.call(node.children).forEach(el => {
      if (EJ_DROP[el.tagName]) { el.remove(); return; }
      walk(el);
      if (!EJ_TAGS[el.tagName]) { el.replaceWith.apply(el, el.childNodes); return; }
      Array.prototype.slice.call(el.attributes).forEach(a => {
        if (a.name === "style") {
          const keep = (a.value.match(/(?:^|;)\s*(?:color|background-color)\s*:\s*[^;]+/gi) || [])
            .map(x => x.replace(/^;/, "").trim()).join(";");
          if (keep) el.setAttribute("style", keep); else el.removeAttribute("style");
        } else if (a.name === "class") {
          if (!/^[\w\- ]+$/.test(a.value)) el.removeAttribute("class");
        } else {
          el.removeAttribute(a.name);
        }
      });
    });
  })(root);
  return root.innerHTML;
}

function ejListHtml(items) {
  return (items || []).map(it => {
    if (typeof it === "string") return "<li>" + ejSanitize(it) + "</li>";
    const own = ejSanitize((it && it.content) || "");
    const sub = (it && it.items && it.items.length) ? "<ul>" + ejListHtml(it.items) + "</ul>" : "";
    return "<li>" + own + sub + "</li>";
  }).join("");
}

function ejToHtml(v) {
  const d = ejParse(v);
  if (!d) return esc(v || "").replace(/\n/g, "<br>");   // 평문은 줄바꿈만 살려서
  return d.blocks.map(b => {
    const t = b && b.type, dat = (b && b.data) || {};
    if (t === "list") {
      const tag = dat.style === "ordered" ? "ol" : "ul";
      return "<" + tag + ">" + ejListHtml(dat.items) + "</" + tag + ">";
    }
    const inner = ejSanitize(dat.text || "");
    return inner ? "<p>" + inner + "</p>" : "";
  }).join("");
}

/* 어떤 칸이든 "복사·검색에 쓸 평문" 으로 바꿔 준다 */
const val = (r, k) => (RICH.has(k) ? ejToText(r[k]) : (r[k] || ""));

/* ── 원문에서 "바로 쓸 한 줄"만 뽑기 ──────────────────────────
   엑셀 칸에는 주소 밑에 "변경!", "사용 불가:", 설명이 같이 적혀 있는 경우가 많다. 목록의
   복사 버튼은 실제로 붙여 넣어 쓸 부분만 주고, 원문 전체는 상세 패널의 복사 버튼으로 준다. */
function pickLine(raw, pats, opt) {
  opt = opt || {};
  const lines = (raw || "").split("\n").map(s => s.trim()).filter(Boolean);
  for (const pat of pats) {                         // 앞선 패턴일수록 우선
    for (const l of lines) {
      if (opt.skip && opt.skip.test(l)) continue;   // "사용 불가:" 처럼 못 쓴다고 적힌 줄은 건너뜀
      const m = l.match(pat);
      if (m) return (m[1] || m[0]).trim();
    }
  }
  return opt.fallback ? (lines[0] || "") : "";
}
/* svn:// → git clone … → .git URL → ubgit 경로 순. "git : https://…" 처럼 앞에 라벨이
   붙은 형태가 흔해서 줄 시작(^)으로 묶지 않는다.
   못 찾으면 첫 줄이라도 준다 — 주소 대신 "전주대 것과 동일" 같이 적힌 칸이 있어서. */
const repoCmd = raw => pickLine(raw, [
  /(svn:\/\/\S+)/i,
  /(git\s+clone\s+\S+)/i,
  /((?:ssh|https?):\/\/\S*\.git\b)/i,
  /((?:ssh|https?):\/\/\S*\/ubgit\/\S+)/i,
], { skip: /사용\s*불가/, fallback: true });
/* plink 칸에는 명령 없이 DB 접속 정보만 적힌 경우도 많다. 그때는 빈 값을 돌려 목록의
   plink 복사 버튼을 아예 안 띄운다(엉뚱한 줄을 명령인 척 복사시키지 않기 위함). */
const plinkCmd = raw => pickLine(raw, [
  /((?:[A-Za-z]:\\)?plink(?:\.exe)?\s+-ssh\s.*)/i,
  /(-ssh\s+-l\s.*)/i,
]);
/* 저장소 종류(svn/git)와 "바로 붙여 넣을 수 있는" 명령을 만든다.
   엑셀엔 주소만 적힌 경우가 많아서(예: "git : https://…/ubgit/pnulxp.git") git 이면
   'git clone ' 을 붙여 준다. svn 은 클라이언트에 주소를 그대로 넣으므로 손대지 않는다. */
function repoInfo(raw) {
  const url = repoCmd(raw);
  if (!url) return { kind: "", addr: "", cmd: "" };
  if (/^svn:\/\//i.test(url))     return { kind: "svn", addr: url, cmd: url };
  if (/^git\s+clone\b/i.test(url)) return { kind: "git", addr: url.replace(/^git\s+clone\s+/i, ""), cmd: url };
  // 주소만 있는 git — .git 으로 끝나거나 ubgit 경로거나, 칸에 "git" 이라고 적혀 있으면
  if (/\.git\b|\/ubgit\//i.test(url) || /(^|[\s(])git\s*[:：]/i.test(raw || "")) {
    return { kind: "git", addr: url, cmd: "git clone " + url };
  }
  return { kind: "", addr: url, cmd: url };
}

/* 터널링 명령은 전용 칸이 아니라 DB 설명 안에 섞여 있다('학사 DB' 52건 · '운영 DB' 17건).
   그래서 아래 칸들을 훑어서 찾은 만큼 버튼을 만든다. plink 전용 칸은 값이 1건뿐이라
   비고로 합쳤으므로 비고도 함께 본다. */
const PLINK_SRC = [
  ["dev_db",   "plink·개발"],
  ["ops_db",   "plink·운영"],
  ["haksa_db", "plink·학사"],
  ["note",     "plink·비고"],
];

/* ── 로딩/렌더 ─────────────────────────────────────────────── */
async function load() {
  const all = $("showOff").checked ? "?all=1" : "";
  try {
    const j = await (await fetch("access_api.php" + all, { cache: "no-store" })).json();
    DATA = j.rows || [];
  } catch (e) { DATA = []; }
  resetDetail();            // 새로 불러온 값으로 상세를 다시 만든다
  buildVers();
  buildOsFilter();
  buildVpnFilter();
  buildSsoFilter();
  render();
}

function buildVers() {
  const n = {};
  for (const r of DATA) n[r.ver || ""] = (n[r.ver || ""] || 0) + 1;
  const vers = Object.keys(n).sort((a, b) => (parseFloat(a) || 99) - (parseFloat(b) || 99));
  const list = [["all", "전체", DATA.length], ...vers.map(v => [v, v || "미분류", n[v]])];
  $("vers").innerHTML = list.map(([v, label, c]) =>
    `<button type="button" class="chip${v === fver ? " on" : ""}" data-v="${escA(v)}">${esc(label)}<b>${c}</b></button>`).join("");
  $("vers").querySelectorAll(".chip").forEach(b =>
    b.addEventListener("click", () => { fver = b.dataset.v; buildVers(); applyFilter(); }));
}

/* OS 필터 — 테스트 서버 OS · 운영 서버 OS 두 줄. 버전 칩과 같은 모양으로 검색창 아래에 둔다.
   자유 입력이라 실제로 들어온 값만 후보가 된다(VPN 처럼 쉼표로 쪼개지 않는다).
   값이 하나도 없어도 줄은 보인다 — '미입력' 칩으로 아직 안 채운 곳을 찾는다. */
const OS_FILTERS = [
  { key: "os",     el: "oss",    all: "테스트 서버 OS 전체" },
  { key: "ops_os", el: "opsoss", all: "운영 서버 OS 전체" },
];
const fos = { os: "all", ops_os: "all" };   // 줄마다 고른 칩

function buildOsFilter() {
  for (const o of OS_FILTERS) {
    const n = {};
    let none = 0;
    for (const r of DATA) {
      const v = (r[o.key] || "").trim();
      if (!v) { none++; continue; }
      n[v] = (n[v] || 0) + 1;
    }
    const wrap = $(o.el);
    wrap.hidden = DATA.length === 0;
    const list = [
      ["all", o.all, DATA.length],
      ...Object.keys(n).sort().map(v => ["p:" + v, v, n[v]]),
      ...(none ? [["none", "미입력", none]] : []),
    ];
    wrap.innerHTML = list.map(([v, label, c]) =>
      `<button type="button" class="chip${v === fos[o.key] ? " on" : ""}" data-v="${escA(v)}">${esc(label)}<b>${c}</b></button>`).join("");
    wrap.querySelectorAll(".chip").forEach(b =>
      b.addEventListener("click", () => { fos[o.key] = b.dataset.v; buildOsFilter(); applyFilter(); }));
  }
}
/* 유지보수 종료 = 학교 사용 여부(schools.active)가 꺼진 것. slack 쪽 '학교 사이트 관리'와
   같은 값이라 한쪽에서 끄면 양쪽에 같이 반영된다.
   끝난 곳은 평소 목록 조회(API)에서 빠진다. 상세에서 방금 끈 곳은 applyFilter 가 숨긴다. */
const isEnded = r => !Number(r.active);

/* 두 줄 모두 맞아야 보인다 — 예) 테스트 Rocky 8 + 운영 미입력 */
function osMatch(r) {
  return OS_FILTERS.every(({ key }) => {
    const f = fos[key];
    if (f === "all") return true;
    const v = (r[key] || "").trim();
    if (f === "none") return v === "";
    return v === f.slice(2);
  });
}

/* VPN 필터. 'FortiClient, Arcon' 처럼 두 개를 같이 쓰는 곳이 있어서 값 전체가 아니라
   쉼표로 나눈 프로그램 하나하나를 후보로 만들고, 고를 때도 포함 여부로 본다. */
function buildVpnFilter() {
  const n = {};
  let none = 0;
  for (const r of DATA) {
    const ps = vpnList(r);
    if (!ps.length) { none++; continue; }
    for (const p of ps) n[p] = (n[p] || 0) + 1;
  }
  const opts = [
    ["all",  `VPN 전체 (${DATA.length})`],
    ["none", `VPN 불필요 (${none})`],
    ...Object.keys(n).sort().map(p => ["p:" + p, `${p} (${n[p]})`]),
  ];
  $("fvpn").innerHTML = opts.map(([v, l]) =>
    `<option value="${escA(v)}"${v === fvpn ? " selected" : ""}>${esc(l)}</option>`).join("");
}
const vpnList = r => (r.vpn || "").split(",").map(t => t.trim()).filter(Boolean);
function vpnMatch(r) {
  if (fvpn === "all")  return true;
  const ps = vpnList(r);
  if (fvpn === "none") return ps.length === 0;
  return ps.includes(fvpn.slice(2));
}

/* SSO 필터 — 운영 서버의 'SSO 제품' 칸(ops_sso). VPN 과 같은 방식이다: 자유 입력이라 실제로
   들어온 값만 후보가 되고, 쉼표로 여럿 적으면 하나하나로 고른다. 대소문자만 다른 값은
   한 후보로 묶는다(먼저 나온 표기를 보여 준다). 저장 뒤에도 다시 만든다(saveCell). */
/* 값의 형태는 '업체명 (실제 구현된 폴더 및 파일)' 이다 — 케이사인 (ksign).
   제품을 가르는 건 괄호 앞 업체명이라 필터·자동 완성 후보는 그것만 쓴다.
   괄호 안에 쉼표로 파일을 여럿 적을 수 있어 괄호 밖의 쉼표로만 나눈다. */
const ssoBase = p => { const b = p.replace(/[(（].*$/, "").trim(); return b || p; };
const ssoParts = r => (r.ops_sso || "").split(/,(?![^(（]*[)）])/).map(t => t.trim()).filter(Boolean);
const ssoList = r => ssoParts(r).map(ssoBase);
function buildSsoFilter() {
  const n = {}, label = {};
  let none = 0;
  for (const r of DATA) {
    const ps = [...new Set(ssoList(r).map(p => p.toLowerCase()))];
    if (!ps.length) { none++; continue; }
    for (const p of ssoList(r)) if (!label[p.toLowerCase()]) label[p.toLowerCase()] = p;
    for (const p of ps) n[p] = (n[p] || 0) + 1;
  }
  // 고른 제품이 더는 없으면(이름을 고쳤거나 지웠을 때) 전체로 되돌린다
  if (fsso.indexOf("p:") === 0 && !n[fsso.slice(2)]) fsso = "all";
  const opts = [
    ["all",  `SSO 전체 (${DATA.length})`],
    ["none", `SSO 미입력 (${none})`],
    ...Object.keys(n).sort().map(p => ["p:" + p, `${label[p]} (${n[p]})`]),
  ];
  $("fsso").innerHTML = opts.map(([v, l]) =>
    `<option value="${escA(v)}"${v === fsso ? " selected" : ""}>${esc(l)}</option>`).join("");
  // 입력칸 자동 완성 후보 — 이미 있는 제품은 골라 넣게 해서 표기를 하나로 모은다.
  // 후보는 실제로 적힌 값 그대로다 — 괄호까지 적혔으면 괄호째('자체 연동 (암/복호화)').
  // 괄호 없는 업체명은 그렇게 적은 곳이 있을 때만 낸다(괄호 붙은 것과 나란히 두 줄로 뜨지 않게).
  // 필터는 그대로 업체명만 쓴다.
  const full = {};   // 공백 뺀 소문자 키 => 적힌 그대로
  for (const r of DATA) for (const t of ssoParts(r)) {
    const k = t.toLowerCase().replace(/\s+/g, "");
    if (!full[k]) full[k] = t;
  }
  $("dl-ops_sso").innerHTML = Object.values(full).sort((a, b) => a.localeCompare(b, "ko"))
    .map(v => `<option value="${escA(v)}">`).join("");
  const dbVers = [...new Set(DATA.flatMap(r => [r.dev_db_ver, r.ops_db_ver]).map(v => (v || "").trim()).filter(Boolean))]
    .sort((a, b) => a.localeCompare(b, "ko")).map(v => `<option value="${escA(v)}">`).join("");
  $("dl-dev_db_ver").innerHTML = $("dl-ops_db_ver").innerHTML = dbVers;
}
function ssoMatch(r) {
  if (fsso === "all")  return true;
  const ps = ssoList(r).map(p => p.toLowerCase());
  if (fsso === "none") return ps.length === 0;
  return ps.includes(fsso.slice(2));
}

function matches(r, q) {
  if (!q) return true;
  return [r.name, r.ver, r.os, r.ops_os, r.vpn, r.ops_sso, r.dev_db_ver, r.ops_db_ver, r.dev, r.ops, r.repo,
          r.login_ops_id, r.login_ops, r.login_dev_id, r.login_dev,
          val(r, "note"), val(r, "dev_db"), val(r, "ops_db"), val(r, "haksa_db")]
    .some(v => (v || "").toLowerCase().includes(q));
}

/* 검색창 포커스 지키기.
   목록을 다시 그리면 상세 패널의 Editor.js 가 새로 만들어지는데, 그 초기화가 비동기라
   우리가 포커스를 되돌린 "뒤에" 에디터가 포커스를 가져가는 경우가 있다. 일반 브라우저
   탭에서는 타이밍이 어긋나 잘 안 보이지만 PWA 창에서는 매번 재현된다.
   그래서 즉시 → 다음 프레임 → 에디터 준비 완료 후, 세 번에 걸쳐 되돌린다.
   사용자가 중간에 다른 곳을 직접 누르면(아래 mousedown) 그 즉시 포기한다. */
let searchRefocus = false;

function keepSearchFocus(caret) {
  const el = $("search");
  searchRefocus = true;
  const apply = () => {
    if (!searchRefocus || document.activeElement === el) return;
    el.focus();
    try { el.setSelectionRange(caret, caret); } catch (e) {}
  };
  apply();
  requestAnimationFrame(apply);
  const ready = Object.values(EDITORS).map(i => i && i.isReady).filter(Boolean);
  if (ready.length) Promise.all(ready).then(apply, apply);
  setTimeout(() => { searchRefocus = false; }, 600);
}

/* 사용자가 직접 어딘가를 누르면 더 이상 검색창으로 끌고 오지 않는다 */
document.addEventListener("mousedown", e => {
  if (e.target !== $("search")) searchRefocus = false;
}, true);

/* 목록 DOM 을 새로 만든다 — 불러온 값이나 보기 방식이 바뀔 때만 부른다.
   검색·필터로는 부르지 않는다. 한 글자 칠 때마다 행을 다시 만들면 그 안의
   상세 패널과 Editor.js 도 같이 다시 만들어지고, 에디터 초기화가 비동기라
   검색창 포커스를 뒤늦게 가져가 버리기 때문이다. */
function render() {
  const sEl = $("search");
  const keepFocus = document.activeElement === sEl;
  const caret = keepFocus ? sEl.selectionStart : 0;
  const box = $("list");

  // 살아 있는 상세 노드는 떼어 두었다가 제자리에 도로 끼운다
  if (detailEl && detailEl.parentNode) detailEl.parentNode.removeChild(detailEl);

  if (!DATA.length) {
    discardDetail();
    ROWEL = new Map();
    box.innerHTML = '<div class="empty">데이터가 없습니다.</div>';
    $("count").textContent = "0건";
    if (keepFocus) keepSearchFocus(caret);
    return;
  }

  box.innerHTML = (view === "card"
    ? `<div class="cards">` + DATA.map(cardHtml).join("") + `</div>`
    : `<table><thead><tr>
        <th class="c-name">대학(기관)명</th>
        <th class="c-ver">버전</th>
        <th class="c-vpn">VPN</th>
        <th class="c-repo">svn / git</th>
        <th class="c-site">사이트</th>
        <th class="c-copy">빠른 복사</th>
        <th class="c-act"></th>
      </tr></thead><tbody>` + DATA.map(rowHtml).join("") + `</tbody></table>`)
    + '<div class="empty" id="noHit" hidden>검색 결과가 없습니다.</div>';

  ROWEL = new Map();
  box.querySelectorAll("tr.r, .card").forEach(el => ROWEL.set(el.dataset.key, el));

  bindList(box);
  placeDetail(box);
  applyFilter();
  if (keepFocus) keepSearchFocus(caret);
}

/* 검색어·칩 필터를 반영한다 — DOM 은 그대로 두고 보이기/숨기기만 바꾼다.
   그래서 검색창에서 글자를 지워도 상세 패널과 그 안의 에디터가 살아 있고,
   포커스를 뺏길 일이 없다. */
let ROWEL = new Map();

function applyFilter() {
  const q = $("search").value.trim().toLowerCase();
  const onlyMissing = $("onlyMissing").checked;
  const showOff = $("showOff").checked;
  let hit = 0, openShown = false;

  DATA.forEach(r => {
    const key = rowKey(r);
    // 방금 유지보수를 끈 곳은 빠지되, 펼쳐 둔 채 작업 중이면 닫을 때까지 남겨 둔다
    const ok = (showOff || !isEnded(r) || key === openKey) &&
               (fver === "all" || (r.ver || "") === fver) &&
               osMatch(r) &&
               vpnMatch(r) &&
               ssoMatch(r) &&
               (!onlyMissing || !r.access_id) &&
               matches(r, q);
    const el = ROWEL.get(key);
    if (el) el.classList.toggle("hid", !ok);
    if (ok) { hit++; if (key === openKey) openShown = true; }
  });

  // 펼쳐 둔 학교가 걸러지면 상세도 같이 숨긴다(버리지는 않는다)
  if (detailEl) detailEl.classList.toggle("hid", !openShown);

  $("count").textContent = hit + "건";
  const none = $("noHit");
  if (none) none.hidden = hit > 0;
}

/* ── 열려 있는 상세 패널 ──────────────────────────────────────
   목록을 다시 그려도 이 노드는 살려 둔다(안의 에디터와 편집 중인 내용까지).
   행이 걸러져 사라지거나 다른 행을 열면 그때 버린다. */
let detailEl = null, detailKey = "", detailView = "";

function discardDetail() {
  destroyEditors("d:");
  if (detailEl && detailEl.parentNode) detailEl.parentNode.removeChild(detailEl);
  detailEl = null; detailKey = ""; detailView = "";
}

/* 저장·취소처럼 값이 바뀐 뒤에는 상세를 새로 그려야 한다 */
function resetDetail() { detailKey = ""; }

function placeDetail(box) {
  if (!openKey) { discardDetail(); return; }
  const rowEl = ROWEL.get(openKey);
  if (!rowEl) { discardDetail(); return; }   // 목록에 아예 없는 학교

  if (!detailEl || detailKey !== openKey || detailView !== view) {
    const r = DATA.find(x => rowKey(x) === openKey);
    if (!r) { discardDetail(); return; }
    discardDetail();
    detailEl = makeDetail(r);
    detailKey = openKey;
    detailView = view;
  }
  rowEl.insertAdjacentElement("afterend", detailEl);
}

function makeDetail(r) {
  let el;
  if (view === "card") {
    el = document.createElement("div");
    el.className = "dwide";
    el.innerHTML = detailBody(r);
  } else {
    el = document.createElement("tr");
    el.className = "d";
    const td = document.createElement("td");
    td.colSpan = 7;
    td.innerHTML = detailBody(r);
    el.appendChild(td);
  }
  bindDetail(el, r);
  return el;
}

/* 한 행이 쓰는 조각들 — 표와 카드가 같은 값을 쓰도록 한 곳에서 만든다 */
function rowParts(r) {
  const repo = repoInfo(r.repo);
  const site = [
    r.dev ? `<a class="link" href="${escA(r.dev)}" target="_blank" rel="noopener">개발 ↗</a>` : "",
    r.ops ? `<a class="link" href="${escA(r.ops)}" target="_blank" rel="noopener">운영 ↗</a>` : "",
  ].filter(Boolean).join("");
  const school = `<a class="link" href="../slack/schools/schools_admin.php?school=${r.school_id}" target="_blank" rel="noopener">학교 정보 ↗</a>`;

  // 사이트 주소는 복사 대상이 아니다 — '사이트' 칸의 링크를 누르면 되기 때문
  // 계정 칩은 서버(운영/테스트)별 색이라 계정이 같아도 버튼마다 따로 붙인다
  const quick = [
    r.login_ops ? loginGrp("ops", r.login_ops_id, r.login_ops, "운영 로그인") : "",
    r.login_dev ? loginGrp("dev", r.login_dev_id, r.login_dev, "테스트 로그인") : "",
    ...PLINK_SRC.map(([k, label]) => { const c = plinkCmd(val(r, k)); return c ? cpBtn(c, label) : ""; }),
  ].filter(Boolean).join("");

  // 저장소는 종류 칩과 복사 버튼이면 충분하다 — 주소 자체는 상세에서 본다
  const repoCell = repo.addr
    ? `<span class="repo-l">` +
      `${repo.kind ? `<span class="rtag ${repo.kind}">${repo.kind}</span>` : ""}` +
      cpBtn(repo.cmd, repo.kind === "git" ? "git clone 복사" : "주소 복사") +
      `</span>`
    : "";

  return { site, school, quick, repoCell, repoTitle: r.repo || "" };
}

function cardHtml(r) {
  const key = rowKey(r);
  const p = rowParts(r);
  return `<div class="card${isEnded(r) ? " off ended" : ""}${openKey === key ? " open" : ""}" data-key="${escA(key)}">
    <div class="card-top">
      ${r.ver ? `<span class="vtag">${esc(r.ver)}</span>` : ""}
      ${r.vpn ? `<span class="ptag" title="${escA(r.vpn_note || r.vpn)}">${esc(r.vpn)}</span>` : ""}
      <span class="card-sp"></span>
      ${p.repoCell ? `<span class="card-repo" title="${escA(p.repoTitle)}">${p.repoCell}</span>` : ""}
    </div>
    <div class="card-nm">${esc(r.name)}${isEnded(r) ? '<span class="etag">유지보수 종료</span>' : ""}</div>
    ${r.access_id ? "" : '<div class="sub warn">접속정보 없음</div>'}
    <div class="card-site">${p.site || '<span class="muted">사이트 주소 없음</span>'}${p.school}</div>
    <div class="card-cp">${p.quick || '<span class="muted">복사할 계정 정보 없음</span>'}</div>
    <div class="card-foot"><button class="more" type="button">${openKey === key ? "접기" : "상세"}</button></div>
  </div>`;
}

function rowHtml(r) {
  const key = rowKey(r);
  const p = rowParts(r);
  const dash = '<span class="muted">—</span>';
  return `<tr class="r${isEnded(r) ? " off ended" : ""}${openKey === key ? " open" : ""}" data-key="${escA(key)}">
    <td class="c-name">
      <span class="nm">${esc(r.name)}</span>
      ${isEnded(r) ? '<span class="etag">유지보수 종료</span>' : ""}
      ${r.access_id ? "" : '<span class="sub warn">접속정보 없음</span>'}
    </td>
    <td class="c-ver">${r.ver ? `<span class="vtag">${esc(r.ver)}</span>` : ""}</td>
    <td class="c-vpn">${r.vpn ? `<span class="ptag" title="${escA(r.vpn_note || r.vpn)}">${esc(r.vpn)}</span>` : dash}</td>
    <td class="c-repo" title="${escA(p.repoTitle)}">${p.repoCell || dash}</td>
    <td class="c-site">${p.site || dash}${p.school}</td>
    <td class="c-copy"><div class="cpwrap">${p.quick || dash}</div></td>
    <td class="c-act"><button class="more" type="button">${openKey === key ? "접기" : "상세"}</button></td>
  </tr>`;
}

/* 계정 칩 — 색은 계정 이름이 아니라 서버로 가른다(운영 = 붉은 계열, 테스트 = 파란 계열).
   운영 비밀번호를 테스트로 착각해 붙여 넣는 일이 없게, 어느 서버 것인지가 먼저 보여야 한다. */
function acctChip(id, env) {
  if (!id) return "";
  return `<span class="atag ${env}" title="${env === "ops" ? "운영" : "테스트"} 계정 ${escA(id)}">${esc(id)}</span>`;
}

/* 계정 칩 + 로그인 복사 버튼 한 벌. 줄이 넘어가도 둘이 떨어지지 않게 묶는다. */
function loginGrp(env, id, pw, label) {
  return `<span class="lgrp ${env}">${acctChip(id, env)}${cpBtn(pw, label)}</span>`;
}

/* 복사 버튼 — 값은 data-cp 에 담고, 클릭은 위임으로 한 번만 잡는다 */
function cpBtn(val, label) {
  return `<button class="cp" type="button" data-cp="${escA(val)}">${esc(label)}</button>`;
}

/* ── 상세 패널 (칸 단위 인라인 편집) ─────────────────────────
   수정 팝업 대신 상세에서 바로 고친다. 다만 실수로 친 글자가 그대로 반영되면 안 되므로
   화면에서 바뀌었다고 바로 저장하지 않는다 — 값이 달라진 칸에만 [저장]/[되돌리기] 가
   나타나고, 저장을 눌러야 서버로 간다. 저장도 그 칸 하나만 보낸다(save_field). */
function detailBody(r) {
  const meta = r.opened ? `최초 오픈 ${esc(r.opened)}` : "";

  // 값이 비어 있어도 칸은 보여 준다 — 인라인 편집이라 빈 칸이 곧 입력 자리다
  const sections = GROUPS.map(g =>
    `<div class="dsec">${esc(g.title)}</div>` +
    `<div class="dgrid">${g.fields.filter(f => !f.in).map(f => groupCell(r, f)).join("")}</div>`
  ).join("");

  return `
    <div class="detail-head">
      <span class="dmeta">${meta || "&nbsp;"}</span>
      <span>
        ${r.access_id ? `<button class="del" type="button" data-key="${escA(rowKey(r))}">접속정보 삭제</button>` : ""}
      </span>
    </div>
    ${sections}`;
}

function groupCell(r, f) {
  const v = r[f.key] || "";
  const plain = val(r, f.key);

  // 값 옆에 붙는 보조 버튼 — 링크 열기, 붙여 넣을 한 줄 뽑기 등
  let extra = "";
  if (f.type === "url" && v) {
    extra = `<a class="link" href="${escA(v)}" target="_blank" rel="noopener">열기 ↗</a>`;
  } else if (f.key === "repo" && v) {
    const ri = repoInfo(v);
    if (ri.cmd && ri.cmd !== v) extra = cpBtn(ri.cmd, ri.kind === "git" ? "git clone" : "주소만");
  } else if (plain) {
    const plk = plinkCmd(plain);
    if (plk) extra = cpBtn(plk, "plink만");
  }

  return `<div class="dcell" data-f="${escA(f.key)}" data-type="${escA(f.type)}">
    <div class="dlabel"><span>${esc(f.type === "rich" ? f.label : [f.label, ...partsOf(f).map(p => p.short || p.label)].join(" · "))}</span>
      <span class="dbtns">
        ${extra}
        ${f.type === "pw" ? `<button class="cp deye" type="button" title="표시/숨김">보기</button>` : ""}
        ${f.copy && plain ? cpBtn(plain, "복사") : ""}
        <button class="cp dcancel" type="button" hidden>되돌리기</button>
        <button class="cp dsave" type="button" hidden>저장</button>
      </span>
    </div>
    ${cellControl(f, v, r)}
  </div>`;
}

/* 칸 하나의 입력 요소. data-orig 에 원래 값을 담아 두고 그것과 달라지면 저장 버튼을 띄운다. */
function cellControl(f, v, r) {
  if (f.type === "rich") {
    const ej = `<div class="ejholder dedit" data-ej="${escA(f.key)}" data-orig="${escA(v)}"></div>`;
    const parts = partsOf(f);
    return parts.length ? `<div class="dsubs">${parts.map(p => subControl(p, r)).join("")}</div>` + ej : ej;
  }
  if (f.type === "pw") {
    return `<input class="dedit dpw" type="password" value="${escA(flatPw(v))}"
                   data-orig="${escA(v)}" autocomplete="new-password">`;
  }
  if (f.type === "area") {
    const ph = f.placeholder ? ` placeholder="${escA(f.placeholder)}"` : "";
    return `<textarea class="dedit" rows="${f.rows || 3}"${ph} data-orig="${escA(v)}">${esc(v)}</textarea>`
         + (f.hint ? `<div class="fhint">${esc(f.hint)}</div>` : "");
  }
  // 학교명 중 26곳은 엑셀에서 온 줄바꿈이 들어 있다. input 은 줄바꿈을 못 담으므로 펴서 보여 준다.
  const input = `<input class="dedit" type="text" autocomplete="off"${f.num ? ' inputmode="numeric"' : ""}${f.suggest ? ` list="dl-${escA(f.key)}"` : ""} value="${escA(flatPw(v))}" data-orig="${escA(v)}">`;
  const parts = partsOf(f);
  const hint = f.hint ? `<div class="fhint">${esc(f.hint)}</div>` : "";
  if (!parts.length) return input + hint;
  return `<div class="dpair">${input}${parts.map(p => subControl(p, r)).join("")}</div>` + hint;
}

/* 같은 칸에 붙는 칸(정의의 'in') — 학교명 옆 '사용' 체크, 운영 서버 OS 버전 옆 대수.
   DB 컬럼은 따로고 화면에서만 한 칸에 모은다. 저장은 saveCell 이 바뀐 것만 컬럼별로 보낸다. */
const partsOf = f => ALLF.filter(p => p.in === f.key);

function subControl(p, r) {
  const v = r ? String(r[p.key] ?? "") : "";
  if (p.type === "check") {
    const on = !!Number(v);   // 서버 설정에 따라 "0" 이 올 수도 있다
    return `<label class="dchk"${p.title ? ` title="${escA(p.title)}"` : ""}>
      <input class="dsub" type="checkbox" data-sub="${escA(p.key)}"${on ? " checked" : ""} data-orig="${on ? "1" : "0"}"> ${esc(p.text || p.label)}
    </label>`;
  }
  const input = `<input class="dsub" type="text" autocomplete="off"${numOf(p.key)}${suggestOf(p.key)}${placeholderOf(p.key)} data-sub="${escA(p.key)}" value="${escA(v)}" data-orig="${escA(v)}">`;
  if (p.num) return `<label class="dnum" title="${escA(p.label)}">${input}${p.text ? " " + esc(p.text) : ""}</label>`;
  return `<label class="dtxt" title="${escA(p.label)}">${esc(p.short || p.label)} :${input}</label>`;
}

/* 상세 패널의 편집 요소를 붙인다 — 서식 칸은 Editor.js, 나머지는 입력칸 감시 */
function bindDetail(box, r) {
  if (!r) return;

  box.querySelectorAll(".cp").forEach(b =>
    b.addEventListener("click", e => { e.stopPropagation(); copyText(b.dataset.cp, b); }));
  box.querySelectorAll("a.link").forEach(a =>
    a.addEventListener("click", e => e.stopPropagation()));
  box.querySelectorAll(".deye").forEach(b =>
    b.addEventListener("click", e => {
      e.stopPropagation();
      const el = b.closest(".dcell").querySelector("input.dpw");
      if (!el) return;
      const shown = el.type === "password";
      el.type = shown ? "text" : "password";
      b.textContent = shown ? "숨기기" : "보기";
    }));
  box.querySelectorAll(".del").forEach(b =>
    b.addEventListener("click", e => { e.stopPropagation(); delAccess(b.dataset.key); }));

  box.querySelectorAll(".ejholder[data-ej]").forEach(el => {
    if (typeof EditorJS === "undefined") return;
    const k = el.dataset.ej;
    EDITORS["d:" + k] = new EditorJS({
      holder: el,
      minHeight: 24,
      placeholder: "",
      data: ejParse(el.dataset.orig) || textToDoc(el.dataset.orig),
      tools: ejTools(),
      inlineToolbar: ["bold", "Color", "strikethrough"],
      onChange: () => { el.dataset.changed = "1"; markDirty(el.closest(".dcell")); },
    });
  });

  box.querySelectorAll("input.dedit, textarea.dedit").forEach(el =>
    el.addEventListener("input", () => markDirty(el.closest(".dcell"))));
  box.querySelectorAll("input.dsub").forEach(el =>
    el.addEventListener(el.type === "checkbox" ? "change" : "input", () => markDirty(el.closest(".dcell"))));

  box.querySelectorAll(".dsave").forEach(b =>
    b.addEventListener("click", e => { e.stopPropagation(); saveCell(b.closest(".dcell"), r); }));
  box.querySelectorAll(".dcancel").forEach(b =>
    b.addEventListener("click", e => { e.stopPropagation(); resetDetail(); render(); }));
}

function markDirty(cell) {
  if (!cell) return;
  cell.classList.add("dirty");
  cell.querySelector(".dsave").hidden = false;
  cell.querySelector(".dcancel").hidden = false;
}

/* 지금 칸에 들어 있는 값을 저장용 문자열로 꺼낸다 */
async function cellValue(cell) {
  const key = cell.dataset.f;
  if (cell.dataset.type === "rich") {
    const inst = EDITORS["d:" + key];
    if (!inst) return null;
    let out = null;
    try { out = await inst.save(); } catch (e) { return null; }
    const blocks = (out.blocks || []).filter(b => {
      const d = b.data || {};
      return (d.text && stripTags(d.text).trim()) || (d.items && d.items.length);
    });
    return blocks.length ? JSON.stringify({ blocks }) : "";
  }
  const el = cell.querySelector(".dedit");
  if (!el) return null;
  // 비밀번호는 원본이 여러 줄일 수 있는데 input 에는 한 줄로 펴서 담았다.
  // 손대지 않았으면 원본을 그대로 둔다 — 안 건드린 값이 조용히 잘리면 안 된다.
  // 펴서 보여 준 값을 그대로 두었으면 원본(줄바꿈 포함)을 돌려준다 — 조용히 한 줄로 바뀌지 않게
  if ((cell.dataset.type === "pw" || cell.dataset.type === "input") && el.value === flatPw(el.dataset.orig)) return el.dataset.orig;
  return el.value;
}

async function saveCell(cell, r) {
  const value = await cellValue(cell);
  if (value === null) return;

  // [키, 값] 목록. 같은 칸에 붙은 칸(학교명 옆 '사용', 운영 OS 옆 대수)까지 같이 저장하되
  // 바뀐 것만 컬럼별로 보낸다.
  const jobs = [[cell.dataset.f, value]];
  const subs = [...cell.querySelectorAll("input.dsub")];
  if (subs.length) {
    const main = cell.querySelector(".dedit");
    // 서식 칸은 불러올 때마다 블록 id 가 바뀌어 원래 값과 견줄 수 없다
    if (cell.dataset.type === "rich" ? !main.dataset.changed : value === main.dataset.orig) jobs.pop();
    for (const sub of subs) {
      const sv = sub.type === "checkbox" ? (sub.checked ? "1" : "0") : sub.value.trim();
      if (sv !== sub.dataset.orig) jobs.push([sub.dataset.sub, sv]);
    }
  }

  const btn = cell.querySelector(".dsave");
  btn.disabled = true;
  try {
    for (const [key, v] of jobs) {
      const j = await (await fetch("access_api.php", {
        method: "POST", headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ action: "save_field", school_id: r.school_id, access_id: r.access_id, key, value: v }),
      })).json();
      if (!j.ok) throw new Error(j.error || "실패");
      const saved = typeof j.value === "string" ? j.value : v;   // 서버가 형식을 정리해 돌려준 값
      // 서버에 반영된 값을 화면 데이터에도 맞춰 둔다. 전체를 다시 불러오면 열어 둔 상세가
      // 닫히고 다른 칸의 편집 중인 내용까지 날아가서, 이 행만 갱신한다.
      const nv = (key === "active") ? (v === "1" ? 1 : 0) : saved;
      // 학교명·URL·사용 여부는 schools 값이라 같은 학교의 다른 접속정보 행(한 학교 두 벌)도 같이 바꾼다
      if (MASTER_KEYS.has(key)) DATA.forEach(x => { if (x.school_id === r.school_id) x[key] = nv; });
      else r[key] = nv;
      if (j.access_id && !r.access_id) { r.access_id = j.access_id; openKey = "a" + j.access_id; }
    }
    if (jobs.length) toast("저장했습니다");
    if (jobs.some(([k]) => ["ops_sso", "dev_db_ver", "ops_db_ver"].includes(k))) buildSsoFilter();   // 새 제품명이 필터 후보에 바로 뜨게
    resetDetail();         // 저장된 값으로 상세를 새로 그린다
    render();
  } catch (e) {
    toast("저장 실패: " + e.message);
    btn.disabled = false;
  }
}

/* 목록(행)만 묶는다. 상세 패널은 makeDetail 에서 한 번만 묶으므로 여기서 건드리지 않는다. */
function bindList(box) {
  box.querySelectorAll(".cp").forEach(b =>
    b.addEventListener("click", e => { e.stopPropagation(); copyText(b.dataset.cp, b); }));
  // 개발/운영 사이트 링크는 새 창으로 여는 것이 목적이다 — 행 클릭(상세 펼치기)까지
  // 같이 일어나면 안 된다.
  box.querySelectorAll("a.link").forEach(a =>
    a.addEventListener("click", e => e.stopPropagation()));
  box.querySelectorAll("tr.r, .card").forEach(el =>
    el.addEventListener("click", () => {
      openKey = (openKey === el.dataset.key) ? "" : el.dataset.key;
      render();
      if (openKey) noticeSeen(openKey);
    }));
}

/* 변경 알림 읽음 — 그 학교를 펼쳐 봤으면 */
function noticeSeen(key) {
  const r = DATA.find(x => rowKey(x) === key);
  if (!r) return;
  fetch("access_api.php", {
    method: "POST", headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ action: "notice_seen", school_id: r.school_id }),
  }).catch(() => {});
  recentTouch(r);
}

/* ── 최근 본 학교 메뉴 ─────────────────────────────────────── */
let RECENT = [];
let rvOpen = false;
try { rvOpen = localStorage.getItem("access_recent_open") === "1"; } catch (e) {}

function relTime(s) {
  const t = new Date(String(s).replace(" ", "T"));
  if (isNaN(t)) return "";
  const now = new Date(), sec = (now - t) / 1000;
  if (sec < 60) return "방금";
  if (sec < 3600) return Math.floor(sec / 60) + "분 전";
  const day = d => new Date(d.getFullYear(), d.getMonth(), d.getDate());
  const days = Math.round((day(now) - day(t)) / 86400000);
  if (days <= 0) return Math.floor(sec / 3600) + "시간 전";
  if (days === 1) return "어제";
  const p = n => String(n).padStart(2, "0");
  return t.getFullYear() + "-" + p(t.getMonth() + 1) + "-" + p(t.getDate());
}

function nowStr() {
  const d = new Date(), p = n => String(n).padStart(2, "0");
  return d.getFullYear() + "-" + p(d.getMonth() + 1) + "-" + p(d.getDate()) + " " +
         p(d.getHours()) + ":" + p(d.getMinutes()) + ":" + p(d.getSeconds());
}

function renderRecent() {
  const box = $("rvList");
  $("rvClear").hidden = !RECENT.length;
  if (!RECENT.length) {
    box.innerHTML = `<div class="rv-empty">아직 본 학교가 없습니다.<br>학교를 펼쳐 보면 여기에 남습니다.</div>`;
    return;
  }
  box.innerHTML = RECENT.map(x => {
    const off = !Number(x.active);
    return `<div class="rv-item${off ? " off" : ""}" data-id="${escA(x.school_id)}">
      <div class="rv-main">
        <div class="rv-name">${esc(x.name)}${x.ver ? `<span class="vtag">${esc(x.ver)}</span>` : ""}${off ? `<span class="rv-off">미사용</span>` : ""}</div>
        <div class="rv-time">${esc(relTime(x.last_viewed_at))}</div>
      </div>
      <button class="rv-x" type="button" title="기록 삭제" aria-label="기록 삭제">✕</button>
    </div>`;
  }).join("");
}

async function loadRecent() {
  try {
    const j = await (await fetch("access_api.php?recent=1", { cache: "no-store" })).json();
    RECENT = j && j.ok && Array.isArray(j.rows) ? j.rows : [];
  } catch (e) { RECENT = []; }
  renderRecent();
}

function recentTouch(r) {
  RECENT = RECENT.filter(x => x.school_id !== r.school_id);
  RECENT.unshift({
    school_id: r.school_id, name: r.name, ver: r.ver,
    active: isEnded(r) ? 0 : 1, last_viewed_at: nowStr(),
  });
  RECENT = RECENT.slice(0, 30);
  renderRecent();
}

function setRecentOpen(v) {
  rvOpen = v;
  document.body.classList.toggle("rv-open", v);
  $("rvHandle").setAttribute("aria-expanded", v ? "true" : "false");
  $("rvHandle").textContent = v ? "‹" : "›";
  try { localStorage.setItem("access_recent_open", v ? "1" : "0"); } catch (e) {}
}

async function openRecent(id) {
  if (window.matchMedia("(max-width:760px)").matches) setRecentOpen(false);
  let r = DATA.find(x => x.school_id === id);
  if (!r) {
    const off = $("showOff");
    if (!off.checked) { off.checked = true; await load(); }
    r = DATA.find(x => x.school_id === id);
  }
  if (!r) { toast("학교를 찾을 수 없습니다"); return; }
  openKey = rowKey(r);
  render();
  if (ROWEL.get(openKey).classList.contains("hid")) { clearFilters(); applyFilter(); }
  const el = ROWEL.get(openKey);
  if (el) el.scrollIntoView({ block: "center" });
  noticeSeen(openKey);
}

function clearFilters() {
  $("search").value = "";
  $("searchClear").hidden = true;
  fver = "all"; fos.os = "all"; fos.ops_os = "all";
  fvpn = "all"; fsso = "all";
  $("fvpn").value = "all"; $("fsso").value = "all";
  $("onlyMissing").checked = false;
  buildVers(); buildOsFilter();
}

function postViewClear(id) {
  const body = { action: "view_clear" };
  if (id) body.school_id = id;
  return fetch("access_api.php", {
    method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body),
  }).then(r => r.json()).catch(() => ({ ok: false }));
}

$("rvList").addEventListener("click", async e => {
  const item = e.target.closest(".rv-item");
  if (!item) return;
  const id = parseInt(item.dataset.id, 10);
  if (e.target.closest(".rv-x")) {
    const j = await postViewClear(id);
    if (!j.ok) { toast("지우지 못했습니다"); return; }
    RECENT = RECENT.filter(x => x.school_id !== id);
    renderRecent();
    return;
  }
  openRecent(id);
});
$("rvClear").addEventListener("click", async () => {
  if (!confirm("최근 본 학교 기록을 모두 지울까요?")) return;
  const j = await postViewClear(0);
  if (!j.ok) { toast("지우지 못했습니다"); return; }
  RECENT = [];
  renderRecent();
});
$("rvHandle").addEventListener("click", () => setRecentOpen(!rvOpen));
$("rvClose").addEventListener("click", () => setRecentOpen(false));
$("rvBack").addEventListener("click", () => setRecentOpen(false));

/* 알림이 연 학교(?school=N) — 펼쳐서 보여 준다 */
function openLinked() {
  const id = parseInt(new URLSearchParams(location.search).get("school") || "", 10);
  const r = id && DATA.find(x => x.school_id === id);
  if (!r) return;
  openKey = rowKey(r);
  render();
  const el = ROWEL.get(openKey);
  if (el) el.scrollIntoView({ block: "center" });
  noticeSeen(openKey);
}

/* ── 편집 ──────────────────────────────────────────────────── */
const MASTER = [
  ["name", "대학(기관)명 *", "input"],
  ["ver",  "버전",          "input"],
  ["dev",  "개발 URL",      "input"],
  ["ops",  "운영 URL",      "input"],
];
/* schools 에 저장되는 칸 — 상세에서 고치면 같은 학교의 모든 행에 반영한다(saveCell) */
const MASTER_KEYS = new Set([...MASTER.map(m => m[0]), ...ALLF.filter(f => f.master).map(f => f.key)]);

/* 추가 — 빈 행을 만들어 같은 폼을 띄운다. 저장하면 schools 에도 같이 들어간다. */
function openCreate() {
  const blank = { school_id: 0, access_id: 0, name: "", ver: "", dev: "", ops: "" };
  for (const f of ALLF) blank[f.key] = f.default || "";   // OS 처럼 기본값이 정해진 칸은 미리 채운다
  openForm(blank);
}

function openForm(r) {
  formRow = r;
  const isNew = !r.school_id;
  $("eTitle").textContent = isNew ? "대학 추가" : r.name + " — 접속 정보 수정";
  $("eHint").textContent = isNew
    ? "저장하면 학교 사이트 관리(schools)에도 같이 등록됩니다."
    : "";
  $("doSave").textContent = isNew ? "추가" : "저장";
  $("eGrid").innerHTML = [
    `<div class="esec">학교 정보 <span class="ehint">(학교 사이트 관리와 공유되는 값)</span></div>`,
    ...MASTER.map(([k, l, t]) => cellHtml(k, l, t, r[k])),
    // url 타입과 학교명은 위 '학교 정보'(schools)에서 이미 고치므로 폼에서는 건너뛴다.
    // 학교명 옆 '사용' 체크도 schools 값이라 상세 화면에서만 켜고 끈다.
    // 남는 칸이 없는 묶음은 제목도 그리지 않는다
    ...GROUPS.map(g => {
      const fs = g.fields.filter(f => f.type !== "url" && !f.master);
      return fs.length
        ? `<div class="esec">${esc(g.title)}</div>` + fs.map(f => cellHtml(f.key, f.label, f.type, r[f.key])).join("")
        : "";
    }),
  ].join("");
  openModal("mEdit");
  bindEyes();
  mountEditors(r);
  const first = $("eGrid").querySelector("input[data-k=name]");
  if (first) first.focus();
}

/* 칸 정의에 형식 안내(placeholder)가 있으면 속성으로 붙인다 — 예) 테스트 서버 정보 */
function placeholderOf(key) {
  const f = ALLF.find(x => x.key === key);
  return f && f.placeholder ? ` placeholder="${escA(f.placeholder)}"` : "";
}

/* 숫자 칸(운영 서버 대수)은 휴대폰에서 숫자 자판이 뜨게 한다 */
function numOf(key) {
  const f = ALLF.find(x => x.key === key);
  return f && f.num ? ' inputmode="numeric"' : "";
}

/* 칸 정의의 hint — 입력칸 아래에 늘 보이는 안내 문구 */
function hintOf(key) {
  const f = ALLF.find(x => x.key === key);
  return f && f.hint ? `<div class="fhint">${esc(f.hint)}</div>` : "";
}

/* 자동 완성 칸(SSO 제품)은 후보 목록(datalist)을 붙인다 */
function suggestOf(key) {
  const f = ALLF.find(x => x.key === key);
  return f && f.suggest ? ` list="dl-${escA(key)}"` : "";
}

function cellHtml(key, label, type, value) {
  // 서식 칸은 <label> 로 감싸지 않는다 — 라벨 클릭이 에디터 포커스를 가로챈다
  if (type === "rich" || RICH.has(key)) {
    return `<div class="ecell full">
      <span>${esc(label)}</span>
      <div class="ejholder" data-ej="${escA(key)}"></div>
    </div>`;
  }
  const v = esc(value || "");
  if (type === "pw" || PWCOLS.has(key)) {
    return `<label class="ecell">
      <span>${esc(label)}</span>
      <div class="pwbox">
        <input data-k="${escA(key)}" type="password" value="${escA(flatPw(value))}" autocomplete="new-password">
        <button type="button" class="eye" data-eye="${escA(key)}" title="표시/숨김">${EYE_OFF}</button>
      </div>
    </label>`;
  }
  return `<label class="ecell${type === "area" ? " full" : ""}">
    <span>${esc(label)}</span>
    ${type === "area" ? `<textarea data-k="${escA(key)}" rows="${(ALLF.find(x => x.key === key) || {}).rows || 3}"${placeholderOf(key)}>${v}</textarea>`
                      : `<input data-k="${escA(key)}" type="text" autocomplete="off"${numOf(key)}${suggestOf(key)}${placeholderOf(key)} value="${escA(value || "")}">`}
    ${hintOf(key)}
  </label>`;
}

const EYE_ON = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>`;
const EYE_OFF = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7c1.6 0 3 .4 4.3 1M22 12s-3.6 7-10 7c-1.6 0-3-.4-4.3-1"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/><path d="M3 3l18 18"/></svg>`;

/* 눈 아이콘 — 그 칸만 잠깐 연다. 모달을 닫으면 다시 가려진 상태로 돌아간다. */
function bindEyes() {
  $("eGrid").querySelectorAll(".eye[data-eye]").forEach(b => {
    b.addEventListener("click", e => {
      e.preventDefault();
      const el = $("eGrid").querySelector(`input[data-k="${b.dataset.eye}"]`);
      if (!el) return;
      const shown = el.type === "password";
      el.type = shown ? "text" : "password";
      b.innerHTML = shown ? EYE_ON : EYE_OFF;
      b.title = shown ? "숨기기" : "표시";
    });
  });
}

/* ── 글자 색 도구 ────────────────────────────────────────────
   editorjs-text-color-plugin 은 자기 팝업을 shadow DOM 으로 띄우는데, Editor.js 2.30 의
   인라인 툴바가 팝오버로 바뀌면서 그 안의 클릭을 팝오버가 먼저 가로챈다. 그래서 색이
   아예 안 찍힌다. 2.30 이 지원하는 MenuConfig(children + onActivate)로 직접 만들었다.
   저장 마크업은 그 플러그인과 같은 <font style="color:…"> 이라 기존 값과 호환된다. */
const EJ_COLORS = [
  ["빨강", "#E24A4A"], ["주황", "#E8890C"], ["초록", "#1B9E4B"],
  ["파랑", "#0C6FD1"], ["보라", "#7A3AA8"], ["먹색", "#1F2328"], ["회색", "#8B949E"],
];

/* 팝오버 항목을 누르는 사이에 선택 영역이 풀리는 경우가 있어, 에디터 안에서 잡힌
   마지막 범위를 따로 들고 있다가 색을 입힐 때 쓴다. */
let ejRange = null;
document.addEventListener("selectionchange", () => {
  const sel = window.getSelection();
  if (!sel || !sel.rangeCount || sel.isCollapsed) return;
  const n = sel.getRangeAt(0).commonAncestorContainer;
  const el = n.nodeType === 1 ? n : n.parentElement;
  if (el && el.closest && el.closest(".ejholder")) ejRange = sel.getRangeAt(0).cloneRange();
});

/* 글자를 선택하면 뜨는 인라인 툴바를 바깥 클릭으로 닫는다.
   Editor.js 는 document 의 selectionchange 를 보고 닫는데, 일반 input/textarea 를 누르면
   그 요소가 자기 선택을 따로 갖기 때문에 문서 선택이 에디터 안에 그대로 남는다. 그래서
   신호가 안 생기고 ESC 말고는 닫을 방법이 없었다.

   ※ 순서가 중요하다. InlineToolbar.close() 안에
        this.opened && (this.opened = false, isAtEditor || this.selection.restore(), …)
     가 있어서, 선택을 먼저 비우면 isAtEditor 가 false 가 되어 close() 가 선택을 도로
     복원해 버린다(그래서 툴바가 다시 열린다). 선택이 아직 에디터 안일 때 닫고, 그 다음에
     비운다. */
const EJ_APIS = new Set();   // 각 에디터의 api — 툴 생성자에서 모은다

function ejCloseToolbars() {
  EJ_APIS.forEach(api => {
    try { api.inlineToolbar.close(); } catch (err) { EJ_APIS.delete(api); }
  });
}

document.addEventListener("mousedown", e => {
  const t = e.target;
  if (!t || !t.closest) return;
  // 툴바·팝오버 자체를 누른 것(굵게, 색 목록 열기 등)은 그대로 둔다
  if (t.closest(".ce-inline-toolbar, .ce-popover, .ce-toolbar")) return;

  // 같은 에디터 안을 눌러도 닫아야 한다. Editor.js 의 selectionChanged 는 선택이 자기
  // 에디터 안에 있으면 close() 가 아니라 tryToShow() 로 가기 때문에, 글자를 선택해 둔 채
  // 같은 칸의 다른 곳을 눌러도 툴바가 그대로 남는다.
  // 드래그로 새로 선택하는 경우에도 문제없다 — 누를 때 닫히고, 놓을 때 새로 열린다.
  ejCloseToolbars();

  // 에디터 바깥을 눌렀다면 문서 선택도 비운다. input/textarea 는 자기 선택을 따로 갖기
  // 때문에 문서 선택이 에디터에 남아 있고, 그러면 Editor.js 가 곧바로 다시 열어 버린다.
  if (t.closest(".ejholder")) return;
  const sel = window.getSelection();
  if (!sel || !sel.rangeCount) return;
  let n = sel.anchorNode;
  n = (n && n.nodeType === 1) ? n : (n && n.parentElement);
  if (n && n.closest && n.closest(".ejholder")) sel.removeAllRanges();
}, true);

const ICON_COLOR = `<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 16 12 4l6 12"/><path d="M8.5 12h7"/><path d="M4 20h16"/></svg>`;

class ColorTool {
  static get isInline() { return true; }
  static get title() { return "글자 색"; }
  // Editor.js 가 저장할 때 남길 태그. 플러그인과 같은 규칙(style 유지).
  static get sanitize() { return { font: { style: true } }; }

  constructor({ api }) { this.api = api; EJ_APIS.add(api); }

  render() {
    return {
      icon: ICON_COLOR,
      title: "글자 색",
      children: {
        searchable: false,
        // 자식 팝오버가 열리면 글자 선택이 풀린다. Editor.js 내장 'Convert to' 도 같은
        // 이유로 열 때 저장하고 닫을 때 되돌린다 — 그 방식을 그대로 따른다.
        onOpen: () => { try { this.api.selection.save(); } catch (e) {} },
        items: [
          ...EJ_COLORS.map(([name, hex]) => ({
            icon: `<span class="ejswatch" style="background:${hex}"></span>`,
            title: name,
            closeOnActivate: true,
            onActivate: () => this.apply(hex),
          })),
          { icon: "✕", title: "색 지우기", closeOnActivate: true, onActivate: () => this.clear() },
        ],
      },
    };
  }

  /* 메뉴를 여는 사이 풀린 선택을 되돌린다. Editor.js 가 저장해 둔 범위를 먼저 쓰고,
     그게 안 되면 우리가 들고 있던 마지막 범위로 되살린다. */
  restoreSelection() {
    try { this.api.selection.restore(); } catch (e) {}
    const sel = window.getSelection();
    if (sel && sel.rangeCount && !sel.isCollapsed) return sel.getRangeAt(0);
    if (ejRange) {
      sel.removeAllRanges();
      sel.addRange(ejRange);
      return ejRange;
    }
    return null;
  }

  /* MenuConfig 로 동작하므로 surround 는 쓰이지 않지만, 인라인 툴 규약상 있어야 한다 */
  surround() {}
  checkState() { return !!this.api.selection.findParentTag("FONT"); }

  apply(hex) {
    const range = this.restoreSelection();
    if (!range || range.collapsed) return;
    const cur = this.api.selection.findParentTag("FONT");
    if (cur) { cur.style.color = hex; this.dropSelection(cur); return; }   // 색만 교체
    const font = document.createElement("font");
    font.style.color = hex;
    try {
      font.appendChild(range.extractContents());
      range.insertNode(font);
    } catch (e) { return; }                       // 여러 블록에 걸친 선택 등
    this.dropSelection(font);
  }

  clear() {
    this.restoreSelection();
    const font = this.api.selection.findParentTag("FONT");
    if (!font || !font.parentNode) return;
    const parent = font.parentNode;
    const last = font.lastChild;
    while (font.firstChild) parent.insertBefore(font.firstChild, font);
    parent.removeChild(font);
    parent.normalize();
    this.dropSelection(last);
  }

  /* 작업이 끝나면 선택을 풀고 커서만 그 뒤에 둔다.
     선택을 남겨 두면 인라인 툴바가 계속 떠 있고, 저장해 둔 범위(onOpen 의 save)가 다시
     복원되면서 다른 곳을 선택할 수 없게 된다. 저장 범위도 커서 위치로 덮어써 둔다. */
  dropSelection(node) {
    ejRange = null;
    const sel = window.getSelection();
    if (!sel) return;
    try {
      const r = document.createRange();
      if (node && node.parentNode) r.setStartAfter(node); else r.setStart(sel.anchorNode, sel.anchorOffset);
      r.collapse(true);
      sel.removeAllRanges();
      sel.addRange(r);
    } catch (e) {
      sel.removeAllRanges();
    }
    try { this.api.selection.save(); } catch (e) {}
  }
}

/* ── Editor.js 인스턴스 관리 ──────────────────────────────── */
let EDITORS = {};

/* 평문 → Editor.js 블록. 엑셀에서 온 값은 전부 평문이라 첫 편집 때 이 경로를 탄다. */
function textToDoc(t) {
  const lines = (t || "").split("\n").map(l => l.trim());
  const blocks = lines.filter(Boolean).map(l => ({ type: "paragraph", data: { text: esc(l) } }));
  return { blocks };
}

/* 모달(대학 추가)과 상세 패널이 같은 도구 구성을 쓴다 */
function ejTools() {
  return {
    list: { class: window.List, inlineToolbar: true },
    Color: { class: ColorTool },
    strikethrough: { class: window.Strikethrough },
  };
}

function mountEditors(r) {
  if (typeof EditorJS === "undefined") return;   // CDN 을 못 불러온 환경
  const tools = ejTools();
  $("eGrid").querySelectorAll(".ejholder").forEach(el => {
    const k = el.dataset.ej;
    EDITORS["m:" + k] = new EditorJS({
      holder: el,
      minHeight: 24,
      placeholder: "",
      data: ejParse(r[k]) || textToDoc(r[k]),
      tools,
      inlineToolbar: ["bold", "Color", "strikethrough"],
    });
  });
}

/* 접두사로 범위를 정해 정리한다 — "m:" 모달, "d:" 상세 패널 */
function destroyEditors(prefix) {
  Object.keys(EDITORS).forEach(k => {
    if (prefix && k.indexOf(prefix) !== 0) return;
    try { EDITORS[k].destroy(); } catch (e) {}
    delete EDITORS[k];
  });
  if (!Object.keys(EDITORS).length) EJ_APIS.clear();   // 남은 에디터가 없으면 api 도 비운다
}

/* 각 에디터의 현재 내용을 저장용 문자열로. 빈 내용은 "" 로 둬서 '값 없음' 판정이 유지된다. */
async function collectEditors(body) {
  for (const key of Object.keys(EDITORS)) {
    if (key.indexOf("m:") !== 0) continue;       // 모달 것만
    const k = key.slice(2);
    let out = null;
    try { out = await EDITORS[key].save(); } catch (e) { out = null; }
    const blocks = (out && out.blocks) ? out.blocks.filter(b => {
      const d = b.data || {};
      return (d.text && stripTags(d.text).trim()) || (d.items && d.items.length);
    }) : [];
    body[k] = blocks.length ? JSON.stringify({ blocks }) : "";
  }
}

async function save() {
  if (!formRow) return;
  const isNew = !formRow.school_id;
  const body = isNew
    ? { action: "create" }
    : { action: "save", school_id: formRow.school_id, access_id: formRow.access_id };
  $("eGrid").querySelectorAll("[data-k]").forEach(el => { body[el.dataset.k] = el.value; });
  // 비밀번호 칸은 원본이 여러 줄일 수 있는데 input 에는 한 줄로 펴서 담았다.
  // 사용자가 그대로 뒀으면(펴 놓은 값과 같으면) 원본을 되돌려 나머지 줄을 잃지 않는다.
  PWCOLS.forEach(k => {
    if (body[k] === flatPw(formRow[k])) body[k] = formRow[k] || "";
  });
  if (!(body.name || "").trim()) { toast("대학(기관)명을 입력하세요."); return; }
  $("doSave").disabled = true;
  await collectEditors(body);
  try {
    const j = await (await fetch("access_api.php", {
      method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body),
    })).json();
    if (!j.ok) throw new Error(j.error || "실패");
    closeModal();
    if (isNew) {
      // 추가한 행을 바로 펼쳐서 무엇이 들어갔는지 확인할 수 있게 한다
      openKey = "a" + j.access_id;
      fver = "all"; fvpn = "all"; fsso = "all";
      $("search").value = "";
    }
    await load();
    toast(isNew ? "추가했습니다" : "저장했습니다");
  } catch (e) { toast((isNew ? "추가" : "저장") + " 실패: " + e.message); }
  finally { $("doSave").disabled = false; }
}

async function delAccess(key) {
  const r = DATA.find(x => rowKey(x) === key);
  if (!r || !r.access_id) return;
  if (!confirm(`'${r.name}' 의 접속 정보를 지울까요?\n(학교 자체는 학교 사이트 관리에 그대로 남습니다)`)) return;
  try {
    const j = await (await fetch("access_api.php", {
      method: "POST", headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ action: "delete", access_id: r.access_id }),
    })).json();
    if (!j.ok) throw new Error(j.error || "실패");
    await load();
    toast("삭제했습니다");
  } catch (e) { toast("삭제 실패: " + e.message); }
}

/* ── 엑셀 가져오기 ─────────────────────────────────────────── */
async function doImport() {
  const f = $("fXlsx").files[0];
  if (!f) { toast("엑셀 파일을 선택하세요."); return; }
  const fd = new FormData();
  fd.append("xlsx", f);
  if ($("fForce").checked) fd.append("force", "1");
  $("doImport").disabled = true;
  try {
    const j = await (await fetch("access_import.php", { method: "POST", body: fd })).json();
    if (!j.ok) throw new Error(j.error || "실패");
    closeModal();
    await load();
    toast(`${j.total}건 가져왔습니다` + (j.new_schools ? ` (학교 ${j.new_schools}개 신규)` : ""));
  } catch (e) { toast("가져오기 실패: " + e.message); }
  finally { $("doImport").disabled = false; }
}

/* ── 모달 ──────────────────────────────────────────────────── */
function openModal(id) { $(id).hidden = false; }
function closeModal() {
  destroyEditors("m:");      // 상세 패널 에디터는 건드리지 않는다
  document.querySelectorAll(".modal").forEach(m => m.hidden = true);
}
document.querySelectorAll(".modal").forEach(m => {
  m.addEventListener("mousedown", e => { if (e.target === m) closeModal(); });
  m.addEventListener("click", e => { if (e.target.hasAttribute("data-close")) closeModal(); });
});
document.addEventListener("keydown", e => {
  if (e.key !== "Escape") return;
  // 모달이 떠 있을 때만 닫는다. 아니면 Editor.js 가 알아서 자기 툴바를 닫게 둔다.
  const opened = Array.prototype.some.call(document.querySelectorAll(".modal"), m => !m.hidden);
  if (opened) closeModal();
});

function setView(v) {
  view = v;
  $("viewtog").querySelectorAll("button").forEach(b => b.classList.toggle("on", b.dataset.view === v));
  try { localStorage.setItem("access_view", v); } catch (e) {}
  render();
}
$("viewtog").querySelectorAll("button").forEach(b => {
  b.addEventListener("click", () => setView(b.dataset.view));
  b.classList.toggle("on", b.dataset.view === view);
});

$("btnNew").addEventListener("click", openCreate);
$("btnImport").addEventListener("click", () => openModal("mImport"));
$("doImport").addEventListener("click", doImport);
$("doSave").addEventListener("click", save);
/* 검색은 DOM 을 다시 만들지 않으므로 미룰 것도 없다 — 바로 반영한다 */
$("search").addEventListener("input", () => {
  $("searchClear").hidden = !$("search").value;
  applyFilter();
});
$("searchClear").addEventListener("click", () => {
  $("search").value = "";
  $("searchClear").hidden = true;
  applyFilter();
  $("search").focus();
});
// 들어오자마자 바로 학교명을 칠 수 있게
$("search").focus();
$("fvpn").addEventListener("change", () => { fvpn = $("fvpn").value; applyFilter(); });
$("fsso").addEventListener("change", () => { fsso = $("fsso").value; applyFilter(); });
$("onlyMissing").addEventListener("change", applyFilter);
$("showOff").addEventListener("change", load);

/* 좁은 화면에서는 본문을 가리므로 저장된 열림 상태로 시작하지 않는다 */
setRecentOpen(rvOpen && !window.matchMedia("(max-width:760px)").matches);
const placeRecent = () => document.body.style.setProperty("--rv-top", document.querySelector(".topbar").offsetHeight + "px");
placeRecent();
window.addEventListener("resize", placeRecent);
loadRecent();
load().then(openLinked);
</script>
</body>
</html>
