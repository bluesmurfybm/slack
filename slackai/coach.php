<?php
/**
 * ai-coach 처리 기록. 로그인 필요. 자료는 api.php?r=coach 가 준다.
 * 사람이 ai-coach 로 티켓을 처리할 때마다 한 건씩 쌓이고, 같은 주제가 반복되면 자동화 후보로 올라온다.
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
<title>처리 기록 — Coursemos AI-WorkHub (Beta)</title>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/slackai.svg">
<?= slackai_head_css('admin.css') ?>
</head>
<body class="sa-body">
<?php include __DIR__ . '/../slack/header.php'; ?>
<?= slackai_nav('coach') ?>
<div class="wrap wide">
  <header class="pagehead">
    <div>
      <h1>처리 기록</h1>
      <p>사람이 ai-coach 로 티켓을 처리할 때마다 한 건씩 쌓입니다. 같은 주제가 반복되면 자동화 후보로 올라옵니다.</p>
    </div>
  </header>

  <div class="tiles" id="tiles"></div>

  <section class="panel">
    <header class="panel-h"><h2>주제별</h2><span class="note" id="rule"></span></header>
    <div class="panel-b flush">
      <div class="tablewrap"><table class="t" id="topics"><thead><tr>
        <th>주제</th><th>단계</th><th>처리 방식</th><th class="num">티켓</th><th class="num">대학</th><th class="num">방식 일치</th><th class="num">자동 가능</th><th class="num">대학별 소스</th><th>판정</th><th></th>
      </tr></thead><tbody></tbody></table></div>
      <div class="empty note" id="topicsEmpty" hidden>아직 기록이 없습니다. ai-coach 로 티켓을 분석하면 여기에 쌓입니다.</div>
    </div>
  </section>

  <section class="panel">
    <header class="panel-h"><h2>기록</h2><span class="chip" id="count"></span>
      <div class="side tools">
        <select id="fTopic" aria-label="주제"><option value="">모든 주제</option></select>
        <select id="fHandling" aria-label="처리 방식"><option value="">모든 처리 방식</option></select>
        <input id="q" type="text" placeholder="제목 · 대학 · 요약 · 담당자 검색" aria-label="기록 검색" autocomplete="off">
        <label class="note"><input type="checkbox" id="fWrong"> 틀림 표시만</label>
      </div>
    </header>
    <div class="panel-b flush">
      <div class="tablewrap"><table class="t" id="runs"><thead><tr>
        <th>날짜</th><th>대학</th><th>제목 · 요약</th><th>주제</th><th>처리 방식</th><th>자동화</th><th>담당자</th><th></th>
      </tr></thead><tbody></tbody></table></div>
    </div>
  </section>
  <div class="msg" id="msg"></div>

  <!-- 기록 한 건: 목록의 줄을 누르면 창으로 뜬다 -->
  <dialog class="dlg" id="detailPanel" aria-labelledby="detailTitle">
    <header class="dlg-h">
      <div class="grow"><h2 id="detailTitle"></h2><div class="sub" id="detailMeta"></div></div>
      <button type="button" class="sm" data-close="1">닫기</button>
    </header>
    <div class="dlg-b" id="detail"></div>
    <footer class="dlg-f" id="detailFoot"></footer>
  </dialog>
</div>

<script src="static/diff.js?v=<?= (int)@filemtime(__DIR__ . '/static/diff.js') ?>"></script>
<script>
(function () {
  const $ = id => document.getElementById(id);
  const h = s => String(s ?? "").replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const pct = v => Math.round(v * 100) + "%";
  const TIER = { ready: "자동화 후보", watch: "관찰", "": "" };
  let D = null;

  async function api(route, body) {
    const opt = body ? { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) } : {};
    const r = await fetch("api.php?r=" + route, opt);
    if (r.status === 401) { location.href = "../index.php"; throw new Error("로그인이 필요합니다"); }
    const data = await r.json();
    if (!r.ok) throw new Error(data.detail || ("HTTP " + r.status));
    return data;
  }
  // 창이 떠 있으면 창 안에도 알린다(창 뒤의 글은 보이지 않는다)
  function fail(e) {
    $("msg").className = "msg err"; $("msg").textContent = e.message;
    const m = $("detailMsg");
    if (m && $("detailPanel").open) { m.className = "msg err grow"; m.textContent = e.message; }
  }

  function query() {
    const p = new URLSearchParams();
    if ($("fTopic").value) p.set("topic", $("fTopic").value);
    if ($("fHandling").value) p.set("handling", $("fHandling").value);
    if ($("q").value.trim()) p.set("q", $("q").value.trim());
    if ($("fWrong").checked) p.set("wrong", "1");
    const s = p.toString();
    return "coach" + (s ? "&" + s : "");
  }

  async function load() {
    try { D = await api(query()); } catch (e) { return fail(e); }
    $("msg").textContent = "";
    render();
  }

  function label(key) { return (D.handlings[key] || {}).label || key; }

  function render() {
    const topics = D.topics, runs = D.runs;
    const ready = topics.filter(t => t.tier === "ready").length;
    $("tiles").innerHTML = [
      ["주제", topics.length, "같은 문의를 묶은 수"],
      ["자동화 후보", ready, "기준을 채운 주제"],
      ["자동 꺼짐", topics.filter(t => t.auto_off).length, "실패로 사람에게 돌린 주제"],
      ["기록(보이는 것)", runs.length, "아래 목록"],
    ].map(([k, v, s]) => `<div class="tile"><div class="k">${h(k)}</div><div class="v">${v}</div><div class="s">${h(s)}</div></div>`).join("");
    $("rule").textContent = `후보 기준: 티켓 ${D.rule.tickets}건 이상 · 처리 방식 일치와 자동 가능 ${pct(D.rule.share)} 이상 · 대학별 소스 ${pct(D.rule.school_max)} 미만`;

    // 필터 선택지는 처음 한 번만 채운다
    if ($("fTopic").options.length === 1) topics.forEach(t => $("fTopic").add(new Option(`${t.label} (${t.tickets})`, t.key)));
    if ($("fHandling").options.length === 1) Object.entries(D.handlings).forEach(([k, v]) => $("fHandling").add(new Option(v.label, k)));

    $("topicsEmpty").hidden = topics.length > 0;
    $("topics").hidden = !topics.length;
    $("topics").querySelector("tbody").innerHTML = topics.map(t => `<tr>
      <td class="main s"><b>${h(t.label)}</b><div class="sub">${h(t.key)}${t.note ? " · " + h(t.note) : ""}</div></td>
      <td class="nw">${t.auto_off ? `<span class="chip off" title="${h(t.auto_off_reason)}">자동 꺼짐</span>` : t.tier ? `<span class="chip ${t.tier === "ready" ? "ready" : ""}">${TIER[t.tier]}</span>` : ""}</td>
      <td class="nw">${h(label(t.handling))}<div class="sub">${h((D.handlings[t.handling] || {}).route || "자동화 대상 아님")}</div></td>
      <td class="num">${t.tickets}</td><td class="num">${t.schools}</td>
      <td class="num">${pct(t.handling_share)}</td><td class="num">${pct(t.auto_share)}</td><td class="num">${pct(t.school_share)}</td>
      <td><select data-decide="${h(t.key)}" aria-label="판정">${Object.entries(D.decisions).map(([k, v]) => `<option value="${h(k)}"${k === t.decision ? " selected" : ""}>${h(v)}</option>`).join("")}</select>
          ${t.decided_by ? `<div class="sub">${h(t.decided_by)}</div>` : ""}</td>
      <td class="act"><button data-show="${h(t.key)}">기록 보기</button>${t.auto_off ? ` <button data-on="${h(t.key)}">자동 다시 켜기</button>` : ""}
          <button data-merge="${h(t.key)}" title="같은 문의인데 키가 갈렸을 때 다른 주제로 합칩니다">합치기</button></td>
    </tr>`).join("");

    $("count").textContent = `${runs.length}건`;
    $("runs").querySelector("tbody").innerHTML = runs.map(r => `<tr class="pick${r.wrong ? " wrong" : ""}" data-run="${r.id}" title="눌러서 기록 보기">
      <td class="num">${h(String(r.updated_at).slice(0, 10))}</td>
      <td class="nw">${h(r.school_name || "—")}<div class="sub">${h(r.moodle_ver)}</div></td>
      <td class="main"><b>${h(r.title || r.ticket_id)}</b><div class="sub">${h(String(r.summary || "").slice(0, 140))}</div></td>
      <td class="wraps">${h((topics.find(t => t.key === r.topic_key) || {}).label || r.topic_key)}</td>
      <td class="nw">${h(label(r.handling))}${r.has_diff || r.commit_id ? `<div class="chips">${r.has_diff ? '<span class="chip">diff</span>' : ""}${r.commit_id ? `<span class="chip on">${h(r.commit_id.slice(0, 8))}</span>` : ""}</div>` : ""}</td>
      <td class="nw">${h(D.auto_levels[r.auto_level] || r.auto_level)}${r.wrong ? '<div><span class="chip off">틀림</span></div>' : ""}</td>
      <td class="nw">${h(r.user_name)}</td>
      <td class="act">${r.ticket_url ? `<a href="${h(r.ticket_url)}" target="_blank" rel="noopener">티켓</a>` : ""}</td>
    </tr>`).join("") || '<tr><td colspan="8" class="note">조건에 맞는 기록이 없습니다.</td></tr>';
  }

  // 이름표와 내용이 나란한 한 줄. raw 가 있으면 이미 만든 HTML 을 그대로 넣는다
  function section(title, text, raw) { return text || raw ? `<div class="row"><h3>${h(title)}</h3><div>${raw || h(text)}</div></div>` : ""; }

  async function show(id) {
    let r;
    try { r = (await api("coach/run&id=" + id)).run; } catch (e) { return fail(e); }
    $("detailTitle").textContent = `${r.school_name || ""} ${r.title || r.ticket_id}`.trim();
    $("detailMeta").textContent = [r.user_name, r.updated_at, label(r.handling), D.source_deps[r.source_dep] || "", D.auto_levels[r.auto_level] || "",
      r.route ? D.routes[r.route] || r.route : "", r.db_queries ? `DB 조회 ${r.db_queries}회` : "", r.used_logs ? "로그 확인" : ""].filter(Boolean).join(" · ");
    $("detail").innerHTML =
      (r.wrong ? `<div class="banner">틀림 표시됨 (${h(r.wrong_by)})${r.wrong_note ? ": " + h(r.wrong_note) : ""}</div>` : "") +
      `<div class="rows">` +
      section("요약", r.summary) + section("원인", r.cause) + section("조치", r.resolution) + section("고객 답변", r.reply) +
      section("자동화 판단", r.auto_reason) + section("다시 쓸 수 있는 절차", r.auto_steps) + section("티켓마다 달라지는 값", r.auto_params) +
      section("본 파일 · 고친 파일", r.files.join("\n")) +
      section("확인에 쓴 조회", "", r.queries.map(q => `<pre>${h(q)}</pre>`).join("")) +
      section("커밋", r.commit_id ? `${r.commit_id} ${r.commit_repo}` : "") +
      section("고친 내용", "", r.diff ? SlackAiDiff.html({ diff: r.diff }) : "") +
      `</div>`;
    $("detailFoot").innerHTML = `<button data-wrong="${r.id}" data-to="${r.wrong ? 0 : 1}" class="${r.wrong ? "" : "danger"}">${r.wrong ? "틀림 표시 풀기" : "틀림으로 표시"}</button>
      <span class="note">틀림으로 표시한 기록은 새 문의와 대조할 때 쓰지 않습니다.</span><span class="msg grow" id="detailMsg"></span>`;
    const dlg = $("detailPanel");
    if (!dlg.open) dlg.showModal();
    $("detail").scrollTop = 0;
  }

  document.addEventListener("click", async e => {
    const dlg = $("detailPanel");
    if (e.target === dlg || e.target.closest("[data-close]")) { dlg.close(); return; }   // 창 바깥(어두운 곳)이나 [닫기]
    const b = e.target.closest("button, tr.pick");
    if (!b || e.target.closest("a")) return;
    try {
      if (b.dataset.show) { $("fTopic").value = b.dataset.show; await load(); $("runs").closest(".panel").scrollIntoView({ behavior: "smooth", block: "start" }); return; }   // 조건 칸이 있는 카드 머리부터 보이게
      if (b.dataset.on) { const t = D.topics.find(x => x.key === b.dataset.on); await api("coach/decide", { topic_key: t.key, decision: t.decision, note: t.note, auto_on: true }); return load(); }
      if (b.dataset.merge) {
        const to = prompt("어느 주제로 합칠까요? 주제 키를 적어 주세요.\n" + D.topics.filter(t => t.key !== b.dataset.merge).map(t => `${t.key}  (${t.label})`).join("\n"));
        if (!to) return;
        await api("coach/merge", { from: b.dataset.merge, to: to.trim() });
        $("fTopic").length = 1;
        return load();
      }
      if (b.dataset.wrong) {
        const wrong = b.dataset.to === "1";
        const note = wrong ? prompt("무엇이 틀렸는지 적어 주세요(선택)") : "";
        if (note === null) return;
        await api("coach/mark", { id: +b.dataset.wrong, wrong, note });
        await load();
        return show(+b.dataset.wrong);
      }
      if (b.dataset.run) return show(+b.dataset.run);
    } catch (err) { fail(err); }
  });
  document.addEventListener("change", async e => {
    const key = e.target.dataset.decide;
    if (!key) return;
    try {
      const note = e.target.value ? prompt("메모(선택)", (D.topics.find(t => t.key === key) || {}).note || "") : "";
      await api("coach/decide", { topic_key: key, decision: e.target.value, note: note || "" });
      load();
    } catch (err) { fail(err); }
  });
  ["fTopic", "fHandling", "fWrong"].forEach(id => $(id).addEventListener("change", load));
  let timer = null;
  $("q").addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(load, 300); });
  load();
})();
</script>
</body>
</html>
