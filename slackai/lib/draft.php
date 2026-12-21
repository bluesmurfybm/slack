<?php
/**
 * 처리 지침 초안 자동 등록: 새 티켓이 처리 기록과 같은 건으로 대조돼 "자동으로 처리할 수 있는 것"(안내 · 서버 조치 · 코드 수정 · 문구 수정)으로
 * 분류됐는데 그 주제에 처리 지침이 없으면, 그 처리 기록을 바탕으로 지침 초안을 만들어 등록한다.
 *
 *   - 항상 **꺼진 상태**(사용 안 함, 자동 아님)로 등록한다. 사람이 처리 지침 화면에서 확인하고 켜야 쓰인다.
 *   - 주제마다 한 번만 만든다(slackai_coach_topics.pb_drafted). 지우거나 고쳐도 다시 만들지 않는다.
 *   - 같은 문의를 다루는 지침이 이미 있으면 만들지 않는다. 주제에 이어 둔 지침만 보면 안 된다 — 정해진 안내는 주제에 이을 수 없고,
 *     사람이 주제를 고르지 않고 만든 지침도 있다. 그래서 세 가지를 본다:
 *       ① 그 주제에 이어 둔 지침  ② 그 티켓에 이미 붙은 지침(대조가 "어떤 문의에 쓰는지" 로 직접 맞춘 것, lib/match.php)
 *       ③ 초안을 쓰는 모델에게 지금 있는 지침 목록을 주고 같은 문의를 다루는 것이 있는지 묻는다(꺼 둔 지침도 본다)
 *   - 종류는 처리 기록의 처리 방식으로 정한다: 안내·설정 → 정해진 안내(reply), 서버 조치 → 스크립트(action, 경로는 비워 둔다),
 *     코드 수정 · 문구 수정 → 수정 지침(fix). 조치·수정 지침은 그 주제에 이어 둔다.
 *   - 글(이름 · 어떤 문의에 쓰는지 · 수정 지침 · 자동화 문서 · 답변 틀)은 모델이 처리 기록을 읽고 다른 대학에도 쓸 수 있게 일반화해 쓴다.
 *     모델을 부르지 못하면 처리 기록의 글을 그대로 옮긴다.
 *   - 등록하면 그 티켓의 시험 채널 스레드에 알린다.
 * 서버 실행기(lib/runner.php)가 패스마다 한 주제씩 처리한다.
 */
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/coach.php';
require_once __DIR__ . '/playbooks.php';

const SLACKAI_DRAFT_ROUTES = ['answer', 'action', 'code', 'text'];
const SLACKAI_DRAFT_BY = 'ai';
const SLACKAI_DRAFT_EXISTING_MAX = 60;   // 같은 문의를 다루는지 모델에게 물어볼 지침 수
const SLACKAI_DRAFT_SCHEMA = [
    'type' => 'object', 'additionalProperties' => false,
    'required' => ['same_as', 'name', 'match_hint', 'guide', 'doc_md', 'reply_tpl'],
    'properties' => [
        'same_as' => ['type' => 'integer', 'description' => '"이미 있는 처리 지침" 중 이 기록과 같은 문의를 다루는 지침의 id. 없으면 0'],
        'name' => ['type' => 'string', 'maxLength' => 60, 'description' => '지침 이름. 대학 이름·학기·날짜를 넣지 않는다'],
        'match_hint' => ['type' => 'string', 'maxLength' => 1200, 'description' => '어떤 문의에 쓰는지. "[맞는 문의]" 와 "[아닌 문의]" 로 나눠 줄마다 - 로 적는다'],
        'guide' => ['type' => 'string', 'maxLength' => 1500, 'description' => '코드·문구 수정일 때: 대상 파일, 바꿀 방식, 적용 범위, 주의할 점. 그 밖에는 빈 글'],
        'doc_md' => ['type' => 'string', 'maxLength' => 6000, 'description' => '자동화 문서(md): 확인할 것, 문의에서 읽을 값, 처리 순서, 확인 방법, 사람에게 넘길 경우'],
        'reply_tpl' => ['type' => 'string', 'maxLength' => 1200, 'description' => '고객에게 할 답변의 틀. 중괄호를 쓰지 않는다'],
    ],
];

/** 처리 방식 → 지침 종류 */
function slackai_draft_kind(string $handling): string {
    if ($handling === 'guide' || $handling === 'setting') return 'reply';
    if ($handling === 'server') return 'action';
    return in_array($handling, ['text', 'code_common', 'code_school'], true) ? 'fix' : '';
}

