/* BlueVegas 장애물 레이스 — 달리기 자체(계산)와 그리기.
 *
 * 코스는 서버가 만들어 준다(lib/dash.php 의 bv_dash_course): 길이, 장애물·부스터 자리, 난이도 구간.
 * 차는 저절로 앞으로 가고, 사람은 ← → 로 칸(3칸)만 옮긴다. 장애물에 부딪히면 잠깐 느려지고(멈추지는 않는다),
 * 부스터를 먹으면 잠깐 빨라진다. 그래서 처음 하는 사람도 끝까지는 들어온다 — 차이는 시간으로 난다.
 *
 *   BV_DASH.newState(course) / BV_DASH.step(course, st, dt, on)   계산만 — 화면 없이 돈다(시험이 쓴다)
 *   BV_DASH.create(canvas, course, opt) → { start(), left(), right(), state, setRivals(), destroy() }
 *     opt.watch 면 내 차 없이 모두를 한 길에서 보는 중계 화면이 된다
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

/* ================= 그리기 =================
 * 두 가지로 쓴다.
 *   달리는 화면 — 내 차가 아래쪽에 있고 길이 흘러내린다. 가까이 있는 상대 차가 반투명하게 같이 보인다.
 *   중계 화면(opt.watch) — 내 차가 없다. 선두를 따라가며, 뒤따르는 차들이 들어오도록 멀리서 본다(벌어지면 더 멀리서).
 * 상대 차는 서버가 0.5초마다 알려 주는 위치·칸을 받아, 그 사이는 달리던 속도로 이어 그린다. 서로 부딪히지는 않는다.
 */

const W = 330, H = 520, CELL = 54, CAR_Y = H - 96, ROAD_X = 36, ROAD_W = W - 72;
const OBST = ['🚧', '🛢️', '🌵', '📦', '🔥', '🗿'];   // 오래된 윈도우에도 있는 그림만 쓴다
const EMOJI = '"Segoe UI Emoji","Apple Color Emoji","Noto Color Emoji",sans-serif';
const TEXT = 'Pretendard,"Malgun Gothic",sans-serif';
const ZONE = {
  fast:  { name: '💨 고속 구간', road: '#33456e', edge: '#7ee0ff' },
  mud:   { name: '🟤 진흙 구간', road: '#6b4a2f', edge: '#c59a6a' },
  dense: { name: '⚠️ 장애물 밭', road: '#4a3340', edge: '#ffb84d' },
};

function rr(c, x, y, w, h, r) {
  c.beginPath();
  c.moveTo(x + r, y); c.arcTo(x + w, y, x + w, y + h, r); c.arcTo(x + w, y + h, x, y + h, r);
  c.arcTo(x, y + h, x, y, r); c.arcTo(x, y, x + w, y, r); c.closePath();
}

/** 차 한 대 — (0,0) 이 차 가운데. k 는 크기 배율. */
function drawCar(c, color, k) {
  c.scale(k, k);
  c.fillStyle = 'rgba(0,0,0,.3)';
  c.beginPath(); c.ellipse(2, 6, 19, 30, 0, 0, 7); c.fill();
  c.fillStyle = '#16181d';                                       // 바퀴
  [[-17, -19], [11, -19], [-17, 11], [11, 11]].forEach(q => c.fillRect(q[0], q[1], 6, 13));
  c.fillStyle = color;                                           // 몸통
  rr(c, -13, -28, 26, 56, 9); c.fill();
  c.fillStyle = 'rgba(255,255,255,.25)';
  rr(c, -13, -28, 9, 56, 9); c.fill();
  c.fillStyle = '#bfe3ff';                                       // 앞유리 · 뒷유리
  rr(c, -9, -14, 18, 12, 4); c.fill();
  c.fillStyle = '#9cc4e6';
  rr(c, -8, 10, 16, 8, 3); c.fill();
  c.fillStyle = '#fff';                                          // 줄무늬
  c.fillRect(-2, -28, 4, 12);
}

