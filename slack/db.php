<?php
require_once __DIR__ . '/../core/sqlite_compat.php';   // db_connect() — 로컬 시험(SQLite)용
require_once __DIR__ . '/../core/schema_once.php';     // schema_is_ready() — 마이그레이션은 이 파일이 바뀐 뒤 한 번만
/**
 * DB 연결.
 *  - config.php 의 db 설정 사용
 *  - slackapi DB 가 없으면 생성, requests 테이블이 없으면 생성
 */

/**
 * ALTER TABLE ADD COLUMN 을 안전하게 실행한다.
 *  - 이 파일의 마이그레이션들은 "정보스키마로 존재 확인 → 없으면 ALTER" 패턴인데,
 *    한 페이지 로드에서 동시에 여러 요청(data.php/comments.php/category_api.php 등)이
 *    db()를 부르면 둘 다 "없음"을 보고 동시에 ALTER를 실행해 경쟁이 생긴다.
 *    이미 존재해서 나는 에러(42S21/1060)만 조용히 무시해 멱등하게 만든다.
 */
if (!function_exists('add_column_if_missing')) {
    function add_column_if_missing($pdo, $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S21') throw $e;
        }
    }
}

/** @param bool $reconnect 새로 접속 — 상시 도는 CLI 데몬이 MySQL 에 끊긴 연결(wait_timeout)을 버릴 때 */
function db($reconnect = false) {
    static $pdo = null;
    if ($reconnect) $pdo = null;
    if ($pdo) return $pdo;

    $cfg = require __DIR__ . '/../config.php';
    $d   = $cfg['db'];
    $opt = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    // 1) DB 미지정으로 접속 → DB 생성
    $dsn = "mysql:host={$d['host']};port={$d['port']};charset={$d['charset']}";
    $pdo = db_connect($dsn, $d['user'], $d['pass'], $opt, $d['name']);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$d['name']}`
                CHARACTER SET {$d['charset']} COLLATE {$d['charset']}_unicode_ci");
    $pdo->exec("USE `{$d['name']}`");

    // 아래 준비 작업은 이 파일이 바뀐 뒤 첫 요청에서만 돈다
    $sig = schema_sig([__FILE__]);
    if (schema_is_ready($pdo, 'slack', $sig)) return $pdo;

    // 2) 테이블 생성 (API 모든 컬럼 + 로컬 관리 컬럼)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `requests` (
            `id`         VARCHAR(32)   NOT NULL COMMENT 'Slack 항목 ID',
            `title`      VARCHAR(500)  NOT NULL DEFAULT '',
            `body`       MEDIUMTEXT    NULL,
            `momo`       VARCHAR(500)  NOT NULL DEFAULT '',
            `lms`        VARCHAR(500)  NOT NULL DEFAULT '',
            `req_id`     VARCHAR(32)   NULL COMMENT '요청자 Slack ID',
            `req`        VARCHAR(120)  NOT NULL DEFAULT '—' COMMENT '요청자 이름',
            `asg_id`     VARCHAR(32)   NULL COMMENT '담당자 Slack ID',
            `asg`        VARCHAR(120)  NOT NULL DEFAULT '—' COMMENT '담당자 이름',
            `status_id`  VARCHAR(32)   NULL,
            `status`     VARCHAR(60)   NOT NULL DEFAULT '',
            `priority_id` VARCHAR(32)  NULL,
            `priority`   VARCHAR(40)   NOT NULL DEFAULT '' COMMENT '우선순위 (일반/긴급)',
            `team_id`    VARCHAR(32)   NULL,
            `team`       VARCHAR(60)   NOT NULL DEFAULT '' COMMENT '개발담당팀',
            `cmt_count`  INT UNSIGNED  NOT NULL DEFAULT 0 COMMENT '댓글 수(주기적 스캔)',
            `eta`        DATE          NULL COMMENT '예상처리완료일(고객안내용)',
            `date`       DATE          NULL COMMENT '요청일',
            `done`       DATE          NULL COMMENT '완료일',
            `created`    INT UNSIGNED  NOT NULL DEFAULT 0 COMMENT '생성 unixtime',
            `updated`    INT UNSIGNED  NOT NULL DEFAULT 0 COMMENT '갱신 unixtime',
            `locked`     TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1=로컬 수정됨, 재동기화 시 보존',
            `edited_by`  VARCHAR(120)  NULL COMMENT '최종 수정자(Slack 이름)',
            `synced_at`  DATETIME      NULL COMMENT '마지막 Slack 동기화 시각',
            `updated_at` DATETIME      NULL COMMENT '마지막 로컬 수정 시각',
            PRIMARY KEY (`id`),
            KEY `idx_status`  (`status`),
            KEY `idx_created` (`created`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 기존 설치본 마이그레이션: cmt_count 컬럼 없으면 추가
    add_column_if_missing($pdo, "ALTER TABLE `requests` ADD COLUMN `cmt_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `team`");
    add_column_if_missing($pdo, "ALTER TABLE `requests` ADD COLUMN `eta` DATE NULL AFTER `cmt_count`");
    // 접수분류 (유비온 리스트 전용 select: 유지보수/오류/오류-LXP/유지보수-LXP)
    add_column_if_missing($pdo, "ALTER TABLE `requests` ADD COLUMN `kind_id` VARCHAR(32) NULL AFTER `team`");
    add_column_if_missing($pdo, "ALTER TABLE `requests` ADD COLUMN `kind` VARCHAR(40) NOT NULL DEFAULT '' COMMENT '접수분류' AFTER `kind_id`");

    // 담당자 다중(콤마구분) 저장 위해 컬럼 폭 확대: asg_id VARCHAR(32)→255 (1회만)
    $asgLen = $pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='requests' AND COLUMN_NAME='asg_id'")->fetchColumn();
    if ($asgLen !== false && (int)$asgLen < 255) {
        $pdo->exec("ALTER TABLE `requests` MODIFY `asg_id` VARCHAR(255) NULL COMMENT '담당자 Slack ID(콤마구분 다중)'");
        $pdo->exec("ALTER TABLE `requests` MODIFY `asg` VARCHAR(255) NOT NULL DEFAULT '—' COMMENT '담당자 이름(콤마구분 다중)'");
    }

    // 난이도 채점 캐시 컬럼 (채점 결과 저장 · 있으면 difficulty.php 에서 규칙기반보다 우선 표시)
    $aiCols = [
        'ai_stars'     => "TINYINT UNSIGNED NULL COMMENT '난이도 별 1~5'",
        'ai_reason'    => "VARCHAR(300) NULL COMMENT '난이도 근거'",
        'ai_conf'      => "VARCHAR(10) NULL COMMENT '신뢰도 high/medium/low'",
        'ai_hash'      => "CHAR(32) NULL COMMENT '채점 시점 제목+본문+팀 해시(변경 감지)'",
        'ai_scored_at' => "DATETIME NULL COMMENT '채점 시각'",
    ];
    // 첨부파일 JSON 캐시 (Slack Lists attachment 필드의 파일 정보: 이름/URL/썸네일 등)
    $aiCols['attachments'] = "MEDIUMTEXT NULL COMMENT '첨부파일 JSON 배열'";
    foreach ($aiCols as $col => $def) {
        add_column_if_missing($pdo, "ALTER TABLE `requests` ADD COLUMN `$col` $def");
    }

    // 여러 리스트 통합용: list_id/board/archived 컬럼 + 기존 데이터 블루소프트로 백필
    foreach (['list_id'  => "VARCHAR(32) NULL COMMENT 'Slack 리스트 ID'",
              'board'    => "VARCHAR(40) NOT NULL DEFAULT '' COMMENT '리스트 구분(블루소프트/와이오즈)'",
              'archived' => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=보관(archived)'"] as $col => $def) {
        add_column_if_missing($pdo, "ALTER TABLE `requests` ADD COLUMN `$col` $def");
    }
    // 완료로 바뀐 시각. done(사람이 적는 완료일)은 절반이 비어 있어 sync.php 가 따로 남긴다
    add_column_if_missing($pdo, "ALTER TABLE `requests` ADD COLUMN `closed` INT UNSIGNED NULL COMMENT '완료로 바뀐 unixtime(완료가 아니면 NULL)'");
    add_column_if_missing($pdo, "ALTER TABLE `requests` ADD COLUMN `closed_est` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=closed 가 추정값(기록을 시작하기 전에 완료된 티켓)'");
    // 백필: board 미설정 기존 행 = 블루소프트(현행 리스트)
    $blueId = $cfg['list_id'];
    $pdo->prepare("UPDATE requests SET list_id=?, board='블루소프트' WHERE board='' OR board IS NULL")->execute([$blueId]);

    // 3) 동기화 워터마크 저장 (증분 동기화용)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `sync_meta` (
            `k` VARCHAR(64)  NOT NULL,
            `v` TEXT         NULL,
            PRIMARY KEY (`k`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 4) 사용자별 읽음 상태 (행 존재 = 읽음). reads 는 예약어라 user_reads 사용
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_reads` (
            `user_id`    VARCHAR(32)  NOT NULL COMMENT '읽은 사용자 Slack ID',
            `request_id` VARCHAR(32)  NOT NULL COMMENT 'requests.id',
            `read_at`    DATETIME     NOT NULL,
            PRIMARY KEY (`user_id`, `request_id`),
            KEY `idx_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    // 기존 user_reads 마이그레이션: user_name 컬럼 있으면 제거(더 이상 사용 안 함)
    $hasUN = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_reads' AND COLUMN_NAME='user_name'");
    $hasUN->execute();

    if ($hasUN->fetchColumn()) $pdo->exec("ALTER TABLE `user_reads` DROP COLUMN `user_name`");

    // 5) 사용자별 고정 상태 (행 존재 = 고정). 고정 항목은 목록 최상단 출력
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_pins` (
            `user_id`    VARCHAR(32) NOT NULL COMMENT '고정한 사용자 Slack ID',
            `request_id` VARCHAR(32) NOT NULL COMMENT 'requests.id',
            `pinned_at`  DATETIME    NOT NULL,
            PRIMARY KEY (`user_id`, `request_id`),
            KEY `idx_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 6) 사용자별 숨김 상태 (행 존재 = 숨김). 기본 목록에서 제외, '숨김 보기'로만 표시
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_hides` (
            `user_id`    VARCHAR(32) NOT NULL COMMENT '숨긴 사용자 Slack ID',
            `request_id` VARCHAR(32) NOT NULL COMMENT 'requests.id',
            `hidden_at`  DATETIME    NOT NULL,
            PRIMARY KEY (`user_id`, `request_id`),
            KEY `idx_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 6-1) 사용자별 설정(key-value). 필터 세트(프리셋)·화면 설정 등 브라우저 무관 저장용
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_prefs` (
            `user_id`    VARCHAR(32)  NOT NULL COMMENT '사용자 Slack ID',
            `pref_key`   VARCHAR(64)  NOT NULL COMMENT '설정 키 (예: filter_presets)',
            `pref_value` MEDIUMTEXT   NULL     COMMENT 'JSON 값',
            `updated_at` DATETIME     NOT NULL,
            PRIMARY KEY (`user_id`, `pref_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 7) 대학 사이트 목록 (버전별 개발/운영 링크) — 검색·관리용
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `schools` (
            `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name`       VARCHAR(200) NOT NULL COMMENT '대학(기관)명',
            `ver`        VARCHAR(20)  NOT NULL DEFAULT '' COMMENT '버전(3.5/3.9/4.5 등)',
            `dev`        VARCHAR(500) NOT NULL DEFAULT '' COMMENT '개발 URL',
            `ops`        VARCHAR(500) NOT NULL DEFAULT '' COMMENT '운영 URL',
            `log`        VARCHAR(500) NOT NULL DEFAULT '' COMMENT '로그 관리 URL',
            `active`     TINYINT(1)   NOT NULL DEFAULT 1 COMMENT '1=사용,0=미사용',
            `created_at` DATETIME     NULL,
            `updated_at` DATETIME     NULL,
            PRIMARY KEY (`id`),
            KEY `idx_ver`  (`ver`),
            KEY `idx_name` (`name`(191))   -- utf8mb4 는 1글자=4byte. 767byte 제한 환경(구 InnoDB) 대응
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    // 기존 설치본 마이그레이션: active / log 컬럼 없으면 추가
    add_column_if_missing($pdo, "ALTER TABLE `schools` ADD COLUMN `active` TINYINT(1) NOT NULL DEFAULT 1 AFTER `ops`");
    add_column_if_missing($pdo, "ALTER TABLE `schools` ADD COLUMN `log` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '로그 관리 URL' AFTER `ops`");

    // schools 최초 자동 시딩: git clone 후 첫 실행 시 seed 파일로 채움 (DB당 1회만)
    if ($pdo->query("SELECT v FROM sync_meta WHERE k='schools_seeded'")->fetchColumn() === false) {
        $seedFile = __DIR__ . '/schools_seed.json';
        $empty    = ((int)$pdo->query("SELECT COUNT(*) FROM schools")->fetchColumn() === 0);
        if ($empty && is_file($seedFile)) {
            $seed = json_decode((string)file_get_contents($seedFile), true);
            if (is_array($seed) && $seed) {
                $ins = $pdo->prepare("INSERT INTO schools (name, ver, dev, ops, active, created_at, updated_at)
                                      VALUES (?, ?, ?, ?, ?, NOW(), NOW())");
                $pdo->beginTransaction();
                foreach ($seed as $s) {
                    $ins->execute([
                        (string)($s['name'] ?? ''), (string)($s['ver'] ?? ''),
                        (string)($s['dev'] ?? ''),  (string)($s['ops'] ?? ''),
                        isset($s['active']) ? (int)$s['active'] : 1,
                    ]);
                }
                $pdo->commit();
            }
        }
        // 이미 데이터가 있든 시딩했든 '처리됨'으로 표시 → 재실행/삭제해도 다시 채우지 않음
        $pdo->exec("INSERT INTO sync_meta (k, v) VALUES ('schools_seeded', '1') ON DUPLICATE KEY UPDATE v = v");
    }

    // 8) 로컬 담당자 배정 (Slack 미연동, 사이트 자체 저장). request_id 당 1명.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `local_assignments` (
            `request_id`  VARCHAR(32)  NOT NULL COMMENT 'requests.id',
            `assignee`    VARCHAR(60)  NOT NULL COMMENT '배정 담당자명',
            `assigned_at` DATETIME     NOT NULL,
            `assigned_by` VARCHAR(120) NULL COMMENT '배정 실행자',
            PRIMARY KEY (`request_id`),
            KEY `idx_assignee` (`assignee`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    schema_mark_ready($pdo, 'slack', $sig);
    return $pdo;
}

/** sync_meta 값 읽기 */
function meta_get($key, $default = null) {
    $s = db()->prepare("SELECT v FROM sync_meta WHERE k = ?");
    $s->execute([$key]);
    $v = $s->fetchColumn();
    return $v === false ? $default : $v;
}

/** sync_meta 값 저장 */
function meta_set($key, $value) {
    $s = db()->prepare("INSERT INTO sync_meta (k, v) VALUES (?, ?)
                        ON DUPLICATE KEY UPDATE v = VALUES(v)");
    $s->execute([$key, (string)$value]);
}