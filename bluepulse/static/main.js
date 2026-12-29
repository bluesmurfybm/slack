const state = { periods: [], period: null, people: [], results: [], shares: [], review: null, slack: [], leaves: [], aliases: [], person: null, bonus: null };

function renderPeriods() {
  $("periods").innerHTML = state.periods.map((p) =>
    `<button type="button" data-id="${p.id}" class="${state.period?.id === p.id ? "on" : ""}">${esc(p.title)}
      <small>${esc(p.start_date)} ~ ${esc(p.end_date)} · ${p.members}명</small></button>`).join("")
    || `<p class="hint">아직 평가가 없습니다. '새 평가'를 눌러 만들어 주세요.</p>`;
}

function renderDetail() {
  $("evalBody").hidden = !state.period;
  if (!state.period) return;
  const { title, start_date, end_date, members } = state.period;
  $("evalTitle").textContent = title;
  $("evalInfo").textContent = `${start_date} ~ ${end_date} · 평가 대상 ${members.length}명`;
}

/* ── 지표 설정: 고치면 서버가 계산만 해 준다(preview). 저장해야 바뀐다 ── */

let savedInd = "";      // 화면에 처음 그린 값. 이것과 다르면 고친 것이다
let previewSeq = 0;     // 늦게 온 옛 미리보기를 버리려고 센다
let previewTimer = 0;

function renderIndicators() {
  $("indicators").innerHTML = state.period.indicators.map((i) =>
    `<tr data-code="${i.code}" data-area="${i.area}"><td>${esc(BPULSE_BOOT.areas[i.area])}</td>
      <td><label><input type="checkbox" name="enabled" ${i.enabled ? "checked" : ""}> ${esc(i.name)}</label></td>
      <td><input type="number" name="weight" min="0" max="100" step="1" value="${i.weight}" aria-label="${esc(i.name)} 비중"></td>
      <td class="eff"></td>
      <td><input type="number" name="target" min="0.1" max="9999" step="any" value="${i.target}" aria-label="${esc(i.name)} 분기 기준량"> ${esc(i.unit)}${"cap" in i ? `
        <label class="cap">한 사람당 상위 <input type="number" name="cap" min="1" max="999" step="1" value="${i.cap ?? ""}" placeholder="모두" aria-label="${esc(i.name)} 인정 건수"> 건까지</label>` : ""}</td></tr>`).join("");
  savedInd = JSON.stringify(readIndicators());
  refreshPreview();
}

function readIndicators() {
  const value = (tr, name) => tr.querySelector(`[name=${name}]`);
  const number = (input) => (input.value === "" ? null : Number(input.value));
  return [...$("indicators").rows].map((tr) => ({
    code: tr.dataset.code,
    enabled: value(tr, "enabled").checked,
    weight: number(value(tr, "weight")),
    target: number(value(tr, "target")),
    ...(value(tr, "cap") ? { cap: number(value(tr, "cap")) } : {}),
  }));
}

const indicatorsChanged = () => JSON.stringify(readIndicators()) !== savedInd;

function showEffective(indicators) {
  const byCode = Object.fromEntries(indicators.map((i) => [i.code, i]));
  const sum = {};
  const total = indicators.reduce((s, i) => s + i.weight, 0);
  for (const tr of $("indicators").rows) {
    const i = byCode[tr.dataset.code];
    tr.className = i.enabled ? "" : "off";
    tr.querySelector(".eff").textContent = i.enabled ? `${num(i.effective)}%` : "–";
    sum[i.area] = (sum[i.area] || 0) + i.effective;
  }
  $("areaSum").innerHTML = "실제 반영: " + Object.entries(BPULSE_BOOT.areas).filter(([a]) => sum[a])
    .map(([a, name]) => `${esc(name)} <b>${num(Math.round(sum[a] * 10) / 10)}%</b>`).join(" · ")
    + (total === 100 ? "" : `<br>비중 합계가 ${total}이라 100에 맞춰 나눕니다. 한 지표의 비중을 바꾸면 다른 영역의 실제 반영도 달라집니다.`)
    + ((sum.AX || 0) >= (sum.W || 0) ? '<br><b class="warn">AX 기여도가 업무 수행보다 크거나 같습니다.</b>' : "");
}

