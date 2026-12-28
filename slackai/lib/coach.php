<?php
/**
 * ai-coach 처리 기록. 사람이 ai-coach 로 티켓을 분석할 때마다 스킬이 한 건씩 보낸다(자동).
 * 새 문의가 오면 봇은 소스를 분석하지 않고 이 기록과 대조해 자동으로 처리할 수 있는 것만 가려낸다.
 *
 *  slackai_coach_runs    분석 1건(티켓 × 사람). 같은 사람이 같은 티켓을 다시 분석하면 덮어쓴다
 *  slackai_coach_topics  주제 키(같은 문의를 한 묶음으로 세는 이름)와 사람이 내린 판정
 *
 * 이름·학번·접속 정보는 받지 않는다(스킬이 빼고 보낸다). 여기서는 길이만 자른다.
 * SQL 은 테스트(sqlite)에서도 돌도록 표준 문장만 쓴다. 표 만들기(slackai_coach_migrate)만 MySQL 문법이다.
 */
require_once __DIR__ . '/similar.php';

/** 처리 방식: 이름과 자동 처리 경로 */
const SLACKAI_COACH_HANDLINGS = [
    'text'        => ['label' => '문구 수정',        'route' => '해당 파일만 받아 고친 뒤 바로 커밋·배포(소스 전체를 받지 않음)'],
    'guide'       => ['label' => '안내 답변',        'route' => '기록의 조치를 근거로 바로 답변'],
    'setting'     => ['label' => '설정 변경',        'route' => '설정 방법을 바로 답변'],
    'data'        => ['label' => '데이터 보정',      'route' => '확인 쿼리 → 보정을 승인받아 실행'],
    'server'      => ['label' => '서버 조치',        'route' => '등록된 스크립트·내장 조치 실행'],
    'code_common' => ['label' => '공통 소스 수정',   'route' => '같은 수정을 이 대학에 커밋·배포'],
    'code_school' => ['label' => '대학별 소스 수정', 'route' => ''],
    'feature'     => ['label' => '기능 개발',        'route' => ''],
    'unknown'     => ['label' => '미해결',           'route' => ''],
];
const SLACKAI_COACH_AUTO_LEVELS = ['auto' => '자동 가능', 'approve' => '승인 뒤 자동', 'manual' => '사람이 처리'];
const SLACKAI_COACH_SOURCE_DEPS = ['none' => '소스 무관', 'common' => '공통 소스', 'school' => '대학별 소스'];
const SLACKAI_COACH_ROUTES      = ['A' => '단순 문구 변경', 'B' => '코드 확인', 'C' => '데이터 확인'];
const SLACKAI_COACH_DECISIONS   = ['' => '미정', 'adopted' => '자동화하기로 함', 'done' => '자동화 완료', 'rejected' => '제외'];

// 자동화 후보 기준
const SLACKAI_COACH_READY_TICKETS = 3;      // 티켓이 이만큼 쌓이고
const SLACKAI_COACH_READY_SHARE   = 0.75;   // 처리 방식이 이 비율 이상 같고, 자동(승인 포함)으로 본 비율도 이 이상이며
const SLACKAI_COACH_SCHOOL_MAX    = 0.5;    // 대학별 소스에 기대는 비율이 이보다 낮을 때
const SLACKAI_COACH_DIFF_MAX      = 300000;
const SLACKAI_COACH_RECALL_MIN    = 0.12;   // 이보다 덜 비슷한 기록은 돌려주지 않는다

