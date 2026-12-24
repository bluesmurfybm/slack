// 인라인 onclick 이 전역 함수를 찾으므로 클래식 스크립트로 둔다 (sitehub 와 같다)
const APP = {
  quotes: [], staff: [], tpl: { item_rows: 10, manager: "" }, renewDue: [],
  filter: { q: "", tab: "new", status: "open" },
  open: null, prev: null, step: 1,
  rstep: 1, contractAi: null, cdraft: { ask: "", sign: "" },   // 유지보수 견적의 화면(1 이전 견적서 · 2 이번 견적 · 3 계약서)과 계약서 고쳐 쓰기 결과 · 적던 값
  aiFiles: [], aiResult: null,   // 2단계에서 고른 파일과 받은 초안 요약 — 같은 견적을 다시 그려도 남긴다 (서버에는 저장하지 않음)
  renewSites: [], renewOnlyNew: false,
};

const $ = id => document.getElementById(id);
const esc = s => (s == null ? "" : String(s))
  .replace(/[&<>"]/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
const won = n => Number(n || 0).toLocaleString("ko-KR");
const num = v => Number(String(v == null ? "" : v).replace(/[^\d.-]/g, "")) || 0;
const store = {   // 탭 기억 — 막힌 브라우저에서도 화면은 그대로 돈다
  get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
  set(k, v) { try { localStorage.setItem(k, v); } catch (e) { /* 저장 못 해도 그만 */ } },
};

const OPEN_STATUSES = ["received", "draft", "issued"];
const DONE_STATUSES = ["issued", "won", "lost"];
const STEPS = ["문의 · 기본 정보", "견적 범위 · AI 초안", "품목 · 금액 검토", "조건 · 산출 기준", "발행 · 계약"];
const PRESETS = {
  B: ["B · bluon-s 구축형 (민간)", "자체 CMS · 기능 단위 단가"],
  C: ["C · bluon 공공기관형", "B 단가 + 공공 항목 · 예산 역산"],
  A: ["A · Wix · 솔루션형", "SaaS 위에 구축 · 세팅 · 이관"],
};
const AI_EXT = ["pdf", "docx", "hwpx", "xlsx", "pptx", "txt", "md", "png", "jpg", "jpeg", "webp"];
const AI_MAX_FILE = 20 * 1024 * 1024, AI_MAX_SEND = 22 * 1024 * 1024;
const TABS = {
  new: {
    make: "신규 견적", note: "홈페이지 문의로 들어오거나 직접 등록한 건입니다. 견적 범위를 넣으면 AI 가 품목 초안을 만들고, 검토한 뒤 표준 견적 양식(xlsx)으로 발행합니다.",
    find: "업체 · 건명 · 견적번호 · 담당자를 입력하세요",
    head: ["상태", "견적번호", "업체 · 건명", "출처", "AI 초안", ["합계(VAT 포함)", "num"], "담당", "등록", "파일"],
  },
  renew: {
    make: "유지보수 견적", note: "SiteHub 에 등록된 사이트의 다음 계약 기간 견적입니다. 직전 계약의 금액 · 기간 · 담당자로 초안을 만들고, 이전 견적서를 붙이면 AI 가 품목 · 조건을 옮겨 적습니다. 발행한 뒤 계약서 진행까지 여기서 적습니다.",
    find: "사이트 · 고객사 · 견적번호 · 담당자를 입력하세요",
    head: ["상태", "견적번호", "사이트 · 건명", "다음 계약 기간", "현 계약 종료", ["합계(VAT 포함)", "num"], "계약 진행", "담당", "파일"],
  },
};

async function api(qs, opts) {
  const r = await fetch("api.php" + (qs || ""), Object.assign({ credentials: "same-origin", cache: "no-store" }, opts || {}));
  if (r.status === 401) {
    location.href = "../index.php?need_login=sitequote";
    throw new Error("unauthenticated");
  }
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error("응답을 읽지 못했습니다 (" + r.status + ")"); }
  if (!j || j.ok === false) throw new Error((j && j.error) || "요청이 실패했습니다");
  return j;
}
const postJSON = body => api("", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body || {}) });

let toastT;
function showToast(m) {
  const el = $("toast");
  el.textContent = m;
  el.classList.add("show");
  clearTimeout(toastT);
  toastT = setTimeout(() => el.classList.remove("show"), 2600);
}
function openSheet(html, cls) {
  const full = / bq-full\b/.test(" " + (cls || ""));   // 견적 한 건은 화면 전체를 쓴다 (사이트 고르기 같은 고르기 창은 가운데 창)
  $("sheet").innerHTML = html;
  $("sheet").className = "sheet" + (cls ? " " + cls : "");
  $("overlay").classList.toggle("bq-full", full);
  document.documentElement.classList.toggle("bq-lock", full);
  $("overlay").classList.add("open");
}
function closeSheet() {
  $("overlay").classList.remove("open", "bq-full");
  document.documentElement.classList.remove("bq-lock");
  APP.open = null;
  history.replaceState(null, "", location.pathname);
}
let askResolver = null;
function askConfirm(title, text, okLabel) {
  $("askTitle").textContent = title;
  $("askText").textContent = text;
  $("askOk").textContent = okLabel || "확인";
  $("askOverlay").classList.add("open");
  return new Promise(r => { askResolver = r; });
}
function closeAsk(ok) {
  $("askOverlay").classList.remove("open");
  if (askResolver) { const r = askResolver; askResolver = null; r(ok); }
}
document.addEventListener("keydown", e => {
  if (e.key !== "Escape") return;
  if ($("askOverlay").classList.contains("open")) return closeAsk(false);
  if ($("overlay").classList.contains("open")) closeSheet();
});

const ddays = s => {
  if (!s) return null;
  const t = new Date(s + "T00:00:00"), n = new Date();
  n.setHours(0, 0, 0, 0);
  return Math.round((t - n) / 86400000);
};
const ddayHtml = d => d == null ? "" : d < 0 ? `<b class="bq-late">만료 ${-d}일 지남</b>` : d <= 30 ? `<b class="bq-late">D-${d}</b>` : `D-${d}`;
const srcLabel = q => (q.source || "").startsWith("homepage:") ? "홈페이지 " + q.source.slice(9) : (q.type === "renew" ? "유지보수 갱신" : "직접 등록");
const dim = t => `<span class="bq-dim">${t}</span>`;
const today = () => new Date().toLocaleDateString("sv-SE");   // YYYY-MM-DD (이 컴퓨터의 날짜)

/* ── 목록: 신규 견적 · 유지보수 견적 두 탭 ── */

const inTab = (x, tab) => tab === "renew" ? x.type === "renew" : x.type !== "renew";
const statusOk = (x, s) => s === "open" ? OPEN_STATUSES.includes(x.status) : (!s || x.status === s);
function matchQ(x) {
  const q = APP.filter.q.trim().toLowerCase();
  return !q || [x.customer, x.subject, x.quote_no, x.contact_name, x.assignee_name, x.site_name].some(v => (v || "").toLowerCase().includes(q));
}

/** 목록의 'AI 초안' 칸 — 초안을 받은 적이 있는지(data.ai.at)와 발행했는지로 가른다 */
function aiState(x) {
  const ai = (x.data && x.data.ai) || {};
  if (ai.at) return DONE_STATUSES.includes(x.status) ? ["초안 반영", "a-ok"] : ["초안 검토 중", "a-doing"];
  return ((x.data && x.data.items && x.data.items.length) || x.has_file) ? ["직접 작성", ""] : ["초안 전", ""];
}

function setTab(tab) {
  APP.filter.tab = tab === "renew" ? "renew" : "new";
  store.set("bq_tab", APP.filter.tab);
  renderList();
}
function setStatus(s) { APP.filter.status = s; renderList(); }
function makeQuote() { APP.filter.tab === "renew" ? openRenewPicker(false) : openQuote(0); }

function renderList() {
  const f = APP.filter, tab = f.tab, T = TABS[tab];
  document.querySelectorAll("#tabs [data-tab]").forEach(b => {
    const on = b.dataset.tab === tab;
    b.classList.toggle("on", on);
    b.setAttribute("aria-selected", on ? "true" : "false");
    b.querySelector("b").textContent = APP.quotes.filter(x => inTab(x, b.dataset.tab) && OPEN_STATUSES.includes(x.status)).length;
  });
  $("tabNote").textContent = T.note;
  $("btnMakeLabel").textContent = T.make;
  $("q").placeholder = T.find;

  const due = APP.renewDue || [];
  $("renewDue").hidden = tab !== "renew" || !due.length;
  if (tab === "renew" && due.length) {
    const names = due.slice(0, 3).map(s => `${esc(s.name)}(D-${s.dday})`).join(", ") + (due.length > 3 ? ` 외 ${due.length - 3}곳` : "");
    $("renewDue").innerHTML = `<span>계약 종료가 60일 안인데 아직 견적이 없는 사이트가 <b>${due.length}곳</b> 있습니다 — ${names}</span>
      <button type="button" class="btn-mini" onclick="openRenewPicker(true)">사이트 고르기</button>`;
  }

  const base = APP.quotes.filter(x => inTab(x, tab) && matchQ(x));
  const chips = [["open", "진행 중"], ...Object.entries(BQ.statuses), ["", "전체"]];
  $("chips").innerHTML = chips.map(([k, label]) => {
    const n = base.filter(x => statusOk(x, k)).length;
    if (!n && k !== "open" && k !== "" && k !== f.status) return "";
    return `<button type="button" class="${k === f.status ? "on" : ""}" aria-pressed="${k === f.status}" onclick="setStatus('${k}')">${esc(label)}<b>${n}</b></button>`;
  }).join("");

  const rows = base.filter(x => statusOk(x, f.status));
  $("listTitle").textContent = T.make;
  $("count").textContent = rows.length + "건 · " + won(rows.reduce((s, x) => s + x.total, 0)) + "원";
  $("thead").innerHTML = "<tr>" + T.head.map(h => Array.isArray(h) ? `<th class="${h[1]}">${h[0]}</th>` : `<th>${h}</th>`).join("") + "</tr>";
  $("rows").innerHTML = rows.length ? rows.map(tab === "renew" ? rowRenew : rowNew).join("")
    : `<tr><td colspan="9" class="bq-empty">${base.length ? "이 상태의 견적이 없습니다." : tab === "renew" ? "유지보수 견적이 없습니다. 위의 ‘유지보수 견적’으로 사이트를 골라 만듭니다." : "신규 견적이 없습니다. 홈페이지 문의가 들어오거나 ‘신규 견적’으로 등록하면 여기에 보입니다."}</td></tr>`;
}

const tag = (cls, label) => `<span class="bq-tag ${cls}">${esc(label)}</span>`;
/* 최종 산출물 = 발행한 견적서 + 만든 계약서. 누르면 바로 내려받는다 — 하나면 그 파일, 둘이면 zip (api.php?files=) */
const DOWN = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4v11m0 0-4.5-4.5M12 15l4.5-4.5M5 20h14"/></svg>';
const outputs = x => [x.has_file && x.file_name, x.has_contract_file && x.contract_name].filter(Boolean);
const fileCell = x => outputs(x).length
  ? `<a class="btn-mini bq-down" href="api.php?files=${x.id}" onclick="event.stopPropagation()" title="내려받기: ${esc(outputs(x).join(" · "))}">${DOWN}${esc(outputs(x).map(n => n.split(".").pop().toUpperCase()).join(" + "))}</a>`
  : dim("—");
const nameCell = (x, main, sub) => `<a class="bq-open" href="?quote=${x.id}" onclick="event.preventDefault()">${esc(main)}</a>${sub}<div class="bq-sub">${esc(x.subject)}</div>`;

function rowNew(x) {
  const [aiLabel, aiCls] = aiState(x);
  return `<tr class="st-${esc(x.status)}" onclick="openQuote(${x.id})">
    <td>${tag("s-" + x.status, BQ.statuses[x.status] || x.status)}</td>
    <td class="bq-no">${esc(x.quote_no) || dim("미발행")}</td>
    <td>${nameCell(x, x.customer || x.subject, x.site_name && x.site_name !== x.customer ? " " + dim(esc(x.site_name)) : "")}</td>
    <td class="bq-src">${esc(srcLabel(x))}</td>
    <td>${tag(aiCls, aiLabel)}</td>
    <td class="num">${x.total ? won(x.total) : dim("—")}</td>
    <td>${esc(x.assignee_name) || dim("—")}</td>
    <td class="bq-date">${esc((x.created_at || "").slice(0, 10))}</td>
    <td class="bq-files">${fileCell(x)}</td>
  </tr>`;
}

function rowRenew(x) {
  const end = x.contract_id ? dim("갱신됨") : x.cur_end ? `${esc(x.cur_end)} ${ddayHtml(ddays(x.cur_end))}` : dim("—");
  const cs = x.contract_state ? tag("c-" + x.contract_state, BQ.contractStates[x.contract_state]) : dim("—");
  return `<tr class="st-${esc(x.status)}" onclick="openQuote(${x.id})">
    <td>${tag("s-" + x.status, BQ.statuses[x.status] || x.status)}</td>
    <td class="bq-no">${esc(x.quote_no) || dim("미발행")}</td>
    <td>${nameCell(x, x.site_name || x.customer, x.site_name && x.customer && x.site_name !== x.customer ? " " + dim(esc(x.customer)) : "")}</td>
    <td class="bq-date">${x.period_from ? esc(x.period_from) + " ~ " + esc(x.period_to || "") : dim("—")}</td>
    <td class="bq-date">${end}</td>
    <td class="num">${x.total ? won(x.total) : dim("—")}</td>
    <td>${cs}</td>
    <td>${esc(x.assignee_name) || dim("—")}</td>
    <td class="bq-files">${fileCell(x)}</td>
  </tr>`;
}

async function loadAll() {
  const j = await api("?all=1");
  APP.quotes = j.quotes; APP.staff = j.staff; APP.tpl = j.tpl; APP.renewDue = j.renew_due || [];
  $("inboundNote").hidden = j.inbound;
  renderList();
}

function putQuote(q) {
  const i = APP.quotes.findIndex(x => x.id === q.id);
  if (i >= 0) APP.quotes[i] = q; else APP.quotes.unshift(q);
  if (q.type === "renew") APP.renewDue = (APP.renewDue || []).filter(s => s.id !== q.site_id);
  renderList();
}

/* ── 견적 한 건: 공통 조각 ── */