function note(text, bad = false) {
  $("indNote").textContent = text;
  $("indNote").className = bad ? "bad" : "";
}

/** 고친 값이 있으면 미리보기를 다시 받는다. 없으면 저장된 모양으로 되돌린다 */
async function refreshPreview() {
  const seq = ++previewSeq;
  const ax = [...$("indicators").querySelectorAll('[data-area=AX] [name=enabled]')];
  const last = ax.filter((c) => c.checked).length === 1;
  ax.forEach((c) => { c.disabled = last && c.checked; });

  const changed = indicatorsChanged();
  $("saveInd").disabled = true;
  $("resetInd").hidden = !changed;
  if (!changed) {
    showEffective(state.period.indicators);
    $("preview").innerHTML = "";
    return note("");
  }
  let got;
  try {
    got = await api(`periods/${state.period.id}/preview`, "POST", { indicators: readIndicators() });
  } catch (err) {
    if (seq !== previewSeq) return;
    $("preview").innerHTML = "";
    return note(err.message, true);
  }
  if (seq !== previewSeq) return;
  showEffective(got.indicators);
  const before = Object.fromEntries(state.results.map((r) => [r.id, r.score]));
  const show = (v) => (v === null || v === undefined ? "판단 보류" : num(v));
  $("preview").innerHTML = !got.results.length ? "" : `<thead><tr><th>이름</th><th>지금 점수</th><th>바뀔 점수</th><th>차이</th></tr></thead><tbody>`
    + got.results.map((r) => {
      const was = before[r.id] ?? null;
      const gap = r.score === null || was === null ? "" : Math.round((r.score - was) * 10) / 10;
      return `<tr><td>${esc(r.name)}</td><td>${show(was)}</td><td><b>${show(r.score)}</b></td><td>${gap > 0 ? "+" : ""}${gap === "" ? "–" : num(gap)}</td></tr>`;
    }).join("") + "</tbody>";
  note("아직 저장하지 않았습니다.");
  $("saveInd").disabled = false;
}

const num = (v) => (Number.isInteger(v) ? v : v.toFixed(1));

/** 영역 점수 = 그 영역 지표들의 반영 비중 평균. 모두 해당 없음이면 null */
function areaScore(row, area) {
  const list = row.indicators.filter((i) => i.area === area && i.score !== null);
  const weight = list.reduce((s, i) => s + i.weight, 0);
  return weight ? list.reduce((s, i) => s + i.score * i.weight, 0) / weight : null;
}

function renderResults() {
  const areas = Object.keys(BPULSE_BOOT.areas).filter((a) => state.period.indicators.some((i) => i.area === a && i.enabled));
  const rows = [...state.results];
  if ($("byScore").checked) rows.sort((a, b) => (b.score ?? -1) - (a.score ?? -1));
  $("results").innerHTML = !rows.length
    ? `<tbody><tr><td>위의 '정보 수정'에서 평가 대상을 먼저 골라 주세요.</td></tr></tbody>`
    : `<thead><tr><th>이름</th><th>종합</th>${areas.map((a) => `<th>${esc(BPULSE_BOOT.areas[a])}</th>`).join("")}</tr></thead><tbody>`
      + rows.map((r) => `<tr class="${state.person?.id === r.id ? "sel" : ""}">
        <td><button type="button" class="link" data-id="${r.id}">${esc(r.name)}</button>${r.worked ? ` <small>${workedNote(r.worked)}</small>` : ""}</td>
        <td><b>${r.score === null ? "판단 보류" : num(r.score)}</b></td>
        ${areas.map((a) => { const v = areaScore(r, a); return `<td>${v === null ? "해당 없음" : num(Math.round(v * 10) / 10)}</td>`; }).join("")}</tr>`).join("") + "</tbody>";
}

const workedNote = (w) => [w.joined && `${esc(w.joined)} 입사`, w.leave && `휴직 ${w.leave}일`].filter(Boolean).join(" · ");

