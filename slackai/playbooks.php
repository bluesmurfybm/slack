<?php
/**
 * 티켓 AI 처리 지침 관리. 로그인 필요. 목록·저장·삭제는 api.php 가 한다(?r=playbooks, playbook/save, playbook/delete).
 */
$__bwBase = '../slack/';   // 공통 상단바(slack/header.php)가 포털 루트를 찾는 접두사
$__bwCurrent = 'slackai';
require_once __DIR__ . '/../slack/auth.php';
require_once __DIR__ . '/enabled.php';
require_once __DIR__ . '/lib/nav.php';
require_login();
session_release();
if (!slackai_enabled()) { http_response_code(404); exit('없는 화면입니다'); }
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>처리 지침 — Coursemos AI-WorkHub (Beta)</title>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/slackai.svg">
<?= slackai_head_css('admin.css') ?>
</head>
<body class="sa-body">
<?php include __DIR__ . '/../slack/header.php'; ?>
<?= slackai_nav('playbooks') ?>
<div class="wrap">
  <header class="pagehead">
    <div>
      <h1>처리 지침</h1>
      <p>자주 들어오는 문의의 처리 방식을 미리 정해 둔 것입니다. AI 가 새 문의를 분석할 때 맞는 처리 지침을 고르고 인자를 뽑습니다.</p>
    </div>
  </header>

  <section class="panel">
    <header class="panel-h"><h2>종류</h2><span class="note">이 지침이 무엇을 하는가</span></header>
    <div class="panel-b">
      <div class="kinds">
        <div><b>정해진 안내</b><span>자주 오는 문의에 정해 둔 답변입니다. 답변 틀에 문의에서 뽑은 값을 넣어 답변을 만듭니다.</span></div>
        <div><b>스크립트 (서버 조치)</b><span>등록한 스크립트나 내장 조치를 그 대학 서버에서 실행합니다. 먼저 미리 보기로 바뀔 내용을 확인하고, 실행한 뒤 결과를 넣어 답변합니다.</span></div>
        <div><b>수정 지침 (코드 수정)</b><span>처리 기록 주제에 이어 두면, 같은 건의 패치를 문의한 대학 소스에 맞춰 옮겨 고칠 내용을 만들고 그 대학 저장소에 커밋해 운영 서버에 올립니다.</span></div>
      </div>
    </div>
  </section>

  <section class="panel">
    <header class="panel-h"><h2>실행 방식</h2><span class="note">지침마다 하나를 고릅니다</span></header>
    <div class="panel-b">
      <div class="kinds">
        <div><b>미사용</b><span>쓰지 않습니다. AI 가 등록한 초안은 이 상태로 들어오고, 내용을 확인한 뒤 바꿉니다.</span></div>
        <div><b>테스트 (슬랙 채널에 보고)</b><span>실제로는 하지 않고 "했을 일" 만 남깁니다 — 달았을 답변, 조치 미리 보기, 패치가 들어가는지 시험 실행한 결과. 요약은 슬랙 시험 채널에, 전체 내용은 <a href="results.php">처리 결과</a> 화면에 있습니다.</span></div>
        <div><b>자동화</b><span>조건이 맞으면 사람 확인 없이 실제로 합니다 — 답변을 달고, 조치를 실행하고, 커밋·운영 배포합니다. 결과도 처리 결과 화면에 남습니다.</span></div>
      </div>
    </div>
  </section>

  <section class="panel">
    <header class="panel-h">
      <h2>등록된 처리 지침</h2>
      <div class="side">
        <span class="note">틀에서 시작</span>
        <button type="button" class="preset sm" data-preset="cron">크론 되살리기</button>
        <button type="button" class="preset sm" data-preset="script">서버 스크립트 실행</button>
        <button type="button" class="preset sm" data-preset="reply">정해진 안내</button>
        <button type="button" class="primary" id="new">새 처리 지침</button>
      </div>
    </header>
    <div class="panel-b flush"><div class="tablewrap">
      <table class="t" id="list">
        <thead><tr><th>이름</th><th>종류</th><th>실행 방식</th><th>고친 사람</th></tr></thead>
        <tbody><tr><td colspan="4" class="note">불러오는 중…</td></tr></tbody>
      </table>
    </div></div>
  </section>

  <!-- 추가·수정: 목록 위에 창으로 뜬다(목록이 길어져도 스크롤하지 않는다) -->
  <dialog class="dlg" id="editor" aria-labelledby="edTitle">
    <header class="dlg-h">
      <div class="grow"><h2 id="edTitle">새 처리 지침</h2></div>
      <button type="button" class="sm" id="cancelTop">닫기</button>
    </header>
    <div class="dlg-b">
      <div class="form">
        <label for="kind">종류</label>
        <select id="kind">
          <option value="reply">정해진 안내 — 답변만으로 끝나는 문의</option>
          <option value="action">스크립트 — 등록된 스크립트를 실행해야 하는 문의</option>
          <option value="fix">수정 지침 — 소스를 고쳐야 하는 문의</option>
        </select>

        <label for="name">이름</label>
        <input type="text" id="name" maxlength="120" placeholder="예: 대용량 과제 제출 링크 생성">

        <label for="hint">어떤 문의에 쓰는지</label>
        <textarea id="hint" rows="3" maxlength="2000" placeholder="AI 가 읽고 이 처리 지침을 고릅니다. 맞는 문의와 맞지 않는 문의를 구체적으로 적습니다."></textarea>

        <label data-for="reply action">인자</label>
        <div data-for="reply action">
          <div class="args" id="args"></div>
          <div class="bar argbar"><button type="button" class="sm" id="addArg">인자 추가</button>
            <span class="note">이름(영문 소문자) · 값이 맞아야 하는 정규식(전체 일치) · 설명. AI 가 문의에서 값을 뽑고, 정규식에 맞지 않으면 쓰지 않습니다.</span></div>
        </div>

        <label for="script" data-for="action">스크립트 경로</label>
        <div data-for="action">
          <input type="text" id="script" maxlength="300" placeholder="예: local/ubion/cli/make_upload_link.php">
          <div class="note">경로만 적습니다(공백·기호 불가). 무들 폴더 기준 상대 경로이고, 인자는 <code>--이름='값'</code> 으로 뒤에 붙습니다.
            내장 조치는 <code>builtin:cronfix</code>(운영 1번 서버 root crontab 의 주석 처리된 무들 크론 줄 되살리기),
            <code>builtin:coursesetting</code>(학기세팅: 예시 강좌의 이수/진도 설정·주차 영역명·출석 인정기간을 그 학기 강좌에 넣기.
            인자는 <code>example</code>·<code>host</code>·<code>numsections</code>(0 이면 주차 수 그대로).
            티켓에 적힌 값을 <code>year</code>·<code>term</code>(10·11·20·21)·<code>progress</code>·<code>online</code>·<code>late</code>·<code>offline</code>(y·n) 인자로 받으면
            예시 강좌의 값과 견주어, 다르면 확인 필요로 남기고 자동으로 실행하지 않습니다(적혀 있지 않으면 0 · x).
            <code>exclude</code>(빼는 강좌 ID, 쉼표. 없으면 0)·<code>scope</code>(all 학기 전체 / type 예시 강좌와 같은 강좌 타입만)로 대상을 좁히면 사람이 대상을 확인해야 실행됩니다).
           
            실행은 <code>slackai_action_mode</code> 설정과 워커의 <code>SLACKAI_ACTION_ALLOW</code> 가 모두 허용해야 됩니다.</div>
        </div>

        <label for="topic" data-for="action fix">처리 기록 주제</label>
        <div data-for="action fix">
          <select id="topic"></select>
          <div class="note" data-for="action">새 티켓이 이 주제의 "서버 조치" 처리 기록과 같은 건으로 대조되면 이 지침이 그 티켓에 붙고, 인자를 문의에서 뽑아 미리 보기가 걸립니다.
            사람 없이 실행되려면 그 주제가 처리 기록 화면에서 "자동화하기로 함" 으로 판정돼 있고, 이 지침이 자동화로 설정돼 있고 실행 설정이 켜져 있어야 합니다.</div>
          <div class="note" data-for="fix">새 티켓이 이 주제의 소스·문구 수정 처리 기록과 같은 건으로 대조되면, 그 기록의 패치를 문의한 대학의 소스에 맞춰 옮겨 <b>바뀔 내용(diff)</b>을 만듭니다
            (무들 버전이 같은 기록의 패치를 먼저 씁니다). 아래 수정 지침과 자동화 문서가 옮길 때의 절차가 됩니다 — 대상 확인 조건과 소스 형태별 차이를 적어 두세요.
            그 뒤는 아래 <b>실행 방식</b>대로 합니다 — 테스트면 패치가 들어가는지만 확인해 슬랙 시험 채널에 알리고, 자동화면 커밋하고 운영 서버에 올립니다(svn · git 대학 모두).
            커밋·배포에는 <code>slackai_commit_enabled</code> · <code>slackai_deploy_enabled</code> 와 작업기의 <code>SLACKAI_SHIP_ALLOW</code> 도 필요합니다. <code>slackai_fix_enabled</code> 와 작업기의 <code>SLACKAI_PORT_ALLOW</code> 가 켜져 있어야 합니다.</div>
        </div>

        <label for="tpl" data-for="reply action">답변 틀</label>
        <div data-for="reply action">
          <textarea id="tpl" rows="6" maxlength="3000" placeholder="안녕하세요. {course} 강좌의 …"></textarea>
          <div class="note"><code>{인자이름}</code> 자리에 값이 들어갑니다. 스크립트 결과가 들어갈 자리는 <code>{result}</code> 로 남깁니다(이 경우 자동 답변은 하지 않습니다).<br>정해진 안내에 <code>{result}</code> 와 자동화 문서(md)가 함께 있으면 <b>지침 문서대로 실행</b>합니다 — 문서의 순서대로 대학 서버에서 처리한 뒤 답변합니다(조치 지침과 같은 설정을 씁니다: <code>slackai_action_mode</code> 와 워커의 <code>SLACKAI_ACTION_ALLOW</code>. 테스트로 두면 서버를 조회만 합니다).</div>
        </div>

        <label for="guide" data-for="fix">수정 지침</label>
        <textarea id="guide" rows="6" maxlength="4000" data-for="fix" placeholder="대상 파일, 바꿀 방식, 적용 범위(그 대학만/전체), 주의할 점"></textarea>

        <label for="doc">자동화 문서(md)</label>
        <div>
          <div class="bar docbar">
            <button type="button" class="sm" id="docUp">md 파일 올리기</button>
            <input type="file" id="docFile" accept=".md,.markdown,.txt,text/markdown,text/plain" hidden>
            <button type="button" class="sm" id="docDown">md 내려받기</button>
            <button type="button" class="sm" id="docPrev">원문 보기</button>
            <span class="note" id="docInfo"></span>
          </div>
          <textarea id="doc" class="mono" rows="10" placeholder="이 문의를 자동으로 처리하는 방법을 md 로 적거나, 파일을 올리거나 여기에 끌어다 놓습니다.&#10;예) 확인할 것, 처리 순서, 실행할 명령·조회, 답변에 넣을 내용, 하면 안 되는 것"></textarea>
          <pre id="docView" class="mono" hidden></pre>
          <div class="note">처리 지침마다 하나씩 붙입니다. AI 가 이 지침에 맞는 문의를 분석할 때 앞부분(약 4,000자)을 읽고, 티켓 화면에서 전체를 펼쳐 볼 수 있습니다.
            접속 정보·비밀번호·개인정보는 적지 않습니다.</div>
        </div>

        <label>실행 방식</label>
        <div>
          <div class="checks" role="radiogroup" aria-label="실행 방식">
            <label><input type="radio" name="pbmode" id="modeOff" value="off">미사용</label>
            <label><input type="radio" name="pbmode" id="modeTest" value="test" checked>테스트 (슬랙 채널에 보고)</label>
            <label><input type="radio" name="pbmode" id="modeAuto" value="auto">자동화</label>
          </div>
          <div class="note" id="autoNote"></div>
        </div>
      </div>
    </div>
    <footer class="dlg-f">
      <button type="button" class="primary" id="save">저장</button>
      <button type="button" id="cancel">닫기</button>
      <span class="msg grow" id="msg"></span>
      <button type="button" class="danger" id="del" hidden>삭제</button>
    </footer>
  </dialog>
