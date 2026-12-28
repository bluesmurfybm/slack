<?php
/**
 * 접수 대조(플랜 2단계): 새 티켓을 사람이 ai-coach 로 처리한 기록과 대조해, 같은 방식으로 처리할 수 있는 것만 가린다.
 *
 *  0. 처리 기록이 하나도 없으면 아무것도 하지 않는다(모델을 부르지 않는다).
 *  1. 선별(가벼운 모델 한 번): 문의 글과 **주제 목록**(주제 이름·처리 방식·대표 요약)을 주고 맞을 만한 주제를 고르게 한다.
 *     단어가 겹치는지가 아니라 뜻으로 고르므로 표현이 달라도 찾는다. 맞는 주제가 없으면 여기서 끝난다 — 분석을 저장하지 않는다.
 *  2. 대조(모델 한 번): 고른 주제의 처리 기록을 주고 같은 문의인지와 신뢰도, 그 기록의 조치를 근거로 한 답변을 받는다.
 *  3. 갈래는 서버가 정한다(모델의 말만으로 정하지 않는다): 맞은 기록의 처리 방식과 주제의 판정으로.
 *       answer  안내·설정 → 봇이 시험 채널에 답변
 *       action  서버 조치 · code 같은 코드 수정 · text 문구 수정 → 시험 채널에 "자동화 후보" 로만 알린다(실행하지 않는다)
 *               단, 서버 조치는 그 주제에 사람이 조치 지침을 이어 두었으면(처리 지침 화면) 그 지침과 문의에서 뽑은 인자를 분석에 붙인다.
 *               그 뒤는 지침이 직접 맞은 티켓과 같다: 설정이 허용하면 미리 보기 → (자동 조건을 모두 채우면) 실행. lib/actions.php
 *       manual  맞는 기록은 있으나 사람이 처리할 일 · none 맞는 기록 없음 → 화면에만 남는다
 *  4. 주제에 이어 둔 지침이 붙지 않았으면(갈래와 상관없이) 켜져 있는 처리 지침의 "어떤 문의에 쓰는지" 와 한 번 더 대조한다.
 *     맞는 지침이 있으면 분석에 붙이고, 그 뒤는 그 지침의 설정(테스트 · 자동화)대로 간다. 등록된 지침이 처리 기록보다 먼저다.
 *  사람이 화면에서 [분석 요청] 을 누른 티켓은 대조가 아니라 전체 분석(lib/triage.php)을 한다.
 */
require_once __DIR__ . '/coach.php';
require_once __DIR__ . '/triage.php';
require_once __DIR__ . '/playbooks.php';

const SLACKAI_MATCH_CONF = 0.8;       // 모델이 같은 문의라고 본 신뢰도가 이 이상일 때만 갈래를 정한다
const SLACKAI_MATCH_MAX  = 5;         // 대조에 넣는 기록 수
const SLACKAI_MATCH_TOPICS_MAX = 150; // 선별에 넣는 주제 수(티켓이 많은 주제부터)
const SLACKAI_MATCH_PICK_MAX = 3;     // 선별이 고를 수 있는 주제 수
const SLACKAI_MATCH_ROUTES = [
    'answer' => '안내·설정 — 기록의 조치로 바로 답변',
    'action' => '서버 조치 — 같은 조치를 실행할 후보',
    'code'   => '같은 코드 수정 — 이 대학에도 적용할 후보',
    'text'   => '문구 수정 — 바로 고칠 후보',
    'manual' => '같은 건이지만 사람이 처리',
    'none'   => '맞는 처리 기록 없음',
];
/** 시험 채널에 "자동화 후보" 로 알리는 갈래 */
const SLACKAI_MATCH_NOTE_ROUTES = ['action', 'code', 'text'];

/**
 * 선별에 줄 주제 목록: 틀림 표시가 없는 기록이 있고, 사람이 '제외' 로 판정하지 않은 주제. $exceptTicket 의 기록만 있는 주제는 뺀다.
 * @return array[] [{key, label, handling, handling_label, tickets, sample}]
 */
