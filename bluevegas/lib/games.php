<?php
/**
 * BlueVegas 판 — 검증·저장·추첨·통계.
 *
 *  추첨은 서버가 한다(random_int). 화면의 사다리·돌림판·카드는 서버가 이미 정한 결과를
 *  보여 주는 연출일 뿐이라, 브라우저를 만져서 결과를 바꿀 수 없다.
 *
 *  세 놀이 모두 모양은 같다 — 참가자 N 명에 자리 N 개(상품 + 꽝)를 하나씩 맞춘다.
 *   - 사다리: 가로줄을 무작위로 놓고 아래 자리도 섞는다. 누가 무엇을 뽑는지는 사다리를 타면 나온다
 *   - 그 밖(돌림판·카드·달리기·구슬·슬롯머신·풍선): 자리를 섞어 참가자 순서대로 하나씩 준다
 *
 *  이 파일의 함수는 PDO 를 인자로 받는다 — 시험(tests/games_test.php)이 메모리 SQLite 로 돌린다.
 */

// 놀이를 늘릴 때는 여기와 화면(static/play.js 의 KIND_ICON·drawStage·ANIM, index.php 의 #fKind)만 고친다.
// 사다리 말고는 모두 '자리를 섞어 하나씩 준다' 는 같은 추첨이고, 보여 주는 방법만 다르다.
require_once __DIR__ . '/live.php';   // 실시간 놀이(가위바위보·OX) — 옵션 다듬기와 진행

const BV_KINDS    = [
    'ladder'  => '사다리',
    'wheel'   => '돌림판',
    'card'    => '카드 뽑기',
    'race'    => '달리기 경주',
    'plinko'  => '구슬 떨어뜨리기',
    'slot'    => '슬롯머신',
    'balloon' => '풍선 터뜨리기',
    'rps'     => '가위바위보',      // 여기부터 실시간 놀이 — 참가자가 직접 낸다(lib/live.php)
    'ox'      => 'OX 퀴즈',
    'dash'    => '장애물 레이스',   // 각자 화면에서 직접 달린다(lib/dash.php)
    'bak'     => '박 터트리기',     // 팀끼리 콩주머니를 던져 먼저 터트린다(lib/bak.php)
    'dart'    => '풍선 다트',       // 풍선 터뜨리기의 다른 방식 — 다트를 던져 먼저 터트린 사람이 가져간다(lib/dart.php)
];
const BV_PURPOSES = ['gift' => '받기', 'pay' => '내기'];

// 혼자서도 한다(참가자 1명). 그때는 자리(상품+꽝)가 몇 개든 되고 — 추첨 놀이는 그 가운데 하나를 뽑고,
// 실시간 놀이는 도전에 성공하면 가장 좋은 것·실패하면 가장 나쁜 것을 받는다(lib/live.php).
// 달리기 경주만은 겨룰 상대가 있어야 해서 둘부터다.
const BV_MIN_PLAYERS = 1;
const BV_MIN_PLAYERS_KIND = ['race' => 2];
const BV_MAX_PLAYERS = 30;   // 사다리 한 화면에 그릴 수 있는 만큼
const BV_BLANK_LABEL = '꽝';
const BV_WHEEL_MAX   = 36;   // 돌림판의 칸(상품+꽝)은 많아야 이만큼 — 그보다 많으면 글자가 안 보인다

/* ================= 검증 ================= */

/**
 * 화면이 보낸 판을 다듬는다. 틀리면 BvError.
 * $members 는 [email => name] — 참가자의 email 이 여기 없으면 외부 사람으로 보고 email 을 비운다.
 */
