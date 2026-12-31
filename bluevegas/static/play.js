/* BlueVegas 화면 — 판 목록·통계, 판 만들기, 사다리·돌림판·카드 연출.
 *
 * 추첨 결과는 서버가 정해서 준다(game.result). 여기의 사다리·돌림판·카드는 그 결과를 보여 주는
 * 연출일 뿐이다 — 어떤 카드를 누르든, 돌림판이 어떻게 돌든 결과는 이미 정해져 있다.
 * 그래서 '어디까지 공개했는지'(S.rev)는 이 브라우저만의 상태이고, 다시 보기는 몇 번이든 된다.
 *
 * 의존 라이브러리 없음. 전역을 더럽히지 않게 통째로 감싼다.
 */
(() => {
'use strict';

const HAS_DOM = typeof document !== 'undefined';   // 시험(node)에서는 화면이 없다
const $ = id => (HAS_DOM ? document.getElementById(id) : null);
const CSRF = HAS_DOM ? document.querySelector('meta[name="csrf-token"]').content : '';
const KIND_ICON = { ladder: '🪜', wheel: '🎡', card: '🃏', race: '🏁', plinko: '🔮', slot: '🎰', balloon: '🎈', rps: '✊', ox: '⭕', dash: '🏎️', bak: '🎊', dart: '🎯' };

const S = {
  me: null, members: [], games: [], stats: null,
  limits: { min_players: 1, max_players: 30 },
  tab: 'list', filter: 'all', year: '',
  cur: null,          // 열어 둔 판 id
  rev: new Set(),     // 공개한 참가자 순번
  cards: {},          // 카드 뽑기: 카드 번호 → 참가자 순번
  token: 0,           // 판을 바꾸거나 건너뛰면 올린다 — 돌던 연출이 끝나도 반영하지 않게
  busy: false, auto: false,
  pickFor: null,      // 번호 고르기: 만든 사람이 지금 누구 번호를 고르는 중인지(참가자 순번)
  form: null, lastLoad: 0,
};

/* ================= 공통 ================= */

function esc(s) {
  return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
function won(n) { return Number(n || 0).toLocaleString('ko-KR') + '원'; }
function toNum(v) { const n = parseInt(String(v == null ? '' : v).replace(/[^\d]/g, ''), 10); return n > 0 ? n : 0; }
function cut(s, n) { s = String(s); return s.length > n ? s.slice(0, n - 1) + '…' : s; }
function sleep(ms) { return new Promise(r => setTimeout(r, ms)); }
/** 놀이판이 쓸 수 있는 너비. 휴대폰에서는 좁아서 사다리·구슬판의 칸을 그만큼 줄인다 */
function stageWidth() {
  if (S.focus) return 924;   // 전체 화면에서는 넉넉한 기준 너비로 그리고, 화면 크기에는 통째로 키워 맞춘다(fitStage)
  const el = $('stage');
  return Math.max(280, ((el && el.clientWidth) || 960) - 36);
}
/**
 * 좁은 칸에 들어갈 글 — 금액은 '20,000원' → '2만', '5,000원' → '5천' 으로 줄이고, 나머지는 자른다.
 * 온전한 글은 title 에 있어 길게 누르거나 마우스를 올리면 보인다.
 */
function fitText(txt, gap) {
  if (gap > 80) return cut(txt, 8);
  const m = /^([\d,]+)원$/.exec(txt);
  if (m && txt.length > (gap >= 56 ? 5 : 4)) {
    const n = parseInt(m[1].replace(/,/g, ''), 10);
    if (n >= 10000) return String(Math.round(n / 100) / 100) + '만';
    if (n >= 1000) return String(Math.round(n / 10) / 100) + '천';
  }
  return cut(txt, gap >= 56 ? 5 : 4);
}
function fitName(name, gap) { return cut(name, gap > 80 ? 6 : gap >= 56 ? 4 : 3); }

function hue(i) { return Math.round((i * 137.5) % 360); }
function rand(n) { return Math.floor(Math.random() * n); }

/* 효과음(static/sfx.js) — 없거나 꺼져 있으면 아무 일도 없다 */
const SFX = (typeof window !== 'undefined' && window.BV_SFX) || null;
function sfx(name) { if (SFX) SFX.play(name); }
/** 연출 도중에 낼 소리 — 그 사이 판을 닫거나 건너뛰면 내지 않는다 */
function sfxAt(ms, name) { const token = S.token; setTimeout(() => { if (token === S.token) sfx(name); }, ms); }
function sfxEvery(gap, until, name) { for (let t = 0; t < until; t += gap) sfxAt(t, name); }
function soundBtnText() { return SFX && SFX.enabled() ? '🔊' : '🔇'; }
function toggleSound() {
  if (!SFX || !SFX.supported()) { toast('이 브라우저는 효과음을 낼 수 없습니다', true); return; }
  const on = SFX.toggle();
  if (HAS_DOM) document.querySelectorAll('[data-sound]').forEach(b => { b.textContent = soundBtnText(); });
  toast(on ? '🔊 효과음을 켰습니다' : '🔇 효과음을 껐습니다');
}
function medal(r) { return r < 3 ? ['🥇', '🥈', '🥉'][r] : `${r + 1}등`; }

/** 짧은 진동(되는 휴대폰에서만) — 부딪힘·명중처럼 손에 느껴져야 하는 일에 쓴다. 효과음을 끄면 같이 꺼진다 */
function buzz(ms) {
  try { if (typeof navigator !== 'undefined' && navigator.vibrate && (!SFX || SFX.enabled())) navigator.vibrate(ms); } catch (e) { /* 못 해도 그만 */ }
}

/**
 * 실시간 놀이가 도는 동안은 화면이 꺼지지 않게 한다(휴대폰은 가만히 보고만 있으면 꺼진다 — 그 사이 차례를 놓친다).
 * 되는 브라우저에서만 되고, 탭이 가려지면 브라우저가 스스로 풀므로 다시 보일 때 또 건다.
 */
let wakeLock = null;
function keepAwake() {
  const g = game(), want = !!(g && g.is_live && g.status !== 'done') && document.visibilityState === 'visible';
  if (want && !wakeLock && navigator.wakeLock && navigator.wakeLock.request) {
    wakeLock = true;   // 요청하는 동안 또 부르지 않게
    navigator.wakeLock.request('screen').then(w => { wakeLock = w; w.addEventListener('release', () => { if (wakeLock === w) wakeLock = null; }); })
      .catch(() => { wakeLock = null; });
  } else if (!want && wakeLock && wakeLock.release) {
    const w = wakeLock; wakeLock = null;
    w.release().catch(() => {});
  }
}

let toastTimer = 0;
function toast(msg, bad) {
  if (bad) sfx('error');
  const t = $('toast');
  t.textContent = msg;
  t.className = 'toast show' + (bad ? ' bad' : '');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { t.className = 'toast'; }, bad ? 4200 : 2600);
}

const ART = (typeof window !== 'undefined' && window.BV_ART) || {};   // static/art.js — 놀이 그림
function art(kind) { return ART[kind] || (kind === 'dart' ? ART.balloon : '') || ''; }   // 풍선 다트는 풍선 터뜨리기와 같은 그림을 쓴다

/* ---------- 드로어(판 만들기) · 확인창 — dti·learn·sitehub 와 같은 여닫기 ---------- */

function formOpen() { return $('drawer').classList.contains('open'); }
function openDrawer() {
  $('drawer').classList.add('open');
  $('drawer').setAttribute('aria-hidden', 'false');
  $('scrim').classList.add('open');
  document.body.style.overflow = 'hidden';   // 뒤 목록이 같이 밀리지 않게
  sfx('open');
}
function closeDrawer() {
  if (formOpen()) sfx('close');
  $('drawer').classList.remove('open');
  $('drawer').setAttribute('aria-hidden', 'true');
  $('scrim').classList.remove('open');
  document.body.style.overflow = '';
}

let askDone = null;
/** 확인창. 확인을 누르면 true. 브라우저 기본 confirm 대신 다른 모듈과 같은 창을 쓴다. */
function ask(title, body, okLabel, danger) {
  $('askTitle').textContent = title;
  $('askBody').textContent = body || '';
  $('askYes').textContent = okLabel || '확인';
  $('askYes').className = danger ? 'btn-danger' : 'btn-submit';
  $('askOverlay').classList.add('open');
  $('askYes').focus();
  return new Promise(res => { askDone = res; });
}
function closeAsk(ok) {
  $('askOverlay').classList.remove('open');
  if (askDone) { const f = askDone; askDone = null; f(ok); }
}

async function api(method, p, body) {
  const opt = { method, credentials: 'same-origin', headers: {} };
  if (method === 'POST') {
    opt.headers['Content-Type'] = 'application/json';
    opt.headers['X-CSRF-Token'] = CSRF;
    opt.body = JSON.stringify(body || {});
  }
  // 답이 없는 요청은 끊는다 — 실시간 놀이는 앞의 요청이 끝나야 다음 알림을 보내는데, 하나가 걸려 있으면 그 화면은 서버에
  // 아무 소식도 못 보낸다(레이스에서 달리고 있는데 나간 것으로 처리된다)
  let res, json, timer = 0;
  if (typeof AbortController !== 'undefined') { const ac = new AbortController(); opt.signal = ac.signal; timer = setTimeout(() => ac.abort(), 8000); }
  try { res = await fetch('api.php?p=' + p, opt); } catch (e) { throw new Error('서버에 닿지 못했습니다'); } finally { clearTimeout(timer); }
  try { json = await res.json(); } catch (e) { throw new Error('서버 응답을 읽지 못했습니다'); }
  if (!res.ok || json.error) throw new Error(json.error || '처리에 실패했습니다');
  return json;
}

function game(id) { return S.games.find(g => g.id === (id || S.cur)) || null; }
function putGame(g) {
  const i = S.games.findIndex(x => x.id === g.id);
  if (i >= 0) S.games[i] = g; else S.games.unshift(g);
}
/** 꽝을 뭐라고 부를지 — 내기에서는 안 걸린 것이 좋은 일이다 */
function blankText(g) { return g.purpose === 'pay' ? '통과' : '꽝'; }
/** 뽑은 것을 뭐라고 보여 줄지. '가격만 표시' 판은 상품 이름 대신 금액이다. slot·결과 줄 어느 쪽을 넘겨도 된다. */
function slotText(g, slot) {
  if (slot.blank) return blankText(g);
  return g.price_only && slot.amount ? won(slot.amount) : slot.label;
}
/** 이름 옆에 금액을 덧붙일지 — 이름이 이미 그 금액이면 두 번 적지 않는다 */
function extraAmount(g, slot) { return slot.amount && slotText(g, slot) !== won(slot.amount) ? won(slot.amount) : ''; }
function prizeSum(g) { return g.prizes.reduce((a, p) => a + p.amount * p.qty, 0); }

/* ================= 불러오기 ================= */

async function loadState() {
  const d = await api('GET', 'state' + (S.year ? '&year=' + encodeURIComponent(S.year) : ''));
  const before = game();
  S.me = d.me; S.members = d.members; S.games = d.games; S.stats = d.stats; S.limits = d.limits;
  S.year = d.stats.year;
  S.lastLoad = Date.now();
  const now = game();
  if (S.cur && !now) { toast('이 판은 지워졌습니다', true); closeGame(); return; }
  // 보고 있던 판을 다른 사람이 방금 추첨했다 — 처음부터 연출로 보여 준다
  if (before && now && before.status === 'ready' && now.status === 'done') resetReveal(false);
  if (!S.busy) render();   // 연출이 도는 중에 다시 그리면 끊긴다 — 끝나면 어차피 다시 그린다
}

function render() {
  if (S.cur) renderGame(); else renderList();
}

/* ================= 목록·통계 ================= */

function renderList() {
  $('viewGame').hidden = true;
  $('viewList').hidden = false;
  document.querySelectorAll('#viewList [role=tab]').forEach(b => b.setAttribute('aria-selected', String(b.dataset.tab === S.tab)));
  $('listPane').hidden = S.tab !== 'list';
  $('statsPane').hidden = S.tab !== 'stats';
  $('filterChips').hidden = S.tab !== 'list';
  $('yearSel').hidden = S.tab !== 'stats';
  if (S.tab === 'list') renderGrid(); else renderStats();
}

/** 판 상태 배지 — 실시간 놀이는 진행 중(live)이 하나 더 있다 */
function stBadge(g) {
  return g.status === 'done' ? '<span class="badge st-done">끝남</span>'
    : g.status === 'live' ? '<span class="badge st-live">진행 중</span>' : '<span class="badge st-ready">대기</span>';
}

function inGame(g) { return g.players.some(p => p.email && p.email === S.me.email); }

function renderGrid() {
  document.querySelectorAll('#filterChips .chip').forEach(c => c.classList.toggle('on', c.dataset.filter === S.filter));
  const list = S.games.filter(g =>
    S.filter === 'all' ? true : S.filter === 'mine' ? inGame(g) : S.filter === 'done' ? g.status === 'done' : g.status !== 'done');
  if (!list.length) {
    $('gameGrid').innerHTML = `<div class="empty"><div class="empty-art">${art('balloon')}</div>
      <div class="big">${S.games.length ? '여기에 해당하는 판이 없습니다' : '아직 판이 없습니다'}</div>
      ${S.games.length ? '다른 조건으로 걸러 보세요.' : '<b>새 판 만들기</b>로 첫 판을 열어 보세요.'}</div>`;
    return;
  }
  $('gameGrid').innerHTML = list.map(g => {
    const amount = g.status === 'done' ? g.total_amount : prizeSum(g);
    const mine = g.results.find(r => r.mine);
    return `<button class="gcard${g.status === 'done' ? ' done' : ''}" data-id="${esc(g.id)}">
      <span class="gart">${art(g.kind)}
        ${stBadge(g)}
        <span class="gkind">${esc(g.kind_label)}</span></span>
      <span class="gbody">
        <b class="card-title">${esc(g.title)}</b>
        <span class="gmeta">${g.purpose === 'pay' ? '💸 내기' : '🎁 받기'} · ${g.players.length}명${amount ? ' · ' + won(amount) : ''}</span>
        ${mine ? `<span class="gmine ${mine.blank ? 'blank' : 'hit'}">나 · ${esc(slotText(g, mine))}</span>`
               : (g.status !== 'done' && inGame(g) ? '<span class="gmine wait">참가 중</span>' : '')}
        <span class="card-foot"><span>${esc(g.creator)}</span><span>${esc((g.run_at || g.created_at).slice(5))}</span></span>
      </span>
    </button>`;
  }).join('');
}

/** 목록 위 띠 — 놀이 그림을 누르면 그 놀이로 바로 판을 만든다 */
function renderHero() {
  const names = { ladder: '사다리', wheel: '돌림판', card: '카드 뽑기', race: '달리기', plinko: '구슬', slot: '슬롯머신', balloon: '풍선', rps: '가위바위보', ox: 'OX 퀴즈', dash: '장애물 레이스', bak: '박 터트리기' };
  $('hero').innerHTML = `<div class="hero-tx"><b>오늘은 누가 쏠까요?</b><span>놀이를 골라 바로 판을 열어 보세요. 추첨은 서버가 공정하게 뽑습니다.</span></div>
    <div class="hero-arts">${Object.keys(names).map(k => `<button type="button" data-kind="${k}" title="${names[k]}로 새 판 만들기">${art(k)}<i>${names[k]}</i></button>`).join('')}</div>`;
}

function renderStats() {
  const st = S.stats;
  $('yearSel').innerHTML = st.years.map(y => `<option${y === st.year ? ' selected' : ''}>${esc(y)}</option>`).join('');
  if (!st.people.length) {
    $('statsPane').innerHTML = `<div class="empty"><div class="big">${esc(st.year)}년에는 추첨한 판이 없습니다</div>판을 열고 추첨하면 여기에 쌓입니다.</div>`;
    return;
  }
  $('statsPane').innerHTML = `
    <div class="stats">
      <div class="stat"><span>추첨한 판</span><b class="num">${st.games}</b></div>
      <div class="stat"><span>받은 금액 합</span><b class="num">${won(st.gift_total)}</b></div>
      <div class="stat"><span>내기로 낸 금액 합</span><b class="num">${won(st.pay_total)}</b></div>
    </div>
    <div class="panel tablewrap">
      <table class="tbl">
        <thead><tr><th>이름</th><th class="r">참여</th><th class="r">당첨</th><th class="r">꽝·통과</th><th class="r">받은 금액</th><th class="r">내기 걸림</th><th class="r">낸 금액</th></tr></thead>
        <tbody>${st.people.map(p => `<tr${p.mine ? ' class="me"' : ''}>
          <td>${esc(p.name)}${p.mine ? ' <span class="metag">나</span>' : ''}</td>
          <td class="r num">${p.plays}</td><td class="r num">${p.wins}</td><td class="r num">${p.blanks}</td>
          <td class="r num">${p.got ? won(p.got) : '–'}</td><td class="r num">${p.picked}</td><td class="r num">${p.paid ? won(p.paid) : '–'}</td>
        </tr>`).join('')}</tbody>
      </table>
    </div>
    <p class="muted">재미로 보는 집계입니다. 추첨이 끝난 판만 셉니다.</p>`;
}

/* ================= 판 하나 ================= */

function setUrl(id) {
  try { history.replaceState(null, '', id ? '?g=' + encodeURIComponent(id) : location.pathname); } catch (e) { /* 주소만 못 바꾼다 */ }
}

function resetReveal(all) {
  const g = game();
  if (g && g.is_live) all = true;   // 실시간 놀이는 한 사람씩 공개하는 연출이 없다 — 끝나면 순위가 그대로 결과다
  S.token++; S.busy = false; S.auto = false; S.cards = {};
  WH.hold = null; WH.power = 0; WH.charging = 0; clearTimeout(WH.launch);   // 돌림판 — 멈춰 둔 모습과 모으던 세기를 지운다
  S.rev = new Set(all && g ? g.players.map((_, i) => i) : []);
  if (all && g) fillCards(g);
}

function openGame(id, fresh) {
  S.cur = id;
  const g = game();
  if (!g) { S.cur = null; toast('없는 판입니다', true); setUrl(''); renderList(); return; }
  // 끝난 판을 나중에 열면 결과부터 보여 준다. 방금 추첨했으면 연출부터.
  resetReveal(g.status === 'done' && !fresh);
  setUrl(id);
  S.liveId = null; S.liveData = null;
  dashReset();
  bakReset();
  dartReset();
  renderGame();
  if (g.is_live && g.status !== 'done') livePoll();   // 1초를 기다리지 않고 바로 한 번 묻는다
  window.scrollTo(0, 0);
}

function closeGame() {
  setFocus(false);
  dashReset();
  bakReset();
  dartReset();
  S.cur = null; S.token++; S.busy = false; S.auto = false;
  S.liveId = null; S.liveData = null;
  setUrl('');
  renderList();
}

/** 그 참가자가 선 세로줄. 번호 고르기 판이 아니면 참가자 순서 그대로다. */
function colOf(m, p) { return m && m.cols ? m.cols[p] : p; }

/** 다음에 공개할 사람 — 사다리는 왼쪽 세로줄부터 */
function nextPlayer(g) {
  // 이름 돌림판 — 상품마다 돌린다. 이번에 뽑힐 사람(화면에는 멈출 때까지 알리지 않는다)
  if (g.result && g.result.spins) {
    for (const sp of g.result.spins) if (!S.rev.has(sp[1])) return sp[1];
    return -1;
  }
  const cols = g.result && g.result.cols;
  const order = g.players.map((_, i) => i);
  if (cols) order.sort((a, b) => cols[a] - cols[b]);
  for (const i of order) if (!S.rev.has(i)) return i;
  return -1;
}

/* ---------- 사다리 번호 고르기(추첨 전) ---------- */

/** 만든 사람이 지금 번호를 골라 줄 사람. 아직 안 고른 사람 가운데 — 내가 참가자면 나부터 */
function pickTarget(g) {
  const free = g.players.map((_, i) => i).filter(i => g.picks[i] == null);
  if (!free.length) return null;
  if (S.pickFor != null && free.includes(S.pickFor)) return S.pickFor;
  return g.my_seq != null && free.includes(g.my_seq) ? g.my_seq : free[0];
}

async function pickNumber(col) {
  const g = game();
  if (!g || !g.can_pick || S.busy) return;
  const seq = g.can_pick_all ? pickTarget(g) : g.my_seq;
  if (seq == null) { toast('모두 번호를 골랐습니다. 바꾸려면 이름을 눌러 내려놓으세요'); return; }
  await sendPick(g, seq, col);
}

/** 이미 고른 번호를 누르면 내려놓는다 — 자기 것, 또는 만든 사람이면 누구 것이든 */
async function unpickNumber(col) {
  const g = game();
  if (!g || !g.can_pick || S.busy) return;
  const seq = g.picks.indexOf(col);
  if (seq < 0) return;
  if (!g.can_pick_all && seq !== g.my_seq) { toast(`${col + 1}번은 ${g.players[seq].name} 님이 골랐습니다`, true); return; }
  await sendPick(g, seq, -1);
}

async function sendPick(g, seq, col) {
  S.busy = true;
  try {
    const d = await api('POST', 'games/pick', { id: g.id, seq, col });
    putGame(d.game);
    S.pickFor = null;
  } catch (e) {
    toast(e.message, true);
    S.busy = false;
    loadState().catch(() => {});   // 남이 먼저 골랐을 수 있다 — 새로 받아 보여 준다
    return;
  }
  S.busy = false;
  if (S.cur === g.id) renderGame();
}
function allRevealed(g) { return g.status === 'done' && S.rev.size >= g.players.length; }

/** 연출에 쓸 자리·배정. 추첨 전이면 상품을 적힌 순서대로 늘어놓은 임시 모양이다. */
function model(g) {
  if (g.status === 'done' && g.result) return Object.assign({ live: true }, g.result);
  const slots = [];
  g.prizes.forEach(p => { for (let i = 0; i < p.qty; i++) slots.push({ label: p.label, amount: p.amount, blank: 0 }); });
  for (let i = 0; i < g.blank_count; i++) slots.push({ label: '꽝', amount: 0, blank: 1 });
  return { live: false, slots, assign: null, rungs: [], rows: 12 };
}

function renderGame() {
  const g = game();
  if (!g) { closeGame(); return; }
  $('viewList').hidden = true;
  $('viewGame').hidden = false;
  $('gThumb').innerHTML = art(g.kind);
  $('gTitle').innerHTML = `${esc(g.title)} ${stBadge(g)}`;

  $('gActions').innerHTML =
    (g.can_edit ? '<button class="btn-mini" data-act="edit">고치기</button>' : '') +
    '<button class="btn-mini" data-act="copy" title="같은 참가자·상품으로 새 판을 만듭니다">복사해서 새 판</button>' +
    '<button class="btn-mini" data-act="link">주소 복사</button>' +
    (g.can_delete ? '<button class="btn-mini danger" data-act="delete">지우기</button>' : '');

  const sum = prizeSum(g);
  $('gInfo').innerHTML = [
    `<span class="tag">${esc(g.kind_label)}</span>`,
    `<span class="tag ${g.purpose === 'pay' ? 'pay' : 'gift'}">${g.purpose === 'pay' ? '💸 내기' : '🎁 받기'}</span>`,
    `<span class="tag">참가 ${g.players.length}명</span>`,
    g.budget ? `<span class="tag">전체금액 ${won(g.budget)}</span>` : (sum ? `<span class="tag">합계 ${won(sum)}</span>` : ''),
    g.cap ? `<span class="tag">1인 상한 ${won(g.cap)}</span>` : '',
    `<span class="tag">${blankText(g)} ${g.blank_count}개</span>`,
    g.hide_prize ? '<span class="tag">상품 가림</span>' : '',
    g.pick_number ? '<span class="tag">번호 고르기</span>' : '',
    wheelByName(g) ? '<span class="tag">이름 돌림판</span>' : '',
    g.price_only ? '<span class="tag">가격만 표시</span>' : '',
    `<span class="who">${esc(g.creator)} 님이 ${esc(g.created_at)} 에 만듦${g.run_at ? ' · ' + esc(g.run_by) + ' 님이 ' + esc(g.run_at) + ' 에 추첨' : ''}</span>`,
    g.memo ? `<p class="memo">${esc(g.memo)}</p>` : '',
  ].join('');

  renderStageBar(g);
  drawStage(g);
  renderResult(g);
}

/** 놀이판 위 띠 — 진행 안내·단추(stageBarInner) + 전체 화면 단추. 전체 화면에서는 판 이름도 같이 보인다. */
function renderStageBar(g) {
  stageBarInner(g);
  const bar = $('stageBar');
  bar.insertAdjacentHTML('afterbegin', `<span class="fs-title">${esc(g.title)}</span>`);
  bar.insertAdjacentHTML('beforeend', S.focus
    ? '<button class="btn-mini fs-btn" data-act="focus" title="전체 화면 끝내기 (Esc)">✕ 나가기</button>'
    : '<button class="btn-mini fs-btn" data-act="focus" title="놀이판만 화면 가득 띄웁니다 (F)">⛶ 전체 화면</button>');
  bar.insertAdjacentHTML('beforeend', `<button class="btn-mini snd-btn" data-act="sound" data-sound title="효과음 켜기·끄기">${soundBtnText()}</button>`);
}

function stageBarInner(g) {
  const bar = $('stageBar');
  if (g.is_live) { bar.innerHTML = liveBar(g); return; }
  if (g.status !== 'done' && g.pick_number) {
    const n = g.players.length, picked = g.picks.filter(c => c != null).length;
    let who = '';
    if (g.can_pick_all) {
      const t = pickTarget(g);
      who = t == null ? '<span class="hint">모두 골랐습니다</span>'
        : `<label class="pickfor">고를 사람 <select id="pickFor">${g.players.map((p, i) => g.picks[i] != null ? '' :
            `<option value="${i}"${i === t ? ' selected' : ''}>${esc(p.name)}</option>`).join('')}</select></label>`;
    } else if (g.my_seq != null) {
      who = g.picks[g.my_seq] != null ? `<span class="hint">내 번호 <b>${g.picks[g.my_seq] + 1}번</b> · 다시 누르면 내려놓습니다</span>`
                                      : '<span class="hint">아직 번호를 안 골랐습니다</span>';
    }
    bar.innerHTML = `<span class="turn">${g.can_pick ? '번호를 고르세요' : '번호 고르는 중'} <span class="hint">${picked}/${n} 선택 · 안 고른 사람은 추첨 때 남은 번호를 무작위로 받습니다</span></span>
      ${who}<span class="hspace"></span>
      ${g.can_run ? '<button class="btn-new big" data-act="run">🎲 추첨 시작</button>' : ''}`;
    return;
  }
  if (g.status !== 'done') {
    bar.innerHTML = g.can_run
      ? '<span class="turn">준비가 끝났으면 추첨을 시작하세요.</span><span class="hspace"></span><button class="btn-new big" data-act="run">🎲 추첨 시작</button>'
      : `<span class="turn">${esc(g.creator)} 님이 추첨을 시작하면 여기에 결과가 나옵니다.</span>`;
    return;
  }
  if (allRevealed(g)) {
    bar.innerHTML = '<span class="turn">추첨이 끝났습니다.</span><span class="hspace"></span><button class="btn-ghost" data-act="replay">↺ 다시 보기</button>';
    return;
  }
  if (g.kind === 'race') {   // 달리기는 모두 한꺼번에 뛴다 — 한 사람씩 공개가 없다
    bar.innerHTML = `<span class="turn">모두 출발선에 섰습니다. <span class="hint">먼저 들어온 순서대로 좋은 것을 받습니다</span></span>
      <span class="hspace"></span>
      <button class="btn-new big" data-act="step">🏁 출발</button>
      <button class="btn-mini ghost" data-act="skip">결과 바로 보기</button>`;
    return;
  }
  const p = nextPlayer(g);
  const stepLabel = { ladder: '다음 사람 ▶', wheel: '돌리기 ▶', card: '아무 카드나 ▶', plinko: '구슬 떨어뜨리기 ▶', slot: '레버 당기기 ▶', balloon: '아무 풍선이나 ▶' }[g.kind];
  const tip = { ladder: '이름을 눌러도 됩니다', card: '카드를 직접 골라도 됩니다', balloon: '풍선을 직접 골라도 됩니다' }[g.kind] || '';
  const sp = g.result && g.result.spins;
  const fin = g.kind === 'wheel' ? wheelFinale(g) : null;
  const fslot = q => esc(slotText(g, g.result.slots[g.result.assign[q]]));
  const turn = fin && sp
    ? `🏆 마지막 승부 <b>${fslot(fin.top)}</b> <span class="hint">판이 멈춘 곳의 사람이 받습니다${fin.other >= 0 ? ' · 남은 사람은 ' + fslot(fin.other) : ''}</span>`
    : fin && fin.other >= 0
    ? `🏆 마지막 승부 <b>${esc(g.players[p].name)}</b> <span class="hint">멈춘 곳을 받고, 남은 칸은 ${esc(g.players[p === fin.top ? fin.other : fin.top].name)} 님에게 갑니다</span>`
    : sp
    ? `이번에 뽑을 것 <b>${esc(slotText(g, g.result.slots[g.result.assign[p]]))}</b> <span class="hint">${sp.filter(x => S.rev.has(x[1])).length + 1}/${sp.length}번째 · 판이 멈춘 곳의 사람이 받습니다</span>`
    : `차례 <b>${esc(g.players[p].name)}</b> <span class="hint">${S.rev.size}/${g.players.length} 공개${tip ? ' · ' + tip : ''}</span>`;
  bar.innerHTML = `<span class="turn">${turn}</span>
    <span class="hspace"></span>
    <button class="btn-new" data-act="step">${stepLabel}</button>
    <button class="btn-ghost" data-act="auto">${S.auto ? '■ 멈춤' : '끝까지 자동'}</button>
    <button class="btn-mini ghost" data-act="skip">결과 바로 보기</button>`;
}

function renderResult(g) {
  const box = $('resultBox');
  if (g.status !== 'done') {
    const rows = g.prizes.map(p => `<li><b>${g.hide_prize ? '?' : esc(slotText(g, p))}</b>${!g.hide_prize && extraAmount(g, p) ? ' <span class="num">' + extraAmount(g, p) + '</span>' : ''} × ${p.qty}</li>`).join('')
      + (g.blank_count ? `<li class="blank"><b>${blankText(g)}</b> × ${g.blank_count}</li>` : '');
    box.innerHTML = `<h3>${g.purpose === 'pay' ? '걸려 있는 것' : '상품'}</h3><ul class="plist">${rows}</ul>
      <h3>참가자</h3><div class="chips wrap">${g.players.map((p, i) => `<span class="chip static${p.email && p.email === S.me.email ? ' on' : ''}">${esc(p.name)}${
        g.pick_number ? (g.picks[i] != null ? ` · <b>${g.picks[i] + 1}번</b>` : ' · <span class="nopick">미선택</span>') : ''}</span>`).join('')}</div>`;
    return;
  }
  if (!allRevealed(g)) {
    const done = g.results.filter(r => S.rev.has(r.seq));
    box.innerHTML = `<h3>지금까지 <span class="hint">${done.length}/${g.players.length}</span></h3>` +
      (done.length ? `<div class="chips wrap">${done.map(r => `<span class="chip static ${r.blank ? 'blankchip' : 'hitchip'}">${esc(r.name)} → ${esc(slotText(g, r))}</span>`).join('')}</div>`
                   : '<p class="hint">아직 공개한 사람이 없습니다.</p>');
    return;
  }
  const payCol = g.purpose === 'pay' ? '납부' : '지급';
  const hits = g.results.filter(r => !r.blank);
  box.innerHTML = `<h3>결과 <span class="hint">${g.purpose === 'pay' ? '걸린' : '당첨'} ${hits.length}명 · 합계 ${won(g.total_amount)}</span></h3>
    <div class="tablewrap"><table class="tbl">
      <thead><tr><th>참가자</th><th>결과</th><th class="r">금액</th><th class="c">${payCol}</th></tr></thead>
      <tbody>${g.results.map(r => `<tr class="${r.blank ? 'isblank' : 'ishit'}${r.mine ? ' me' : ''}">
        <td>${esc(r.name)}${r.mine ? ' <span class="metag">나</span>' : ''}</td>
        <td>${r.blank ? esc(blankText(g)) : '<b>' + esc(slotText(g, r)) + '</b>'}</td>
        <td class="r num">${r.amount ? won(r.amount) : '–'}</td>
        <td class="c">${r.blank ? '' : (g.can_pay
            ? `<label class="paid"><input type="checkbox" data-paid="${r.seq}"${r.paid ? ' checked' : ''}> ${payCol} 끝</label>`
            : (r.paid ? '✓' : '<span class="hint">아직</span>'))}</td>
      </tr>`).join('')}</tbody>
    </table></div>`;
}

/* ---------- 공개 ---------- */

function reveal(g, p) {
  S.rev.add(p);
  // 이름 돌림판 — 마지막 것까지 뽑았으면 안 뽑힌 사람들도 함께 공개된 것으로 친다
  if (g.result.spins && g.result.spins.every(sp => S.rev.has(sp[1]))) g.players.forEach((_, i) => S.rev.add(i));
  const slot = g.result.slots[g.result.assign[p]];
  const good = g.purpose === 'pay' ? !!slot.blank : !slot.blank;
  toast(`${g.players[p].name} → ${slotText(g, slot)}${extraAmount(g, slot) ? ' (' + extraAmount(g, slot) + ')' : ''} ${good ? '🎉' : (g.purpose === 'pay' ? '💸' : '😭')}`);
  // 소리 — 마지막 사람까지 공개했으면 빵빠레, 아니면 좋은 결과는 딩동댕·아쉬운 결과는 띠로리
  if (allRevealed(g)) sfx('fanfare'); else sfx(good ? 'win' : 'lose');
  if (good) confetti(allRevealed(g) ? 160 : 60);
  renderGame();
}

/** 돌림판의 마지막 승부 — 남은 두 칸이 한 번에 정해진다. 가장 좋은 것을 받은 사람을 크게 축하한다 */
function revealFinale(g, fin) {
  S.rev.add(fin.top);
  if (fin.other >= 0) S.rev.add(fin.other);
  if (g.result.spins && g.result.spins.every(sp => S.rev.has(sp[1]))) g.players.forEach((_, i) => S.rev.add(i));
  const slot = g.result.slots[g.result.assign[fin.top]];
  const party = g.purpose !== 'pay' && !slot.blank;
  toast(`${party ? '🏆 ' : ''}${g.players[fin.top].name} → ${slotText(g, slot)}${extraAmount(g, slot) ? ' (' + extraAmount(g, slot) + ')' : ''} ${party ? '🎉' : (g.purpose === 'pay' && !slot.blank ? '💸' : '')}`);
  if (party) {
    // 빵빠레에 폭죽을 여러 번 — 판을 닫거나 다른 판으로 가면 그만둔다
    sfx('fanfare');
    buzz([120, 60, 120, 60, 320]);
    confetti(240);
    const token = S.token, id = g.id;
    [900, 1800, 2700, 3600].forEach((t, i) => setTimeout(() => { if (token === S.token && S.cur === id) confetti(i % 2 ? 220 : 150); }, t));
  } else sfx(allRevealed(g) ? 'fanfare' : 'lose');
  renderGame();
}

/** 한 사람 공개. opt.player(사다리에서 이름을 누름) · opt.card(카드를 직접 고름) */
async function step(opt) {
  const g = game();
  if (!g || g.status !== 'done' || S.busy) return;
  opt = opt || {};
  let p = nextPlayer(g);
  if (g.kind === 'ladder' && opt.player != null && !S.rev.has(opt.player)) p = opt.player;
  if (p < 0) return;
  const token = S.token;
  const fin = g.kind === 'wheel' ? wheelFinale(g) : null;
  S.busy = true;
  try { await ANIM[g.kind](g, p, opt); } catch (e) { /* 연출이 실패해도 결과는 보여 준다 */ }
  if (token !== S.token) return;   // 그 사이 판을 닫았거나 건너뛰었다
  S.busy = false;
  if (g.kind === 'race') { revealRace(g); return; }
  if (fin) { revealFinale(g, fin); return; }
  reveal(g, p);
}

async function autoRun() {
  if (S.auto) { S.auto = false; renderStageBar(game()); return; }
  S.auto = true;
  const token = S.token;
  renderStageBar(game());
  while (S.auto && token === S.token) {
    const g = game();
    if (!g || nextPlayer(g) < 0) break;
    await step();
    if (token !== S.token) return;
    await sleep(450);
  }
  if (token === S.token) { S.auto = false; if (game()) renderStageBar(game()); }
}

/* ================= 연출 ================= */

function drawStage(g) {
  drawStageInner(g);
  fitStage();
}

/* ---------- 전체 화면 ----------
 * 놀이판만 화면 가득 띄운다 — 회의실 화면에 띄워 놓고 같이 볼 때 쓴다.
 * 판 화면(#viewGame)을 화면 전체에 깔고(body.focus) 브라우저도 전체 화면으로 바꾼다. 브라우저의 전체 화면을
 * 놀이판 요소 하나에만 걸지 않는 것은, 그러면 그 바깥에 있는 알림·꽃가루·확인창이 안 보이기 때문이다.
 * 전체 화면을 못 쓰는 브라우저(아이폰 등)에서도 화면 가득 까는 것까지는 된다.
 */

/** 놀이판을 화면에 맞춰 통째로 키운다(또는 줄인다). 전체 화면이 아니면 원래 크기. */
function fitStage() {
  const st = $('stage'), el = st && st.firstElementChild;
  if (!el) return;
  el.style.transform = '';
  if (!S.focus) return;
  const w = el.offsetWidth, h = el.offsetHeight;
  if (!w || !h) return;
  const k = Math.max(0.5, Math.min(2.4, (st.clientWidth - 48) / w, (st.clientHeight - 48) / h));
  el.style.transformOrigin = 'center center';
  el.style.transform = `scale(${k.toFixed(3)})`;
}

function setFocus(on) {
  if (!!S.focus === on) return;
  S.focus = on;
  document.body.classList.toggle('focus', on);
  const root = document.documentElement;
  try {
    if (on && root.requestFullscreen && !document.fullscreenElement) { const p = root.requestFullscreen(); if (p && p.catch) p.catch(() => {}); }
    if (!on && document.fullscreenElement && document.exitFullscreen) { const p = document.exitFullscreen(); if (p && p.catch) p.catch(() => {}); }
  } catch (e) { /* 전체 화면을 못 써도 화면 가득 까는 것은 된다 */ }
  if (game() && !S.busy) renderGame(); else fitStage();
  window.scrollTo(0, 0);
}

function drawStageInner(g) {
  const m = model(g);
  $('stage').dataset.kind = g.kind;   // 놀이마다 판 바탕이 다르다(styles/play.css 의 .stage[data-kind])
  if (g.is_live) { drawLive(g, m); return; }
  ({ ladder: drawLadder, wheel: drawWheel, card: drawCards, race: drawRace, plinko: drawPlinko, slot: drawSlot, balloon: drawBalloons }[g.kind] || drawCards)(g, m);
}

/**
 * 움직임 하나를 틀고 끝나기를 기다린다. 탭이 가려져 있으면 브라우저가 움직임을 멈춰 두므로
 * 끝났다는 신호만 기다리면 차례가 영영 넘어가지 않는다 — 걸릴 시간만큼만 기다리고 넘어간다.
 */
function play(el, frames, opts) {
  if (!el.animate) return sleep(300);
  let anim;
  try { anim = el.animate(frames, opts); } catch (e) { return sleep(300); }
  return Promise.race([anim.finished.catch(() => {}), sleep(opts.duration + 250)]);
}

/* ---------- 사다리 ---------- */

function ladderGeo(g, m) {
  const n = m.slots.length;   // 세로줄 수 — 참가자 수와 같다. 혼자 하는 판만 자리(상품+꽝) 수다
  // 칸 너비는 화면에 다 들어가게 잡되 40 아래로는 줄이지 않는다(그보다 사람이 많으면 옆으로 민다)
  const gap = Math.max(40, Math.min(116, Math.floor((stageWidth() - 8) / n)));
  const padX = gap / 2 + 4, top = 44, rowH = 20;
  const H = top + m.rows * rowH;
  const has = new Set((m.rungs || []).map(r => r[0] + ':' + r[1]));
  return { n, gap, padX, top, rowH, H, has, W: padX * 2 + (n - 1) * gap,
           x: c => padX + c * gap, y: r => top + (r + 0.5) * rowH };
}

function ladderPath(geo, rows, start) {
  const pts = [[geo.x(start), geo.top]];
  let col = start;
  for (let r = 0; r < rows; r++) {
    if (geo.has.has(r + ':' + col)) { pts.push([geo.x(col), geo.y(r)], [geo.x(col + 1), geo.y(r)]); col++; }
    else if (geo.has.has(r + ':' + (col - 1))) { pts.push([geo.x(col), geo.y(r)], [geo.x(col - 1), geo.y(r)]); col--; }
  }
  pts.push([geo.x(col), geo.H]);
  return pts;
}

function drawLadder(g, m) {
  const geo = ladderGeo(g, m);
  const shown = new Set();   // 공개된 아래 자리
  if (m.live) S.rev.forEach(p => shown.add(m.assign[p]));
  let s = `<svg class="ladder${geo.gap < 56 ? ' tight' : ''}" viewBox="0 0 ${geo.W} ${geo.H + 44}" width="${geo.W}" height="${geo.H + 44}" role="img" aria-label="사다리">`;
  for (let c = 0; c < geo.n; c++) s += `<line class="rail" x1="${geo.x(c)}" y1="${geo.top}" x2="${geo.x(c)}" y2="${geo.H}"/>`;
  (m.rungs || []).forEach(r => { s += `<line class="rung" x1="${geo.x(r[1])}" y1="${geo.y(r[0])}" x2="${geo.x(r[1] + 1)}" y2="${geo.y(r[0])}"/>`; });
  if (m.live) {
    S.rev.forEach(p => {
      s += `<polyline class="trace done" style="stroke:hsl(${hue(p)} 70% 48%)" points="${ladderPath(geo, m.rows, colOf(m, p)).map(q => q.join(',')).join(' ')}"/>`;
    });
  }
  const nameLen = geo.gap > 80 ? 6 : geo.gap >= 56 ? 4 : 3;
  const pill = (c, cls, attrs, title, text, fill) => `<g class="${cls}" ${attrs}>
      <title>${esc(title)}</title>
      <rect x="${geo.x(c) - geo.gap / 2 + 3}" y="6" width="${geo.gap - 6}" height="26" rx="13" style="${fill != null ? `fill:hsl(${fill} 70% 48%)` : ''}"/>
      <text x="${geo.x(c)}" y="24">${esc(text)}</text></g>`;
  if (!m.live && g.pick_number) {
    // 번호 고르기 — 위쪽은 번호다. 누가 고른 번호에는 이름이 붙고, 빈 번호를 누르면 고른다
    for (let c = 0; c < geo.n; c++) {
      const owner = g.picks.indexOf(c);
      if (owner < 0) {
        s += pill(c, 'lnum' + (g.can_pick ? ' can' : ''), `data-pick="${c}" tabindex="${g.can_pick ? 0 : -1}"`, `${c + 1}번 — 비어 있습니다`, String(c + 1), null);
      } else {
        const mine = g.can_pick_all || owner === g.my_seq;
        s += pill(c, 'lname done picked' + (mine ? ' can' : ''), `data-unpick="${c}" tabindex="${mine ? 0 : -1}"`,
          `${c + 1}번 — ${g.players[owner].name}` + (mine ? ' (누르면 내려놓습니다)' : ''), `${c + 1}·${(geo.gap >= 56 ? cut(g.players[owner].name, nameLen) : g.players[owner].name.slice(0, 2))}`, hue(owner));
      }
    }
  } else {
    g.players.forEach((p, i) => {
      const done = S.rev.has(i), c = colOf(m, i);
      s += pill(c, `lname${done ? ' done' : ''}${m.live && !done ? ' can' : ''}`, `data-player="${i}" tabindex="${m.live && !done ? 0 : -1}"`,
        (m.cols ? (c + 1) + '번 — ' : '') + p.name, (m.cols ? (c + 1) + '·' : '') + (m.cols && geo.gap < 56 ? p.name.slice(0, 2) : cut(p.name, nameLen)), done ? hue(i) : null);
    });
  }
  for (let c = 0; c < geo.n; c++) {
    const slot = m.slots[c];
    // 추첨 전에는 아래 자리가 정해지지 않았다 — 전부 ? 로 둔다(상품은 아래 목록에 있다)
    const open = m.live && (shown.has(c) || !g.hide_prize);
    const txt = open ? slotText(g, slot) : '?';
    s += `<g class="lslot${open && slot.blank ? ' blank' : ''}${open && !slot.blank ? ' hit' : ''}${shown.has(c) ? ' shown' : ''}">
      <title>${esc(open ? txt + (extraAmount(g, slot) ? ' ' + extraAmount(g, slot) : '') : '아직 모릅니다')}</title>
      <rect x="${geo.x(c) - geo.gap / 2 + 2}" y="${geo.H + 8}" width="${geo.gap - 6}" height="28" rx="6"/>
      <text x="${geo.x(c)}" y="${geo.H + 27}">${esc(fitText(txt, geo.gap))}</text></g>`;
  }
  s += '<g id="traceLive"></g></svg>';
  $('stage').innerHTML = `<div class="scrollx">${s}</div>`;
}

async function animLadder(g, p) {
  const m = model(g), geo = ladderGeo(g, m);
  const start = colOf(m, p);
  const pts = ladderPath(geo, m.rows, start);
  let len = 0;
  for (let i = 1; i < pts.length; i++) len += Math.abs(pts[i][0] - pts[i - 1][0]) + Math.abs(pts[i][1] - pts[i - 1][1]);
  const layer = $('traceLive');
  if (!layer) return;
  layer.innerHTML = `<polyline class="trace" style="stroke:hsl(${hue(p)} 70% 48%);stroke-dasharray:${len};stroke-dashoffset:${len}" points="${pts.map(q => q.join(',')).join(' ')}"/>`;
  const line = layer.firstChild;
  // 내려가는 끝을 따라 화면도 옆으로 따라간다(사람이 많으면 가로로 넘친다)
  const wrap = $('stage').querySelector('.scrollx');
  if (wrap && wrap.scrollWidth > wrap.clientWidth) wrap.scrollTo({ left: Math.max(0, geo.x(start) - wrap.clientWidth / 2), behavior: 'smooth' });
  const dur = Math.max(900, Math.min(2600, len * 2.2));
  sfxEvery(95, dur, 'step');
  await play(line, [{ strokeDashoffset: len }, { strokeDashoffset: 0 }], { duration: dur, easing: 'linear', fill: 'forwards' });
  await sleep(200);
}

/* ---------- 돌림판 ----------
 * 결과는 서버가 이미 정했다. 여기는 그 칸에 멈추도록 돌리는 연출이다 — 다만 진짜 돌림판처럼 보이게 몇 가지를 흉내 낸다:
 *   세기    단추를 여러 번 누르거나 꾹 누르면 게이지가 (오르락내리락하며) 차오르고, 손을 떼면 그 세기로 돈다. 셀수록 여러 바퀴를 오래 돈다.
 *   바늘    위쪽 바늘은 뻣뻣하지 않다. 칸 경계마다 박힌 못이 지나가며 바늘을 밀어 젖히고, 못이 빠져나가면 튕겨 돌아온다.
 *   걸림    판이 느려질수록 못을 넘을 때마다 멈칫했다가 넘어간다. 멈출 즈음에는 못 하나가 바늘에 걸려, 뒤로 밀렸다 다시 밀기를
 *           몇 번 하다가 — 넘어가거나, 끝내 못 넘고 물러난다. 얼마나 걸릴지는 판의 옵션(opts.catch 0~3)이다.
 *   뽑힌 칸  멈춘 뒤에는 그대로 두고(무엇이 뽑혔는지 보인다) 다음 사람이 돌릴 때 빼고 돈다. 옵션(opts.remove)을 끄면 빼지 않는다.
 * 옆에는 돌리는 사람 목록이 있고, 뽑힌 것이 차례로 적힌다.
 */

/** 아직 남은 자리 번호들(돌림판에 그려지는 순서). 슬롯머신도 같이 쓴다 */
function wheelRemain(g, m) {
  const taken = new Set();
  if (m.live) S.rev.forEach(p => taken.add(m.assign[p]));
  return m.slots.map((_, i) => i).filter(i => !taken.has(i));
}

// hold — 방금 멈춘 모습 { id 판, rem 그때 판에 있던 칸들, theta 멈춘 각도, hit 뽑힌 칸 }. 다음에 돌릴 때까지 그대로 보여 준다
// power — 모은 세기(0~100). charging — 누르고 있기 시작한 때. launch — 손을 뗀 뒤 돌기까지의 타이머
const WH = { hold: null, power: 0, charging: 0, from: 0, launch: 0, raf: 0 };
const WHEEL_CATCH = ['없음', '약하게', '보통', '세게'];

/** 이름 돌림판인가 — 판에 사람 이름을 적고, 상품(등수)마다 돌려 받을 사람을 뽑는다 */
function wheelByName(g) { return g.kind === 'wheel' && !!g.opts && g.opts.face === 'name'; }
/** 이름 돌림판에서 돌리는 차례 — [자리 번호, 뽑힌 사람]. 추첨 전에는 적은 순서(옵션에 따라 거꾸로)로 자리만 */
function wheelSpins(g, m) {
  if (m.live && m.spins) return m.spins;
  const q = m.slots.filter(s => !s.blank).map((_, i) => [i, -1]);
  return g.opts.from_last ? q.reverse() : q;
}

/** 돌림판에 그릴 칸들 — 뽑힌 칸을 빼는 판이면 남은 것만, 아니면 늘 전부 */
function wheelCells(g, m) {
  if (wheelByName(g)) return g.players.map((_, i) => i).filter(i => !(m.live && S.rev.has(i)));   // 이름 판 — 아직 안 뽑힌 사람들
  return g.opts && g.opts.remove === 0 ? m.slots.map((_, i) => i) : wheelRemain(g, m);
}
/**
 * 마지막 승부 — 칸을 빼 가는 판에 두 칸이 남았으면 이번 한 번으로 끝낸다(한 칸 남은 판을 또 돌리지 않는다).
 * top 은 남은 것 가운데 가장 좋은 것(적은 순서가 앞선 것)을 받는 사람, other 는 나머지를 받는 사람(없으면 -1).
 * 이름 판은 판이 top 의 이름에 멈춘다 — 무엇을 먼저 뽑는 차례였든 마지막에는 가장 좋은 것의 주인을 뽑는다.
 * 상품 판은 돌리는 사람이 받을 칸(land)에 멈추고, 남은 칸은 남은 사람에게 간다.
 */
function wheelFinale(g) {
  if (g.kind !== 'wheel' || g.status !== 'done' || !g.result) return null;
  const m = model(g), nm = wheelByName(g);
  if (!nm && g.opts && g.opts.remove === 0) return null;
  if (wheelCells(g, m).length !== 2) return null;
  const pend = nm ? m.spins.filter(sp => !S.rev.has(sp[1])).map(sp => sp[1]) : g.players.map((_, i) => i).filter(i => !S.rev.has(i));
  if (!pend.length || pend.length > 2) return null;
  const rank = p => { const s = m.slots[m.assign[p]]; if (s.blank) return 1e6; const i = g.prizes.findIndex(x => x.label === s.label && x.amount === s.amount); return i < 0 ? 1e5 : i; };
  let top = pend[0], other = pend.length > 1 ? pend[1] : -1;
  if (other >= 0 && rank(other) < rank(top)) { const t = top; top = other; other = t; }
  return { top, other, land: nm ? top : m.assign[nextPlayer(g)] };
}
/** 그 세기(0~100)로 도는 바퀴 수 — 3바퀴에서 100바퀴까지. 고르게 늘지 않고 셀수록 훨씬 많이 돈다(절반 세기에 35바퀴쯤) */
function wheelTurns(power) { return Math.round(3 + 97 * Math.pow(Math.max(0, Math.min(100, power)) / 100, 1.6)); }

/** 지금 게이지 값. 누르고 있는 동안에는 차오르되 고르게 오르지 않고 오르락내리락한다 — 원하는 세기에서 떼기가 쉽지 않다 */
function wheelPowerNow() {
  if (!WH.charging) return WH.power;
  const e = performance.now() - WH.charging;
  const wob = Math.min(1, e / 250) * (9 * Math.sin(e / 1000 * Math.PI * 2 * 1.9) + 4 * Math.sin(e / 1000 * Math.PI * 2 * 4.3));
  return Math.max(0, Math.min(100, WH.from + e * 0.034 + wob));
}
function wheelGaugeDraw() {
  const p = wheelPowerNow(), bar = $('wheelGauge'), txt = $('wheelGaugeV');
  if (bar) { bar.style.width = p.toFixed(1) + '%'; bar.className = p >= 80 ? 'max' : p >= 45 ? 'mid' : ''; }
  if (txt) txt.textContent = p < 1 ? '' : `세기 ${Math.round(p)} · ${wheelTurns(p)}바퀴쯤`;
}
/** 단추를 눌렀다 — 누를 때마다 조금씩 차고, 누르고 있으면 계속 찬다 */
function wheelPress() {
  const g = game();
  if (!g || g.kind !== 'wheel' || g.status !== 'done' || S.busy || nextPlayer(g) < 0) return;
  clearTimeout(WH.launch);
  WH.from = Math.min(100, wheelPowerNow() + 6);
  WH.power = WH.from;
  WH.charging = performance.now();
  sfx('tick');
  cancelAnimationFrame(WH.raf);
  (function loop() {
    wheelGaugeDraw();
    if (WH.charging) WH.raf = requestAnimationFrame(loop);
  })();
}
/** 손을 뗐다 — 잠깐 기다렸다가(그 사이 또 누르면 더 모은다) 돌린다 */
function wheelRelease() {
  if (!WH.charging) return;
  WH.power = wheelPowerNow();
  WH.charging = 0;
  wheelGaugeDraw();
  clearTimeout(WH.launch);
  const id = S.cur;
  WH.launch = setTimeout(() => { if (S.cur === id && !S.busy) step(); }, 700);
}

function drawWheel(g, m) {
  const hold = WH.hold && WH.hold.id === g.id ? WH.hold : null;
  const rem = hold ? hold.rem : wheelCells(g, m), M = rem.length, R = 100;
  const a = M ? 360 / M : 360;
  const pt = (deg, r) => { const t = deg * Math.PI / 180; return [((r || R) * Math.sin(t)).toFixed(2), (-(r || R) * Math.cos(t)).toFixed(2)]; };
  const PAL = ['#ff6b6b', '#ffa94d', '#ffd43b', '#69db7c', '#38d9a9', '#4dabf7', '#748ffc', '#b197fc', '#f783ac'];
  let s = '', ring = '';   // ring — 뽑힌 칸의 금빛 테두리. 다른 칸에 가리지 않게 맨 위에 따로 그린다
  const nm = wheelByName(g);
  rem.forEach((si, k) => {
    const slot = nm ? { label: g.players[si].name, blank: 0 } : m.slots[si], hit = hold && hold.hit === si;
    const hidden = !nm && g.hide_prize && !hit;   // 가린 판 — 뽑힌 칸만 무엇인지 보인다
    // 색은 자리 번호에 묶는다 — 한 조각이 빠져도 남은 조각의 색이 바뀌지 않는다. 꽝은 옅은 두 가지 회색을 번갈아
    const fill = !hidden && slot.blank ? (k % 2 ? '#e4e9f4' : '#f1f4fa') : PAL[(hidden ? k : si) % PAL.length];
    const txt = hidden ? '?' : nm ? slot.label : slotText(g, slot);
    const fs = M > 20 ? 5.5 : M > 12 ? 7 : M > 6 ? 8.5 : 10;
    s += `<g class="wseg${hold ? (hit ? ' hit' : ' dim') : ''}">`;
    if (M === 1) s += `<circle r="${R}" fill="${fill}"/>${hit ? '' : `<path class="wline" d="M0,0 L0,${-R}"/>`}`;   // 하나 남아도 못(경계)은 하나 있다 — 돌려서 멈춘다
    else {
      const p0 = pt(k * a), p1 = pt((k + 1) * a);
      const d = `M0,0 L${p0[0]},${p0[1]} A${R},${R} 0 ${a > 180 ? 1 : 0} 1 ${p1[0]},${p1[1]} Z`;
      s += `<path d="${d}" fill="${fill}"/>`;
      if (hit) ring = `<path class="whit" d="${d}"/>`;
    }
    // 마지막 하나 — 돌려서 멈추면 판 가득 크게 적는다(가운데는 축에 가리므로 그 위에. 판이 어느 각도로 멈췄든 글자는 똑바로)
    if (M === 1 && hit) { const t1 = cut(txt, 9), n1 = [...t1].length; s += `<text class="wlast${slot.blank && !hidden ? ' wblank' : ''}" font-size="${n1 <= 3 ? 40 : n1 <= 5 ? 28 : n1 <= 7 ? 21 : 16}" transform="rotate(${(-hold.theta).toFixed(2)})"><tspan class="wpop" x="0" y="-50">${esc(t1)}</tspan></text></g>`; return; }
    s += `<text class="${slot.blank && !hidden ? 'wblank' : ''}" font-size="${fs}" transform="rotate(${(k + 0.5) * a - 90}) translate(62,0)${M > 1 && (k + 0.5) * a > 180 ? ' rotate(180)' : ''}">${esc(cut(txt, M > 12 ? 7 : 9))}</text></g>`;
  });
  // 칸 경계의 못 — 바늘이 여기에 걸린다
  let pegs = '';
  for (let k = 0; k < M; k++) { const q = pt(k * a, 95.5); pegs += `<circle class="wpeg" cx="${q[0]}" cy="${q[1]}" r="${M > 24 ? 1.6 : 2.3}"/>`; }
  // 테두리 전구 — 조각 수와 상관없이 24개
  let bulbs = '';
  for (let i = 0; i < 24; i++) { const q = pt(i * 15, 107); bulbs += `<circle class="wbulb${i % 2 ? ' alt' : ''}" cx="${q[0]}" cy="${q[1]}" r="2.6"/>`; }

  // 돌리는 사람 목록 — 차례, 그리고 뽑힌 것
  const next = m.live ? nextPlayer(g) : -1;
  const fin0 = m.live && next >= 0 ? wheelFinale(g) : null;   // 다음에 돌리는 것이 마지막 승부인가
  const finD = hold && hold.fin;                               // 방금 마지막 승부가 끝났다
  let champ = '';
  if (finD) {
    const ts = m.slots[m.assign[finD.top]], party = g.purpose !== 'pay' && !ts.blank;
    champ = `<div class="wheel-champ${party ? '' : ' plain'}">
      <small>${party ? '👑 최종 선정 · 축하합니다!' : g.purpose === 'pay' && !ts.blank ? '💸 마지막 걸림' : '마지막 결과'}</small>
      <b>${esc(g.players[finD.top].name)}</b>
      <em>${esc(slotText(g, ts))}${extraAmount(g, ts) ? ' · ' + extraAmount(g, ts) : ''}</em>
      ${finD.other >= 0 ? `<span>${esc(g.players[finD.other].name)} → ${esc(slotText(g, m.slots[m.assign[finD.other]]))}</span>` : ''}
    </div>`;
  }
  const side = nm ? wheelSpins(g, m).map((sp, i) => {
    // 이름 판 — 뽑을 것을 돌리는 차례대로, 그리고 뽑힌 사람
    const done = m.live && sp[1] >= 0 && S.rev.has(sp[1]), cur = m.live && sp[1] === (fin0 ? fin0.top : next);
    const label = g.hide_prize && !done ? '?' : slotText(g, m.slots[sp[0]]);
    return `<li class="${done ? 'done hit' : ''}${cur ? ' cur' : ''}${done && g.my_seq === sp[1] ? ' me' : ''}">
      <i>${i + 1}</i><b title="${esc(label)}">${esc(label)}</b><span>${done ? esc(g.players[sp[1]].name) : cur ? '이번' : '…'}</span></li>`;
  }).join('') : g.players.map((pl, i) => {
    const done = m.live && S.rev.has(i), slot = done ? m.slots[m.assign[i]] : null;
    return `<li class="${done ? (slot.blank ? 'done blank' : 'done hit') : ''}${i === next ? ' cur' : ''}${g.my_seq === i ? ' me' : ''}">
      <i>${i + 1}</i><b title="${esc(pl.name)}">${esc(pl.name)}</b><span>${done ? esc(slotText(g, slot)) : i === next ? '차례' : '…'}</span></li>`;
  }).join('');
  const canSpin = m.live && next >= 0;

  $('stage').innerHTML = `<div class="wheelbox${fin0 || finD ? ' finale' : ''}">
    <div class="wheelwrap">
      ${M ? `<svg class="wheel" viewBox="-122 -134 244 278" role="img" aria-label="돌림판">
        <defs>
          <radialGradient id="bvw-gloss" cx="35%" cy="28%" r="80%"><stop offset="0" stop-color="#fff" stop-opacity=".38"/><stop offset=".55" stop-color="#fff" stop-opacity="0"/></radialGradient>
          <linearGradient id="bvw-gold" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ffe08a"/><stop offset=".5" stop-color="#f2b632"/><stop offset="1" stop-color="#c98a12"/></linearGradient>
        </defs>
        <path class="wstand" d="M-26,140 L-9,60 L9,60 L26,140 Z"/>
        <ellipse class="wshadow" cx="0" cy="140" rx="62" ry="6"/>
        <circle r="114" fill="url(#bvw-gold)"/>
        <circle r="101.5" class="wrim"/>
        ${bulbs}
        <g id="wheelG" transform="rotate(${hold ? hold.theta.toFixed(2) : 0})">${s}<circle r="${R}" fill="none" class="wline"/>${ring}${pegs}</g>
        <circle r="${R}" fill="url(#bvw-gloss)" pointer-events="none"/>
        <circle r="13" fill="url(#bvw-gold)" class="whub"/>
        <path class="wstar" d="M0,-7 L2.1,-2.3 L7,-1.9 L3.2,1.4 L4.4,6.3 L0,3.6 L-4.4,6.3 L-3.2,1.4 L-7,-1.9 L-2.1,-2.3 Z"/>
        <g id="wheelPin"><path class="wpin" d="M-8,-124 Q0,-133 8,-124 L1.2,-92.5 Q0,-90.5 -1.2,-92.5 Z"/><circle class="wpivot" cx="0" cy="-124" r="3.4"/></g>
      </svg>${champ}` : '<div class="wheeldone">🎉 모두 뽑았습니다</div>'}
    </div>
    <div class="wheel-col">
      ${canSpin ? `<div class="wheel-go">
        <div class="wheel-gauge" title="모은 세기 — 셀수록 여러 바퀴를 오래 돕니다"><i id="wheelGauge"></i><b id="wheelGaugeV"></b></div>
        <button type="button" class="wheel-btn" data-wheel="go">${fin0 ? '🏆 마지막 승부 돌리기' : '🎡 판 돌리기'} <small>(눌러서 세기 조정)</small></button>
        <p class="wheel-tip">${fin0 ? '<b>두 칸 남았습니다.</b> 이번 한 번으로 끝납니다.<br>' : ''}여러 번 누르거나 꾹 누르고 있으면 세기가 차오릅니다.</p>
      </div>` : ''}
    <ol class="wheel-side${nm ? ' byname' : ''}" aria-label="${nm ? '뽑을 것과 뽑힌 사람' : '돌리는 사람과 결과'}">${side}</ol>
    </div>
  </div>`;
  wheelGaugeDraw();
}

async function animWheel(g, p) {
  const m = model(g), token = S.token;
  // 모은 세기로 돈다. 안 모으고 돌렸으면(위쪽 [돌리기]·끝까지 자동) 적당한 세기를 아무거나
  clearTimeout(WH.launch);
  const power = WH.charging ? wheelPowerNow() : WH.power >= 1 ? WH.power : 8 + Math.random() * 12;   // 5~10바퀴쯤
  WH.charging = 0; WH.power = 0;
  const fin = wheelFinale(g);   // 두 칸 남았다 — 마지막 승부
  if (fin) sfx('drum');
  // 앞사람이 뽑은 칸은 지금 뺀다(멈춘 뒤에는 그대로 두었다) — 칸이 빠진 판을 잠깐 보여 주고 돌린다
  if (WH.hold) {
    WH.hold = null;
    drawWheel(g, m);
    fitStage();
    await sleep(550);
    if (token !== S.token) return;
  }
  const btn = $('stage').querySelector('.wheel-btn');
  if (btn) { btn.disabled = true; btn.textContent = `🎡 ${wheelTurns(power)}바퀴쯤 돕니다`; }
  const rem = wheelCells(g, m), M = rem.length, k = rem.indexOf(fin ? fin.land : wheelByName(g) ? p : m.assign[p]);
  const wheel = $('wheelG'), pin = $('wheelPin');
  if (!wheel || k < 0) { await sleep(400); return; }
  const done = theta => { WH.hold = { id: g.id, rem, theta, hit: rem[k], fin: fin ? { top: fin.top, other: fin.other } : null }; };

  const a = 360 / M, turns = wheelTurns(power);
  const lv = g.opts && g.opts.catch != null ? g.opts.catch : 2;   // 못에 걸리는 정도 0~3
  const c = Math.min(5, a * 0.3);                                // 못이 바늘에 닿아 있는 폭(도) — 한가운데에서 좌우로
  // 느려질수록 못을 넘을 때마다 멈칫한다 — 각도를 칸마다 '못 근처에서는 더디고 그 사이에서는 빠르게' 비튼다(K 가 클수록 심하다)
  const K = [0, 0.5, 0.74, 0.9][lv];
  const warp = (th, kk) => { const u = th / a, n = Math.floor(u), fr = u - n; return (n + fr - kk * Math.sin(2 * Math.PI * fr) / (2 * Math.PI)) * a; };
  const unwarp = y => { let lo = y - a, hi = y + a; for (let i = 0; i < 40; i++) { const mid = (lo + hi) / 2; if (warp(mid, K) < y) lo = mid; else hi = mid; } return (lo + hi) / 2; };
  // 어떻게 멈출까 — 못을 끝내 넘기거나('pass'), 걸렸다가 못 넘고 물러나거나('back'), 칸 한가운데쯤에 순하게 서거나
  const roll = Math.random(), chance = fin && lv ? 1 : [0, 0.5, 0.74, 0.92][lv];   // 마지막 승부는 늘 못에 걸려 애를 태운다
  const tease = a < 12 || roll >= chance ? '' : roll < chance * 0.56 ? 'pass' : 'back';
  // f — 바늘이 뽑힌 칸의 어디쯤에 서는가(0 = 이제 막 들어온 쪽의 못, 1 = 다음에 넘어갈 못)
  let f, hold;
  if (tease === 'pass')      { f = 1 - (c + 1.2 + Math.random() * 2.2) / a; hold = -((1 - f) * a - c * (0.55 + Math.random() * 0.3)); }   // 못을 막 넘긴 자리. 그 못에 걸려 있던 데서 온다
  else if (tease === 'back') { f = (c + 1.5 + Math.random() * 2.5) / a;     hold = f * a + c * (Math.random() * 0.45 - 0.1); }            // 다음 못에 걸렸다가 물러난 자리
  else                       { f = 0.3 + Math.random() * 0.4;               hold = 0; }
  const end = 360 * turns - (k + f) * a;   // 바늘은 12시. 이만큼 돌면 뽑힌 칸이 바늘 아래에 온다
  const stopAt = end + hold;               // 못에 걸려 멈칫하는 자리
  const rawStop = unwarp(stopAt);
  // 걸려서 밀고 당기기 — 뒤로 조금 밀렸다가 다시 못을 미는 것을 몇 번. 갈수록 힘이 빠진다
  const rocks = !tease ? 0 : lv === 1 ? 1 : lv === 2 ? 1 + rand(2) : 2 + rand(3);
  const rockAmp = c * (0.9 + Math.random() * 0.7);
  const T1 = 2600 + 75 * power + 55 * turns, T2 = rocks * (430 + Math.random() * 140), T3 = tease ? 680 : 0, total = T1 + T2 + T3;
  const ease = u => 1 - Math.pow(1 - u, 3.6);
  let prevRaw = 0, prevT = 0, kk = 0;
  const angleAt = t => {
    if (t <= T1) {
      const raw = rawStop * ease(t / T1);
      const v = t > prevT ? (raw - prevRaw) / (t - prevT) * 1000 : 9999;   // 지금 빠르기(도/초)
      prevRaw = raw; prevT = t;
      kk = K * Math.max(0, Math.min(1, 1 - v / 420));                      // 빠를 때는 못이 거의 안 느껴진다
      return warp(raw, kk);
    }
    if (t <= T1 + T2) {
      const u = (t - T1) / T2, w = Math.abs(Math.sin(u * Math.PI * rocks));
      return stopAt - rockAmp * Math.pow(w, 1.25) * (1 - u * 0.45) + Math.sin(t / 37) * 0.18;   // 밀렸다 — 다시 민다. 그 사이 바르르 떤다
    }
    const u = Math.min(1, (t - T1 - T2) / T3);
    if (end > stopAt) {   // 넘어간다 — 못에서 바늘이 '톡' 빠지며 훅 나갔다가 잦아든다
      const e = u < 0.3 ? 0.62 * Math.pow(u / 0.3, 2) : 0.62 + 0.38 * (1 - Math.pow(1 - (u - 0.3) / 0.7, 2.4));
      return stopAt + (end - stopAt) * e + Math.sin(u * Math.PI * 2.2) * 0.7 * (1 - u);
    }
    return stopAt + (end - stopAt) * (1 - Math.pow(1 - u, 2.6)) - Math.sin(u * Math.PI * 1.6) * 0.5 * (1 - u);   // 못 넘고 물러난다
  };
  let phi = 0, lastPeg = -1, lastTick = 0;
  const frame = t => {
    const th = angleAt(t);
    wheel.setAttribute('transform', `rotate(${(th % 360).toFixed(3)})`);
    // 바늘 — 못이 지나가는 동안 밀려 젖혀지고, 빠져나가면 튕겨 돌아온다
    const s1 = ((th % a) + a) % a, s = s1 <= c ? s1 : s1 - a >= -c ? s1 - a : null;
    const want = s == null ? 0 : 32 * (s + c) / (2 * c);
    phi = want > phi ? phi + (want - phi) * 0.6 : phi + (want - phi) * 0.4;
    if (pin) pin.setAttribute('transform', `rotate(${phi.toFixed(2)} 0 -124)`);
    const peg = Math.floor((th - c) / a);   // 못 하나가 바늘을 빠져나갈 때마다 딸깍
    if (peg !== lastPeg) { if (lastPeg >= 0 && peg > lastPeg && t - lastTick > 38) { sfx('tick'); lastTick = t; } lastPeg = peg; }
  };
  await new Promise(res => {
    const t0 = performance.now();
    let over = false;
    const fin = () => { if (!over) { over = true; res(); } };
    (function loop(now) {
      if (over || token !== S.token) { fin(); return; }
      const t = now - t0;
      frame(Math.min(t, total));
      if (t >= total) { fin(); return; }
      requestAnimationFrame(loop);
    })(t0);
    setTimeout(fin, total + 600);   // 탭이 가려져 있으면 움직임이 멈춘다 — 걸릴 시간만큼만 기다리고 넘어간다
  });
  if (token !== S.token) return;
  wheel.setAttribute('transform', `rotate(${(end % 360).toFixed(3)})`);
  if (pin) pin.setAttribute('transform', 'rotate(0 0 -124)');
  done(((end % 360) + 360) % 360);
  await sleep(450);
}

/* ---------- 카드 뽑기 ---------- */

/** 결과를 한꺼번에 볼 때 — 아직 카드를 안 고른 사람에게 남은 카드를 차례로 준다 */
function fillCards(g) {
  const used = new Set(Object.values(S.cards));
  let c = 0;
  g.players.forEach((_, p) => {
    if (used.has(p)) return;
    while (S.cards[c] != null) c++;
    S.cards[c] = p;
  });
}

function cardBack(g, m, p) {
  const slot = m.slots[m.assign[p]];
  return `<span class="cres${slot.blank ? ' blank' : ' hit'}">${esc(slotText(g, slot))}</span>`
    + (extraAmount(g, slot) ? `<span class="camt num">${extraAmount(g, slot)}</span>` : '')
    + `<span class="cwho">${esc(g.players[p].name)}</span>`;
}

function drawCards(g, m) {
  const n = m.slots.length;
  let s = '';
  for (let c = 0; c < n; c++) {
    const p = S.cards[c];
    const open = m.live && p != null && S.rev.has(p);
    s += `<button class="card${open ? ' open' : ''}${m.live && !open ? ' can' : ''}" data-card="${c}"${m.live && !open ? '' : ' tabindex="-1"'} aria-label="${open ? esc(g.players[p].name) + ' 카드' : (c + 1) + '번 카드'}">
      <span class="card-in"><span class="cf front"><i>${c + 1}</i></span><span class="cf back">${open ? cardBack(g, m, p) : ''}</span></span></button>`;
  }
  $('stage').innerHTML = `<div class="cards" style="--cols:${Math.min(n, n > 12 ? 8 : 6)}">${s}</div>`;
}

async function animCard(g, p, opt) {
  const m = model(g);
  let c = opt.card;
  if (c == null || S.cards[c] != null) {
    const free = model(g).slots.map((_, i) => i).filter(i => S.cards[i] == null);
    c = free[rand(free.length)];
  }
  S.cards[c] = p;
  const el = $('stage').querySelector(`.card[data-card="${c}"]`);
  if (!el) return;
  el.querySelector('.back').innerHTML = cardBack(g, m, p);
  el.classList.add('open');
  sfx('flip');
  await sleep(750);
}

/* ---------- 달리기 경주 ---------- */

const RUNNERS = ['🐎', '🐢', '🐇', '🐕', '🐈', '🦊', '🐧', '🦆', '🐖', '🦔', '🐓', '🦘', '🐪', '🦙', '🐘', '🦏', '🐊', '🦖', '🐌', '🐿️'];

/**
 * 들어오는 순서(참가자 순번 목록). 서버가 정한 결과를 순위로 옮긴 것이다 — 좋은 것을 뽑은 사람이 먼저 들어온다.
 * 받기: 금액 큰 상품 → 작은 상품 → 꽝. 내기: 통과 → 적게 내는 사람 → 많이 내는 사람(꼴찌).
 */
function raceOrder(g, m) {
  const pay = g.purpose === 'pay';
  const key = p => {
    const s = m.slots[m.assign[p]];
    return [(pay ? s.blank : !s.blank) ? 0 : 1, pay ? s.amount : -s.amount, p];
  };
  return g.players.map((_, i) => i).sort((a, b) => { const x = key(a), y = key(b); return x[0] - y[0] || x[1] - y[1] || x[2] - y[2]; });
}

function drawRace(g, m) {
  const fin = m.live && allRevealed(g);
  const rank = {};
  if (m.live) raceOrder(g, m).forEach((p, r) => { rank[p] = r; });
  const order = fin ? raceOrder(g, m) : g.players.map((_, i) => i);
  const medal = r => (r < 3 ? ['🥇', '🥈', '🥉'][r] : `${r + 1}등`);
  $('stage').innerHTML = `<div class="race">${order.map((p, k) => {
    const slot = m.live ? m.slots[m.assign[p]] : null;
    return `<div class="lane${fin ? ' fin' : ''}" data-p="${p}">
      <span class="rn" title="${esc(g.players[p].name)}"><i>${k + 1}</i>${esc(g.players[p].name)}</span>
      <div class="track"><span class="runner" style="left:${fin ? 'calc(100% - 30px)' : '0'}">${RUNNERS[p % RUNNERS.length]}</span></div>
      <span class="rres ${fin ? (slot.blank ? 'blank' : 'hit') : ''}">${fin ? `<i>${medal(rank[p])}</i> ${esc(slotText(g, slot))}` : ''}</span>
    </div>`;
  }).join('')}</div>`;
}

async function animRace(g) {
  const m = model(g), order = raceOrder(g, m), n = order.length;
  const gapMs = Math.max(160, Math.min(450, 2600 / n));
  sfx('whistle');
  sfxEvery(130, 3200, 'step');
  const at = f => `calc((100% - 30px) * ${f.toFixed(3)})`;
  await Promise.all(order.map((p, r) => {
    const el = $('stage').querySelector(`.lane[data-p="${p}"] .runner`);
    if (!el) return null;
    // 중간에는 앞서거니 뒤서거니 한다. 들어오는 순서만 정해져 있다(걸리는 시간이 순위대로 길다)
    const a = 0.15 + Math.random() * 0.3, b = Math.max(a + 0.1, 0.5 + Math.random() * 0.35);
    return play(el, [{ left: at(0) }, { left: at(a), offset: 0.35 }, { left: at(b), offset: 0.7 }, { left: at(1) }],
      { duration: 3200 + r * gapMs, easing: 'linear', fill: 'forwards' });
  }));
  await sleep(350);
}

function revealRace(g) {
  const m = model(g), order = raceOrder(g, m);
  g.players.forEach((_, i) => S.rev.add(i));
  const first = m.slots[m.assign[order[0]]];
  toast(`🏁 1등 ${g.players[order[0]].name} → ${slotText(g, first)}`);
  sfx('fanfare');
  confetti(160);
  renderGame();
}

/* ---------- 구슬 떨어뜨리기 ---------- */

function plinkoGeo(g) {
  const n = model(g).slots.length;
  const gap = Math.max(38, Math.min(96, Math.floor((stageWidth() - 20) / n)));
  const pad = 10, R = 10, rowH = 26, top = 50;   // R 은 짝수여야 한다(아래 animPlinko 의 홀짝 맞춤)
  const H = top + R * rowH + 6;
  return { n, gap, pad, R, rowH, top, H, W: pad * 2 + n * gap, x: u => pad + u * gap / 2, y: j => top + j * rowH };
}

function drawPlinko(g, m) {
  const geo = plinkoGeo(g);
  const owner = {};   // 자리 번호 → 그 칸에 구슬을 넣은 사람
  if (m.live) S.rev.forEach(p => { owner[m.assign[p]] = p; });
  let s = `<svg class="plinko ladder${geo.gap < 56 ? ' tight' : ''}" viewBox="0 0 ${geo.W} ${geo.H + 64}" width="${geo.W}" height="${geo.H + 64}" role="img" aria-label="구슬 떨어뜨리기">`;
  // 가로 위치는 칸 너비의 절반 단위(u)로 센다. 칸 k 의 가운데는 u = 2k+1, 못은 줄마다 엇갈린다
  for (let j = 0; j < geo.R; j++) {
    for (let u = 1; u <= 2 * geo.n - 1; u++) if (u % 2 === (1 + j) % 2) s += `<circle class="peg" cx="${geo.x(u)}" cy="${geo.y(j)}" r="3.2"/>`;
  }
  for (let k = 0; k <= geo.n; k++) s += `<line class="rail" x1="${geo.x(2 * k)}" y1="${geo.H - 4}" x2="${geo.x(2 * k)}" y2="${geo.H + 38}"/>`;
  for (let c = 0; c < geo.n; c++) {
    const slot = m.slots[c], got = owner[c] != null;
    const open = m.live && (got || !g.hide_prize);
    const txt = open ? slotText(g, slot) : '?';
    s += `<g class="lslot${open && slot.blank ? ' blank' : ''}${open && !slot.blank ? ' hit' : ''}${got ? ' shown' : ''}">
      <title>${esc(open ? txt : '아직 모릅니다')}</title>
      <rect x="${geo.x(2 * c) + 3}" y="${geo.H + 8}" width="${geo.gap - 6}" height="28" rx="6"/>
      <text x="${geo.x(2 * c + 1)}" y="${geo.H + 27}">${esc(fitText(txt, geo.gap))}</text>
      ${got ? `<text class="pwho" x="${geo.x(2 * c + 1)}" y="${geo.H + 54}" style="fill:hsl(${hue(owner[c])} 90% 78%)">${esc(fitName(g.players[owner[c]].name, geo.gap))}</text>` : ''}</g>`;
  }
  s += '<g id="ballLive"></g></svg>';
  $('stage').innerHTML = `<div class="scrollx">${s}</div>`;
}

/** 구슬이 start 에서 target 까지 R 번 튕기는 길(±1 의 목록). 판 밖(1 미만·max 초과)으로 나가지 않는다. */
function plinkoSteps(start, target, R, max) {
  const d = target - start, rights = (R + d) / 2;
  const base = [];
  for (let i = 0; i < R; i++) base.push(i < rights ? 1 : -1);
  for (let tries = 0; tries < 60; tries++) {
    const st = base.slice();
    for (let i = st.length - 1; i > 0; i--) { const j = rand(i + 1); const t = st[i]; st[i] = st[j]; st[j] = t; }
    let u = start, ok = true;
    for (const v of st) { u += v; if (u < 1 || u > max) { ok = false; break; } }
    if (ok) return st;
  }
  // 섞어서는 못 찾았다(판이 좁다) — 제자리에서 좌우로 튕기다가 곧장 간다. 판 너비가 3 이상이라 늘 된다
  const st = [];
  let u = start;
  for (let i = 0; i < (R - Math.abs(d)) / 2; i++) { if (u + 1 <= max) st.push(1, -1); else st.push(-1, 1); }
  for (let i = 0; i < Math.abs(d); i++) st.push(d > 0 ? 1 : -1);
  return st;
}

async function animPlinko(g, p) {
  const m = model(g), geo = plinkoGeo(g), layer = $('ballLive');
  if (!layer) return;
  const max = 2 * geo.n - 1, target = 2 * m.assign[p] + 1;
  // 떨어뜨리는 자리는 홀수 칸(칸 가운데) 가운데, 못 R 줄로 닿을 수 있는 곳에서 아무 데나
  const starts = [];
  for (let u = 1; u <= max; u += 2) if (Math.abs(u - target) <= geo.R - 2) starts.push(u);
  const start = starts[rand(starts.length)];
  const pts = [[geo.x(start), 14]];
  let u = start;
  plinkoSteps(start, target, geo.R, max).forEach((v, j) => { pts.push([geo.x(u), geo.y(j) - 9]); u += v; });
  pts.push([geo.x(target), geo.H + 2]);
  layer.innerHTML = `<circle class="pball" r="8" style="fill:hsl(${hue(p)} 70% 50%);transform:translate(${pts[0][0]}px,${pts[0][1]}px)"/>`;
  const wrap = $('stage').querySelector('.scrollx');
  if (wrap && wrap.scrollWidth > wrap.clientWidth) wrap.scrollTo({ left: Math.max(0, geo.x(target) - wrap.clientWidth / 2), behavior: 'smooth' });
  await sleep(350);
  for (let j = 0; j < geo.R; j++) sfxAt(2600 * Math.pow((j + 1) / (geo.R + 1), 0.8), 'bounce');
  sfxAt(2600, 'stop');
  await play(layer.firstChild, pts.map(q => ({ transform: `translate(${q[0]}px,${q[1]}px)` })), { duration: 2600, easing: 'cubic-bezier(.35,0,.75,1)', fill: 'forwards' });
  await sleep(300);
}

/* ---------- 슬롯머신 ---------- */

const SLOT_ITEM_H = 72;

function drawSlot(g, m) {
  const rem = wheelRemain(g, m);
  const p = m.live ? nextPlayer(g) : -1;
  // 남은 것 — 같은 것끼리 묶어 '치킨 ×2' 처럼. 가리는 판에서는 갯수만 보여 준다
  const count = {};
  rem.forEach(i => { const t = slotText(g, m.slots[i]); count[t] = (count[t] || 0) + 1; });
  const left = g.hide_prize ? `<span class="chip static">? × ${rem.length}</span>`
    : Object.keys(count).map(t => `<span class="chip static">${esc(t)} × ${count[t]}</span>`).join('');
  const side = id => `<div class="slot-win side"><div class="slot-strip" id="${id}"><div class="slot-item">🎰</div></div></div>`;
  $('stage').innerHTML = `<div class="slotm">
    <div class="slot-sign"><span class="slot-name">${p >= 0 ? esc(g.players[p].name) + ' 님' : (rem.length ? 'BLUE VEGAS' : '🎉 끝')}</span></div>
    <div class="slot-body">
      <div class="slot-reels">${side('slotL')}
        <div class="slot-win"><div class="slot-strip" id="slotStrip"><div class="slot-item idle">${rem.length ? '? ? ?' : '끝'}</div></div></div>
        ${side('slotR')}</div>
      <div class="slot-lever" id="slotLever"><span></span></div>
    </div>
    <div class="slot-left"><span class="hint">남은 것</span> ${left || '<span class="hint">없음</span>'}</div>
  </div>`;
}

async function animSlot(g, p) {
  const m = model(g), strip = $('slotStrip');
  if (!strip) return;
  const rem = wheelRemain(g, m), target = m.slots[m.assign[p]];
  const good = g.purpose === 'pay' ? !!target.blank : !target.blank;
  const items = [];
  for (let i = 0; i < 26; i++) {
    const s = m.slots[rem[rand(rem.length)]];
    items.push(`<div class="slot-item${!g.hide_prize && s.blank ? ' blank' : ''}">${g.hide_prize ? '?' : esc(slotText(g, s))}</div>`);
  }
  items.push(`<div class="slot-item final ${target.blank ? 'blank' : 'hit'}">${esc(slotText(g, target))}</div>`);
  strip.innerHTML = items.join('');
  // 양옆 그림 칸 — 좋은 결과면 7 이 나란히 서고, 아니면 서로 다른 그림에서 멈춘다(가운데 결과를 따라갈 뿐이다)
  const SYM = ['🍒', '🍋', '🔔', '💎', '🍀', '⭐'];
  const a = rand(SYM.length), b = (a + 1 + rand(SYM.length - 1)) % SYM.length;
  const sideStrip = (el, n, last) => {
    if (!el) return 0;
    const it = [];
    for (let i = 0; i < n; i++) it.push(`<div class="slot-item">${SYM[rand(SYM.length)]}</div>`);
    it.push(`<div class="slot-item">${last}</div>`);
    el.innerHTML = it.join('');
    return n * SLOT_ITEM_H;
  };
  const endL = sideStrip($('slotL'), 14, good ? '7️⃣' : SYM[a]);
  const endR = sideStrip($('slotR'), 34, good ? '7️⃣' : SYM[b]);
  const lever = $('slotLever');
  if (lever) { lever.classList.add('pull'); setTimeout(() => lever.classList.remove('pull'), 600); }
  const long = rem.length > 1, ease = 'cubic-bezier(.1,.75,.12,1)';
  sfx('lever');
  sfxEvery(85, long ? 3500 : 1500, 'reel');
  (long ? [2200, 3000, 3700] : [1000, 1300, 1600]).forEach(t => sfxAt(t, 'stop'));
  const spin = (el, end, ms) => (el ? play(el, [{ transform: 'translateY(0)' }, { transform: `translateY(-${end}px)` }], { duration: ms, easing: ease, fill: 'forwards' }) : null);
  await Promise.all([
    spin($('slotL'), endL, long ? 2200 : 1000),
    spin(strip, (items.length - 1) * SLOT_ITEM_H, long ? 3000 : 1300),
    spin($('slotR'), endR, long ? 3700 : 1600),
  ]);
  await sleep(500);
}

/* ---------- 풍선 터뜨리기 ---------- */
/* 카드 뽑기와 같은 놀이다 — 어느 풍선을 고르든 그 사람 몫은 정해져 있다. 고른 자리는 S.cards 에 같이 적는다. */

function drawBalloons(g, m) {
  const n = m.slots.length;
  let s = '';
  for (let c = 0; c < n; c++) {
    const p = S.cards[c];
    const open = m.live && p != null && S.rev.has(p);
    if (open) {
      const slot = m.slots[m.assign[p]];
      s += `<div class="bal popped"><span class="cres${slot.blank ? ' blank' : ' hit'}">${esc(slotText(g, slot))}</span><span class="cwho">${esc(g.players[p].name)}</span></div>`;
    } else {
      s += `<button class="bal${m.live ? ' can' : ''}" data-card="${c}"${m.live ? '' : ' tabindex="-1"'} style="--h:${hue(c)};--d:${(c % 5) * 0.3}s" aria-label="${c + 1}번 풍선"><span class="bal-b">${c + 1}</span><span class="bal-s"></span></button>`;
    }
  }
  $('stage').innerHTML = `<div class="cards bals" style="--cols:${Math.min(n, n > 12 ? 8 : 6)}">${s}</div>`;
}

async function animBalloon(g, p, opt) {
  let c = opt.card;
  if (c == null || S.cards[c] != null) {
    const free = model(g).slots.map((_, i) => i).filter(i => S.cards[i] == null);
    c = free[rand(free.length)];
  }
  S.cards[c] = p;
  const el = $('stage').querySelector(`.bal[data-card="${c}"]`);
  if (!el) return;
  el.classList.add('pop');
  sfx('pop');
  await sleep(420);
}

const ANIM = { ladder: animLadder, wheel: animWheel, card: animCard, race: animRace, plinko: animPlinko, slot: animSlot, balloon: animBalloon };

/* ---------- 꽃가루 ---------- */

let confRaf = 0;
function confetti(count) {
  sfx(count >= 120 ? 'fireworks' : 'firework');   // 꽃가루와 같이 폭죽이 터진다
  if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  const cv = $('confetti'), ctx = cv.getContext('2d');
  cv.width = innerWidth; cv.height = innerHeight;
  const parts = [];
  for (let i = 0; i < count; i++) {
    parts.push({ x: innerWidth / 2 + (Math.random() - 0.5) * 240, y: innerHeight * 0.35,
      vx: (Math.random() - 0.5) * 14, vy: -Math.random() * 13 - 4, r: 4 + Math.random() * 5,
      c: `hsl(${rand(360)} 85% 58%)`, rot: Math.random() * 6, vr: (Math.random() - 0.5) * 0.4 });
  }
  const t0 = performance.now();
  cancelAnimationFrame(confRaf);
  (function tick(t) {
    const age = t - t0;
    ctx.clearRect(0, 0, cv.width, cv.height);
    if (age > 2200) return;
    ctx.globalAlpha = Math.max(0, 1 - age / 2200);
    parts.forEach(q => {
      q.vy += 0.35; q.x += q.vx; q.y += q.vy; q.rot += q.vr;
      ctx.save(); ctx.translate(q.x, q.y); ctx.rotate(q.rot);
      ctx.fillStyle = q.c; ctx.fillRect(-q.r / 2, -q.r / 2, q.r, q.r * 0.6); ctx.restore();
    });
    confRaf = requestAnimationFrame(tick);
  })(t0);
}

/* ================= 판 만들기 ================= */

function openForm(src, asCopy) {
  setFocus(false);   // 전체 화면 위로는 드로어가 안 보인다
  const g = src || null;
  S.form = {
    id: g && !asCopy ? g.id : '',
    kind: g ? g.kind : 'ladder',
    purpose: g ? g.purpose : 'gift',
    players: g ? g.players.map(p => ({ name: p.name, email: p.email || '' })) : [],
    prizes: g ? g.prizes.map(p => ({ label: p.label, amount: p.amount, qty: p.qty })) : [{ label: '', amount: 0, qty: 1 }],
    opts: Object.assign({ mode: 'all', best_of: 3, group_size: 4, pick_sec: 0, level: 'easy', teams: 2, banner: '', robot: 0, robot_lv: 'normal', dist: 'mid', balloons: 0, darts: 5, time: 60, remove: 1, catch: 2, face: 'prize', from_last: 0 }, g && g.opts ? g.opts : {}),
  };
  $('formTitle').textContent = S.form.id ? '판 고치기' : '새 판 만들기';
  $('formKind').textContent = S.form.id ? '고치는 중' : (asCopy ? '복사' : '새 판');
  $('fTitle').value = g ? (asCopy ? g.title + ' (다시)' : g.title).slice(0, 80) : '';
  $('fBudget').value = g && g.budget ? g.budget.toLocaleString('ko-KR') : '';
  $('fCap').value = g && g.cap ? g.cap.toLocaleString('ko-KR') : '';
  $('fBlank').value = g ? g.blank_count : 0;
  $('fHide').checked = !!(g && g.hide_prize);
  $('fPick').checked = !!(g && g.pick_number);
  $('fPriceOnly').checked = !!(g && g.price_only);
  $('fMemo').value = g ? g.memo : '';
  $('fGuest').value = '';
  renderForm();
  openDrawer();
  $('form').scrollTop = 0;
  $('fTitle').focus();
}

function renderForm() {
  const f = S.form;
  // 풍선 다트는 따로 고르는 놀이가 아니라 '풍선 터뜨리기'의 방식이다 — 그 타일이 켜진다
  document.querySelectorAll('#fKind button').forEach(b => b.classList.toggle('on', b.dataset.v === f.kind || (b.dataset.v === 'balloon' && f.kind === 'dart')));
  document.querySelectorAll('#fPurpose button').forEach(b => b.classList.toggle('on', b.dataset.v === f.purpose));
  const pay = f.purpose === 'pay';
  $('fPrizes').classList.toggle('priceonly', $('fPriceOnly').checked);   // 가격만 표시 — 이름 칸을 접는다(적어 둔 이름은 남는다)
  $('fPickRow').hidden = f.kind !== 'ladder';   // 번호 고르기는 사다리에만 있다
  $('fRankBox').hidden = !RANK_KINDS.includes(f.kind);   // 등수별로 채우기 — 순위가 나오는 놀이에만
  renderLiveOpts();
  $('fPrizeLegend').textContent = pay ? '걸릴 것 (예: 커피 사기, 5,000원 내기)' : '상품';
  $('fBlankLab').textContent = pay ? '통과(안 걸림) 갯수' : '꽝 갯수';
  $('fFit').textContent = pay ? '남는 자리 통과로 채우기' : '남는 자리 꽝으로 채우기';

  const picked = new Set(f.players.filter(p => p.email).map(p => p.email));
  $('fMembers').innerHTML = S.members.map(m =>
    `<button type="button" class="chip${picked.has(m.email) ? ' on' : ''}" data-email="${esc(m.email)}">${esc(m.name)}</button>`).join('');
  $('fGuests').innerHTML = f.players.map((p, i) => p.email ? '' :
    `<span class="chip on guest">${esc(p.name)} <button type="button" data-guest="${i}" aria-label="${esc(p.name)} 빼기">×</button></span>`).join('');

  $('fPrizes').innerHTML = f.prizes.map((p, i) => `<div class="prow" data-i="${i}">
      <input data-k="label" maxlength="40" placeholder="${pay ? '예: 커피 사기' : '예: 치킨 쿠폰 (비우면 금액이 이름)'}" value="${esc(p.label)}" aria-label="이름">
      <input data-k="amount" class="num" inputmode="numeric" placeholder="금액" value="${p.amount ? p.amount.toLocaleString('ko-KR') : ''}" aria-label="금액">
      <span class="x2">×</span>
      <input data-k="qty" class="num qty" inputmode="numeric" value="${p.qty}" aria-label="갯수">
      <button type="button" class="btn-mini ghost" data-del="${i}" aria-label="이 줄 지우기">삭제</button>
    </div>`).join('');
  updateCheck();
}

/** 풍선 다트의 풍선 갯수 — 정해 둔 값. 안 정했으면 참가자 수 */
function balloonCount() { const f = S.form; return f.opts.balloons > 0 ? f.opts.balloons : f.players.length; }

/** 지금 폼의 숫자 — 참가자·상품·꽝이 맞는지 */
function formCalc() {
  const f = S.form;
  const n = f.players.length;
  const dart = f.kind === 'dart', target = dart ? balloonCount() : n;   // 자리(상품+꽝)가 맞아야 하는 수 — 풍선 다트는 풍선 갯수, 그 밖은 참가자 수
  const rows = f.prizes.filter(p => (p.label.trim() !== '' || p.amount > 0) && p.qty > 0);
  const qty = rows.reduce((a, p) => a + p.qty, 0);
  const sum = rows.reduce((a, p) => a + p.amount * p.qty, 0);
  const byName = f.kind === 'wheel' && f.opts.face === 'name';   // 이름 돌림판 — 꽝은 '안 뽑힌 사람'이라 저절로 정해진다
  const blank = byName ? Math.max(0, n - qty) : toNum($('fBlank').value), budget = toNum($('fBudget').value), cap = toNum($('fCap').value);
  const errs = [];
  const min = (S.limits.min_by_kind && S.limits.min_by_kind[f.kind]) || S.limits.min_players;
  if (n < min) errs.push(min > 1 ? `이 놀이는 참가자가 ${min}명 이상이어야 합니다` : '참가자를 한 명 이상 골라 주세요');
  if (n > S.limits.max_players) errs.push(`참가자는 ${S.limits.max_players}명까지입니다`);
  if (!qty) errs.push('상품을 하나 이상 넣어 주세요');
  // 혼자 하는 판은 자리가 몇 개든 된다 — 그 가운데 하나를 받는다
  if (byName) {
    if (n < 2) errs.push('이름 돌림판은 참가자가 2명 이상이어야 합니다');
    else if (qty > n) errs.push(`뽑을 것이 ${qty}개라 참가자 ${n}명보다 많습니다 — 한 사람은 한 번만 뽑힙니다`);
  }
  else if (f.kind === 'wheel') {
    const maxW = S.limits.max_wheel || 36;
    if (qty + blank > maxW) errs.push(`돌림판의 칸(상품+꽝)은 ${maxW}개까지입니다`);
    else if (f.opts.remove !== 0 && qty + blank < n) errs.push(`뽑힌 칸을 빼고 돌리는 판은 칸이 참가자 수만큼은 있어야 합니다 (칸 ${qty + blank}개 / 참가 ${n}명)`);
  }
  else if (dart) {
    if (target < n) errs.push(`풍선이 ${target}개라 참가자 ${n}명보다 적습니다. 풍선 갯수를 늘려 주세요`);
    else if (qty + blank !== target) errs.push(`풍선 ${target}개와 안 맞습니다 (상품 ${qty} + 꽝 ${blank} = ${qty + blank}개) — '남는 자리 꽝으로 채우기'를 누르거나 갯수를 고쳐 주세요`);
  }
  else if (n === 1) { if (qty + blank > S.limits.max_players) errs.push(`상품과 꽝은 합쳐서 ${S.limits.max_players}개까지입니다`); }
  else if (qty + blank !== n) errs.push(`자리가 ${qty + blank > n ? '남습니다' : '모자랍니다'} (${qty + blank}개 / 참가 ${n}명)`);
  if (budget && sum > budget) errs.push(`금액 합이 전체금액을 ${won(sum - budget)} 넘습니다`);
  if (cap && rows.some(p => p.amount > cap)) errs.push('1인 상한액을 넘는 상품이 있습니다');
  if ($('fPriceOnly').checked && rows.some(p => !p.amount)) errs.push('가격만 표시하려면 모든 상품에 금액을 적어 주세요');
  return { n, qty, sum, blank, budget, cap, errs, dart, target, byName };
}

function updateCheck() {
  const c = formCalc(), pay = S.form.purpose === 'pay';
  $('fPlayerCount').textContent = c.n + '명';
  $('fCheck').className = 'check ' + (c.errs.length ? 'bad' : 'ok');
  // 이름 돌림판은 꽝 갯수를 적지 않는다 — 참가자에서 뽑을 것을 뺀 나머지
  $('fBlank').disabled = c.byName; $('fFit').disabled = c.byName;
  if (c.byName) $('fBlank').value = c.blank;
  $('fCheck').innerHTML = `<span>${c.byName ? `이름 돌림판 <b>${c.n}</b>명 <span class="hint">(${c.qty}번 돌립니다)</span>` : S.form.kind === 'wheel' ? `돌림판 <b>${c.qty + c.blank}</b>칸 <span class="hint">(참가 ${c.n}명)</span>` : c.dart ? `풍선 <b>${c.target}</b>개 <span class="hint">(참가 ${c.n}명)</span>` : c.n === 1 ? `혼자 하기 — 자리 <b>${c.qty + c.blank}</b>개 가운데 하나` : `참가 <b>${c.n}</b>명`} = ${pay ? '걸림' : '상품'} <b>${c.qty}</b> + ${c.byName ? '안 뽑힘' : pay ? '통과' : '꽝'} <b>${c.blank}</b></span>
    <span>금액 합 <b class="num">${won(c.sum)}</b>${c.budget ? ' / 전체 ' + won(c.budget) + (c.sum < c.budget ? ' <span class="hint">(' + won(c.budget - c.sum) + ' 남음)</span>' : '') : ''}</span>
    <span class="msg">${c.errs.length ? '⚠ ' + esc(c.errs[0]) : c.byName ? '✓ 맞습니다' : c.n === 1 ? '✓ ' + soloNote(S.form.kind) : '✓ 맞습니다'}</span>`;
}

/** 혼자 하는 판에서 무엇을 받게 되는지 — 놀이마다 다르다 */
function soloNote(kind) {
  return { dart: '다트로 터트린 풍선에 걸린 것을 모두 받습니다',
    rps: '컴퓨터를 이기면 가장 좋은 것, 지면 가장 나쁜 것을 받습니다',
    ox: '5문제 가운데 3문제 이상 맞히면 가장 좋은 것, 아니면 가장 나쁜 것을 받습니다',
    dash: '목표 기록 안에 들어오면 가장 좋은 것, 아니면 가장 나쁜 것을 받습니다',
    bak: S.form && S.form.opts.robot ? '로봇 팀보다 먼저 박을 터트리면 가장 좋은 것, 아니면 가장 나쁜 것을 받습니다' : '제한 시간 안에 박을 터트리면 가장 좋은 것, 아니면 가장 나쁜 것을 받습니다' }[kind] || '자리 가운데 하나를 뽑습니다';
}

/**
 * 전체금액을 당첨자 수만큼 나눈다. 돌려주는 값은 금액 배열(큰 순).
 * unit 단위로만 나누고, 한 사람이 cap 을 넘지 않으며, 아무도 0원이 되지 않는다.
 * 나눌 수 없으면 Error — 문장을 그대로 화면에 띄운다.
 */
function splitMoney(total, winners, cap, unit, random) {
  if (winners < 1) throw new Error('당첨자가 없습니다. 꽝 갯수를 줄여 주세요');
  if (!total) throw new Error('전체금액을 먼저 적어 주세요');
  const t = Math.floor(total / unit);
  const c = cap ? Math.floor(cap / unit) : Infinity;
  if (t < winners) throw new Error(`전체금액이 작아 ${winners}명에게 ${won(unit)}씩도 줄 수 없습니다`);
  if (c < 1) throw new Error('1인 상한액이 금액 단위보다 작습니다');
  if (c * winners < t) throw new Error(`상한액 ${won(cap)} × ${winners}명 = ${won(c * unit * winners)} 이라 전체금액을 다 나눌 수 없습니다. 상한액을 올리거나 꽝을 줄여 주세요`);
  const a = new Array(winners).fill(1);
  let rest = t - winners;
  if (!random) {
    const base = Math.floor(rest / winners);
    for (let i = 0; i < winners; i++) a[i] += base;
    rest -= base * winners;
    for (let i = 0; i < rest; i++) a[i]++;
    rest = 0;
  } else {
    // 무작위 비율로 먼저 나누고(차이가 크게 난다), 상한에 걸려 남은 것은 한 단위씩 아무에게나 준다
    const w = a.map(() => Math.pow(Math.random(), 1.6) + 0.05);
    const ws = w.reduce((x, y) => x + y, 0);
    const pool = rest;
    for (let i = 0; i < winners; i++) {
      const add = Math.min(Math.floor(pool * w[i] / ws), c - a[i]);
      a[i] += add; rest -= add;
    }
    while (rest > 0) {
      const open = [];
      for (let i = 0; i < winners; i++) if (a[i] < c) open.push(i);
      a[open[rand(open.length)]]++; rest--;
    }
  }
  return a.map(x => x * unit).sort((x, y) => y - x);
}

function doSplit(random) {
  const c = formCalc(), unit = parseInt($('fUnit').value, 10) || 1000;
  try {
    if (c.n < S.limits.min_players) throw new Error('참가자를 먼저 골라 주세요');
    if (c.n === 1 && !c.dart) throw new Error('혼자 하는 판은 금액을 나눌 사람이 없습니다. 상품을 직접 적어 주세요');
    const amounts = splitMoney(c.budget, c.target - c.blank, c.cap, unit, random);   // 풍선 다트는 풍선 갯수에서 꽝을 뺀 만큼으로 나눈다
    let rows = [];
    if (random) {
      // 무작위로 나눈 것은 금액 하나에 한 줄씩, 순서도 섞어서 보여 준다 — 한 줄씩 따로 고칠 수 있다
      rows = amounts.map(v => ({ label: '', amount: v, qty: 1 }));
      for (let i = rows.length - 1; i > 0; i--) { const j = rand(i + 1); const t = rows[i]; rows[i] = rows[j]; rows[j] = t; }
    } else {
      amounts.forEach(v => {
        const last = rows[rows.length - 1];
        if (last && last.amount === v) last.qty++; else rows.push({ label: '', amount: v, qty: 1 });
      });
    }
    S.form.prizes = rows;
    renderForm();
    const left = c.budget - amounts.reduce((x, y) => x + y, 0);
    toast(left ? `나눴습니다. 단위에 맞지 않는 ${won(left)}은 남겼습니다` : '금액을 나눴습니다');
  } catch (e) { toast(e.message, true); }
}

/** 순위가 나오는 놀이 — 등수대로 좋은 것부터 돌아간다. 이 놀이들에서만 '등수별로 채우기'를 보여 준다 */
const RANK_KINDS = ['dash', 'race', 'rps', 'ox', 'bak'];

/**
 * 등수별 상금. 전체금액을 등수가 높을수록 많이(n등까지면 n : n-1 : … : 1 의 비율로) unit 단위로 나눈다.
 * 단위에 맞지 않아 남는 것은 1등에게 준다. 한 사람이 cap 을 넘지 않는다. 돌려주는 것은 1등부터의 금액 배열.
 */
function rankMoney(total, ranks, cap, unit) {
  const units = Math.floor(total / unit), sum = ranks * (ranks + 1) / 2;
  if (units < ranks) throw new Error(`전체금액이 작아 ${ranks}등까지 ${won(unit)}씩도 줄 수 없습니다`);
  const a = [];
  for (let i = 0; i < ranks; i++) a.push(Math.max(1, Math.floor(units * (ranks - i) / sum)));
  let rest = units - a.reduce((x, y) => x + y, 0);
  const c = cap ? Math.floor(cap / unit) : Infinity;
  if (c < 1) throw new Error('1인 상한액이 금액 단위보다 작습니다');
  // 남는 것은 위 등수부터, 상한을 넘은 것은 아래 등수로 내려보낸다
  for (let i = 0; i < ranks; i++) { if (a[i] > c) { rest += a[i] - c; a[i] = c; } }
  for (let i = 0; i < ranks && rest > 0; i++) { const add = Math.min(rest, c - a[i]); a[i] += add; rest -= add; }
  for (let i = 1; i < ranks; i++) if (a[i] > a[i - 1]) a[i] = a[i - 1];   // 아래 등수가 위 등수보다 많이 받지 않게
  return a.map(x => x * unit);
}

/** 상품 목록을 '1등·2등·…' 로 채운다. 등수 밖의 사람은 꽝. 전체금액이 없으면 이름만 채우고 금액은 비워 둔다(직접 적는다). */
function doRank() {
  const c = formCalc(), unit = parseInt($('fUnit').value, 10) || 1000;
  try {
    if (c.n < 1) throw new Error('참가자를 먼저 골라 주세요');
    const ranks = Math.max(1, Math.min(toNum($('fRankN').value) || 3, c.n));
    $('fRankN').value = ranks;
    const amounts = c.budget ? rankMoney(c.budget, ranks, c.cap, unit) : null;
    const old = S.form.prizes;
    S.form.prizes = Array.from({ length: ranks }, (_, i) => ({ label: `${i + 1}등`, amount: amounts ? amounts[i] : (old[i] && old[i].qty === 1 ? old[i].amount : 0), qty: 1 }));
    $('fBlank').value = c.n - ranks;
    renderForm();
    const left = amounts ? c.budget - amounts.reduce((x, y) => x + y, 0) : 0;
    toast(amounts ? (left ? `${ranks}등까지 나눴습니다. 남은 ${won(left)}은 두었습니다` : `${ranks}등까지 금액을 나눴습니다 — 이름·금액은 고칠 수 있습니다`)
                  : `${ranks}등까지 줄을 만들었습니다. 상품 이름이나 금액을 적어 주세요`);
  } catch (e) { toast(e.message, true); }
}

function addGuests() {
  const names = $('fGuest').value.split(/[,\n，、]/).map(s => s.trim().replace(/\s+/g, ' ').slice(0, 30)).filter(Boolean);
  if (!names.length) return;
  names.forEach(name => { if (S.form.players.length < S.limits.max_players) S.form.players.push({ name, email: '' }); });
  $('fGuest').value = '';
  renderForm();
}

async function saveForm() {
  const c = formCalc(), f = S.form;
  if (!$('fTitle').value.trim()) { toast('판 이름을 적어 주세요', true); $('fTitle').focus(); return; }
  if (c.errs.length) { toast(c.errs[0], true); return; }
  const btn = $('formSave');
  btn.disabled = true;
  try {
    const d = await api('POST', 'games', {
      id: f.id, title: $('fTitle').value, kind: f.kind, purpose: f.purpose, memo: $('fMemo').value,
      budget: c.budget, cap: c.cap, blank_count: c.blank, hide_prize: $('fHide').checked,
      pick_number: f.kind === 'ladder' && $('fPick').checked, price_only: $('fPriceOnly').checked, opts: f.opts,
      players: f.players, prizes: f.prizes,
    });
    putGame(d.game);
    closeDrawer();
    sfx('ok');
    toast(f.id ? '고쳤습니다' : '판을 만들었습니다');
    openGame(d.game.id);
  } catch (e) { toast(e.message, true); }
  btn.disabled = false;
}

/* ================= 실시간 놀이 — 가위바위보 · OX 퀴즈 =================
 * 다른 놀이와 달리 참가자가 직접 낸다. 상태는 서버가 들고 있고(lib/live.php), 이 화면은 1초마다 물어서
 * 받은 대로 그린다. 남이 무엇을 냈는지는 공개 단계가 되어야 서버가 준다 — 화면에서 미리 알 방법이 없다.
 */

const HAND = { r: '✊', s: '✌️', p: '🖐️', o: '⭕', x: '❌' };
const HAND_NAME = { r: '바위', s: '가위', p: '보', o: 'O', x: 'X' };
const RPS_MODES = {
  duel:  ['1:1 토너먼트', '둘씩 붙어 이긴 사람이 올라갑니다. 몇 판으로 승부를 가를지 정합니다.'],
  group: ['그룹 예선 → 결승', '조를 나눠 조마다 한 명을 뽑고, 그 사람들끼리 결승을 합니다.'],
  all:   ['전체 서바이벌', '모두 한꺼번에 냅니다. 진 쪽이 떨어지고 이긴 쪽끼리 계속해 한 명이 남습니다.'],
  host:  ['주최자와 한판', '주최자가 낸 손을 이긴 사람만 살아남습니다. 주최자는 참가자에서 빠집니다.'],
};

function liveOf(g) { return S.liveId === g.id ? S.liveData : null; }

function liveDesc(g) {
  const solo = g.players.length === 1;
  if (g.kind === 'dart') return `겨누고 힘을 모아 다트를 던져 풍선을 터트립니다. 거리 ${DART_DIST[g.opts.dist] || '보통'} · ${g.opts.darts ? '한 사람 다트 ' + g.opts.darts + '개' : '다트 무제한'} · ${g.opts.time}초. 터트린 풍선에 걸린 것은 모두 받고, 같은 풍선은 먼저 터트린 사람 것입니다.${solo && g.opts.robot ? ` 🤖 로봇(솜씨 ${ROBOT_LV[g.opts.robot_lv] || '보통'})이 남은 풍선을 하나씩 가져갑니다.` : ''}`;
  if (g.kind === 'bak') return `콩주머니를 던져 박을 터트립니다. 난이도 ${DASH_LEVEL[g.opts.level] || '쉬움'} · 박 한가운데를 세게 맞힐수록 이음매가 빨리 약해집니다. ${g.opts.robot ? `🤖 로봇 팀(솜씨 ${ROBOT_LV[g.opts.robot_lv] || '보통'})과 붙습니다 — ${solo ? '로봇보다 먼저 터트리면 성공입니다.' : '모두 한 팀이 되어 로봇보다 먼저 터트리면 이깁니다. 상품은 많이 깎은 사람부터 돌아갑니다.'}` : solo ? '혼자 하는 판 — 제한 시간 안에 터트리면 성공입니다.' : `${Math.min(g.opts.teams, g.players.length)}팀으로 나뉘어(시작할 때 무작위) 먼저 터트린 팀이 이깁니다.`}`;
  if (g.kind === 'dash' && solo) return `← → 방향키로 장애물을 피해 결승선까지 달립니다. 난이도 ${DASH_LEVEL[g.opts.level] || '쉬움'} · ${g.opts.robot ? `🤖 로봇 차(솜씨 ${ROBOT_LV[g.opts.robot_lv] || '보통'})와 겨룹니다 — 먼저 들어오면 성공입니다.` : '혼자 하는 판 — 목표 기록 안에 들어오면 성공입니다.'}`;
  if (g.kind === 'ox' && solo) return `상식 OX 문제 5개를 풉니다. 문제마다 ${g.opts.pick_sec}초 · ${g.opts.robot ? `🤖 로봇(솜씨 ${ROBOT_LV[g.opts.robot_lv] || '보통'})도 같이 풉니다 — 더 많이 맞히면 성공, 같으면 한 문제씩 더 풉니다.` : '혼자 하는 판 — 3문제 이상 맞히면 성공입니다.'}`;
  if (g.kind === 'rps' && solo && g.opts.mode !== 'host') return `컴퓨터와 가위바위보를 합니다 — ${g.opts.best_of === 1 ? '단판 승부' : g.opts.best_of + '판 ' + (Math.floor(g.opts.best_of / 2) + 1) + '선승'}. 한 판에 ${g.opts.pick_sec}초 · 이기면 성공입니다.`;
  if (g.kind === 'dash') return `← → 방향키로 장애물을 피해 결승선까지 달립니다. 난이도 ${DASH_LEVEL[g.opts.level] || '쉬움'} · 부딪히면 잠깐 느려지고 ⚡ 를 먹으면 빨라집니다. 먼저 들어온 순서대로 좋은 것을 받습니다.`;
  if (g.kind === 'ox') return `상식 OX 문제를 맞힌 사람만 남습니다. 문제마다 ${g.opts.pick_sec}초, 한 명이 남을 때까지 합니다.`;
  const o = g.opts, m = RPS_MODES[o.mode] || RPS_MODES.all;
  const extra = o.mode === 'duel' ? ` · ${o.best_of === 1 ? '단판 승부' : o.best_of + '판 ' + (Math.floor(o.best_of / 2) + 1) + '선승'}` : o.mode === 'group' ? ` · 한 조 ${o.group_size}명 안팎` : '';
  return `${m[0]}${extra} — ${m[1]} 한 판에 ${o.pick_sec}초.`;
}

/** 서버에 묻는다. 실시간 놀이 판을 열어 두고, 아직 끝나지 않았을 때만. */
let livePolling = false;
async function livePoll() {
  const g = game();
  if (!g || !g.is_live || g.status === 'done' || livePolling || formOpen()) return;
  livePolling = true;
  try {
    // 장애물 레이스를 달리는 중이면 묻는 김에 어디까지 갔는지(들어왔으면 기록을) 알린다. 코스를 아직 못 받았으면 같이 달라고 한다
    const dash = g.kind === 'dash', mine = dash && D.id === g.id;
    const course = (dash && !(mine && D.course)) || (g.kind === 'bak' && !(B.id === g.id && B.course));
    const running = mine && D.play && D.eng && !D.sent && (D.eng.running || D.finishMs != null);
    const d = running
      ? await api('POST', 'live/run', { id: g.id, dist: D.eng.state.pos, lane: D.eng.state.lane, ms: D.finishMs || 0, done: D.finishMs != null, course })
      : await api('GET', 'live&id=' + encodeURIComponent(g.id) + (course ? '&c=1' : ''));
    applyLive(g.id, d);
  } catch (e) { /* 다음 차례에 다시 묻는다 */ }
  livePolling = false;
}

/** 받은 상태를 반영한다. 달라진 것이 있을 때만 다시 그린다 — 매초 다시 그리면 누르는 중인 단추가 사라진다. */
function applyLive(id, d) {
  const g = game(id);
  if (!g || S.cur !== id) return;
  if (d.game) {                       // 끝났다 — 결과가 든 판으로 바꾸고 순위를 보여 준다
    if (g.kind === 'bak' && B.id === id && bakFinale(id, d)) return;   // 박이 벌어지는 것부터 보여 준다
    putGame(d.game);
    S.liveData = null;
    dashReset();
    bakReset();
    dartReset();
    sfx('fanfare');
    resetReveal(true);
    renderGame();
    const first = d.game.result && d.game.result.order ? d.game.result.order[0] : -1;
    confetti(d.game.my_seq === first ? 220 : 90);
    loadState().catch(() => {});      // 통계 갱신
    return;
  }
  if (g.status !== d.status) { g.status = d.status; g.can_edit = false; g.can_run = false; }
  // 장애물 레이스는 1초마다 거리가 바뀐다 — 그것은 순위판만 고치고(dashSync), 완주한 사람 수가 바뀔 때만 다시 그린다
  const sig = x => (x ? JSON.stringify([x.status, x.online, x.live && [x.live.phase, x.live.round, x.live.stage, x.live.intro, x.live.picked,
    x.live.my_pick, x.live.host_picked, x.live.my_host_pick, x.live.bouts, x.live.out, x.live.question,
    x.live.runners && x.live.runners.filter(r => r.t != null).length, x.live.my_time]]) : '');
  const changed = S.liveId !== id || sig(S.liveData) !== sig(d);
  liveSound(S.liveId === id ? S.liveData : null, d);
  S.liveId = id; S.liveData = d; S.liveAt = performance.now();
  if (changed) renderGame();
  else if (g.kind === 'dash' && d.live) { dashEnsure(g, d); dashSync(g, d); }
  else if (g.kind === 'bak' && d.live) { bakEnsure(g, d); bakSync(g, d); }
  else if (g.kind === 'dart' && d.live) { dartEnsure(g, d); dartSync(g, d); }
}

/** 단계가 바뀔 때의 소리 — 시작, 새 판, 공개(내가 살았는지 떨어졌는지) */
function liveSound(prev, d) {
  const a = prev && prev.live, b = d.live;
  if (!b) return;
  if (!a) { if (prev && prev.status === 'ready') sfx('whistle'); return; }
  if (a.phase === b.phase && a.round === b.round && a.intro === b.intro) return;
  if (b.kind === 'dash') { if (b.phase === 'pick' && !D.play) sfx('go'); return; }   // 달리는 사람의 출발 소리는 dashClock 이 낸다
  if (b.kind === 'bak' || b.kind === 'dart') return;                                                      // 시작 소리는 bakClock 이 낸다
  if (b.phase === 'pick') { sfx('ding'); return; }
  if (b.phase === 'reveal' && b.last) {
    const me = d.my_seq, played = me != null && b.last.hands && b.last.hands[me] !== undefined;
    const n0 = b.last.bouts[0] || {};   // 혼자 하는 판 — 떨어지는 사람이 없으니 이겼는지·맞혔는지로 소리를 고른다
    if (played && (b.mode === 'cpu' || b.solo)) sfx(n0.draw ? 'tick' : (n0.won || n0.right) ? 'correct' : (b.kind === 'ox' ? 'wrong' : 'lose'));   // 로봇이 맞혔는지는 소리로 알리지 않는다
    else if (played) sfx(b.last.out.includes(me) ? (b.kind === 'ox' ? 'wrong' : 'lose') : 'correct');
    else sfx(b.last.out.length ? 'pop' : 'tick');
  }
}

/** 남은 시간 막대 — 서버가 준 남은 시간에서 그 뒤로 흐른 시간을 뺀다 */
function liveClock() {
  const d = S.liveData, bar = HAS_DOM && document.getElementById('lvBar');
  if (!d || !d.live || !bar) return;
  const left = Math.max(0, d.live.left_ms - (performance.now() - S.liveAt));
  bar.style.width = (d.live.total_ms ? Math.min(100, left / d.live.total_ms * 100) : 0) + '%';
  bar.parentNode.classList.toggle('hurry', d.live.phase === 'pick' && left < 3000);
  const n = document.getElementById('lvLeft');
  if (n) n.textContent = Math.ceil(left / 1000);
  // 초읽기 소리 — 시작 전 3·2·1, 내야 하는데 아직 안 냈을 때의 마지막 3초
  const sec = Math.ceil(left / 1000), key = d.live.phase + d.live.round + ':' + sec;
  if (key !== liveTickKey && d.live.kind !== 'dash' && d.live.kind !== 'bak' && d.live.kind !== 'dart') {
    liveTickKey = key;
    if (sec >= 1 && sec <= 3) {
      if (d.live.intro) sfx('beep');
      else if (d.live.phase === 'pick' && ((d.live.can_pick && !d.live.my_pick) || (d.live.can_host_pick && !d.live.my_host_pick))) sfx('hurry');
    }
  }
}
let liveTickKey = '';

async function livePick(pick, asHost) {
  const g = game(), d = g && liveOf(g);
  if (!d || !d.live || d.live.phase !== 'pick') return;
  // 누르자마자 고른 것으로 보여 준다(서버 답을 기다리는 동안 멈춘 것처럼 보이지 않게)
  if (asHost) d.live.my_host_pick = pick; else d.live.my_pick = pick;
  sfx('pick');
  renderGame();
  try { applyLive(g.id, await api('POST', 'live/pick', { id: g.id, round: d.live.round, pick, host: asHost })); }
  catch (e) { toast(e.message, true); livePoll(); }
}

/* ---------- 위쪽 띠 ---------- */

function liveBar(g) {
  const d = liveOf(g);
  if (g.kind === 'dash' && g.status === 'done') {
    const r = g.result && g.result.live, top = r && r.times ? r.times[g.result.order[0]] : null;
    return `<span class="turn">레이스가 끝났습니다. <span class="hint">난이도 ${DASH_LEVEL[r && r.level] || ''}${top != null ? ' · 1등 기록 ' + secText(top) : ''}</span></span>`;
  }
  if (g.kind === 'dart' && g.status === 'done') {
    const r = (g.result && g.result.live) || {};
    return `<span class="turn">풍선 다트가 끝났습니다. <span class="hint">거리 ${DART_DIST[r.dist] || ''}${r.took != null ? ' · ' + secText(r.took) : ''}</span></span>`;
  }
  if (g.kind === 'bak' && g.status === 'done') {
    const r = (g.result && g.result.live) || {};
    const who = r.solo ? (r.pass ? '도전 성공' : '도전 실패') : (bakTeam(r, (r.rank || [0])[0])[0] + ' 승리');
    return `<span class="turn">박 터트리기가 끝났습니다. <span class="hint">${who}${r.burst && r.took != null ? ' · ' + secText(r.took) + ' 만에 터트림' : ' · 시간 종료'}</span></span>`;
  }
  if (g.status === 'done') {
    const r = g.result && g.result.live;
    return `<span class="turn">게임이 끝났습니다.${r ? ` <span class="hint">${r.rounds}판 만에 결판${r.forced ? ' · 너무 길어져 남은 사람끼리는 추첨' : ''}</span>` : ''}</span>`;
  }
  if (g.status === 'ready') {
    const on = d ? d.online.filter(q => q >= 0).length : 0;
    const humans = g.players.filter(p => p.email).length;
    if (g.players.length === 1 && g.can_run) return '<span class="turn">혼자 하는 판입니다. <span class="hint">준비되면 시작하세요</span></span><span class="hspace"></span><button class="btn-new big" data-act="run">▶ 게임 시작</button>';
    return g.can_run
      ? `<span class="turn">참가자가 들어오면 시작하세요. <span class="hint">접속 ${on}/${humans}명</span></span><span class="hspace"></span><button class="btn-new big" data-act="run">▶ 게임 시작</button>`
      : `<span class="turn">${esc(g.creator)} 님이 시작하면 바로 진행됩니다. <span class="hint">접속 ${on}/${humans}명 · 이 화면을 열어 두세요</span></span>`;
  }
  const L = d && d.live;
  if (!L) return '<span class="turn">불러오는 중…</span>';
  if (L.kind === 'dash') {
    return `<span class="turn"><span class="badge st-live">LIVE</span> 장애물 레이스 <span class="hint">난이도 ${DASH_LEVEL[L.level]} · ${L.intro ? '곧 출발' : '완주 ' + L.runners.filter(r => r.t != null).length + '/' + L.runners.length + '명'}</span></span>`;
  }
  if (L.kind === 'dart') return `<span class="turn"><span class="badge st-live">LIVE</span> 풍선 다트 <span class="hint">거리 ${esc(L.dist_name)} · ${L.intro ? '곧 시작' : '터진 풍선 ' + L.pops.length + '/' + L.board.n + '개'}</span></span>`;
  if (L.kind === 'bak') {
    return `<span class="turn"><span class="badge st-live">LIVE</span> 박 터트리기 <span class="hint">난이도 ${DASH_LEVEL[L.level]} · ${L.intro ? '곧 시작' : L.vs_robot ? '로봇과 대결' : L.solo ? '혼자 도전' : L.teams.length + '팀 대결'}</span></span>`;
  }
  if (L.mode === 'cpu') return `<span class="turn"><span class="badge st-live">LIVE</span> 컴퓨터와 한판${L.round ? ' · ' + L.round + '번째 판' : ''} <span class="hint">${L.bouts[0].wins[0]} : ${L.bouts[0].wins[1]} · ${L.bouts[0].need}승이면 끝</span></span>`;
  if (L.solo && L.solo.robot) return `<span class="turn"><span class="badge st-live">LIVE</span> OX 퀴즈 · 로봇과 대결${L.round ? ' · ' + L.round + '번째 문제' + (L.round > L.solo.n ? ' (연장)' : '') : ''} <span class="hint">나 ${L.solo.right} : ${L.solo.robot.right} 로봇</span></span>`;
  if (L.solo) return `<span class="turn"><span class="badge st-live">LIVE</span> OX 퀴즈 도전${L.round ? ' · ' + L.round + '/' + L.solo.n + '번째 문제' : ''} <span class="hint">맞힌 문제 ${L.solo.right}개 · ${L.solo.need}개 이상이면 성공</span></span>`;
  let alive = 0;
  L.bouts.forEach(b => { alive += b.alive.length; });
  return `<span class="turn"><span class="badge st-live">LIVE</span> ${esc(L.stage)}${L.round ? ' · ' + L.round + '번째 판' : ''} <span class="hint">생존 ${alive}명 · 탈락 ${L.out.length}명</span></span>`;
}

/* ---------- 놀이판 ---------- */

function drawLive(g, m) {
  if (g.status === 'done') { drawRank(g, m); return; }
  const d = liveOf(g), L = d && d.live;
  if (!L) { drawLobby(g, d); return; }
  if (L.kind === 'dash') { drawDash(g, d); return; }
  if (L.kind === 'bak') { drawBak(g, d); return; }
  if (L.kind === 'dart') { drawDart(g, d); return; }
  const me = d.my_seq, last = L.last, reveal = L.phase === 'reveal' && !L.intro;
  const name = q => esc(g.players[q].name);

  // 사람 한 명 — 냈는지(내는 시간) 또는 무엇을 냈는지(공개), 살아 있는지
  const person = (q, b) => {
    const alive = b.alive.includes(q), outNow = reveal && last.out.includes(q);
    let mark = '';
    if (reveal && last.hands[q] !== undefined) mark = last.hands[q] ? HAND[last.hands[q]] : '💤';
    else if (L.phase === 'pick' && alive && !b.done) mark = L.picked.includes(q) || (q === me && L.my_pick) ? '✅' : '…';
    return `<span class="lv-p${alive ? '' : ' out'}${outNow ? ' justout' : ''}${reveal && alive && !b.done ? ' keep' : ''}${q === me ? ' me' : ''}${d.online.includes(q) || !g.players[q].email ? '' : ' off'}"
      title="${name(q)}${g.players[q].email ? '' : ' (화면 없음 — 서버가 대신 냅니다)'}"><b>${name(q)}</b><i>${mark}</i></span>`;
  };

  let html = `<div class="lv"><div class="lv-clock${L.phase === 'pick' ? ' pick' : ''}"><i id="lvBar"></i></div>`;

  if (L.intro) {
    html += `<div class="lv-msg"><b>곧 시작합니다</b><span id="lvLeft" class="lv-num"></span><p>${esc(liveDesc(g))}</p></div>`;
  } else {
    // OX 문제
    if (L.question) {
      html += `<div class="lv-q"><span>Q${L.question.no}</span><b>${esc(L.question.text)}</b>${reveal
        ? `<p class="lv-ans ${last.answer}">정답은 <em>${HAND[last.answer]}</em> ${esc(last.note || '')}</p>` : ''}</div>`;
    }
    // 컴퓨터의 손(혼자 하는 판)
    if (L.mode === 'cpu') {
      html += `<div class="lv-host"><span>컴퓨터</span><b>${reveal ? HAND[last.host] : '🤖'}</b><i>${reveal ? HAND_NAME[last.host] : '무엇을 낼까…'}</i></div>`;
    }
    // 주최자의 손
    if (L.mode === 'host') {
      html += `<div class="lv-host"><span>주최자 ${esc(g.creator)}</span><b>${reveal ? HAND[last.host] : (L.host_picked || L.my_host_pick ? '✅' : '🤔')}</b>
        <i>${reveal ? HAND_NAME[last.host] : (L.host_picked || L.my_host_pick ? '냈습니다' : '고르는 중')}</i></div>`;
    }
    // 한 줄 결과
    if (reveal) {
      const draws = last.bouts.filter(b => b && b.draw).length, played = last.bouts.filter(b => b).length;
      let line;
      const n0 = last.bouts[0] || {};
      if (L.mode === 'cpu') line = n0.draw ? '비겼습니다 — 다시!' : n0.won ? '이겼습니다! 👍' : '졌습니다…';
      else if (L.solo) line = (n0.right ? '정답입니다! ⭕' : '틀렸습니다 ❌') + (L.solo.robot ? ` · 🤖 로봇은 ${n0.robot ? '맞혔습니다' : '틀렸습니다'}` : '');
      else if (last.out.length) line = `${last.out.map(name).join(', ')} 탈락`;
      else if (L.kind === 'ox') line = '아무도 못 맞혔습니다 — 무효, 다음 문제!';
      else if (L.mode === 'host') line = '아무도 주최자를 못 이겼습니다 — 다시!';
      else if (draws === played) line = '비겼습니다 — 다시!';
      else line = '이번 판은 탈락 없음';
      html += `<div class="lv-line${last.out.length ? ' hit' : ''}">${line}</div>`;
    }
    // 내가 낼 것
    if (L.phase === 'pick') {
      const btns = (keys, cur, host) => `<div class="lv-hands${keys.length === 2 ? ' two' : ''}">${keys.map(k =>
        `<button type="button" class="lv-hand h-${k}${cur === k ? ' on' : ''}" data-hand="${k}"${host ? ' data-host="1"' : ''} aria-pressed="${cur === k}"><span>${HAND[k]}</span><i>${HAND_NAME[k]}</i></button>`).join('')}</div>`;
      if (L.can_host_pick) html += `<div class="lv-my"><h5>주최자의 손을 고르세요 <span id="lvLeft" class="lv-sec"></span></h5>${btns(['s', 'r', 'p'], L.my_host_pick, true)}</div>`;
      else if (L.can_pick) html += `<div class="lv-my"><h5>${L.my_pick ? '냈습니다 — 시간 안에는 바꿀 수 있습니다' : (L.kind === 'ox' ? '맞으면 O, 틀리면 X' : '무엇을 낼까요?')} <span id="lvLeft" class="lv-sec"></span></h5>
        ${L.kind === 'ox' ? btns(['o', 'x'], L.my_pick) : btns(['s', 'r', 'p'], L.my_pick)}</div>`;
      else html += `<div class="lv-my watch"><h5>${me != null && L.out.includes(me) ? '탈락했습니다 — 끝까지 구경하세요' : me != null ? '이번 단계는 통과했습니다 — 다른 대결을 기다리는 중' : '구경 중'} <span id="lvLeft" class="lv-sec"></span></h5></div>`;
    }
  }

  // 대결들
  html += `<div class="lv-bouts${L.bouts.length > 1 ? ' many' : ''}">${L.bouts.map(b => {
    if (b.type === 'duel' && b.members.length === 2) {
      const [a, c] = b.members;
      return `<div class="lv-bout duel${b.done ? ' done' : ''}">${person(a, b)}<span class="lv-score">${b.wins[a]} : ${b.wins[c]}<small>${b.need}승</small></span>${person(c, b)}</div>`;
    }
    if (b.type === 'cpu') {
      return `<div class="lv-bout duel${b.done ? ' done' : ''}">${person(b.members[0], b)}<span class="lv-score">${b.wins[0]} : ${b.wins[1]}<small>${b.need}승</small></span><span class="lv-p"><b>컴퓨터</b><i>${reveal ? HAND[last.host] : '🤖'}</i></span></div>`;
    }
    if (L.solo && L.solo.robot) {
      return `<div class="lv-bout duel">${person(b.members[0], b)}<span class="lv-score">${L.solo.right} : ${L.solo.robot.right}<small>${L.round > L.solo.n ? '연장' : L.solo.n + '문제'}</small></span><span class="lv-p"><b>로봇</b><i>${reveal && last.bouts[0] ? (last.bouts[0].robot ? '⭕' : '❌') : '🤖'}</i></span></div>`;
    }
    if (L.solo) {
      return `<div class="lv-bout"><h5>맞힌 문제 ${L.solo.right}/${L.solo.n} — ${L.solo.need}문제 이상이면 성공</h5><div class="lv-ps">${b.members.map(q => person(q, b)).join('')}</div></div>`;
    }
    return `<div class="lv-bout${b.done ? ' done' : ''}">${b.label ? `<h5>${esc(b.label)}${b.done && b.alive.length === 1 ? ' — ' + name(b.alive[0]) + ' 통과' : ''}</h5>` : ''}
      <div class="lv-ps">${b.members.map(q => person(q, b)).join('')}</div></div>`;
  }).join('')}</div>`;
  $('stage').innerHTML = html + '</div>';
  liveClock();
}

/** 시작 전 — 누가 들어와 있는지 */
function drawLobby(g, d) {
  const on = d ? d.online : [];
  $('stage').innerHTML = `<div class="lv lobby">
    <div class="lv-msg"><b>${g.kind === 'dart' ? '🎯 풍선 다트 🎈' : g.kind === 'bak' ? '🎊 박 터트리기 🎊' : g.kind === 'dash' ? '🏎️ 장애물 레이스 🏁' : g.kind === 'ox' ? '⭕ OX 퀴즈 ❌' : '✌️ 가위바위보 ✊'}</b><p>${esc(liveDesc(g))}</p></div>
    <div class="lv-ps">${g.players.map((p, q) => `<span class="lv-p${p.email && !on.includes(q) ? ' off' : ''}${d && d.my_seq === q ? ' me' : ''}"><b>${esc(p.name)}</b><i>${!p.email ? '🤖' : on.includes(q) ? '🟢' : '⚪'}</i></span>`).join('')}</div>
    <p class="lv-foot">🟢 접속 중 · ⚪ 아직 안 들어옴 · 🤖 화면이 없는 참가자(서버가 대신 ${g.kind === 'dash' ? '달립니다' : g.kind === 'bak' ? '던집니다' : g.kind === 'dart' ? '터트립니다' : '냅니다'})${g.opts.mode === 'host' ? ` · 주최자 ${on.includes(-1) ? '🟢' : '⚪'}` : ''}</p>
  </div>`;
}

/** 끝난 뒤 — 순위 */
function drawRank(g, m) {
  if (g.kind === 'bak') { drawBakRank(g, m); return; }
  if (g.kind === 'dart') { drawDartDone(g, m); return; }
  const R = (g.result && g.result.live) || {};
  const order = (g.result && g.result.order) || g.players.map((_, q) => q);
  // 장애물 레이스는 기록(못 들어왔으면 어디까지 갔는지)을 같이 보여 준다
  const dm = g.kind === 'dash' && g.result && g.result.live && g.result.live.times ? g.result.live : null;
  const rec = q => (!dm ? '' : dm.times[q] != null ? secText(dm.times[q]) : `미완주 ${Math.round(dm.dists[q] / dm.len * 100)}%`);
  const row = (q, r) => {
    const slot = m.slots[m.assign[q]];
    return `<li class="${slot.blank ? 'blank' : 'hit'}${g.my_seq === q ? ' me' : ''}"><i>${medal(r)}</i><b>${esc(g.players[q].name)}${dm ? ` <small>${rec(q)}</small>` : ''}</b><span>${esc(slotText(g, slot))}${extraAmount(g, slot) ? ' · ' + extraAmount(g, slot) : ''}</span></li>`;
  };
  const top = order[0], topSlot = m.slots[m.assign[top]];
  // 혼자 하는 판 — 순위 대신 도전에 성공했는지
  const how = !R.solo ? '' : dm ? rec(top) + (dm.robot_t != null ? ' · 로봇 ' + secText(dm.robot_t) : '') : g.kind === 'ox' ? (R.robot_right != null ? `나 ${R.right} : ${R.robot_right} 로봇` : `${R.right}문제 맞힘`) : R.score ? `컴퓨터와 ${R.score[0]} : ${R.score[1]}` : '';
  const title = R.solo ? (R.pass ? '도전 성공' : '도전 실패') + (how ? ' · ' + how : '') : dm ? '레이스 우승 · ' + rec(top) : g.kind === 'ox' ? '퀴즈왕' : '최후의 1인';
  $('stage').innerHTML = `<div class="lv rank">
    <div class="rank-top"><span>${R.solo ? (R.pass ? '🎉' : '😭') : '👑'}</span><b>${esc(g.players[top].name)}</b><i>${title} · ${esc(slotText(g, topSlot))}</i></div>
    <ol class="rank-list">${order.map(row).join('')}</ol></div>`;
}

/** 판 만들기 — 혼자 하는 판의 '로봇과 대결' 고르기. 겨룰 수 있는 놀이(OX·레이스·풍선 다트)의 놀이 방식 칸에 넣는다. */
function robotOpt(o, solo, note) {
  if (!solo) return '';
  return `<div class="field"><label>혼자 어떻게 할까요</label><div class="seg"><button type="button" data-opt="robot" data-v="0" class="${o.robot ? '' : 'on'}">혼자 도전</button><button type="button" data-opt="robot" data-v="1" class="${o.robot ? 'on' : ''}">🤖 로봇과 대결</button></div></div>
    ${o.robot ? `<div class="field"><label>로봇의 솜씨</label><div class="seg">${Object.keys(ROBOT_LV).map(k => `<button type="button" data-opt="robot_lv" data-v="${k}" class="${o.robot_lv === k ? 'on' : ''}">${ROBOT_LV[k]}</button>`).join('')}</div></div>` : ''}
    <p class="note">혼자 하는 판 — ${note}.</p>`;
}

/* ---------- 판 만들기의 놀이 방식 칸 ---------- */

function renderLiveOpts() {
  const f = S.form, box = $('fLive'), o = f.opts;
  const live = f.kind === 'rps' || f.kind === 'ox' || f.kind === 'dash' || f.kind === 'bak' || f.kind === 'balloon' || f.kind === 'dart' || f.kind === 'wheel';
  box.hidden = !live;
  if (!live) return;
  if (f.kind === 'wheel') {
    const rm = o.remove !== 0, nm = o.face === 'name';
    const catchOpt = `<div class="field"><label>바늘이 못에 걸리는 정도</label><div class="seg">${WHEEL_CATCH.map((t, v) => `<button type="button" data-opt="catch" data-v="${v}" class="${(o.catch == null ? 2 : o.catch) === v ? 'on' : ''}">${t}</button>`).join('')}</div></div>
      <p class="note">${['못에 걸리지 않고 스르르 멈춥니다.', '가끔 못에 한 번 걸렸다가 넘어가거나 물러납니다.', '느려질수록 못마다 멈칫하고, 자주 못에 걸려 한두 번 밀고 당기다 멈춥니다.', '거의 매번 못에 걸려 여러 번 밀고 당깁니다 — 넘어갈지 말지 끝까지 모릅니다.'][o.catch == null ? 2 : o.catch]} 연출일 뿐 결과는 달라지지 않습니다.</p>`;
    const face = `<h4>돌림판에 적는 것</h4>
      <div class="modes">
        <button type="button" data-opt="face" data-v="prize" class="${nm ? '' : 'on'}"><b>상품·등수</b><i>판에 상품(등수)이 적혀 있고, 사람이 차례로 돌려 자기 것을 뽑습니다.</i></button>
        <button type="button" data-opt="face" data-v="name" class="${nm ? 'on' : ''}"><b>사람 이름</b><i>판에 참가자 이름이 적혀 있고, 상품(등수)마다 한 번씩 돌려 받을 사람을 뽑습니다.</i></button>
      </div>`;
    if (nm) {
      box.innerHTML = `${face}
        <h4>뽑는 순서</h4>
        <div class="modes">
          <button type="button" data-opt="from_last" data-v="0" class="${o.from_last ? '' : 'on'}"><b>적은 순서대로</b><i>아래 상품의 첫 줄부터 뽑습니다 (1등 → 2등 → 3등).</i></button>
          <button type="button" data-opt="from_last" data-v="1" class="${o.from_last ? 'on' : ''}"><b>마지막 것부터</b><i>맨 아래 줄부터 거꾸로 뽑습니다 (3등 → 2등 → 1등). 1등이 맨 나중이라 끝까지 긴장됩니다.</i></button>
        </div>
        <p class="note">뽑힌 사람은 다음에 돌릴 때 판에서 빠집니다 — 한 사람은 한 번만 뽑힙니다. 뽑을 것은 참가자 수보다 많을 수 없고, 끝까지 안 뽑힌 사람은 ${f.purpose === 'pay' ? '통과' : '꽝'}입니다(갯수는 저절로 정해집니다).</p>
        ${catchOpt}
        <p class="muted">아래 <b>상품</b>에 등수(1등·2등·3등)나 상품 이름을 한 줄씩 적으면 그 갯수만큼 돌립니다. 돌릴 때는 단추를 여러 번 누르거나 꾹 눌러 세기를 모읍니다.</p>`;
      return;
    }
    box.innerHTML = `${face}<h4>돌리는 방식</h4>
      <div class="modes">
        <button type="button" data-opt="remove" data-v="1" class="${rm ? 'on' : ''}"><b>뽑힌 칸은 빼고 돌리기</b><i>누가 뽑은 칸은 다음 사람이 돌릴 때 판에서 빠집니다. 칸이 점점 줄어들고, 같은 것이 두 번 나오지 않습니다.</i></button>
        <button type="button" data-opt="remove" data-v="0" class="${rm ? '' : 'on'}"><b>뽑힌 칸 그대로 두기</b><i>판이 줄지 않습니다. 돌릴 때마다 모든 칸 가운데 하나라, 같은 것이 여러 번 나올 수 있습니다.</i></button>
      </div>
      <p class="note">${rm ? '칸(상품+꽝)은 참가자 수만큼은 있어야 합니다. 더 많아도 됩니다 — 남는 칸은 끝까지 안 뽑힙니다.' : '칸 수는 참가자 수와 상관없습니다. 1등·2등·3등·꽝처럼 몇 칸만 두어도 모두가 돌릴 수 있습니다(같은 상품이 여러 명에게 갈 수 있으니 전체금액은 넘을 수 있습니다).'}</p>
      ${catchOpt}
      <p class="muted">아래 <b>상품</b>에 등수(1등·2등·3등)나 상품 이름을 한 줄씩 적고, 꽝 갯수를 정하면 그것이 돌림판의 칸이 됩니다. 돌릴 때는 단추를 여러 번 누르거나 꾹 눌러 세기를 모읍니다(3바퀴쯤에서 100바퀴까지).</p>`;
    return;
  }
  const solo = f.players.length === 1;
  const soloTip = solo ? `<p class="note">혼자 하는 판 — ${soloNote(f.kind)}.</p>` : '';
  if (f.kind === 'balloon' || f.kind === 'dart') {
    const dart = f.kind === 'dart';
    const tip = { near: '2m — 풍선이 크고, 힘이 조금 어긋나도 맞습니다. 떼면 꽂힐 자리도 미리 짚어 줍니다', mid: '4m — 풍선이 조금 작고, 힘이 어긋나면 꽤 빗나갑니다. 손도 조금 떨립니다', far: '7m — 풍선이 작고 힘 막대가 빨리 오르내립니다. 조금만 어긋나도 위아래로 크게 벗어납니다' };
    const maxDarts = S.limits.max_darts || 99, preset = [3, 5, 10, 0].includes(o.darts);   // 다트 수 — 고르거나 직접 적는다
    if (!(o.darts >= 0 && o.darts <= maxDarts)) o.darts = 5;
    if (![30, 60, 90, 120].includes(o.time)) o.time = 60;
    if (!DART_DIST[o.dist]) o.dist = 'mid';
    box.innerHTML = `<h4>터뜨리는 방식</h4>
      <div class="modes">
        <button type="button" data-kindset="balloon" class="${dart ? '' : 'on'}"><b>눌러서 터뜨리기</b><i>추첨은 서버가 미리 해 두고, 한 사람씩 풍선을 눌러 열어 봅니다.</i></button>
        <button type="button" data-kindset="dart" class="${dart ? 'on' : ''}"><b>🎯 다트 던지기 <em class="rt">실시간</em></b><i>각자 화면에서 다트를 던져, 먼저 터트린 사람이 그 풍선에 든 것을 받습니다.</i></button>
      </div>
      ${dart ? `<div class="field"><label for="fBalloons">풍선 갯수 <span class="muted">— 참가자보다 많게 걸 수 있습니다(${S.limits.max_balloons || 36}개까지). 비우면 참가자 수만큼</span></label><input type="text" id="fBalloons" class="num" inputmode="numeric" placeholder="참가자 수만큼" value="${o.balloons || ''}" style="max-width:140px"></div>
        <div class="field"><label>던지는 거리</label><div class="seg">${Object.keys(DART_DIST).map(k => `<button type="button" data-opt="dist" data-v="${k}" class="${o.dist === k ? 'on' : ''}">${DART_DIST[k]}</button>`).join('')}</div></div>
        <p class="note">${tip[o.dist]}</p>
        <div class="field"><label for="fDarts">한 사람이 던질 다트 수</label>
          <div class="dartnum"><div class="seg" id="fDartSeg">${[3, 5, 10, 0].map(v => `<button type="button" data-opt="darts" data-v="${v}" class="${o.darts === v ? 'on' : ''}">${v ? v + '개' : '무제한'}</button>`).join('')}</div>
          <input type="text" id="fDarts" class="num" inputmode="numeric" maxlength="2" placeholder="직접 입력" value="${preset ? '' : o.darts}" aria-label="다트 수 직접 입력 (1~${maxDarts})"><span class="muted">개 (1~${maxDarts})</span></div></div>
        <div class="field"><label>제한 시간</label><div class="seg">${[30, 60, 90, 120].map(v => `<button type="button" data-opt="time" data-v="${v}" class="${o.time === v ? 'on' : ''}">${v}초</button>`).join('')}</div></div>
        ${robotOpt(o, solo, o.robot ? '로봇이 남은 풍선을 하나씩 가져갑니다. 로봇이 가져가기 전에 많이 터트리세요' : soloNote('dart'))}
        <p class="muted">풍선은 벽 여기저기에 걸리고 풍선마다 상품(또는 꽝)이 하나씩 걸립니다. 무엇이 걸렸는지는 터질 때까지 안 보입니다 — 풍선에는 번호만 적혀 있습니다. 제한 시간 안에 정해진 수의 다트를 던지고, 터트린 풍선에 걸린 것은 모두 그 사람이 받습니다 — 같은 풍선은 먼저 터트린 사람 것이고, 하나도 못 맞히면 꽝입니다.<br><b>걸 것 정하기</b> — ① 위에 풍선 갯수를 적고 ② 아래 <b>금액 · 꽝</b>에 전체금액과 꽝 갯수를 적은 뒤 ③ <b>무작위로 나누기</b>나 <b>똑같이 나누기</b>를 누르면, 풍선 갯수에서 꽝을 뺀 만큼으로 금액이 나뉘어 <b>상품</b> 목록에 채워집니다. ④ 채워진 줄은 이름·금액·갯수를 그대로 고칠 수 있습니다(직접 한 줄씩 적어도 됩니다).</p>` : ''}`;
    return;
  }
  if (f.kind === 'bak') {
    const tip = { easy: '바람이 없고, 세기를 모으는 동안 날아갈 길을 끝까지 보여 줍니다. 세기가 천천히 차서 떼는 때를 맞추기 쉽습니다', normal: '바람이 불고 길은 반쯤만 보입니다. 세기가 더 빨리 차고 손도 더 많이 틀어집니다', hard: '바람이 세고 길은 처음만 보입니다. 세기가 빨리 오르내리고 박이 단단합니다' };
    if (!DASH_LEVEL[o.level]) o.level = 'easy';
    if (![2, 3, 4].includes(o.teams)) o.teams = 2;
    box.innerHTML = `<h4>놀이 방식</h4>
      <div class="field"><label>난이도</label><div class="seg">${Object.keys(DASH_LEVEL).map(k => `<button type="button" data-opt="level" data-v="${k}" class="${o.level === k ? 'on' : ''}">${DASH_LEVEL[k]}</button>`).join('')}</div></div>
      <p class="note">${tip[o.level]}</p>
      <div class="field"><label>누구와 겨룰까요</label><div class="seg"><button type="button" data-opt="robot" data-v="0" class="${o.robot ? '' : 'on'}">${solo ? '혼자 기록 도전' : '팀끼리'}</button><button type="button" data-opt="robot" data-v="1" class="${o.robot ? 'on' : ''}">🤖 로봇과 대결</button></div></div>
      ${o.robot ? `<div class="field"><label>로봇의 솜씨</label><div class="seg">${Object.keys(ROBOT_LV).map(k => `<button type="button" data-opt="robot_lv" data-v="${k}" class="${o.robot_lv === k ? 'on' : ''}">${ROBOT_LV[k]}</button>`).join('')}</div></div>
        <p class="note">참가자는 모두 한 팀이 되고, 같은 수의 로봇이 맞은편 박을 던집니다. 로봇은 상품을 받지 않습니다 — 사람이 모자라 팀을 못 나누거나 시험 삼아 해 볼 때 쓰세요.</p>` : ''}
      ${solo || o.robot ? '' : `<div class="field"><label>몇 팀으로 나눌까요</label><div class="seg">${[2, 3, 4].map(v => `<button type="button" data-opt="teams" data-v="${v}" class="${o.teams === v ? 'on' : ''}">${v}팀</button>`).join('')}</div></div>`}
      <div class="field"><label for="fBanner">박이 터지면 펼쳐질 현수막 글귀</label><input type="text" id="fBanner" maxlength="16" placeholder="비우면 아무 글귀나 (예: 오늘 회식은 팀장님이)" value="${esc(o.banner || '')}"></div>
      ${soloTip}
      <p class="muted">팀은 시작할 때 무작위로 나뉩니다. 각자 화면에서 콩주머니를 던집니다 — 누르고 있는 동안 세기가 차오르고 떼는 순간 날아가며, 던질 때마다 손이 조금 틀어져 다시 겨눠야 합니다. 오래 모아 세게, 박 한가운데를 맞힐수록 많이 깎이지만 그만큼 덜 던지게 됩니다. 상대 팀 박이 얼마나 금 갔는지도 화면 구석에 같이 보입니다. 박은 한 번에 터지지 않고 맞을 때마다 이음매가 약해지다가 벌어지며, 그때 현수막과 색종이가 쏟아집니다. 이긴 팀에서 많이 깎은 사람부터 좋은 상품이 돌아갑니다.</p>`;
    return;
  }
  if (f.kind === 'dash') {
    const tip = { easy: '느긋한 속도, 장애물이 띄엄띄엄 — 처음 하는 사람도 쉽게 들어옵니다', normal: '조금 빠르고 가끔 두 칸이 막힙니다', hard: '빠르고 촘촘합니다 — 손이 바빠집니다' };
    if (!DASH_LEVEL[o.level]) o.level = 'easy';
    box.innerHTML = `<h4>놀이 방식</h4>
      <div class="field"><label>난이도</label><div class="seg">${Object.keys(DASH_LEVEL).map(k => `<button type="button" data-opt="level" data-v="${k}" class="${o.level === k ? 'on' : ''}">${DASH_LEVEL[k]}</button>`).join('')}</div></div>
      <p class="note">${tip[o.level]}</p>
      ${robotOpt(o, solo, o.robot ? '로봇 차가 같이 달립니다. 로봇보다 먼저 들어오면 가장 좋은 것, 아니면 가장 나쁜 것을 받습니다' : soloNote('dash'))}
      <p class="muted">← → 방향키(휴대폰은 화면 좌우 누르기)로 칸만 옮기면 됩니다. 장애물·부스터 자리와 고속·진흙·장애물 밭 구간은 판마다 새로 만들어지고, 모두 같은 코스를 한 번 달립니다(40초 안팎). 부딪혀도 멈추지 않고 잠깐 느려질 뿐이라 누구나 끝까지 들어옵니다. 먼저 들어온 순서대로 좋은 상품부터 돌아갑니다.</p>`;
    return;
  }
  const secs = f.kind === 'ox' ? [8, 12, 20] : [5, 8, 12];
  if (!secs.includes(o.pick_sec)) o.pick_sec = secs[1];
  const seg = (key, vals, label) => `<div class="seg">${vals.map(v => `<button type="button" data-opt="${key}" data-v="${v}" class="${o[key] === v ? 'on' : ''}">${label(v)}</button>`).join('')}</div>`;
  let html = '<h4>놀이 방식</h4>';
  if (f.kind === 'rps' && solo && o.mode !== 'host') {
    html += `<p class="note">혼자 하는 판 — 컴퓨터와 붙습니다. ${soloNote('rps')}.</p>
      <div class="field"><label>몇 판으로 승부를 가를까요</label>${seg('best_of', [1, 3, 5], v => (v === 1 ? '단판' : `${v}판 ${Math.floor(v / 2) + 1}선승`))}</div>`;
  } else if (f.kind === 'rps') {
    html += `<div class="modes">${Object.keys(RPS_MODES).map(k => `<button type="button" data-opt="mode" data-v="${k}" class="${o.mode === k ? 'on' : ''}"><b>${RPS_MODES[k][0]}</b><i>${RPS_MODES[k][1]}</i></button>`).join('')}</div>`;
    if (o.mode === 'duel') html += `<div class="field"><label>몇 판으로 승부를 가를까요</label>${seg('best_of', [1, 3, 5], v => (v === 1 ? '단판' : `${v}판 ${Math.floor(v / 2) + 1}선승`))}</div>`;
    if (o.mode === 'group') html += `<div class="field"><label for="fGroup">한 조에 몇 명</label><select id="fGroup">${[2, 3, 4, 5, 6, 7, 8].map(v => `<option value="${v}"${o.group_size === v ? ' selected' : ''}>${v}명</option>`).join('')}</select></div>`;
    if (o.mode === 'host') html += '<p class="note">주최자(판을 만든 사람)는 손을 내는 쪽이라 참가자에 넣지 않습니다.</p>';
  } else {
    html += solo ? robotOpt(o, solo, o.robot ? '로봇도 같은 문제 5개를 풉니다. 로봇보다 많이 맞히면 가장 좋은 것, 아니면 가장 나쁜 것을 받습니다(같으면 한 문제씩 더 풉니다)' : '상식 OX 문제 5개를 풉니다. ' + soloNote('ox'))
      : '<p class="note">상식 OX 문제가 무작위로 나옵니다. 틀리거나 시간 안에 답하지 않으면 탈락하고, 한 명이 남을 때까지 이어집니다.</p>';
  }
  html += `<div class="field"><label>${f.kind === 'ox' ? '문제마다 답하는 시간' : '한 판에 내는 시간'}</label>${seg('pick_sec', secs, v => v + '초')}</div>
    <p class="muted">각자 자기 화면에서 직접 냅니다. 시작하면 참가자에게 알림이 갑니다. 순위대로 좋은 상품부터 돌아갑니다.</p>`;
  box.innerHTML = html;
}

/* ================= 장애물 레이스 =================
 * 달리기 자체는 static/dash.js 가 한다(계산·그리기). 여기는 서버와 잇는 쪽이다 —
 * 코스를 받아 판을 차리고, 초읽기가 끝나면 출발시키고, 0.5초마다 어디까지 갔는지 알리고(livePoll), 다른 사람의 진행을 그린다.
 * 화면은 둘로 나뉜다 — 왼쪽은 길(참가자는 자기가 달리는 화면에 가까운 상대 차가 같이 보이고, 구경하는 사람은 모두가 한 길을
 * 달리는 중계), 오른쪽은 코스 전체를 한눈에 보는 순위판(구간이 어디인지, 누가 어디쯤인지).
 * 놀이판을 매초 통째로 다시 그리면 달리던 화면이 끊기므로, 한 번 차린 판(.drace)은 두고 안쪽만 고친다.
 */

const DASH_LEVEL = { easy: '쉬움', normal: '보통', hard: '어려움' };
const DASH_ZONE = { fast: '💨 고속 구간', mud: '🟤 진흙 구간', dense: '⚠️ 장애물 밭' };
const ENGINE = (typeof window !== 'undefined' && window.BV_DASH) || null;
const D = { id: null, course: null, eng: null, play: false, finishMs: null, sent: false, sec: null };

function secText(ms) { return (ms / 1000).toFixed(2) + '초'; }

function dashReset() {
  if (D.eng) D.eng.destroy();
  D.id = null; D.course = null; D.eng = null; D.play = false; D.finishMs = null; D.sent = false; D.sec = null; D.scrolled = false;
}

function drawDash(g, d) {
  const me = d.my_seq, playing = me != null;
  if (D.id !== g.id) { dashReset(); D.id = g.id; }
  const old = $('stage').querySelector('.drace');
  if (!old || old.dataset.id !== g.id || old.dataset.play !== String(playing)) {
    if (D.eng) { D.eng.destroy(); D.eng = null; }
    D.play = playing;
    $('stage').innerHTML = `<div class="drace${playing ? '' : ' watch'}" data-id="${esc(g.id)}" data-play="${playing}">
      <div class="dash-play">
        ${playing ? '<p class="rot-hint">휴대폰을 세로로 세우면 길이 한 화면에 들어옵니다</p><div class="dash-hud"><span id="dashTime">0.00초</span><span id="dashZone"></span><span id="dashPct">0%</span></div>'
                  : '<div class="dash-hud cast"><span>📡 선두 중계</span><span id="dashLead"></span></div>'}
        <div class="dash-cv"><canvas id="dashCv" aria-label="${playing ? '장애물 레이스 — 방향키 좌우로 칸을 옮깁니다' : '장애물 레이스 중계'}"></canvas><div class="dash-over" id="dashOver"></div></div>
        ${playing ? '<div class="dash-keys"><button type="button" data-dash="l" aria-label="왼쪽으로">◀</button><span>← → 방향키 · 화면 좌우를 눌러도 됩니다</span><button type="button" data-dash="r" aria-label="오른쪽으로">▶</button></div>'
                  : '<p class="dash-cap">모든 차가 한 길을 달립니다. 선두를 따라가며, 차이가 벌어지면 멀리서 봅니다.</p>'}
      </div>
      <div class="dash-side">
        <div class="lv-clock"><i id="lvBar"></i></div>
        <div class="dash-msg" id="dashMsg"></div>
        <div class="dash-map" id="dashMap"></div>
        <div class="race mini" id="dashBoard">${g.players.map((p, q) => `<div class="lane${q === me ? ' me' : ''}" data-p="${q}">
          <span class="rn" title="${esc(p.name)}"><i>${q + 1}</i>${esc(p.name)}</span>
          <div class="track"><span class="runner" style="left:0">${p.email ? RUNNERS[q % RUNNERS.length] : '🤖'}</span></div>
          <span class="rres"></span></div>`).join('')}${d.live.robot ? `<div class="lane robot" data-p="r"><span class="rn" title="로봇"><i>R</i>로봇 · ${esc(d.live.robot.lv)}</span>
          <div class="track"><span class="runner" style="left:0">🤖</span></div><span class="rres"></span></div>` : ''}</div>
      </div></div>`;
  }
  dashEnsure(g, d);
  dashSync(g, d);
  liveClock();
}

/** 코스를 받았으면 길을 차린다 — 참가자는 달릴 화면, 구경하는 사람은 중계. 이미 들어온 뒤에 다시 연 것이면 기록만 보여 준다. */
function dashEnsure(g, d) {
  const L = d.live;
  if (D.id !== g.id) return;
  if (L.course && !D.course) D.course = L.course;
  if (L.my_time != null) { D.sent = true; if (D.finishMs == null) D.finishMs = L.my_time; }
  if (!D.course || D.eng || !ENGINE || !$('dashCv')) return;
  // 코스 전체 지도 — 순위판의 트랙과 같은 너비로, 구간이 어디에 있는지
  $('dashMap').innerHTML = `<span>코스</span><div class="dash-zones">${D.course.zones.map(z =>
    `<i class="z-${z[2]}" style="left:${(z[0] / D.course.len * 100).toFixed(1)}%;width:${((z[1] - z[0]) / D.course.len * 100).toFixed(1)}%" title="${DASH_ZONE[z[2]]}">${DASH_ZONE[z[2]].split(' ')[0]}</i>`).join('')}</div><span>🏁</span>`;
  D.eng = D.play
    ? ENGINE.create($('dashCv'), D.course, { color: `hsl(${hue(d.my_seq)} 75% 50%)`, on: dashEvent, onFrame: dashHud })
    : ENGINE.create($('dashCv'), D.course, { watch: true });
  if (D.play && D.finishMs != null) dashOver('done', `<b>완주!</b><em>${secText(D.finishMs)}</em><span>다른 사람이 들어오기를 기다립니다</span>`);
}

function dashOver(cls, html) {
  const o = $('dashOver');
  if (!o) return;
  o.className = 'dash-over' + (cls ? ' show ' + cls : '');
  o.innerHTML = html || '';
}

/** 순위판 — 다른 사람이 어디까지 갔는지. 줄 순서는 바꾸지 않는다(보던 이름이 튀지 않게), 등수만 적는다. */
function dashSync(g, d) {
  const L = d.live, board = $('dashBoard');
  if (!board || !L) return;
  const me = d.my_seq, len = L.len;
  const dist = q => (q === me && D.eng ? Math.max(L.runners[q].d, D.eng.state.pos) : L.runners[q].d);
  const time = q => (q === me && D.finishMs != null && L.runners[q].t == null ? D.finishMs : L.runners[q].t);
  const idx = L.runners.map((_, q) => q).sort((a, b) => (time(a) == null) - (time(b) == null) || (time(a) || 0) - (time(b) || 0) || dist(b) - dist(a));
  const rank = {};
  idx.forEach((q, r) => { rank[q] = r; });
  L.runners.forEach((r, q) => {
    const lane = board.querySelector(`.lane[data-p="${q}"]`);
    if (!lane) return;
    const f = Math.min(1, dist(q) / len), t = time(q);
    lane.querySelector('.runner').style.left = `calc((100% - 26px) * ${f.toFixed(3)})`;
    lane.classList.toggle('fin', t != null);
    lane.classList.toggle('off', L.phase === 'pick' && t == null && !r.on && q !== me);
    const res = lane.querySelector('.rres');
    const txt = t != null ? `${medal(rank[q])} ${secText(t)}` : L.phase !== 'pick' ? '' : (r.on || q === me) ? `${rank[q] + 1}위 · ${Math.round(f * 100)}%` : '아직';
    if (res.textContent !== txt) res.textContent = txt;
    res.className = 'rres' + (t != null ? ' hit' : '');
  });
  const rivals = L.runners.map((r, q) => (q === me ? null
    : { id: q, name: g.players[q].name, color: `hsl(${hue(q)} 75% 52%)`, d: r.d, lane: r.lane, done: r.t != null, on: r.on })).filter(Boolean);
  if (L.robot) {   // 로봇 차 — 같은 길에 같이 그리고, 순위판에도 한 줄
    rivals.push({ id: 'robot', name: '로봇', color: '#9aa3b5', d: L.robot.d, lane: L.robot.lane, done: L.robot.t != null, on: L.phase === 'pick' });
    const lane = board.querySelector('.lane[data-p="r"]');
    if (lane) {
      const f = Math.min(1, L.robot.d / len);
      lane.querySelector('.runner').style.left = `calc((100% - 26px) * ${f.toFixed(3)})`;
      lane.classList.toggle('fin', L.robot.t != null);
      const res = lane.querySelector('.rres'), txt = L.robot.t != null ? secText(L.robot.t) : L.phase !== 'pick' ? '' : Math.round(f * 100) + '%';
      if (res.textContent !== txt) res.textContent = txt;
    }
  }
  if (D.eng) D.eng.setRivals(rivals);
  const lead = $('dashLead');
  if (lead) {
    const run = idx.filter(q => time(q) == null && (L.runners[q].on));
    lead.textContent = L.phase !== 'pick' ? '' : run.length ? `선두 ${g.players[run[0]].name} · ${Math.round(dist(run[0]) / len * 100)}%` : '모두 들어왔습니다';
  }
  const fin = L.runners.filter(r => r.t != null).length;
  const msg = L.intro
    ? `<b>곧 출발합니다</b><span id="dashCount" class="lv-num"></span><span>${esc(liveDesc(g))}</span>`
    : L.robot
    ? `<b>🏁 로봇보다 먼저 들어오세요</b><span>혼자 하는 판 — 🤖 로봇 차(솜씨 ${esc(L.robot.lv)})가 같은 길을 같이 달립니다. 먼저 결승선을 넘으면 성공입니다.</span>`
    : L.target_ms != null
    ? `<b>🏁 목표 기록 ${secText(L.target_ms)}</b><span>혼자 하는 판 — 목표 기록 안에 들어오면 성공입니다. 부딪히지 않고 ⚡ 를 먹으면 넉넉합니다.</span>`
    : `<b>🏁 완주 ${fin}/${L.runners.length}명</b><span>${me == null ? '구경 중 — 들어온 순서대로 순위가 정해집니다.' : '먼저 들어온 순서대로 좋은 것을 받습니다.'} 달리던 사람이 모두 들어오면 바로 끝납니다.</span>`;
  const box = $('dashMsg');
  if (box.dataset.k !== (L.intro ? 'i' : 'r' + fin)) { box.dataset.k = L.intro ? 'i' : 'r' + fin; box.innerHTML = msg; D.sec = null; }
}

/** 0.1초마다 — 초읽기를 보여 주다가 0 이 되면 출발시킨다. 서버 시계가 아니라 받은 남은 시간에서 흐른 만큼을 뺀다. */
function dashClock() {
  const g = game(), d = g && liveOf(g), L = d && d.live;
  if (!g || g.kind !== 'dash' || g.status === 'done' || !L || D.id !== g.id) return;
  const left = L.left_ms - (performance.now() - S.liveAt);
  if (L.intro && left > 0) {
    const sec = Math.ceil(left / 1000);
    if (sec === D.sec) return;
    D.sec = sec;
    if (sec <= 3) sfx('beep');
    const n = $('dashCount');
    if (n) n.textContent = sec;
    if (!D.play) dashOver('count', `<b>${sec}</b>`);
    if (D.play && D.eng && D.finishMs == null) {
      dashOver('count', `<b>${sec}</b><span>← → 로 장애물을 피하세요<br>⚡ 를 먹으면 빨라집니다</span>`);
      if (!D.scrolled && !S.focus) { D.scrolled = true; const cv = $('dashCv'); if (cv && cv.scrollIntoView) cv.scrollIntoView({ block: 'center' }); }
    }
    return;
  }
  if (!D.play) { const o = $('dashOver'); if (o && o.classList.contains('count')) dashOver('', ''); return; }
  if (D.eng && !D.eng.running && !D.eng.state.done && D.finishMs == null) {   // 출발 — 늦게 들어왔어도 그때부터 달린다
    D.eng.start();
    sfx('go');
    dashOver('go', '<b>출발!</b>');
    setTimeout(() => { const o = $('dashOver'); if (o && o.classList.contains('go')) dashOver('', ''); }, 700);
    dashSend();   // 서버도 출발시킨다(시간이 됐는지는 묻는 요청이 올 때 본다)
  }
}

function dashSend() { if (livePolling) setTimeout(dashSend, 120); else livePoll(); }

/** 달리는 화면이 알려 오는 일들 */
function dashEvent(name, v) {
  if (name === 'move' || name === 'hit' || name === 'boost') sfx(name);
  if (name === 'hit') buzz(60);
  else if (name === 'zone') {
    if (v) sfx('zone');
    const z = $('dashZone');
    if (z) z.textContent = v ? DASH_ZONE[v] : '';
  } else if (name === 'finish') {
    const st = D.eng.state;
    D.finishMs = Math.round(st.t * 1000);
    sfx('finish');
    dashHud(st);
    dashOver('done', `<b>완주!</b><em>${secText(D.finishMs)}</em><span>부딪힘 ${st.hits}번 · 부스터 ${st.boosts}개<br>다른 사람이 들어오기를 기다립니다</span>`);
    dashSend();
  }
}

function dashHud(st) {
  const t = $('dashTime'), p = $('dashPct');
  if (t) t.textContent = st.t.toFixed(2) + '초';
  if (p && D.course) p.textContent = Math.floor(st.pos / D.course.len * 100) + '%';
}

/* ================= 박 터트리기 =================
 * 계산·그리기는 static/bak.js 가 한다. 여기는 서버와 잇는 쪽이다 — 코스를 받아 판을 차리고, 초읽기가 끝나면 던지게 하고,
 * 콩주머니가 떨어질 때마다 서버에 알리고(live/throw), 받은 체력과 남들이 던진 것을 그린다.
 * 참가자는 자기 팀의 박 하나를 크게 보고 던진다. 구경하는 사람은 모든 팀의 박을 나란히 본다.
 * 놀이판을 통째로 다시 그리면 날아가던 콩주머니가 사라지므로, 한 번 차린 판(.bakg)은 두고 안쪽만 고친다.
 */

const BAK_ENGINE = (typeof window !== 'undefined' && window.BV_BAK) || null;
const B = { id: null, course: null, engs: {}, play: false, team: null, seen: {}, first: true, queue: [], sending: false, finale: 0, finTimer: 0, sec: null, started: false, hold: 0 };

function bakReset() {
  Object.keys(B.engs).forEach(k => B.engs[k].destroy());
  clearTimeout(B.finTimer);
  clearInterval(B.hold);
  B.id = null; B.course = null; B.engs = {}; B.play = false; B.team = null; B.seen = {}; B.first = true;
  B.queue = []; B.finale = 0; B.sec = null; B.started = false; B.scrolled = false; B.charging = false; B.gauge = null;
}

function bakOver(cls, html) {
  const o = $('bakOver');
  if (!o) return;
  o.className = 'dash-over' + (cls ? ' show ' + cls : '');
  o.innerHTML = html || '';
}

function drawBak(g, d) {
  const L = d.live, me = d.my_seq, playing = me != null;
  if (B.id !== g.id) { bakReset(); B.id = g.id; }
  const old = $('stage').querySelector('.bakg');
  if (!old || old.dataset.id !== g.id || old.dataset.play !== String(playing)) {
    Object.keys(B.engs).forEach(k => B.engs[k].destroy());
    B.engs = {}; B.play = playing; B.team = L.my_team; B.started = false; B.sec = null;
    const cv = i => `<div class="bak-cv" data-team="${i}"><canvas id="bakCv${i}" aria-label="${esc(L.teams[i].name)} 박"></canvas></div>`;
    // 던지는 사람 화면 구석에 상대 팀 박을 작게 띄운다 — 얼마나 금이 갔는지 던지면서 같이 본다
    const pip = playing && L.teams.length > 1 ? `<div class="bak-pip">${L.teams.map((t, i) => (i === L.my_team ? '' :
      `<div class="bak-mini" data-team="${i}" style="--c:${t.color}"><canvas aria-label="${esc(t.name)} 박"></canvas><b>${esc(t.name)} <i id="bakPip${i}">100%</i></b></div>`)).join('')}</div>` : '';
    $('stage').innerHTML = `<div class="bakg${playing ? '' : ' watch'}" data-id="${esc(g.id)}" data-play="${playing}">
      <div class="bak-play">
        ${playing ? '<p class="rot-hint">휴대폰을 세로로 세우면 박과 단추가 한 화면에 들어옵니다</p>' : ''}
        <div class="bak-view" style="--n:${playing ? 1 : L.teams.length}">${playing ? cv(L.my_team) + pip : L.teams.map((_, i) => cv(i)).join('')}<div class="dash-over" id="bakOver"></div></div>
        ${playing ? `<div class="bak-ctl">
            <div class="bak-adj"><span>각도</span><button type="button" data-bak="a-" aria-label="각도 낮추기">▼</button><b id="bakA"></b><button type="button" data-bak="a+" aria-label="각도 높이기">▲</button></div>
            <button type="button" class="bak-throw" data-bak="throw"><i id="bakGauge"></i><span>꾹 눌러 세기 모으기 → 떼면 던지기</span></button>
          </div>
          <p class="dash-cap" id="bakNote">누르고 있는 동안 세기가 차오릅니다(끝까지 차면 도로 내려갑니다). 화면을 누르면 누른 쪽을 겨눕니다 · 키보드는 ← → 로 각도, 스페이스를 꾹 눌렀다 떼기. 던질 때마다 손이 조금 틀어지니 다시 겨누세요.</p>`
        : '<p class="dash-cap">모든 팀의 박을 나란히 봅니다. 먼저 터트리는 팀이 이깁니다.</p>'}
      </div>
      <div class="bak-side">
        <div class="lv-clock"><i id="lvBar"></i></div>
        <div class="dash-msg" id="bakMsg"></div>
        <div class="bak-teams" id="bakTeams"></div>
      </div></div>`;
  }
  bakEnsure(g, d);
  bakSync(g, d);
  liveClock();
}

/** 코스를 받았으면 박을 차린다 — 참가자는 자기 팀 것 하나, 구경하는 사람은 팀마다 하나씩 */
function bakEnsure(g, d) {
  const L = d.live;
  if (B.id !== g.id) return;
  if (L.course && !B.course) B.course = L.course;
  if (!B.course || !BAK_ENGINE) return;
  $('stage').querySelectorAll('.bak-cv, .bak-mini').forEach(box => {
    const i = parseInt(box.dataset.team, 10);
    if (B.engs[i]) return;
    const t = L.teams[i], mine = B.play && i === B.team;
    B.engs[i] = BAK_ENGINE.create(box.querySelector('canvas'), B.course, mine
      ? { color: t.color, name: t.name, on: bakEvent, onLand: bakLand, onAim: bakAim, onFrame: bakGauge }
      : { watch: true, mini: box.classList.contains('bak-mini'), color: t.color, name: t.name, on: bakEvent });
    if (mine) bakAim(B.engs[i].state.a10);
  });
}

function bakAim(a10) {
  const a = $('bakA');
  if (a) a.textContent = Math.round(a10 / 10) + '°';
}

/** 던지기 단추 안의 세기 막대 — 모으는 동안 차오른다 */
function bakGauge(st, p) {
  if (p === B.gauge) return;
  B.gauge = p;
  const g = $('bakGauge');
  if (g) { g.style.width = p + '%'; g.className = p >= 85 ? 'max' : p >= 55 ? 'mid' : ''; }
}

/** 받은 상태를 판에 옮긴다 — 박의 체력, 남들이 던진 콩주머니, 팀별 현황 */
function bakSync(g, d) {
  const L = d.live, box = $('bakTeams');
  if (!box || !L) return;
  const me = d.my_seq, run = L.phase === 'pick';
  Object.keys(B.engs).forEach(i => {
    const e = B.engs[i], t = L.teams[i];
    e.setHp(1 - t.dmg / t.max);
    if (run) e.setClock(L.elapsed_ms + (performance.now() - S.liveAt));
  });
  // 남이 던진 것 — 처음 받은 상태에 든 것은 지나간 일이라 그리지 않는다
  const first = B.first;
  B.first = false;
  L.men.forEach((m, q) => {
    if (!m.last) return;
    const n = m.last[0], prev = B.seen[q];
    B.seen[q] = n;
    if (first || prev === n || q === me || B.finale) return;
    const e = B.engs[m.team];
    if (e) e.ghost(m.last[1], m.last[2], m.last[3], m.last[4], `hsl(${hue(q)} 85% 72%)`);
  });
  // 로봇 팀이 던진 것
  L.teams.forEach((t, i) => {
    if (!t.robot || !t.robot.last) return;
    const n = t.robot.last[0], prev = B.seen['r' + i];
    B.seen['r' + i] = n;
    if (first || prev === n || B.finale || !B.engs[i]) return;
    B.engs[i].ghost(t.robot.last[1], 0, 0, t.robot.last[4], '#cfd6e4');
  });

  L.teams.forEach((t, i) => { const n = $('bakPip' + i); if (n) n.textContent = Math.max(0, Math.round((1 - t.dmg / t.max) * 100)) + '%'; });
  const lead = L.teams.map((t, i) => [t.dmg / t.max, i]).sort((a, b) => b[0] - a[0])[0];
  box.innerHTML = L.teams.map((t, i) => {
    const left = Math.max(0, Math.round((1 - t.dmg / t.max) * 100));
    return `<div class="bak-team${i === L.my_team ? ' mine' : ''}${run && lead[0] > 0 && lead[1] === i && L.teams.length > 1 ? ' lead' : ''}" style="--c:${t.color}">
      <h5><i></i>${esc(t.name)}${i === L.my_team ? ' <em>내 팀</em>' : ''}<span>${left ? '남은 힘 ' + left + '%' : '터졌습니다!'}</span></h5>
      <div class="bak-hp"><i style="width:${left}%"></i></div>
      <div class="bak-men">${t.robot ? `<span>🤖 로봇 ${t.robot.n}대 · 솜씨 ${esc(t.robot.lv)}</span><span>명중 <b>${t.robot.hits}/${t.robot.throws}</b></span>` : ''}${t.members.map(q => `<span class="${q === me ? 'me' : ''}${g.players[q].email && run && !L.men[q].on && q !== me ? ' off' : ''}">${g.players[q].email ? '' : '🤖 '}${esc(g.players[q].name)} <b>${L.men[q].dmg}</b></span>`).join('')}</div>
    </div>`;
  }).join('');

  const mine = me != null ? L.men[me] : null;
  const msg = L.intro
    ? `<b>곧 시작합니다</b><span>${esc(liveDesc(g))}</span>`
    : `<b>🎊 ${L.vs_robot ? '로봇 팀보다 먼저 터트리세요' : L.solo ? '제한 시간 안에 박을 터트리세요' : '먼저 터트리는 팀이 이깁니다'}</b><span>${mine
        ? `내 기록 — 던짐 ${mine.n} · 명중 ${mine.hits} · 깎은 힘 ${mine.dmg}. 오래 모아 세게, 한가운데를 맞힐수록 많이 깎입니다(대신 덜 던지게 됩니다).`
        : '구경 중 — 박을 많이 깎은 사람부터 좋은 것을 받습니다.'}</span>`;
  const mb = $('bakMsg');
  if (mb.dataset.k !== msg) { mb.dataset.k = msg; mb.innerHTML = msg; }
}

/** 0.1초마다 — 초읽기를 보여 주다가 0 이 되면 던질 수 있게 한다 */
function bakClock() {
  const g = game(), d = g && liveOf(g), L = d && d.live;
  if (!g || g.kind !== 'bak' || g.status === 'done' || !L || B.id !== g.id || B.finale) return;
  const left = L.left_ms - (performance.now() - S.liveAt);
  if (L.intro && left > 0) {
    const sec = Math.ceil(left / 1000);
    if (sec === B.sec) return;
    B.sec = sec;
    if (sec <= 3) sfx('beep');
    bakOver('count', `<b>${sec}</b>${B.play ? '<span>꾹 눌러 세기를 모으고 떼면 던집니다<br>던질 때마다 다시 겨누세요</span>' : ''}`);
    bakScroll();
    return;
  }
  if (B.started || !Object.keys(B.engs).length) return;
  B.started = true;
  bakScroll();
  Object.keys(B.engs).forEach(k => B.engs[k].start());
  sfx('go');
  bakOver('go', '<b>시작!</b>');
  setTimeout(() => { const o = $('bakOver'); if (o && o.classList.contains('go')) bakOver('', ''); }, 700);
  dashSend();   // 서버도 시작시킨다(시간이 됐는지는 묻는 요청이 올 때 본다)
}

/** 던지는 사람의 화면에 박과 단추가 한눈에 들어오게 한 번 밀어 준다(휴대폰은 판 머리에 가려 아래가 잘린다) */
function bakScroll() {
  if (!B.play || B.scrolled || S.focus) return;
  B.scrolled = true;
  const v = $('stage').querySelector('.bak-play');
  if (v && v.scrollIntoView) v.scrollIntoView({ block: v.offsetHeight > window.innerHeight ? 'start' : 'center' });
}

/** 내 콩주머니가 떨어졌다 — 차례대로 서버에 알린다. 맞았는지는 서버가 다시 계산한다. */
function bakLand(shot) {
  B.queue.push(shot);
  bakPump();
}
async function bakPump() {
  if (B.sending || !B.queue.length) return;
  const g = game();
  if (!g || g.kind !== 'bak' || B.id !== g.id || g.status === 'done') { B.queue = []; return; }
  B.sending = true;
  const s = B.queue.shift();
  try { applyLive(g.id, await api('POST', 'live/throw', { id: g.id, t: s.t, a: s.a10, p: s.p, course: !B.course })); }
  catch (e) { /* 하나 못 알려도 놀이는 계속된다 */ }
  B.sending = false;
  bakPump();
}

function bakEvent(name, v) {
  if (name === 'throw') sfx('toss');
  else if (name === 'charge') sfx('tick');
  else if (name === 'hit') { sfx('thud'); buzz(20); }
  else if (name === 'smash') { sfx('crack'); buzz(50); }
  else if (name === 'seg') {
    sfx('zone');
    const n = $('bakNote');
    if (n && v) n.textContent = (v[0] ? `바람이 ${v[0] > 0 ? '오른쪽 →' : '← 왼쪽'}으로 붑니다` : '바람이 멎었습니다') + ' · 박 높이가 바뀌었습니다';
  }
}

/** 단추 — 각도 조금씩. 던지기 단추는 누르면 세기를 모으기 시작하고 떼면 던진다(bakHold) */
function bakAct(k) {
  const e = B.play ? B.engs[B.team] : null;
  if (!e) return;
  if (k === 'a+') e.nudge(10);
  else if (k === 'a-') e.nudge(-10);
}
/** 모으던 것을 던진다 — 단추·키에서 손을 뗐을 때 */
function bakRelease() {
  clearInterval(B.hold);
  const e = B.play ? B.engs[B.team] : null;
  if (e && B.charging) { B.charging = false; e.release(); }
}

/**
 * 터졌다 — 결과로 넘어가기 전에 이긴 팀의 박이 벌어지고 현수막이 내려오는 것을 보여 준다.
 * 돌려주는 것이 true 면 연출 중이니 결과를 아직 그리지 않는다.
 */
function bakFinale(id, d) {
  if (B.finale === 2) return false;
  if (B.finale === 1) return true;
  const r = d.game.result && d.game.result.live;
  if (!r || !r.burst || !Object.keys(B.engs).length) return false;
  B.finale = 1;
  const win = r.rank[0], eng = B.engs[win];
  const L = S.liveData && S.liveData.live, name = L && L.teams[win] ? L.teams[win].name : '';
  const lost = B.play && win !== B.team;   // 내 팀이 아닌 박이 터졌다 — 구석의 작은 박이 벌어지고, 큰 화면에는 글로 알린다
  B.charging = false;
  Object.keys(B.engs).forEach(k => B.engs[k].stop());
  sfx('crack');
  if (eng) eng.burst(r.banner);
  if (lost || !eng) bakOver('done lost', `<b>${esc(name)} 박이<br>먼저 터졌습니다</b>`);
  else { bakOver('', ''); setTimeout(() => sfx('fireworks'), 250); }
  B.finTimer = setTimeout(() => { if (S.cur !== id) return; B.finale = 2; applyLive(id, d); }, lost || !eng ? 3000 : 4300);
  return true;
}

const ROBOT_LV = { easy: '약함', normal: '보통', hard: '강함' };
/** 결과에 남은 팀 번호 → [이름, 색]. 로봇과 붙은 판이면 그 팀은 로봇팀이다. */
function bakTeam(r, i) {
  if (r && r.robot && r.robot.team === i) return ['로봇팀', '#6b7280'];
  return [['청팀', '#2f6fed'], ['홍팀', '#e8553e'], ['황팀', '#e0a100'], ['녹팀', '#12a071']][i] || ['청팀', '#2f6fed'];
}

/** 끝난 뒤 — 팀 순위와 사람별 기록 */
function drawBakRank(g, m) {
  const r = (g.result && g.result.live) || {}, order = (g.result && g.result.order) || g.players.map((_, q) => q);
  const TEAM = [0, 1, 2, 3].map(i => bakTeam(r, i));
  const bot = r.robot || null, botWon = !!bot && (r.rank || [0])[0] === bot.team;
  const teamOf = {};
  (r.teams || []).forEach((ms, i) => ms.forEach(q => { teamOf[q] = i; }));
  const rank = r.rank || [0], win = rank[0], solo = !!r.solo;
  const took = r.took != null ? secText(r.took) : '';
  const row = (q, k) => {
    const slot = m.slots[m.assign[q]], t = TEAM[teamOf[q]] || TEAM[0], mn = (r.men && r.men[q]) || [0, 0, 0, 0];
    return `<li class="${slot.blank ? 'blank' : 'hit'}${g.my_seq === q ? ' me' : ''}"><i>${medal(k)}</i><b><em class="bak-dot" style="background:${t[1]}"></em>${esc(g.players[q].name)} <small>${solo ? '' : t[0] + ' · '}깎은 힘 ${mn[0]} · 명중 ${mn[2]}/${mn[1]}</small></b><span>${esc(slotText(g, slot))}</span></li>`;
  };
  const head = solo
    ? `<div class="rank-top"><span>${r.pass ? '🎉' : '😭'}</span><b>${r.pass ? '도전 성공' : '도전 실패'}</b><i>${r.pass ? took + ' 만에 터트림' : botWon ? '로봇이 먼저 터트렸습니다' : '제한 시간 안에 못 터트렸습니다'} · ${esc(slotText(g, m.slots[m.assign[0]]))}</i></div>`
    : `<div class="rank-top"><span>${botWon ? '🤖' : '👑'}</span><b>${TEAM[win][0]} 승리</b><i>${r.burst ? took + ' 만에 터트림' : '시간 종료 — 가장 많이 깎은 팀'} · 으뜸 ${esc(g.players[order[0]].name)}</i></div>`;
  $('stage').innerHTML = `<div class="lv rank">
    ${r.burst && !botWon ? `<div class="bak-banner"><i>🎊</i><b>${esc(r.banner || '')}</b><i>🎊</i></div>` : ''}
    ${head}
    ${solo && !bot ? '' : `<div class="bak-teams done">${rank.map((ti, k) => {
      const pct = Math.min(100, Math.round(r.team_dmg[ti] / r.max[ti] * 100));
      return `<div class="bak-team${k === 0 ? ' lead' : ''}" style="--c:${TEAM[ti][1]}"><h5><i></i>${k + 1}위 ${TEAM[ti][0]}<span>${bot && bot.team === ti ? `로봇 ${bot.rec[3]}대 · 명중 ${bot.rec[2]}/${bot.rec[1]} · ` : ''}${pct >= 100 ? '터트림' : pct + '% 깎음'}</span></h5><div class="bak-hp inv"><i style="width:${pct}%"></i></div></div>`;
    }).join('')}</div>`}
    <ol class="rank-list">${order.map(row).join('')}</ol></div>`;
}

/* ================= 풍선 다트 =================
 * '풍선 터뜨리기'의 다른 방식(kind 는 dart). 그리기·던지기는 static/darts.js 가 한다. 여기는 서버와 잇는 쪽이다 —
 * 다트가 꽂힐 때마다 그 자리를 알리고(live/dart), 누가 어느 풍선을 터트렸는지·다트가 몇 개 남았는지를 받아 그린다.
 * 제한 시간 안에 정해진 수의 다트를 던지고, 터트린 풍선에 걸린 것을 모두 받는다. 같은 풍선은 먼저 터트린 사람 것이다.
 */

const DARTS = (typeof window !== 'undefined' && window.BV_DARTS) || null;
const DART_DIST = { near: '가까이', mid: '보통', far: '멀리' };
const T = { id: null, eng: null, play: false, started: false, sec: null, first: true, queue: [], sending: false, scrolled: false, gauge: null, charging: false, outShown: false };

function dartReset() {
  if (T.eng) T.eng.destroy();
  T.id = null; T.eng = null; T.play = false; T.started = false; T.sec = null; T.first = true; T.queue = []; T.scrolled = false;
  T.gauge = null; T.charging = false; T.outShown = false;
}

function dartOver(cls, html) {
  const o = $('dartOver');
  if (!o) return;
  o.className = 'dash-over' + (cls ? ' show ' + cls : '');
  o.innerHTML = html || '';
}

function drawDart(g, d) {
  const me = d.my_seq, playing = me != null;
  if (T.id !== g.id) { dartReset(); T.id = g.id; }
  const old = $('stage').querySelector('.dartg');
  if (!old || old.dataset.id !== g.id || old.dataset.play !== String(playing)) {
    if (T.eng) { T.eng.destroy(); T.eng = null; }
    T.play = playing; T.started = false; T.sec = null; T.first = true; T.outShown = false;
    $('stage').innerHTML = `<div class="dartg${playing ? '' : ' watch'}" data-id="${esc(g.id)}" data-play="${playing}">
      <div class="dart-play">
        ${playing ? '<div class="dash-hud cast dart-hud"><span id="dartLeft"></span><span id="dartMine"></span></div>' : ''}
        <div class="dart-view"><canvas id="dartCv" aria-label="풍선이 걸린 벽 — 겨누고 힘을 모아 다트를 던집니다"></canvas><div class="dash-over" id="dartOver"></div></div>
        ${playing ? `<button type="button" class="bak-throw dart-throw" data-dart="throw"><i id="dartGauge"></i><span>🎯 꾹 눌러 힘 모으기 → 떼면 던지기</span></button>
          <p class="dash-cap">겨눈 뒤 누르고 있으면 힘이 차오릅니다 — 오른쪽 막대의 초록 띠에서 떼면 겨눈 자리에 꽂히고, 모자라면 아래로 떨어지고 넘치면 위로 뜹니다. 마우스·손가락은 벽을 누른 채로, 키보드는 방향키로 겨누고 스페이스를 꾹 눌렀다 떼기.</p>`
        : '<p class="dash-cap">구경 중 — 누가 어느 풍선을 터트리는지 그대로 보입니다.</p>'}
      </div>
      <div class="bak-side">
        <div class="lv-clock"><i id="lvBar"></i></div>
        <div class="dash-msg" id="dartMsg"></div>
        <ol class="rank-list dart-pops" id="dartPops"></ol>
      </div></div>`;
  }
  dartEnsure(g, d);
  dartSync(g, d);
  liveClock();
}

function dartEnsure(g, d) {
  if (T.id !== g.id || T.eng || !DARTS || !$('dartCv')) return;
  // 풍선에 적을 글 — 무엇이 걸렸는지(가린 판이면 서버가 안 준다. 그때는 풍선에 번호를 적는다)
  const tags = d.live.board.tags ? d.live.board.tags.map(s => ({ text: slotText(g, s), blank: s.blank })) : null;
  T.eng = DARTS.create($('dartCv'), d.live.board, T.play ? { tags, on: dartEvent, onLand: dartLand, onFrame: dartGauge } : { tags, watch: true, on: dartEvent });
  if (T.play) T.eng.setLeft(d.live.my_left);
}

/** 그 사람(순번, 로봇은 -1)이 터트린 것 — [풍선 수, 받는 금액 합, 상품 이름들] */
function dartWins(g, L, seq) {
  const mine = L.pops.filter(p => p.seq === seq), prizes = mine.filter(p => !p.blank);
  return [mine.length, prizes.reduce((a, p) => a + p.amount, 0), prizes.map(p => slotText(g, p))];
}

/** 받은 상태를 판에 옮긴다 — 터진 풍선, 남은 다트, 누가 얼마나 받았는지 */
function dartSync(g, d) {
  const L = d.live, box = $('dartPops');
  if (!box || !L || !T.eng) return;
  const me = d.my_seq;
  const who = p => (p.seq < 0 ? '🤖 로봇' : g.players[p.seq].name);   // 순번 -1 은 로봇이 가져간 풍선
  T.eng.setPops(L.pops.map(p => ({ b: p.b, name: who(p), label: slotText(g, p), blank: p.blank, mine: p.seq === me, robot: p.seq < 0, good: g.purpose === 'pay' ? p.blank : !p.blank })), T.first);
  T.first = false;
  if (T.play) {
    // 남은 다트는 서버가 센 값이 맞다 — 다만 내 다트가 아직 날아가거나 알리는 중이면 화면이 센 값을 그대로 둔다
    if (!T.queue.length && !T.sending && !T.eng.flying) T.eng.setLeft(L.my_left);
    const left = T.eng.state.left, w = dartWins(g, L, me);
    $('dartLeft').textContent = left == null ? '🎯 다트 무제한' : `🎯 남은 다트 ${left}/${L.darts}개`;
    $('dartMine').textContent = w[0] ? `터트린 풍선 ${w[0]}개${w[1] ? ' · ' + won(w[1]) : ''}` : '아직 못 터트림';
    if (left === 0 && !T.eng.flying && !T.outShown && L.phase === 'pick') {
      T.outShown = true;
      dartOver('done mine', `<b>다트를 다 던졌습니다</b><em>${w[0] ? '풍선 ' + w[0] + '개' + (w[1] ? ' · ' + won(w[1]) : '') : '하나도 못 맞혔습니다'}</em><span>끝나기를 기다립니다</span>`);
      setTimeout(() => { const o = $('dartOver'); if (o && o.classList.contains('mine')) dartOver('', ''); }, 2600);
    }
  }
  // 사람별 현황 — 많이 받은 순. 로봇이 있으면 로봇도 한 줄
  const rows = g.players.map((pl, q) => ({ q, name: pl.name, w: dartWins(g, L, q), m: L.men[q] }));
  if (L.robot) rows.push({ q: -1, name: '🤖 로봇', w: dartWins(g, L, -1), m: null });
  rows.sort((a, b) => b.w[1] - a.w[1] || b.w[0] - a.w[0] || a.q - b.q);
  box.innerHTML = rows.map((r, k) => `<li class="${r.w[1] ? 'hit' : 'blank'}${r.q === me ? ' me' : ''}"><i>${k + 1}</i><b>${esc(r.name)} <small>🎈${r.w[0]}개${r.m ? ' · 다트 ' + r.m.thrown + (L.darts ? '/' + L.darts : '') + '개' : ''}</small></b><span>${r.w[1] ? won(r.w[1]) : r.w[2].length ? esc(cut(r.w[2].join(', '), 14)) : '–'}</span></li>`).join('');
  const msg = L.intro
    ? `<b>곧 시작합니다</b><span>${esc(liveDesc(g))}</span>`
    : `<b>🎯 남은 풍선 ${L.board.n - L.pops.length}/${L.board.n}개</b><span>${me == null ? '구경 중입니다.' : L.robot ? `🤖 로봇이 ${L.robot.gap}초마다 남은 풍선을 하나씩 가져갑니다 — 그 전에 많이 터트리세요.` : '터트린 풍선에 걸린 것은 모두 내 것입니다. 같은 풍선은 먼저 터트린 사람이 가져갑니다.'} 시간이 다 되거나 풍선이 다 터지면 끝납니다.</span>`;
  const mb = $('dartMsg');
  if (mb.dataset.k !== msg) { mb.dataset.k = msg; mb.innerHTML = msg; }
}

/** 0.1초마다 — 초읽기를 보여 주다가 0 이 되면 던질 수 있게 한다 */
function dartClock() {
  const g = game(), d = g && liveOf(g), L = d && d.live;
  if (!g || g.kind !== 'dart' || g.status === 'done' || !L || T.id !== g.id) return;
  const left = L.left_ms - (performance.now() - S.liveAt);
  if (L.intro && left > 0) {
    const sec = Math.ceil(left / 1000);
    if (sec === T.sec) return;
    T.sec = sec;
    if (sec <= 3) sfx('beep');
    dartOver('count', `<b>${sec}</b>${T.play ? `<span>겨누고, 꾹 눌러 힘을 모아 던지세요<br>${L.darts ? '다트는 ' + L.darts + '개' : '다트는 무제한'} · ${L.time}초</span>` : ''}`);
    dartScroll();
    return;
  }
  if (T.started || !T.eng) return;
  T.started = true;
  T.eng.start();
  sfx('go');
  dartOver('go', '<b>시작!</b>');
  setTimeout(() => { const o = $('dartOver'); if (o && o.classList.contains('go')) dartOver('', ''); }, 700);
  dartScroll();
  dashSend();   // 서버도 시작시킨다(시간이 됐는지는 묻는 요청이 올 때 본다)
}

function dartScroll() {
  if (!T.play || T.scrolled || S.focus) return;
  T.scrolled = true;
  const v = $('stage').querySelector('.dart-play');
  if (v && v.scrollIntoView) v.scrollIntoView({ block: v.offsetHeight > window.innerHeight ? 'start' : 'center' });
}

/** 내 다트가 꽂혔다 — 차례대로 서버에 알린다. 풍선을 가져갔는지, 다트로 쳐 주는지는 서버가 정한다. */
function dartLand(shot) {
  T.queue.push(shot);
  dartPump();
}
async function dartPump() {
  if (T.sending || !T.queue.length) return;
  const g = game();
  if (!g || g.kind !== 'dart' || T.id !== g.id || g.status === 'done') { T.queue = []; return; }
  T.sending = true;
  const s = T.queue.shift();
  try {
    const d = await api('POST', 'live/dart', { id: g.id, x: s.x, y: s.y });
    if (d.shot && d.shot.taken) toast('한발 늦었습니다 — 이미 터진 풍선입니다');
    T.sending = false;
    applyLive(g.id, d);
  } catch (e) { /* 하나 못 알려도 놀이는 계속된다 */ }
  T.sending = false;
  dartPump();
}

function dartEvent(name, v) {
  if (name === 'throw') sfx('toss');
  else if (name === 'charge') sfx('tick');
  else if (name === 'miss') sfx('thud');
  else if (name === 'pop') {
    sfx('pop');
    buzz(v.mine ? 60 : 15);
    if (v.mine) { setTimeout(() => sfx(v.good ? 'win' : 'lose'), 180); toast(`🎈 ${v.label}${v.good ? ' 🎉' : ''}`); if (v.good) confetti(50); }
    else if (v.robot) toast(`🤖 로봇이 풍선을 터트렸습니다 — ${v.label}`);
  }
}

/** 던지기 단추 안의 힘 막대 — 모으는 동안 차오른다 */
function dartGauge(st, p) {
  if (p === T.gauge) return;
  T.gauge = p;
  const el = $('dartGauge');
  if (el) el.style.width = p + '%';
}

/** 모으던 것을 던진다 — 단추·키에서 손을 뗐을 때 */
function dartRelease() {
  if (T.charging && T.eng) { T.charging = false; T.eng.release(); }
}

/** 끝난 뒤 — 풍선마다 누가 터트렸는지, 사람마다 무엇을 받았는지 */
function drawDartDone(g, m) {
  const r = (g.result && g.result.live) || {}, order = (g.result && g.result.order) || g.players.map((_, q) => q);
  const balloons = r.balloons || m.slots, cols = Math.min(r.cols || 6, 6);
  const by = {};   // 풍선 번호 => 터트린 사람 순번(로봇은 -1)
  (r.pops || []).forEach(p => { by[p[0]] = p[1]; });
  if (!r.balloons) m.assign.forEach((c, q) => { by[c] = q; });   // 예전 방식의 판(한 사람에 풍선 하나)
  const cell = c => {
    const slot = balloons[c], q = by[c];
    return q == null ? `<div class="bal popped left" title="아무도 안 터트린 풍선"><span class="cres blank">${esc(slotText(g, slot))}</span><span class="cwho">🎈 안 터짐</span></div>`
      : q < 0 ? `<div class="bal popped left" title="로봇이 가져간 풍선"><span class="cres${slot.blank ? ' blank' : ' hit'}">${esc(slotText(g, slot))}</span><span class="cwho">🤖 로봇</span></div>`
      : `<div class="bal popped${g.my_seq === q ? ' mine' : ''}"><span class="cres${slot.blank ? ' blank' : ' hit'}">${esc(slotText(g, slot))}</span><span class="cwho">${esc(g.players[q].name)}</span></div>`;
  };
  const row = (q, k) => {
    const slot = m.slots[m.assign[q]], n = r.wins ? r.wins[q].length : 1, th = r.thrown ? r.thrown[q] : null;
    return `<li class="${slot.blank ? 'blank' : 'hit'}${g.my_seq === q ? ' me' : ''}"><i>${medal(k)}</i><b>${esc(g.players[q].name)} <small>🎈${n}개${th != null ? ' · 다트 ' + th + (r.darts ? '/' + r.darts : '') + '개' : ''}</small></b><span>${esc(slotText(g, slot))}${extraAmount(g, slot) ? ' · ' + extraAmount(g, slot) : ''}</span></li>`;
  };
  const first = order[0], firstSlot = m.slots[m.assign[first]];
  $('stage').innerHTML = `<div class="lv rank">
    <div class="rank-top"><span>🎯</span><b>${esc(g.players[first].name)}</b><i>${firstSlot.blank ? '아무도 상품을 못 터트렸습니다' : (r.solo ? '터트린 것' : '가장 많이 받음') + ' · ' + esc(slotText(g, firstSlot)) + (extraAmount(g, firstSlot) ? ' (' + extraAmount(g, firstSlot) + ')' : '')}</i></div>
    <div class="cards bals" style="--cols:${cols}">${balloons.map((_, c) => cell(c)).join('')}</div>
    <ol class="rank-list">${order.map(row).join('')}</ol></div>`;
}

/* ================= 이벤트 ================= */

async function gameAction(act) {
  const g = game();
  if (!g) return;
  try {
    if (act === 'focus') setFocus(!S.focus);
    else if (act === 'sound') toggleSound();
    else if (act === 'edit') openForm(g, false);
    else if (act === 'copy') openForm(g, true);
    else if (act === 'link') {
      const url = location.origin + location.pathname + '?g=' + encodeURIComponent(g.id);
      try { await navigator.clipboard.writeText(url); toast('주소를 복사했습니다'); } catch (e) { prompt('이 주소를 복사하세요', url); }
    }
    else if (act === 'delete') {
      if (!await ask(`'${g.title}' 판을 지울까요?`, g.status === 'done' ? '결과와 통계에서도 사라집니다. 되돌릴 수 없습니다.' : '지우면 되돌릴 수 없습니다.', '지우기', true)) return;
      await api('POST', 'games/delete', { id: g.id });
      S.games = S.games.filter(x => x.id !== g.id);
      toast('지웠습니다');
      closeGame();
      loadState().catch(() => {});
    }
    else if (act === 'run' && g.is_live) {
      if (!await ask(`'${g.title}' 을(를) 시작할까요?`, g.kind === 'dart'
        ? `시작하면 고칠 수 없습니다. 5초 뒤에 모두 같이 던지기 시작합니다 — ${g.opts.darts ? '한 사람 다트 ' + g.opts.darts + '개' : '다트 무제한'}, ${g.opts.time}초. 하나도 못 맞힌 사람은 꽝입니다.`
        : g.kind === 'bak'
        ? (g.opts.robot ? '시작하면 고칠 수 없습니다. 6초 뒤에 로봇 팀과 같이 던지기 시작합니다.' : '시작하면 고칠 수 없습니다. 팀이 무작위로 나뉘고 6초 뒤에 모두 같이 던지기 시작합니다. 자리에 없는 사람 몫은 깎이지 않습니다.')
        : g.kind === 'dash'
        ? '시작하면 고칠 수 없습니다. 6초 뒤에 모두 같이 출발합니다. 자리에 없는 사람은 못 들어온 것으로 보고 뒤쪽 순위가 됩니다.'
        : '시작하면 고칠 수 없습니다. 자리에 없는 사람은 서버가 대신 냅니다(OX 는 틀린 것으로 봅니다).', '게임 시작')) return;
      const d = await api('POST', 'live/start', { id: g.id });
      putGame(d.game);
      S.liveId = null;
      applyLive(g.id, d);
    }
    else if (act === 'run') {
      if (!await ask(`'${g.title}' 추첨을 시작할까요?`, '추첨은 한 번뿐이고, 시작하면 고치거나 되돌릴 수 없습니다.', '추첨 시작')) return;
      const d = await api('POST', 'games/run', { id: g.id });
      putGame(d.game);
      openGame(d.game.id, true);
      loadState().catch(() => {});   // 통계 갱신
    }
    else if (act === 'step') step();
    else if (act === 'auto') autoRun();
    else if (act === 'skip') { resetReveal(true); renderGame(); }
    else if (act === 'replay') { resetReveal(false); renderGame(); }
  } catch (e) { toast(e.message, true); }
}

function bind() {
  // 상단바 사용자 메뉴는 포털 공통(core/usermenu.php)이 스스로 여닫는다

  // 놀이 그림 — 목록 위 띠와 놀이 고르기 단추에 넣는다
  renderHero();
  $('hero').addEventListener('click', e => {
    const b = e.target.closest('[data-kind]');
    if (!b) return;
    openForm(null);
    S.form.kind = b.dataset.kind;
    renderForm();
  });
  document.querySelectorAll('#fKind button').forEach(b => b.insertAdjacentHTML('afterbegin', art(b.dataset.v)));

  // 드로어·확인창 닫기 — 바깥(어두운 곳)을 누르거나 Esc
  $('scrim').addEventListener('click', closeDrawer);
  $('askYes').addEventListener('click', () => closeAsk(true));
  $('askNo').addEventListener('click', () => closeAsk(false));
  $('askOverlay').addEventListener('click', e => { if (e.target === $('askOverlay')) closeAsk(false); });
  // 효과음 — 따로 소리가 붙지 않은 단추·칩·탭·판 카드는 누를 때 '딸깍'
  document.addEventListener('click', e => {
    const el = e.target.closest && e.target.closest('button, .gcard, .lname.can, .lnum.can');
    if (!el || el.disabled || el.closest('[data-hand], [data-card], [data-dash], [data-bak], [data-dart], [data-wheel], [data-sound], [data-act=step], [data-act=auto]')) return;
    sfx(el.getAttribute('role') === 'tab' ? 'tab' : 'click');
  }, true);
  $('btnSound').textContent = soundBtnText();
  $('btnSound').addEventListener('click', toggleSound);

  document.addEventListener('keydown', e => {
    const typing = /^(INPUT|TEXTAREA|SELECT)$/.test((e.target.tagName || ''));
    // 장애물 레이스 — 달리는 중에는 ← → (A · D) 가 칸 옮기기다
    if (D.play && D.eng && D.eng.running && !typing && !e.ctrlKey && !e.metaKey && !e.altKey) {
      const k = e.key.length === 1 ? e.key.toLowerCase() : e.key;
      if (k === 'ArrowLeft' || k === 'a') { e.preventDefault(); D.eng.left(); return; }
      if (k === 'ArrowRight' || k === 'd') { e.preventDefault(); D.eng.right(); return; }
      if (k === 'ArrowUp' || k === 'ArrowDown' || k === ' ') { e.preventDefault(); return; }   // 달리는 중에 화면이 밀리지 않게
    }
    // 풍선 다트 — 방향키로 겨눈 자리를 옮기고, 스페이스·엔터는 누르고 있는 동안 힘을 모으고 떼면 던진다(keyup)
    if (T.play && T.eng && T.eng.running && !typing && !e.ctrlKey && !e.metaKey && !e.altKey && !$('askOverlay').classList.contains('open')) {
      const mv = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
      if (mv) { e.preventDefault(); T.eng.moveAim(mv[0] * 0.07, mv[1] * 0.07); return; }
      if ((e.key === ' ' || e.key === 'Enter') && !(e.target.tagName === 'BUTTON' && !e.target.closest('[data-dart]'))) { e.preventDefault(); if (!e.repeat && T.eng.charge()) T.charging = true; return; }
    }
    // 박 터트리기 — ← → (↑ ↓) 각도, 스페이스·엔터는 누르고 있는 동안 세기를 모으고 떼면 던진다(keyup)
    const be = B.play ? B.engs[B.team] : null;
    if (be && be.running && !typing && !e.ctrlKey && !e.metaKey && !e.altKey && !$('askOverlay').classList.contains('open')) {
      const k = e.key.length === 1 ? e.key.toLowerCase() : e.key;
      const act = { ArrowLeft: 'a+', a: 'a+', ArrowRight: 'a-', d: 'a-', ArrowUp: 'a+', w: 'a+', ArrowDown: 'a-', s: 'a-', ' ': 'throw', Enter: 'throw' }[k];
      if (act && !(act === 'throw' && e.target.tagName === 'BUTTON' && !e.target.closest('[data-bak]'))) {
        e.preventDefault();
        if (act === 'throw') { if (!e.repeat && be.charge()) B.charging = true; } else be.nudge(act === 'a+' ? 5 : -5);
        return;
      }
    }
    // 전체 화면 — F 로 켜고 끄고, 스페이스·→ 로 다음 차례(화면을 띄워 놓고 진행하기 편하게)
    if (!typing && !formOpen() && S.cur && !$('askOverlay').classList.contains('open')) {
      if (e.key === 'f' || e.key === 'F') { e.preventDefault(); setFocus(!S.focus); return; }
      if (S.focus && (e.key === ' ' || e.key === 'ArrowRight')) {
        const b = document.querySelector('#stageBar [data-act=step], #stageBar [data-act=run]');
        if (b && e.target.tagName !== 'BUTTON') { e.preventDefault(); b.click(); return; }
      }
    }
    if (e.key !== 'Escape') return;
    if (S.focus && !$('askOverlay').classList.contains('open')) { setFocus(false); return; }
    if ($('askOverlay').classList.contains('open')) closeAsk(false);
    else if (formOpen()) closeDrawer();
  });

  $('btnNew').addEventListener('click', () => openForm(null));
  $('btnBack').addEventListener('click', closeGame);
  document.querySelectorAll('#viewList [role=tab]').forEach(b => b.addEventListener('click', () => { S.tab = b.dataset.tab; renderList(); }));
  $('filterChips').addEventListener('click', e => { const c = e.target.closest('[data-filter]'); if (c) { S.filter = c.dataset.filter; renderGrid(); } });
  $('yearSel').addEventListener('change', () => { S.year = $('yearSel').value; loadState().catch(e => toast(e.message, true)); });
  $('gameGrid').addEventListener('click', e => { const c = e.target.closest('[data-id]'); if (c) openGame(c.dataset.id); });

  $('viewGame').addEventListener('click', e => {
    const a = e.target.closest('[data-act]');
    if (a) { gameAction(a.dataset.act); return; }
    const g = game();
    if (!g) return;
    const hand = e.target.closest('[data-hand]');
    if (hand) { livePick(hand.dataset.hand, hand.dataset.host === '1'); return; }
    if (g.status !== 'done') {
      const free = e.target.closest('[data-pick].can'), taken = e.target.closest('[data-unpick].can');
      if (free) pickNumber(parseInt(free.dataset.pick, 10));
      else if (taken) unpickNumber(parseInt(taken.dataset.unpick, 10));
      return;
    }
    const nm = e.target.closest('.lname.can');
    if (nm) { step({ player: parseInt(nm.dataset.player, 10) }); return; }
    const cd = e.target.closest('[data-card].can');
    if (cd) step({ card: parseInt(cd.dataset.card, 10) });
  });
  // 장애물 레이스 — 화면의 ◀ ▶ 단추, 또는 달리는 화면의 왼쪽·오른쪽 절반을 누른다(휴대폰)
  // 풍선 다트 — 던지기 단추(누르고 있는 동안 힘을 모은다)
  $('viewGame').addEventListener('pointerdown', e => {
    if (!e.target.closest('[data-dart]') || !T.eng) return;
    e.preventDefault();
    if (T.eng.charge()) T.charging = true;   // 떼면 던진다 — 아래 pointerup
  });
  // 박 터트리기 — 각도·세기 단추는 누르고 있으면 계속 바뀌고, 던지기 단추는 누르고 있으면 잇달아 던진다
  $('viewGame').addEventListener('pointerdown', e => {
    const b = e.target.closest('[data-bak]');
    if (!b) return;
    e.preventDefault();
    const k = b.dataset.bak, be = B.play ? B.engs[B.team] : null;
    clearInterval(B.hold);
    if (k === 'throw') { if (be && be.charge()) B.charging = true; return; }
    bakAct(k);
    B.hold = setInterval(() => bakAct(k), 80);
  });
  ['pointerup', 'pointercancel', 'blur'].forEach(ev => window.addEventListener(ev, () => { bakRelease(); dartRelease(); }));
  document.addEventListener('keyup', e => { if (e.key === ' ' || e.key === 'Enter') { bakRelease(); dartRelease(); } });
  $('viewGame').addEventListener('pointerdown', e => {
    if (!D.eng || !D.play) return;
    const b = e.target.closest('[data-dash]'), cv = e.target.closest('#dashCv');
    if (b) { e.preventDefault(); if (b.dataset.dash === 'l') D.eng.left(); else D.eng.right(); }
    else if (cv) { e.preventDefault(); const r = cv.getBoundingClientRect(); if (e.clientX < r.left + r.width / 2) D.eng.left(); else D.eng.right(); }
  });
  $('viewGame').addEventListener('keydown', e => {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    const el = e.target.closest && e.target.closest('.lname.can, .lnum.can');
    if (!el) return;
    e.preventDefault();
    if (el.dataset.pick != null) pickNumber(parseInt(el.dataset.pick, 10));
    else if (el.dataset.unpick != null) unpickNumber(parseInt(el.dataset.unpick, 10));
    else step({ player: parseInt(el.dataset.player, 10) });
  });
  $('stageBar').addEventListener('change', e => { if (e.target.id === 'pickFor') S.pickFor = parseInt(e.target.value, 10); });
  // 돌림판 — 세기 모으기 단추: 누를 때마다 차고, 누르고 있으면 계속 찬다. 떼면 돈다
  $('stage').addEventListener('pointerdown', e => { if (e.target.closest('[data-wheel]')) { e.preventDefault(); wheelPress(); } });
  ['pointerup', 'pointercancel', 'blur'].forEach(ev => window.addEventListener(ev, wheelRelease));
  $('stage').addEventListener('keydown', e => { if ((e.key === ' ' || e.key === 'Enter') && e.target.closest('[data-wheel]')) { e.preventDefault(); e.stopPropagation(); if (!e.repeat) wheelPress(); } });
  $('stage').addEventListener('keyup', e => { if ((e.key === ' ' || e.key === 'Enter') && e.target.closest('[data-wheel]')) { e.preventDefault(); wheelRelease(); } });
  $('resultBox').addEventListener('change', async e => {
    const cb = e.target.closest('[data-paid]');
    if (!cb) return;
    try {
      const d = await api('POST', 'results/paid', { id: S.cur, seq: parseInt(cb.dataset.paid, 10), paid: cb.checked });
      putGame(d.game);
    } catch (err) { cb.checked = !cb.checked; toast(err.message, true); }
  });

  // --- 폼 ---
  $('formX').addEventListener('click', closeDrawer);
  $('formCancel').addEventListener('click', closeDrawer);
  $('formSave').addEventListener('click', saveForm);
  $('fKind').addEventListener('click', e => {
    const b = e.target.closest('[data-v]');
    if (!b) return;
    if (!(b.dataset.v === 'balloon' && S.form.kind === 'dart')) S.form.kind = b.dataset.v;   // 다트 방식을 골라 둔 채 풍선 타일을 다시 눌러도 그대로
    renderForm();
  });
  $('fPurpose').addEventListener('click', e => { const b = e.target.closest('[data-v]'); if (b) { S.form.purpose = b.dataset.v; renderForm(); } });
  $('fMembers').addEventListener('click', e => {
    const b = e.target.closest('[data-email]');
    if (!b) return;
    const f = S.form, i = f.players.findIndex(p => p.email === b.dataset.email);
    if (i >= 0) f.players.splice(i, 1);
    else if (f.players.length >= S.limits.max_players) { toast(`참가자는 ${S.limits.max_players}명까지입니다`, true); return; }
    else { const m = S.members.find(x => x.email === b.dataset.email); f.players.push({ name: m.name, email: m.email }); }
    renderForm();
  });
  $('fAll').addEventListener('click', () => {
    const f = S.form, have = new Set(f.players.map(p => p.email));
    S.members.forEach(m => { if (!have.has(m.email) && f.players.length < S.limits.max_players) f.players.push({ name: m.name, email: m.email }); });
    renderForm();
  });
  $('fNone').addEventListener('click', () => { S.form.players = []; renderForm(); });
  $('fSolo').addEventListener('click', () => { S.form.players = [{ name: S.me.name, email: S.me.email }]; renderForm(); });
  $('fGuestAdd').addEventListener('click', addGuests);
  $('fGuest').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); addGuests(); } });
  $('fGuests').addEventListener('click', e => { const b = e.target.closest('[data-guest]'); if (b) { S.form.players.splice(parseInt(b.dataset.guest, 10), 1); renderForm(); } });

  $('fPrizes').addEventListener('input', e => {
    const row = e.target.closest('.prow'), k = e.target.dataset.k;
    if (!row || !k) return;
    const p = S.form.prizes[parseInt(row.dataset.i, 10)];
    if (k === 'label') p.label = e.target.value;
    else if (k === 'amount') p.amount = toNum(e.target.value);
    else p.qty = Math.min(toNum(e.target.value), Math.max(S.limits.max_players, S.limits.max_balloons || 0));
    updateCheck();
  });
  // 금액 칸은 손을 뗄 때 쉼표를 넣는다(치는 중에 바꾸면 커서가 튄다)
  $('form').addEventListener('focusout', e => {
    if (e.target.matches('#fBudget,#fCap,[data-k=amount]')) { const n = toNum(e.target.value); e.target.value = n ? n.toLocaleString('ko-KR') : ''; }
  });
  $('fPrizes').addEventListener('click', e => {
    const b = e.target.closest('[data-del]');
    if (!b) return;
    S.form.prizes.splice(parseInt(b.dataset.del, 10), 1);
    if (!S.form.prizes.length) S.form.prizes.push({ label: '', amount: 0, qty: 1 });
    renderForm();
  });
  $('fPrizeAdd').addEventListener('click', () => { S.form.prizes.push({ label: '', amount: 0, qty: 1 }); renderForm(); const ins = $('fPrizes').querySelectorAll('[data-k=label]'); ins[ins.length - 1].focus(); });
  $('fFit').addEventListener('click', () => {
    const c = formCalc();
    if (c.n === 1 && !c.dart) { toast('혼자 하는 판은 자리 수를 맞추지 않아도 됩니다'); return; }
    if (c.qty > c.target) { toast(`상품이 ${c.dart ? '풍선' : '참가자'}보다 ${c.qty - c.target}개 많습니다. 상품을 줄여 주세요`, true); return; }
    $('fBlank').value = c.target - c.qty; updateCheck();
  });
  ['fBlank', 'fBudget', 'fCap'].forEach(id => $(id).addEventListener('input', updateCheck));
  $('fPriceOnly').addEventListener('change', renderForm);
  $('fLive').addEventListener('click', e => {
    const ks = e.target.closest('[data-kindset]');
    if (ks) { S.form.kind = ks.dataset.kindset; renderForm(); return; }   // 풍선 — 눌러서 터뜨리기 ↔ 다트 던지기
    const b = e.target.closest('[data-opt]');
    if (!b) return;
    S.form.opts[b.dataset.opt] = /^\d+$/.test(b.dataset.v) ? parseInt(b.dataset.v, 10) : b.dataset.v;
    renderLiveOpts();
    updateCheck();   // 옵션에 따라 자리 수 규칙이 달라지는 놀이가 있다(돌림판)
  });
  $('fLive').addEventListener('change', e => { if (e.target.id === 'fGroup') S.form.opts.group_size = parseInt(e.target.value, 10); });
  $('fLive').addEventListener('input', e => {
    if (e.target.id === 'fBanner') S.form.opts.banner = e.target.value;
    if (e.target.id === 'fDarts') {   // 다트 수 직접 입력 — 적는 동안 칸을 다시 그리지 않는다(커서가 튄다). 고르는 단추의 표시만 맞춘다
      const n = Math.min(toNum(e.target.value), S.limits.max_darts || 99);
      if (n > 0) {
        S.form.opts.darts = n;
        document.querySelectorAll('#fDartSeg button').forEach(b => b.classList.toggle('on', parseInt(b.dataset.v, 10) === n));
      }
    }
    if (e.target.id === 'fBalloons') { S.form.opts.balloons = Math.min(toNum(e.target.value), S.limits.max_balloons || 36); updateCheck(); }
  });
  $('fSplitRandom').addEventListener('click', () => doSplit(true));
  $('fSplitEqual').addEventListener('click', () => doSplit(false));
  $('fRankFill').addEventListener('click', doRank);

  // 다른 창에 갔다 오면 새로 받는다. 추첨을 기다리는 판을 보고 있으면 5초마다 살핀다.
  // 화면을 돌리거나 창 너비가 바뀌면 놀이판을 그 너비에 맞춰 다시 그린다(연출 중에는 건드리지 않는다)
  let resizeTimer = 0, lastW = window.innerWidth;
  window.addEventListener('resize', () => {
    if (window.innerWidth === lastW) return;   // 휴대폰은 주소창이 접힐 때도 resize 가 온다 — 너비가 그대로면 넘긴다
    lastW = window.innerWidth;
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(() => { const g = game(); if (g && !S.busy && !$('viewGame').hidden) drawStage(g); }, 200);
  });
  // 높이만 바뀌어도(전체 화면 전환 등) 놀이판 크기는 다시 맞춘다. Esc 로 브라우저 전체 화면을 끄면 같이 나온다.
  window.addEventListener('resize', () => { if (S.focus) setTimeout(fitStage, 60); });
  document.addEventListener('fullscreenchange', () => {
    if (!document.fullscreenElement && S.focus) setFocus(false); else setTimeout(fitStage, 80);
  });

  const idle = () => !S.busy && !S.auto && !formOpen() && document.visibilityState === 'visible';
  window.addEventListener('focus', () => { if (idle() && Date.now() - S.lastLoad > 3000) loadState().catch(() => {}); });
  setInterval(() => { const g = game(); if (g && g.status === 'ready' && !g.is_live && idle()) loadState().catch(() => {}); }, 5000);
  // 실시간 놀이 — 1초마다 묻고, 남은 시간은 그 사이를 0.1초마다 채워 그린다
  // 장애물 레이스를 달리는 동안은 0.5초마다 — 상대 차를 같은 길에 그리려면 위치를 더 자주 주고받아야 한다
  let pollTick = 0;
  setInterval(() => {
    if (document.visibilityState !== 'visible') return;
    const g = game(), d = g && liveOf(g), fast = g && (g.kind === 'dash' || g.kind === 'bak' || g.kind === 'dart') && d && d.live && d.live.phase === 'pick';
    if (fast || ++pollTick % 2 === 0) livePoll();
  }, 500);
  setInterval(() => { liveClock(); dashClock(); bakClock(); dartClock(); }, 100);
  setInterval(keepAwake, 2000);
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { livePoll(); keepAwake(); } });
}

if (HAS_DOM && $('main')) {
  bind();
  loadState().then(() => { if (window.BV_OPEN) openGame(window.BV_OPEN); }).catch(e => toast(e.message, true));
}
// 시험(tests/split_test.js)이 금액 나누기만 따로 부른다
if (typeof module !== 'undefined' && module.exports) module.exports = { splitMoney, plinkoSteps, raceOrder, rankMoney };
})();