/** 글이 든 알약 — 가운데가 (x, y) */
function pill(c, txt, x, y, size, bg, fg) {
  c.font = `700 ${size}px ${TEXT}`;
  const w = c.measureText(txt).width + size * 1.1, h = size * 1.7;
  x = Math.max(w / 2 + 2, Math.min(W - w / 2 - 2, x));
  c.fillStyle = bg;
  rr(c, x - w / 2, y - h / 2, w, h, h / 2); c.fill();
  c.fillStyle = fg;
  c.fillText(txt, x, y + 0.5);
}

function create(canvas, course, opt) {
  opt = opt || {};
  const watch = !!opt.watch;
  const ctx = canvas.getContext('2d');
  const dpr = Math.min(2, root.devicePixelRatio || 1);
  canvas.width = W * dpr;
  canvas.height = H * dpr;
  ctx.scale(dpr, dpr);

  const st = newState(course);
  const laneW = ROAD_W / course.lanes;
  const laneX = l => ROAD_X + laneW * (l + 0.5);
  const emit = (name, v) => { if (opt.on) opt.on(name, v); };
  const top = course.speed * 1.3 * course.boost[0];
  let running = false, dead = false, raf = 0, timer = 0, last = 0, acc = 0;
  let carX = laneX(st.lane), shake = 0, banner = '', bannerT = 0, flash = 0;
  let cell = CELL, cam = 0, snap = true;    // 화면 한 칸의 크기(px) · 기준선에 놓인 코스 위치
  const anchor = watch ? 96 : CAR_Y;        // 기준선의 화면 세로 — 달리는 화면은 내 차, 중계는 선두
  const rivals = new Map();                 // 참가자 순번 → 상대 차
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

  /**
   * 서버가 알려 준 상대들 — [{ id, name, color, d(거리), lane, done, on }]. 알려 올 때마다 통째로 넘긴다.
   * 직전 소식과의 차이로 속도를 어림해 두었다가, 다음 소식이 올 때까지 그 속도로 이어 간다.
   */
  function setRivals(list) {
    const now = performance.now(), seen = new Set();
    (list || []).forEach(r => {
      seen.add(r.id);
      let e = rivals.get(r.id);
      if (!e) { e = { id: r.id, d: r.d, at: now, v: r.d > 0 ? course.speed : 0, pos: r.d, x: laneX(r.lane) }; rivals.set(r.id, e); }
      const dt = (now - e.at) / 1000;
      if (r.d > e.d) { if (dt > 0.05) e.v = e.v * 0.4 + Math.min(top, (r.d - e.d) / dt) * 0.6; e.d = r.d; e.at = now; }
      else if (dt > 1.3) { e.v = 0; e.at = now; }      // 한동안 그대로다 — 멈춘 것으로 본다
      e.name = r.name; e.color = r.color; e.lane = r.lane; e.done = !!r.done; e.on = !!r.on;
      if (e.done) e.d = course.len;
    });
    rivals.forEach((e, id) => { if (!seen.has(id)) rivals.delete(id); });
  }

  function moveRivals(dt) {
    const now = performance.now();
    rivals.forEach(e => {
      const target = e.done ? course.len : Math.min(course.len, e.d + e.v * Math.min(1, (now - e.at) / 1000));
      e.pos += (target - e.pos) * Math.min(1, dt * 5);
      e.x += (laneX(e.lane) - e.x) * Math.min(1, dt * 10);
    });
  }

  /** 중계 — 선두를 위쪽에 두고, 뒤따르는 차가 들어오게 물러난다(너무 벌어지면 44칸까지만) */
  function aimCamera(dt) {
    if (!watch) { cam = st.pos; return; }
    let lead = 0, tail = Infinity, any = false;
    rivals.forEach(e => { if (e.done || !e.on) return; any = true; lead = Math.max(lead, e.pos); tail = Math.min(tail, e.pos); });
    if (!any) { lead = 0; rivals.forEach(e => { lead = Math.max(lead, e.pos); }); tail = lead; }
    const span = Math.max(9, Math.min(46, lead - Math.max(tail, lead - 44) + 6));
    const want = Math.max(9, Math.min(CELL, (H - anchor - 30) / span));
    if (snap && rivals.size) { snap = false; cam = lead; cell = want; return; }   // 처음에는 바로 그 자리로
    cam += (lead - cam) * Math.min(1, dt * 3);
    cell += (want - cell) * Math.min(1, dt * 1.5);
  }

  /** dt 는 효과용(길어도 0.05초), real 은 실제로 흐른 시간 — 화면이 드물게 그려져도 상대 차·카메라는 제때 따라간다 */
  function draw(dt, real) {
    moveRivals(real || dt);
    aimCamera(real || dt);
    const s = cell / CELL;
    const y = p => anchor - (p - cam) * cell;            // 코스 위치 → 화면 세로
    const pMin = cam - (H - anchor) / cell - 1, pMax = cam + anchor / cell + 1;
    ctx.save();
    if (shake > 0) { ctx.translate((Math.random() - 0.5) * 9 * shake / 0.35, 0); shake = Math.max(0, shake - dt); }

    // 풀밭
    ctx.fillStyle = '#3f9d57';
    ctx.fillRect(0, 0, W, H);
    ctx.fillStyle = 'rgba(255,255,255,.07)';
    for (let k = Math.floor(pMin / 4); k <= pMax / 4; k++) {
      const gy = y(k * 4);
      ctx.fillRect(0, gy - cell * 2, ROAD_X - 8, cell * 2);
      ctx.fillRect(ROAD_X + ROAD_W + 8, gy - cell * 2, ROAD_X, cell * 2);
    }
    // 길 — 구간마다 바닥이 다르다
    ctx.fillStyle = '#3a3f4b';
    ctx.fillRect(ROAD_X, 0, ROAD_W, H);
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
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
        ctx.lineWidth = Math.max(1.5, 3 * s);
        for (let p = Math.ceil(Math.max(z[0], pMin) / 2) * 2; p < Math.min(z[1], pMax); p += 2) {
          const cy = y(p);
          ctx.beginPath(); ctx.moveTo(W / 2 - 26, cy + 10 * s); ctx.lineTo(W / 2, cy - 8 * s); ctx.lineTo(W / 2 + 26, cy + 10 * s); ctx.stroke();
        }
      }
      if (z[2] === 'mud') {             // 웅덩이
        ctx.fillStyle = 'rgba(40,24,10,.35)';
        for (let p = z[0] + 1; p < z[1]; p += 3) {
          if (p < pMin || p > pMax) continue;
          ctx.beginPath(); ctx.ellipse(ROAD_X + ((p * 53) % (ROAD_W - 60)) + 30, y(p), 22, Math.max(3, 9 * s), 0, 0, 7); ctx.fill();
        }
      }
      if (watch && cell < 30) {         // 멀리서 볼 때는 구간 이름을 길에 적어 둔다
        ctx.fillStyle = 'rgba(255,255,255,.5)';
        ctx.font = `700 12px ${TEXT}`;
        const ty = Math.max(y0 + 12, Math.min(y1 - 10, (y0 + y1) / 2));
        if (ty > 8 && ty < H - 8) ctx.fillText(zc.name, W / 2, ty);
      }
    }
    // 연석(빨강·하양) · 차선
    for (let k = Math.floor(pMin); k <= pMax; k++) {
      const ky = y(k + 1);
      ctx.fillStyle = k % 2 ? '#e8553e' : '#fff';
      ctx.fillRect(ROAD_X - 8, ky, 8, cell + 1);
      ctx.fillRect(ROAD_X + ROAD_W, ky, 8, cell + 1);
      if (k % 2 === 0) {
        ctx.fillStyle = 'rgba(255,255,255,.55)';
        for (let l = 1; l < course.lanes; l++) ctx.fillRect(ROAD_X + laneW * l - 2, ky + 8 * s, 4, cell - 16 * s);
      }
    }
    // 출발선 · 결승선(바둑판)
    const checker = (p, rows) => {
      const cy = y(p);
      if (cy < -40 || cy > H + 40) return;
      const q = ROAD_W / 14;
      for (let r = 0; r < rows; r++) for (let c = 0; c < 14; c++) {
        ctx.fillStyle = (r + c) % 2 ? '#fff' : '#16181d';
        ctx.fillRect(ROAD_X + c * q, cy - (r + 1) * q, q + 0.5, q + 0.5);
      }
    };
    checker(0.4, 1);
    checker(course.len, 2);

    // 장애물 · 부스터
    const items = course.items;
    for (let i = 0; i < items.length; i++) {
      const it = items[i], iy = y(it[0]);
      if (iy < -40) break;
      if (iy > H + 40 || st.used[i]) continue;
      const ix = laneX(it[1]);
      if (it[2] === 'b') {
        const pulse = 1 + Math.sin(performance.now() / 120) * 0.08;
        ctx.fillStyle = 'rgba(255,214,90,.28)';
        ctx.beginPath(); ctx.arc(ix, iy, Math.max(7, 22 * s) * pulse, 0, 7); ctx.fill();
        ctx.fillStyle = '#ffd43b';
        ctx.beginPath(); ctx.arc(ix, iy, Math.max(5, 15 * s), 0, 7); ctx.fill();
        if (s > 0.5) { ctx.font = `${Math.round(18 * s)}px ${EMOJI}`; ctx.fillText('⚡', ix, iy + 1); }
      } else {
        ctx.fillStyle = 'rgba(0,0,0,.28)';
        ctx.beginPath(); ctx.ellipse(ix, iy + 15 * s, 18 * s, 6 * s, 0, 0, 7); ctx.fill();
        ctx.font = `${Math.max(11, Math.round(32 * s))}px ${EMOJI}`;
        ctx.fillText(OBST[(i * 7 + it[1]) % OBST.length], ix, iy);
      }
    }

    // 상대 차 — 달리는 화면에서는 가까운 여섯 대만 반투명하게(이름표는 넷), 중계에서는 보이는 차 모두
    const shown = [];
    rivals.forEach(e => { if (!e.on && !e.done) return; const ry = y(e.pos); if (ry > -40 && ry < H + 40) shown.push(e); });
    shown.sort((a, b) => Math.abs(a.pos - cam) - Math.abs(b.pos - cam));
    const cars = watch ? shown : shown.slice(0, 6);
    const ks = Math.max(0.42, Math.min(1, s));
    for (let i = cars.length - 1; i >= 0; i--) {
      const e = cars[i];
      ctx.save();
      ctx.globalAlpha = watch ? 1 : 0.5;
      ctx.translate(e.x, y(e.pos));
      ctx.rotate(Math.max(-0.22, Math.min(0.22, (laneX(e.lane) - e.x) / 60)));
      drawCar(ctx, e.color, ks);
      ctx.restore();
    }
    cars.forEach((e, i) => {
      if (!watch && i >= 4) return;
      const ry = y(e.pos), up = ry - 40 * ks > 14;
      ctx.globalAlpha = watch ? 1 : 0.85;
      pill(ctx, e.name, e.x, up ? ry - 40 * ks : ry + 42 * ks, watch ? 11 : 10.5, 'rgba(11,16,40,.78)', '#fff');
      ctx.globalAlpha = 1;
    });

    // 내 차 — 칸을 옮기면 미끄러지듯 따라간다
    if (!watch) {
      const tx = laneX(st.lane);
      carX += (tx - carX) * Math.min(1, dt * 18);
      const lean = Math.max(-0.22, Math.min(0.22, (tx - carX) / 60));
      if (st.boost > 0 && st.stun <= 0) {                    // 불꽃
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
        drawCar(ctx, opt.color || '#1c5de5', 1);
        ctx.restore();
      }
      for (let i = sparks.length - 1; i >= 0; i--) {
        const p = sparks[i];
        p.x += p.vx * dt; p.y += p.vy * dt; p.vy += 500 * dt; p.a -= dt;
        if (p.a <= 0) { sparks.splice(i, 1); continue; }
        ctx.fillStyle = `rgba(255,${180 + Math.floor(Math.random() * 60)},60,${Math.min(1, p.a * 2)})`;
        ctx.fillRect(p.x, p.y, 4, 4);
      }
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
    rivals.forEach(e => { if (!e.on && !e.done) return; ctx.fillStyle = e.color; ctx.beginPath(); ctx.arc(bx, py(e.pos / course.len), 3.5, 0, 7); ctx.fill(); });
    if (!watch) {
      ctx.fillStyle = '#ffd43b';
      const my = py(st.pos / course.len);
      ctx.beginPath(); ctx.moveTo(bx - 10, my); ctx.lineTo(bx + 1, my - 6); ctx.lineTo(bx + 1, my + 6); ctx.fill();
    }

    // 앞차 · 뒤차까지의 거리 — 화면 밖에 있어도 누가 얼마나 떨어져 있는지 안다
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    if (!watch && (running || st.done)) {
      let ahead = null, behind = null;
      rivals.forEach(e => {
        if (!e.on && !e.done) return;
        if (e.pos > st.pos) { if (!ahead || e.pos < ahead.pos) ahead = e; }
        else if (!behind || e.pos > behind.pos) behind = e;
      });
      if (rivals.size && !st.done) {
        if (ahead) pill(ctx, `▲ ${ahead.name} ${ahead.done ? '완주' : '+' + Math.max(1, Math.round(ahead.pos - st.pos)) + 'm'}`, W / 2 - 8, 20, 11.5, 'rgba(11,16,40,.8)', '#fff');
        else pill(ctx, '🥇 선두로 달리는 중', W / 2 - 8, 20, 11.5, 'rgba(255,209,102,.95)', '#5b3d00');
        if (behind) pill(ctx, `▼ ${behind.name} -${Math.max(1, Math.round(st.pos - behind.pos))}m`, W / 2 - 8, H - 18, 11.5, 'rgba(11,16,40,.8)', '#fff');
      }
    }

    // 구간 알림
    if (bannerT > 0) {
      bannerT -= dt;
      ctx.globalAlpha = Math.min(1, bannerT * 2);
      ctx.font = `700 17px ${TEXT}`;
      const bw = Math.min(W - 60, ctx.measureText(banner).width + 44);
      ctx.fillStyle = 'rgba(11,16,40,.82)';
      rr(ctx, W / 2 - bw / 2, 58, bw, 38, 19); ctx.fill();
      ctx.fillStyle = '#fff';
      ctx.fillText(banner, W / 2, 78);
      ctx.globalAlpha = 1;
    }
  }

  let lastDraw = performance.now();
  function frame(t) {
    if (dead) return;
    advance();
    const real = Math.max(0.001, Math.min(1.5, (t - lastDraw) / 1000));
    lastDraw = t;
    draw(Math.min(0.05, real), real);
    if (opt.onFrame) opt.onFrame(st);
    raf = requestAnimationFrame(frame);
  }
  raf = requestAnimationFrame(frame);
  timer = setInterval(advance, 250);   // 탭이 가려지면 그리기(rAF)가 멈춘다 — 계산은 이쪽이 이어 간다
  draw(0.016);

  return {
    state: st,
    watch,
    get running() { return running; },
    start() { if (watch || st.done || running) return; running = true; last = performance.now(); acc = 0; },
    left() { if (running && move(course, st, -1)) emit('move'); },
    right() { if (running && move(course, st, 1)) emit('move'); },
    setRivals,
    destroy() { dead = true; running = false; cancelAnimationFrame(raf); clearInterval(timer); },
  };
}

const api = { newState, step, move, speedAt, zoneAt, create, STEP, W, H };
if (typeof module !== 'undefined' && module.exports) module.exports = api;
else root.BV_DASH = api;
})(typeof window !== 'undefined' ? window : globalThis);
