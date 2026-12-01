/* BlueVegas 풍선 다트 — 그리기와 던지기. 서버와 잇는 일은 static/play.js 가 한다.
 *
 *   BV_DARTS.create(canvas, board, opt) → { start(), stop(), setPops(), moveAim(), throwNow(), destroy(), state }
 *
 * 풍선은 벽 여기저기에 걸려 있다. 자리는 '칸' 단위다 — 벽은 cols × rows 칸이고 b 번 풍선의 한가운데는 pos[b].
 * board 는 서버가 준다(lib/dart.php 의 bv_dart_view): n 풍선 수, cols·rows 벽의 크기, pos 풍선 자리, r 풍선 반지름,
 * opt.tags 는 풍선마다 적을 글([{ text, blank }] — 무엇이 걸렸는지. 가린 판이면 없고, 그때는 번호를 적는다),
 * sway 조준점이 흔들리는 폭, scatter 던질 때 더 흩어지는 폭, fly 날아가는 ms, cool 다시 던질 때까지 ms.
 *
 * 조준점은 가만히 있지 않는다 — 내가 겨눈 자리 둘레를 계속 떠돈다(멀수록 크게). 풍선 위를 지날 때를 맞춰 던져야 한다.
 * 마우스는 움직이는 대로 겨누고 누르면 던진다. 손가락은 누른 채 움직여 겨누고 떼면 던진다.
 * 어느 풍선이 터졌는지는 서버가 정한다 — 여기서는 다트가 꽂힌 자리만 알린다(opt.onLand).
 */