function bv_clean_game(array $in, array $members) {
    $g = [
        'title'      => bv_clip($in['title'] ?? '', 80),
        'kind'       => (string)($in['kind'] ?? ''),
        'purpose'    => (string)($in['purpose'] ?? 'gift'),
        'memo'       => bv_clip($in['memo'] ?? '', 300),
        'budget'     => bv_won($in['budget'] ?? 0),
        'cap'        => bv_won($in['cap'] ?? 0),
        'blank_count'=> max(0, (int)($in['blank_count'] ?? 0)),
        'hide_prize' => empty($in['hide_prize']) ? 0 : 1,
        'pick_number'=> empty($in['pick_number']) ? 0 : 1,
        'price_only' => empty($in['price_only']) ? 0 : 1,
    ];
    $g['opts'] = bv_clean_opts($g['kind'], $in['opts'] ?? null);
    if ($g['title'] === '') throw new BvError('판 이름을 적어 주세요');
    if (!isset(BV_KINDS[$g['kind']])) throw new BvError('놀이 종류를 골라 주세요');
    if (!isset(BV_PURPOSES[$g['purpose']])) throw new BvError('받기/내기 구분이 올바르지 않습니다');
    if ($g['kind'] !== 'ladder') $g['pick_number'] = 0;   // 번호 고르기는 사다리에만 있다

    // 참가자 — 같은 구성원을 두 번 넣지 못한다. 외부 사람은 이름만 있다.
    $players = [];
    $seen = [];
    foreach ((array)($in['players'] ?? []) as $p) {
        if (!is_array($p)) continue;
        $email = strtolower(trim((string)($p['email'] ?? '')));
        if ($email !== '' && isset($members[$email])) {
            if (isset($seen[$email])) continue;
            $seen[$email] = true;
            $players[] = ['name' => $members[$email], 'email' => $email];
        } else {
            $name = bv_clip($p['name'] ?? '', 30);
            if ($name === '') continue;
            $players[] = ['name' => $name, 'email' => ''];
        }
    }
    $n = count($players);
    $min = BV_MIN_PLAYERS_KIND[$g['kind']] ?? BV_MIN_PLAYERS;
    if ($n < $min) throw new BvError($min > 1 ? BV_KINDS[$g['kind']] . "은(는) 참가자가 {$min}명 이상이어야 합니다" : '참가자를 한 명 이상 넣어 주세요');
    if ($n > BV_MAX_PLAYERS) throw new BvError('참가자는 ' . BV_MAX_PLAYERS . '명까지 넣을 수 있습니다');

    // 상품 — 이름이 비어 있고 금액만 있으면 금액을 이름으로 쓴다
    $prizes = [];
    $qtySum = 0;
    $amountSum = 0;
    foreach ((array)($in['prizes'] ?? []) as $p) {
        if (!is_array($p)) continue;
        $label  = bv_clip($p['label'] ?? '', 40);
        $amount = bv_won($p['amount'] ?? 0);
        $qty    = (int)($p['qty'] ?? 1);
        if ($label === '' && $amount === 0) continue;
        if ($qty < 1) continue;
        // 가격만 보여 주는 판에서 금액이 없으면 화면에 보일 것이 없다
        if ($g['price_only'] && $amount === 0) throw new BvError("가격만 표시하려면 '{$label}' 에도 금액을 적어 주세요");
        if ($label === '') $label = number_format($amount) . '원';
        if ($g['cap'] > 0 && $amount > $g['cap']) {
            throw new BvError("'{$label}' 이(가) 1인 상한액 " . number_format($g['cap']) . '원을 넘습니다');
        }
        $prizes[] = ['label' => $label, 'amount' => $amount, 'qty' => $qty];
        $qtySum += $qty;
        $amountSum += $amount * $qty;
        if ($qtySum > max(BV_MAX_PLAYERS, BV_DART_MAX)) break;
    }
    if ($qtySum < 1) throw new BvError('상품(또는 걸릴 것)을 하나 이상 넣어 주세요');
    if ($g['budget'] > 0 && $amountSum > $g['budget']) {
        throw new BvError('상품 금액 합 ' . number_format($amountSum) . '원이 전체금액 ' . number_format($g['budget']) . '원을 넘습니다');
    }
    if ($g['kind'] === 'dart') {
        // 풍선 다트 — 풍선(상품+꽝)은 참가자보다 많아도 된다. 갯수는 옵션(balloons)으로 정하고, 안 정했으면 참가자 수만큼
        $want = $g['opts']['balloons'] ?: $n;
        if ($want < $n) throw new BvError("풍선이 {$want}개라 참가자 {$n}명보다 적습니다. 풍선 갯수를 늘려 주세요");
        if ($qtySum + $g['blank_count'] !== $want) {
            throw new BvError("풍선은 {$want}개인데 상품 {$qtySum}개 + 꽝 {$g['blank_count']}개 = " . ($qtySum + $g['blank_count']) . '개입니다. 갯수를 풍선 수에 맞춰 주세요');
        }
    } elseif ($g['kind'] === 'wheel' && $g['opts']['face'] === 'name') {
        // 이름 돌림판 — 판에는 사람 이름이 적히고, 상품(등수)마다 한 번씩 돌려 받을 사람을 뽑는다. 뽑힌 사람은 판에서 빠진다.
        // 안 뽑힌 사람이 꽝이므로 꽝 갯수는 적어 낸 값과 상관없이 '참가자 − 상품' 이다
        if ($n < 2) throw new BvError('이름 돌림판은 참가자가 2명 이상이어야 합니다');
        if ($qtySum > $n) throw new BvError("뽑을 것이 {$qtySum}개라 참가자 {$n}명보다 많습니다. 한 사람은 한 번만 뽑힙니다 — 갯수를 줄여 주세요");
        $g['blank_count'] = $n - $qtySum;
    } elseif ($g['kind'] === 'wheel') {
        // 돌림판 — 칸(상품+꽝)을 참가자 수에 맞추지 않아도 된다. '1등·2등·3등·꽝' 처럼 몇 칸만 두고 모두가 돌릴 수 있다.
        // 다만 뽑힌 칸을 빼고 돌리는 판은 사람마다 한 칸씩 없어지므로 칸이 참가자 수 이상이어야 한다
        $sum = $qtySum + $g['blank_count'];
        if ($sum > BV_WHEEL_MAX) throw new BvError('돌림판의 칸(상품+꽝)은 ' . BV_WHEEL_MAX . '개까지 넣을 수 있습니다');
        if ($g['opts']['remove'] && $sum < $n) {
            throw new BvError("뽑힌 칸을 빼고 돌리는 판은 칸이 참가자 수만큼은 있어야 합니다 (칸 {$sum}개 / 참가 {$n}명). 칸을 늘리거나 '뽑힌 칸 그대로 두기'로 바꿔 주세요");
        }
    } elseif ($n === 1) {
        if ($qtySum + $g['blank_count'] > BV_MAX_PLAYERS) throw new BvError('상품과 꽝은 합쳐서 ' . BV_MAX_PLAYERS . '개까지 넣을 수 있습니다');
    } elseif ($qtySum + $g['blank_count'] !== $n) {
        throw new BvError("참가자는 {$n}명인데 상품 {$qtySum}개 + 꽝 {$g['blank_count']}개 = " . ($qtySum + $g['blank_count'])
            . '개입니다. 갯수를 참가자 수에 맞춰 주세요');
    }

    $g['players'] = $players;
    $g['prizes']  = $prizes;
    return $g;
}

