<?php
/**
 * 티켓 AI 1차 응대 전용 표. 모두 slackai_ 접두사이고, 업무 화면의 기존 표(requests 등)는 읽기만 한다.
 * 이 파일을 부르지 않으면(= slackai_enabled 가 꺼져 있으면) 표가 만들어지지 않는다.
 */
require_once __DIR__ . '/enabled.php';

function slackai_db() {
    require_once __DIR__ . '/../slack/db.php';
    static $done = false;
    $pdo = db();
    if (!$done) {
        slackai_migrate($pdo);
        require_once __DIR__ . '/lib/coach.php';
        slackai_coach_migrate($pdo);
        $done = true;
    }
    return $pdo;
}

function slackai_migrate(PDO $pdo) {
    $E = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    // 자동 분석 대상으로 한 번 본 티켓. requests 에 있고 여기에 없으면 새 티켓이다
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_seen` (
            `request_id` VARCHAR(32) NOT NULL COMMENT 'requests.id. __baseline__ 은 처음 켠 시점 표시',
            `reason`     VARCHAR(12) NOT NULL COMMENT 'baseline|queued|skipped',
            `created_at` DATETIME    NOT NULL,
            PRIMARY KEY (`request_id`)
        ) $E
    ");

    // 일감 큐. 열려 있는(queued/running) 일감은 dedupe_key 마다 하나뿐이다(open_key 가 NULL 이면 UNIQUE 에 걸리지 않는다)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_jobs` (
            `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `kind`         VARCHAR(20)  NOT NULL COMMENT 'triage|code|lesson',
            `request_id`   VARCHAR(32)  NULL,
            `dedupe_key`   VARCHAR(90)  NOT NULL COMMENT 'kind:request_id',
            `open_key`     TINYINT      NULL COMMENT 'queued/running=1, 끝나면 NULL',
            `params`       MEDIUMTEXT   NULL COMMENT 'JSON',
            `status`       VARCHAR(12)  NOT NULL DEFAULT 'queued' COMMENT 'queued|running|done|failed|cancelled',
            `priority`     TINYINT      NOT NULL DEFAULT 0 COMMENT '높을수록 먼저',
            `attempts`     TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 2,
            `run_after`    DATETIME     NULL COMMENT '재시도 대기',
            `worker`       VARCHAR(60)  NULL COMMENT 'host:pid',
            `progress`     VARCHAR(200) NULL,
            `lease_until`  DATETIME     NULL COMMENT '이 시각까지 소식이 없으면 멈춘 것으로 본다',
            `started_at`   DATETIME     NULL,
            `finished_at`  DATETIME     NULL,
            `error`        TEXT         NULL,
            `result`       MEDIUMTEXT   NULL COMMENT 'JSON 요약',
            `model`        VARCHAR(60)  NULL,
            `tokens_in`    INT UNSIGNED NULL,
            `tokens_out`   INT UNSIGNED NULL,
            `cost_usd`     DECIMAL(10,4) NULL,
            `requested_by` VARCHAR(190) NULL COMMENT '포털 이메일 | scan',
            `created_at`   DATETIME     NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_open` (`dedupe_key`, `open_key`),
            KEY `idx_status` (`status`, `priority`, `id`),
            KEY `idx_req` (`request_id`, `id`),
            KEY `idx_finished` (`finished_at`)
        ) $E
    ");

    // 작업기와 주고받는 중간 값(패치 옮기기: 모델의 답을 작업기가 받아 갈 때까지 둔다)
    if (!in_array('aux', $pdo->query("SHOW COLUMNS FROM `slackai_jobs`")->fetchAll(PDO::FETCH_COLUMN), true)) {
        try {
            $pdo->exec("ALTER TABLE `slackai_jobs` ADD COLUMN `aux` MEDIUMTEXT NULL COMMENT 'JSON 작업기와 주고받는 중간 값' AFTER `result`");
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S21') throw $e;
        }
    }

    // 접수 분석 결과 (티켓당 1행, 다시 분석하면 덮어쓰고 version+1)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_analysis` (
            `request_id`        VARCHAR(32)  NOT NULL,
            `version`           INT UNSIGNED NOT NULL DEFAULT 1,
            `summary_md`        TEXT         NULL,
            `summary_short`     VARCHAR(300) NULL,
            `customer`          VARCHAR(120) NULL COMMENT '문의한 대학·고객사(추정)',
            `problem_type`      VARCHAR(12)  NULL COMMENT 'bug|feature|question|data|ops|other',
            `urgency`           VARCHAR(10)  NULL COMMENT 'low|normal|high|critical',
            `affected_area`     VARCHAR(200) NULL,
            `difficulty`        TINYINT UNSIGNED NULL COMMENT '1~5',
            `difficulty_reason` VARCHAR(300) NULL,
            `needs_dev`         TINYINT(1)   NULL COMMENT '1=소스 수정 등 개발자 작업이 필요해 보임',
            `needs_dev_reason`  VARCHAR(300) NULL,
            `questions`         TEXT         NULL COMMENT 'JSON [] 분석에 필요한데 문의에 없는 정보',
            `cause_md`          TEXT         NULL COMMENT '원인 분석(문의와 과거 처리 내용 기준, 추정 포함)',
            `action_md`         TEXT         NULL COMMENT '조치: 담당자가 할 일',
            `reply_md`          TEXT         NULL COMMENT '요청자에게 다는 답변(완료 메시지) 초안',
            `can_answer`        TINYINT(1)   NULL COMMENT '1=봇이 바로 답변해 끝낼 수 있는 문의',
            `can_answer_reason` VARCHAR(300) NULL,
            `ask_md`            TEXT         NULL COMMENT '원인 파악에 꼭 필요한데 없는 정보를 요청자에게 묻는 글. 없으면 NULL',
            `playbook_id`       INT UNSIGNED NULL COMMENT '맞는 처리 지침(slackai_playbooks.id)',
            `playbook_args`     TEXT         NULL COMMENT 'JSON {이름: 값} 문의에서 뽑은 인자',
            `playbook_conf`     DECIMAL(4,3) NULL COMMENT '처리 지침 매칭 신뢰도 0~1',
            `playbook_result`   TEXT         NULL COMMENT '그 지침을 실행했다면 나올 결과물(주소·경로)을 모델이 문의의 값으로 채운 것. 실행한 결과가 아니다',
            `rejected_at`       DATETIME     NULL COMMENT '개발자가 이 분석을 반려한 시각. 다시 분석하면 지운다',
            `rejected_by`       VARCHAR(190) NULL,
            `reject_reason`     VARCHAR(300) NULL,
            `content_hash`      CHAR(32)     NULL COMMENT 'md5(title+body)',
            `model`             VARCHAR(60)  NULL,
            `cost_usd`          DECIMAL(10,4) NULL,
            `job_id`            BIGINT UNSIGNED NULL,
            `created_at`        DATETIME     NOT NULL,
            `updated_at`        DATETIME     NOT NULL,
            PRIMARY KEY (`request_id`)
        ) $E
    ");

    // 처리 방안 칸은 나중에 생겼다. 먼저 만들어진 표에는 없는 것만 더한다(동시에 두 요청이 더해도 한쪽의 '이미 있음'은 넘긴다)
    $have = $pdo->query("SHOW COLUMNS FROM `slackai_analysis`")->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
        'cause_md'          => "TEXT NULL COMMENT '원인 분석(문의와 과거 처리 내용 기준, 추정 포함)'",
        'action_md'         => "TEXT NULL COMMENT '조치: 담당자가 할 일'",
        'reply_md'          => "TEXT NULL COMMENT '요청자에게 다는 답변(완료 메시지) 초안'",
        'can_answer'        => "TINYINT(1) NULL COMMENT '1=봇이 바로 답변해 끝낼 수 있는 문의'",
        'can_answer_reason' => "VARCHAR(300) NULL",
        'ask_md'            => "TEXT NULL COMMENT '원인 파악에 꼭 필요한데 없는 정보를 요청자에게 묻는 글. 없으면 NULL'",
        'playbook_id'       => "INT UNSIGNED NULL COMMENT '맞는 처리 지침(slackai_playbooks.id)'",
        'playbook_args'     => "TEXT NULL COMMENT 'JSON {이름: 값} 문의에서 뽑은 인자'",
        'playbook_conf'     => "DECIMAL(4,3) NULL COMMENT '처리 지침 매칭 신뢰도 0~1'",
        'playbook_result'   => "TEXT NULL COMMENT '그 지침을 실행했다면 나올 결과물(주소·경로)을 모델이 문의의 값으로 채운 것. 실행한 결과가 아니다'",
        'rejected_at'       => "DATETIME NULL COMMENT '개발자가 이 분석을 반려한 시각. 다시 분석하면 지운다'",
        'rejected_by'       => "VARCHAR(190) NULL",
        'reject_reason'     => "VARCHAR(300) NULL",
        'match_run_id'      => "INT UNSIGNED NULL COMMENT '같은 문의로 본 ai-coach 처리 기록(slackai_coach_runs.id). 없으면 NULL'",
        'match_conf'        => "DECIMAL(4,3) NULL COMMENT '대조 신뢰도 0~1'",
        'match_route'       => "VARCHAR(12) NULL COMMENT '갈래: answer|action|code|text|manual|none. 대조하지 않은 분석은 NULL'",
        'match_reason'      => "VARCHAR(300) NULL",
    ] as $col => $def) {
        if (in_array($col, $have, true)) continue;
        try {
            $pdo->exec("ALTER TABLE `slackai_analysis` ADD COLUMN `{$col}` {$def}");
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S21') throw $e;
        }
    }

    // 유사 과거 문의 (키워드 후보는 rank 0, AI 가 고른 상위는 rank 1~5)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_similar` (
            `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `request_id`  VARCHAR(32)  NOT NULL,
            `similar_id`  VARCHAR(32)  NOT NULL,
            `score_tfidf` DECIMAL(5,3) NULL,
            `score_llm`   DECIMAL(5,3) NULL,
            `rank`        TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `why_similar` VARCHAR(300) NULL,
            `resolution`  TEXT         NULL COMMENT '그때의 처리 내용 요약',
            `job_id`      BIGINT UNSIGNED NULL,
            `created_at`  DATETIME     NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_pair` (`request_id`, `similar_id`)
        ) $E
    ");

    // 처리 지침: 개발자가 미리 정해 둔 처리 방식
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_playbooks` (
            `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `kind`       VARCHAR(10)  NOT NULL COMMENT 'reply(정해진 안내)|action(등록된 스크립트)|fix(수정 지침)',
            `name`       VARCHAR(120) NOT NULL,
            `match_hint` TEXT         NOT NULL COMMENT '어떤 문의에 쓰는지. 분석 모델이 읽는다',
            `reply_tpl`  TEXT         NULL COMMENT '답변 틀. {이름} 자리에 인자가 들어간다',
            `script`     VARCHAR(300) NULL COMMENT 'action: 실행할 등록된 스크립트 경로',
            `args`       TEXT         NULL COMMENT 'JSON [{name, regex, desc}] 인자 규칙',
            `guide`      TEXT         NULL COMMENT 'fix: 수정 지침(대상 파일, 바꿀 방식, 적용 범위)',
            `auto`       TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1=조건이 맞으면 봇이 스스로 답변',
            `enabled`    TINYINT(1)   NOT NULL DEFAULT 1,
            `updated_by` VARCHAR(190) NULL,
            `created_at` DATETIME     NOT NULL,
            `updated_at` DATETIME     NOT NULL,
            PRIMARY KEY (`id`)
        ) $E
    ");

    // 처리 지침마다 붙이는 자동화 문서(md). 그 문의를 어떻게 자동으로 처리하는지 적은 글이다
    if (!in_array('doc_md', $pdo->query("SHOW COLUMNS FROM `slackai_playbooks`")->fetchAll(PDO::FETCH_COLUMN), true)) {
        $pdo->exec("ALTER TABLE `slackai_playbooks` ADD COLUMN `doc_md` MEDIUMTEXT NULL COMMENT '자동화 문서(md)' AFTER `guide`");
    }
    // 조치 지침을 ai-coach 처리 기록의 주제에 잇는다: 새 티켓이 그 주제의 "서버 조치" 기록과 같은 건으로 대조되면 이 지침이 붙는다
    if (!in_array('topic_key', $pdo->query("SHOW COLUMNS FROM `slackai_playbooks`")->fetchAll(PDO::FETCH_COLUMN), true)) {
        $pdo->exec("ALTER TABLE `slackai_playbooks` ADD COLUMN `topic_key` VARCHAR(60) NULL COMMENT 'action: 이어 둔 처리 기록 주제(slackai_coach_topics.topic_key)' AFTER `script`");
    }

    // AI 가 처리 기록을 바탕으로 등록한 초안 표시(lib/draft.php). 꺼진 상태로 등록되고 사람이 확인해 켠다
    if (!in_array('source', $pdo->query("SHOW COLUMNS FROM `slackai_playbooks`")->fetchAll(PDO::FETCH_COLUMN), true)) {
        $pdo->exec("ALTER TABLE `slackai_playbooks` ADD COLUMN `source` VARCHAR(10) NOT NULL DEFAULT '' COMMENT 'ai: AI 가 등록한 초안'");
    }

    // 운영 조치(action 지침 실행). 티켓당 1행: 미리 보기 → 실행 → 확인
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_actions` (
            `request_id`   VARCHAR(32)  NOT NULL,
            `playbook_id`  INT UNSIGNED NOT NULL,
            `builtin`      VARCHAR(20)  NULL COMMENT '내장 조치 이름(cronfix). NULL 이면 처리 지침의 등록된 스크립트',
            `args`         TEXT         NULL COMMENT 'JSON {이름: 값} 미리 보기 때의 인자',
            `target`       VARCHAR(8)   NOT NULL COMMENT 'test|ops',
            `state`        VARCHAR(14)  NOT NULL COMMENT 'preview_wait|previewed|apply_wait|verify_wait|done|nochange|failed',
            `preview`      MEDIUMTEXT   NULL COMMENT 'JSON 미리 보기 결과',
            `result`       MEDIUMTEXT   NULL COMMENT 'JSON 실행·확인 결과',
            `reply_md`     TEXT         NULL COMMENT '완료 답변',
            `verify_tries` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `requested_by` VARCHAR(190) NULL,
            `job_id`       BIGINT UNSIGNED NULL,
            `created_at`   DATETIME     NOT NULL,
            `updated_at`   DATETIME     NOT NULL,
            PRIMARY KEY (`request_id`)
        ) $E
    ");

    // 수정안. 티켓당 1행: 패치와 개발자의 결정, 커밋 기록, 긴급 배포 결과
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_proposals` (
            `request_id` VARCHAR(32)  NOT NULL,
            `status`     VARCHAR(10)  NOT NULL COMMENT 'proposed|committing|approved|rejected|committed|blocked',
            `summary_md` TEXT         NULL,
            `diff`       MEDIUMTEXT   NULL COMMENT '패치(unified diff)',
            `files`      TEXT         NULL COMMENT 'JSON [{file, csms45: same|differs|missing|new|\'\'}]',
            `lint`       TEXT         NULL COMMENT 'JSON [] php 문법 오류나 막힌 이유',
            `base`       VARCHAR(8)   NOT NULL DEFAULT 'school' COMMENT 'csms45(공통 소스 기준) | school(그 대학에만 해당)',
            `scope`      VARCHAR(12)  NULL COMMENT 'commit_only|apply_now|school',
            `school`     VARCHAR(120) NULL,
            `repo`       VARCHAR(300) NULL,
            `vcs`        VARCHAR(8)   NULL,
            `revision`   VARCHAR(80)  NULL COMMENT '수정안의 기준 커밋·리비전',
            `commit_id`  VARCHAR(40)  NULL COMMENT '개발자가 커밋한 뒤 기록한 커밋 아이디·리비전',
            `decided_by` VARCHAR(190) NULL,
            `decided_at` DATETIME     NULL,
            `deploy`     TEXT         NULL COMMENT 'JSON 적용·긴급 패치 상태·결과(target one|all)',
            `commit_msg` TEXT         NULL COMMENT '커밋 메시지(끝에 #bugfix 등)',
            `commit_info` TEXT        NULL COMMENT 'JSON 코드 반영 상태·결과(state wait|ok|failed, target csms45|school)',
            `reply_md`   TEXT         NULL COMMENT '승인하면 답변 초안으로 넣을 글',
            `model`      VARCHAR(60)  NULL,
            `cost_usd`   DECIMAL(10,4) NULL,
            `job_id`     BIGINT UNSIGNED NULL,
            `created_at` DATETIME     NOT NULL,
            `updated_at` DATETIME     NOT NULL,
            PRIMARY KEY (`request_id`)
        ) $E
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_settings` (
            `k`          VARCHAR(40)  NOT NULL COMMENT '설정 이름(slackai/lib/settings.php 의 SLACKAI_SETTINGS)',
            `v`          VARCHAR(190) NOT NULL,
            `updated_by` VARCHAR(190) NULL,
            `updated_at` DATETIME     NOT NULL,
            PRIMARY KEY (`k`)
        ) $E
    ");
    // 코드 반영 칸은 나중에 생겼다. 먼저 만들어진 표에는 없는 것만 더한다
    $have = $pdo->query("SHOW COLUMNS FROM `slackai_proposals`")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['commit_msg' => "TEXT NULL COMMENT '커밋 메시지(끝에 #bugfix 등)'",
              'commit_info' => "TEXT NULL COMMENT 'JSON 코드 반영 상태·결과'",
              'reply_md' => "TEXT NULL COMMENT '승인하면 답변 초안으로 넣을 글'",
              'playbook_id' => "INT NULL COMMENT '이 패치를 만든 수정 지침'",
              'ship' => "MEDIUMTEXT NULL COMMENT 'JSON 커밋·운영 배포 상태·결과(lib/ship.php)'"] as $col => $def) {
        if (in_array($col, $have, true)) continue;
        try {
            $pdo->exec("ALTER TABLE `slackai_proposals` ADD COLUMN `{$col}` {$def}");
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S21') throw $e;
        }
    }


    // 봇 답변에 달린 반응(👍/👎). 글 하나에 1행
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_feedback` (
            `channel`    VARCHAR(32) NOT NULL,
            `ts`         VARCHAR(32) NOT NULL,
            `request_id` VARCHAR(32) NOT NULL,
            `up`         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `down`       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `posted_at`  DATETIME    NOT NULL,
            `checked_at` DATETIME    NOT NULL,
            PRIMARY KEY (`channel`, `ts`)
        ) $E
    ");

    // 처리 결과(lib/results.php): 처리 지침이 한 일(테스트면 했을 일). 처리 결과 화면이 보여 준다
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_results` (
            `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `request_id`    VARCHAR(32)  NOT NULL,
            `playbook_id`   INT UNSIGNED NULL,
            `playbook_name` VARCHAR(190) NULL,
            `kind`          VARCHAR(10)  NOT NULL COMMENT 'reply | action | fix',
            `mode`          VARCHAR(10)  NOT NULL COMMENT 'test | auto | manual',
            `ok`            TINYINT      NULL,
            `title`         VARCHAR(255) NOT NULL,
            `summary`       TEXT         NULL,
            `body_md`       MEDIUMTEXT   NULL,
            `job_id`        BIGINT UNSIGNED NULL,
            `created_at`    DATETIME     NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_req` (`request_id`, `id`)
        ) $E
    ");

    // 누가 무엇을 눌렀고 워커가 무엇을 했는지
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_events` (
            `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `request_id` VARCHAR(32)  NULL,
            `job_id`     BIGINT UNSIGNED NULL,
            `actor`      VARCHAR(190) NOT NULL COMMENT '포털 이메일 | worker:host:pid | scan',
            `type`       VARCHAR(40)  NOT NULL,
            `detail`     TEXT         NULL COMMENT 'JSON',
            `created_at` DATETIME     NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_req` (`request_id`, `id`)
        ) $E
    ");
}