function slackai_match_topics(PDO $pdo, string $exceptTicket = ''): array {
    $st = $pdo->prepare("SELECT topic_key, summary FROM slackai_coach_runs WHERE wrong = 0 AND ticket_id <> ? ORDER BY updated_at DESC, id DESC LIMIT 3000");
    $st->execute([$exceptTicket]);
    $sample = [];
    foreach ($st as $r) $sample[$r['topic_key']] ??= (string)$r['summary'];   // 주제마다 가장 최근 기록의 요약
    $out = [];
    foreach (slackai_coach_topics($pdo) as $t) {
        if ($t['decision'] === 'rejected' || !isset($sample[$t['key']])) continue;
        $out[] = ['key' => $t['key'], 'label' => (string)$t['label'], 'handling' => (string)$t['handling'],
                  'handling_label' => SLACKAI_COACH_HANDLINGS[$t['handling']]['label'] ?? (string)$t['handling'],
                  'tickets' => (int)$t['tickets'], 'sample' => $sample[$t['key']]];
    }
    usort($out, fn($a, $b) => [$b['tickets'], $a['key']] <=> [$a['tickets'], $b['key']]);
    return array_slice($out, 0, SLACKAI_MATCH_TOPICS_MAX);
}

/** 고른 주제의 처리 기록(틀림 표시 제외, 이 티켓 자신의 기록 제외). 같은 대학의 기록을 먼저, 주제마다 고르게 */
function slackai_match_records(PDO $pdo, array $topicKeys, string $rid, string $title): array {
    $topicKeys = array_values(array_unique(array_filter(array_map('strval', $topicKeys), 'strlen')));
    if (!$topicKeys) return [];
    $in = implode(',', array_fill(0, count($topicKeys), '?'));
    $st = $pdo->prepare("SELECT r.*, t.label AS topic_label FROM slackai_coach_runs r LEFT JOIN slackai_coach_topics t ON t.topic_key = r.topic_key
                         WHERE r.wrong = 0 AND r.ticket_id <> ? AND r.topic_key IN ($in) ORDER BY r.updated_at DESC, r.id DESC LIMIT 200");
    $st->execute([$rid, ...$topicKeys]);
    require_once __DIR__ . '/school.php';
    $school = slackai_title_customer($title);
    $by = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r = slackai_coach_row($r);
        $by[$r['topic_key']][] = [
            'id' => (int)$r['id'], 'same_school' => $school !== '' && $r['school_name'] === $school,
            'topic_key' => (string)$r['topic_key'], 'topic' => (string)($r['topic_label'] ?? '') ?: (string)$r['topic_key'], 'school' => (string)$r['school_name'],
            'handling' => (string)$r['handling'], 'handling_label' => SLACKAI_COACH_HANDLINGS[$r['handling']]['label'] ?? (string)$r['handling'],
            'title' => (string)$r['title'], 'summary' => (string)$r['summary'], 'cause' => (string)$r['cause'],
            'resolution' => (string)$r['resolution'], 'reply' => (string)$r['reply'],
            'has_patch' => !empty($r['has_diff']) || trim((string)($r['commit_id'] ?? '')) !== '',
        ];
    }
    foreach ($by as &$rows) usort($rows, fn($a, $b) => (int)$b['same_school'] <=> (int)$a['same_school']);   // 안정 정렬: 같은 대학 먼저, 그 안에서는 최신순
    unset($rows);
    $out = [];
    for ($i = 0; count($out) < SLACKAI_MATCH_MAX; $i++) {   // 주제를 돌아가며 한 건씩
        $added = false;
        foreach ($topicKeys as $k) {
            if (isset($by[$k][$i]) && count($out) < SLACKAI_MATCH_MAX) { $out[] = $by[$k][$i]; $added = true; }
        }
        if (!$added) break;
    }
    return $out;
}

/** 대조 일감의 입력: 티켓 + 주제 목록 + 자동 처리가 꺼진 주제 */
function slackai_match_input(PDO $pdo, string $rid, ?callable $comments = null) {
    $in = slackai_triage_input($pdo, $rid, $comments, 0);
    if (!$in) return null;
    return ['request' => $in['request'], 'topics' => slackai_match_topics($pdo, $rid), 'playbooks' => slackai_playbooks_by_topic($pdo),
            // 주제에 이어 둔 지침이 붙지 않았을 때 "어떤 문의에 쓰는지" 로 직접 맞춰 볼 처리 지침(켜져 있는 것 전부)
            'direct' => slackai_playbooks_for_worker($pdo),
            'auto_off' => $pdo->query("SELECT topic_key FROM slackai_coach_topics WHERE auto_off = 1")->fetchAll(PDO::FETCH_COLUMN)];
}

