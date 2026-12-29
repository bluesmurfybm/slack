<?php
/**
 * BluePulse DB — 포털과 같은 DB 에 bpulse_* 테이블로 들어간다.
 *
 *  비공개가 기본이다. 공개 여부를 담는 칸을 두지 않고, bpulse_share 에 줄이 있어야만 남에게 보인다.
 *  그래서 새 기간·새 대상자는 아무것도 하지 않아도 대표에게만 보인다.
 */

const BPULSE_AREAS = ['W' => '업무 수행', 'AX' => 'AX 기여도', 'K' => '지식 공유', 'G' => '성장', 'I' => '개선·제안', 'R' => '리더 평가'];

/**
 * 지표 기본값. 기간을 만들 때 복사해 넣고, 그 뒤로는 기간마다 따로 고친다.
 * target 은 한 분기에 이만큼이면 100점이 되는 양(2026년 4분기 임시값. 근거는 docs/scoring-design.md 7장).
 * fixed 는 쌓이는 양이 아니라 점수라서 기간 길이에 맞춰 늘리거나 줄이지 않는다.
 * 태스크·교육(W2·AX3·G1)은 기록이 거의 없어 꺼 둔다. 쌓이면 켠다.
 * 아이디어·R&D(I1·I2)는 자발적으로 남긴 기록이라 구성원에게 알리기 전에는 꺼 둔다.
 */
const BPULSE_INDICATORS = [
    'W1'  => ['area' => 'W',  'name' => '유지보수 처리 (WorkHub)',   'weight' => 18, 'target' => 80, 'unit' => '건',   'enabled' => 1],
    'W2'  => ['area' => 'W',  'name' => '프로젝트 태스크 (BlueStudio)', 'weight' => 13, 'target' => 10, 'unit' => '건', 'enabled' => 0],
    'W3'  => ['area' => 'W',  'name' => '메일 요청 응대 (naddle)',   'weight' => 9, 'target' => 30, 'unit' => '대화', 'enabled' => 1],
    'AX6' => ['area' => 'AX', 'name' => 'AI 개발 실적',         'weight' => 9,  'target' => 4,  'unit' => '점',   'enabled' => 1, 'cap' => 6],
    'AX1' => ['area' => 'AX', 'name' => '자동화 지침',          'weight' => 5,  'target' => 1,  'unit' => '개',   'enabled' => 1],
    'AX2' => ['area' => 'AX', 'name' => 'AI 처리 기록 공유',    'weight' => 3,  'target' => 20, 'unit' => '건',   'enabled' => 1],
    'AX3' => ['area' => 'AX', 'name' => 'AI 교육 이수',         'weight' => 2,  'target' => 10, 'unit' => '시간', 'enabled' => 0],
    'AX4' => ['area' => 'AX', 'name' => 'AI 지식 발표',         'weight' => 3,  'target' => 2,  'unit' => '건',   'enabled' => 1],
    'AX5' => ['area' => 'AX', 'name' => '대표 인정 기여',       'weight' => 3,  'target' => 3,  'unit' => '점',   'enabled' => 1],
    'K1'  => ['area' => 'K',  'name' => '매거진 발표',          'weight' => 10, 'target' => 18, 'unit' => '점',   'enabled' => 1],
    'G1'  => ['area' => 'G',  'name' => '교육 이수',            'weight' => 5, 'target' => 20, 'unit' => '시간', 'enabled' => 0],
    'I1'  => ['area' => 'I',  'name' => '아이디어',             'weight' => 3,  'target' => 4,  'unit' => '점',   'enabled' => 0],
    'I2'  => ['area' => 'I',  'name' => 'R&D 산출물',           'weight' => 2,  'target' => 2,  'unit' => '건',   'enabled' => 0],
    'R1'  => ['area' => 'R',  'name' => '리더 평가',            'weight' => 15, 'target' => 100, 'unit' => '점',  'enabled' => 1, 'fixed' => true],
];

