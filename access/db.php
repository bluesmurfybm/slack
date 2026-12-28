<?php
require_once __DIR__ . '/../core/sqlite_compat.php';   // db_connect() — 로컬 시험(SQLite)용
/**
 * access(Coursemos EnvHub) 모듈 DB.
 *
 *  구조: slack 모듈의 `schools` 가 마스터, 이 모듈의 `school_access` 가 1:1 상세.
 *    - `schools`       : 대학명 / 버전 / 개발·운영·로그 URL / 사용여부   (slack/schools 에서 관리)
 *    - `school_access` : 거기에 붙는 접속·배포 정보(svn·git, 계정, DB, plink, 배포방법 …)
 *  대학명과 URL을 여기서 다시 들고 있지 않는다 — 한쪽만 고쳐서 둘이 어긋나는 걸 막기 위함.
 *  school_access.school_id 로 schools.id 를 가리키고, 조회는 항상 JOIN 으로 한다.
 *
 *  원본 데이터는 'SVN_배포_디비정보(블루내부공유).xlsx' — 시트 5개(3.5 이하 / 3.9 / 3.9-saas /
 *  4.5 / 그 외)를 한 테이블로 합쳐 넣는다.
 *
 *  ※ slack/db.php 의 db() 를 부르지 않고 여기서 자체 연결을 만든다. slack 쪽은 requests 등
 *    무거운 마이그레이션이 딸려 있고, access 는 slack 토큰 없이도 써야 하기 때문.
 *    schools 테이블은 CREATE TABLE IF NOT EXISTS 라 어느 쪽이 먼저 떠도 결과가 같다.
 */

require_once __DIR__ . '/../core/db.php';   // add_column_if_missing() 재사용
require_once __DIR__ . '/view_lib.php';

/** 서버 OS 기본값 — 새로 등록하는 학교와 가져오기에 이 값이 들어간다 */
const ACCESS_OS_DEFAULT = 'Rocky 8';

/** 테스트 서버 정보 기본값을 채웠다는 표시 — 컬럼 주석에 남긴다(access_db() 참고) */
const ACCESS_TEST_SRV_MARK = '테스트 서버 정보(암호화) · 기본값 채움';

/**
 * 연결의 세션 시간대를 KST 로 맞춘다.
 * @param PDO $pdo
 */
function access_db_set_time_zone($pdo) {
    $pdo->exec("SET time_zone = '+09:00'");
}

