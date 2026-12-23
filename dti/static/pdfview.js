const PDFV_VERSION = "6.5.438";
const PDFV_DIR = "static/pdfjs/";
const PDFV_MAX_PIXELS = 8000000; // iPad 캔버스 한도(약 16.7M 픽셀)보다 낮게 잡는다
const PDFV_SWIPE_MIN = 50;

const PDFV = {
  session: 0,
  loading: null,
  doc: null,
  num: 1,
  seq: 0,
  task: null,
  observer: null,
  frame: 0,
  fit: "",
  swipedAt: 0,
  touch: null,
};

let PDFV_LIB = null;

// import() 는 상대 주소를 문서가 아니라 이 스크립트 위치 기준으로 읽으므로 절대 주소로 바꾼다
const pdfvURL = (path) => new URL(path, document.baseURI).href;

async function pdfvLoadLib() {
  if (!PDFV_LIB) {
    PDFV_LIB = await import(pdfvURL(`${DTI_BASE}${PDFV_DIR}pdf.min.js?v=${PDFV_VERSION}`));
    PDFV_LIB.GlobalWorkerOptions.workerSrc = pdfvURL(`${DTI_BASE}${PDFV_DIR}pdf.worker.min.js?v=${PDFV_VERSION}`);
  }
  return PDFV_LIB;
}

async function pdfvOpen(body, src) {
  pdfvClose();
  const session = ++PDFV.session;

  body.classList.add("pdf");
  body.innerHTML = `<canvas class="pdfv-canvas"></canvas>
    <div class="pdfv-bar">
      <button type="button" class="pdfv-prev" onclick="pdfvGo(-1)" title="이전 쪽" disabled>‹</button>
      <span class="pdfv-pos"></span>
      <button type="button" class="pdfv-next" onclick="pdfvGo(1)" title="다음 쪽" disabled>›</button>
    </div>
    <div class="pdfv-msg">불러오는 중…</div>`;

  try {
    const lib = await pdfvLoadLib();
    if (session !== PDFV.session) return;
    const dir = pdfvURL(DTI_BASE + PDFV_DIR);
    PDFV.loading = lib.getDocument({
      url: pdfvURL(src),
      withCredentials: true,
      cMapUrl: dir + "cmaps/",
      cMapPacked: true,
      standardFontDataUrl: dir + "standard_fonts/",
      wasmUrl: dir + "wasm/",
      iccUrl: dir + "iccs/",
    });
    const doc = await PDFV.loading.promise;
    if (session !== PDFV.session) return;
    PDFV.doc = doc;
  } catch (e) {
    if (session !== PDFV.session) return;
    pdfvMessage("PDF 를 불러오지 못했어요. 새 탭이나 내려받기로 열어 보세요.");
    return;
  }

  pdfvMessage("");
  PDFV.num = 1;
  PDFV.fit = "";
  pdfvSyncBar();
  PDFV.observer = new ResizeObserver(pdfvQueueDraw);
  PDFV.observer.observe(body);
  document.addEventListener("keydown", pdfvKeydown);
  document.addEventListener("keyup", pdfvKeyup);
  body.addEventListener("touchstart", pdfvTouchStart, { passive: true });
  body.addEventListener("touchend", pdfvTouchEnd);
  pdfvDraw();
}

function pdfvClose() {
  PDFV.session++;
  PDFV.seq++;
  cancelAnimationFrame(PDFV.frame);
  if (PDFV.task) PDFV.task.cancel();
  PDFV.task = null;
  if (PDFV.loading) PDFV.loading.destroy();
  PDFV.loading = null;
  PDFV.doc = null;
  if (PDFV.observer) PDFV.observer.disconnect();
  PDFV.observer = null;
  document.removeEventListener("keydown", pdfvKeydown);
  document.removeEventListener("keyup", pdfvKeyup);
  const body = document.getElementById("viewBody");
  body.removeEventListener("touchstart", pdfvTouchStart);
  body.removeEventListener("touchend", pdfvTouchEnd);
  body.classList.remove("pdf");
}

function pdfvMessage(text) {
  const msg = document.querySelector("#viewBody .pdfv-msg");
  if (!msg) return;
  msg.textContent = text;
  msg.style.display = text ? "" : "none";
}

function pdfvQueueDraw() {
  cancelAnimationFrame(PDFV.frame);
  PDFV.frame = requestAnimationFrame(() => {
    const body = document.getElementById("viewBody");
    // 같은 크기에서 다시 그리면 깜빡이기만 한다
    if (PDFV.doc && PDFV.fit !== `${body.clientWidth}x${body.clientHeight}`) pdfvDraw();
  });
}

function pdfvGo(step) {
  if (!PDFV.doc) return;
  pdfvShow(PDFV.num + step);
}