const SLACKAI_MATCH_PICK_SCHEMA = [
    'type' => 'object',
    'properties' => [
        'topic_keys' => ['type' => 'array', 'maxItems' => 3, 'items' => ['type' => 'string'], 'description' => '이 문의와 같은 건일 수 있는 주제의 key. 없으면 빈 배열'],
        'reason' => ['type' => 'string', 'description' => '고른(또는 고르지 않은) 이유 한 문장'],
    ],
    'required' => ['topic_keys', 'reason'],
    'additionalProperties' => false,
];

function slackai_match_pick_system(): string {
    return SLACKAI_T_ROLE . <<<'TXT'


임무: 새 문의 1건이, 예전에 처리한 문의의 "주제" 목록 중 어느 것과 같은 건일 수 있는지 고른다. 다음 단계에서 그 주제의 처리 기록과 자세히 대조하므로, 여기서는 후보만 추린다.
- 표현이 달라도 **증상·원인·요청하는 일**이 같아 보이면 고른다(예: "매개 변수 오류" 와 "API 호출 실패" 는 같은 건일 수 있다).
- 같은 화면·같은 기능이라는 것만으로는 고르지 않는다. 문제가 다르면 다른 주제다.
- 가능성이 있는 주제를 최대 3개까지, 가능성이 높은 순서로. 하나도 없으면 빈 배열 — 억지로 고르지 않는다.
- topic_keys 에는 목록에 있는 key 만 쓴다.


TXT . SLACKAI_T_FENCE_RULE . "\n마지막 출력은 스키마에 맞는 JSON 하나다.";
}

function slackai_match_pick_user(array $req, array $topics): string {
    $lines = [];
    foreach ($topics as $t) {
        $lines[] = "- key: {$t['key']} | " . slackai_t_ellipsis($t['label'], 100) . " | {$t['handling_label']} | " . slackai_t_ellipsis($t['sample'], 160);
    }
    return slackai_t_request_block(['comments' => ''] + $req) . "\n## 주제 목록 (key | 이름 | 처리 방식 | 대표 요약)\n"
         . slackai_fence('topics', implode("\n", $lines), 40000) . "\n\n## 요구 출력\n스키마에 맞는 JSON 하나.";
}

const SLACKAI_MATCH_SCHEMA = [
    'type' => 'object',
    'properties' => [
        'summary_md' => ['type' => 'string', 'description' => '요약 3~5줄, 마크다운 불릿'],
        'customer' => ['type' => ['string', 'null'], 'description' => '문의한 대학·고객사 이름. 알 수 없으면 null'],
        'problem_type' => ['type' => 'string', 'enum' => SLACKAI_PROBLEM_TYPES],
        'urgency' => ['type' => 'string', 'enum' => SLACKAI_URGENCIES],
        'affected_area' => ['type' => 'string'],
        'difficulty' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5],
        'match_id' => ['type' => 'integer', 'description' => '가장 맞는 처리 기록의 id. 맞는 것이 없으면 0'],
        'same_issue' => ['type' => 'boolean', 'description' => '그 기록과 원인·처리 방법이 같은 문의면 true'],
        'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
        'match_reason' => ['type' => 'string', 'description' => '같다고(또는 다르다고) 본 근거 한두 문장'],
        'cause_md' => ['type' => 'string', 'description' => '원인. 마크다운 불릿 1~4줄'],
        'action_md' => ['type' => 'string', 'description' => '조치. 마크다운 불릿 1~5줄'],
        'reply' => ['type' => 'string', 'description' => '요청자에게 다는 답변 초안. 쓸 근거가 없으면 빈 문자열'],
        'args' => ['type' => 'array', 'maxItems' => 12, 'description' => '고른 기록에 "조치 인자" 가 적혀 있을 때만, 문의 글에서 찾은 값. 없으면 빈 배열',
                   'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'value' => ['type' => 'string']],
                               'required' => ['name', 'value'], 'additionalProperties' => false]],
    ],
    'required' => ['summary_md', 'customer', 'problem_type', 'urgency', 'affected_area', 'difficulty',
                   'match_id', 'same_issue', 'confidence', 'match_reason', 'cause_md', 'action_md', 'reply', 'args'],
    'additionalProperties' => false,
];