function blankQuote() {
  return { id: 0, type: "new", status: "draft", quote_no: "", customer: "", contact_name: "", contact_phone: "", contact_email: "", subject: "", inquiry: "",
           source: "manual", period_from: "", period_to: "", quote_date: new Date().toLocaleDateString("sv-SE"),
           data: { manager: APP.tpl.manager, items: [], discount: 15, rounding: 10000, remarks: "", schedule: "", excluded: "", basis: "", cost_public: 1 },
           total: 0, contract_state: "", contract_url: "", assignee: BQ.me.email, note: "", has_file: false, has_contract_file: false };
}

async function openQuote(id) {
  try {
    if (!id) {
      APP.aiFiles = []; APP.aiResult = null;
      return renderQuote(blankQuote(), [], null, 1);
    }
    const j = await api("?quote=" + id);
    if (!APP.open || APP.open.id !== id) { APP.aiFiles = []; APP.aiResult = null; APP.contractAi = null; APP.cdraft = { ask: "", sign: "" }; }
    history.replaceState(null, "", "?quote=" + id);
    renderQuote(j.quote, j.events, j.prev);
  } catch (e) { showToast(e.message); }
}

/** 처음 여는 신규 견적이 설 단계 — 문의만 들어온 건은 AI 초안, 품목이 있으면 검토, 발행한 건은 발행 · 계약 */
function defaultStep(q) {
  if (!q.id) return 1;
  if (q.has_file || DONE_STATUSES.includes(q.status)) return 5;
  return (q.data && q.data.items && q.data.items.length) ? 3 : 2;
}

function renderQuote(q, events, prev, step) {
  const same = !!(APP.open && q.id && APP.open.id === q.id);
  APP.open = q; APP.prev = prev || null;
  if (!inTab(q, APP.filter.tab)) setTab(q.type === "renew" ? "renew" : "new");   // 주소로 연 견적이면 그 탭을 뒤에 깔아 둔다
  if (q.type === "renew") renderRenew(q, events || [], prev, step != null ? step : (same ? APP.rstep : defaultRStep(q)));
  else renderNew(q, events || [], step != null ? step : (same ? APP.step : defaultStep(q)));
  sumItems();
}

const opt = (map, cur) => Object.keys(map).map(k => `<option value="${esc(k)}"${k === cur ? " selected" : ""}>${esc(map[k])}</option>`).join("");
const inp = (id, label, value, attrs) => `<div class="field"><label for="${id}">${label}</label><input type="text" id="${id}" value="${esc(value)}" ${attrs || ""}></div>`;
const dateInp = (id, label, value) => `<div class="field"><label for="${id}">${label}</label><input type="date" id="${id}" value="${esc(value || "")}"></div>`;
const area = (id, label, value, attrs) => `<div class="field"><label for="${id}">${label}</label><textarea id="${id}" ${attrs || ""}>${esc(value || "")}</textarea></div>`;
function staffSelect(q) {
  return `<div class="field"><label for="bqAssignee">우리 담당</label><select id="bqAssignee"><option value="">—</option>` +
    APP.staff.map(s => `<option value="${esc(s.email)}"${s.email === q.assignee ? " selected" : ""}>${esc(s.name)}</option>`).join("") + `</select></div>`;
}

function headHtml(q, kicker, title) {
  return `<div class="sheet-head"><div><span class="k">${esc(kicker)}</span><h2>${esc(title)}</h2></div>
    <div class="bq-head-act">
      ${q.id && outputs(q).length ? `<a class="btn-mini bq-down" href="api.php?files=${q.id}" title="${esc(outputs(q).join(" · "))}">${DOWN}산출물 받기</a>` : ""}
      ${q.id ? `<select id="bqStatus" aria-label="진행 상태" onchange="changeStatus(this.value)">${opt(BQ.statuses, q.status)}</select>
                <button type="button" class="btn-mini danger" onclick="deleteQuote()">삭제</button>` : ""}
      <button type="button" class="btn-mini ghost" aria-label="닫기" onclick="closeSheet()">✕</button>
    </div></div>`;
}

function footSum() {
  return `<div class="bq-foot-sum"><span class="bq-dim" id="bqCalc"></span><span class="bq-total">총계(VAT 포함) <b id="bqTotal">0</b>원</span></div>`;
}

function itemRow(x) {
  x = x || {};
  return `<tr>
    <td><input type="text" data-k="group" value="${esc(x.group)}" placeholder="윗줄과 같음" list="bqGroups" aria-label="구분" onchange="sumItems()"></td>
    <td><input type="text" data-k="name" value="${esc(x.name)}" placeholder="세부 항목" aria-label="세부 항목" oninput="sumItems()"></td>
    <td><input type="text" data-k="unit" value="${esc(x.unit == null ? "식" : x.unit)}" aria-label="단위"></td>
    <td><input type="text" data-k="qty" class="num" value="${x.qty == null ? "" : esc(x.qty)}" oninput="sumItems()" aria-label="수량"></td>
    <td><input type="text" data-k="price" class="num" value="${x.price == null ? "" : won(x.price)}" oninput="sumItems()" aria-label="단가"></td>
    <td class="num bq-amt"></td>
    <td><input type="text" data-k="days" class="num" value="${x.days == null ? "" : esc(x.days)}" oninput="sumItems()" aria-label="소요일"></td>
    <td><input type="text" data-k="note" value="${esc(x.note)}" aria-label="비고"></td>
    <td><button type="button" class="btn-mini ghost" aria-label="줄 지우기" onclick="this.closest('tr').remove();sumItems()">✕</button></td>
  </tr>`;
}

// detail: 발행되는 xlsx 의 견적상세내역 시트와 같은 모양 — 구분마다 소계 줄, 아래에 소계 → 할인 → 단수조정 → 합계 → 부가세 → 총계 (sumItems 가 그린다)
function itemsBlock(d, q, detail) {
  return `<div class="bq-items-wrap"><table class="bq-items${detail ? " bq-detail" : ""}">
      ${detail ? `<caption><b>견적 상세내역 (산출 근거)</b> <span class="bq-dim">※ 구분별 소계가 합산되어 할인 · 단수조정을 거쳐 합계가 되고, 그 합계가 견적서의 공급가가 됩니다.</span></caption>` : ""}
      <thead><tr><th>구분</th><th>세부 항목</th><th>단위</th><th>수량</th><th>${detail ? "단가" : "단가(VAT 별도)"}</th><th>금액</th><th>${detail ? "소요일수" : "소요일"}</th><th>비고</th><th></th></tr></thead>
      <tbody id="bqItems">${(d.items || []).map(itemRow).join("")}</tbody>
      ${detail ? `<tfoot id="bqItemsFoot"></tfoot>` : ""}
    </table></div>
    <datalist id="bqGroups"></datalist>
    <div class="bq-total-row">
      <button type="button" class="btn-mini" onclick="addItem()">+ 품목 줄</button>
      <span class="bq-manual"><label for="bqDiscount">할인</label> <input type="text" id="bqDiscount" class="num bq-narrow" value="${esc(d.discount || 0)}" oninput="sumItems()"> %</span>
      <span class="bq-manual"><label for="bqRounding">단수조정</label> <select id="bqRounding" onchange="sumItems()">${(APP.tpl.roundings || [0]).map(r => `<option value="${r}"${r === Number(d.rounding || 0) ? " selected" : ""}>${r ? won(r) + "원 미만 버림" : "안 함"}</option>`).join("")}</select></span>
      <span id="bqManualWrap" class="bq-manual"><label for="bqManualTotal">품목 없이 파일만 올릴 때 총계</label> <input type="text" id="bqManualTotal" class="num" value="${q.total ? won(q.total) : ""}" oninput="sumItems()"></span>
    </div>`;
}

// 나가는 곳이 다른 것끼리 상자를 나눈다 — 오른쪽 꼬리표가 어느 시트에 나가는지다. forId 를 주면 제목이 그 입력칸의 이름표가 된다
const zone = (title, where, body, forId, cls) => `<section class="bq-zone${cls ? " " + cls : ""}">
    <div class="bq-zone-h">${forId ? `<label for="${forId}">${title}</label>` : `<b>${title}</b>`}<span class="bq-zone-to">${where}</span></div>
    ${body}</section>`;

function condBlock(d, q, isNew) {
  const text = (id, value, attrs) => `<div class="field"><textarea id="${id}" ${attrs}>${esc(value || "")}</textarea></div>`;
  const main = zone("견적 조건", "견적서 시트", `
      ${area("bqRemarks", '특기사항 <span class="bq-dim">한 줄에 하나씩</span>', d.remarks, 'rows="6" oninput="updateSteps()" placeholder="예: 콘텐츠 원본 · 브랜드 가이드는 고객사 제공 기준입니다."')}
      ${area("bqExcluded", '별도 비용 <span class="bq-dim">본 견적 미포함 · 한 줄에 하나씩</span>', d.excluded, 'rows="4" oninput="updateSteps()" placeholder="예: 도메인 · 메일 계정 비용"')}
      ${inp("bqSchedule", '기간 안내 <span class="bq-dim">금액 없는 한 줄</span>', d.schedule || "", isNew ? 'placeholder="예: 예상 제작 기간 : 자료 준비 완료 후 10주"' : 'placeholder="예: 계약 기간 : 2027.01.01 ~ 2027.12.31"')}`);
  const extra = `${zone("산출 기준", "견적상세내역 시트 아래", `
      ${text("bqBasis", d.basis, 'rows="4" oninput="updateSteps()" placeholder="예: 디자인은 레이아웃 유형 5종, 퍼블리싱은 메인 1p + 서브 22p 기준입니다."')}
      <p class="bq-dim">한 줄에 하나씩 적습니다. 비우면 표준 문장이 들어갑니다.</p>`, "bqBasis")}
    ${zone("원가산출내역서", "원가산출_공공 시트", `
      <label class="bq-check"><input type="checkbox" id="bqCostPublic" onchange="updateSteps()"${d.cost_public === 0 || d.cost_public === "0" ? "" : " checked"}> 공공기관 제출용 시트를 함께 만든다</label>
      <p class="bq-dim">등급별 노임단가는 예시값입니다. 제출하기 전에 KOSA 공표값으로 바꿔 주세요.</p>
      <details class="bq-more"><summary>계산 방식 보기</summary><p class="bq-dim">직접인건비 + 제경비 110% + 기술료 20% + 직접경비. 투입 M/M 은 공급가에서 역산합니다.${isNew ? "" : " 유지보수는 2등급 기준입니다."}</p></details>`)}
    ${zone("내부 메모", "견적서에 나가지 않음", text("bqNote", q.note, 'rows="3" oninput="updateSteps()" placeholder="우리끼리 보는 메모"'), "bqNote", "inner")}`;
  // 유지보수에서는 거의 손대지 않는 항목이라 접어 둔다 — 접혀 있어도 값은 저장 · 발행에 그대로 쓰이므로 머리줄에 지금 상태를 보인다
  return `<div class="bq-zones">${main}${isNew ? extra : `<details class="bq-extra"><summary><b>추가 항목</b><span id="bqExtraSub"></span></summary><div class="bq-zones">${extra}</div></details>`}</div>`;
}

function fileBlock(q) {
  const file = q.has_file
    ? `<a class="btn-mini primary" href="api.php?file=${q.id}">${esc(q.file_name)}</a>${q.issued_at ? " " + dim(esc(q.issued_at.slice(0, 16)) + " 발행") : ""}`
    : dim("아직 발행한 견적서가 없습니다.");
  return `<div class="bq-line">${file}
      <span class="bq-spacer"></span>
      ${q.id ? `<label class="btn-mini" title="따로 만든 견적서(xlsx · pdf · hwpx)를 올려 붙입니다">따로 만든 파일 올리기<input type="file" accept=".xlsx,.pdf,.hwpx" hidden onchange="uploadFile(this)"></label>` : ""}
    </div>`;
}

function contractBlock(q) {
  if (!q.id) return dim("저장한 뒤에 씁니다.");
  return `<div class="bq-grid3">
      <div class="field"><label for="bqCState">계약서 진행</label><select id="bqCState" onchange="changeContractState(this.value)">${opt(BQ.contractStates, q.contract_state || "")}</select></div>
      <div class="field bq-span2"><label for="bqCUrl">계약서 링크</label><input type="text" id="bqCUrl" value="${esc(q.contract_url || "")}" placeholder="공유 드라이브 주소"></div>
    </div>
    <div class="bq-line">
      ${q.has_contract_file ? `<a class="btn-mini primary" href="api.php?contract_file=${q.id}">${esc(q.contract_name)}</a>` : ""}
      <button type="button" class="btn-mini" onclick="buildContract()" ${APP.tpl.contract_tpl ? "" : 'disabled title="sitequote/templates/contract.hwpx 양식을 넣으면 켜집니다"'}>계약서 만들기</button>
      ${APP.tpl.contract_tpl ? "" : dim("계약서 양식 파일이 아직 없습니다.")}
      <span class="bq-spacer"></span>
      ${q.site_id ? (q.contract_id ? dim("SiteHub 계약 탭에 반영됨")
        : q.status === "won" ? '<button type="button" class="btn-mini primary" onclick="registerContract()" title="이 기간 · 금액으로 SiteHub 의 계약 탭에 새 계약을 넣습니다">SiteHub 계약 탭에 넣기</button>'
        : dim("수주로 바꾸면 SiteHub 계약 탭에 넣을 수 있습니다")) : ""}
    </div>`;
}

const eventsBlock = events => `<ul class="bq-events">${events.map(e => `<li><i>${esc(e.at.slice(0, 16))}</i> <b>${esc(e.user_name)}</b> ${esc(e.text)}</li>`).join("") || '<li class="bq-dim">기록이 없습니다.</li>'}</ul>`;

const ITEM_ROWS = "#bqItems tr:not(.bq-gsub)";   // 소계 줄(.bq-gsub)은 보여 주기만 하는 줄 — 품목으로 세지 않는다

