const isArchived = (s) => !!s.archived_at;
const activeSheets = () => APP.sheets.filter((s) => !isArchived(s));
const archivedSheets = () => APP.sheets.filter(isArchived);

const lockMark = (s) => (s.visibility === "members" ? "🔒 " : "");

function renderTabs() {
  // 보관한 탭은 줄에 넣지 않는다. 다만 보관한 것을 보는 중이면 그것만 끝에 노란 탭으로 보인다.
  const cur = currentSheet();
  const bySchool = APP.school.on;
  const active = activeSheets();
  const shown = active.filter((s) => s.favorite).concat(active.filter((s) => !s.favorite), cur && isArchived(cur) ? [cur] : []);
  const tab = (s) => {
    const complete = isComplete(s);
    const on = s.id === APP.sheetId && !bySchool;
    const archived = isArchived(s);
    return `<div class="tab${on ? " on" : ""}${complete ? " complete" : ""}${s.favorite ? " fav" : ""}${archived ? " archived" : ""}" data-sheet="${s.id}">
      <button type="button" class="tab-main" onclick="selectSheet(${s.id})">${archived ? "📦 " : ""}${lockMark(s)}${esc(s.title)} <span class="n">${s.done}/${s.target}</span></button>
      <button type="button" class="tab-fav${s.favorite ? " on" : ""}" onclick="toggleFavorite(${s.id})" aria-label="즐겨찾기" aria-pressed="${s.favorite ? "true" : "false"}" title="즐겨찾기">${s.favorite ? "★" : "☆"}</button>
      <button type="button" class="tab-more" onclick="openTabMenu(event, ${s.id})" aria-label="${esc(s.title)} 메뉴" title="메뉴">⋮</button>
    </div>`;
  };
  const has = APP.sheets.length > 0;
  const schoolTab = has ? `<button type="button" class="tab school${bySchool ? " on" : ""}" onclick="openSchoolView()"
    title="대학 하나를 골라 모든 할일의 상태를 봅니다">🏫 대학별</button>` : "";
  document.getElementById("tabs").innerHTML = schoolTab + shown.map(tab).join("")
    + `<button type="button" class="tab add" onclick="openSheetForm()" title="새 할일">+</button>`;

  const nArchived = archivedSheets().length;
  const box = document.getElementById("archiveBtn");
  box.querySelector(".n").textContent = nArchived;
  box.classList.toggle("empty", !nArchived);

  document.getElementById("emptyAll").style.display = has ? "none" : "block";
  document.getElementById("sheetArea").style.display = has && APP.sheetId && !bySchool ? "block" : "none";
  document.getElementById("schoolArea").style.display = has && bySchool ? "" : "none";
  document.body.classList.toggle("by-school", has && bySchool);
  document.getElementById("csvBtn").style.display = has && APP.sheetId && !bySchool ? "" : "none";
}

async function selectSheet(id, fromUrl) {
  APP.school.on = false;
  APP.sheetId = id;
  APP.filters = { ver: null, status: null };
  closeColMenu();
  closeTabMenu();
  closeArchive();
  closeHistory();
  document.getElementById("q").value = "";
  if (fromUrl) readUrl();
  writeUrl();
  renderTabs();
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
  if (typeof resetSyncCountdown === "function") resetSyncCountdown();
}

function syncCurrentSheet(detail) {
  const i = APP.sheets.findIndex((s) => s.id === detail.id);
  const sheet = { ...detail };
  delete sheet.rows;
  if (i >= 0) APP.sheets[i] = sheet; else APP.sheets.push(sheet);
}

function dropMissingSheet(id) {
  if (!APP.sheets.some((s) => s.id === id)) return;
  APP.sheets = APP.sheets.filter((s) => s.id !== id);
  showToast("없는 시트입니다");
  if (document.getElementById("archiveOverlay").classList.contains("open")) renderArchive();
  if (APP.sheetId !== id) { renderTabs(); return; }
  APP.sheetId = null;
  APP.rows = [];
  const next = activeSheets()[0];
  if (next) selectSheet(next.id);
  else { history.replaceState(null, "", location.pathname); renderTabs(); }
}

function renderSheet() {
  const s = currentSheet();
  if (!s) return;
  renderTabs();
  const desc = document.getElementById("sheetDesc");
  desc.textContent = s.description || "설명 없음";
  desc.classList.toggle("blank", !s.description);

  const note = document.getElementById("archivedNote");
  note.style.display = isArchived(s) ? "" : "none";
  if (isArchived(s)) note.querySelector(".an-sub").textContent = `${s.archived_at.slice(0, 16)} 에 보관한 할일입니다. 보관한 채로 보고 고칠 수 있습니다.`;

  const pct = percentOf(s);
  document.getElementById("progressBar").style.width = pct + "%";
  const excluded = s.counts[APP.boot.status_excluded];
  document.getElementById("progressText").textContent =
    `완료 ${s.done} / 대상 ${s.target} (${pct}%)` + (excluded ? ` · 해당없음 ${excluded}` : "");

  renderStatusFilter();
  renderGrid();
}