/* ================= 추첨 ================= */

/** 0..n-1 을 섞는다 (Fisher–Yates, random_int) */
function bv_shuffle(array $a) {
    for ($i = count($a) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$a[$i], $a[$j]] = [$a[$j], $a[$i]];
    }
    return $a;
}

/** 상품 목록 + 꽝 → 자리 목록(섞기 전) */
function bv_slots(array $prizes, $blankCount) {
    $slots = [];
    foreach ($prizes as $p) {
        for ($i = 0; $i < $p['qty']; $i++) {
            $slots[] = ['label' => $p['label'], 'amount' => (int)$p['amount'], 'blank' => 0];
        }
    }
    for ($i = 0; $i < $blankCount; $i++) {
        $slots[] = ['label' => BV_BLANK_LABEL, 'amount' => 0, 'blank' => 1];
    }
    return $slots;
}

/**
 * 사다리 가로줄. [행, 왼쪽 세로줄] 의 목록이다.
 * 한 행에서 이웃한 두 칸에 나란히 놓지 않는다(어느 쪽으로 갈지 모호해진다).
 * 세로줄 사이마다 적어도 하나는 놓는다 — 하나도 없으면 그쪽으로는 아예 건너가지 못한다.
 */
function bv_ladder_rungs($n, $rows) {
    $has = [];   // "행:칸" => true
    for ($r = 0; $r < $rows; $r++) {
        $c = 0;
        while ($c < $n - 1) {
            if (random_int(0, 99) < 45) { $has["$r:$c"] = true; $c += 2; }
            else $c++;
        }
    }
    for ($c = 0; $c < $n - 1; $c++) {
        $found = false;
        for ($r = 0; $r < $rows; $r++) if (isset($has["$r:$c"])) { $found = true; break; }
        if ($found) continue;
        foreach (bv_shuffle(range(0, $rows - 1)) as $r) {
            if (!isset($has["$r:" . ($c - 1)]) && !isset($has["$r:" . ($c + 1)])) { $has["$r:$c"] = true; break; }
        }
    }
    $out = [];
    for ($r = 0; $r < $rows; $r++) {
        for ($c = 0; $c < $n - 1; $c++) if (isset($has["$r:$c"])) $out[] = [$r, $c];
    }
    return $out;
}

/** 위 $start 번 세로줄에서 타고 내려가면 닿는 아래 세로줄 */
function bv_ladder_trace(array $rungs, $rows, $start) {
    $has = [];
    foreach ($rungs as [$r, $c]) $has["$r:$c"] = true;
    $col = $start;
    for ($r = 0; $r < $rows; $r++) {
        if (isset($has["$r:$col"])) $col++;
        elseif (isset($has["$r:" . ($col - 1)])) $col--;
    }
    return $col;
}

