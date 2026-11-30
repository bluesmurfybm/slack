<?php
/**
 * BlueVegas 판 — 검증·저장·추첨·통계.
 *
 *  추첨은 서버가 한다(random_int). 화면의 사다리·돌림판·카드는 서버가 이미 정한 결과를
 *  보여 주는 연출일 뿐이라, 브라우저를 만져서 결과를 바꿀 수 없다.
 *
 *  세 놀이 모두 모양은 같다 — 참가자 N 명에 자리 N 개(상품 + 꽝)를 하나씩 맞춘다.
 *   - 사다리: 가로줄을 무작위로 놓고 아래 자리도 섞는다. 누가 무엇을 뽑는지는 사다리를 타면 나온다
 *   - 돌림판·카드: 자리를 섞어 참가자 순서대로 하나씩 준다
 *
 *  이 파일의 함수는 PDO 를 인자로 받는다 — 시험(tests/games_test.php)이 메모리 SQLite 로 돌린다.
 */

const BV_KINDS    = ['ladder' => '사다리', 'wheel' => '돌림판', 'card' => '카드 뽑기'];
const BV_PURPOSES = ['gift' => '받기', 'pay' => '내기'];

const BV_MIN_PLAYERS = 2;
const BV_MAX_PLAYERS = 30;   // 사다리 한 화면에 그릴 수 있는 만큼
const BV_BLANK_LABEL = '꽝';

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
    ];
    if ($g['title'] === '') throw new BvError('판 이름을 적어 주세요');
    if (!isset(BV_KINDS[$g['kind']])) throw new BvError('놀이 종류를 골라 주세요');
    if (!isset(BV_PURPOSES[$g['purpose']])) throw new BvError('받기/내기 구분이 올바르지 않습니다');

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
    if ($n < BV_MIN_PLAYERS) throw new BvError('참가자는 ' . BV_MIN_PLAYERS . '명 이상이어야 합니다');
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
        if ($label === '') $label = number_format($amount) . '원';
        if ($g['cap'] > 0 && $amount > $g['cap']) {
            throw new BvError("'{$label}' 이(가) 1인 상한액 " . number_format($g['cap']) . '원을 넘습니다');
        }
        $prizes[] = ['label' => $label, 'amount' => $amount, 'qty' => $qty];
        $qtySum += $qty;
        $amountSum += $amount * $qty;
        if ($qtySum > BV_MAX_PLAYERS) break;
    }
    if ($qtySum < 1) throw new BvError('상품(또는 걸릴 것)을 하나 이상 넣어 주세요');
    if ($g['budget'] > 0 && $amountSum > $g['budget']) {
        throw new BvError('상품 금액 합 ' . number_format($amountSum) . '원이 전체금액 ' . number_format($g['budget']) . '원을 넘습니다');
    }
    if ($qtySum + $g['blank_count'] !== $n) {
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
function bv_build_result($kind, $playerCount, array $prizes, $blankCount) {
    $slots = bv_shuffle(bv_slots($prizes, $blankCount));
    if (count($slots) !== $playerCount) throw new BvError('상품·꽝 갯수가 참가자 수와 맞지 않습니다');

    if ($kind === 'ladder') {
        $rows  = max(10, min(26, $playerCount + 8));
        $rungs = bv_ladder_rungs($playerCount, $rows);
        $assign = [];
        for ($i = 0; $i < $playerCount; $i++) $assign[] = bv_ladder_trace($rungs, $rows, $i);
        return ['slots' => $slots, 'assign' => $assign, 'rungs' => $rungs, 'rows' => $rows];
    }
    return ['slots' => $slots, 'assign' => bv_shuffle(range(0, $playerCount - 1))];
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
function bv_save_game(PDO $pdo, array $me, array $in, array $members) {
    $g   = bv_clean_game($in, $members);
    $id  = (string)($in['id'] ?? '');
    $now = bv_now();
    $vals = [
        $g['title'], $g['kind'], $g['purpose'], $g['memo'], $g['budget'], $g['cap'], $g['blank_count'], $g['hide_prize'],
        json_encode($g['players'], JSON_UNESCAPED_UNICODE), json_encode($g['prizes'], JSON_UNESCAPED_UNICODE), $now,
    ];

    if ($id === '') {
        $id = 'g' . bin2hex(random_bytes(6));
        $pdo->prepare("INSERT INTO bv_game (title, kind, purpose, memo, budget, cap, blank_count, hide_prize, players, prizes,
                                            updated_at, id, status, created_by, created_by_name, created_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,'ready',?,?,?)")
            ->execute(array_merge($vals, [$id, $me['email'], $me['name'], $now]));
        return $id;
    }

    $pdo->beginTransaction();
    try {
        $row = bv_find_game($pdo, $id, true);
        if (!bv_can_manage($row, $me)) throw new BvError('만든 사람만 고칠 수 있습니다', 403);
        if ($row['status'] !== 'ready') throw new BvError('추첨이 끝난 판은 고칠 수 없습니다');
        $pdo->prepare("UPDATE bv_game SET title=?, kind=?, purpose=?, memo=?, budget=?, cap=?, blank_count=?, hide_prize=?,
                                          players=?, prizes=?, updated_at=? WHERE id=?")
            ->execute(array_merge($vals, [$id]));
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

        $players = json_decode((string)$row['players'], true) ?: [];
        $prizes  = json_decode((string)$row['prizes'], true) ?: [];
        $result  = bv_build_result($row['kind'], count($players), $prizes, (int)$row['blank_count']);
        $now     = bv_now();

        $ins = $pdo->prepare("INSERT INTO bv_result (game_id, seq, player_name, player_email, label, amount, is_blank, purpose, paid, paid_at, run_at)
                              VALUES (?,?,?,?,?,?,?,?,0,'',?)");
        $total = 0;
        foreach ($players as $i => $p) {
            $slot = $result['slots'][$result['assign'][$i]];
            $ins->execute([$id, $i, $p['name'], $p['email'], $slot['label'], $slot['amount'], $slot['blank'], $row['purpose'], $now]);
            $total += $slot['amount'];
        }
        // status='ready' 를 조건에 한 번 더 건다 — 잠금이 없는 드라이버에서도 두 번 뽑히지 않게
        $up = $pdo->prepare("UPDATE bv_game SET status='done', result=?, total_amount=?, run_by_name=?, run_at=?, updated_at=?
                              WHERE id=? AND status='ready'");
        $up->execute([json_encode($result, JSON_UNESCAPED_UNICODE), $total, $me['name'], $now, $now, $id]);
        if ($up->rowCount() !== 1) throw new BvError('이미 추첨이 끝난 판입니다');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return bv_find_game($pdo, $id);
}

function bv_delete_game(PDO $pdo, array $me, $id) {
    $row = bv_find_game($pdo, $id);
    if ($row['status'] === 'done') {
        if (!$me['admin']) throw new BvError('추첨이 끝난 판은 포털 관리자만 지울 수 있습니다', 403);
    } elseif (!bv_can_manage($row, $me)) {
        throw new BvError('만든 사람만 지울 수 있습니다', 403);
    }
    $pdo->prepare("DELETE FROM bv_result WHERE game_id = ?")->execute([$row['id']]);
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
        'players'     => json_decode((string)$row['players'], true) ?: [],
        'prizes'      => json_decode((string)$row['prizes'], true) ?: [],
        'status'      => $row['status'],
        'result'      => $done ? json_decode((string)$row['result'], true) : null,
        'total_amount'=> (int)$row['total_amount'],
        'creator'     => $row['created_by_name'],
        'created_at'  => substr((string)$row['created_at'], 0, 16),
        'run_at'      => substr((string)$row['run_at'], 0, 16),
        'run_by'      => $row['run_by_name'],
        'is_mine'     => $row['created_by'] === $me['email'],
        'can_edit'    => $manage && !$done,
        'can_run'     => $manage && !$done,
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