/** AX6·R1 이 생기기 전의 기본 비중. 이대로인 기간은 대표가 고치지 않은 것이다. */
const BPULSE_WEIGHTS_V1 = ['W1' => 20, 'W2' => 15, 'W3' => 10, 'AX1' => 8, 'AX2' => 5, 'AX3' => 3, 'AX4' => 4, 'AX5' => 5, 'K1' => 10, 'G1' => 10, 'I1' => 5, 'I2' => 5];

/**
 * 나중에 생긴 지표(AX6·R1)를 전에 만든 기간에 더한다. 비중을 고치지 않은 기간은 새 기본 비중으로 바꾸고,
 * 고친 기간은 점수가 달라지지 않도록 비중 0 으로 꺼서 더한다.
 */
function bpulse_add_new_indicators(PDO $pdo): void {
    $old = $pdo->query("SELECT id FROM bpulse_period p WHERE NOT EXISTS (SELECT 1 FROM bpulse_indicator i WHERE i.period_id = p.id AND i.code = 'R1')")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($old as $id) {
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT code, weight FROM bpulse_indicator WHERE period_id = ?');
            $st->execute([$id]);
            $now = array_map('intval', array_column($st->fetchAll(PDO::FETCH_ASSOC), 'weight', 'code'));
            $untouched = $now == BPULSE_WEIGHTS_V1;
            $ins = $pdo->prepare('INSERT INTO bpulse_indicator (period_id, code, enabled, weight, target, cap) VALUES (?, ?, ?, ?, ?, ?)');
            foreach (array_diff_key(BPULSE_INDICATORS, $now) as $code => $def) {
                $ins->execute([$id, $code, $untouched ? $def['enabled'] : 0, $untouched ? $def['weight'] : 0, $def['target'], $def['cap'] ?? null]);
            }
            $set = $pdo->prepare('UPDATE bpulse_indicator SET weight = ? WHERE period_id = ? AND code = ?');
            if ($untouched) foreach (BPULSE_WEIGHTS_V1 as $code => $w) $set->execute([BPULSE_INDICATORS[$code]['weight'], $id, $code]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            if (!$e instanceof PDOException || $e->getCode() !== '23000') throw $e;   // 동시에 온 다른 요청이 먼저 더했다
        }
    }
}

/** 인정 건수(cap)가 생기기 전에 만든 표에 칸을 더하고, 전에 만든 기간에도 기본값을 넣는다(대표 결정 2026-12-29). */
function bpulse_add_cap(PDO $pdo): void {
    try {
        $pdo->query('SELECT cap FROM bpulse_indicator LIMIT 1')->fetchAll();
        return;
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S22' && !str_contains($e->getMessage(), 'no such column')) throw $e;
    }
    try {
        $pdo->exec("ALTER TABLE `bpulse_indicator` ADD COLUMN `cap` SMALLINT UNSIGNED NULL COMMENT '한 사람당 큰 것부터 몇 건까지 세는가. NULL=모두'");
    } catch (PDOException $e) {
        if ($e->getCode() === '42S21') return;   // 동시에 온 다른 요청이 먼저 더했다
        throw $e;
    }
    $set = $pdo->prepare('UPDATE bpulse_indicator SET cap = ? WHERE code = ?');
    foreach (BPULSE_INDICATORS as $code => $def) if (isset($def['cap'])) $set->execute([$def['cap'], $code]);
}