/**
 * 결과를 뽑는다.
 *   slots  — 자리(섞은 뒤). 사다리는 아래쪽 왼→오 순서, 돌림판·카드는 처음 놓이는 순서
 *   assign — assign[참가자 순번] = 그 사람이 뽑은 자리 번호
 *   rungs·rows — 사다리일 때만
 */
function bv_build_result($kind, $playerCount, array $prizes, $blankCount, $cols = null, array $opts = []) {
    if ($kind === 'wheel' && ($opts['face'] ?? '') === 'name' && $playerCount >= 2) {
        // 이름 돌림판 — 자리는 섞지 않는다(적은 순서 = 뽑는 순서). 상품마다 아직 안 뽑힌 사람 가운데 한 명.
        //   spins — 돌리는 차례대로 [자리 번호, 뽑힌 참가자 순번]. 안 뽑힌 사람은 남은 꽝 자리를 받는다
        $q = 0;
        foreach ($prizes as $p) $q += (int)$p['qty'];
        if ($q > $playerCount) throw new BvError('뽑을 것이 참가자 수보다 많습니다');
        $slots = bv_slots($prizes, $playerCount - $q);
        $who = bv_shuffle(range(0, $playerCount - 1));
        $assign = [];
        $spins = [];
        foreach ($who as $k => $seq) {
            $assign[$seq] = $k;
            if ($k < $q) $spins[] = [$k, $seq];
        }
        ksort($assign);
        if (!empty($opts['from_last'])) $spins = array_reverse($spins);
        return ['slots' => $slots, 'assign' => array_values($assign), 'spins' => $spins];
    }
    $slots = bv_shuffle(bv_slots($prizes, $blankCount));
    $n = count($slots);
    if ($playerCount === 1 && $n >= 1) {
        // 혼자 하기 — 자리 가운데 하나를 뽑는다. 사다리는 자리 수만큼 세로줄을 놓고 그 가운데 한 줄에 선다
        if ($kind !== 'ladder') return ['slots' => $slots, 'assign' => [random_int(0, $n - 1)]];
        $rows  = max(10, min(26, $n + 8));
        $rungs = bv_ladder_rungs($n, $rows);
        $col   = $cols === null ? random_int(0, $n - 1) : (int)$cols[0];
        return ['slots' => $slots, 'assign' => [bv_ladder_trace($rungs, $rows, $col)], 'rungs' => $rungs, 'rows' => $rows, 'cols' => [$col]];
    }
    if ($kind === 'wheel' && $n >= 1) {
        // 돌림판 — 칸 수가 참가자 수와 달라도 된다.
        //   뽑힌 칸을 빼고 돌리기: 사람마다 서로 다른 칸(남는 칸은 끝까지 안 뽑힌다)
        //   그대로 두고 돌리기: 돌릴 때마다 모든 칸 가운데 하나 — 같은 칸이 여러 번 나올 수 있다
        if (!isset($opts['remove']) || !empty($opts['remove'])) {
            if ($n < $playerCount) throw new BvError('칸이 참가자 수보다 적습니다');
            return ['slots' => $slots, 'assign' => array_slice(bv_shuffle(range(0, $n - 1)), 0, $playerCount)];
        }
        $assign = [];
        for ($i = 0; $i < $playerCount; $i++) $assign[] = random_int(0, $n - 1);
        return ['slots' => $slots, 'assign' => $assign];
    }
    if ($n !== $playerCount) throw new BvError('상품·꽝 갯수가 참가자 수와 맞지 않습니다');

    if ($kind === 'ladder') {
        $rows  = max(10, min(26, $playerCount + 8));
        $rungs = bv_ladder_rungs($playerCount, $rows);
        $assign = [];
        for ($i = 0; $i < $playerCount; $i++) $assign[] = bv_ladder_trace($rungs, $rows, $cols === null ? $i : $cols[$i]);
        $out = ['slots' => $slots, 'assign' => $assign, 'rungs' => $rungs, 'rows' => $rows];
        // 번호 고르기 — cols[참가자 순번] = 그 사람이 선 세로줄. 없으면 참가자 순서대로 선 것이다
        if ($cols !== null) $out['cols'] = $cols;
        return $out;
    }
    return ['slots' => $slots, 'assign' => bv_shuffle(range(0, $playerCount - 1))];
}

/* ================= 번호 고르기 (사다리) ================= */

/** 사다리의 세로줄 수 — 참가자 수와 같다. 혼자 하기에서만 자리(상품+꽝) 수다. */
function bv_ladder_cols(array $row, $playerCount) {
    if ($playerCount !== 1) return $playerCount;
    $n = (int)$row['blank_count'];
    foreach (json_decode((string)$row['prizes'], true) ?: [] as $p) $n += (int)$p['qty'];
    return max(1, $n);
}

