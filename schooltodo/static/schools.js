/* ---------- 대학별 보기 ---------- */

const SCHOOL_FILTERS = [["", "전체"], ["left", "남은 할일 있음"], ["clear", "다 끝냄"]];
const schoolLeft = (s) => s.target - s.done;
const schoolName = (s) => `${schoolLabel(s)} · ${s.ver || "버전 없음"}`;

/** 대학별 화면으로 바꾼다. @param {number} [id] 이름을 검색어로 넣을 대학 */
async function openSchoolView(id) {
  // 표의 대학 이름에 포커스가 남으면 따라가기가 편집 중으로 알고 다시 그리기를 미룬다
  if (document.activeElement) document.activeElement.blur();
  closeColMenu();
  closeTabMenu();
  closeHistory();
  const sv = APP.school;
  sv.on = true;
  if (id) sv.pick = id;
  document.getElementById("svArchived").checked = sv.archived;
  renderTabs();
  writeUrl();
  renderSchoolMatrix();
  await loadSchoolView();
}

function setSchoolArchived(on) {
  APP.school.archived = on;
  loadSchoolView();
}

function setSchoolFilter(value) {
  APP.school.filter = value;
  renderSchoolMatrix();
}

/** @param {string|number} key name·ver·left 또는 시트 id */
function setSchoolSort(key) {
  const sv = APP.school;
  const first = key === "left" ? -1 : 1;
  const found = sv.sort.find((s) => s.key === key);
  if (!found) sv.sort.push({ key, dir: first });
  else if (found.dir === first) found.dir = -first;
  else sv.sort = sv.sort.filter((s) => s !== found);
  renderSchoolMatrix();
}

/* 할일 열은 단계 순서(미조치 → … → 해당없음)로 정렬한다 */
function schoolSortValue(s, key) {
  if (key === "name") return schoolLabel(s);
  if (key === "ver") return s.ver;
  if (key === "left") return schoolLeft(s);
  const cell = s.byId.get(key);
  const sheet = APP.sheets.find((x) => x.id === key);
  return cell && sheet ? sheet.stages.indexOf(cell.status) : 99;
}

function sortSchools(rows) {
  const sort = APP.school.sort;
  if (!sort.length) return rows;
  return rows.slice().sort((a, b) => {
    for (const { key, dir } of sort) {
      const x = schoolSortValue(a, key);
      const y = schoolSortValue(b, key);
      const c = typeof x === "number" ? x - y : String(x).localeCompare(String(y), "ko", { numeric: true });
      if (c) return c * dir;
    }
    return 0;
  });
}

async function loadSchoolView() {
  const sv = APP.school;
  const seq = ++sv.seq;
  let list;
  try {
    list = await api("/schools" + (sv.archived ? "?all=1" : ""));
  } catch (e) {
    if (seq === sv.seq && e.message !== "unauthenticated") showToast(e.message);
    return;
  }
  if (seq !== sv.seq) return;
  list.forEach((s) => { s.byId = new Map(s.sheets.map((c) => [c.id, c])); });
  sv.list = list;
  const picked = list.find((s) => s.school_id === sv.pick);
  if (picked) document.getElementById("svQ").value = picked.name;
  sv.pick = null;
  renderSchoolMatrix();
}

/* 표의 열이 될 탭 목록. 순서는 탭 줄과 같다(즐겨찾기 먼저) */
function schoolColumns() {
  const shown = APP.sheets.filter((s) => APP.school.archived || !isArchived(s));
  return shown.filter((s) => s.favorite).concat(shown.filter((s) => !s.favorite));
}

