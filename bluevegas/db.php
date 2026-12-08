<?php
/**
 * BlueVegas 모듈 DB.
 *
 *  포털과 같은 DB 에 bv_* 테이블로 들어간다(portal_db()). 운영은 MySQL, 로컬 시험은 SQLite 다
 *  (core/sqlite_compat.php). blueledger 와 같은 방식 — 표는 아래 BV_SCHEMA 한 곳에 적고
 *  DDL 은 드라이버에 맞춰 만든다. 화면을 처음 열 때 표가 생기므로 따로 돌릴 SQL 이 없다.
 *
 *  판 한 건의 참가자·상품·추첨 결과는 JSON 으로 든다(판마다 모양이 다르고 따로 검색하지 않는다).
 *  통계(누가 몇 번 당첨됐나)는 사람 단위로 세어야 해서 결과만 bv_result 에 한 사람 한 줄로 푼다.
 */

require_once __DIR__ . '/../core/db.php';   // portal_db()

// 컬럼은 [MySQL 타입, 기본값(null 이면 NULL 허용, false 면 기본값 없는 NOT NULL), 설명]
const BV_SCHEMA = [
    'bv_game' => [
        'comment' => 'BlueVegas 판 — 사다리·돌림판·카드 뽑기 한 번',
        'pk' => ['id'],
        'cols' => [
            'id'              => ['VARCHAR(20)',  false, 'g+난수'],
            'title'           => ['VARCHAR(80)',  '',    '판 이름'],
            'kind'            => ['VARCHAR(10)',  'ladder', 'ladder/wheel/card/race/plinko/slot/balloon — lib/games.php 의 BV_KINDS'],
            'purpose'         => ['VARCHAR(10)',  'gift', 'gift(받기 — 간식·선물)/pay(내기 — 걸린 사람이 낸다)'],
            'memo'            => ['VARCHAR(300)', '',    ''],
            'budget'          => ['INT',          0,     '전체금액(원). 0 이면 따지지 않는다'],
            'cap'             => ['INT',          0,     '1인 상한액(원). 0 이면 따지지 않는다'],
            'blank_count'     => ['INT',          0,     '꽝 갯수'],
            'hide_prize'      => ['INT',          0,     '1 이면 뽑힐 때까지 상품을 가린다'],
            'price_only'      => ['INT',          0,     '1 이면 상품 이름 대신 가격만 보여 준다(이름은 지우지 않고 남겨 둔다)'],
            'pick_number'     => ['INT',          0,     '1 이면 사다리 위쪽을 이름 대신 번호로 두고 각자 번호를 고른다'],
            'picks'           => ['TEXT',         null,  '{"참가자 순번":세로줄 번호} — 번호 고르기에서 고른 것. 추첨 전까지만 쓴다'],
            'players'         => ['TEXT',         null,  '[{"name":..,"email":..}] — email 은 포털 구성원일 때만'],
            'prizes'          => ['TEXT',         null,  '[{"label":..,"amount":..,"qty":..}]'],
            'status'          => ['VARCHAR(10)',  'ready', 'ready(대기)/live(실시간 놀이 진행 중)/done(끝). 대기일 때만 고칠 수 있다'],
            'opts'            => ['TEXT',         null,  '놀이별 옵션(JSON) — 가위바위보 방식·몇 판 승부·조 인원·내는 시간 등'],
            'live'            => ['MEDIUMTEXT',   null,  '실시간 놀이(가위바위보·OX)의 진행 상태(JSON) — lib/live.php'],
            'result'          => ['MEDIUMTEXT',   null,  '{"slots":[..],"assign":[..],"rungs":[..],"rows":n} — 서버가 뽑은 결과'],
            'total_amount'    => ['INT',          0,     '뽑힌 금액 합'],
            'created_by'      => ['VARCHAR(190)', '',    '만든 사람 이메일'],
            'created_by_name' => ['VARCHAR(60)',  '',    ''],
            'created_at'      => ['VARCHAR(19)',  '',    ''],
            'updated_at'      => ['VARCHAR(19)',  '',    ''],
            'run_by_name'     => ['VARCHAR(60)',  '',    '추첨을 누른 사람'],
            'run_at'          => ['VARCHAR(19)',  '',    '추첨한 시각'],
        ],
        'keys' => ['ix_bv_game_list' => ['created_at'], 'ix_bv_game_owner' => ['created_by']],
    ],
    'bv_result' => [
        'comment' => 'BlueVegas 추첨 결과 — 참가자 한 사람에 한 줄',
        'pk' => ['game_id', 'seq'],
        'cols' => [
            'game_id'      => ['VARCHAR(20)',  false, ''],
            'seq'          => ['INT',          false, '참가자 순번(0부터)'],
            'player_name'  => ['VARCHAR(60)',  '',    ''],
            'player_email' => ['VARCHAR(190)', '',    '포털 구성원이면 이메일, 아니면 빈칸'],
            'label'        => ['VARCHAR(60)',  '',    '뽑은 것'],
            'amount'       => ['INT',          0,     ''],
            'is_blank'     => ['INT',          0,     '1 이면 꽝'],
            'purpose'      => ['VARCHAR(10)',  'gift', '판의 purpose 사본 — 통계를 판과 엮지 않고 세려고'],
            'paid'         => ['INT',          0,     '1 이면 지급(또는 납부) 끝'],
            'paid_at'      => ['VARCHAR(19)',  '',    ''],
            'run_at'       => ['VARCHAR(19)',  '',    ''],
        ],
        'keys' => ['ix_bv_result_email' => ['player_email'], 'ix_bv_result_run' => ['run_at']],
    ],
    // 실시간 놀이에서 누가 지금 화면을 열어 두었는지. 화면이 1초마다 묻는 김에 4초에 한 번 적는다.
    'bv_presence' => [
        'comment' => 'BlueVegas 실시간 놀이 접속 표시',
        'pk' => ['game_id', 'seq'],
        'cols' => [
            'game_id' => ['VARCHAR(20)', false, ''],
            'seq'     => ['INT',         false, '참가자 순번. 주최자는 -1'],
            'seen_at' => ['INT',         0,     '마지막으로 물어 온 시각(유닉스 초)'],
        ],
        'keys' => [],
    ],
    // 장애물 레이스에서 각자 어디까지 갔는지. 달리는 화면이 0.5초마다 적는다 — 판(bv_game)을 잠그지 않으려고 따로 둔다.
    'bv_run' => [
        'comment' => 'BlueVegas 장애물 레이스 진행 — 참가자 한 사람에 한 줄',
        'pk' => ['game_id', 'seq'],
        'cols' => [
            'game_id' => ['VARCHAR(20)', false, ''],
            'seq'     => ['INT',         false, '참가자 순번'],
            'd10'     => ['INT',         0,     '간 거리 × 10 (칸)'],
            'lane'    => ['INT',         1,     '지금 있는 칸(0부터)'],
            't'       => ['INT',         null,  '완주 기록(ms). 아직 못 들어왔으면 NULL'],
            'at_ms'   => ['BIGINT',      0,     '마지막으로 알려 온 시각(유닉스 ms)'],
            's0_ms'   => ['BIGINT',      0,     '처음 알려 온 시각(유닉스 ms) — 새로 고쳐 다시 달려도 시계는 여기서부터'],
        ],
        'keys' => [],
    ],
    // 박 터트리기에서 각자 얼마나 깎았는지. 콩주머니가 떨어질 때마다 적는다 — bv_run 과 같은 까닭으로 판과 따로 둔다.
    'bv_toss' => [
        'comment' => 'BlueVegas 박 터트리기 던진 기록 — 참가자 한 사람에 한 줄',
        'pk' => ['game_id', 'seq'],
        'cols' => [
            'game_id' => ['VARCHAR(20)', false, ''],
            'seq'     => ['INT',         false, '참가자 순번'],
            'dmg'     => ['INT',         0,     '박을 깎은 값의 합'],
            'n'       => ['INT',         0,     '던진 횟수'],
            'hits'    => ['INT',         0,     '맞힌 횟수'],
            'best'    => ['INT',         0,     '한 번에 가장 많이 깎은 값'],
            'last_t'  => ['INT',         0,     '마지막으로 던진 때(시작부터 ms)'],
            'last_a'  => ['INT',         0,     '마지막 던지기의 각도(0.1도)'],
            'last_p'  => ['INT',         0,     '마지막 던지기의 세기(0~100)'],
            'last_d'  => ['INT',         0,     '마지막 던지기로 깎은 값(빗나갔으면 0)'],
            'at_ms'   => ['BIGINT',      0,     '마지막으로 알려 온 시각(유닉스 ms)'],
        ],
        'keys' => [],
    ],
];