function access_db() {
    static $pdo = null;
    if ($pdo) return $pdo;

    $cfg = require __DIR__ . '/../config.php';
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
    access_db_set_time_zone($pdo);

    // 마스터. slack/db.php 의 DDL 과 동일 — slack 모듈을 한 번도 안 띄운 설치본에서도
    // access 만으로 동작하도록 여기서도 보장한다(이미 있으면 아무 일도 안 일어남).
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
            KEY `idx_name` (`name`(191))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 상세. 컬럼은 엑셀 5개 시트의 합집합 — 시트마다 있는 칸이 조금씩 다르다
    // (무들 버전/기타는 3.5 시트에만 있음). 3.9-saas 에만 있던 '운영 웹서버'는 값이 한 건뿐이라
    // 따로 두지 않고 비고(note)에 합쳤다.
    //
    // 학교당 1행이 원칙이지만 UNIQUE 를 걸지는 않는다. 한 대학이 여러 시트에 걸쳐 있는데
    // (예: 혜전대 = 3.5 시트의 svn + 4.5 시트의 git) schools 에는 행이 하나뿐인 경우가 5곳
    // 있어서, 유일 제약을 걸면 나중 시트가 앞 시트를 덮어써 접속 정보가 통째로 사라진다.
    // 행은 각자의 id 로 구분하고, 조회는 school_id 로 JOIN 한다.
    //
    // FK 는 일부러 안 건다: slack/schools/schools_import.php 가 schools 를 TRUNCATE 하는데
    // 참조 제약이 걸려 있으면 그 스크립트가 깨진다. 대신 school_id + JOIN 으로 다룬다.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `school_access` (
            `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `school_id`   INT UNSIGNED NOT NULL COMMENT 'schools.id (마스터)',
            `os`          VARCHAR(60)  NOT NULL DEFAULT 'Rocky 8' COMMENT '서버 OS 버전',
            `ops_os`      VARCHAR(60)  NOT NULL DEFAULT '' COMMENT '운영 서버 OS 버전',
            `ops_cnt`     VARCHAR(10)  NOT NULL DEFAULT '' COMMENT '운영 서버 대수 (빈 칸 = 모름)',
            `ops_sso`     VARCHAR(255) NOT NULL DEFAULT '' COMMENT '운영 SSO — 업체명 (실제 구현된 폴더 및 파일)',
            `opened`     VARCHAR(120) NOT NULL DEFAULT '' COMMENT '사업시작/최초운영오픈년월',
            `vpn`         VARCHAR(80)  NOT NULL DEFAULT '' COMMENT 'VPN/접근제어 프로그램명. 비어 있으면 별도 실행 불필요',
            `vpn_note`    TEXT         NULL COMMENT 'VPN 접속 방법 / 판정 근거가 된 문장',
            `test_srv`    TEXT         NULL COMMENT '테스트 서버 정보(암호화)',
            `repo`        TEXT         NULL COMMENT 'svn 또는 git 주소',
            `dev_note`    TEXT         NULL COMMENT '개발 URL 칸 원문 — URL 말고 조건이 같이 적힌 경우',
            `ops_note`    TEXT         NULL COMMENT '운영 URL 칸 원문 — 위와 동일',
            `login_ops_id` VARCHAR(60) NOT NULL DEFAULT '' COMMENT '운영 계정 ID (대부분 csmsathena/admin)',
            `login_ops`   TEXT         NULL COMMENT '운영 사이트 비밀번호',
            `ops_srv` TEXT NULL COMMENT '운영 서버 SSH 접속 정보(암호화)',
            `login_dev_id` VARCHAR(60) NOT NULL DEFAULT '' COMMENT '테스트 계정 ID',
            `login_dev`   TEXT         NULL COMMENT '테스트(개발) 사이트 비밀번호',
            `dev_db`      TEXT         NULL COMMENT '개발(테스트) DB 정보',
            `dev_db_ver` VARCHAR(60) NOT NULL DEFAULT '' COMMENT '개발 DB 종류·버전',
            `ops_db`      TEXT         NULL COMMENT '운영 DB 정보',
            `ops_db_ver` VARCHAR(60) NOT NULL DEFAULT '' COMMENT '운영 DB 종류·버전',
            `ops_db_srv` TEXT NULL COMMENT '운영 DB 서버 SSH 접속 정보(암호화)',
            `cache_srv` TEXT NULL COMMENT '캐시(redis) 서버 SSH 접속 정보(암호화)',
            `session_srv` TEXT NULL COMMENT '세션(redis) 서버 SSH 접속 정보(암호화)',
            `haksa_db`    TEXT         NULL COMMENT '학사 DB 정보',
            `deploy`      TEXT         NULL COMMENT '배포 방법 (배포 계정 포함)',
            `note`        TEXT         NULL COMMENT '비고 (etc·기타·plink 통합)',
            `sort_no`     INT          NOT NULL DEFAULT 0 COMMENT '엑셀 원본 행 순서',
            `created_at`  DATETIME     NOT NULL,
            `updated_at`  DATETIME     NULL,
            PRIMARY KEY (`id`),
            KEY `ix_school` (`school_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    access_view_ensure($pdo);

    // 예전 설치본에 있던 유일 제약 제거. 둘 다 한 학교에 접속정보가 두 벌인 경우를 못 담는다.
    // (인덱스는 add_column_if_missing() 을 쓸 수 없다 — 중복 오류코드가 42S21 이 아니라
    //  그대로 예외가 터진다. 정보스키마로 있는지 보고 판단한다.)
    foreach (['uq_school', 'uq_school_grp'] as $ix) {
        if (access_has_index($pdo, $ix)) $pdo->exec("ALTER TABLE `school_access` DROP INDEX `{$ix}`");
    }
    if (!access_has_index($pdo, 'ix_school')) {
        $pdo->exec("ALTER TABLE `school_access` ADD INDEX `ix_school` (`school_id`)");
    }

    // 로그인 정보를 운영/테스트로 나누기 전에 만들어진 설치본 마이그레이션.
    // 컬럼을 새로 붙인 그 순간에만 기존 login_info 를 갈라 채운다(엑셀 재가져오기 없이도
    // 바로 나뉘도록). 새 설치본은 위 CREATE 에 이미 들어 있어 이 블록을 타지 않는다.
    if (!access_has_column($pdo, 'login_ops')) {
        add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `login_ops` TEXT NULL COMMENT '운영 사이트 로그인' AFTER `ops_note`");
        add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `login_dev` TEXT NULL COMMENT '테스트(개발) 사이트 로그인' AFTER `login_ops`");
        access_backfill_login($pdo);
    }

    // VPN 항목을 추가하기 전 설치본 마이그레이션 — 같은 요령으로 1회만 자동 판정한다
    if (!access_has_column($pdo, 'vpn')) {
        add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `vpn` VARCHAR(80) NOT NULL DEFAULT '' COMMENT 'VPN/접근제어 프로그램명. 비어 있으면 별도 실행 불필요' AFTER `opened`");
        add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `vpn_note` TEXT NULL COMMENT 'VPN 접속 방법 / 판정 근거가 된 문장' AFTER `vpn`");
        access_backfill_vpn($pdo);
    }

    // 로그인 값에서 계정 ID를 떼내기 전 설치본 마이그레이션
    if (!access_has_column($pdo, 'login_ops_id')) {
        add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `login_ops_id` VARCHAR(60) NOT NULL DEFAULT '' COMMENT '운영 계정 ID (대부분 csmsathena/admin)' AFTER `ops_note`");
        add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `login_dev_id` VARCHAR(60) NOT NULL DEFAULT '' COMMENT '테스트 계정 ID' AFTER `login_ops`");
        access_backfill_account($pdo);
    }

    // repo 칸의 "git : https://…" 라벨 제거. 스키마 변경이 아니라 값 정리라서 컬럼 존재로
    // 가늠할 수 없다 — 대신 남은 게 있을 때만 손대고, 없으면 조회 한 번으로 끝난다.
    access_clean_repo_labels($pdo);

    // 무들 상세 버전은 안 쓰기로 해서 뺀다. schools.ver(3.5/3.9/4.5)로 충분하고,
    // 엑셀의 '무들 버전' 칸은 가져오기가 학교를 짝지을 때만 쓰고 저장하지 않는다.
    if (access_has_column($pdo, 'moodle_ver')) {
        $pdo->exec("ALTER TABLE `school_access` DROP COLUMN `moodle_ver`");
    }

    // 엑셀 시트명(grp)도 뺀다 — 화면에서 안 쓰고, 행 구분은 각자의 id 로 한다.
    if (access_has_column($pdo, 'grp')) {
        $pdo->exec("ALTER TABLE `school_access` DROP COLUMN `grp`");
    }

    // 화면을 공통/테스트서버/운영서버 세 묶음으로 정리하면서 흩어져 있던 칸들을 합쳤다.
    // 어느 것이든 "옮긴 다음 지운다" 순서를 지켜야 내용이 사라지지 않는다.
    access_merge_dropped_cols($pdo);

    // '운영 웹서버'(3.9-saas 시트 전용)는 칸을 없애고 내용을 비고로 옮긴다 — 지우기 전에 옮긴다.
    if (access_has_column($pdo, 'ops_web')) {
        $rows = $pdo->query("SELECT id, ops_web, note FROM school_access
                             WHERE ops_web IS NOT NULL AND ops_web <> ''")->fetchAll();
        if ($rows) {
            $st = $pdo->prepare("UPDATE school_access SET note=? WHERE id=?");
            foreach ($rows as $r) {
                $st->execute([access_merge_note($r['note'], '운영 웹서버', $r['ops_web']), $r['id']]);
            }
        }
        $pdo->exec("ALTER TABLE `school_access` DROP COLUMN `ops_web`");
    }

    // 테스트 서버 정보 — svn/git 주소 바로 다음에 적는 칸
    if (!access_has_column($pdo, 'test_srv')) {
        add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `test_srv` TEXT NULL COMMENT '테스트 서버 정보(암호화)' AFTER `repo`");
    }
    // 배포 방법·비고에 적힌 아이피·계정으로 기본값을 한 번 채운다. 칸이 먼저 생긴 설치본도
    // 따라잡도록 '채웠다' 표시를 컬럼 주석에 남긴다 — 한 번 돌고 나면 다시 돌지 않으므로
    // 나중에 사람이 비워 둔 칸을 되살리지 않는다. 위의 비고·배포 방법 합치기가 끝난 뒤여야 한다.
    if (access_col_comment($pdo, 'test_srv') !== ACCESS_TEST_SRV_MARK) {
        access_backfill_test_srv($pdo);
        $pdo->exec("ALTER TABLE `school_access` MODIFY `test_srv` TEXT NULL COMMENT '" . ACCESS_TEST_SRV_MARK . "'");
    }

    // 유지보수 종료는 따로 칸을 두지 않고 schools.active 를 그대로 쓴다(= slack 쪽
    // '학교 사용 여부'와 같은 값). 잠깐 들어갔던 ended 칸은 지운다.
    if (access_has_column($pdo, 'ended')) {
        $pdo->exec("ALTER TABLE `school_access` DROP COLUMN `ended`");
    }

    // OS 버전 칸. 대부분의 서버가 Rocky 8 이라 그걸 기본값으로 깔고 시작한다.
    // 기본값 없이 먼저 만들어진 설치본도 여기서 한 번 따라잡는다 — 조건이 "기본값이
    // 아직 Rocky 8 이 아님" 이라서, 한 번 바꾸고 나면 다시 돌지 않는다(비워 둔 칸을
    // 매번 되살리지 않는다).
    if (!access_has_column($pdo, 'os')) {
        add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `os` VARCHAR(60) NOT NULL DEFAULT '" . ACCESS_OS_DEFAULT . "' COMMENT '서버 OS 버전' AFTER `school_id`");
        $pdo->exec("UPDATE school_access SET os='" . ACCESS_OS_DEFAULT . "' WHERE os=''");
    } elseif (access_col_default($pdo, 'os') !== ACCESS_OS_DEFAULT) {
        $pdo->exec("ALTER TABLE `school_access` MODIFY `os` VARCHAR(60) NOT NULL DEFAULT '" . ACCESS_OS_DEFAULT . "' COMMENT '서버 OS 버전'");
        $pdo->exec("UPDATE school_access SET os='" . ACCESS_OS_DEFAULT . "' WHERE os=''");
    }
    // 운영 서버 OS 버전. 운영 서버는 학교가 관리하는 곳이 많아 테스트 서버와 같다고 볼 수
    // 없으므로 기본값을 깔지 않고 빈 칸으로 시작한다.
    if (!access_has_column($pdo, 'ops_os')) {
        add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `ops_os` VARCHAR(60) NOT NULL DEFAULT '' COMMENT '운영 서버 OS 버전' AFTER `os`");
    }
    // 운영 서버 대수. 숫자 칸이지만 다른 칸처럼 문자열로 둔다 — 모르는 곳은 빈 칸이어야 하고
    // 저장 경로가 모든 칸을 문자열로 다룬다. 숫자인지는 access_norm_count() 가 거른다.
    if (!access_has_column($pdo, 'ops_cnt')) {
        add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `ops_cnt` VARCHAR(10) NOT NULL DEFAULT '' COMMENT '운영 서버 대수 (빈 칸 = 모름)' AFTER `ops_os`");
    }
    // 운영 SSO 제품명. SSO 는 운영에만 붙으므로 운영 쪽 칸 하나만 둔다. VPN 처럼 자유 입력이고
    // 화면의 SSO 필터가 이 값으로 거른다.
    if (!access_has_column($pdo, 'ops_sso')) {
        add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `ops_sso` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '운영 SSO — 업체명 (실제 구현된 폴더 및 파일)' AFTER `ops_cnt`");
    }
    // 개발·운영 DB 종류·버전 (예: MariaDB 10.5)
    foreach (['dev_db_ver' => ['dev_db', '개발 DB 종류·버전'], 'ops_db_ver' => ['ops_db', '운영 DB 종류·버전']] as $col => [$after, $comment]) {
        if (!access_has_column($pdo, $col)) {
            add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `{$col}` VARCHAR(60) NOT NULL DEFAULT '' COMMENT '{$comment}' AFTER `{$after}`");
        }
    }
    if (!access_has_column($pdo, 'ops_srv')) {
        add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `ops_srv` TEXT NULL COMMENT '운영 서버 SSH 접속 정보(암호화)' AFTER `login_ops`");
    }
    foreach (['ops_db_srv' => ['ops_db_ver', '운영 DB 서버 SSH 접속 정보(암호화)'], 'cache_srv' => ['ops_db_srv', '캐시(redis) 서버 SSH 접속 정보(암호화)'], 'session_srv' => ['cache_srv', '세션(redis) 서버 SSH 접속 정보(암호화)']] as $col => [$after, $comment]) {
        if (!access_has_column($pdo, $col)) {
            add_column_if_missing($pdo, "ALTER TABLE `school_access` ADD COLUMN `{$col}` TEXT NULL COMMENT '{$comment}' AFTER `{$after}`");
        }
    }
    // 처음엔 제품명만 적는 80자 칸이었다. 괄호 안에 폴더·파일까지 적게 되면서 255자로 늘린다.
    // (로컬 시험용 SQLite 는 길이 정보가 없어 조회가 실패한다 — 길이 제한도 없으니 그냥 넘어간다.)
    try {
        $len = (int)$pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
                                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'school_access'
                                   AND COLUMN_NAME = 'ops_sso' LIMIT 1")->fetchColumn();
        if ($len > 0 && $len < 255) {
            $pdo->exec("ALTER TABLE `school_access` MODIFY `ops_sso` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '운영 SSO — 업체명 (실제 구현된 폴더 및 파일)'");
        }
    } catch (Throwable $e) {
    }

    // 접속 정보는 DB에 평문으로 두지 않는다.
    // ※ 반드시 맨 마지막이다. 위의 통합·판정 작업들(비고로 합치기, VPN 자동판정 등)은
    //   평문을 읽고 글자를 덧붙이므로, 먼저 암호화해 버리면 암호문에 이어 붙여 깨진다.
    //   값만 바뀌는 일이라 컬럼 존재로는 가늠할 수 없어서 '아직 평문인 행'만 골라 옮긴다.
    access_encrypt_secrets($pdo);

    return $pdo;
}

/**
 * 통합·이동으로 없어지는 칸들을 옮긴 뒤 DROP 한다.
 *   etc · 기타 · plink  → 비고(note)
 *   배포 계정           → 배포 방법(deploy)
 *   로그인 정보(구분없음) → 운영 비밀번호(login_ops). 계정이 같이 적혀 있으면 아이디도 분리.
 * 각각 "칸이 아직 있으면" 만 도므로 여러 번 실행해도 안전하다.
 */
function access_merge_dropped_cols(PDO $pdo) {
    // (1) 비고로 합치기
    foreach (['etc' => 'etc', 'extra' => '기타', 'plink' => 'plink'] as $col => $label) {
        if (!access_has_column($pdo, $col)) continue;
        $rows = $pdo->query("SELECT id, `$col` v, note FROM school_access WHERE `$col` IS NOT NULL AND `$col` <> ''")->fetchAll();
        if ($rows) {
            $st = $pdo->prepare("UPDATE school_access SET note=? WHERE id=?");
            foreach ($rows as $r) $st->execute([access_merge_note($r['note'], $label, $r['v']), $r['id']]);
        }
        $pdo->exec("ALTER TABLE `school_access` DROP COLUMN `$col`");
    }

    // (2) 배포 계정 → 배포 방법
    if (access_has_column($pdo, 'deploy_acct')) {
        $rows = $pdo->query("SELECT id, deploy_acct v, deploy FROM school_access WHERE deploy_acct IS NOT NULL AND deploy_acct <> ''")->fetchAll();
        if ($rows) {
            $st = $pdo->prepare("UPDATE school_access SET deploy=? WHERE id=?");
            foreach ($rows as $r) $st->execute([access_merge_note($r['deploy'], '배포 계정', $r['v']), $r['id']]);
        }
        $pdo->exec("ALTER TABLE `school_access` DROP COLUMN `deploy_acct`");
    }

    // (3) 로그인 정보(구분 없음) → 운영 비밀번호.
    //     암호화된 칸이라 풀었다가 다시 넣는다. 이미 운영 비번이 있으면 덮지 않고 이어 붙인다.
    if (access_has_column($pdo, 'login_info')) {
        $rows = $pdo->query("SELECT id, login_info, login_ops, login_ops_id FROM school_access
                             WHERE login_info IS NOT NULL AND login_info <> ''")->fetchAll();
        if ($rows) {
            $st = $pdo->prepare("UPDATE school_access SET login_ops_id=?, login_ops=? WHERE id=?");
            foreach ($rows as $r) {
                $info = access_dec($r['login_info']);
                if ($info === '') continue;
                $cur  = access_dec($r['login_ops']);
                $id   = (string)$r['login_ops_id'];
                if ($cur === '') {
                    // "csmsathena / 비번" 처럼 계정이 붙어 있으면 아이디를 떼어 낸다
                    $a  = access_split_account($info);
                    $id = $id !== '' ? $id : $a['id'];
                    $st->execute([$id, access_enc($a['pw']), $r['id']]);
                } else {
                    $st->execute([$id, access_enc($cur . "\n" . $info), $r['id']]);
                }
            }
        }
        $pdo->exec("ALTER TABLE `school_access` DROP COLUMN `login_info`");
    }
}

/**
 * 없앤 칸의 내용을 비고(note)에 라벨과 함께 덧붙인다.
 * 칸만 지우면 정보가 사라지므로 옮겨 담되, 어디서 온 값인지 알 수 있게 머리말을 단다.
 */
function access_merge_note($note, $label, $value) {
    $value = trim((string)$value);
    if ($value === '') return (string)$note;
    $block = "[{$label}]\n{$value}";
    $note  = trim((string)$note);
    return $note === '' ? $block : $note . "\n\n" . $block;
}

/** 컬럼의 기본값 (마이그레이션이 이미 돌았는지 판단하는 데 쓴다) */
function access_col_default(PDO $pdo, $col) {
    $st = $pdo->prepare("SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'school_access'
                           AND COLUMN_NAME = ? LIMIT 1");
    $st->execute([$col]);
    return (string)$st->fetchColumn();
}

function access_col_comment(PDO $pdo, $col) {
    $st = $pdo->prepare("SELECT COLUMN_COMMENT FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'school_access'
                           AND COLUMN_NAME = ? LIMIT 1");
    $st->execute([$col]);
    return (string)$st->fetchColumn();
}

function access_has_index(PDO $pdo, $name) {
    $st = $pdo->prepare("SELECT 1 FROM information_schema.STATISTICS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'school_access'
                           AND INDEX_NAME = ? LIMIT 1");
    $st->execute([$name]);
    return (bool)$st->fetchColumn();
}

function access_has_column(PDO $pdo, $col) {
    $st = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'school_access'
                           AND COLUMN_NAME = ? LIMIT 1");
    $st->execute([$col]);
    return (bool)$st->fetchColumn();
}

/**
 * vpn 컬럼을 새로 붙인 직후, 기존 행들의 VPN 프로그램을 본문에서 1회 자동 판정한다.
 * 어디까지나 초깃값이다 — 오탐/누락은 화면에서 고치면 되고, 판정 근거가 된 문장을
 * vpn_note 에 남겨서 사람이 바로 확인할 수 있게 한다.
 */
function access_backfill_vpn(PDO $pdo) {
    $rows = $pdo->query("SELECT * FROM school_access")->fetchAll();
    if (!$rows) return;
    $st = $pdo->prepare("UPDATE school_access SET vpn=?, vpn_note=? WHERE id=?");
    $pdo->beginTransaction();
    foreach ($rows as $r) {
        $d = access_detect_vpn($r);
        if ($d['vpn'] === '') continue;
        $st->execute([$d['vpn'], $d['vpn_note'], $r['id']]);
    }
    $pdo->commit();
}

/** 본문에서 찾을 VPN·접근제어 프로그램. 표기가 제각각이라(HIWARE/Hiware/하이웨어) 패턴 → 표준명. */
function access_vpn_programs() {
    return [
        'HIWARE'      => '/hiware|하이웨어/i',
        'FortiClient' => '/forti/i',
        'Citrix'      => '/citrix/i',
        'SecuwaySSL'  => '/secuway/i',
        'Arcon'       => '/arcon|아콘/i',
        'WinNGS'      => '/winngs/i',
    ];
}

/**
 * 엑셀 본문에서 "접속 전에 따로 실행해야 하는 프로그램"을 뽑는다.
 * 엑셀에는 VPN 전용 칸이 없고 비고·배포방법·DB 설명 안에 흩어져 있어서
 * (예: "VPN 사용(HIWARE)", "※ vpn 연결상태에서만 svn 연결 가능") 본문을 훑는다.
 * Arcon 은 엄밀히는 VPN 이 아니라 접근제어(PAM)지만, "먼저 켜야 접속된다"는 점이 같아 함께 잡는다.
 *
 * @return array ['vpn'=>'FortiClient, Arcon' 같은 프로그램명(없으면 ''), 'vpn_note'=>근거 문장들]
 */
function access_detect_vpn(array $row) {
    $srcs = ['note', 'etc', 'deploy', 'repo', 'dev_note', 'ops_note', 'dev_db', 'ops_db', 'haksa_db'];
    $hits = [];
    foreach ($srcs as $k) {
        foreach (explode("\n", (string)($row[$k] ?? '')) as $line) {
            $t = trim($line);
            if ($t === '') continue;
            if (preg_match('/vpn|forti|citrix|secuway|hiware|하이웨어|arcon|아콘|winngs/i', $t)) {
                $hits[$t] = true;   // 같은 문장이 여러 칸에 중복돼 있는 경우가 많아 키로 중복 제거
            }
        }
    }
    $hits = array_keys($hits);
    if (!$hits) return ['vpn' => '', 'vpn_note' => ''];

    $blob  = implode("\n", $hits);
    $names = [];
    foreach (access_vpn_programs() as $name => $re) {
        if (preg_match($re, $blob)) $names[] = $name;
    }
    // 제품명 없이 "vpn" 이라고만 적힌 곳도 많다(104문장) — 그때는 이름을 지어내지 않는다
    if (!$names) $names[] = 'VPN';

    return ['vpn' => implode(', ', $names), 'vpn_note' => implode("\n", array_slice($hits, 0, 8))];
}

/**
 * 테스트 서버 정보 형식 검사 — 두 줄(필요하면 세 줄)로 정해 둔 칸이다.
 *   1줄: 아이피[:포트]       예) 10.0.0.12:2222, 10.0.0.12
 *   2줄: 아이디 / 비밀번호   예) root / Zhtm&ahtm1
 *   3줄: 프로젝트 폴더 위치  예) /home/ubion/lms — 한 서버에서 여러 사이트를 돌릴 때만. 생략 가능
 * '--' 로 시작하는 줄은 주석이다 — 줄 수·형식 검사에서 빼고, 적은 자리 그대로 남긴다.
 * 주석만 있어도 된다(아직 서버를 모를 때 "-- 아이피 변경됨, 확인 필요" 같은 메모).
 * 비밀번호에 '/' 가 들어갈 수 있어서 첫 '/' 에서만 가른다. 빈 값은 그대로 통과(미입력).
 * 공백·줄바꿈을 정리한 값을 돌려주고, 형식이 틀리면 Exception.
 */
function access_norm_test_srv($v) {
    $v = trim(str_replace("\r", '', (string)$v));
    if ($v === '') return '';
    $all   = array_values(array_filter(array_map('trim', explode("\n", $v)), 'strlen'));
    $isNote = fn($l) => strncmp($l, '--', 2) === 0;
    $lines = array_values(array_filter($all, fn($l) => !$isNote($l)));
    if (!$lines) return implode("\n", $all);   // 주석만
    $form  = '테스트 서버 정보는 두 줄로 적어 주세요 — 1줄: 아이피:포트(포트 생략 가능), 2줄: 아이디 / 비밀번호'
           . ' (한 서버에 여러 사이트면 3줄: 프로젝트 폴더 위치, 메모는 -- 로 시작)';
    if (count($lines) < 2 || count($lines) > 3) throw new Exception($form);

    if (!preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})(?:\s*:\s*(\d{1,5}))?$/', $lines[0], $m)) {
        throw new Exception('첫 줄의 아이피 형식이 맞지 않습니다: ' . $lines[0] . ' (예: 10.0.0.12:22)');
    }
    foreach (explode('.', $m[1]) as $o) {
        if ((int)$o > 255) throw new Exception('아이피 범위를 벗어났습니다: ' . $m[1]);
    }
    $port = $m[2] ?? '';
    if ($port !== '' && ((int)$port < 1 || (int)$port > 65535)) {
        throw new Exception('포트 범위를 벗어났습니다(1~65535): ' . $port);
    }

    if (!preg_match('#^([^/\s]+)\s*/\s*(.+)$#', $lines[1], $a)) {
        throw new Exception('둘째 줄은 "아이디 / 비밀번호" 형식이어야 합니다.');
    }
    // 폴더 위치는 경로처럼 생긴 것만 받는다 — 메모가 섞여 들어오는 걸 막는다
    $dir = $lines[2] ?? '';
    if ($dir !== '' && !preg_match('#^(?:/|~|[A-Za-z]:[\\\\/])#', $dir)) {
        throw new Exception('셋째 줄은 프로젝트 폴더 위치입니다. 경로로 적어 주세요: ' . $dir
                            . ' (예: /home/ubion/lms, 메모라면 -- 로 시작)');
    }
    $norm = array_filter([$m[1] . ($port !== '' ? ':' . (int)$port : ''), $a[1] . ' / ' . $a[2], $dir], 'strlen');
    // 주석 줄은 제자리에 두고, 나머지 줄만 정리한 값으로 바꿔 끼운다
    $out = [];
    foreach ($all as $l) $out[] = $isNote($l) ? $l : array_shift($norm);
    return implode("\n", $out);
}

/**
 * 저장된 테스트 서버 정보(access_norm_test_srv() 형식)를 칸별로 나눈다 — 외부 API 용.
 * 이미 저장된 값을 읽기만 하므로 형식이 틀려도 예외를 던지지 않고 읽히는 칸만 채운다.
 * '--' 주석 줄은 버린다. 포트가 없으면 null(호출 쪽이 22 등 기본값을 정한다).
 */
function access_parse_test_srv($v) {
    $out = ['ip' => '', 'port' => null, 'username' => '', 'password' => '', 'project_root' => ''];
    $lines = array_values(array_filter(
        array_map('trim', explode("\n", str_replace("\r", '', (string)$v))),
        fn($l) => $l !== '' && strncmp($l, '--', 2) !== 0
    ));
    if (isset($lines[0]) && preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})(?:\s*:\s*(\d{1,5}))?$/', $lines[0], $m)) {
        $out['ip']   = $m[1];
        $out['port'] = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null;
    }
    if (isset($lines[1]) && preg_match('#^([^/\s]+)\s*/\s*(.+)$#', $lines[1], $a)) {   // 비밀번호의 '/' 는 살린다
        $out['username'] = $a[1];
        $out['password'] = $a[2];
    }
    if (isset($lines[2]) && preg_match('#^(?:/|~|[A-Za-z]:[\\\\/])#', $lines[2])) {
        $out['project_root'] = $lines[2];
    }
    return $out;
}

/**
 * 서버 SSH 접속 정보를 표준 형식으로 정리한다.
 * @param string $v 입력값
 * @param string $label 칸 이름
 * @return string
 * @throws Exception 형식이 틀린 입력값
 */
function access_norm_ssh_srv($v, $label) {
    $v = trim(str_replace("\r", '', (string)$v));
    if ($v === '') return '';
    $all = array_values(array_filter(array_map('trim', explode("\n", $v)), 'strlen'));
    $isNote = fn($l) => strncmp($l, '--', 2) === 0;
    $lines = array_values(array_filter($all, fn($l) => !$isNote($l)));
    if (!$lines) return implode("\n", $all);
    if (count($lines) !== 2) {
        throw new Exception($label . ' 정보는 두 줄로 적어 주세요 — 1줄: 아이피:포트(포트 생략 가능), 2줄: 아이디 / 비밀번호 (메모는 -- 로 시작)');
    }
    if (!preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})(?:\s*:\s*(\d{1,5}))?$/', $lines[0], $m)) {
        throw new Exception($label . ' 첫 줄의 아이피 형식이 맞지 않습니다: ' . $lines[0] . ' (예: 10.0.0.12:22)');
    }
    foreach (explode('.', $m[1]) as $o) {
        if ((int)$o > 255) throw new Exception($label . ' 아이피 범위를 벗어났습니다: ' . $m[1]);
    }
    $port = $m[2] ?? '';
    if ($port !== '' && ((int)$port < 1 || (int)$port > 65535)) {
        throw new Exception($label . ' 포트 범위를 벗어났습니다(1~65535): ' . $port);
    }
    if (!preg_match('#^([^/\s]+)\s*/\s*(.+)$#', $lines[1], $a)) {
        throw new Exception($label . ' 둘째 줄은 "아이디 / 비밀번호" 형식이어야 합니다.');
    }
    $norm = [$m[1] . ($port !== '' ? ':' . (int)$port : ''), $a[1] . ' / ' . $a[2]];
    $out = [];
    foreach ($all as $l) $out[] = $isNote($l) ? $l : array_shift($norm);
    return implode("\n", $out);
}