function evidenceItem(e) {
  const safe = /^(https?:\/\/|\.\.\/)/.test(e.url);
  return `<li${e.over ? ' class="over"' : ""}><span>${esc(e.date)}</span> ${safe ? `<a href="${esc(e.url)}" target="_blank" rel="noopener">${esc(e.title)}</a>` : esc(e.title)}
    ${e.amount === undefined || e.amount === 1 ? "" : `<small>(${Math.round(e.amount * 100) / 100})</small>`}${e.reason ? ` — ${esc(e.reason)}` : ""}${e.over ? " <small>인정 건수를 넘어 계산에서 뺌</small>" : ""}
    ${e.recognition_id ? `<button type="button" class="link" data-del="recognitions/${e.recognition_id}">지우기</button>` : ""}
    ${e.build_id ? `<select data-level="${e.build_id}" aria-label="활용 수준">${[1, 2, 3].map((n) => `<option ${n === e.level ? "selected" : ""} value="${n}">${n}점</option>`).join("")}</select>
      <button type="button" class="link" data-del="builds/${e.build_id}">지우기</button>` : ""}</li>`;
}

const options = (map, text = (k, v) => v) => Object.entries(map).map(([k, v]) => `<option value="${k}">${esc(text(k, v))}</option>`).join("");

function renderPerson() {
  const p = state.person;
  $("person").hidden = !p;
  if (!p) return;
  $("person").innerHTML = `<h3>${esc(p.name)} · ${p.worked?.short ? `판단 보류 (평가 기간 안에서 일한 날이 ${p.worked.days}일이라 점수를 내지 않습니다)` : p.score === null ? "판단 보류 (업무 지표가 모두 해당 없음이거나, 해당 없음인 지표가 절반을 넘습니다)" : num(p.score) + "점"}</h3>
    ${p.worked ? `<p class="hint">${workedNote(p.worked)} · 기준량을 ${p.worked.total}일이 아니라 ${p.worked.days}일에 맞췄습니다.${
      p.worked.dropped ? ` 입사 전 날짜의 기록 ${p.worked.dropped}건은 뺐습니다. 입사일이 맞는지 확인해 주세요.` : ""}</p>` : ""}
    ${p.indicators.map((i) => `<details><summary><span>${esc(i.name)}</span>
      <span>${i.na ? "해당 없음" : `${num(i.score)}점`}</span>
      <small>${num(i.amount)} / ${num(i.target)}${esc(i.unit)} · 반영 ${num(i.weight)}%</small></summary>
      ${i.na ? `<p class="hint">${esc(i.na)}</p>` : ""}
      ${i.evidence.some((e) => e.over) ? `<p class="hint">활용 수준이 높은 것부터 ${i.cap}건만 계산합니다. 나머지 ${i.evidence.filter((e) => e.over).length}건은 점수에 넣지 않았습니다.</p>` : ""}
      ${i.evidence.length ? `<ul>${i.evidence.map(evidenceItem).join("")}</ul>` : '<p class="hint">기간 안의 기록이 없습니다.</p>'}
      <label><input type="checkbox" data-skip="${i.code}" ${p.skips.includes(i.code) ? "checked" : ""}> 이 사람에게는 해당 없음</label></details>`).join("")}
    ${p.indicators.some((i) => i.code === "AX6") ? `<form id="buildForm" class="row">
      <label>AI 개발 실적 <select name="kind">${options(BPULSE_BOOT.kinds)}</select></label>
      <label class="grow">이름 <input name="title" maxlength="150" placeholder="예: 티켓 분석 스킬" required></label>
      <label>날짜 <input name="made_on" type="date" min="${esc(state.period.start_date)}" max="${esc(state.period.end_date)}" required></label>
      <label>활용 수준 <select name="level">${options(BPULSE_BOOT.levels, (k, v) => `${k}점 · ${v}`)}</select></label>
      <label class="grow">링크 (선택) <input name="url" type="url" maxlength="500" placeholder="https://"></label>
      <button type="submit">실적 추가</button></form>` : ""}
    <form id="recForm" class="row"><label>대표 인정 기여
      <select name="grade">${options(BPULSE_BOOT.grades)}</select></label>
      <label class="grow">사유 <input name="reason" maxlength="1000" required></label><button type="submit">인정 추가</button></form>`;
}

