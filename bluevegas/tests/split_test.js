/* BlueVegas 금액 나누기 시험 —  node bluevegas/tests/split_test.js
 * 전체금액·상한액·당첨자 수가 무엇이든: 합이 맞고, 상한을 넘지 않고, 0원이 없고, 단위에 맞아야 한다. */
const { splitMoney, plinkoSteps, raceOrder } = require('../static/play.js');

let pass = 0, fail = 0;
const ok = (c, name) => { if (c) pass++; else { fail++; console.log('  실패: ' + name); } };
const throws = (fn, needle, name) => {
  try { fn(); ok(false, name + ' (오류가 나지 않음)'); } catch (e) { ok(e.message.includes(needle), name + ' — ' + e.message); }
};

for (const random of [true, false]) {
  for (let i = 0; i < 3000; i++) {
    const unit = [100, 500, 1000, 5000][i % 4];
    const winners = 1 + Math.floor(Math.random() * 20);
    const total = unit * (winners + Math.floor(Math.random() * 200)) + (i % 3 ? 0 : 37);   // 단위에 안 맞는 끝전
    const fair = Math.ceil(Math.floor(total / unit) / winners) * unit;
    const cap = i % 2 ? 0 : fair + unit * Math.floor(Math.random() * 5);
    const a = splitMoney(total, winners, cap, unit, random);
    const sum = a.reduce((x, y) => x + y, 0);
    const good = a.length === winners && sum === Math.floor(total / unit) * unit
      && a.every(v => v >= unit && v % unit === 0 && (!cap || v <= cap))
      && a.every((v, k) => k === 0 || a[k - 1] >= v);
    if (!good) { ok(false, `나누기 total=${total} winners=${winners} cap=${cap} unit=${unit} → ${a}`); break; }
    if (!random && a[0] - a[a.length - 1] > unit) { ok(false, `똑같이 나누기인데 차이가 큼 → ${a}`); break; }
  }
  ok(true, '');
}
ok(new Set(splitMoney(100000, 8, 0, 1000, true)).size > 2, '무작위는 금액이 여러 가지로 갈린다');
ok(splitMoney(30000, 3, 10000, 1000, true).join() === '10000,10000,10000', '상한에 꽉 차면 모두 상한액');
throws(() => splitMoney(30000, 0, 0, 1000, true), '당첨자가 없습니다', '당첨자 0');
throws(() => splitMoney(0, 3, 0, 1000, true), '전체금액을 먼저', '전체금액 없음');
throws(() => splitMoney(2000, 3, 0, 1000, true), '전체금액이 작아', '금액 부족');
throws(() => splitMoney(30000, 3, 5000, 1000, true), '다 나눌 수 없습니다', '상한 때문에 못 나눔');
throws(() => splitMoney(30000, 3, 500, 1000, true), '단위보다 작습니다', '상한이 단위보다 작음');

// 구슬 길 — 어느 칸에서 어느 칸으로 가든 딱 R 번 튕겨 닿고, 판 밖으로 나가지 않는다
{
  let good = true;
  for (let n = 2; n <= 30 && good; n++) {
    const max = 2 * n - 1, R = 10;
    for (let target = 1; target <= max && good; target += 2) {
      for (let start = 1; start <= max; start += 2) {
        if (Math.abs(start - target) > R - 2) continue;
        const st = plinkoSteps(start, target, R, max);
        let u = start, inside = true;
        st.forEach(v => { u += v; if (u < 1 || u > max) inside = false; });
        if (st.length !== R || u !== target || !inside) { good = false; ok(false, `구슬 길 n=${n} ${start}→${target}: ${st}`); break; }
      }
    }
  }
  ok(good, '구슬 길');
}
// 달리기 순위 — 받기는 큰 상품이 먼저·꽝이 꼴찌, 내기는 통과가 먼저·많이 내는 사람이 꼴찌
{
  const m = { slots: [{ amount: 5000, blank: 0 }, { amount: 0, blank: 1 }, { amount: 20000, blank: 0 }, { amount: 0, blank: 1 }], assign: [1, 2, 0, 3] };
  const players = [{}, {}, {}, {}];
  ok(raceOrder({ purpose: 'gift', players }, m).join() === '1,2,0,3', '달리기 순위(받기)');
  ok(raceOrder({ purpose: 'pay', players }, m).join() === '0,3,2,1', '달리기 순위(내기)');
}

console.log(`\nBlueVegas 금액 나누기: 통과 ${pass} · 실패 ${fail}`);
process.exit(fail ? 1 : 0);
