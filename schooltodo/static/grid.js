const natural = (a, b) => String(a).localeCompare(String(b), "ko", { numeric: true });

const FILTER_COLS = ["ver", "vpn", "status"];

const stages = () => currentSheet().stages;

/* ---------- 거르기 · 정렬 ---------- */

function renderStatusFilter() {
  const s = currentSheet();
  const f = APP.filters.status;
  const chip = (value, label, n, on) => `<button type="button" class="chip pick${on ? " on" : ""}"
    onclick="filterByStatus('${esc(value)}')">${esc(label)} <span class="n">${n}</span></button>`;
  document.getElementById("statusFilter").innerHTML = chip("", "전체", APP.rows.length, !f)
    + stages().map((st) => chip(st, st, s.counts[st], !!f && f.size === 1 && f.has(st))).join("");
}

/* 이미 고른 상태를 다시 누르면 거르기를 푼다. */
function filterByStatus(status) {
  const f = APP.filters.status;
  const again = f && f.size === 1 && f.has(status);
  APP.filters.status = status && !again ? new Set([status]) : null;
  renderStatusFilter();
  renderGrid();
}

/* 해당없음 숨기기 — 기본 켬, 브라우저에 기억. 상태 거르기에서 해당없음을 직접 고르면 그때는 보여 준다. */
function hideExcluded() {
  try { return localStorage.getItem("schooltodo.hideExcluded") !== "0"; } catch (e) { return true; }
}
function setHideExcluded(on) {
  try { localStorage.setItem("schooltodo.hideExcluded", on ? "1" : "0"); } catch (e) { }
  renderGrid();
}
function excludedHidden() {
  const f = APP.filters.status;
  return hideExcluded() && !(f && f.has(APP.boot.status_excluded));
}

function visibleRows() {
  const q = document.getElementById("q").value.trim().toLowerCase();
  const f = APP.filters;
  const hideEx = excludedHidden();
  return APP.rows.filter((r) => (!f.ver || f.ver.has(r.ver))
    && (!f.vpn || f.vpn.has(r.vpn))
    && (!f.status || f.status.has(r.status))
    && !(hideEx && r.status === APP.boot.status_excluded)
    && (!q || schoolLabel(r).toLowerCase().includes(q) || r.note.toLowerCase().includes(q)));
}

function clickSortHead(key) {
  const found = APP.sort.find((s) => s.key === key);
  if (found && found.dir < 0) return removeSort(key);
  return setSort(key, found ? -1 : 1);
}

function setSort(key, dir) {
  const found = APP.sort.find((s) => s.key === key);
  if (found) found.dir = dir;
  else APP.sort.push({ key, dir });
  return reloadRows();
}

function removeSort(key) {
  APP.sort = APP.sort.filter((s) => s.key !== key);
  if (!APP.sort.length) APP.sort = defaultSort();
  return reloadRows();
}

function resetSort() {
  APP.sort = defaultSort();
  return reloadRows();
}

async function reloadRows() {
  const id = APP.sheetId;
  try {
    const detail = await api(sheetPath(id));
    if (APP.sheetId !== id) return;
    APP.rows = detail.rows;
    syncCurrentSheet(detail);
  } catch (e) {
    if (e.status === 404) dropMissingSheet(id);
    else if (e.message !== "unauthenticated") showToast(e.message);
    return;
  }
  renderSheet();
}

function sortParam() {
  return APP.sort.map((s) => (s.dir < 0 ? "-" : "") + s.key).join(",");
}

function sheetPath(id) {
  return `/sheets/${id}?sort=${encodeURIComponent(sortParam())}`;
}

/* 정렬·거르기·검색어를 주소에 남겨 새로고침해도 그대로 보이게 한다 */
const URL_FILTERS = ["ver", "vpn", "status"];

/* 탭이나 대학별 화면을 옮길 때만 방문 기록을 쌓는다. 처음 여는 동안에 쌓으면 첫 화면이 기록에 두 번 남는다 */
let urlBooting = true;

