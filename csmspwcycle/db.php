<?php

if (is_file(__DIR__ . '/../core/sqlite_compat.php')) require_once __DIR__ . '/../core/sqlite_compat.php';

/** 회차 종류 */
const PWC_KIND_AUTO = 'auto';       // 주기가 되어 자동으로 만든 회차
const PWC_KIND_MANUAL = 'manual';   // "지금 실행" 으로 만든 실제 변경
const PWC_KIND_CHECK = 'check';     // 사전 점검 — 아무것도 바꾸지 않는다
const PWC_KINDS = [PWC_KIND_AUTO, PWC_KIND_MANUAL, PWC_KIND_CHECK];

const PWC_ENVS = ['dev', 'ops'];
const PWC_ENV_LABEL = ['dev' => '테스트', 'ops' => '운영'];

/** 줄(대학 × 접속정보 × 환경) 상태 */
const PWC_ST_WAIT = 'wait';
const PWC_ST_RUNNING = 'running';
const PWC_ST_OK = 'ok';
const PWC_ST_FAIL = 'fail';
const PWC_ST_EXCLUDED = 'excluded';
const PWC_ST_NA = 'na';
/** 표에 줄이 없는 대학(회차 뒤에 추가됐거나 그 회차의 대상이 아님) — 화면에서만 쓰는 값 */
const PWC_ST_NONE = 'none';

const PWC_INTERVAL_DEFAULT = 3;
const PWC_INTERVAL_MAX = 24;
/** 작업기가 이만큼(초) 조용하면 화면에 "응답 없음" */
const PWC_WORKER_ALIVE_SEC = 300;
/** 진행 중인 채 이만큼(초) 지난 줄은 작업기가 멈춘 것으로 본다 */
const PWC_STALE_SEC = 1800;
const PWC_CLAIM_MAX = 8;

/** 운영 서버에서 바꿀 아이디 */
const PWC_OPS_ID_FROM = 'admin';
const PWC_OPS_ID_TO = 'csmsathena';
/** EnvHub 아이디 칸이 비었을 때 한 번씩 시도할 아이디 */
const PWC_BLANK_IDS = [
    'dev' => ['csmsdev', 'admin', 'csmsathena'],
    'ops' => ['admin', 'csmsathena'],
];

/** 실패 사유 코드 → 화면 문구. 작업기(worker/worker.py)가 같은 코드를 보낸다 */
const PWC_REASONS = [
    'unreachable'   => '접속 불가',
    'login_form'    => '로그인 화면 없음',
    'redirected'    => '다른 주소로 넘어감',
    'login_failed'  => '로그인 안 됨',
    'extra_confirm' => '관리자 추가 확인 화면',
    'no_password'   => 'EnvHub 비밀번호 없음',
    'multi_account' => 'EnvHub 계정 칸이 여러 줄',
    'pw_form'       => '비밀번호 변경 화면 없음',
    'pw_rejected'   => '비밀번호 변경 거부',
    'pw_unverified' => '변경 뒤 로그인 확인 실패',
    'id_form'       => '아이디 수정 화면 없음',
    'id_exists'     => 'csmsathena 계정이 이미 있음',
    'id_rejected'   => '아이디 변경 거부',
    'save_failed'   => 'EnvHub 저장 실패',
    'worker_lost'   => '작업기 중단',
    'canceled'      => '취소됨',
    'error'         => '오류',
];

/**
 * @param array $over
 * @return array
 */
function pwc_config($over = []) {
    return $over + [
        'db' => [],
        'portal_url' => '..',
        // 시험에서 시각을 고정할 때만 넣는다('Y-m-d H:i:s')
        'now' => null,
    ];
}

/**
 * @return array
 */
function pwc_config_from_portal() {
    $portal = require __DIR__ . '/../config.php';
    return pwc_config(['db' => $portal['db']]);
}

/**
 * @param array $config
 * @return PDO
 */
