<?php
/**
 * 처리 결과. 로그인 필요. 처리 지침이 한 일(테스트면 했을 일)을 최신부터 보여 준다. 자료는 api.php?r=results 가 준다.
 * 시험 채널 글의 "자세히" 주소가 이 화면의 #r<번호> 로 온다.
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
<title>처리 결과 — Coursemos AI-WorkHub (Beta)</title>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/slackai.svg">
<?= slackai_head_css('admin.css') ?>
<style>
  table.t tr.detail td { background:var(--sunken); padding-top:14px; padding-bottom:16px; }
  .res-body { margin:0; font:inherit; font-size:13px; line-height:1.65; white-space:pre-wrap; overflow-wrap:anywhere; color:var(--ink); max-height:520px; overflow:auto; }
  .res-links { margin-top:10px; display:flex; gap:14px; font-size:12.5px; }
</style>
</head>
<body class="sa-body">
<?php include __DIR__ . '/../slack/header.php'; ?>
<?= slackai_nav('results') ?>
<div class="wrap">
  <header class="pagehead">
    <div>
      <h1>처리 결과</h1>
      <p>처리 지침이 한 일을 봅니다. 테스트로 둔 지침은 실제로 하지 않고 "했을 일" 만 남깁니다. 줄을 누르면 전체 내용이 열립니다.</p>
    </div>
    <div class="side">
      <label class="note" for="mode">실행 방식</label>
      <select id="mode"><option value="">전체</option><option value="test">테스트</option><option value="auto">자동화</option><option value="manual">사람 승인</option></select>
      <label class="note" for="kind">종류</label>
      <select id="kind"><option value="">전체</option><option value="reply">안내 답변</option><option value="action">서버 조치</option><option value="fix">코드 수정</option></select>
    </div>
  </header>

  <section class="panel">
    <div class="panel-b flush"><div class="tablewrap">
      <table class="t" id="list"><thead><tr><th>시각</th><th>티켓</th><th>처리 지침</th><th>실행 방식</th><th>결과</th></tr></thead><tbody></tbody></table>
    </div></div>
  </section>
  <div class="msg" id="msg"></div>
</div>

<script>
(function () {
  const KIND = { reply: "안내 답변", action: "서버 조치", fix: "코드 수정" };
  const MODE = { test: ["테스트", "on"], auto: ["자동화", "ready"], manual: ["사람 승인", ""] };
  const $ = id => document.getElementById(id);
  let rows = [], open = Number((location.hash.match(/^#r(\d+)$/) || [])[1]) || 0;

  function h(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  }

  function paint() {
    const html = rows.map(r => {
      const m = MODE[r.mode] || [r.mode, ""];
      const ok = r.ok === null ? "" : r.ok ? '<span class="chip ready">성공</span>' : '<span class="chip off">실패</span>';
      let tr = `<tr class="pick${open === r.id ? " on" : ""}" data-id="${r.id}" id="r${r.id}">
        <td class="nw">${h(String(r.created_at).slice(5, 16))}<div class="sub">#${r.id}</div></td>
        <td class="main"><b>${h(r.ticket || r.request_id)}</b><div class="sub">${h(r.request_id)}</div></td>
        <td>${h(r.playbook_name || "-")}<div class="sub">${h(KIND[r.kind] || r.kind)}</div></td>
        <td><span class="chip ${m[1]}">${h(m[0])}</span></td>
        <td class="main"><div class="chips">${ok}</div><div>${h(r.title)}</div><div class="sub">${h(r.summary || "")}</div></td>
      </tr>`;
      if (open === r.id) {
        tr += `<tr class="detail"><td colspan="5">${r.mode === "test" ? '<div class="banner warn">⚠ 테스트 실행입니다 — 실제 작업은 하지 않았고, 티켓에도 아무것도 전송하지 않았습니다. 실행 방식을 자동화로 바꾸면 아래 내용대로 처리되고 전송됩니다.</div>' : ""}<pre class="res-body">${h(r.body_md || "(내용 없음)")}</pre>
          <div class="res-links"><a href="index.php#${encodeURIComponent(r.request_id)}">티켓 화면에서 보기 →</a>${r.playbook_id ? '<a href="playbooks.php">처리 지침 관리 →</a>' : ""}</div></td></tr>`;
      }
      return tr;
    }).join("");
    $("list").querySelector("tbody").innerHTML = html || '<tr><td colspan="5" class="note">아직 없습니다. 테스트나 자동화로 둔 처리 지침에 맞는 티켓이 처리되면 여기에 남습니다.</td></tr>';
  }

  function load(first) {
    $("msg").textContent = ""; $("msg").className = "msg";
    const q = "r=results&mode=" + encodeURIComponent($("mode").value) + "&kind=" + encodeURIComponent($("kind").value);
    fetch("api.php?" + q, { credentials: "same-origin", cache: "no-store" })
      .then(r => r.json().then(d => { if (!r.ok) throw new Error(d.detail || "불러오지 못했습니다"); return d; }))
      .then(d => {
        rows = d.results || [];
        paint();
        if (first && open) { const el = $("r" + open); if (el) el.scrollIntoView({ block: "center" }); }
      })
      .catch(e => { $("msg").textContent = e.message; $("msg").className = "msg err"; });
  }

  $("list").addEventListener("click", e => {
    if (e.target.closest("a")) return;
    const tr = e.target.closest("tr.pick");
    if (!tr) return;
    const id = Number(tr.dataset.id);
    open = open === id ? 0 : id;
    history.replaceState(null, "", open ? "#r" + open : location.pathname + location.search);
    paint();
  });
  $("mode").addEventListener("change", () => load());
  $("kind").addEventListener("change", () => load());
  load(true);
})();
</script>
</body>
</html>
