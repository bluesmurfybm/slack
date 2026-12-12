<?php
/**
 * 티켓 AI 플레이북 관리. 로그인 필요. 목록·저장·삭제는 api.php 가 한다(?r=playbooks, playbook/save, playbook/delete).
 */
$__bwBase = '../slack/';   // 공통 상단바(slack/header.php)가 포털 루트를 찾는 접두사
$__bwCurrent = 'slackai';
require_once __DIR__ . '/../slack/auth.php';
require_once __DIR__ . '/enabled.php';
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
<title>플레이북 — Coursemos AI-WorkHub (Beta)</title>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/slackai.svg">
<link rel="stylesheet" href="../slack/styles/header.css">
<link rel="stylesheet" href="../slack/styles/common.css">
<link rel="stylesheet" href="admin.css?v=<?= (int)@filemtime(__DIR__ . '/admin.css') ?>">
</head>
<body>
<?php include __DIR__ . '/../slack/header.php'; ?>
<div class="wrap">
  <div class="head">
    <a class="back" href="index.php" title="티켓 목록으로 돌아가기">← 티켓 목록으로</a>
    <h1>🤖 티켓 AI 플레이북</h1>
    <div class="nav"><a href="index.php">📋 티켓 목록</a><a href="playbooks.php" class="on">📘 플레이북</a><a href="coach.php">🧠 처리 기록</a><a href="stats.php">📊 지표</a><a href="settings.php">⚙ 설정</a></div>
  </div>

  <div class="panel">
    <div class="note">
      플레이북은 자주 들어오는 문의의 처리 방식을 미리 정해 둔 것입니다. AI 가 새 문의를 분석할 때 맞는 플레이북을 고르고 인자를 뽑습니다.<br>
      <b>정해진 안내</b>: 답변 틀에 인자를 넣어 답변 초안을 만듭니다. <b>스크립트</b>: 등록한 경로에 확인된 인자만 붙여 실행할 명령을 보여 줍니다(봇이 실행하지는 않습니다).
      <b>수정 지침</b>: 개발자에게 보여 주는 글입니다.<br>
      "자동" 은 초안이 <span id="promote">…</span>건 연속으로 고치지 않고 등록된 뒤에만 켤 수 있습니다. 켜면 조건이 모두 맞는 문의에 봇이 스스로 답변합니다.
    </div>
  </div>

  <div class="panel">
    <table class="t" id="list">
      <thead><tr><th>이름</th><th>종류</th><th>상태</th><th>채택 기록</th><th>고친 사람</th></tr></thead>
      <tbody><tr><td colspan="5" class="note">불러오는 중…</td></tr></tbody>
    </table>
    <div class="bar"><button type="button" id="new">+ 새 플레이북</button>
      <span class="note">틀에서 시작:</span>
      <button type="button" class="preset" data-preset="cron">크론 되살리기</button>
      <button type="button" class="preset" data-preset="script">서버 스크립트 실행</button>
      <button type="button" class="preset" data-preset="reply">정해진 안내</button>
    </div>
  </div>

  <div class="panel" id="editor" hidden>
    <h2 id="edTitle">새 플레이북</h2>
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
      <textarea id="hint" rows="3" maxlength="2000" placeholder="AI 가 읽고 이 플레이북을 고릅니다. 맞는 문의와 맞지 않는 문의를 구체적으로 적습니다."></textarea>

      <label data-for="reply action">인자</label>
      <div data-for="reply action">
        <div class="args" id="args"></div>
        <div class="bar" style="margin-top:6px"><button type="button" id="addArg">+ 인자</button>
          <span class="note">이름(영문 소문자) · 값이 맞아야 하는 정규식(전체 일치) · 설명. AI 가 문의에서 값을 뽑고, 정규식에 맞지 않으면 쓰지 않습니다.</span></div>
      </div>

      <label for="script" data-for="action">스크립트 경로</label>
      <div data-for="action">
        <input type="text" id="script" maxlength="300" placeholder="예: local/ubion/cli/make_upload_link.php">
        <div class="note">경로만 적습니다(공백·기호 불가). 무들 폴더 기준 상대 경로이고, 인자는 <code>--이름='값'</code> 으로 뒤에 붙습니다.
          내장 조치는 <code>builtin:cronfix</code>(운영 1번 서버 root crontab 의 주석 처리된 무들 크론 줄 되살리기).
          실행은 <code>slackai_action_mode</code> 설정과 워커의 <code>SLACKAI_ACTION_ALLOW</code> 가 모두 허용해야 됩니다.</div>
      </div>

      <label for="tpl" data-for="reply action">답변 틀</label>
      <div data-for="reply action">
        <textarea id="tpl" rows="6" maxlength="3000" placeholder="안녕하세요. {course} 강좌의 …"></textarea>
        <div class="note"><code>{인자이름}</code> 자리에 값이 들어갑니다. 스크립트 결과가 들어갈 자리는 <code>{result}</code> 로 남깁니다(이 경우 자동 답변은 하지 않습니다).</div>
      </div>

      <label for="guide" data-for="fix">수정 지침</label>
      <textarea id="guide" rows="6" maxlength="4000" data-for="fix" placeholder="대상 파일, 바꿀 방식, 적용 범위(그 대학만/전체), 주의할 점"></textarea>

      <label>설정</label>
      <div>
        <label><input type="checkbox" id="enabled" checked> 사용</label>
        &nbsp;&nbsp;
        <label data-for="reply action"><input type="checkbox" id="auto"> 자동(조건이 맞으면 봇이 스스로 답변)</label>
        <div class="note" id="autoNote"></div>
      </div>
    </div>
    <div class="bar">
      <button type="button" class="primary" id="save">저장</button>
      <button type="button" id="cancel">닫기</button>
      <span class="msg grow" id="msg"></span>
      <button type="button" class="danger" id="del" hidden>삭제</button>
    </div>
  </div>
