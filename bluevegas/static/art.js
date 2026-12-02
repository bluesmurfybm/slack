/* BlueVegas 놀이 그림 — 놀이마다 한 장(160×100 SVG). 판 카드·놀이 고르기·판 머리에 같이 쓴다.
 * 그림 파일을 따로 두지 않고 여기 글자로 둔다: 요청이 늘지 않고, 크기를 바꿔도 깨지지 않는다.
 * 그라디언트 id 는 놀이마다 다르게(bva-…) — 한 화면에 여러 장이 같이 들어간다.
 */
window.BV_ART = (() => {
  const wrap = (id, c1, c2, body) =>
    `<svg class="art" viewBox="0 0 160 100" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
      <defs><linearGradient id="bva-${id}" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="${c1}"/><stop offset="1" stop-color="${c2}"/></linearGradient></defs>
      <rect width="160" height="100" fill="url(#bva-${id})"/>${body}</svg>`;

  // 돌림판 조각 8개
  const wedges = (() => {
    const cols = ['#ff6b6b', '#ffd166', '#4dabf7', '#63e6be', '#b197fc', '#ffa94d', '#74c0fc', '#f783ac'];
    let s = '';
    for (let i = 0; i < 8; i++) {
      const a0 = (i * 45 - 90) * Math.PI / 180, a1 = ((i + 1) * 45 - 90) * Math.PI / 180;
      s += `<path d="M0,0 L${(34 * Math.cos(a0)).toFixed(1)},${(34 * Math.sin(a0)).toFixed(1)} A34,34 0 0 1 ${(34 * Math.cos(a1)).toFixed(1)},${(34 * Math.sin(a1)).toFixed(1)} Z" fill="${cols[i]}"/>`;
    }
    return s;
  })();

  // 구슬판 못
  const pegs = (() => {
    let s = '';
    for (let r = 0; r < 5; r++) for (let c = 0; c <= r + 2; c++) s += `<circle cx="${80 + (c - (r + 2) / 2) * 16}" cy="${16 + r * 12}" r="2.4" fill="#d6dcff"/>`;
    return s;
  })();

  return {
    ladder: wrap('ladder', '#dbe8ff', '#b9d0ff', `
      <g stroke="#3d63c9" stroke-width="4" stroke-linecap="round">
        <path d="M38 26v50M66 26v50M94 26v50M122 26v50"/>
        <path d="M38 38h28M66 52h28M94 40h28M38 62h28M94 64h28M66 70h28" stroke="#5f85e8"/>
      </g>
      <path d="M38 26v12h28v14h28v12h28v12" fill="none" stroke="#ff7a45" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>
      <circle cx="38" cy="18" r="8" fill="#ff7a45"/><circle cx="66" cy="18" r="8" fill="#ffd166"/><circle cx="94" cy="18" r="8" fill="#63e6be"/><circle cx="122" cy="18" r="8" fill="#b197fc"/>
      <g transform="translate(113 74)"><rect width="18" height="14" rx="2" fill="#ff5c7a"/><rect x="-2" y="-4" width="22" height="6" rx="2" fill="#ff8fa3"/><rect x="7" y="-4" width="4" height="18" fill="#ffd166"/></g>
      <text x="38" y="92" font-size="12" text-anchor="middle" fill="#6f84b8" font-weight="700">꽝</text>
      <text x="66" y="92" font-size="12" text-anchor="middle" fill="#6f84b8" font-weight="700">꽝</text>
      <text x="94" y="92" font-size="12" text-anchor="middle" fill="#6f84b8" font-weight="700">꽝</text>`),

    wheel: wrap('wheel', '#2b3a75', '#151d45', `
      <ellipse cx="80" cy="92" rx="34" ry="5" fill="#0b1030" opacity=".6"/>
      <path d="M72 96 L80 54 L88 96 Z" fill="#8f6b1f"/>
      <g transform="translate(80 50)">
        <circle r="40" fill="#f2c14e"/><circle r="37" fill="#fff8e1"/>${wedges}
        <circle r="34" fill="none" stroke="#fff" stroke-width="1.2" opacity=".7"/>
        <circle r="8" fill="#f2c14e" stroke="#fff" stroke-width="2"/>
        <g fill="#fff">${[0, 45, 90, 135, 180, 225, 270, 315].map(d => `<circle cx="${(38.5 * Math.cos(d * Math.PI / 180)).toFixed(1)}" cy="${(38.5 * Math.sin(d * Math.PI / 180)).toFixed(1)}" r="1.8"/>`).join('')}</g>
      </g>
      <path d="M72 4 h16 l-8 16 z" fill="#ff4d5e" stroke="#fff" stroke-width="2" stroke-linejoin="round"/>
      <g fill="#ffd166"><path d="M18 20l2 5 5 2-5 2-2 5-2-5-5-2 5-2z"/><path d="M140 62l1.5 4 4 1.5-4 1.5-1.5 4-1.5-4-4-1.5 4-1.5z"/></g>`),

    card: wrap('card', '#22946a', '#12573f', `
      <ellipse cx="80" cy="60" rx="70" ry="34" fill="#fff" opacity=".06"/>
      <g transform="translate(80 58)">
        <g transform="rotate(-18) translate(-38 -4)"><rect x="-17" y="-25" width="34" height="50" rx="5" fill="#1c3f9c" stroke="#fff" stroke-width="2.5"/><path d="M0 -12 L9 0 L0 12 L-9 0 Z" fill="#f2c14e"/></g>
        <g transform="rotate(16) translate(38 -4)"><rect x="-17" y="-25" width="34" height="50" rx="5" fill="#1c3f9c" stroke="#fff" stroke-width="2.5"/><path d="M0 -12 L9 0 L0 12 L-9 0 Z" fill="#f2c14e"/></g>
        <g transform="translate(0 -10)"><rect x="-19" y="-28" width="38" height="56" rx="5" fill="#fff" stroke="#f2c14e" stroke-width="2.5"/>
          <path d="M0 -14l4.1 8.6 9.4 1.2-6.9 6.5 1.8 9.3L0 7.1l-8.4 4.5 1.8-9.3-6.9-6.5 9.4-1.2z" fill="#ff7a45"/>
          <text y="24" font-size="8" text-anchor="middle" fill="#12573f" font-weight="800">당첨</text></g>
      </g>`),

    race: wrap('race', '#bfe6ff', '#e8f6ff', `
      <circle cx="134" cy="18" r="9" fill="#ffd166"/>
      <path d="M0 40 q20 -12 40 0 t40 0 t40 0 t40 0 V100 H0 Z" fill="#7bd389"/>
      <rect y="48" width="160" height="44" fill="#d9744f"/>
      <g stroke="#fff" stroke-width="1.6" stroke-dasharray="7 5" opacity=".85"><path d="M0 62h160M0 77h160"/></g>
      <g transform="translate(132 48)"><rect width="10" height="44" fill="#fff"/>
        <g fill="#1d2433">${[0, 1, 2, 3, 4, 5, 6, 7, 8].map(i => `<rect x="${i % 2 ? 5 : 0}" y="${i * 5}" width="5" height="5"/>`).join('')}</g></g>
      <text x="100" y="60" font-size="15" text-anchor="middle" transform="translate(200 0) scale(-1 1)">🐎</text>
      <text x="62" y="75" font-size="15" text-anchor="middle" transform="translate(124 0) scale(-1 1)">🐇</text>
      <text x="30" y="90" font-size="15" text-anchor="middle" transform="translate(60 0) scale(-1 1)">🐢</text>
      <g stroke="#fff" stroke-width="2" stroke-linecap="round" opacity=".8"><path d="M76 55h10M72 59h8M38 70h10M34 74h7"/></g>`),

    plinko: wrap('plinko', '#3b2a86', '#17123f', `
      ${pegs}
      <path d="M80 4 L72 28 L88 40 L80 52 L96 64 L88 76" fill="none" stroke="#ffb84d" stroke-width="2" stroke-dasharray="2 4" stroke-linecap="round" opacity=".9"/>
      <circle cx="88" cy="76" r="6" fill="#ff9f1c" stroke="#fff" stroke-width="1.6"/>
      <g stroke="#8f86d9" stroke-width="2"><path d="M24 78v18M46 78v18M68 78v18M90 78v18M112 78v18M134 78v18"/></g>
      <g font-size="8" font-weight="800" text-anchor="middle">
        <rect x="27" y="82" width="16" height="12" rx="2" fill="#63e6be"/><rect x="49" y="82" width="16" height="12" rx="2" fill="#6c7ae0"/>
        <rect x="71" y="82" width="16" height="12" rx="2" fill="#ffd166"/><rect x="93" y="82" width="16" height="12" rx="2" fill="#6c7ae0"/><rect x="115" y="82" width="16" height="12" rx="2" fill="#ff8fa3"/>
        <text x="79" y="91" fill="#5b3d00">★</text></g>`),

    slot: wrap('slot', '#7a1f3d', '#35091b', `
      <g fill="#ffd166" opacity=".9"><circle cx="16" cy="14" r="2"/><circle cx="144" cy="20" r="2"/><circle cx="20" cy="84" r="1.6"/><circle cx="146" cy="78" r="1.6"/></g>
      <rect x="34" y="16" width="84" height="72" rx="10" fill="#e23b4e" stroke="#f2c14e" stroke-width="3"/>
      <rect x="44" y="8" width="64" height="16" rx="8" fill="#f2c14e"/><text x="76" y="20" font-size="9" font-weight="800" text-anchor="middle" fill="#7a1f3d">BLUE VEGAS</text>
      <rect x="42" y="32" width="68" height="34" rx="5" fill="#fff" stroke="#f2c14e" stroke-width="2.5"/>
      <path d="M64.7 32v34M87.3 32v34" stroke="#e6e9f2" stroke-width="1.5"/>
      <g font-size="20" font-weight="800" text-anchor="middle" fill="#e23b4e" font-family="'Space Grotesk',sans-serif"><text x="53.3" y="56">7</text><text x="76" y="56">7</text><text x="98.7" y="56">7</text></g>
      <rect x="54" y="72" width="44" height="8" rx="4" fill="#a81e33"/>
      <path d="M118 52 h8 v-24" fill="none" stroke="#cfd4e2" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/><circle cx="126" cy="26" r="6" fill="#ff7a45" stroke="#fff" stroke-width="1.5"/>`),

    balloon: wrap('balloon', '#a9dcff', '#e9f7ff', `
      <g fill="#fff" opacity=".9"><ellipse cx="30" cy="22" rx="16" ry="7"/><ellipse cx="42" cy="18" rx="10" ry="6"/><ellipse cx="128" cy="70" rx="18" ry="7"/><ellipse cx="116" cy="66" rx="10" ry="6"/></g>
      <g stroke="#7d8db3" stroke-width="1.2" fill="none"><path d="M54 60 q6 14 22 34"/><path d="M82 52 q-2 18 -4 42"/><path d="M110 60 q-10 16 -30 34"/></g>
      <g><ellipse cx="54" cy="38" rx="17" ry="21" fill="#ff6b81"/><ellipse cx="48" cy="29" rx="4" ry="7" fill="#fff" opacity=".45"/><path d="M51 58h6l-3 5z" fill="#ff6b81"/></g>
      <g><ellipse cx="110" cy="38" rx="17" ry="21" fill="#5c7cfa"/><ellipse cx="104" cy="29" rx="4" ry="7" fill="#fff" opacity=".45"/><path d="M107 58h6l-3 5z" fill="#5c7cfa"/></g>
      <g><ellipse cx="82" cy="28" rx="19" ry="23" fill="#ffd43b"/><ellipse cx="75" cy="18" rx="4.5" ry="8" fill="#fff" opacity=".5"/><path d="M79 50h6l-3 5z" fill="#ffd43b"/>
        <text x="82" y="34" font-size="15" font-weight="800" text-anchor="middle" fill="#8a5a00">?</text></g>`),

    // --- 실시간 놀이 — 아래 LIVE 꼬리표로 구분한다 ---
    rps: wrap('rps', '#ff9a6b', '#ff5c8a', `
      <g fill="#fff" opacity=".14"><circle cx="20" cy="18" r="26"/><circle cx="146" cy="88" r="30"/></g>
      <g font-size="30" text-anchor="middle">
        <g transform="rotate(-10 40 50)"><circle cx="40" cy="48" r="24" fill="#fff"/><text x="40" y="59">✊</text></g>
        <g transform="rotate(8 120 50)"><circle cx="120" cy="48" r="24" fill="#fff"/><text x="120" y="59">✌️</text></g>
      </g>
      <path d="M84 26 L72 50 h9 l-5 18 16-26 h-9 l5-16 z" fill="#ffe066" stroke="#fff" stroke-width="2" stroke-linejoin="round"/>
      <rect x="56" y="80" width="48" height="14" rx="7" fill="#16223b" opacity=".78"/><circle cx="66" cy="87" r="3" fill="#ff5c5c"/>
      <text x="85" y="90.5" font-size="8.5" font-weight="800" text-anchor="middle" fill="#fff" font-family="'Space Grotesk',sans-serif">LIVE</text>`),

    ox: wrap('ox', '#2bb7a3', '#1f6fd6', `
      <g fill="#fff" opacity=".12"><circle cx="150" cy="10" r="30"/><circle cx="8" cy="92" r="26"/></g>
      <rect x="14" y="14" width="60" height="60" rx="12" fill="#fff"/><circle cx="44" cy="44" r="17" fill="none" stroke="#1c5de5" stroke-width="8"/>
      <rect x="86" y="14" width="60" height="60" rx="12" fill="#fff"/><path d="M102 30 L130 58 M130 30 L102 58" stroke="#e8553e" stroke-width="8" stroke-linecap="round"/>
      <circle cx="80" cy="44" r="11" fill="#ffd43b" stroke="#fff" stroke-width="2.5"/><text x="80" y="49" font-size="14" font-weight="800" text-anchor="middle" fill="#7a5200">?</text>
      <rect x="56" y="80" width="48" height="14" rx="7" fill="#16223b" opacity=".78"/><circle cx="66" cy="87" r="3" fill="#ff5c5c"/>
      <text x="85" y="90.5" font-size="8.5" font-weight="800" text-anchor="middle" fill="#fff" font-family="'Space Grotesk',sans-serif">LIVE</text>`),

    bak: wrap('bak', '#ffb347', '#e8553e', `
      <path d="M0 14 Q80 34 160 10" fill="none" stroke="#fff" stroke-width="1.2" opacity=".8"/>
      <g>${[0, 1, 2, 3, 4, 5, 6, 7].map(i => `<path d="M${10 + i * 20} ${17 + (i < 4 ? i * 2.4 : (7 - i) * 2.6)} l10 0 l-5 9 z" fill="${['#2f6fed', '#fff', '#ffd166', '#12a071'][i % 4]}"/>`).join('')}</g>
      <path d="M118 96 V26 H84 V34" fill="none" stroke="#7a5a34" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>
      <path d="M84 34 a22 22 0 0 0 0 44 z" fill="#2f6fed" stroke="#16223b" stroke-width="1.2" transform="rotate(14 84 34) translate(-3 0)"/>
      <path d="M84 34 a22 22 0 0 1 0 44 z" fill="#fff6e0" stroke="#16223b" stroke-width="1.2" transform="rotate(-14 84 34) translate(3 0)"/>
      <path d="M76 52 h16 l1 40 l-9 -6 l-9 6 z" fill="#fffdf4" stroke="#d6342a" stroke-width="1.6"/>
      <path d="M84 58 v6 M84 68 v6 M84 78 v4" stroke="#c0261d" stroke-width="2.4" stroke-linecap="round"/>
      <g>${[[58, 46, '#ffd166'], [108, 50, '#fff'], [64, 70, '#12a071'], [104, 74, '#2f6fed'], [52, 60, '#fff'], [112, 62, '#ffd166'], [70, 86, '#e8553e']].map(c => `<rect x="${c[0]}" y="${c[1]}" width="5" height="3.4" fill="${c[2]}" transform="rotate(${c[0] * 7} ${c[0]} ${c[1]})"/>`).join('')}</g>
      <circle cx="30" cy="84" r="6" fill="#fff" stroke="#16223b" stroke-width="1.2"/><path d="M26 84 h8" stroke="#e8553e" stroke-width="1.4"/>
      <path d="M36 76 q14 -22 34 -26" fill="none" stroke="#fff" stroke-width="2" stroke-dasharray="2 5" stroke-linecap="round"/>`),
    dash: wrap('dash', '#39b36b', '#127a5c', `
      <path d="M52 0 L108 0 L132 100 L28 100 Z" fill="#3a3f4b"/>
      <path d="M52 0 L28 100" stroke="#fff" stroke-width="3" stroke-dasharray="7 6"/><path d="M108 0 L132 100" stroke="#fff" stroke-width="3" stroke-dasharray="7 6"/>
      <path d="M71 0 L62 100 M89 0 L98 100" stroke="#fff" stroke-width="2" stroke-dasharray="9 8" opacity=".55"/>
      <g transform="translate(60 30)"><path d="M-7 8 L0 -9 L7 8 Z" fill="#ff8a3d"/><rect x="-9" y="8" width="18" height="4" rx="1.5" fill="#fff"/><rect x="-4" y="-1" width="8" height="3" fill="#fff"/></g>
      <circle cx="96" cy="26" r="9" fill="#ffd43b" stroke="#fff" stroke-width="2"/><path d="M98 19 L92 27 h4 l-2 6 6-8 h-4 z" fill="#b06a00"/>
      <ellipse cx="103" cy="58" rx="10" ry="6" fill="#7a808c"/><ellipse cx="100" cy="56" rx="4" ry="2" fill="#a4aab5"/>
      <g transform="translate(74 62)"><ellipse cx="2" cy="8" rx="13" ry="19" fill="#000" opacity=".25"/>
        <rect x="-13" y="-14" width="5" height="10" rx="1.5" fill="#16181d"/><rect x="8" y="-14" width="5" height="10" rx="1.5" fill="#16181d"/>
        <rect x="-13" y="8" width="5" height="10" rx="1.5" fill="#16181d"/><rect x="8" y="8" width="5" height="10" rx="1.5" fill="#16181d"/>
        <rect x="-10" y="-20" width="20" height="42" rx="7" fill="#e8553e"/><rect x="-7" y="-9" width="14" height="9" rx="3" fill="#bfe3ff"/><rect x="-1.5" y="-20" width="3" height="9" fill="#fff"/></g>
      <rect x="56" y="80" width="48" height="14" rx="7" fill="#16223b" opacity=".78"/><circle cx="66" cy="87" r="3" fill="#ff5c5c"/>
      <text x="85" y="90.5" font-size="8.5" font-weight="800" text-anchor="middle" fill="#fff" font-family="'Space Grotesk',sans-serif">LIVE</text>`),
  };
})();
