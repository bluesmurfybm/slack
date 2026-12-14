<?php
/**
 * 티켓 AI 지표. 로그인 필요. 숫자는 api.php?r=stats 가 준다.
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
<title>지표 — Coursemos AI-WorkHub (Beta)</title>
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
    <h1>🤖 티켓 AI 지표</h1>
    <select id="days"><option value="7">최근 7일</option><option value="30" selected>최근 30일</option><option value="90">최근 90일</option></select>
    <div class="nav"><a href="index.php">📋 티켓 목록</a><a href="playbooks.php">📘 처리 지침</a><a href="coach.php">🧠 처리 기록</a><a href="stats.php" class="on">📊 지표</a><a href="settings.php">⚙ 설정</a></div>
  </div>

  <div class="tiles" id="tiles"></div>

  <div class="panel">
    <h2>문의 유형별</h2>
    <table class="t" id="types"><thead><tr><th>유형</th><th class="num">분석</th><th class="num">바로 답변 가능</th><th class="num">개발자 작업 필요</th><th class="num">처리 지침 적용</th></tr></thead><tbody></tbody></table>
  </div>

  <div class="panel">
    <h2>처리 지침 후보 <span class="note">— 처리 지침 없이 두 번 이상 들어온 영역</span></h2>
    <table class="t" id="repeats"><thead><tr><th>영향 영역</th><th>유형</th><th class="num">건수</th></tr></thead><tbody></tbody></table>
  </div>

  <div class="panel">
    <h2>일감</h2>
    <table class="t" id="jobs"><thead><tr><th>종류</th><th class="num">완료</th><th class="num">실패</th></tr></thead><tbody></tbody></table>
  </div>
  <div class="note" id="msg"></div>
</div>

<script>
(function () {
  const TYPE = { bug: "오류", feature: "기능 요청", question: "문의·안내", data: "데이터", ops: "운영·서버", other: "기타" };
  const KIND = { triage: "접수 분석", action: "운영 조치", commit: "코드 반영", deploy: "적용 · 긴급 패치", reply: "완료 답변" };
  const $ = id => document.getElementById(id);

  function h(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  }
  function usd(v) { return v == null ? "—" : "$" + Number(v).toFixed(2); }
  function span(sec) {
    if (sec == null) return "—";
    if (sec < 3600) return Math.max(1, Math.round(sec / 60)) + "분";
    if (sec < 86400) return (sec / 3600).toFixed(1) + "시간";
    return (sec / 86400).toFixed(1) + "일";
  }
  function tile(k, v, s) { return `<div class="tile"><div class="k">${h(k)}</div><div class="v">${h(v)}</div><div class="s">${h(s || "")}</div></div>`; }
  function rows(id, html, cols) {
    $(id).querySelector("tbody").innerHTML = html || `<tr><td colspan="${cols}" class="note">아직 없습니다.</td></tr>`;
  }

  function load() {
    $("msg").textContent = "";
    fetch("api.php?r=stats&days=" + encodeURIComponent($("days").value), { credentials: "same-origin", cache: "no-store" })
      .then(r => r.json().then(d => r.ok ? d : Promise.reject(new Error(d.detail || "요청 실패"))))
      .then(s => {
        const rp = s.replies;
        $("tiles").innerHTML = [
          tile("분석한 티켓", s.tickets + "건", `최근 ${s.days}일`),
          tile("비용", usd(s.cost_usd), `티켓당 ${usd(s.cost_per_ticket)} · 오늘 ${usd(s.daily_cost)} / 상한 ${usd(s.daily_usd)}`),
          tile("봇이 스스로 답변", rp.auto + "건", "바로 답변할 수 있다고 판단한 문의"),
          tile("개발자가 등록한 답변", rp.manual + "건", `초안 그대로 ${rp.unedited}건` + (rp.adoption_rate == null ? "" : ` (채택률 ${Math.round(rp.adoption_rate * 100)}%)`)),
          tile("첫 답변까지", span(s.first_reply_median_sec), "티켓 생성부터 첫 답변 등록까지(중앙값)"),
          tile("반려한 분석", s.rejected + "건", "개발자가 쓰지 않는다고 표시"),
          tile("봇 답변 뒤 다시 손댄 티켓", s.followups + "건", "봇이 답변한 뒤 다시 분석했거나 사람이 또 답변"),
          tile("봇 답변 반응", `👍 ${s.reactions.up} · 👎 ${s.reactions.down}`, "slackai_reactions 를 켰을 때만 셉니다"),
          tile("운영 조치", ((s.actions.done || 0) + (s.actions.nochange || 0)) + "건", `완료·변경 없음 · 실패 ${s.actions.failed || 0}건`),
        ].join("");
        rows("types", s.types.map(t => `<tr><td>${h(TYPE[t.type] || t.type)}</td><td class="num">${t.count}</td><td class="num">${t.can_answer}</td>
          <td class="num">${t.needs_dev}</td><td class="num">${t.playbook}</td></tr>`).join(""), 5);
        rows("repeats", s.repeats.map(r => `<tr><td>${h(r.area)}</td><td>${h(TYPE[r.type] || r.type)}</td><td class="num">${r.count}</td></tr>`).join(""), 3);
        rows("jobs", Object.keys(s.jobs).map(k => `<tr><td>${h(KIND[k] || k)}</td><td class="num">${s.jobs[k].done}</td><td class="num">${s.jobs[k].failed}</td></tr>`).join(""), 3);
      })
      .catch(e => { $("msg").textContent = "불러오지 못했습니다: " + e.message; });
  }

  $("days").addEventListener("change", load);
  load();
})();
</script>
</body>
</html>
