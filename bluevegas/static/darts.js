/* BlueVegas 풍선 다트 — 그리기와 던지기. 서버와 잇는 일은 static/play.js 가 한다.
 *
 *   BV_DARTS.create(canvas, board, opt) → { start(), stop(), setPops(), setLeft(), moveAim(), charge(), release(), destroy(), state }
 *
 * 풍선은 벽 여기저기에 걸려 있다. 자리는 '칸' 단위다 — 벽은 cols × rows 칸이고 b 번 풍선의 한가운데는 pos[b].
 * board 는 서버가 준다(lib/dart.php 의 bv_dart_view): n 풍선 수, cols·rows 벽의 크기, pos 풍선 자리, r 풍선 반지름,
 * sway 손이 떨리는 폭, scatter 던질 때 더 흩어지는 폭, drop 힘이 어긋났을 때 위아래로 벗어나는 정도, ideal 딱 맞는 힘,
 * charge 힘이 끝까지 차는 ms, guide 떼면 꽂힐 자리를 짚어 주는가, fly 날아가는 ms, cool 다시 던질 때까지 ms.
 * opt.tags 는 풍선마다 적을 글([{ text, blank }] — 무엇이 걸렸는지. 가린 판이면 없고, 그때는 번호를 적는다).
 *
 * 던지기는 진짜 다트처럼 두 가지를 맞춰야 한다:
 *   겨누기 — 마우스는 움직이는 대로, 손가락은 누른 자리로. 겨눈 자리에서 손이 조금 떨린다(멀수록 더).
 *   힘     — 누르고 있는 동안 차오르고(끝까지 차면 도로 내려간다) 떼는 순간의 힘으로 날아간다.
 *            딱 맞으면 겨눈 자리에 꽂히고, 모자라면 그 아래로 떨어지고, 넘치면 그 위로 뜬다(멀수록 많이 벗어난다).
 * 어느 풍선이 터졌는지, 다트가 남았는지는 서버가 정한다 — 여기서는 다트가 꽂힌 자리만 알린다(opt.onLand).
 */
