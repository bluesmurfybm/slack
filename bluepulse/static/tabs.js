/* 평가 안의 탭과 ⚙ 설정. 주소의 # 뒤에 두어 새로 고치거나 잠갔다 열어도 보던 탭이 남는다 */
function showTab() {
  const panels = [...document.querySelectorAll("[data-panel]")];
  if (!panels.length) return;
  const want = location.hash.slice(1);
  const name = panels.some((p) => p.dataset.panel === want) ? want : "result";
  panels.forEach((p) => { p.hidden = p.dataset.panel !== name; });
  $("evalView").hidden = name === "settings";
  $("openSettings").hidden = name === "settings";
  document.querySelectorAll(".tabs a").forEach((a) => {
    if (a.hash === "#" + name) a.setAttribute("aria-current", "page");
    else a.removeAttribute("aria-current");
  });
  const left = state.period && [indicatorsChanged() && "지표 설정", state.review && reviewChanged() && "리더 평가 설정", bonusChanged() && "성과급"].filter(Boolean).join(", ");
  say(left ? `저장하지 않은 내용이 있습니다: ${left}` : "");
  if (name === "bonus" && state.period) run(loadBonus)();
}
window.addEventListener("hashchange", showTab);
showTab();