function slackai_match_system(): string {
    return SLACKAI_T_ROLE . <<<'TXT'


임무: 새 문의 1건을, 예전에 개발자가 직접 처리하고 남긴 "처리 기록" 후보들과 대조한다. 소스·DB·서버는 보지 않는다.

1. 문의를 요약한다(summary_md 3~5줄 불릿, customer, problem_type, urgency, affected_area, difficulty 1~5).
2. 후보 중 **원인과 처리 방법이 같은** 기록을 하나 고른다(match_id). 없으면 0.
   - same_issue: 증상이 비슷한 정도가 아니라, 그 기록의 조치를 이 문의에 그대로 쓰면 해결될 때만 true.
     대학이 달라도 원인이 같으면 true 일 수 있다. 단어만 겹치거나, 같은 화면의 다른 문제면 false.
   - confidence: 0~1. 문의에 원인을 가릴 정보가 부족하면 0.6 이하로 둔다. 확신이 없으면 낮게 준다 —
     잘못 맞추면 틀린 답변이 고객에게 나간다.
   - match_reason: 판단 근거를 한두 문장으로.
3. same_issue 가 true 면 그 기록의 원인·조치를 이 문의에 맞게 옮겨 쓴다(cause_md, action_md). 기록에 없는 내용은 지어내지 않는다.
   false 면 문의 글만으로 알 수 있는 범위에서 짧게 쓰고, 추정에는 "(추정)" 을 붙인다.
4. reply: same_issue 가 true 이고 그 기록에 "고객 답변 요지" 나 조치가 있을 때만, 그것을 근거로 요청자에게 다는 답변을 쓴다.
   - 존댓말(합니다체), 인사 한 줄 뒤 바로 본론, 3~8문장. 목록이 필요하면 줄 앞에 "- ". 제목·굵게 같은 꾸밈은 쓰지 않는다.
   - 다른 대학 이름, 기록의 id, 담당자 이름, 내부 분류는 쓰지 않는다. 서명이나 "AI 가 작성" 같은 문구도 붙이지 않는다.
   - 근거가 없으면 빈 문자열.
5. args: 고른 기록의 머리에 "조치 인자" 가 적혀 있고 same_issue 가 true 일 때만, 그 인자의 값을 문의 글에서 **그대로** 찾아 {name, value} 로 넣는다.
   문의에 없는 값은 넣지 않는다(추측하거나 기록의 값을 가져오지 않는다). 그 밖에는 빈 배열.


TXT . SLACKAI_T_FENCE_RULE . "\n마지막 출력은 스키마에 맞는 JSON 하나다.";
}

// 주제에 이어 둔 지침이 붙지 않았을 때: 켜져 있는 처리 지침의 "어떤 문의에 쓰는지" 와 문의를 직접 맞춰 본다
const SLACKAI_MATCH_DIRECT_SCHEMA = [
    'type' => 'object',
    'properties' => [
        'summary_md' => ['type' => 'string', 'description' => '요약 3~5줄, 마크다운 불릿'],
        'customer' => ['type' => ['string', 'null'], 'description' => '문의한 대학·고객사 이름. 알 수 없으면 null'],
        'problem_type' => ['type' => 'string', 'enum' => SLACKAI_PROBLEM_TYPES],
        'urgency' => ['type' => 'string', 'enum' => SLACKAI_URGENCIES],
        'affected_area' => ['type' => 'string'],
        'difficulty' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5],
        'playbook_id' => ['type' => 'integer', 'description' => '이 문의에 맞는 등록된 처리 지침의 id. 맞는 것이 없으면 0'],
        'playbook_args' => ['type' => 'array', 'maxItems' => 12,
                            'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'value' => ['type' => 'string']],
                                        'required' => ['name', 'value'], 'additionalProperties' => false]],
        'playbook_confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
        'playbook_result' => ['type' => 'string', 'description' => '고른 처리 지침을 실행했다면 나올 결과물(주소·경로 등)을 문의의 값으로 적은 것. 지침에 결과물의 형태가 없으면 빈 문자열'],
        'reason' => ['type' => 'string', 'description' => '고른(또는 고르지 않은) 근거 한두 문장'],
    ],
    'required' => ['summary_md', 'customer', 'problem_type', 'urgency', 'affected_area', 'difficulty', 'playbook_id', 'playbook_args', 'playbook_confidence', 'playbook_result', 'reason'],
    'additionalProperties' => false,
];

