<?php
require_once __DIR__ . '/sqlite_compat.php';   // 로컬 시험(SQLite)일 때만 끼어든다. 운영은 new PDO 그대로
require_once __DIR__ . '/schema_once.php';
require_once __DIR__ . '/api_token.php';
require_once __DIR__ . '/bot.php';
/**
 * 포털(blue-iWorks) DB 연결.
 *  - slack 모듈과 같은 slackapi DB를 그대로 씀. 여기서는 포털 전용 테이블만 관리.
 */

function portal_db() {
    static $pdo = null;
    if ($pdo) return $pdo;

    $cfg = require dirname(__DIR__) . '/config.php';
    $d   = $cfg['db'];
    $opt = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    $dsn = "mysql:host={$d['host']};port={$d['port']};charset={$d['charset']}";
    $pdo = db_connect($dsn, $d['user'], $d['pass'], $opt, $d['name']);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$d['name']}`
                CHARACTER SET {$d['charset']} COLLATE {$d['charset']}_unicode_ci");
    $pdo->exec("USE `{$d['name']}`");
    // PHP 쪽(Asia/Seoul)과 같은 시간대로 맞춘다. 서버 시간대에 기대면
    // NOW()/CURDATE() 가 PHP 의 오늘과 어긋난다. bluecart 도 같은 DB 에
    // 이렇게 붙는다.
    $pdo->exec("SET time_zone = '+09:00'");

    // 아래 준비 작업(표·컬럼·시드)은 이 파일이나 api_token.php·bot.php 가 바뀐 뒤 첫 요청에서만 돈다
    $sig = schema_sig([__FILE__, __DIR__ . '/api_token.php', __DIR__ . '/bot.php']);
    if (schema_is_ready($pdo, 'portal', $sig)) return $pdo;

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_users` (
            `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name`            VARCHAR(60)  NOT NULL COMMENT '이름',
            `email`           VARCHAR(190) NOT NULL COMMENT '로그인 ID',
            `pw_hash`         VARCHAR(255) NOT NULL COMMENT 'password_hash() 해시',
            `slack_token_enc` TEXT         NULL     COMMENT 'AES-256-GCM 암호화된 슬랙 토큰',
            `color`           VARCHAR(7)   NULL     COMMENT '고유색상(#rrggbb) — 아바타/뱃지 표시용',
            `created_at`      DATETIME     NOT NULL,
            `updated_at`      DATETIME     NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_email` (`email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    add_column_if_missing($pdo, "ALTER TABLE `portal_users` ADD COLUMN `color` VARCHAR(7) NULL COMMENT '고유색상(#rrggbb) — 아바타/뱃지 표시용' AFTER `slack_token_enc`");
    // 대시보드 배경을 날씨에 따라 바꿀지 말지. 사람마다 다르게 두고 계정에 남긴다.
    add_column_if_missing($pdo, "ALTER TABLE `portal_users` ADD COLUMN `bg_pref` VARCHAR(20) NULL COMMENT '대시보드 배경: weather|plain' AFTER `color`");
    // 업무 시스템 카드 순서. 사람마다 중요한 시스템이 달라 직접 끌어 정한 순서를
    // 계정에 남긴다. key 를 콤마로 이은 값이고, 비어 있으면 제목순으로 그린다.
    add_column_if_missing($pdo, "ALTER TABLE `portal_users` ADD COLUMN `tile_order` VARCHAR(255) NULL COMMENT '업무 시스템 카드 순서(key 를 콤마로 이음). 비면 제목순' AFTER `bg_pref`");
    // 슬랙 개인 DM 을 받을 계정. 포털 로그인 이메일은 회사 메일(@bluesoft.co.kr)인데
    // 슬랙은 협업사 도메인 계정을 쓰는 사람이 있어, 이메일로 슬랙 사용자를 찾지
    // 못하고 알림이 조용히 빠졌다. 다른 사람만 적는다 — NULL 이면 email 과 같다는 뜻.
    add_column_if_missing($pdo, "ALTER TABLE `portal_users` ADD COLUMN `slack_email` VARCHAR(190) NULL COMMENT '슬랙 계정 이메일. 로그인 이메일과 다를 때만 채운다' AFTER `slack_token_enc`");
    // envlog 의 AI 분석에 쓰는 개인 Anthropic API 키 — 슬랙 토큰과 같은 방식(enc_token/dec_token)으로 암호화해 둔다
    add_column_if_missing($pdo, "ALTER TABLE `portal_users` ADD COLUMN `anthropic_key_enc` TEXT NULL COMMENT 'AES-256-GCM 암호화된 개인 Anthropic API 키 (envlog AI 분석용)' AFTER `slack_email`");
    // Gmail 연동(slack/gmail). 사람마다 자기 메일함을 IMAP 으로 붙인다.
    // 비밀번호는 Google '앱 비밀번호' 이고 슬랙 토큰과 같은 enc_token()(AES-256-GCM)으로만 저장한다.
    add_column_if_missing($pdo, "ALTER TABLE `portal_users` ADD COLUMN `gmail_user` VARCHAR(190) NULL COMMENT 'Gmail 연동 주소' AFTER `slack_email`");
    add_column_if_missing($pdo, "ALTER TABLE `portal_users` ADD COLUMN `gmail_pass_enc` TEXT NULL COMMENT 'AES-256-GCM 암호화된 Gmail 앱 비밀번호' AFTER `gmail_user`");

    // -----------------------------------------------------------------
    // 알림판 — 공지 / 중요 일정 / 포털 관리자
    //
    // 모듈(learn, bluecart …)이 저마다 관리자 명단을 들고 있지만, 공지와 일정은
    // 포털 첫 화면의 것이라 포털이 직접 명단을 갖는다. board.php 가 읽고 쓴다.
    // -----------------------------------------------------------------
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_admin` (
            `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `email`      VARCHAR(190) NOT NULL COMMENT 'portal_users.email',
            `added_by`   VARCHAR(190) NULL     COMMENT '추가한 사람',
            `created_at` DATETIME     NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_admin_email` (`email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='포털 공지·일정을 관리할 수 있는 사람'
    ");

    // 서버 일괄 배포 허용(core/deploy.php). 관리자가 명단에 넣고, 본인이 켜 둔 동안에만 허용된다.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_deploy_user` (
            `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `email`         VARCHAR(190) NOT NULL COMMENT 'portal_users.email',
            `added_by`      VARCHAR(190) NULL     COMMENT '추가한 사람',
            `created_at`    DATETIME     NOT NULL,
            `enabled`       TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '본인이 허용을 켰는가',
            `enabled_until` DATETIME     NULL     COMMENT '이 시각이 지나면 저절로 미허용',
            `updated_at`    DATETIME     NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_deploy_email` (`email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='서버 일괄 배포(deploy-svn-projects)를 할 수 있는 사람'
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_notice` (
            `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `title`        VARCHAR(200) NOT NULL,
            `body`         MEDIUMTEXT   NOT NULL COMMENT '일반 텍스트. 화면에서 이스케이프 후 줄바꿈만 살린다',
            `is_important` TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1이면 목록에 중요 표시',
            `starts_on`    DATE         NULL     COMMENT '노출 시작일. NULL 이면 등록 즉시',
            `ends_on`      DATE         NULL     COMMENT '노출 종료일. NULL 이면 내릴 때까지',
            `author_email` VARCHAR(190) NOT NULL,
            `author_name`  VARCHAR(60)  NOT NULL COMMENT '작성 시점 이름 스냅샷',
            `view_count`   INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at`   DATETIME     NOT NULL,
            `updated_at`   DATETIME     NULL,
            PRIMARY KEY (`id`),
            KEY `ix_notice_list` (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='포털 공지'
    ");

    // ---- portal_notice 이관 -------------------------------------------
    // 순서가 중요하다. 이름 바꾸기를 먼저 해야 아래 ADD COLUMN 의
    // `AFTER is_important` 가 실제로 있는 컬럼을 가리킨다. 순서를 뒤집으면
    // "Unknown column 'is_important'"(42S22) 로 포털 전체가 500 이 된다.
    //
    // '맨 위 고정' 을 없애고 '중요 표시' 로 바꿨다. 값은 그대로 두고 이름만 간다.
    // CHANGE 는 한 번만 먹히므로 옛 이름이 남아 있을 때만 부른다.
    $cols = $pdo->query("SHOW COLUMNS FROM `portal_notice`")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('is_pinned', $cols, true) && !in_array('is_important', $cols, true)) {
        $pdo->exec("ALTER TABLE `portal_notice`
                    CHANGE COLUMN `is_pinned` `is_important` TINYINT(1) NOT NULL DEFAULT 0
                    COMMENT '1이면 목록에 중요 표시'");
    }

    // 이미 설치된 곳에도 노출 기간을 붙인다.
    add_column_if_missing($pdo, "ALTER TABLE `portal_notice` ADD COLUMN `starts_on` DATE NULL COMMENT '노출 시작일. NULL 이면 등록 즉시' AFTER `is_important`");
    add_column_if_missing($pdo, "ALTER TABLE `portal_notice` ADD COLUMN `ends_on` DATE NULL COMMENT '노출 종료일. NULL 이면 내릴 때까지' AFTER `starts_on`");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_notice_file` (
            `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `notice_id`   INT UNSIGNED NOT NULL,
            `orig_name`   VARCHAR(255) NOT NULL COMMENT '올린 사람이 보던 이름',
            `stored_name` VARCHAR(190) NOT NULL COMMENT '서버가 지은 이름(난수). var/notice 아래',
            `file_size`   INT UNSIGNED NOT NULL,
            `created_at`  DATETIME     NOT NULL,
            PRIMARY KEY (`id`),
            KEY `ix_nfile_notice` (`notice_id`),
            CONSTRAINT `fk_nfile_notice` FOREIGN KEY (`notice_id`)
                REFERENCES `portal_notice` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='공지 첨부파일'
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_event_word` (
            `kind`       VARCHAR(20)  NOT NULL COMMENT 'BOARD_EVENT_KINDS 의 열쇠',
            `words`      TEXT         NOT NULL COMMENT '쉼표로 이어 붙인 낱말 목록',
            `updated_at` DATETIME     NOT NULL,
            `updated_by` VARCHAR(190) NOT NULL,
            PRIMARY KEY (`kind`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='일정 제목을 종류로 가르는 낱말. 줄이 없는 종류는 코드 기본값을 쓴다'
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_event` (
            `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `title`        VARCHAR(200) NOT NULL,
            `starts_on`    DATE         NOT NULL COMMENT 'D-day 를 세는 기준일',
            `ends_on`      DATE         NULL     COMMENT '여러 날짜에 걸치면 마지막 날',
            `place`        VARCHAR(120) NULL,
            `memo`         VARCHAR(500) NULL,
            `author_email` VARCHAR(190) NOT NULL,
            `created_at`   DATETIME     NOT NULL,
            `updated_at`   DATETIME     NULL,
            PRIMARY KEY (`id`),
            KEY `ix_event_when` (`starts_on`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='포털 첫 화면에 D-day 로 뜨는 중요 일정'
    ");

    /* 일정마다 폭죽을 쏠지 고른다. 예전에는 '경사 종류면 무조건' 이었는데,
       공휴일이나 회식도 재미있게 알리고 싶다는 쪽으로 바뀌었다.
       기본은 끔 — 등록하는 사람이 뜻을 갖고 켜야 터진다.
       (이 ALTER 는 위 CREATE TABLE portal_event 뒤에 있어야 한다. 앞에 있으면 테이블이 아직 없는
        새 DB 에서 42S02 로 포털 전체가 죽는다 — 운영 DB 에는 테이블이 이미 있어 드러나지 않았던 버그.) */
    add_column_if_missing($pdo, "ALTER TABLE `portal_event`
        ADD COLUMN `cheer_on` TINYINT(1) NOT NULL DEFAULT 0
        COMMENT '그날 들어오면 축하 폭죽을 쏠지' AFTER `memo`");
    add_column_if_missing($pdo, "ALTER TABLE `portal_event`
        ADD COLUMN `cheer_early` TINYINT(1) NOT NULL DEFAULT 1
        COMMENT '주말·공휴일이면 그 앞 평일에 미리 쏠지' AFTER `cheer_on`");
    /* D-day 점판 색. 평소에는 제목·메모의 낱말로 고른 종류 색을 쓰고,
       등록하는 사람이 골라 둔 경우에만 그 값을 쓴다. NULL = 낱말 따라 자동. */
    add_column_if_missing($pdo, "ALTER TABLE `portal_event`
        ADD COLUMN `color_kind` VARCHAR(20) NULL
        COMMENT 'D-day 색으로 쓸 종류 키(BOARD_EVENT_KINDS). NULL 이면 낱말로 자동' AFTER `cheer_early`");

    // -----------------------------------------------------------------
    // 업무 시스템 카드 묶음
    //
    // 카드가 열 개를 넘기면서 한 판에 늘어놓는 것만으로는 찾기 어려워졌다.
    // 관리자가 묶음을 만들어 카드를 나눠 담고, 묶음의 위아래 순서를 정한다.
    //
    // **카드 목록 자체의 원본은 여전히 worksystems.json 이다.** 여기에는
    // "어느 묶음에 속하는가" 만 둔다. json 에 없는 key 가 남아 있어도
    // 화면이 그 줄을 그냥 무시하므로 지우는 손질이 따로 필요 없다.
    //
    // 묶음은 전사 공통이고, **묶음 안에서의 카드 순서는 사람마다 다르다**
    // (portal_users.tile_order). 둘을 한 표에 섞지 않는다.
    // -----------------------------------------------------------------
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_tile_group` (
            `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name`       VARCHAR(40)  NOT NULL COMMENT '화면에 보일 묶음 이름',
            `sort_no`    INT          NOT NULL DEFAULT 0 COMMENT '위에서 아래로. 작을수록 위',
            `created_at` DATETIME     NOT NULL,
            `updated_at` DATETIME     NULL,
            PRIMARY KEY (`id`),
            KEY `ix_tgroup_sort` (`sort_no`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='업무 시스템 카드 묶음. 전사 공통이며 관리자만 고친다'
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_tile_group_item` (
            `sys_key`    VARCHAR(40)  NOT NULL COMMENT 'worksystems.json 의 key',
            `group_id`   INT UNSIGNED NOT NULL,
            `updated_at` DATETIME     NOT NULL,
            PRIMARY KEY (`sys_key`),
            KEY `ix_tgitem_group` (`group_id`),
            CONSTRAINT `fk_tgitem_group` FOREIGN KEY (`group_id`)
                REFERENCES `portal_tile_group` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='카드가 어느 묶음에 속하는가. sys_key 가 기본키라 한 카드는 한 묶음에만 든다'
    ");

    // worksystems.json 의 "group" 힌트(새 카드의 기본 묶음)를 적용했다는 표시.
    // 한 번 적용한 뒤에는 관리자가 어디로 옮기든 빼든 다시 손대지 않는다 — core/board.php::board_tile_assignments()
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_tile_group_hint` (
            `sys_key`    VARCHAR(40) NOT NULL COMMENT 'worksystems.json 의 key',
            `applied_at` DATETIME    NOT NULL,
            PRIMARY KEY (`sys_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='카드의 기본 묶음 힌트를 적용한 기록. 있으면 다시 적용하지 않는다'
    ");

    // 묶음을 접어 둔 상태. 묶음이 늘면 아래쪽 카드가 멀어지므로 접을 수 있게 한다.
    // 전사 설정이 아니라 **사람마다** 다른 값이라 계정에 남긴다.
    add_column_if_missing($pdo, "ALTER TABLE `portal_users`
        ADD COLUMN `tile_collapsed` VARCHAR(255) NULL
        COMMENT '접어 둔 카드 묶음 id(콤마로 이음). 비면 모두 펼침' AFTER `tile_order`");
    // 업무 시스템 보기 방식과 즐겨찾기. 둘 다 사람마다 다르다 — core/board.php::board_tile_view()
    add_column_if_missing($pdo, "ALTER TABLE `portal_users`
        ADD COLUMN `tile_view` VARCHAR(20) NULL
        COMMENT '업무 시스템 보기: card|mini|icon|list|board. 비면 card' AFTER `tile_collapsed`");
    add_column_if_missing($pdo, "ALTER TABLE `portal_users`
        ADD COLUMN `tile_favs` VARCHAR(255) NULL
        COMMENT '즐겨찾는 업무 시스템(key 를 콤마로 이음, 적힌 순서대로 보인다)' AFTER `tile_view`");

    // -----------------------------------------------------------------
    // 웹 푸시 알림 — core/push.php 가 읽고 쓴다
    //
    // 구독은 **기기(브라우저)마다** 한 줄이다. 한 사람이 PC·휴대폰에서 각각
    // "알림 받기" 를 누르면 두 줄이 된다. endpoint 는 길어서(수백 자) 유니크
    // 키는 sha256 으로 건다.
    //
    // 종류별 켜고 끄기는 사람이 **고른 것만** 줄로 남는다. 줄이 없으면
    // core/push_kinds.json 의 default 를 따른다 — 그래야 새 종류를 더했을 때
    // 모든 사람에게 줄을 심어 주는 손질이 필요 없다.
    // -----------------------------------------------------------------
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_push_subscription` (
            `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id`       INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `endpoint_hash` CHAR(64)     NOT NULL COMMENT 'sha256(endpoint)',
            `endpoint`      TEXT         NOT NULL COMMENT '푸시 서비스 주소(FCM·모질라·애플)',
            `p256dh`        VARCHAR(120) NOT NULL COMMENT '구독 공개키 base64url(65바이트)',
            `auth`          VARCHAR(40)  NOT NULL COMMENT '구독 인증값 base64url(16바이트)',
            `ua`            VARCHAR(255) NULL     COMMENT '등록한 브라우저 — 기기 목록 표시용',
            `created_at`    DATETIME     NOT NULL,
            `last_ok_at`    DATETIME     NULL     COMMENT '마지막으로 발송에 성공한 때',
            `fail_count`    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '연달아 실패한 횟수(5xx·타임아웃). 성공하면 0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_push_endpoint` (`endpoint_hash`),
            KEY `ix_push_user` (`user_id`),
            CONSTRAINT `fk_push_user` FOREIGN KEY (`user_id`)
                REFERENCES `portal_users` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='웹 푸시 구독. 기기마다 한 줄'
    ");
    portal_api_token_migrate($pdo);
    portal_bot_migrate($pdo);
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_push_pref` (
            `user_id`    INT UNSIGNED NOT NULL,
            `kind`       VARCHAR(40)  NOT NULL COMMENT 'core/push_kinds.json 의 key',
            `enabled`    TINYINT(1)   NOT NULL,
            `updated_at` DATETIME     NOT NULL,
            PRIMARY KEY (`user_id`, `kind`),
            CONSTRAINT `fk_pushpref_user` FOREIGN KEY (`user_id`)
                REFERENCES `portal_users` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='알림 종류별 켜고 끄기. 줄이 없으면 json 의 default'
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_push_log` (
            `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id`     INT UNSIGNED NULL,
            `sub_id`      INT UNSIGNED NULL COMMENT '보낸 구독. 지워졌을 수 있어 FK 를 걸지 않는다',
            `kind`        VARCHAR(40)  NOT NULL,
            `title`       VARCHAR(200) NOT NULL,
            `url`         VARCHAR(500) NULL     COMMENT '알림을 누르면 열 주소',
            `status_code` SMALLINT     NULL     COMMENT '푸시 서비스 HTTP 응답. NULL 이면 보내기 전에 실패',
            `error`       VARCHAR(255) NULL,
            `created_at`  DATETIME     NOT NULL,
            PRIMARY KEY (`id`),
            KEY `ix_pushlog_when` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='웹 푸시 발송 시도 기록'
    ");
    // 알림함 — 사람이 받은 알림을 다시 보는 곳(포털 '알림' 화면).
    // 위 발송 기록은 기기·시도마다 남는 운영용이라 따로 둔다. 기기가 없거나
    // 발송이 실패해도 여기에는 남아, 놓친 알림을 찾을 수 있다.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_notification` (
            `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id`    INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `kind`       VARCHAR(40)  NOT NULL COMMENT 'core/push_kinds.json 의 key',
            `title`      VARCHAR(200) NOT NULL,
            `body`       TEXT         NULL,
            `url`        VARCHAR(500) NULL     COMMENT '누르면 열 주소(포털 루트 기준 또는 절대주소)',
            `created_at` DATETIME     NOT NULL,
            `read_at`    DATETIME     NULL     COMMENT 'NULL 이면 안 읽음',
            PRIMARY KEY (`id`),
            KEY `ix_notif_user` (`user_id`, `id`),
            KEY `ix_notif_unread` (`user_id`, `read_at`),
            KEY `ix_notif_when` (`created_at`),
            CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`)
                REFERENCES `portal_users` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='사람별 알림함. 180일 지나면 지운다(core/push.php)'
    ");

    // 사내 인원 13명 + book 모듈에서 쓰던 개인별 고유색을 이어받되, 아바타처럼 큰 면적을 단색으로
    // 채우면 book의 원래 뱃지(연한 배경 위 작은 글자)보다 훨씬 쨍하게 보여서 채도를 낮추고
    // 명도를 살짝 올렸다(색상은 원래 값에서 파생 — 사람 구분은 그대로 유지됨).
    $seed = [
        ['김호영', 'kimhy@bluesoft.co.kr',    '#B6574A'], ['김지안', 'jian@bluesoft.co.kr',   '#457797'],
        ['박성철', 'scpark@bluesoft.co.kr',   '#BA7D4D'], ['김태주', 'pink@bluesoft.co.kr',   '#458278'],
        ['안정민', 'venus@bluesoft.co.kr',    '#A58838'], ['조성훈', 'akddd@bluesoft.co.kr',  '#818C46'],
        ['진소현', 'lenda83@bluesoft.co.kr',  '#548058'], ['김아랑', 'amitoa@bluesoft.co.kr', '#5A64AD'],
        ['박화랑', 'phr@bluesoft.co.kr',      '#8164AB'], ['유병문', 'bnmmnbhj@bluesoft.co.kr', '#9B5797'],
        ['유승인', 'siyu@bluesoft.co.kr',     '#B25D7E'], ['이한재', 'hjlee@bluesoft.co.kr',  '#8C7055'],
        ['이준영', 'jun0@bluesoft.co.kr',     '#606D79'],
    ];
    // book에서 쓰던 원래(더 쨍한) 값 — 이미 이 값으로 심어진 설치본을 새 팔레트로 1회 옮기는 데만 사용.
    $oldSeedColors = [
        '#A8392B', '#B0642A', '#94741C', '#6C782C', '#3B6B40', '#2C6D62', '#2A6184',
        '#3A46A0', '#68429F', '#883C84', '#A83964', '#78593B', '#485663',
    ];

    // 최초 실행 시 시드(초기 비번 blue$123, bcrypt 해시)
    $count = (int)$pdo->query("SELECT COUNT(*) FROM portal_users")->fetchColumn();
    if ($count === 0) {
        $hash = password_hash('blue$123', PASSWORD_DEFAULT);
        $ins  = $pdo->prepare("INSERT INTO portal_users (name, email, pw_hash, color, created_at) VALUES (?, ?, ?, ?, NOW())");
        foreach ($seed as [$name, $email, $color]) {
            $ins->execute([$name, $email, $hash, $color]);
        }
        error_log('[blue-iWorks] portal_users ' . count($seed) . '명 시드 완료 (초기 비번 blue$123)');
    } else {
        // 이미 있는 설치본: 색이 아예 없으면 채우고, 옛 팔레트(쨍한 값) 그대로면 새 팔레트로 갈아탄다.
        // 그 외(본인이 직접 고른 색)는 건드리지 않는다.
        $placeholders = implode(',', array_fill(0, count($oldSeedColors), '?'));
        $upd = $pdo->prepare("UPDATE portal_users SET color=? WHERE email=? AND (color IS NULL OR color='' OR color IN ($placeholders))");
        foreach ($seed as [$name, $email, $color]) {
            $upd->execute(array_merge([$color, $email], $oldSeedColors));
        }
    }

    schema_mark_ready($pdo, 'portal', $sig);
    return $pdo;
}

/** ALTER TABLE ADD COLUMN 안전 실행 — 이미 있는 컬럼 에러(42S21)만 무시(동시요청 경쟁 대비) */
if (!function_exists('add_column_if_missing')) {
    function add_column_if_missing($pdo, $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S21') throw $e;
        }
    }
}
