/* 잠금 화면과 본 화면이 함께 쓴다 */
const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
let lastUsed = Date.now();   // 서버가 마지막으로 잠금을 확인해 준 시각

const pending = new Set();

async function api(path, method = "GET", body) {
  // 이 둘은 로그인 번호를 바꾼다. 옛 번호로 보낸 요청이 남아 있으면 로그인이 풀린 것으로 답이 온다
  if (path === "lock/unlock" || path === "lock/register") await Promise.allSettled([...pending]);
  const sent = fetch("api.php?p=" + encodeURIComponent(path), {
    method,
    credentials: "same-origin",
    headers: { "X-Requested-With": "bluepulse", "Content-Type": "application/json" },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  pending.add(sent);
  const r = await sent.finally(() => pending.delete(sent));
  if (r.status === 401) {
    location.href = "../index.php";
    throw new Error("로그인이 필요합니다");
  }
  if (r.status === 423) {
    hideAndReload();
    return new Promise(() => {});   // 화면을 새로 여는 중이라 뒤이어 할 일이 없다
  }
  const data = await r.json().catch(() => ({}));
  if (!r.ok) throw new Error(data.detail || "요청이 실패했습니다");
  lastUsed = Date.now();
  return data;
}

/* 잠긴 뒤에는 이미 그려 둔 결과도 남기지 않는다 */
function hideAndReload() {
  document.body.replaceChildren();
  location.reload();
}

function say(text, bad = false) {
  const box = $($("drawer")?.open ? "drawerMsg" : "msg");   // 드로워가 열려 있으면 뒤 화면의 글은 가려진다
  box.textContent = text;
  box.className = bad ? "bad" : "";
}

const run = (fn) => async (e) => {
  e?.preventDefault?.();
  try {
    await fn(e);
  } catch (err) {
    say(err.message, true);
  }
};

/* ── 패스키 ── */

const toB64 = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf))).replaceAll("+", "-").replaceAll("/", "_").replace(/=+$/, "");
const fromB64 = (s) => Uint8Array.from(atob(s.replaceAll("-", "+").replaceAll("_", "/")), (c) => c.charCodeAt(0));
const withBytes = (list) => list.map((k) => ({ ...k, id: fromB64(k.id) }));

async function askDevice(fn) {
  if (!window.PublicKeyCredential) throw new Error("이 브라우저는 패스키를 지원하지 않습니다. 크롬이나 엣지에서 https 주소로 열어 주세요.");
  try {
    return await fn();
  } catch (e) {
    if (e.name === "InvalidStateError") throw new Error("이미 등록된 기기입니다.");
    if (e.name === "NotAllowedError") throw new Error("확인이 취소됐거나 시간이 지났습니다. 다시 눌러 주세요.");
    throw e;
  }
}

/* kind: unlock(열기) | approve(기기 추가 허락) */
async function confirmDevice(kind) {
  const o = await api("lock/options", "POST", { kind });
  const publicKey = { ...o, challenge: fromB64(o.challenge), allowCredentials: withBytes(o.allowCredentials) };
  const c = await askDevice(() => navigator.credentials.get({ publicKey }));
  await api("lock/unlock", "POST", {
    id: toB64(c.rawId),
    clientDataJSON: toB64(c.response.clientDataJSON),
    authenticatorData: toB64(c.response.authenticatorData),
    signature: toB64(c.response.signature),
  });
}

async function registerDevice(label) {
  const o = await api("lock/options", "POST", { kind: "register" });
  const publicKey = {
    ...o,
    challenge: fromB64(o.challenge),
    user: { ...o.user, id: fromB64(o.user.id) },
    excludeCredentials: withBytes(o.excludeCredentials),
  };
  const c = await askDevice(() => navigator.credentials.create({ publicKey }));
  await api("lock/register", "POST", {
    id: toB64(c.rawId),
    clientDataJSON: toB64(c.response.clientDataJSON),
    authenticatorData: toB64(c.response.getAuthenticatorData()),
    publicKey: toB64(c.response.getPublicKey() ?? new ArrayBuffer(0)),
    label,
  });
}
