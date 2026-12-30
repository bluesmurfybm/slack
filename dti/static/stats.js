const STATS_MONTHS = 6;
const STATS_ROUNDS = 6;
let STATS_ROUND = queryOf("round");
let STATS_SEQ = 0;

function setStatsRound(v) {
  STATS_ROUND = v;
  writeQuery({ round: v }, false);
  renderStatsPage();
}

function monthKey(d) { return String(d || "").slice(0, 7); }

function recentMonths(n) {
  const now = new Date(), out = [];
  for (let i = n - 1; i >= 0; i--) {
    const d = new Date(now.getFullYear(), now.getMonth() - i, 1);
    out.push({
      key: `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`,
      label: `${d.getMonth() + 1}월`,
    });
  }
  return out;
}

// 같은 사람의 합친 계정은 대표 계정 메일로 센다(연결은 BluePulse 설정에서 한다)
function mainEmail(email) {
  const key = String(email || "").toLowerCase();
  const m = (typeof MEMBERS !== "undefined" ? MEMBERS : []).find(x => x.main_email && x.email.toLowerCase() === key);
  return m ? m.main_email : email;
}
const spokeCount = done => new Set(done.filter(t => t.presenter_email).map(t => mainEmail(t.presenter_email).toLowerCase())).size;

const doneOf = rows => rows.filter(t => t.done_date);

// 관리자가 아니면 active인 아티클이 없는 회차의 title을 비운다. 회차를 빼면 관리자 화면과 숫자가 달라진다
const statsRounds = () => APP.me.is_admin ? APP.rounds
  : APP.rounds.map(r => topicsOfRound(r.id).some(t => t.active) ? r : { ...r, title: "" });

// 고른 회차에서 끝나는 최근 회차들. 회차 하나 안에서는 월별 막대가 의미가 없다
function recentRoundBars(round) {
  const asc = [...statsRounds()].sort((a, b) => a.no - b.no);
  const end = asc.findIndex(r => r.id === round.id);
  return asc.slice(Math.max(0, end - STATS_ROUNDS + 1), end + 1).map(r => ({
    key: r.id, label: `${r.no}회`, v: doneOf(topicsOfRound(r.id)).length,
  }));
}

function statsData(round, scores) {
  const totals = scores && new Map(scores.map(r => [r.email.toLowerCase(), r.total]));
  const scoreOf = email => totals ? totals.get(email.toLowerCase()) || 0 : null;
  const all = round ? topicsOfRound(round.id) : APP.topics;
  const done = doneOf(all);

  const bars = round ? recentRoundBars(round) : recentMonths(STATS_MONTHS).map(m => ({
    ...m, v: done.filter(t => monthKey(t.done_date) === m.key).length,
  }));
  const cur = bars[bars.length - 1].v;
  const prev = bars.length > 1 ? bars[bars.length - 2].v : 0;

  const waiting = all.filter(t => t.status === "미지정" && t.active && !t.archived).length;

  const spoke = spokeCount(done);
  const headcount = (typeof MEMBERS !== "undefined" ? MEMBERS.filter(m => !m.main_email).length : 0);
  const rate = headcount ? Math.round(spoke / headcount * 100) : 0;

  const likes = all.reduce((s, t) => s + emotionCount(t, "like"), 0);

  const teams = (APP.me.all_teams || []).map(team => {
    const rows = all.filter(t => t.team === team);
    const claimed = rows.filter(t => t.presenter_email).length;
    return { team, claimed, total: rows.length,
             pct: rows.length ? Math.round(claimed / rows.length * 100) : 0 };
  });

  const byPresenter = {};
  done.forEach(t => {
    if (!t.presenter_email) return;
    const email = mainEmail(t.presenter_email), key = email.toLowerCase();
    byPresenter[key] ??= { email, name: t.presenter || t.presenter_email, v: 0 };
    byPresenter[key].v++;
  });
  const rank = Object.values(byPresenter)
    .map(p => ({ ...p, score: scoreOf(p.email) }))
    .sort((a, b) => b.score - a.score || b.v - a.v || a.name.localeCompare(b.name, "ko"))
    .slice(0, 5);

  const fields = [...new Set(all.map(t => t.field).filter(Boolean))]
    .map(f => {
      const c = all.filter(t => t.field === f).length;
      return { f, c, pct: all.length ? Math.round(c / all.length * 100) : 0 };
    }).sort((a, b) => b.c - a.c);

  const reactions = EMOTIONS.filter(e => e.kind !== "like")
    .map(e => ({ ...e, v: all.reduce((s, t) => s + emotionCount(t, e.kind), 0) }))
    .sort((a, b) => b.v - a.v);

  return { round, all, done, bars, cur, prev, waiting, spoke, headcount,
           rate, likes, teams, rank, fields, reactions,
           people: memberActivity(all, scores || []).map(p => ({ ...p, score: scoreOf(p.email) })) };
}