/* ---------- 탭 메뉴 (⋮) ---------- */

function openTabMenu(e, id) {
  e.stopPropagation();
  closeColMenu();
  closeHistory();
  const s = APP.sheets.find((x) => x.id === id);
  if (!s) return;
  APP.menuSheetId = id;
  const menu = document.getElementById("tabMenu");
  menu.innerHTML = `<div class="cm-title">${esc(s.title)}</div>
    <button type="button" class="cm-item" onclick="closeTabMenu(); openSheetForm(${id})">✎ 이름·설명 수정</button>
    <button type="button" class="cm-item" onclick="closeTabMenu(); copySheetLink(${id})">🔗 링크 복사</button>
    <button type="button" class="cm-item" onclick="closeTabMenu(); openAccessForm(${id})">🔒 공개 범위</button>
    <button type="button" class="cm-item" onclick="closeTabMenu(); setArchived(${id}, ${isArchived(s) ? "false" : "true"})">${isArchived(s) ? "📂 보관함에서 꺼내기" : "📦 보관"}</button>
    <div class="cm-sep"></div>
    <button type="button" class="cm-item danger" onclick="closeTabMenu(); askDeleteSheet(${id})">🗑 삭제</button>`;
  const at = e.currentTarget.getBoundingClientRect();
  menu.classList.add("open");
  menu.style.top = at.bottom + 4 + "px";
  menu.style.left = Math.max(8, Math.min(at.left, window.innerWidth - menu.offsetWidth - 8)) + "px";
}

function closeTabMenu() {
  APP.menuSheetId = null;
  document.getElementById("tabMenu").classList.remove("open");
}

document.getElementById("tabMenu").addEventListener("click", (e) => e.stopPropagation());
document.addEventListener("click", () => { if (APP.menuSheetId) closeTabMenu(); });

/* ---------- 보관 ---------- */

async function setArchived(id, archived) {
  let detail;
  try {
    detail = await sendJSON("PUT", `/sheets/${id}`, { archived });
  } catch (e) {
    showToast(e.message);
    return;
  }
  syncCurrentSheet(detail);
  showToast(archived ? `"${detail.title}" 을(를) 보관했습니다` : `"${detail.title}" 을(를) 꺼냈습니다`);
  if (archived && APP.sheetId === id) {
    // 보고 있던 탭을 보관하면 남은 탭 중 첫 번째로 옮긴다
    const next = activeSheets()[0];
    if (next) await selectSheet(next.id);
    else { APP.sheetId = null; APP.rows = []; history.replaceState(null, "", location.pathname); renderTabs(); }
  } else if (APP.sheetId === id) {
    renderSheet();
  } else {
    renderTabs();
  }
  if (document.getElementById("archiveOverlay").classList.contains("open")) renderArchive();
}

function openArchive() {
  closeTabMenu();
  renderArchive();
  document.getElementById("archiveOverlay").classList.add("open");
}
function closeArchive() {
  document.getElementById("archiveOverlay").classList.remove("open");
}

function renderArchive() {
  const list = archivedSheets().slice().sort((a, b) => natural(b.archived_at, a.archived_at));
  const el = document.getElementById("archiveList");
  if (!list.length) {
    el.innerHTML = `<div class="arc-none">보관한 할일이 없어요.<br>탭의 ⋮ 메뉴에서 <b>보관</b> 하면 여기에 모입니다.</div>`;
    return;
  }
  el.innerHTML = list.map((s) => {
    // 줄 어디를 눌러도 보관한 채로 그대로 본다(꺼내지 않는다). 단추 클릭은 줄 클릭으로 번지지 않게 막는다.
    return `<div class="arc-row${s.id === APP.sheetId ? " on" : ""}" onclick="selectSheet(${s.id})" title="보관한 채로 보기">
      <div class="arc-main">
        <button type="button" class="arc-title">${lockMark(s)}${esc(s.title)}</button>
        <div class="arc-sub">완료 ${s.done} / 대상 ${s.target} (${percentOf(s)}%) ·${esc(s.archived_at.slice(0, 16))} 보관</div>
      </div>
      <div class="arc-act" onclick="event.stopPropagation()">
        <button type="button" class="btn-mini primary" onclick="selectSheet(${s.id})">보기</button>
        <button type="button" class="btn-mini" onclick="copySheetLink(${s.id})" title="링크 복사">🔗</button>
        <button type="button" class="btn-mini" onclick="setArchived(${s.id}, false)">꺼내기</button>
        <button type="button" class="btn-mini danger" onclick="closeArchive(); askDeleteSheet(${s.id})">삭제</button>
      </div>
    </div>`;
  }).join("");
}