function writeUrl() {
  const p = new URLSearchParams();
  if (APP.school.on) {
    p.set("view", "schools");
  } else {
    if (APP.sheetId) p.set("sheet", APP.sheetId);
    if (sortParam() !== "ver") p.set("sort", sortParam());
    for (const col of URL_FILTERS) {
      for (const v of APP.filters[col] || []) p.append(col, v);
    }
    const q = document.getElementById("q").value.trim();
    if (q) p.set("q", q);
  }
  const qs = p.toString();
  const url = qs ? "?" + qs : location.pathname;
  const page = APP.school.on ? "schools" : `sheet:${APP.sheetId}`;
  const cur = history.state && history.state.page;
  if (!urlBooting && cur && cur !== page) history.pushState({ page }, "", url);
  else history.replaceState({ page }, "", url);
}

function readUrl() {
  const p = new URLSearchParams(location.search);
  const sort = [];
  for (const item of (p.get("sort") || "").split(",")) {
    const key = item.replace(/^-/, "");
    if (APP.boot.sorts.includes(key) && !sort.some((s) => s.key === key)) sort.push({ key, dir: item.startsWith("-") ? -1 : 1 });
  }
  if (sort.length) APP.sort = sort;
  for (const col of URL_FILTERS) {
    const values = p.getAll(col);
    APP.filters[col] = values.length ? new Set(values) : null;
  }
  document.getElementById("q").value = p.get("q") || "";
}

/* ---------- 표 ---------- */

function renderHeads() {
  document.querySelectorAll(".grid th[data-col]").forEach((th) => {
    const col = th.dataset.col;
    const i = APP.sort.findIndex((s) => s.key === col);
    th.classList.toggle("sorted", i >= 0);
    th.querySelector(".arrow").textContent = i < 0 ? "" : (APP.sort[i].dir > 0 ? "▲" : "▼") + (APP.sort.length > 1 ? i + 1 : "");
    th.querySelector(".colbtn").classList.toggle("filtered", !!APP.filters[col]);
  });
}

function groupHead(ver, rows) {
  const excluded = rows.filter((r) => r.status === APP.boot.status_excluded).length;
  const done = rows.filter((r) => r.done).length;
  return `<tr class="group"><td colspan="7"><span class="grp-in">${esc(ver || "버전 없음")}
    <span class="n">완료 ${done} / 대상 ${rows.length - excluded}</span>
    <button type="button" class="grp-btn" onclick="openGroupMenu(event, ${JSON.stringify(ver)})"
      title="이 버전 대학 일괄 변경" aria-label="${esc(ver || "버전 없음")} 일괄 변경">▾</button></span></td></tr>`;
}

/* 버전 묶음 머리줄 ▾ — 그 버전의 대학 전부(거르기·숨김과 무관)를 한 번에 바꾼다 (예: 3.2 전부 해당없음) */
function openGroupMenu(e, ver) {
  e.stopPropagation();
  closeHistory();
  APP.menuCol = null;
  APP.menuVer = ver;
  const rows = APP.rows.filter((r) => r.ver === ver);
  const menu = document.getElementById("colMenu");
  menu.innerHTML = `<div class="cm-title">${esc(ver || "버전 없음")} 대학 ${rows.length}곳 전부 일괄 변경</div><div class="cm-bulk">`
    + stages().map((st, i) => `<button type="button" class="cm-st ${statusClass(st)}" onclick="bulkStatusVer(${i})">${esc(st)}</button>`).join("")
    + `</div>`;
  const at = e.currentTarget.getBoundingClientRect();
  menu.classList.add("open");
  menu.style.top = at.bottom + 4 + "px";
  menu.style.left = Math.max(8, Math.min(at.left, window.innerWidth - menu.offsetWidth - 8)) + "px";
}

function bulkStatusVer(index) {
  const status = stages()[index];
  const ver = APP.menuVer;
  return bulkApply({ status }, `상태를 "${status}"(으)로 바꿉니다.`, APP.rows.filter((r) => r.ver === ver), `${ver || "버전 없음"} 대학 전부 — `);
}