function slackai_match_direct_system(): string {
    return SLACKAI_T_ROLE . <<<'TXT'


임무: 새 문의 1건이 "등록된 처리 지침" 중 하나에 맞는지 본다. 소스·DB·서버는 보지 않는다.

1. 문의를 요약한다(summary_md 3~5줄 불릿, customer, problem_type, urgency, affected_area, difficulty 1~5).
2. playbook_id: 목록에서 이 문의에 맞는 처리 지침의 id, 없으면 0.
   - "쓰는 경우" 설명의 [맞는 문의] 에 분명히 해당하고 [맞지 않는 문의] 의 어느 것에도 해당하지 않을 때만 고른다. 비슷해 보이는 정도면 0.
   - 댓글까지 읽고 판단한다(이미 처리된 건, 조건이 붙은 건을 가려낸다).
3. playbook_args: 그 처리 지침의 인자를 문의 글에서 **그대로** 찾아 {name, value} 로 넣는다. 문의에 없는 값은 넣지 않는다(추측·기본값 금지).
4. playbook_confidence: 맞는 정도 0~1. 인자를 하나라도 못 찾았으면 0.5 이하.
   - 신뢰도는 **이 문의가 그 지침이 다루는 종류의 문의인지**만 본다. 문의 글만으로는 알 수 없고 서버·DB 를 봐야 아는 조건
     (마감이 지났는지, 이미 처리됐는지, 용량, 접속 방식 등)은 실행 단계가 지침 문서대로 확인하고 멈추므로 신뢰도를 낮추는 이유로 삼지 않는다.
     문의 종류가 분명히 맞고 인자를 모두 찾았으면 0.9 이상을 준다.
5. playbook_result: 그 처리 지침의 "자동화 문서" 에 결과물의 형태(예: 주소·파일 경로의 틀)가 적혀 있으면, 실행했을 때 나올 결과물을
   문의 글의 값(도메인, 번호 등)으로 채워 한 줄에 하나씩 적는다. 실제로 실행한 것이 아니므로 틀을 채우는 것만 한다.
   문서에 결과물의 형태가 없거나 채울 값이 문의에 없으면 빈 문자열(지어내지 않는다).
6. reason: 그 지침을 고른(또는 고르지 않은) 근거와, 신뢰도를 그렇게 준 이유를 한두 문장으로.


TXT . SLACKAI_T_FENCE_RULE . "\n마지막 출력은 스키마에 맞는 JSON 하나다.";
}

function slackai_match_direct_user(array $req, array $playbooks): string {
    return slackai_t_request_block($req) . "\n" . slackai_t_playbooks_block($playbooks) . "\n## 요구 출력\n처리 지침 id 는 위에 있는 것만 쓴다. 스키마에 맞는 JSON 하나.";
}

function slackai_match_user(array $req, array $records, string $note = '', array $playbooks = []): string {
    $lines = [slackai_t_request_block($req), '## 처리 기록 후보 (비슷한 순)'];
    foreach ($records as $r) {
        $pbArgs = $r['handling'] === 'server' ? (array)($playbooks[$r['topic_key']]['args'] ?? []) : [];
        $head = "### 기록 id {$r['id']} — 주제: " . slackai_t_ellipsis($r['topic'], 120) . " / 처리 방식: {$r['handling_label']}"
              . ($r['same_school'] ? ' / 같은 대학' : '') . ($r['has_patch'] ? ' / 코드 수정 있음' : '')
              . ($pbArgs ? ' / 조치 인자: ' . implode(', ', array_map(fn($a) => $a['name'] . '(' . slackai_t_ellipsis($a['desc'], 80) . ')', $pbArgs)) : '');
        $text = "제목: {$r['title']}\n요약: {$r['summary']}\n원인: {$r['cause']}\n조치: {$r['resolution']}\n고객 답변 요지: {$r['reply']}";
        $lines[] = $head . "\n" . slackai_fence("record_{$r['id']}", $text, 4000);
    }
    if (trim($note) !== '') $lines[] = "## 개발자의 추가 지시\n" . slackai_t_cap(trim($note), 2000);
    $lines[] = "\n## 요구 출력\n기록 id 는 위에 있는 것만 쓴다. 스키마에 맞는 JSON 하나.";
    return implode("\n", $lines);
}

/**
 * 갈래. 모델이 같은 문의라고 했어도 신뢰도가 낮거나, 그 주제의 자동 처리가 꺼져 있으면 사람에게 넘긴다.
 * @param array|null $record 맞은 후보 기록(없으면 null)
 * @param array $autoOff 자동 처리가 꺼진 주제 키 목록
 */