/**
 * 저장된 계정 글에서 아이디와 비밀번호를 꺼낸다.
 * @param string $v 저장된 값
 * @return array{username: string, password: string}
 */
function access_parse_account($v) {
    foreach (explode("\n", str_replace("\r", '', (string)$v)) as $l) {
        if (strncmp(trim($l), '--', 2) !== 0 && preg_match('#^\s*([^/\s]+)\s*/\s*(.+?)\s*$#', $l, $a)) {
            return ['username' => $a[1], 'password' => $a[2]];
        }
    }
    return ['username' => '', 'password' => ''];
}

/* ─────────── 운영 서버 SSH 접속 정보(ops_srv) ───────────
 * 테스트 서버에서 운영 서버로 들어갈 때 쓰는 계정이다. 운영 서버는 여러 대이고 비밀번호가 서버마다
 * 다른 곳이 있어서 한 칸에 줄 단위로 적는다.
 *   아이디 / 비밀번호            모든 운영 서버 공통(첫 줄만 공통 계정으로 본다)
 *   서버 = 아이디 / 비밀번호     그 서버만. 서버는 ssh 별칭(ksulxp-web1)이나 아이피[:포트]
 *   -- 로 시작하는 줄            주석
 * 그 밖의 줄은 예전에 자유롭게 적어 둔 글이라 손대지 않고 그대로 둔다.
 */