/** 견적상세내역 시트처럼 — 구분이 끝나는 자리마다 소계 줄을 놓고, 표 아래에 합계 줄을 쓴다 */
function detailRows(c) {
  const body = $("bqItems");
  body.querySelectorAll("tr.bq-gsub").forEach(tr => tr.remove());
  const rows = [...body.querySelectorAll("tr")];
  let group = "", sum = 0, days = 0, n = 0;
  const close = before => {
    if (!n) return;
    const tr = document.createElement("tr");
    tr.className = "bq-gsub";
    tr.innerHTML = `<td>${esc(group)}</td><td>소 계</td><td></td><td></td><td></td><td class="num">${won(Math.round(sum))}</td><td class="num">${days ? esc(String(days)) : ""}</td><td></td><td></td>`;
    body.insertBefore(tr, before || null);
  };
  rows.forEach((tr, i) => {
    const g = tr.querySelector('[data-k="group"]').value.trim();
    if (i > 0 && g && g !== group) { close(tr); sum = 0; days = 0; n = 0; }
    if (g) group = g;
    tr.classList.toggle("bq-gfirst", i === 0 || n === 0);
    sum += num(tr.querySelector('[data-k="qty"]').value) * num(tr.querySelector('[data-k="price"]').value);
    days += num(tr.querySelector('[data-k="days"]').value);
    n++;
  });
  close(null);
  const disc = Math.min(100, Math.max(0, num($("bqDiscount").value)));
  const line = (label, v, strong) => `<tr class="${strong ? "strong" : ""}"><td colspan="5">${label}</td><td class="num">${won(v)}</td><td colspan="3"></td></tr>`;
  $("bqItemsFoot").innerHTML = c.has
    ? line("소 계 (공급가)", c.sub) + (c.disc ? line(`할인 (${disc}%)`, c.disc) : "") + (c.rnd ? line("단수조정", c.rnd) : "")
      + line("합 계 (공급가)", c.supply, true) + line("부가세 (10%)", c.vat) + line("총 계 (VAT 포함)", c.total, true)
    : "";
}

function readItems() {
  return [...document.querySelectorAll(ITEM_ROWS)].map(tr => {
    const o = {};
    tr.querySelectorAll("input").forEach(i => { o[i.dataset.k] = i.value.trim(); });
    return { group: o.group, name: o.name, unit: o.unit, qty: o.qty === "" ? null : num(o.qty), price: o.price === "" ? null : num(o.price),
             days: o.days === "" ? null : num(o.days), note: o.note };
  }).filter(x => x.name || x.qty || x.price);
}

// 서버 bq_calc 와 같은 식 — 소계 → 할인 → 단수조정 → 공급가 → 부가세 → 총계
function calcNow() {
  let sub = 0;
  document.querySelectorAll(ITEM_ROWS).forEach(tr => { sub += num(tr.querySelector('[data-k="qty"]').value) * num(tr.querySelector('[data-k="price"]').value); });
  sub = Math.round(sub);
  const has = readItems().length > 0;
  const disc = -Math.round(sub * Math.min(100, Math.max(0, num($("bqDiscount").value))) / 100);
  const r = Number($("bqRounding").value) || 0;
  const rnd = r > 0 ? -((sub + disc) % r) : 0;
  const supply = sub + disc + rnd, vat = Math.round(supply * 0.1);
  return { has, sub, disc, rnd, supply, vat, total: has ? supply + vat : num($("bqManualTotal").value) };
}

function sumItems() {
  if (!$("bqItems")) return;
  document.querySelectorAll(ITEM_ROWS).forEach(tr => {
    const a = num(tr.querySelector('[data-k="qty"]').value) * num(tr.querySelector('[data-k="price"]').value);
    tr.querySelector(".bq-amt").textContent = a ? won(a) : "";
  });
  const c = calcNow();
  if ($("bqItemsFoot")) detailRows(c);
  $("bqCalc").innerHTML = c.has
    ? `소계 ${won(c.sub)}${c.disc ? ` · 할인 ${won(c.disc)}` : ""}${c.rnd ? ` · 단수조정 ${won(c.rnd)}` : ""} → 공급가 <b>${won(c.supply)}</b> + 부가세 ${won(c.vat)}`
    : "품목 없음";
  $("bqTotal").textContent = won(c.total);
  $("bqManualWrap").hidden = c.has;
  $("bqGroups").innerHTML = [...new Set(readItems().map(x => x.group).filter(Boolean))].map(g => `<option value="${esc(g)}">`).join("");
  if ($("bqDiff")) {
    const p = APP.prev;
    let t = "", cls = "";
    if (p && p.total != null && c.total) {
      const d = c.total - p.total;
      t = d === 0 ? "직전 계약과 같은 금액입니다." : `직전 계약(${won(p.total)}원) 대비 ${d > 0 ? "+" : "−"}${won(Math.abs(d))}원 (${d > 0 ? "+" : "−"}${(Math.abs(d) / p.total * 100).toFixed(1)}%)`;
      cls = d > 0 ? "up" : d < 0 ? "down" : "";
    } else if (!p) t = "직전 계약이 없어 비교하지 않습니다.";
    $("bqDiff").textContent = t;
    $("bqDiff").className = "bq-diff " + cls;
  }
  updateSteps();
}

function addItem() {
  if (document.querySelectorAll(ITEM_ROWS).length >= APP.tpl.item_rows) return showToast(`양식의 품목 줄은 ${APP.tpl.item_rows}줄까지입니다.`);
  $("bqItems").insertAdjacentHTML("beforeend", itemRow());
  const rows = document.querySelectorAll(ITEM_ROWS), last = rows[rows.length - 1];
  sumItems();   // 상세내역 모양이면 소계 줄을 새 줄 아래로 다시 놓는다
  if (last) last.querySelector('[data-k="name"]').focus();
}

/* ── 신규 견적: 다섯 단계 (A안) ── */

function renderNew(q, events, step) {
  const d = q.data || {}, ai = d.ai || {}, isNew = !q.id;
  openSheet(`
    ${headHtml(q, `신규 견적 · ${srcLabel(q)} · ${q.quote_no || "미발행"}`, isNew ? "새 견적" : (q.customer || q.subject))}
    <nav class="bq-steps" id="bqSteps" aria-label="견적 작성 단계">
      ${STEPS.map((t, i) => `<button type="button" data-step="${i + 1}" onclick="goStep(${i + 1})"><span class="n">${i + 1}</span><span class="t"><b>${t}</b><i id="bqStepSub${i + 1}"></i></span></button>`).join("")}
    </nav>
    <div class="sheet-body">
      <section class="bq-step" data-step="1" aria-label="${STEPS[0]}">
        ${q.inquiry ? `<div class="bq-inquiry"><b>문의 내용</b>${q.ext_url ? ` <a href="${esc(q.ext_url)}" target="_blank" rel="noopener">원문 보기</a>` : ""}<p>${esc(q.inquiry)}</p></div>` : ""}
        <div class="bq-grid3">
          ${inp("bqCustomer", "업체 · 기관", q.customer, 'oninput="updateSteps()"')}
          ${staffSelect(q)}
          ${dateInp("bqDate", "견적일", q.quote_date)}
        </div>
        ${inp("bqSubject", "건명", q.subject, 'oninput="updateSteps()" placeholder="예: 기업 홈페이지 신규 구축 견적의 건"')}
        <div class="bq-grid3">
          ${inp("bqCName", "고객 담당자", q.contact_name, 'oninput="updateSteps()"')}${inp("bqCPhone", "연락처", q.contact_phone)}${inp("bqCEmail", "이메일", q.contact_email)}
        </div>
        <div class="two">
          ${inp("bqNo", "견적번호", q.quote_no, 'placeholder="발행할 때 자동 (BLUE연월-순번)"')}
          ${inp("bqManager", "견적서의 담당자", d.manager || "", 'placeholder="예: 홍길동 책임(043-219-0000)"')}
        </div>
        ${q.site_name ? `<p class="bq-dim">SiteHub 사이트 ${esc(q.site_name)} 에 연결된 견적입니다.</p>` : ""}
        ${isNew ? `<p class="bq-dim">다음 단계로 넘어갈 때 견적을 한 번 저장합니다(작성 중). 업체나 건명 중 하나는 적어야 합니다.</p>` : ""}
      </section>

      <section class="bq-step" data-step="2" aria-label="${STEPS[1]}">
        <div class="bq-ai2">
          <div class="bq-ai-in">
            <div class="field"><span class="bq-lbl" id="bqPresetLbl">단가 기준 <span class="bq-dim">사람이 고릅니다</span></span>
              <div class="bq-presets" role="radiogroup" aria-labelledby="bqPresetLbl">
                ${["B", "C", "A"].map(k => `<label class="bq-preset"><input type="radio" name="bqAiPreset" value="${k}"${k === (ai.preset || "B") ? " checked" : ""}><b>${PRESETS[k][0]}</b><span>${PRESETS[k][1]}</span></label>`).join("")}
              </div></div>
            <div class="field"><label for="bqAiBudget">예산 <span class="bq-dim">VAT 포함 · 없으면 비움</span></label>
              <input type="text" id="bqAiBudget" class="num" value="${ai.budget ? won(ai.budget) : ""}" placeholder="예: 22,000,000">
              <span class="bq-dim">비우면 프리셋 단가에 할인 15%. 넣으면 공급가로 역산하고 할인은 0 입니다.</span></div>
            ${area("bqAiScope", '견적 범위 · 요청 내용 <span class="bq-dim">문의 원문이 기본으로 들어옵니다</span>', ai.scope || q.inquiry || "", 'rows="5" placeholder="예: 기업 홈페이지 신규 구축. 메인 + 서브 20p, 국 · 영문, 게시판 4종, 제품 DB(약 120건) 이관, 반응형."')}
            <div class="field"><span class="bq-lbl">파일 <span class="bq-dim">제안요청서 · 과업지시서 · 요구사항 목록 · 화면 캡처</span></span>
              <div class="bq-files" id="bqAiFileList"></div>
              <label class="bq-drop" id="bqDrop" ondragenter="this.classList.add('over')" ondragleave="this.classList.remove('over')" ondrop="this.classList.remove('over')">
                <input type="file" id="bqAiFiles" multiple accept="${AI_EXT.map(x => "." + x).join(",")}" onchange="addAiFiles(this.files); this.value = ''" aria-label="견적 범위 파일 고르기">
                <b>파일을 끌어다 놓거나 눌러서 고릅니다</b>
                <span class="bq-dim">pdf · docx · hwpx · xlsx · pptx · 이미지 · 파일당 20MB · 구형 .hwp 는 hwpx 나 PDF 로</span>
              </label></div>
            <div class="field"><label for="bqAiModel">AI 모델 <span class="bq-dim">고르지 않으면 기본 모델</span></label>
              <select id="bqAiModel">${aiModelOptions(ai.model)}</select></div>
            <div class="bq-line">
              <button type="button" class="btn-submit" id="bqAiBtn" onclick="aiDraft()">AI 로 품목 채우기</button>
              ${stopBtn("bqAiBtn")}
              <span class="bq-dim" id="bqAiStatus" role="status">보통 1~3분 걸립니다</span>
            </div>
          </div>
          <aside class="bq-ai-result" id="bqAiResult" aria-live="polite"></aside>
        </div>
      </section>

      <section class="bq-step" data-step="3" aria-label="${STEPS[2]}">
        ${itemsBlock(d, q)}
        <p class="bq-dim">칸을 눌러 바로 고칩니다. 구분이 같은 줄끼리 견적서의 대분류 하나로 묶입니다(비우면 윗줄과 같은 구분). ‘설계 · 기획’ 구분은 견적서 시트에서 감추고 금액만 합계에 넣으며, 견적상세내역 시트에는 남습니다.</p>
      </section>

      <section class="bq-step" data-step="4" aria-label="${STEPS[3]}">
        ${condBlock(d, q, true)}
      </section>

      <section class="bq-step" data-step="5" aria-label="${STEPS[4]}">
        <div class="field"><span class="bq-lbl">발행하면 만드는 xlsx <span class="bq-dim">사내 견적서 스킬(bluesoft-quote) 양식 그대로 · Pretendard · 로고 · 직인</span></span>
          <div class="bq-sheets">
            <div><b>견적서</b><span>대분류별 금액 · 특기사항 · 기간 안내 · 별도 비용</span></div>
            <div><b>견적상세내역</b><span>품목 줄 전체(단위 · 수량 · 단가 · 소요일)와 ※ 산출 기준</span></div>
            <div id="bqSheetCost"><b>원가산출_공공</b><span>4단계에서 체크했을 때만 만듭니다</span></div>
          </div></div>
        <p class="bq-dim">견적번호는 처음 발행할 때 그 달의 다음 순번(BLUE연월-순번)으로 매기고, 공용 드라이브의 블루견적 › 연도 폴더에도 같은 이름으로 보관합니다. 다시 발행하면 앞의 파일을 바꿉니다.</p>
        ${fileBlock(q)}
        <div class="bq-sec">계약</div>
        ${contractBlock(q)}
        <div class="bq-sec">진행 기록</div>
        ${eventsBlock(events)}
      </section>
    </div>
    <div class="sheet-foot bq-foot">
      ${footSum()}
      <button type="button" class="btn-ghost" id="bqPrev" onclick="goStep(APP.step - 1)">이전</button>
      <button type="button" class="btn-ghost" onclick="saveQuote(false)">저장</button>
      <button type="button" class="btn-submit" id="bqNext" onclick="goStep(APP.step + 1)"></button>
      <button type="button" class="btn-submit" id="bqIssue" onclick="reviewQuote()" title="저장하고, 발행될 견적서를 미리 보며 검수합니다. 발행은 검수 화면에서 합니다">${q.has_file ? "검수 · 다시 발행" : "검수 · 발행"}</button>
    </div>`, "bq-wide bq-stepped bq-full");
  renderAiFiles();
  renderAiResult();
  goStep(step, true);
}

async function goStep(n, first) {
  n = Math.max(1, Math.min(STEPS.length, n));
  // 새 견적은 1단계를 넘어갈 때 한 번 저장해 id 를 받는다 — AI 초안 기록 · 파일 올리기 · 발행이 이 견적에 붙는다
  if (!first && n > 1 && !APP.open.id) {
    if (!$("bqCustomer").value.trim() && !$("bqSubject").value.trim()) { $("bqCustomer").focus(); return showToast("업체나 건명 중 하나는 적어 주세요."); }
    return saveQuote(false, n);
  }
  APP.step = n;
  document.querySelectorAll(".bq-step").forEach(s => { s.hidden = Number(s.dataset.step) !== n; });
  $("bqPrev").hidden = n === 1;
  $("bqNext").hidden = n === STEPS.length;
  $("bqIssue").hidden = n !== STEPS.length;
  if (n < STEPS.length) $("bqNext").textContent = "다음: " + STEPS[n];
  updateSteps();
  if (!first) {
    const b = document.querySelector("#sheet .sheet-body");
    if (b) b.scrollTop = 0;
    const btn = document.querySelector(`#bqSteps [data-step="${n}"]`);
    if (btn && document.activeElement && document.activeElement.closest && document.activeElement.closest("#bqSteps")) btn.focus();
  }
}

const lineCount = id => ($(id) ? $(id).value : "").split("\n").map(s => s.trim()).filter(Boolean).length;