/** DB 의 picks(JSON) → [참가자 순번 => 세로줄]. 범위를 벗어났거나 겹친 것은 버린다. */
function bv_picks(array $row, $playerCount) {
    $colCount = bv_ladder_cols($row, $playerCount);
    $raw = json_decode((string)($row['picks'] ?? ''), true);
    $out = [];
    $used = [];
    foreach (is_array($raw) ? $raw : [] as $seq => $col) {
        $seq = (int)$seq; $col = (int)$col;
        if ($seq < 0 || $seq >= $playerCount || $col < 0 || $col >= $colCount || isset($used[$col])) continue;
        $out[$seq] = $col;
        $used[$col] = true;
    }
    return $out;
}

/** 고른 번호는 그대로 두고, 안 고른 사람에게 남은 번호를 무작위로 준다 → cols[참가자 순번] */
function bv_fill_cols(array $picks, $playerCount) {
    $free = bv_shuffle(array_values(array_diff(range(0, $playerCount - 1), array_values($picks))));
    $cols = [];
    for ($i = 0; $i < $playerCount; $i++) $cols[] = isset($picks[$i]) ? $picks[$i] : array_shift($free);
    return $cols;
}

/**
 * 번호를 고르거나($col >= 0) 내려놓는다($col < 0).
 * 참가자는 자기 번호만, 만든 사람·포털 관리자는 누구 것이든(포털에 없는 사람·자리에 없는 사람 몫) 고른다.
 * $seq 가 null 이면 '나' — 참가자 명단에서 내 이메일을 찾는다.
 */