// 첫 배포 뒤에 더한 컬럼 [표, 컬럼]. 새로 컬럼을 늘리면 BV_SCHEMA 와 여기 두 곳에 적는다.
const BV_ADDED_COLS = [
    ['bv_game', 'pick_number'],   // 2026-11-30 사다리 번호 고르기
    ['bv_game', 'picks'],
    ['bv_game', 'price_only'],    // 2026-11-30 가격만 표시
    ['bv_game', 'opts'],          // 2026-11-30 실시간 놀이(가위바위보·OX)
    ['bv_game', 'live'],
];

function bv_db() {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = portal_db();
    bv_install($pdo);
    return $pdo;
}

/** 표가 없으면 만든다. 시험에서는 메모리 SQLite 를 넘겨 같은 스키마로 돌린다. */
function bv_install(PDO $pdo) {
    foreach (BV_SCHEMA as $table => $def) {
        foreach (bv_ddl($pdo, $table, $def) as $sql) $pdo->exec($sql);
    }
    // 표를 만든 뒤에 늘어난 컬럼. CREATE TABLE IF NOT EXISTS 는 이미 있는 표를 고치지 않으므로 따로 더한다.
    foreach (BV_ADDED_COLS as [$table, $col]) {
        try {
            $pdo->query("SELECT `$col` FROM `$table` LIMIT 1");
        } catch (PDOException $e) {
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN " . bv_col_line($pdo, $col, BV_SCHEMA[$table]['cols'][$col]));
        }
    }
}

