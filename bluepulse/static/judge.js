/* 평가위원 화면 */
let rounds = [];
let round = null;    // 지금 보는 평가
let target = null;   // 지금 답하는 사람
let dirty = false;

const byArea = (items) => items.reduce((m, i) => m.set(i.area, [...(m.get(i.area) || []), i]), new Map());

function renderRounds() {
  $("rounds").hidden = rounds.length < 2;
  $("rounds").innerHTML = rounds.map((r) => `<button type="button" data-id="${r.period}" class="${r === round ? "on" : ""}">${esc(r.title)}</button>`).join("");
  const done = round.targets.filter((t) => t.mine).length;
  $("due").textContent = `${round.title} · ${round.closed ? "마감됐습니다. 낸 답변을 볼 수만 있습니다" : `${round.due_on}까지 고칠 수 있습니다`} · ${round.targets.length}명 중 ${done}명 완료`;
  $("targets").innerHTML = round.targets.map((t) =>
    `<button type="button" data-id="${t.id}" class="${t === target ? "on" : ""}">${esc(t.name)} <small>${t.mine ? "완료" : "미완료"}</small></button>`).join("");
}

function renderSheet() {
  $("sheet").hidden = !target;
  if (!target) return;
  const mine = target.mine;
  const steps = Array.from({ length: round.scale }, (_, i) => i + 1);
  $("sheet").innerHTML = `<h2>${esc(target.name)}</h2>
    <p class="hint top">올해 함께 일한 모습을 기준으로 골라 주세요. 1점은 전혀 그렇지 않다, ${round.scale}점은 매우 그렇다입니다.</p>
    ${[...byArea(round.items)].map(([area, items]) => `<h3 class="area">${esc(area)}</h3>${items.map((i) => {
      const was = mine ? mine.scores[i.id] : undefined;
      const radio = (value, label, on) => `<label><input type="radio" name="q${i.id}" value="${value}" required ${on ? "checked" : ""}><span>${label}</span></label>`;
      return `<fieldset class="q"><legend>${esc(i.question)}</legend><div class="scale">${steps.map((n) => radio(n, n, was === n)).join("")}
        ${radio("", "판단하기 어려움", was === null)}</div></fieldset>`;
    }).join("")}`).join("")}
    <label class="wide">의견 (선택) <textarea name="comment" maxlength="1000" rows="3">${esc(mine?.comment)}</textarea></label>
    <button type="submit">${mine ? "고친 답변 저장" : "답변 저장"}</button>`;
  $("sheet").querySelectorAll("input,textarea,button").forEach((e) => { e.disabled = round.closed; });
  dirty = false;
}

function pick(t) {
  target = t ?? null;
  renderRounds();
  renderSheet();
}

const mayLeave = () => !dirty || confirm("저장하지 않은 답변이 있습니다. 버리고 옮길까요?");

$("rounds").onclick = (e) => {
  const b = e.target.closest("button");
  if (!b || !mayLeave()) return;
  round = rounds.find((r) => r.period === Number(b.dataset.id));
  pick(round.targets[0]);
};
$("targets").onclick = (e) => {
  const b = e.target.closest("button");
  if (!b || !mayLeave()) return;
  say("");
  pick(round.targets.find((t) => t.id === Number(b.dataset.id)));
};
$("sheet").oninput = () => { dirty = true; };
$("sheet").onsubmit = run(async (e) => {
  const f = new FormData(e.target);
  const scores = Object.fromEntries(round.items.map((i) => [i.id, f.get("q" + i.id) === "" ? null : Number(f.get("q" + i.id))]));
  const saved = target;
  rounds = await api("review", "PUT", { period: round.period, target: target.id, scores, comment: f.get("comment") });
  round = rounds.find((r) => r.period === round.period) ?? rounds[0];
  const next = round.targets.find((t) => !t.mine);
  pick(next ?? round.targets.find((t) => t.id === saved.id));
  say(next ? `${saved.name}님 답변을 저장했습니다. 다음은 ${next.name}님입니다.` : `${saved.name}님 답변을 저장했습니다. 모든 평가를 마쳤습니다.`);
  scrollTo({ top: 0, behavior: "smooth" });
});
window.addEventListener("beforeunload", (e) => { if (dirty) e.preventDefault(); });

run(async () => {
  rounds = await api("review");
  round = rounds[0];
  pick(round.targets.find((t) => !t.mine) ?? round.targets[0]);
})();
