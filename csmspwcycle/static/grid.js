const HIDE_NONE_KEY = "csmspwcycle.hideNone";

// "대상 없음 제외" — 기본은 켬. 끈 적이 있을 때만 꺼진 채로 연다
function hideNone() {
  try { return localStorage.getItem(HIDE_NONE_KEY) !== "0"; } catch (e) { return true; }
}
function setHideNone(on) {
  try { localStorage.setItem(HIDE_NONE_KEY, on ? "1" : "0"); } catch (e) { }
  renderStatusFilter();
  renderGrid();
}

/* ---------- 머리: 작업기·자동 상태 ---------- */
function renderHeader() {
  const s = APP.settings;
  if (!s) return;
  const w = document.getElementById("workerPill");
  w.className = "state-pill " + (s.worker.alive ? "ok" : "bad");
  w.textContent = s.worker.alive ? "작업기 정상" : "작업기 응답 없음";
  w.title = s.worker.seen_at
    ? `마지막 접속 ${s.worker.seen_at}${s.worker.host ? " · " + s.worker.host : ""}`
    : "사무실의 envlog 중계(office_relay)가 떠 있어야 하고, csmspwcycle/worker/.env 가 있어야 합니다";
  const a = document.getElementById("autoPill");
  a.className = "state-pill " + (s.enabled ? "on" : "off");
  a.textContent = s.enabled ? `자동 ${s.interval_months}개월 · 다음 ${s.next_run_at.slice(0, 10)}` : "자동 꺼짐";
}

/* ---------- 탭 = 회차 ---------- */
// 지금 탭 줄에 보일 회차 — 보관함을 열었으면 보관한 회차만, 아니면 보관하지 않은 회차만
const tabRuns = () => APP.runs.filter((r) => !!r.archived_at === APP.archive);

function renderTabs() {
  const tabs = document.getElementById("tabs");
  const list = tabRuns();
  const archived = APP.runs.filter((r) => r.archived_at).length;
  let html = list.map((r) => {
    const cls = ["tab", r.id === APP.runId ? "on" : "", r.kind === "check" ? "check" : "", r.active ? "busy" : ""].join(" ");
    return `<button type="button" class="${cls}" onclick="selectRun(${r.id})" title="${esc(KIND_LABEL[r.kind])} · ${esc(ENV_LABEL[r.env])}">
      ${esc(r.title)}<span class="n">${r.done}/${r.target}</span></button>`;
  }).join("");
  if (APP.archive) html += `<button type="button" class="tab box on-box" onclick="toggleArchive()" title="보관하지 않은 회차로 돌아갑니다">← 회차 목록</button>`;
  else if (archived) html += `<button type="button" class="tab box" onclick="toggleArchive()" title="보관한 회차를 봅니다">보관함<span class="n">${archived}</span></button>`;
  tabs.innerHTML = html;
  const empty = document.getElementById("emptyAll");
  empty.style.display = list.length ? "none" : "block";
  empty.querySelector(".big").textContent = APP.runs.length ? "보이는 회차가 없어요" : "아직 실행한 회차가 없어요";
  document.getElementById("sheetArea").style.display = list.length ? "block" : "none";
}

// 보관함 ↔ 회차 목록
async function toggleArchive() {
  APP.archive = !APP.archive;
  APP.runId = null;
  APP.run = null;
  const first = tabRuns()[0];
  if (first) await selectRun(first.id);
  else renderTabs();
}

async function selectRun(id, keepFilter) {
  APP.runId = id;
  if (!keepFilter) {
    APP.status = null;
    document.getElementById("q").value = "";
  }
  renderTabs();
  try {
    APP.run = await api("/runs/" + id);
  } catch (e) {
    if (e.message !== "unauthenticated") showToast(e.message);
    return;
  }
  const i = APP.runs.findIndex((r) => r.id === id);
  if (i >= 0) APP.runs[i] = Object.assign({}, APP.runs[i], { counts: APP.run.counts, done: APP.run.done, target: APP.run.target, active: APP.run.active });
  renderTabs();
  renderRunInfo();
  renderStatusFilter();
  renderGrid();
}