(function (root) {
'use strict';

const U = 100;   // 한 칸을 그리는 크기(캔버스 안의 단위)
// 다트의 크기 — 그림은 길이 60쯤으로 그려 두고 줄여서 쓴다. 벽에 꽂힌 것은 풍선 지름의 3분의 1쯤(풍선보다 커 보이면 장난감 같다),
// 날아오는 것은 손에서 떠날 때 그 두 배 남짓으로 보이다가 꽂히면서 줄어든다
const DART_K = 0.4, DART_FLY = 1.0;

function hueOf(i) { return Math.round((i * 137.5) % 360); }

function create(canvas, B, opt) {
  opt = opt || {};
  const ctx = canvas.getContext('2d');
  const cols = B.cols, rows = B.rows || Math.ceil(B.n / B.cols);
  const POS = B.pos, TAGS = opt.tags || null;
  const W = cols * U, H = rows * U;
  const watch = !!opt.watch;
  const GUT = watch ? 0 : 46, CW = W + GUT;   // 던지는 사람 화면은 벽 오른쪽에 힘 막대를 둘 자리를 따로 둔다(풍선을 가리지 않게)
  const IDEAL = B.ideal || 70, DROP = B.drop || 2, CHARGE = B.charge || 1100;
  const TOL = Math.min(28, B.r / DROP * 100);   // 풍선 한가운데를 겨눴을 때, 힘이 이만큼 어긋나도 맞는다
  let dpr = 1;
  function fit() {
    // 화면에 보이는 크기만큼만 그린다(풍선이 많으면 캔버스가 작게 보인다 — 그때도 글자가 뭉개지지 않게)
    const cssW = canvas.clientWidth || CW;
    dpr = Math.max(0.5, Math.min(3, cssW / CW * (root.devicePixelRatio || 1)));
    canvas.width = Math.round(CW * dpr);
    canvas.height = Math.round(H * dpr);
  }
  canvas.style.aspectRatio = CW + ' / ' + H;
  fit();

  const S = {
    ax: cols / 2, ay: rows / 2,   // 겨눈 자리(칸)
    on: false,                    // 던질 수 있는 때인가(시작 뒤 ~ 끝 전)
    left: null,                   // 남은 다트. null 이면 무제한
    charge: 0,                    // 힘을 모으기 시작한 때. 0 이면 모으는 중이 아니다
    last: -1e9,                   // 마지막으로 던진 때
    darts: [],                    // 날아가는 중이거나 벽에 꽂힌 다트
    pops: {},                     // 풍선 번호 => { name, label, blank, mine, robot, at }
    down: false,
    seed: Math.random() * 100,
    n: 0,
  };
  let raf = 0, dead = false;
  const now = () => (root.performance ? performance.now() : Date.now());
  const emit = (name, v) => { if (opt.on) { try { opt.on(name, v); } catch (e) { /* 소리 하나 못 내도 놀이는 계속된다 */ } } };

  /** 손 떨림 — 겨눈 자리에서 지금 얼마나 벗어나 있는가(칸). 두 가지 빠르기를 겹친다 */
  function swayAt(t) {
    const k = t / 1000, s = S.seed;
    return [
      B.sway * (0.72 * Math.sin(k * 3.4 + s) + 0.38 * Math.sin(k * 6.1 + s * 2.1)),
      B.sway * (0.72 * Math.cos(k * 2.9 + s * 1.7) + 0.38 * Math.sin(k * 5.3 + s * 0.6)),
    ];
  }
  function hand(t) { const sw = swayAt(t); return [S.ax + sw[0], S.ay + sw[1]]; }
  function clampAim() {
    S.ax = Math.max(0.1, Math.min(cols - 0.1, S.ax));
    S.ay = Math.max(0.1, Math.min(rows - 0.1, S.ay));
  }
  function coolLeft() { return Math.max(0, B.cool - (now() - S.last)); }
  function canThrow() { return !watch && S.on && S.left !== 0; }

  /** 모으는 중인 힘 — 0 에서 100 까지 찼다가 도로 내려가기를 되풀이한다 */
  function chargeP() {
    if (!S.charge) return 0;
    const u = ((now() - S.charge) / CHARGE) % 2;
    return Math.round((u <= 1 ? u : 2 - u) * 100);
  }
  /** 그 힘으로 던지면 겨눈 자리에서 위아래로 얼마나 벗어나는가(칸). 넘치면 위(-), 모자라면 아래(+) */
  function lift(p) { return -(p - IDEAL) / 100 * DROP; }

  function charge() {
    if (!canThrow() || S.charge || coolLeft() > 0) return false;
    S.charge = now();
    emit('charge');
    return true;
  }
  function release() {
    if (!S.charge) return false;
    const p = chargeP();
    S.charge = 0;
    if (!canThrow()) return false;
    const t = now(), h = hand(t);
    const a = Math.random() * Math.PI * 2, d = Math.random() * B.scatter;
    S.last = t;
    S.n++;
    if (S.left != null) S.left--;
    S.darts.push({ x: h[0] + Math.cos(a) * d, y: h[1] + lift(p) + Math.sin(a) * d, born: t, landed: false, p });
    emit('throw', p);
    return true;
  }
  function cancelCharge() { S.charge = 0; S.down = false; }

  function land(d) {
    d.landed = true;
    d.at = now();
    let b = null;
    for (let i = 0; i < B.n && b == null; i++) if (Math.hypot(d.x - POS[i][0], d.y - POS[i][1]) <= B.r) b = i;
    d.b = b;
    emit(b != null && !S.pops[b] ? 'stick' : 'miss', d.p < IDEAL - TOL ? 'low' : d.p > IDEAL + TOL ? 'high' : '');
    if (opt.onLand) opt.onLand({ x: Math.round(d.x * 1000) / 1000, y: Math.round(d.y * 1000) / 1000, b: d.b });
  }

  /* ---------- 그리기 ---------- */

  function drawWall() {
    const g = ctx.createLinearGradient(0, 0, 0, H);
    g.addColorStop(0, '#c98b4f'); g.addColorStop(1, '#a86b35');
    ctx.fillStyle = g;
    ctx.fillRect(0, 0, W, H);
    ctx.strokeStyle = 'rgba(70,40,15,.22)'; ctx.lineWidth = 2;
    for (let y = U / 2; y < H; y += U / 2) { ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(W, y); ctx.stroke(); }
    ctx.fillStyle = 'rgba(70,40,15,.12)';
    for (let i = 0; i < cols * rows * 3; i++) ctx.fillRect((i * 97) % W, (i * 61) % H, 3, 1.5);
  }

  function drawBalloon(b, t) {
    const cx = POS[b][0] * U, cy = POS[b][1] * U, R = B.r * U;
    const pop = S.pops[b];
    if (pop) {
      const age = t - pop.at;
      if (age < 320) {   // 터지는 순간 — 조각이 튄다
        ctx.strokeStyle = `hsl(${hueOf(b)} 80% 55%)`; ctx.lineWidth = 4; ctx.globalAlpha = 1 - age / 320;
        for (let a = 0; a < 8; a++) {
          const an = a * Math.PI / 4 + b, r0 = R * (0.5 + age / 320), r1 = R * (0.9 + age / 320 * 1.1);
          ctx.beginPath(); ctx.moveTo(cx + Math.cos(an) * r0, cy + Math.sin(an) * r0); ctx.lineTo(cx + Math.cos(an) * r1, cy + Math.sin(an) * r1); ctx.stroke();
        }
        ctx.globalAlpha = 1;
      }
      // 풍선에 걸려 있던 것 — 이름표
      const w = U * 0.88, h = U * 0.56;
      ctx.fillStyle = pop.blank ? 'rgba(255,255,255,.82)' : '#fff';
      ctx.strokeStyle = pop.mine ? '#ffd166' : pop.robot ? '#6b7280' : pop.blank ? '#b9a48a' : '#12a071';
      ctx.lineWidth = pop.mine ? 5 : 3;
      roundRect(cx - w / 2, cy - h / 2, w, h, 10); ctx.fill(); ctx.stroke();
      ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
      ctx.fillStyle = pop.blank ? '#8a7a66' : '#0b7a55';
      ctx.font = '800 17px Pretendard, "Malgun Gothic", sans-serif';
      ctx.fillText(clip(pop.label, 6), cx, cy - 9);
      ctx.fillStyle = '#3b4863';
      ctx.font = '700 13px Pretendard, "Malgun Gothic", sans-serif';
      ctx.fillText(clip(pop.name, 6), cx, cy + 13);
      return;
    }
    const bob = Math.sin(t / 700 + b) * 1.5;
    ctx.strokeStyle = 'rgba(60,40,20,.55)'; ctx.lineWidth = 1.5;
    ctx.beginPath(); ctx.moveTo(cx, cy + R + bob); ctx.quadraticCurveTo(cx + 5, cy + R + 10, cx - 2, cy + U * 0.48); ctx.stroke();
    const g = ctx.createRadialGradient(cx - R * 0.35, cy - R * 0.4 + bob, R * 0.1, cx, cy + bob, R);
    const h = hueOf(b);
    g.addColorStop(0, `hsl(${h} 95% 86%)`); g.addColorStop(0.6, `hsl(${h} 80% 58%)`); g.addColorStop(1, `hsl(${h} 75% 44%)`);
    ctx.fillStyle = g;
    ctx.beginPath(); ctx.ellipse(cx, cy + bob, R * 0.92, R, 0, 0, 7); ctx.fill();
    ctx.fillStyle = `hsl(${h} 75% 44%)`;
    ctx.beginPath(); ctx.moveTo(cx - 5, cy + R + bob + 5); ctx.lineTo(cx + 5, cy + R + bob + 5); ctx.lineTo(cx, cy + R + bob - 2); ctx.closePath(); ctx.fill();
    ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
    const tag = TAGS && TAGS[b];
    if (tag) {   // 무엇이 걸렸는지 — 풍선 안에 들어가게 글자 크기를 맞춘다
      const txt = clip(tag.text, 6), fs = Math.max(10, Math.min(R * 0.52, R * 1.65 / txt.length));
      ctx.font = `800 ${Math.round(fs)}px Pretendard, "Malgun Gothic", sans-serif`;
      ctx.lineWidth = 3; ctx.strokeStyle = `hsl(${h} 70% 30%)`;
      ctx.strokeText(txt, cx, cy + bob + 1);
      ctx.fillStyle = tag.blank ? 'rgba(255,255,255,.75)' : '#fff';
      ctx.fillText(txt, cx, cy + bob + 1);
    } else {
      ctx.fillStyle = '#fff';
      ctx.font = `700 ${Math.round(R * 0.62)}px "Space Grotesk", Pretendard, sans-serif`;
      ctx.fillText(String(b + 1), cx, cy + bob + 1);
    }
  }

  /** 다트 — 침과 날개. k 는 크기(날아오는 동안 커 보이다가 꽂히면 작아진다) */
  function drawDart(x, y, k, alpha, col) {
    ctx.save();
    ctx.globalAlpha = alpha;
    ctx.translate(x, y);
    ctx.rotate(-0.5);
    ctx.scale(k, k);
    ctx.strokeStyle = '#d7dde8'; ctx.lineWidth = 3; ctx.lineCap = 'round';
    ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(14, 22); ctx.stroke();                 // 침
    ctx.strokeStyle = '#3b4863'; ctx.lineWidth = 7;
    ctx.beginPath(); ctx.moveTo(14, 22); ctx.lineTo(27, 42); ctx.stroke();               // 몸통
    ctx.fillStyle = col;
    ctx.beginPath(); ctx.moveTo(27, 42); ctx.lineTo(44, 50); ctx.lineTo(38, 60); ctx.lineTo(30, 62); ctx.lineTo(22, 52); ctx.closePath(); ctx.fill();   // 날개
    ctx.restore();
  }

  /** 겨눈 자리(떨리는 손) — 그리고 모으는 동안에는 지금 떼면 꽂힐 자리(쉬운 거리에서만) */
  function drawAim(t) {
    const h = hand(t), x = h[0] * U, y = h[1] * U;
    const ready = canThrow() && coolLeft() === 0;
    const p = chargeP();
    ctx.save();
    ctx.globalAlpha = ready ? 1 : 0.4;
    ctx.strokeStyle = '#16223b'; ctx.lineWidth = 5;
    ctx.beginPath(); ctx.arc(x, y, 13, 0, 7); ctx.stroke();
    ctx.strokeStyle = '#ffd166'; ctx.lineWidth = 2.5;
    ctx.beginPath(); ctx.arc(x, y, 13, 0, 7);
    ctx.moveTo(x - 22, y); ctx.lineTo(x - 6, y); ctx.moveTo(x + 6, y); ctx.lineTo(x + 22, y);
    ctx.moveTo(x, y - 22); ctx.lineTo(x, y - 6); ctx.moveTo(x, y + 6); ctx.lineTo(x, y + 22); ctx.stroke();
    ctx.fillStyle = '#ff5c4d';
    ctx.beginPath(); ctx.arc(x, y, 3, 0, 7); ctx.fill();
    if (S.charge) {
      // 힘이 모자라면 아래로, 넘치면 위로 — 그 길을 세로줄로 보여 주고, 쉬운 거리에서는 꽂힐 자리도 짚는다
      const y2 = y + lift(p) * U;
      ctx.strokeStyle = 'rgba(22,34,59,.55)'; ctx.lineWidth = 2; ctx.setLineDash([4, 5]);
      ctx.beginPath(); ctx.moveTo(x, y + lift(0) * U); ctx.lineTo(x, y + lift(100) * U); ctx.stroke();
      ctx.setLineDash([]);
      if (B.guide) {
        ctx.fillStyle = '#fff'; ctx.strokeStyle = '#ff5c4d'; ctx.lineWidth = 3;
        ctx.beginPath(); ctx.arc(x, y2, 7, 0, 7); ctx.fill(); ctx.stroke();
      }
    }
    ctx.restore();
  }

  /** 힘 막대 — 벽 오른쪽 바깥. 초록 띠가 '딱 맞는 힘'이다 */
  function drawGauge() {
    ctx.fillStyle = '#16223b';
    ctx.fillRect(W, 0, GUT, H);
    const gx = W + 16, gy = 30, gw = 14, gh = H - 60;
    const yOf = v => gy + gh - gh * v / 100;
    ctx.fillStyle = 'rgba(15,25,50,.6)';
    roundRect(gx - 3, gy - 3, gw + 6, gh + 6, 8); ctx.fill();
    ctx.fillStyle = 'rgba(61,220,151,.85)';
    ctx.fillRect(gx, yOf(Math.min(100, IDEAL + TOL)), gw, yOf(Math.max(0, IDEAL - TOL)) - yOf(Math.min(100, IDEAL + TOL)));
    const p = chargeP();
    if (S.charge) {
      ctx.fillStyle = '#fff';
      ctx.fillRect(gx - 5, yOf(p) - 2.5, gw + 10, 5);
      ctx.fillStyle = 'rgba(255,255,255,.35)';
      ctx.fillRect(gx, yOf(p), gw, gy + gh - yOf(p));
    }
    ctx.fillStyle = 'rgba(255,255,255,.9)';
    ctx.font = '700 12px Pretendard, "Malgun Gothic", sans-serif';
    ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
    ctx.fillText('세게', W + GUT / 2, 14);
    ctx.fillText('약', W + GUT / 2, H - 14);
  }

  function roundRect(x, y, w, h, r) {
    ctx.beginPath();
    ctx.moveTo(x + r, y); ctx.lineTo(x + w - r, y); ctx.arcTo(x + w, y, x + w, y + r, r);
    ctx.lineTo(x + w, y + h - r); ctx.arcTo(x + w, y + h, x + w - r, y + h, r);
    ctx.lineTo(x + r, y + h); ctx.arcTo(x, y + h, x, y + h - r, r);
    ctx.lineTo(x, y + r); ctx.arcTo(x, y, x + r, y, r); ctx.closePath();
  }
  function clip(s, n) { s = String(s == null ? '' : s); return s.length > n ? s.slice(0, n - 1) + '…' : s; }

  function frame() {
    if (dead) return;
    raf = root.requestAnimationFrame ? requestAnimationFrame(frame) : 0;
    const t = now();
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    drawWall();
    for (let b = 0; b < B.n; b++) drawBalloon(b, t);
    // 다트 — 날아오는 것은 아래에서 커다랗게 와서 꽂히고, 꽂힌 것은 잠깐 남는다
    for (let i = S.darts.length - 1; i >= 0; i--) {
      const d = S.darts[i];
      if (!d.landed) {
        const k = Math.min(1, (t - d.born) / B.fly);
        if (k >= 1) { land(d); continue; }
        const e = 1 - (1 - k) * (1 - k);
        const x = W / 2 + (d.x * U - W / 2) * e, y = (H + 80) + (d.y * U - (H + 80)) * e - Math.sin(k * Math.PI) * 60;
        drawDart(x, y, DART_FLY - (DART_FLY - DART_K) * e, 1, '#ff5c4d');
      } else {
        const age = t - d.at;
        if (age > 3500 || (d.b != null && S.pops[d.b])) { S.darts.splice(i, 1); continue; }
        drawDart(d.x * U, d.y * U, DART_K, Math.min(1, (3500 - age) / 800), '#ff5c4d');
      }
    }
    if (!watch) {
      if (S.on && S.left !== 0) { ctx.save(); ctx.beginPath(); ctx.rect(0, 0, W, H); ctx.clip(); drawAim(t); ctx.restore(); }
      drawGauge();
    }
    if (opt.onFrame) opt.onFrame(S, chargeP());
  }

  /* ---------- 누르기 ---------- */

  function aimAt(e) {
    const r = canvas.getBoundingClientRect();
    if (!r.width) return;
    S.ax = (e.clientX - r.left) / r.width * CW / U;
    S.ay = (e.clientY - r.top) / r.height * rows;
    clampAim();
  }
  function down(e) {
    if (!canThrow()) return;
    e.preventDefault();
    S.down = true;
    try { canvas.setPointerCapture(e.pointerId); } catch (err) { /* 없어도 된다 */ }
    aimAt(e);
    charge();
  }
  function move(e) {
    if (!canThrow()) return;
    if (e.pointerType === 'mouse' || S.down) aimAt(e);   // 마우스는 움직이는 대로, 손가락은 누른 동안만
  }
  function up(e) {
    if (!S.down) return;
    S.down = false;
    e.preventDefault();
    release();
  }
  if (!watch && canvas.addEventListener) {
    canvas.addEventListener('pointerdown', down);
    canvas.addEventListener('pointermove', move);
    canvas.addEventListener('pointerup', up);
    canvas.addEventListener('pointercancel', cancelCharge);
  }
  if (root.requestAnimationFrame) raf = requestAnimationFrame(frame);

  return {
    state: S,
    /** 던질 수 있는가 — 시작했고 다트가 남았다 */
    get running() { return canThrow(); },
    /** 날아가는 중인 내 다트가 있는가 */
    get flying() { return S.darts.some(d => !d.landed); },
    start() { S.on = true; },
    stop() { S.on = false; cancelCharge(); },
    /** 남은 다트 수(서버 값). null 이면 무제한 */
    setLeft(n) { S.left = n; if (n === 0) cancelCharge(); },
    /** 터진 풍선들 [{ b, name, label, blank, mine, robot }] — 새로 터진 것은 터지는 모습을 한 번 보여 준다. quiet 면 지나간 일이라 조용히 */
    setPops(list, quiet) {
      list.forEach(p => {
        if (S.pops[p.b]) return;
        S.pops[p.b] = { name: p.name, label: p.label, blank: p.blank, mine: p.mine, robot: p.robot, at: quiet ? -1e9 : now() };
        if (!quiet) emit('pop', p);
      });
    },
    moveAim(dx, dy) { S.ax += dx; S.ay += dy; clampAim(); },
    charge, release, cancelCharge,
    /** 시험용 — 그 힘으로 바로 던진다 */
    throwAt(p) { S.charge = now() - CHARGE * p / 100; return release(); },
    resize: fit,
    destroy() {
      dead = true;
      if (raf && root.cancelAnimationFrame) cancelAnimationFrame(raf);
      if (!watch && canvas.removeEventListener) {
        canvas.removeEventListener('pointerdown', down);
        canvas.removeEventListener('pointermove', move);
        canvas.removeEventListener('pointerup', up);
        canvas.removeEventListener('pointercancel', cancelCharge);
      }
    },
  };
}

const API = { create };
if (typeof module !== 'undefined' && module.exports) module.exports = API;
else root.BV_DARTS = API;
})(typeof window !== 'undefined' ? window : globalThis);