function bpulse_migrate(PDO $pdo): void {
    $E = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    foreach ([
        "CREATE TABLE IF NOT EXISTS `bpulse_period` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `title` VARCHAR(100) NOT NULL COMMENT '예: 2026년 4분기',
            `start_date` DATE NOT NULL,
            `end_date` DATE NOT NULL COMMENT '이 날까지 포함',
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`)
        ) $E COMMENT='평가 기간'",
        "CREATE TABLE IF NOT EXISTS `bpulse_indicator` (
            `period_id` INT UNSIGNED NOT NULL,
            `code` VARCHAR(8) NOT NULL COMMENT 'BPULSE_INDICATORS 의 키',
            `enabled` TINYINT(1) NOT NULL COMMENT '0=점수에서 뺀다',
            `weight` SMALLINT UNSIGNED NOT NULL COMMENT '비중',
            `target` DECIMAL(6,1) NOT NULL COMMENT '분기 기준량. 이만큼이면 100점',
            `cap` SMALLINT UNSIGNED NULL COMMENT '한 사람당 큰 것부터 몇 건까지 세는가. NULL=모두',
            PRIMARY KEY (`period_id`, `code`)
        ) $E COMMENT='기간마다의 지표 설정'",
        "CREATE TABLE IF NOT EXISTS `bpulse_member` (
            `period_id` INT UNSIGNED NOT NULL,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            PRIMARY KEY (`period_id`, `user_id`)
        ) $E COMMENT='기간마다의 대상자'",
        "CREATE TABLE IF NOT EXISTS `bpulse_member_skip` (
            `period_id` INT UNSIGNED NOT NULL,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `code` VARCHAR(8) NOT NULL,
            PRIMARY KEY (`period_id`, `user_id`, `code`)
        ) $E COMMENT='해당 없음으로 둔 지표. 0점이 아니라 계산에서 뺀다'",
        "CREATE TABLE IF NOT EXISTS `bpulse_slack_map` (
            `slack_id` VARCHAR(32) NOT NULL COMMENT 'requests.asg_id 의 슬랙 사용자 ID',
            `user_id` INT UNSIGNED NULL COMMENT 'portal_users.id. NULL=구성원이 아닌 담당자',
            PRIMARY KEY (`slack_id`)
        ) $E COMMENT='WorkHub 담당자와 포털 계정의 연결. 대표가 확인한 것만 들어온다'",
        "CREATE TABLE IF NOT EXISTS `bpulse_person` (
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `joined_on` DATE NOT NULL COMMENT '입사일. 평가 기간 중간이면 기준량을 그 뒤의 일수에 맞춘다',
            PRIMARY KEY (`user_id`)
        ) $E COMMENT='모든 평가에 함께 쓰는 구성원 정보'",
        "CREATE TABLE IF NOT EXISTS `bpulse_alias` (
            `alias_id` INT UNSIGNED NOT NULL COMMENT '합친 계정. portal_users.id',
            `user_id` INT UNSIGNED NOT NULL COMMENT '평가에 쓰는 계정. portal_users.id',
            PRIMARY KEY (`alias_id`)
        ) $E COMMENT='같은 사람의 계정 연결. 대표가 확인한 것만 들어온다'",
        "CREATE TABLE IF NOT EXISTS `bpulse_leave` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `start_on` DATE NOT NULL,
            `end_on` DATE NULL COMMENT '이 날까지 쉼. NULL=아직 휴직 중',
            PRIMARY KEY (`id`),
            KEY `ix_leave_user` (`user_id`)
        ) $E COMMENT='휴직 기간. 그 일수만큼 기준량을 줄인다. 사유는 적지 않는다'",
        "CREATE TABLE IF NOT EXISTS `bpulse_recognition` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `period_id` INT UNSIGNED NOT NULL,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `grade` TINYINT UNSIGNED NOT NULL COMMENT '1=소 2=중 3=대',
            `reason_enc` TEXT NULL COMMENT '사유(core/crypto.php 로 암호화)',
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `ix_period_user` (`period_id`, `user_id`)
        ) $E COMMENT='대표 인정 기여(AX5)'",
        "CREATE TABLE IF NOT EXISTS `bpulse_build` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `period_id` INT UNSIGNED NOT NULL,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `kind` VARCHAR(12) NOT NULL COMMENT 'skill|agent|app|artifact|etc',
            `title` VARCHAR(150) NOT NULL,
            `url` VARCHAR(500) NOT NULL DEFAULT '',
            `made_on` DATE NOT NULL,
            `level` TINYINT UNSIGNED NOT NULL COMMENT '활용 수준이자 점수. 1=본인 2=다른 구성원 3=팀 업무가 바뀜',
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `ix_build_period` (`period_id`, `user_id`)
        ) $E COMMENT='AI 개발 실적(AX6)'",
        "CREATE TABLE IF NOT EXISTS `bpulse_cand` (
            `ckey` VARCHAR(190) COLLATE utf8mb4_bin NOT NULL COMMENT '저장소:경로',
            `repo` VARCHAR(40) NOT NULL,
            `kind` VARCHAR(12) NOT NULL COMMENT 'BPULSE_BUILD_KINDS 의 키',
            `title` VARCHAR(150) NOT NULL,
            `detail` VARCHAR(200) NOT NULL,
            `author` VARCHAR(190) NOT NULL COMMENT '처음 올린 사람의 저장소 계정(소문자 메일)',
            `author_name` VARCHAR(60) NOT NULL,
            `made_on` DATE NOT NULL COMMENT '처음 올린 날',
            `info` TEXT NOT NULL COMMENT '함께 고친 사람·기록 수(JSON)',
            `hidden` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=대표가 후보에서 뺐다',
            PRIMARY KEY (`ckey`)
        ) $E COMMENT='AI 개발 실적 후보. 등록하기 전에는 점수에 들어가지 않는다'",
        "CREATE TABLE IF NOT EXISTS `bpulse_build_source` (
            `build_id` INT UNSIGNED NOT NULL,
            `ckey` VARCHAR(190) COLLATE utf8mb4_bin NOT NULL,
            PRIMARY KEY (`build_id`, `ckey`)
        ) $E COMMENT='실적이 어느 후보에서 왔는가. 여러 후보를 한 건으로 묶을 수 있다'",
        "CREATE TABLE IF NOT EXISTS `bpulse_git_map` (
            `author` VARCHAR(190) NOT NULL COMMENT '저장소 계정(소문자 메일)',
            `user_id` INT UNSIGNED NULL COMMENT 'portal_users.id. NULL=구성원이 아니다',
            PRIMARY KEY (`author`)
        ) $E COMMENT='저장소 계정과 포털 계정의 연결. 대표가 확인한 것만 들어온다'",
        "CREATE TABLE IF NOT EXISTS `bpulse_review` (
            `period_id` INT UNSIGNED NOT NULL,
            `scale` TINYINT UNSIGNED NOT NULL COMMENT '5|10',
            `due_on` DATE NOT NULL COMMENT '이 날까지 답할 수 있다',
            `opened_at` DATETIME NULL COMMENT 'NULL=평가위원에게 아직 안 보인다',
            PRIMARY KEY (`period_id`)
        ) $E COMMENT='리더 평가(R1) 설정'",
        "CREATE TABLE IF NOT EXISTS `bpulse_review_person` (
            `period_id` INT UNSIGNED NOT NULL,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `role` VARCHAR(8) NOT NULL COMMENT 'judge(평가위원)|target(평가받을 사람)',
            PRIMARY KEY (`period_id`, `user_id`)
        ) $E COMMENT='리더 평가에 참여하는 사람'",
        "CREATE TABLE IF NOT EXISTS `bpulse_review_item` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `period_id` INT UNSIGNED NOT NULL,
            `area` VARCHAR(30) NOT NULL COMMENT '대분류',
            `question` VARCHAR(200) NOT NULL,
            PRIMARY KEY (`id`),
            KEY `ix_review_item_period` (`period_id`)
        ) $E COMMENT='리더 평가 문항'",
        "CREATE TABLE IF NOT EXISTS `bpulse_review_sheet` (
            `period_id` INT UNSIGNED NOT NULL,
            `judge_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `target_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `body_enc` MEDIUMTEXT NOT NULL COMMENT '점수와 의견(JSON, 암호화)',
            `submitted_at` DATETIME NOT NULL,
            PRIMARY KEY (`period_id`, `judge_id`, `target_id`)
        ) $E COMMENT='리더 평가 답변. 위원별 답변은 대표만 본다'",
        "CREATE TABLE IF NOT EXISTS `bpulse_dept` (
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `name` VARCHAR(40) NOT NULL,
            PRIMARY KEY (`user_id`)
        ) $E COMMENT='구성원의 부서. 성과급을 부서별로 나눌 때만 쓴다'",
        "CREATE TABLE IF NOT EXISTS `bpulse_bonus` (
            `period_id` INT UNSIGNED NOT NULL,
            `plan_enc` MEDIUMTEXT NOT NULL COMMENT '총액·방식·개인별 값(JSON, 암호화)',
            `done_enc` MEDIUMTEXT NULL COMMENT '확정한 순간의 점수와 금액(JSON, 암호화)',
            `confirmed_at` DATETIME NULL COMMENT '확정 시각. NULL=아직 안이다',
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`period_id`)
        ) $E COMMENT='평가마다의 성과급'",
        "CREATE TABLE IF NOT EXISTS `bpulse_share` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `period_id` INT UNSIGNED NOT NULL,
            `subject_id` INT UNSIGNED NOT NULL COMMENT '누구의 결과인가. portal_users.id',
            `audience` VARCHAR(8) NOT NULL COMMENT 'self(본인)|users(지정한 사람)|all(전체)',
            `depth` VARCHAR(12) NOT NULL DEFAULT 'total' COMMENT 'total|indicators|evidence',
            `show_reason` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=대표 인정 사유도 보인다(depth=evidence 일 때만)',
            `snapshot_enc` MEDIUMTEXT NOT NULL COMMENT '공유한 순간의 결과(JSON, 암호화)',
            `created_at` DATETIME NOT NULL,
            `revoked_at` DATETIME NULL COMMENT '거둔 시각. 값이 있으면 아무에게도 안 보인다',
            PRIMARY KEY (`id`),
            KEY `ix_subject` (`subject_id`)
        ) $E COMMENT='공유. 줄이 없으면 비공개다'",
        "CREATE TABLE IF NOT EXISTS `bpulse_share_viewer` (
            `share_id` INT UNSIGNED NOT NULL,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            PRIMARY KEY (`share_id`, `user_id`)
        ) $E COMMENT='audience=users 일 때 볼 수 있는 사람'",
        "CREATE TABLE IF NOT EXISTS `bpulse_passkey` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `cred_id` VARCHAR(700) NOT NULL COMMENT '기기가 만든 열쇠 번호(base64url)',
            `public_key` TEXT NOT NULL COMMENT '공개 열쇠(PEM). 비밀 열쇠는 기기 밖으로 나오지 않는다',
            `sign_count` BIGINT UNSIGNED NOT NULL COMMENT '기기가 센 사용 횟수. 0=세지 않는 기기',
            `label` VARCHAR(40) NOT NULL COMMENT '기기 이름',
            `created_at` DATETIME NOT NULL,
            `last_used_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `ix_passkey_user` (`user_id`)
        ) $E COMMENT='잠금을 여는 기기(패스키)'",
        "CREATE TABLE IF NOT EXISTS `bpulse_lock_log` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `kind` VARCHAR(16) NOT NULL COMMENT 'unlock|unlock_fail|password_fail|approve|code|code_ok|code_fail|code_cancel|register|remove|reset|period_delete',
            `detail` VARCHAR(200) NOT NULL,
            `ip` VARCHAR(45) NOT NULL,
            `ua` VARCHAR(250) NOT NULL COMMENT '브라우저',
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `ix_lock_user` (`user_id`, `kind`, `created_at`)
        ) $E COMMENT='잠금 기록'",
        "CREATE TABLE IF NOT EXISTS `bpulse_enroll_code` (
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id. 살아 있는 코드는 한 사람에 하나다',
            `code_hash` VARCHAR(255) NOT NULL COMMENT '등록 코드의 해시. 코드 자체는 남기지 않는다',
            `tries` INT UNSIGNED NOT NULL COMMENT '입력해 본 횟수',
            `expires_at` DATETIME NOT NULL,
            PRIMARY KEY (`user_id`)
        ) $E COMMENT='다른 기기를 등록할 때 한 번 쓰는 코드'",
    ] as $sql) $pdo->exec($sql);
    bpulse_add_cap($pdo);
    bpulse_add_new_indicators($pdo);
}