/** 한 사람의 결과가 바뀌면 표의 그 줄도 같이 바꾼다 */
function setPerson(p) {
  const open = new Set([...$("person").querySelectorAll("details[open] [data-skip]")].map((i) => i.dataset.skip));
  const same = state.person?.id === p.id;
  state.person = p;
  state.results = state.results.map((r) => (r.id === p.id ? p : r));
  renderResults();
  clearShareDraft();
  renderShareList();
  if (indicatorsChanged()) refreshPreview();
  renderPerson();
  if (same) $("person").querySelectorAll("[data-skip]").forEach((i) => { if (open.has(i.dataset.skip)) i.closest("details").open = true; });
}

async function loadResults() {
  state.person = null;
  clearShareDraft();
  state.results = await api(`periods/${state.period.id}/results`);
  renderResults();
  renderShareForm();
  await loadShares();
  if (indicatorsChanged()) refreshPreview();
  renderPerson();
}

function renderSlack() {
  $("slackMap").innerHTML = state.slack.map((s) => {
    const pick = s.saved ? s.user_id : s.suggest;
    return `<label>${esc(s.name || s.slack_id)} <small>${s.tickets}건${s.saved ? "" : " · 저장 전"}</small>
      <select data-sid="${esc(s.slack_id)}"><option value="">구성원 아님</option>
      ${state.people.map((u) => `<option value="${u.id}" ${u.id === pick ? "selected" : ""}>${esc(u.name)}</option>`).join("")}</select></label>`;
  }).join("") || '<p class="hint">WorkHub 담당자 기록이 없습니다.</p>';
  $("saveSlack").hidden = !state.slack.length;
}

/* ── 드로워: 평가 만들기·기본 정보 고치기·지우기 ── */

const CONTENT_NAMES = { members: ["평가 대상", "명"], recognitions: ["대표 인정 기여", "건"], builds: ["AI 개발 실적", "건"],
  sheets: ["평가위원 답변", "건"], shares: ["공유 중인 결과", "건"], bonus: ["성과급", "건"] };
let editing = null;    // 고치는 평가. null 이면 새로 만드는 중이다
let deleting = null;   // 지우겠다고 보여 준 내용
let savedInfo = "";

function readInfo() {
  const f = $("periodForm");
  return { title: f.title.value, start_date: f.start_date.value, end_date: f.end_date.value,
    ids: [...$("members").querySelectorAll("input:checked")].map((i) => Number(i.value)) };
}

const countMembers = () => { $("memberCount").textContent = `${readInfo().ids.length}명`; };

function openDrawer(period) {
  editing = period;
  const f = $("periodForm");
  f.reset();
  if (period) for (const k of ["title", "start_date", "end_date"]) f[k].value = period[k];
  const picked = new Set((period?.members ?? []).map((m) => m.id));
  $("members").innerHTML = state.people.map((u) =>
    `<label><input type="checkbox" value="${u.id}" ${picked.has(u.id) ? "checked" : ""}> ${esc(u.name)}</label>`).join("");
  $("drawerTitle").textContent = period ? "평가 정보 수정" : "새 평가";
  $("savePeriod").textContent = period ? "저장" : "만들기";
  $("askDelete").hidden = !period;
  countMembers();
  savedInfo = JSON.stringify(readInfo());
  $("drawer").showModal();
  say("");
  f.title.focus();
}

const mayCloseDrawer = () => JSON.stringify(readInfo()) === savedInfo || confirm("저장하지 않은 내용이 있습니다. 닫을까요?");
const closeDrawer = () => { if (mayCloseDrawer()) $("drawer").close(); };

function renderJoined() {
  $("joined").innerHTML = state.people.map((u) =>
    `<label>${esc(u.name)} <input type="date" data-uid="${u.id}" value="${esc(u.joined_on)}"></label>`).join("");
}

