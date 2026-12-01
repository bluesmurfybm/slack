/* BlueVegas 박 터트리기 — 계산과 그리기. 서버와 잇는 일은 static/play.js 가 한다.
 *
 *   BV_BAK.sim(course, t, a10, p, path)   콩주머니 하나를 끝까지 날려 본다. lib/bak.php 의 bv_bak_sim 과 줄 단위로 같다 —
 *                                         한쪽을 고치면 다른 쪽도 고친다(tests/bak_test.js 가 둘을 견준다).
 *   BV_BAK.create(canvas, course, opt)    박 하나를 그리는 판. opt.watch 면 구경용(던지지 못한다).
 *
 * 던지기는 각도(a10 — 0.1도)와 세기(p — 0~100) 둘뿐이다. 둘 다 던질 때마다 새로 맞춰야 한다:
 *   세기 — 누르고 있는 동안 차오른다(끝까지 차면 도로 내려간다). 떼는 순간의 값으로 던진다. 세게 던지려면 그만큼 오래 모아야 한다.
 *   각도 — 화면을 누르면 누른 쪽을 향한다. 던지고 나면 손이 반동으로 조금 틀어져서, 같은 각도로 잇달아 던질 수 없다.
 * opt.mini 면 박만 크게 잘라 보여 주는 작은 판이다(던지는 사람 화면 구석에 상대 팀 박을 띄우는 데 쓴다).
 * 맞았는지·얼마나 깎이는지는 여기서도 계산하지만(바로 보여 주려고) 박의 체력은 서버가 준 값만 그린다.
 */
