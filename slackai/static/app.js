/*
 * 티켓 화면. index.php 가 싣는다. 화면은 세 영역이다:
 *   왼쪽   목록 — 보기 탭(전체 · 미지정 · 진행 중 · 완료 · AI 확인 필요), 검색, 필터, 티켓 줄
 *   가운데 본문 — 제목 아래 탭 세 개: 문의 · 댓글 / 분석(· 코드 수정 · 반영) / 처리 기록
 *   오른쪽 티켓 정보 — 내 PC 에서 처리(/ai-coach 명령 복사), 진행 상황, 담당자·요청자 등, 처리한 커밋
 * 화면이 좁으면 티켓 정보는 제목과 탭 사이로 들어간다(app.css).
 * 워커가 일하는 동안에는 5초마다 다시 읽는다. 입력 칸에 적는 중에는 화면을 다시 그리지 않는다(한글 조합이 끊기지 않게).
 */
(function () {
  const API = "api.php";
  const POLL_MS = 5000, LIST_MS = 30000, REPLY_MAX = 3000;
  const S = { filter: "all", q: "", items: [], counts: {}, sel: "", st: null, loading: false };
  const drafts = {}, fixMsgs = {}, opened = {}, posting = {};
  const tabs = {};     // 티켓별로 직접 고른 탭
  let pollTimer = 0, listTimer = 0, stale = false, keyOpen = false;
  // 목록 필터(업무 화면과 같은 칸). 브라우저에 기억한다
  const FKEY = "slackai_filters", FOPEN = "slackai_filters_open";
  const FACETS = [["status", "진행상태"], ["asg", "담당자"], ["priority", "우선순위"], ["team", "담당팀"], ["kind", "종류"]];
  const emptyF = () => ({ board: "", status: [], asg: [], priority: [], team: [], kind: [], arch: false });
  let F = emptyF(), facets = null, facetSig = "";
  try { F = Object.assign(emptyF(), JSON.parse(localStorage.getItem(FKEY) || "{}")); } catch (e) { F = emptyF(); }
  const saveF = () => { try { localStorage.setItem(FKEY, JSON.stringify(F)); } catch (e) { /* 저장 못 해도 동작한다 */ } };
  const activeF = () => !!F.board || F.arch || FACETS.some(([k]) => (F[k] || []).length);
  // 필터 줄은 접어 둘 수 있다. 접어도 걸린 필터 수는 [필터] 단추에 보인다. 처음에는 걸린 필터가 있을 때만 펼친다
  let fOpen = activeF();
  try { const o = localStorage.getItem(FOPEN); if (o !== null) fOpen = o === "1"; } catch (e) { /* 기본값을 쓴다 */ }

  const TYPE = { bug: "오류", feature: "기능 요청", question: "문의·안내", data: "데이터", ops: "운영·서버", other: "기타" };
  const URG = { low: "낮음", normal: "보통", high: "높음", critical: "긴급" };
  const FILTERS = [["all", "전체"], ["unasg", "미지정"], ["open", "진행 중"], ["done", "완료"], ["todo", "AI 확인 필요"]];
  const FTIP = { todo: "AI 로 처리하고 있는 티켓: 내 확인을 기다리는 것(코드 수정 확인 · 적용 대기 · 답변 등록)과 워커가 실행 중인 것", unasg: "담당자가 없고 아직 처리 전인 티켓(담당자·진행상태 필터와 상관없이)", open: "담당자가 있거나 처리가 시작된, 아직 끝나지 않은 티켓", done: "진행상태가 완료·처리불가인 티켓", all: "모든 티켓" };
  const AISTAGE = { review: "코드 수정 확인", apply: "적용 대기", reply: "답변 등록", working: "AI 실행 중", done: "답변함" };
  const stCls = t => /완료|처리불가/.test(t.status) && !/확인요청/.test(t.status) ? "done" : /진행|확인요청|배포/.test(t.status) ? "open" : "init";
  const JOBTXT = { triage: "접수 분석", port: "코드 수정 준비", ship: "커밋 · 운영 배포", commit: "코드 반영", deploy: "적용", reply: "완료 답변 작성" };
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

  // 작은 선 그림(24×24, 선 굵기는 CSS 의 .sa-ic)
  const IC = {
    chat: '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
    spark: '<path d="M11 3c.6 4.4 2.6 6.4 7 7-4.4.6-6.4 2.6-7 7-.6-4.4-2.6-6.4-7-7 4.4-.6 6.4-2.6 7-7z"/><path d="M19 16v5M16.5 18.5h5"/>',
    record: '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V3h6v1M9 13l2 2 4-4"/>',
    ext: '<path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>',
    commit: '<circle cx="12" cy="12" r="3.5"/><path d="M3 12h5.5M15.5 12H21"/>',
    term: '<rect x="2.5" y="4" width="19" height="16" rx="2.5"/><path d="m7 9.5 3 2.5-3 2.5M13 15h4"/>',
    check: '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
    search: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
    inbox: '<path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
    clip: '<path d="M21 11.5 12.4 20a5.5 5.5 0 0 1-7.8-7.8l8.6-8.5a3.7 3.7 0 0 1 5.2 5.2l-8.5 8.5a1.8 1.8 0 0 1-2.6-2.6l7.9-7.8"/>',
    play: '<path d="M8 5.5v13l11-6.5z"/>',
    down: '<path d="M12 4v11M7 11l5 5 5-5M5 20h14"/>',
    left: '<path d="m15 5-7 7 7 7"/>',
    right: '<path d="m9 5 7 7-7 7"/>',
    key: '<circle cx="7.5" cy="15.5" r="4.5"/><path d="M10.7 12.3 20 3M16.5 6.5l3 3M13.5 9.5l2 2"/>',
  };
  const ic = name => `<svg class="sa-ic" viewBox="0 0 24 24" aria-hidden="true">${IC[name]}</svg>`;
  const BLANK = `<div class="sa-blank">${ic("inbox")}<div>왼쪽 목록에서 티켓을 고르세요.</div></div>`;

  // 이름의 첫 글자를 동그라미에. 색은 이름에서 정해져 같은 사람은 늘 같은 색이다
  function avatar(name, small) {
    const s = String(name || "?").trim() || "?";
    let hue = 0;
    for (const c of s) hue = (hue * 31 + c.codePointAt(0)) % 360;
    return `<span class="sa-av${small ? " sm" : ""}" style="--h:${hue}" aria-hidden="true">${h([...s][0])}</span>`;
  }

  // 마크다운을 그린다(굵게, `코드`, 목록·들여쓴 목록, 제목, 코드 블록). 글은 먼저 이스케이프하므로 HTML 은 들어오지 못한다
  function inlineMd(t, link) {
    return (link ? linkify(t) : h(t)).replace(/`([^`]+)`/g, "<code>$1</code>").replace(/\*\*(.+?)\*\*/g, "<b>$1</b>");
  }
  // 글 안의 주소(http·https 만)를 누를 수 있는 링크로. 슬랙의 <주소|이름> 표기도 읽는다. 나머지 글은 이스케이프한다
  function linkify(text) {
    const t = String(text == null ? "" : text), re = /<(https?:\/\/[^\s|<>]+)(?:\|([^<>\n]*))?>|https?:\/\/[^\s<>"'`\u0080-￿]+/g;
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
    let list = false, code = null, blank = false;   // blank: 바로 앞이 빈 줄이었다 → 다음 문단·목록을 띄운다
    const close = () => { if (list) { out.push("</ul>"); list = false; } };
    const gap = () => { const g = blank && out.length ? " gap" : ""; blank = false; return g; };
    for (const raw of String(text || "").replace(/\r/g, "").split("\n")) {
      if (code !== null) {
        if (/^\s*```/.test(raw)) { out.push(`<pre class="sa-pre sa-mono">${h(code.join("\n"))}</pre>`); code = null; } else code.push(raw);
        continue;
      }
      if (/^\s*```/.test(raw)) { close(); code = []; blank = false; continue; }
      const li = raw.match(/^(\s*)(?:[-*•]|(\d+)[.)])\s+(.*)$/);
      if (li) {
        if (!list) { out.push(`<ul class="sa-md-ul${gap()}">`); list = true; }
        blank = false;
        const depth = Math.min(3, Math.floor(li[1].replace(/\t/g, "  ").length / 2));
        const body = inlineMd(li[3], link).replace(/^<b>([^<]{1,40})<\/b>(\s*[:：])/, '<b class="sa-md-k">$1</b>$2');
        out.push(`<li${depth ? ` class="d${depth}"` : ""}>${li[2] ? `<span class="sa-md-n">${li[2]}.</span> ` : ""}${body}</li>`);
        continue;
      }
      if (!raw.trim()) { close(); blank = true; continue; }
      const hd = raw.match(/^\s*#{1,6}\s+(.*)$/);
      if (hd) { close(); blank = false; out.push(`<div class="sa-md-h">${inlineMd(hd[1], link)}</div>`); continue; }
      if (list && /^\s{2,}\S/.test(raw)) { out.push(`<li class="cont">${inlineMd(raw.trim(), link)}</li>`); continue; }   // 목록 항목의 이어지는 줄
      close();
      out.push(`<p class="sa-md-p${gap()}">${inlineMd(raw.trim(), link)}</p>`);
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
  function stamp(unix) {
    if (!unix) return "";
    const t = new Date(unix * 1000), p = n => String(n).padStart(2, "0");
    return `${t.getFullYear()}-${p(t.getMonth() + 1)}-${p(t.getDate())} ${p(t.getHours())}:${p(t.getMinutes())}`;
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
    const el = $("facets"), btn = $("f-toggle");
    if (btn) {   // [필터] 단추: 걸린 필터 수와 펼침 상태
      const n = (F.board ? 1 : 0) + (F.arch ? 1 : 0) + FACETS.filter(([k]) => (F[k] || []).length).length;
      const badge = btn.querySelector("b");
      btn.classList.toggle("on", n > 0);
      btn.setAttribute("aria-expanded", String(fOpen));
      if (badge) { badge.hidden = !n; badge.textContent = n; }
    }
    if (el) el.hidden = !fOpen;
    if (!el || !facets) return;
    const sig = JSON.stringify([facets, F]);
    if (sig === facetSig) return;          // 바뀐 것이 없으면 열어 둔 선택 상자를 닫지 않는다
    facetSig = sig;
    const openKey = (el.querySelector("details[open]") || {}).dataset;
    const ms = ([k, label]) => {
      const sel = F[k] || [], vals = [...new Set([...(facets[k] || []), ...sel])];
      if (!vals.length) return "";
      return `<details class="sa-ms${sel.length ? " on" : ""}" data-k="${k}"${openKey && openKey.k === k ? " open" : ""}>
        <summary>${label}${sel.length ? `<b>${sel.length}</b>` : ""}</summary>
        <div class="sa-ms-menu">${vals.map(v => `<label><input type="checkbox" data-fk="${k}" value="${h(v)}"${sel.includes(v) ? " checked" : ""}> ${h(v === "—" ? "미지정" : v)}</label>`).join("")}</div></details>`;
    };
    el.innerHTML = `<select class="sa-ms-sel${F.board ? " on" : ""}" id="f-board" title="보드" aria-label="보드"><option value="">보드 전체</option>${(facets.board || []).map(b => `<option${F.board === b ? " selected" : ""}>${h(b)}</option>`).join("")}</select>
      ${FACETS.map(ms).join("")}
      <label class="sa-ms-chk" title="보관된 티켓도 함께 봅니다"><input type="checkbox" id="f-arch"${F.arch ? " checked" : ""}> 보관 포함</label>
      ${activeF() ? '<button type="button" class="sa-ms-reset" id="f-reset">필터 초기화</button>' : ""}`;
  }
  function paintList() {
    $("filters").innerHTML = FILTERS.map(([k, label]) =>
      `<button type="button" role="tab" aria-selected="${S.filter === k}" class="sa-view${S.filter === k ? " on" : ""}${k === "unasg" && S.counts.unasg ? " warn" : ""}" data-f="${k}" title="${h(FTIP[k])}"><b>${S.counts[k] != null ? Number(S.counts[k]).toLocaleString("ko-KR") : "–"}</b><span>${label}</span></button>`).join("");
    const row = t => {
      const urgent = t.priority === "긴급" || t.urgency === "critical" || t.urgency === "high";
      const none = !t.asg || t.asg === "—", cls = stCls(t), from = t.customer || t.board || "";
      return `<button type="button" class="sa-item${t.id === S.sel ? " on" : ""}" data-id="${h(t.id)}"${t.id === S.sel ? ' aria-current="true"' : ""}>
        <span class="sa-item-top"><span class="sa-st sa-st-${cls}">${h(t.status || "상태 없음")}</span>
          ${urgent ? '<span class="sa-chip sm bad">긴급</span>' : ""}
          ${AISTAGE[t.stage] ? `<span class="sa-ai sa-ai-${h(t.stage)}" title="AI 처리 단계">${ic("spark")}${h(AISTAGE[t.stage])}</span>` : ""}
          <span class="sa-when">${h(ago(t.created))}</span></span>
        <span class="sa-item-title">${h(t.title || t.id)}</span>
        <span class="sa-item-sub">${from ? `<span class="sa-who">${h(from)}</span><span class="sa-sep">·</span>` : ""}<span class="sa-asg${none && cls !== "done" ? " none" : ""}">${none ? "담당자 미지정" : h(t.asg)}</span></span>
      </button>`;
    };
    $("list").innerHTML = S.items.length ? S.items.map(row).join("") + (S.more ? '<div class="sa-empty">최근 300건까지 보입니다. 더 오래된 티켓은 필터나 검색으로 좁혀 보세요.</div>' : "")
      : `<div class="sa-empty">${activeF() || S.q ? "필터·검색에 맞는 티켓이 없습니다." : S.filter === "todo" ? "AI 결과 중 확인할 것이 없습니다." : S.filter === "unasg" ? "담당자를 기다리는 티켓이 없습니다." : "해당하는 티켓이 없습니다."}</div>`;
  }

  // ───────────────────────────────────────────── 티켓 한 건
  function select(id, keepScroll) {
    if (id !== S.sel) closeAccess();   // 접속정보 창은 보던 티켓의 대학 것이다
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
    return busy(st.job) || busy(st.port_job) || busy(st.commit_job) || busy(st.deploy_job) || busy(st.reply_job)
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
  const ticketUrl = () => S.st.ticket_url || (SA_LIST_URL ? SA_LIST_URL + "?record_id=" + encodeURIComponent(S.sel) : "");

  // 단계: [{key, label, cls(done|now|run|skip|wait), text, hidden}]
  // 코드 수정·반영은 서버가 "개발자 PC 까지 가지 않고 고칠 수 있다"고 본 티켓(st.fix_show)에만 보인다. 그 밖에는 hidden 이다
  function steps(st) {
    const a = st.analysis, p = st.proposal, d = (p && p.deploy) || {};
    const posted = st.reply_posted && !st.reply_redraft;   // 등록 뒤에 새 초안이 생겼으면 아직 끝난 것이 아니다
    const out = [];
    out.push({ key: "analysis", label: "분석", cls: busy(st.job) ? "run" : a ? "done" : "now",
               text: busy(st.job) ? "분석 중" : a ? "원인 정리됨" : "분석 요청 필요" });
    let f = { key: "fix", label: "코드 수정", cls: "skip", text: "해당 없음", hidden: true };
    // 고칠 내용을 만드는 중(작업기가 그 대학 소스에 패치를 옮기는 중)이면 패치가 아직 없어도 단계를 보여 준다
    if (busy(st.port_job)) f = { key: "fix", label: "코드 수정", cls: "run", text: "고칠 내용 만드는 중" };
    else if (st.fix_show && p) {
      f = p.status === "proposed" ? { key: "fix", label: "코드 수정", cls: "now", text: "확인 대기" }
                                  : { key: "fix", label: "코드 수정", cls: "done", text: "승인 · " + who(p.decided_by) };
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
    const sh = st.ship;   // 처리 지침 실행의 커밋 · 운영 배포(lib/ship.php)
    if (sh) {
      if (sh.state === "wait") r = { key: "apply", label: "반영", cls: "run", text: sh.step === "deploy" ? "운영 배포 중" : "커밋 · 배포 중" };
      else if (sh.state === "deployed") r = { key: "apply", label: "반영", cls: "done", text: "운영 반영됨" };
      else if (sh.state === "committed") r = { key: "apply", label: "반영", cls: (st.ship_can || {}).deploy && !posted ? "now" : "done", text: "커밋됨 " + String(st.fix_commit).slice(0, 8) };
      else if (sh.state !== "commit_failed" && sh.state !== "dry") r = { key: "apply", label: "반영", cls: sh.hidden ? "done" : "now", text: sh.state === "mismatch" ? "배포 안 함 — 확인 필요" : "배포 실패" };
    }
    if (!st.fix_show) r = { key: "apply", label: "반영", cls: "skip", text: "해당 없음", hidden: true };
    else if (busy(st.port_job)) r = { key: "apply", label: "반영", cls: "wait", text: "코드 수정 뒤" };
    out.push(r);
    const blockedByFlow = f.cls === "now" || f.cls === "run" || r.cls === "run";
    out.push({ key: "reply", label: "답변", cls: posted ? "done" : busy(st.reply_job) ? "run" : a && a.reply_md && !blockedByFlow ? "now" : "wait",
               text: posted ? hm(st.reply_posted.at) + " 등록" : busy(st.reply_job) ? "반영 내용으로 작성 중" : st.reply_redraft ? "새 초안 — 다시 등록 필요"
                   : p && p.reply_md ? "반영 내용 기준 초안" : a && a.reply_md ? "초안 있음" : "초안 없음" });
    return out;
  }

  // 소스 작업(분석·코드 수정·반영)이 끝나 답변 차례가 됐는지 가르는 데 쓴다(loadState · act)
  function autoTab(st) {
    const ss = steps(st), w = ss.slice(0, 3), r = ss[3];
    if (w.some(s => s.cls === "run")) return "work";
    if (r.cls === "run") return "reply";
    if (w.some(s => s.cls === "now")) return "work";
    return r.cls === "now" || r.cls === "done" ? "reply" : "work";
  }
  // 탭 세 개: origin(문의 원문 · 슬랙 댓글 · 댓글 남기기) / work(분석 · 코드 수정 · 반영) / coach(ai-coach 처리 기록 · 커밋)
  // 직접 고른 탭이 없으면 상황에 맞는 탭이 열린다:
  //   분석 쪽에서 지금 일이 돌고 있거나 사람이 눌러야 할 것(코드 수정 확인 · 반영)이 있으면 분석,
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
    const fresh = lead && lead.key === "analysis" && lead.cls === "now";   // 아직 분석하지 않은 티켓: 흔한 상태라 눈에 띄는 색을 쓰지 않는다
    const co = st.coach || [], th = threads[S.sel] || { loading: true, comments: [] };
    const tab = (key, icon, label, badge, cls) => `<button type="button" role="tab" aria-selected="${cur === key}" class="sa-tab${cur === key ? " on" : ""}" data-tab="${key}">
        ${ic(icon)}<span class="sa-tab-l">${label}</span>${badge ? `<span class="sa-tab-b ${cls || ""}">${h(badge)}</span>` : ""}</button>`;
    return `<div class="sa-tabs" role="tablist">
      ${tab("origin", "chat", "문의 · 댓글", th.loading && !th.comments.length ? "…" : String(th.comments.length), "")}
      ${tab("work", "spark", st.fix_show || (st.port || {}).can || st.port_job ? "분석 · 코드 수정" : "분석", fresh ? "분석 전" : lead ? lead.text : w[0].cls === "done" ? "✓" : "", fresh ? "" : lead ? lead.cls : "ok")}
      ${tab("coach", "record", "처리 기록", co.length ? (co[0].user_name || "?") + (co.length > 1 ? ` 외 ${co.length - 1}` : "") : (st.commits || []).length ? "커밋 " + st.commits.length : "없음", co.length || (st.commits || []).length ? "ok" : "")}
    </div>`;
  }

  // 분석 탭 맨 위의 "지금 할 일". 아직 분석하지 않은 티켓은 분석 카드가 직접 안내하므로 여기에는 내지 않는다
  function nextLine(st, ss) {
    const run = ss.find(s => s.cls === "run");
    if (run) {
      const j = [st.job, st.port_job, st.ship_job, st.commit_job, st.deploy_job, st.reply_job].find(x => x && x.status === "running" && x.progress);
      return `<div class="sa-next run"><span class="sa-spin"></span><div class="sa-next-txt"><b>진행 중</b>${h(run.label)} — ${h(j ? j.progress : run.text)}</div></div>`;
    }
    const now = ["fix", "apply"].map(k => ss.find(s => s.key === k)).find(s => s && s.cls === "now");
    if (!now) {
      return st.reply_posted && !st.reply_redraft ? `<div class="sa-next ok"><div class="sa-next-txt"><b>완료</b>답변을 등록한 티켓입니다.</div></div>` : "";
    }
    const msg = { fix: "처리 지침이 만든 코드 수정(diff)을 확인하고 승인하거나 반려하세요.",
                  apply: st.ship ? (st.ship.state === "committed" ? "커밋됐습니다. 운영 배포를 실행하세요." : "운영 서버에 올라가지 않았습니다. 내용을 확인하고 재배포하세요.")
                       : st.proposal && st.proposal.status === "approved" ? "직접 커밋한 뒤 커밋 아이디를 기록하세요." : "커밋됐습니다. 적용 범위를 고르세요. 적용이 끝나면 완료 답변이 자동으로 만들어집니다." }[now.key];
    return `<div class="sa-next"><div class="sa-next-txt"><b>지금 할 일</b>${h(msg)}</div>
      <button type="button" class="sa-btn primary" data-goto="${st.ship ? "fix" : now.key}">${h(now.label)} 보기</button></div>`;
  }

  function card(key, title, head, body, cls) {
    return `<section class="sa-card${cls ? " " + cls : ""}" id="card-${key}"><header class="sa-card-head"><h3>${title}</h3>${head || ""}</header>${body ? `<div class="sa-card-body">${body}</div>` : ""}</section>`;
  }
  function fold(key, title, inner, open) {
    const o = (opened[S.sel] && opened[S.sel][key] != null) ? opened[S.sel][key] : !!open;
    return `<details class="sa-fold" data-key="${key}"${o ? " open" : ""}><summary>${title}</summary><div class="sa-fold-b">${inner}</div></details>`;
  }
  function jobLine(job, kind) {
    if (!job || job.status === "done") return "";
    const t = JOBTXT[kind];
    const label = { queued: t + " 대기 중", running: t + " 중", failed: t + " 실패", cancelled: t + " 취소됨" }[job.status] || job.status;
    const extra = job.status === "running" && job.progress ? " — " + job.progress : job.status === "failed" && job.error ? " — " + job.error : "";
    return `<div class="sa-job${job.status === "failed" ? " failed" : ""}">${busy(job) ? '<span class="sa-spin"></span>' : ""}${h(label + extra)}</div>`;
  }
  // 이름표와 내용이 나란한 줄. kind: sum(요약) · cause(원인) · fixd(조치) · reply(고객 답변 요지)
  function fieldRow(title, html, kind) {
    return html ? `<div class="sa-row${kind ? " " + kind : ""}"><h4>${h(title)}</h4><div class="sa-md">${html}</div></div>` : "";
  }

  // 새 티켓을 ai-coach 처리 기록과 대조한 결과: 갈래와 근거가 된 기록
  function matchCard(st) {
    const m = st.match;
    if (!m) return "";
    const r = m.run, hit = m.route !== "none";
    const auto = ["answer", "action", "code", "text"].includes(m.route);
    const conf = Number(m.conf) || 0;
    const body = `${r ? `<div class="sa-ref"><div class="sa-ref-h">근거 기록</div>
        <div class="sa-ref-t">${r.school ? `<span class="sa-chip">${h(r.school)}</span>` : ""}<b>${h(r.title)}</b></div>
        <div class="sa-why">${h([r.handling, r.topic, r.by, r.at].filter(Boolean).join(" · "))}</div></div>` : ""}
      ${m.reason ? `<div class="sa-line">${h(m.reason)}</div>` : ""}
      ${auto && m.route !== "answer" ? `<div class="sa-line sa-why">자동화 후보로 시험 채널에 알렸습니다. 아직 자동으로 실행하지 않습니다.</div>` : ""}
      ${!hit ? `<div class="sa-line sa-why">같은 처리 기록이 없습니다. "내 PC 에서 처리" 의 명령으로 처리하면 기록이 쌓여 다음부터 대조됩니다.</div>` : ""}`;
    return card("match", "처리 기록 대조", `<span class="sa-chip ${auto ? "ok" : hit ? "warn" : ""}">${h(m.label)}</span>
      ${hit ? `<span class="sa-conf" aria-hidden="true"><i style="width:${Math.max(0, Math.min(100, Math.round(conf * 100)))}%"></i></span><span class="sa-note">신뢰도 ${conf.toFixed(2)}</span>` : ""}
      ${r ? '<a class="sa-more sa-push" href="coach.php">처리 기록 보기 →</a>' : ""}`, body.trim(), "sa-match " + (auto ? "auto" : hit ? "hit" : "none"));
  }

  // AI 분석: 요약과 원인은 짧게. 자세한 것은 접어 둔다
  function analysisCard(st) {
    const a = st.analysis;
    let b = jobLine(st.job, "triage");
    if (a && a.rejected_at) b += `<div class="sa-job failed">반려된 분석입니다 — ${h(who(a.rejected_by))}${a.reject_reason ? ": " + h(a.reject_reason) : ""}</div>`;
    if (!busy(st.job) && (!a || a.rejected_at)) b += requestRow(st);
    if (a) {
      // 화면에는 요약 세 줄과 원인 한 줄만. 나머지는 "분석 자세히" 에 접어 둔다
      const sum = String(a.summary_md || "").split(/\r?\n/).filter(x => x.trim());
      b += `<div class="sa-rows"${a.rejected_at ? ' style="margin-top:16px"' : ""}>${fieldRow("요약", bullets(sum.slice(0, 3).join("\n")), "sum")}
        ${fieldRow("원인", `<div class="sa-brief">${h(brief(a.cause_md, 170) || "아직 없습니다.")}</div>`, "cause")}</div>`;
      let full = sum.length > 3 ? `<div class="sa-sub">요약 전체</div>${bullets(a.summary_md)}` : "";
      if (String(a.cause_md || "").split(/\r?\n/).filter(x => x.trim()).length > 1) full += `<div class="sa-sub">원인 추정</div>${bullets(a.cause_md)}`;
      if (a.action_md) full += `<div class="sa-sub">조치(담당자가 할 일)</div>${bullets(a.action_md)}`;
      if (full) b += fold("more", "분석 자세히", `<div class="sa-md">${full}</div>`, !st.fix_show);
    }
    if (a && a.questions && a.questions.length) b += fold("q", `문의에 없어 확인이 필요한 정보 (${a.questions.length})`, `<ul>${a.questions.map(q => `<li>${h(q)}</li>`).join("")}</ul>`);
    if (a && a.ask_md) {
      b += fold("ask", "요청자에게 물을 내용", `<div class="sa-pre">${h(a.ask_md)}</div>
        <div class="sa-bar"><button type="button" class="sa-btn" data-do="ask-use">댓글 칸에 넣기</button></div>`);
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
    const head = a ? `<span class="sa-note">문의 글과 과거 사례 기준 · 소스는 보지 않습니다</span>${a.rejected_at ? "" : '<button type="button" class="sa-btn sm sa-push" data-do="reject" title="이 분석을 쓰지 않는다고 표시합니다(지표에 남습니다)">분석 반려</button>'}` : "";
    return card("analysis", "AI 분석", head, b);
  }

  // 패치 보기는 static/diff.js (처리 기록 화면과 같이 쓴다)
  const parseDiff = SlackAiDiff.parse;
  function diffHtml(p) { return SlackAiDiff.html(p, CSMS); }

  // 처리 지침 실행(코드 수정): 수정 지침이 만든 바뀔 내용(diff)을 확인·승인하고, 커밋 · 운영 배포 결과를 본다
  const FIX_MODE = auto => auto ? "자동화" : "테스트 (슬랙 채널에 보고)";
  // 이 티켓의 코드 수정에 쓰이는(쓰인) 수정 지침 {id, name, auto}
  function fixGuide(st) {
    const pt = st.port || {};
    if (st.fix_playbook) return st.fix_playbook;
    if (pt.playbook) return { id: pt.playbook_id, name: pt.playbook, auto: pt.auto };
    return st.playbook && st.playbook.kind === "fix" ? st.playbook : null;
  }

  // 분석 탭 맨 위: 이 티켓이 어느 처리 지침으로, 어떤 방식으로 처리되는지
  function guideCard(st) {
    const pt = st.port || {}, sc = st.ship_can || {}, sh = st.ship, g = fixGuide(st), pb = st.playbook;
    if (!st.analysis && !g) return "";
    const box = (kind, name, chips, lines) => `<div class="sa-ref"><div class="sa-ref-h">${h(kind)}</div>
      <div class="sa-ref-t"><b>${h(name)}</b>${chips}</div>${lines.filter(Boolean).map(l => `<div class="sa-why">${l}</div>`).join("")}</div>`;
    let b = "";
    if (g) {
      const autoNow = g.auto && sc.commit;
      const how = busy(st.port_job) ? "지금 이 대학 소스에 맞춰 고칠 내용을 만들고 있습니다."
        : sh && sh.state === "wait" ? "커밋 · 운영 배포를 실행하고 있습니다."
        : sh && sh.state === "deployed" ? "커밋하고 운영 서버에 반영했습니다."
        : sh && sh.state === "committed" ? "커밋했습니다. 운영 서버에는 아직 올리지 않았습니다."
        : sh && sh.state === "dry" ? "시험 실행을 했습니다(실제 커밋·배포는 하지 않음). 결과는 아래 「코드 수정」과 시험 채널에 있습니다."
        : sh && sh.state !== "commit_failed" ? "커밋은 됐지만 운영 서버에 올라가지 않았습니다. 아래 「코드 수정」에서 내용을 확인하세요."
        : st.fix_status === "proposed" && st.fix_show ? (autoNow ? "자동으로 적용할 조건(문법 검사 통과 · 타 업체 플러그인 미포함 · 첫 실행)을 채우지 못해 개발자 확인을 기다립니다."
                                                              : g.auto ? "아래 「코드 수정」에서 바뀔 내용을 확인하고 승인합니다."
                                                              : "테스트 지침입니다. 아래 「코드 수정」에서 바뀔 내용을 볼 수 있고, 승인해도 시험 실행만 합니다.")
        : pt.can ? (autoNow ? "실행하면 고칠 내용을 만든 뒤 사람 확인 없이 커밋하고 운영 서버에 올립니다." : g.auto ? "실행하면 고칠 내용을 만들어 아래에 보여 줍니다. 승인하기 전에는 소스에 아무것도 하지 않습니다."
                                       : "실행하면 고칠 내용을 만들어 아래에 보여 주고, 지금 소스에 들어가는지만 확인해 시험 채널에 알립니다. 소스에는 아무것도 하지 않습니다.")
        : "";
      const warn = [sc.commit && !g.auto ? "테스트로 설정된 처리 지침입니다: 실제 저장소와 운영 서버에는 아무것도 하지 않고, 패치가 들어가는지만 확인해 결과를 시험 채널에 알립니다. 실제로 반영하려면 처리 지침 화면에서 자동화로 바꿉니다." : "",
                    g.auto && sc.commit ? "자동화로 설정된 처리 지침입니다: 실제 저장소에 커밋하고 운영 서버에 올립니다." : "",
                    !sc.commit ? "커밋·배포 실행이 꺼져 있습니다(slackai_commit_enabled). 승인한 뒤 패치를 받아 직접 반영합니다."
                      : !sc.deploy ? "운영 배포가 꺼져 있어(slackai_deploy_enabled) 커밋까지만 합니다." : ""];
      b += box("코드 수정 지침", g.name, `<span class="sa-chip ${g.auto ? "warn" : "ok"}">${h(FIX_MODE(g.auto))}</span>
          ${pt.baseline ? `<span class="sa-note">기준 처리 기록 ${h(pt.baseline)}${pt.same_ver ? " (같은 무들 버전)" : ""}</span>` : ""}`, [h(how)].concat(warn.map(h)));
    }
    if (pb && !(g && pb.kind === "fix")) {
      const mode = pb.auto_ready ? "봇이 스스로 처리" : pb.auto ? "자동화(지금은 사람 확인)" : "테스트 (슬랙 채널에 보고)";
      const how = pb.kind === "action" ? "서버 조치: 미리 보기로 바뀔 내용을 확인한 뒤 실행합니다(문의 · 댓글 탭의 처리 지침 카드)."
        : pb.kind === "fix" ? "개발자에게 보여 주는 수정 지침입니다." : "이 지침의 답변 틀로 답변 초안을 만듭니다.";
      b += box(PB_KIND[pb.kind] || pb.kind, pb.name, `<span class="sa-chip ${pb.auto_ready ? "warn" : "ok"}">${h(mode)}</span>
          <span class="sa-note">맞는 정도 ${Math.round((Number(pb.conf) || 0) * 100)}%</span>`,
        [h(how), !pb.auto_ready && (pb.auto_blockers || []).length ? "스스로 처리하지 않는 이유: " + pb.auto_blockers.map(h).join(" · ") : ""]);
    }
    if (!b) {
      b = `<div class="sa-line sa-why">이 티켓에 맞는 처리 지침이 없습니다. 사람이 처리한 뒤 처리 지침으로 등록하면 다음부터 같은 문의가 그 지침으로 처리됩니다.</div>`
        + (pt.why ? `<div class="sa-line sa-why">코드 수정 지침을 쓸 수 없음 — ${h(pt.why)}</div>` : "");
    }
    return card("guide", "적용되는 처리 지침", '<a class="sa-more sa-push" href="playbooks.php">처리 지침 관리 →</a>', b);
  }

  // 커밋 · 운영 배포의 상태와 결과. 실패 글은 [메시지 지우기] 로 지울 때까지 남는다
  function shipBlock(st) {
    const sh = st.ship, sc = st.ship_can || {};
    if (!sh) return "";
    if (sh.state === "wait") {
      const pr = st.ship_job && st.ship_job.progress ? " — " + h(st.ship_job.progress) : "";
      return `<div class="sa-job"><span class="sa-spin"></span>${sh.dry ? "시험 실행 중(실제 커밋·배포 안 함)" : sh.step === "deploy" ? "운영 서버에 올리는 중" : "커밋 · 운영 배포 중"}${pr}</div>`;
    }
    if (sh.state === "dry") {
      // 시험 실행 결과: 저장소·서버에는 아무것도 하지 않았다
      const r = sh.result || {};
      if (sh.hidden) return "";
      return `<div class="sa-job${r.ok ? "" : " failed"}"><b>시험 실행 ${r.ok ? "통과" : "실패"}</b> — ${h(r.summary || "")}
          <div class="sa-line">실제 저장소와 운영 서버에는 아무것도 하지 않았습니다. ${sh.auto ? "처리 지침이 자동으로 실행" : h(who(sh.by)) + " 실행"} · 결과를 시험 채널에 알렸습니다.</div>
          ${r.output ? `<pre class="sa-pre sa-mono">${h(r.output)}</pre>` : ""}</div>
        <div class="sa-bar"><button type="button" class="sa-btn" data-do="ship-dismiss" title="이 글을 화면에서 지웁니다">메시지 지우기</button></div>`;
    }
    const c = sh.commit || {}, d = sh.deploy || {};
    const by = sh.auto ? "처리 지침이 자동으로 실행" : who(sh.by) + " 실행";
    const list = (title, arr) => arr && arr.length ? `<div class="sa-line"><b>${title}</b> ${arr.map(f => `<code>${h(f)}</code>`).join(" ")}</div>` : "";
    const out = x => x.output ? fold("ship-out", "실행 출력", `<pre class="sa-pre sa-mono">${h(x.output)}</pre>`, false) : "";
    const redeploy = label => sc.deploy && st.fix_status === "committed" ? `<button type="button" class="sa-btn primary" data-do="ship-redeploy"
        title="이미 커밋된 파일만 운영 서버에 올립니다(safepush). 배포 계획의 파일이 다르면 올리지 않습니다">${label}</button>` : "";
    let b = "";
    if (st.fix_commit) {
      b += `<div class="sa-line"><span class="sa-chip ok">커밋됨</span>
        <button type="button" class="sa-loc" data-copy="${h(st.fix_commit)}" title="눌러서 복사">${h(String(st.fix_commit).slice(0, 12))}</button> <span class="sa-why">${h(by)}</span></div>`;
    }
    if (sh.state === "deployed") {
      b += `<div class="sa-line"><span class="sa-chip ok">운영 반영됨</span> ${h(d.summary || "")}</div>` + list("올린 파일", d.files) + out(d);
    } else if (sh.state === "committed") {
      b += `<div class="sa-line sa-why">${h(d.summary || (sc.deploy ? "아직 운영 서버에 올리지 않았습니다." : "운영 배포가 꺼져 있어(slackai_deploy_enabled) 커밋까지만 했습니다."))}</div>`;
      if (redeploy("x")) b += `<div class="sa-bar">${redeploy("운영 배포")}</div>`;
    } else {
      const title = { commit_failed: "커밋 실패", deploy_failed: "운영 배포 실패", mismatch: "운영에 올리지 않음 — 배포 계획 확인 필요" }[sh.state] || sh.state;
      const x = sh.state === "commit_failed" ? c : d;
      if (sh.hidden) {
        b += `<div class="sa-line"><span class="sa-chip bad">${h(title)}</span> <span class="sa-why">메시지를 지웠습니다. 상태는 그대로입니다.</span></div>`;
      } else {
        b += `<div class="sa-job failed"><b>${h(title)}</b> — ${h(x.summary || "")}
          ${list("배포 계획에 없는 파일", d.missing)}${list("배포 계획에 있는 파일", sh.state === "mismatch" ? d.files : [])}
          ${sh.auto ? '<div class="sa-line">자동으로 실행한 건이라 이 주제의 자동 처리를 껐습니다(처리 기록 화면에서 다시 켭니다).</div>' : ""}
          ${x.output ? `<pre class="sa-pre sa-mono">${h(x.output)}</pre>` : ""}</div>`;
      }
      const bar = (sh.state === "commit_failed" ? "" : redeploy("재배포"))
        + (sh.hidden ? "" : '<button type="button" class="sa-btn" data-do="ship-dismiss" title="이 실패 글을 화면에서 지웁니다. 커밋·배포 상태는 바뀌지 않습니다">메시지 지우기</button>');
      if (bar) b += `<div class="sa-bar">${bar}</div>`;
    }
    return b;
  }

  function fixCard(st) {
    const pt = st.port || {}, pj = st.port_job, g = fixGuide(st), sc = st.ship_can || {}, sh = st.ship;
    // 실행: 처리 기록의 패치를 수정 지침에 따라 이 대학 소스에 맞춰 옮긴다(작업기). 보통은 접수 때 자동으로 걸리고, 걸 수 있는 티켓에만 버튼이 나온다
    const runBtn = label => pt.can && !busy(pj) && !(sh && sh.state === "wait") ? `<button type="button" class="sa-btn sm" data-do="fix-port"
        title="${h("처리 지침 «" + (pt.playbook || "") + "» 에 따라 처리 기록(" + (pt.baseline || "-") + ")의 패치를 이 대학 소스에 맞춰 옮깁니다. 여기서는 커밋하지 않습니다")}">${label}</button>` : "";
    const portLine = pj && pj.status !== "done" ? jobLine(pj, "port") : "";
    // 실행 취소: 만드는 중이면 일감을 취소하고, 아직 승인하지 않은 것이면 지운다
    const cancelBtn = st.port_cancel ? `<button type="button" class="sa-btn sm danger" data-do="fix-cancel" data-busy="${busy(pj) ? 1 : 0}"
        title="${h(busy(pj) ? "실행 중인 코드 수정 준비를 취소합니다" : "만들어 둔 코드 수정을 지웁니다. 소스에는 아무것도 하지 않았고, 다시 실행할 수 있습니다")}">실행 취소</button>` : "";
    const title = "코드 수정" + (g ? ` <small>${h(g.name)}</small>` : "");
    if (!st.fix_show) {
      const why = (st.fix_why ? `<p class="sa-footnote">코드 수정 없음 — ${h(st.fix_why)}</p>` : "")
        + (!pt.can && pt.why && !busy(pj) ? `<p class="sa-footnote">코드 수정 지침을 실행할 수 없음 — ${h(pt.why)}</p>` : "");
      if (!portLine && !pt.can && !cancelBtn) return why;
      return card("fix", title, (g ? `<span class="sa-chip">${h(FIX_MODE(g.auto))}</span>` : "")
                  + `<span class="sa-push sa-bar">${runBtn(st.fix_why ? "다시 실행" : "이 처리 지침 실행")}${cancelBtn}</span>`,
                  portLine + why + (!portLine && !why ? `<div class="sa-line sa-why">같은 건을 처리한 기록의 패치를 이 대학 소스에 맞춰 옮길 수 있습니다. 옮긴 결과는 여기에 보이고, 승인하기 전에는 소스에 아무것도 하지 않습니다.</div>` : ""));
    }
    const p = st.proposal;
    let b = portLine;
    let head = "";
    if (p) {
      const ci = p.commit_info || {};
      const where = p.base === "csms45" ? "csms45(공통 소스)" : (p.school || "이 대학") + " 저장소";
      const label = { proposed: ["확인 대기", "warn"], committing: ["커밋 · 배포 중", ""], approved: ["승인(직접 커밋)", "ok"], rejected: ["반려", "bad"],
                      committed: sh && sh.state === "deployed" ? ["운영 반영됨", "ok"] : ["커밋됨", "ok"], blocked: ["코드 수정 없음", "bad"] }[p.status] || [p.status, ""];
      head = `<span class="sa-chip ${label[1]}">${h(label[0])}</span>${g ? `<span class="sa-chip">${h(FIX_MODE(g.auto))}</span>` : ""}
        <span class="sa-note sa-push">기준 ${h(p.revision || "-")} · 반영할 곳: ${h(where)}</span>${p.status === "proposed" ? runBtn("다시 실행") : ""}${cancelBtn}`;
      b += `<div class="sa-md">${bullets(p.summary_md)}</div>`;
      (p.lint || []).forEach(l => { b += `<div class="sa-line sa-err">${h(l)}</div>`; });
      if (p.diff) {
        b += diffHtml(p) + `<div class="sa-line sa-why"><a href="${API}?r=patch&id=${encodeURIComponent(p.request_id)}">패치 파일 받기</a>${p.diff_cut ? " · 화면에는 앞부분만 보입니다" : ""}</div>`;
      }
      if (ci.state === "failed") b += `<div class="sa-job failed">코드 반영 실패 — ${h(ci.summary || "")}${ci.output ? `<pre class="sa-pre sa-mono">${h(ci.output)}</pre>` : ""}</div>`;
      b += shipBlock(st);
      if (p.status === "proposed" || p.status === "rejected") {
        if (sc.commit) {
          // 승인: 작업기가 그 대학 저장소에 커밋하고(svn · git) 운영 서버에 올린다
          const msg = fixMsgs[S.sel] != null ? fixMsgs[S.sel] : (p.commit_msg || "");
          b += `<div class="sa-approve">
            <label for="fix-msg">커밋 메시지 (끝에 #bugfix · #improve · #security)</label>
            <input type="text" class="sa-in wide" id="fix-msg" maxlength="300" value="${h(msg)}">
            <div class="sa-bar">
              <button type="button" class="sa-btn primary big" data-do="ship-run" ${(p.lint || []).length ? "disabled" : ""}
                title="${h(!sc.live ? "테스트 지침: 패치가 지금 소스에 들어가는지만 확인하고 결과를 시험 채널에 알립니다. 실제 커밋·배포는 하지 않습니다" : "이 diff 그대로 " + where + " 에 커밋" + (sc.deploy ? "하고, 그 파일만 운영 서버에 올립니다" : "합니다(운영 배포는 꺼져 있습니다)"))}">${!sc.live ? "승인 (시험 실행)" : sc.deploy ? "승인 (커밋 및 배포)" : "승인 (커밋)"}</button>
              ${p.status === "proposed" ? '<button type="button" class="sa-btn danger" data-do="fix-reject">반려</button>' : ""}
            </div></div>`;
        } else {
          const bot = st.commit_enabled && p.vcs === "git";
          const msg = fixMsgs[S.sel] != null ? fixMsgs[S.sel] : (p.commit_msg || "");
          b += `<div class="sa-approve">
            ${bot ? `<label for="fix-msg">커밋 메시지 (끝에 #bugfix · #improve · #security)</label>
              <input type="text" class="sa-in wide" id="fix-msg" maxlength="300" value="${h(msg)}">` : `<div class="sa-line sa-why">커밋·배포 실행이 꺼져 있어(slackai_commit_enabled) 승인한 뒤 패치를 받아 직접 커밋합니다.</div>`}
            <div class="sa-bar">
              <button type="button" class="sa-btn primary big" data-do="fix-approve" ${(p.lint || []).length ? "disabled" : ""}
                title="${h(bot ? "이 diff 그대로 " + where + " 에 워커가 커밋·push 합니다. 완료 답변은 코드 적용이 끝난 뒤 자동으로 만들어집니다" : "이 내용으로 진행한다고 확정합니다")}">${bot ? "승인하고 코드 반영" : "승인"}</button>
              ${p.status === "proposed" ? '<button type="button" class="sa-btn danger" data-do="fix-reject">반려</button>' : ""}
            </div></div>`;
        }
      }
    }
    return card("fix", title, head, b);
  }

  // 반영: 커밋 → 해당 대학 적용 · 모든 대학 긴급 패치
  function applyCard(st) {
    const p = st.proposal;
    if (st.ship || !st.fix_show || !p || !["committing", "approved", "committed"].includes(p.status)) return "";   // 처리 지침 실행의 커밋·배포는 코드 수정 카드가 보인다
    const ci = p.commit_info || {}, d = p.deploy || {};
    let b = "";
    if (p.status === "committing") {
      b += `<div class="sa-job"><span class="sa-spin"></span>워커가 커밋·push 하는 중${st.commit_job && st.commit_job.progress ? " — " + h(st.commit_job.progress) : ""}</div>`;
    } else if (p.status === "approved") {
      b += `<div class="sa-line">승인했습니다(${h(who(p.decided_by))}). 패치를 받아 직접 커밋한 뒤 기록하세요.</div>
        <div class="sa-bar"><input type="text" class="sa-in" id="commit-in" maxlength="40" placeholder="${p.vcs === "svn" ? "커밋한 리비전 (예: r1234)" : "커밋 아이디"}">
          <button type="button" class="sa-btn primary" data-do="fix-commit">커밋 기록</button></div>`;
    } else {
      const repo = ci.target === "school" || p.base !== "csms45" ? (p.school || "대학") + " 저장소" : "csms45";
      b += `<div class="sa-line">${ci.practice ? '<span class="sa-chip warn">연습 — 가짜 커밋</span> ' : ""}<span class="sa-chip ok">커밋됨</span>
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
          b += `<div class="sa-line" style="margin-top:14px"><span class="sa-chip ${d.state === "deployed" ? "ok" : d.state === "failed" || (d.state === "previewed" && !d.ok) ? "bad" : ""}">${h(DEP_TARGET[d.target] || DEP_TARGET.one)} · ${h(DEP_STATE[d.state] || d.state)}</span> ${h(d.summary || "")}</div>`;
          if (d.output) b += fold("depout", "실행 결과", `<pre class="sa-pre sa-mono">${h(d.output)}</pre>`, d.state === "previewed" || d.state === "failed");
          if (canRun) b += `<div class="sa-bar"><button type="button" class="sa-btn primary big" data-do="dep-run" data-target="${h(d.target || "one")}">확인하고 실행 — ${h(DEP_TARGET[d.target] || DEP_TARGET.one)}</button></div>`;
        }
      }
    }
    if (st.practice && (ci.practice || p.status === "approved") && p.status !== "committing") {
      b += `<div class="sa-bar"><span class="sa-grow"></span><button type="button" class="sa-btn" data-do="practice-reset" title="연습으로 진행한 승인·가짜 커밋·가짜 적용을 지우고 수정안을 다시 검토 대기로 돌립니다">연습 되돌리기</button></div>`;
    }
    return card("apply", "반영", "", b);
  }

  // 처리 지침·서버 조치(해당하는 티켓만). 조치 결과를 댓글에 옮겨 적기 쉽게 댓글 남기기 바로 위에 둔다
  function playbookCard(st) {
    const p = st.playbook;
    if (!p) return "";
    const args = Object.keys(p.args || {}).map(k => `${h(k)}=${h(p.args[k])}`).join(", ");
    let o = "";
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
    return card("playbook", `처리 지침 <small>${h(p.name)}</small>`, `<span class="sa-chip">${h(PB_KIND[p.kind] || p.kind)}</span>
      <span class="sa-chip">맞는 정도 ${Math.round((Number(p.conf) || 0) * 100)}%</span>${p.auto_ready ? '<span class="sa-chip ok">봇이 스스로 답변</span>' : ""}`, o);
  }

  // 이 티켓의 커밋 전부: 티켓에 직접 붙인 것 + ai-coach 처리 기록에만 붙어 있는 것
  function commitList(st) {
    const tc = (st.commits || []).map(c => ({ key: "tc-" + c.id, commit_id: c.commit_id, repo: c.commit_repo, diff: c.diff, cut: c.diff_cut, note: c.note, by: c.user_name, at: c.updated_at, compare: c.compare }));
    const runs = (st.coach || []).filter(r => r.commit_id && !tc.some(c => c.commit_id === r.commit_id))
      .map(r => ({ key: "run-" + r.id, commit_id: r.commit_id, repo: r.commit_repo, diff: r.commit_diff, cut: r.commit_diff_cut, note: "", by: r.commit_by || r.user_name, at: r.commit_at || r.updated_at, compare: r.compare }));
    return tc.concat(runs);
  }
  function commitChip(c, len) {
    return `<button type="button" class="sa-chip ${c.diff ? "ok" : ""} sa-cid" data-diff="${h(c.key)}" title="${h(c.diff ? "변경 내용 보기" : "아이디만 있고 변경 내용(diff)은 저장되지 않았습니다")}">${h(len ? String(c.commit_id).slice(0, len) : c.commit_id)}</button>`;
  }
  const repoName = repo => String(repo || "").replace(/^.*[\/]/, "").replace(/\.git$/, "");

  // 커밋 변경 내용 창. 서버는 저장소에 닿지 않으므로, 커밋을 붙일 때 함께 저장된 diff 를 보여 준다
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
        ${c.repo ? `<span class="sa-chip" title="${h(c.repo)}">${h(repoName(c.repo))}</span>` : ""}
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

  // ───────────────────────────────────────────── 첨부 파일(문의 원문의 첨부 · 댓글에 붙은 파일)
  // 슬랙 파일은 로그인한 사람의 슬랙 토큰이 있어야 받을 수 있어, 업무 화면의 파일 창구(slack/file.php)를 거쳐 받는다
  const fileUrl = (u, name) => "../slack/file.php?u=" + encodeURIComponent(u) + (name ? "&dl=1&name=" + encodeURIComponent(name) : "");
  const fileSize = n => !n ? "" : n < 1024 ? n + " B" : n < 1048576 ? Math.round(n / 1024) + " KB" : (n / 1048576).toFixed(1) + " MB";
  const fileExt = name => { const m = /\.([A-Za-z0-9]{1,5})$/.exec(name || ""); return m ? m[1].toUpperCase() : "파일"; };
  const canView = f => (f.kind === "image" && !!f.view) || (f.kind === "video" && !!f.play);
  const failed = new Set();   // 받지 못한 그림 주소 — 다시 그릴 때 깨진 그림 대신 이름표로 보여 준다
  // group: 어느 목록인지("rq" 문의 원문, "c3" 네 번째 댓글). 그림·동영상을 누르면 그 목록 안에서 넘겨 본다
  function filesHtml(files, group) {
    if (!files || !files.length) return "";
    return `<div class="sa-atts">${files.map((f, i) => {
      const tip = h(f.name + (f.size ? " · " + fileSize(f.size) : ""));
      const pic = f.thumb && !failed.has(fileUrl(f.thumb)) ? `<img src="${h(fileUrl(f.thumb))}" alt="${h(f.name)}" loading="lazy">` : "";
      if (canView(f) && (pic || f.kind === "video")) {
        return `<a class="sa-att pic" href="${h(fileUrl(f.view || f.play))}" data-att="${group}:${i}" title="${tip} — 눌러서 크게 보기" target="_blank" rel="noopener">
          ${pic}${f.kind === "video" ? `<span class="sa-att-play">${ic("play")}</span>` : ""}</a>`;
      }
      const open = f.kind === "pdf" && f.view;   // pdf 는 새 탭에서 바로 본다. 그 밖은 내려받는다
      const href = open ? fileUrl(f.view) : f.url ? fileUrl(f.url, f.name) : f.link;
      const label = `${ic(f.url ? "clip" : "ext")}<span class="nm">${h(f.name)}</span>${f.size ? `<span class="sz">${fileSize(f.size)}</span>` : ""}`;
      if (!href) return `<span class="sa-att none" title="슬랙에서 받을 수 없는 파일입니다">${label}</span>`;
      const attrs = `href="${h(href)}" title="${tip} — ${open ? "새 탭에서 보기" : f.url ? "내려받기" : "슬랙에서 열기"}"${open || !f.url ? ' target="_blank" rel="noopener"' : ""}`;
      return pic && !canView(f) ? `<a class="sa-att pic" ${attrs}>${pic}<span class="sa-att-tag">${h(fileExt(f.name))}</span></a>` : `<a class="sa-att" ${attrs}>${label}</a>`;
    }).join("")}</div>`;
  }
  function groupFiles(group) {
    if (group === "rq") return ((S.st || {}).request || {}).files || [];
    const c = ((threads[S.sel] || {}).comments || [])[+group.slice(1)];
    return (c && c.files) || [];
  }
  // 그림 · 동영상 크게 보기. 같은 목록에 여러 개면 ← → 로 넘긴다. 그림을 누르면 원래 크기와 창 맞춤을 오간다
  let viewer = null;   // { list: 볼 수 있는 파일들, i: 지금 보는 것 }
  function showFile(group, i) {
    const all = groupFiles(group), list = all.filter(canView), at = list.indexOf(all[i]);
    if (at < 0) return;
    viewer = { list, i: at };
    paintViewer();
  }
  function moveViewer(step) {
    if (!viewer || viewer.list.length < 2) return;
    viewer.i = (viewer.i + step + viewer.list.length) % viewer.list.length;
    paintViewer();
  }
  function paintViewer() {
    let dlg = $("sa-view");
    if (!dlg) {
      dlg = document.createElement("dialog");
      dlg.id = "sa-view"; dlg.className = "sa-dlg sa-viewer"; dlg.tabIndex = -1;
      (document.querySelector(".sa-body") || document.body).appendChild(dlg);
      dlg.addEventListener("click", e => {
        if (e.target === dlg || e.target.closest("[data-close]")) { dlg.close(); return; }
        const mv = e.target.closest("[data-move]");
        if (mv) moveViewer(+mv.dataset.move);
        else if (e.target.matches(".sa-viewer-b img")) dlg.classList.toggle("zoom");
      });
      dlg.addEventListener("keydown", e => { if (e.key === "ArrowLeft") moveViewer(-1); else if (e.key === "ArrowRight") moveViewer(1); });
      dlg.addEventListener("close", () => { dlg.innerHTML = ""; viewer = null; });   // 닫으면 동영상도 멈춘다
    }
    const f = viewer.list[viewer.i], n = viewer.list.length;
    dlg.classList.remove("zoom");
    dlg.innerHTML = `<header class="sa-dlg-h">
        <b class="sa-viewer-n">${h(f.name)}</b>
        <span class="sa-why">${h([fileSize(f.size), n > 1 ? `${viewer.i + 1} / ${n}` : ""].filter(Boolean).join(" · "))}</span>
        <span class="sa-grow"></span>
        ${f.link ? `<a class="sa-btn sm" href="${h(f.link)}" target="_blank" rel="noopener">슬랙에서 열기${ic("ext")}</a>` : ""}
        ${f.url ? `<a class="sa-btn sm" href="${h(fileUrl(f.url, f.name))}">${ic("down")}내려받기</a>` : ""}
        <button type="button" class="sa-btn sm" data-close="1">닫기</button>
      </header>
      <div class="sa-dlg-b sa-viewer-b">
        ${f.kind === "video" ? `<video src="${h(fileUrl(f.play))}" controls preload="metadata" playsinline${f.thumb ? ` poster="${h(fileUrl(f.thumb))}"` : ""}></video>`
          : `<img src="${h(fileUrl(f.view))}" alt="${h(f.name)}" title="누르면 원래 크기로 봅니다">`}
        ${n > 1 ? `<button type="button" class="sa-viewer-mv prev" data-move="-1" aria-label="이전 파일" title="이전 (←)">${ic("left")}</button>
          <button type="button" class="sa-viewer-mv next" data-move="1" aria-label="다음 파일" title="다음 (→)">${ic("right")}</button>` : ""}
      </div>`;
    if (!dlg.open) dlg.showModal();
    dlg.focus();   // 다시 그려도 ← → · Esc 가 창에서 먹게 한다
  }
  // 그림을 받지 못하면(슬랙 로그인이 풀렸거나 파일이 지워짐) 깨진 그림 대신 이름표·안내로 바꾼다
  let failTimer = 0;
  document.addEventListener("error", e => {
    const img = e.target;
    if (!img || img.tagName !== "IMG") return;
    if (img.closest(".sa-att")) {
      failed.add(img.getAttribute("src"));
      clearTimeout(failTimer); failTimer = setTimeout(() => paintTicket(false), 50);
    } else if (img.closest(".sa-viewer-b")) {
      const note = document.createElement("div");
      note.className = "sa-blank";
      note.textContent = "그림을 받지 못했습니다. 슬랙 로그인이 풀렸거나 파일이 지워졌을 수 있습니다.";
      img.replaceWith(note);
    }
  }, true);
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
      ? `<div class="sa-md ${cls || ""}">${md(t, true)}</div>` : `<div class="sa-plain ${cls || ""}">${linkify(t)}</div>`;
  }

  // 문의 · 댓글 탭: 문의 원문 → 슬랙에서 실제로 주고받은 댓글 → (처리 지침) → 댓글 남기기
  function originPanel(st) {
    const rq = st.request || {}, t = threads[S.sel] || { loading: true, comments: [] };
    const n = t.comments.length;
    const list = n ? `<ol class="sa-thread">${t.comments.map((c, i) => `<li class="sa-cm">${avatar(c.who)}
        <div><div class="sa-cm-h"><b>${h(c.who)}</b><time>${h(c.at)}</time></div>${c.text ? rich(c.text, "sa-cm-t") : ""}${filesHtml(c.files, "c" + i)}</div></li>`).join("")}</ol>`
      : `<div class="sa-why">${t.loading ? "슬랙에서 댓글을 읽는 중…" : t.ok ? "아직 댓글이 없습니다." : h(t.why || "댓글을 읽지 못했습니다.")}</div>`;
    const id = S.sel, a = st.analysis || {}, co = (st.coach || [])[0] || {};
    const text = drafts[id] != null ? drafts[id] : "";
    const fills = [
      co.reply ? `<button type="button" class="sa-btn sm" data-do="cm-coach" title="ai-coach 처리 기록의 '고객 답변 요지'를 입력 칸에 넣습니다">처리 기록의 답변 요지</button>` : "",
      a.reply_md ? `<button type="button" class="sa-btn sm" data-do="cm-ai" title="AI 가 만든 답변 초안을 입력 칸에 넣습니다">AI 초안</button>` : "",
      st.proposal && st.proposal.status === "committed" ? `<button type="button" class="sa-btn sm" data-do="reply-make" ${busy(st.reply_job) ? "disabled" : ""}
        title="반영된 내용(커밋·적용 시각과 범위)으로 완료 답변 초안을 다시 만듭니다">반영 내용으로 초안 만들기</button>` : "",
    ].filter(Boolean).join("");
    const write = `${jobLine(st.reply_job, "reply")}
      ${fills ? `<div class="sa-fill"><span>입력 칸 채우기</span>${fills}</div>` : ""}
      <textarea class="sa-reply" id="reply" maxlength="${REPLY_MAX}" rows="${Math.min(14, Math.max(4, text.split("\n").length + 1))}" placeholder="이 티켓에 남길 댓글을 적으세요. 슬랙 티켓 스레드에 내 이름으로 달립니다.">${h(text)}</textarea>
      <div class="sa-mnline" id="reply-mn"${mentionNames(id, text).length ? "" : " hidden"}>${mentionLine(id, text)}</div>
      <div class="sa-bar">
        <span class="sa-why sa-grow"><kbd>@</kbd> 를 치면 멘션할 사람을 고릅니다. <kbd>Ctrl</kbd>+<kbd>Enter</kbd> 로도 남길 수 있고, 남긴 뒤에는 슬랙에서 고치거나 지울 수 있습니다.</span>
        <span class="sa-count"><span id="reply-n">${text.length.toLocaleString("ko-KR")}</span> / ${REPLY_MAX.toLocaleString("ko-KR")}</span>
        <button type="button" class="sa-btn primary big" data-do="cm-post" ${posting[id] ? "disabled" : ""}>${posting[id] ? "남기는 중…" : "댓글 남기기"}</button></div>`;
    const atts = rq.files || [];
    return card("origin", "문의 원문", atts.length ? `<span class="sa-note">${ic("clip")}첨부 ${atts.length}개</span>` : "",
          (rq.body ? rich(rq.body, "sa-prose") : '<div class="sa-why">원문이 없습니다.</div>') + filesHtml(atts, "rq"))
      + card("thread", `슬랙 댓글${t.loading && !n ? "" : ` <small>${n}</small>`}`,
          `<button type="button" class="sa-btn sm sa-push" data-do="thread-reload" ${t.loading ? "disabled" : ""} title="슬랙에서 댓글을 다시 읽습니다">${t.loading ? "읽는 중…" : "새로 고침"}</button>`, list)
      + playbookCard(st)
      + card("reply", "댓글 남기기", '<span class="sa-note">실제 슬랙 티켓에 내 이름으로 달립니다</span>', write);
  }

  // ───────────────────────────────────────────── 댓글의 @멘션
  // 댓글 칸에 @ 를 치면 사람 목록이 뜬다(업무 화면과 같은 후보: 티켓의 요청자·담당자로 나온 적이 있는 사람. 이 티켓에 나온 사람이 앞에 온다).
  // 고르면 칸에는 "@이름" 이 들어가고, 남길 때 슬랙이 알아보는 <@사용자 아이디> 로 바꿔 보낸다. 목록에서 고른 것만 멘션이 된다(손으로 적은 @이름 은 글자 그대로 간다).
  let people = null, peopleWait = null;   // [{id, name}] — 화면을 열 때 한 번 읽는다
  const picked = {};                      // 티켓별로 고른 멘션: { 이름: 슬랙 사용자 아이디 }
  const mn = { open: false, list: [], i: 0, start: 0, defer: false, navAt: 0, pickAt: -1e9 };
  function loadPeople() {
    if (!peopleWait) peopleWait = get("r=people").then(d => { people = d.people || []; }, () => { peopleWait = null; });
    return peopleWait;
  }
  // 지금 글에 남아 있는, 목록에서 고른 멘션의 이름들(긴 이름부터 — 이름이 겹쳐도 맞는 사람으로 바뀌게)
  function mentionNames(id, text) {
    return Object.keys(picked[id] || {}).filter(n => String(text || "").includes("@" + n)).sort((a, b) => b.length - a.length);
  }
  function mentionLine(id, text) {
    const names = mentionNames(id, text);
    return names.length ? `<span>멘션 ${names.length}명</span>${names.map(n => `<b>@${h(n)}</b>`).join("")}<span>남기면 슬랙에서 알림이 갑니다</span>` : "";
  }
  // 고른 멘션을 슬랙 표기로: "@이름" → "<@U…>"
  function withMentions(id, text) {
    const names = mentionNames(id, text);
    if (!names.length) return text;
    const re = new RegExp("@(" + names.map(n => n.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")).join("|") + ")", "g");
    return text.replace(re, (m, n) => "<@" + picked[id][n] + ">");
  }
  // 글상자 안 커서의 화면 좌표. 글상자와 같은 모양의 숨은 상자에 커서 앞까지의 글을 넣어 잰다
  function caretXY(ta, pos) {
    const cs = getComputedStyle(ta), box = document.createElement("div"), mark = document.createElement("span");
    ["fontFamily", "fontSize", "fontWeight", "fontStyle", "letterSpacing", "lineHeight", "wordSpacing", "tabSize", "textIndent",
     "paddingTop", "paddingRight", "paddingBottom", "paddingLeft", "borderTopWidth", "borderRightWidth", "borderBottomWidth", "borderLeftWidth"].forEach(k => { box.style[k] = cs[k]; });
    Object.assign(box.style, { position: "absolute", left: "-9999px", top: "0", visibility: "hidden", boxSizing: "content-box", borderStyle: "solid", whiteSpace: "pre-wrap", overflowWrap: "break-word",
      width: ta.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight) + "px" });
    box.textContent = ta.value.slice(0, pos);
    mark.textContent = "\u200b";
    box.appendChild(mark);
    document.body.appendChild(box);
    const r = ta.getBoundingClientRect(), at = { x: r.left + mark.offsetLeft - ta.scrollLeft, y: r.top + mark.offsetTop - ta.scrollTop, lh: mark.offsetHeight };
    box.remove();
    return at;
  }
  function mentionHide() {
    mn.open = false; mn.defer = false; mn.list = [];
    const el = $("sa-mn");
    if (el) el.hidden = true;
  }
  function mentionPlace() {
    const el = $("sa-mn"), ta = $("reply");
    if (!el || !ta || !mn.open) return;
    const c = caretXY(ta, mn.start), below = c.y + c.lh + 6;
    el.style.left = Math.max(8, Math.min(innerWidth - el.offsetWidth - 8, c.x)) + "px";
    el.style.top = (below + el.offsetHeight > innerHeight - 8 ? Math.max(8, c.y - el.offsetHeight - 6) : below) + "px";
  }
  function mentionPaint() {
    let el = $("sa-mn");
    if (!el) {
      el = document.createElement("div");
      el.id = "sa-mn"; el.className = "sa-mn"; el.setAttribute("role", "listbox"); el.setAttribute("aria-label", "멘션할 사람");
      (document.querySelector(".sa-body") || document.body).appendChild(el);
      el.addEventListener("mousedown", e => {   // 누르는 동안 글상자의 커서를 잃지 않게 한다
        e.preventDefault();
        const b = e.target.closest("[data-mn]");
        if (b) mentionPick(+b.dataset.mn);
      });
    }
    el.innerHTML = mn.list.map((u, i) => `<div class="sa-mn-i${i === mn.i ? " on" : ""}" data-mn="${i}" role="option" aria-selected="${i === mn.i}">${avatar(u.name, true)}<span>${h(u.name)}</span>${u.near ? "<small>이 티켓</small>" : ""}</div>`).join("");
    el.hidden = false;
    mentionPlace();
    const on = el.querySelector(".on");
    if (on) on.scrollIntoView({ block: "nearest" });
  }
  // 커서 바로 앞이 "@글자" 이면 목록을 띄운다. 메일 주소(영문·숫자 뒤의 @)는 멘션으로 보지 않는다
  function mentionUpdate(ta) {
    const m = ta && ta.selectionStart === ta.selectionEnd ? /(?:^|[^\w@.])@([^\s@]{0,20})$/.exec(ta.value.slice(0, ta.selectionStart)) : null;
    if (!m) return mentionHide();
    if (!people) { loadPeople().then(() => { if (people && document.activeElement === ta) mentionUpdate(ta); }); return; }
    const q = m[1].toLowerCase(), rq = (S.st && S.st.request) || {};
    const near = new Set(String(rq.asg || "").split(/,\s*/).concat(rq.req || "", ((threads[S.sel] || {}).comments || []).map(c => c.who)));
    const hit = people.filter(u => u.name.toLowerCase().includes(q)).map(u => ({ id: u.id, name: u.name, near: near.has(u.name) }));
    const list = hit.filter(u => u.near).concat(hit.filter(u => !u.near)).slice(0, 8);
    if (!list.length) return mentionHide();
    Object.assign(mn, { open: true, list, i: 0, start: ta.selectionStart - m[1].length - 1 });
    mentionPaint();
  }
  function mentionPick(i) {
    const ta = $("reply"), u = mn.list[i];
    if (!ta || !u || !mn.open) return mentionHide();
    const end = ta.selectionStart;
    if (!/^@[^\s@]*$/.test(ta.value.slice(mn.start, end))) return mentionHide();   // 그사이 커서가 다른 곳으로 갔다
    ta.setRangeText("@" + u.name + " ", mn.start, end, "end");
    (picked[S.sel] = picked[S.sel] || {})[u.name] = u.id;
    mn.pickAt = performance.now();
    mentionHide();
    replyChanged(ta);
  }
  // 댓글 칸의 글이 바뀌었다: 적던 글을 기억하고 글자 수 · 멘션 줄을 고친다
  function replyChanged(ta) {
    drafts[S.sel] = ta.value;
    const n = $("reply-n"), line = $("reply-mn");
    if (n) n.textContent = ta.value.length.toLocaleString("ko-KR");
    if (line) { line.innerHTML = mentionLine(S.sel, ta.value); line.hidden = !line.innerHTML; }
  }
  // 목록이 떠 있을 때: ↑ ↓ 로 고르고 Enter · Tab 으로 넣고 Esc 로 닫는다. 한글을 조합하는 중에는 브라우저가 같은 키를 두 번 알리거나(조합 중 한 번, 끝난 뒤 한 번)
  // 키 이름을 Process 로 알리기도 해서, 조합 중의 Enter · Tab 은 조합이 끝난 뒤에 넣고(mn.defer) 연달아 온 같은 키는 한 번만 센다
  document.addEventListener("keydown", e => {
    if (e.target.id !== "reply") return;
    const key = e.key === "Process" || e.key === "Unidentified" ? e.code.replace(/^Numpad/, "") : e.key;
    if (key === "Enter" && e.timeStamp - mn.pickAt < 120) { e.preventDefault(); return; }   // 방금 멘션을 넣은 그 Enter 가 한 번 더 왔다
    if (mn.open) {
      if (key === "ArrowDown" || key === "ArrowUp") {
        e.preventDefault();
        if (e.timeStamp - mn.navAt < 40) return;
        mn.navAt = e.timeStamp;
        mn.i = (mn.i + (key === "ArrowDown" ? 1 : mn.list.length - 1)) % mn.list.length;
        mentionPaint();
        return;
      }
      if (key === "Enter" || key === "Tab") {
        e.preventDefault();
        if (e.isComposing || e.keyCode === 229) mn.defer = true; else mentionPick(mn.i);
        return;
      }
      if (key === "Escape") { e.preventDefault(); e.stopPropagation(); mentionHide(); return; }
    }
    if (key === "Enter" && (e.ctrlKey || e.metaKey) && !e.isComposing && S.st) { e.preventDefault(); DO["cm-post"](); }
  }, true);
  const mentionDeferred = e => { if (e.target.id === "reply" && mn.defer) { mn.defer = false; setTimeout(() => mentionPick(mn.i), 0); } };
  document.addEventListener("compositionend", mentionDeferred);
  document.addEventListener("keyup", e => {
    mentionDeferred(e);
    if (e.target.id === "reply" && /^(Arrow(Left|Right)|Home|End)$/.test(e.key)) mentionUpdate(e.target);   // 커서를 옮겼다
  });
  document.addEventListener("beforeinput", e => {   // 멘션을 넣는 Enter 가 줄바꿈까지 넣지 않게 한다
    if (e.target.id === "reply" && e.inputType === "insertLineBreak" && (mn.defer || e.timeStamp - mn.pickAt < 120)) e.preventDefault();
  });
  document.addEventListener("mousedown", e => { if (mn.open && !e.target.closest("#sa-mn")) setTimeout(() => { const ta = $("reply"); if (ta && document.activeElement === ta) mentionUpdate(ta); else mentionHide(); }, 0); });
  document.addEventListener("scroll", () => { if (mn.open) mentionPlace(); }, true);
  window.addEventListener("resize", () => { if (mn.open) mentionPlace(); });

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
    const one = c => `<div class="sa-tc">
        <div class="sa-tc-h">${commitChip({ key: "tc-" + c.id, commit_id: c.commit_id, diff: c.diff }, 0)}${c.commit_repo ? `<span class="sa-why">${h(repoName(c.commit_repo))}</span>` : ""}
          <b>${h(c.user_name || "?")}</b><span class="sa-why">${h(hm(c.updated_at))}</span></div>
        ${c.note ? `<div class="sa-line">${h(c.note)}</div>` : ""}
        ${compareBox({ compare: c.compare })}
        ${c.diff ? fold("tc-diff-" + c.id, `커밋 내용(diff)${c.diff_cut ? " — 앞부분만" : ""}`, diffHtml({ diff: c.diff }), false) : ""}
        <div class="sa-bar"><span class="sa-why sa-grow">${c.diff ? "" : "변경 내용(diff)은 없습니다. 같은 아이디로 다시 저장하면서 diff 를 붙여 넣을 수 있습니다."}</span>
          ${c.diff ? `<button type="button" class="sa-btn sm" data-diff="tc-${c.id}">변경 내용 크게 보기</button>` : ""}
          <button type="button" class="sa-btn sm danger" data-do="tc-del" data-row="${c.id}">지우기</button></div>
      </div>`;
    const form = `<div class="sa-commit">
        <div class="sa-sub">커밋 붙이기</div>
        <input type="text" class="sa-in sa-mono" id="tc-id" maxlength="41" placeholder="git 커밋 아이디(7자 이상) 또는 svn 리비전(r1234)">
        <input type="text" class="sa-in" id="tc-note" maxlength="300" placeholder="(선택) 메모 — 어떻게 처리했는지 한 줄">
        <textarea class="sa-reply sa-mono" id="tc-diff" rows="5" placeholder="(선택) 그 커밋의 diff — git show <커밋> 또는 svn diff -c <리비전> 의 출력"></textarea>
        <div class="sa-bar"><span class="sa-why sa-grow">ai-coach 를 쓰지 않고 처리했어도 남길 수 있습니다. 커밋이 여러 개면 하나씩 저장합니다.</span>
          <button type="button" class="sa-btn primary" data-do="tc-save">커밋 저장</button></div>
      </div>`;
    return card("tcommits", "이 티켓의 커밋", list.length ? `<span class="sa-chip ok">${list.length}개</span>` : '<span class="sa-note">아직 없습니다</span>', list.map(one).join("") + form);
  }

  // 이 티켓을 사람이 ai-coach 로 처리한 기록(여러 사람이 처리했으면 최신 것이 펼쳐진다)
  function coachCard(st) {
    const runs = st.coach || [];
    if (!runs.length) {
      return card("coach", "ai-coach 처리 기록", '<span class="sa-note">아직 없습니다</span>', `<div class="sa-emptyrow">
        <div class="sa-emptyrow-t"><b>이 티켓을 ai-coach 로 처리한 기록이 없습니다</b>
          <span>"내 PC 에서 처리" 명령을 복사해 내 PC 의 Claude Code 에 붙여 넣으면, 처리한 내용(요약 · 원인 · 조치 · 고친 내용)이 여기에 쌓입니다.</span></div>
        <button type="button" class="sa-btn" data-do="coach">명령 복사</button></div>`);
    }
    const sec = (title, text, kind) => text ? fieldRow(title, techify(md(kind && kind !== "reply" ? sentences(text) : text)), kind) : "";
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
      const inner = `<div class="sa-run-meta">${chips}</div>
        <div class="sa-why sa-run-topic">주제: <b>${h(r.topic_label)}</b>${how ? " · " + h(how) : ""}</div>
        ${r.wrong && r.wrong_note ? `<div class="sa-line sa-co-wrong">틀린 점: ${h(r.wrong_note)}</div>` : ""}
        <div class="sa-rows">${sec("요약", r.summary, "sum")}${sec("원인", r.cause, "cause")}${sec("조치", r.resolution, "fixd")}${sec("고객 답변 요지", r.reply, "reply")}</div>
        ${compareBox(r)}
        ${r.diff ? fold("co-diff-" + r.id, `AI 가 제안한 수정(diff)${nfiles(r.diff)}${r.diff_cut ? " · 앞부분만" : ""}`, diffHtml({ diff: r.diff }), i === 0 && !r.commit_diff) : ""}
        ${r.commit_diff ? fold("co-cdiff-" + r.id, `실제 커밋 ${String(r.commit_id).slice(0, 8)}(diff)${nfiles(r.commit_diff)}${r.commit_diff_cut ? " · 앞부분만" : ""}`, diffHtml({ diff: r.commit_diff }), false) : ""}
        ${commitBox(r)}
        ${r.auto_steps || r.auto_reason ? fold("co-auto-" + r.id, "같은 문의가 다시 오면(자동화 판단 · 절차)",
            `<div class="sa-rows">${sec("자동화 판단", r.auto_reason)}${sec("다시 쓸 수 있는 절차", r.auto_steps)}${sec("티켓마다 달라지는 값", r.auto_params)}</div>`, false) : ""}
        ${(r.files || []).length || (r.queries || []).length ? fold("co-src-" + r.id, `본 파일 ${(r.files || []).length}개${(r.queries || []).length ? ` · 조회 ${r.queries.length}건` : ""}`,
            ((r.files || []).length ? `<pre class="sa-pre sa-mono">${h(r.files.join("\n"))}</pre>` : "") + (r.queries || []).map(q => `<pre class="sa-pre sa-mono">${h(q)}</pre>`).join(""), false) : ""}
        <div class="sa-bar"><span class="sa-why sa-grow">틀림으로 표시한 기록은 새 문의와 대조할 때 쓰지 않습니다.</span>
          <button type="button" class="sa-btn sm${r.wrong ? "" : " danger"}" data-do="coach-wrong" data-run="${r.id}" data-to="${r.wrong ? 0 : 1}">${r.wrong ? "틀림 표시 풀기" : "틀림으로 표시"}</button></div>`;
      const head = `${avatar(r.user_name, true)}<b>${h(r.user_name || "?")}</b><span class="sa-why">${h(hm(r.updated_at))} 처리</span>`;
      return runs.length === 1 ? `<div class="sa-run"><div class="sa-run-h">${head}</div>${inner}</div>`
                               : `<details class="sa-run"${i === 0 ? " open" : ""}><summary class="sa-run-h">${head}<span class="sa-chip">${h(r.handling_label)}</span></summary>${inner}</details>`;
    };
    return card("coach", "ai-coach 처리 기록", `<span class="sa-chip ok">${runs.length === 1 ? "처리됨" : runs.length + "명이 처리"}</span>
      <a class="sa-more sa-push" href="coach.php" title="주제별 집계와 다른 티켓의 기록">전체 처리 기록 →</a>`, runs.map(one).join(""));
  }

  // AI 분석 카드 안의 [분석 요청]: 분석이 없거나 반려한 티켓에만 나온다(분석된 티켓을 다시 분석하는 칸은 없다)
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
    return `<div class="sa-emptyrow">
        <div class="sa-emptyrow-t"><b>${a ? "반려한 분석입니다" : "아직 분석하지 않은 티켓입니다"}</b>
          <span>${a ? "다시 분석할 수 있습니다." : "새 티켓은 처리 기록과 맞는 것만 자동으로 대조합니다. 요청하면 AI 가 문의 글과 과거 사례로 요약·원인·답변 초안을 만듭니다."}</span></div>
        <button type="button" class="sa-btn primary" data-do="reanalyze" ${busy(st.job) ? "disabled" : ""}>${a ? "다시 분석" : "분석 요청"}</button>
      </div>${off ? "" : `<div class="sa-line sa-why">${h(key)}${keyOpen ? "" : keyUi}</div>${keyOpen ? keyUi : ""}`}`;
  }

  // 티켓 정보의 LMS 값: 주소면 새 탭으로 여는 링크로(앞의 https:// 는 빼고 보여 준다). 글 속에 주소가 섞여 있으면 그 주소만 링크로
  function lmsHtml(v) {
    const t = String(v || "").trim();
    if (!t) return "";
    const m = /^<?(https?:\/\/[^\s|<>]+)(?:\|[^<>]*)?>?$/.exec(t);
    const url = m ? m[1] : /^[a-z0-9][a-z0-9-]*(?:\.[a-z0-9-]+)+(?:[\/?#]\S*)?$/i.test(t) ? "https://" + t : "";
    if (!url) return linkify(t);
    return `<a class="sa-link sa-lms" href="${h(url)}" target="_blank" rel="noopener noreferrer" title="${h(url)} — 새 탭에서 엽니다">${h(url.replace(/^https?:\/\//, "").replace(/\/$/, ""))}${ic("ext")}</a>`;
  }

  // ───────────────────────────────────────────── 접속정보(EnvHub)
  // 티켓의 대학이 EnvHub 에 있으면(st.access) 티켓 정보에 [접속정보] 가 붙는다. 누르면 그 대학의 접속 정보를 업무 화면과 같은 창구
  // (access/access_api.php)에서 받아, 티켓을 가리지 않는 떠 있는 창에 보여 준다(머리글을 끌어 옮기고 모서리로 크기를 바꾼다).
  // 비밀번호는 버튼을 누를 때 그 대학 것만 받아 가린 채로 둔다. 값은 이 창에만 있고, 서버로 보내거나 브라우저에 저장하지 않는다.
  const ACCESS_API = "../access/access_api.php", ACCESS_PAGE = "../access/access.php", ACC_MASK = "••••••••";
  let accSeq = 0, accVals = [];   // accVals: [복사]·[보기] 가 가리키는 값. 비밀번호를 HTML 속성에 적어 두지 않으려고 따로 둔다
  // EnvHub 의 서식 칸(Editor.js JSON) → 평문. 태그는 스크립트가 돌지 않는 문서로 읽어 글만 꺼낸다
  function accText(v) {
    v = String(v || "").trim();
    if (v[0] !== "{") return v;
    let d;
    try { d = JSON.parse(v); } catch (e) { return v; }
    if (!d || !Array.isArray(d.blocks)) return v;
    const strip = s => (new DOMParser().parseFromString(String(s == null ? "" : s), "text/html").body.textContent || "").replace(/\u00a0/g, " ");
    const item = it => typeof it === "string" ? strip(it) : [strip(it && it.content)].concat(((it && it.items) || []).map(item)).filter(Boolean).join("\n");
    return d.blocks.map(b => { const t = (b && b.data) || {}; return b && b.type === "list" ? (t.items || []).map(it => "• " + item(it)).join("\n") : strip(t.text); })
      .join("\n").replace(/\n{3,}/g, "\n\n").trim();
  }
  // 한 대학(접속 정보 한 벌). groups 는 EnvHub 화면과 같은 칸 묶음(공통 정보 · 테스트 서버 · 운영 서버)
  function accBlock(row, groups, withName) {
    const head = withName ? `<div class="sa-acc-nm">${h(row.name)}${row.ver ? `<span class="sa-chip sm">${h(row.ver)}</span>` : ""}</div>` : "";
    if (!row.access_id) return `<section class="sa-acc-blk">${head}<div class="sa-why">아직 접속정보가 등록되지 않았습니다. EnvHub 에서 등록할 수 있습니다.</div></section>`;
    const cell = f => {
      if (f.type === "check" || f.key === "name") return "";
      const raw = f.type === "rich" ? accText(row[f.key]) : String(row[f.key] || "").trim();
      if (!raw) return "";
      const pw = f.type === "pw", i = accVals.push(raw) - 1;
      const copy = pw || f.copy || f.type === "url" || /_id$/.test(f.key);
      return `<div class="sa-acc-row"><span class="k">${h(f.label)}</span>
        <span class="v">${pw ? `<span class="sa-acc-pw" data-acc-v="${i}">${ACC_MASK}</span>` : f.type === "url" ? linkify(raw) : h(raw)}</span>
        <span class="b">${pw ? `<button type="button" class="sa-btn sm" data-acc-eye="${i}">보기</button>` : ""}${copy ? `<button type="button" class="sa-btn sm" data-acc-copy="${i}">복사</button>` : ""}</span></div>`;
    };
    // 묶음 제목은 내려 읽는 동안 위에 붙어 있다 — 아이디·비밀번호가 테스트 서버 것인지 운영 서버 것인지 늘 보이게
    const secs = groups.map(g => { const rows = (g.fields || []).map(cell).join(""); return rows ? `<h4 class="sa-acc-sec">${h(g.title)}${withName ? `<span>${h(row.name)} ${h(row.ver || "")}</span>` : ""}</h4>${rows}` : ""; }).join("");
    return `<section class="sa-acc-blk">${head}${secs || '<div class="sa-why">적힌 내용이 없습니다.</div>'}</section>`;
  }
  function accPop() {
    let p = $("sa-acc");
    if (p) return p;
    p = document.createElement("div");
    p.id = "sa-acc"; p.className = "sa-pop"; p.hidden = true;
    p.setAttribute("role", "dialog"); p.setAttribute("aria-label", "접속정보");
    p.innerHTML = `<header class="sa-pop-h" title="끌어서 옮길 수 있습니다">${ic("key")}<b>접속정보</b><span class="sa-pop-t"></span>
        <a class="sa-btn sm sa-pop-hub" href="${ACCESS_PAGE}" target="_blank" rel="noopener" title="EnvHub 에서 엽니다(고치는 것은 거기서 합니다)" aria-label="EnvHub 에서 열기"><span>EnvHub</span>${ic("ext")}</a>
        <button type="button" class="sa-btn sm" data-acc-close="1" title="닫기 (Esc)">닫기</button></header>
      <div class="sa-pop-b"></div>`;
    (document.querySelector(".sa-body") || document.body).appendChild(p);
    // 머리글을 끌어 옮긴다(버튼·링크 위에서는 끌지 않는다). 머리글 한쪽은 늘 화면 안에 남긴다
    const head = p.querySelector(".sa-pop-h");
    let sx = 0, sy = 0, ox = 0, oy = 0;
    head.addEventListener("pointerdown", e => {
      if (e.button !== 0 || e.target.closest("button, a")) return;
      const b = p.getBoundingClientRect();
      sx = e.clientX; sy = e.clientY; ox = b.left; oy = b.top;
      p.style.width = b.width + "px";
      head.setPointerCapture(e.pointerId);
    });
    head.addEventListener("pointermove", e => {
      if (!head.hasPointerCapture(e.pointerId)) return;
      p.dataset.moved = "1";
      p.style.right = "auto";
      p.style.left = Math.max(80 - p.offsetWidth, Math.min(innerWidth - 80, ox + e.clientX - sx)) + "px";
      p.style.top = Math.max(0, Math.min(innerHeight - 44, oy + e.clientY - sy)) + "px";
      p.style.maxHeight = Math.max(160, innerHeight - p.getBoundingClientRect().top - 8) + "px";
    });
    p.addEventListener("click", e => {
      if (e.target.closest("[data-acc-close]")) { closeAccess(); return; }
      const cp = e.target.closest("[data-acc-copy]");
      if (cp) { copyText(accVals[+cp.dataset.accCopy] || "", cp); return; }
      const eye = e.target.closest("[data-acc-eye]");
      if (!eye) return;
      const v = p.querySelector(`[data-acc-v="${eye.dataset.accEye}"]`), show = !v.classList.contains("on");
      v.classList.toggle("on", show);
      v.textContent = show ? accVals[+eye.dataset.accEye] : ACC_MASK;
      eye.textContent = show ? "숨기기" : "보기";
    });
    return p;
  }
  // 처음 자리: 화면이 넓으면 오른쪽 티켓 정보 영역 안, [내 PC 에서 처리] 바로 아래에 맞춰 놓는다(본문과 명령 복사를 가리지 않게).
  // 좁은 화면에서는 CSS 가 정한 자리(오른쪽 위)에 둔다. 끌어 옮긴 뒤에는 그 자리를 지킨다
  function placeAccess(p) {
    if (p.dataset.moved) return;
    const doc = document.querySelector(".sa-doc"), rail = document.querySelector(".sa-rail");
    const box = doc && rail && getComputedStyle(doc).display !== "contents" ? rail.getBoundingClientRect() : null;
    ["left", "top", "right", "width", "height", "maxHeight"].forEach(k => { p.style[k] = ""; });
    if (!box || box.width < 300) return;
    const coach = rail.querySelector(".sa-coach"), under = coach ? coach.getBoundingClientRect().bottom + 8 : 0;
    const top = under > box.top && box.bottom - under > 360 ? under : box.top + 8;
    Object.assign(p.style, { left: box.left + 8 + "px", top: top + "px", right: "auto", width: box.width - 16 + "px", maxHeight: box.bottom - top - 8 + "px" });
  }
  window.addEventListener("resize", () => { const p = $("sa-acc"); if (p && !p.hidden) placeAccess(p); });
  function closeAccess() {
    accSeq++; accVals = [];
    const p = $("sa-acc");
    if (p) { p.hidden = true; p.querySelector(".sa-pop-b").innerHTML = ""; }
  }
  function openAccess() {
    const schools = (S.st && S.st.access) || [];
    if (!schools.length) return;
    const p = accPop(), seq = ++accSeq, body = p.querySelector(".sa-pop-b");
    accVals = [];
    p.querySelector(".sa-pop-t").textContent = schools.map(s => s.name).join(", ");
    body.innerHTML = '<div class="sa-why">불러오는 중…</div>';
    p.hidden = false;
    placeAccess(p);
    Promise.all(schools.map(s =>
      fetch(ACCESS_API + "?school_id=" + encodeURIComponent(s.id), { credentials: "same-origin", cache: "no-store" })
        .then(r => r.json()).then(j => { if (!j || !j.ok) throw new Error((j && j.error) || "실패"); return { s, j }; })
        .catch(e => ({ s, e }))
    )).then(list => {
      if (seq !== accSeq) return;   // 그사이 닫았거나 다른 티켓으로 갔다
      const many = schools.length > 1;
      body.innerHTML = list.map(({ s, j, e }) => e ? `<section class="sa-acc-blk sa-err">${h(s.name)}: 접속정보를 불러오지 못했습니다 (${h(e.message)})</section>`
        : (j.rows || []).map(row => accBlock(row, j.groups || [], many || j.rows.length > 1)).join("")).join("")
        || '<div class="sa-why">등록된 접속정보가 없습니다.</div>';
      body.scrollTop = 0;
    });
  }
  document.addEventListener("keydown", e => {   // Esc 로 닫는다. 다른 창(커밋 · 첨부 보기)이 열려 있거나 글을 적는 중이면 그쪽이 먼저다
    const p = $("sa-acc"), t = e.target;
    if (e.key !== "Escape" || !p || p.hidden || document.querySelector("dialog[open]")) return;
    if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName || ""))) return;
    closeAccess();
  });

  // 제목 아래 티켓 칸: 진행상태 · 처리담당자 · 요청일 · 예상완료일 · 갱신. 기존 업무 화면(slack/lists.php)과 같은 칸이고 저장도 같은 곳(slack/update.php)으로 한다
  const TK_STATUS = { "와이오즈": ["시작 전", "진행중", "완료", "보류", "상세설명필요", "작업불가", "재확인필요"],
                      "": ["등록", "공수산정요청", "진행중", "확인요청(검토완료)", "확인요청(개발서버반영)", "확인요청(운영서버반영)", "운영배포요청", "완료", "보류", "처리불가"] };
  const ymd = s => String(s || "").replace(/-/g, ".");
  function dtm(ts) {
    if (!ts) return "—";
    const d = new Date(ts * 1000), p = n => String(n).padStart(2, "0");
    return `${d.getFullYear()}.${p(d.getMonth() + 1)}.${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
  }
  function asgPairs(rq) {   // [[id, 이름], …] 아이디는 쉼표로, 이름은 ", " 로 이어져 있고 순서가 같다
    if (!rq.asg_id || !rq.asg || rq.asg === "—") return [];
    const names = String(rq.asg).split(/,\s*/);
    return String(rq.asg_id).split(",").map((id, i) => [id.trim(), (names[i] || id).trim()]).filter(x => x[0]);
  }
  const asgChips = cur => (cur.length ? cur.map(([id, name]) => `<span class="sa-asg-chip">${h(name)}<button type="button" class="sa-asg-x" data-asg-x="${h(id)}" title="제거" aria-label="${h(name)} 제거">✕</button></span>`).join("")
                                      : '<span class="sa-chip sm warn">미지정</span>')
    + '<button type="button" class="sa-asg-add" data-asg-open title="담당자 추가" aria-label="담당자 추가">＋</button>';
  function metaBar(rq) {
    if (!rq.id) return "";
    const mi = (label, html, cls) => `<div class="sa-mi${cls ? " " + cls : ""}"><span class="sa-ml">${label}</span>${html}</div>`;
    const val = v => `<span class="sa-mv">${h(v || "—")}</span>`;
    const when = rq.date ? ymd(rq.date) : rq.created ? dtm(rq.created).slice(0, 10) : "";
    if (rq.archived) return `<div class="sa-meta">${mi("진행상태", val(rq.status))}${mi("처리담당자", val(rq.asg))}${mi("요청일", val(when))}${mi("갱신", val(dtm(rq.updated)))}${mi("구분", val("보관"))}</div>`;
    let opts = TK_STATUS[rq.board] || TK_STATUS[""];
    if (rq.status && !opts.includes(rq.status)) opts = [rq.status].concat(opts);   // 목록에 없는 지금 값은 그대로 둔다
    const cur = asgPairs(rq), ids = new Set(cur.map(x => x[0]));
    const cand = (people || []).map(u => [u.id, u.name]);
    cur.forEach(x => { if (!cand.some(y => y[0] === x[0])) cand.unshift(x); });
    if (!people) loadPeople().then(() => { if (people && !document.querySelector(".sa-asg-menu:not([hidden])")) paintTicket(true); });
    return `<div class="sa-meta">
      ${mi("진행상태", `<select class="sa-in sm" id="tk-status" aria-label="진행상태">${opts.map(o => `<option${o === rq.status ? " selected" : ""}>${h(o)}</option>`).join("")}</select>`)}
      ${mi("처리담당자", `<div class="sa-asg"><div class="sa-asg-chips">${asgChips(cur)}</div>
        <div class="sa-asg-menu" hidden><input type="text" class="sa-in sm" id="tk-asg-q" placeholder="이름 검색" aria-label="담당자 이름 검색">
          <div class="sa-asg-opts">${cand.map(([id, name]) => `<label class="sa-asg-opt"><input type="checkbox" data-asg="${h(id)}"${ids.has(id) ? " checked" : ""}><span>${h(name)}</span></label>`).join("") || '<div class="sa-why">사용자 없음</div>'}</div></div></div>`, "asg")}
      ${mi("요청일", val(when))}
      ${rq.board !== "와이오즈" ? mi("예상완료일", `<input type="date" class="sa-in sm" id="tk-eta" value="${h(rq.eta || "")}" aria-label="예상완료일">`) : ""}
      ${rq.done ? mi("완료일", val(ymd(rq.done))) : ""}
      ${mi("갱신", val(dtm(rq.updated)))}
    </div>`;
  }
  // 저장: 서버가 슬랙의 지금 값과 내가 본 값(expect)을 견줘, 다른 사람이 먼저 바꿨으면 덮어쓰지 않고 그 값을 돌려준다
  function tkSave(field, value) {
    const id = S.sel, rq = S.st.request;
    const expect = field === "status" ? (rq.status || "") : field === "asg" ? (rq.asg_id || "") : (rq.eta || "");
    return fetch("../slack/update.php", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" },
                                          body: JSON.stringify({ request_id: id, field, value, expect }) })
      .then(r => r.json()).then(j => {
        if (S.sel !== id) return;
        if (j.conflict) {
          if (field === "status") rq.status = j.current; else if (field === "asg") { rq.asg_id = j.current_id || ""; rq.asg = j.current; }
          alert("다른 사람이 이미 바꿨습니다.\n현재 값: " + (j.current || "—") + "\n\n최신 값으로 고쳤습니다. 그래도 바꾸려면 다시 고르세요.");
        } else if (!j.ok) throw new Error(j.error || "실패");
        else if (field === "status") rq.status = j.value;
        else if (field === "eta") rq.eta = j.eta || "";
        else { rq.asg_id = j.asg_id || ""; rq.asg = j.asg; }
        paintTicket(true); loadList();
      }).catch(e => { alert("저장하지 못했습니다: " + e.message); if (S.sel === id) paintTicket(true); });
  }
  let asgTimer = null;
  function asgChanged() {   // 고르는 동안에는 칩만 바꾸고(메뉴를 닫지 않는다), 잠깐 뒤에 한 번 저장한다
    const box = document.querySelector(".sa-asg");
    if (!box) return;
    const cur = [...box.querySelectorAll("[data-asg]:checked")].map(i => [i.dataset.asg, i.parentElement.textContent.trim()]);
    box.querySelector(".sa-asg-chips").innerHTML = asgChips(cur);
    clearTimeout(asgTimer);
    asgTimer = setTimeout(() => { if (!document.querySelector(".sa-asg-menu:not([hidden])")) tkSave("asg", cur.map(x => x[0]).join(",")); else asgPending = cur.map(x => x[0]).join(","); }, 500);
  }
  let asgPending = null;
  function asgClose() {
    const m = document.querySelector(".sa-asg-menu:not([hidden])");
    if (m) m.hidden = true;
    if (asgPending != null) { const v = asgPending; asgPending = null; clearTimeout(asgTimer); tkSave("asg", v); }
  }

  // 오른쪽 티켓 정보: 내 PC 에서 처리 → (코드 수정이 있는 티켓만) 진행 상황 → 담당자 등 → 처리한 커밋
  function railHtml(st, ss) {
    const rq = st.request || {}, sc = st.school || {}, acc = st.access || [];
    const flow = ss.slice(0, 3).filter(s => !s.hidden);
    const info = [
      ["담당자", rq.asg && rq.asg !== "—" ? h(rq.asg) : '<span class="sa-chip sm warn">미지정</span>'],
      ["요청자", rq.req && rq.req !== "—" ? h(rq.req) : ""],
      ["보드", h(rq.board || "")],
      ["LMS", lmsHtml(rq.lms)],
      ["대학", sc.status === "confirmed" ? `${h(sc.name)}${sc.ver || sc.vcs ? ` <span class="sa-why">${h([sc.ver, sc.vcs].filter(Boolean).join(" · "))}</span>` : ""}` : ""],
      ["접속정보", acc.length ? `<button type="button" class="sa-btn sm" data-do="access" title="${h(acc.map(s => s.name).join(", "))} — EnvHub 에 등록된 서버·계정 정보를 봅니다">${ic("key")}보기${acc.length > 1 ? ` · ${acc.length}곳` : ""}</button>` : ""],
      ["접수", rq.created ? `${h(stamp(rq.created))} <span class="sa-why">${h(ago(rq.created))}</span>` : ""],
      ["티켓 ID", `<button type="button" class="sa-loc" data-copy="${h(S.sel)}" title="눌러서 복사">${h(S.sel)}</button>`],
    ].filter(([, v]) => v);
    const commits = commitList(st);
    return `<aside class="sa-rail" aria-label="티켓 정보">
      <section class="sa-rsec sa-coach">
        <h3 class="sa-rh">${ic("term")}내 PC 에서 처리</h3>
        <code class="sa-cmdline">/ai-coach ${h(ticketUrl() || S.sel)}</code>
        <button type="button" class="sa-btn primary wide" data-do="coach" title="내 PC 의 Claude Code 에 붙여 넣으면 이 티켓을 분석합니다. 처리한 내용은 처리 기록에 쌓입니다">명령 복사</button>
        <p class="sa-why">내 PC 의 Claude Code 에 붙여 넣으면 이 티켓을 분석합니다. 처리한 내용은 처리 기록에 쌓입니다.</p>
      </section>
      ${flow.length > 1 ? `<section class="sa-rsec"><h3 class="sa-rh">${ic("spark")}진행 상황</h3>
        <ol class="sa-steps">${flow.map(s => `<li><button type="button" class="sa-step ${s.cls}" data-goto="${s.key}" title="${h(s.label)} 보기">
          <span class="sa-step-dot">${s.cls === "done" ? ic("check") : ""}</span><span class="sa-step-txt"><b>${h(s.label)}</b><span>${h(s.text)}</span></span></button></li>`).join("")}</ol></section>` : ""}
      <section class="sa-rsec"><h3 class="sa-rh">티켓 정보</h3>
        <dl class="sa-info">${info.map(([k, v]) => `<div><dt>${k}</dt><dd>${v}</dd></div>`).join("")}</dl></section>
      ${commits.length ? `<section class="sa-rsec"><h3 class="sa-rh">${ic("commit")}처리한 커밋<span class="sa-count">${commits.length}개</span></h3>
        <ul class="sa-clist">${commits.map(c => `<li>${commitChip(c, 10)}<span class="m">${h([c.by, hm(c.at)].filter(Boolean).join(" · "))}</span></li>`).join("")}</ul>
        <p class="sa-why">누르면 변경 내용을 봅니다.</p></section>` : ""}
    </aside>`;
  }

  function ticketHtml(st) {
    const a = st.analysis, rq = st.request || {};
    const url = ticketUrl();
    const ss = steps(st), cur = curTab(st);
    const stars = a && a.difficulty ? "★".repeat(a.difficulty) + "☆".repeat(Math.max(0, 5 - a.difficulty)) : "";
    const type = a ? TYPE[a.problem_type] || a.problem_type || "" : "", urg = a ? URG[a.urgency] || a.urgency || "" : "";
    // AI 가 문의를 읽고 붙인 분류. 분석 전인 티켓에는 없다
    const tags = a ? [
      a.customer ? `<button type="button" class="sa-chip sa-chip-btn${S.q === a.customer ? " on" : ""}" data-cust="${h(a.customer)}" title="${S.q === a.customer ? "다시 누르면 대학 검색을 풉니다" : "이 대학의 티켓만 목록에 보기"}">${h(a.customer)}${ic("search")}</button>` : "",
      type ? `<span class="sa-chip">${h(type)}</span>` : "",
      urg ? `<span class="sa-chip ${a.urgency === "critical" || a.urgency === "high" ? "bad" : ""}">긴급도 ${h(urg)}</span>` : "",
      stars ? `<span class="sa-chip" title="${h(a.difficulty_reason || "")}">난이도 ${stars}</span>` : "",
      a.needs_dev === 1 ? `<span class="sa-chip warn" title="${h(a.needs_dev_reason || "")}">개발자 작업 필요</span>` : "",
      a.needs_dev === 0 ? `<span class="sa-chip ok" title="${h(a.needs_dev_reason || "")}">소스 수정 없이 처리 가능</span>` : "",
    ].filter(Boolean).join("") : "";
    return `<div class="sa-ticket">
      <div class="sa-doc">
        <header class="sa-thead">
          <div class="sa-crumb">
            ${rq.status ? `<span class="sa-st sa-st-${stCls(rq)}" title="티켓 진행상태">${h(rq.status)}</span>` : ""}
            <span>${h([rq.board, rq.created ? ago(rq.created) + " 접수" : ""].filter(Boolean).join(" · "))}</span>
            ${url ? `<a class="sa-btn sm sa-push" href="${h(url)}" target="_blank" rel="noopener" title="슬랙 리스트에서 이 티켓을 엽니다">슬랙에서 열기${ic("ext")}</a>` : ""}
          </div>
          <h2 class="sa-title">${h(rq.title || S.sel)}</h2>
          ${metaBar(rq)}
          ${tags ? `<div class="sa-tags"><span class="sa-tags-h">AI 분류</span>${tags}</div>` : ""}
        </header>
        ${st.practice ? `<div class="sa-practice"><b>연습 모드</b>승인·적용·긴급 패치를 눌러도 실제 저장소와 서버에는 아무것도 하지 않습니다. 커밋 아이디와 적용 결과는 가짜입니다. ([댓글 남기기] 는 연습이 아닙니다 — 실제 슬랙 티켓에 달립니다.)</div>` : ""}
        ${tabsHtml(st, ss)}
        <div class="sa-panel" role="tabpanel">${cur === "origin" ? originPanel(st)
          : cur === "coach" ? (!st.fix_show && ((st.port || {}).can || busy(st.port_job)) ? fixCard(st) : "") + coachCard(st) + ticketCommits(st)
          : nextLine(st, ss) + guideCard(st) + (a ? matchCard(st) : "") + analysisCard(st) + fixCard(st) + applyCard(st)}</div>
      </div>
      ${railHtml(st, ss)}
    </div>`;
  }

  // 본문·티켓 정보는 화면 폭에 따라 스크롤하는 상자가 다르다(넓으면 .sa-doc 과 .sa-rail 이 따로, 좁으면 #main 이 통째로)
  const scrollers = () => { const m = $("main"); return [m, m.querySelector(".sa-doc"), m.querySelector(".sa-rail")]; };
  function scrollBox() {
    const d = document.querySelector(".sa-doc");
    return d && getComputedStyle(d).display !== "contents" ? d : $("main");
  }
  function toTop() { scrollers().forEach((el, i) => { if (el && i < 2) el.scrollTop = 0; }); }
  function paintTicket(force) {
    const main = $("main");
    const active = document.activeElement;
    if (!force && active && main.contains(active) && active.matches("textarea, input")) { stale = true; return; }
    stale = false;
    mentionHide();
    const keep = scrollers().map(el => el ? el.scrollTop : 0);
    main.innerHTML = S.st ? ticketHtml(S.st) : BLANK;
    scrollers().forEach((el, i) => { if (el) el.scrollTop = keep[i]; });
  }

  // ───────────────────────────────────────────── 동작
  function val(id) { const x = $(id); return x ? x.value : ""; }
  const DO = {
    reanalyze: () => act({ action: "reanalyze" }, { fail: "분석 요청 실패" }),
    coach: b => copyText("/ai-coach " + (ticketUrl() || S.sel), b),
    access: () => openAccess(),
    "cm-coach": () => { drafts[S.sel] = ((S.st.coach || [])[0] || {}).reply || ""; paintTicket(true); if ($("reply")) $("reply").focus(); },
    "cm-ai": () => { drafts[S.sel] = (S.st.analysis || {}).reply_md || ""; paintTicket(true); if ($("reply")) $("reply").focus(); },
    "cm-post": () => {
      const id = S.sel, text = val("reply").trim();
      if (!text) return alert("댓글 내용을 적어 주세요.");
      if (!confirm("실제 슬랙 티켓에 내 이름으로 댓글을 남깁니다. 계속할까요?")) return;
      posting[id] = true; paintTicket(true);
      fetch("../slack/comments.php", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ request_id: id, text: withMentions(id, text) }) })
        .then(r => r.json()).then(d => { if (!d.ok) throw new Error(d.error || "실패"); delete drafts[id]; delete picked[id]; loadComments(id, true); })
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
                : m ? `이 diff 를 ${where} 에 커밋하고 push 합니다.\n\n커밋 메시지: ${m.value}\n\n계속할까요?` : "이 내용으로 진행한다고 확정합니다(커밋은 직접 합니다). 계속할까요?";
      if (!confirm(ask)) return;
      act({ action: "fix_approve", message: m ? m.value : "" });
    },
    "practice-reset": () => { if (confirm("연습으로 진행한 내용을 지우고 코드 수정을 확인 대기로 돌릴까요?")) { delete tabs[S.sel]; act({ action: "practice_reset" }); } },
    "fix-port": () => { delete tabs[S.sel]; act({ action: "fix_port" }, { fail: "처리 지침 실행 실패" }); },
    "ship-run": () => {
      const p = S.st.proposal || {}, m = $("fix-msg"), sc = S.st.ship_can || {};
      const where = p.base === "csms45" ? "csms45(공통 소스)" : (p.school || "이 대학") + " 저장소";
      if (!sc.live) { act({ action: "ship_run", message: m ? m.value : "" }, { fail: "시험 실행 실패" }); return; }
      if (!confirm(`이 diff 를 ${where} 에 커밋${sc.deploy ? "하고, 그 파일만 운영 서버에 올립니다" : "합니다(운영 배포는 꺼져 있습니다)"}.\n\n커밋 메시지: ${m ? m.value : ""}\n\n계속할까요?`)) return;
      act({ action: "ship_run", message: m ? m.value : "" }, { fail: "커밋·배포 실행 실패" });
    },
    "ship-redeploy": () => { if (confirm("이미 커밋된 파일을 운영 서버에 올릴까요?\n\n배포 계획의 파일이 이번 커밋과 다르면 올리지 않습니다.")) act({ action: "ship_redeploy" }, { fail: "운영 배포 실행 실패" }); },
    "ship-dismiss": () => act({ action: "ship_dismiss" }, { fail: "메시지 지우기 실패" }),
    "fix-cancel": b => { if (confirm(b.dataset.busy === "1" ? "실행 중인 코드 수정 준비를 취소할까요?" : "만들어 둔 코드 수정을 지울까요?\n\n소스에는 아무것도 하지 않았고, 다시 실행할 수 있습니다.")) act({ action: "fix_cancel" }, { fail: "실행 취소 실패" }); },
    "fix-reject": () => { if (confirm("이 코드 수정을 반려할까요?")) act({ action: "fix_reject" }); },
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
  // 카드로 간다: reply 는 문의 · 댓글 탭의 댓글 남기기, 나머지(analysis · fix · apply)는 분석 탭
  function goto(key) {
    const tab = key === "reply" ? "origin" : "work";
    if (S.st && curTab(S.st) !== tab) { tabs[S.sel] = tab; paintTicket(true); toTop(); if (key === "analysis") return; }
    const el = $("card-" + key);
    if (el) el.scrollIntoView({ behavior: "smooth", block: "start" });
  }

  document.addEventListener("click", e => {
    if (e.target.id === "f-reset") { F = emptyF(); saveF(); loadList(); return; }
    if (e.target.closest("#f-toggle")) {
      fOpen = !fOpen;
      try { localStorage.setItem(FOPEN, fOpen ? "1" : "0"); } catch (err) { /* 저장 못 해도 동작한다 */ }
      paintFacets(); return;
    }

    // 처리담당자: ＋ 로 목록을 열고, 칩의 ✕ 로 뺀다. 바깥을 누르면 닫으면서 저장한다
    if (e.target.closest("[data-asg-open]")) {
      const m = document.querySelector(".sa-asg-menu");
      if (m) { if (m.hidden) { m.hidden = false; const q = $("tk-asg-q"); if (q) q.focus(); } else asgClose(); }
      return;
    }
    const ax = e.target.closest("[data-asg-x]");
    if (ax) {
      const box = document.querySelector(`.sa-asg [data-asg="${CSS.escape(ax.dataset.asgX)}"]`);
      if (box) { box.checked = false; asgChanged(); }
      return;
    }
    if (!e.target.closest(".sa-asg")) asgClose();

    const openMs = document.querySelector(".sa-ms[open]");
    if (openMs && !openMs.contains(e.target)) openMs.open = false;   // 바깥을 누르면 선택 상자를 닫는다
    const f = e.target.closest(".sa-view");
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
    if (tb) {
      // 탭 줄이 위에 붙어 있을 만큼 내려 읽던 중이면 새 탭의 첫머리를 탭 줄 바로 아래에 맞춘다(탭 줄이 손 밑에서 움직이지 않게)
      const box = scrollBox(), bar = document.querySelector(".sa-tabs");
      const stuck = !!bar && box.scrollTop > 0 && bar.getBoundingClientRect().top - box.getBoundingClientRect().top < 1;
      tabs[S.sel] = tb.dataset.tab; paintTicket(true);
      const panel = document.querySelector(".sa-panel");
      if (stuck && panel) panel.scrollIntoView({ block: "start" });
      return;
    }
    const g = e.target.closest("[data-goto]");
    if (g) { goto(g.dataset.goto); return; }
    const at = e.target.closest("[data-att]");
    if (at) {   // 첨부 그림 · 동영상: 크게 보기 창. Ctrl·Shift 를 누른 채면 브라우저가 새 탭으로 연다
      if (e.ctrlKey || e.metaKey || e.shiftKey) return;
      e.preventDefault();
      const [group, i] = at.dataset.att.split(":");
      showFile(group, +i);
      return;
    }
    const df = e.target.closest("[data-diff]");
    if (df) { showCommit(df.dataset.diff); return; }
    const c = e.target.closest("[data-copy]");
    if (c) { copyText(c.dataset.copy, c); return; }
    const d = e.target.closest("[data-do]");
    if (d && !d.disabled && DO[d.dataset.do] && S.st) DO[d.dataset.do](d);
  });
  document.addEventListener("input", e => {
    const t = e.target;
    if (t.id === "reply") { replyChanged(t); mentionUpdate(t); }
    else if (t.id === "fix-msg") fixMsgs[S.sel] = t.value;
    else if (t.id === "tk-asg-q") {
      const q = t.value.trim().toLowerCase();
      document.querySelectorAll(".sa-asg-opt").forEach(o => { o.hidden = !!q && !o.textContent.toLowerCase().includes(q); });
    }
    else if (t.id === "q") { clearTimeout(t._t); t._t = setTimeout(() => { S.q = t.value; loadList(); }, 250); }
  });
  document.addEventListener("change", e => {
    const t = e.target;
    if (t.id === "tk-status") { tkSave("status", t.value); return; }
    if (t.id === "tk-eta") { tkSave("eta", t.value); return; }
    if (t.dataset && t.dataset.asg) { asgChanged(); return; }
    if (t.id === "f-board") { F.board = t.value; FACETS.forEach(([k]) => { F[k] = []; }); }   // 보드마다 값이 달라 나머지 선택은 비운다
    else if (t.id === "f-arch") F.arch = t.checked;
    else if (t.dataset && t.dataset.fk) {
      const k = t.dataset.fk, set = new Set(F[k] || []);
      if (t.checked) set.add(t.value); else set.delete(t.value);
      F[k] = [...set];
    } else return;
    saveF(); loadList();
  });
  document.addEventListener("focusout", e => {
    if (e.target.id === "reply") mentionHide();
    setTimeout(() => { if (stale) paintTicket(false); }, 0);
  });
  document.addEventListener("toggle", e => {
    const d = e.target;
    if (d.classList && d.classList.contains("sa-fold") && d.dataset.key && S.sel) (opened[S.sel] = opened[S.sel] || {})[d.dataset.key] = d.open;
  }, true);
  window.addEventListener("hashchange", () => { const id = location.hash.slice(1); if (id && id !== S.sel) select(id); });

  paintFacets();
  loadPeople();
  loadList().then(() => {
    const id = location.hash.slice(1);
    if (/^Rec[0-9A-Z]{6,}$/.test(id)) select(id);
    else if (S.items.length) select(S.items[0].id);
    else if (S.filter === "todo" && S.counts.all) { S.filter = "all"; loadList().then(() => { if (S.items.length) select(S.items[0].id); }); }
  });
})();