/** 유지보수 견적의 접어 둔 「추가 항목」 머리줄 — 펴지 않아도 무엇이 적용되는지 보이게 */
function updateExtra() {
  if (!$("bqExtraSub")) return;
  const n = lineCount("bqBasis");
  $("bqExtraSub").textContent = [`산출 기준 ${n ? n + "줄" : "표준 문장"}`, `원가산출 시트 ${$("bqCostPublic").checked ? "만듦" : "안 만듦"}`, `내부 메모 ${$("bqNote").value.trim() ? "있음" : "없음"}`].join(" · ");
}

/** 단계 단추의 완료 표시와 한 줄 요약 — 화면에 적힌 값으로 그때그때 다시 센다 */
function updateSteps() {
  updateExtra();   // 유지보수 견적에서는 여기까지만 돈다
  if (!$("bqSteps") || !APP.open) return;
  const q = APP.open, ai = (q.data && q.data.ai) || {}, items = readItems(), c = calcNow();
  const cust = $("bqCustomer").value.trim(), subj = $("bqSubject").value.trim(), who = $("bqCName").value.trim();
  const rem = lineCount("bqRemarks"), exc = lineCount("bqExcluded");
  const st = [
    [!!q.id && !!(cust || subj), cust ? cust + (who ? " · " + who : "") : (subj || "업체 · 건명을 적으세요")],
    [!!ai.at || items.length > 0, ai.at ? `초안 받음 · 단가 ${ai.preset || "B"}` : items.length ? "직접 작성" : "범위를 넣고 AI 초안"],
    [items.length > 0 || c.total > 0, items.length ? `${items.length}줄 · 공급가 ${won(c.supply)}` : c.total ? `총계 ${won(c.total)} (파일)` : "품목 없음"],
    [rem + exc > 0 || !!($("bqSchedule").value.trim() || $("bqBasis").value.trim()), rem + exc ? `특기사항 ${rem}줄 · 별도 비용 ${exc}줄` : "비우면 표준 문장"],
    [!!q.has_file, q.has_file ? `${q.quote_no || "파일"} 발행됨` : "미발행"],
  ];
  st.forEach(([done, sub], i) => {
    const b = document.querySelector(`#bqSteps [data-step="${i + 1}"]`);
    const on = APP.step === i + 1;
    b.classList.toggle("on", on);
    b.classList.toggle("done", done && !on);
    b.setAttribute("aria-current", on ? "step" : "false");
    b.querySelector("i").textContent = sub;
  });
  const cost = $("bqSheetCost");
  if (cost) cost.classList.toggle("off", !$("bqCostPublic").checked);
}

/* ── AI 초안: 범위 글 · 파일 → 품목 · 특기사항 · 별도 비용 (저장 · 발행은 사람이) ── */

function addAiFiles(list) {
  for (const f of list) {
    const ext = (f.name.split(".").pop() || "").toLowerCase();
    if (ext === "hwp") { showToast(`${f.name} — 구형 .hwp 는 못 읽습니다. 한글에서 hwpx 나 PDF 로 저장해 올려 주세요.`); continue; }
    if (!AI_EXT.includes(ext)) { showToast(`${f.name} — 읽을 수 없는 형식입니다.`); continue; }
    if (f.size > AI_MAX_FILE) { showToast(`${f.name} — 파일당 20MB 까지입니다.`); continue; }
    if (APP.aiFiles.some(x => x.name === f.name && x.size === f.size)) continue;
    APP.aiFiles.push(f);
  }
  renderAiFiles();
}
function removeAiFile(i) { APP.aiFiles.splice(i, 1); renderAiFiles(); }
function renderAiFiles() {
  const el = $("bqAiFileList");
  if (!el) return;
  el.innerHTML = APP.aiFiles.map((f, i) => `<span class="bq-file">${esc(f.name)} <span class="bq-dim">${f.size >= 1048576 ? (f.size / 1048576).toFixed(1) + "MB" : Math.ceil(f.size / 1024) + "KB"}</span>
    <button type="button" aria-label="${esc(f.name)} 빼기" onclick="removeAiFile(${i})">✕</button></span>`).join("");
  el.hidden = !APP.aiFiles.length;
}

function renderAiResult() {
  const el = $("bqAiResult");
  if (!el) return;
  const r = APP.aiResult, ai = (APP.open.data && APP.open.data.ai) || {};
  if (r) {
    const notes = (r.notes || []).map(n => `<li>${esc(n)}</li>`).join("");
    el.innerHTML = `<b class="bq-ai-h">AI 초안 결과</b>
      <ul class="bq-ai-facts">
        <li>품목 ${r.items}줄 · 구분 ${r.groups}개</li>
        <li>공급가 ${won(r.calc.supply)} · 총계 ${won(r.calc.total)}원</li>
        <li>특기사항 ${r.remarks}줄 · 별도 비용 ${r.excluded}줄${r.schedule ? " · 기간 안내" : ""}</li>
        <li class="bq-dim">${esc(r.model)} · ${r.seconds}초 · 토큰 ${won(r.usage.input)} / ${won(r.usage.output)}</li>
      </ul>
      ${r.summary || notes ? `<div class="bq-ai-notes"><b>내부 검토 메모</b> <span class="bq-dim">저장되지 않습니다</span>${r.summary ? `<p>${esc(r.summary)}</p>` : ""}${notes ? `<ul>${notes}</ul>` : ""}</div>` : ""}
      <p class="bq-dim">초안은 다음 단계의 폼에만 채웠습니다. 검토하고 저장 · 발행하세요.</p>
      <button type="button" class="btn-mini primary" onclick="goStep(3)">품목 검토하기</button>`;
  } else if (ai.at) {
    el.innerHTML = `<b class="bq-ai-h">지난 AI 초안</b>
      <ul class="bq-ai-facts"><li>${esc(ai.at.slice(0, 16))} · 단가 ${esc(ai.preset || "B")}${ai.budget ? ` · 예산 ${won(ai.budget)}원` : ""}</li><li class="bq-dim">${esc(ai.model || "")}</li></ul>
      <p class="bq-dim">다시 누르면 지금 적힌 품목 · 특기사항 · 별도 비용을 새 초안으로 바꿉니다.</p>`;
  } else {
    el.innerHTML = `<b class="bq-ai-h">AI 초안은 이렇게 만듭니다</b>
      <ul class="bq-ai-facts">
        <li>고른 단가 기준(사내 견적서 스킬의 프리셋)으로 품목 · 수량 · 단가를 잡습니다.</li>
        <li>특기사항 · 기간 안내 · 별도 비용 · 산출 기준도 채웁니다.</li>
        <li>결과는 폼에만 들어갑니다. 저장과 발행은 검토한 사람이 합니다.</li>
      </ul>`;
  }
}

/** AI 모델 고르기 — 이 견적에서 마지막으로 쓴 모델, 없으면 기본(설정) 모델이 골라져 있다 */
function aiModelOptions(last, dflt) {
  const list = APP.tpl.ai_models || [], base = dflt || APP.tpl.ai_model;
  const pick = list.some(m => m.id === last) ? last : base;
  return list.map(m => `<option value="${esc(m.id)}"${m.id === pick ? " selected" : ""}>${esc(m.label)}${m.id === base ? " (기본)" : ""}</option>`).join("");
}

/* AI 작성 한 번 = 작업 하나. 지난 초를 보여 주고, 멈춤 단추(<단추 id>Stop)는 서버에 멈추라고 알린다.
   화면에서 요청을 끊지 않고 서버의 답을 기다린다 — 이미 끝난 계약서를 '멈췄다'고 잘못 알리지 않게. */
const AI_JOBS = {};
const stopBtn = btnId => `<button type="button" class="btn-ghost" id="${btnId}Stop" onclick="stopAi('${btnId}')" hidden>멈춤</button>`;
function startAi(btnId, statusId, label, here) {
  const t0 = Date.now();
  const job = { id: [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, "0")).join(""), stopping: false };
  job.secs = () => Math.round((Date.now() - t0) / 1000);
  job.tick = () => {
    if (!here() || !$(btnId)) return;
    $(btnId).disabled = true;
    $(btnId + "Stop").hidden = false;
    $(btnId + "Stop").disabled = job.stopping;
    $(statusId).textContent = job.stopping ? "멈추는 중…" : `${label} ${job.secs()}초`;
  };
  const timer = setInterval(job.tick, 1000);
  job.end = () => {
    clearInterval(timer);
    delete AI_JOBS[btnId];
    if (!here() || !$(btnId)) return;
    $(btnId).disabled = false;
    $(btnId + "Stop").hidden = true;
  };
  AI_JOBS[btnId] = job;
  job.tick();
  return job;
}
async function stopAi(btnId) {
  const job = AI_JOBS[btnId];
  if (!job || job.stopping) return;
  job.stopping = true; job.tick();
  try { await postJSON({ action: "ai_stop", job: job.id }); }
  catch (e) { job.stopping = false; job.tick(); showToast(e.message); }
}

function fillDraft(d) {
  $("bqItems").innerHTML = d.items.map(itemRow).join("");
  $("bqDiscount").value = d.discount || 0;
  $("bqRounding").value = String(d.rounding || 0);
  $("bqRemarks").value = d.remarks || ""; $("bqSchedule").value = d.schedule || ""; $("bqExcluded").value = d.excluded || ""; $("bqBasis").value = d.basis || "";
}

async function aiDraft() {
  if (AI_JOBS.bqAiBtn) return;
  const preset = (document.querySelector('input[name="bqAiPreset"]:checked') || {}).value || "B";
  const scope = $("bqAiScope").value, budget = $("bqAiBudget").value;
  if (!scope.trim() && !APP.aiFiles.length) { showToast("견적 범위를 적거나 파일을 올려 주세요"); return; }
  const size = APP.aiFiles.reduce((s, f) => s + f.size, 0);
  if (size > AI_MAX_SEND) { showToast("파일을 합쳐 22MB 까지 보낼 수 있습니다. 몇 개를 빼 주세요."); return; }
  if (readItems().length && !await askConfirm("품목 바꾸기", "지금 적혀 있는 품목 · 특기사항 · 별도 비용을 AI 초안으로 바꿉니다. 계속할까요?", "바꾸기")) return;
  const fd = new FormData();
  fd.append("action", "ai_draft"); fd.append("id", APP.open.id || 0);
  fd.append("preset", preset); fd.append("budget", budget); fd.append("scope", scope);
  if ($("bqAiModel")) fd.append("model", $("bqAiModel").value);
  fd.append("customer", $("bqCustomer").value); fd.append("subject", $("bqSubject").value); fd.append("manager", $("bqManager").value);
  for (const f of APP.aiFiles) fd.append("files[]", f);
  // 생각 + 품목 JSON 이라 1~3분 걸린다 — 멈춘 게 아님을 알게 지난 시간을 보여 준다
  const quoteId = APP.open.id, here = () => APP.open && APP.open.id === quoteId && $("bqAiBtn");
  const say = t => { if (here()) $("bqAiStatus").textContent = t; };
  const job = startAi("bqAiBtn", "bqAiStatus", "산정 중… (보통 1~3분)", here);
  fd.append("job", job.id);
  let done = "";
  try {
    const r = await fetch("api.php", { method: "POST", body: fd, credentials: "same-origin" });
    const j = await r.json();
    if (!j.ok) throw new Error(j.error || "실패");
    if (!APP.open || APP.open.id !== quoteId || !$("bqItems")) return;   // 기다리는 동안 다른 견적을 열었으면 버린다
    const d = j.draft;
    fillDraft(d);
    const secs = j.seconds || job.secs();
    APP.open.data = Object.assign({}, APP.open.data, { ai: { at: new Date().toLocaleString("sv-SE"), model: j.model, preset, budget: String(num(budget) || ""), scope } });
    APP.aiResult = {
      items: d.items.length, groups: new Set(d.items.map(x => x.group).filter(Boolean)).size, calc: j.calc, summary: j.summary, notes: j.notes || [],
      remarks: (d.remarks || "").split("\n").filter(s => s.trim()).length, excluded: (d.excluded || "").split("\n").filter(s => s.trim()).length,
      schedule: !!d.schedule, model: j.model, seconds: secs, usage: j.usage,
    };
    sumItems();
    renderAiResult();
    done = `${d.items.length}줄 · 총계 ${won(j.calc.total)}원 · ${secs}초`;
    showToast("품목을 채웠습니다 — 3단계에서 검토하고 저장하세요");
  } catch (e) { done = e.message; showToast(e.message); }
  finally { job.end(); say(done); }
}

/* ── 저장 · 발행 · 상태 ── */

function formValues() {
  const q = APP.open, v = (id, dflt) => $(id) ? $(id).value : (dflt == null ? "" : dflt);
  const d = q.data || {};
  const ai = Object.assign({}, d.ai || {});
  if ($("bqAiScope")) {
    ai.scope = $("bqAiScope").value;
    ai.budget = String(num($("bqAiBudget").value) || "");
    const p = document.querySelector('input[name="bqAiPreset"]:checked');
    if (p) ai.preset = p.value;
  }
  if ($("bqRefAsk")) ai.scope = $("bqRefAsk").value;
  return {
    action: "save", id: q.id, site_id: q.site_id || 0, type: q.type || "new",
    customer: v("bqCustomer", q.customer), assignee: v("bqAssignee", q.assignee), subject: v("bqSubject", q.subject),
    contact_name: v("bqCName", q.contact_name), contact_phone: v("bqCPhone", q.contact_phone), contact_email: v("bqCEmail", q.contact_email),
    period_from: v("bqFrom", q.period_from || ""), period_to: v("bqTo", q.period_to || ""), quote_date: v("bqDate", q.quote_date || ""), quote_no: v("bqNo", q.quote_no),
    manager: v("bqManager", d.manager || ""), items: readItems(), total: v("bqManualTotal", ""), discount: v("bqDiscount", 0), rounding: Number(v("bqRounding", 0)),
    remarks: v("bqRemarks", d.remarks), schedule: v("bqSchedule", d.schedule), excluded: v("bqExcluded", d.excluded), basis: v("bqBasis", d.basis),
    cost_public: $("bqCostPublic") ? ($("bqCostPublic").checked ? 1 : 0) : (d.cost_public === 0 ? 0 : 1), split_amount: Number(d.split_amount) ? 1 : 0,
    note: v("bqNote", q.note || ""), inquiry: q.inquiry || "", contract_url: v("bqCUrl", q.contract_url || ""), ai,
  };
}