const ACCESS_OPS_SRV_ONE = '#^([A-Za-z0-9][A-Za-z0-9._:\-]*)\s*=\s*([^/\s=]+)\s*/\s*(.+)$#';
const ACCESS_OPS_SRV_ALL = '#^([^/\s=]+)\s*/\s*(.+)$#';

/**
 * ops_srv 를 줄 단위로 나눈다. 빈 줄은 버린다.
 * @param string $v 저장된 값
 * @return array<int, array{kind: string, text: string, server?: string, username?: string, password?: string}>
 *         kind: all(공통 계정) · one(서버별 계정) · note(주석) · text(그 밖의 글)
 */
function access_ops_srv_lines($v) {
    $out = [];
    $hasAll = false;
    foreach (explode("\n", str_replace("\r", '', (string)$v)) as $l) {
        $t = trim($l);
        if ($t === '') continue;
        if (strncmp($t, '--', 2) === 0) {
            $out[] = ['kind' => 'note', 'text' => $t];
        } elseif (preg_match(ACCESS_OPS_SRV_ONE, $t, $m)) {
            $out[] = ['kind' => 'one', 'text' => $t, 'server' => $m[1], 'username' => $m[2], 'password' => $m[3]];
        } elseif (!$hasAll && preg_match(ACCESS_OPS_SRV_ALL, $t, $m)) {
            $hasAll = true;
            $out[] = ['kind' => 'all', 'text' => $t, 'username' => $m[1], 'password' => $m[2]];
        } else {
            $out[] = ['kind' => 'text', 'text' => $t];
        }
    }
    return $out;
}

/** access_ops_srv_lines() 의 결과를 저장할 글로 되돌린다(계정 줄은 띄어쓰기를 맞춘다) */
function access_ops_srv_join(array $lines) {
    $out = [];
    foreach ($lines as $l) {
        if ($l['kind'] === 'one') $out[] = $l['server'] . ' = ' . $l['username'] . ' / ' . $l['password'];
        elseif ($l['kind'] === 'all') $out[] = $l['username'] . ' / ' . $l['password'];
        else $out[] = $l['text'];
    }
    return implode("\n", $out);
}

/**
 * ops_srv 저장 전 정리 — 계정 줄의 띄어쓰기를 맞추고, 같은 서버를 두 번 적었으면 거절한다.
 * @throws Exception 같은 서버가 두 줄
 */
