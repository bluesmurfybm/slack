const REFRESH_MS = 20000;

// keep: 지금 보던 탭·거르기를 그대로 둔다(자동 새로고침, 조작 뒤)
async function loadRuns(keep) {
  let data;
  try {
    data = await api("/runs");
  } catch (e) {
    if (e.message !== "unauthenticated") showToast(e.message);
    return;
  }
  APP.runs = data.runs;
  APP.settings = data.settings;
  renderHeader();
  // 링크로 온 탭(?run=) → 보던 탭 → 가장 최근 회차
  const linked = parseInt(new URLSearchParams(location.search).get("run") || "", 10);
  const linkedRun = APP.runs.find((r) => r.id === linked);
  // 처음 열 때 링크의 회차가 보관함에 있으면 보관함을 연다. 보관함이 비면 회차 목록으로 돌아온다
  if (!keep && linkedRun && linkedRun.archived_at) APP.archive = true;
  if (APP.archive && !APP.runs.some((r) => r.archived_at)) APP.archive = false;
  const list = tabRuns();
  const want = list.find((r) => r.id === APP.runId) || list.find((r) => r.id === linked) || list[0];
  if (want) await selectRun(want.id, keep);
  else { APP.runId = null; APP.run = null; renderTabs(); }
}

const anyOverlayOpen = () => !!document.querySelector(".overlay.open");

// 진행 중인 회차가 있거나 작업기 상태를 보여야 하므로 주기적으로 받아 온다. 창을 띄워 둔 동안과 숨은 탭에서는 쉰다
setInterval(() => {
  if (document.hidden || anyOverlayOpen()) return;
  loadRuns(true);
}, REFRESH_MS);

document.addEventListener("keydown", (e) => {
  if (e.key === "Escape") { closeConfirm(); closeSettings(); closeRunForm(); }
});

loadRuns(false);