function slackai_coach_migrate(PDO $pdo) {
    $E = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_coach_runs` (
            `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ticket_id`    VARCHAR(40)  NOT NULL COMMENT '슬랙 레코드 ID(Rec…)',
            `ticket_url`   VARCHAR(500) NOT NULL DEFAULT '',
            `title`        VARCHAR(300) NOT NULL DEFAULT '',
            `school_name`  VARCHAR(120) NOT NULL DEFAULT '',
            `access_id`    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'EnvHub school_access.id',
            `project`      VARCHAR(80)  NOT NULL DEFAULT '',
            `moodle_ver`   VARCHAR(20)  NOT NULL DEFAULT '',
            `user_id`      INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `user_name`    VARCHAR(60)  NOT NULL DEFAULT '',
            `route`        CHAR(1)      NOT NULL DEFAULT '' COMMENT 'A 문구 | B 코드 | C 데이터',
            `handling`     VARCHAR(20)  NOT NULL COMMENT 'SLACKAI_COACH_HANDLINGS',
            `topic_key`    VARCHAR(60)  NOT NULL,
            `source_dep`   VARCHAR(10)  NOT NULL COMMENT 'none | common | school',
            `auto_level`   VARCHAR(10)  NOT NULL COMMENT 'auto | approve | manual',
            `auto_reason`  VARCHAR(500) NOT NULL DEFAULT '',
            `auto_steps`   TEXT         NULL COMMENT '다른 티켓에도 그대로 쓸 수 있게 적은 처리 절차',
            `auto_params`  VARCHAR(500) NOT NULL DEFAULT '' COMMENT '티켓마다 달라지는 값의 이름',
            `summary`      TEXT         NULL,
            `cause`        TEXT         NULL,
            `resolution`   TEXT         NULL,
            `reply`        TEXT         NULL COMMENT '고객에게 한(할) 답변 요지',
            `files`        TEXT         NULL COMMENT 'JSON. 본 파일·고친 파일 경로',
            `queries`      TEXT         NULL COMMENT 'JSON. 확인에 쓴 조회 SQL(값은 자리표시)',
            `diff`         MEDIUMTEXT   NULL COMMENT '소스를 고쳤을 때의 패치',
            `commit_id`    VARCHAR(40)  NOT NULL DEFAULT '' COMMENT '나중에 커밋할 때 붙는다',
            `commit_repo`  VARCHAR(300) NOT NULL DEFAULT '',
            `db_queries`   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `used_logs`    TINYINT      NOT NULL DEFAULT 0,
            `fixed`        TINYINT      NOT NULL DEFAULT 0 COMMENT '소스를 고쳤는가',
            `resolved`     TINYINT      NOT NULL DEFAULT 0 COMMENT '원인이 확정됐는가',
            `wrong`        TINYINT      NOT NULL DEFAULT 0 COMMENT '사람이 틀렸다고 표시. 대조에 쓰지 않는다',
            `wrong_note`   VARCHAR(500) NOT NULL DEFAULT '',
            `wrong_by`     VARCHAR(60)  NOT NULL DEFAULT '',
            `created_at`   DATETIME     NOT NULL,
            `updated_at`   DATETIME     NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_ticket_user` (`ticket_id`, `user_id`),
            KEY `ix_topic` (`topic_key`),
            KEY `ix_updated` (`updated_at`)
        ) $E COMMENT='ai-coach 처리 기록'
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_coach_topics` (
            `topic_key`       VARCHAR(60)  NOT NULL,
            `label`           VARCHAR(120) NOT NULL,
            `decision`        VARCHAR(10)  NOT NULL DEFAULT '' COMMENT '사람의 판정: adopted | done | rejected',
            `note`            VARCHAR(500) NOT NULL DEFAULT '',
            `decided_by`      VARCHAR(60)  NOT NULL DEFAULT '',
            `decided_at`      DATETIME     NULL,
            `auto_off`        TINYINT      NOT NULL DEFAULT 0 COMMENT '자동 처리 실패로 꺼짐. 사람이 다시 켠다',
            `auto_off_reason` VARCHAR(300) NOT NULL DEFAULT '',
            `created_at`      DATETIME     NOT NULL,
            PRIMARY KEY (`topic_key`)
        ) $E COMMENT='ai-coach 문의 주제와 자동화 판정'
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `slackai_ticket_commits` (
            `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ticket_id`   VARCHAR(40)  NOT NULL COMMENT '슬랙 레코드 ID(Rec…)',
            `commit_id`   VARCHAR(40)  NOT NULL COMMENT 'git 해시 또는 r리비전',
            `commit_repo` VARCHAR(300) NOT NULL DEFAULT '',
            `diff`        MEDIUMTEXT   NULL COMMENT '그 커밋의 변경 내용(선택)',
            `note`        VARCHAR(300) NOT NULL DEFAULT '',
            `user_name`   VARCHAR(60)  NOT NULL DEFAULT '',
            `created_at`  DATETIME     NOT NULL,
            `updated_at`  DATETIME     NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_ticket_commit` (`ticket_id`, `commit_id`)
        ) $E COMMENT='티켓에 붙인 커밋(ai-coach 기록 없이 처리한 티켓용)'
    ");
    // 이 주제의 처리 지침 초안을 AI 가 이미 만들었는지(lib/draft.php). 주제마다 한 번만 만든다
    if (!in_array('pb_drafted', $pdo->query("SHOW COLUMNS FROM `slackai_coach_topics`")->fetchAll(PDO::FETCH_COLUMN), true)) {
        try {
            $pdo->exec("ALTER TABLE `slackai_coach_topics` ADD COLUMN `pb_drafted` TINYINT NOT NULL DEFAULT 0 COMMENT '처리 지침 초안을 AI 가 만들었다'");
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S21') throw $e;
        }
    }
    // 실제 커밋의 변경 내용(AI 가 제안한 수정 diff 와 비교한다)과 누가 언제 붙였는지
    $have = $pdo->query("SHOW COLUMNS FROM `slackai_coach_runs`")->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
        'commit_diff' => "MEDIUMTEXT NULL COMMENT '실제 커밋의 변경 내용. diff(AI 제안)와 비교한다' AFTER `commit_repo`",
        'commit_by'   => "VARCHAR(60) NOT NULL DEFAULT '' COMMENT '커밋을 붙인 사람' AFTER `commit_diff`",
        'commit_at'   => "DATETIME NULL AFTER `commit_by`",
    ] as $col => $def) {
        if (in_array($col, $have, true)) continue;
        try {
            $pdo->exec("ALTER TABLE `slackai_coach_runs` ADD COLUMN `{$col}` {$def}");
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S21') throw $e;
        }
    }
}

function slackai_coach_cut($s, int $n): string {
    $s = trim(mb_scrub(is_scalar($s) ? (string)$s : '', 'UTF-8'));
    return mb_strlen($s, 'UTF-8') > $n ? mb_substr($s, 0, $n, 'UTF-8') : $s;
}

/** 주제 키: 영문 소문자·숫자·하이픈. 그 밖의 글자는 하이픈으로 바꾼다 */
function slackai_coach_slug($s): string {
    $s = strtolower(trim(is_scalar($s) ? (string)$s : ''));
    $s = trim((string)preg_replace('/[^a-z0-9]+/', '-', $s), '-');
    return substr($s, 0, 60);
}