function access_norm_ops_srv($v) {
    $lines = access_ops_srv_lines($v);
    $seen = [];
    foreach ($lines as $l) {
        if ($l['kind'] !== 'one') continue;
        $k = strtolower($l['server']);
        if (isset($seen[$k])) throw new Exception('운영 서버 SSH 접속 정보에 같은 서버가 두 번 적혀 있습니다: ' . $l['server']);
        $seen[$k] = true;
    }
    return access_ops_srv_join($lines);
}

/**
 * ops_srv 를 공통 계정과 서버별 계정으로 나눈다 — 외부 API 용.
 * @return array{username: string, password: string, servers: array<int, array{server: string, username: string, password: string}>}
 */
function access_parse_ops_srv($v) {
    $out = ['username' => '', 'password' => '', 'servers' => []];
    foreach (access_ops_srv_lines($v) as $l) {
        if ($l['kind'] === 'all') {
            $out['username'] = $l['username'];
            $out['password'] = $l['password'];
        } elseif ($l['kind'] === 'one') {
            $out['servers'][] = ['server' => $l['server'], 'username' => $l['username'], 'password' => $l['password']];
        }
    }
    return $out;
}

/**
 * 저장된 서버 SSH 접속 정보를 항목별로 나눈다.
 * @param string $v 저장된 값
 * @return array{ip: string, port: int|null, username: string, password: string}
 */
function access_parse_ssh_srv($v) {
    $p = access_parse_test_srv($v);
    unset($p['project_root']);
    return $p;
}

/**
 * 배포 방법·비고 본문에서 테스트 서버 접속 정보를 찾아 기본값을 만든다.
 * 엑셀에 자유 서술로 적힌 것이라 확실한 모양만 집는다 — 엉뚱한 서버를 넣느니 비워 두는 게 낫다.
 *
 *   집는 것  아이피[:포트] 줄 + 같은 줄이나 다음 줄의 "아이디 / 비밀번호"
 *            ssh 표기(ubion@아이피 -p 포트)면 계정은 @ 앞, 비밀번호는 "/ 비번"·"(비번)"·
 *            다음 줄 "pw : 비번" 또는 다음 줄에 비번만 적힌 것
 *   버리는 것 URL 속 아이피(Hiware 등 웹 콘솔), 한 줄에 아이피가 여럿(plink 터널·hosts),
 *            127.x, 3389(원격데스크톱)
 *   미루는 것 아이피 줄이나 바로 윗줄에 VPN·게이트웨이·원격접속·운영·DB·중계·bastion·웹서버·PC
 *            가 적힌 것(테스트 서버가 아닐 가능성이 크다). 아이피 줄 자체에 dev/개발 표시가
 *            있으면 윗줄 말은 보지 않는다.
 *   고르는 것 ① svn/git 주소의 호스트와 같은 아이피 — 테스트(개발) 서버에 저장소가 있는
 *            경우가 대부분이라 가장 믿을 만하다. 이때는 위의 '미루는 것'도 받는다.
 *            ② 개발/dev/test/형상관리/베타 표시가 붙은 것 ③ 배포 방법 → 비고 순서로 첫 번째
 * 반환은 access_norm_test_srv() 를 거친 값, 못 찾으면 ''.
 */
function access_guess_test_srv($deploy, $note, $repo = '') {
    $cands = [];
    foreach ([$deploy, $note] as $src) {
        foreach (access_test_srv_candidates(access_rich_text($src)) as $c) $cands[] = $c;
    }
    $host = access_repo_host($repo);
    if ($host !== '') {
        foreach ($cands as $c) if ($c['ip'] === $host) return $c['val'];
    }
    $ok = array_values(array_filter($cands, fn($c) => !$c['doubt']));
    foreach ($ok as $c) if ($c['dev']) return $c['val'];
    return $ok ? $ok[0]['val'] : '';
}

/** svn/git 주소의 호스트가 아이피면 그 아이피. 도메인이거나 127.x(plink 터널 경유)면 ''. */
function access_repo_host($repo) {
    if (!preg_match('#[a-z+]+://(?:[^@/\s]+@)?(\d{1,3}(?:\.\d{1,3}){3})(?![\d.])#i', (string)$repo, $m)) return '';
    return strncmp($m[1], '127.', 4) === 0 ? '' : $m[1];
}

/** 비어 있는 테스트 서버 정보만 채운다(이미 적어 둔 값은 그대로). 채운 건수를 돌려준다. */
function access_backfill_test_srv(PDO $pdo) {
    $rows = $pdo->query("SELECT id, repo, deploy, note, test_srv FROM school_access")->fetchAll();
    if (!$rows) return 0;
    $st = $pdo->prepare("UPDATE school_access SET test_srv=? WHERE id=?");
    $n = 0;
    $pdo->beginTransaction();
    foreach ($rows as $r) {
        if (trim(access_dec($r['test_srv'])) !== '') continue;
        $g = access_guess_test_srv(access_dec($r['deploy']), access_dec($r['note']), $r['repo']);
        if ($g === '') continue;
        $st->execute([access_enc($g), $r['id']]);
        $n++;
    }
    $pdo->commit();
    return $n;
}

/** 본문 한 덩어리에서 테스트 서버 후보들을 순서대로 뽑는다 — access_guess_test_srv() 참고 */
function access_test_srv_candidates($text) {
    // /u 에서는 \b 가 한글도 글자로 봐서 '개발PC' 의 PC 를 못 잡는다 — 영문 경계를 직접 건다
    $doubt = '/vpn|forti|게이트웨이|gateway|원격\s*(?:데스크|접속)|rdp|운영|(?<![a-z])(?:db|pc|url)(?![a-z])|디비|oracle|오라클|mysql|중계|bastion|웹서버/iu';
    $isDev = '/개발|dev|test|테스트|형상관리|베타|beta/iu';
    // 다음 줄의 "아이디 / 비번". 앞에 붙는 "- 계정 :", "계정은", "Shell 접속 :", "ssh " 같은 말은 건너뛴다
    $pairNext = '/^[\s(\-•·*]*(?:(?:ssh|sftp)\s+)?(?:[^\x00-\x7F]+[\s:：]*)*(?:shell\s*접속\s*[:：]\s*)?'
              . '([A-Za-z0-9_][A-Za-z0-9._@-]*)\s*\/{1,2}\s*(\S+)/iu';
    // 아이피 바로 뒤에 같은 줄로 이어 적은 "아이디 / 비번"
    $pairSame = '/^[\s\])(:\-]*([A-Za-z0-9_][A-Za-z0-9._@-]*)\s*\/{1,2}\s*(\S+)/u';
    $notId = ['id', 'pw', 'ip', 'cd', 'ls', 'su', 'sudo', 'vi', 'cat', 'tail', 'sh', 'bash', 'ssh', 'scp', 'sftp', 'home'];

    $lines = array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", '', (string)$text))), 'strlen'));
    $out = [];
    foreach ($lines as $i => $ln) {
        if (!preg_match_all('/(?<![\d.])(\d{1,3}(?:\.\d{1,3}){3})(?![\d.])/', $ln, $m, PREG_OFFSET_CAPTURE)) continue;
        if (count(array_unique(array_column($m[1], 0))) !== 1) continue;
        [$ip, $at] = $m[1][0];
        $before = substr($ln, 0, $at);
        $after  = substr($ln, $at + strlen($ip));
        if (strncmp($ip, '127.', 4) === 0) continue;
        if (preg_match('#\w+://\S*$#', $before)) continue;            // URL 안의 아이피

        $port = '';
        if (preg_match('/^\s*:\s*(\d{1,5})(?!\d)/', $after, $pm)) {
            $port  = $pm[1];
            $after = substr($after, strlen($pm[0]));
        } elseif (preg_match('/(?:^|\s)-[pP]\s*(\d{1,5})(?!\d)/', $ln, $pm)) {
            $port = $pm[1];
        }
        if ($port === '3389') continue;

        $user = preg_match('/([A-Za-z0-9_][A-Za-z0-9._-]*)@$/', $before, $um) ? $um[1] : '';
        $next = $lines[$i + 1] ?? '';
        $id = $pw = '';
        if ($user !== '') {
            if (preg_match('#^\s*(?:-[pP]\s*\d+\s*)?/\s*(\S+)#', $after, $sm)
                || preg_match('/^\s*(?:-[pP]\s*\d+\s*)?\(\s*([^\s)]+)\s*\)/', $after, $sm)) {
                [$id, $pw] = [$user, $sm[1]];
            } elseif (preg_match('/^(?:pw|pass(?:word)?|비번|비밀번호)\s*[:：]\s*(\S+)/iu', $next, $sm)) {
                [$id, $pw] = [$user, $sm[1]];
            } elseif (preg_match($pairNext, $next, $sm)) {
                if ($sm[1] === $user) [$id, $pw] = [$sm[1], $sm[2]];
            } elseif (preg_match('~^[^\s\[(\-/#]\S*$~u', $next)) {
                [$id, $pw] = [$user, $next];                          // 다음 줄에 비번만
            }
        } elseif (preg_match($pairSame, $after, $sm)) {
            [$id, $pw] = [$sm[1], $sm[2]];
        } elseif (preg_match($pairNext, $next, $sm)) {
            [$id, $pw] = [$sm[1], $sm[2]];
        }
        if ($pw === '' || in_array(strtolower($id), $notId, true)) continue;
        if (strpos($ln . $next, '(') !== false) $pw = rtrim($pw, '),');   // "( ubion / 비번 )" 의 닫는 괄호

        try {
            $val = access_norm_test_srv($ip . ($port !== '' ? ':' . $port : '') . "\n" . $id . ' / ' . $pw);
        } catch (Exception $e) {
            continue;
        }
        $head    = $lines[$i - 1] ?? '';                              // 바로 윗줄 = 머리말
        $devLine = (bool)preg_match($isDev, $ln);
        $out[] = [
            'ip'    => $ip,
            'val'   => $val,
            'dev'   => $devLine || preg_match($isDev, $head),
            'doubt' => preg_match($doubt, $ln) || (!$devLine && preg_match($doubt, $head)),
        ];
    }
    return $out;
}