</div>

<script>
(function () {
  const API = "api.php";
  const KIND = { reply: "정해진 안내", action: "스크립트", fix: "수정 지침" };
  const $ = id => document.getElementById(id);
  let data = { playbooks: [], adoption: {}, promote_after: 10 };
  let editing = null;   // 고치는 플레이북의 id. 새로 만들 때는 0, 닫혀 있으면 null

  function h(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  }

  function call(route, body) {
    const opt = body ? { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) } : {};
    return fetch(API + "?r=" + route, Object.assign({ credentials: "same-origin", cache: "no-store" }, opt))
      .then(r => r.json().then(d => r.ok ? d : Promise.reject(new Error(d.detail || "요청 실패"))));
  }

  function streak(id) {
    return (data.adoption[id] || {}).unedited_streak || 0;
  }

  function renderList() {
    $("promote").textContent = data.promote_after;
    const rows = data.playbooks.map(p => {
      const ad = data.adoption[p.id] || { posted: 0, unedited_streak: 0 };
      const ready = !p.auto && p.kind !== "fix" && ad.unedited_streak >= data.promote_after && data.promote_after > 0;
      return `<tr class="pick${editing === p.id ? " on" : ""}" data-id="${p.id}">
        <td><b>${h(p.name)}</b><div class="note">${h(String(p.match_hint).slice(0, 90))}</div></td>
        <td>${h(KIND[p.kind] || p.kind)}</td>
        <td>${p.enabled ? '<span class="chip on">사용</span>' : '<span class="chip">꺼짐</span>'} ${p.auto ? '<span class="chip on">자동</span>' : ""}</td>
        <td>등록 ${ad.posted}건 · 연속 그대로 ${ad.unedited_streak}건 ${ready ? '<span class="chip warn">자동으로 바꿀 수 있음</span>' : ""}</td>
        <td class="note">${h(String(p.updated_by || "").split("@")[0])}<br>${h(String(p.updated_at || "").slice(0, 16))}</td>
      </tr>`;
    }).join("");
    $("list").querySelector("tbody").innerHTML = rows || '<tr><td colspan="5" class="note">아직 없습니다. [+ 새 플레이북] 으로 만듭니다.</td></tr>';
    $("list").querySelectorAll("tr.pick").forEach(tr => tr.addEventListener("click", () => open(Number(tr.dataset.id))));
  }

  function argRow(a) {
    const div = document.createElement("div");
    div.className = "arg";
    div.innerHTML = `<input type="text" class="n" maxlength="30" placeholder="이름 (예: course)" value="${h(a.name || "")}">
      <input type="text" class="r" maxlength="200" placeholder="정규식 (예: \\d{1,8})" value="${h(a.regex || "")}">
      <input type="text" class="desc" maxlength="200" placeholder="설명 (예: 강좌 번호. 주소의 id= 값)" value="${h(a.desc || "")}">
      <button type="button" title="이 인자 빼기">×</button>`;
    div.querySelector("button").addEventListener("click", () => div.remove());
    $("args").appendChild(div);
  }

  function showKind() {
    const kind = $("kind").value;
    document.querySelectorAll("#editor [data-for]").forEach(el => { el.hidden = !el.dataset.for.split(" ").includes(kind); });
    const p = data.playbooks.find(x => x.id === editing);
    const can = (p && p.auto) || data.promote_after === 0 || (editing && streak(editing) >= data.promote_after);
    $("auto").disabled = !can;
    if (!can) $("auto").checked = false;
    $("autoNote").textContent = kind === "fix" ? "수정은 항상 개발자가 검토한 뒤에 씁니다."
      : can ? "" : `초안이 연속 ${data.promote_after}건 고치지 않고 등록되면 켤 수 있습니다(지금 ${editing ? streak(editing) : 0}건).`;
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
    $("edTitle").textContent = id ? "플레이북 고치기" : "새 플레이북";
    $("kind").value = p.kind;
    $("name").value = p.name || "";
    $("hint").value = p.match_hint || "";
    $("script").value = p.script || "";
    $("tpl").value = p.reply_tpl || "";
    $("guide").value = p.guide || "";
    $("enabled").checked = !!p.enabled;
    $("auto").checked = !!p.auto;
    $("args").innerHTML = "";
    (p.args || []).forEach(argRow);
    $("del").hidden = !id;
    $("msg").textContent = ""; $("msg").className = "msg grow";
    $("editor").hidden = false;
    showKind();
    renderList();
    $("editor").scrollIntoView({ behavior: "smooth", block: "nearest" });
  }

  function close() {
    editing = null;
    $("editor").hidden = true;
    renderList();
  }

  function fail(e) {
    $("msg").textContent = e.message;
    $("msg").className = "msg grow err";
  }

  $("kind").addEventListener("change", showKind);
  document.querySelectorAll(".preset").forEach(b => b.addEventListener("click", () => open(0, PRESETS[b.dataset.preset])));
  $("addArg").addEventListener("click", () => argRow({}));
  $("new").addEventListener("click", () => open(0));
  $("cancel").addEventListener("click", close);
  $("save").addEventListener("click", () => {
    const kind = $("kind").value;
    const args = kind === "fix" ? [] : Array.from($("args").children).map(d => ({
      name: d.querySelector(".n").value.trim(), regex: d.querySelector(".r").value.trim(), desc: d.querySelector(".desc").value.trim(),
    })).filter(a => a.name || a.regex);
    const body = {
      id: editing || 0, kind, name: $("name").value, match_hint: $("hint").value, args,
      reply_tpl: kind === "fix" ? "" : $("tpl").value, script: kind === "action" ? $("script").value.trim() : "",
      guide: kind === "fix" ? $("guide").value : "", enabled: $("enabled").checked ? 1 : 0, auto: kind !== "fix" && $("auto").checked ? 1 : 0,
    };
    $("save").disabled = true;
    call("playbook/save", body)
      .then(d => { data.playbooks = d.playbooks; editing = d.id; open(d.id); $("msg").textContent = "저장했습니다."; })
      .catch(fail)
      .finally(() => { $("save").disabled = false; });
  });
  $("del").addEventListener("click", () => {
    if (!editing || !confirm("이 플레이북을 지울까요? 이미 분석된 티켓에서는 플레이북 표시가 사라집니다.")) return;
    call("playbook/delete", { id: editing }).then(d => { data.playbooks = d.playbooks; close(); }).catch(fail);
  });

  call("playbooks").then(d => { data = d; data.adoption = d.adoption || {}; renderList(); })
    .catch(e => { $("list").querySelector("tbody").innerHTML = `<tr><td colspan="5" class="msg err">${h(e.message)}</td></tr>`; });
})();
</script>
</body>
</html>
