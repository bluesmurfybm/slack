/* AI 개발 실적 후보: 저장소 기록에서 모은 파일을 불러와 골라 등록한다. 불러오기만으로는 점수가 바뀌지 않는다 */
let cands = null;   // 처음 펼칠 때 받는다

const shownRows = () => [...$("candList").querySelectorAll("tr[data-key]")].filter((tr) => !tr.hidden);
const pickedCands = () => {
  const keys = new Set([...$("candList").querySelectorAll("input:checked")].map((i) => i.closest("tr").dataset.key));
  return (cands?.items ?? []).filter((c) => keys.has(c.key));
};
const userName = (id) => state.people.find((u) => u.id === id)?.name;

const candView = (c) => (c.used ? "used" : c.hidden ? "hidden" : "todo");

function candRow(c) {
  const facts = [c.made_on + (c.unsure ? " 이전" : ""), `기록 ${c.commits}개` + (c.ai_commits ? `, 클로드 표시 ${c.ai_commits}개` : ""),
    c.people.length > 1 && "함께 고친 사람: " + c.people.map((p) => `${p.name} ${p.commits}`).join(", ")].filter(Boolean);
  const status = c.used ? `${c.used.level}점 · ${c.used.name} · ${c.used.title}` : c.out ? "평가 대상 아님" : "";
  return `<tr data-key="${esc(c.key)}" class="${c.out && !c.used ? "out" : ""}" data-text="${esc(`${c.title} ${c.detail} ${c.repo}`.toLowerCase())}">
    <td><input type="checkbox" aria-label="${esc(c.title)} 고르기" ${c.out && !c.used ? "disabled" : ""}></td>
    <td><b>${esc(c.title)}</b> <small>${esc(BPULSE_BOOT.kinds[c.kind])}</small>${status ? ` <small class="tag">${esc(status)}</small>` : ""}
      ${c.detail ? `<small class="line2">${esc(c.detail)}</small>` : ""}<small class="line2">${facts.map(esc).join(" · ")}</small></td></tr>`;
}

function renderCands() {
  const { items, authors, outside } = cands;
  const any = items.length || outside;
  $("candBody").hidden = !any;
  $("candCount").textContent = any ? `이 평가 기간의 후보 ${items.length}건 · 등록 ${items.filter((c) => c.used).length}건`
    + (outside ? ` · 기간 밖이라 빠진 후보 ${outside}건` : "") : "아직 불러온 후보가 없습니다.";
  $("gitMap").innerHTML = authors.map((a) => {
    const pick = a.saved ? a.user_id : a.suggest;
    return `<label>${esc(a.name || a.author)} <small title="${esc(a.author)}">${a.count}건${a.saved ? "" : " · 저장 전"}</small>
      <select data-author="${esc(a.author)}"><option value="">구성원 아님</option>${state.people.map((u) =>
        `<option value="${u.id}" ${u.id === pick ? "selected" : ""}>${esc(u.name)}</option>`).join("")}</select></label>`;
  }).join("");
  if (authors.some((a) => !a.saved)) $("gitMapBox").open = true;
  const inView = (c) => candView(c) === $("candView").value;
  const isOut = (a) => items.some((c) => c.author === a.author && c.out);
  $("candList").innerHTML = [...authors].sort((a, b) => isOut(a) - isOut(b)).map((a) => {
    const mine = items.filter((c) => c.author === a.author && inView(c));
    const who = (a.saved ? (a.user_id && userName(a.user_id)) || a.name : a.name || a.author) + (a.saved ? (isOut(a) ? " (평가 대상 아님)" : "") : " (연결 전)");
    return mine.length ? `<tbody><tr class="who"><td colspan="2"><b>${esc(who)}</b> <small>${mine.length}건</small></td></tr>${mine.map(candRow).join("")}</tbody>` : "";
  }).join("") || "<tbody><tr><td>해당하는 후보가 없습니다.</td></tr></tbody>";
  filterCands();
}

function filterCands() {
  const words = $("candFind").value.toLowerCase().split(/\s+/).filter(Boolean);
  for (const tr of $("candList").querySelectorAll("tr[data-key]")) tr.hidden = !words.every((w) => tr.dataset.text.includes(w));
  for (const body of $("candList").tBodies) {
    const head = body.querySelector(".who");
    if (head) head.hidden = ![...body.querySelectorAll("tr[data-key]")].some((tr) => !tr.hidden);
  }
  showPicked();
}

