/* 성과급: 고치면 서버가 계산만 해 준다(preview). 저장해도 확정하기 전에는 '안'이다 */
const wonText = (v) => (v === null || v === undefined ? "–" : v.toLocaleString("ko-KR"));
const bonusBox = (name) => $("bonusForm").elements[name];

/** 쉼표가 든 금액을 읽는다. 숫자가 아니면 글자 그대로 보내 서버가 알려 주게 한다. 빈 값으로 바꾸면 틀린 줄 모르고 지나간다 */
function readWon(input) {
  const text = input.value.replace(/[,\s원]/g, "");
  return text === "" ? null : /^\d{1,12}$/.test(text) ? Number(text) : input.value;
}
const readNumber = (input) => (input.value === "" ? null : Number(input.value));

let savedBonus = "";
let bonusRows = "";     // 표를 그릴 때의 대상자·부서. 이것이 달라지면 표를 새로 그린다
let bonusSeq = 0;
let bonusTimer = 0;

const bonusShape = (r) => JSON.stringify(r.people.map((p) => [p.id, p.dept, !!p.worked?.leave]));

function readBonus() {
  const depts = bonusBox("byDept").checked
    ? [...$("bonusDepts").querySelectorAll("input")].map((i) => ({ name: i.dataset.dept, amount: readWon(i) ?? 0 })) : null;
  return {
    total: readWon(bonusBox("total")) ?? 0,
    depts,
    method: bonusBox("method").value,
    base: readNumber(bonusBox("base")),
    groups: [...$("bonusGroups").tBodies[0].rows].map((tr) => ({ min: readNumber(tr.querySelector("[name=gmin]")), mult: readNumber(tr.querySelector("[name=gmult]")) })),
    unit: Number(bonusBox("unit").value),
    min: readWon(bonusBox("min")),
    max: readWon(bonusBox("max")),
    spread: bonusBox("spread").checked,
    people: [...$("bonusPeople").querySelectorAll("tr[data-id]")].map((tr) => ({
      id: Number(tr.dataset.id),
      mult: readNumber(tr.querySelector("[name=mult]")),
      keep_leave: tr.querySelector("[name=cutLeave]")?.checked === false,
      amount: readWon(tr.querySelector("[name=amount]")),
      reason: tr.querySelector("[name=reason]").value.trim(),
    })),
  };
}
const bonusChanged = () => !!state.bonus && !state.bonus.confirmed_at && JSON.stringify(readBonus()) !== savedBonus;

/** 부서 목록: 저장한 부서에, 대상자에게 새로 생긴 부서를 더한다. 사람이 없고 금액도 0 인 부서는 뺀다 */
function deptRows(plan, people) {
  const amounts = new Map((plan.depts ?? []).map((d) => [d.name, d.amount]));
  const names = new Set(people.map((p) => p.dept).filter(Boolean));
  amounts.forEach((amount, name) => { if (amount) names.add(name); });
  return [...names].sort((a, b) => a.localeCompare(b, "ko")).map((name) =>
    ({ name, amount: amounts.get(name) ?? 0, count: people.filter((p) => p.dept === name).length }));
}

