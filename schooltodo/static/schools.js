/* ---------- 대학별 보기 ---------- */

const SCHOOL_FILTERS = [["", "전체"], ["left", "남은 할일 있음"], ["clear", "다 끝냄"]];
const schoolLeft = (s) => s.target - s.done;
const schoolName = (s) => `${schoolLabel(s)} · ${s.ver || "버전 없음"}`;

/** @param {number|null} [id] 고를 대학. null 이면 고른 대학을 비우고, 넘기지 않으면 그대로 둔다 */
async function openSchoolView(id) {
  // 표의 대학 이름에 포커스가 남으면 따라가기가 편집 중으로 알고 다시 그리기를 미룬다
  if (document.activeElement) document.activeElement.blur();
  closeColMenu();
  closeTabMenu();
  closeHistory();
  const sv = APP.school;
  sv.on = true;
  if (id !== undefined) sv.id = id || null;
  sv.detail = null;
  document.getElementById("svArchived").checked = sv.archived;
  renderTabs();
  writeUrl();
  renderSchoolView();
  await loadSchoolView();
  if (!sv.id && sv.on) document.getElementById("svQ").focus();
}

function setSchoolArchived(on) {
  APP.school.archived = on;
  loadSchoolView();
}

async function loadSchoolView() {
  const sv = APP.school;
  const id = sv.id;
  const seq = ++sv.seq;
  const qs = sv.archived ? "?all=1" : "";
  try {
    const [list, detail] = await Promise.all([api("/schools" + qs), id ? api(`/schools/${id}${qs}`) : null]);
    if (seq !== sv.seq) return;
    sv.list = list;
    sv.detail = detail;
  } catch (e) {
    if (seq !== sv.seq) return;
    if (e.message === "unauthenticated") return;
    showToast(e.message);
    if (e.status === 404 && id) { openSchoolView(null); return; }
  }
  renderSchoolView();
}

function renderSchoolView() {
  renderSchoolList();
  renderSchoolDetail();
}

/* ---------- 대학 목록 ---------- */

function setSchoolFilter(value) {
  APP.school.filter = value;
  renderSchoolList();
}

function renderSchoolList() {
  const sv = APP.school;
  const el = document.getElementById("svList");
  if (!sv.list) { el.innerHTML = `<div class="arc-none">불러오는 중…</div>`; return; }

  const counts = { "": sv.list.length, left: sv.list.filter((s) => schoolLeft(s) > 0).length };
  counts.clear = counts[""] - counts.left;
  document.getElementById("svFilter").innerHTML = SCHOOL_FILTERS.map(([value, label]) => `<button type="button"
    class="chip pick${sv.filter === value ? " on" : ""}" onclick="setSchoolFilter('${value}')">${label} <span class="n">${counts[value]}</span></button>`).join("");

  const q = document.getElementById("svQ").value.trim().toLowerCase();
  const rows = sv.list.filter((s) => (!q || schoolName(s).toLowerCase().includes(q))
    && (sv.filter !== "left" || schoolLeft(s) > 0)
    && (sv.filter !== "clear" || schoolLeft(s) === 0));
  if (!rows.length) { el.innerHTML = `<div class="arc-none">조건에 맞는 대학이 없어요</div>`; return; }
  el.innerHTML = rows.map((s) => {
    const left = schoolLeft(s);
    return `<div class="arc-row${s.school_id === sv.id ? " on" : ""}" onclick="openSchoolView(${s.school_id})">
      <div class="arc-main">
        <button type="button" class="arc-title">${esc(schoolName(s))}</button>
        <div class="arc-sub">${left ? `<b class="sv-left">남은 ${left}</b> · ` : ""}완료 ${s.done} / 대상 ${s.target}${s.excluded ? ` · 해당없음 ${s.excluded}` : ""}</div>
      </div>
      <div class="sv-meter" title="${percentOf(s)}%"><i style="width:${percentOf(s)}%"></i></div>
    </div>`;
  }).join("");
}

/* ---------- 한 대학의 할일 ---------- */

function renderSchoolDetail() {
  const sv = APP.school;
  const el = document.getElementById("svMain");
  if (!sv.id) { el.innerHTML = `<div class="sv-empty">왼쪽에서 대학을 고르면 그 대학의 할일이 여기에 보입니다</div>`; return; }
  const d = sv.detail;
  if (!d) { el.innerHTML = `<div class="sv-empty">불러오는 중…</div>`; return; }

  const others = (sv.list || []).filter((s) => s.name === d.name && s.school_id !== d.school_id);
  const pct = percentOf(d);
  const excluded = APP.boot.status_excluded;
  const groups = [
    ["안 한 것", d.sheets.filter((r) => !r.done && r.status !== excluded)],
    ["한 것", d.sheets.filter((r) => r.done)],
    ["해당없음", d.sheets.filter((r) => r.status === excluded)],
  ].filter(([, rows]) => rows.length);

  const body = !groups.length ? `<tr><td class="none" colspan="4">볼 수 있는 할일이 없어요</td></tr>`
    : groups.map(([label, rows]) => `<tr class="group"><td colspan="4">${label}<span class="n">${rows.length}</span></td></tr>`
      + rows.map((r) => `<tr class="sv-tr" onclick="goSchoolSheet(${r.id})" title="이 할일 탭에서 보기">
        <td class="c-task"><button type="button" class="school-link">${isArchived(r) ? "📦 " : ""}${lockMark(r)}${esc(r.title)}</button></td>
        <td class="c-st"><span class="hist-st ${rowClass(r)}">${esc(r.status)}</span></td>
        <td class="c-memo">${esc(r.note)}</td>
        <td class="c-by">${r.updated_at ? `${esc(r.updated_by)} · ${esc(r.updated_at.slice(5, 16))}` : ""}</td>
      </tr>`).join("")).join("");

  el.innerHTML = `<div class="sv-head">
      <h2>${esc(schoolName(d))}</h2>
      ${others.map((s) => `<button type="button" class="chip" onclick="openSchoolView(${s.school_id})" title="같은 대학의 다른 버전">${esc(s.ver || "버전 없음")}</button>`).join("")}
    </div>
    <div class="progress">
      <div class="bar"><i style="width:${pct}%"></i></div>
      <span class="progress-text">완료 ${d.done} / 대상 ${d.target} (${pct}%)${d.excluded ? ` · 해당없음 ${d.excluded}` : ""}</span>
    </div>
    <div class="grid-wrap sv-grid-wrap">
      <table class="grid sv-grid">
        <thead><tr><th class="c-task">할일</th><th class="c-st">상태</th><th class="c-memo">메모</th><th class="c-by">갱신</th></tr></thead>
        <tbody>${body}</tbody>
      </table>
    </div>`;
}

/* 옮겨 간 탭에서 그 대학만 보이게 한다 */
async function goSchoolSheet(sheetId) {
  const d = APP.school.detail;
  await selectSheet(sheetId);
  if (!d || APP.sheetId !== sheetId) return;
  const row = d.sheets.find((r) => r.id === sheetId);
  if (row && row.status === APP.boot.status_excluded) APP.filters.status = new Set([row.status]);
  APP.filters.ver = new Set([d.ver]);
  document.getElementById("q").value = d.name;
  renderStatusFilter();
  renderGrid();
}