/* ---------- 회차 머리 ---------- */
function renderRunInfo() {
  const r = APP.run;
  const c = r.counts;
  const parts = [
    `<b>${esc(KIND_LABEL[r.kind])}</b>`, esc(ENV_LABEL[r.env]), `${esc(r.created_by)} · ${esc(r.created_at.slice(0, 16))}`,
    r.finished_at ? `끝 ${esc(r.finished_at.slice(0, 16))}` : (r.active ? "진행 중" : ""),
  ].filter(Boolean);
  let note = "";
  if (r.kind === "check") note = `<div class="check-note">사전 점검 회차입니다. 로그인해서 화면만 확인했고 사이트와 EnvHub 는 바꾸지 않았습니다.</div>`;
  // 대기에서 안 넘어가는 가장 흔한 까닭 — 일감을 가져갈 작업기가 없다
  if (r.active && APP.settings && !APP.settings.worker.alive) {
    const seen = APP.settings.worker.seen_at ? `마지막 접속 ${esc(APP.settings.worker.seen_at.slice(0, 16))}` : "아직 한 번도 접속하지 않았습니다";
    note += `<div class="worker-down">작업기가 응답하지 않아 대기 중입니다 (${seen}). 사무실 중계 PC 에 <b>csmspwcycle/worker/.env</b> 를 만들고 envlog 중계(office_relay)를 다시 띄우면 시작합니다.</div>`;
  }
  if (r.archived_at) note += `<div class="archive-note">보관한 회차입니다 · ${esc(r.archived_by)} · ${esc(r.archived_at.slice(0, 16))}</div>`;
  document.getElementById("runDesc").innerHTML = parts.join(" · ") + note;

  const act = [];
  if (c.fail) act.push(`<button type="button" class="btn-mini" onclick="retryAll()">↻ ${r.kind === "check" ? "변경 불가" : "실패"} ${c.fail}곳 다시 시도</button>`);
  if (c.wait) act.push(`<button type="button" class="btn-mini danger" onclick="cancelWaiting()">대기 ${c.wait}곳 취소</button>`);
  if (r.kind === "check" && c.ok && !r.active) act.push(`<button type="button" class="btn-mini primary" onclick="applyFromCheck()">▶ 변경 가능한 ${c.ok}곳 실제 변경</button>`);
  // 끝난 회차만 보관·삭제한다
  if (!r.active) {
    act.push(r.archived_at
      ? `<button type="button" class="btn-mini" onclick="archiveRun(false)">보관 해제</button>`
      : `<button type="button" class="btn-mini" onclick="archiveRun(true)" title="탭에서 빼고 보관함으로 옮깁니다. 기록은 그대로 남습니다">보관</button>`);
    act.push(`<button type="button" class="btn-mini danger" onclick="deleteRun()">삭제</button>`);
  }
  document.getElementById("runAct").innerHTML = act.join("");

  const finished = c.ok + c.fail;
  const pct = r.target ? Math.round((finished / r.target) * 100) : 0;
  document.getElementById("progressBar").style.width = pct + "%";
  const okLabel = statusLabel("ok", r.kind), failLabel = statusLabel("fail", r.kind);
  document.getElementById("progressText").textContent =
    `${okLabel} ${c.ok} · ${failLabel} ${c.fail} · 대기 ${c.wait + c.running} / 대상 ${r.target}` + (c.excluded ? ` · 제외 ${c.excluded}` : "");
}

/* ---------- 거르기 ---------- */
const rowHas = (row, st) => row.dev.status === st || row.ops.status === st;
const rowIsNone = (row) => row.dev.status === "none" && row.ops.status === "none";

function renderStatusFilter() {
  const r = APP.run;
  if (!r) return;
  document.getElementById("hideNone").checked = hideNone();
  const chips = STATUS_ORDER.map((st) => {
    const n = r.rows.filter((row) => (st === "none" ? rowIsNone(row) : rowHas(row, st))).length;
    if (!n) return "";
    return `<button type="button" class="chip st-${st} ${APP.status === st ? "on" : ""}" onclick="filterByStatus('${st}')">
      ${esc(statusLabel(st, r.kind))} <span class="n">${n}</span></button>`;
  }).join("");
  document.getElementById("statusFilter").innerHTML = chips;
}