/** Editor.js 로 저장된 칸(블록 JSON)을 평문으로. JSON 이 아니면(엑셀에서 온 값) 그대로. */
function access_rich_text($v) {
    $v = (string)$v;
    $j = json_decode($v, true);
    if (!is_array($j) || !isset($j['blocks']) || !is_array($j['blocks'])) return $v;
    $out = [];
    $items = function ($list) use (&$items, &$out) {
        foreach ((array)$list as $it) {
            if (is_array($it)) {
                $out[] = (string)($it['content'] ?? '');
                $items($it['items'] ?? []);
            } else {
                $out[] = (string)$it;
            }
        }
    };
    foreach ($j['blocks'] as $b) {
        $d = $b['data'] ?? [];
        if (isset($d['text'])) $out[] = (string)$d['text'];
        if (isset($d['items'])) $items($d['items']);
    }
    $t = preg_replace('#<br\s*/?>#i', "\n", implode("\n", $out));
    $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return str_replace("\u{00A0}", ' ', $t);
}

/* ─────────── 비밀번호 암·복호화 ───────────
 * 화면에 복사 버튼이 있어야 하므로 되돌릴 수 있는 방식이어야 한다. 포털이 슬랙 토큰에 쓰는
 * 것과 같은 AES-256-GCM + config.php 의 'key'(config.local.php 에서 1회 자동 생성)를 쓴다.
 * auth.php 의 enc_token()/dec_token() 을 그대로 부르지 않는 이유는 그 파일이 include 시점에
 * 세션을 여는데, 가져오기 스크립트는 CLI 로도 돌기 때문이다.
 *
 * 저장 형태는 'enc:v1:<base64(iv|tag|cipher)>'. 접두사가 붙은 값만 암호문으로 보고, 없으면
 * 아직 안 옮긴 평문으로 보고 그대로 돌려준다 — 마이그레이션이 멱등해진다.
 */
function access_secret_cols() {
    // 비밀번호뿐 아니라 서버·DB 접속 정보가 통째로 들어가는 칸까지 모두 암호화한다.
    // 화면에 뿌릴 때 API 가 풀어서 내려보내므로 쓰는 쪽은 달라지는 게 없다.
    return ['login_ops', 'login_dev', 'dev_db', 'ops_db', 'haksa_db', 'note', 'deploy', 'test_srv', 'ops_srv', 'ops_db_srv', 'cache_srv', 'session_srv'];
}

function access_key() {
    static $key = null;
    if ($key === null) {
        $cfg = require __DIR__ . '/../config.php';
        $key = base64_decode($cfg['key']);
    }
    return $key;
}

function access_is_enc($v) {
    return strncmp((string)$v, 'enc:v1:', 7) === 0;
}

function access_enc($plain) {
    $plain = (string)$plain;
    if ($plain === '' || access_is_enc($plain)) return $plain;
    $iv  = random_bytes(12);
    $tag = '';
    $c   = openssl_encrypt($plain, 'aes-256-gcm', access_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($c === false) throw new RuntimeException('비밀번호 암호화에 실패했습니다.');
    return 'enc:v1:' . base64_encode($iv . $tag . $c);
}

function access_dec($v) {
    $v = (string)$v;
    if (!access_is_enc($v)) return $v;          // 아직 안 옮긴 평문
    $raw = base64_decode(substr($v, 7), true);
    if ($raw === false || strlen($raw) < 29) return '';
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', access_key(), OPENSSL_RAW_DATA,
                         substr($raw, 0, 12), substr($raw, 12, 16));
    return $p === false ? '' : $p;              // 키가 바뀌었으면 빈 값(원문을 흘리지 않는다)
}

/** 아직 평문으로 남아 있는 비밀번호만 골라 암호화한다 */
function access_encrypt_secrets(PDO $pdo) {
    $cols  = access_secret_cols();
    $sel   = implode(',', array_map(fn($c) => "`$c`", $cols));
    $where = implode(' OR ', array_map(fn($c) => "(`$c` IS NOT NULL AND `$c` <> '' AND `$c` NOT LIKE 'enc:v1:%')", $cols));
    $rows  = $pdo->query("SELECT id, {$sel} FROM school_access WHERE {$where}")->fetchAll();
    if (!$rows) return;

    $set = implode(',', array_map(fn($c) => "`$c`=?", $cols));
    $st  = $pdo->prepare("UPDATE school_access SET {$set} WHERE id=?");
    $pdo->beginTransaction();
    foreach ($rows as $r) {
        $vals = [];
        foreach ($cols as $c) $vals[] = access_enc($r[$c]);
        $st->execute(array_merge($vals, [$r['id']]));
    }
    $pdo->commit();
}

/**
 * repo 칸 앞머리의 "git :" 라벨을 떼고 주소만 남긴다.
 * 엑셀에 `git : https://…/ubgit/xxx.git` 처럼 적힌 게 10건 있는데, 라벨이 붙어 있으면
 * 그대로 복사했을 때 못 쓴다. 종류는 화면의 svn/git 칩이 따로 보여 주므로 라벨은 필요 없다.
 * (주소가 뒤따를 때만 뗀다 — "Git 사용" 같은 설명문은 건드리지 않는다.)
 */
function access_strip_repo_label($raw) {
    $out = [];
    foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", (string)$raw)) as $line) {
        $out[] = preg_replace('~^\s*git\s*[:：]\s*(?=[a-z][a-z0-9+.-]*://)~i', '', $line);
    }
    return implode("\n", $out);
}