/* ---------- 이름·설명 ---------- */

function openSheetForm(id) {
  const s = id ? APP.sheets.find((x) => x.id === id) : null;
  APP.editingSheetId = s ? s.id : null;
  document.getElementById("sheetFormTitle").textContent = s ? "이름·설명 수정" : "새 할일";
  document.getElementById("f-title").value = s ? s.title : "";
  document.getElementById("f-desc").value = s ? s.description : "";
  const fixed = APP.boot.stages_fixed;
  APP.formStages = (s ? s.stages.slice(1, -1) : fixed).map((name) => ({ name, was: s ? name : null, fixed: fixed.includes(name) }));
  renderStageForm();
  document.getElementById("sheetOverlay").classList.add("open");
  document.getElementById("f-title").focus();
}
function closeSheetForm() {
  document.getElementById("sheetOverlay").classList.remove("open");
}

/* 기본 단계는 이름·순서를 바꿀 수 없고, 추가한 단계는 어디로든 옮기거나 지울 수 있다 */
function renderStageForm() {
  const last = APP.formStages.length - 1;
  document.getElementById("f-stages").innerHTML = APP.formStages.map((st, i) => `<div class="stage-row${st.fixed ? " fixed" : ""}">
    <input type="text" maxlength="20" value="${esc(st.name)}" ${st.fixed ? "readonly" : ""}
      oninput="APP.formStages[${i}].name = this.value" placeholder="단계 이름">
    ${st.fixed ? "" : `<button type="button" class="btn-mini" onclick="moveStage(${i}, -1)" ${i ? "" : "disabled"} aria-label="위로">↑</button>
    <button type="button" class="btn-mini" onclick="moveStage(${i}, 1)" ${i < last ? "" : "disabled"} aria-label="아래로">↓</button>
    <button type="button" class="btn-mini danger" onclick="removeStage(${i})" aria-label="지우기">×</button>`}
  </div>`).join("");
}
function addStage() {
  APP.formStages.push({ name: "", was: null, fixed: false });
  renderStageForm();
  document.querySelector("#f-stages .stage-row:last-child input").focus();
}
function moveStage(i, d) {
  const list = APP.formStages;
  [list[i], list[i + d]] = [list[i + d], list[i]];
  renderStageForm();
}
function removeStage(i) {
  APP.formStages.splice(i, 1);
  renderStageForm();
}

async function submitSheetForm() {
  const id = APP.editingSheetId;
  const body = {
    title: document.getElementById("f-title").value.trim(),
    description: document.getElementById("f-desc").value.trim(),
    stages: APP.formStages.map((st) => st.name.trim()),
  };
  if (!body.title) { showToast("이름을 입력해 주세요"); return; }
  if (id) {
    body.renames = Object.fromEntries(APP.formStages
      .filter((st) => st.was && !st.fixed && st.was !== st.name.trim())
      .map((st) => [st.was, st.name.trim()]));
  }
  try {
    const detail = id ? await sendJSON("PUT", `/sheets/${id}`, body) : await sendJSON("POST", "/sheets", body);
    syncCurrentSheet(detail);
    closeSheetForm();
    if (!id) await selectSheet(detail.id);
    else if (id === APP.sheetId) await reloadRows();
    else renderTabs();
    if (document.getElementById("archiveOverlay").classList.contains("open")) renderArchive();
  } catch (e) {
    showToast(e.message);
  }
}

/* ---------- 삭제 ---------- */

function askDeleteSheet(id) {
  const s = APP.sheets.find((x) => x.id === id);
  if (!s) return;
  APP.deletingSheetId = id;
  document.getElementById("confirmText").textContent = `"${s.title}" 과(와) 대학별 상태·메모가 모두 지워집니다.`;
  document.getElementById("confirmOverlay").classList.add("open");
}
function closeConfirm() {
  APP.deletingSheetId = null;
  document.getElementById("confirmOverlay").classList.remove("open");
}

