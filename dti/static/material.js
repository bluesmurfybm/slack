let MAT_ID = null;
let MAT_SLOT = "material";
let MAT_MODE = "file";

// 슬롯 이름은 서버의 컬럼 접두어이자 API 경로다 (features/material/router.py)
const SLOTS = {
  scan: { label: "스캔한 아티클 원본", icon: "📄", hint: "PDF · 이미지" },
  material: { label: "발표용 자료", icon: "📊", hint: "PPTX · PDF · 키노트" },
};

const IMAGE_RE = /\.(png|jpe?g|gif|webp|bmp)$/i;
const PDF_RE = /\.pdf$/i;

// 한 칸에 여러 건이 들어간다. material_* 는 첫 자료에서 파생된 값이라 정렬·배지에만 쓴다
const slotList = (t, slot) => t[`${slot}s`] || [];
const matName = (m) => m.name || (m.kind === "link" ? "링크" : "파일");

function canManageMaterial(t) {
  const mine = t.presenter_email && t.presenter_email === APP.me.email;
  return mine || (APP.me.is_admin && APP.view.mode === "admin");
}

const CHIP_LIMIT = 2;

function materialChips(t) {
  const all = Object.keys(SLOTS).flatMap(s => slotList(t, s).map(m => ({ slot: s, m })));
  const chips = all.slice(0, CHIP_LIMIT).map(({ slot, m }) => {
    const icon = m.kind === "link" ? "🔗" : SLOTS[slot].icon;
    return `<button class="chip material" onclick="openViewer(${t.id},'${slot}',${m.id})"
      title="${SLOTS[slot].label} — ${esc(matName(m))}">${icon} ${esc(matName(m))}</button>`;
  });

  const rest = all.length - chips.length;
  if (rest > 0) {
    chips.push(`<button class="chip material more" onclick="openDrawer(${t.id})"
      title="자료 ${all.length}건 전체 보기">+${rest}</button>`);
  }
  return chips.join("");
}

function matRow(t, slot, m) {
  const icon = m.kind === "link" ? "🔗" : SLOTS[slot].icon;
  const sub = m.kind === "link" ? (m.url || "링크") : "파일";
  return `<li class="mat-row">
    <span class="ic">${icon}</span>
    <button class="t" onclick="openViewer(${t.id},'${slot}',${m.id})" title="열기">
      <b>${esc(matName(m))}</b><span>${esc(sub)}</span>
    </button>
    <button class="mat-x" onclick="detachMaterial(${m.id})" title="삭제">✕</button>
  </li>`;
}

function matListHTML(t, slot) {
  const list = slotList(t, slot);
  if (!list.length) {
    return `<div class="mat-empty">
      <b>아직 올린 자료가 없습니다</b><span>${SLOTS[slot].hint}</span>
    </div>`;
  }
  return `<div class="mat-count">올린 자료 ${list.length}건</div>
    <ul class="mat-list">${list.map(m => matRow(t, slot, m)).join("")}</ul>`;
}

function renderMatList() {
  const t = APP.topics.find(x => x.id === MAT_ID);
  document.getElementById("matList").innerHTML = t ? matListHTML(t, MAT_SLOT) : "";
}
function openMaterial(id, slot = "material") {
  const t = APP.topics.find(x => x.id === id);
  if (!t) return;
  MAT_ID = id;
  MAT_SLOT = slot;
  document.getElementById("matTitle").textContent = SLOTS[slot].label;
  renderMatList();
  clearMatForm();
  setMatMode("file");
  document.getElementById("matOverlay").classList.add("open");
}

function clearMatForm() {
  document.getElementById("mat-fileinput").value = "";
  document.getElementById("mat-url").value = "";
  document.getElementById("mat-name").value = "";
  setPickedFiles(null);
}

function closeMaterial() {
  document.getElementById("matOverlay").classList.remove("open");
}

function setMatMode(m) {
  MAT_MODE = m;
  document.getElementById("mat-file").classList.toggle("on", m === "file");
  document.getElementById("mat-link").classList.toggle("on", m === "link");
  document.getElementById("mat-file-box").style.display = m === "file" ? "" : "none";
  document.getElementById("mat-link-box").style.display = m === "link" ? "" : "none";
}