/* ---------- 버전별 일괄 변경 창 ---------- */

function openVerBulk() {
  closeColMenu();
  const vers = [...new Set(APP.rows.map((r) => r.ver))].sort(natural);
  const countOf = (ver) => {
    const rows = APP.rows.filter((r) => r.ver === ver);
    const by = stages().map((st) => `${st} ${rows.filter((r) => r.status === st).length}`).join(" · ");
    return { n: rows.length, by };
  };
  document.getElementById("vbList").innerHTML = vers.map((ver, i) => {
    const c = countOf(ver);
    return `<label class="vb-row"><input type="checkbox" value="${esc(ver)}" onchange="renderVerBulkCount()">
      <span class="vb-ver">${esc(ver || "버전 없음")}</span><span class="vb-n">${c.n}곳</span>
      <span class="vb-by">${esc(c.by)}</span></label>`;
  }).join("");
  const sel = document.getElementById("vbStatus");
  sel.innerHTML = stages().map((st) => `<option value="${esc(st)}"${st === APP.boot.status_excluded ? " selected" : ""}>${esc(st)}</option>`).join("");
  renderVerBulkCount();
  document.getElementById("verBulkOverlay").classList.add("open");
}
function closeVerBulk() {
  document.getElementById("verBulkOverlay").classList.remove("open");
}
function verBulkPicked() {
  return [...document.querySelectorAll("#vbList input:checked")].map((el) => el.value);
}
function renderVerBulkCount() {
  const vers = new Set(verBulkPicked());
  const n = APP.rows.filter((r) => vers.has(r.ver)).length;
  document.getElementById("vbCount").textContent = vers.size ? `${vers.size}개 버전 · 대학 ${n}곳` : "버전을 고르세요";
  document.getElementById("vbApply").disabled = !vers.size;
}
async function applyVerBulk() {
  const vers = new Set(verBulkPicked());
  const status = document.getElementById("vbStatus").value;
  const rows = APP.rows.filter((r) => vers.has(r.ver));
  const label = [...vers].map((v) => v || "버전 없음").join(", ");
  closeVerBulk();
  return bulkApply({ status }, `상태를 "${status}"(으)로 바꿉니다.`, rows, `${label} 대학 전부 — `);
}

function renderGrid() {
  writeUrl();
  renderHeads();
  const hideBox = document.getElementById("hideExcluded");
  hideBox.checked = hideExcluded();
  hideBox.disabled = !!(APP.filters.status && APP.filters.status.has(APP.boot.status_excluded));
  const rows = visibleRows();
  const body = document.getElementById("gridBody");
  if (!rows.length) {
    body.innerHTML = `<tr><td class="none" colspan="7">${APP.rows.length ? "조건에 맞는 대학이 없어요" : "등록된 대학이 없어요"}</td></tr>`;
    return;
  }
  // 첫 정렬 기준이 버전일 때만 버전으로 묶는다. 다른 열이 첫 기준이면 묶는 순간 그 정렬이 버전 안에서만 통한다.
  if (APP.sort[0].key !== "ver") {
    body.innerHTML = rowsHTML(rows, 0);
    return;
  }
  const vers = [...new Set(rows.map((r) => r.ver))];
  let no = 0;
  body.innerHTML = vers.map((ver) => {
    const group = rows.filter((r) => r.ver === ver);
    const html = groupHead(ver, group) + rowsHTML(group, no);
    no += group.length;
    return html;
  }).join("");
}

function schoolLabel(r) {
  return r.code ? `${r.name}(${r.code})` : r.name;
}