function drawBonus(plan, result) {
  const people = result.people;
  const set = new Map(plan.people.map((p) => [p.id, p]));
  bonusBox("total").value = plan.total ? wonText(plan.total) : "";
  bonusBox("byDept").checked = !!plan.depts;
  $("bonusDepts").innerHTML = deptRows(plan, people).map((d) => `<tr><td>${esc(d.name)} <small>${d.count}명</small></td>
    <td><input class="won" data-dept="${esc(d.name)}" value="${wonText(d.amount)}" inputmode="numeric" aria-label="${esc(d.name)} 금액"> 원</td><td class="used"></td></tr>`).join("")
    || '<tr><td>정해 둔 부서가 없습니다. ⚙ 설정의 구성원 부서에서 먼저 정해 주세요.</td></tr>';
  bonusBox("method").value = plan.method;
  bonusBox("base").value = plan.base;
  $("bonusGroups").tBodies[0].innerHTML = plan.groups.map((g, k) => `<tr><td><b>${"ABCD"[k]}</b></td>
    <td><input type="number" name="gmin" min="0" max="100" step="any" value="${g.min}" ${k === 3 ? "readonly" : ""} aria-label="${"ABCD"[k]} 그룹 기준 %"> % 이상 <small class="real"></small></td>
    <td><input type="number" name="gmult" min="0" max="10" step="any" value="${g.mult}" aria-label="${"ABCD"[k]} 그룹 배수"> 배</td><td class="count"></td></tr>`).join("");
  bonusBox("unit").value = plan.unit;
  bonusBox("min").value = plan.min === null ? "" : wonText(plan.min);
  bonusBox("max").value = plan.max === null ? "" : wonText(plan.max);
  bonusBox("spread").checked = plan.spread;
  $("bonusPeople").innerHTML = !people.length ? "<tbody><tr><td>평가 대상이 없습니다.</td></tr></tbody>"
    : `<thead><tr><th>이름</th><th>점수</th><th>개인별 배수</th><th>일한 기간</th><th class="r">산정안</th><th>직접 입력</th><th class="r">지급액</th><th>사유</th></tr></thead><tbody>`
      + people.map((p) => {
        const mine = set.get(p.id) ?? { mult: 1, keep_leave: false, amount: null, reason: "" };
        return `<tr data-id="${p.id}"><td>${esc(p.name)}${p.dept ? `<small>${esc(p.dept)}</small>` : ""}</td><td class="pts"></td>
          <td><input type="number" name="mult" min="0" max="10" step="any" value="${mine.mult}" aria-label="${esc(p.name)} 개인별 배수"></td>
          <td><span class="time"></span>${p.worked?.leave ? `<label><input type="checkbox" name="cutLeave" ${mine.keep_leave ? "" : "checked"}> 휴직 빼기</label>` : ""}</td>
          <td class="draft r"></td>
          <td><input class="won" name="amount" value="${mine.amount === null ? "" : wonText(mine.amount)}" inputmode="numeric" aria-label="${esc(p.name)} 직접 입력"></td>
          <td class="final r"></td>
          <td><input name="reason" maxlength="500" value="${esc(mine.reason)}" aria-label="${esc(p.name)} 사유"></td></tr>`;
      }).join("") + "</tbody>";
  bonusRows = bonusShape(result);
}