function slackai_match_route(?array $record, bool $same, float $conf, array $autoOff = []): string {
    if (!$record || !$same) return 'none';
    if ($conf < SLACKAI_MATCH_CONF || in_array($record['topic_key'], $autoOff, true)) return 'manual';
    $h = $record['handling'];
    if ($h === 'guide' || $h === 'setting') return 'answer';
    if ($h === 'text') return 'text';
    if ($h === 'server') return 'action';
    if ($record['has_patch'] && ($h === 'code_common' || $h === 'code_school')) return 'code';
    return 'manual';
}

/**
 * 대조 한 건: 선별(가벼운 모델) → 맞는 주제가 있으면 대조(본 모델).
 * @param array    $input   slackai_match_input() 의 결과
 * @param callable $records fn(string[] $topicKeys): array[] — 고른 주제의 처리 기록(slackai_match_records)
 * @return array{result: array, usage: array, warnings: string[]} 맞는 주제가 없으면 result 는 {skip: true, reason} 이고 분석은 저장하지 않는다
 * @throws SlackAiLlmError
 */
function slackai_match_run(array $input, array $params, callable $llm, array $models, callable $records, ?callable $progress = null): array {
    $progress = $progress ?? fn($t) => null;
    $req = (array)$input['request'];
    $topics = array_values(array_filter((array)($input['topics'] ?? []), 'is_array'));
    $usage = ['model' => '', 'tokens_in' => 0, 'tokens_out' => 0, 'cost_usd' => 0.0];
    $add = function (array $r) use (&$usage) {
        $usage['model'] = (string)($r['model'] ?? '') ?: $usage['model'];   // 마지막에 쓴 모델을 적는다
        $usage['tokens_in'] += (int)($r['tokens_in'] ?? 0);
        $usage['tokens_out'] += (int)($r['tokens_out'] ?? 0);
        $usage['cost_usd'] = round($usage['cost_usd'] + (float)($r['cost_usd'] ?? 0), 6);
    };
    $direct = array_values(array_filter((array)($input['direct'] ?? []), fn($p) => is_array($p) && !empty($p['id'])));
    /**
     * 처리 지침을 직접 맞춰 본다. 맞는 것이 있으면 분석에 그 지침을 붙여 돌려주고, 없으면 null.
     * $base 가 없으면(대조할 기록조차 없던 티켓) 여기서 쓴 요약으로 분석을 만든다
     */
    $tryDirect = function (?array $base, string $why) use ($direct, $llm, $models, $req, $progress, $add) {
        if (!$direct) return null;
        $progress('처리 지침 ' . count($direct) . '개와 대조');
        $r = $llm(slackai_match_direct_system(), slackai_match_direct_user($req, $direct), SLACKAI_MATCH_DIRECT_SCHEMA, (string)($models['triage'] ?? 'sonnet'), 'medium');
        $add($r);
        $d = (array)$r['data'];
        $pb = slackai_t_clean_playbook($d, $direct);
        if (!$pb['playbook_id']) return null;
        if ($base === null) {
            $base = slackai_t_clean_analysis($d + ['needs_dev' => true], $req['content_hash'] ?? null);
            if ($base['summary_md'] === '') return null;
            $base = array_merge($base, ['cause_md' => '', 'action_md' => '', 'reply_md' => '', 'can_answer' => false, 'can_answer_reason' => '',
                                        'match' => ['run_id' => 0, 'conf' => 0.0, 'route' => 'none', 'reason' => slackai_t_ellipsis($why, 300)]]);
        }
        $name = '';
        foreach ($direct as $p) if ((int)$p['id'] === $pb['playbook_id']) $name = (string)($p['name'] ?? '');
        return array_merge($base, $pb, ['needs_dev' => true,
            // 모델이 적은 근거를 함께 남긴다(신뢰도가 낮아 실행이 걸리지 않았을 때 왜 그런지 화면에서 본다)
            'needs_dev_reason' => slackai_t_ellipsis('처리 지침에 맞는 문의: ' . $name . (trim((string)($d['reason'] ?? '')) !== '' ? ' — 근거: ' . trim((string)$d['reason']) : ''), 300)]);
    };
    $skip = function (string $why) use (&$usage, $tryDirect) {
        $found = null;
        try {
            $found = $tryDirect(null, $why);
        } catch (SlackAiLlmError $e) {
            // 처리 지침 대조만 실패한 것이면 예전처럼 건너뛴다
        }
        $u = ['cost_usd' => round($usage['cost_usd'], 4)] + $usage;
        if ($found) return ['result' => ['analysis' => $found, 'similar' => []], 'usage' => $u, 'warnings' => []];
        return ['result' => ['skip' => true, 'reason' => $why], 'usage' => $u, 'warnings' => []];
    };
    if (!$topics) return $skip('처리 기록이 없습니다');

    $progress('주제 ' . count($topics) . '개에서 선별');
    $p = $llm(slackai_match_pick_system(), slackai_match_pick_user($req, $topics), SLACKAI_MATCH_PICK_SCHEMA, (string)($models['rerank'] ?? 'haiku'), 'low');
    $add($p);
    $known = array_column($topics, 'key');
    $keys = array_slice(array_values(array_unique(array_filter((array)($p['data']['topic_keys'] ?? []), fn($k) => is_string($k) && in_array($k, $known, true)))), 0, SLACKAI_MATCH_PICK_MAX);
    if (!$keys) return $skip(slackai_t_ellipsis($p['data']['reason'] ?? '', 300) ?: '맞는 주제가 없습니다');
    $recs = array_values(array_filter($records($keys), 'is_array'));
    $playbooks = array_filter((array)($input['playbooks'] ?? []), 'is_array');   // 주제 키 → 이어 둔 조치 지침
    if (!$recs) return $skip('고른 주제에 쓸 수 있는 기록이 없습니다');

    $progress('처리 기록 ' . count($recs) . '건과 대조');
    try {
        $r = $llm(slackai_match_system(), slackai_match_user($req, $recs, (string)($params['note'] ?? ''), $playbooks), SLACKAI_MATCH_SCHEMA, (string)($models['triage'] ?? 'sonnet'), 'medium');
    } catch (SlackAiLlmUsageError $e) {
        $add($e->usage);
        $e->usage = $usage;
        throw $e;
    }
    $add($r);
    $usage['cost_usd'] = round($usage['cost_usd'], 4);
    $d = (array)$r['data'];

    $analysis = slackai_t_clean_analysis($d + ['needs_dev' => true], $req['content_hash'] ?? null);
    if ($analysis['summary_md'] === '') throw new SlackAiLlmUsageError('대조 결과에 요약이 없습니다', $usage);

    $record = null;
    $mid = is_numeric($d['match_id'] ?? null) ? (int)$d['match_id'] : 0;
    foreach ($recs as $c) if ((int)$c['id'] === $mid) { $record = $c; break; }   // 후보에 없는 id 는 버린다
    $conf = is_numeric($d['confidence'] ?? null) ? round(min(1.0, max(0.0, (float)$d['confidence'])), 3) : 0.0;
    $same = $record !== null && ($d['same_issue'] ?? null) === true;
    $route = slackai_match_route($record, $same, $conf, (array)($input['auto_off'] ?? []));
    $reply = $same ? slackai_t_cap(trim((string)($d['reply'] ?? '')), SLACKAI_T_REPLY_CAP) : '';
    if ($route === 'answer' && $reply === '') $route = 'manual';   // 답변을 쓰지 못했으면 봇이 답하지 않는다

    $analysis = array_merge($analysis, [
        'cause_md' => slackai_t_cap(trim((string)($d['cause_md'] ?? '')), SLACKAI_T_SECTION_CAP),
        'action_md' => slackai_t_cap(trim((string)($d['action_md'] ?? '')), SLACKAI_T_SECTION_CAP),
        'reply_md' => $reply,
        'can_answer' => $route === 'answer',
        'can_answer_reason' => $route === 'answer' ? '같은 문의를 안내·설정으로 처리한 기록이 있습니다' : '',
        'needs_dev' => $route !== 'answer',
        'needs_dev_reason' => SLACKAI_MATCH_ROUTES[$route],
        'match' => ['run_id' => $same ? $mid : 0, 'conf' => $conf, 'route' => $route, 'reason' => slackai_t_ellipsis($d['match_reason'] ?? '', 300)],
    ]);
    // 서버 조치 갈래: 그 주제에 사람이 이어 둔 조치 지침이 있으면 붙인다. 인자는 그 지침의 이름만 받고, 값은 저장할 때 정규식으로 다시 확인한다
    $pb = $route === 'action' ? ($playbooks[$record['topic_key']] ?? null) : null;
    if ($pb) {
        $names = array_column((array)$pb['args'], 'name');
        $vals = [];
        foreach ((array)($d['args'] ?? []) as $a) {
            if (is_array($a) && in_array($a['name'] ?? null, $names, true) && is_string($a['value'] ?? null) && trim($a['value']) !== '') $vals[$a['name']] = trim($a['value']);
        }
        $analysis = array_merge($analysis, ['playbook_id' => (int)$pb['id'], 'playbook_args' => $vals ?: (object)[], 'playbook_conf' => $conf]);
    }
    // 주제에 이어 둔 지침이 붙지 않았으면 켜져 있는 처리 지침의 "어떤 문의에 쓰는지" 로 직접 맞춰 본다.
    // 처리 기록과 같은 건으로 대조된 티켓(안내 · 서버 조치 · 코드 수정 · 문구 수정)도 본다: 정해진 안내는 주제에 이을 수 없고,
    // 여기서 보지 않으면 그 문의의 처리 기록이 생긴 뒤로는 사람이 만든 지침이 다시는 붙지 않는다(AI 가 같은 지침을 또 등록한다 — lib/draft.php)
    if (!$pb) {
        try {
            $found = $tryDirect($analysis, '');
            if ($found) $analysis = $found;
        } catch (SlackAiLlmError $e) {
            // 대조 결과는 그대로 쓴다
        }
        $usage['cost_usd'] = round($usage['cost_usd'], 4);
    }
    return ['result' => ['analysis' => $analysis, 'similar' => []], 'usage' => $usage, 'warnings' => []];
}