/**
 * 초안을 만들 차례인 것 하나: 자동화 후보로 대조된 티켓과 그 근거 기록.
 * @return array{request_id:string, run:array, label:string, playbook_id:int}|null  playbook_id: 그 티켓에 이미 붙은 처리 지침(없으면 0)
 */
function slackai_draft_next(PDO $pdo): ?array {
    $in = "'" . implode("','", SLACKAI_DRAFT_ROUTES) . "'";
    $row = $pdo->query("SELECT a.request_id, a.match_run_id, a.playbook_id, t.label FROM slackai_analysis a
                        JOIN slackai_coach_runs r ON r.id = a.match_run_id
                        JOIN slackai_coach_topics t ON t.topic_key = r.topic_key
                        WHERE a.match_route IN ($in) AND t.pb_drafted = 0 AND t.decision <> 'rejected' AND r.wrong = 0
                        ORDER BY a.updated_at DESC LIMIT 1")->fetch();
    if (!$row) return null;
    $run = slackai_coach_run($pdo, (int)$row['match_run_id']);
    return $run ? ['request_id' => (string)$row['request_id'], 'run' => $run, 'label' => (string)$row['label'], 'playbook_id' => (int)$row['playbook_id']] : null;
}

function slackai_draft_system(): string {
    return <<<'TXT'
너는 고객 지원 문의를 처리한 기록 한 건을 읽고, 같은 문의가 다른 대학에서 다시 왔을 때 쓸 "처리 지침" 초안을 쓴다.
이 초안은 꺼진 상태로 등록되고 사람이 확인한 뒤에 쓰인다.

지킬 것
- 한국어로 쓴다. 기록에 없는 사실을 지어내지 않는다. 모르는 것은 "확인 필요" 라고 적는다.
- 그 기록의 대학 이름, 강좌 번호, 날짜, 학기 같은 그때만의 값은 일반화한다(예: "요청한 학기", "예시 강좌").
- 접속 정보, 비밀번호, 토큰, 사람 이름, 학번 같은 개인정보는 적지 않는다.
- match_hint 는 표현이 달라도 같은 요청을 찾을 수 있게 뜻으로 적고, 비슷해 보이지만 다른 요청은 [아닌 문의] 에 적는다.
- doc_md 에는 "## 확인할 것", "## 문의에서 읽을 값", "## 처리 순서", "## 처리 뒤 확인", "## 사람에게 넘길 경우" 절을 둔다. 해당 없는 절은 뺀다.
- reply_tpl 은 고객에게 보내는 정중한 답변 틀이다. 값이 들어갈 자리는 (요청한 학기) 처럼 소괄호로 적고 중괄호는 쓰지 않는다.
- guide 는 지침 종류가 "수정 지침" 일 때만 쓴다. 그 밖에는 빈 글로 둔다.
- "이미 있는 처리 지침" 목록이 주어지면 먼저 그중에 이 기록과 **같은 문의**(같은 요청을 같은 일로 처리하는 것)를 다루는 지침이 있는지 본다.
  있으면 same_as 에 그 id 를 적고 나머지 칸은 빈 글로 둔다 — 초안을 또 만들지 않는다. 이름 · 종류 · 처리 절차의 자세함이 달라도 같은 문의를 다루면 같은 것이다.
  같은 화면 · 같은 기능을 다룰 뿐 요청하는 일이 다르면 같은 것이 아니다. 없으면(목록이 없을 때도) same_as 는 0.
TXT;
}

function slackai_draft_user(array $run, string $label, string $kind, array $existing = []): string {
    $kinds = ['reply' => '정해진 안내', 'action' => '서버 조치(스크립트)', 'fix' => '수정 지침'];
    $cut = fn($s, $n) => mb_strcut(trim((string)$s), 0, $n, 'UTF-8');
    $lines = ["# 만들 지침의 종류\n" . $kinds[$kind],
              "# 주제\n" . ($label !== '' ? $label : $run['topic_key']),
              "# 처리 기록\n- 제목: " . $cut($run['title'], 300) . "\n- 처리 방식: " . (SLACKAI_COACH_HANDLINGS[$run['handling']]['label'] ?? $run['handling'])
                  . "\n- 무들 버전: " . ($run['moodle_ver'] ?: '-'),
              "## 요약\n" . $cut($run['summary'], 2500), "## 원인\n" . $cut($run['cause'], 2000), "## 조치\n" . $cut($run['resolution'], 4000),
              "## 고객에게 한 답변\n" . $cut($run['reply'], 1500),
              "## 다른 티켓에도 쓸 수 있는 처리 절차\n" . $cut($run['auto_steps'], 3000), "## 티켓마다 달라지는 값\n" . $cut($run['auto_params'], 500),
              "## 자동화에 대한 판단\n" . $cut($run['auto_reason'], 500)];
    if ($run['files']) $lines[] = "## 본 파일 · 고친 파일\n- " . implode("\n- ", array_slice(array_map('strval', $run['files']), 0, 20));
    if ($run['queries']) $lines[] = "## 확인에 쓴 조회\n- " . implode("\n- ", array_map(fn($q) => $cut($q, 400), array_slice($run['queries'], 0, 8)));
    if ($existing) {
        $rows = [];
        foreach ($existing as $p) {
            $rows[] = "- id {$p['id']} | " . ($kinds[$p['kind']] ?? $p['kind']) . ' | ' . $cut($p['name'], 200) . "\n  어떤 문의에 쓰는지: " . str_replace("\n", "\n  ", $cut($p['match_hint'], 900));
        }
        $lines[] = "# 이미 있는 처리 지침\n" . implode("\n", $rows);
    }
    return implode("\n\n", $lines);
}

/** 같은 문의를 다루는지 모델에게 물어볼, 지금 있는 처리 지침(꺼 둔 것 · AI 초안도). 최근에 고친 것부터 */
function slackai_draft_existing(PDO $pdo): array {
    return $pdo->query("SELECT id, kind, name, match_hint FROM slackai_playbooks ORDER BY updated_at DESC, id DESC LIMIT " . SLACKAI_DRAFT_EXISTING_MAX)->fetchAll(PDO::FETCH_ASSOC);
}

/** 모델을 쓰지 못할 때: 처리 기록의 글을 그대로 옮긴다 */
function slackai_draft_plain(array $run, string $label): array {
    $doc = [];
    foreach (['처리 순서' => 'auto_steps', '문의에서 읽을 값' => 'auto_params', '자동화에 대한 판단' => 'auto_reason'] as $title => $col) {
        if (trim((string)$run[$col]) !== '') $doc[] = "## {$title}\n" . trim((string)$run[$col]);
    }
    if ($run['queries']) $doc[] = "## 확인에 쓴 조회\n- " . implode("\n- ", array_map('strval', array_slice($run['queries'], 0, 8)));
    return ['name' => $label !== '' ? $label : (string)$run['topic_key'],
            'match_hint' => "[맞는 문의]\n- " . trim((string)$run['summary']),
            'guide' => trim((string)$run['resolution']), 'doc_md' => implode("\n\n", $doc), 'reply_tpl' => trim((string)$run['reply'])];
}

/**
 * 초안 하나를 등록한다. 같은 문의를 다루는 지침이 이미 있으면 만들지 않고 표시만 한다(머리말의 ① ② ③).
 * @param callable|null $generate fn(string $key, array $llmOpt): array (없으면 모델을 부르지 않는다)
 * @param int $attached 그 티켓에 이미 붙은 처리 지침의 id(없으면 0)
 * @return array{state:string, id?:int, kind?:string, name?:string, by?:string}
 *         state: created | linked(이미 있는 지침이 다룬다 — ② ③ 이면 id 가 그 지침이고 by 가 ticket | model) | skip
 */
function slackai_draft_create(PDO $pdo, int $now, array $cfg, array $run, string $label, ?callable $generate = null, string $model = 'sonnet', int $attached = 0): array {
    $key = (string)$run['topic_key'];
    $mark = fn() => $pdo->prepare("UPDATE slackai_coach_topics SET pb_drafted = 1 WHERE topic_key = ?")->execute([$key]);
    $kind = slackai_draft_kind((string)$run['handling']);
    if ($kind === '') { $mark(); return ['state' => 'skip']; }
    $st = $pdo->prepare("SELECT COUNT(*) FROM slackai_playbooks WHERE topic_key = ?");
    $st->execute([$key]);
    if ((int)$st->fetchColumn() > 0) { $mark(); return ['state' => 'linked']; }
    // 이미 있는 지침이 이 문의를 다룬다: 초안을 만들지 않고, 왜 안 만들었는지 남긴다
    $covered = function (array $pb, string $by, float $cost = 0.0) use ($pdo, $now, $key, $run, $mark) {
        $mark();
        slackai_event($pdo, $now, SLACKAI_DRAFT_BY, 'playbook.draft_skipped', null, null,
                      ['topic' => $key, 'run_id' => (int)$run['id'], 'same_as' => (int)$pb['id'], 'name' => (string)$pb['name'], 'by' => $by, 'cost_usd' => round($cost, 4)]);
        return ['state' => 'linked', 'id' => (int)$pb['id'], 'by' => $by];
    };
    $pb = $attached ? slackai_playbook($pdo, $attached) : null;
    if ($pb) return $covered($pb, 'ticket');

    $d = null; $usage = null;
    if ($generate && (string)($cfg['api_key'] ?? '') !== '') {
        $existing = slackai_draft_existing($pdo);
        try {
            $usage = $generate((string)$cfg['api_key'], ['system' => slackai_draft_system(), 'user' => slackai_draft_user($run, $label, $kind, $existing),
                                                          'schema' => SLACKAI_DRAFT_SCHEMA, 'model' => $model, 'effort' => 'medium', 'max_tokens' => 8000, 'timeout' => 180]);
            $d = is_array($usage['data'] ?? null) ? $usage['data'] : null;
        } catch (SlackAiLlmError $e) {
            if ($e->retryable) return ['state' => 'skip'];   // 잠깐의 오류면 다음 패스에 다시 한다
        }
        // 목록에 있는 id 만 믿는다
        $same = is_numeric($d['same_as'] ?? null) ? (int)$d['same_as'] : 0;
        if ($same > 0 && in_array($same, array_map('intval', array_column($existing, 'id')), true) && ($pb = slackai_playbook($pdo, $same))) {
            return $covered($pb, 'model', (float)($usage['cost_usd'] ?? 0));
        }
    }
    $by = $d ? 'model' : 'record';
    $plain = slackai_draft_plain($run, $label);
    $d = array_merge($plain, array_filter(array_map(fn($v) => is_string($v) ? trim($v) : '', (array)$d), 'strlen'));
    $tpl = str_replace(['{', '}'], ['(', ')'], (string)$d['reply_tpl']);   // 답변 틀의 중괄호는 인자 자리로 읽힌다
    $head = "> AI 가 처리 기록(" . trim((string)$run['title']) . ")을 바탕으로 만든 초안입니다. 확인한 뒤에 켜세요.\n\n";
    $in = ['kind' => $kind, 'name' => $d['name'], 'match_hint' => $d['match_hint'], 'args' => [], 'enabled' => 0, 'auto' => 0, 'topic_key' => $key,
           'reply_tpl' => $kind === 'reply' && $tpl === '' ? '안녕하세요. 확인 후 안내드리겠습니다.' : $tpl,
           'guide' => $kind === 'fix' ? ($d['guide'] !== '' ? $d['guide'] : '처리 기록의 패치를 이 대학 소스에 맞춰 옮긴다. 대상 파일과 조건을 확인 필요.') : '',
           'doc_md' => $head . $d['doc_md'], 'script' => ''];
    $id = slackai_playbook_save($pdo, $now, $in, SLACKAI_DRAFT_BY);
    $pdo->prepare("UPDATE slackai_playbooks SET source = 'ai' WHERE id = ?")->execute([$id]);
    $mark();
    slackai_event($pdo, $now, SLACKAI_DRAFT_BY, 'playbook.drafted', null, null,
                  ['id' => $id, 'topic' => $key, 'kind' => $kind, 'run_id' => (int)$run['id'], 'by' => $by, 'cost_usd' => round((float)($usage['cost_usd'] ?? 0), 4)]);
    return ['state' => 'created', 'id' => $id, 'kind' => $kind, 'name' => (string)$in['name'], 'by' => $by];
}

/**
 * 서버 실행기가 패스마다 부른다: 초안을 만들 주제가 있으면 하나 만든다.
 * @return array{state:string, id?:int}
 */
function slackai_draft_scan(PDO $pdo, int $now, array $cfg, ?callable $generate, callable $post, string $listUrl, string $model = 'sonnet'): array {
    $next = slackai_draft_next($pdo);
    if (!$next) return ['state' => 'none'];
    $made = slackai_draft_create($pdo, $now, $cfg, $next['run'], $next['label'], $generate, $model, (int)$next['playbook_id']);
    if ($made['state'] === 'created') {
        // 누군가 확인하고 켜야 하므로 시험 채널에 새 글로 알린다(티켓 스레드 안에 달면 놓친다)
        slackai_playbook_announce($pdo, $now, $cfg, (int)$made['id'], 'ai', 'AI', $post, (string)$next['label']);
    }
    return $made;
}