function showBonus(plan, result) {
  $("deptBox").hidden = !bonusBox("byDept").checked;
  $("groupBox").hidden = plan.method !== "group";
  $("mixBox").hidden = plan.method !== "mix";
  for (const p of result.people) {
    const tr = $("bonusPeople").querySelector(`tr[data-id="${p.id}"]`);
    tr.querySelector(".pts").textContent = p.score === null ? "판단 보류" : num(p.score) + (plan.method === "group" ? `${p.pos == null ? "" : ` → ${num(p.pos)}%`} · ${p.group}` : "");
    tr.querySelector(".time").textContent = `${num(p.time)}%`;
    tr.querySelector(".draft").textContent = p.draft === null ? p.need : wonText(p.draft);
    tr.querySelector(".final").innerHTML = p.final === null ? '<b class="bad">입력 필요</b>' : `<b>${wonText(p.final)}</b>`;
  }
  [...$("bonusGroups").tBodies[0].rows].forEach((tr, k) => {
    tr.querySelector(".count").textContent = `${result.people.filter((p) => p.group === "ABCD"[k]).length}명`;
    const r = result.range;
    tr.querySelector(".real").textContent = r && r.high > r.low ? `(약 ${num(Math.round((r.low + (r.high - r.low) * plan.groups[k].min / 100) * 10) / 10)}점)` : "";
  });
  $("groupRange").textContent = !result.range ? "" : result.range.high > result.range.low
    ? `이번 평가: 최고 ${num(result.range.high)}점 = 100%, 최저 ${num(result.range.low)}점 = 0%`
    : `점수가 모두 ${num(result.range.high)}점으로 같아 모두 100%로 봅니다.`;
  for (const i of $("bonusDepts").querySelectorAll("input")) {
    const d = result.depts?.find((x) => x.name === i.dataset.dept);
    i.closest("tr").querySelector(".used").textContent = d ? `지급 ${wonText(d.used)}원` : "";
  }
  const gap = plan.total - (plan.depts ?? []).reduce((s, d) => s + d.amount, 0);
  $("deptSum").textContent = gap ? `부서별 합계가 총액보다 ${wonText(Math.abs(gap))}원 ${gap > 0 ? "적습니다" : "많습니다"}.` : "부서별 합계가 총액과 같습니다.";
  $("deptSum").className = gap < 0 ? "bad" : "hint";
  $("bonusSum").innerHTML = `총액 <b>${wonText(plan.total)}원</b> · 지급 합계 <b>${wonText(result.used)}원</b> · ${result.left < 0 ? '<b class="bad">초과' : "<b>남는 금액"} ${wonText(Math.abs(result.left))}원</b>`;
  $("bonusStop").innerHTML = result.blockers.length ? `<p>확정하려면 아래를 먼저 정리해 주세요.</p><ul>${result.blockers.map((b) => `<li>${esc(b)}</li>`).join("")}</ul>` : "";
  const ways = Object.entries(BPULSE_BOOT.bonusMethods);
  $("bonusCompare").innerHTML = `<thead><tr><th>이름</th>${ways.map(([, n]) => `<th class="r">${esc(n)}</th>`).join("")}</tr></thead><tbody>`
    + result.people.map((p) => `<tr><td>${esc(p.name)}</td>${ways.map(([m]) => `<td class="r ${m === plan.method ? "pick" : ""}">${p.drafts[m] === null ? esc(p.need) : wonText(p.drafts[m])}</td>`).join("")}</tr>`).join("") + "</tbody>";
}

/** 버튼과 안내. 고친 것이 남아 있으면 확정과 내려받기를 막는다 — 화면의 금액과 저장된 금액이 다르다 */
function showBonusState(bad = "") {
  const b = state.bonus, done = !!b.confirmed_at, dirty = bonusChanged();
  $("bonusFields").disabled = done;
  $("bonusDone").hidden = !done;
  if (done) {
    $("bonusDone").innerHTML = `<b>${esc(b.confirmed_at.slice(0, 16))}에 확정했습니다.</b> 그때의 점수와 금액으로 고정되어 있습니다.`
      + (b.changed.length ? `<br><span class="bad">확정한 뒤 점수·일한 기간·부서가 달라진 사람이 있습니다: ${b.changed.map(esc).join(", ")}. 다시 계산하려면 확정을 취소해 주세요.</span>` : "");
  }
  $("saveBonus").hidden = $("confirmBonus").hidden = done;
  $("resetBonus").hidden = done || !dirty;
  $("reopenBonus").hidden = !done;
  $("saveBonus").disabled = !dirty || !!bad;
  $("confirmBonus").disabled = dirty || !b.saved || b.result.blockers.length > 0;
  $("exportBonus").disabled = dirty || !b.saved;
  $("bonusNote").textContent = bad || (dirty ? "아직 저장하지 않았습니다." : "");
  $("bonusNote").className = bad ? "bad" : "";
}

function setBonus(got) {
  clearTimeout(bonusTimer);
  bonusSeq++;
  state.bonus = got;
  drawBonus(got.plan, got.result);
  savedBonus = JSON.stringify(readBonus());
  showBonus(got.plan, got.result);
  showBonusState();
}

/** 탭을 열 때마다 부른다. 다른 탭에서 점수가 바뀌었을 수 있다. 고치던 것이 있으면 버리지 않고 다시 계산만 한다 */
async function loadBonus() {
  if (bonusChanged()) return previewBonus();
  const id = state.period.id, seq = ++bonusSeq;
  const got = await api(`periods/${id}/bonus`);
  if (seq === bonusSeq && state.period?.id === id) setBonus(got);
}

