async function loadSheets() {
  try {
    APP.sheets = await api("/sheets?all=1");   // 보관한 것까지 (보관함)
  } catch (e) {
    if (e.message !== "unauthenticated") showToast(e.message);
    return;
  }
  // 링크로 온 탭은 보관한 것이어도 연다. 아니면 보관하지 않은 첫 탭.
  const params = new URLSearchParams(location.search);
  const linked = parseInt(params.get("sheet") || "", 10);
  const school = parseInt(params.get("school") || "", 10);
  const bySchool = params.get("view") === "schools" || !isNaN(school);
  if (!isNaN(linked) && !APP.sheets.some((s) => s.id === linked)) showToast("없는 시트입니다");
  const first = APP.sheets.find((s) => s.id === linked) || activeSheets()[0];
  if (first) await selectSheet(first.id, first.id === linked);
  else renderTabs();
  if (first && bySchool) openSchoolView(isNaN(school) ? undefined : school);
}

document.addEventListener("keydown", (e) => {
  if (e.key === "Escape") { closeSheetForm(); closeAccessForm(); closeConfirm(); closeColMenu(); closeTabMenu(); closeArchive(); closeHistory(); closeVerBulk(); closeCelebrate(); }
});

loadSheets();
