/*
 * 티켓 AI 목록 화면. index.php 가 싣는다.
 *
 * 왼쪽 목록에서 티켓을 고르면 오른쪽에 한 건의 처리 흐름이 열린다:
 *   ① 분석(문의 요약·원인) → ② 수정안(diff 를 보고 승인·반려) → ③ 반영(커밋 → 해당 대학 적용 · 모든 대학 긴급 패치) → ④ 답변(고쳐서 슬랙에 등록)
 * 맨 위 "지금 할 일" 줄이 다음에 누를 것을 알려 준다. 워커가 일하는 동안에는 5초마다 다시 읽는다.
 * 입력 칸에 적는 중에는 화면을 다시 그리지 않는다(한글 조합이 끊기지 않게).
 */
(function () {
  const API = "api.php";
  const POLL_MS = 5000, LIST_MS = 30000, REPLY_MAX = 3000;
  const S = { filter: "all", q: "", items: [], counts: {}, sel: "", st: null, loading: false };
  const drafts = {}, fixMsgs = {}, opened = {}, posting = {};
  const tabs = {};     // 티켓별로 직접 고른 탭
  let pollTimer = 0, listTimer = 0, stale = false, keyOpen = false;
  // 목록 필터(업무 화면과 같은 칸). 브라우저에 기억한다
  const FKEY = "slackai_filters";
  const FACETS = [["status", "진행상태"], ["asg", "담당자"], ["priority", "우선순위"], ["team", "담당팀"], ["kind", "종류"]];
  const emptyF = () => ({ board: "", status: [], asg: [], priority: [], team: [], kind: [], arch: false });
  let F = emptyF(), facets = null, facetSig = "";
  try { F = Object.assign(emptyF(), JSON.parse(localStorage.getItem(FKEY) || "{}")); } catch (e) { F = emptyF(); }
  const saveF = () => { try { localStorage.setItem(FKEY, JSON.stringify(F)); } catch (e) { /* 저장 못 해도 동작한다 */ } };
  const activeF = () => !!F.board || F.arch || FACETS.some(([k]) => (F[k] || []).length);

  const TYPE = { bug: "오류", feature: "기능 요청", question: "문의·안내", data: "데이터", ops: "운영·서버", other: "기타" };
  const URG = { low: "낮음", normal: "보통", high: "높음", critical: "긴급" };
  const STAGE = { review: "수정안 검토", apply: "적용 대기", reply: "답변 등록", working: "진행 중", done: "완료", idle: "분석됨", new: "미분석" };
  const FILTERS = [["all", "전체"], ["unasg", "미지정"], ["open", "진행 중"], ["done", "완료"], ["todo", "AI 확인 필요"]];
  const FTIP = { todo: "AI 로 처리하고 있는 티켓: 내 확인을 기다리는 것(수정안 검토 · 적용 대기 · 답변 등록)과 워커가 실행 중인 것", unasg: "담당자가 없고 아직 처리 전인 티켓(담당자·진행상태 필터와 상관없이)", open: "담당자가 있거나 처리가 시작된, 아직 끝나지 않은 티켓", done: "진행상태가 완료·처리불가인 티켓", all: "모든 티켓" };
  const AISTAGE = { review: "수정안 검토", apply: "적용 대기", reply: "답변 등록", working: "AI 실행 중", done: "답변함" };
  const stCls = t => /완료|처리불가/.test(t.status) && !/확인요청/.test(t.status) ? "done" : /진행|확인요청|배포/.test(t.status) ? "open" : "init";
  const JOBTXT = { triage: "접수 분석", commit: "코드 반영", deploy: "적용", reply: "완료 답변 작성" };
  const CSMS = { same: "csms45 와 같음", differs: "csms45 와 다름", missing: "csms45 에 없음", new: "새 파일" };
  const DEP_STATE = { preview_wait: "미리 보기 중…", previewed: "미리 보기 끝", deploy_wait: "실행 중…", deployed: "실행함", failed: "실패" };
  const DEP_TARGET = { one: "적용(해당 대학에만)", all: "모든 대학에 긴급 패치" };
  const ACT_STATE = { preview_wait: "미리 보기 중…", previewed: "미리 보기 끝", apply_wait: "실행 중…", verify_wait: "실행함 · 확인 대기", done: "완료", nochange: "바꿀 것 없음", failed: "실패" };
  const PB_KIND = { reply: "정해진 안내", action: "스크립트", fix: "수정 지침" };

  const $ = id => document.getElementById(id);
  const h = s => String(s == null ? "" : s).replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const who = email => String(email || "").split("@")[0];
  const busy = j => !!j && (j.status === "queued" || j.status === "running");
  const hm = s => String(s || "").slice(5, 16);

  // 마크다운을 그린다(굵게, `코드`, 목록·들여쓴 목록, 제목, 코드 블록). 글은 먼저 이스케이프하므로 HTML 은 들어오지 못한다
  function inlineMd(t, link) {
    return (link ? linkify(t) : h(t)).replace(/`([^`]+)`/g, "<code>$1</code>").replace(/\*\*(.+?)\*\*/g, "<b>$1</b>");
  }
  // 글 안의 주소(http·https 만)를 누를 수 있는 링크로. 슬랙의 <주소|이름> 표기도 읽는다. 나머지 글은 이스케이프한다
  function linkify(text) {
    const t = String(text == null ? "" : text), re = /<(https?:\/\/[^\s|<>]+)(?:\|([^<>\n]*))?>|https?:\/\/[^\s<>"'`\u0080-\uffff]+/g;
    let out = "", last = 0, m;
    while ((m = re.exec(t))) {
      let url = m[1] || m[0], end = m.index + m[0].length;
      if (!m[1]) {   // 문장 끝의 마침표·닫는 괄호는 주소가 아니다
        url = url.replace(url.includes("(") ? /[.,;:!?\]}]+$/ : /[.,;:!?\]})]+$/, "");
        end = re.lastIndex = m.index + url.length;
      }
      out += h(t.slice(last, m.index)) + `<a class="sa-link" href="${h(url)}" target="_blank" rel="noopener noreferrer">${h(m[1] && m[2] ? m[2] : url)}</a>`;
      last = end;
    }
    return out + h(t.slice(last));
  }
  // 한 문단으로 붙어 온 글을 문장마다 한 줄로 나눈다(이미 줄·목록으로 나뉜 글은 그대로)
  function sentences(text) {
    const t = String(text == null ? "" : text).trim();
    if (!t || t.includes("\n") || /^\s*(?:[-*•#]|\d+[.)])\s/.test(t)) return t;
    const parts = t.split(/(?<=[가-힣)\]][.])\s+(?=\S)/);
    return parts.length > 1 ? parts.map(s => "- " + s).join("\n") : t;
  }
  // 글 속의 파일 이름·함수 호출·snake_case 이름을 코드 글꼴로(이미 코드·링크인 곳은 건드리지 않는다)
  const TECH_RE = /(?:[A-Za-z0-9_\-]+\/)*[A-Za-z0-9_\-]+\.(?:php|js|css|scss|mustache|xml|html|py|sql|json|sh)\b(?::\d+)?|[A-Za-z_][A-Za-z0-9_]*(?:::[A-Za-z_][A-Za-z0-9_]*)*\(\)|\b[A-Za-z][A-Za-z0-9]*(?:_[A-Za-z0-9]+)+\b/g;
  function techify(html) {
    let skip = 0;
    return String(html).split(/(<[^>]+>)/).map(p => {
      if (p[0] === "<") { if (/^<(?:code|a|pre)\b/.test(p)) skip++; else if (/^<\/(?:code|a|pre)>/.test(p)) skip = Math.max(0, skip - 1); return p; }
      return skip ? p : p.replace(TECH_RE, "<code>$&</code>");
    }).join("");
  }
  function md(text, link) {
    const out = [];
    let list = false, code = null;
    const close = () => { if (list) { out.push("</ul>"); list = false; } };
    for (const raw of String(text || "").replace(/\r/g, "").split("\n")) {
      if (code !== null) {
        if (/^\s*```/.test(raw)) { out.push(`<pre class="sa-pre sa-mono">${h(code.join("\n"))}</pre>`); code = null; } else code.push(raw);
        continue;
      }
      if (/^\s*```/.test(raw)) { close(); code = []; continue; }
      const li = raw.match(/^(\s*)(?:[-*•]|(\d+)[.)])\s+(.*)$/);
      if (li) {
        if (!list) { out.push('<ul class="sa-md-ul">'); list = true; }
        const depth = Math.min(3, Math.floor(li[1].replace(/\t/g, "  ").length / 2));
        const body = inlineMd(li[3], link).replace(/^<b>([^<]{1,40})<\/b>(\s*[:：])/, '<b class="sa-md-k">$1</b>$2');
        out.push(`<li${depth ? ` class="d${depth}"` : ""}>${li[2] ? `<span class="sa-md-n">${li[2]}.</span> ` : ""}${body}</li>`);
        continue;
      }
      if (!raw.trim()) { close(); continue; }
      const hd = raw.match(/^\s*#{1,6}\s+(.*)$/);
      if (hd) { close(); out.push(`<div class="sa-md-h">${inlineMd(hd[1], link)}</div>`); continue; }
      if (list && /^\s{2,}\S/.test(raw)) { out.push(`<li class="cont">${inlineMd(raw.trim(), link)}</li>`); continue; }   // 목록 항목의 이어지는 줄
      close();
      out.push(`<p class="sa-md-p">${inlineMd(raw.trim(), link)}</p>`);
    }
    if (code !== null) out.push(`<pre class="sa-pre sa-mono">${h(code.join("\n"))}</pre>`);
    close();
    return out.join("");
  }
  const bullets = md;
  function firstLine(md) {
    return String(md || "").split(/\r?\n/).map(s => s.replace(/^\s*(?:[-*•]|#+)\s*/, "").replace(/\*\*(.+?)\*\*/g, "$1").replace(/`/g, "").trim()).filter(Boolean)[0] || "";
  }
  function brief(md, max) {
    const t = firstLine(md);
    return t.length > max ? t.slice(0, max).replace(/\s+\S*$/, "") + " …" : t;
  }
  function ago(unix) {
    if (!unix) return "";
    const d = Math.floor(Date.now() / 1000) - unix;
    if (d < 3600) return Math.max(1, Math.floor(d / 60)) + "분 전";
    if (d < 86400) return Math.floor(d / 3600) + "시간 전";
    if (d < 86400 * 14) return Math.floor(d / 86400) + "일 전";
    const t = new Date(unix * 1000);
    return (t.getMonth() + 1) + "/" + t.getDate();
  }
  function copyText(text, btn) {
    const done = () => { if (!btn) return; const was = btn.dataset.label || btn.textContent; btn.dataset.label = was; btn.textContent = "복사됨"; setTimeout(() => { btn.textContent = was; }, 1200); };
    const old = () => {
      const ta = document.createElement("textarea");
      ta.value = text; ta.style.position = "fixed"; ta.style.opacity = "0";
      document.body.appendChild(ta); ta.select();
      let ok = false;
      try { ok = document.execCommand("copy"); } catch (e) { ok = false; }
      ta.remove();
      if (ok) done(); else prompt("아래 내용을 복사하세요", text);
    };
    if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done, old); else old();
  }

  // ───────────────────────────────────────────── 서버
  function get(q) {
    return fetch(API + "?" + q, { credentials: "same-origin", cache: "no-store" }).then(r => r.json().then(d => { if (!r.ok) throw new Error(d.detail || r.status); return d; }));
  }
  function post(body) {
    return fetch(API + "?r=action", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) })
      .then(r => r.json().then(d => { if (!r.ok) throw new Error(d.detail || r.status); return d; }));
  }

  // ───────────────────────────────────────────── 목록
  function loadList() {
    clearTimeout(listTimer);
    return get("r=inbox&filter=" + S.filter + "&q=" + encodeURIComponent(S.q) + "&f=" + encodeURIComponent(JSON.stringify(F))).then(d => {
      S.items = d.items; S.counts = d.counts; S.more = !!d.more; facets = d.facets || facets; paintFacets(); paintList();
    }).catch(e => { $("list").innerHTML = `<div class="sa-empty sa-err">목록을 읽지 못했습니다: ${h(e.message)}</div>`; })
      .finally(() => { listTimer = setTimeout(loadList, LIST_MS); });
  }
  function paintFacets() {
    const el = $("facets");
    if (!el || !facets) return;
    const sig = JSON.stringify([facets, F]);
    if (sig === facetSig) return;          // 바뀐 것이 없으면 열어 둔 선택 상자를 닫지 않는다
    facetSig = sig;
    const openKey = (el.querySelector("details[open]") || {}).dataset;
    const ms = ([k, label]) => {
      const sel = F[k] || [], vals = [...new Set([...(facets[k] || []), ...sel])];
      if (!vals.length) return "";
      return `<details class="sa-ms${sel.length ? " on" : ""}" data-k="${k}"${openKey && openKey.k === k ? " open" : ""}>
        <summary>${label}${sel.length ? ` <b>${sel.length}</b>` : ""}</summary>
        <div class="sa-ms-menu">${vals.map(v => `<label><input type="checkbox" data-fk="${k}" value="${h(v)}"${sel.includes(v) ? " checked" : ""}> ${h(v === "—" ? "미지정" : v)}</label>`).join("")}</div></details>`;
    };
    el.innerHTML = `<select class="sa-ms-sel${F.board ? " on" : ""}" id="f-board" title="보드"><option value="">보드 전체</option>${(facets.board || []).map(b => `<option${F.board === b ? " selected" : ""}>${h(b)}</option>`).join("")}</select>
      ${FACETS.map(ms).join("")}
      <label class="sa-ms-chk" title="보관된 티켓도 함께 봅니다"><input type="checkbox" id="f-arch"${F.arch ? " checked" : ""}> 보관 포함</label>
      ${activeF() ? '<button type="button" class="sa-ms-reset" id="f-reset">필터 초기화</button>' : ""}`;
  }
  function paintList() {
    $("filters").innerHTML = FILTERS.map(([k, label]) =>
      `<button type="button" class="sa-filter${S.filter === k ? " on" : ""}${k === "unasg" && S.counts.unasg ? " warn" : ""}" data-f="${k}" title="${h(FTIP[k])}">${label}<b>${S.counts[k] != null ? Number(S.counts[k]).toLocaleString("ko-KR") : ""}</b></button>`).join("");
    $("list").innerHTML = S.items.length ? S.items.map(t => `
      <button type="button" class="sa-item${t.id === S.sel ? " on" : ""}" data-id="${h(t.id)}">
        <div class="sa-item-top"><span class="sa-tst sa-tst-${stCls(t)}">${h(t.status || "상태 없음")}</span>
          ${!t.asg || t.asg === "—" ? '<span class="sa-chip warn">미지정</span>' : `<span class="sa-asg">${h(t.asg)}</span>`}
          ${t.priority === "긴급" || t.urgency === "critical" || t.urgency === "high" ? '<span class="sa-chip bad">긴급</span>' : ""}
          ${AISTAGE[t.stage] ? `<span class="sa-stage sa-stage-${h(t.stage)}">${h(AISTAGE[t.stage])}</span>` : ""}
          <span class="sa-who">${h(t.customer || t.board || "")}</span><span class="sa-when">${h(ago(t.created))}</span></div>
        <div class="sa-item-title">${h(t.title || t.id)}</div>
      </button>`).join("") + (S.more ? '<div class="sa-empty">최근 300건까지 보입니다. 더 오래된 티켓은 필터나 검색으로 좁혀 보세요.</div>' : "")
      : `<div class="sa-empty">${activeF() || S.q ? "필터·검색에 맞는 티켓이 없습니다." : S.filter === "todo" ? "AI 결과 중 확인할 것이 없습니다." : S.filter === "unasg" ? "담당자를 기다리는 티켓이 없습니다." : "해당하는 티켓이 없습니다."}</div>`;
  }

  // ───────────────────────────────────────────── 티켓 한 건
  function select(id, keepScroll) {
    S.sel = id;
    if (location.hash.slice(1) !== id) history.replaceState(null, "", "#" + id);
    paintList();
    if (!keepScroll) { S.st = null; $("main").innerHTML = '<div class="sa-blank">불러오는 중…</div>'; }
    loadComments(id);
    return loadState(true);
  }
  function loadState(force) {
    if (!S.sel) return Promise.resolve();
    const id = S.sel;
    return get("r=state&id=" + encodeURIComponent(id)).then(st => {
      if (S.sel !== id) return;
      // 완료 답변 초안이 새로 만들어졌으면 적던 것 대신 그것을 보여 준다
      if (S.st && busy(S.st.reply_job) && st.reply_job && st.reply_job.status === "done") { delete drafts[id]; force = true; }
      // 소스 작업이 끝나 답변 차례가 되면 답변 탭으로 넘어간다
      if (S.st && autoTab(S.st) === "work" && autoTab(st) === "reply") { delete tabs[id]; force = true; }
      const was = S.st && working(S.st);
      S.st = st; paintTicket(force); schedule();
      if (was && !working(st)) loadList();   // 워커 일이 끝났으면 목록의 단계 표시도 바로 고친다
    }).catch(e => { if (S.sel === id && !S.st) $("main").innerHTML = `<div class="sa-blank sa-err">${h(e.message)}</div>`; });
  }
  function working(st) {
    const p = st.proposal, d = p && p.deploy, a = st.action;
    return busy(st.job) || busy(st.commit_job) || busy(st.deploy_job) || busy(st.reply_job)
      || (p && p.status === "committing") || (d && (d.state === "preview_wait" || d.state === "deploy_wait"))
      || (a && ["preview_wait", "apply_wait", "verify_wait"].includes(a.state));
  }
  function schedule() {
    clearTimeout(pollTimer);
    if (S.st && working(S.st)) pollTimer = setTimeout(() => loadState(false), POLL_MS);
  }
  function act(body, opt) {
    return post(Object.assign({ id: S.sel }, body)).then(st => {
      if (S.st && autoTab(S.st) === "work" && autoTab(st) === "reply") delete tabs[S.sel];
      S.st = st; paintTicket(true); schedule(); loadList(); return st; })
      .catch(e => { alert((opt && opt.fail || "요청 실패") + ": " + e.message); });
  }

  // 단계 줄: [{key, label, cls(done|now|run|skip|wait), text, hidden}]
  // 수정안·반영은 서버가 "개발자 PC 까지 가지 않고 고칠 수 있다"고 본 티켓(st.fix_show)에만 보인다. 그 밖에는 hidden 이다
  function steps(st) {
    const a = st.analysis, p = st.proposal, d = (p && p.deploy) || {};
    const posted = st.reply_posted && !st.reply_redraft;   // 등록 뒤에 새 초안이 생겼으면 아직 끝난 것이 아니다
    const out = [];
    out.push({ key: "analysis", label: "분석", cls: busy(st.job) ? "run" : a ? "done" : "now",
               text: busy(st.job) ? "분석 중" : a ? "원인 정리됨" : "분석 요청 필요" });
    let f = { key: "fix", label: "수정안", cls: "skip", text: "해당 없음", hidden: true };
    if (st.fix_show && p) {
      f = p.status === "proposed" ? { key: "fix", label: "수정안", cls: "now", text: "diff 검토 대기" }
                                  : { key: "fix", label: "수정안", cls: "done", text: "승인 · " + who(p.decided_by) };
    }
    out.push(f);
    let r = { key: "apply", label: "반영", cls: f.cls === "skip" ? "skip" : "wait", text: f.cls === "skip" ? "해당 없음" : "승인 뒤" };
    if (p && p.status === "committing") r = { key: "apply", label: "반영", cls: "run", text: "커밋·push 중" };
    else if (p && p.status === "approved") r = { key: "apply", label: "반영", cls: "now", text: "직접 커밋 뒤 기록" };
    else if (p && p.status === "committed") {
      if (d.state === "preview_wait" || d.state === "deploy_wait") r = { key: "apply", label: "반영", cls: "run", text: DEP_STATE[d.state] };
      else if (d.state === "deployed") r = { key: "apply", label: "반영", cls: "done", text: d.target === "all" ? "모든 대학 패치함" : "해당 대학 적용함" };
      else if (d.state === "previewed" && d.ok) r = { key: "apply", label: "반영", cls: "now", text: "미리 보기 확인" };
      else r = { key: "apply", label: "반영", cls: st.deploy_enabled && !posted ? "now" : "done", text: "커밋됨 " + String(p.commit_id).slice(0, 8) };
    }
    if (!st.fix_show) r = { key: "apply", label: "반영", cls: "skip", text: "해당 없음", hidden: true };
    out.push(r);
    const blockedByFlow = f.cls === "now" || f.cls === "run" || r.cls === "run";
    out.push({ key: "reply", label: "답변", cls: posted ? "done" : busy(st.reply_job) ? "run" : a && a.reply_md && !blockedByFlow ? "now" : "wait",
               text: posted ? hm(st.reply_posted.at) + " 등록" : busy(st.reply_job) ? "반영 내용으로 작성 중" : st.reply_redraft ? "새 초안 — 다시 등록 필요"
                   : p && p.reply_md ? "반영 내용 기준 초안" : a && a.reply_md ? "초안 있음" : "초안 없음" });
    return out;
  }

  // 탭: work(분석·수정안·소스 반영) / reply(답변). 직접 고른 탭이 없으면 지금 할 일이 있는 쪽
  function autoTab(st) {
    const ss = steps(st), w = ss.slice(0, 3), r = ss[3];
    if (w.some(s => s.cls === "run")) return "work";
    if (r.cls === "run") return "reply";
    if (w.some(s => s.cls === "now")) return "work";
    return r.cls === "now" || r.cls === "done" ? "reply" : "work";
  }
  // 탭 세 개: origin(문의 원문 · 슬랙 댓글 · 댓글 남기기) / work(분석 · 수정안 · 반영) / coach(ai-coach 처리 기록)
  // 직접 고른 탭이 없으면 상황에 맞는 탭이 열린다:
  //   분석 쪽에서 지금 일이 돌고 있거나 사람이 눌러야 할 것(수정안 검토 · 반영)이 있으면 분석,
  //   사람이 처리한 기록이 있으면 처리 기록, 그 밖에는(아직 분석 전이거나 분석만 끝난 티켓) 문의 · 댓글
  function curTab(st) {
    const t = tabs[S.sel];
    if (t && t !== "reply") return t;
    const w = steps(st).slice(0, 3);
    if (w.some(s => s.cls === "run") || w.some(s => s.cls === "now" && s.key !== "analysis")) return "work";
    return (st.coach || []).length || (st.commits || []).length ? "coach" : "origin";
  }
  function tabsHtml(st, ss) {
    const w = ss.slice(0, 3), cur = curTab(st);
    const lead = w.find(s => s.cls === "run") || w.find(s => s.cls === "now");
    const co = st.coach || [], th = threads[S.sel] || { loading: true, comments: [] };
    const tab = (key, icon, label, badge, cls) => `<button type="button" role="tab" aria-selected="${cur === key}" class="sa-tab${cur === key ? " on" : ""}" data-tab="${key}">
        <span class="sa-tab-i">${icon}</span><span class="sa-tab-l">${label}</span>${badge ? `<span class="sa-tab-b ${cls || ""}">${h(badge)}</span>` : ""}</button>`;
    return `<div class="sa-tabs" role="tablist">
      ${tab("origin", "💬", "문의 · 댓글", th.loading && !th.comments.length ? "…" : String(th.comments.length), "")}
      ${tab("work", "🔎", st.fix_show ? "분석 · 수정안" : "분석", lead ? lead.text : w[0].cls === "done" ? "✓" : "", lead ? lead.cls : "ok")}
      ${tab("coach", "🧠", "처리 기록", co.length ? (co[0].user_name || "?") + (co.length > 1 ? ` 외 ${co.length - 1}` : "") : (st.commits || []).length ? "커밋 " + st.commits.length : "없음", co.length || (st.commits || []).length ? "ok" : "")}
    </div>`;
  }

  function nextLine(st, ss) {
    const run = ss.find(s => s.cls === "run");
    if (run) {
      const j = [st.job, st.commit_job, st.deploy_job, st.reply_job].find(x => x && x.status === "running" && x.progress);
      return `<div class="sa-next run"><div class="sa-next-txt"><b>진행 중</b>${h(run.label)} — ${h(j ? j.progress : run.text)}</div></div>`;
    }
    const now = ["fix", "apply", "analysis"].map(k => ss.find(s => s.key === k)).find(s => s && s.cls === "now");
    if (!now) {
      return st.reply_posted && !st.reply_redraft ? `<div class="sa-next ok"><div class="sa-next-txt"><b>완료</b>답변을 등록한 티켓입니다.</div></div>` : "";
    }
    const msg = { fix: "수정안(diff)을 확인하고 승인하거나 반려하세요.", apply: st.proposal && st.proposal.status === "approved" ? "직접 커밋한 뒤 커밋 아이디를 기록하세요." : "커밋됐습니다. 적용 범위를 고르세요. 적용이 끝나면 완료 답변이 자동으로 만들어집니다.",
                  reply: st.reply_redraft ? "코드 적용 뒤 완료 답변 초안이 새로 만들어졌습니다. 확인·수정하고 다시 등록하세요." : "답변 초안을 확인·수정하고 등록하세요.", analysis: "아직 분석하지 않은 티켓입니다. ① 분석에서 [분석 요청] 을 누르거나, 위의 명령을 복사해 내 PC 에서 처리하세요." }[now.key];
    return `<div class="sa-next"><div class="sa-next-txt"><b>지금 할 일</b>${h(msg)}</div>
      ${now.key === "apply" ? `<button type="button" class="sa-btn primary" data-goto="${now.key}">${h(now.label)}(으)로 이동</button>` : ""}</div>`;
  }

  function card(key, title, badge, body) {
    return `<section class="sa-card" id="card-${key}"><header class="sa-card-head"><h3>${title}</h3>${badge || ""}</header><div class="sa-card-body">${body}</div></section>`;
  }
  function fold(key, title, inner, open) {
    const o = (opened[S.sel] && opened[S.sel][key] != null) ? opened[S.sel][key] : !!open;
    return `<details class="sa-fold" data-key="${key}"${o ? " open" : ""}><summary>${title}</summary>${inner}</details>`;
  }
  function jobLine(job, kind) {
    if (!job || job.status === "done") return "";
    const t = JOBTXT[kind];
    const label = { queued: t + " 대기 중", running: t + " 중", failed: t + " 실패", cancelled: t + " 취소됨" }[job.status] || job.status;
    const extra = job.status === "running" && job.progress ? " — " + job.progress : job.status === "failed" && job.error ? " — " + job.error : "";
    return `<div class="sa-job${job.status === "failed" ? " failed" : ""}">${h(label + extra)}</div>`;
  }

  // ① 분석: 요약과 원인은 짧게. 자세한 것은 접어 둔다
  // 새 티켓을 ai-coach 처리 기록과 대조한 결과: 갈래와 근거가 된 기록
  function matchBox(st) {
    const m = st.match;
    if (!m) return "";
    const r = m.run, hit = m.route !== "none";
    const auto = ["answer", "action", "code", "text"].includes(m.route);
    return `<div class="sa-match ${auto ? "auto" : hit ? "hit" : "none"}">
      <div class="sa-match-h"><b>처리 기록 대조</b><span class="sa-chip">${h(m.label)}</span>${hit ? `<span class="sa-why">신뢰도 ${Number(m.conf).toFixed(2)}</span>` : ""}</div>
      ${r ? `<div class="sa-line">근거 기록: <b>${h((r.school ? "[" + r.school + "] " : "") + r.title)}</b> <span class="sa-why">${h([r.handling, r.topic, r.by, r.at].filter(Boolean).join(" · "))}</span> <a href="coach.php">처리 기록 보기 →</a></div>` : ""}
      ${m.reason ? `<div class="sa-line sa-why">${h(m.reason)}</div>` : ""}
      ${auto && m.route !== "answer" ? `<div class="sa-line sa-why">자동화 후보로 시험 채널에 알렸습니다. 아직 자동으로 실행하지 않습니다.</div>` : ""}
      ${!hit ? `<div class="sa-line sa-why">같은 처리 기록이 없습니다. [문의 · 댓글] 탭의 "내 PC 에서 처리" 로 처리하면 기록이 쌓여 다음부터 대조됩니다.</div>` : ""}
    </div>`;
  }

  function analysisCard(st) {
    const a = st.analysis, rq = st.request || {};
    let b = jobLine(st.job, "triage");
    if (a && a.rejected_at) b += `<div class="sa-job failed">반려된 분석입니다 — ${h(who(a.rejected_by))}${a.reject_reason ? ": " + h(a.reject_reason) : ""}</div>`;
    if (!busy(st.job) && (!a || a.rejected_at)) b += requestRow(st);
    if (a) b += matchBox(st);
    if (a) {
      // 화면에는 요약 세 줄과 원인 한 줄만. 나머지는 "분석 자세히" 에 접어 둔다
      const sum = String(a.summary_md || "").split(/\r?\n/).filter(x => x.trim());
      b += bullets(sum.slice(0, 3).join("\n"));
      b += `<div class="sa-sub">원인</div>`;
      b += `<div class="sa-line sa-brief">${h(brief(a.cause_md, 170) || "아직 없습니다.")}</div>
        <div class="sa-line sa-why">문의 글과 과거 사례 기준입니다(소스는 보지 않습니다).</div>`;
      let full = sum.length > 3 ? `<div class="sa-sub">요약 전체</div>${bullets(a.summary_md)}` : "";
      if (String(a.cause_md || "").split(/\r?\n/).filter(x => x.trim()).length > 1) full += `<div class="sa-sub">원인 추정</div>${bullets(a.cause_md)}`;
      if (a.action_md) full += `<div class="sa-sub">조치(담당자가 할 일)</div>${bullets(a.action_md)}`;
      if (full) b += fold("more", "분석 자세히", full, !st.fix_show);
    }
    if (a && a.questions && a.questions.length) b += fold("q", `문의에 없어 확인이 필요한 정보 (${a.questions.length})`, `<ul>${a.questions.map(q => `<li>${h(q)}</li>`).join("")}</ul>`);
    if (a && a.ask_md) {
      b += fold("ask", "요청자에게 물을 내용", `<div class="sa-pre">${h(a.ask_md)}</div>
        <div class="sa-bar"><button type="button" class="sa-btn" data-do="ask-use">답변 칸에 넣기</button></div>`);
    }
    const sim = (st.similar || []).filter(s => Number(s.rank) > 0);
    const shown = sim.length ? sim : (st.similar || []).slice(0, 5);
    if (shown.length) {
      b += fold("sim", `비슷한 과거 문의 (${shown.length})`, `<ol class="sa-sim">${shown.map(s => {
        const url = SA_LIST_URL ? SA_LIST_URL + "?record_id=" + encodeURIComponent(s.id) : "";
        return `<li>${url ? `<a href="${h(url)}" target="_blank" rel="noopener">${h(s.title || s.id)}</a>` : h(s.title || s.id)}
          <span class="m">${h(s.board || "")}${s.status ? " · " + h(s.status) : ""}${s.done ? " · 완료 " + h(s.done) : ""}</span>
          ${s.why_similar ? `<div class="m">${h(s.why_similar)}</div>` : ""}${s.resolution ? `<div>처리 내용: ${h(s.resolution)}</div>` : ""}</li>`;
      }).join("")}</ol>`);
    }
    const reject = a && !a.rejected_at ? '<button type="button" class="sa-btn sm" data-do="reject" title="이 분석을 쓰지 않는다고 표시합니다(지표에 남습니다)">분석 반려</button>' : "";
    return card("analysis", "① 분석", reject, b);
  }

  // 패치를 파일별로 나누고 줄 번호를 붙인다
  function parseDiff(diff) {
    const files = [];
    let f = null, o = 0, n = 0;
    String(diff || "").split("\n").forEach(l => {
      let m;
      if ((m = /^diff --git a\/(.+?) b\/(.+)$/.exec(l)) || (m = /^Index: (.+)$/.exec(l))) {
        f = { name: m[2] || m[1], rows: [], a: 0, d: 0 }; files.push(f); return;
      }
      if (!f) { if (/^--- /.test(l)) { f = { name: l.slice(4).replace(/^a\//, "").split("\t")[0], rows: [], a: 0, d: 0 }; files.push(f); } return; }
      if ((m = /^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@/.exec(l))) { o = +m[1]; n = +m[2]; f.rows.push({ t: "h", text: l }); return; }
      if (!f.rows.length) return;                    // 파일 머리(index, ---, +++, mode …)
      if (l[0] === "+") { f.rows.push({ t: "a", n: n++, text: l.slice(1) }); f.a++; }
      else if (l[0] === "-") { f.rows.push({ t: "d", o: o++, text: l.slice(1) }); f.d++; }
      else if (l[0] === "\\") f.rows.push({ t: "h", text: l });
      else if (l !== "" || f.rows.length) f.rows.push({ t: "c", o: o++, n: n++, text: l.slice(1) });
    });
    files.forEach(x => { while (x.rows.length && x.rows[x.rows.length - 1].t === "c" && x.rows[x.rows.length - 1].text === "") x.rows.pop(); });
    return files;
  }
  function diffHtml(p) {
    const files = parseDiff(p.diff);
    if (!files.length) return `<pre class="sa-pre sa-mono">${h(p.diff)}</pre>`;
    const info = {};
    (p.files || []).forEach(f => { info[f.file] = f.csms45; });
    const name = f => { const i = f.name.lastIndexOf("/"); return `<span class="sa-file-dir">${h(f.name.slice(0, i + 1))}</span><span class="sa-file-name">${h(f.name.slice(i + 1))}</span>`; };
    const stat = f => `<span class="sa-file-stat"><span class="sa-add">+${f.a}</span> <span class="sa-del">-${f.d}</span></span>`;
    const toc = `<div class="sa-diff-sum"><div class="sa-diff-sum-h"><b>변경 파일 ${files.length}개</b>
        <span class="sa-add">+${files.reduce((n, f) => n + f.a, 0)}</span> <span class="sa-del">-${files.reduce((n, f) => n + f.d, 0)}</span></div>
      ${files.length > 1 ? `<ol class="sa-diff-toc">${files.map((f, i) => `<li><span class="sa-file-no">${i + 1}</span>${name(f)}${stat(f)}</li>`).join("")}</ol>` : ""}</div>`;
    return toc + files.map((f, i) => `<details class="sa-file" open><summary><span class="sa-file-no" title="${files.length}개 중 ${i + 1}번째 파일">${i + 1}/${files.length}</span>${name(f)}
        ${info[f.name] ? `<span class="sa-chip">${h(CSMS[info[f.name]] || info[f.name])}</span>` : ""}${stat(f)}</summary>
      <div class="sa-diff"><table>${f.rows.map(r => r.t === "h"
        ? `<tr class="h"><td class="n"></td><td class="n"></td><td class="c">${h(r.text)}</td></tr>`
        : `<tr class="${r.t}"><td class="n">${r.o || ""}</td><td class="n">${r.n || ""}</td><td class="c">${r.t === "a" ? "+" : r.t === "d" ? "-" : " "}${h(r.text)}</td></tr>`).join("")}</table></div></details>`).join("");
  }

  // ② 수정안: diff 를 보고 승인·반려
  function fixCard(st) {
    if (!st.fix_show) return st.fix_why ? `<div class="sa-line sa-why">수정안 없음 — ${h(st.fix_why)}</div>` : "";
    const p = st.proposal;
    let b = "";
    let badge = "";
    if (p) {
      const ci = p.commit_info || {};
      const where = p.base === "csms45" ? "csms45(공통 소스)" : (p.school || "이 대학") + " 저장소";
      const label = { proposed: ["검토 대기", "warn"], committing: ["코드 반영 중", ""], approved: ["승인(직접 커밋)", "ok"], rejected: ["반려", "bad"], committed: ["승인 · 반영됨", "ok"], blocked: ["수정안 없음", "bad"] }[p.status] || [p.status, ""];
      badge = `<span class="sa-chip ${label[1]}">${h(label[0])}</span><span class="sa-note">기준 ${h(p.revision || "-")} · 반영할 곳: ${h(where)}</span>`;
      b += bullets(p.summary_md);
      (p.lint || []).forEach(l => { b += `<div class="sa-line sa-err">${h(l)}</div>`; });
      if (p.diff) {
        b += diffHtml(p) + `<div class="sa-line sa-why"><a href="${API}?r=patch&id=${encodeURIComponent(p.request_id)}">패치 파일 받기</a>${p.diff_cut ? " · 화면에는 앞부분만 보입니다" : ""}</div>`;
      }
      if (ci.state === "failed") b += `<div class="sa-job failed">코드 반영 실패 — ${h(ci.summary || "")}${ci.output ? `<pre class="sa-pre sa-mono">${h(ci.output)}</pre>` : ""}</div>`;
      if (p.status === "proposed" || p.status === "rejected") {
        const bot = st.commit_enabled && p.vcs === "git";
        const msg = fixMsgs[S.sel] != null ? fixMsgs[S.sel] : (p.commit_msg || "");
        b += `<div class="sa-approve">
          ${bot ? `<label>커밋 메시지 (끝에 #bugfix · #improve · #security)</label>
            <input type="text" class="sa-in wide" id="fix-msg" maxlength="300" value="${h(msg)}">` : `<div class="sa-line sa-why">${p.vcs === "svn" ? "svn 대학이라" : "봇 커밋이 꺼져 있어"} 승인한 뒤 패치를 받아 직접 커밋합니다.</div>`}
          <div class="sa-bar">
            <button type="button" class="sa-btn primary big" data-do="fix-approve" ${(p.lint || []).length ? "disabled" : ""}
              title="${h(bot ? "이 diff 그대로 " + where + " 에 워커가 커밋·push 합니다. 완료 답변은 코드 적용이 끝난 뒤 자동으로 만들어집니다" : "이 수정안으로 진행한다고 확정합니다")}">${bot ? "승인하고 코드 반영" : "승인"}</button>
            ${p.status === "proposed" ? '<button type="button" class="sa-btn danger" data-do="fix-reject">반려</button>' : ""}
          </div></div>`;
      }
    }
    return card("fix", "② 수정안", badge, b);
  }

  // ③ 반영: 커밋 → 해당 대학 적용 · 모든 대학 긴급 패치
  function applyCard(st) {
    const p = st.proposal;
    if (!st.fix_show || !p || !["committing", "approved", "committed"].includes(p.status)) return "";
    const ci = p.commit_info || {}, d = p.deploy || {};
    let b = "";
    if (p.status === "committing") {
      b += `<div class="sa-job">워커가 커밋·push 하는 중${st.commit_job && st.commit_job.progress ? " — " + h(st.commit_job.progress) : ""}</div>`;
    } else if (p.status === "approved") {
      b += `<div class="sa-line">승인했습니다(${h(who(p.decided_by))}). 패치를 받아 직접 커밋한 뒤 기록하세요.</div>
        <div class="sa-bar"><input type="text" class="sa-in" id="commit-in" maxlength="40" placeholder="${p.vcs === "svn" ? "커밋한 리비전 (예: r1234)" : "커밋 아이디"}">
          <button type="button" class="sa-btn primary" data-do="fix-commit">커밋 기록</button></div>`;
    } else {
      const repo = ci.target === "school" || p.base !== "csms45" ? (p.school || "대학") + " 저장소" : "csms45";
      b += `<div class="sa-line">${ci.practice ? '<span class="sa-chip warn">연습 — 가짜 커밋</span>' : ""}<span class="sa-chip ok">커밋됨</span>
        <button type="button" class="sa-loc" data-copy="${h(p.commit_id)}" title="눌러서 복사">${h(String(p.commit_id).slice(0, 10))}</button>
        ${h(repo)}${ci.branch ? " · " + h(ci.branch) : ""} · ${h(who(p.decided_by))}${ci.manual ? " (직접 커밋)" : ""}</div>`;
      const rec = ci.record;
      if (rec) {
        b += `<div class="sa-line"><span class="sa-chip ${rec.state === "ok" ? "ok" : rec.state === "failed" ? "bad" : ""}">지식방 ${{ ok: "기록함", failed: "기록 실패", off: "기록 안 함" }[rec.state]}</span>
          ${rec.state === "ok" ? "" : `<span class="sa-why">직접 기록: 그 저장소에서</span> <button type="button" class="sa-loc" data-copy="/know-record ${h(String(p.commit_id).slice(0, 10))}" title="눌러서 복사">/know-record ${h(String(p.commit_id).slice(0, 10))}</button>`}</div>`;
        if (rec.summary) b += fold("rec", "지식방 기록 결과", `<div class="sa-pre">${h(rec.summary)}</div>`, rec.state === "failed");
      } else if (ci.manual) {
        b += `<div class="sa-line sa-why">직접 커밋한 건은 기존 절차(/commit-lxp, /know-record)로 지식방에 기록하세요.</div>`;
      }
      if (!st.deploy_enabled) {
        b += `<div class="sa-line sa-why">적용·긴급 패치 버튼은 꺼져 있습니다. 정기 병합(/source-merge)이나 기존 절차로 반영하세요.</div>`;
      } else {
        const canAll = p.base === "csms45" && p.vcs === "git";
        const wait = d.state === "preview_wait" || d.state === "deploy_wait";
        const canRun = d.state === "previewed" && d.ok && d.commit === p.commit_id;
        b += `<div class="sa-line sa-why">적용하지 않으면 이 커밋은 정기 병합 때 나갑니다. 지금 내보내려면 범위를 고르세요(먼저 미리 보기를 하고, 확인한 뒤에 실행됩니다).</div>
          <div class="sa-bar">
            <button type="button" class="sa-btn" data-do="dep-preview" data-target="one" ${wait ? "disabled" : ""}
              title="이 대학 하나만: 커밋을 이 대학 저장소에 병합할 수 있는지, 운영에 올라갈 파일이 무엇인지 먼저 봅니다">적용(해당 대학에만)</button>
            <button type="button" class="sa-btn" data-do="dep-preview" data-target="all" ${wait || !canAll ? "disabled" : ""}
              title="${h(canAll ? "등록된 모든 LXP 대학(deploy-lxp-projects): 병합할 수 있는지와 올라갈 파일을 먼저 봅니다" : "이 대학 저장소에만 해당하는 수정이라 모든 대학에는 낼 수 없습니다")}">모든 대학에 긴급 패치</button>
          </div>`;
        if (d.state) {
          b += `<div class="sa-line" style="margin-top:12px"><span class="sa-chip ${d.state === "deployed" ? "ok" : d.state === "failed" || (d.state === "previewed" && !d.ok) ? "bad" : ""}">${h(DEP_TARGET[d.target] || DEP_TARGET.one)} · ${h(DEP_STATE[d.state] || d.state)}</span> ${h(d.summary || "")}</div>`;
          if (d.output) b += fold("depout", "실행 결과", `<pre class="sa-pre sa-mono">${h(d.output)}</pre>`, d.state === "previewed" || d.state === "failed");
          if (canRun) b += `<div class="sa-bar"><button type="button" class="sa-btn primary big" data-do="dep-run" data-target="${h(d.target || "one")}">확인하고 실행 — ${h(DEP_TARGET[d.target] || DEP_TARGET.one)}</button></div>`;
        }
      }
    }
    if (st.practice && (ci.practice || p.status === "approved") && p.status !== "committing") {
      b += `<div class="sa-bar"><span class="sa-grow"></span><button type="button" class="sa-btn" data-do="practice-reset" title="연습으로 진행한 승인·가짜 커밋·가짜 적용을 지우고 수정안을 다시 검토 대기로 돌립니다">연습 되돌리기</button></div>`;
    }
    return card("apply", "③ 반영", "", b);
  }

  // 처리 지침·서버 조치(해당하는 티켓만)
  function playbookBox(st) {
    const p = st.playbook;
    if (!p) return "";
    const args = Object.keys(p.args || {}).map(k => `${h(k)}=${h(p.args[k])}`).join(", ");
    let o = `<div class="sa-approve" style="margin:0 0 10px"><div class="sa-line">처리 지침 <b>${h(p.name)}</b> <span class="sa-chip">${h(PB_KIND[p.kind] || p.kind)}</span>
      <span class="sa-chip">맞는 정도 ${Math.round((Number(p.conf) || 0) * 100)}%</span>${p.auto_ready ? ' <span class="sa-chip ok">봇이 스스로 답변</span>' : ""}</div>`;
    if (args) o += `<div class="sa-line sa-why">인자: ${args}</div>`;
    if (p.errors && p.errors.length) o += `<div class="sa-line sa-err">인자 확인 실패 — ${p.errors.map(h).join(" / ")}</div>`;
    if (p.kind === "action" && st.action_mode && st.action_mode !== "off") {
      const a = st.action, pre = a && a.preview, res = a && a.result;
      const canRun = p.ok && st.school && st.school.status === "confirmed";
      if (a) o += `<div class="sa-line"><span class="sa-chip ${a.state === "done" ? "ok" : a.state === "failed" ? "bad" : ""}">조치 ${h(ACT_STATE[a.state] || a.state)}</span>
        <span class="sa-chip">${a.target === "ops" ? "운영 1번 서버" : "테스트 서버"}</span> ${h((pre && pre.server) || "")}</div>`;
      if (pre) {
        if (pre.summary) o += `<div class="sa-line">${h(pre.summary)}</div>`;
        if (pre.command) o += `<code class="sa-cmd">${h(pre.command)}</code>`;
        if (pre.lines && pre.lines.length) o += `<div class="sa-actlines">${pre.lines.map(l => `<div class="${l.restore ? "r" : ""}"><span class="no">${l.no}</span>${h(l.text)}${l.restore ? "   ← 주석을 풉니다" : ""}</div>`).join("")}</div>`;
        (pre.notes || []).forEach(n => { o += `<div class="sa-line sa-err">${h(n)}</div>`; });
      }
      if (res) {
        if (res.summary) o += `<div class="sa-line"><b>실행</b> ${h(res.summary)}</div>`;
        if (res.verify_summary) o += `<div class="sa-line"><b>확인</b> ${h(res.verify_summary)}</div>`;
        if (res.output) o += `<pre class="sa-pre sa-mono">${h(res.output)}</pre>`;
      }
      const waiting = a && ["preview_wait", "apply_wait", "verify_wait"].includes(a.state);
      const canApply = st.action_mode === "apply" && a && a.state === "previewed" && pre && pre.changed;
      o += `<div class="sa-bar"><button type="button" class="sa-btn" data-do="act-preview" ${waiting || !canRun ? "disabled" : ""}
          title="서버에 접속해 무엇을 바꿀지 읽어 옵니다. 아무것도 바꾸지 않습니다">${a ? "다시 미리 보기" : "조치 미리 보기"}</button>
        ${st.action_mode === "apply" ? `<button type="button" class="sa-btn primary" data-do="act-apply" ${canApply ? "" : "disabled"}>실행</button>` : `<span class="sa-why">지금은 미리 보기만 허용돼 있습니다</span>`}</div>`;
    } else if (p.command) {
      o += `<div class="sa-line sa-why">실행할 명령(봇은 실행하지 않습니다)</div><code class="sa-cmd">${h(p.command)}</code>
        <div class="sa-bar"><button type="button" class="sa-btn" data-copy="${h(p.command)}">명령 복사</button></div>`;
    }
    if (p.kind === "fix" && p.guide) o += `<div class="sa-line sa-why">${h(p.guide)}</div>`;
    if (p.doc_md) o += fold("pb-doc-" + p.id, "자동화 문서(md)", `<div class="sa-md">${md(p.doc_md)}</div>`, false);
    return o + "</div>";
  }

  // 티켓 머리 바로 아래: 개발자 PC 의 Claude Code 에 붙여 넣을 명령. 처리하면 그 기록이 "처리 기록" 에 쌓인다
  function coachBar(st) {
    const url = st.ticket_url || (SA_LIST_URL ? SA_LIST_URL + "?record_id=" + encodeURIComponent(S.sel) : S.sel);
    return `<div class="sa-coach">
      <span class="sa-coach-h">내 PC 에서 처리</span>
      <code class="sa-loc sa-grow">/ai-coach ${h(url)}</code>
      <button type="button" class="sa-btn primary" data-do="coach" title="내 PC 의 Claude Code 에 붙여 넣으면 이 티켓을 분석합니다. 처리한 내용은 처리 기록에 쌓입니다">명령 복사</button>
    </div>`;
  }

  // 문의 탭: 이 티켓에 붙은 커밋(있을 때만). 누르면 변경 내용 화면이 열린다. 커밋을 붙이는 칸은 [처리 기록] 탭에 있다
  function commitBar(st) {
    const list = commitList(st);
    if (!list.length) return "";
    return `<div class="sa-coach sa-cbar">
      <span class="sa-coach-h">🔗 처리한 커밋</span>
      ${list.map(c => commitChip(c, 10)).join("")}
      <span class="sa-why sa-grow">누르면 변경 내용을 봅니다</span>
    </div>`;
  }

  // 이 티켓의 커밋 전부: 티켓에 직접 붙인 것 + ai-coach 처리 기록에만 붙어 있는 것
  function commitList(st) {
    const tc = (st.commits || []).map(c => ({ key: "tc-" + c.id, commit_id: c.commit_id, repo: c.commit_repo, diff: c.diff, cut: c.diff_cut, note: c.note, by: c.user_name, at: c.updated_at, compare: c.compare }));
    const runs = (st.coach || []).filter(r => r.commit_id && !tc.some(c => c.commit_id === r.commit_id))
      .map(r => ({ key: "run-" + r.id, commit_id: r.commit_id, repo: r.commit_repo, diff: r.commit_diff, cut: r.commit_diff_cut, note: "", by: r.commit_by || r.user_name, at: r.commit_at || r.updated_at, compare: r.compare }));
    return tc.concat(runs);
  }
  function commitChip(c, len) {
    return `<button type="button" class="sa-chip ${c.diff ? "ok" : ""} sa-mono sa-cid" data-diff="${h(c.key)}" title="${h(c.diff ? "변경 내용 보기" : "아이디만 있고 변경 내용(diff)은 저장되지 않았습니다")}">${h(len ? String(c.commit_id).slice(0, len) : c.commit_id)}</button>`;
  }

  // 커밋 변경 내용 화면. 서버는 저장소에 닿지 않으므로, 커밋을 붙일 때 함께 저장된 diff 를 보여 준다
  function showCommit(key) {
    const c = S.st && commitList(S.st).find(x => x.key === key);
    if (!c) return;
    let dlg = $("sa-dlg");
    if (!dlg) {
      dlg = document.createElement("dialog");
      dlg.id = "sa-dlg"; dlg.className = "sa-dlg";
      (document.querySelector(".sa-body") || document.body).appendChild(dlg);
      dlg.addEventListener("click", e => { if (e.target === dlg || e.target.closest("[data-close]")) dlg.close(); });
    }
    const files = c.diff ? parseDiff(c.diff) : [];
    const sum = files.length ? `파일 ${files.length}개 · <span class="sa-add">+${files.reduce((n, f) => n + f.a, 0)}</span> <span class="sa-del">-${files.reduce((n, f) => n + f.d, 0)}</span>` : "";
    dlg.innerHTML = `<header class="sa-dlg-h">
        <b class="sa-mono">${h(c.commit_id)}</b>
        ${c.repo ? `<span class="sa-chip" title="${h(c.repo)}">${h(String(c.repo).replace(/^.*[\/]/, "").replace(/\.git$/, ""))}</span>` : ""}
        <span class="sa-why">${h([c.by, hm(c.at)].filter(Boolean).join(" · "))}${sum ? " · " + sum : ""}</span>
        <span class="sa-grow"></span>
        <button type="button" class="sa-btn sm" data-copy="${h(c.commit_id)}">아이디 복사</button>
        <button type="button" class="sa-btn sm" data-close="1">닫기</button>
      </header>
      <div class="sa-dlg-b">
        ${c.note ? `<div class="sa-line">${h(c.note)}</div>` : ""}
        ${compareBox({ compare: c.compare })}
        ${c.cut ? '<div class="sa-line sa-why">변경 내용이 길어 앞부분만 보여 줍니다.</div>' : ""}
        ${c.diff ? diffHtml({ diff: c.diff })
          : `<div class="sa-blank">이 커밋은 아이디만 저장되어 있어 변경 내용을 보여 줄 수 없습니다.<br>
             /commit-lxp · /know-record · ai-coach 로 붙인 커밋은 변경 내용이 함께 저장됩니다.<br>
             직접 적은 커밋은 [처리 기록] 탭에서 같은 아이디로 diff 를 붙여 넣어 다시 저장하면 여기에 나옵니다.</div>`}
      </div>`;
    if (!dlg.open) dlg.showModal();
    dlg.scrollTop = 0;
  }

  // 슬랙 티켓 스레드의 실제 댓글. 티켓을 고를 때 한 번 읽어 두고(읽기만) [새로 고침] 으로 다시 읽는다
  const threads = {};
  function loadComments(id, force) {
    if (!id || (threads[id] && !force)) return;
    threads[id] = { loading: true, comments: (threads[id] || {}).comments || [] };
    get("r=comments&id=" + encodeURIComponent(id))
      .then(d => { threads[id] = { ok: !!d.ok, why: d.why || "", comments: d.comments || [] }; })
      .catch(e => { threads[id] = { ok: false, why: e.message, comments: [] }; })
      .then(() => { if (S.sel === id) paintTicket(); });
  }

  // 글에 마크다운 표시(코드 블록, `코드`, **굵게**, 목록, 제목)가 있으면 마크다운으로, 없으면 줄바꿈·들여쓰기를 그대로 보여 준다.
  // 문의 원문과 슬랙 댓글에 쓴다 — 글 안의 주소는 누를 수 있는 링크가 된다
  function rich(text, cls) {
    const t = String(text || "");
    return /```|`[^`\n]+`|\*\*[^*\n]+\*\*|^\s*(?:[-*•]|\d+[.)])\s+\S|^\s*#{1,6}\s+\S/m.test(t)
      ? `<div class="sa-md ${cls || ""}">${md(t, true)}</div>` : `<div class="sa-pre ${cls || ""}">${linkify(t)}</div>`;
  }

  // 문의 탭: 원문과 슬랙에서 실제로 주고받은 댓글
  function originCard(st) {
    const rq = st.request || {}, t = threads[S.sel] || { loading: true, comments: [] };
    const n = t.comments.length;
    const list = n ? `<ol class="sa-thread">${t.comments.map(c => `<li><div class="sa-thread-h"><b>${h(c.who)}</b><span>${h(c.at)}</span></div>
        ${rich(c.text, "sa-thread-t")}</li>`).join("")}</ol>`
      : `<div class="sa-line sa-why">${t.loading ? "슬랙에서 댓글을 읽는 중…" : t.ok ? "아직 댓글이 없습니다." : h(t.why || "댓글을 읽지 못했습니다.")}</div>`;
    const id = S.sel, a = st.analysis || {}, co = (st.coach || [])[0] || {};
    const text = drafts[id] != null ? drafts[id] : "";
    const write = `<div class="sa-cm-write">${jobLine(st.reply_job, "reply")}${playbookBox(st)}
      <textarea class="sa-reply" id="reply" maxlength="${REPLY_MAX}" rows="${Math.min(14, Math.max(4, text.split("\n").length + 1))}" placeholder="이 티켓에 남길 댓글을 적으세요. 슬랙 티켓 스레드에 내 이름으로 달립니다.">${h(text)}</textarea>
      <div class="sa-bar">
        ${co.reply ? `<button type="button" class="sa-btn" data-do="cm-coach" title="ai-coach 처리 기록의 '고객 답변 요지'를 입력 칸에 넣습니다">처리 기록의 답변 요지 넣기</button>` : ""}
        ${a.reply_md ? `<button type="button" class="sa-btn" data-do="cm-ai" title="AI 가 만든 답변 초안을 입력 칸에 넣습니다">AI 초안 넣기</button>` : ""}
        ${st.proposal && st.proposal.status === "committed" ? `<button type="button" class="sa-btn" data-do="reply-make" ${busy(st.reply_job) ? "disabled" : ""}
          title="반영된 내용(커밋·적용 시각과 범위)으로 완료 답변 초안을 다시 만듭니다">반영 내용으로 초안 만들기</button>` : ""}
        <span class="sa-grow"></span>
        <button type="button" class="sa-btn primary big" data-do="cm-post" ${posting[id] ? "disabled" : ""}>${posting[id] ? "남기는 중…" : "댓글 남기기"}</button></div>
      <div class="sa-line sa-why">업무 화면의 댓글과 같습니다. 실제 슬랙 티켓에 내 이름으로 달리고, 남긴 뒤에는 슬랙에서 고치거나 지울 수 있습니다.</div></div>`;
    return card("origin", "문의 원문", "", rq.body ? rich(rq.body, "sa-origin") : '<div class="sa-line sa-why">원문이 없습니다.</div>')
      + coachBar(st) + commitBar(st)
      + card("thread", `슬랙 댓글 ${t.loading && !n ? "" : `(${n})`}`, `<span class="sa-grow"></span>
        <button type="button" class="sa-btn sm" data-do="thread-reload" ${t.loading ? "disabled" : ""} title="슬랙에서 댓글을 다시 읽습니다">${t.loading ? "읽는 중…" : "새로 고침"}</button>`, list + write);
  }

  // AI 가 제안한 수정과 실제 커밋의 비교(둘 다 있을 때만 서버가 계산해 준다)
  const CMP = { same: ["같음", "ok"], partial: ["일부 다름", "warn"], different: ["다름", "bad"], ai_only: ["AI 만 고침", "warn"], commit_only: ["커밋에만 있음", "warn"] };
  function compareBox(r) {
    const c = r.compare;
    if (!c) {
      if (r.diff && r.commit_id && !r.commit_diff) return `<div class="sa-line sa-why">커밋 ${h(String(r.commit_id).slice(0, 8))} 의 변경 내용이 없어 AI 제안과 비교하지 못합니다. 아래에 그 커밋의 diff 를 붙여 넣으면 비교합니다.</div>`;
      return "";
    }
    const v = CMP[c.verdict] || [c.verdict, ""];
    return `<div class="sa-cmp">
      <div class="sa-cmp-h"><b>AI 제안 ↔ 실제 커밋</b><span class="sa-chip ${v[1]}">${v[0]}</span><span class="sa-why">바뀐 줄 ${Math.round(c.similarity * 100)}% 일치</span></div>
      <table class="sa-cmp-t"><tbody>${c.files.map(f => { const fv = CMP[f.verdict] || [f.verdict, ""];
        return `<tr><td class="sa-mono">${h(f.file)}</td><td><span class="sa-chip ${fv[1]}">${fv[0]}</span></td><td class="sa-why">AI ${f.ai}줄 · 커밋 ${f.commit}줄 · 같은 줄 ${f.shared}</td></tr>`; }).join("")}</tbody></table>
    </div>`;
  }
  // 커밋 아이디·리비전 직접 적기(세션에서 커밋하지 않아 자동으로 붙지 않은 기록용). 눌러야 입력 칸이 열린다
  let commitOpen = 0;
  function commitBox(r) {
    if (commitOpen !== r.id) {
      return `<div class="sa-bar"><span class="sa-why sa-grow">${r.commit_id ? `커밋 ${h(r.commit_id)}${r.commit_by ? " · " + h(r.commit_by) + " 가 붙임" : ""}` : "아직 붙은 커밋이 없습니다. ai-coach 세션에서 커밋하면 자동으로 붙습니다."}</span>
        <button type="button" class="sa-btn sm" data-do="commit-open" data-run="${r.id}">${r.commit_id ? "커밋 고치기" : "커밋 직접 입력"}</button></div>`;
    }
    return `<div class="sa-commit">
      <div class="sa-sub">실제 커밋</div>
      <input type="text" class="sa-in sa-mono" id="commit-id" maxlength="41" placeholder="git 커밋 아이디(7자 이상) 또는 svn 리비전(r1234)" value="${h(r.commit_id || "")}">
      <textarea class="sa-reply sa-mono" id="commit-diff" rows="5" placeholder="(선택) 그 커밋의 diff 를 붙여 넣으면 AI 제안과 비교합니다 — git show <커밋> 또는 svn diff -c <리비전> 의 출력"></textarea>
      <div class="sa-bar"><span class="sa-why sa-grow">아이디를 비우고 저장하면 붙은 커밋을 지웁니다.</span>
        <button type="button" class="sa-btn sm" data-do="commit-cancel">닫기</button>
        <button type="button" class="sa-btn sm primary" data-do="commit-save" data-run="${r.id}">저장</button></div>
    </div>`;
  }

  // 티켓에 직접 붙인 커밋. ai-coach 없이 사람이 고쳐 커밋한 티켓에도 커밋 아이디·리비전을 남긴다(여러 개 가능)
  function ticketCommits(st) {
    const list = st.commits || [];
    const one = c => `<div class="sa-co-one">
        <div class="sa-co-who">${commitChip({ key: "tc-" + c.id, commit_id: c.commit_id, diff: c.diff }, 0)}${c.commit_repo ? ` <span class="sa-why">${h(String(c.commit_repo).replace(/^.*[\/]/, "").replace(/\.git$/, ""))}</span>` : ""} <b>${h(c.user_name || "?")}</b> <span class="sa-why">${h(hm(c.updated_at))}</span></div>
        ${c.note ? `<div class="sa-line">${h(c.note)}</div>` : ""}
        ${compareBox({ compare: c.compare })}
        ${c.diff ? fold("tc-diff-" + c.id, `커밋 내용(diff)${c.diff_cut ? " — 앞부분만" : ""}`, diffHtml({ diff: c.diff }), false) : ""}
        <div class="sa-bar"><span class="sa-why sa-grow">${c.diff ? "" : "변경 내용(diff)은 없습니다. 같은 아이디로 다시 저장하면서 diff 를 붙여 넣을 수 있습니다."}</span>
          ${c.diff ? `<button type="button" class="sa-btn sm" data-diff="tc-${c.id}">변경 내용 크게 보기</button>` : ""}
          <button type="button" class="sa-btn sm danger" data-do="tc-del" data-row="${c.id}">지우기</button></div>
      </div>`;
    const form = `<div class="sa-commit">
        <input type="text" class="sa-in sa-mono" id="tc-id" maxlength="41" placeholder="git 커밋 아이디(7자 이상) 또는 svn 리비전(r1234)">
        <input type="text" class="sa-in" id="tc-note" maxlength="300" placeholder="(선택) 메모 — 어떻게 처리했는지 한 줄">
        <textarea class="sa-reply sa-mono" id="tc-diff" rows="5" placeholder="(선택) 그 커밋의 diff — git show <커밋> 또는 svn diff -c <리비전> 의 출력"></textarea>
        <div class="sa-bar"><span class="sa-why sa-grow">ai-coach 를 쓰지 않고 처리했어도 남길 수 있습니다. 커밋이 여러 개면 하나씩 저장합니다.</span>
          <button type="button" class="sa-btn primary" data-do="tc-save">커밋 저장</button></div>
      </div>`;
    return card("tcommits", "🔗 이 티켓의 커밋", list.length ? `<span class="sa-chip ok">${list.length}개</span>` : "", list.map(one).join("") + form);
  }

  // 이 티켓을 사람이 ai-coach 로 처리한 기록. 있으면 티켓 맨 위에 바로 보인다(여러 사람이 처리했으면 최신 것이 펼쳐진다)
  function coachCard(st) {
    const runs = st.coach || [];
    if (!runs.length) return `<div class="sa-blank sa-co-none">아직 이 티켓을 ai-coach 로 처리한 기록이 없습니다.<br>[문의 · 댓글] 탭의 "내 PC 에서 처리" 명령을 복사해 내 PC 의 Claude Code 에 붙여 넣으면, 처리한 내용이 여기에 쌓입니다.</div>`;
    const sec = (title, text, kind) => text ? `<div class="sa-co-sec${kind ? " " + kind : ""}"><h4>${h(title)}</h4><div class="sa-md">${techify(md(kind && kind !== "reply" ? sentences(text) : text))}</div></div>` : "";
    const nfiles = d => { const n = parseDiff(d).length; return n ? ` — 파일 ${n}개` : ""; };
    const one = (r, i) => {
      const chips = [
        `<span class="sa-chip">${h(r.handling_label)}</span>`,
        r.source_label ? `<span class="sa-chip">${h(r.source_label)}</span>` : "",
        r.auto_label ? `<span class="sa-chip ${r.auto_level === "manual" ? "" : "ok"}" title="${h(r.auto_reason || "")}">${h(r.auto_label)}</span>` : "",
        `<span class="sa-chip ${r.resolved ? "ok" : "warn"}">${r.resolved ? "원인 확인됨" : "원인 추정"}</span>`,
        r.fixed ? `<span class="sa-chip ok">소스 수정함</span>` : "",
        r.commit_id ? `<button type="button" class="sa-chip ok sa-cid" data-diff="${(st.commits || []).filter(c => c.commit_id === r.commit_id).map(c => "tc-" + c.id)[0] || "run-" + r.id}" title="변경 내용 보기${r.commit_repo ? " — " + h(r.commit_repo) : ""}">커밋 ${h(String(r.commit_id).slice(0, 8))}</button>` : "",
        r.wrong ? `<span class="sa-chip bad" title="${h(r.wrong_note || "")}">틀림 표시됨${r.wrong_by ? " · " + h(r.wrong_by) : ""}</span>` : "",
      ].join("");
      const how = [r.route_label, r.db_queries ? `DB 조회 ${r.db_queries}회` : "", r.used_logs ? "로그 확인" : "", r.moodle_ver ? "무들 " + r.moodle_ver : ""].filter(Boolean).join(" · ");
      const inner = `<div class="sa-co-meta">${chips}</div>
        <div class="sa-line sa-why">주제: <b>${h(r.topic_label)}</b>${how ? " · " + h(how) : ""}</div>
        ${r.wrong && r.wrong_note ? `<div class="sa-line sa-co-wrong">틀린 점: ${h(r.wrong_note)}</div>` : ""}
        <div class="sa-co-secs">${sec("요약", r.summary, "sum")}${sec("원인", r.cause, "cause")}${sec("조치", r.resolution, "fixd")}${sec("고객 답변 요지", r.reply, "reply")}</div>
        ${compareBox(r)}
        ${r.diff ? fold("co-diff-" + r.id, `AI 가 제안한 수정(diff)${nfiles(r.diff)}${r.diff_cut ? " · 앞부분만" : ""}`, diffHtml({ diff: r.diff }), i === 0 && !r.commit_diff) : ""}
        ${r.commit_diff ? fold("co-cdiff-" + r.id, `실제 커밋 ${String(r.commit_id).slice(0, 8)}(diff)${nfiles(r.commit_diff)}${r.commit_diff_cut ? " · 앞부분만" : ""}`, diffHtml({ diff: r.commit_diff }), false) : ""}
        ${commitBox(r)}
        ${r.auto_steps || r.auto_reason ? fold("co-auto-" + r.id, "같은 문의가 다시 오면(자동화 판단 · 절차)",
            sec("자동화 판단", r.auto_reason) + sec("다시 쓸 수 있는 절차", r.auto_steps) + sec("티켓마다 달라지는 값", r.auto_params), false) : ""}
        ${(r.files || []).length || (r.queries || []).length ? fold("co-src-" + r.id, `본 파일 ${(r.files || []).length}개${(r.queries || []).length ? ` · 조회 ${r.queries.length}건` : ""}`,
            ((r.files || []).length ? `<pre class="sa-pre sa-mono">${h(r.files.join("\n"))}</pre>` : "") + (r.queries || []).map(q => `<pre class="sa-pre sa-mono">${h(q)}</pre>`).join(""), false) : ""}
        <div class="sa-bar"><span class="sa-why sa-grow">틀림으로 표시한 기록은 새 문의와 대조할 때 쓰지 않습니다.</span>
          <button type="button" class="sa-btn sm${r.wrong ? "" : " danger"}" data-do="coach-wrong" data-run="${r.id}" data-to="${r.wrong ? 0 : 1}">${r.wrong ? "틀림 표시 풀기" : "틀림으로 표시"}</button></div>`;
      const head = `<b>${h(r.user_name || "?")}</b> <span class="sa-why">${h(hm(r.updated_at))} 처리</span>`;
      return runs.length === 1 ? `<div class="sa-co-one"><div class="sa-co-who">${head}</div>${inner}</div>`
                               : `<details class="sa-co-one"${i === 0 ? " open" : ""}><summary class="sa-co-who">${head} <span class="sa-chip">${h(r.handling_label)}</span></summary>${inner}</details>`;
    };
    return card("coach", "🧠 ai-coach 처리 기록", `<span class="sa-chip ok">${runs.length === 1 ? "처리됨" : runs.length + "명이 처리"}</span>
      <a class="sa-co-all" href="coach.php" title="주제별 집계와 다른 티켓의 기록">전체 처리 기록 →</a>`, runs.map(one).join(""));
  }

  // ① 분석 카드 안의 [분석 요청]: 분석이 없거나 반려한 티켓에만 나온다(분석된 티켓을 다시 분석하는 칸은 없앴다)
  function requestRow(st) {
    const a = st.analysis;
    const off = !st.user_key || st.user_key === "off";
    const key = off ? "" : st.my_key ? "내 개인 Anthropic 키로 돌립니다."
              : st.user_key === "require" ? "개인 Anthropic 키가 없어 분석을 요청할 수 없습니다(EnvLog 의 AI 상자 → API 키에서 등록)."
              : "등록된 개인 Anthropic 키가 없어 워커 계정으로 돌립니다.";
    const keyUi = off ? "" : keyOpen
      ? `<div class="sa-bar"><input type="password" class="sa-in sa-grow" id="mykey" autocomplete="off" placeholder="sk-ant-… (Anthropic Console 에서 만든 API 키)">
          <button type="button" class="sa-btn primary" data-do="key-save">저장</button>
          ${st.my_key ? '<button type="button" class="sa-btn danger" data-do="key-remove">등록된 키 삭제</button>' : ""}
          <button type="button" class="sa-btn" data-do="key-open">닫기</button></div>
        <div class="sa-line sa-why">키는 암호화해 서버에만 저장되고 화면에 다시 나오지 않습니다. EnvLog 의 AI 상자에 등록하는 키와 같은 것입니다.</div>`
      : ` <button type="button" class="sa-btn sm" data-do="key-open">${st.my_key ? "내 API 키 바꾸기" : "내 API 키 등록"}</button>`;
    return `<div class="sa-bar">
        <span class="sa-why sa-grow">${a ? "반려한 분석입니다. 다시 분석할 수 있습니다." : "아직 분석하지 않은 티켓입니다(새 티켓은 처리 기록과 맞는 것만 자동으로 대조합니다). 요청하면 AI 가 문의 글과 과거 사례로 요약·원인·답변 초안을 만듭니다."}</span>
        <button type="button" class="sa-btn primary" data-do="reanalyze" ${busy(st.job) ? "disabled" : ""}>${a ? "다시 분석" : "분석 요청"}</button>
      </div>${off ? "" : `<div class="sa-line sa-why">${h(key)}${keyOpen ? "" : keyUi}</div>${keyOpen ? keyUi : ""}`}`;
  }

  function ticketHtml(st) {
    const a = st.analysis, rq = st.request || {}, sc = st.school || {};
    const url = st.ticket_url || (SA_LIST_URL ? SA_LIST_URL + "?record_id=" + encodeURIComponent(S.sel) : "");
    const ss = steps(st), cur = curTab(st);
    const stars = a ? "★".repeat(a.difficulty || 0) + "☆".repeat(Math.max(0, 5 - (a.difficulty || 0))) : "";
    return `<div class="sa-ticket">
      <div class="sa-head">
        <h2>${url ? `<a href="${h(url)}" target="_blank" rel="noopener" title="슬랙에서 열기">${h(rq.title || S.sel)} ↗</a>` : h(rq.title || S.sel)}</h2>
        <div class="sa-meta">
          ${a && a.customer ? `<button type="button" class="sa-chip sa-chip-btn${S.q === a.customer ? " on" : ""}" data-cust="${h(a.customer)}" title="${S.q === a.customer ? "다시 누르면 대학 검색을 풉니다" : "이 대학의 티켓만 목록에 보기"}">${h(a.customer)}</button>` : ""}
          ${a ? `<span class="sa-chip">${h(TYPE[a.problem_type] || a.problem_type || "")}</span>
                 <span class="sa-chip ${a.urgency === "critical" || a.urgency === "high" ? "bad" : ""}">긴급도 ${h(URG[a.urgency] || a.urgency || "")}</span>
                 <span class="sa-chip" title="${h(a.difficulty_reason || "")}">난이도 ${stars}</span>` : ""}
          ${a && a.needs_dev === 1 ? `<span class="sa-chip warn" title="${h(a.needs_dev_reason || "")}">개발자 작업 필요</span>` : ""}
          ${a && a.needs_dev === 0 ? `<span class="sa-chip ok" title="${h(a.needs_dev_reason || "")}">소스 수정 없이 처리 가능</span>` : ""}
          ${sc.status === "confirmed" ? `<span class="sa-chip">${h(sc.name)} ${h(sc.ver)}${sc.vcs ? " · " + h(sc.vcs) : ""}</span>` : ""}
          <span>${h([rq.board, rq.status, rq.req && rq.req !== "—" ? "요청 " + rq.req : "", rq.asg && rq.asg !== "—" ? "담당 " + rq.asg : "", ago(rq.created)].filter(Boolean).join(" · "))}</span>
        </div>
      </div>
      ${st.practice ? `<div class="sa-practice"><b>연습 모드</b> 승인·적용·긴급 패치를 눌러도 실제 저장소와 서버에는 아무것도 하지 않습니다. 커밋 아이디와 적용 결과는 가짜입니다. ([댓글 남기기] 는 연습이 아닙니다 — 실제 슬랙 티켓에 달립니다.)</div>` : ""}
      ${tabsHtml(st, ss)}
      ${cur === "origin" ? originCard(st)
        : cur === "coach" ? coachCard(st) + ticketCommits(st)
        : `${nextLine(st, ss)}<div class="sa-steps">${ss.slice(0, 3).filter(s => !s.hidden).map(s => `<button type="button" class="sa-step ${s.cls}" data-goto="${s.key}">
        <span class="sa-step-dot">${s.cls === "done" ? "✓" : ""}</span>
        <span class="sa-step-txt"><b>${h(s.label)}</b><span>${h(s.text)}</span></span></button>`).join("")}</div>
      ${analysisCard(st)}${fixCard(st)}${applyCard(st)}`}
    </div>`;
  }

  function paintTicket(force) {
    const main = $("main");
    const active = document.activeElement;
    if (!force && active && main.contains(active) && active.matches("textarea, input")) { stale = true; return; }
    stale = false;
    const top = main.scrollTop;
    main.innerHTML = S.st ? ticketHtml(S.st) : '<div class="sa-blank">왼쪽에서 티켓을 고르세요.</div>';
    main.scrollTop = top;
  }

  // ───────────────────────────────────────────── 동작
  function val(id) { const x = $(id); return x ? x.value : ""; }
  const DO = {
    reanalyze: () => act({ action: "reanalyze" }, { fail: "분석 요청 실패" }),
    coach: b => copyText("/ai-coach " + (S.st.ticket_url || (SA_LIST_URL ? SA_LIST_URL + "?record_id=" + encodeURIComponent(S.sel) : S.sel)), b),
    "cm-coach": () => { drafts[S.sel] = ((S.st.coach || [])[0] || {}).reply || ""; paintTicket(true); if ($("reply")) $("reply").focus(); },
    "cm-ai": () => { drafts[S.sel] = (S.st.analysis || {}).reply_md || ""; paintTicket(true); if ($("reply")) $("reply").focus(); },
    "cm-post": () => {
      const id = S.sel, text = val("reply").trim();
      if (!text) return alert("댓글 내용을 적어 주세요.");
      if (!confirm("실제 슬랙 티켓에 내 이름으로 댓글을 남깁니다. 계속할까요?")) return;
      posting[id] = true; paintTicket(true);
      fetch("../slack/comments.php", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ request_id: id, text }) })
        .then(r => r.json()).then(d => { if (!d.ok) throw new Error(d.error || "실패"); delete drafts[id]; loadComments(id, true); })
        .catch(e => alert("댓글을 남기지 못했습니다: " + e.message))
        .then(() => { delete posting[id]; if (S.sel === id) paintTicket(true); });
    },
    "thread-reload": () => { loadComments(S.sel, true); paintTicket(); },
    "commit-open": b => { commitOpen = +b.dataset.run; paintTicket(true); if ($("commit-id")) $("commit-id").focus(); },
    "commit-cancel": () => { commitOpen = 0; paintTicket(true); },
    "tc-save": () => {
      const commit = val("tc-id").trim();
      if (!commit) { alert("커밋 아이디나 리비전을 적으세요."); return; }
      fetch(API + "?r=ticket/commit", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ ticket: S.sel, commit, diff: val("tc-diff"), note: val("tc-note") }) })
        .then(r => r.json().then(d => { if (!r.ok) throw new Error(d.detail || r.status); }))
        .then(() => loadState(true)).catch(e => alert("저장하지 못했습니다: " + e.message));
    },
    "tc-del": b => {
      if (!confirm("이 커밋을 티켓에서 지울까요?")) return;
      fetch(API + "?r=ticket/commit-del", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ id: +b.dataset.row }) })
        .then(r => r.json().then(d => { if (!r.ok) throw new Error(d.detail || r.status); }))
        .then(() => loadState(true)).catch(e => alert("지우지 못했습니다: " + e.message));
    },
    "commit-save": b => {
      const commit = val("commit-id").trim(), diff = val("commit-diff");
      fetch(API + "?r=coach/commit", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ id: +b.dataset.run, commit, diff }) })
        .then(r => r.json().then(d => { if (!r.ok) throw new Error(d.detail || r.status); }))
        .then(() => { commitOpen = 0; loadState(true); }).catch(e => alert("저장하지 못했습니다: " + e.message));
    },
    "coach-wrong": b => {
      const wrong = b.dataset.to === "1";
      const note = wrong ? prompt("무엇이 틀렸는지 적어 주세요(선택)") : "";
      if (note === null) return;
      fetch(API + "?r=coach/mark", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ id: +b.dataset.run, wrong, note }) })
        .then(r => r.json().then(d => { if (!r.ok) throw new Error(d.detail || r.status); }))
        .then(() => loadState(true)).catch(e => alert("표시 실패: " + e.message));
    },
    "key-open": () => { keyOpen = !keyOpen; paintTicket(true); if (keyOpen && $("mykey")) $("mykey").focus(); },
    "key-save": () => saveKey(val("mykey").trim()),
    "key-remove": () => { if (confirm("등록된 개인 API 키를 지울까요? 지우면 워커 계정으로 돌립니다.")) saveKey("", true); },
    "fix-approve": () => {
      const st = S.st, p = st.proposal || {}, m = $("fix-msg");
      const where = p.base === "csms45" ? "csms45(공통 소스)" : (p.school || "이 대학") + " 저장소";
      const ask = m && st.practice ? `[연습 모드] 실제로는 커밋하지 않습니다. 화면만 다음 단계로 진행합니다.\n\n커밋 메시지: ${m.value}\n\n계속할까요?`
                : m ? `이 diff 를 ${where} 에 커밋하고 push 합니다.\n\n커밋 메시지: ${m.value}\n\n계속할까요?` : "이 수정안으로 진행한다고 확정합니다(커밋은 직접 합니다). 계속할까요?";
      if (!confirm(ask)) return;
      act({ action: "fix_approve", message: m ? m.value : "" });
    },
    "practice-reset": () => { if (confirm("연습으로 진행한 내용을 지우고 수정안을 검토 대기로 돌릴까요?")) { delete tabs[S.sel]; act({ action: "practice_reset" }); } },
    "fix-reject": () => { if (confirm("이 수정안을 반려할까요?")) act({ action: "fix_reject" }); },
    "fix-commit": () => act({ action: "fix_commit", commit: val("commit-in") }),
    "dep-preview": b => act({ action: "deploy_preview", target: b.dataset.target }),
    "dep-run": b => {
      const all = b.dataset.target === "all";
      const ask = S.st.practice ? "[연습 모드] 실제로는 병합·배포하지 않습니다. 화면만 다음 단계로 진행합니다. 계속할까요?" : all ? "미리 본 내용 그대로, 등록된 모든 LXP 대학 저장소에 이 커밋을 병합·push 하고 운영 서버에 배포합니다.\n\n정말 실행할까요?"
                      : "미리 본 내용 그대로, 이 대학 저장소에 커밋을 병합·push 하고 운영 서버에 배포합니다. 계속할까요?";
      if (confirm(ask)) act({ action: "deploy_run" });
    },
    "act-preview": () => act({ action: "act_preview" }),
    "act-apply": () => {
      const where = S.st.action && S.st.action.target === "ops" ? "운영 1번 서버" : "테스트 서버";
      if (confirm(where + "에서 미리 본 조치를 실행합니다. 계속할까요?")) act({ action: "act_apply" });
    },
    "ask-use": () => { drafts[S.sel] = S.st.analysis.ask_md; paintTicket(true); goto("reply"); },
    "reply-make": () => {
      if (drafts[S.sel] != null && !confirm("적던 답변이 새 초안으로 바뀝니다. 계속할까요?")) return;
      delete drafts[S.sel];
      act({ action: "reply_make" });
    },
    reject: () => {
      const reason = prompt("이 분석을 쓰지 않는 이유(비워 둬도 됩니다)", "");
      if (reason !== null) act({ action: "reject", reason }, { fail: "반려 실패" });
    },
  };
  function saveKey(key, remove) {
    if (!key && !remove) { alert("API 키를 입력하세요."); return; }
    fetch(API + "?r=mykey", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ key }) })
      .then(r => r.json().then(d => { if (!r.ok) throw new Error(d.detail || r.status); return d; }))
      .then(() => { keyOpen = false; return loadState(true); })
      .catch(e => alert("저장 실패: " + e.message));
  }
  function goto(key) {
    const tab = key === "reply" ? "origin" : "work";
    if (S.st && curTab(S.st) !== tab) { tabs[S.sel] = tab; paintTicket(true); if (key === "reply" || key === "analysis") { $("main").scrollTop = 0; return; } }
    const el = $("card-" + key);
    if (el) el.scrollIntoView({ behavior: "smooth", block: "start" });
  }

  document.addEventListener("click", e => {
    if (e.target.id === "f-reset") { F = emptyF(); saveF(); loadList(); return; }

    const openMs = document.querySelector(".sa-ms[open]");
    if (openMs && !openMs.contains(e.target)) openMs.open = false;   // 바깥을 누르면 선택 상자를 닫는다
    const f = e.target.closest(".sa-filter");
    if (f) { S.filter = f.dataset.f; loadList(); return; }
    const item = e.target.closest(".sa-item");
    if (item) { select(item.dataset.id); return; }
    const cu = e.target.closest("[data-cust]");
    if (cu) {   // 대학 칩: 그 대학 이름으로 검색해 전체 목록에서 그 대학 티켓만 본다. 다시 누르면 푼다
      S.q = S.q === cu.dataset.cust ? "" : cu.dataset.cust;
      if (S.q) S.filter = "all";
      $("q").value = S.q;
      loadList().then(() => paintTicket(true));
      return;
    }
    const tb = e.target.closest("[data-tab]");
    if (tb) { tabs[S.sel] = tb.dataset.tab; paintTicket(true); $("main").scrollTop = 0; return; }
    const g = e.target.closest("[data-goto]");
    if (g) { goto(g.dataset.goto); return; }
    const df = e.target.closest("[data-diff]");
    if (df) { showCommit(df.dataset.diff); return; }
    const c = e.target.closest("[data-copy]");
    if (c) { copyText(c.dataset.copy, c); return; }
    const d = e.target.closest("[data-do]");
    if (d && !d.disabled && DO[d.dataset.do] && S.st) DO[d.dataset.do](d);
  });
  document.addEventListener("input", e => {
    const t = e.target;
    if (t.id === "reply") drafts[S.sel] = t.value;
    else if (t.id === "fix-msg") fixMsgs[S.sel] = t.value;
    else if (t.id === "q") { clearTimeout(t._t); t._t = setTimeout(() => { S.q = t.value; loadList(); }, 250); }
  });
  document.addEventListener("change", e => {
    const t = e.target;
    if (t.id === "f-board") { F.board = t.value; FACETS.forEach(([k]) => { F[k] = []; }); }   // 보드마다 값이 달라 나머지 선택은 비운다
    else if (t.id === "f-arch") F.arch = t.checked;
    else if (t.dataset && t.dataset.fk) {
      const k = t.dataset.fk, set = new Set(F[k] || []);
      if (t.checked) set.add(t.value); else set.delete(t.value);
      F[k] = [...set];
    } else return;
    saveF(); loadList();
  });
  document.addEventListener("focusout", () => setTimeout(() => { if (stale) paintTicket(false); }, 0));
  document.addEventListener("toggle", e => {
    const d = e.target;
    if (d.classList && d.classList.contains("sa-fold") && d.dataset.key && S.sel) (opened[S.sel] = opened[S.sel] || {})[d.dataset.key] = d.open;
  }, true);
  window.addEventListener("hashchange", () => { const id = location.hash.slice(1); if (id && id !== S.sel) select(id); });

  loadList().then(() => {
    const id = location.hash.slice(1);
    if (/^Rec[0-9A-Z]{6,}$/.test(id)) select(id);
    else if (S.items.length) select(S.items[0].id);
    else if (S.filter === "todo" && S.counts.all) { S.filter = "all"; loadList().then(() => { if (S.items.length) select(S.items[0].id); }); }
  });
})();