// 명단 전원과, 명단에서 빠졌어도 발표 기록이 있는 사람. 발표가 없는 사람도 보여야 참여를 챙길 수 있다
function memberActivity(rows, scores) {
  const people = new Map();
  const add = (email, name) => {
    const key = String(email).toLowerCase();
    if (!people.has(key)) people.set(key, { email, name: name || email, done: 0, planned: 0, material: 0, received: 0 });
    return people.get(key);
  };
  (typeof MEMBERS !== "undefined" ? MEMBERS : []).filter(m => !m.main_email).forEach(m => add(m.email, m.name));
  rows.filter(t => t.presenter_email).forEach(t => {
    const p = add(mainEmail(t.presenter_email), t.presenter);
    if (t.done_date) {
      p.done++;
      if ((t.materials || []).length) p.material++;
      p.received += EMOTIONS.reduce((s, e) => s + emotionCount(t, e.kind), 0);
    } else {
      p.planned++;
    }
  });
  scores.filter(r => r.total > 0).forEach(r => add(r.email, r.name));
  return [...people.values()].sort((a, b) =>
    b.done - a.done || b.planned - a.planned || a.name.localeCompare(b.name, "ko"));
}

function memberActivityHtml(people) {
  if (!people.length) return "";
  return `<div class="box2" style="margin-top:14px">
    <h3>구성원별 활동 <span class="muted" style="font-weight:600">· 이름을 누르면 발표 이력과 점수 근거를 봅니다</span></h3>
    <p class="muted" style="margin-bottom:10px">점수는 발표 완료만 셉니다. 발표 예정과 그 자료는 완료 처리한 뒤에 반영됩니다.</p>
    <div class="rtable-scroll"><table class="rtable">
      <thead><tr><th>구성원</th><th>발표 완료</th><th>발표 예정 (점수 미반영)</th><th>자료 올린 발표</th><th>받은 반응</th><th>점수</th></tr></thead>
      <tbody>${people.map(p => `<tr class="click" ${memberAttrs(p.email, p.name, "")}>
        <th>${esc(p.name)}</th><td>${p.done}</td><td>${p.planned}</td><td>${p.material}</td><td>${p.received}</td><td>${p.score ?? "—"}</td>
      </tr>`).join("")}</tbody>
    </table></div>
  </div>`;
}

function deltaHtml(cur, prev, before, same) {
  const d = cur - prev;
  if (!d) return `<i class="flat">${same}</i>`;
  return `<i class="${d > 0 ? "up" : "down"}">${d > 0 ? "▲" : "▼"} ${before} 대비 ${d > 0 ? "+" : ""}${d}</i>`;
}

function barsHtml(bars) {
  const max = Math.max(1, ...bars.map(m => m.v));
  return `<div class="bars">${bars.map(m => `
    <div class="b"><em>${m.v}</em>
      <i style="height:${Math.round(m.v / max * 100)}%"></i>
      <span>${m.label}</span></div>`).join("")}</div>`;
}

const hbar = (name, pct, value) => `<div class="hbar">
  <span class="nm">${esc(name)}</span>
  <span class="tr"><i style="width:${pct}%"></i></span>
  <span class="vl">${esc(value)}</span></div>`;

function roundCompareRow(name, rows) {
  const done = doneOf(rows);
  const spoke = spokeCount(done);
  const likes = rows.reduce((s, t) => s + emotionCount(t, "like"), 0);
  return `<tr><th>${esc(name)}</th><td>${rows.length}</td><td>${done.length}</td>
    <td>${spoke}</td><td>${likes}</td></tr>`;
}