function renderSchoolMatrix() {
  const sv = APP.school;
  const head = document.getElementById("mxHead");
  const body = document.getElementById("mxBody");
  if (!sv.list) {
    head.innerHTML = "";
    body.innerHTML = `<tr><td class="none">불러오는 중…</td></tr>`;
    return;
  }

  const counts = { "": sv.list.length, left: sv.list.filter((s) => schoolLeft(s) > 0).length };
  counts.clear = counts[""] - counts.left;
  document.getElementById("svFilter").innerHTML = SCHOOL_FILTERS.map(([value, label]) => `<button type="button"
    class="chip pick${sv.filter === value ? " on" : ""}" onclick="setSchoolFilter('${value}')">${label} <span class="n">${counts[value]}</span></button>`).join("");

  const cols = schoolColumns().filter((c) => sv.list.some((s) => s.byId.has(c.id)));
  const at = (key) => sv.sort.findIndex((s) => s.key === key);
  const sorted = (key) => (at(key) >= 0 ? " sorted" : "");
  const arrow = (key) => {
    const i = at(key);
    return `<span class="arrow">${i < 0 ? "" : (sv.sort[i].dir > 0 ? "▲" : "▼") + (sv.sort.length > 1 ? i + 1 : "")}</span>`;
  };
  const tip = "누를 때마다 오름차순 → 내림차순 → 정렬에서 빠짐. 여러 열을 누르면 누른 순서대로 정렬 기준이 됨";
  head.innerHTML = `<tr>
    <th class="c-name${sorted("name")}" onclick="setSchoolSort('name')" title="${tip}">대학 ${arrow("name")}</th>
    <th class="c-ver${sorted("ver")}" onclick="setSchoolSort('ver')" title="${tip}">버전 ${arrow("ver")}</th>
    ${cols.map((c) => `<th class="mx-col${sorted(c.id)}" onclick="setSchoolSort(${c.id})" title="단계 순서로 정렬. ${tip}">
      ${isArchived(c) ? "📦 " : ""}${lockMark(c)}${esc(c.title)} ${arrow(c.id)}
      <span class="n">${c.done}/${c.target} <button type="button" class="mx-go" onclick="event.stopPropagation(); selectSheet(${c.id})" title="이 할일 탭으로">↗</button></span></th>`).join("")}
    <th class="mx-left${sorted("left")}" onclick="setSchoolSort('left')" title="누를 때마다 많은 순 → 적은 순 → 정렬에서 빠짐. 여러 열을 누르면 누른 순서대로 정렬 기준이 됨">남은 ${arrow("left")}</th>
  </tr>`;

  const q = document.getElementById("svQ").value.trim().toLowerCase();
  const rows = sortSchools(sv.list.filter((s) => (!q || schoolName(s).toLowerCase().includes(q))
    && (sv.filter !== "left" || schoolLeft(s) > 0)
    && (sv.filter !== "clear" || schoolLeft(s) === 0)));
  if (!rows.length) { body.innerHTML = `<tr><td class="none" colspan="${cols.length + 3}">조건에 맞는 대학이 없어요</td></tr>`; return; }

  body.innerHTML = rows.map((s) => `<tr>
    <td class="c-name">${esc(schoolLabel(s))}</td>
    <td class="c-ver">${esc(s.ver)}</td>
    ${cols.map((c) => {
      const cell = s.byId.get(c.id);
      if (!cell) return `<td class="mx-cell"></td>`;
      return `<td class="mx-cell ${rowClass(cell)}${cell.note ? " has-note" : ""}" onclick="goSchoolSheet(${c.id}, ${s.school_id})"
        oncontextmenu="openCellMenu(event, ${c.id}, ${s.school_id})"
        title="${esc(c.title)}${cell.note ? "\n" + esc(cell.note) : ""}\n우클릭: 단계 바꾸기">${esc(cell.status)}</td>`;
    }).join("")}
    <td class="mx-left">${schoolLeft(s) || ""}</td>
  </tr>`).join("");
}

/* 옮겨 간 탭에서 그 대학만 보이게 한다 */
async function goSchoolSheet(sheetId, schoolId) {
  const s = (APP.school.list || []).find((x) => x.school_id === schoolId);
  await selectSheet(sheetId);
  if (!s || APP.sheetId !== sheetId) return;
  const cell = s.byId.get(sheetId);
  if (cell && cell.status === APP.boot.status_excluded) APP.filters.status = new Set([cell.status]);
  APP.filters.ver = new Set([s.ver]);
  document.getElementById("q").value = s.name;
  renderStatusFilter();
  renderGrid();
}

/* 칸을 우클릭하면 그 자리에서 단계를 고른다 */
async function openCellMenu(e, sheetId, schoolId) {
  e.preventDefault();
  e.stopPropagation();
  closeHistory();
  closeColMenu();
  const x = e.clientX;
  const y = e.clientY;
  let school;
  try {
    school = await api(`/schools/${schoolId}` + (APP.school.archived ? "?all=1" : ""));
  } catch (err) {
    if (err.message !== "unauthenticated") showToast(err.message);
    return;
  }
  const cell = school.sheets.find((c) => c.id === sheetId);
  if (!cell) return;
  APP.menuCell = { sheetId, schoolId, stages: cell.stages };
  const menu = document.getElementById("colMenu");
  menu.innerHTML = `<div class="cm-title">${esc(schoolLabel(school))} · ${esc(cell.title)}</div><div class="cm-bulk">`
    + cell.stages.map((st, i) => `<button type="button" class="cm-st ${statusClass(st)}${st === cell.status ? " on" : ""}" onclick="setCellStage(${i})">${esc(st)}</button>`).join("")
    + `</div>`;
  menu.classList.add("open");
  menu.style.top = Math.max(8, Math.min(y, window.innerHeight - menu.offsetHeight - 8)) + "px";
  menu.style.left = Math.max(8, Math.min(x, window.innerWidth - menu.offsetWidth - 8)) + "px";
}

async function setCellStage(index) {
  const { sheetId, schoolId, stages } = APP.menuCell;
  closeColMenu();
  const before = APP.sheets.find((s) => s.id === sheetId);
  const wasComplete = before && isComplete(before);
  let res;
  try {
    res = await sendJSON("PUT", `/sheets/${sheetId}/cells`, { items: [{ school_id: schoolId, status: stages[index] }] });
  } catch (err) {
    if (err.message !== "unauthenticated") showToast(err.message);
    return;
  }
  syncCurrentSheet(res.sheet);
  renderTabs();
  await loadSchoolView();
  if (!wasComplete && isComplete(res.sheet)) celebrate(res.sheet.title);
}
