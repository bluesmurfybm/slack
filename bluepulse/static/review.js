/* 대표 화면의 '리더 평가' 칸 */

let reviewSaved = "";   // 화면에 처음 그린 설정. 이것과 다르면 고친 것이다

function reviewItemRow(question, locked) {
  return `<div class="item"><input name="question" maxlength="200" value="${esc(question)}" placeholder="문항" aria-label="문항" ${locked ? "disabled" : ""}>
    ${locked ? "" : '<button type="button" class="link" data-item="del">지우기</button>'}</div>`;
}

function reviewAreaBox(area, questions, locked) {
  return `<div class="area-box"><input name="area" maxlength="30" value="${esc(area)}" placeholder="분류 이름" aria-label="분류 이름" ${locked ? "disabled" : ""}>
    <div class="items">${questions.map((q) => reviewItemRow(q, locked)).join("")}</div>
    ${locked ? "" : `<button type="button" class="link" data-item="add">문항 추가</button>
      <button type="button" class="link" data-item="drop">분류 지우기</button>`}</div>`;
}

function readReview() {
  const f = $("reviewForm");
  const ids = (id) => [...$(id).querySelectorAll("input:checked")].map((i) => Number(i.value));
  const items = [...$("reviewItems").querySelectorAll(".area-box")].flatMap((box) => {
    const area = box.querySelector("[name=area]").value.trim();
    return [...box.querySelectorAll("[name=question]")].map((q) => ({ area, question: q.value.trim() }));
  });
  return { scale: Number(f.scale.value), due_on: f.due_on.value, judges: ids("reviewJudges"), targets: ids("reviewTargets"), items };
}

function renderReview() {
  const r = state.review;
  const f = $("reviewForm");
  const has = (list, id) => list.some((p) => p.id === id);
  const box = (u, on) => `<label><input type="checkbox" value="${u.id}" ${on ? "checked" : ""}> ${esc(u.name)}</label>`;
  $("reviewJudges").innerHTML = state.people.map((u) => box(u, has(r.judges, u.id))).join("");
  $("reviewTargets").innerHTML = state.period.members.map((u) => box(u, has(r.targets, u.id))).join("") || `<p class="hint">위의 '정보 수정'에서 평가 대상을 먼저 골라 주세요.</p>`;
  f.scale.value = r.scale;
  f.scale.forEach((i) => { i.disabled = r.locked; });
  f.due_on.value = r.due_on ?? "";
  const areas = new Map();
  r.items.forEach((i) => areas.set(i.area, [...(areas.get(i.area) || []), i.question]));
  $("reviewItems").innerHTML = [...areas].map(([a, q]) => reviewAreaBox(a, q, r.locked)).join("");
  $("addArea").hidden = r.locked;
  $("reviewLocked").hidden = !r.locked;
  reviewSaved = JSON.stringify(readReview());

  $("reviewState").textContent = !r.saved ? "아직 시작하지 않았습니다. 아래에서 정하고 저장해 주세요."
    : r.opened ? `평가위원에게 열려 있습니다. ${r.due_on}까지 답할 수 있습니다. 알림은 가지 않으니 '평가 주소 복사'를 눌러 주소를 보내 주세요.` : "저장했습니다. '평가 시작'을 누르면 평가위원에게 열립니다.";
  $("reviewOpen").hidden = !r.saved;
  $("reviewOpen").textContent = r.opened ? "평가 닫기" : "평가 시작";
  $("copyReview").hidden = !r.opened;
  $("reviewProgress").textContent = r.saved && r.judges.length
    ? "제출 현황: " + r.progress.map((p) => `${p.name} ${p.done}/${r.targets.length}`).join(" · ") : "";
  renderReviewResults();
}

function renderReviewResults() {
  const r = state.review;
  const areas = [...new Set(r.items.map((i) => i.area))];
  const cells = (row) => areas.map((a) => `<td>${row[a] ?? "–"}</td>`).join("");
  const got = r.results.filter((t) => t.sheets.length);
  $("clearReview").hidden = !r.locked;
  $("reviewResults").innerHTML = got.map((t) => `<details><summary><span>${esc(t.name)}</span> <small>위원 ${t.sheets.length}명 답변</small></summary>
    <div class="scroll"><table><thead><tr><th></th>${areas.map((a) => `<th>${esc(a)}</th>`).join("")}</tr></thead><tbody>
      <tr><td><b>평균</b></td>${cells(t.areas)}</tr>
      ${t.sheets.map((s) => `<tr><td>${esc(s.judge)}</td>${cells(s.areas)}</tr>`).join("")}</tbody></table></div>
    ${t.sheets.filter((s) => s.comment).map((s) => `<p class="note"><b>${esc(s.judge)}</b> ${esc(s.comment)}</p>`).join("")}</details>`).join("");
}

const reviewChanged = () => reviewSaved !== "" && JSON.stringify(readReview()) !== reviewSaved;

async function loadReview() {
  state.review = await api(`periods/${state.period.id}/review`);
  renderReview();
}

if ($("reviewForm")) {
  const path = (tail = "") => `periods/${state.period.id}/review${tail}`;
  const apply = async (review) => {
    state.review = review;
    renderReview();
    await loadResults();
  };
  $("reviewItems").onclick = (e) => {
    const box = e.target.closest(".area-box");
    const what = e.target.dataset.item;
    if (what === "add") {
      box.querySelector(".items").insertAdjacentHTML("beforeend", reviewItemRow("", false));
      box.querySelector(".item:last-child input").focus();
    }
    if (what === "del") {
      e.target.closest(".item").remove();
      if (!box.querySelector(".item")) box.remove();
    }
    if (what === "drop" && confirm("이 분류와 문항을 지울까요?")) box.remove();
  };
  $("addArea").onclick = () => {
    $("reviewItems").insertAdjacentHTML("beforeend", reviewAreaBox("", [""], false));
    $("reviewItems").lastElementChild.querySelector("input").focus();
  };
  $("reviewForm").onsubmit = run(async () => {
    await apply(await api(path(), "PUT", readReview()));
    say("리더 평가 설정을 저장했습니다.");
  });
  $("reviewOpen").onclick = run(async () => {
    if (reviewChanged()) return say("고친 설정을 먼저 저장해 주세요.", true);
    const open = !state.review.opened;
    if (!confirm(open ? `평가위원 ${state.review.judges.length}명에게 평가 화면을 열까요?` : "평가를 닫을까요? 평가위원이 더 이상 들어올 수 없습니다. 받은 답변은 남습니다.")) return;
    state.review = await api(path("/open"), "PUT", { open });
    renderReview();
    say(open ? "평가를 시작했습니다. '평가 주소 복사'로 평가위원에게 알려 주세요." : "평가를 닫았습니다.");
  });
  $("copyReview").onclick = run(async () => {
    await navigator.clipboard.writeText(new URL("review.php", location.href).href);
    say("평가 주소를 복사했습니다.");
  });
  $("refreshReview").onclick = run(async () => {
    if (reviewChanged() && !confirm("저장하지 않은 리더 평가 설정이 있습니다. 버리고 새로 불러올까요?")) return;
    await apply(await api(path()));
    say("리더 평가를 새로 불러왔습니다.");
  });
  $("clearReview").onclick = run(async () => {
    if (!confirm("받은 답변을 모두 지울까요? 되돌릴 수 없습니다.")) return;
    await apply(await api(path("/sheets"), "DELETE"));
    say("받은 답변을 모두 지웠습니다.");
  });
}