/** 컬럼 한 줄 — `이름` 타입 NULL여부 기본값 (MySQL 은 COMMENT 까지) */
function bv_col_line(PDO $pdo, $name, array $col) {
    [$type, $default, $comment] = $col;
    $sqlite = bv_is_sqlite($pdo);
    if ($sqlite) $type = preg_match('/INT/', $type) ? 'INTEGER' : 'TEXT';
    $line = "`$name` $type";
    if ($default === null) $line .= ' NULL';
    elseif ($default === false) $line .= ' NOT NULL';
    else $line .= ' NOT NULL DEFAULT ' . (is_int($default) ? $default : $pdo->quote($default));
    if (!$sqlite && $comment !== '') $line .= ' COMMENT ' . $pdo->quote($comment);
    return $line;
}

function bv_is_sqlite(PDO $pdo) {
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
}

/** BV_SCHEMA 한 항목 → CREATE TABLE (+ SQLite 는 CREATE INDEX) */
function bv_ddl(PDO $pdo, $table, array $def) {
    $sqlite = bv_is_sqlite($pdo);
    $lines = [];
    foreach ($def['cols'] as $name => $col) $lines[] = bv_col_line($pdo, $name, $col);
    $lines[] = 'PRIMARY KEY (`' . implode('`,`', $def['pk']) . '`)';
    $out = [];
    if ($sqlite) {
        $out[] = "CREATE TABLE IF NOT EXISTS `$table` (\n  " . implode(",\n  ", $lines) . "\n)";
        foreach ($def['keys'] as $k => $cols) {
            $out[] = "CREATE INDEX IF NOT EXISTS `{$k}` ON `$table` (`" . implode('`,`', $cols) . "`)";
        }
    } else {
        foreach ($def['keys'] as $k => $cols) $lines[] = "KEY `$k` (`" . implode('`,`', $cols) . "`)";
        $out[] = "CREATE TABLE IF NOT EXISTS `$table` (\n  " . implode(",\n  ", $lines) . "\n)"
               . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT=' . $pdo->quote($def['comment']);
    }
    return $out;
}

/** 있으면 고치고 없으면 넣는다. $keys 는 기본키 컬럼. (MySQL·SQLite 가 문법이 다르다) */
function bv_upsert(PDO $pdo, $table, array $data, array $keys) {
    $cols  = array_keys($data);
    $names = implode(',', array_map(fn($c) => "`$c`", $cols));
    $qs    = implode(',', array_fill(0, count($cols), '?'));
    $upd   = array_values(array_diff($cols, $keys));
    if (bv_is_sqlite($pdo)) {
        $set = implode(',', array_map(fn($c) => "`$c`=excluded.`$c`", $upd));
        $sql = "INSERT INTO `$table` ($names) VALUES ($qs) ON CONFLICT(`" . implode('`,`', $keys) . "`) DO UPDATE SET $set";
    } else {
        $set = implode(',', array_map(fn($c) => "`$c`=VALUES(`$c`)", $upd));
        $sql = "INSERT INTO `$table` ($names) VALUES ($qs) ON DUPLICATE KEY UPDATE $set";
    }
    $pdo->prepare($sql)->execute(array_values($data));
}

/** 트랜잭션 안에서 읽은 행을 남이 못 고치게. SQLite 는 쓰기 트랜잭션 자체가 파일을 잠근다. */
function bv_for_update(PDO $pdo) {
    return bv_is_sqlite($pdo) ? '' : ' FOR UPDATE';
}
