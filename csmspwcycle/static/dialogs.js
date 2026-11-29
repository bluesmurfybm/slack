/* ---------- 대학 고르기 (검색 + 버전별 묶음) — 설정의 변경 제외, 지금 실행의 대상 선택이 같이 쓴다 ---------- */
// state: { el, picked: Map(school_id -> reason), reasons: 사유 칸을 보일지, skip: Set(고를 수 없는 대학), q, onChange }
function makePicker(elId, opts) {
  const state = Object.assign({ el: document.getElementById(elId), picked: new Map(), reasons: false, skip: new Set(), q: "", onChange: () => { } }, opts);
  state.el.innerHTML = `
    <div class="pk-search"><input type="text" placeholder="대학 이름 검색" autocomplete="off"></div>
    <div class="pk-list"></div>`;
  state.el.querySelector(".pk-search input").addEventListener("input", (e) => { state.q = e.target.value.trim().toLowerCase(); drawPicker(state); });
  state.el.querySelector(".pk-list").addEventListener("change", (e) => onPickerChange(state, e));
  state.el.querySelector(".pk-list").addEventListener("input", (e) => {
    if (e.target.classList.contains("pk-reason")) state.picked.set(+e.target.dataset.id, e.target.value);
  });
  drawPicker(state);
  return state;
}

function pickerSchools(state) {
  return APP.schools.filter((s) => !state.q || s.name.toLowerCase().includes(state.q));
}

function drawPicker(state) {
  const groups = new Map();
  for (const s of pickerSchools(state)) {
    if (!groups.has(s.ver)) groups.set(s.ver, []);
    groups.get(s.ver).push(s);
  }
  let html = "";
  for (const ver of [...groups.keys()].sort(verCompare)) {
    const list = groups.get(ver);
    const can = list.filter((s) => !state.skip.has(s.school_id));
    const on = can.filter((s) => state.picked.has(s.school_id)).length;
    html += `<label class="pk-group"><input type="checkbox" data-ver="${esc(ver)}" ${can.length && on === can.length ? "checked" : ""} ${can.length ? "" : "disabled"}>
      <b>${esc(verLabel(ver))}</b><span class="n">${on} / ${list.length}</span></label>`;
    for (const s of list) {
      const skip = state.skip.has(s.school_id);
      const picked = state.picked.has(s.school_id);
      const env = [s.dev ? "테스트" : "", s.ops ? "운영" : ""].filter(Boolean).join("·") || "주소 없음";
      html += `<div class="pk-row ${skip ? "skip" : ""}">
        <label><input type="checkbox" data-id="${s.school_id}" ${picked ? "checked" : ""} ${skip ? "disabled" : ""}>
          <span class="pk-name">${esc(s.name)}</span><span class="pk-env">${skip ? "변경 제외" : env}</span></label>
        ${state.reasons && picked ? `<input type="text" class="pk-reason" data-id="${s.school_id}" maxlength="500" placeholder="제외 사유" value="${esc(state.picked.get(s.school_id) || "")}">` : ""}
      </div>`;
    }
  }
  state.el.querySelector(".pk-list").innerHTML = html || `<div class="pk-none">대학이 없습니다</div>`;
  state.onChange(state);
}

function onPickerChange(state, e) {
  const t = e.target;
  if (t.type !== "checkbox") return;
  if (t.dataset.ver !== undefined) {
    // 버전 머리줄 — 지금 보이는(검색된) 그 버전 대학 전부
    for (const s of pickerSchools(state)) {
      if (s.ver !== t.dataset.ver || state.skip.has(s.school_id)) continue;
      if (t.checked) { if (!state.picked.has(s.school_id)) state.picked.set(s.school_id, ""); }
      else state.picked.delete(s.school_id);
    }
  } else {
    const id = +t.dataset.id;
    if (t.checked) state.picked.set(id, state.picked.get(id) || "");
    else state.picked.delete(id);
  }
  drawPicker(state);
}

async function loadSchools() {
  APP.schools = (await api("/schools")).schools;
}

/* ---------- 설정 ---------- */
let excludePicker = null;

function addMonths(dateStr, months) {
  const d = new Date(dateStr + "T00:00:00");
  const day = d.getDate();
  d.setDate(1);
  d.setMonth(d.getMonth() + months);
  d.setDate(Math.min(day, new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate()));
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
}

async function openSettings() {
  try {
    const [s] = await Promise.all([api("/settings"), loadSchools()]);
    APP.settings = s;
  } catch (e) { showToast(e.message); return; }
  const s = APP.settings;
  document.getElementById("s-enabled").checked = s.enabled;
  document.getElementById("s-interval").value = s.interval_months;
  document.getElementById("s-next").value = s.next_run_at.slice(0, 10);
  document.getElementById("s-worker").className = "worker-note " + (s.worker.alive ? "ok" : "bad");
  document.getElementById("s-worker").textContent = s.worker.alive
    ? `작업기 정상 — 마지막 접속 ${s.worker.seen_at}${s.worker.host ? " (" + s.worker.host + ")" : ""}`
    : `작업기 응답 없음${s.worker.seen_at ? " — 마지막 접속 " + s.worker.seen_at : ""}. 사무실의 envlog 중계(office_relay)가 떠 있어야 주기에 맞춰 실행됩니다.`;
  excludePicker = makePicker("excludePicker", {
    picked: new Map(APP.schools.filter((x) => x.excluded).map((x) => [x.school_id, x.reason])),
    reasons: true,
    onChange: (st) => { document.getElementById("s-count").textContent = `변경 제외 ${st.picked.size}곳`; },
  });
  document.getElementById("settingsOverlay").classList.add("open");
}
function closeSettings() {
  document.getElementById("settingsOverlay").classList.remove("open");
}

