const APP = {
  boot: SCHOOLTODO_BOOT,
  sheets: [],
  sheetId: null,
  rows: [],
  filters: { ver: null, status: null },
  menuCol: null,
  menuVer: null,
  menuCell: null,
  menuSheetId: null,
  historySchool: null,
  sort: defaultSort(),
  editingSheetId: null,
  deletingSheetId: null,
  access: null,
  school: { on: false, pick: null, list: null, archived: false, filter: "", sort: [], seq: 0 },
};

function defaultSort() {
  return [{ key: "ver", dir: 1 }];
}

async function api(path, opts) {
  const [p, qs] = String(path).split("?");
  const url = "api.php?p=" + encodeURIComponent(p) + (qs ? "&" + qs : "");
  const r = await fetch(url, Object.assign({ credentials: "same-origin" }, opts || {}));
  if (r.status === 401) {
    location.href = "../index.php?need_login=schooltodo";
    throw new Error("unauthenticated");
  }
  if (!r.ok) {
    let msg = "요청이 실패했습니다";
    try { msg = (await r.json()).detail || msg; } catch (e) { }
    const err = new Error(msg);
    err.status = r.status;
    throw err;
  }
  return r.json();
}

const sendJSON = (method, path, body) => api(path, {
  method,
  headers: { "Content-Type": "application/json" },
  body: JSON.stringify(body),
});

const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));

const STATUS_CLASS = { "미조치": "st-todo", "진행중": "st-doing", "개발반영": "st-dev", "운영반영": "st-done", "해당없음": "st-excluded" };
const statusClass = (st) => STATUS_CLASS[st] || "st-custom";
// 대학이 그 대학의 마지막 단계까지 갔으면 완료 색으로 보인다
const rowClass = (r) => (r.done ? "st-done" : statusClass(r.status));

function currentSheet() {
  return APP.sheets.find((s) => s.id === APP.sheetId) || null;
}

function percentOf(s) {
  return s.target ? Math.round((s.done / s.target) * 100) : 0;
}

let toastT;
function showToast(m) {
  const el = document.getElementById("toast");
  el.textContent = m;
  el.classList.add("show");
  clearTimeout(toastT);
  toastT = setTimeout(() => el.classList.remove("show"), 2200);
}