function roundCompareHtml() {
  const rounds = [...statsRounds()].sort(byRoundNoDesc);
  if (!rounds.length) return "";
  const loose = APP.topics.filter(t => t.round_id == null);
  return `<div class="box2" style="margin-top:14px">
    <h3>회차 비교</h3>
    <table class="rtable">
      <thead><tr><th>회차</th><th>아티클</th><th>발표 완료</th><th>발표한 사람</th><th>좋아요</th></tr></thead>
      <tbody>${rounds.map(r => roundCompareRow(roundLabel(r), topicsOfRound(r.id))).join("")}
        ${loose.length ? roundCompareRow("회차 없음", loose) : ""}</tbody>
    </table>
  </div>`;
}

function statsRoundPicker(round) {
  const rounds = [...statsRounds()].sort(byRoundNoDesc);
  if (!rounds.length) return "";
  const picked = round ? String(round.id) : "";
  const options = [["", "전체"], ...rounds.map(r => [String(r.id), roundLabel(r)])]
    .map(([v, l]) => `<option value="${v}"${v === picked ? " selected" : ""}>${esc(l)}</option>`).join("");
  const note = round ? '<span class="muted">회차 점수에는 반응 점수가 들어가지 않습니다 · 이름을 누르면 전체 기간 점수를 봅니다</span>' : "";
  return `<div class="stats-head">${note}<select onchange="setStatsRound(this.value)">${options}</select></div>`;
}

function statsHtml(round, scores) {
  const d = statsData(round, scores);
  const perTalk = d.done.length ? (d.likes / d.done.length).toFixed(1) : "0.0";
  return `${statsRoundPicker(d.round)}
  <div class="stats">
    ${d.round
      ? `<div class="stat"><span>이 회차 발표</span><b>${d.cur}건</b>${deltaHtml(d.cur, d.prev, "이전 회차", "이전 회차와 같음")}</div>`
      : `<div class="stat"><span>이번 달 발표</span><b>${d.cur}건</b>${deltaHtml(d.cur, d.prev, "전월", "전월과 같음")}</div>`}
    <div class="stat"><span>예약 대기</span><b>${d.waiting}건</b><i class="flat">노출 중인 미지정 아티클</i></div>
    <div class="stat"><span>구성원 참여율</span><b>${d.rate}%</b><i class="flat">${d.spoke}/${d.headcount}명 발표 경험</i></div>
    <div class="stat"><span>누적 좋아요</span><b>${d.likes}</b><i class="flat">발표당 평균 ${perTalk}</i></div>
  </div>

  <div class="statgrid">
    <div class="box2">
      <h3>${d.round ? "회차별 발표 건수" : "월별 발표 건수"}</h3>
      ${barsHtml(d.bars)}
    </div>
    <div class="box2">
      <h3>팀별 예약률</h3>
      ${d.teams.length
        ? d.teams.map(t => hbar(t.team, t.pct, `${t.claimed}/${t.total}`)).join("")
        : '<p class="muted">팀 데이터가 없습니다.</p>'}
      <h3 style="margin-top:22px">발표 랭킹</h3>
      ${d.rank.length
        ? d.rank.map((r, i) =>
            `<div class="rank click" ${memberAttrs(r.email, r.name, "")}><span class="n">${i + 1}</span>
             <span class="nm">${esc(r.name)}</span><span class="v">${r.v}회 · ${r.score === null ? "—" : `${r.score}점`}</span></div>`).join("")
        : '<p class="muted">아직 발표 기록이 없습니다.</p>'}
    </div>
  </div>

  <div class="statgrid" style="margin-top:14px">
    <div class="box2">
      <h3>분야별 분포</h3>
      ${d.fields.length
        ? d.fields.map(f => hbar(f.f, f.pct, `${f.c}건`)).join("")
        : '<p class="muted">분야 데이터가 없습니다.</p>'}
    </div>
    <div class="box2">
      <h3>많이 받은 리액션</h3>
      ${d.reactions.map(r =>
        `<div class="rank"><span class="nm">${r.icon} ${esc(r.label)}</span>
         <span class="v">${r.v}</span></div>`).join("")}
    </div>
  </div>
  ${memberActivityHtml(d.people)}
  ${roundCompareHtml()}`;
}

async function renderStatsPage() {
  const seq = ++STATS_SEQ;
  const round = statsRounds().find(r => r.id === Number(STATS_ROUND)) || null;
  let scores = null;
  try {
    scores = await api(`/magazineapi/score${round ? `?round_id=${round.id}` : ""}`);
  } catch (e) { }
  if (seq !== STATS_SEQ) return;
  if (!scores) showToast("점수를 불러오지 못했습니다");
  document.getElementById("statsPage").innerHTML = statsHtml(round, scores);
}