// 켤 때 다음 실행일이 비었거나 지났으면 오늘 + 주기로 채운다 — 켜자마자 전체가 바뀌는 일이 없게
function onEnabledToggle() {
  const next = document.getElementById("s-next");
  const today = APP.settings.now.slice(0, 10);
  if (document.getElementById("s-enabled").checked && (!next.value || next.value <= today)) {
    next.value = addMonths(today, Math.max(1, +document.getElementById("s-interval").value || 1));
  }
}
function onIntervalChange() {
  const el = document.getElementById("s-interval");
  el.value = Math.max(1, Math.min(APP.boot.interval_max, Math.round(+el.value || 1)));
}

async function saveSettings() {
  const btn = document.getElementById("s-save");
  btn.disabled = true;
  try {
    APP.settings = await sendJSON("PUT", "/settings", {
      enabled: document.getElementById("s-enabled").checked,
      interval_months: +document.getElementById("s-interval").value,
      next_run_at: document.getElementById("s-next").value,
    });
    await sendJSON("PUT", "/exclude", {
      excluded: [...excludePicker.picked].map(([school_id, reason]) => ({ school_id, reason })),
    });
    closeSettings();
    renderHeader();
    showToast("설정을 저장했습니다");
  } catch (e) { showToast(e.message); }
  btn.disabled = false;
}

/* ---------- 지금 실행 ---------- */
let runPicker = null;
const radio = (name) => document.querySelector(`input[name="${name}"]:checked`).value;

async function openRunForm() {
  try { await loadSchools(); } catch (e) { showToast(e.message); return; }
  document.querySelector('input[name="r-kind"][value="check"]').checked = true;
  document.querySelector('input[name="r-env"][value="dev"]').checked = true;
  document.querySelector('input[name="r-scope"][value="pick"]').checked = true;
  runPicker = makePicker("runPicker", {
    skip: new Set(APP.schools.filter((x) => x.excluded).map((x) => x.school_id)),
    onChange: () => updateRunForm(),
  });
  updateRunForm();
  document.getElementById("runOverlay").classList.add("open");
}
function closeRunForm() {
  document.getElementById("runOverlay").classList.remove("open");
}

function updateRunForm() {
  if (!runPicker) return;
  const kind = radio("r-kind"), env = radio("r-env"), all = radio("r-scope") === "all";
  runPicker.el.style.display = all ? "none" : "";
  const n = all ? APP.schools.filter((s) => !s.excluded).length : runPicker.picked.size;
  document.getElementById("r-count").textContent = `대상 ${n}곳` + (all ? " (변경 제외 대학은 빠집니다)" : "");
  const warn = document.getElementById("r-warn");
  if (kind === "check") {
    warn.className = "run-warn info";
    warn.textContent = "사전 점검: EnvHub 계정으로 로그인해 비밀번호·아이디 변경 화면이 열리는지만 확인합니다. 저장은 하지 않습니다. (사이트에 관리자 로그인 기록은 남습니다)";
  } else {
    warn.className = "run-warn danger";
    warn.textContent = `실제 변경: ${ENV_LABEL[env]} 사이트 ${n}곳의 관리자 비밀번호를 새로 만들어 바꾸고 EnvHub 에 저장합니다.`
      + (env !== "dev" ? ` 운영은 아이디가 ${APP.boot.ops_id_from} 인 곳을 ${APP.boot.ops_id_to} 로 바꿉니다.` : "");
  }
  const btn = document.getElementById("r-submit");
  btn.textContent = kind === "check" ? "사전 점검 실행" : "실제 변경 실행";
  btn.disabled = n === 0;
}

function submitRunForm() {
  const kind = radio("r-kind"), env = radio("r-env"), all = radio("r-scope") === "all";
  const body = { kind, env, school_ids: all ? null : [...runPicker.picked.keys()] };
  const go = async () => {
    try {
      const run = await sendJSON("POST", "/runs", body);
      closeRunForm();
      APP.runId = run.id;
      await loadRuns(false);
      showToast(APP.settings && APP.settings.worker.alive ? "회차를 만들었습니다. 작업기가 곧 처리합니다" : "회차를 만들었습니다. 작업기가 응답하지 않아 대기 상태로 남습니다");
    } catch (e) { showToast(e.message); }
  };
  if (kind === "check") { go(); return; }
  const n = all ? APP.schools.filter((s) => !s.excluded).length : runPicker.picked.size;
  openConfirm("실제 변경 실행", `${ENV_LABEL[env]} 사이트 ${n}곳의 관리자 비밀번호를 지금 바꿉니다. 되돌릴 수 없습니다.`, "변경 시작", go);
}
