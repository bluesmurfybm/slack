/* BlueVegas 장애물 레이스 — 달리기 자체(계산)와 그리기.
 *
 * 코스는 서버가 만들어 준다(lib/dash.php 의 bv_dash_course): 길이, 장애물·부스터 자리, 난이도 구간.
 * 차는 저절로 앞으로 가고, 사람은 ← → 로 칸(3칸)만 옮긴다. 장애물에 부딪히면 잠깐 느려지고(멈추지는 않는다),
 * 부스터를 먹으면 잠깐 빨라진다. 그래서 처음 하는 사람도 끝까지는 들어온다 — 차이는 시간으로 난다.
 *
 *   BV_DASH.newState(course) / BV_DASH.step(course, st, dt, on)   계산만 — 화면 없이 돈다(시험이 쓴다)
 *   BV_DASH.create(canvas, course, opt) → { start(), left(), right(), state, setRivals(), destroy() }
 *
 * 위치 단위는 '칸'(코스 길이 260~420칸), 시간은 초.
 */
(function (root) {
'use strict';

const STEP = 1 / 120;   // 계산 한 걸음(초) — 화면 주사율과 상관없이 같은 결과가 나오게 잘게 나눈다

function newState(course) {
  return { pos: 0, lane: Math.floor(course.lanes / 2), t: 0, stun: 0, boost: 0, idx: 0, used: {}, hits: 0, boosts: 0, zone: '', done: false };
}

function zoneAt(course, pos) {
  for (const z of course.zones) if (pos >= z[0] && pos < z[1]) return z;
  return null;
}

function speedAt(course, st) {
  const z = zoneAt(course, st.pos);
  let v = course.speed * (z ? z[3] : 1);
  if (st.stun > 0) v *= course.stun_rate; else if (st.boost > 0) v *= course.boost[0];
  return v;
}

/** dt 초만큼 나아간다. on(이름, 값) — 'hit' 'boost' 'zone' 'finish' 를 알린다. */
function step(course, st, dt, on) {
  if (st.done) return;
  const v = speedAt(course, st), from = st.pos;
  let to = from + v * dt;
  if (to >= course.len) {             // 결승선 — 넘친 만큼의 시간은 빼고 적는다
    st.t += (course.len - from) / v;
    st.pos = course.len;
    st.done = true;
    if (on) on('finish');
    return;
  }
  st.pos = to;
  st.t += dt;
  st.stun = Math.max(0, st.stun - dt);
  st.boost = Math.max(0, st.boost - dt);
  const items = course.items;
  while (st.idx < items.length && items[st.idx][0] <= to) {
    const it = items[st.idx], i = st.idx++;
    if (it[1] !== st.lane) continue;
    if (it[2] === 'b') { st.boost = course.boost[1]; st.boosts++; st.used[i] = 1; if (on) on('boost'); }
    else if (st.stun <= 0) { st.stun = course.stun; st.boost = 0; st.hits++; st.used[i] = 1; if (on) on('hit'); }
  }
  const z = zoneAt(course, to), name = z ? z[2] : '';
  if (name !== st.zone) { st.zone = name; if (on) on('zone', name); }
}

function move(course, st, dir) {
  const to = Math.max(0, Math.min(course.lanes - 1, st.lane + dir));
  if (to === st.lane) return false;
  st.lane = to;
  return true;
}

/* ================= 그리기 ================= */

const W = 330, H = 520, CELL = 54, CAR_Y = H - 96, ROAD_X = 36, ROAD_W = W - 72;
const OBST = ['🚧', '🛢️', '🌵', '📦', '🔥', '🗿'];   // 오래된 윈도우에도 있는 그림만 쓴다
const ZONE = {
  fast:  { name: '💨 고속 구간', road: '#33456e', edge: '#7ee0ff' },
  mud:   { name: '🟤 진흙 구간', road: '#6b4a2f', edge: '#c59a6a' },
  dense: { name: '⚠️ 장애물 밭', road: '#4a3340', edge: '#ffb84d' },
};

function create(canvas, course, opt) {
  opt = opt || {};
  const ctx = canvas.getContext('2d');
  const dpr = Math.min(2, root.devicePixelRatio || 1);
  canvas.width = W * dpr;
  canvas.height = H * dpr;
  ctx.scale(dpr, dpr);

  const st = newState(course);
  const laneW = ROAD_W / course.lanes;
  const laneX = l => ROAD_X + laneW * (l + 0.5);
  const emit = (name, v) => { if (opt.on) opt.on(name, v); };
  let running = false, dead = false, raf = 0, timer = 0, last = 0, acc = 0;
  let carX = laneX(st.lane), shake = 0, banner = '', bannerT = 0, flash = 0, rivals = [];
  const sparks = [];

  const onSim = (name, v) => {
    if (name === 'hit') { shake = 0.35; for (let i = 0; i < 10; i++) sparks.push({ x: carX, y: CAR_Y - 14, vx: (Math.random() - 0.5) * 220, vy: -Math.random() * 200 - 40, a: 0.5 }); }
    if (name === 'boost') flash = 0.4;
    if (name === 'zone' && v && ZONE[v]) { banner = ZONE[v].name; bannerT = 1.6; }
    if (name === 'finish') running = false;
    emit(name, v);
  };

  /** 실제 흐른 시간만큼 계산을 돌린다. 탭이 가려져 그리기가 멈춰도 시계는 간다(멈춰서 시간을 버는 일이 없게). */
  function advance() {
    if (!running) return;
    const now = performance.now();
    acc += (now - last) / 1000;
    last = now;
    while (acc >= STEP && running) { step(course, st, STEP, onSim); acc -= STEP; }
  }

  function draw(dt) {
    const y = p => CAR_Y - (p - st.pos) * CELL;          // 코스 위치 → 화면 세로
    ctx.save();
    if (shake > 0) { ctx.translate((Math.random() - 0.5) * 9 * shake / 0.35, 0); shake = Math.max(0, shake - dt); }

    // 풀밭
    ctx.fillStyle = '#3f9d57';
    ctx.fillRect(0, 0, W, H);
    ctx.fillStyle = 'rgba(255,255,255,.07)';
    for (let k = Math.floor(st.pos / 2) - 1; k < st.pos / 2 + 7; k++) {
      const gy = y(k * 2);
      ctx.fillRect(0, gy - CELL, ROAD_X - 8, CELL);
      ctx.fillRect(ROAD_X + ROAD_W + 8, gy - CELL, ROAD_X, CELL);
    }
    // 길 — 구간마다 바닥이 다르다
    ctx.fillStyle = '#3a3f4b';
    ctx.fillRect(ROAD_X, 0, ROAD_W, H);
    for (const z of course.zones) {
      const y0 = y(z[1]), y1 = y(z[0]);
      if (y1 < 0 || y0 > H) continue;
      const zc = ZONE[z[2]];
      ctx.fillStyle = zc.road;
      ctx.fillRect(ROAD_X, y0, ROAD_W, y1 - y0);
      ctx.fillStyle = zc.edge;
      ctx.fillRect(ROAD_X, y1 - 3, ROAD_W, 3);
      ctx.fillRect(ROAD_X, y0, ROAD_W, 3);
      if (z[2] === 'fast') {            // 화살 무늬
        ctx.strokeStyle = 'rgba(126,224,255,.28)';
        ctx.lineWidth = 3;
        for (let p = Math.ceil(z[0] / 2) * 2; p < z[1]; p += 2) {
          const cy = y(p);
          if (cy < -20 || cy > H + 20) continue;
          ctx.beginPath(); ctx.moveTo(W / 2 - 26, cy + 10); ctx.lineTo(W / 2, cy - 8); ctx.lineTo(W / 2 + 26, cy + 10); ctx.stroke();
        }
      }
      if (z[2] === 'mud') {             // 웅덩이
        ctx.fillStyle = 'rgba(40,24,10,.35)';
        for (let p = z[0] + 1; p < z[1]; p += 3) {
          const cy = y(p);
          if (cy < -20 || cy > H + 20) continue;
          ctx.beginPath(); ctx.ellipse(ROAD_X + ((p * 53) % (ROAD_W - 60)) + 30, cy, 22, 9, 0, 0, 7); ctx.fill();
        }
      }
    }
    // 연석(빨강·하양) · 차선
    for (let k = Math.floor(st.pos) - 2; k < st.pos + 10; k++) {
      const ky = y(k + 1);
      ctx.fillStyle = k % 2 ? '#e8553e' : '#fff';
      ctx.fillRect(ROAD_X - 8, ky, 8, CELL + 1);
      ctx.fillRect(ROAD_X + ROAD_W, ky, 8, CELL + 1);
      if (k % 2 === 0) {
        ctx.fillStyle = 'rgba(255,255,255,.55)';
        for (let l = 1; l < course.lanes; l++) ctx.fillRect(ROAD_X + laneW * l - 2, ky + 8, 4, CELL - 16);
      }
    }
    // 출발선 · 결승선(바둑판)
    const checker = (p, rows) => {
      const cy = y(p);
      if (cy < -40 || cy > H + 40) return;
      const s = ROAD_W / 14;
      for (let r = 0; r < rows; r++) for (let c = 0; c < 14; c++) {
        ctx.fillStyle = (r + c) % 2 ? '#fff' : '#16181d';
        ctx.fillRect(ROAD_X + c * s, cy - (r + 1) * s, s + 0.5, s + 0.5);
      }
    };
    checker(0.4, 1);
    checker(course.len, 2);

    // 장애물 · 부스터
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    const items = course.items;
    for (let i = 0; i < items.length; i++) {
      const it = items[i], iy = y(it[0]);
      if (iy < -40) break;
      if (iy > H + 40 || st.used[i]) continue;
      const ix = laneX(it[1]);
      if (it[2] === 'b') {
        const pulse = 1 + Math.sin(performance.now() / 120) * 0.08;
        ctx.fillStyle = 'rgba(255,214,90,.28)';
        ctx.beginPath(); ctx.arc(ix, iy, 22 * pulse, 0, 7); ctx.fill();
        ctx.fillStyle = '#ffd43b';
        ctx.beginPath(); ctx.arc(ix, iy, 15, 0, 7); ctx.fill();
        ctx.font = '18px "Segoe UI Emoji","Apple Color Emoji","Noto Color Emoji",sans-serif';
        ctx.fillText('⚡', ix, iy + 1);
      } else {
        ctx.fillStyle = 'rgba(0,0,0,.28)';
        ctx.beginPath(); ctx.ellipse(ix, iy + 15, 18, 6, 0, 0, 7); ctx.fill();
        ctx.font = '32px "Segoe UI Emoji","Apple Color Emoji","Noto Color Emoji",sans-serif';
        ctx.fillText(OBST[(i * 7 + it[1]) % OBST.length], ix, iy);
      }
    }

    // 내 차 — 칸을 옮기면 미끄러지듯 따라간다
    const tx = laneX(st.lane);
    carX += (tx - carX) * Math.min(1, dt * 18);
    const lean = Math.max(-0.22, Math.min(0.22, (tx - carX) / 60));
    const boosted = st.boost > 0 && st.stun <= 0;
    if (boosted) {                       // 불꽃
      ctx.fillStyle = 'rgba(255,170,60,.9)';
      ctx.beginPath(); ctx.moveTo(carX - 9, CAR_Y + 26); ctx.lineTo(carX, CAR_Y + 44 + Math.random() * 16); ctx.lineTo(carX + 9, CAR_Y + 26); ctx.fill();
      ctx.strokeStyle = 'rgba(255,255,255,.35)';
      ctx.lineWidth = 2;
      for (let i = 0; i < 6; i++) { const lx = ROAD_X + Math.random() * ROAD_W, ly = Math.random() * H; ctx.beginPath(); ctx.moveTo(lx, ly); ctx.lineTo(lx, ly + 34); ctx.stroke(); }
    }
    if (!(st.stun > 0 && Math.floor(performance.now() / 70) % 2)) {   // 부딪힌 동안은 깜빡인다
      ctx.save();
      ctx.translate(carX, CAR_Y);
      ctx.rotate(lean);
      ctx.fillStyle = 'rgba(0,0,0,.3)';
      ctx.beginPath(); ctx.ellipse(2, 6, 19, 30, 0, 0, 7); ctx.fill();
      ctx.fillStyle = '#16181d';                                       // 바퀴
      [[-17, -19], [11, -19], [-17, 11], [11, 11]].forEach(q => ctx.fillRect(q[0], q[1], 6, 13));
      ctx.fillStyle = opt.color || '#1c5de5';                          // 몸통
      rr(ctx, -13, -28, 26, 56, 9); ctx.fill();
      ctx.fillStyle = 'rgba(255,255,255,.25)';
      rr(ctx, -13, -28, 9, 56, 9); ctx.fill();
      ctx.fillStyle = '#bfe3ff';                                       // 앞유리 · 뒷유리
      rr(ctx, -9, -14, 18, 12, 4); ctx.fill();
      ctx.fillStyle = '#9cc4e6';
      rr(ctx, -8, 10, 16, 8, 3); ctx.fill();
      ctx.fillStyle = '#fff';                                          // 줄무늬
      ctx.fillRect(-2, -28, 4, 12);
      ctx.restore();
    }
    for (let i = sparks.length - 1; i >= 0; i--) {
      const s = sparks[i];
      s.x += s.vx * dt; s.y += s.vy * dt; s.vy += 500 * dt; s.a -= dt;
      if (s.a <= 0) { sparks.splice(i, 1); continue; }
      ctx.fillStyle = `rgba(255,${180 + Math.floor(Math.random() * 60)},60,${Math.min(1, s.a * 2)})`;
      ctx.fillRect(s.x, s.y, 4, 4);
    }
    ctx.restore();

    if (flash > 0) { ctx.fillStyle = `rgba(255,220,100,${flash * 0.5})`; ctx.fillRect(0, 0, W, H); flash = Math.max(0, flash - dt); }

    // 오른쪽 진행 막대 — 나(화살)와 다른 사람(점)
    const bx = W - 13, by0 = 16, bh = H - 32;
    ctx.fillStyle = 'rgba(0,0,0,.35)';
    rr(ctx, bx - 4, by0 - 6, 8, bh + 12, 4); ctx.fill();
    ctx.fillStyle = '#fff';
    ctx.fillRect(bx - 6, by0 - 2, 12, 3);
    const py = f => by0 + bh * (1 - Math.max(0, Math.min(1, f)));
    rivals.forEach(r => { ctx.fillStyle = r.c; ctx.beginPath(); ctx.arc(bx, py(r.f), 3.5, 0, 7); ctx.fill(); });
    ctx.fillStyle = '#ffd43b';
    const my = py(st.pos / course.len);
    ctx.beginPath(); ctx.moveTo(bx - 10, my); ctx.lineTo(bx + 1, my - 6); ctx.lineTo(bx + 1, my + 6); ctx.fill();

    // 구간 알림
    if (bannerT > 0) {
      bannerT -= dt;
      ctx.globalAlpha = Math.min(1, bannerT * 2);
      ctx.font = '700 17px Pretendard,"Malgun Gothic",sans-serif';
      const bw = Math.min(W - 60, ctx.measureText(banner).width + 44);
      ctx.fillStyle = 'rgba(11,16,40,.82)';
      rr(ctx, W / 2 - bw / 2, 58, bw, 38, 19); ctx.fill();
      ctx.fillStyle = '#fff';
      ctx.fillText(banner, W / 2, 78);
      ctx.globalAlpha = 1;
    }
  }

  function rr(c, x, y2, w, h, r) {
    c.beginPath();
    c.moveTo(x + r, y2); c.arcTo(x + w, y2, x + w, y2 + h, r); c.arcTo(x + w, y2 + h, x, y2 + h, r);
    c.arcTo(x, y2 + h, x, y2, r); c.arcTo(x, y2, x + w, y2, r); c.closePath();
  }

  let lastDraw = performance.now();
  function frame(t) {
    if (dead) return;
    advance();
    const dt = Math.min(0.05, (t - lastDraw) / 1000);
    lastDraw = t;
    draw(dt > 0 ? dt : 0.016);
    if (opt.onFrame) opt.onFrame(st);
    raf = requestAnimationFrame(frame);
  }
  raf = requestAnimationFrame(frame);
  timer = setInterval(advance, 250);   // 탭이 가려지면 그리기(rAF)가 멈춘다 — 계산은 이쪽이 이어 간다
  draw(0.016);

  return {
    state: st,
    get running() { return running; },
    start() { if (st.done || running) return; running = true; last = performance.now(); acc = 0; },
    left() { if (running && move(course, st, -1)) emit('move'); },
    right() { if (running && move(course, st, 1)) emit('move'); },
    setRivals(list) { rivals = list || []; },
    destroy() { dead = true; running = false; cancelAnimationFrame(raf); clearInterval(timer); },
  };
}

const api = { newState, step, move, speedAt, zoneAt, create, STEP, W, H };
if (typeof module !== 'undefined' && module.exports) module.exports = api;
else root.BV_DASH = api;
})(typeof window !== 'undefined' ? window : globalThis);