/** 발행 전에 빠진 칸을 찾아 그 칸이 있는 단계로 데려간다 — 서버도 같은 것을 막지만, 단계형 화면에서는 칸이 다른 단계에 숨어 있다 */
function issueGap() {
  const need = [
    [!$("bqCustomer").value.trim(), 1, "bqCustomer", "업체 · 기관을 적어 주세요."],
    [!$("bqSubject").value.trim(), 1, "bqSubject", "건명을 적어 주세요."],
    [!$("bqManager").value.trim(), 1, "bqManager", "견적서의 담당자를 적어 주세요. 예: 홍길동 책임(043-219-0000)"],
    [!readItems().length, 3, null, "품목을 한 줄 이상 넣어야 발행할 수 있습니다."],
  ].find(x => x[0]);
  if (!need) return false;
  if ($("bqSteps")) goStep(need[1]);
  if (need[2]) $(need[2]).focus();
  showToast(need[3]);
  return true;
}

async function saveQuote(build, step) {
  const wasNew = !APP.open.id;
  if (build && issueGap()) return;
  try {
    let j = await postJSON(formValues());
    if (build) {
      j = await postJSON({ action: "build", id: j.quote.id });
      showToast(`견적서 ${j.built.quote_no} 를 발행했습니다 · ${won(j.built.total)}원${j.built.archived ? " · 공용 드라이브에도 보관" : ""}`);
    } else {
      showToast(wasNew ? "견적을 만들었습니다 (작성 중)" : "저장했습니다");
    }
    putQuote(j.quote);
    history.replaceState(null, "", "?quote=" + j.quote.id);
    renderQuote(j.quote, j.events, j.prev, step);
  } catch (e) { showToast(e.message); }
}

// 상태 · 계약 같은 한 칸짜리 동작 — 폼에 고치던 값이 있으면 먼저 저장해 화면을 다시 그릴 때 잃지 않게 한다
async function act(body, okMsg) {
  try {
    await postJSON(formValues());
    const j = await postJSON(Object.assign({ id: APP.open.id }, body));
    putQuote(j.quote);
    renderQuote(j.quote, j.events, j.prev);
    showToast(typeof okMsg === "function" ? okMsg(j) : okMsg);
  } catch (e) {
    showToast(e.message);
    if (APP.open && $("bqStatus")) $("bqStatus").value = APP.open.status;
  }
}
const changeStatus = s => act({ action: "status", status: s }, "상태를 바꿨습니다");
const changeContractState = s => act({ action: "contract_state", state: s }, "계약 진행을 바꿨습니다");
const buildContract = () => act({ action: "contract_build" }, j => `계약서를 만들었습니다 (${j.built.replaced}곳 채움)`);

async function registerContract() {
  const q = APP.open;
  if (!await askConfirm("SiteHub 계약 탭에 넣기", `${q.site_name} 에 ${q.period_from} ~ ${q.period_to} · ${won(q.total)}원(VAT 포함) 계약을 새로 넣습니다.`, "넣기")) return;
  act({ action: "contract_register" }, "계약 탭에 넣었습니다");
}

async function uploadFile(input) {
  if (!input.files[0]) return;
  const fd = new FormData();
  fd.append("action", "upload"); fd.append("id", APP.open.id); fd.append("file", input.files[0]);
  try {
    await postJSON(formValues());
    const j = await api("", { method: "POST", body: fd });
    putQuote(j.quote);
    renderQuote(j.quote, j.events, j.prev);
    showToast("파일을 올렸습니다");
  } catch (e) { showToast(e.message); }
}

async function deleteQuote() {
  const q = APP.open;
  if (!await askConfirm("견적 삭제", `${q.customer || q.site_name || ""} · ${q.subject} 견적과 만든 파일을 지웁니다. 되돌릴 수 없습니다.`, "삭제")) return;
  try {
    await postJSON({ action: "delete", id: q.id });
    APP.quotes = APP.quotes.filter(x => x.id !== q.id);
    closeSheet();
    renderList();
    showToast("삭제했습니다");
  } catch (e) { showToast(e.message); }
}

/* ── 유지보수 견적: 직전 계약 → 견적 → 발행 → 계약 → SiteHub 반영 ── */

const PROGRESS = ["견적 작성", "발행", "계약서 요청", "계약서 발송", "체결 · 수주", "SiteHub 계약 반영"];
function progressHtml(q) {
  const cs = q.contract_state || "", items = (q.data && q.data.items) || [];
  const done = [items.length > 0 || q.total > 0, q.has_file, ["requested", "sent", "signed"].includes(cs), ["sent", "signed"].includes(cs),
                cs === "signed" || q.status === "won", !!q.contract_id];
  const next = done.indexOf(false);
  return PROGRESS.map((t, i) => `<span class="${done[i] ? "done" : i === next ? "on" : ""}"${i === next ? ' aria-current="step"' : ""}>${i + 1} ${t}</span>`).join("");
}

function prevBox(p, q) {
  if (!p) return `<div class="bq-prev empty">${esc(q.inquiry || "계약 탭에 직전 계약이 없습니다 — 금액을 직접 넣으세요.")}</div>`;
  return `<dl class="bq-prev">
    <div><dt>계약 기간</dt><dd>${esc(p.start || "?")} ~ ${esc(p.end || "?")}</dd></div>
    <div><dt>연간 금액 (VAT 포함)</dt><dd>${p.total != null ? won(p.total) + "원" : "—"}${p.amount != null && !p.vat_included ? " " + dim(`계약 탭 ${won(p.amount)}원 VAT 별도`) : ""}</dd></div>
    <div><dt>종료까지</dt><dd>${p.dday == null ? "—" : ddayHtml(p.dday)}</dd></div>
    <div><dt>계약 종류</dt><dd>${esc(p.kind || "—")}</dd></div>
  </dl>`;
}

const RSTEPS = ["직전 계약 · 이전 견적서", "이번 견적 · 발행", "계약서"];
/** 처음 여는 유지보수 견적이 설 화면 — 계약서를 시작했으면 계약서, 초안을 받았거나 발행했으면 이번 견적, 아니면 이전 견적서부터 */
function defaultRStep(q) {
  const ai = (q.data && q.data.ai) || {};
  if (q.has_contract_file || q.contract_state) return 3;
  return q.has_file || ai.at ? 2 : 1;
}

function renderRenew(q, events, prev, step) {
  const d = q.data || {};
  openSheet(`
    ${headHtml(q, `유지보수 견적 · ${q.site_name ? "SiteHub " + q.site_name : "사이트 없음"} · ${q.quote_no || "미발행"}`, (q.site_name || q.customer) + (q.subject ? " — " + q.subject : ""))}
    <nav class="bq-steps bq-steps3" id="bqRSteps" aria-label="유지보수 견적 화면">
      ${RSTEPS.map((t, i) => `<button type="button" data-step="${i + 1}" onclick="goRStep(${i + 1})"><span class="n">${i + 1}</span><span class="t"><b>${t}</b><i></i></span></button>`).join("")}
    </nav>
    <div class="sheet-body">
      <section class="bq-step" data-step="1" aria-label="${RSTEPS[0]}">
        <div class="bq-sec">직전 계약 <span class="bq-dim">SiteHub 계약 탭에서 가져옴 · 여기서 고치지 않음</span></div>
        ${prevBox(prev, q)}
        <div class="bq-sec">이전 견적서 <span class="bq-dim">붙여 두면 AI 가 품목 · 금액 · 조건을 새 계약 기간에 맞춰 옮겨 적습니다 · 채우고 나면 다음 화면에서 검토합니다</span></div>
        ${refBlock(d)}
      </section>

      <section class="bq-step" data-step="2" aria-label="${RSTEPS[1]}">
        <div class="bq-sec">이번 견적</div>
        <div class="bq-grid3">${dateInp("bqFrom", "계약 기간 시작", q.period_from)}${dateInp("bqTo", "계약 기간 끝", q.period_to)}${dateInp("bqDate", "견적일", q.quote_date)}</div>
        ${inp("bqSubject", "건명", q.subject, 'placeholder="예: 2027년 ○○ 홈페이지 유지보수 견적의 건"')}
        <div class="bq-grid3">${inp("bqCustomer", "업체 · 기관", q.customer)}${staffSelect(q)}${inp("bqNo", "견적번호", q.quote_no, 'placeholder="발행할 때 자동"')}</div>
        <div class="bq-grid3">${inp("bqCName", "고객 담당자", q.contact_name)}${inp("bqCPhone", "연락처", q.contact_phone)}${inp("bqCEmail", "이메일", q.contact_email)}</div>
        ${inp("bqManager", "견적서의 담당자", d.manager || "", 'placeholder="예: 홍길동 책임(043-219-0000)"')}
        <div class="bq-sec">품목 · 금액 <span class="bq-dim">발행되는 견적상세내역 시트와 같은 모양 · 칸을 눌러 바로 고칩니다 · 구분을 비우면 윗줄과 같은 구분</span></div>
        ${itemsBlock(d, q, true)}
        <p class="bq-diff" id="bqDiff" role="status"></p>
        <div class="bq-sec">조건</div>
        ${condBlock(d, q, false)}
        <div class="bq-sec">발행 · 파일</div>
        ${fileBlock(q)}
      </section>

      <section class="bq-step" data-step="3" aria-label="${RSTEPS[2]}">
        <div class="bq-sec">이전 계약서로 이번 계약서 만들기 <span class="bq-dim">이전 계약서가 있으면 가져오고, 없으면 붙입니다 · AI 가 기간 · 금액 · 날짜를 이번 견적에 맞춰 고쳐 씁니다</span></div>
        ${contractAiBlock(q)}
        <div class="bq-sec">이번 계약서 · 진행</div>
        ${contractBlock2(q)}
        <div class="bq-sec">진행 기록</div>
        ${eventsBlock(events)}
      </section>
    </div>
    <div class="sheet-foot bq-foot">
      ${footSum()}
      <button type="button" class="btn-ghost" id="bqRPrev" onclick="goRStep(APP.rstep - 1)">이전</button>
      <button type="button" class="btn-ghost" id="bqRClose" onclick="closeSheet()">닫기</button>
      <button type="button" class="btn-ghost" onclick="saveQuote(false)">저장</button>
      <button type="button" class="btn-submit" id="bqRNext" onclick="goRStep(2)">다음: ${RSTEPS[1]}</button>
      <button type="button" class="${q.has_file ? "btn-ghost" : "btn-submit"}" id="bqRIssue" onclick="reviewQuote()" title="저장하고, 발행될 견적서를 미리 보며 검수합니다. 발행은 검수 화면에서 합니다">${q.has_file ? "검수 · 다시 발행" : "검수 · 발행"}</button>
      <button type="button" class="${q.has_file ? "btn-submit" : "btn-ghost"}" id="bqRContract" onclick="toContract()" title="저장하고 계약서를 작성하는 화면으로 갑니다">계약으로 넘어가기</button>
    </div>`, "bq-wide bq-stepped bq-full");
  renderRefs();
  renderRefResult();
  renderContractAi();
  goRStep(step, true);
}

function goRStep(n, first) {
  n = Math.max(1, Math.min(RSTEPS.length, n || 1));
  APP.rstep = n;
  document.querySelectorAll("#sheet .bq-step").forEach(s => { s.hidden = Number(s.dataset.step) !== n; });
  $("bqRPrev").hidden = n === 1;
  $("bqRClose").hidden = n === 2;
  $("bqRNext").hidden = n !== 1;
  $("bqRIssue").hidden = n !== 2;
  $("bqRContract").hidden = n !== 2;
  updateRSteps();
  if (!first) {
    const b = document.querySelector("#sheet .sheet-body");
    if (b) b.scrollTop = 0;
  }
}

function updateRSteps() {
  if (!$("bqRSteps") || !APP.open) return;
  const q = APP.open, ai = (q.data && q.data.ai) || {}, refs = q.refs || [], items = readItems(), c = calcNow();
  const cs = q.contract_state || "";
  const st = [
    [!!ai.at || refs.length > 0, ai.at ? "이전 견적서로 채움" : refs.length ? `이전 견적서 ${refs.length}개 붙임` : "붙이면 AI 가 옮겨 적음 · 건너뛰어도 됨"],
    [!!q.has_file, (items.length ? `${items.length}줄 · 총계 ${won(c.total)}` : c.total ? `총계 ${won(c.total)}` : "품목 없음") + (q.has_file ? " · 발행됨" : " · 미발행")],
    // 계약 진행(요청 → 발송 → 체결 → SiteHub 반영)은 따로 줄을 두지 않고 이 단추의 아랫줄에 적는다
    [cs === "signed" || q.status === "won" || !!q.contract_id,
     q.contract_id ? "체결 · SiteHub 계약 탭 반영됨" : cs ? BQ.contractStates[cs] + (cs === "signed" ? " · SiteHub 반영 전" : "") : q.status === "won" ? "수주 · SiteHub 반영 전"
       : q.has_contract_file ? "계약서 있음" : q.contract_src ? "이전 계약서 있음" : "이전 계약서를 붙여 시작"],
  ];
  st.forEach(([done, sub], i) => {
    const b = document.querySelector(`#bqRSteps [data-step="${i + 1}"]`), on = APP.rstep === i + 1;
    b.classList.toggle("on", on);
    b.classList.toggle("done", done && !on);
    b.setAttribute("aria-current", on ? "step" : "false");
    b.querySelector("i").textContent = sub;
  });
}

/** 계약서 화면으로 — 계약서는 저장된 기간 · 금액으로 만들므로 먼저 저장한다 */
function toContract() {
  if (!$("bqFrom").value || !$("bqTo").value) { showToast("계약 기간을 먼저 적어 주세요."); return $("bqFrom").focus(); }
  saveQuote(false, 3);
}

/* ── 유지보수 견적: 이전 계약서 → 이번 계약서 (AI 가 고칠 곳을 찾고, 서버가 원본 파일의 글자를 바꾼다) ── */

