// 한 사람의 활동 이력과 점수 근거. 통계·점수 화면에서 이름을 누르면 연다.
// 포상 근거로 쓸 수 있게 점수 한 줄마다 어느 발표·어느 날에서 왔는지 보여 주고 CSV 로도 내려 준다
const MEMBER_KIND_LABELS = { done: "발표 완료", required: "필수 주제", material: "발표용 자료", reaction: "반응 남김" };
const MEMBER_REACTION_CAP = 3;
let MEMBER = { email: "", name: "", year: String(new Date().getFullYear()), data: null };

function memberOverlay() {
  let el = document.getElementById("memberOverlay");
  if (el) return el;
  el = document.createElement("div");
  el.className = "overlay";
  el.id = "memberOverlay";
  el.addEventListener("click", e => { if (e.target === el) closeMember(); });
  el.innerHTML = '<div class="sheet member-sheet" id="memberSheet"></div>';
  document.body.appendChild(el);
  return el;
}

// year 가 "" 이면 전체 기간이다. 주지 않으면 지난번 고른 해를 그대로 쓴다
function openMember(email, name, year) {
  MEMBER = { ...MEMBER, email, name: name || email, data: null };
  if (year !== undefined) MEMBER.year = year;
  memberOverlay().classList.add("open");
  loadMember();
}

// 이름·메일을 onclick 문자열에 넣지 않으려고 data-* 에서 읽는다
function openMemberFrom(el) {
  openMember(el.dataset.email, el.dataset.name, el.dataset.year);
}

const memberAttrs = (email, name, year) =>
  `tabindex="0" onclick="openMemberFrom(this)" onkeydown="if(event.key==='Enter')openMemberFrom(this)"
   data-email="${esc(email)}" data-name="${esc(name)}" data-year="${esc(year)}"`;

function closeMember() { memberOverlay().classList.remove("open"); }

function setMemberYear(y) {
  MEMBER.year = y;
  loadMember();
}

async function loadMember() {
  const sheet = document.getElementById("memberSheet");
  sheet.innerHTML = memberHeadHtml() + '<div class="sheet-body"><p class="muted">불러오는 중…</p></div>';
  const q = new URLSearchParams({ email: MEMBER.email });
  if (MEMBER.year) { q.set("start", `${MEMBER.year}-01-01`); q.set("end", `${MEMBER.year}-12-31`); }
  try {
    MEMBER.data = await api(`/magazineapi/score/member?${q}`);
  } catch (e) {
    sheet.innerHTML = memberHeadHtml() + `<div class="sheet-body"><p class="muted">${esc(e.message)}</p></div>`;
    return;
  }
  sheet.innerHTML = memberHeadHtml() + memberBodyHtml() + memberFootHtml();
}

function memberYears() {
  const years = new Set([String(new Date().getFullYear())]);
  APP.topics.forEach(t => {
    const d = t.done_date || t.planned_date;
    if (d) years.add(String(d).slice(0, 4));
  });
  return [...years].sort().reverse();
}

const memberInYear = d => !MEMBER.year || String(d || "").startsWith(MEMBER.year);
const sameEmail = (a, b) => String(a || "").toLowerCase() === String(b || "").toLowerCase();
const receivedOf = t => EMOTIONS.reduce((s, e) => s + emotionCount(t, e.kind), 0);

// 같은 사람의 합친 계정까지. 첫 번째가 대표 계정이다
const memberEmails = () => MEMBER.data?.emails || [MEMBER.email];

// 날짜가 없는 예정 발표는 어느 해에나 보인다 — 아직 일정이 안 잡혔을 뿐 진행 중이다
function memberTopics() {
  const emails = memberEmails();
  return APP.topics
    .filter(t => emails.some(e => sameEmail(t.presenter_email, e)))
    .filter(t => {
      const d = t.done_date || t.planned_date;
      return d ? memberInYear(d) : !t.done_date;
    })
    .sort((a, b) => String(b.done_date || b.planned_date || "9999").localeCompare(String(a.done_date || a.planned_date || "9999")));
}

function memberHeadHtml() {
  const options = [["", "전체 기간"], ...memberYears().map(y => [y, `${y}년`])]
    .map(([v, l]) => `<option value="${v}"${v === MEMBER.year ? " selected" : ""}>${l}</option>`).join("");
  return `<div class="sheet-head">
    <div><span class="k">구성원 활동</span><h2>${esc(MEMBER.name)}</h2>
      <span class="muted member-mail">${esc(memberEmails().join(" · "))}</span></div>
    <select class="member-year" onchange="setMemberYear(this.value)">${options}</select>
  </div>`;
}