// 고른 칩을 다시 누르면 풀린다
function filterByStatus(st) {
  APP.status = APP.status === st ? null : st;
  renderStatusFilter();
  renderGrid();
}

function reasonText(row) {
  return ["dev", "ops"].flatMap((e) => row[e].items.map((it) => `${it.reason_label} ${it.reason}`)).join(" ");
}

function visibleRows() {
  const q = document.getElementById("q").value.trim().toLowerCase();
  return APP.run.rows.filter((row) => {
    // "대상 없음" 칩을 직접 고르면 그때는 보인다
    if (APP.status === "none") { if (!rowIsNone(row)) return false; }
    else {
      if (hideNone() && rowIsNone(row)) return false;
      if (APP.status && !rowHas(row, APP.status)) return false;
    }
    if (q && !(row.name.toLowerCase().includes(q) || reasonText(row).toLowerCase().includes(q))) return false;
    return true;
  });
}

/* ---------- 표 ---------- */
function cellHTML(cell, kind) {
  const many = cell.items.length > 1 ? `<span class="multi" title="접속 정보가 ${cell.items.length}줄입니다">×${cell.items.length}</span>` : "";
  return `<span class="st-pill st-${cell.status}">${esc(statusLabel(cell.status, kind))}</span>${many}`;
}

function idHTML(row, kind) {
  return row.ops.items.map((it) => {
    if (!it.id_before && !it.id_after) return "";
    if (it.id_after) {
      return `<span class="idchg">${esc(it.id_before)} → <b>${esc(it.id_after)}</b>${kind === "check" ? ' <em>예정</em>' : ""}</span>`;
    }
    return `<span class="idkeep">${esc(it.id_before)}</span>`;
  }).filter(Boolean).join("<br>");
}

function reasonHTML(row, kind) {
  const out = [];
  for (const e of ["dev", "ops"]) {
    for (const it of row[e].items) {
      const text = [it.reason_label, it.reason].filter(Boolean).join(" — ");
      if (!text && it.status !== "fail") continue;
      const retry = it.status === "fail" ? `<button type="button" class="btn-retry" onclick="retryItem(${it.id})" title="이 줄만 다시 시도">↻</button>` : "";
      const part = it.status === "fail" && it.pw_done && kind !== "check" ? ' <em class="partial">비밀번호는 변경됨</em>' : "";
      out.push(`<div class="reason r-${it.status}"><span class="env">${ENV_LABEL[e]}</span>${esc(text)}${part}${retry}</div>`);
    }
  }
  return out.join("");
}

function atText(row) {
  const all = ["dev", "ops"].flatMap((e) => row[e].items.map((it) => it.at)).filter(Boolean).sort();
  return all.length ? shortTime(all[all.length - 1]) : "";
}

function renderGrid() {
  const r = APP.run;
  if (!r) return;
  const rows = visibleRows();
  const body = document.getElementById("gridBody");
  if (!rows.length) {
    body.innerHTML = `<tr><td class="none" colspan="8">${r.rows.length ? "조건에 맞는 대학이 없습니다" : "대학이 없습니다"}</td></tr>`;
    return;
  }
  const groups = new Map();
  for (const row of rows) {
    if (!groups.has(row.ver)) groups.set(row.ver, []);
    groups.get(row.ver).push(row);
  }
  let html = "";
  let no = 0;
  for (const ver of [...groups.keys()].sort(verCompare)) {
    const list = groups.get(ver);
    const done = list.filter((row) => ["dev", "ops"].every((e) => !["fail", "wait", "running"].includes(row[e].status)) && !rowIsNone(row)).length;
    html += `<tr class="group"><td colspan="8">${esc(verLabel(ver))}<span class="n">${done} / ${list.length}</span></td></tr>`;
    for (const row of list) {
      no += 1;
      const rowCls = rowIsNone(row) ? "is-none" : "";
      html += `<tr class="${rowCls}">
        <td class="c-no">${no}</td>
        <td class="c-name">${esc(row.name)}</td>
        <td class="c-ver">${esc(row.ver)}</td>
        <td class="c-st">${cellHTML(row.dev, r.kind)}</td>
        <td class="c-st">${cellHTML(row.ops, r.kind)}</td>
        <td class="c-id">${idHTML(row, r.kind)}</td>
        <td class="c-reason">${reasonHTML(row, r.kind)}</td>
        <td class="c-at">${esc(atText(row))}</td>
      </tr>`;
    }
  }
  body.innerHTML = html;
}