function rowsHTML(rows, offset) {
  return rows.map((r, i) => `<tr class="${rowClass(r)}" data-school="${r.school_id}">
    <td class="c-no">${offset + i + 1}</td>
    <td class="c-name"><button type="button" class="school-link" onclick="openSchoolView(${r.school_id})"
      title="이 대학의 할일 전부 보기">${esc(schoolLabel(r))}</button></td>
    <td class="c-ver">${esc(r.ver)}</td>
    <td class="c-vpn">${r.vpn ? `<span class="vpn" title="${esc(r.vpn)}">${esc(r.vpn)}</span>` : ""}</td>
    <td class="c-status">
      <select onchange="saveCell(${r.school_id}, {status: this.value})">
        ${(r.stages.includes(r.status) ? r.stages : [r.status, ...r.stages]).map((st) => `<option${st === r.status ? " selected" : ""}>${esc(st)}</option>`).join("")}
      </select>
    </td>
    <td class="c-note"><input type="text" value="${esc(r.note)}" maxlength="2000"
      onchange="saveCell(${r.school_id}, {note: this.value})" onkeydown="if(event.key==='Enter')this.blur()"></td>
    <td class="c-by">${r.updated_at ? `<button type="button" class="by-btn" title="이력 보기"
      onclick="openHistory(event, ${r.school_id})">${esc(r.updated_by)} · ${esc(r.updated_at.slice(5, 16))}</button>` : ""}</td>
  </tr>`).join("");
}

/* ---------- 저장 ---------- */

function saveCell(schoolId, patch) {
  return saveCells([{ school_id: schoolId, ...patch }]);
}

async function saveCells(items) {
  const sheetId = APP.sheetId;
  let res;
  try {
    res = await sendJSON("PUT", `/sheets/${sheetId}/cells`, { items });
  } catch (e) {
    if (e.status === 404) { dropMissingSheet(sheetId); return false; }
    showToast(e.message);
    renderGrid();
    return false;
  }
  if (APP.sheetId !== sheetId) return false;
  for (const row of res.rows) {
    const i = APP.rows.findIndex((r) => r.school_id === row.school_id);
    if (i >= 0) APP.rows[i] = row;
  }
  const wasComplete = isComplete(currentSheet());
  syncCurrentSheet(res.sheet);
  renderSheet();
  if (!wasComplete && isComplete(res.sheet)) celebrate(res.sheet.title);
  return true;
}

/* ---------- 열 머리 메뉴 ---------- */

function columnValues(col) {
  if (col === "status") return stages();
  return [...new Set(APP.rows.map((r) => r[col]))].sort(natural);
}

function openColMenu(e, col) {
  e.stopPropagation();
  closeHistory();
  APP.menuCol = col;
  renderColMenu();
  const menu = document.getElementById("colMenu");
  const at = e.currentTarget.getBoundingClientRect();
  menu.classList.add("open");
  menu.style.top = at.bottom + 4 + "px";
  menu.style.left = Math.max(8, Math.min(at.left, window.innerWidth - menu.offsetWidth - 8)) + "px";
}

function closeColMenu() {
  APP.menuCol = null;
  APP.menuVer = null;
  APP.menuCell = null;
  document.getElementById("colMenu").classList.remove("open");
}