</div>

<script>
(function () {
  const API = "api.php";
  const KIND = { reply: "정해진 안내", action: "스크립트", fix: "수정 지침" };
  const $ = id => document.getElementById(id);
  let data = { playbooks: [], topics: [] };
  let editing = null;   // 고치는 처리 지침의 id. 새로 만들 때는 0, 닫혀 있으면 null
  let saved = "";       // 창을 열었을 때(또는 저장한 직후)의 입력 값. 닫을 때 고친 것이 있는지 본다

  function h(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  }

  function call(route, body) {
    const opt = body ? { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) } : {};
    return fetch(API + "?r=" + route, Object.assign({ credentials: "same-origin", cache: "no-store" }, opt))
      .then(r => r.json().then(d => r.ok ? d : Promise.reject(new Error(d.detail || "요청 실패"))));
  }

  function renderList() {
    const rows = data.playbooks.map(p => {
      return `<tr class="pick${editing === p.id ? " on" : ""}" data-id="${p.id}">
        <td class="main"><b>${h(p.name)}</b><div class="sub">${h(String(p.match_hint).slice(0, 90))}</div></td>
        <td class="nw">${h(KIND[p.kind] || p.kind)}</td>
        <td><div class="chips">${!p.enabled ? '<span class="chip" title="쓰지 않습니다">미사용</span>' : p.auto ? '<span class="chip ready" title="조건이 맞으면 사람 확인 없이 실제로 처리합니다">자동화</span>' : '<span class="chip on" title="실제로는 하지 않고 결과를 슬랙 시험 채널에 알립니다">테스트</span>'}${p.source === "ai" && !p.enabled ? '<span class="chip ready" title="AI 가 처리 기록을 바탕으로 등록한 초안입니다. 내용을 확인하고 테스트나 자동화로 바꿔야 쓰입니다">AI 등록 · 확인 필요</span>' : ""}${p.doc_md ? '<span class="chip" title="자동화 문서(md)가 붙어 있음">md</span>' : ""}${p.topic_key ? `<span class="chip" title="처리 기록 주제 ${h(p.topic_key)} 에 이어져 있음">주제 연결</span>` : ""}</div></td>
        <td class="nw"><span title="${h(p.updated_by || "")}">${h(p.updated_name || String(p.updated_by || "").split("@")[0])}</span><div class="sub">${h(String(p.updated_at || "").slice(0, 16))}</div></td>
      </tr>`;
    }).join("");
    $("list").querySelector("tbody").innerHTML = rows || '<tr><td colspan="4" class="note">아직 없습니다. [새 처리 지침] 으로 만듭니다.</td></tr>';
    $("list").querySelectorAll("tr.pick").forEach(tr => tr.addEventListener("click", () => open(Number(tr.dataset.id))));
  }

  function argRow(a) {
    const div = document.createElement("div");
    div.className = "arg";
    div.innerHTML = `<input type="text" class="n" maxlength="30" placeholder="이름 (예: course)" value="${h(a.name || "")}">
      <input type="text" class="r" maxlength="200" placeholder="정규식 (예: \\d{1,8})" value="${h(a.regex || "")}">
      <input type="text" class="desc" maxlength="200" placeholder="설명 (예: 강좌 번호. 주소의 id= 값)" value="${h(a.desc || "")}">
      <button type="button" title="이 인자 빼기" aria-label="이 인자 빼기">×</button>`;
    div.querySelector("button").addEventListener("click", () => div.remove());
    $("args").appendChild(div);
  }

  // 주제 목록: 조치 지침은 서버 조치로, 수정 지침은 소스·문구 수정으로 처리한 기록이 있는 주제. 이미 이어 둔 주제가 목록에 없어도(기록이 지워진 경우) 그대로 보인다
  let topicKey = "";
  function fillTopics(kind) {
    const want = kind === "fix" ? ["code_common", "code_school", "text"] : ["server"];
    const ts = (data.topics || []).filter(t => want.includes(t.handling) || t.key === topicKey);
    if (topicKey && !ts.some(t => t.key === topicKey)) ts.unshift({ key: topicKey, label: topicKey, decision: "", tickets: 0 });
    $("topic").innerHTML = '<option value="">잇지 않음</option>' + ts.map(t => `<option value="${h(t.key)}"${t.key === topicKey ? " selected" : ""}>${h(t.label && t.label !== t.key ? t.label + " · " + t.key : t.key)} (${t.tickets}건${t.decision === "adopted" || t.decision === "done" ? " · 자동화하기로 함" : ""})</option>`).join("");
  }

  function showKind() {
    const kind = $("kind").value;
    fillTopics(kind);
    document.querySelectorAll("#editor [data-for]").forEach(el => { el.hidden = !el.dataset.for.split(" ").includes(kind); });
    $("autoNote").textContent = "미사용: 쓰지 않습니다. 테스트: 실제로는 하지 않고, 했을 내용을 슬랙 시험 채널에 알립니다 — "
        + (kind === "fix" ? "고칠 내용을 만들어 지금 소스에 들어가는지만 확인합니다(저장소와 운영 서버는 건드리지 않습니다). "
            + "자동화: 문법 검사를 통과하고 타 업체 플러그인을 건드리지 않으면 사람 확인 없이 그 대학 저장소에 커밋하고 운영 서버에 올립니다. 조건을 못 채우면 티켓 화면에서 [승인] 할 때 합니다. "
            + "실패하거나 배포할 파일 목록이 다르면 티켓 화면에 내용을 남기고, 자동으로 실행한 것이면 그 주제의 자동 처리를 끕니다."
          : kind === "action" ? "미리 보기까지만 하고 결과를 알립니다. 자동화: 미리 보기에 문제가 없으면 사람 확인 없이 실행하고 답변을 답니다(주제의 판정과 실행 설정도 켜져 있어야 합니다)."
          : "답변 초안만 만들고 그 답변을 알립니다. 자동화: 조건이 맞으면 봇이 스스로 답변을 답니다.");
  }

  // 자주 쓰는 처리 방법의 틀. 눌러서 채운 뒤 고쳐 저장한다
  const PRESETS = {
    cron: { kind: "action", name: "크론 되살리기", script: "builtin:cronfix", enabled: 1, auto: 0, args: [],
            match_hint: "크론(cron)이 돌지 않는다, 학사 연동·자동 처리(예약 작업)가 멈췄다는 문의. 특정 기능의 오류가 아니라 크론 자체가 실행되지 않는 경우",
            reply_tpl: "안녕하세요. 문의 주신 크론 건 확인했습니다.\n\n{result}\n\n확인 부탁드립니다." },
    script: { kind: "action", name: "", script: "", enabled: 1, auto: 0, match_hint: "",
              args: [{ name: "course", regex: "\\d{1,8}", desc: "강좌 번호" }],
              reply_tpl: "안녕하세요. 요청하신 작업을 처리했습니다.\n\n{result}" },
    reply: { kind: "reply", name: "", enabled: 1, auto: 0, args: [], match_hint: "", reply_tpl: "안녕하세요. " },
  };

  function open(id, preset) {
    const p = preset || data.playbooks.find(x => x.id === id) || { kind: "reply", enabled: 1, auto: 0, args: [] };
    editing = id || 0;
    $("edTitle").textContent = id ? "처리 지침 고치기" : "새 처리 지침";
    $("kind").value = p.kind;
    $("name").value = p.name || "";
    $("hint").value = p.match_hint || "";
    $("script").value = p.script || "";
    topicKey = p.topic_key || "";
    $("tpl").value = p.reply_tpl || "";
    $("guide").value = p.guide || "";
    $("doc").value = p.doc_md || ""; $("docView").hidden = true; docInfo();
    $(!p.enabled ? "modeOff" : p.auto ? "modeAuto" : "modeTest").checked = true;
    $("args").innerHTML = "";
    (p.args || []).forEach(argRow);
    $("del").hidden = !id;
    $("msg").textContent = ""; $("msg").className = "msg grow";
    showKind();
    renderList();
    const dlg = $("editor");
    if (!dlg.open) { dlg.showModal(); dlg.querySelector(".dlg-b").scrollTop = 0; $("name").focus(); }
    saved = JSON.stringify(formBody());
  }

  // 닫기: 고친 것이 저장되지 않았으면 먼저 묻는다. 창 바깥을 눌러서는 닫히지 않는다(적던 글을 잃지 않게)
  function close(force) {
    if (force !== true && editing !== null && JSON.stringify(formBody()) !== saved && !confirm("저장하지 않은 내용이 있습니다. 닫을까요?")) return;
    editing = null;
    if ($("editor").open) $("editor").close();
    renderList();
  }

  function formBody() {
    const kind = $("kind").value;
    const args = kind === "fix" ? [] : Array.from($("args").children).map(d => ({
      name: d.querySelector(".n").value.trim(), regex: d.querySelector(".r").value.trim(), desc: d.querySelector(".desc").value.trim(),
    })).filter(a => a.name || a.regex);
    return {
      id: editing || 0, kind, name: $("name").value, match_hint: $("hint").value, args,
      reply_tpl: kind === "fix" ? "" : $("tpl").value, script: kind === "action" ? $("script").value.trim() : "", topic_key: kind === "action" || kind === "fix" ? $("topic").value : "",
      guide: kind === "fix" ? $("guide").value : "", doc_md: $("doc").value, enabled: $("modeOff").checked ? 0 : 1, auto: $("modeAuto").checked ? 1 : 0,
    };
  }

  function fail(e) {
    $("msg").textContent = e.message;
    $("msg").className = "msg grow err";
  }

  // ── 자동화 문서(md): 처리 지침마다 하나. 그 문의를 어떻게 자동으로 처리하는지 적은 글을 올리거나 직접 적는다
  function docInfo() {
    const n = $("doc").value.length;
    $("docInfo").textContent = n ? `${n.toLocaleString()}자` : "아직 없음";
    $("docDown").disabled = !n; $("docPrev").disabled = !n;
    if (!n) $("docView").hidden = true;
  }
  function docLoad(file) {
    if (!file) return;
    if (file.size > 100000) { alert("파일이 너무 큽니다(100KB 이하)."); return; }
    if ($("doc").value.trim() && !confirm("지금 적힌 문서를 올린 파일로 바꿀까요?")) return;
    file.text().then(t => { $("doc").value = t.replace(/^\uFEFF/, ""); docInfo(); $("msg").textContent = `"${file.name}" 을 읽었습니다. [저장] 을 눌러야 등록됩니다.`; $("msg").className = "msg grow"; });
  }
  $("docUp").addEventListener("click", () => $("docFile").click());
  $("docFile").addEventListener("change", () => { docLoad($("docFile").files[0]); $("docFile").value = ""; });
  $("doc").addEventListener("input", docInfo);
  $("doc").addEventListener("dragover", e => e.preventDefault());
  $("doc").addEventListener("drop", e => { const f = e.dataTransfer && e.dataTransfer.files[0]; if (f) { e.preventDefault(); docLoad(f); } });
  $("docDown").addEventListener("click", () => {
    const a = document.createElement("a");
    a.href = URL.createObjectURL(new Blob([$("doc").value], { type: "text/markdown;charset=utf-8" }));
    a.download = ($("name").value.trim().replace(/[\\/:*?"<>|\s]+/g, "_") || "처리지침") + ".md";
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  });
  $("docPrev").addEventListener("click", () => { const v = $("docView"); v.hidden = !v.hidden; if (!v.hidden) v.textContent = $("doc").value; });

  $("topic").addEventListener("change", () => { topicKey = $("topic").value; });
  $("kind").addEventListener("change", () => { topicKey = ""; showKind(); });
  document.querySelectorAll(".preset").forEach(b => b.addEventListener("click", () => open(0, PRESETS[b.dataset.preset])));
  $("addArg").addEventListener("click", () => argRow({}));
  $("new").addEventListener("click", () => open(0));
  $("cancel").addEventListener("click", close);
  $("cancelTop").addEventListener("click", close);
  $("editor").addEventListener("cancel", e => { e.preventDefault(); close(); });   // Esc
  $("save").addEventListener("click", () => {
    const body = formBody();
    $("save").disabled = true;
    call("playbook/save", body)
      .then(d => { data.playbooks = d.playbooks; editing = d.id; open(d.id); $("msg").textContent = "저장했습니다."; })
      .catch(fail)
      .finally(() => { $("save").disabled = false; });
  });
  $("del").addEventListener("click", () => {
    if (!editing || !confirm("이 처리 지침을 지울까요? 이미 분석된 티켓에서는 처리 지침 표시가 사라집니다.")) return;
    call("playbook/delete", { id: editing }).then(d => { data.playbooks = d.playbooks; close(true); }).catch(fail);
  });

  call("playbooks").then(d => {
    data = d; renderList();
    // 슬랙 알림의 주소(#p<번호>)로 들어오면 그 지침을 바로 연다
    const m = /^#p(\d+)$/.exec(location.hash);
    if (m && data.playbooks.some(x => x.id === Number(m[1]))) open(Number(m[1]));
  })
    .catch(e => { $("list").querySelector("tbody").innerHTML = `<tr><td colspan="4" class="msg err">${h(e.message)}</td></tr>`; });
})();
</script>
</body>
</html>
