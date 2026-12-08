/* BlueVegas 효과음 — 소리 파일 없이 브라우저(Web Audio)로 그 자리에서 만든다.
 *
 *   BV_SFX.play('click')      이름으로 하나 낸다. 모르는 이름·소리 꺼짐·브라우저가 못 내는 때는 조용히 넘어간다.
 *   BV_SFX.toggle()           켜고 끈다(이 브라우저에 기억). 돌려주는 것은 켜졌는지.
 *   BV_SFX.enabled()
 *
 * 브라우저는 사용자가 한 번 누르기 전에는 소리를 못 내게 한다. 그래서 첫 누름·첫 키에서 소리 장치를 깨우고,
 * 그 전에 온 요청은 버린다(쌓아 두면 나중에 한꺼번에 터진다).
 */
window.BV_SFX = (() => {
  'use strict';
  const AC = window.AudioContext || window.webkitAudioContext;
  let ctx = null, out = null, noiseBuf = null, on = true;
  try { on = localStorage.getItem('bv_sfx') !== '0'; } catch (e) { /* 기억만 못 한다 */ }

  function wake() {
    if (!AC || !on) return;
    try {
      if (!ctx) {
        ctx = new AC();
        out = ctx.createGain();
        out.gain.value = 0.55;
        const comp = ctx.createDynamicsCompressor();   // 여러 소리가 겹쳐도 찢어지지 않게
        out.connect(comp);
        comp.connect(ctx.destination);
        noiseBuf = ctx.createBuffer(1, ctx.sampleRate, ctx.sampleRate);
        const d = noiseBuf.getChannelData(0);
        for (let i = 0; i < d.length; i++) d[i] = Math.random() * 2 - 1;
      }
      if (ctx.state === 'suspended') { const p = ctx.resume(); if (p && p.catch) p.catch(() => {}); }
    } catch (e) { ctx = null; }
  }

  /** 음 하나. f→f2 로 미끄러지고, a 초에 올라와 d 초에 사라진다. lp 는 거친 파형을 누그러뜨리는 저역 필터. */
  function tone(o) {
    const t0 = ctx.currentTime + (o.t || 0), d = o.d || 0.1;
    const osc = ctx.createOscillator(), g = ctx.createGain();
    osc.type = o.type || 'sine';
    osc.frequency.setValueAtTime(o.f, t0);
    if (o.f2) osc.frequency.exponentialRampToValueAtTime(o.f2, t0 + d);
    if (o.det) osc.detune.value = o.det;
    g.gain.setValueAtTime(0.0001, t0);
    g.gain.exponentialRampToValueAtTime(o.g || 0.2, t0 + (o.a || 0.006));
    if (o.hold) g.gain.setValueAtTime(o.g || 0.2, t0 + d * o.hold);
    g.gain.exponentialRampToValueAtTime(0.0001, t0 + d);
    let node = osc;
    if (o.lp) { const f = ctx.createBiquadFilter(); f.type = 'lowpass'; f.frequency.value = o.lp; osc.connect(f); node = f; }
    node.connect(g);
    g.connect(out);
    osc.start(t0);
    osc.stop(t0 + d + 0.05);
  }

  /** 잡음 한 덩이 — 터지는 소리·스치는 소리. kind 는 필터 종류, f→f2 는 필터가 움직이는 범위. */
  function noise(o) {
    const t0 = ctx.currentTime + (o.t || 0), d = o.d || 0.1;
    const src = ctx.createBufferSource(), f = ctx.createBiquadFilter(), g = ctx.createGain();
    src.buffer = noiseBuf;
    src.loop = true;
    f.type = o.kind || 'lowpass';
    f.frequency.setValueAtTime(o.f || 1000, t0);
    if (o.f2) f.frequency.exponentialRampToValueAtTime(o.f2, t0 + d);
    if (o.q) f.Q.value = o.q;
    g.gain.setValueAtTime(0.0001, t0);
    g.gain.exponentialRampToValueAtTime(o.g || 0.2, t0 + (o.a || 0.004));
    g.gain.exponentialRampToValueAtTime(0.0001, t0 + d);
    src.connect(f);
    f.connect(g);
    g.connect(out);
    src.start(t0, Math.random() * 0.5);
    src.stop(t0 + d + 0.05);
  }

  /** 금관 비슷한 음 — 조금 어긋난 톱니파 둘을 겹친다(빵빠레) */
  function brass(f, t, d, g) {
    tone({ f, t, d, g: g || 0.14, type: 'sawtooth', lp: 2200, a: 0.02, hold: 0.7 });
    tone({ f, t, d, g: (g || 0.14) * 0.7, type: 'sawtooth', lp: 1800, a: 0.02, hold: 0.7, det: 9 });
  }

  function firework(t, big) {
    tone({ f: 500, f2: 1700, t, d: 0.32, g: 0.035, type: 'sine' });                       // 올라가는 휘파람
    noise({ t: t + 0.33, d: big ? 0.7 : 0.45, g: big ? 0.55 : 0.4, f: 900, f2: 120 });    // 펑
    tone({ f: 120, f2: 45, t: t + 0.33, d: 0.3, g: 0.3 });
    for (let i = 0; i < (big ? 14 : 8); i++) {                                              // 타닥타닥
      noise({ t: t + 0.45 + Math.random() * 0.8, d: 0.03 + Math.random() * 0.04, g: 0.1 + Math.random() * 0.1, kind: 'highpass', f: 3500 + Math.random() * 3000 });
    }
  }

  const C5 = 523.25, D5 = 587.33, E5 = 659.25, G5 = 783.99, C6 = 1046.5, G4 = 392, E4 = 329.63, C4 = 261.63;

  const SOUNDS = {
    // --- 누르기 ---
    click:   () => tone({ f: 720, f2: 560, d: 0.05, g: 0.07, type: 'triangle' }),
    tab:     () => tone({ f: 520, f2: 640, d: 0.06, g: 0.06, type: 'triangle' }),
    open:    () => noise({ d: 0.18, g: 0.07, kind: 'bandpass', f: 500, f2: 2400, q: 1.2 }),
    close:   () => noise({ d: 0.14, g: 0.06, kind: 'bandpass', f: 2000, f2: 500, q: 1.2 }),
    toggle:  () => { tone({ f: 880, d: 0.07, g: 0.1 }); tone({ f: 1320, t: 0.07, d: 0.1, g: 0.1 }); },
    pick:    () => { tone({ f: 560, d: 0.06, g: 0.12, type: 'triangle' }); tone({ f: 840, t: 0.05, d: 0.09, g: 0.12, type: 'triangle' }); },
    ok:      () => { tone({ f: E5, d: 0.09, g: 0.12 }); tone({ f: 987.77, t: 0.08, d: 0.16, g: 0.12 }); },
    error:   () => { tone({ f: 170, d: 0.13, g: 0.14, type: 'square', lp: 900 }); tone({ f: 130, t: 0.13, d: 0.2, g: 0.14, type: 'square', lp: 900 }); },

    // --- 뽑기 연출 ---
    tick:    () => tone({ f: 1500, d: 0.025, g: 0.07, type: 'square', lp: 4000 }),
    step:    () => tone({ f: 700, f2: 520, d: 0.04, g: 0.06, type: 'triangle' }),
    flip:    () => { noise({ d: 0.09, g: 0.12, kind: 'highpass', f: 1800 }); tone({ f: 320, f2: 620, t: 0.03, d: 0.1, g: 0.08, type: 'triangle' }); },
    pop:     () => { noise({ d: 0.13, g: 0.5, f: 2600, f2: 300 }); tone({ f: 240, f2: 60, d: 0.11, g: 0.25 }); },
    bounce:  () => tone({ f: 950 + Math.random() * 500, f2: 600, d: 0.05, g: 0.08 }),
    lever:   () => { tone({ f: 260, f2: 90, d: 0.2, g: 0.15, type: 'sawtooth', lp: 1200 }); noise({ t: 0.18, d: 0.05, g: 0.2, f: 1500 }); },
    reel:    () => tone({ f: 420, d: 0.03, g: 0.05, type: 'square', lp: 2000 }),
    stop:    () => { tone({ f: 180, f2: 110, d: 0.09, g: 0.2, type: 'square', lp: 1000 }); noise({ d: 0.05, g: 0.15, f: 2000 }); },
    whistle: () => { tone({ f: 2050, f2: 2300, d: 0.12, g: 0.07 }); tone({ f: 2300, t: 0.14, d: 0.35, g: 0.08, hold: 0.8 }); },
    drum:    () => { for (let i = 0; i < 14; i++) noise({ t: i * 0.055, d: 0.05, g: 0.05 + i * 0.012, f: 900, q: 1 }); },

    // --- 결과 ---
    win:     () => [C5, E5, G5, C6].forEach((f, i) => tone({ f, t: i * 0.085, d: i === 3 ? 0.35 : 0.11, g: 0.14, type: 'triangle' })),
    coin:    () => { tone({ f: 988, d: 0.07, g: 0.1, type: 'square', lp: 5000 }); tone({ f: 1319, t: 0.07, d: 0.28, g: 0.1, type: 'square', lp: 5000 }); },
    lose:    () => {   // 띠로리~
      [[G4, 0, 0.26], [369.99, 0.28, 0.26], [349.23, 0.56, 0.26]].forEach(n => tone({ f: n[0], f2: n[0] * 0.97, t: n[1], d: n[2], g: 0.13, type: 'sawtooth', lp: 900, a: 0.02 }));
      tone({ f: E4, f2: C4 * 0.95, t: 0.84, d: 0.7, g: 0.14, type: 'sawtooth', lp: 800, a: 0.02, hold: 0.3 });
    },
    fanfare: () => {   // 빵빠레 — 따·따·따 따~ 따 따~~
      brass(G4, 0, 0.13); brass(C5, 0.14, 0.13); brass(E5, 0.28, 0.13);
      brass(G5, 0.42, 0.34);
      brass(E5, 0.8, 0.14);
      brass(G5, 0.96, 0.9, 0.13); brass(C5, 0.96, 0.9, 0.08); brass(E5, 0.96, 0.9, 0.08); brass(C6, 1.02, 0.84, 0.07);
      noise({ t: 0.96, d: 0.5, g: 0.1, kind: 'highpass', f: 5000 });   // 심벌즈
    },
    firework:  () => firework(0, false),
    fireworks: () => { firework(0, true); firework(0.42, false); firework(0.95, true); },

    // --- 실시간 ---
    beep:    () => tone({ f: 880, d: 0.13, g: 0.14, hold: 0.6 }),
    go:      () => { tone({ f: 1320, d: 0.5, g: 0.16, hold: 0.7 }); tone({ f: 1980, d: 0.5, g: 0.05, hold: 0.7 }); },
    hurry:   () => tone({ f: 1100, d: 0.05, g: 0.09, type: 'square', lp: 3000 }),
    ding:    () => { tone({ f: 1174.7, d: 0.6, g: 0.12 }); tone({ f: 1568, d: 0.5, g: 0.06 }); },
    correct: () => { tone({ f: E5, d: 0.1, g: 0.13, type: 'triangle' }); tone({ f: G5, t: 0.1, d: 0.1, g: 0.13, type: 'triangle' }); tone({ f: C6, t: 0.2, d: 0.25, g: 0.13, type: 'triangle' }); },
    wrong:   () => { tone({ f: 220, f2: 150, d: 0.32, g: 0.16, type: 'sawtooth', lp: 700 }); tone({ f: 233, f2: 158, d: 0.32, g: 0.1, type: 'sawtooth', lp: 700 }); },

    // --- 장애물 레이스 ---
    move:    () => noise({ d: 0.07, g: 0.08, kind: 'bandpass', f: 2200, f2: 900, q: 1.5 }),
    // 박 터트리기 — 던지기(휙) · 맞음(툭) · 정통으로 맞음(쩍)
    toss:    () => noise({ d: 0.16, g: 0.1, kind: 'bandpass', f: 700, f2: 2600, q: 1.2 }),
    thud:    () => { noise({ d: 0.09, g: 0.3, f: 900, f2: 200 }); tone({ f: 190, f2: 90, d: 0.12, g: 0.25, type: 'sine' }); },
    crack:   () => { noise({ d: 0.05, g: 0.5, kind: 'highpass', f: 1800 }); noise({ d: 0.22, g: 0.4, f: 1600, f2: 180 }); tone({ f: 240, f2: 60, d: 0.2, g: 0.3, type: 'square', lp: 700 }); },
    hit:     () => { noise({ d: 0.2, g: 0.55, f: 1400, f2: 150 }); tone({ f: 130, f2: 50, d: 0.2, g: 0.3, type: 'square', lp: 500 }); },
    boost:   () => { tone({ f: 300, f2: 1300, d: 0.32, g: 0.1, type: 'sawtooth', lp: 2600 }); noise({ d: 0.3, g: 0.06, kind: 'highpass', f: 2500 }); },
    zone:    () => { tone({ f: D5, d: 0.1, g: 0.1, type: 'triangle' }); tone({ f: 880, t: 0.1, d: 0.18, g: 0.1, type: 'triangle' }); },
    finish:  () => { SOUNDS.whistle(); [C5, E5, G5, C6, G5, C6].forEach((f, i) => tone({ f, t: 0.5 + i * 0.09, d: i === 5 ? 0.5 : 0.1, g: 0.14, type: 'triangle' })); },
  };

  function play(name) {
    if (!on || !AC || !SOUNDS[name]) return;
    wake();
    if (!ctx || ctx.state !== 'running') return;
    try { SOUNDS[name](); } catch (e) { /* 소리 하나 못 내도 놀이는 계속된다 */ }
  }

  // 첫 누름·첫 키에서 깨운다
  ['pointerdown', 'keydown', 'touchstart', 'touchend', 'click'].forEach(ev => window.addEventListener(ev, wake, { capture: true, passive: true }));

  return {
    play,
    enabled: () => on && !!AC,
    supported: () => !!AC,
    toggle() {
      on = !on;
      try { localStorage.setItem('bv_sfx', on ? '1' : '0'); } catch (e) { /* 기억만 못 한다 */ }
      if (on) { wake(); setTimeout(() => play('toggle'), 60); }
      return on;
    },
  };
})();