function renderColMenu() {
  const col = APP.menuCol;
  if (!col) return;
  const n = visibleRows().length;
  let html = `<button type="button" class="cm-item" onclick="setSort('${col}', 1); closeColMenu()">▲ 오름차순 정렬</button>
    <button type="button" class="cm-item" onclick="setSort('${col}', -1); closeColMenu()">▼ 내림차순 정렬</button>`;
  if (APP.sort.length > 1 && APP.sort.some((s) => s.key === col)) {
    html += `<button type="button" class="cm-item" onclick="removeSort('${col}'); closeColMenu()">✕ 정렬 기준에서 빼기</button>`;
  }
  if (sortParam() !== "ver") {
    html += `<button type="button" class="cm-item" onclick="resetSort(); closeColMenu()">↺ 정렬 초기화</button>`;
  }

  if (FILTER_COLS.includes(col)) {
    const f = APP.filters[col];
    html += `<div class="cm-sep"></div><div class="cm-title">거르기</div>
      <label class="cm-check"><input type="checkbox" ${f ? "" : "checked"} onchange="setColFilterAll(this.checked)"> (모두 선택)</label>`
      + columnValues(col).map((v, i) => `<label class="cm-check">
        <input type="checkbox" ${!f || f.has(v) ? "checked" : ""} onchange="setColFilterValue(${i}, this.checked)">
        ${esc(v || "(빈 값)")} <span class="n">${APP.rows.filter((r) => r[col] === v).length}</span></label>`).join("");
  }
  if (col === "status") {
    html += `<div class="cm-sep"></div><div class="cm-title">지금 보이는 ${n}곳 일괄 변경</div><div class="cm-bulk">`
      + stages().map((st, i) => `<button type="button" class="cm-st ${statusClass(st)}" onclick="bulkStatus(${i})">${esc(st)}</button>`).join("")
      + `</div>`;
  }
  if (col === "note") {
    html += `<div class="cm-sep"></div><div class="cm-title">지금 보이는 ${n}곳 일괄 입력</div>
      <div class="cm-bulk"><input type="text" id="bulkNote" maxlength="2000" placeholder="메모 (비우면 지움)"
        onkeydown="if(event.key==='Enter')bulkNote()">
      <button type="button" class="cm-apply" onclick="bulkNote()">채우기</button></div>`;
  }
  document.getElementById("colMenu").innerHTML = html;
}

function setColFilterAll(checked) {
  APP.filters[APP.menuCol] = checked ? null : new Set();
  afterColFilter();
}

/* 거르기가 없을 때 누르면 그 값만 남기고, 남은 하나를 다시 누르면 거르기를 푼다. */
function setColFilterValue(index, checked) {
  const col = APP.menuCol;
  const values = columnValues(col);
  const f = APP.filters[col];
  const picked = f ? new Set(f) : new Set();
  if (!f || checked) picked.add(values[index]); else picked.delete(values[index]);
  APP.filters[col] = picked.size === 0 || picked.size === values.length ? null : picked;
  afterColFilter();
}

function afterColFilter() {
  renderStatusFilter();
  renderGrid();
  renderColMenu();
}

function bulkStatus(index) {
  const status = stages()[index];
  return bulkApply({ status }, `상태를 "${status}"(으)로 바꿉니다.`);
}

function bulkNote() {
  const note = document.getElementById("bulkNote").value.trim();
  return bulkApply({ note }, note ? `메모를 "${note}"(으)로 채웁니다.` : "메모를 지웁니다.");
}

async function bulkApply(patch, what, rows, scope) {
  rows = rows || visibleRows();
  // 그 단계를 고를 수 없는 대학(개발·운영 서버가 없는 곳)은 뺀다
  const all = rows.length;
  if (patch.status) rows = rows.filter((r) => r.stages.includes(patch.status));
  if (!rows.length) { showToast("바꿀 대학이 없어요"); return; }
  const skipped = all > rows.length ? `\n(${all - rows.length}곳은 이 단계가 없어 뺍니다)` : "";
  if (!confirm(`${scope || "지금 보이는 "}${rows.length}곳의 ${what}${skipped}\n계속할까요?`)) return;
  closeColMenu();
  if (await saveCells(rows.map((r) => ({ school_id: r.school_id, ...patch })))) {
    showToast(`${rows.length}곳을 바꿨습니다`);
  }
}

// 메뉴를 다시 그리면 눌린 요소가 문서에서 빠져 contains 로는 안쪽 클릭을 가릴 수 없다
document.getElementById("colMenu").addEventListener("click", (e) => e.stopPropagation());
document.addEventListener("click", () => { if (APP.menuCol || APP.menuVer != null || APP.menuCell) closeColMenu(); });

/* ---------- 링크 복사 ---------- */

// PWA(설치형)로 열면 주소창이 없어 탭의 주소를 가져갈 길이 없다
async function copySheetLink(id) {
  id = id || APP.sheetId;
  if (!id) return;
  const url = new URL(location.pathname + "?sheet=" + id, location.href).href;
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(url);
    } else {
      // http 로 띄운 개발 PC 에서는 clipboard API 가 막혀 있다
      const ta = document.createElement("textarea");
      ta.value = url;
      ta.style.position = "fixed";
      ta.style.opacity = "0";
      document.body.appendChild(ta);
      ta.select();
      document.execCommand("copy");
      ta.remove();
    }
    showToast("링크를 복사했습니다");
  } catch (e) {
    prompt("복사가 막혀 있어요. 직접 복사해 주세요:", url);
  }
}