async function submitMaterial() {
  const added = MAT_MODE === "link" ? await submitLink() : await submitFiles();
  if (!added) return;

  // 모달은 닫지 않는다 — 여러 건을 잇따라 올리는 게 흔하다
  await reload();
  renderMatList();
  clearMatForm();
}

async function submitLink() {
  const url = document.getElementById("mat-url").value.trim();
  if (!url) { showToast("주소를 넣어 주세요"); return 0; }
  try {
    await postJSON(`/magazineapi/topics/${MAT_ID}/${MAT_SLOT}/link`,
      { url, name: document.getElementById("mat-name").value.trim() });
    showToast("자료를 올렸습니다");
    return 1;
  } catch (e) { showToast(e.message); return 0; }
}

/** 하나씩 차례로 보낸다 — 한 건이 실패해도 나머지는 올라간다 */
async function submitFiles() {
  if (!PICKED_FILES.length) { showToast("파일을 골라 주세요"); return 0; }

  const failed = [];
  let done = 0;
  for (const file of PICKED_FILES) {
    const fd = new FormData();
    fd.append("file", file);
    try {
      await api(`/magazineapi/topics/${MAT_ID}/${MAT_SLOT}/file`, { method: "POST", body: fd });
      done++;
    } catch (e) { failed.push(`${file.name}: ${e.message}`); }
  }

  if (failed.length) showToast(failed.join(" / "));
  else showToast(done === 1 ? "자료를 올렸습니다" : `${done}개를 올렸습니다`);
  return done;
}

async function detachMaterial(mid) {
  try {
    await api(`/magazineapi/topics/${MAT_ID}/${MAT_SLOT}/${mid}`, { method: "DELETE" });
    showToast("자료를 삭제했습니다");
    await reload();
    renderMatList();
  } catch (e) { showToast(e.message); }
}
function openViewer(id, slot = "material", mid = null) {
  const t = APP.topics.find(x => x.id === id);
  if (!t) return;
  const list = slotList(t, slot);
  const m = mid === null ? list[0] : list.find(x => x.id === mid);
  if (!m) return;

  // 링크는 임베드를 막는 사이트가 많아 새 탭으로 연다.
  if (m.kind === "link") {
    window.open(m.url, "_blank", "noopener");
    return;
  }

  const name = matName(m);
  const src = dtiApiURL(`/magazineapi/topics/${id}/${slot}/${m.id}/download`);
  const body = document.getElementById("viewBody");
  pdfvClose();
  document.getElementById("viewName").textContent = name;
  document.getElementById("viewDownload").href = src;
  document.getElementById("viewNewTab").href = src;

  if (IMAGE_RE.test(name)) {
    body.innerHTML = `<img src="${src}" alt="${esc(name)}">`;
  } else if (PDF_RE.test(name)) {
    pdfvOpen(body, src);
  } else {
    body.innerHTML = `<div class="viewer-none">
        <div class="big">여기서는 미리 볼 수 없는 형식이에요</div>
        <div class="muted">${esc(name)}</div>
      </div>`;
  }
  document.getElementById("viewOverlay").classList.add("open");
  syncViewerFull();
}

const viewerEl = () => document.querySelector("#viewOverlay .viewer");
const fsElement = () => document.fullscreenElement || document.webkitFullscreenElement || null;
const fsEnabled = () => !!(document.fullscreenEnabled || document.webkitFullscreenEnabled);

// webkit 접두사 API 는 promise 를 돌려주지 않아 잠시 뒤 전체화면 요소로 성공 여부를 본다
function fsRequest(el) {
  return new Promise((resolve, reject) => {
    const req = el.requestFullscreen || el.webkitRequestFullscreen;
    const res = req.call(el);
    if (res && res.then) {
      res.then(resolve, reject);
      return;
    }
    setTimeout(() => (fsElement() === el ? resolve() : reject(new Error("fullscreen"))), 300);
  });
}

function fsExit() {
  const exit = document.exitFullscreen || document.webkitExitFullscreen;
  const res = exit.call(document);
  return res && res.then ? res.catch(() => {}) : Promise.resolve();
}