(function (root) {
'use strict';

const U = 100;   // 한 칸을 그리는 크기(캔버스 안의 단위)

function hueOf(i) { return Math.round((i * 137.5) % 360); }

function create(canvas, B, opt) {
  opt = opt || {};
  const ctx = canvas.getContext('2d');
  const cols = B.cols, rows = B.rows || Math.ceil(B.n / B.cols);
  const POS = B.pos, TAGS = opt.tags || null;
  const W = cols * U, H = rows * U;
  const watch = !!opt.watch;
  let dpr = 1;
  function fit() {
    // 화면에 보이는 크기만큼만 그린다(풍선이 많으면 캔버스가 작게 보인다 — 그때도 글자가 뭉개지지 않게)
    const cssW = canvas.clientWidth || W;
    dpr = Math.max(0.5, Math.min(3, cssW / W * (root.devicePixelRatio || 1)));
    canvas.width = Math.round(W * dpr);
    canvas.height = Math.round(H * dpr);
  }
  canvas.style.aspectRatio = W + ' / ' + H;
  fit();

  const S = {
    ax: cols / 2, ay: rows / 2,   // 겨눈 자리(칸)
    on: false, done: false,       // 던질 수 있는가 · 이미 하나 터트렸는가
    last: -1e9,                   // 마지막으로 던진 때
    darts: [],                    // 날아가는 중이거나 벽에 꽂힌 다트
    pops: {},                     // 풍선 번호 => { name, label, blank, mine, at }
    fx: [],
    down: false,
    seed: Math.random() * 100,
    n: 0,
  };
  let raf = 0, dead = false;
  const now = () => (root.performance ? performance.now() : Date.now());
  const emit = (name, v) => { if (opt.on) { try { opt.on(name, v); } catch (e) { /* 소리 하나 못 내도 놀이는 계속된다 */ } } };

  /** 지금 조준점이 겨눈 자리에서 얼마나 벗어나 있는가(칸) — 두 가지 빠르기의 흔들림을 겹친다 */
  function swayAt(t) {
    const k = t / 1000, s = S.seed;
    return [
      B.sway * (0.72 * Math.sin(k * 3.1 + s) + 0.38 * Math.sin(k * 5.3 + s * 2.1)),
      B.sway * (0.72 * Math.cos(k * 2.6 + s * 1.7) + 0.38 * Math.sin(k * 4.7 + s * 0.6)),
    ];
  }
  function reticle(t) {
    const sw = swayAt(t);
    return [Math.max(0.05, Math.min(cols - 0.05, S.ax + sw[0])), Math.max(0.05, Math.min(rows - 0.05, S.ay + sw[1]))];
  }
  function clampAim() {
    S.ax = Math.max(0.1, Math.min(cols - 0.1, S.ax));
    S.ay = Math.max(0.1, Math.min(rows - 0.1, S.ay));
  }
  function coolLeft() { return Math.max(0, B.cool - (now() - S.last)); }

  function throwNow() {
    if (watch || !S.on || S.done || coolLeft() > 0) return false;
    const t = now(), r = reticle(t);
    const a = Math.random() * Math.PI * 2, d = Math.random() * B.scatter;
    const x = r[0] + Math.cos(a) * d, y = r[1] + Math.sin(a) * d;
    S.last = t;
    S.n++;
    S.darts.push({ x, y, born: t, landed: false, mine: true });
    emit('throw');
    return true;
  }

  function land(d) {
    d.landed = true;
    d.at = now();
    let b = null;
    for (let i = 0; i < B.n && b == null; i++) if (Math.hypot(d.x - POS[i][0], d.y - POS[i][1]) <= B.r) b = i;
    d.b = b;
    emit(b != null && !S.pops[b] ? 'stick' : 'miss');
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
      // 풍선 속에 있던 것 — 이름표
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

  function drawReticle(t) {
    const r = reticle(t), x = r[0] * U, y = r[1] * U;
    const ready = S.on && !S.done && coolLeft() === 0;
    ctx.save();
    ctx.globalAlpha = ready ? 1 : 0.4;
    // 겨눈 자리(흔들림의 한가운데)
    ctx.strokeStyle = 'rgba(255,255,255,.55)'; ctx.lineWidth = 2; ctx.setLineDash([5, 6]);
    ctx.beginPath(); ctx.arc(S.ax * U, S.ay * U, Math.max(8, B.sway * U), 0, 7); ctx.stroke();
    ctx.setLineDash([]);
    // 조준점
    ctx.strokeStyle = '#16223b'; ctx.lineWidth = 5;
    ctx.beginPath(); ctx.arc(x, y, 13, 0, 7); ctx.stroke();
    ctx.strokeStyle = '#ffd166'; ctx.lineWidth = 2.5;
    ctx.beginPath(); ctx.arc(x, y, 13, 0, 7);
    ctx.moveTo(x - 22, y); ctx.lineTo(x - 6, y); ctx.moveTo(x + 6, y); ctx.lineTo(x + 22, y);
    ctx.moveTo(x, y - 22); ctx.lineTo(x, y - 6); ctx.moveTo(x, y + 6); ctx.lineTo(x, y + 22); ctx.stroke();
    ctx.fillStyle = '#ff5c4d';
    ctx.beginPath(); ctx.arc(x, y, 3, 0, 7); ctx.fill();
    ctx.restore();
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
        drawDart(x, y, 2.4 - 1.5 * e, 1, '#ff5c4d');
      } else {
        const age = t - d.at;
        if (age > 3500 || (d.b != null && S.pops[d.b])) { S.darts.splice(i, 1); continue; }
        drawDart(d.x * U, d.y * U, 0.9, Math.min(1, (3500 - age) / 800), '#ff5c4d');
      }
    }
    if (!watch && S.on && !S.done) drawReticle(t);
    if (opt.onFrame) opt.onFrame(S, coolLeft());
  }

  /* ---------- 누르기 ---------- */

  function aimAt(e) {
    const r = canvas.getBoundingClientRect();
    if (!r.width) return;
    S.ax = (e.clientX - r.left) / r.width * cols;
    S.ay = (e.clientY - r.top) / r.height * rows;
    clampAim();
  }
  function down(e) {
    if (watch || !S.on || S.done) return;
    e.preventDefault();
    S.down = true;
    try { canvas.setPointerCapture(e.pointerId); } catch (err) { /* 없어도 된다 */ }
    aimAt(e);
  }
  function move(e) {
    if (watch || !S.on || S.done) return;
    if (e.pointerType === 'mouse' || S.down) aimAt(e);   // 마우스는 움직이는 대로, 손가락은 누른 동안만
  }
  function up(e) {
    if (!S.down) return;
    S.down = false;
    e.preventDefault();
    throwNow();
  }
  function cancel() { S.down = false; }
  if (!watch && canvas.addEventListener) {
    canvas.addEventListener('pointerdown', down);
    canvas.addEventListener('pointermove', move);
    canvas.addEventListener('pointerup', up);
    canvas.addEventListener('pointercancel', cancel);
  }
  if (root.requestAnimationFrame) raf = requestAnimationFrame(frame);

  return {
    state: S,
    get running() { return S.on && !S.done; },
    start() { S.on = true; },
    stop() { S.on = false; S.down = false; },
    /** 나는 하나 터트렸다 — 더 던지지 않는다 */
    finish() { S.done = true; S.down = false; },
    /** 터진 풍선들 [{ b, name, label, blank, mine }] — 새로 터진 것은 터지는 모습을 한 번 보여 준다. quiet 면 지나간 일이라 조용히 */
    setPops(list, quiet) {
      list.forEach(p => {
        if (S.pops[p.b]) return;
        S.pops[p.b] = { name: p.name, label: p.label, blank: p.blank, mine: p.mine, robot: p.robot, at: quiet ? -1e9 : now() };
        if (!quiet) emit('pop', p);
      });
    },
    moveAim(dx, dy) { S.ax += dx; S.ay += dy; clampAim(); },
    throwNow,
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

const API = { create };
if (typeof module !== 'undefined' && module.exports) module.exports = API;
else root.BV_DARTS = API;
})(typeof window !== 'undefined' ? window : globalThis);