function contractAiBlock(q) {
  if (!q.id) return dim("저장한 뒤에 씁니다.");
  const src = q.contract_src, ext = (APP.tpl.cref_ext || []).map(x => "." + x).join(",");
  const srcHtml = !src
    ? `<label class="bq-drop" ondragenter="this.classList.add('over')" ondragleave="this.classList.remove('over')" ondrop="this.classList.remove('over')">
         <input type="file" accept="${ext}" onchange="uploadCref(this)" aria-label="이전 계약서 파일 고르기">
         <b>이전 계약서가 없습니다 — 계약서 파일을 끌어다 놓거나 눌러서 붙입니다</b>
         <span class="bq-dim">hwpx · docx · 구형 hwp 는 한글에서 hwpx 로 저장 · PDF 는 고쳐 쓸 수 없어 원본 문서로</span></label>`
    : `<div class="bq-line bq-csrc">
         <span class="bq-file"><a href="${src.from === "quote" ? "api.php?contract_file=" + src.quote_id : "api.php?ref=" + src.ref}" title="내려받기">${esc(src.name)}</a>
           ${src.from === "ref" ? `<button type="button" aria-label="${esc(src.name)} 빼기" onclick="removeCref(${src.ref})">✕</button>` : ""}</span>
         <span class="bq-dim">${src.from === "quote" ? `직전 견적 ${esc(src.quote_no || "")} (${esc(src.period)}) 의 계약서를 가져왔습니다` : "이 견적에 붙인 이전 계약서"}</span>
         <span class="bq-spacer"></span>
         <label class="btn-mini" title="다른 계약서 파일(hwpx · docx)을 바탕으로 씁니다">다른 파일로 바꾸기<input type="file" accept="${ext}" hidden onchange="uploadCref(this)"></label>
       </div>`;
  return `<div class="bq-ai2">
    <div class="bq-ai-in">
      <div class="field"><span class="bq-lbl">이전 계약서</span>${srcHtml}</div>
      <dl class="bq-prev">
        <div><dt>이번 계약 기간</dt><dd>${q.period_from && q.period_to ? esc(q.period_from) + " ~ " + esc(q.period_to) : '<span class="bq-late">기간 없음 — 이전 화면에서 적고 저장</span>'}</dd></div>
        <div><dt>이번 계약 금액 (VAT 포함)</dt><dd>${q.total ? won(q.total) + "원" : '<span class="bq-late">금액 없음 — 이전 화면에서 적고 저장</span>'}</dd></div>
        <div><dt>고객사</dt><dd>${esc(q.customer || "—")}</dd></div>
      </dl>
      <div class="bq-grid3">
        <div class="field"><label for="bqCSign">계약 체결일</label><input type="date" id="bqCSign" value="${esc(APP.cdraft.sign || today())}" onchange="APP.cdraft.sign = this.value"></div>
        <div class="field bq-span2"><label for="bqCAiModel">AI 모델</label><select id="bqCAiModel" onchange="APP.cdraft.model = this.value">${aiModelOptions(APP.cdraft.model, APP.tpl.ai_model_renew)}</select></div>
      </div>
      <div class="field"><label for="bqCAsk">이번에 바꿀 내용 <span class="bq-dim">없으면 비움 · 기간 · 금액 · 날짜 · 연도만 이번 계약에 맞춥니다</span></label>
        <textarea id="bqCAsk" rows="3" oninput="APP.cdraft.ask = this.value" placeholder="예: 제5조 정기 점검을 월 1회에서 분기 1회로, 담당자를 홍길동 책임으로">${esc(APP.cdraft.ask)}</textarea></div>
      <div class="bq-line">
        <button type="button" class="btn-submit" id="bqCAiBtn" onclick="contractDraft()" ${src ? "" : "disabled"}>${q.has_contract_file ? "AI 로 계약서 다시 고쳐 쓰기" : "AI 로 계약서 고쳐 쓰기"}</button>
        ${stopBtn("bqCAiBtn")}
        <span class="bq-dim" id="bqCAiStatus" role="status">${src ? "보통 1~2분 걸립니다 · 원본 서식은 그대로 두고 글자만 바꿉니다" : "이전 계약서를 붙이면 누를 수 있습니다"}</span>
      </div>
    </div>
    <aside class="bq-ai-result" id="bqCAiResult" aria-live="polite"></aside>
  </div>`;
}

function renderContractAi() {
  const el = $("bqCAiResult");
  if (!el) return;
  const r = APP.contractAi && APP.open && APP.contractAi.id === APP.open.id ? APP.contractAi : null;
  if (!r) {
    el.innerHTML = `<b class="bq-ai-h">이렇게 만듭니다</b><ul class="bq-ai-facts"><li>AI 가 이전 계약서에서 기간 · 금액(숫자 · 한글) · 체결일 · 연도가 적힌 곳을 찾습니다.</li><li>이전 계약서를 복사해 그 글자만 바꾼 새 파일을 만듭니다. 조항과 서식은 그대로입니다.</li><li>먼저 검수 화면에서 고친 본문을 미리 봅니다. 수정 요청으로 다시 고치게 하거나, 「계약서 발행」을 눌러 파일을 만듭니다.</li></ul>`;
    return;
  }
  const row = e => `<li class="${e.hits ? "" : "miss"}"><span class="bq-dim">${esc(e.why || "")}${e.hits > 1 ? ` · ${e.hits}곳` : ""}${e.hits ? "" : " · 못 찾음"}</span><del>${esc(e.find)}</del><ins>${esc(e.replace)}</ins></li>`;
  const notes = (r.notes || []).map(n => `<li>${esc(n)}</li>`).join("");
  el.innerHTML = `<b class="bq-ai-h">${r.issued ? "계약서를 발행했습니다" : "초안이 검수를 기다립니다"}</b>
    ${r.issued ? "" : `<button type="button" class="btn-mini primary" onclick="openReview('contract')">검수 화면 열기</button>`}
    <ul class="bq-ai-facts">
      <li>${r.issued ? "바꾼 곳" : "바꿀 곳"} ${r.done}${r.miss ? ` · <b class="bq-late">못 찾은 곳 ${r.miss}${r.issued ? " — 내려받아 직접 고쳐 주세요" : ""}</b>` : ""}</li>
      <li class="bq-dim">${esc(r.model)} · ${r.seconds}초 · 토큰 ${won(r.usage.input)} / ${won(r.usage.output)}</li>
    </ul>
    <ul class="bq-cedits">${r.edits.map(row).join("")}</ul>
    ${r.summary || notes ? `<div class="bq-ai-notes"><b>내부 검토 메모</b> <span class="bq-dim">저장되지 않습니다</span>${r.summary ? `<p>${esc(r.summary)}</p>` : ""}${notes ? `<ul>${notes}</ul>` : ""}</div>` : ""}
    <p class="bq-dim">${r.issued ? "아래 「이번 계약서」에서 내려받아 확인하세요." : "파일은 검수 화면에서 「계약서 발행」을 눌러야 만들어집니다."}</p>`;
}

function contractBlock2(q) {
  if (!q.id) return dim("저장한 뒤에 씁니다.");
  const up = (APP.tpl.contract_up_ext || []).map(x => "." + x).join(",");
  return `<div class="bq-line">
      ${q.has_contract_file ? `<a class="btn-mini primary" href="api.php?contract_file=${q.id}">${esc(q.contract_name)}</a>` : dim("아직 만든 계약서가 없습니다.")}
      <label class="btn-mini" title="한글 · 워드에서 손본 계약서나 서명본을 올려 이 견적의 계약서로 둡니다. 내년에는 이 파일을 이전 계약서로 가져옵니다(hwpx · docx 일 때)">손본 계약서 올리기<input type="file" accept="${up}" hidden onchange="uploadContract(this)"></label>
      ${APP.tpl.contract_tpl ? `<button type="button" class="btn-mini" onclick="buildContract()" title="templates/contract.hwpx 양식의 {{…}} 를 채워 만듭니다">양식으로 만들기</button>` : ""}
      <span class="bq-spacer"></span>
      ${q.site_id ? (q.contract_id ? dim("SiteHub 계약 탭에 반영됨")
        : q.status === "won" ? '<button type="button" class="btn-mini primary" onclick="registerContract()" title="이 기간 · 금액으로 SiteHub 의 계약 탭에 새 계약을 넣습니다">SiteHub 계약 탭에 넣기</button>'
        : dim("수주로 바꾸면 SiteHub 계약 탭에 넣을 수 있습니다")) : ""}
    </div>
    <div class="bq-grid3">
      <div class="field"><label for="bqCState">계약서 진행</label><select id="bqCState" onchange="changeContractState(this.value)">${opt(BQ.contractStates, q.contract_state || "")}</select></div>
      <div class="field bq-span2"><label for="bqCUrl">계약서 링크</label><input type="text" id="bqCUrl" value="${esc(q.contract_url || "")}" placeholder="공유 드라이브 주소"></div>
    </div>`;
}

// 파일을 올리는 동작 — 폼에 고치던 값을 먼저 저장하고, 계약서 화면에 그대로 선다
async function contractFile(action, input, okMsg) {
  const f = input.files[0];
  if (!f) return;
  const fd = new FormData();
  fd.append("action", action); fd.append("id", APP.open.id); fd.append("file", f);
  try {
    await postJSON(formValues());
    const j = await api("", { method: "POST", body: fd });
    putQuote(j.quote);
    renderQuote(j.quote, j.events, j.prev, 3);
    showToast(okMsg);
  } catch (e) { showToast(e.message); input.value = ""; }
}
const uploadCref = input => contractFile("cref_upload", input, "이전 계약서를 붙였습니다");
const uploadContract = input => contractFile("contract_upload", input, "계약서를 올렸습니다");
async function removeCref(ref) {
  const id = APP.open.id;
  try {
    await postJSON(formValues());
    await postJSON({ action: "ref_delete", id, ref });
    const j = await api("?quote=" + id);
    if (!APP.open || APP.open.id !== id) return;
    putQuote(j.quote);
    renderQuote(j.quote, j.events, j.prev, 3);
  } catch (e) { showToast(e.message); }
}

// AI 는 고칠 곳만 찾아 온다 — 파일은 검수 화면에서 「발행」을 눌러야 만든다. revise: 검수 화면의 수정 요청(앞서 낸 편집 목록과 함께 보낸다)
async function contractDraft(revise) {
  const id = APP.open.id, btn = revise ? "bqRvAskBtn" : "bqCAiBtn", status = revise ? "bqRvStatus" : "bqCAiStatus";
  if (AI_JOBS[btn]) return;
  const here = () => APP.open && APP.open.id === id && $(btn);
  const job = startAi(btn, status, revise ? "수정 요청을 반영하는 중… (보통 1~2분)" : "이전 계약서를 읽고 고칠 곳을 찾는 중… (보통 1~2분)", here);
  let err = "";
  try {
    if (!revise) await postJSON(formValues());
    const prev = APP.contractAi && APP.contractAi.id === id ? APP.contractAi : null;
    const j = await postJSON({ action: "contract_draft", id, job: job.id, ask: APP.cdraft.ask, sign_date: APP.cdraft.sign || ($("bqCSign") ? $("bqCSign").value : ""),
                               model: APP.cdraft.model || ($("bqCAiModel") ? $("bqCAiModel").value : ""), revise: revise || "", prev_edits: revise && prev ? prev.edits : [] });
    if (!APP.open || APP.open.id !== id) return;
    APP.contractAi = Object.assign({ id, issued: false, asks: (prev && revise ? prev.asks : []).concat(revise ? [revise] : []) }, j.contract_ai, { seconds: j.contract_ai.seconds || job.secs() });
    renderContractAi();
    openReview("contract");
    showToast(revise ? "수정 요청을 반영했습니다. 다시 검수해 주세요" : "계약서 초안이 준비됐습니다. 검수하고 발행하세요");
  } catch (e) { err = e.message; showToast(err); }
  finally {
    job.end();
    if (err && here()) $(status).textContent = err;
  }
}

/* ── 검수: 발행 전에 문서 모양으로 미리 보고, 수정 요청(AI) 또는 발행 ── 견적서 · 계약서 공통. 작성 화면 위에 따로 덮는 층이라 적던 값은 그대로 남는다 ── */

const RV = { kind: "", preview: null, note: null };
function reviewLayer() {
  let el = $("bqReview");
  if (!el) {
    el = document.createElement("div");
    el.id = "bqReview"; el.className = "bq-review"; el.hidden = true;
    el.setAttribute("role", "dialog"); el.setAttribute("aria-modal", "true"); el.setAttribute("aria-labelledby", "bqRvTitle");
    document.body.appendChild(el);
  }
  return el;
}
function closeReview() {
  const el = $("bqReview");
  if (el) { el.hidden = true; el.innerHTML = ""; }
  RV.kind = "";
}
document.addEventListener("keydown", e => { if (e.key === "Escape" && $("bqReview") && !$("bqReview").hidden && !$("askOverlay").classList.contains("open")) { e.stopPropagation(); closeReview(); } }, true);

/** 견적서 검수 — 먼저 저장하고(미리보기는 저장된 값으로 만든다) 미리보기를 받아 연다 */
async function reviewQuote() {
  if (issueGap()) return;
  const step = APP.open.type === "renew" ? APP.rstep : APP.step;
  try {
    const j = await postJSON(formValues());
    putQuote(j.quote);
    history.replaceState(null, "", "?quote=" + j.quote.id);
    renderQuote(j.quote, j.events, j.prev, step);
    const p = await api("?preview=" + j.quote.id);
    RV.preview = p.preview; RV.note = null;
    openReview("quote");
  } catch (e) { showToast(e.message); }
}