// 헤더째로 전체화면에 넣는다 — body 만 넣으면 전체화면에서 닫기·내려받기가 사라진다.
// 요소 전체화면이 없거나 거절되면(iPhone 등) .is-pseudo 로 화면을 덮어 흉내 낸다
function toggleViewerFull() {
  const v = viewerEl();
  if (v.classList.contains("is-pseudo")) {
    v.classList.remove("is-pseudo");
    syncViewerFull();
  } else if (fsElement()) {
    fsExit();
  } else if (fsEnabled()) {
    fsRequest(v).catch(() => {
      v.classList.add("is-pseudo");
      syncViewerFull();
    });
  } else {
    v.classList.add("is-pseudo");
    syncViewerFull();
  }
}

// ESC·F11 로 브라우저가 직접 빠져나갈 때도 클래스와 라벨이 틀어지지 않게 실제 전체화면 상태에서 다시 읽는다
function syncViewerFull() {
  const v = viewerEl();
  if (fsElement() === v) v.classList.remove("is-pseudo");
  const full = fsElement() === v || v.classList.contains("is-pseudo");
  v.classList.toggle("is-full", full);
  if (!full) v.classList.remove("show-head");
  document.getElementById("viewFull").textContent = full ? "전체화면 해제" : "전체화면";
  pdfvQueueDraw();
}
document.addEventListener("fullscreenchange", syncViewerFull);
document.addEventListener("webkitfullscreenchange", syncViewerFull);

// 전체화면에서 숨겨 둔 상단 바는 탭하거나 마우스를 움직이면 잠깐 내려온다
let VIEW_HEAD_TIMER = 0;

function showViewerHead(show) {
  const v = viewerEl();
  clearTimeout(VIEW_HEAD_TIMER);
  v.classList.toggle("show-head", show);
  if (!show) return;
  VIEW_HEAD_TIMER = setTimeout(() => {
    if (v.querySelector(".viewer-head").matches(":hover")) showViewerHead(true);
    else v.classList.remove("show-head");
  }, 3500);
}

function onViewerBodyClick(e) {
  if (e.target.closest(".pdfv-bar")) return;
  if (pdfvTap(e)) return;
  const v = viewerEl();
  if (v.classList.contains("is-full")) showViewerHead(!v.classList.contains("show-head"));
}

// 터치의 pointermove 까지 받으면 탭으로 숨긴 바가 다시 나오므로 mouse 만 본다
function onViewerPointerMove(e) {
  if (e.pointerType === "mouse" && viewerEl().classList.contains("is-full")) showViewerHead(true);
}

function onViewerEsc(e) {
  const v = viewerEl();
  if (e.key === "Escape" && v.classList.contains("is-pseudo")) toggleViewerFull();
}

function closeViewer() {
  const v = viewerEl();
  if (fsElement()) fsExit();
  v.classList.remove("is-pseudo", "is-full", "show-head");
  clearTimeout(VIEW_HEAD_TIMER);
  document.getElementById("viewOverlay").classList.remove("open");
  pdfvClose();
  document.getElementById("viewBody").innerHTML = "";
}

document.getElementById("viewBody").addEventListener("click", onViewerBodyClick);
viewerEl().addEventListener("pointermove", onViewerPointerMove);
document.addEventListener("keydown", onViewerEsc);

let PICKED_FILES = [];

function setPickedFiles(files) {
  PICKED_FILES = files ? Array.from(files) : [];
  const names = PICKED_FILES.map(f => f.name);
  document.getElementById("mat-filename").textContent =
    names.length === 0 ? "형식 제한 없음"
      : names.length === 1 ? names[0]
        : `${names.length}개 — ${names.join(", ")}`;
  document.getElementById("mat-drop").classList.toggle("has", names.length > 0);
}

function initDropzone() {
  const dz = document.getElementById("mat-drop");
  const input = document.getElementById("mat-fileinput");
  input.addEventListener("change", () => setPickedFiles(input.files));

  ["dragenter", "dragover"].forEach(ev => dz.addEventListener(ev, e => {
    e.preventDefault();
    dz.classList.add("over");
  }));
  ["dragleave", "dragend"].forEach(ev =>
    dz.addEventListener(ev, () => dz.classList.remove("over")));

  dz.addEventListener("drop", e => {
    e.preventDefault();
    dz.classList.remove("over");
    const files = e.dataTransfer && e.dataTransfer.files;
    if (files && files.length) { setMatMode("file"); setPickedFiles(files); }
  });

  ["dragover", "drop"].forEach(ev => window.addEventListener(ev, e => {
    if (!e.target.closest || !e.target.closest("#mat-drop")) e.preventDefault();
  }));
}

initDropzone();
