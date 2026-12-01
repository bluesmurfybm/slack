/* BlueVegas 장애물 레이스 시험 —  node bluevegas/tests/dash_test.js
 * 서버가 만든 진짜 코스(lib/dash.php)를 받아, 화면 없이 계산(static/dash.js)만 돌려 본다:
 *   가만히 있어도 제한 시간 안에 들어온다 / 잘 피하면 쉬움에서는 한 번도 안 부딪힌다 /
 *   어떻게 달려도 서버가 받아 주는 가장 빠른 기록(min_ms)보다 빠를 수 없다.
 * php 가 PATH 에 있어야 한다(없으면 BV_PHP 로 알려 준다).
 */
const { execFileSync } = require('child_process');
const path = require('path');
const DASH = require('../static/dash.js');

let pass = 0, fail = 0;
const ok = (c, name) => { if (c) pass++; else { fail++; console.log('  실패: ' + name); } };

const lib = path.join(__dirname, '..', 'lib').replace(/\\/g, '/');
const php = `require '${lib}/http.php'; require '${lib}/games.php'; $o = [];
  foreach (array_keys(BV_DASH_LEVELS) as $lv) for ($i = 0; $i < 40; $i++) $o[] = bv_dash_course($lv); echo json_encode($o);`;
const courses = JSON.parse(execFileSync(process.env.BV_PHP || 'php', ['-r', php], { maxBuffer: 1 << 26 }).toString());

/** 코스를 끝까지 달린다. drive(course, st) 가 걸음마다 칸을 고른다(-1·0·1). */
function run(course, drive) {
  const st = DASH.newState(course);
  let guard = 0;
  while (!st.done && guard++ < 120 * 600) {
    const d = drive ? drive(course, st) : 0;
    if (d) DASH.move(course, st, d);
    DASH.step(course, st, DASH.STEP);
  }
  return st;
}

/** 앞줄을 보고 피한다 — 다음 줄에 장애물이 없는 칸(부스터가 있으면 그 칸)으로 한 걸음에 한 칸씩 */
function dodge(course, st) {
  const items = course.items;
  let i = st.idx;
  if (i >= items.length) return 0;
  const pos = items[i][0], blocked = new Set();
  let boost = -1;
  for (; i < items.length && items[i][0] === pos; i++) { if (items[i][2] === 'x') blocked.add(items[i][1]); else boost = items[i][1]; }
  let want = st.lane;
  if (boost >= 0) want = boost;
  else if (blocked.has(st.lane)) want = [0, 1, 2].filter(l => !blocked.has(l)).sort((a, b) => Math.abs(a - st.lane) - Math.abs(b - st.lane))[0];
  return Math.sign(want - st.lane);
}

const by = {};
for (const c of courses) {
  const idle = run(c), good = run(c, dodge), wild = run(c, () => (Math.random() < 0.02 ? (Math.random() < 0.5 ? -1 : 1) : 0));
  const r = by[c.level] || (by[c.level] = { bad: '', idle: [], good: [], hits: 0 });
  for (const [who, st] of [['가만히', idle], ['피하기', good], ['아무렇게나', wild]]) {
    if (!st.done) r.bad = `${who} — 끝까지 못 갔다`;
    else if (st.t > c.limit) r.bad = `${who} — 제한 시간 ${c.limit}초를 넘겼다(${st.t.toFixed(1)}초)`;
    else if (st.t * 1000 < c.min_ms) r.bad = `${who} — 서버가 안 받는 기록(${st.t.toFixed(2)}초 < ${c.min_ms}ms)`;
  }
  if (good.t >= idle.t) r.bad = `피했는데 더 느리다 (${good.t.toFixed(1)} ≥ ${idle.t.toFixed(1)})`;
  r.idle.push(idle.t); r.good.push(good.t); r.hits += good.hits;
}
const avg = a => a.reduce((x, y) => x + y, 0) / a.length;
for (const lv of Object.keys(by)) {
  const r = by[lv];
  ok(r.bad === '', `코스(${lv}) — ${r.bad}`);
  ok(avg(r.good) < avg(r.idle) - 3, `코스(${lv}) — 잘 피하면 확실히 빠르다 (피하기 ${avg(r.good).toFixed(1)}초 · 가만히 ${avg(r.idle).toFixed(1)}초)`);
  console.log(`  ${lv}: 피하기 ${avg(r.good).toFixed(1)}초 · 가만히 ${avg(r.idle).toFixed(1)}초 · 피하다 부딪힘 ${r.hits}번/${r.good.length}판`);
}
ok(by.easy.hits === 0, `쉬움은 한 줄에 하나뿐이라 보고 피하면 안 부딪힌다 (${by.easy.hits}번)`);

// 계산 규칙
{
  const c = { len: 20, lanes: 3, speed: 5, stun: 1, stun_rate: 0.5, boost: [2, 1], zones: [[10, 16, 'mud', 0.5]], items: [[4, 1, 'x'], [8, 1, 'b'], [9, 1, 'x']] };
  const st = DASH.newState(c), seen = [];
  ok(st.lane === 1 && !DASH.move(c, st, 0) && DASH.move(c, st, -1) && !DASH.move(c, st, -1) && st.lane === 0, '칸 옮기기 — 길 밖으로는 못 나간다');
  DASH.move(c, st, 1);
  while (!st.done) DASH.step(c, st, DASH.STEP, (n, v) => seen.push(n + (v ? ':' + v : '')));
  ok(seen.join() === 'hit,boost,hit,zone:mud,zone,finish', '부딪힘·부스터·구간·완주를 차례로 알린다 — ' + seen.join());
  ok(st.hits === 2 && st.boosts === 1 && st.pos === 20, '부딪히면 부스터가 꺼지고, 다음 장애물에 또 부딪힌다');
  const idle = DASH.newState(c);
  DASH.move(c, idle, 1); DASH.move(c, idle, 1);   // 빈 칸으로만
  while (!idle.done) DASH.step(c, idle, DASH.STEP);
  ok(Math.abs(idle.t - (10 / 5 + 6 / 2.5 + 4 / 5)) < 0.02 && idle.hits === 0, `구간 속도 — 진흙에서는 느리다 (${idle.t.toFixed(3)}초)`);
}

console.log(`\nBlueVegas 장애물 레이스: 통과 ${pass} · 실패 ${fail}`);
process.exit(fail ? 1 : 0);