/** 슬랙 주소나 글에서 레코드 ID 를 꺼낸다 */
function slackai_coach_ticket_id($s): string {
    return preg_match('/\b(Rec[A-Z0-9]{6,30})\b/', is_scalar($s) ? (string)$s : '', $m) ? $m[1] : '';
}

/** 글 목록을 JSON 으로: 빈 것은 버리고 개수·길이를 자른다 */
function slackai_coach_list($v, int $max, int $len): string {
    $out = [];
    foreach (is_array($v) ? $v : [] as $x) {
        $x = slackai_coach_cut($x, $len);
        if ($x !== '' && count($out) < $max) $out[] = $x;
    }
    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * 스킬이 보낸 값을 확인해 저장할 모양으로 만든다.
 * @throws InvalidArgumentException 꼭 있어야 하는 값이 없거나 정해진 값이 아닐 때
 */
function slackai_coach_clean(array $in): array {
    $ticket = slackai_coach_ticket_id($in['ticket_id'] ?? '') ?: slackai_coach_ticket_id($in['ticket_url'] ?? '');
    if ($ticket === '') throw new InvalidArgumentException('ticket_url 에서 슬랙 레코드 ID(Rec…)를 찾지 못했습니다');
    $handling = (string)($in['handling'] ?? '');
    if (!isset(SLACKAI_COACH_HANDLINGS[$handling])) throw new InvalidArgumentException('handling 은 ' . implode(' · ', array_keys(SLACKAI_COACH_HANDLINGS)) . ' 중 하나입니다');
    $topic = slackai_coach_slug($in['topic_key'] ?? '');
    if ($topic === '') throw new InvalidArgumentException('topic_key 가 필요합니다(영문 소문자·숫자·하이픈)');
    $dep = (string)($in['source_dep'] ?? '');
    if (!isset(SLACKAI_COACH_SOURCE_DEPS[$dep])) throw new InvalidArgumentException('source_dep 는 none · common · school 중 하나입니다');
    $auto = (string)($in['auto_level'] ?? '');
    if (!isset(SLACKAI_COACH_AUTO_LEVELS[$auto])) throw new InvalidArgumentException('auto_level 은 auto · approve · manual 중 하나입니다');
    $summary = slackai_coach_cut($in['summary'] ?? '', 2000);
    if ($summary === '') throw new InvalidArgumentException('summary 가 필요합니다');
    $diff = is_string($in['diff'] ?? null) ? mb_scrub($in['diff'], 'UTF-8') : '';
    if (strlen($diff) > SLACKAI_COACH_DIFF_MAX) throw new InvalidArgumentException('diff 가 너무 큽니다');
    $route = strtoupper(slackai_coach_cut($in['route'] ?? '', 1));
    $params = $in['auto_params'] ?? '';

    return [
        'ticket_id'   => $ticket,
        'ticket_url'  => slackai_coach_cut($in['ticket_url'] ?? '', 500),
        'title'       => slackai_coach_cut($in['title'] ?? '', 300),
        'school_name' => slackai_coach_cut($in['school_name'] ?? '', 120),
        'access_id'   => max(0, (int)($in['access_id'] ?? 0)),
        'project'     => slackai_coach_cut($in['project'] ?? '', 80),
        'moodle_ver'  => slackai_coach_cut($in['moodle_ver'] ?? '', 20),
        'route'       => isset(SLACKAI_COACH_ROUTES[$route]) ? $route : '',
        'handling'    => $handling,
        'topic_key'   => $topic,
        'topic_label' => slackai_coach_cut($in['topic_label'] ?? '', 120),
        'source_dep'  => $dep,
        'auto_level'  => $auto,
        'auto_reason' => slackai_coach_cut($in['auto_reason'] ?? '', 500),
        'auto_steps'  => slackai_coach_cut($in['auto_steps'] ?? '', 4000),
        'auto_params' => slackai_coach_cut(is_array($params) ? implode(', ', array_filter($params, 'is_scalar')) : $params, 500),
        'summary'     => $summary,
        'cause'       => slackai_coach_cut($in['cause'] ?? '', 4000),
        'resolution'  => slackai_coach_cut($in['resolution'] ?? '', 4000),
        'reply'       => slackai_coach_cut($in['reply'] ?? '', 4000),
        'files'       => slackai_coach_list($in['files'] ?? [], 30, 300),
        'queries'     => slackai_coach_list($in['queries'] ?? [], 10, 3000),
        'diff'        => $diff,
        'db_queries'  => max(0, min(999, (int)($in['db_queries'] ?? 0))),
        'used_logs'   => (int)!empty($in['used_logs']),
        'fixed'       => (int)(!empty($in['fixed']) || $diff !== ''),
        'resolved'    => (int)!empty($in['resolved']),
    ];
}

/**
 * 분석 1건을 저장한다. 같은 사람이 같은 티켓을 다시 보내면 덮어쓴다(틀림 표시는 풀린다).
 * @param array $row slackai_coach_clean() 의 결과
 * @param array $user portal_users 행
 * @return int slackai_coach_runs.id
 */
function slackai_coach_record(PDO $pdo, array $row, array $user, string $now): int {
    $label = $row['topic_label'];
    unset($row['topic_label']);
    $st = $pdo->prepare("SELECT 1 FROM slackai_coach_topics WHERE topic_key = ?");
    $st->execute([$row['topic_key']]);
    if (!$st->fetchColumn()) {
        $pdo->prepare("INSERT INTO slackai_coach_topics (topic_key, label, created_at) VALUES (?, ?, ?)")
            ->execute([$row['topic_key'], $label !== '' ? $label : $row['topic_key'], $now]);
    }

    $row['user_name'] = slackai_coach_cut($user['name'] ?? '', 60);
    $row['updated_at'] = $now;
    $uid = (int)$user['id'];
    $st = $pdo->prepare("SELECT id FROM slackai_coach_runs WHERE ticket_id = ? AND user_id = ?");
    $st->execute([$row['ticket_id'], $uid]);
    $id = (int)$st->fetchColumn();
    if ($id) {
        $row += ['wrong' => 0, 'wrong_note' => '', 'wrong_by' => ''];
        $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($row)));
        $pdo->prepare("UPDATE slackai_coach_runs SET $set WHERE id = ?")->execute([...array_values($row), $id]);
        return $id;
    }
    $row['user_id'] = $uid;
    $row['created_at'] = $now;
    $cols = implode(', ', array_keys($row));
    $pdo->prepare("INSERT INTO slackai_coach_runs ($cols) VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ")")
        ->execute(array_values($row));
    return (int)$pdo->lastInsertId();
}

