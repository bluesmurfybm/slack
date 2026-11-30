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
            'kind'            => ['VARCHAR(10)',  'ladder', 'ladder(사다리)/wheel(돌림판)/card(카드 뽑기)'],
            'purpose'         => ['VARCHAR(10)',  'gift', 'gift(받기 — 간식·선물)/pay(내기 — 걸린 사람이 낸다)'],
            'memo'            => ['VARCHAR(300)', '',    ''],
            'budget'          => ['INT',          0,     '전체금액(원). 0 이면 따지지 않는다'],
            'cap'             => ['INT',          0,     '1인 상한액(원). 0 이면 따지지 않는다'],
            'blank_count'     => ['INT',          0,     '꽝 갯수'],
            'hide_prize'      => ['INT',          0,     '1 이면 뽑힐 때까지 상품을 가린다'],
            'players'         => ['TEXT',         null,  '[{"name":..,"email":..}] — email 은 포털 구성원일 때만'],
            'prizes'          => ['TEXT',         null,  '[{"label":..,"amount":..,"qty":..}]'],
            'status'          => ['VARCHAR(10)',  'ready', 'ready(대기)/done(추첨 끝). 끝난 판은 고칠 수 없다'],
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
}

function bv_is_sqlite(PDO $pdo) {
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
}

/** BV_SCHEMA 한 항목 → CREATE TABLE (+ SQLite 는 CREATE INDEX) */
function bv_ddl(PDO $pdo, $table, array $def) {
    $sqlite = bv_is_sqlite($pdo);
    $lines = [];
    foreach ($def['cols'] as $name => [$type, $default, $comment]) {
        if ($sqlite) $type = preg_match('/INT/', $type) ? 'INTEGER' : 'TEXT';
        $line = "`$name` $type";
        if ($default === null) $line .= ' NULL';
        elseif ($default === false) $line .= ' NOT NULL';
        else $line .= ' NOT NULL DEFAULT ' . (is_int($default) ? $default : $pdo->quote($default));
        if (!$sqlite && $comment !== '') $line .= ' COMMENT ' . $pdo->quote($comment);
        $lines[] = $line;
    }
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

/** 트랜잭션 안에서 읽은 행을 남이 못 고치게. SQLite 는 쓰기 트랜잭션 자체가 파일을 잠근다. */
function bv_for_update(PDO $pdo) {
    return bv_is_sqlite($pdo) ? '' : ' FOR UPDATE';
}