/** 고른 것에 맞춰 등록 칸을 채운다. 만든 사람이 한 명일 때만 미리 고른다 */
function showPicked() {
  const list = pickedCands(), f = $("candForm");
  f.hidden = !list.length;
  if (!list.length) return;
  const hiddenByFind = list.filter((c) => [...$("candList").querySelectorAll("tr[hidden]")].some((tr) => tr.dataset.key === c.key)).length;
  $("candPicked").textContent = `${list.length}건을 골랐습니다` + (hiddenByFind ? ` (찾기에 가려진 ${hiddenByFind}건 포함)` : "");
  const view = $("candView").value, todo = view === "todo", used = view === "used";
  $("levelBox").hidden = view === "hidden";
  $("candGo").hidden = view === "hidden";
  $("candHide").hidden = used;
  $("candUndo").hidden = !used;
  $("candGo").textContent = used ? "수준 바꾸기" : "실적으로 등록";
  $("candHide").textContent = todo ? "후보에서 제외" : "제외 취소";
  f.elements.level.required = view !== "hidden";
  $("bundleBox").hidden = !todo || list.length === 1;
  if (!todo) {
    $("bundleFields").hidden = true;
    f.elements.title.required = f.elements.user_id.required = $("candGo").disabled = false;
    $("candMixed").hidden = true;
    const builds = usedBuilds(list), back = cands.items.filter((c) => c.used && builds.includes(c.used.id)).length;
    $("candEffect").textContent = used ? `실적 ${builds.length}건입니다.` + (back > list.length ? ` 묶어 등록한 것은 통째로 바뀌거나 취소됩니다(후보 ${back}건).` : "") : "";
    return;
  }
  const bundle = list.length === 1 || f.elements.bundle.value === "1";
  $("bundleFields").hidden = !bundle;
  f.elements.title.required = f.elements.user_id.required = bundle;
  const ids = new Set(list.map((c) => cands.authors.find((a) => a.author === c.author)?.user_id ?? null));
  const sig = list.map((c) => c.key).join("\n");
  if (f.dataset.sig !== sig) {
    f.dataset.sig = sig;
    f.elements.title.value = list.length === 1 ? list[0].title : "";
    f.elements.user_id.innerHTML = '<option value="">고르기</option>' + state.period.members.map((m) => `<option value="${m.id}">${esc(m.name)}</option>`).join("");
    f.elements.user_id.value = ids.size === 1 ? [...ids][0] ?? "" : "";
  }
  const cap = state.period.indicators.find((i) => i.code === "AX6")?.cap;
  const level = Number(f.elements.level.value) || 0, count = bundle ? 1 : list.length;
  $("candEffect").textContent = level ? `실적 ${count}건, 활용 점수 합계 ${count * level}점으로 등록합니다.${cap ? ` 점수는 한 사람당 수준이 높은 ${cap}건까지만 계산합니다.` : ""}` : "";
  const makers = [...new Set(list.map((c) => c.author))].map((a) => cands.authors.find((x) => x.author === a)?.name || a);
  const free = bundle ? [] : list.filter((c) => !cands.authors.find((a) => a.author === c.author).saved);
  $("candGo").disabled = free.length > 0;
  $("candMixed").hidden = !free.length && (!bundle || makers.length < 2);
  $("candMixed").textContent = free.length ? `${free.length}건은 저장소 계정이 연결되지 않아 따로 등록할 수 없습니다: ${[...new Set(free.map((c) => cands.authors.find((a) => a.author === c.author).name || c.author))].join(", ")}. 위의 '저장소 계정과 구성원 연결'을 먼저 저장해 주세요.`
    : `만든 사람이 ${makers.length}명입니다: ${makers.join(", ")}. 한 건으로 묶으면 고른 한 사람의 실적이 됩니다. 사람마다 나눠 고르는 것을 권합니다.`;
}

const usedBuilds = (list) => [...new Set(list.filter((c) => c.used).map((c) => c.used.id))];

/** 실적이 바뀌면 표의 점수와 펼쳐 둔 사람의 근거도 다시 받는다 */
async function refreshScores() {
  renderCands();
  const open = state.person?.id;
  await loadResults();
  if (open) setPerson(await api(`periods/${state.period.id}/results/${open}`));
}