const rvMoney = n => won(n);
function quotePaper(p) {
  const c = p.calc;
  const shown = p.blocks.filter(b => p.split || !b.hide), priced = shown.filter(b => b.amount != null);
  const title = b => p.split || b.amount == null ? b.title : b.title.replace(/^\d+\./, (priced.indexOf(b) + 1) + ".");   // 감춘 구분의 번호를 파일처럼 메운다
  const amountCell = b => b.amount == null ? '<td class="num"></td>'
    : p.split ? `<td class="num">${b.amount ? rvMoney(b.amount) : "-"}</td>`
    : b === priced[0] ? `<td class="num whole" rowspan="${priced.length}">${rvMoney(c.sub)}</td>` : "";
  const block = b => b.full
    ? `<tr><td colspan="2"><b>${esc(b.title)}</b>${b.lines.map(l => `<div class="l">${esc(l)}</div>`).join("")}</td></tr>`
    : `<tr><td><b>${esc(title(b))}</b>${b.lines.map(l => `<div class="l">${esc(l)}</div>`).join("")}</td>${amountCell(b)}</tr>`;
  const hidden = p.split ? [] : p.blocks.filter(b => b.hide);
  const sums = (cols) => {
    const line = (label, v, strong) => `<tr class="${strong ? "strong" : "sum"}"><td colspan="${cols}">${label}</td><td class="num">${rvMoney(v)}</td>${cols > 1 ? '<td colspan="2"></td>' : ""}</tr>`;
    return line("소 계 (공급가)", c.sub) + (c.disc ? line(`할인 (${p.discount}%)`, c.disc) : "") + (c.rnd ? line("단수조정", c.rnd) : "")
      + line("합 계 (공급가)", c.supply, true) + line("부가세 (10%)", c.vat) + line("총 계 (VAT 포함)", c.total, true);
  };
  const detail = p.detail.map(g => {
    let sum = 0, days = 0;
    const rows = g.rows.map((r, i) => {
      const amt = Math.round(r.qty * r.price); sum += r.qty * r.price; days += Number(r.days) || 0;
      return `<tr>${i === 0 ? `<td rowspan="${g.rows.length}" class="g">${esc(g.group)}</td>` : ""}<td>${esc(r.name)}</td><td class="c">${esc(r.unit)}</td><td class="c">${esc(String(r.qty))}</td><td class="num">${rvMoney(r.price)}</td><td class="num">${amt ? rvMoney(amt) : ""}</td><td class="c">${r.days == null ? "" : esc(String(r.days))}</td><td>${esc(r.note)}</td></tr>`;
    }).join("");
    return rows + `<tr class="sub"><td></td><td class="c">소 계</td><td></td><td></td><td></td><td class="num">${rvMoney(Math.round(sum))}</td><td class="c">${days || ""}</td><td></td></tr>`;
  }).join("");
  return `<article class="bq-paper" aria-label="견적서">
      <span class="bq-paper-tag">견적서 시트</span>
      <h3>견 적 서</h3>
      <dl class="bq-paper-meta">
        <div><dt>견적번호</dt><dd>${p.quote_no ? "NO. " + esc(p.quote_no) : '<span class="bq-dim">발행할 때 매깁니다</span>'}</dd></div>
        <div><dt>견적일</dt><dd>${esc(p.date)}</dd></div>
        <div><dt>수신</dt><dd><b>${esc(p.customer)}</b> 귀중</dd></div>
        <div><dt>담당</dt><dd>${esc(p.manager)}</dd></div>
        <div class="wide"><dt>건명</dt><dd>${esc(p.subject)}</dd></div>
        <div class="wide total"><dt>합계 금액</dt><dd><b>${rvMoney(c.total)}원</b> <span class="bq-dim">VAT 포함</span></dd></div>
      </dl>
      <table class="bq-paper-tbl"><thead><tr><th>내 용</th><th>금 액</th></tr></thead>
        <tbody>${shown.map(block).join("")}</tbody>
        <tfoot>${sums(1)}</tfoot></table>
      ${hidden.length ? `<p class="bq-paper-note">※ ${hidden.map(b => esc(b.title)).join(" · ")} 구분은 견적서 시트에서 감추고 금액만 합계에 들어갑니다(견적상세내역에는 나옵니다).</p>` : ""}
      ${p.excluded.length ? `<div class="bq-paper-ex"><b>별도 비용 (본 견적 미포함)</b><ul>${p.excluded.map(x => `<li>${esc(x)}</li>`).join("")}</ul></div>` : ""}
    </article>
    <article class="bq-paper" aria-label="견적상세내역">
      <span class="bq-paper-tag">견적상세내역 시트</span>
      <h3 class="left">견적 상세내역 (산출 근거)</h3>
      <p class="bq-paper-sub">${esc(p.subject)} | ${p.quote_no ? "NO. " + esc(p.quote_no) : "견적번호 미정"} | ${esc(p.date)}</p>
      <div class="bq-paper-scroll"><table class="bq-paper-tbl detail"><thead><tr><th>구분</th><th>세부 항목</th><th>단위</th><th>수량</th><th>단가</th><th>금액</th><th>소요일수</th><th>비고</th></tr></thead>
        <tbody>${detail}</tbody><tfoot>${sums(5)}</tfoot></table></div>
      ${p.basis.length ? `<div class="bq-paper-ex"><b>※ 산출 기준</b><ul>${p.basis.map(x => `<li>${esc(x)}</li>`).join("")}</ul></div>` : ""}
    </article>`;
}

function contractPaper(r) {
  const mark = l => esc(l).replace(/\uE000(\d+)\uE002/g, (m, k) => { const e = r.edits[Number(k)]; return e ? `<del>${esc(e.find)}</del><ins>${esc(e.replace)}</ins>` : ""; });
  return `<article class="bq-paper contract" aria-label="계약서 본문">
      <span class="bq-paper-tag">${esc(r.src_name || "이전 계약서")} → 이번 계약서</span>
      ${r.lines.map(l => `<p class="${l.includes("\uE000") ? "chg" : ""}">${mark(l)}</p>`).join("")}
    </article>`;
}

function openReview(kind) {
  const q = APP.open, el = reviewLayer();
  RV.kind = kind;
  const isQ = kind === "quote", p = RV.preview, r = APP.contractAi;
  const note = RV.note;
  let side;
  if (isQ) {
    side = `<h4>발행하면</h4>
      <ul class="bq-ai-facts"><li>파일: ${esc(p.file_name)}${p.quote_no ? "" : ' <span class="bq-dim">(가운데 순번은 발행할 때)</span>'}</li>
        <li>시트: 견적서 · 견적상세내역${p.cost_public ? " · 원가산출_공공" : ""}</li>
        <li>총계 <b>${rvMoney(p.calc.total)}원</b> (VAT 포함)</li>
        ${p.reissue ? '<li class="bq-late">이미 발행한 파일이 있습니다 — 발행하면 그 파일을 바꿉니다</li>' : ""}</ul>
      <div class="field"><label class="bq-check"><input type="checkbox" id="bqRvSplit" onchange="reviewSplit(this)"${p.split ? " checked" : ""}> 구분별 소계를 각각 표시</label>
        <span class="bq-dim">끄면 금액을 합쳐서 한 번만 보여 줍니다. 총계는 같습니다.${p.blocks.some(b => b.hide) ? ` 켜면 견적서에서 감추던 「${p.blocks.filter(b => b.hide).map(b => esc(b.title)).join(" · ")}」도 금액과 함께 나옵니다.` : ""}</span></div>
      ${note ? `<div class="bq-ai-notes"><b>AI 가 고친 내용</b> <span class="bq-dim">${esc(note.model)} · ${note.seconds}초</span>
          <p>총계 ${rvMoney(note.before_total)}원 → <b>${rvMoney(note.after_total)}원</b></p>${note.summary ? `<p>${esc(note.summary)}</p>` : ""}
          ${(note.notes || []).length ? `<ul>${note.notes.map(n => `<li>${esc(n)}</li>`).join("")}</ul>` : ""}
          <button type="button" class="btn-mini" onclick="reviewUndo()">고치기 전으로 되돌리기</button></div>` : ""}`;
  } else {
    const row = (e, i) => `<li class="${e.hits ? "" : "miss"}"><span class="bq-dim">${esc(e.why || "")}${e.hits > 1 ? ` · ${e.hits}곳` : ""}${e.hits ? "" : " · 못 찾음"}</span><del>${esc(e.find)}</del><ins>${esc(e.replace)}</ins></li>`;
    side = `<h4>바꾸는 곳 ${r.done}${r.miss ? ` · <span class="bq-late">못 찾은 곳 ${r.miss}</span>` : ""}</h4>
      ${r.miss ? '<p class="bq-late">못 찾은 곳은 파일에 반영되지 않습니다. 수정 요청으로 다시 찾게 하거나, 발행한 뒤 내려받아 직접 고쳐 주세요.</p>' : ""}
      <ul class="bq-cedits">${r.edits.map(row).join("")}</ul>
      ${r.summary || (r.notes || []).length ? `<div class="bq-ai-notes"><b>내부 검토 메모</b>${r.summary ? `<p>${esc(r.summary)}</p>` : ""}${(r.notes || []).length ? `<ul>${r.notes.map(n => `<li>${esc(n)}</li>`).join("")}</ul>` : ""}</div>` : ""}
      ${q.has_contract_file ? `<p class="bq-late">이미 만든 계약서(${esc(q.contract_name)})가 있습니다 — 발행하면 그 파일을 바꿉니다.</p>` : ""}`;
  }
  el.innerHTML = `<div class="bq-rv-head"><div><span class="k">${isQ ? "견적서" : "계약서"} 검수 · 발행 전 미리보기</span>
        <h2 id="bqRvTitle">${esc((q.site_name || q.customer || "") + (q.subject ? " — " + q.subject : ""))}</h2></div>
      <button type="button" class="btn-mini ghost" aria-label="검수 닫기" onclick="closeReview()">✕</button></div>
    <div class="bq-rv-body">
      <div class="bq-rv-doc">${isQ ? quotePaper(p) : contractPaper(r)}
        <p class="bq-dim bq-rv-fine">화면 미리보기는 내용 확인용입니다. 글꼴 · 줄바꿈 · 쪽 나눔은 실제 ${isQ ? "xlsx" : "한글 · 워드"} 파일과 다를 수 있습니다${isQ ? "" : " · 표와 서식은 원본 그대로 남습니다"}.</p></div>
      <aside class="bq-rv-side">${side}
        <div class="field"><label for="bqRvAsk">수정 요청 <span class="bq-dim">AI 가 ${isQ ? "품목 · 금액 · 조건" : "바꿀 곳"}을 다시 고칩니다</span></label>
          <textarea id="bqRvAsk" rows="4" placeholder="${isQ ? "예: 총액(VAT 포함)을 4,224,000원으로 맞추고 품목별 금액도 같은 비율로 조정" : "예: 계약 기간 종료일은 2027년 12월 31일로, 제5조 점검 주기는 그대로"}"></textarea></div>
        <div class="field"><label for="bqRvModel">AI 모델</label><select id="bqRvModel">${isQ ? aiModelOptions((q.data && q.data.ai || {}).model, q.type === "renew" ? APP.tpl.ai_model_renew : "") : aiModelOptions(APP.cdraft.model, APP.tpl.ai_model_renew)}</select></div>
        <span class="bq-dim" id="bqRvStatus" role="status">보통 1~2분 걸립니다${isQ ? " · 고친 내용은 저장됩니다(되돌릴 수 있음)" : ""}</span>
      </aside>
    </div>
    <div class="bq-rv-foot">
      <button type="button" class="btn-ghost" onclick="closeReview()">작성 화면으로</button>
      <span class="bq-spacer"></span>
      ${stopBtn("bqRvAskBtn")}
      <button type="button" class="btn-ghost" id="bqRvAskBtn" onclick="reviewAsk()">수정 요청</button>
      <button type="button" class="btn-submit" id="bqRvIssue" onclick="reviewIssue()">${isQ ? (p.reissue ? "다시 발행" : "발행") : (q.has_contract_file ? "계약서 다시 발행" : "계약서 발행")}</button>
    </div>`;
  el.hidden = false;
  el.querySelector(".bq-rv-body").scrollTop = 0;
  $("bqRvIssue").focus();
}

/** 견적서 시트의 소계를 구분마다 각각 / 합쳐서 — 견적에 저장하고, 적던 수정 요청이 남게 문서만 다시 그린다 */
async function reviewSplit(box) {
  const q = APP.open, issue = $("bqRvIssue"), ask = $("bqRvAskBtn"), on = box.checked;
  box.disabled = issue.disabled = ask.disabled = true;   // 저장이 끝나기 전에 발행하면 앞의 방식으로 나간다
  try {
    const j = await postJSON(Object.assign(formValues(), { split_amount: on ? 1 : 0 }));
    putQuote(j.quote);
    if (!APP.open || APP.open.id !== q.id) return;
    APP.open.data = j.quote.data;
    RV.preview.split = on;
    const doc = $("bqReview").querySelector(".bq-rv-doc");
    doc.querySelectorAll("article").forEach(a => a.remove());
    doc.insertAdjacentHTML("afterbegin", quotePaper(RV.preview));
  } catch (e) { box.checked = !on; showToast(e.message); }
  finally { box.disabled = issue.disabled = ask.disabled = false; }
}

/** 수정 요청 — 적은 내용을 AI 에게 보내고, 고친 결과로 미리보기를 다시 그린다 */
async function reviewAsk() {
  const ask = $("bqRvAsk").value.trim();
  if (!ask) { showToast("고칠 내용을 적어 주세요."); return $("bqRvAsk").focus(); }
  if (RV.kind === "contract") { APP.cdraft.model = $("bqRvModel").value; return contractDraft(ask); }
  const id = APP.open.id;
  if (AI_JOBS.bqRvAskBtn) return;
  const here = () => APP.open && APP.open.id === id && $("bqRvAskBtn");
  const job = startAi("bqRvAskBtn", "bqRvStatus", "수정 요청을 반영하는 중… (보통 1~2분)", here);
  $("bqRvIssue").disabled = $("bqRvSplit").disabled = true;
  let err = "";
  try {
    const j = await postJSON({ action: "quote_revise", id, ask, model: $("bqRvModel").value, job: job.id });
    if (!APP.open || APP.open.id !== id) return;
    putQuote(j.quote);
    renderQuote(j.quote, j.events, j.prev, j.quote.type === "renew" ? APP.rstep : APP.step);
    RV.preview = j.preview;
    RV.note = Object.assign({ seconds: job.secs() }, j.revise);
    openReview("quote");
    showToast("수정 요청을 반영했습니다. 다시 검수해 주세요");
  } catch (e) { err = e.message; showToast(err); }
  finally {
    job.end();
    if ($("bqRvIssue")) $("bqRvIssue").disabled = false;
    if ($("bqRvSplit")) $("bqRvSplit").disabled = false;
    if (err && here()) $("bqRvStatus").textContent = err;
  }
}

/** AI 가 고치기 전 품목 · 조건으로 되돌린다 */
async function reviewUndo() {
  const b = RV.note && RV.note.before;
  if (!b) return;
  try {
    const j = await postJSON(Object.assign(formValues(), { items: b.items || [], discount: b.discount || 0, rounding: b.rounding || 0,
      remarks: b.remarks || "", schedule: b.schedule || "", excluded: b.excluded || "", basis: b.basis || "" }));
    putQuote(j.quote);
    renderQuote(j.quote, j.events, j.prev, j.quote.type === "renew" ? APP.rstep : APP.step);
    RV.preview = (await api("?preview=" + j.quote.id)).preview; RV.note = null;
    openReview("quote");
    showToast("고치기 전으로 되돌렸습니다");
  } catch (e) { showToast(e.message); }
}

async function reviewIssue() {
  const id = APP.open.id, btn = $("bqRvIssue");
  btn.disabled = true;
  try {
    if (RV.kind === "quote") {
      const j = await postJSON({ action: "build", id });
      closeReview();
      putQuote(j.quote);
      renderQuote(j.quote, j.events, j.prev, j.quote.type === "renew" ? APP.rstep : APP.step);
      showToast(`견적서 ${j.built.quote_no} 를 발행했습니다 · ${won(j.built.total)}원${j.built.archived ? " · 공용 드라이브에도 보관" : ""}`);
    } else {
      const r = APP.contractAi;
      const j = await postJSON({ action: "contract_issue", id, edits: r.edits.map(e => ({ find: e.find, replace: e.replace, why: e.why })) });
      APP.contractAi = Object.assign({}, r, { issued: true, edits: j.made.edits, done: j.made.done, miss: j.made.miss });
      closeReview();
      putQuote(j.quote);
      renderQuote(j.quote, j.events, j.prev, 3);
      showToast(`계약서를 발행했습니다 · 바꾼 곳 ${j.made.done}${j.made.miss ? " · 못 찾은 곳 " + j.made.miss : ""}`);
    }
  } catch (e) { showToast(e.message); if ($("bqRvIssue")) $("bqRvIssue").disabled = false; }
}

