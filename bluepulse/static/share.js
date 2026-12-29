/* 공유: 받은 사람의 화면(renderShared)과 대표의 공유 칸 */

const AUDIENCE = { self: "본인에게만", users: "지정한 사람", all: "전체 공개" };
const DEPTH = { total: "종합 점수만", indicators: "지표 점수까지", evidence: "근거까지" };
const scoreText = (v) => (v === null || v === undefined ? "판단 보류" : `${v}점`);

function renderShared(box, rows) {
  box.innerHTML = rows.map((s) => `<article class="shared">
    <h3>${esc(s.name)} · ${esc(s.period)}</h3>
    <small>${esc(s.start_date)} ~ ${esc(s.end_date)} · ${esc(s.shared_on)}에 공유됨</small>
    <p class="score">${scoreText(s.score)}</p>
    ${(s.indicators || []).map((i) => {
      const head = `<span>${esc(i.name)}</span> <span>${i.score === null ? "해당 없음" : `${i.score}점`}</span>
        <small>${i.score === null || i.amount === null ? "" : `${i.amount} / ${i.target}${esc(i.unit)} · `}반영 ${i.weight}%</small>`;
      if (!i.evidence) return `<div class="line">${head}</div>`;
      return `<details><summary>${head}</summary>${i.evidence.length
        ? `<ul>${i.evidence.map(evidenceItem).join("")}</ul>` : '<p class="hint">기간 안의 기록이 없습니다.</p>'}</details>`;
    }).join("")}</article>`).join("");
}

let shareDigest = "";   // 확인한 내용의 표. 이것이 있어야 공유할 수 있다
let shareSeq = 0;

function clearShareDraft() {
  shareSeq++;
  shareDigest = "";
  $("sharePreview").hidden = true;
  $("shareRows").innerHTML = "";
}

/** 폼에 적힌 공유 설정 */
function readShare() {
  const f = $("shareForm");
  const ids = (id) => [...$(id).querySelectorAll("input:checked")].map((i) => Number(i.value));
  return { subjects: ids("shareSubjects"), audience: f.audience.value, viewers: f.audience.value === "users" ? ids("shareViewers") : [],
    depth: f.depth.value, show_reason: f.depth.value === "evidence" && f.show_reason.checked };
}

function syncShareForm() {
  const f = $("shareForm");
  const secret = f.audience.value === "none";
  $("privateNote").hidden = !secret;
  $("depthBox").hidden = secret;
  $("shareNext").textContent = secret ? "비공개로 저장" : "공유할 내용 확인";
  $("viewerBox").hidden = f.audience.value !== "users";
  $("reasonBox").hidden = f.depth.value !== "evidence";
  if (f.depth.value !== "evidence") f.show_reason.checked = false;
}

function renderShareForm() {
  const pick = (u, on) => `<label><input type="checkbox" value="${u.id}" ${on ? "checked" : ""}> ${esc(u.name)} <small data-who="${u.id}"></small></label>`;
  const f = $("shareForm");
  f.reset();
  $("shareSubjects").innerHTML = state.period.members.map((u) => pick(u, false)).join("") || `<p class="hint">위의 '정보 수정'에서 평가 대상을 먼저 골라 주세요.</p>`;
  $("shareViewers").innerHTML = state.people.map((u) => pick(u, false)).join("");
  syncShareForm();
  clearShareDraft();
}

