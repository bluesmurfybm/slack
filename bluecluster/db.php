<?php

require_once __DIR__ . '/../core/db.php';   // add_column_if_missing()

/**
 * @param array $db host, port, charset, user, pass, name
 * @return PDO
 */
function bcl_connect($db)
{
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
 * ClusterAgent DB 연결을 얻는다.
 * @return PDO
 */
function bcl_db()
{
    static $pdo = null;
    if ($pdo) return $pdo;

    $portal = require __DIR__ . '/../config.php';
    $pdo = bcl_connect($portal['db']);
    bcl_migrate($pdo);

    return $pdo;
}

/**
 * @param PDO $pdo
 */
function bcl_migrate($pdo)
{
    foreach (bcl_schema() as $sql) {
        $pdo->exec($sql);
    }
    foreach (bcl_schema_alters() as $sql) {
        add_column_if_missing($pdo, $sql);
    }
    portal_bot_migrate($pdo);
}

/**
 * 테이블을 만든 뒤에 붙인 열.
 * @return string[]
 */
function bcl_schema_alters()
{
    return [
        "ALTER TABLE `bcl_jobs` ADD COLUMN `model` VARCHAR(20) NOT NULL DEFAULT '" . BCL_MODEL_DEFAULT . "' COMMENT '목표 모델' AFTER `instructions`",
        "ALTER TABLE `bcl_jobs` ADD COLUMN `effort` VARCHAR(20) NOT NULL DEFAULT '" . BCL_EFFORT_DEFAULT . "' COMMENT '목표 추론 깊이' AFTER `model`",
        "ALTER TABLE `bcl_jobs` ADD COLUMN `fail_reason` VARCHAR(200) NULL COMMENT '실패·취소 이유' AFTER `summary`",
        "ALTER TABLE `bcl_jobs` ADD COLUMN `leader_user` VARCHAR(190) NULL COMMENT '리더 자리를 차지한 토큰 주인(포털 이메일)' AFTER `leader`",
        "ALTER TABLE `bcl_jobs` ADD COLUMN `peer_key` CHAR(64) NULL COMMENT 'PC 끼리 요청을 서명하는 작업 키(16진수). 옛 작업은 처음 줄 때 채운다' AFTER `fail_reason`",
        "ALTER TABLE `bcl_attempts` ADD COLUMN `model_used` VARCHAR(20) NULL COMMENT '노드가 실제로 쓴 모델' AFTER `closed_by`",
        "ALTER TABLE `bcl_attempts` ADD COLUMN `effort_used` VARCHAR(20) NULL COMMENT '노드가 실제로 쓴 추론 깊이' AFTER `model_used`",
        "ALTER TABLE `bcl_pieces` ADD COLUMN `after_keys` TEXT NULL COMMENT '먼저 끝나야 하는 태스크 이름(JSON 배열). NULL 은 없음' AFTER `piece_desc`",
        "ALTER TABLE `bcl_pieces` ADD COLUMN `model` VARCHAR(20) NULL COMMENT '리더가 고른 모델. NULL 은 고르지 않음' AFTER `after_keys`",
        "ALTER TABLE `bcl_pieces` ADD COLUMN `effort` VARCHAR(20) NULL COMMENT '리더가 고른 추론 깊이. NULL 은 고르지 않음' AFTER `model`",
        "ALTER TABLE `bcl_attempts` ADD COLUMN `ok` TINYINT(1) NULL COMMENT '태스크가 밝힌 성공 여부. NULL 은 밝히지 않음(옛 노드)' AFTER `effort_used`",
    ];
}

/**
 * @return string[]
 */
function bcl_schema()
{
    return [
        "CREATE TABLE IF NOT EXISTS `bcl_jobs` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `job_key` VARCHAR(20) COLLATE utf8mb4_bin NULL COMMENT '작업 번호(job-N). 등록 직후 id 로 채운다',
            `title` VARCHAR(200) NOT NULL COMMENT '작업 제목',
            `submitter` VARCHAR(190) NOT NULL COMMENT '등록한 사람(포털 이메일)',
            `repos` TEXT NOT NULL COMMENT '대상 저장소 목록(JSON)',
            `instructions` MEDIUMTEXT NOT NULL COMMENT '작업 지시문',
            -- 이미 있는 테이블은 이 열을 고치지 않으므로 열 설명은 처음 만들 때 값으로 남는다
            `state` VARCHAR(10) NOT NULL DEFAULT 'open' COMMENT 'open|done|failed',
            `leader` VARCHAR(80) COLLATE utf8mb4_bin NULL COMMENT '리더 노드 node_id',
            `epoch` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '리더가 바뀔 때마다 1 증가',
            `lease_until` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '리더 리스 끝 시각(unix)',
            `summary` MEDIUMTEXT NULL COMMENT '리더가 끝낼 때 남긴 요약',
            `created_at` INT UNSIGNED NOT NULL COMMENT '등록 시각(unix)',
            `finished_at` INT UNSIGNED NULL COMMENT '끝난 시각(unix)',
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_job_key` (`job_key`),
            KEY `ix_state` (`state`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='ClusterAgent 작업'",
        "CREATE TABLE IF NOT EXISTS `bcl_pieces` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `job_id` INT UNSIGNED NOT NULL COMMENT 'bcl_jobs.id',
            `piece_key` VARCHAR(80) COLLATE utf8mb4_bin NOT NULL COMMENT '리더가 정한 태스크 이름',
            `repo` VARCHAR(190) NOT NULL COMMENT '태스크가 다루는 저장소',
            `piece_desc` TEXT NOT NULL COMMENT '태스크 설명',
            `state` VARCHAR(10) NOT NULL DEFAULT 'pending' COMMENT 'pending|running|done|removed',
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_job_piece` (`job_id`, `piece_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='작업을 나눈 태스크'",
        "CREATE TABLE IF NOT EXISTS `bcl_attempts` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `piece_id` INT UNSIGNED NOT NULL COMMENT 'bcl_pieces.id',
            `attempt_no` INT UNSIGNED NOT NULL COMMENT '태스크별 1부터',
            `node_id` VARCHAR(80) COLLATE utf8mb4_bin NOT NULL COMMENT '시도한 노드',
            `account` VARCHAR(80) NOT NULL COMMENT '노드가 쓴 Claude 계정',
            `token_user` VARCHAR(190) NOT NULL DEFAULT '' COMMENT '요청에 쓴 토큰 주인(포털 이메일)',
            `status` VARCHAR(20) NOT NULL DEFAULT 'running' COMMENT 'running|done|stopped_by_owner|lost',
            `started` INT UNSIGNED NOT NULL COMMENT '시작 시각(unix)',
            `ended` INT UNSIGNED NULL COMMENT '끝난 시각(unix)',
            `result_path` VARCHAR(500) NULL COMMENT '결과 파일 경로',
            `patch_path` VARCHAR(500) NULL COMMENT '패치 파일 경로',
            `log_path` VARCHAR(500) NULL COMMENT '로그 파일 경로',
            `redactions` TEXT NULL COMMENT '가린 횟수(JSON, 종류별)',
            `closed_by` VARCHAR(80) COLLATE utf8mb4_bin NULL COMMENT '리더가 닫았을 때 그 노드',
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_piece_attempt` (`piece_id`, `attempt_no`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='태스크 시도 기록'",
        "CREATE TABLE IF NOT EXISTS `bcl_nodes` (
            `node_id` VARCHAR(80) COLLATE utf8mb4_bin NOT NULL COMMENT '노드 이름',
            `account` VARCHAR(80) NOT NULL DEFAULT '' COMMENT 'Claude 계정',
            `token_user` VARCHAR(190) NOT NULL DEFAULT '' COMMENT '요청에 쓴 토큰 주인(포털 이메일)',
            `addr` VARCHAR(190) NOT NULL DEFAULT '' COMMENT '노드 주소',
            `free_cpu` DOUBLE NOT NULL DEFAULT 0 COMMENT '남은 CPU(%)',
            `free_mem` BIGINT NOT NULL DEFAULT 0 COMMENT '남은 메모리(%, 정수로 반올림)',
            `running` INT NOT NULL DEFAULT 0 COMMENT '실행 중인 시도 수',
            `attempts` TEXT NOT NULL COMMENT '실행 중인 시도 목록(JSON, job/piece/attempt_no)',
            `last_seen` INT UNSIGNED NOT NULL COMMENT '마지막 하트비트 시각(unix)',
            PRIMARY KEY (`node_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='노드 마지막 하트비트'",
    ];
}
