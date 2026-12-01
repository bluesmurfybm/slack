/* BlueVegas 박 터트리기 시험 —  node bluevegas/tests/bak_test.js
 * 화면의 계산(static/bak.js)과 서버의 계산(lib/bak.php)이 같은 답을 내는지 본다 — 화면이 '맞았다'고 그렸는데
 * 서버가 '빗나갔다'고 하면 안 된다. 서버가 만든 진짜 코스로 던지기 수천 개를 양쪽에서 돌려 견준다.
 * php 가 PATH 에 있어야 한다(없으면 BV_PHP 로 알려 준다).
 */
const { execFileSync } = require('child_process');
const path = require('path');
const BAK = require('../static/bak.js');

let pass = 0, fail = 0;
const ok = (c, name) => { if (c) pass++; else { fail++; console.log('  실패: ' + name); } };

const lib = path.join(__dirname, '..', 'lib').split(path.sep).join('/');
const php = `require '${lib}/http.php'; require '${lib}/games.php'; mt_srand(7); $o = [];
  foreach (array_keys(BV_BAK_LEVELS) as $lv) { $C = bv_bak_course($lv); $shots = [];
    for ($i = 0; $i < 1500; $i++) { $t = mt_rand(0, $C['limit'] * 1000); $a = mt_rand($C['amin'], $C['amax']); $p = mt_rand(0, 100);
      $r = bv_bak_sim($C, $t, $a, $p); $shots[] = [$t, $a, $p, $r['hit'] ? 1 : 0, $r['dmg'], $r['steps']]; }
    $o[] = ['course' => $C, 'shots' => $shots]; }
  echo json_encode($o);`;
const sets = JSON.parse(execFileSync(process.env.BV_PHP || 'php', ['-r', php], { maxBuffer: 1 << 26 }).toString());

for (const { course: C, shots } of sets) {
  let diff = 0, hits = 0, first = '';
  for (const [t, a, p, hit, dmg, steps] of shots) {
    const r = BAK.sim(C, t, a, p);
    if (hit) hits++;
    if ((r.hit ? 1 : 0) !== hit || r.dmg !== dmg || r.steps !== steps) { diff++; if (!first) first = `t=${t} a=${a} p=${p} — 서버 ${hit}/${dmg}/${steps}, 화면 ${r.hit ? 1 : 0}/${r.dmg}/${r.steps}`; }
  }
  ok(diff === 0, `계산(${C.level}) — 서버와 화면이 ${diff}건 다르다. ${first}`);
  ok(hits > shots.length * 0.05 && hits < shots.length * 0.6, `아무렇게나 던지면 가끔만 맞는다(${C.level}) — ${hits}/${shots.length}`);
  console.log(`  ${C.level}: 아무렇게나 던져 맞힌 것 ${hits}/${shots.length}`);

  // 겨눌 수 있는가 — 구간마다 정통으로 맞는 각도가 있다
  let noAim = 0, path = [];
  C.segs.forEach((s, i) => { if (BAK.solve(C, i * C.seg * 1000 + 1, 90) == null) noAim++; });
  ok(noAim === 0, `겨누기(${C.level}) — 맞힐 각도가 없는 구간 ${noAim}개`);
  const a = BAK.solve(C, 1, 90), r = BAK.sim(C, 1, a, 90, path);
  ok(r.hit && r.acc > 0.8 && path.length === r.steps * 2, `길(${C.level}) — 걸음마다 자리를 담는다`);
  ok(BAK.segAt(C, -5) === C.segs[0] && BAK.segAt(C, 9e9) === C.segs[C.segs.length - 1], `구간(${C.level}) — 범위를 벗어난 때는 처음·끝 구간`);
}

console.log(`\nBlueVegas 박 터트리기: 통과 ${pass} · 실패 ${fail}`);
process.exit(fail ? 1 : 0);