async function previewBonus() {
  const seq = ++bonusSeq;
  const plan = readBonus();
  $("deptBox").hidden = !plan.depts;
  $("groupBox").hidden = plan.method !== "group";
  $("mixBox").hidden = plan.method !== "mix";
  let result;
  try {
    result = await api(`periods/${state.period.id}/bonus/preview`, "POST", plan);
  } catch (err) {
    if (seq === bonusSeq) showBonusState(err.message);
    return;
  }
  if (seq !== bonusSeq) return;
  if (bonusShape(result) !== bonusRows) drawBonus(plan, result);
  showBonus(plan, result);
  showBonusState();
}

/** 인원수대로 나눈다. 단위 아래 남는 돈은 인원이 가장 많은 부서에 더해 합계를 총액에 맞춘다 */
function splitByHead() {
  const rows = [...$("bonusDepts").querySelectorAll("input")].map((input) => ({ input, count: state.bonus.result.people.filter((p) => p.dept === input.dataset.dept).length }));
  const total = readWon(bonusBox("total")), unit = Number(bonusBox("unit").value);
  const heads = rows.reduce((s, r) => s + r.count, 0);
  if (typeof total !== "number" || !total) return say("총액을 먼저 넣어 주세요.", true);
  if (!heads) return say("부서가 정해진 평가 대상이 없습니다.", true);
  rows.forEach((r) => { r.amount = Math.floor(total * r.count / heads / unit) * unit; });
  const most = rows.reduce((a, b) => (b.count > a.count ? b : a));
  most.amount += total - rows.reduce((s, r) => s + r.amount, 0);
  rows.forEach((r) => { r.input.value = wonText(r.amount); });
  say("");
  previewBonus();
}

if ($("bonusForm")) {
  const bonusPath = (tail = "") => `periods/${state.period.id}/bonus${tail}`;
  $("bonusForm").onsubmit = run(async () => {
    $("saveBonus").disabled = true;
    try {
      setBonus(await api(bonusPath(), "PUT", readBonus()));
    } catch (err) {
      return showBonusState(err.message);
    }
    say("성과급 안을 저장했습니다. 아직 확정한 것은 아닙니다.");
  });
  $("bonusForm").oninput = () => {
    bonusSeq++;
    $("saveBonus").disabled = $("confirmBonus").disabled = $("exportBonus").disabled = true;
    clearTimeout(bonusTimer);
    bonusTimer = setTimeout(previewBonus, 300);
  };
  $("bonusForm").onchange = (e) => {
    const v = e.target.classList.contains("won") ? readWon(e.target) : null;
    if (typeof v === "number") e.target.value = wonText(v);
  };
  $("splitDepts").onclick = splitByHead;
  $("resetBonus").onclick = () => setBonus(state.bonus);
  $("confirmBonus").onclick = run(async () => {
    const { result, plan } = state.bonus;
    if (!confirm(`${state.period.title} 성과급을 확정할까요?\n\n${result.people.length}명 · 지급 합계 ${wonText(result.used)}원 (총액 ${wonText(plan.total)}원)\n\n지금 점수와 금액으로 고정합니다. 구성원에게는 알리지 않습니다.`)) return;
    try {
      setBonus(await api(bonusPath("/confirm"), "POST", { digest: result.digest }));
    } catch (err) {
      await loadBonus();
      throw err;
    }
    say("성과급을 확정했습니다.");
  });
  $("reopenBonus").onclick = run(async () => {
    if (!confirm("확정을 취소할까요? 고정한 금액은 사라지고, 지금 점수로 다시 계산합니다.")) return;
    setBonus(await api(bonusPath("/confirm"), "DELETE"));
    say("확정을 취소했습니다.");
  });
  $("exportBonus").onclick = run(async () => {
    const { name, csv } = await api(bonusPath("/export"), "POST", {});
    const a = document.createElement("a");
    a.href = URL.createObjectURL(new Blob([csv], { type: "text/csv" }));
    a.download = name;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 10000);
    say("파일을 내려받았습니다. 금액이 들어 있으니 보관에 주의해 주세요.");
  });
}