function memberEventNote(e) {
  if (e.kind === "material") {
    const files = e.files || [];
    return files.length > 1
      ? `파일 ${files.length}개를 1건으로 셈 · ${files.join(", ")}`
      : files.join(", ");
  }
  if (e.kind === "reaction") {
    return e.count > MEMBER_REACTION_CAP
      ? `반응 ${e.count}건 · 하루 최대 ${MEMBER_REACTION_CAP}점`
      : `반응 ${e.count}건`;
  }
  return "";
}

function memberBodyHtml() {
  const d = MEMBER.data;
  const topics = memberTopics();
  const done = topics.filter(t => t.done_date);
  const planned = topics.filter(t => !t.done_date);
  const count = kind => d.events.filter(e => e.kind === kind).length;
  const reactionsLeft = d.events.filter(e => e.kind === "reaction").reduce((s, e) => s + e.count, 0);
  const received = done.reduce((s, t) => s + receivedOf(t), 0);

  const tiles = `<div class="member-tiles">
    <div><span>점수</span><b>${d.total}점</b></div>
    <div><span>발표 완료</span><b>${done.length}건</b><i>필수 ${count("required")}건</i></div>
    <div><span>발표 예정</span><b>${planned.length}건</b><i>점수 미반영</i></div>
    <div><span>발표용 자료</span><b>${count("material")}건</b><i>끝난 발표당 1건으로 셈</i></div>
    <div><span>받은 반응</span><b>${received}</b></div>
    <div><span>남긴 반응</span><b>${reactionsLeft}</b><i>${count("reaction")}일</i></div>
  </div>`;

  const history = topics.length
    ? `<table class="rtable member-table"><thead><tr>
        <th>아티클</th><th>상태</th><th>날짜</th><th>자료</th><th>받은 반응</th></tr></thead>
      <tbody>${topics.map(t => `<tr>
        <th>${esc(t.title)}<small>${esc([t.magazine, t.volume].filter(Boolean).join(" "))}</small></th>
        <td>${esc(t.status)}</td>
        <td>${t.done_date || t.planned_date ? dotDate(esc(t.done_date || t.planned_date)) : "미정"}</td>
        <td>${(t.materials || []).length ? `${t.materials.length}개` : "—"}</td>
        <td>${t.done_date ? receivedOf(t) : "—"}</td></tr>`).join("")}</tbody></table>`
    : '<p class="muted">이 기간에 맡은 발표가 없습니다.</p>';

  const evidence = d.events.length
    ? `<table class="rtable member-table"><thead><tr>
        <th>날짜</th><th>항목</th><th>근거</th><th>점수</th></tr></thead>
      <tbody>${d.events.map(e => `<tr>
        <th>${dotDate(esc(e.date))}</th>
        <td>${esc(MEMBER_KIND_LABELS[e.kind] || e.kind)}</td>
        <td class="note">${esc(e.title || "")}${e.title && memberEventNote(e) ? "<br>" : ""}<small>${esc(memberEventNote(e))}</small></td>
        <td>+${e.points}</td></tr>`).join("")}</tbody></table>`
    : '<p class="muted">이 기간에 쌓인 점수가 없습니다.</p>';

  return `<div class="sheet-body">
    ${tiles}
    <div><h3 class="member-h">발표 이력</h3>${history}</div>
    <div><h3 class="member-h">점수 근거</h3>
      <p class="muted member-rule">${esc(typeof SCORE_RULE !== "undefined" ? SCORE_RULE
        : "발표 완료 10 · 필수 주제 +5 · 발표용 자료 +3 (끝난 발표당 1건) · 반응 1 (하루 최대 3) · 발표 예정은 점수 미반영")}</p>${evidence}</div>
  </div>`;
}

function memberFootHtml() {
  return `<div class="sheet-foot">
    <button class="btn-ghost" onclick="downloadMemberCsv()"${MEMBER.data.events.length ? "" : " disabled"}>근거 CSV 내려받기</button>
    <button class="btn-submit" onclick="closeMember()">닫기</button>
  </div>`;
}

function downloadMemberCsv() {
  const cell = v => `"${String(v ?? "").replace(/"/g, '""')}"`;
  const rows = [["이름", "메일", "날짜", "항목", "아티클", "근거", "점수"],
    ...MEMBER.data.events.map(e => [MEMBER.name, MEMBER.email, e.date, MEMBER_KIND_LABELS[e.kind] || e.kind,
      e.title || "", memberEventNote(e), e.points])];
  // 엑셀이 한글을 깨지 않게 BOM 을 붙인다
  const blob = new Blob(["\ufeff" + rows.map(r => r.map(cell).join(",")).join("\r\n")], { type: "text/csv" });
  const a = document.createElement("a");
  a.href = URL.createObjectURL(blob);
  a.download = `점수근거_${MEMBER.name}_${MEMBER.year || "전체"}.csv`;
  a.click();
  URL.revokeObjectURL(a.href);
}