async function deleteSheet() {
  const id = APP.deletingSheetId;
  if (!id) return;
  try {
    await api(`/sheets/${id}`, { method: "DELETE" });
  } catch (e) {
    showToast(e.message);
    return;
  }
  closeConfirm();
  APP.sheets = APP.sheets.filter((s) => s.id !== id);
  if (APP.sheetId === id) {
    APP.sheetId = null;
    APP.rows = [];
    const next = activeSheets()[0];
    if (next) await selectSheet(next.id);
    else { history.replaceState(null, "", location.pathname); renderTabs(); }
  } else {
    renderTabs();
  }
  if (document.getElementById("archiveOverlay").classList.contains("open")) renderArchive();
}

/* ---------- 즐겨찾기 ---------- */

async function toggleFavorite(id) {
  const s = APP.sheets.find((x) => x.id === id);
  if (!s) return;
  let res;
  try {
    res = await sendJSON("PUT", `/sheets/${id}/favorite`, { favorite: !s.favorite });
  } catch (e) {
    if (e.status === 404) dropMissingSheet(id);
    else if (e.message !== "unauthenticated") showToast(e.message);
    return;
  }
  const cur = APP.sheets.find((x) => x.id === id);
  if (cur) cur.favorite = res.favorite;
  renderTabs();
}

/* ---------- 공개 범위 ---------- */

async function openAccessForm(id) {
  let detail, members;
  try {
    [detail, members] = await Promise.all([api(`/sheets/${id}`), api("/members")]);
  } catch (e) {
    if (e.status === 404) dropMissingSheet(id);
    else if (e.message !== "unauthenticated") showToast(e.message);
    return;
  }
  const me = APP.boot.me.email.toLowerCase();
  const known = new Set(members.map((m) => m.email.toLowerCase()));
  APP.access = {
    id,
    visibility: detail.visibility,
    me,
    members,
    emails: new Set(detail.viewers.map((v) => v.email.toLowerCase()).filter((e) => known.has(e))),
  };
  document.getElementById("accessTitle").textContent = `공개 범위 · ${detail.title}`;
  document.getElementById("accessQ").value = "";
  renderAccessForm();
  document.getElementById("accessOverlay").classList.add("open");
}
function closeAccessForm() {
  APP.access = null;
  document.getElementById("accessOverlay").classList.remove("open");
}

function setAccessVisibility(visibility) {
  const a = APP.access;
  if (!a) return;
  a.visibility = visibility;
  if (visibility === "members" && !a.emails.size) {
    a.emails.add(a.me);
    a.members.filter((m) => m.bot).forEach((m) => a.emails.add(m.email.toLowerCase()));
  }
  renderAccessForm();
}

function toggleAccessEmail(email, on) {
  if (!APP.access) return;
  if (on) APP.access.emails.add(email.toLowerCase()); else APP.access.emails.delete(email.toLowerCase());
}

function renderAccessForm() {
  const a = APP.access;
  document.querySelectorAll("#accessOverlay input[name=accessVis]").forEach((r) => { r.checked = r.value === a.visibility; });
  document.getElementById("accessPick").style.display = a.visibility === "members" ? "" : "none";
  if (a.visibility === "members") renderAccessList();
}

function renderAccessList() {
  const a = APP.access;
  if (!a) return;
  const q = document.getElementById("accessQ").value.trim().toLowerCase();
  const rows = a.members.filter((m) => !q || m.name.toLowerCase().includes(q) || m.email.toLowerCase().includes(q));
  document.getElementById("accessList").innerHTML = rows.length ? rows.map((m) => {
    const email = m.email.toLowerCase();
    const self = email === a.me;
    return `<label class="ac-row">
      <input type="checkbox" data-email="${esc(m.email)}" ${self || a.emails.has(email) ? "checked" : ""} ${self ? "disabled" : ""}
        onchange="toggleAccessEmail(this.dataset.email, this.checked)">
      <span class="ac-name">${esc(m.name)}${m.bot ? ` <span class="ac-bot">봇</span>` : ""}</span>
      <span class="ac-mail">${esc(m.email)}</span>
    </label>`;
  }).join("") : `<div class="arc-none">찾는 사람이 없어요.</div>`;
}

async function submitAccessForm() {
  const a = APP.access;
  if (!a) return;
  const body = { visibility: a.visibility };
  if (a.visibility === "members") body.viewers = [...new Set([...a.emails, a.me])];
  let detail;
  try {
    detail = await sendJSON("PUT", `/sheets/${a.id}`, body);
  } catch (e) {
    if (e.status === 404) { closeAccessForm(); dropMissingSheet(a.id); }
    else if (e.message !== "unauthenticated") showToast(e.message);
    return;
  }
  const id = a.id;
  syncCurrentSheet(detail);
  closeAccessForm();
  showToast("공개 범위를 바꿨습니다");
  if (id === APP.sheetId) renderSheet(); else renderTabs();
  if (document.getElementById("archiveOverlay").classList.contains("open")) renderArchive();
}