function renderShareList() {
  const now = Object.fromEntries(state.results.map((r) => [r.id, r.score]));
  $("shareNone").hidden = state.shares.length > 0;
  const open = new Set(state.shares.map((s) => s.subject_id));
  $("shareSubjects").querySelectorAll("[data-who]").forEach((el) => { el.textContent = open.has(Number(el.dataset.who)) ? "공유 중" : "비공개"; });
  $("shareList").innerHTML = !state.shares.length ? "" : "<thead><tr><th>누구의 결과</th><th>볼 수 있는 사람</th><th>깊이</th><th>공유한 점수</th><th></th></tr></thead><tbody>"
    + state.shares.map((s) => `<tr><td>${esc(s.name)}</td>
      <td>${AUDIENCE[s.audience]}${s.audience === "users" ? `<small>${esc(s.viewers.join(", "))}</small>` : ""}</td>
      <td>${DEPTH[s.depth]}${s.show_reason ? "<small>인정 사유 포함</small>" : ""}</td>
      <td>${scoreText(s.score)}<small>${esc(s.created_at.slice(0, 10))}${s.subject_id in now && now[s.subject_id] !== s.score ? ` · 지금은 ${scoreText(now[s.subject_id])}` : ""}</small></td>
      <td><button type="button" class="link" data-share="${s.id}">거두기</button></td></tr>`).join("") + "</tbody>";
}

async function loadShares() {
  state.shares = await api(`periods/${state.period.id}/shares`);
  renderShareList();
}

async function makePrivate(subjects) {
  const hit = state.shares.filter((s) => subjects.includes(s.subject_id));
  if (subjects.length && !hit.length) return say("고른 사람의 결과는 이미 비공개입니다.");
  if (hit.length && !confirm(`${new Set(hit.map((s) => s.subject_id)).size}명의 공유 ${hit.length}건을 거두고 비공개로 할까요? 바로 보이지 않게 됩니다.`)) return;
  state.shares = await api(`periods/${state.period.id}/shares/private`, "PUT", { subjects });
  renderShareForm();
  renderShareList();
  say("비공개로 저장했습니다.");
}

if ($("shareForm")) {
  $("shareForm").oninput = () => {
    syncShareForm();
    clearShareDraft();
  };
  $("shareAll").onclick = () => {
    const boxes = [...$("shareSubjects").querySelectorAll("input")];
    const on = boxes.some((b) => !b.checked);
    boxes.forEach((b) => { b.checked = on; });
    clearShareDraft();
  };
  $("shareForm").onsubmit = run(async () => {
    clearShareDraft();
    say("");
    if ($("shareForm").audience.value === "none") return makePrivate(readShare().subjects);
    const seq = shareSeq;
    const got = await api(`periods/${state.period.id}/shares/preview`, "POST", readShare());
    if (seq !== shareSeq) return;   // 받는 사이에 설정을 고쳤다
    shareDigest = got.digest;
    const want = readShare();
    const who = { self: "각자 자기 결과만 봅니다.", all: "포털에 로그인하는 모든 구성원이 아래 결과를 모두 봅니다. 앞으로 들어올 사람도 봅니다.",
      users: `${want.viewers.length}명이 아래 결과를 모두 봅니다: ${[...$("shareViewers").querySelectorAll("input:checked")].map((i) => i.parentElement.textContent.trim()).join(", ")}` };
    $("shareWho").textContent = who[want.audience];
    renderShared($("shareRows"), got.rows);
    $("sharePreview").hidden = false;
    $("sharePreview").scrollIntoView({ block: "nearest" });
  });
  $("shareGo").onclick = run(async () => {
    const want = readShare();
    if (!shareDigest || !confirm(`${want.subjects.length}명의 결과를 공유할까요? (${AUDIENCE[want.audience]} · ${DEPTH[want.depth]})`)) return;
    const digest = shareDigest;
    clearShareDraft();
    state.shares = await api(`periods/${state.period.id}/shares`, "POST", { ...want, digest });
    renderShareForm();
    renderShareList();
    say("공유했습니다. 받는 분께 공유 주소를 알려 주세요.");
  });
  $("shareList").onclick = run(async (e) => {
    const id = e.target.dataset.share;
    if (!id || !confirm("이 공유를 거둘까요? 바로 보이지 않게 됩니다.")) return;
    state.shares = await api(`periods/${state.period.id}/shares/${id}`, "DELETE");
    renderShareList();
    say("공유를 거뒀습니다.");
  });
  $("copyLink").onclick = run(async () => {
    await navigator.clipboard.writeText(location.origin + location.pathname);
    say("공유 주소를 복사했습니다.");
  });
}