/** 이미 저장된 행들 중 라벨이 남아 있는 것만 골라 한 번 정리한다 */
function access_clean_repo_labels(PDO $pdo) {
    $rows = $pdo->query("SELECT id, repo FROM school_access
                         WHERE repo REGEXP '(^|[[:space:]])git[[:space:]]*:'")->fetchAll();
    if (!$rows) return;
    $st = $pdo->prepare("UPDATE school_access SET repo=? WHERE id=?");
    foreach ($rows as $r) {
        $fixed = access_strip_repo_label($r['repo']);
        if ($fixed !== $r['repo']) $st->execute([$fixed, $r['id']]);
    }
}

/** login_*_id 컬럼을 새로 붙인 직후, 기존 값에서 계정 ID를 1회 떼어 낸다 */
function access_backfill_account(PDO $pdo) {
    $rows = $pdo->query("SELECT id, login_ops, login_dev FROM school_access
                         WHERE login_ops <> '' OR login_dev <> ''")->fetchAll();
    if (!$rows) return;
    $st = $pdo->prepare("UPDATE school_access SET login_ops_id=?, login_ops=?, login_dev_id=?, login_dev=? WHERE id=?");
    $pdo->beginTransaction();
    foreach ($rows as $r) {
        $o = access_split_account($r['login_ops']);
        $d = access_split_account($r['login_dev']);
        if ($o['id'] === '' && $d['id'] === '') continue;
        $st->execute([$o['id'], $o['pw'], $d['id'], $d['pw'], $r['id']]);
    }
    $pdo->commit();
}

/**
 * "csmsathena / Zhtm&ahtm1" 처럼 계정과 비밀번호가 한 칸에 붙어 있는 값을 가른다.
 * 복사 버튼이 비밀번호 칸에 그대로 붙여 넣을 값을 줘야 해서 비밀번호만 login_ops/login_dev 에
 * 남기고, 계정은 login_ops_id/login_dev_id 로 뺀다. 대부분 csmsathena(65) · admin(13) 이지만
 * obj007 · geladmin · manager 같은 고유 계정이 9건 있어 버리지 않는다.
 *
 * 여러 줄짜리 값은 설명이 섞인 것이라 건드리지 않는다. 왼쪽은 아이디로 쓸 만한 글자
 * (영숫자 . _ @ -)만 허용해서 '&' '!' '%' 가 든 비밀번호를 아이디로 오인하지 않게 한다.
 *
 * @return array ['id'=>계정(없으면 ''), 'pw'=>비밀번호]
 */
function access_split_account($val) {
    $val = trim((string)$val);
    if ($val === '' || strpos($val, "\n") !== false) return ['id' => '', 'pw' => $val];
    // "아이디 / 비번" · "아이디 // 비번" 둘 다 쓰인다
    if (preg_match('~^([A-Za-z0-9._@-]{2,30})\s*/{1,2}\s*(\S.*)$~', $val, $m)) {
        return ['id' => $m[1], 'pw' => trim($m[2])];
    }
    return ['id' => '', 'pw' => $val];
}

/** login_ops/login_dev 컬럼을 새로 붙인 직후, 기존 login_info 원문을 갈라 채운다 */
function access_backfill_login(PDO $pdo) {
    $rows = $pdo->query("SELECT id, login_info FROM school_access WHERE login_info <> ''")->fetchAll();
    if (!$rows) return;
    $st = $pdo->prepare("UPDATE school_access
                         SET login_ops_id=?, login_ops=?, login_dev_id=?, login_dev=?, login_info=? WHERE id=?");
    $pdo->beginTransaction();
    foreach ($rows as $r) {
        $s = access_split_login($r['login_info']);
        if ($s['dev'] === '' && $s['ops'] === '') continue;   // 못 가른 건 원문 그대로 둔다
        $o = access_split_account($s['ops']);
        $d = access_split_account($s['dev']);
        $st->execute([$o['id'], $o['pw'], $d['id'], $d['pw'], $s['rest'], $r['id']]);
    }
    $pdo->commit();
}

/**
 * '로그인 정보' 원문을 운영/테스트로 가른다. (화면의 '테스트' = 엑셀의 '개발')
 *
 * 엑셀 255건을 훑어보면 형태가 셋뿐이다.
 *   1) 줄 앞 라벨   "개발 : Zhtm&ahtm1" ⏎ "운영 : Csms@..."     162건
 *   2) 줄 뒤 라벨   "csmsathena / Zhtm&ahtm1 (개발)"
 *   3) 라벨 없이 2줄 "Zhtm&ahtm1" ⏎ "Csms@21GjjN"               16건 — 앞이 테스트, 뒤가 운영
 * 나머지(라벨 없는 한 줄 75건 등)는 어느 쪽인지 단정할 수 없어 가르지 않고 원문에 남긴다.
 * 비어 있지 않은 줄은 반드시 셋 중 한 곳에 들어가므로 내용이 사라지지 않는다.
 *
 * @return array ['dev'=>테스트, 'ops'=>운영, 'rest'=>가르지 못한 나머지]
 */
function access_split_login($raw) {
    $raw = trim(str_replace(["\r\n", "\r"], "\n", (string)$raw));
    if ($raw === '') return ['dev' => '', 'ops' => '', 'rest' => ''];

    $buf = ['dev' => [], 'ops' => [], 'rest' => []];
    $cur = 'rest';   // 라벨이 나오기 전 줄들("ID : admin" 같은 머리말)은 나머지로
    foreach (explode("\n", $raw) as $line) {
        $t = trim($line);
        if ($t === '') continue;

        if (preg_match('/^(?:개발|테스트|dev)\s*(?:서버|사이트)?\s*[:：]\s*(.*)$/iu', $t, $m)) {
            $cur = 'dev'; $t = trim($m[1]);
        } elseif (preg_match('/^(?:운영|운용|oper\w*)\s*(?:서버|사이트)?\s*[:：]\s*(.*)$/iu', $t, $m)) {
            $cur = 'ops'; $t = trim($m[1]);
        } elseif (preg_match('/^(.*\S)\s*[（(]\s*(개발|테스트|운영|운용)\s*[)）]$/u', $t, $m)) {
            $cur = ($m[2] === '운영' || $m[2] === '운용') ? 'ops' : 'dev';
            $t = trim($m[1]);
        }
        if ($t !== '') $buf[$cur][] = $t;
    }

    // 라벨이 하나도 없는데 딱 두 줄이면 관례상 (테스트, 운영) 순이다
    if (!$buf['dev'] && !$buf['ops'] && count($buf['rest']) === 2) {
        $buf = ['dev' => [$buf['rest'][0]], 'ops' => [$buf['rest'][1]], 'rest' => []];
    }
    return [
        'dev'  => implode("\n", $buf['dev']),
        'ops'  => implode("\n", $buf['ops']),
        'rest' => implode("\n", $buf['rest']),
    ];
}

/**
 * 운영 서버 대수 정리 — 빈 칸(모름) 또는 1~999. "2대" 처럼 적어도 숫자만 남긴다.
 * 형식이 틀리면 화면에 보여 줄 문장으로 예외를 던진다.
 */
function access_norm_count($v) {
    $v = trim((string)$v);
    if ($v === '') return '';
    if (!preg_match('/^(\d{1,3})\s*대?$/u', $v, $m) || (int)$m[1] < 1) {
        throw new Exception('운영 서버 대수는 숫자로 입력하세요. 예) 2');
    }
    return (string)(int)$m[1];
}

/**
 * SSO 제품명 표기 맞추기 — 같은 제품이 'KSign' · 'ksign' · 'K Sign' 처럼 갈려 필터 후보가
 * 여럿 생기지 않게, 다른 학교에 이미 적힌 표기가 있으면 그 표기로 바꿔 저장한다.
 * 대소문자·공백만 다른 것을 같은 제품으로 본다. 표기가 여럿이면 가장 많이 쓰인 쪽을 따른다.
 * 쉼표로 여럿 적으면 하나하나 맞추고, 같은 제품이 두 번 나오면 하나만 남긴다.
 * $exceptId(지금 고치는 행)는 기준에서 뺀다 — 그 제품을 쓰는 곳이 여기뿐이면 표기를 고칠 수 있게.
 *
 * 값의 형태는 '업체명 (실제 구현된 폴더 및 파일)' 이다 — 케이사인 (ksign).
 * 제품을 가르는 건 괄호 앞 업체명뿐이라 그쪽만 맞추고, 괄호 안은 대학마다 다른 값이므로 적은 대로 둔다.
 * 괄호 안에 쉼표로 파일을 여럿 적을 수 있어서, 제품을 나누는 쉼표는 괄호 밖의 것만 본다.
 */
function access_norm_sso(PDO $pdo, $v, $exceptId = 0) {
    $norm  = fn($s) => mb_strtolower(preg_replace('/\s+/u', '', $s), 'UTF-8');
    $parts = array_values(array_filter(array_map(
        fn($s) => trim(preg_replace('/\s+/u', ' ', $s)), access_sso_parts($v)), 'strlen'));
    if (!$parts) return '';

    $cnt = [];   // 정규화 키 => [표기 => 쓰인 횟수]
    $st = $pdo->prepare("SELECT ops_sso FROM school_access WHERE ops_sso <> '' AND id <> ?");
    $st->execute([(int)$exceptId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $row) {
        foreach (access_sso_parts($row) as $p) {
            $p = trim(access_sso_split($p)[0]);
            if ($p === '') continue;
            $k = $norm($p);
            $cnt[$k][$p] = ($cnt[$k][$p] ?? 0) + 1;
        }
    }

    $out = [];
    foreach ($parts as $p) {
        [$base, $custom] = access_sso_split($p);
        $k = $norm($base);
        if (isset($cnt[$k])) {
            arsort($cnt[$k]);
            $base = (string)array_key_first($cnt[$k]);
        }
        $p = $base . ($custom !== '' ? ' (' . $custom . ')' : '');
        $out[$norm($p)] = $out[$norm($p)] ?? $p;
    }
    return implode(', ', $out);
}

/** 쉼표로 여러 제품을 나눈다 — 괄호 안의 쉼표(파일 나열)는 나누지 않는다 */
function access_sso_parts($v) {
    return preg_split('/,(?![^(（]*[)）])/u', (string)$v) ?: [];
}

/** 'KSign (sso)' → ['KSign', 'sso']. 괄호가 없으면 ['KSign', '']. 괄호 앞이 업체명이다. */
function access_sso_split($p) {
    $p = trim((string)$p);
    if (preg_match('/^([^(（]*)[(（]\s*(.*?)\s*[)）]?$/u', $p, $m) && trim($m[1]) !== '') {
        return [trim($m[1]), $m[2]];
    }
    return [$p, ''];
}

/** school_access 에서 사용자가 편집할 수 있는 컬럼 (school_id/sort_no 는 제외) */
function access_cols() {
    return ['os','ops_os','ops_cnt','opened','vpn','vpn_note','repo','test_srv','deploy','note',
            'login_dev_id','login_dev','dev_note','dev_db','dev_db_ver',
            'login_ops_id','login_ops','ops_srv','ops_sso','ops_note','ops_db','ops_db_ver','ops_db_srv','cache_srv','session_srv','haksa_db'];
}

/**
 * 화면 구성 — 공통 / 테스트 서버 / 운영 서버 세 묶음.
 * 상세 패널과 편집 폼이 같은 정의를 쓰므로 여기만 고치면 양쪽이 함께 바뀐다.
 *
 *   type  input=한 줄, pw=가림(눈 아이콘), rich=Editor.js(굵기·색·취소선·목록)
 *   copy  1이면 값 옆에 복사 버튼
 *   num   1이면 숫자 칸(휴대폰에서 숫자 자판). 값 검사는 access_api.php 가 한다.
 *   hint  입력칸 아래에 늘 보이는 안내 문구(줄바꿈 가능). placeholder 와 달리 값을 채워도 남는다.
 *   suggest 1이면 이미 입력된 값들을 자동 완성 후보(datalist)로 띄운다. 후보는 화면이 만든다.
 *   rows  area 의 줄 수(기본 3). placeholder 가 그보다 길면 늘려야 안내가 잘리지 않는다.
 *   check 켬/끔 체크 (학교명 옆 '사용' = schools.active)
 * 'master' => 1 은 schools 값이라는 표시다(학교명·사용 여부). 상세에서 고치면 schools 를 고치고,
 * 추가/수정 모달에서는 위쪽 '학교 정보' 묶음이 따로 다루므로 빠진다.
 * 'in' => 'name' 처럼 쓰면 상세 화면에서 그 칸 오른쪽에 붙는다 — 컬럼은 따로고 입력칸만 한 칸에 모은다.
 * 칸 제목은 '앞 칸 이름 · short', 입력칸 옆 글자는 text. 저장 버튼은 칸에 하나라서 바뀐 것만
 * 컬럼별로 따로 저장한다(access.php 의 saveCell). 추가/수정 모달에서는 제 이름으로 따로 나온다.
 *   url   schools 에서 오는 값(마스터). 편집은 '학교 정보' 칸에서 한다.
 */
function access_field_groups() {
    return [
        ['title' => '공통 정보', 'fields' => [
            // 학교명 칸 오른쪽에 '사용' 체크(schools.active)를 같이 둔다 — 저장 버튼 하나로 둘 다
            ['key' => 'name',     'label' => '학교명',         'type' => 'input', 'master' => 1],
            ['key' => 'active',   'label' => '사용 여부',      'type' => 'check', 'master' => 1, 'in' => 'name',
             'text' => '사용', 'title' => '끄면 목록에서 빠집니다 — slack 학교 사용 여부와 같은 값'],
            // 서버 OS·대수는 공통 정보에 모은다. os 는 처음부터 있던 칸이라 이름만 테스트 서버 OS 로
            ['key' => 'os',       'label' => '테스트 서버 OS 버전', 'type' => 'input', 'default' => ACCESS_OS_DEFAULT],
            ['key' => 'ops_os',   'label' => '운영 서버 OS 버전',   'type' => 'input'],
            ['key' => 'ops_cnt',  'label' => '운영 서버 대수',      'type' => 'input', 'num' => 1, 'in' => 'ops_os',
             'short' => '대수', 'text' => '대'],
            ['key' => 'opened',   'label' => '최초 오픈',      'type' => 'input'],
            ['key' => 'repo',     'label' => 'svn / git 주소', 'type' => 'area',  'copy' => 1],
            ['key' => 'vpn',      'label' => 'VPN 프로그램',   'type' => 'input'],
            ['key' => 'vpn_note', 'label' => 'VPN 접속 방법',  'type' => 'rich'],
            ['key' => 'deploy',   'label' => '배포 방법',      'type' => 'rich',  'copy' => 1],
            ['key' => 'note',     'label' => '비고',           'type' => 'rich'],
        ]],
        ['title' => '테스트 서버', 'fields' => [
            ['key' => 'dev',          'label' => '개발 URL',  'type' => 'url',   'copy' => 1],
            ['key' => 'login_dev_id', 'label' => '아이디',    'type' => 'input'],
            ['key' => 'login_dev',    'label' => '비밀번호',  'type' => 'pw',    'copy' => 1],
            ['key' => 'test_srv', 'label' => 'SSH 접속 정보', 'type' => 'area',  'copy' => 1,
             'rows' => 4,   // 안내 넷째 줄(주석)까지 보이게
             'placeholder' => "아이피:포트 (포트는 생략 가능)\n아이디 / 비밀번호\n프로젝트 폴더 위치 (한 서버에 여러 사이트일 때)\n-- 로 시작하는 줄은 주석 (예: -- 2025.3 서버 교체)"],
            ['key' => 'dev_db_ver', 'label' => '개발 DB 종류·버전', 'type' => 'input', 'suggest' => 1, 'in' => 'dev_db',
             'short' => '종류·버전', 'placeholder' => '예: MariaDB 10.5'],
            ['key' => 'dev_db',       'label' => '개발 DB',   'type' => 'rich',  'copy' => 1],
            ['key' => 'dev_note',     'label' => '메모',      'type' => 'rich'],
        ]],
        ['title' => '운영 서버', 'fields' => [
            ['key' => 'ops',          'label' => '운영 URL',  'type' => 'url',   'copy' => 1],
            ['key' => 'login_ops_id', 'label' => '아이디',    'type' => 'input'],
            ['key' => 'login_ops',    'label' => '비밀번호',  'type' => 'pw',    'copy' => 1],
            // 테스트 서버 → 운영 서버 접속 계정
            ['key' => 'ops_srv', 'label' => 'SSH 접속 정보', 'type' => 'area', 'copy' => 1, 'rows' => 4,
             'placeholder' => "아이디 / 비밀번호\n서버명 = 아이디 / 비밀번호\n-- 로 시작하는 줄은 주석",
             'hint' => "테스트 서버에서 운영 서버로 접속할 때 쓰는 계정입니다.\n"
                     . "· 모든 운영 서버의 비밀번호가 같으면 서버명 없이 한 줄 — 아이디 / 비밀번호\n"
                     . "· 서버마다 비밀번호가 다르면 서버마다 한 줄 — 서버명 = 아이디 / 비밀번호 (예: ksulxp-web1 = ubion / 비밀번호)\n"
                     . "· 서버명은 테스트 서버에서 ssh 로 접속할 때 쓰는 이름(~/.ssh/config 의 Host)이나 아이피[:포트]\n"
                     . "· 두 가지를 같이 적으면 서버명을 적은 서버는 그 줄을, 나머지 서버는 서버명 없는 줄을 씁니다."],
            // SSO 는 운영에만 붙는다 — 테스트 서버 묶음에는 이 칸이 없다
            // suggest: 다른 학교에 적힌 값을 자동 완성 후보로 띄운다(표기가 갈리지 않게)
            ['key' => 'ops_sso',      'label' => 'SSO 제품',  'type' => 'input', 'suggest' => 1,
             'hint' => "업체명 (실제 구현된 폴더 및 파일) 형태로 적습니다\n예: 케이사인 (ksign)"],
            ['key' => 'ops_db_ver', 'label' => '운영 DB 종류·버전', 'type' => 'input', 'suggest' => 1, 'in' => 'ops_db',
             'short' => '종류·버전', 'placeholder' => '예: MariaDB 10.5'],
            ['key' => 'ops_db',       'label' => '운영 DB',   'type' => 'rich',  'copy' => 1],
            ['key' => 'ops_db_srv', 'label' => '운영 DB 서버', 'type' => 'area', 'copy' => 1, 'rows' => 3,
             'placeholder' => "아이피:포트 (포트는 생략 가능)\n아이디 / 비밀번호\n-- 로 시작하는 줄은 주석"],
            ['key' => 'cache_srv', 'label' => '캐시 서버', 'type' => 'area', 'copy' => 1, 'rows' => 3,
             'hint' => '캐시(redis) 서버',
             'placeholder' => "아이피:포트 (포트는 생략 가능)\n아이디 / 비밀번호\n-- 로 시작하는 줄은 주석"],
            ['key' => 'session_srv', 'label' => '세션 서버', 'type' => 'area', 'copy' => 1, 'rows' => 3,
             'hint' => '세션(redis) 서버. 캐시 서버와 같으면 비워 둔다',
             'placeholder' => "아이피:포트 (포트는 생략 가능)\n아이디 / 비밀번호\n-- 로 시작하는 줄은 주석"],
            ['key' => 'haksa_db',     'label' => '학사 DB',   'type' => 'rich',  'copy' => 1],
            ['key' => 'ops_note',     'label' => '메모',      'type' => 'rich'],
        ]],
    ];
}

/** 묶음 정의에서 특정 type 의 key 만 뽑는다 */
function access_keys_of_type($type) {
    $out = [];
    foreach (access_field_groups() as $g) {
        foreach ($g['fields'] as $f) if (($f['type'] ?? '') === $type) $out[] = $f['key'];
    }
    return $out;
}

/** Editor.js 로 편집하는 칸 (굵기·색·취소선·목록) */
function access_rich_cols() { return access_keys_of_type('rich'); }

/** 가려서 보여줄 칸 — input[type=password] + 눈 아이콘.
 *  저장값에 줄바꿈이 있는 행이 7건 있는데 input 은 줄바꿈을 담을 수 없다. 화면에는 한 줄로
 *  펴서 보여 주되, 손대지 않았으면 원본을 그대로 저장한다(access.php 의 save 참고). */
function access_password_cols() { return access_keys_of_type('pw'); }

/**
 * 대학명 매칭용 정규화 — 엑셀 A열은 줄바꿈/괄호 앞 공백이 제각각이라
 * schools.name 과 글자만 같으면 같은 학교로 본다.
 */
function access_norm_name($s) {
    $s = preg_replace('/\s+/u', '', (string)$s);
    return mb_strtolower($s, 'UTF-8');
}

/**
 * 여러 학교의 사용 여부를 바꾼다.
 * @param PDO $pdo
 * @param int[] $ids schools.id
 * @param int|bool|string $active 사용 여부(1=사용, 0=미사용)
 * @param string $now updated_at 에 넣을 시각(Y-m-d H:i:s)
 * @return array{school_id: int, name: string, ver: string, before: int, active: int}[]
 */
function access_schools_set_active($pdo, $ids, $active, $now) {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids || min($ids) <= 0) throw new InvalidArgumentException('school_id 를 주세요');
    if (!in_array($active, [0, 1, '0', '1', true, false], true)) throw new InvalidArgumentException('active 는 0 또는 1 이어야 합니다');
    $active = (int)$active;

    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT id, name, ver, active FROM schools WHERE id IN ({$in})");
    $st->execute($ids);
    $found = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $found[(int)$r['id']] = $r;
    $missing = array_diff($ids, array_keys($found));
    if ($missing) throw new InvalidArgumentException('없는 school_id: ' . implode(', ', $missing));

    $pdo->prepare("UPDATE schools SET active = ?, updated_at = ? WHERE id IN ({$in})")
        ->execute(array_merge([$active, $now], $ids));

    $out = [];
    foreach ($ids as $id) {
        $out[] = ['school_id' => $id, 'name' => (string)$found[$id]['name'], 'ver' => (string)$found[$id]['ver'],
            'before' => (int)$found[$id]['active'], 'active' => $active];
    }
    return $out;
}