function renderDepts() {
  $("depts").innerHTML = state.people.map((u) =>
    `<label>${esc(u.name)} <input data-uid="${u.id}" list="deptNames" maxlength="40" value="${esc(u.dept)}"></label>`).join("");
  $("deptNames").innerHTML = [...new Set(state.people.map((u) => u.dept).filter(Boolean))].map((d) => `<option value="${esc(d)}">`).join("");
}

function renderLeaves() {
  $("leaves").innerHTML = state.leaves.length
    ? `<thead><tr><th>이름</th><th>휴직 기간</th><th></th></tr></thead><tbody>` + state.leaves.map((l) =>
      `<tr><td>${esc(l.name)}</td><td>${esc(l.start_on)} ~ ${l.end_on ? esc(l.end_on) : "휴직 중"}</td>
        <td><button type="button" class="link" data-id="${l.id}">지우기</button></td></tr>`).join("") + "</tbody>"
    : "<tbody><tr><td>적어 둔 휴직이 없습니다.</td></tr></tbody>";
}

/** 이름이 같은 계정이 둘이면 메일을 붙여 가른다 */
function setPeople(list) {
  const seen = {};
  for (const u of list) seen[u.name] = (seen[u.name] || 0) + 1;
  state.people = list.map((u) => (seen[u.name] > 1 ? { ...u, name: `${u.name} (${u.email})`, twin: true } : u));
}

function renderAliases() {
  $("aliases").innerHTML = state.aliases.length
    ? `<thead><tr><th>이름</th><th>평가에 쓰는 계정</th><th>합친 계정</th><th></th></tr></thead><tbody>` + state.aliases.map((a) =>
      `<tr><td>${esc(a.name)}</td><td>${esc(a.email)}</td><td>${a.alias_name === a.name ? "" : esc(a.alias_name) + " "}${esc(a.alias_email)}</td>
        <td><button type="button" class="link" data-id="${a.alias_id}">연결 끊기</button></td></tr>`).join("") + "</tbody>"
    : "<tbody><tr><td>연결한 계정이 없습니다.</td></tr></tbody>";
  const opts = '<option value="">고르기</option>' + [...state.people].sort((a, b) => !!b.twin - !!a.twin).map((u) => `<option value="${u.id}">${esc(u.twin ? u.name : `${u.name} (${u.email})`)}</option>`).join("");
  $("aliasForm").user_id.innerHTML = $("aliasForm").alias_id.innerHTML = opts;
  const twins = state.people.filter((u) => u.twin).map((u) => u.name);
  $("aliasTwins").textContent = twins.length ? `이름이 같은 계정이 있습니다. 같은 분인지 확인해 주세요: ${twins.join(", ")}` : "";
}

/** 설정 탭의 목록을 모두 다시 그린다 */
async function loadSettings() {
  let people;
  [people, state.slack, state.leaves, state.aliases] = await Promise.all([api("candidates"), api("slack-map"), api("leaves"), api("aliases")]);
  setPeople(people);
  $("leaveForm").user_id.innerHTML = '<option value="">고르기</option>' + state.people.map((u) => `<option value="${u.id}">${esc(u.name)}</option>`).join("");
  renderLeaves();
  renderSlack();
  renderJoined();
  renderDepts();
  renderAliases();
}

async function openPeriod(id) {
  state.bonus = null;
  state.period = await api("periods/" + id);
  renderPeriods();
  renderDetail();
  renderIndicators();
  await Promise.all([loadResults(), loadReview(), location.hash === "#bonus" && loadBonus(), resetCands()]);
}

/** 고치던 설정이 있으면 버려도 되는지 묻는다 */
const mayLeave = () => !state.period || !(indicatorsChanged() || reviewChanged() || bonusChanged()) || confirm("저장하지 않은 설정이 있습니다. 버리고 옮길까요?");