function pdfvShow(n) {
  const num = Math.min(Math.max(n, 1), PDFV.doc.numPages);
  if (num === PDFV.num && PDFV.fit) return;
  PDFV.num = num;
  pdfvSyncBar();
  pdfvDraw();
}

async function pdfvDraw() {
  const doc = PDFV.doc;
  const seq = ++PDFV.seq;
  const body = document.getElementById("viewBody");
  const canvas = body.querySelector(".pdfv-canvas");

  PDFV.fit = `${body.clientWidth}x${body.clientHeight}`;

  // 같은 캔버스에 render() 가 겹치면 오류가 나므로 앞 작업의 취소가 끝난 뒤에 그린다
  if (PDFV.task) {
    PDFV.task.cancel();
    await PDFV.task.promise.catch(() => {});
  }
  if (seq !== PDFV.seq) return;

  try {
    const page = await doc.getPage(PDFV.num);
    if (seq !== PDFV.seq) return;

    const style = getComputedStyle(body);
    const w = body.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
    const h = body.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom);
    const base = page.getViewport({ scale: 1 });
    const scale = Math.max(Math.min(w / base.width, h / base.height), 0.01);
    const cssW = Math.max(Math.floor(base.width * scale), 1);
    const cssH = Math.max(Math.floor(base.height * scale), 1);
    const ratio = Math.min(window.devicePixelRatio || 1, Math.sqrt(PDFV_MAX_PIXELS / (cssW * cssH)));
    const viewport = page.getViewport({ scale: scale * ratio });

    canvas.width = Math.floor(viewport.width);
    canvas.height = Math.floor(viewport.height);
    canvas.style.width = `${cssW}px`;
    canvas.style.height = `${cssH}px`;

    const task = page.render({ canvas, viewport });
    PDFV.task = task;
    await task.promise;
    if (seq === PDFV.seq) pdfvMessage("");
  } catch (e) {
    if (e && e.name === "RenderingCancelledException") return;
    if (seq === PDFV.seq) pdfvMessage("이 쪽을 그리지 못했어요.");
  }
}

function pdfvSyncBar() {
  const pos = document.querySelector("#viewBody .pdfv-pos");
  if (pos) pos.textContent = `${PDFV.num} / ${PDFV.doc.numPages}`;
  document.querySelector("#viewBody .pdfv-prev").disabled = PDFV.num <= 1;
  document.querySelector("#viewBody .pdfv-next").disabled = PDFV.num >= PDFV.doc.numPages;
}

// 발표 클리커는 PageUp/PageDown 을 보낸다
const PDFV_KEYS = {
  ArrowRight: 1, PageDown: 1, " ": 1,
  ArrowLeft: -1, PageUp: -1,
};

function pdfvKeydown(e) {
  if (!PDFV.doc || !document.getElementById("viewOverlay").classList.contains("open")) return;
  if (e.ctrlKey || e.altKey || e.metaKey) return;
  if (e.target.closest && e.target.closest("input, textarea, select")) return;

  let step = PDFV_KEYS[e.key];
  if (step !== undefined && e.key === " " && e.shiftKey) step = -1;

  if (step !== undefined) pdfvGo(step);
  else if (e.key === "Home") pdfvShow(1);
  else if (e.key === "End") pdfvShow(PDFV.doc.numPages);
  else return;

  // 포커스가 ‹ › 나 전체화면 버튼에 남아 있으면 Space 가 그 버튼까지 눌러 버린다
  e.preventDefault();
  if (document.activeElement && document.activeElement.closest("#viewOverlay")) document.activeElement.blur();
}

function pdfvKeyup(e) {
  if (PDFV.doc && e.key === " ") e.preventDefault();
}

function pdfvTouchStart(e) {
  const t = e.touches[0];
  PDFV.touch = e.touches.length === 1 ? { x: t.clientX, y: t.clientY } : null;
}

function pdfvTouchEnd(e) {
  const start = PDFV.touch;
  PDFV.touch = null;
  if (!start || !PDFV.doc) return;
  const t = e.changedTouches[0];
  const dx = t.clientX - start.x;
  const dy = t.clientY - start.y;
  if (Math.abs(dx) < PDFV_SWIPE_MIN || Math.abs(dx) < Math.abs(dy) * 1.5) return;
  PDFV.swipedAt = Date.now();
  pdfvGo(dx < 0 ? 1 : -1);
}

// 왼쪽·오른쪽 30% 를 탭하면 쪽을 넘기고 true, 가운데면 false 를 돌려준다
function pdfvTap(e) {
  if (!PDFV.doc) return false;
  // 스와이프 끝에 따라오는 click 은 삼킨다
  if (Date.now() - PDFV.swipedAt < 400) return true;
  const rect = document.getElementById("viewBody").getBoundingClientRect();
  const x = (e.clientX - rect.left) / rect.width;
  if (x < 0.3) pdfvGo(-1);
  else if (x > 0.7) pdfvGo(1);
  else return false;
  return true;
}