/* ---------- 이력 ---------- */

async function openHistory(e, schoolId) {
  e.stopPropagation();
  closeColMenu();
  closeTabMenu();
  const sheetId = APP.sheetId;
  const at = e.currentTarget.getBoundingClientRect();
  const menu = document.getElementById("histMenu");
  APP.historySchool = schoolId;
  menu.innerHTML = `<div class="hist-empty">불러오는 중…</div>`;
  menu.classList.add("open");
  placeHistory(menu, at);

  let res;
  try {
    res = await api(`/sheets/${sheetId}/cells/${schoolId}/history`);
  } catch (err) {
    closeHistory();
    if (err.message !== "unauthenticated") showToast(err.message);
    return;
  }
  if (APP.sheetId !== sheetId || APP.historySchool !== schoolId) return;
  const row = APP.rows.find((r) => r.school_id === schoolId);
  if (!row) { closeHistory(); return; }
  menu.innerHTML = historyHTML(row, res.history);
  placeHistory(menu, at);
}

function placeHistory(menu, at) {
  const below = at.bottom + 4;
  menu.style.top = (below + menu.offsetHeight > window.innerHeight - 8
    ? Math.max(8, at.top - menu.offsetHeight - 4) : below) + "px";
  menu.style.left = Math.max(8, Math.min(at.left, window.innerWidth - menu.offsetWidth - 8)) + "px";
}

function closeHistory() {
  APP.historySchool = null;
  document.getElementById("histMenu").classList.remove("open");
}

function historyHTML(row, history) {
  const item = (h, now) => `<div class="hist-item${now ? " now" : ""}">
    <div class="hist-head"><span class="hist-st ${STATUS_CLASS[h.status] || ""}">${esc(h.status)}</span>
      <span>${h.updated_at ? `${esc(h.updated_by)} · ${esc(h.updated_at.slice(0, 16))}` : "기록 없음"}</span>
      ${now ? `<span class="hist-now">현재</span>` : ""}</div>
    <div class="hist-note${h.note ? "" : " blank"}">${h.note ? esc(h.note) : "메모 없음"}</div></div>`;
  return `<div class="cm-title">${esc(schoolLabel(row))} · ${esc(row.ver)} 이력</div>`
    + item(row, true)
    + (history.length ? history.map((h) => item(h, false)).join("") : `<div class="hist-empty">이전 값이 없어요</div>`)
    + `<div class="hist-foot">바뀌기 전 값을 최근 ${APP.boot.history_max}건까지 보관합니다</div>`;
}

document.getElementById("histMenu").addEventListener("click", (e) => e.stopPropagation());
document.addEventListener("click", () => { if (APP.historySchool !== null) closeHistory(); });

/* ---------- 내려받기 ---------- */

function downloadCsv() {
  const s = currentSheet();
  if (!s) return;
  const cell = (v) => `"${String(v ?? "").replace(/"/g, '""')}"`;
  const lines = [["대학", "버전", "VPN", "상태", "메모", "갱신한 사람", "갱신 시각"]]
    .concat(APP.rows.map((r) => [schoolLabel(r), r.ver, r.vpn, r.status, r.note, r.updated_by, r.updated_at]))
    .map((cols) => cols.map(cell).join(","));
  // BOM 이 없으면 엑셀이 한글을 깨뜨린다
  const blob = new Blob(["﻿" + lines.join("\r\n")], { type: "text/csv;charset=utf-8" });
  const a = document.createElement("a");
  a.href = URL.createObjectURL(blob);
  a.download = s.title.replace(/[\\/:*?"<>|]/g, "_") + ".csv";
  a.click();
  URL.revokeObjectURL(a.href);
}