/** 시험 채널에 남길 "자동화 후보" 글(마크다운). 답변이 아니라 내부 알림이다 */
function slackai_match_note_text(PDO $pdo, array $analysis): string {
    $route = (string)($analysis['match_route'] ?? '');
    $st = $pdo->prepare("SELECT r.id, r.title, r.school_name, r.user_name, r.handling, r.updated_at, r.topic_key, t.label FROM slackai_coach_runs r
                         LEFT JOIN slackai_coach_topics t ON t.topic_key = r.topic_key WHERE r.id = ?");
    $st->execute([(int)($analysis['match_run_id'] ?? 0)]);
    $run = $st->fetch();
    if (!$run || !isset(SLACKAI_MATCH_ROUTES[$route])) return '';
    $lines = [
        '**자동화 후보** — ' . SLACKAI_MATCH_ROUTES[$route] . ' (신뢰도 ' . number_format((float)$analysis['match_conf'], 2) . ')',
        '- 근거 기록: ' . trim(($run['school_name'] !== '' ? "[{$run['school_name']}] " : '') . $run['title']) . ' — '
            . (SLACKAI_COACH_HANDLINGS[$run['handling']]['label'] ?? $run['handling']) . ', ' . $run['user_name'] . ', ' . substr((string)$run['updated_at'], 0, 10),
        '- 주제: ' . ((string)$run['label'] !== '' ? $run['label'] : '-'),
    ];
    if (trim((string)($analysis['match_reason'] ?? '')) !== '') $lines[] = '- 판단: ' . $analysis['match_reason'];
    if (trim((string)($analysis['action_md'] ?? '')) !== '') $lines[] = "\n조치\n" . trim((string)$analysis['action_md']);
    $pb = slackai_playbook($pdo, (int)($analysis['playbook_id'] ?? 0));
    if ($pb && !$pb['enabled']) $pb = null;
    if ($pb && $route === 'action' && $pb['kind'] === 'action' && (string)($pb['topic_key'] ?? '') === (string)$run['topic_key']) {
        $lines[] = "\n이 주제에 이어 둔 조치 지침: {$pb['name']}. 실행 여부는 설정과 지침의 자동 조건에 따릅니다 — 목록 화면에서 미리 보기를 확인하세요.";
    } elseif ($pb) {
        // 주제에 이어 둔 것은 아니지만 "어떤 문의에 쓰는지" 로 직접 맞은 지침
        $kinds = ['reply' => '정해진 안내', 'action' => '스크립트', 'fix' => '수정 지침'];
        $lines[] = "\n이 문의에 맞는 처리 지침이 등록돼 있습니다: {$pb['name']} (" . ($kinds[$pb['kind']] ?? $pb['kind']) . ' · ' . ($pb['auto'] ? '자동화' : '테스트') . ').'
                 . ' 처리는 그 지침의 설정을 따릅니다 — 티켓 화면에서 확인하세요.';
    } else {
        $lines[] = "\n아직 자동으로 실행하지 않습니다. 담당자가 확인해 처리하세요.";
    }
    return implode("\n", $lines);
}