function bv_pick_number(PDO $pdo, array $me, $id, $seq, $col) {
    $pdo->beginTransaction();
    try {
        $row = bv_find_game($pdo, $id, true);
        if ($row['status'] !== 'ready') throw new BvError('이미 추첨이 끝난 판입니다');
        if ($row['kind'] !== 'ladder' || !(int)$row['pick_number']) throw new BvError('번호를 고르는 판이 아닙니다');
        $players = json_decode((string)$row['players'], true) ?: [];
        $n = count($players);
        $mine = null;
        foreach ($players as $i => $p) if ($p['email'] !== '' && $p['email'] === $me['email']) $mine = $i;
        $seq = $seq === null ? $mine : (int)$seq;
        if ($seq === null) throw new BvError('이 판의 참가자가 아닙니다', 403);
        if ($seq < 0 || $seq >= $n) throw new BvError('없는 참가자입니다');
        if ($seq !== $mine && !bv_can_manage($row, $me)) throw new BvError('자기 번호만 고를 수 있습니다', 403);

        $picks = bv_picks($row, $n);
        $col = (int)$col;
        if ($col < 0) {
            unset($picks[$seq]);
        } else {
            if ($col >= bv_ladder_cols($row, $n)) throw new BvError('없는 번호입니다');
            $owner = array_search($col, $picks, true);
            if ($owner !== false && $owner !== $seq) {
                throw new BvError(($col + 1) . '번은 ' . $players[$owner]['name'] . ' 님이 먼저 골랐습니다');
            }
            $picks[$seq] = $col;
        }
        $pdo->prepare("UPDATE bv_game SET picks=?, updated_at=? WHERE id=?")
            ->execute([$picks ? json_encode($picks) : null, bv_now(), $row['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/* ================= 저장·조회 ================= */

function bv_can_manage(array $row, array $me) {
    return $me['admin'] || ($row['created_by'] !== '' && $row['created_by'] === $me['email']);
}

function bv_find_game(PDO $pdo, $id, $lock = false) {
    $st = $pdo->prepare("SELECT * FROM bv_game WHERE id = ?" . ($lock ? bv_for_update($pdo) : ''));
    $st->execute([(string)$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new BvError('없는 판입니다. 지워졌을 수 있습니다', 404);
    return $row;
}

/** 새로 만들거나(대기 중인 판을) 고친다. 판 id 를 돌려준다. */
/** 주최자와 한판 — 주최자는 손을 내는 쪽이라 참가자로 같이 뛸 수 없다(자기 손을 알고 낸다) */
function bv_check_host_mode(array $g, $creatorEmail) {
    if ($g['kind'] !== 'rps' || $g['opts']['mode'] !== 'host') return;
    foreach ($g['players'] as $p) {
        if ($p['email'] !== '' && $p['email'] === $creatorEmail) {
            throw new BvError("'주최자와 한판'에서는 주최자({$p['name']})가 참가자에 들어갈 수 없습니다. 참가자에서 빼 주세요");
        }
    }
}

function bv_save_game(PDO $pdo, array $me, array $in, array $members) {
    $g   = bv_clean_game($in, $members);
    $id  = (string)($in['id'] ?? '');
    $now = bv_now();
    $vals = [
        $g['title'], $g['kind'], $g['purpose'], $g['memo'], $g['budget'], $g['cap'], $g['blank_count'], $g['hide_prize'], $g['pick_number'], $g['price_only'], json_encode($g['opts']),
        json_encode($g['players'], JSON_UNESCAPED_UNICODE), json_encode($g['prizes'], JSON_UNESCAPED_UNICODE), $now,
    ];

    if ($id === '') {
        bv_check_host_mode($g, $me['email']);
        $id = 'g' . bin2hex(random_bytes(6));
        $pdo->prepare("INSERT INTO bv_game (title, kind, purpose, memo, budget, cap, blank_count, hide_prize, pick_number, price_only, opts, players, prizes,
                                            updated_at, id, status, created_by, created_by_name, created_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'ready',?,?,?)")
            ->execute(array_merge($vals, [$id, $me['email'], $me['name'], $now]));
        return $id;
    }

    $pdo->beginTransaction();
    try {
        $row = bv_find_game($pdo, $id, true);
        if (!bv_can_manage($row, $me)) throw new BvError('만든 사람만 고칠 수 있습니다', 403);
        if ($row['status'] === 'live') throw new BvError('진행 중인 판은 고칠 수 없습니다');
        if ($row['status'] !== 'ready') throw new BvError('추첨이 끝난 판은 고칠 수 없습니다');
        bv_check_host_mode($g, $row['created_by']);
        $pdo->prepare("UPDATE bv_game SET title=?, kind=?, purpose=?, memo=?, budget=?, cap=?, blank_count=?, hide_prize=?, pick_number=?, price_only=?, opts=?,
                                          players=?, prizes=?, updated_at=? WHERE id=?")
            ->execute(array_merge($vals, [$id]));
        // 참가자가 바뀌면 순번이 달라져 고른 번호가 엉뚱한 사람에게 붙는다 — 처음부터 다시 고른다
        if (!$g['pick_number'] || json_decode((string)$row['players'], true) != $g['players']) {
            $pdo->prepare("UPDATE bv_game SET picks=NULL WHERE id=?")->execute([$id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $id;
}

/** 추첨. 한 판에 한 번뿐이다 — 두 사람이 동시에 눌러도 먼저 온 쪽만 뽑는다. */
function bv_run_game(PDO $pdo, array $me, $id) {
    $pdo->beginTransaction();
    try {
        $row = bv_find_game($pdo, $id, true);
        if (!bv_can_manage($row, $me)) throw new BvError('만든 사람만 추첨할 수 있습니다', 403);
        if ($row['status'] !== 'ready') throw new BvError('이미 추첨이 끝난 판입니다');
        if (bv_is_live_kind($row['kind'])) throw new BvError('실시간 놀이는 [게임 시작]으로 시작합니다');

        $players = json_decode((string)$row['players'], true) ?: [];
        $prizes  = json_decode((string)$row['prizes'], true) ?: [];
        $cols    = null;
        if ($row['kind'] === 'ladder' && (int)$row['pick_number']) {
            $picks = bv_picks($row, count($players));
            // 혼자 하기 — 고른 번호가 있으면 그 줄, 없으면 추첨이 아무 줄이나 준다
            $cols  = count($players) === 1 ? (isset($picks[0]) ? [$picks[0]] : null) : bv_fill_cols($picks, count($players));
        }
        $result  = bv_build_result($row['kind'], count($players), $prizes, (int)$row['blank_count'], $cols, bv_clean_opts($row['kind'], json_decode((string)$row['opts'], true)));
        bv_store_result($pdo, $row, $players, $result, $me['name'], 'ready');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return bv_find_game($pdo, $id);
}

/**
 * 결과를 저장하고 판을 끝낸다(트랜잭션 안에서 부른다). 추첨 놀이는 ready → done, 실시간 놀이는 live → done.
 * $from 을 조건에 한 번 더 건다 — 잠금이 없는 드라이버에서도 두 번 끝나지 않게.
 */
function bv_store_result(PDO $pdo, array $row, array $players, array $result, $runBy, $from) {
    $now = bv_now();
    $ins = $pdo->prepare("INSERT INTO bv_result (game_id, seq, player_name, player_email, label, amount, is_blank, purpose, paid, paid_at, run_at)
                          VALUES (?,?,?,?,?,?,?,?,0,'',?)");
    $total = 0;
    foreach ($players as $i => $p) {
        $slot = $result['slots'][$result['assign'][$i]];
        $ins->execute([$row['id'], $i, $p['name'], $p['email'], $slot['label'], $slot['amount'], $slot['blank'], $row['purpose'], $now]);
        $total += $slot['amount'];
    }
    $up = $pdo->prepare("UPDATE bv_game SET status='done', result=?, total_amount=?, run_by_name=?, run_at=?, updated_at=?
                          WHERE id=? AND status=?");
    $up->execute([json_encode($result, JSON_UNESCAPED_UNICODE), $total, (string)$runBy, $now, $now, $row['id'], $from]);
    if ($up->rowCount() !== 1) throw new BvError('이미 끝난 판입니다');
}

function bv_delete_game(PDO $pdo, array $me, $id) {
    $row = bv_find_game($pdo, $id);
    if ($row['status'] === 'done') {
        if (!$me['admin']) throw new BvError('추첨이 끝난 판은 포털 관리자만 지울 수 있습니다', 403);
    } elseif (!bv_can_manage($row, $me)) {
        throw new BvError('만든 사람만 지울 수 있습니다', 403);
    }
    $pdo->prepare("DELETE FROM bv_result WHERE game_id = ?")->execute([$row['id']]);
    $pdo->prepare("DELETE FROM bv_presence WHERE game_id = ?")->execute([$row['id']]);
    $pdo->prepare("DELETE FROM bv_run WHERE game_id = ?")->execute([$row['id']]);
    $pdo->prepare("DELETE FROM bv_toss WHERE game_id = ?")->execute([$row['id']]);
    $pdo->prepare("DELETE FROM bv_game WHERE id = ?")->execute([$row['id']]);
}

/** 지급(받기)·납부(내기) 끝 표시 */
function bv_set_paid(PDO $pdo, array $me, $id, $seq, $paid) {
    $row = bv_find_game($pdo, $id);
    if (!bv_can_manage($row, $me)) throw new BvError('만든 사람만 표시할 수 있습니다', 403);
    if ($row['status'] !== 'done') throw new BvError('아직 추첨하지 않은 판입니다');
    $st = $pdo->prepare("UPDATE bv_result SET paid=?, paid_at=? WHERE game_id=? AND seq=? AND is_blank=0");
    $st->execute([$paid ? 1 : 0, $paid ? bv_now() : '', $row['id'], (int)$seq]);
}

/** DB 행 → 화면에 줄 모양. 할 수 있는 일(can_*)은 서버가 정해 준다. */
function bv_present_game(array $row, array $me, array $results = []) {
    $manage = bv_can_manage($row, $me);
    $done   = $row['status'] === 'done';
    $players = json_decode((string)$row['players'], true) ?: [];
    $pickOn = $row['kind'] === 'ladder' && (int)($row['pick_number'] ?? 0);
    $mySeq  = null;
    foreach ($players as $i => $p) if ($p['email'] !== '' && $p['email'] === $me['email']) $mySeq = $i;
    $picks = [];   // 화면에는 [참가자 순번] = 세로줄 또는 null 로 준다
    if ($pickOn && !$done) {
        $got = bv_picks($row, count($players));
        foreach ($players as $i => $p) $picks[] = $got[$i] ?? null;
    }
    $out = [
        'id'          => $row['id'],
        'title'       => $row['title'],
        'kind'        => $row['kind'],
        'kind_label'  => BV_KINDS[$row['kind']] ?? $row['kind'],
        'purpose'     => $row['purpose'],
        'memo'        => $row['memo'],
        'budget'      => (int)$row['budget'],
        'cap'         => (int)$row['cap'],
        'blank_count' => (int)$row['blank_count'],
        'hide_prize'  => (bool)(int)$row['hide_prize'],
        'pick_number' => (bool)$pickOn,
        'price_only'  => (bool)(int)($row['price_only'] ?? 0),
        'is_live'     => bv_is_live_kind($row['kind']),   // 실시간 놀이 — 화면이 api: live 를 1초마다 묻는다
        'opts'        => bv_clean_opts($row['kind'], json_decode((string)($row['opts'] ?? ''), true)),
        'is_host'     => $row['created_by'] !== '' && $row['created_by'] === $me['email'],
        'picks'       => $picks,
        'my_seq'      => $mySeq,
        'can_pick'    => $pickOn && !$done && ($manage || $mySeq !== null),
        'can_pick_all'=> $pickOn && !$done && $manage,
        'players'     => $players,
        'prizes'      => json_decode((string)$row['prizes'], true) ?: [],
        'status'      => $row['status'],
        'result'      => $done ? json_decode((string)$row['result'], true) : null,
        'total_amount'=> (int)$row['total_amount'],
        'creator'     => $row['created_by_name'],
        'created_at'  => substr((string)$row['created_at'], 0, 16),
        'run_at'      => substr((string)$row['run_at'], 0, 16),
        'run_by'      => $row['run_by_name'],
        'is_mine'     => $row['created_by'] === $me['email'],
        'can_edit'    => $manage && $row['status'] === 'ready',
        'can_run'     => $manage && $row['status'] === 'ready',
        'can_delete'  => $done ? (bool)$me['admin'] : $manage,
        'can_pay'     => $manage && $done,
        'results'     => [],
    ];
    foreach ($results as $r) {
        $out['results'][] = [
            'seq'    => (int)$r['seq'],
            'name'   => $r['player_name'],
            'mine'   => $r['player_email'] !== '' && $r['player_email'] === $me['email'],
            'label'  => $r['label'],
            'amount' => (int)$r['amount'],
            'blank'  => (bool)(int)$r['is_blank'],
            'paid'   => (bool)(int)$r['paid'],
        ];
    }
    return $out;
}

/** 최근 판 목록(결과 포함). 재미로 하는 것이라 모두에게 다 보인다. */
function bv_list_games(PDO $pdo, array $me, $limit = 120) {
    $rows = $pdo->query("SELECT * FROM bv_game ORDER BY created_at DESC, id DESC LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_ASSOC);
    $done = [];
    foreach ($rows as $r) if ($r['status'] === 'done') $done[] = $r['id'];
    $byGame = [];
    if ($done) {
        $st = $pdo->prepare("SELECT * FROM bv_result WHERE game_id IN (" . implode(',', array_fill(0, count($done), '?')) . ") ORDER BY game_id, seq");
        $st->execute($done);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $byGame[$r['game_id']][] = $r;
    }
    $out = [];
    foreach ($rows as $r) $out[] = bv_present_game($r, $me, $byGame[$r['id']] ?? []);
    return $out;
}

function bv_one_game(PDO $pdo, array $me, $id) {
    $row = bv_find_game($pdo, $id);
    $st = $pdo->prepare("SELECT * FROM bv_result WHERE game_id = ? ORDER BY seq");
    $st->execute([$row['id']]);
    return bv_present_game($row, $me, $st->fetchAll(PDO::FETCH_ASSOC));
}

/* ================= 통계 ================= */

/**
 * 그해의 사람별 집계. 구성원은 이메일로, 외부 사람은 이름으로 묶는다.
 * 받은 금액(gift)과 낸 금액(pay)은 뜻이 반대라 따로 센다.
 */
function bv_stats(PDO $pdo, array $me, $year) {
    $years = $pdo->query("SELECT DISTINCT SUBSTR(run_at, 1, 4) AS y FROM bv_result WHERE run_at <> '' ORDER BY y DESC")->fetchAll(PDO::FETCH_COLUMN);
    $year = preg_match('/^\d{4}$/', (string)$year) ? (string)$year : date('Y');
    if (!in_array($year, $years, true)) array_unshift($years, $year);
    rsort($years);

    $st = $pdo->prepare("SELECT player_name, player_email, amount, is_blank, purpose, game_id FROM bv_result WHERE SUBSTR(run_at, 1, 4) = ?");
    $st->execute([$year]);
    $people = [];
    $games = [];
    $sum = ['gift' => 0, 'pay' => 0];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $key = $r['player_email'] !== '' ? $r['player_email'] : 'name:' . $r['player_name'];
        if (!isset($people[$key])) {
            $people[$key] = ['name' => $r['player_name'], 'mine' => $r['player_email'] === $me['email'],
                             'plays' => 0, 'wins' => 0, 'blanks' => 0, 'got' => 0, 'paid' => 0, 'picked' => 0];
        }
        $p = &$people[$key];
        $p['plays']++;
        $games[$r['game_id']] = true;
        $pay = $r['purpose'] === 'pay';
        if ((int)$r['is_blank']) {
            $p['blanks']++;
        } elseif ($pay) {
            $p['picked']++;                       // 내기에서 걸림
            $p['paid'] += (int)$r['amount'];
            $sum['pay'] += (int)$r['amount'];
        } else {
            $p['wins']++;
            $p['got'] += (int)$r['amount'];
            $sum['gift'] += (int)$r['amount'];
        }
        unset($p);
    }
    $rows = array_values($people);
    usort($rows, function ($a, $b) {
        return [$b['got'], $b['wins'], $a['name']] <=> [$a['got'], $a['wins'], $b['name']];
    });
    return ['year' => $year, 'years' => $years, 'games' => count($games), 'gift_total' => $sum['gift'], 'pay_total' => $sum['pay'], 'people' => $rows];
}