/* ── 유지보수 견적: 이전 견적서 → 품목 · 조건 (파일은 서버에 남고, 초안은 폼에만 채운다) ── */

const sizeText = n => n >= 1048576 ? (n / 1048576).toFixed(1).replace(/\.0$/, "") + "MB" : Math.ceil(n / 1024) + "KB";
function refBlock(d) {
  return `<div class="bq-ai2">
    <div class="bq-ai-in">
      <div class="field">
        <div class="bq-files" id="bqRefList"></div>
        <label class="bq-drop" id="bqRefDrop" ondragenter="this.classList.add('over')" ondragleave="this.classList.remove('over')" ondrop="this.classList.remove('over')">
          <input type="file" id="bqRefFiles" multiple accept="${(APP.tpl.ref_ext || []).map(x => "." + x).join(",")}" onchange="addRefs([...this.files]); this.value = ''" aria-label="이전 견적서 파일 고르기">
          <b>이전 견적서를 끌어다 놓거나 눌러서 고릅니다</b>
          <span class="bq-dim">xlsx · pdf · docx · hwpx · 이미지 · 파일당 ${sizeText(APP.tpl.ref_bytes || 0)} · ${APP.tpl.ref_max}개까지 · 구형 xls · hwp 는 xlsx · hwpx 나 PDF 로</span>
        </label></div>
      ${area("bqRefAsk", '이번에 바꿀 내용 <span class="bq-dim">없으면 비움 · 이전 견적서의 금액과 구성을 그대로 이어 갑니다</span>', (d.ai || {}).scope, 'rows="2" placeholder="예: 월 단가 5% 인상, 보안 점검 연 2회 추가"')}
      <div class="field"><label for="bqAiModel">AI 모델</label><select id="bqAiModel">${aiModelOptions((d.ai || {}).model, APP.tpl.ai_model_renew)}</select></div>
      <div class="bq-line">
        <button type="button" class="btn-submit" id="bqRefBtn" onclick="refDraft()">이전 견적서로 내용 채우기</button>
        ${stopBtn("bqRefBtn")}
        <span class="bq-dim" id="bqRefStatus" role="status"></span>
      </div>
    </div>
    <aside class="bq-ai-result" id="bqRefResult" aria-live="polite"></aside>
  </div>`;
}
function renderRefs() {
  const el = $("bqRefList");
  if (!el) return;
  const refs = APP.open.refs || [];
  el.innerHTML = refs.map(f => `<span class="bq-file"><a href="api.php?ref=${f.id}" title="내려받기">${esc(f.name)}</a> <span class="bq-dim">${sizeText(f.size)}</span>
    <button type="button" aria-label="${esc(f.name)} 빼기" onclick="removeRef(${f.id})">✕</button></span>`).join("");
  el.hidden = !refs.length;
  if (AI_JOBS.bqRefBtn) return;
  $("bqRefBtn").disabled = !refs.length;
  $("bqRefStatus").textContent = refs.length ? "보통 1~2분 걸립니다" : "이전 견적서를 붙이면 누를 수 있습니다";
}
function renderRefResult() {
  const el = $("bqRefResult");
  if (!el) return;
  const r = APP.aiResult, ai = (APP.open.data && APP.open.data.ai) || {};
  if (!r) {
    el.innerHTML = ai.at
      ? `<b class="bq-ai-h">지난 초안</b><ul class="bq-ai-facts"><li>${esc(ai.at.slice(0, 16))}</li><li class="bq-dim">${esc(ai.model || "")}</li></ul><p class="bq-dim">다시 누르면 지금 적힌 품목 · 조건을 새 초안으로 바꿉니다.</p>`
      : `<b class="bq-ai-h">이렇게 채웁니다</b><ul class="bq-ai-facts"><li>품목 · 수량 · 단가는 이전 견적서 그대로 옮깁니다.</li><li>연도와 계약 기간은 이번 견적에 적힌 기간으로 고칩니다.</li><li>특기사항 · 별도 비용 · 산출 기준도 옮깁니다.</li><li>결과는 폼에만 들어갑니다. 저장과 발행은 검토한 사람이 합니다.</li></ul>`;
    return;
  }
  const gap = r.prevTotal ? r.calc.total - r.prevTotal : 0;
  const notes = (r.notes || []).map(n => `<li>${esc(n)}</li>`).join("");
  el.innerHTML = `<b class="bq-ai-h">이전 견적서로 채웠습니다</b>
    <ul class="bq-ai-facts">
      <li>품목 ${r.items}줄 · 총계 ${won(r.calc.total)}원</li>
      <li>${!r.prevTotal ? "이전 견적서의 총계를 읽지 못했습니다. 금액을 직접 견줘 보세요." : gap ? `<b class="bq-late">이전 견적서 총계 ${won(r.prevTotal)}원과 ${won(Math.abs(gap))}원 ${gap > 0 ? "많음" : "적음"}</b>` : `이전 견적서 총계 ${won(r.prevTotal)}원과 같음`}</li>
      <li class="bq-dim">${esc(r.model)} · ${r.seconds}초 · 토큰 ${won(r.usage.input)} / ${won(r.usage.output)}</li>
    </ul>
    ${r.summary || notes ? `<div class="bq-ai-notes"><b>내부 검토 메모</b> <span class="bq-dim">저장되지 않습니다</span>${r.summary ? `<p>${esc(r.summary)}</p>` : ""}${notes ? `<ul>${notes}</ul>` : ""}</div>` : ""}
    <p class="bq-dim">다음 화면에서 품목 · 조건을 검토하고 저장 · 발행하세요.</p>`;
}
const refOpen = id => APP.open && APP.open.id === id && $("bqRefList");   // 기다리는 동안 다른 견적을 열었으면 그 화면을 건드리지 않는다
async function addRefs(list) {
  const id = APP.open.id;
  for (const f of list) {
    const ext = (f.name.split(".").pop() || "").toLowerCase();
    if (!(APP.tpl.ref_ext || []).includes(ext)) { showToast(`${f.name} — 읽을 수 없는 형식입니다. 구형 xls · hwp 는 xlsx · hwpx 나 PDF 로 저장해 주세요.`); continue; }
    if (f.size > APP.tpl.ref_bytes) { showToast(`${f.name} — 이 서버는 파일 하나에 ${sizeText(APP.tpl.ref_bytes)} 까지 받습니다.`); continue; }
    const fd = new FormData();
    fd.append("action", "ref_upload"); fd.append("id", id); fd.append("file", f);
    try {
      const j = await api("", { method: "POST", body: fd });
      if (!refOpen(id)) continue;
      APP.open.refs = j.refs;
      renderRefs();
    } catch (e) { showToast(`${f.name} — ${e.message}`); }
  }
}
async function removeRef(ref) {
  const id = APP.open.id;
  try {
    const j = await postJSON({ action: "ref_delete", id, ref });
    if (!refOpen(id)) return;
    APP.open.refs = j.refs;
    renderRefs();
  } catch (e) { showToast(e.message); }
}
async function refDraft() {
  if (AI_JOBS.bqRefBtn) return;
  const id = APP.open.id, ask = $("bqRefAsk").value;
  if (!$("bqFrom").value || !$("bqTo").value) { showToast("이번 견적의 계약 기간을 먼저 적어 주세요."); goRStep(2); return $("bqFrom").focus(); }
  if (readItems().length && !await askConfirm("내용 바꾸기", "지금 적혀 있는 품목 · 특기사항 · 별도 비용 · 산출 기준을 이전 견적서로 만든 초안으로 바꿉니다. 계속할까요?", "바꾸기")) return;
  const job = startAi("bqRefBtn", "bqRefStatus", "이전 견적서를 읽는 중… (보통 1~2분)", () => refOpen(id));
  let err = "";
  try {
    const j = await postJSON({ action: "renew_draft", id, job: job.id, ask, model: $("bqAiModel").value, customer: $("bqCustomer").value, subject: $("bqSubject").value,
                               period_from: $("bqFrom").value, period_to: $("bqTo").value, manager: $("bqManager").value });
    if (!refOpen(id)) return;
    fillDraft(j.draft);
    APP.open.data = Object.assign({}, APP.open.data, { ai: { at: new Date().toLocaleString("sv-SE"), model: j.model, scope: ask } });
    APP.aiResult = { items: j.draft.items.length, calc: j.calc, prevTotal: j.prev_total, summary: j.summary, notes: j.notes, model: j.model, seconds: j.seconds || job.secs(), usage: j.usage };
    sumItems();
    renderRefResult();
    goRStep(2);   // 채운 품목 · 조건은 다음 화면에서 검토한다
    showToast("이전 견적서로 내용을 채웠습니다. 검토하고 저장하세요");
  } catch (e) { err = e.message; showToast(err); }
  finally {
    job.end();
    if ($("bqRefList")) renderRefs();
    if (err && refOpen(id)) $("bqRefStatus").textContent = err;
  }
}

/* ── 유지보수 견적: 사이트 고르기 ── */

async function openRenewPicker(onlyNew) {
  try {
    const j = await api("?renew_sites=1");
    APP.renewSites = j.sites;
    APP.renewOnlyNew = !!onlyNew;
    openSheet(`
      <div class="sheet-head"><div><span class="k">유지보수 견적</span><h2>어느 사이트의 다음 계약 견적을 만들까요</h2></div>
        <button type="button" class="btn-mini ghost" aria-label="닫기" onclick="closeSheet()">✕</button></div>
      <div class="sheet-body">
        <p class="bq-dim">SiteHub 에 등록된 사이트를 계약 종료일이 가까운 순으로 보여 줍니다. 종료 30일 안은 빨간 글씨입니다.</p>
        <div class="bq-line">
          <div class="search bq-grow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>
            <input type="text" id="renewQ" placeholder="사이트 · 고객사 이름" aria-label="사이트 검색" oninput="renderRenewSites()">
            <button type="button" class="sh-qclear" data-clear title="검색어 지우기" aria-label="검색어 지우기">×</button></div>
          <div class="bq-chips" id="renewChips"></div>
        </div>
        <div class="bq-table-wrap"><table class="bq-table">
          <thead><tr><th>사이트</th><th>현 계약 기간</th><th>종료까지</th><th class="num">연간 금액</th><th>견적</th></tr></thead>
          <tbody id="renewList"></tbody></table></div>
        <div class="bq-howto"><b>고르면 이렇게 초안을 만듭니다</b>
          <ul><li>기간은 마지막 계약 다음 날부터 1년입니다.</li>
            <li>금액은 직전 계약의 연간 금액을 공급가로 옮깁니다 (VAT 포함 계약이면 ÷ 1.1).</li>
            <li>12로 나누어떨어지면 ‘12개월 × 월 단가’, 아니면 ‘1식’ 한 줄로 넣습니다.</li>
            <li>고객 담당자는 SiteHub 담당자 탭의 첫 사람으로 채웁니다.</li></ul></div>
      </div>`, "bq-wide bq-picker");
    renderRenewSites();
    $("renewQ").focus();
  } catch (e) { showToast(e.message); }
}

/** 그 사이트의 다음 기간 견적 — 지금 계약이 끝난 뒤를 덮는, 종결되지 않은 것 */
const renewQuoteOf = s => APP.quotes.find(x => x.type === "renew" && x.site_id === s.id && x.status !== "lost" && (!s.end || (x.period_to || "") > s.end));
function setRenewOnly(v) { APP.renewOnlyNew = v; renderRenewSites(); }

function renderRenewSites() {
  const q = $("renewQ").value.trim().toLowerCase();
  const all = APP.renewSites.filter(s => !q || (s.name + " " + (s.customer || "")).toLowerCase().includes(q));
  const fresh = all.filter(s => !renewQuoteOf(s));
  $("renewChips").innerHTML = `<button type="button" class="${APP.renewOnlyNew ? "" : "on"}" aria-pressed="${!APP.renewOnlyNew}" onclick="setRenewOnly(false)">전체<b>${all.length}</b></button>
    <button type="button" class="${APP.renewOnlyNew ? "on" : ""}" aria-pressed="${APP.renewOnlyNew}" onclick="setRenewOnly(true)">견적 없는 곳만<b>${fresh.length}</b></button>`;
  const rows = APP.renewOnlyNew ? fresh : all;
  $("renewList").innerHTML = rows.map(s => {
    const x = renewQuoteOf(s);
    const act = x ? `<button type="button" class="bq-tag s-${esc(x.status)} bq-tagbtn" onclick="openQuote(${x.id})">${esc(BQ.statuses[x.status])} · 열기</button>`
                  : `<button type="button" class="btn-mini primary" onclick="createRenew(${s.id})">견적 만들기</button>`;
    return `<tr>
      <th scope="row"><b>${esc(s.name)}</b>${s.customer && s.customer !== s.name ? `<div class="bq-sub">${esc(s.customer)}</div>` : ""}</th>
      <td class="bq-date">${s.end ? esc(s.start || "?") + " ~ " + esc(s.end) : dim("계약 종료일 없음")}</td>
      <td class="bq-date">${s.dday == null ? dim("—") : ddayHtml(s.dday)}</td>
      <td class="num">${s.amount ? won(s.amount) + (s.vat_included ? "" : " " + dim("VAT 별도")) : dim("—")}</td>
      <td>${act}</td>
    </tr>`;
  }).join("") || `<tr><td colspan="5" class="bq-empty">해당하는 사이트가 없습니다.</td></tr>`;
}

async function createRenew(siteId) {
  const s = APP.renewSites.find(x => x.id === siteId);
  if (s.quoted && !await askConfirm("이미 견적이 있습니다", `${s.name} 의 다음 기간 견적이 이미 있습니다. 하나 더 만들까요?`, "만들기")) return;
  try {
    const j = await postJSON({ action: "renew_create", site_id: siteId });
    putQuote(j.quote);
    history.replaceState(null, "", "?quote=" + j.quote.id);
    renderQuote(j.quote, j.events, j.prev);
    showToast("직전 계약으로 견적 초안을 만들었습니다");
  } catch (e) { showToast(e.message); }
}

/* ── 시작 ── */

APP.filter.tab = store.get("bq_tab") === "renew" ? "renew" : "new";
$("q").addEventListener("input", e => { APP.filter.q = e.target.value; renderList(); });
loadAll().then(() => {
  const id = Number(new URLSearchParams(location.search).get("quote"));
  if (id) openQuote(id);
}).catch(e => showToast(e.message));