/** 커밋 아이디 다듬기: git 해시(7~40자) 또는 svn 리비전(r1234, 숫자만 적어도 된다). 아니면 '' */
function slackai_coach_commit_id($s): string {
    $s = strtolower(trim((string)$s));
    if (preg_match('/^\d{1,6}$/', $s)) return 'r' . $s;
    return preg_match('/^(?:[0-9a-f]{7,40}|r\d{1,9})$/', $s) ? $s : '';
}

/**
 * 커밋을 그 티켓의 기록에 붙인다(ai-coach 세션에서 커밋했을 때, 또는 커밋 명령이 부른다).
 * 함께 온 diff 는 "실제 커밋" 으로 따로 둔다 — 기록의 패치(AI 가 제안한 수정)와 비교하려고 덮어쓰지 않는다.
 * @return int 붙인 기록 수
 */
function slackai_coach_link(PDO $pdo, string $ticket, string $commit, string $repo, string $diff, string $now, string $by = ''): int {
    $ticket = slackai_coach_ticket_id($ticket);
    if ($ticket === '') throw new InvalidArgumentException('티켓 ID(Rec…)가 필요합니다');
    if (!preg_match('/^(?:[0-9a-f]{7,40}|r\d{1,9})$/', $commit)) throw new InvalidArgumentException('커밋 아이디(git 해시나 r리비전)가 아닙니다');
    if (strlen($diff) > SLACKAI_COACH_DIFF_MAX) $diff = '';
    $diff = trim($diff) === '' ? null : mb_scrub($diff, 'UTF-8');
    // commit_diff 를 먼저 정한다(MySQL 은 SET 을 왼쪽부터 적용한다). diff 가 없으면 같은 커밋일 때만 전 것을 둔다
    $st = $pdo->prepare("UPDATE slackai_coach_runs SET commit_diff = CASE WHEN ? IS NOT NULL THEN ? WHEN commit_id = ? THEN commit_diff ELSE NULL END,
                         commit_id = ?, commit_repo = ?, commit_by = ?, commit_at = ?, fixed = 1, updated_at = ? WHERE ticket_id = ?");
    $st->execute([$diff, $diff, $commit, $commit, slackai_coach_cut($repo, 300), slackai_coach_cut($by, 60), $now, $now, $ticket]);
    return $st->rowCount();
}

/**
 * 화면에서 기록 한 건에 커밋 아이디(또는 리비전)를 직접 적는다. 세션에서 커밋하지 않아 자동으로 붙지 않은 기록용이다.
 * $commit 이 비면 붙인 커밋을 지운다. $diff(선택)는 그 커밋의 변경 내용을 붙여 넣은 것 — 있으면 AI 제안과 비교한다.
 */
function slackai_coach_commit_set(PDO $pdo, int $id, string $commit, string $diff, string $by, string $now): void {
    $raw = trim($commit);
    $cid = slackai_coach_commit_id($raw);
    if ($raw !== '' && $cid === '') throw new InvalidArgumentException('커밋 아이디(git 해시 7자 이상)나 svn 리비전(r1234)을 적으세요');
    if (strlen($diff) > SLACKAI_COACH_DIFF_MAX) throw new InvalidArgumentException('diff 가 너무 큽니다');
    $diff = trim(mb_scrub($diff, 'UTF-8')) === '' ? null : mb_scrub($diff, 'UTF-8');
    if ($cid === '') {
        $st = $pdo->prepare("UPDATE slackai_coach_runs SET commit_id = '', commit_repo = '', commit_diff = NULL, commit_by = '', commit_at = NULL WHERE id = ?");
        $st->execute([$id]);
    } else {
        // diff 를 주지 않았으면 전에 붙은 것을 그대로 둔다(같은 커밋일 때만. 커밋이 바뀌면 지운다)
        $st = $pdo->prepare("UPDATE slackai_coach_runs SET commit_diff = CASE WHEN ? IS NOT NULL THEN ? WHEN commit_id = ? THEN commit_diff ELSE NULL END,
                             commit_id = ?, commit_by = ?, commit_at = ?, fixed = 1 WHERE id = ?");
        $st->execute([$diff, $diff, $cid, $cid, slackai_coach_cut($by, 60), $now, $id]);
    }
    $chk = $pdo->prepare("SELECT 1 FROM slackai_coach_runs WHERE id = ?");
    $chk->execute([$id]);
    if (!$chk->fetchColumn()) throw new InvalidArgumentException('없는 기록입니다');
}

/**
 * 티켓에 커밋을 붙인다. ai-coach 처리 기록이 없는 티켓(사람이 그냥 고쳐 커밋한 것)에도 커밋을 남기려는 것이다.
 * 한 티켓에 여러 커밋을 붙일 수 있고, 같은 커밋을 다시 넣으면 고친다($diff 가 비면 전에 넣은 diff 는 그대로 둔다).
 * @return int 그 줄의 id
 */
function slackai_ticket_commit_set(PDO $pdo, string $ticket, string $commit, string $repo, string $diff, string $note, string $by, string $now): int {
    $ticket = slackai_coach_ticket_id($ticket);
    if ($ticket === '') throw new InvalidArgumentException('티켓 ID(Rec…)가 필요합니다');
    $cid = slackai_coach_commit_id($commit);
    if ($cid === '') throw new InvalidArgumentException('커밋 아이디(git 해시 7자 이상)나 svn 리비전(r1234)을 적으세요');
    if (strlen($diff) > SLACKAI_COACH_DIFF_MAX) throw new InvalidArgumentException('diff 가 너무 큽니다');
    $diff = trim(mb_scrub($diff, 'UTF-8')) === '' ? null : mb_scrub($diff, 'UTF-8');
    $st = $pdo->prepare("SELECT id FROM slackai_ticket_commits WHERE ticket_id = ? AND commit_id = ?");
    $st->execute([$ticket, $cid]);
    if ($id = (int)$st->fetchColumn()) {
        $pdo->prepare("UPDATE slackai_ticket_commits SET commit_repo = CASE WHEN ? <> '' THEN ? ELSE commit_repo END, diff = COALESCE(?, diff),
                       note = CASE WHEN ? <> '' THEN ? ELSE note END, user_name = ?, updated_at = ? WHERE id = ?")
            ->execute([$r = slackai_coach_cut($repo, 300), $r, $diff, $n = slackai_coach_cut($note, 300), $n, slackai_coach_cut($by, 60), $now, $id]);
        return $id;
    }
    $pdo->prepare("INSERT INTO slackai_ticket_commits (ticket_id, commit_id, commit_repo, diff, note, user_name, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$ticket, $cid, slackai_coach_cut($repo, 300), $diff, slackai_coach_cut($note, 300), slackai_coach_cut($by, 60), $now, $now]);
    return (int)$pdo->lastInsertId();
}

/** 티켓에 붙인 커밋 한 줄을 지운다 */
function slackai_ticket_commit_del(PDO $pdo, int $id): void {
    $st = $pdo->prepare("DELETE FROM slackai_ticket_commits WHERE id = ?");
    $st->execute([$id]);
    if (!$st->rowCount()) throw new InvalidArgumentException('없는 커밋입니다');
}

/**
 * 티켓에 붙은 커밋들(최근 것부터). $aiDiff 가 있으면(봇이 만든 수정안) 그것과 견준 결과를 compare 에 넣는다.
 * @return array<int, array{id:int, commit_id:string, commit_repo:string, diff:string, diff_cut:bool, note:string, user_name:string, updated_at:string, compare:?array}>
 */
function slackai_ticket_commits(PDO $pdo, string $rid, string $aiDiff = ''): array {
    $st = $pdo->prepare("SELECT id, commit_id, commit_repo, diff, note, user_name, updated_at FROM slackai_ticket_commits WHERE ticket_id = ? ORDER BY updated_at DESC, id DESC LIMIT 20");
    $st->execute([$rid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $diff = (string)($r['diff'] ?? '');
        $cut = strlen($diff) > 60000;
        $out[] = ['id' => (int)$r['id'], 'commit_id' => (string)$r['commit_id'], 'commit_repo' => (string)$r['commit_repo'],
                  'compare' => $aiDiff !== '' && $diff !== '' ? slackai_coach_compare($aiDiff, $diff) : null,
                  'diff' => $cut ? mb_strcut($diff, 0, 60000, 'UTF-8') : $diff, 'diff_cut' => $cut,
                  'note' => (string)$r['note'], 'user_name' => (string)$r['user_name'], 'updated_at' => (string)$r['updated_at']];
    }
    return $out;
}

/**
 * 패치에서 파일마다 바뀐 줄을 뽑는다(더한 줄과 뺀 줄. 앞뒤 공백은 무시). git · svn 의 unified diff 를 읽는다.
 * @return array<string, array<string, true>> 파일 경로 → {"+줄" | "-줄" => true}
 */
function slackai_diff_changes(string $diff): array {
    $out = []; $file = '';
    foreach (preg_split('/\R/u', $diff) as $ln) {
        if (strncmp($ln, '+++ ', 4) === 0) {
            $p = trim(preg_replace('/\t.*$/', '', substr($ln, 4)));          // svn: "+++ 경로\t(revision 12)"
            $p = preg_replace('#^[ab]/#', '', $p);
            $file = $p === '/dev/null' ? $file : str_replace('\\', '/', $p);
            if ($file !== '') $out[$file] ??= [];
            continue;
        }
        if (strncmp($ln, '--- ', 4) === 0) {
            $p = preg_replace('#^[ab]/#', '', trim(preg_replace('/\t.*$/', '', substr($ln, 4))));
            if ($p !== '/dev/null') $file = str_replace('\\', '/', $p);          // 지운 파일은 +++ 가 /dev/null 이다
            continue;
        }
        if ($file === '' || $ln === '' || ($ln[0] !== '+' && $ln[0] !== '-')) continue;
        $text = trim(substr($ln, 1));
        if ($text !== '') $out[$file][$ln[0] . $text] = true;
    }
    return array_filter($out);
}

/**
 * AI 가 제안한 수정과 실제 커밋을 파일 단위로 견준다.
 * @return array|null 둘 중 하나라도 없으면 null.
 *   {verdict: same|partial|different, similarity: 0~1, files: [{file, verdict: same|partial|different|ai_only|commit_only, ai, commit, shared}]}
 */
function slackai_coach_compare(string $aiDiff, string $commitDiff): ?array {
    $ai = slackai_diff_changes($aiDiff);
    $co = slackai_diff_changes($commitDiff);
    if (!$ai || !$co) return null;
    // 저장소가 달라 경로 앞부분이 다를 수 있다(csms45 ↔ 대학 저장소). 한쪽이 다른 쪽의 끝과 같으면 같은 파일로 본다
    $pair = [];
    foreach (array_keys($ai) as $a) {
        foreach (array_keys($co) as $c) {
            if (in_array($c, $pair, true)) continue;
            if ($a === $c || str_ends_with($a, '/' . $c) || str_ends_with($c, '/' . $a)) { $pair[$a] = $c; break; }
        }
    }
    $files = []; $shared = 0; $union = 0;
    foreach ($ai as $a => $la) {
        $lc = isset($pair[$a]) ? $co[$pair[$a]] : [];
        $s = count(array_intersect_key($la, $lc));
        $u = count($la + $lc);
        $shared += $s; $union += $u;
        $files[] = ['file' => $a, 'verdict' => !isset($pair[$a]) ? 'ai_only' : ($s === $u ? 'same' : ($s > 0 ? 'partial' : 'different')),
                    'ai' => count($la), 'commit' => count($lc), 'shared' => $s];
    }
    foreach ($co as $c => $lc) {
        if (in_array($c, $pair, true)) continue;
        $union += count($lc);
        $files[] = ['file' => $c, 'verdict' => 'commit_only', 'ai' => 0, 'commit' => count($lc), 'shared' => 0];
    }
    $sim = $union ? round($shared / $union, 3) : 0.0;
    return ['verdict' => $sim >= 0.999 ? 'same' : ($shared > 0 ? 'partial' : 'different'), 'similarity' => $sim, 'files' => $files];
}

/** 기록을 틀림으로 표시하거나 푼다. 틀림 표시된 기록은 대조·집계에 쓰지 않는다 */
function slackai_coach_mark(PDO $pdo, int $id, bool $wrong, string $note, string $by, string $now): void {
    $st = $pdo->prepare("UPDATE slackai_coach_runs SET wrong = ?, wrong_note = ?, wrong_by = ?, updated_at = ? WHERE id = ?");
    $st->execute([(int)$wrong, $wrong ? slackai_coach_cut($note, 500) : '', $wrong ? slackai_coach_cut($by, 60) : '', $now, $id]);
    if (!$st->rowCount()) throw new InvalidArgumentException('없는 기록입니다');
}

/** 가장 많은 값과 그 비율 */
function slackai_coach_mode(array $values): array {
    if (!$values) return ['', 0.0];
    $c = array_count_values($values);
    arsort($c);
    $top = (string)array_key_first($c);
    return [$top, round($c[$top] / count($values), 3)];
}

/**
 * 주제 하나의 자동화 단계.
 *  ready  티켓이 충분히 쌓였고 처리 방식이 한결같으며 대학별 소스에 기대지 않는다 → 자동화 후보
 *  watch  두 번 이상 들어왔다 → 지켜본다
 */
function slackai_coach_tier(array $t): string {
    if ($t['tickets'] >= SLACKAI_COACH_READY_TICKETS && $t['handling_share'] >= SLACKAI_COACH_READY_SHARE
        && $t['auto_share'] >= SLACKAI_COACH_READY_SHARE && $t['school_share'] < SLACKAI_COACH_SCHOOL_MAX) return 'ready';
    return $t['tickets'] >= 2 ? 'watch' : '';
}

/**
 * 주제별 집계. 틀림 표시된 기록은 빼고, 같은 티켓을 여러 사람이 분석했으면 가장 나중 것 하나만 센다.
 * @return array[] 후보(ready) → 관찰(watch) → 나머지 순, 같은 단계 안에서는 티켓이 많은 순
 */
function slackai_coach_topics(PDO $pdo): array {
    $topics = [];
    foreach ($pdo->query("SELECT * FROM slackai_coach_topics") as $t) {
        $topics[$t['topic_key']] = ['key' => $t['topic_key'], 'label' => $t['label'], 'decision' => (string)$t['decision'], 'note' => (string)$t['note'],
                                    'decided_by' => (string)$t['decided_by'], 'decided_at' => $t['decided_at'],
                                    'auto_off' => (int)$t['auto_off'], 'auto_off_reason' => (string)$t['auto_off_reason'], 'runs' => []];
    }
    $rows = $pdo->query("SELECT topic_key, ticket_id, school_name, handling, auto_level, source_dep, updated_at
                         FROM slackai_coach_runs WHERE wrong = 0 ORDER BY updated_at, id");
    foreach ($rows as $r) {
        if (isset($topics[$r['topic_key']])) $topics[$r['topic_key']]['runs'][$r['ticket_id']] = $r;   // 같은 티켓은 나중 것이 남는다
    }
    $out = [];
    foreach ($topics as $t) {
        $runs = array_values($t['runs']);
        unset($t['runs']);
        if (!$runs) continue;
        $n = count($runs);
        [$handling, $share] = slackai_coach_mode(array_column($runs, 'handling'));
        $t += [
            'tickets'        => $n,
            'schools'        => count(array_unique(array_filter(array_column($runs, 'school_name'), 'strlen'))),
            'handling'       => $handling,
            'handling_share' => $share,
            'auto_share'     => round(count(array_filter($runs, fn($r) => $r['auto_level'] !== 'manual')) / $n, 3),
            'school_share'   => round(count(array_filter($runs, fn($r) => $r['source_dep'] === 'school')) / $n, 3),
            'last_at'        => max(array_column($runs, 'updated_at')),
        ];
        $t['tier'] = slackai_coach_tier($t);
        $out[] = $t;
    }
    $rank = ['ready' => 0, 'watch' => 1, '' => 2];
    usort($out, fn($a, $b) => [$rank[$a['tier']], -$a['tickets'], $a['key']] <=> [$rank[$b['tier']], -$b['tickets'], $b['key']]);
    return $out;
}

/** DB 행을 화면·스킬에 줄 모양으로. 패치는 따로 달라고 할 때만 싣는다 */
function slackai_coach_row(array $r, bool $withDiff = false): array {
    foreach (['id', 'access_id', 'user_id', 'db_queries', 'used_logs', 'fixed', 'resolved', 'wrong'] as $c) $r[$c] = (int)$r[$c];
    foreach (['files', 'queries'] as $c) $r[$c] = json_decode((string)$r[$c], true) ?: [];
    $r['has_diff'] = (string)($r['diff'] ?? '') !== '';
    $r['has_commit_diff'] = (string)($r['commit_diff'] ?? '') !== '';
    if (!$withDiff) unset($r['diff'], $r['commit_diff']);
    return $r;
}

/** 기록 목록(최신순, 패치 없음). $f: topic · handling · q · wrong(1 이면 틀림 표시만) · limit */
function slackai_coach_runs(PDO $pdo, array $f = []): array {
    $where = []; $args = [];
    if (($f['topic'] ?? '') !== '') { $where[] = 'topic_key = ?'; $args[] = slackai_coach_slug($f['topic']); }
    if (isset(SLACKAI_COACH_HANDLINGS[$f['handling'] ?? ''])) { $where[] = 'handling = ?'; $args[] = $f['handling']; }
    if (!empty($f['wrong'])) $where[] = 'wrong = 1';
    $q = slackai_coach_cut($f['q'] ?? '', 100);
    if ($q !== '') {
        $where[] = "(title LIKE ? ESCAPE '!' OR school_name LIKE ? ESCAPE '!' OR summary LIKE ? ESCAPE '!' OR user_name LIKE ? ESCAPE '!')";
        array_push($args, ...array_fill(0, 4, '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%'));
    }
    $limit = max(1, min(500, (int)($f['limit'] ?? 200)));
    $st = $pdo->prepare("SELECT * FROM slackai_coach_runs" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY updated_at DESC, id DESC LIMIT $limit");
    $st->execute($args);
    return array_map('slackai_coach_row', $st->fetchAll(PDO::FETCH_ASSOC));
}

/** 기록 한 건(패치 포함). 없으면 null */
function slackai_coach_run(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare("SELECT * FROM slackai_coach_runs WHERE id = ?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? slackai_coach_row($r, true) : null;
}

/**
 * 이 티켓을 ai-coach 로 처리한 기록(최신순, 사람마다 한 건). 목록 화면이 티켓 안에서 바로 보여 준다.
 * 패치는 앞부분만 싣는다(전체는 처리 기록 화면). 이름표(처리 방식·자동화 등)를 함께 붙인다.
 */
function slackai_coach_for_ticket(PDO $pdo, string $rid): array {
    $st = $pdo->prepare("SELECT r.*, t.label AS topic_label FROM slackai_coach_runs r
                         LEFT JOIN slackai_coach_topics t ON t.topic_key = r.topic_key
                         WHERE r.ticket_id = ? ORDER BY r.updated_at DESC, r.id DESC LIMIT 10");
    $st->execute([$rid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r = slackai_coach_row($r, true);
        $r['diff'] = (string)($r['diff'] ?? '');
        $r['diff_cut'] = strlen($r['diff']) > 60000;
        // AI 가 제안한 수정과 실제 커밋의 비교(둘 다 있을 때만). 자르기 전의 전체로 견준다
        $r['commit_diff'] = (string)($r['commit_diff'] ?? '');
        $r['compare'] = slackai_coach_compare($r['diff'], $r['commit_diff']);
        if ($r['diff_cut']) $r['diff'] = mb_strcut($r['diff'], 0, 60000, 'UTF-8');
        $r['commit_diff_cut'] = strlen($r['commit_diff']) > 60000;
        if ($r['commit_diff_cut']) $r['commit_diff'] = mb_strcut($r['commit_diff'], 0, 60000, 'UTF-8');
        $r['topic_label']    = (string)($r['topic_label'] ?? '') ?: $r['topic_key'];
        $r['handling_label'] = SLACKAI_COACH_HANDLINGS[$r['handling']]['label'] ?? $r['handling'];
        $r['source_label']   = SLACKAI_COACH_SOURCE_DEPS[$r['source_dep']] ?? '';
        $r['auto_label']     = SLACKAI_COACH_AUTO_LEVELS[$r['auto_level']] ?? '';
        $r['route_label']    = SLACKAI_COACH_ROUTES[$r['route']] ?? '';
        $out[] = $r;
    }
    return $out;
}

/**
 * 문의 글과 비슷한 기록을 점수순으로. 틀림 표시된 것과 $exceptTicket 의 기록은 뺀다.
 * 점수는 업무 화면의 유사 문의와 같은 계산이다(토큰 IDF² 가중 코사인, 제목 0.6 + 전체 0.4).
 * 같은 대학의 기록은 same_school 로 표시한다.
 */
function slackai_coach_recall(PDO $pdo, string $title, string $body, string $school = '', string $exceptTicket = '', int $limit = 5): array {
    $labels = $pdo->query("SELECT topic_key, label FROM slackai_coach_topics")->fetchAll(PDO::FETCH_KEY_PAIR);
    $rows = $pdo->query("SELECT * FROM slackai_coach_runs WHERE wrong = 0 ORDER BY updated_at DESC, id DESC LIMIT 3000")->fetchAll(PDO::FETCH_ASSOC);
    $df = []; $docs = [];
    foreach ($rows as $r) {
        if ($exceptTicket !== '' && $r['ticket_id'] === $exceptTicket) continue;
        $tt = slackai_sim_toks($r['title']);
        $all = $tt + slackai_sim_toks(($labels[$r['topic_key']] ?? '') . ' ' . mb_substr((string)$r['summary'], 0, 600, 'UTF-8'));
        foreach ($all as $k => $_) $df[$k] = ($df[$k] ?? 0) + 1;
        $docs[] = ['row' => $r, 'tt' => $tt, 'all' => $all];
    }
    if (!$docs) return [];
    $N = count($docs);
    $w = fn($t) => log(1 + $N / max(1, ($df[$t] ?? 1)));
    $cos = function (array $q, array $d) use ($w) {
        if (!$q || !$d) return 0.0;
        $dot = 0; $nq = 0; $nd = 0;
        foreach ($q as $t => $_) { $x = $w($t); $x *= $x; $nq += $x; if (isset($d[$t])) $dot += $x; }
        foreach ($d as $t => $_) { $x = $w($t); $nd += $x * $x; }
        return ($nq && $nd) ? $dot / sqrt($nq * $nd) : 0.0;
    };
    $qt = slackai_sim_toks($title);
    $qa = $qt + slackai_sim_toks(mb_substr($body, 0, 600, 'UTF-8'));
    $school = trim($school);
    $out = [];
    foreach ($docs as $d) {
        $s = 0.6 * $cos($qt, $d['tt']) + 0.4 * $cos($qa, $d['all']);
        if ($s < SLACKAI_COACH_RECALL_MIN) continue;
        $r = slackai_coach_row($d['row']);
        $r['topic_label'] = $labels[$r['topic_key']] ?? $r['topic_key'];
        $r['score'] = round($s, 3);
        $r['same_school'] = $school !== '' && $r['school_name'] === $school;
        $out[] = $r;
    }
    usort($out, fn($a, $b) => [$b['score'], $b['id']] <=> [$a['score'], $a['id']]);
    return array_slice($out, 0, max(1, min(20, $limit)));
}

/** 주제에 사람의 판정을 남긴다. $autoOn 이 true 면 실패로 꺼진 자동 처리를 다시 켠다 */
function slackai_coach_decide(PDO $pdo, string $key, string $decision, string $note, string $label, string $by, string $now, bool $autoOn = false): void {
    if (!isset(SLACKAI_COACH_DECISIONS[$decision])) throw new InvalidArgumentException('decision 값이 올바르지 않습니다');
    $key = slackai_coach_slug($key);
    $st = $pdo->prepare("UPDATE slackai_coach_topics SET decision = ?, note = ?, decided_by = ?, decided_at = ? WHERE topic_key = ?");
    $st->execute([$decision, slackai_coach_cut($note, 500), slackai_coach_cut($by, 60), $now, $key]);
    $label = slackai_coach_cut($label, 120);
    if ($label !== '') $pdo->prepare("UPDATE slackai_coach_topics SET label = ? WHERE topic_key = ?")->execute([$label, $key]);
    if ($autoOn) $pdo->prepare("UPDATE slackai_coach_topics SET auto_off = 0, auto_off_reason = '' WHERE topic_key = ?")->execute([$key]);
}

/** 같은 문의인데 키가 갈린 주제를 하나로 합친다($from 의 기록을 $to 로 옮기고 $from 은 지운다) */
function slackai_coach_merge(PDO $pdo, string $from, string $to): int {
    $from = slackai_coach_slug($from); $to = slackai_coach_slug($to);
    if ($from === '' || $to === '' || $from === $to) throw new InvalidArgumentException('합칠 주제 둘을 골라 주세요');
    $st = $pdo->prepare("SELECT COUNT(*) FROM slackai_coach_topics WHERE topic_key IN (?, ?)");
    $st->execute([$from, $to]);
    if ((int)$st->fetchColumn() !== 2) throw new InvalidArgumentException('없는 주제입니다');
    $st = $pdo->prepare("UPDATE slackai_coach_runs SET topic_key = ? WHERE topic_key = ?");
    $st->execute([$to, $from]);
    $pdo->prepare("DELETE FROM slackai_coach_topics WHERE topic_key = ?")->execute([$from]);
    return $st->rowCount();
}
