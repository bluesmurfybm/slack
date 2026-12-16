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

function toggleSchoolSort() {
  APP.school.sortLeft = !APP.school.sortLeft;
  renderSchoolMatrix();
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
  head.innerHTML = `<tr>
    <th class="c-name">대학</th>
    <th class="c-ver">버전</th>
    ${cols.map((c) => `<th class="mx-col" onclick="selectSheet(${c.id})" title="이 할일 탭으로">
      ${isArchived(c) ? "📦 " : ""}${lockMark(c)}${esc(c.title)}<span class="n">${c.done}/${c.target}</span></th>`).join("")}
    <th class="mx-left${sv.sortLeft ? " sorted" : ""}" onclick="toggleSchoolSort()" title="남은 할일이 많은 순으로">남은 <span class="arrow">${sv.sortLeft ? "▼" : ""}</span></th>
  </tr>`;

  const q = document.getElementById("svQ").value.trim().toLowerCase();
  let rows = sv.list.filter((s) => (!q || schoolName(s).toLowerCase().includes(q))
    && (sv.filter !== "left" || schoolLeft(s) > 0)
    && (sv.filter !== "clear" || schoolLeft(s) === 0));
  if (sv.sortLeft) rows = rows.slice().sort((a, b) => schoolLeft(b) - schoolLeft(a));
  if (!rows.length) { body.innerHTML = `<tr><td class="none" colspan="${cols.length + 3}">조건에 맞는 대학이 없어요</td></tr>`; return; }

  body.innerHTML = rows.map((s) => `<tr>
    <td class="c-name">${esc(schoolLabel(s))}</td>
    <td class="c-ver">${esc(s.ver)}</td>
    ${cols.map((c) => {
      const cell = s.byId.get(c.id);
      if (!cell) return `<td class="mx-cell"></td>`;
      return `<td class="mx-cell ${rowClass(cell)}${cell.note ? " has-note" : ""}" onclick="goSchoolSheet(${c.id}, ${s.school_id})"
        title="${esc(c.title)}${cell.note ? "\n" + esc(cell.note) : ""}">${esc(cell.status)}</td>`;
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
