<?php
/**
 * 티켓 AI 설정: 모델과 비용 상한. 로그인 필요. 값은 api.php?r=settings 가 주고 받는다(slackai/lib/settings.php).
 * 켜고 끄는 스위치와 토큰은 여기서 바꾸지 않는다(config.php).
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
<title>설정 — Coursemos AI-WorkHub (Beta)</title>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/slackai.svg">
<?= slackai_head_css('admin.css') ?>
</head>
<body class="sa-body">
<?php include __DIR__ . '/../slack/header.php'; ?>
<?= slackai_nav('settings') ?>
<div class="wrap">
  <header class="pagehead">
    <div>
      <h1>설정</h1>
      <p>모델과 비용 상한을 바꿉니다. 켜고 끄는 것과 토큰은 config.php 에서 바꾸고, 여기서는 지금 값만 봅니다.</p>
    </div>
  </header>

  <section class="panel">
    <header class="panel-h"><h2>비용 상한</h2><div class="side"><span class="chip" id="today">불러오는 중…</span></div></header>
    <div class="panel-b">
      <p class="note lead">칸을 비우면 원래 값을 씁니다 — 하루 상한은 config.php, 한 번당 상한은 워커의 .env.</p>
      <div class="form set" id="g-limit"></div>
    </div>
  </section>

  <section class="panel">
    <header class="panel-h"><h2>모델</h2></header>
    <div class="panel-b">
      <p class="note lead">단계마다 쓸 모델입니다. 목록에서 고르거나 모델 ID 를 직접 적을 수 있습니다. 바꾼 값은 다음 일감부터 적용됩니다(워커를 다시 띄울 필요 없음).
        칸을 비우면 워커의 .env 값을 씁니다. 서버가 직접 분석할 때(slackai_api_key)는 접수 분석 sonnet · 유사 문의 비교 haiku 이고, 한 번당 상한은 적용되지 않습니다.</p>
      <div class="form set" id="g-model"></div>
      <datalist id="models"></datalist>
    </div>
  </section>

  <div class="savebar">
    <button type="button" class="primary" id="save">저장</button>
    <button type="button" id="reset" title="저장하지 않은 변경을 버립니다">되돌리기</button>
    <span class="msg" id="msg"></span>
    <span class="note">비용 상한과 모델을 함께 저장합니다.</span>
  </div>

  <section class="panel">
    <header class="panel-h"><h2>config.php 에 설정된 값</h2><span class="chip">보기 전용</span></header>
    <div class="panel-b">
      <p class="note lead">켜고 끄는 것과 토큰은 실제 저장소·서버·슬랙에 영향을 주므로 화면에서 바꾸지 않습니다. config.php 에서 바꿉니다. 토큰은 있는지만 표시합니다.
        워커 PC 의 .env 값(모델 기본값, 허용 스위치)은 서버가 알 수 없어 여기에 나오지 않습니다.</p>
      <div class="sws" id="switches"></div>
    </div>
    <div class="panel-b flush"><div class="tablewrap">
      <table class="t" id="config"><thead><tr><th>항목</th><th>값</th><th>config.php 키</th></tr></thead><tbody></tbody></table>
    </div></div>
  </section>
</div>
<script>
(function () {
  const $ = id => document.getElementById(id);
  const h = s => String(s == null ? "" : s).replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  let D = null;

  function paint(d) {
    D = d;
    $("models").innerHTML = d.models.map(m => `<option value="${h(m)}">`).join("");
    for (const g of ["limit", "model"]) {
      $("g-" + g).innerHTML = d.spec.filter(s => s.group === g).map(s => {
        const v = d.values[s.key], w = d.who[s.key];
        const fb = s.key in d.fallback ? (s.type === "usd" ? "$" + d.fallback[s.key] : d.fallback[s.key]) + " (config.php)" : "워커 .env 값";
        const input = s.type === "model"
          ? `<input type="text" id="f-${s.key}" list="models" maxlength="60" value="${h(v == null ? "" : v)}" placeholder="비우면 ${h(fb)}">`
          : `<span class="usd">$ <input type="number" id="f-${s.key}" min="${s.min}" max="${s.max}" step="0.05" value="${h(v == null ? "" : v)}" placeholder="비우면 ${h(fb)}"></span>`;
        return `<label for="f-${s.key}">${h(s.label)}</label><div>${input}
          <div class="note">${h(s.help)}${w ? ` · ${h(String(w.by || "").split("@")[0])} ${h(String(w.at).slice(5, 16))} 저장` : ""}</div></div>`;
      }).join("");
    }
    const lim = Number(d.daily_usd), over = lim > 0 && d.today_cost >= lim;
    $("today").className = "chip" + (over ? " off" : "");
    $("today").textContent = `오늘 쓴 비용 $${Number(d.today_cost).toFixed(2)}` + (lim > 0 ? ` / 상한 $${lim.toFixed(2)}` + (over ? " — 상한에 도달해 워커가 쉬는 중입니다" : "") : " (상한 없음)");
    $("config").querySelector("tbody").innerHTML = d.config.map(c =>
      `<tr><td>${h(c.label)}</td><td>${c.on == null ? h(c.value) : `<span class="sw ${c.on ? "on" : ""}">${h(c.value)}</span>`}</td><td class="nw"><code>${h(c.key)}</code></td></tr>`).join("");
    $("switches").innerHTML = Object.entries(d.switches).map(([k, on]) => `<span class="sw ${on ? "on" : ""}">${h(k)} ${on ? "켜짐" : "꺼짐"}</span>`).join("");
  }
  function say(text, err) { $("msg").textContent = text; $("msg").className = "msg" + (err ? " err" : ""); }
  function call(body) {
    return fetch("api.php?r=settings", body ? { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) }
                                           : { credentials: "same-origin", cache: "no-store" })
      .then(r => r.json().then(d => r.ok ? d : Promise.reject(new Error(d.detail || "요청 실패"))));
  }
  $("save").addEventListener("click", () => {
    if (!D) return;
    const values = {};
    D.spec.forEach(s => { values[s.key] = $("f-" + s.key).value.trim(); });
    say("저장 중…");
    call({ values }).then(d => { paint(d); say("저장했습니다. 다음 일감부터 적용됩니다."); })
      .catch(e => say("저장 실패: " + e.message, true));
  });
  $("reset").addEventListener("click", () => { if (D) { paint(D); say(""); } });
  call().then(paint).catch(e => { $("today").className = "chip off"; $("today").textContent = "불러오지 못했습니다: " + e.message; });
})();
</script>
</body>
</html>