const start = run(async () => {
  if (!BPULSE_BOOT.owner) return renderShared($("shared"), await api("shared"));

  $("periods").onclick = run(async (e) => {
    const b = e.target.closest("button[data-id]");
    if (b && mayLeave()) await openPeriod(Number(b.dataset.id));
  });
  $("newPeriod").onclick = () => { if (mayLeave()) openDrawer(null); };
  $("editPeriod").onclick = () => openDrawer(state.period);
  $("closeDrawer").onclick = $("cancelDrawer").onclick = closeDrawer;
  $("drawer").onpointerdown = (e) => { if (e.target === $("drawer")) closeDrawer(); };   // 바깥의 어두운 곳
  $("drawer").oncancel = (e) => { if (!mayCloseDrawer()) e.preventDefault(); };          // Esc
  $("members").onchange = countMembers;
  $("periodForm").onsubmit = run(async () => {
    const info = readInfo();
    $("savePeriod").disabled = true;
    try {
      const got = editing ? await api("periods/" + editing.id, "PUT", info) : await api("periods", "POST", info);
      state.periods = await api("periods");
      $("drawer").close();
      if (!editing) {
        await openPeriod(got.id);
        return say("평가를 만들었습니다.");
      }
      state.period = got;
    } finally {
      $("savePeriod").disabled = false;
    }
    renderPeriods();
    renderDetail();
    await loadResults();
    // 고치던 리더 평가 설정은 남겨 둔다. 대상자 목록만 새로 그리면 고른 표시가 사라진다
    if (!reviewChanged()) await loadReview();
    if (location.hash === "#bonus") await loadBonus();
    await resetCands();
    say("평가 정보를 저장했습니다.");
  });
  $("askDelete").onclick = run(async () => {
    const { id, title, start_date, end_date } = editing;
    const got = await api(`periods/${id}/contents`);
    if (editing?.id !== id || !$("drawer").open) return;
    const gone = Object.entries(CONTENT_NAMES).filter(([k]) => got[k]).map(([k, [name, unit]]) => `<li>${name} <b>${got[k]}${unit}</b></li>`);
    $("deleteWhat").innerHTML = `<p class="target"><b>${esc(title)}</b><small>${esc(start_date)} ~ ${esc(end_date)}</small></p>
      ${gone.length ? `<p>아래 자료도 함께 지워집니다.</p><ul>${gone.join("")}</ul>` : "<p>딸린 자료는 없습니다.</p>"}
      <p class="alert">지우면 되돌릴 수 없습니다.${got.shares ? " 공유받은 사람도 더 이상 볼 수 없습니다." : ""}</p>`;
    deleting = got;
    $("deleteDialog").showModal();
    $("cancelDelete").focus();   // Enter 를 잘못 눌러도 지워지지 않게
  });
  $("cancelDelete").onclick = () => $("deleteDialog").close();
  $("doDelete").onclick = run(async () => {
    $("deleteDialog").close();
    state.periods = await api("periods/" + editing.id, "DELETE", { contents: deleting });
    $("drawer").close();
    if (!state.periods.length) return location.reload();
    await openPeriod(state.periods[0].id);
    say("평가를 지웠습니다.");
  });

  $("indicators").oninput = () => {
    previewSeq++;
    $("saveInd").disabled = true;
    clearTimeout(previewTimer);
    previewTimer = setTimeout(refreshPreview, 300);
  };
  $("resetInd").onclick = () => {
    clearTimeout(previewTimer);
    renderIndicators();
  };
  $("saveInd").onclick = run(async () => {
    $("saveInd").disabled = true;
    try {
      state.period = await api(`periods/${state.period.id}/indicators`, "PUT", { indicators: readIndicators() });
    } catch (err) {
      return note(err.message, true);
    }
    renderIndicators();
    await loadResults();
    note("설정을 저장했습니다.");
  });

  const one = (tail = "") => `periods/${state.period.id}/results/${state.person.id}${tail}`;
  $("byScore").onchange = renderResults;
  $("results").onclick = run(async (e) => {
    const b = e.target.closest("button[data-id]");
    if (b) setPerson(await api(`periods/${state.period.id}/results/${b.dataset.id}`));
  });
  $("person").onchange = run(async (e) => {
    if (e.target.dataset.level) {
      cands = await api(`periods/${state.period.id}/builds`, "PUT", { builds: [Number(e.target.dataset.level)], level: Number(e.target.value) });
      renderCands();
      setPerson(await api(one()));
      return say("활용 수준을 바꿨습니다. 점수에 바로 반영됩니다.");
    }
    if (!e.target.dataset.skip) return;
    const codes = [...$("person").querySelectorAll("[data-skip]:checked")].map((i) => i.dataset.skip);
    setPerson(await api(one("/skips"), "PUT", { codes }));
  });
  $("person").onclick = run(async (e) => {
    const id = e.target.dataset.del;
    if (!id || !confirm("이 기록을 지울까요?")) return;
    setPerson(await api(one("/" + id), "DELETE"));
    if (id.startsWith("builds/")) await resetCands();   // 후보에서 등록한 것이면 후보로 되돌아간다
  });
  $("person").onsubmit = run(async (e) => {
    const f = new FormData(e.target);
    if (e.target.id === "buildForm") {
      setPerson(await api(one("/builds"), "POST", { ...Object.fromEntries(f), level: Number(f.get("level")) }));
      return say("AI 개발 실적을 더했습니다.");
    }
    setPerson(await api(one("/recognitions"), "POST", { grade: Number(f.get("grade")), reason: f.get("reason") }));
    say("대표 인정 기여를 더했습니다.");
  });
  $("saveJoined").onclick = run(async () => {
    const joined = {};
    for (const i of $("joined").querySelectorAll("input")) {
      if (!i.reportValidity()) return;   // 날짜를 덜 적으면 빈 값으로 읽힌다. 지운 것으로 여기지 않게 막는다
      joined[i.dataset.uid] = i.value || null;
    }
    setPeople(await api("candidates", "PUT", { joined }));
    renderJoined();
    if (state.period) await loadResults();
    say("입사일을 저장했습니다.");
  });
  $("saveDepts").onclick = run(async () => {
    const depts = {};
    for (const i of $("depts").querySelectorAll("input")) depts[i.dataset.uid] = i.value.trim() || null;
    setPeople(await api("candidates", "PUT", { depts }));
    renderDepts();
    say("부서를 저장했습니다.");
  });
  $("leaveForm").onsubmit = run(async (e) => {
    const f = e.target;
    state.leaves = await api("leaves", "POST", { user_id: Number(f.user_id.value), start_on: f.start_on.value, end_on: f.end_on.value || null });
    f.reset();
    renderLeaves();
    if (state.period) await loadResults();
    say("휴직 기간을 더했습니다.");
  });
  $("leaves").onclick = run(async (e) => {
    const id = e.target.dataset.id;
    if (!id || !confirm("이 휴직 기록을 지울까요? 기준량이 원래대로 돌아갑니다.")) return;
    state.leaves = await api("leaves/" + id, "DELETE");
    renderLeaves();
    if (state.period) await loadResults();
    say("휴직 기록을 지웠습니다.");
  });
  const aliasChanged = async (text) => {
    await loadSettings();
    if (state.period) await openPeriod(state.period.id);
    say(text);
  };
  $("aliasForm").onsubmit = run(async (e) => {
    const f = e.target;
    if (!mayLeave()) return;
    await api("aliases", "POST", { user_id: Number(f.user_id.value), alias_id: Number(f.alias_id.value) });
    await aliasChanged("두 계정을 연결했습니다. 점수에 바로 반영됩니다.");
  });
  $("aliases").onclick = run(async (e) => {
    const id = e.target.dataset.id;
    if (!id || !mayLeave() || !confirm("이 연결을 끊을까요? 합친 계정의 기록은 다시 따로 셉니다.")) return;
    await api("aliases/" + id, "DELETE");
    await aliasChanged("연결을 끊었습니다.");
  });
  $("saveSlack").onclick = run(async () => {
    const map = {};
    $("slackMap").querySelectorAll("select").forEach((s) => { map[s.dataset.sid] = s.value ? Number(s.value) : null; });
    state.slack = await api("slack-map", "PUT", { map });
    renderSlack();
    if (state.period) await loadResults();
    say("담당자 연결을 저장했습니다.");
  });

  [state.periods] = await Promise.all([api("periods"), loadSettings()]);
  renderPeriods();
  if (state.periods[0]) return openPeriod(state.periods[0].id);
  renderDetail();
});
start();