(function (root) {
'use strict';

const DT = 1 / 120;
const MAX_STEPS = 480;

function segAt(C, t) {
  const i = Math.floor(Math.max(0, t) / 1000 / C.seg);
  return C.segs[Math.min(i, C.segs.length - 1)];
}

/** path 를 주면 걸음마다의 자리를 [x, y, x, y, …] 로 담는다 */
function sim(C, t, a10, p, path) {
  const sg = segAt(C, t), wind = sg[0], lift = sg[1];
  const ang = a10 * Math.PI / 1800;
  const v = C.vmin + (C.vmax - C.vmin) * p / 100;
  let vx = v * Math.cos(ang);
  let vy = -v * Math.sin(ang);
  let x = C.x0;
  let y = C.y0;
  const cx = C.cx;
  const cy = C.cy + lift;
  const rr = C.r + C.bag;
  let i;
  for (i = 1; i <= MAX_STEPS; i++) {
    vx += wind * DT;
    vy += C.g * DT;
    x += vx * DT;
    y += vy * DT;
    if (path) path.push(x, y);
    const dx = cx - x;
    const dy = cy - y;
    if (dx * dx + dy * dy <= rr * rr) {
      const speed = Math.sqrt(vx * vx + vy * vy);
      const off = speed > 0 ? Math.abs(vx * dy - vy * dx) / speed / rr : 1;
      const acc = Math.max(0, 1 - off);
      const spd = Math.min(1, speed / 800);
      const dmg = Math.max(1, Math.round(C.max_dmg * (0.2 + 0.8 * acc * acc) * (0.3 + 0.7 * spd)));
      return { hit: true, dmg, acc, spd, steps: i };
    }
    if (y > C.h + 20 || x < -40 || x > C.w + 40) break;
  }
  return { hit: false, dmg: 0, acc: 0, spd: 0, steps: i };
}

/** 그 세기로 가장 정통으로 맞는 각도(없으면 null) — 화면 없는 참가자의 콩주머니를 그럴듯하게 날리는 데 쓴다 */
function solve(C, t, p) {
  let best = null, bestAcc = -1;
  for (let a = C.amin; a <= C.amax; a += 5) {
    const r = sim(C, t, a, p);
    if (r.hit && r.acc > bestAcc) { bestAcc = r.acc; best = a; }
  }
  return best;
}

const COLORS5 = ['#e8553e', '#2f6fed', '#f2b632', '#12a071', '#ffffff', '#b06be0'];   // 오색 색종이(와 보라)

function create(canvas, C, opt) {
  opt = opt || {};
  const ctx = canvas.getContext('2d');
  const W = C.w, H = C.h;
  const mini = !!opt.mini;
  const watch = !!opt.watch || mini;
  const color = opt.color || '#2f6fed';
  const VW = mini ? 140 : W, VH = mini ? 140 : H;   // 캔버스의 크기(작은 판은 박 둘레만 잘라 보여 준다)
  const CHARGE = C.charge || 1100;                  // 세기가 0 에서 끝까지 차는 데 걸리는 ms
  let dpr = 1;
  function fit() {
    dpr = Math.min(2.5, (root.devicePixelRatio || 1));
    canvas.width = Math.round(VW * dpr);
    canvas.height = Math.round(VH * dpr);
  }
  fit();

  const S = {
    a10: 640, p: 0,           // 겨눈 각도 · 방금 던진(또는 모으는 중인) 세기
    charge: 0,                // 세기를 모으기 시작한 때(이 화면의 시계). 0 이면 모으는 중이 아니다
    on: false,                // 던질 수 있는가(시작 뒤 ~ 끝 전)
    hp: 1, hpShow: 1,         // 남은 체력 비율(서버 값) · 화면에 그리는 값(부드럽게 따라간다)
    liftShow: 0,              // 박 높이(구간이 바뀌면 부드럽게 옮긴다)
    segIdx: -1,
    lastT: -1e9,              // 마지막으로 던진 때(판 시계 ms) — 서버에 알리는 값. 뒤로 가지 않는다
    lastAt: -1e9,             // 마지막으로 던진 때(이 화면의 시계) — 다시 던질 수 있는지는 이것으로 본다
    bags: [], fx: [], bits: [],
    shake: 0,
    burstAt: 0, burstText: '',
    drag: false,
    stats: { n: 0, hits: 0 },
  };
  let clock0 = null;          // performance.now() 기준으로 판이 시작한 때
  let raf = 0, dead = false, lastFrame = 0;

  const now = () => (root.performance ? performance.now() : Date.now());
  const gameT = () => (clock0 == null ? 0 : Math.max(0, now() - clock0));
  const emit = (name, v) => { if (opt.on) { try { opt.on(name, v); } catch (e) { /* 소리 하나 못 내도 놀이는 계속된다 */ } } };

  /* ---------- 던지기 ---------- */

  function clampAim() {
    S.a10 = Math.max(C.amin, Math.min(C.amax, Math.round(S.a10)));
    S.p = Math.max(0, Math.min(100, Math.round(S.p)));
    if (opt.onAim) opt.onAim(S.a10, S.p);
  }

  /** 모으는 중인 세기 — 0 에서 100 까지 찼다가 도로 0 으로 내려가기를 되풀이한다. 너무 오래 쥐고 있으면 약해진다. */
  function chargeP() {
    if (!S.charge) return 0;
    const u = ((now() - S.charge) / CHARGE) % 2;
    return Math.round((u <= 1 ? u : 2 - u) * 100);
  }
  /** 서버가 받아 주는 던지기 간격(ms) — 세게 던질수록 길다. lib/bak.php 의 bv_bak_gap 과 같다. */
  function gap(p) { return C.cool + p / 100 * CHARGE * 0.4; }

  function charge() {
    if (watch || !S.on || S.burstAt || S.charge) return false;
    S.charge = now();
    emit('charge');
    return true;
  }
  function release() {
    if (!S.charge) return false;
    S.p = chargeP();
    S.charge = 0;
    const done = throwNow();
    if (!done) { S.p = 0; clampAim(); }
    return done;
  }
  function cancelCharge() { S.charge = 0; S.drag = false; }

  function coolLeft() { return Math.max(0, (C.cool + 150) - (now() - S.lastAt)); }

  function throwNow() {
    if (watch || !S.on || S.burstAt || coolLeft() > 0) return false;
    // 판 시계는 서버에 맞추다 보면 조금 뒤로 갈 수 있다 — 던진 때는 늘 앞의 것보다 뒤가 되게 한다(서버가 간격을 본다)
    const t = Math.max(Math.round(gameT()), Math.ceil(S.lastT + gap(S.p)) + 1);
    const path = [];
    const r = sim(C, t, S.a10, S.p, path);
    S.lastT = t;
    S.lastAt = now();
    S.stats.n++;
    S.bags.push({ path, r, t, a10: S.a10, p: S.p, born: now(), mine: true, color: '#fff' });
    emit('throw', S.p);
    // 반동 — 손이 조금 틀어진다. 다음에는 다시 겨눠야 한다
    const rc = C.recoil || [30, 60];
    S.a10 += (Math.random() < 0.5 ? -1 : 1) * (rc[0] + Math.random() * (rc[1] - rc[0]));
    clampAim();
    return true;
  }

  /** 남이 던진 것 — 조금 늦게, 흐리게 그린다. a10 이 0 이면 화면 없는 참가자다(그럴듯한 길을 지어낸다). */
  function ghost(t, a10, p, dmg, col) {
    if (S.burstAt) return;
    if (!a10) {
      p = 62 + Math.floor(Math.random() * 30);
      const a = solve(C, t, p);
      if (a == null) return;
      a10 = dmg ? a + Math.round((Math.random() - 0.5) * 30) : a + (Math.random() < 0.5 ? -75 : 80);
    }
    const path = [];
    const r = sim(C, t, a10, p, path);
    if (S.bags.length > 40) return;
    S.bags.push({ path, r: { hit: r.hit && dmg > 0, dmg, acc: r.acc, spd: r.spd, steps: r.steps }, t, born: now(), mine: false, color: col || '#ffe08a' });
  }

  function land(b) {
    const i = Math.min(b.path.length / 2 - 1, b.r.steps - 1);
    const x = b.path[i * 2], y = b.path[i * 2 + 1];
    if (b.r.hit) {
      S.shake = Math.max(S.shake, 0.25 + b.r.dmg / C.max_dmg * 0.5);
      const strong = b.r.dmg >= C.max_dmg * 0.7;
      if (b.mine) {
        S.stats.hits++;
        S.fx.push({ kind: 'num', x, y: y - 6, born: now(), txt: '-' + b.r.dmg, big: strong,
                    sub: b.r.acc >= 0.85 ? '정통!' : b.r.acc >= 0.5 ? '명중' : '빗맞음' });
      }
      S.fx.push({ kind: 'star', x, y, born: now(), big: strong });
      for (let k = 0; k < (strong ? 9 : 4); k++) spawnBit(x, y, 0.6);
      emit(b.mine ? (strong ? 'smash' : 'hit') : 'thud', b.r);
    } else if (b.mine) emit('miss');
    if (b.mine && opt.onLand) opt.onLand({ t: b.t, a10: b.a10, p: b.p, hit: b.r.hit, dmg: b.r.dmg });
  }

  function spawnBit(x, y, power) {
    if (S.bits.length > 260) return;
    const a = Math.random() * Math.PI * 2, v = (60 + Math.random() * 220) * power;
    S.bits.push({ x, y, vx: Math.cos(a) * v, vy: Math.sin(a) * v - 120 * power, rot: Math.random() * 6, vr: (Math.random() - 0.5) * 12,
                  c: COLORS5[Math.floor(Math.random() * COLORS5.length)], s: 3 + Math.random() * 4, born: now(), life: 1400 + Math.random() * 1400 });
  }

  /* ---------- 그리기 ---------- */

  function gourdY() { return C.cy + S.liftShow; }

  function drawScene(t) {
    // 하늘 · 만국기 · 운동장
    const sky = ctx.createLinearGradient(0, 0, 0, H);
    sky.addColorStop(0, '#7cc4ff'); sky.addColorStop(0.72, '#d5efff'); sky.addColorStop(0.72, '#e9c98b'); sky.addColorStop(1, '#d9b06d');
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, W, H);
    ctx.fillStyle = 'rgba(255,255,255,.85)';
    [[40, 70, 1], [250, 40, 0.8], [150, 110, 0.6]].forEach(c => {
      ctx.beginPath(); ctx.ellipse(c[0], c[1], 34 * c[2], 12 * c[2], 0, 0, 7); ctx.ellipse(c[0] + 22 * c[2], c[1] - 8 * c[2], 22 * c[2], 11 * c[2], 0, 0, 7); ctx.fill();
    });
    ctx.strokeStyle = 'rgba(40,60,90,.45)'; ctx.lineWidth = 1;
    ctx.beginPath(); ctx.moveTo(0, 32); ctx.quadraticCurveTo(W / 2, 56, W, 28); ctx.stroke();
    for (let i = 0; i < 11; i++) {
      const u = (i + 0.5) / 11, x = u * W, y = (1 - u) * (1 - u) * 32 + 2 * (1 - u) * u * 56 + u * u * 28;
      ctx.fillStyle = COLORS5[i % 4];
      ctx.beginPath(); ctx.moveTo(x - 7, y); ctx.lineTo(x + 7, y); ctx.lineTo(x, y + 13); ctx.closePath(); ctx.fill();
    }
    ctx.strokeStyle = 'rgba(255,255,255,.75)'; ctx.lineWidth = 3;
    ctx.beginPath(); ctx.ellipse(W / 2, H * 0.72 + 70, W * 0.62, 46, 0, Math.PI, Math.PI * 2); ctx.stroke();
  }

  function drawPole() {
    const gy = gourdY(), px = C.cx + 78, top = gy - C.r - 34;
    ctx.strokeStyle = '#7a5a34'; ctx.lineWidth = 7; ctx.lineCap = 'round';
    ctx.beginPath(); ctx.moveTo(px, H * 0.72 + 30); ctx.lineTo(px, top); ctx.stroke();
    ctx.lineWidth = 5;
    ctx.beginPath(); ctx.moveTo(px, top); ctx.lineTo(C.cx, top); ctx.stroke();
    ctx.strokeStyle = '#5b4a36'; ctx.lineWidth = 2;
    ctx.beginPath(); ctx.moveTo(C.cx, top); ctx.lineTo(C.cx, gy - C.r + 2); ctx.stroke();
  }

  /** 박 — 두 쪽을 이어 붙인 공. 체력이 줄수록 가운데 이음매가 뜯기고 벌어진다. */
  function drawGourd(t) {
    const gy = gourdY(), R = C.r, hp = S.hpShow;
    const weak = 1 - hp;                                   // 0 멀쩡 ~ 1 터지기 직전
    const burstK = S.burstAt ? Math.min(1, (t - S.burstAt) / 600) : 0;
    const wob = S.shake > 0 ? Math.sin(t / 28) * S.shake * 7 : (weak > 0.7 && !S.burstAt ? Math.sin(t / 90) * (weak - 0.7) * 8 : 0);
    const gap = burstK ? 0 : Math.max(0, weak - 0.45) * 12;   // 이음매가 벌어진 너비
    const open = burstK * 1.15;                               // 터지면 두 쪽이 위를 축으로 벌어진다

    if (S.burstAt) drawBanner(t, gy);

    for (const side of [-1, 1]) {
      ctx.save();
      ctx.translate(C.cx + wob, gy - R);
      ctx.rotate(side * open);
      ctx.translate(side * gap / 2, R);
      ctx.beginPath();
      ctx.arc(0, 0, R, side < 0 ? Math.PI / 2 : -Math.PI / 2, side < 0 ? Math.PI * 1.5 : Math.PI / 2);
      ctx.closePath();
      const g = ctx.createRadialGradient(-R * 0.35, -R * 0.4, R * 0.1, 0, 0, R * 1.05);
      g.addColorStop(0, '#fff'); g.addColorStop(0.25, side < 0 ? color : '#fff6e0'); g.addColorStop(1, side < 0 ? shade(color, -0.35) : '#d9c9a3');
      ctx.fillStyle = g;
      ctx.fill();
      ctx.strokeStyle = 'rgba(40,30,20,.55)'; ctx.lineWidth = 1.5; ctx.stroke();
      if (burstK) {   // 속이 보인다
        ctx.fillStyle = 'rgba(60,40,20,.5)';
        ctx.beginPath(); ctx.ellipse(0, 0, 5, R - 3, 0, 0, 7); ctx.fill();
      }
      ctx.restore();
    }
    if (burstK) return;

    // 이음매 — 테이프와 실밥. 약해질수록 실밥이 끊기고 금이 간다
    ctx.save();
    ctx.translate(C.cx + wob, gy);
    if (gap > 0.5) { ctx.fillStyle = 'rgba(30,20,10,.7)'; ctx.fillRect(-gap / 2, -R + 2, gap, R * 2 - 4); }
    ctx.strokeStyle = weak < 0.25 ? '#c9a24a' : '#a8843a';
    ctx.lineWidth = 6 - weak * 3;
    ctx.globalAlpha = 1 - weak * 0.75;
    ctx.beginPath(); ctx.moveTo(0, -R + 1); ctx.lineTo(0, R - 1); ctx.stroke();
    ctx.globalAlpha = 1;
    const stitches = 9, cut = Math.round(weak * stitches * 1.05);
    for (let i = 0; i < stitches; i++) {
      const y = -R + 8 + i * (R * 2 - 16) / (stitches - 1);
      const gone = ((i * 5) % stitches) < cut;             // 끊기는 차례는 늘 같다(깜박이지 않게)
      ctx.strokeStyle = gone ? 'rgba(60,40,20,.55)' : '#fff';
      ctx.lineWidth = 2;
      ctx.beginPath();
      if (gone) { ctx.moveTo(-7 - gap / 2, y - 2); ctx.lineTo(-3 - gap / 2, y + 1); ctx.moveTo(3 + gap / 2, y - 1); ctx.lineTo(7 + gap / 2, y + 2); }
      else { ctx.moveTo(-6 - gap / 2, y); ctx.lineTo(6 + gap / 2, y); }
      ctx.stroke();
    }
    // 금 — 이음매에서 번져 나간다
    const cracks = [[-1, -0.55, -0.5, -0.3], [1, -0.2, 0.55, -0.45], [-1, 0.25, -0.6, 0.5], [1, 0.5, 0.45, 0.72], [-1, 0.7, -0.35, 0.86], [1, -0.72, 0.4, -0.8]];
    ctx.strokeStyle = 'rgba(40,25,10,.75)'; ctx.lineWidth = 1.4;
    cracks.forEach((c, i) => {
      const k = Math.max(0, Math.min(1, weak * 6.5 - i));   // 하나씩 차례로 자란다
      if (!k) return;
      const x1 = c[0] * gap / 2, y1 = c[1] * R, x2 = x1 + c[2] * R * k, y2 = y1 + (c[3] - c[1]) * R * k;
      ctx.beginPath(); ctx.moveTo(x1, y1); ctx.lineTo((x1 + x2) / 2 + 3, (y1 + y2) / 2 - 4); ctx.lineTo(x2, y2); ctx.stroke();
    });
    ctx.restore();
  }

  /** 현수막 — 박 속에서 아래로 풀려 내려온다. 글귀는 세로로 적는다. */
  function drawBanner(t, gy) {
    const k = Math.max(0, Math.min(1, (t - S.burstAt - 250) / 1100));
    if (!k) return;
    const text = Array.from(S.burstText || '축 승리').filter(ch => ch !== ' ');
    const bw = 54, full = Math.min(H - gy - 30, Math.max(150, text.length * 26 + 44));
    const len = full * (1 - Math.pow(1 - k, 3));
    const sway = Math.sin(t / 420) * 5 * k;
    ctx.save();
    ctx.translate(C.cx, gy - 6);
    ctx.fillStyle = '#7a5a34'; ctx.fillRect(-bw / 2 - 5, -4, bw + 10, 7);
    ctx.beginPath();
    ctx.moveTo(-bw / 2, 0); ctx.lineTo(bw / 2, 0);
    ctx.quadraticCurveTo(bw / 2 + sway, len / 2, bw / 2 + sway * 1.6, len);
    ctx.lineTo(sway * 1.6, len - 14); ctx.lineTo(-bw / 2 + sway * 1.6, len);
    ctx.quadraticCurveTo(-bw / 2 + sway, len / 2, -bw / 2, 0);
    ctx.closePath();
    ctx.fillStyle = '#fffdf4'; ctx.fill();
    ctx.strokeStyle = '#d6342a'; ctx.lineWidth = 3; ctx.stroke();
    ctx.clip();
    const fs = Math.max(12, Math.min(26, (full - 50) / text.length));
    ctx.fillStyle = '#c0261d';
    ctx.font = `900 ${fs}px Pretendard, "Malgun Gothic", sans-serif`;
    ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
    text.forEach((ch, i) => {
      const y = 22 + (i + 0.5) * ((full - 50) / text.length);
      ctx.fillText(ch, sway * 1.6 * (y / full), y);
    });
    ctx.restore();
  }

  function drawThrower(t) {
    // 바구니와 겨눈 길
    ctx.fillStyle = '#b07a3c';
    ctx.beginPath(); ctx.moveTo(C.x0 - 26, C.y0 + 14); ctx.lineTo(C.x0 + 26, C.y0 + 14); ctx.lineTo(C.x0 + 19, C.y0 + 40); ctx.lineTo(C.x0 - 19, C.y0 + 40); ctx.closePath(); ctx.fill();
    ctx.strokeStyle = '#8a5a26'; ctx.lineWidth = 2; ctx.stroke();
    for (let i = 0; i < 4; i++) { ctx.fillStyle = ['#e8553e', '#2f6fed', '#fff', '#f2b632'][i]; ctx.beginPath(); ctx.arc(C.x0 - 15 + i * 10, C.y0 + 14, 6, Math.PI, 0); ctx.fill(); }
    if (watch) return;

    const ready = S.on && !S.burstAt;
    const pw = chargeP();
    const path = [];
    const r = sim(C, gameT(), S.a10, pw, path);
    // 모으는 동안에만 날아갈 길을 보여 준다. 쉬고 있을 때는 어느 쪽을 겨눴는지만 짧게
    const shown = S.charge ? Math.floor(Math.min(path.length / 2, r.steps) * C.guide) : 0;
    if (!S.charge) {
      const a = S.a10 * Math.PI / 1800;
      ctx.strokeStyle = ready ? 'rgba(20,45,95,.6)' : 'rgba(20,45,95,.25)'; ctx.lineWidth = 2.5; ctx.setLineDash([5, 6]);
      ctx.beginPath(); ctx.moveTo(C.x0 + Math.cos(a) * 24, C.y0 - Math.sin(a) * 24); ctx.lineTo(C.x0 + Math.cos(a) * 92, C.y0 - Math.sin(a) * 92); ctx.stroke();
      ctx.setLineDash([]);
    }
    // 겨눈 길 — 하늘이 밝아 흰 점만으로는 안 보인다. 짙은 테두리를 두른다
    ctx.fillStyle = ready ? '#fff' : 'rgba(255,255,255,.45)';
    ctx.strokeStyle = ready ? 'rgba(20,45,95,.7)' : 'rgba(20,45,95,.25)'; ctx.lineWidth = 1.2;
    for (let i = 5; i < shown; i += 6) {
      ctx.beginPath(); ctx.arc(path[i * 2], path[i * 2 + 1], i % 12 === 5 ? 3.2 : 2.4, 0, 7); ctx.fill(); ctx.stroke();
    }
    if (C.guide >= 1 && r.hit && ready && S.charge) {   // 쉬움 — 지금 떼면 맞을 자리를 짚어 준다
      ctx.strokeStyle = 'rgba(20,45,95,.85)'; ctx.lineWidth = 2;
      const x = path[(r.steps - 1) * 2], y = path[(r.steps - 1) * 2 + 1];
      ctx.beginPath(); ctx.arc(x, y, 7 + Math.sin(t / 130) * 1.5, 0, 7); ctx.stroke();
    }
    // 손에 든 콩주머니 — 다시 던질 수 있을 때까지 차오른다
    const cool = coolLeft() / (C.cool + 150);
    const ang = S.a10 * Math.PI / 1800, hx = C.x0 + Math.cos(ang) * 16, hy = C.y0 - Math.sin(ang) * 16;
    ctx.strokeStyle = 'rgba(255,255,255,.9)'; ctx.lineWidth = 4; ctx.lineCap = 'round';
    ctx.beginPath(); ctx.moveTo(C.x0, C.y0 + 6); ctx.lineTo(hx, hy); ctx.stroke();
    drawBag(hx, hy, (1 - cool * 0.55) * (1 + pw / 260), '#fff', ready && cool === 0 ? 1 : 0.5);
    // 세기 막대 — 누르고 있는 동안 차오르고, 끝까지 차면 도로 내려간다
    const gx = 12, gy = H - 196, gh = 150;
    ctx.fillStyle = 'rgba(15,25,50,.55)';
    roundRect(gx, gy, 16, gh, 8); ctx.fill();
    if (pw > 0) {
      const fh = Math.max(8, (gh - 4) * pw / 100);
      ctx.fillStyle = pw >= 85 ? '#ff6b5e' : pw >= 55 ? '#ffd166' : '#3ddc97';
      roundRect(gx + 2, gy + gh - 2 - fh, 12, fh, 6); ctx.fill();
    }
    ctx.font = '700 10px Pretendard, "Malgun Gothic", sans-serif';
    ctx.textAlign = 'center'; ctx.textBaseline = 'middle'; ctx.fillStyle = 'rgba(15,25,50,.75)';
    ctx.fillText('세기', gx + 8, gy - 9);
  }

  function drawBag(x, y, k, col, alpha) {
    ctx.save();
    ctx.globalAlpha = alpha == null ? 1 : alpha;
    ctx.fillStyle = col;
    ctx.strokeStyle = 'rgba(40,30,20,.7)'; ctx.lineWidth = 1.5;
    ctx.beginPath(); ctx.arc(x, y, C.bag * k, 0, 7); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = 'rgba(200,60,40,.8)'; ctx.lineWidth = 1.2;
    ctx.beginPath(); ctx.moveTo(x - C.bag * k * 0.6, y); ctx.lineTo(x + C.bag * k * 0.6, y); ctx.stroke();
    ctx.restore();
  }

  function drawHud(t) {
    // 체력 막대
    const bx = 12, bw = W - 24, by = 8;
    ctx.fillStyle = 'rgba(15,25,50,.55)';
    roundRect(bx, by, bw, 16, 8); ctx.fill();
    const hp = Math.max(0, S.hpShow);
    if (hp > 0) {
      ctx.fillStyle = hp > 0.5 ? '#3ddc97' : hp > 0.25 ? '#ffd166' : '#ff6b5e';
      roundRect(bx + 2, by + 2, Math.max(8, (bw - 4) * hp), 12, 6); ctx.fill();
    }
    ctx.font = '700 11px Pretendard, "Malgun Gothic", sans-serif';
    ctx.textBaseline = 'middle'; ctx.textAlign = 'left';
    ctx.fillStyle = '#fff';
    ctx.fillText((opt.name ? opt.name + ' 박 ' : '박 ') + Math.round(hp * 100) + '%', bx + 8, by + 8.5);
    // 바람
    const sg = segAt(C, gameT());
    if (sg[0] && S.on) {
      const n = Math.max(1, Math.round(Math.abs(sg[0]) / 40));
      ctx.textAlign = 'right';
      ctx.fillStyle = 'rgba(15,25,50,.55)';
      roundRect(W - 116, H - 30, 106, 22, 11); ctx.fill();
      ctx.fillStyle = '#fff';
      ctx.fillText('바람 ' + (sg[0] > 0 ? '→' : '←').repeat(Math.min(5, n)), W - 20, H - 18.5);
    }
    if (!watch) {
      ctx.textAlign = 'left';
      ctx.fillStyle = 'rgba(15,25,50,.6)';
      roundRect(10, H - 30, 136, 22, 11); ctx.fill();
      ctx.fillStyle = '#fff';
      ctx.fillText(`각도 ${(S.a10 / 10).toFixed(0)}° · 세기 ${S.charge ? chargeP() : S.p}`, 20, H - 18.5);
    }
  }

  function roundRect(x, y, w, h, r) {
    ctx.beginPath();
    ctx.moveTo(x + r, y); ctx.lineTo(x + w - r, y); ctx.arcTo(x + w, y, x + w, y + r, r);
    ctx.lineTo(x + w, y + h - r); ctx.arcTo(x + w, y + h, x + w - r, y + h, r);
    ctx.lineTo(x + r, y + h); ctx.arcTo(x, y + h, x, y + h - r, r);
    ctx.lineTo(x, y + r); ctx.arcTo(x, y, x + r, y, r); ctx.closePath();
  }

  function shade(hex, k) {
    const n = parseInt(hex.slice(1), 16);
    const f = v => Math.max(0, Math.min(255, Math.round(v + (k < 0 ? v * k : (255 - v) * k))));
    return `rgb(${f(n >> 16)},${f((n >> 8) & 255)},${f(n & 255)})`;
  }

  function frame(tNow) {
    if (dead) return;
    raf = root.requestAnimationFrame ? requestAnimationFrame(frame) : 0;
    const t = now();
    const dt = Math.min(0.05, (t - (lastFrame || t)) / 1000);
    lastFrame = t;

    // 구간이 바뀌면 알린다(바람·높이)
    const gt = gameT(), idx = Math.min(C.segs.length - 1, Math.floor(gt / 1000 / C.seg));
    if (S.on && idx !== S.segIdx) {
      if (S.segIdx >= 0) emit('seg', C.segs[idx]);
      S.segIdx = idx;
    }
    const lift = segAt(C, gt)[1];
    S.liftShow += (lift - S.liftShow) * Math.min(1, dt * 8);
    S.hpShow += (S.hp - S.hpShow) * Math.min(1, dt * 7);
    S.shake = Math.max(0, S.shake - dt * 1.6);

    if (mini) {   // 박을 가운데에 놓고 키워서 그 둘레만 보여 준다
      const z = 1.2;
      ctx.setTransform(dpr * z, 0, 0, dpr * z, dpr * (VW / 2 - C.cx * z), dpr * (VH / 2 - (gourdY() + 4) * z));
    } else ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    drawScene(t);
    drawPole();
    drawGourd(t);
    if (!mini) drawThrower(t);

    // 날아가는 콩주머니
    for (let i = S.bags.length - 1; i >= 0; i--) {
      const b = S.bags[i];
      const step = Math.floor((t - b.born) / 1000 * 120);
      const last = Math.min(b.path.length / 2, b.r.steps) - 1;
      if (step >= last) { land(b); S.bags.splice(i, 1); continue; }
      const k = Math.max(0, step);
      drawBag(b.path[k * 2], b.path[k * 2 + 1], 1, b.color, b.mine ? 1 : 0.6);
    }
    // 맞은 자리의 별 · 깎인 값
    for (let i = S.fx.length - 1; i >= 0; i--) {
      const f = S.fx[i], age = (t - f.born) / (f.kind === 'num' ? 900 : 320);
      if (age >= 1) { S.fx.splice(i, 1); continue; }
      ctx.save();
      ctx.globalAlpha = 1 - age;
      if (f.kind === 'star') {
        ctx.strokeStyle = '#fff'; ctx.lineWidth = f.big ? 3 : 2;
        const r0 = 6 + age * (f.big ? 26 : 14);
        for (let a = 0; a < 8; a++) {
          const an = a * Math.PI / 4;
          ctx.beginPath(); ctx.moveTo(f.x + Math.cos(an) * r0 * 0.5, f.y + Math.sin(an) * r0 * 0.5); ctx.lineTo(f.x + Math.cos(an) * r0, f.y + Math.sin(an) * r0); ctx.stroke();
        }
      } else {
        ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
        ctx.font = `900 ${f.big ? 26 : 19}px "Space Grotesk", Pretendard, sans-serif`;
        ctx.lineWidth = 4; ctx.strokeStyle = 'rgba(20,20,40,.75)';
        const y = f.y - 20 - age * 30;
        ctx.strokeText(f.txt, f.x, y); ctx.fillStyle = f.big ? '#ffd166' : '#fff'; ctx.fillText(f.txt, f.x, y);
        ctx.font = '800 12px Pretendard, "Malgun Gothic", sans-serif';
        ctx.strokeText(f.sub, f.x, y + 19); ctx.fillStyle = '#fff'; ctx.fillText(f.sub, f.x, y + 19);
      }
      ctx.restore();
    }
    // 색종이
    if (S.burstAt && t - S.burstAt < 3200 && Math.random() < 0.9) for (let k = 0; k < 4; k++) spawnBit(C.cx + (Math.random() - 0.5) * 30, gourdY(), 1);
    for (let i = S.bits.length - 1; i >= 0; i--) {
      const q = S.bits[i], age = (t - q.born) / q.life;
      if (age >= 1 || q.y > H + 10) { S.bits.splice(i, 1); continue; }
      q.vy += 420 * dt; q.vx *= 1 - dt * 1.2; q.vy *= 1 - dt * 1.6;
      q.x += q.vx * dt; q.y += q.vy * dt; q.rot += q.vr * dt;
      ctx.save();
      ctx.globalAlpha = Math.min(1, (1 - age) * 2.2);
      ctx.translate(q.x, q.y); ctx.rotate(q.rot);
      ctx.fillStyle = q.c; ctx.fillRect(-q.s / 2, -q.s / 3, q.s, q.s * 0.66);
      ctx.restore();
    }
    if (!mini) drawHud(t);
    if (opt.onFrame) opt.onFrame(S, chargeP());
  }

  /* ---------- 누르기 ---------- */

  function aimAt(e) {
    const r = canvas.getBoundingClientRect();
    if (!r.width) return;
    const x = (e.clientX - r.left) / r.width * W, y = (e.clientY - r.top) / r.height * H;
    const dx = x - C.x0, dy = C.y0 - y, d = Math.sqrt(dx * dx + dy * dy);
    if (d < 24) return;                      // 손 바로 옆을 누른 것은 겨눈 것이 아니다
    S.a10 = Math.atan2(Math.max(1, dy), dx) * 1800 / Math.PI;   // 누른 쪽을 향한다. 세기는 누르고 있는 시간으로 정해진다
    clampAim();
  }
  function down(e) {
    if (watch || !S.on || S.burstAt) return;
    e.preventDefault();
    S.drag = true;
    try { canvas.setPointerCapture(e.pointerId); } catch (err) { /* 없어도 된다 */ }
    aimAt(e);
    charge();
  }
  function move(e) { if (S.drag) { e.preventDefault(); aimAt(e); } }
  function up(e) {
    if (!S.drag) return;
    S.drag = false;
    e.preventDefault();
    release();
  }
  function cancel() { cancelCharge(); }
  if (!watch && canvas.addEventListener) {
    canvas.addEventListener('pointerdown', down);
    canvas.addEventListener('pointermove', move);
    canvas.addEventListener('pointerup', up);
    canvas.addEventListener('pointercancel', cancel);
  }

  if (root.requestAnimationFrame) raf = requestAnimationFrame(frame);

  return {
    state: S,
    get running() { return S.on && !S.burstAt; },
    /** 서버가 준 '시작부터 흐른 시간'으로 시계를 맞춘다. 조금 어긋난 것은 두고(튀지 않게), 많이 어긋나면 맞춘다. */
    setClock(elapsedMs) {
      const want = now() - elapsedMs;
      if (clock0 == null || Math.abs(want - clock0) > 250) clock0 = want;
      else clock0 += (want - clock0) * 0.1;
    },
    start() { if (clock0 == null) clock0 = now(); S.on = true; },
    stop() { S.on = false; cancelCharge(); },
    setHp(ratio) { S.hp = Math.max(0, Math.min(1, ratio)); },
    aim(a10) { S.a10 = a10; clampAim(); },
    nudge(da) { S.a10 += da; clampAim(); },
    charge, release, cancelCharge,
    get charging() { return !!S.charge; },
    /** 시험용 — 그 세기로 바로 던진다 */
    throwAt(p) { S.p = p; return throwNow(); },
    ghost,
    burst(text) {
      if (S.burstAt) return;
      S.burstAt = now(); S.burstText = text; S.hp = 0; S.on = false; cancelCharge();
      for (let k = 0; k < 70; k++) spawnBit(C.cx, gourdY(), 1.5);
      emit('burst');
    },
    resize: fit,
    destroy() {
      dead = true;
      if (raf && root.cancelAnimationFrame) cancelAnimationFrame(raf);
      if (!watch && canvas.removeEventListener) {
        canvas.removeEventListener('pointerdown', down);
        canvas.removeEventListener('pointermove', move);
        canvas.removeEventListener('pointerup', up);
        canvas.removeEventListener('pointercancel', cancel);
      }
    },
  };
}

const API = { sim, segAt, solve, create };
if (typeof module !== 'undefined' && module.exports) module.exports = API;
else root.BV_BAK = API;
})(typeof window !== 'undefined' ? window : globalThis);