function pwc_connect($config) {
    $db = $config['db'];
    $dsn = "mysql:host={$db['host']};port={$db['port']};charset={$db['charset']}";
    $connect = function_exists('db_connect') ? 'db_connect' : fn($dsn, $u, $p, $o) => new PDO($dsn, $u, $p, $o);
    $pdo = $connect($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ], $db['name']);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$db['name']}`
                CHARACTER SET {$db['charset']} COLLATE {$db['charset']}_unicode_ci");
    $pdo->exec("USE `{$db['name']}`");

    return $pdo;
}

/**
 * @param PDO $pdo
 */
function pwc_migrate($pdo) {
    foreach (pwc_schema() as $sql) {
        $pdo->exec($sql);
    }
    // 표가 먼저 만들어진 곳에는 나중에 생긴 열을 더한다
    $have = $pdo->query("SHOW COLUMNS FROM `csmspwcycle_runs`")->fetchAll(PDO::FETCH_COLUMN);
    $added = [
        'archived_at' => "VARCHAR(19) NOT NULL DEFAULT '' COMMENT '보관한 시각. 비어 있으면 탭에 보인다'",
        'archived_by' => "VARCHAR(60) NOT NULL DEFAULT ''",
    ];
    foreach ($added as $name => $type) {
        if (in_array($name, $have, true)) continue;
        // 화면이 동시에 여러 요청을 보내면 다른 요청이 먼저 더했을 수 있다 — "이미 있음"은 넘어간다
        try {
            $pdo->exec("ALTER TABLE `csmspwcycle_runs` ADD COLUMN `{$name}` {$type}");
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S21') throw $e;
        }
    }
}

/**
 * @return string[]
 */
function pwc_schema() {
    return [
        "CREATE TABLE IF NOT EXISTS `csmspwcycle_settings` (
            `k` VARCHAR(60) NOT NULL,
            `v` TEXT NOT NULL COMMENT 'JSON',
            `updated_by` VARCHAR(60) NOT NULL DEFAULT '',
            `updated_at` VARCHAR(19) NOT NULL DEFAULT '',
            PRIMARY KEY (`k`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='비밀번호 정기 변경 설정(자동 여부·주기·다음 실행 시각·작업기 마지막 접속)'",
        "CREATE TABLE IF NOT EXISTS `csmspwcycle_exclude` (
            `school_id` INT UNSIGNED NOT NULL COMMENT 'schools.id',
            `reason` VARCHAR(500) NOT NULL DEFAULT '',
            `created_by` VARCHAR(60) NOT NULL DEFAULT '',
            `created_at` VARCHAR(19) NOT NULL DEFAULT '',
            PRIMARY KEY (`school_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='비밀번호를 바꾸지 않는 대학'",
        "CREATE TABLE IF NOT EXISTS `csmspwcycle_runs` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `kind` VARCHAR(10) NOT NULL COMMENT 'auto|manual|check',
            `env` VARCHAR(4) NOT NULL DEFAULT 'both' COMMENT 'dev|ops|both',
            `title` VARCHAR(100) NOT NULL DEFAULT '',
            `created_by` VARCHAR(60) NOT NULL DEFAULT '',
            `created_at` VARCHAR(19) NOT NULL DEFAULT '',
            `finished_at` VARCHAR(19) NOT NULL DEFAULT '' COMMENT '모든 줄이 끝난 시각. 다시 시도하면 비운다',
            `archived_at` VARCHAR(19) NOT NULL DEFAULT '' COMMENT '보관한 시각. 비어 있으면 탭에 보인다',
            `archived_by` VARCHAR(60) NOT NULL DEFAULT '',
            PRIMARY KEY (`id`),
            KEY `ix_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='비밀번호 변경 회차'",
        "CREATE TABLE IF NOT EXISTS `csmspwcycle_items` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `run_id` INT UNSIGNED NOT NULL,
            `school_id` INT UNSIGNED NOT NULL COMMENT 'schools.id',
            `access_id` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'school_access.id. 접속 정보가 없으면 0',
            `env` VARCHAR(4) NOT NULL COMMENT 'dev=테스트, ops=운영',
            `school_name` VARCHAR(200) NOT NULL DEFAULT '' COMMENT '회차 시점 대학명',
            `ver` VARCHAR(20) NOT NULL DEFAULT '' COMMENT '회차 시점 버전',
            `status` VARCHAR(10) NOT NULL DEFAULT 'wait' COMMENT 'wait|running|ok|fail|excluded|na',
            `reason_code` VARCHAR(30) NOT NULL DEFAULT '',
            `reason` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '실패 사유·비고',
            `id_before` VARCHAR(100) NOT NULL DEFAULT '' COMMENT '로그인된 아이디',
            `id_after` VARCHAR(100) NOT NULL DEFAULT '' COMMENT '바꾼 뒤 아이디(바꿨을 때만)',
            `pw_done` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '새 비밀번호가 사이트·school_access 에 반영됨',
            `pending_pw` TEXT NULL COMMENT '사이트에 넣으려는 새 비밀번호(암호문). school_access 저장이 끝나면 비운다',
            `attempt` INT UNSIGNED NOT NULL DEFAULT 0,
            `claimed_at` VARCHAR(19) NOT NULL DEFAULT '',
            `finished_at` VARCHAR(19) NOT NULL DEFAULT '',
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_run_target` (`run_id`, `school_id`, `access_id`, `env`),
            KEY `ix_status` (`status`, `run_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='회차의 대학별 결과. 줄이 없는 대학은 그 회차의 대상이 아니다'",
    ];
}

/**
 * @param array $ctx
 * @return string 'Y-m-d H:i:s'
 */
function pwc_now($ctx) {
    return $ctx['config']['now'] ?? date('Y-m-d H:i:s');
}
