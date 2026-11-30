const APP = {
  boot: PWC_BOOT,
  runs: [],
  settings: null,
  runId: null,
  run: null,          // 지금 탭의 회차 + rows
  status: null,       // 고른 상태 칩
  archive: false,     // 보관함을 보고 있는가
  schools: [],        // 설정·지금 실행의 대학 목록
};

async function api(path, opts) {
  const [p, qs] = String(path).split("?");
  const url = "api.php?p=" + encodeURIComponent(p) + (qs ? "&" + qs : "");
  const r = await fetch(url, Object.assign({ credentials: "same-origin" }, opts || {}));
  if (r.status === 401) {
    location.href = "../index.php?need_login=csmspwcycle";
    throw new Error("unauthenticated");
  }
  if (!r.ok) {
    let msg = "요청이 실패했습니다";
    try { msg = (await r.json()).detail || msg; } catch (e) { }
    throw new Error(msg);
  }
  return r.json();
}

const sendJSON = (method, path, body) => api(path, {
  method,
  headers: { "Content-Type": "application/json" },
  body: JSON.stringify(body || {}),
});

const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));

// 상태 이름 — 사전 점검 회차는 완료/실패 대신 변경 가능/변경 불가로 읽는다
const STATUS_ORDER = ["fail", "running", "wait", "ok", "excluded", "na", "none"];
function statusLabel(st, kind) {
  const check = kind === "check";
  return {
    wait: "대기", running: "진행 중", ok: check ? "변경 가능" : "완료", fail: check ? "변경 불가" : "실패",
    excluded: "제외", na: "서버 없음", none: "대상 없음",
  }[st] || st;
}

const KIND_LABEL = { auto: "자동", manual: "수동", check: "사전 점검" };
const ENV_LABEL = { dev: "테스트", ops: "운영", both: "테스트 + 운영" };

// 버전 순서 — 숫자로 견주고 빈 값(미분류)은 맨 뒤
const verCompare = (a, b) => (a === "" ? 1 : b === "" ? -1 : a.localeCompare(b, undefined, { numeric: true }));
const verLabel = (v) => (v === "" ? "미분류" : v);

const shortTime = (s) => (s ? s.slice(5, 16).replace("-", "/") : "");

function currentRun() {
  return APP.runs.find((r) => r.id === APP.runId) || null;
}

let toastT;
function showToast(m) {
  const el = document.getElementById("toast");
  el.textContent = m;
  el.classList.add("show");
  clearTimeout(toastT);
  toastT = setTimeout(() => el.classList.remove("show"), 2600);
}


// 확인 창 — 누르면 fn 을 한 번 부른다
let confirmFn = null;
function openConfirm(title, text, okLabel, fn) {
  document.getElementById("confirmTitle").textContent = title;
  document.getElementById("confirmText").textContent = text;
  const ok = document.getElementById("confirmOk");
  ok.textContent = okLabel || "확인";
  confirmFn = fn;
  ok.onclick = async () => {
    const f = confirmFn;
    closeConfirm();
    if (f) await f();
  };
  document.getElementById("confirmOverlay").classList.add("open");
}
function closeConfirm() {
  confirmFn = null;
  document.getElementById("confirmOverlay").classList.remove("open");
}