async function loadCands() {
  const id = state.period.id;
  const got = await api(`periods/${id}/candidates`);
  if (state.period?.id !== id) return;
  cands = got;
  renderCands();
}

/** 평가를 바꾸거나 대상·날짜를 고치면 다시 받는다. 접혀 있으면 펼칠 때 받는다 */
function resetCands() {
  cands = null;
  if (!$("candBox")?.open) return;
  return loadCands();
}

if ($("candBox")) {
  const candPath = (tail = "") => `periods/${state.period.id}/candidates${tail}`;
  $("candBox").ontoggle = run(async () => { if ($("candBox").open && !cands && state.period) await loadCands(); });
  $("candFile").onchange = run(async () => {
    const file = $("candFile").files[0];
    $("candFile").value = "";
    if (!file) return;
    let data;
    try {
      data = JSON.parse(await file.text());
    } catch {
      throw new Error("후보 파일을 읽을 수 없습니다. 수집 도구가 만든 .json 파일을 골라 주세요.");
    }
    cands = await api(candPath(), "POST", Array.isArray(data) || !data ? {} : data);
    renderCands();
    say(`후보 ${data.items.length}건을 불러왔습니다. 골라서 등록하기 전에는 점수가 바뀌지 않습니다.`);
  });
  $("saveGitMap").onclick = run(async () => {
    const map = {};
    $("gitMap").querySelectorAll("select").forEach((s) => { map[s.dataset.author] = s.value ? Number(s.value) : null; });
    cands = await api(candPath("/authors"), "PUT", { map });
    $("gitMapBox").open = false;
    renderCands();
    say("저장소 계정 연결을 저장했습니다.");
  });
  $("candView").onchange = renderCands;
  $("candFind").oninput = filterCands;
  $("candFind").onkeydown = (e) => { if (e.key === "Enter") e.preventDefault(); };
  $("candList").onchange = showPicked;
  $("candPickAll").onclick = () => {
    const boxes = shownRows().map((tr) => tr.querySelector("input")).filter((i) => !i.disabled);
    const on = boxes.some((i) => !i.checked);
    boxes.forEach((i) => { i.checked = on; });
    showPicked();
  };
  $("candForm").onchange = showPicked;
  $("candHide").onclick = run(async () => {
    const list = pickedCands(), hidden = $("candView").value === "todo";
    cands = await api(candPath("/hidden"), "PUT", { keys: list.map((c) => c.key), hidden });
    renderCands();
    say(hidden ? `${list.length}건을 후보에서 제외했습니다. '보기'를 '제외한 것'으로 바꾸면 되돌릴 수 있습니다.` : "제외를 취소했습니다.");
  });
  const changeBuilds = async (level) => {
    const builds = usedBuilds(pickedCands());
    cands = await api(`periods/${state.period.id}/builds`, "PUT", { builds, level });
    $("candForm").elements.level.value = "";
    await refreshScores();
    say(level ? `실적 ${builds.length}건의 활용 수준을 ${level}점으로 바꿨습니다.` : `실적 ${builds.length}건의 등록을 취소했습니다. 후보로 돌아갔습니다.`);
  };
  $("candUndo").onclick = run(async () => {
    if (confirm(`실적 ${usedBuilds(pickedCands()).length}건의 등록을 취소할까요? 점수에서 빠지고 후보로 돌아갑니다.`)) await changeBuilds(null);
  });
  $("candForm").onsubmit = run(async () => {
    const list = pickedCands(), f = $("candForm").elements;
    if ($("candView").value === "used") return changeBuilds(Number(f.level.value));
    if ($("candView").value === "hidden") return;
    const bundle = list.length === 1 || f.bundle.value === "1";
    $("candGo").disabled = true;
    try {
      cands = await api(candPath("/register"), "POST", { keys: list.map((c) => c.key), level: Number(f.level.value), bundle,
        ...(bundle ? { title: f.title.value, user_id: Number(f.user_id.value) || null } : {}) });
    } finally {
      $("candGo").disabled = false;
    }
    f.level.value = "";
    await refreshScores();
    say(`AI 개발 실적 ${bundle ? 1 : list.length}건을 등록했습니다.`);
  });
}
