<?php

if (is_file(__DIR__ . '/../core/sqlite_compat.php')) require_once __DIR__ . '/../core/sqlite_compat.php';

const SCHOOLTODO_STATUS_TODO = '미조치';
const SCHOOLTODO_STATUS_DOING = '진행중';
const SCHOOLTODO_STATUS_DEV = '개발반영';
const SCHOOLTODO_STATUS_OPS = '운영반영';
const SCHOOLTODO_STATUS_EXCLUDED = '해당없음';
const SCHOOLTODO_STATUSES = [
    SCHOOLTODO_STATUS_TODO,
    SCHOOLTODO_STATUS_DOING,
    SCHOOLTODO_STATUS_DEV,
    SCHOOLTODO_STATUS_OPS,
    SCHOOLTODO_STATUS_EXCLUDED,
];
/** 시트마다 늘 있는 가운데 단계 */
const SCHOOLTODO_STAGES_DEFAULT = [SCHOOLTODO_STATUS_DOING, SCHOOLTODO_STATUS_DEV, SCHOOLTODO_STATUS_OPS];
const SCHOOLTODO_HISTORY_MAX = 10;
const SCHOOLTODO_VISIBILITIES = ['all', 'members'];
const SCHOOLTODO_SORTS = ['name', 'ver', 'vpn', 'status', 'note', 'updated_at'];
/** 외부 API(/sheets/{id}/versions)용 영문 상태 코드. 화면용 API 는 한글 상태를 그대로 쓴다. */
const SCHOOLTODO_STATUS_CODES = [
    SCHOOLTODO_STATUS_TODO => 'todo',
    SCHOOLTODO_STATUS_DOING => 'in_progress',
    SCHOOLTODO_STATUS_DEV => 'dev_applied',
    SCHOOLTODO_STATUS_OPS => 'prod_applied',
    SCHOOLTODO_STATUS_EXCLUDED => 'not_applicable',
];

/**
 * @param array $over
 * @return array
 */
function schooltodo_config($over = []) {
    return $over + [
        'db' => [],
        'portal_url' => '..',
        'workers' => [],
        'key' => '',
        'api_url' => 'https://iworks.bizblue.co.kr/schooltodo/api.php',
        'python' => __DIR__ . '/workers/venv/bin/python',
    ];
}

/**
 * @return array
 */
function schooltodo_config_from_portal() {
    $portal = require __DIR__ . '/../config.php';
    return schooltodo_config([
        'db' => $portal['db'],
        'workers' => schooltodo_workers_load(__DIR__ . '/workers/workers.json'),
        'key' => $portal['key'],
    ] + array_filter(['python' => $portal['schooltodo_python'] ?? '', 'api_url' => $portal['schooltodo_api_url'] ?? '']));
}

/**
 * @param array $config
 * @return PDO
 */