/* ---------- 회차 조작 ---------- */
async function afterChange(msg) {
  if (msg) showToast(msg);
  await loadRuns(true);
}

async function retryItem(itemId) {
  try {
    await sendJSON("POST", `/runs/${APP.runId}/retry`, { item_ids: [itemId] });
    await afterChange("다시 시도 대기열에 넣었습니다");
  } catch (e) { showToast(e.message); }
}

function retryAll() {
  const r = APP.run;
  const what = r.kind === "check" ? "변경 불가" : "실패";
  openConfirm(`${what} ${r.counts.fail}곳 다시 시도`,
    "로그인이 안 됐던 곳을 반복해서 시도하면 계정이 잠길 수 있습니다. 원인을 확인한 곳만 다시 시도하는 편이 안전합니다.", "다시 시도", async () => {
      try {
        const res = await sendJSON("POST", `/runs/${APP.runId}/retry`, { item_ids: null });
        await afterChange(`${res.retried}곳을 다시 시도합니다`);
      } catch (e) { showToast(e.message); }
    });
}

function cancelWaiting() {
  openConfirm("대기 중인 곳 취소", "아직 시작하지 않은 곳만 취소합니다. 진행 중인 곳은 끝까지 처리됩니다.", "취소하기", async () => {
    try {
      const res = await sendJSON("POST", `/runs/${APP.runId}/cancel`, {});
      await afterChange(`${res.canceled}곳을 취소했습니다`);
    } catch (e) { showToast(e.message); }
  });
}

function applyFromCheck() {
  const r = APP.run;
  const ops = r.env !== "dev" ? ` 운영은 아이디가 ${APP.boot.ops_id_from} 인 곳을 ${APP.boot.ops_id_to} 로 바꿉니다.` : "";
  openConfirm(`변경 가능한 ${r.counts.ok}곳 실제 변경`,
    `사전 점검에서 변경 가능했던 곳의 관리자 비밀번호를 실제로 바꾸고 EnvHub 에 저장합니다.${ops}`, "실제 변경 시작", async () => {
      try {
        const run = await sendJSON("POST", "/runs", { from_check: APP.runId });
        APP.runId = run.id;
        await afterChange("실제 변경 회차를 만들었습니다");
      } catch (e) { showToast(e.message); }
    });
}

async function archiveRun(on) {
  try {
    await sendJSON("POST", `/runs/${APP.runId}/archive`, { on });
    // 옮겨 간 회차는 지금 탭 줄에서 빠진다
    APP.runId = null;
    await afterChange(on ? "보관함으로 옮겼습니다" : "보관을 풀었습니다");
  } catch (e) { showToast(e.message); }
}

function deleteRun() {
  const r = APP.run;
  const text = r.kind === "check"
    ? "이 사전 점검 회차의 결과를 지웁니다. 되돌릴 수 없습니다."
    : "이 회차의 대학별 결과와 실패 사유 기록을 모두 지웁니다. 되돌릴 수 없습니다. 사이트와 EnvHub 의 비밀번호는 바뀌지 않습니다. 기록을 남기려면 삭제 대신 보관을 쓰세요.";
  openConfirm(`"${r.title}" 삭제`, text, "삭제", async () => {
    try {
      await api("/runs/" + APP.runId, { method: "DELETE" });
      APP.runId = null;
      await afterChange("지웠습니다");
    } catch (e) { showToast(e.message); }
  });
}