function schooltodo_connect($config) {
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
function schooltodo_migrate($pdo) {
    foreach (schooltodo_schema() as $sql) {
        $pdo->exec($sql);
    }
    // 나중에 붙은 열 — 이미 있으면 42S21(중복 열) 로 넘어간다
    $added = [
        "`archived_at` VARCHAR(19) NOT NULL DEFAULT '' COMMENT '보관한 시각. 비어 있으면 탭에 보인다' AFTER `created_at`",
        "`stages` VARCHAR(2000) NOT NULL DEFAULT '' COMMENT '미조치·해당없음 사이 단계(JSON). 비어 있으면 기본 단계' AFTER `description`",
        "`visibility` VARCHAR(10) NOT NULL DEFAULT 'all' COMMENT '공개 범위' AFTER `stages`",
        "`created_uid` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '만든 사람 portal_users.id. 0 이면 모름' AFTER `created_by`",
    ];
    foreach ($added as $column) {
        try {
            $pdo->exec("ALTER TABLE `schooltodo_sheets` ADD COLUMN {$column}");
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S21') throw $e;
        }
    }
    // 인덱스는 중복 오류코드가 42S21 이 아니라 정보스키마로 있는지 보고 건다 (access/db.php 와 같은 요령)
    if (!schooltodo_has_index($pdo, 'schooltodo_sheets', 'ix_archived')) {
        $pdo->exec("ALTER TABLE `schooltodo_sheets` ADD INDEX `ix_archived` (`archived_at`)");
    }
}

/**
 * @param PDO $pdo
 * @param string $table
 * @param string $index
 * @return bool
 */
function schooltodo_has_index($pdo, $table, $index) {
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.statistics
                         WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?");
    $st->execute([$table, $index]);
    return (int)$st->fetchColumn() > 0;
}

/**
 * @return string[]
 */
function schooltodo_schema() {
    return [
        "CREATE TABLE IF NOT EXISTS `schooltodo_sheets` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `title` VARCHAR(200) NOT NULL COMMENT '할일 이름',
            `description` VARCHAR(2000) NOT NULL DEFAULT '',
            `stages` VARCHAR(2000) NOT NULL DEFAULT '' COMMENT '미조치·해당없음 사이 단계(JSON). 비어 있으면 기본 단계',
            `visibility` VARCHAR(10) NOT NULL DEFAULT 'all' COMMENT '공개 범위',
            `created_by` VARCHAR(60) NOT NULL DEFAULT '',
            `created_uid` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '만든 사람 portal_users.id. 0 이면 모름',
            `created_at` VARCHAR(19) NOT NULL DEFAULT '',
            `archived_at` VARCHAR(19) NOT NULL DEFAULT '' COMMENT '보관한 시각. 비어 있으면 탭에 보인다',
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_title` (`title`(191)),
            KEY `ix_archived` (`archived_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='대학 일괄 할일 시트'",
        "CREATE TABLE IF NOT EXISTS `schooltodo_cells` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `sheet_id` INT UNSIGNED NOT NULL,
            `school_id` INT UNSIGNED NOT NULL COMMENT 'schools.id',
            `status` VARCHAR(20) NOT NULL DEFAULT '미조치' COMMENT '미조치|진행중|개발반영|운영반영|해당없음',
            `note` VARCHAR(2000) NOT NULL DEFAULT '',
            `updated_by` VARCHAR(60) NOT NULL DEFAULT '',
            `updated_at` VARCHAR(19) NOT NULL DEFAULT '',
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_sheet_school` (`sheet_id`, `school_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='시트의 대학별 상태. 행이 없으면 미조치'",
        "CREATE TABLE IF NOT EXISTS `schooltodo_cell_history` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `sheet_id` INT UNSIGNED NOT NULL,
            `school_id` INT UNSIGNED NOT NULL COMMENT 'schools.id',
            `status` VARCHAR(20) NOT NULL DEFAULT '',
            `note` VARCHAR(2000) NOT NULL DEFAULT '',
            `updated_by` VARCHAR(60) NOT NULL DEFAULT '',
            `updated_at` VARCHAR(19) NOT NULL DEFAULT '',
            PRIMARY KEY (`id`),
            KEY `ix_sheet_school` (`sheet_id`, `school_id`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='셀이 바뀌기 전 값. 셀마다 최근 SCHOOLTODO_HISTORY_MAX 건'",
        "CREATE TABLE IF NOT EXISTS `schooltodo_sheet_viewers` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `sheet_id` INT UNSIGNED NOT NULL,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `added_by` VARCHAR(60) NOT NULL DEFAULT '',
            `added_at` VARCHAR(19) NOT NULL DEFAULT '',
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_sheet_user` (`sheet_id`, `user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='시트를 볼 수 있는 사람 명단'",
        "CREATE TABLE IF NOT EXISTS `schooltodo_favorites` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `sheet_id` INT UNSIGNED NOT NULL,
            `created_at` VARCHAR(19) NOT NULL DEFAULT '',
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_user_sheet` (`user_id`, `sheet_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='사람별 즐겨찾기 시트'",
        "CREATE TABLE IF NOT EXISTS `schooltodo_worker_jobs` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `worker` VARCHAR(60) NOT NULL,
            `sheet_id` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 이면 주기 실행',
            `school_id` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'schools.id',
            `old_status` VARCHAR(20) NOT NULL DEFAULT '',
            `old_note` VARCHAR(2000) NOT NULL DEFAULT '',
            `status` VARCHAR(20) NOT NULL DEFAULT '',
            `note` VARCHAR(2000) NOT NULL DEFAULT '',
            `changed_by` VARCHAR(60) NOT NULL DEFAULT '',
            `created_at` VARCHAR(19) NOT NULL DEFAULT '',
            `state` VARCHAR(10) NOT NULL DEFAULT 'pending' COMMENT 'pending|done|failed',
            `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `error` VARCHAR(2000) NOT NULL DEFAULT '',
            `ran_at` VARCHAR(19) NOT NULL DEFAULT '',
            PRIMARY KEY (`id`),
            KEY `ix_state` (`state`, `id`),
            KEY `ix_worker` (`worker`, `sheet_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='워커가 처리할 일감'",
    ];
}
