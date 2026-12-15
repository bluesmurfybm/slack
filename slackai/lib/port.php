<?php
/**
 * 패치 옮기기(일감 종류 port): 다른 대학·다른 무들 버전에서 처리한 수정을 이 티켓의 대학 소스에 맞춰 옮겨 수정안으로 올린다.
 *
 * 필요한 것 셋
 *   기준 패치   ai-coach 처리 기록의 패치(실제 커밋이 붙어 있으면 그것). 같은 주제의 기록 중 이 대학과 무들 버전이 같은 것을 먼저 쓴다
 *   절차        그 주제에 이어 둔 "수정 지침"(처리 지침 화면)의 지침 글과 자동화 문서(md). 대상 확인 조건·형태별 차이를 적어 둔 것
 *   스위치      수정 지침의 "사용" 과 config.php 의 slackai_fix_enabled. 꺼져 있으면 이 일감은 생기지 않는다
 *
 * 흐름
 *   1. 접수 대조(또는 [분석 요청])에서 그 주제로 잡힌 티켓에 port 일감이 생긴다. 화면의 [수정안 만들기] 로도 건다.
 *   2. 사무실 작업기(slackai/worker/wk/port.py)가 그 대학 저장소에서 기준 패치가 건드린 파일만 받는다.
 *      - 기준 패치가 그대로 들어가면 그대로 쓴다.   - 거꾸로 들어가면(이미 고쳐져 있으면) 수정안을 만들지 않는다.
 *      - 그 밖에는 받은 파일을 서버로 보낸다(?r=worker/port_llm). 서버가 회사 Claude API 키로 모델에게
 *        "절차의 조건을 이 소스로 확인하고, 맞으면 기준 패치를 이 소스에 맞게 옮긴 바꿀 곳" 을 묻는다. 소스는 저장하지 않는다.
 *   3. 작업기가 바꿀 곳을 받아 적용하고 php 문법 검사를 한 뒤 패치를 올린다 → slackai_save_fix (수정안, 검토 대기).
 *   커밋·배포는 여기서 하지 않는다. 수정안 화면의 승인 버튼부터는 기존 흐름(lib/proposals.php) 그대로다.
 */
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/coach.php';
require_once __DIR__ . '/triage.php';

const SLACKAI_PORT_FILES_MAX = 8;        // 기준 패치가 건드리는 파일 수 한도
const SLACKAI_PORT_BYTES_MAX = 600000;   // 모델에게 주는 소스 크기 한도(모든 파일 합)
const SLACKAI_PORT_EDITS_MAX = 40;
const SLACKAI_PORT_REFS_MAX = 8;         // 수정 지침의 "같이 볼 파일" 수 한도
const SLACKAI_PORT_STATES = ['same', 'ported', 'applied_already', 'not_applicable'];
const SLACKAI_PORT_NO_TOPIC = '이 티켓은 코드 수정 처리 기록과 같은 건으로 잡히지 않았습니다';
const SLACKAI_PORT_THIRD_PARTY = ['csmsibt', 'csmsmedia', 'ruauth', 'talk'];   // 타 업체 플러그인 폴더. 고치지 않는다

const SLACKAI_PORT_SCHEMA = [
    'type' => 'object',
    'properties' => [
        'applicable' => ['type' => 'boolean', 'description' => '절차의 조건이 이 소스에 맞고, 기준 패치와 같은 수정을 옮길 수 있으면 true'],
        'reason' => ['type' => 'string', 'description' => '그렇게 판단한 근거 한두 문장. false 면 무엇이 맞지 않는지'],
        'form' => ['type' => 'string', 'description' => '절차가 소스의 형태를 나눠 두었으면 이 소스가 어느 형태인지. 없으면 빈 문자열'],
        'edits' => ['type' => 'array', 'maxItems' => SLACKAI_PORT_EDITS_MAX,
                    'items' => ['type' => 'object',
                                'properties' => ['file' => ['type' => 'string'], 'old_text' => ['type' => 'string'], 'new_text' => ['type' => 'string']],
                                'required' => ['file', 'old_text', 'new_text'], 'additionalProperties' => false]],
        'summary_md' => ['type' => 'string', 'description' => '무엇을 어떻게 옮겼는지 마크다운 불릿 2~5줄'],
        'title' => ['type' => 'string', 'description' => '커밋 메시지 첫 줄. 60자 이내, 태그 없이'],
    ],
    'required' => ['applicable', 'reason', 'form', 'edits', 'summary_md', 'title'],
    'additionalProperties' => false,
];

/** 버전 비교용: "3.5", "Moodle 3.5.2", "v4.5" → "3.5" · "4.5". 읽지 못하면 '' */
function slackai_port_ver($v): string {
    return preg_match('/(\d+)\.(\d+)/', (string)$v, $m) ? $m[1] . '.' . $m[2] : '';
}

/** 패치가 건드리는 파일 경로(저장소 안 상대 경로만) */
function slackai_port_diff_files(string $diff): array {
    $out = [];
    foreach (array_keys(slackai_diff_changes($diff)) as $f) {
        $f = slackai_repo_path($f);
        if ($f !== '' && !in_array($f, $out, true)) $out[] = $f;
    }
    return $out;
}

function slackai_port_third_party(string $file): bool {
    return (bool)array_intersect(explode('/', $file), SLACKAI_PORT_THIRD_PARTY);
}

/**
 * 수정 지침(지침 글·자동화 문서)의 "같이 볼 파일" 절에 적은 경로. 조건을 확인하려고 읽기만 하는 파일이다(고치지 않는다).
 *   ## 같이 볼 파일
 *   - local/csmsibt/classes/Ibt.php
 * 다음 제목이 나올 때까지의 목록 줄만 읽는다. 타 업체 플러그인 파일도 읽을 수는 있다.
 */
function slackai_port_refs(array $pb, array $files = []): array {
    $out = []; $in = false;
    foreach (preg_split('/\R/u', (string)($pb['guide'] ?? '') . "\n\n" . (string)($pb['doc_md'] ?? '')) as $ln) {
        if (preg_match('/^\s*#{1,6}\s*(.*)$/u', $ln, $m)) { $in = (bool)preg_match('/^같이\s*볼\s*파일/u', trim($m[1])); continue; }
        if (!$in || !preg_match('/^\s*[-*]\s+`?([A-Za-z0-9_.\/\-]+\.[A-Za-z0-9]+)`?/', $ln, $m)) continue;
        $f = slackai_repo_path($m[1]);
        if ($f === '' || in_array($f, $files, true) || in_array($f, $out, true)) continue;
        $out[] = $f;
        if (count($out) >= SLACKAI_PORT_REFS_MAX) break;
    }
    return $out;
}

/** 그 주제에 이어 둔 수정 지침(켜져 있는 것, 먼저 만든 것 하나) */
function slackai_port_playbook(PDO $pdo, string $topicKey): ?array {
    if ($topicKey === '') return null;
    foreach (slackai_playbooks($pdo, true) as $p) {
        if ($p['kind'] === 'fix' && (string)($p['topic_key'] ?? '') === $topicKey) return $p;
    }
    return null;
}

/**
 * 기준 패치로 쓸 처리 기록. 틀림 표시가 없고 패치가 있는 것 중에서: 무들 버전이 같은 것 → 대조에서 맞은 기록 → 가장 최근 것.
 * $exceptTicket 을 주면 그 티켓 자신의 기록은 쓰지 않는다(자동으로 걸 때. 이미 그 대학에서 사람이 처리한 것이다).
 * @return array|null {id, school, ver, same_ver, title, summary, cause, resolution, steps, diff}
 */
function slackai_port_baseline(PDO $pdo, string $topicKey, string $ver, int $preferId = 0, string $exceptTicket = ''): ?array {
    $st = $pdo->prepare("SELECT id, ticket_id, title, school_name, moodle_ver, summary, cause, resolution, auto_steps, diff, commit_diff
                         FROM slackai_coach_runs WHERE wrong = 0 AND topic_key = ? AND ticket_id <> ?
                           AND (COALESCE(commit_diff, '') <> '' OR COALESCE(diff, '') <> '') ORDER BY updated_at DESC, id DESC LIMIT 50");
    $st->execute([$topicKey, $exceptTicket]);
    $want = slackai_port_ver($ver);
    $best = null; $bestRank = -1;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $same = $want !== '' && slackai_port_ver($r['moodle_ver']) === $want;
        $rank = ($same ? 2 : 0) + ((int)$r['id'] === $preferId ? 1 : 0);
        if ($rank <= $bestRank) continue;
        // 실제 커밋의 변경 내용이 있으면 그것을 쓴다(기록의 패치는 처리하면서 적은 것이라 커밋과 다를 수 있다)
        $diff = trim((string)($r['commit_diff'] ?? '')) !== '' ? (string)$r['commit_diff'] : (string)$r['diff'];
        $best = ['id' => (int)$r['id'], 'school' => (string)$r['school_name'], 'ver' => (string)$r['moodle_ver'], 'same_ver' => $same,
                 'title' => (string)$r['title'], 'summary' => (string)$r['summary'], 'cause' => (string)$r['cause'],
                 'resolution' => (string)$r['resolution'], 'steps' => (string)($r['auto_steps'] ?? ''), 'diff' => $diff];
        $bestRank = $rank;
    }
    return $best;
}

/**
 * 이 티켓에 패치 옮기기를 걸 수 있는지 보고, 필요한 것을 모아 준다. 안 되면 SlackAiError(이유).
 * 주제는 (1) [분석 요청] 의 분석이 고른 수정 지침에 이어 둔 주제, 없으면 (2) 접수 대조에서 코드·문구 수정 갈래로 맞은 기록의 주제,
 * 그것도 없으면 (3) 이 티켓을 사람이 ai-coach 로 처리한 기록(코드·문구 수정)의 주제다. (3) 은 사람이 버튼을 눌렀을 때만 쓴다($own) —
 * 그때는 이 티켓 자신의 기록도 기준 패치가 된다(이미 반영돼 있으면 작업기가 알아보고 그만둔다).
 * @return array{playbook: array, topic: string, baseline: array, school: array, request: array, files: string[], refs: string[]}
 */
function slackai_port_resolve(PDO $pdo, array $cfg, string $rid, bool $own = true): array {
    if (empty($cfg['fix_enabled'])) throw new SlackAiError('코드 수정 처리 지침이 꺼져 있습니다(slackai_fix_enabled)');
    $st = $pdo->prepare("SELECT playbook_id, playbook_conf, match_run_id, match_route FROM slackai_analysis WHERE request_id = ?");
    $st->execute([$rid]);
    $a = $st->fetch() ?: [];

    $topic = ''; $prefer = 0; $pb = null;
    $picked = slackai_playbook($pdo, (int)($a['playbook_id'] ?? 0));
    if ($picked && $picked['enabled'] && $picked['kind'] === 'fix' && (string)($picked['topic_key'] ?? '') !== ''
        && (float)($a['playbook_conf'] ?? 0) >= SLACKAI_PLAYBOOK_MIN_CONF) {
        $pb = $picked;
        $topic = (string)$picked['topic_key'];
    }
    if (in_array($a['match_route'] ?? '', ['code', 'text'], true) && (int)($a['match_run_id'] ?? 0) > 0) {
        $st = $pdo->prepare("SELECT id, topic_key FROM slackai_coach_runs WHERE id = ? AND wrong = 0");
        $st->execute([(int)$a['match_run_id']]);
        if ($run = $st->fetch()) {
            if ($topic === '') $topic = (string)$run['topic_key'];
            if ($topic === (string)$run['topic_key']) $prefer = (int)$run['id'];
        }
    }
    if ($topic === '' && $own) {
        $st = $pdo->prepare("SELECT id, topic_key FROM slackai_coach_runs WHERE ticket_id = ? AND wrong = 0 AND handling IN ('code_common', 'code_school', 'text')
                               AND (COALESCE(commit_diff, '') <> '' OR COALESCE(diff, '') <> '') ORDER BY updated_at DESC, id DESC LIMIT 1");
        $st->execute([$rid]);
        if ($run = $st->fetch()) { $topic = (string)$run['topic_key']; $prefer = (int)$run['id']; }
    }
    if ($topic === '') throw new SlackAiError(SLACKAI_PORT_NO_TOPIC);
    $pb = $pb ?: slackai_port_playbook($pdo, $topic);
    if (!$pb) throw new SlackAiError('이 주제에 이어 둔 수정 지침이 없습니다(처리 지침 화면에서 수정 지침을 만들고 처리 기록 주제를 고르세요)');

    $st = $pdo->prepare("SELECT auto_off FROM slackai_coach_topics WHERE topic_key = ?");
    $st->execute([$topic]);
    if ((int)$st->fetchColumn() === 1) throw new SlackAiError('이 주제는 자동 처리가 꺼져 있습니다(처리 기록 화면)');

    $p = slackai_fix_get($pdo, $rid, false);
    if ($p && in_array($p['status'], ['committing', 'approved', 'committed'], true)) throw new SlackAiError('이미 승인·반영에 들어간 코드 수정이 있습니다');

    $in = slackai_school_input($pdo, $rid);   // 대학이 하나로 정해지고 저장소 주소가 있어야 한다
    $base = slackai_port_baseline($pdo, $topic, (string)$in['school']['ver'], $prefer, $own ? '' : $rid);
    if (!$base) throw new SlackAiError('이 주제의 처리 기록에 쓸 수 있는 패치가 없습니다');
    $files = slackai_port_diff_files($base['diff']);
    if (!$files) throw new SlackAiError('기준 패치에서 고친 파일을 읽지 못했습니다');
    if (count($files) > SLACKAI_PORT_FILES_MAX) throw new SlackAiError('기준 패치가 고치는 파일이 너무 많습니다(' . count($files) . '개)');
    $blocked = array_values(array_filter($files, 'slackai_port_third_party'));
    if ($blocked) throw new SlackAiError('기준 패치가 타 업체 플러그인을 고칩니다: ' . implode(', ', $blocked));
    return ['playbook' => $pb, 'topic' => $topic, 'baseline' => $base, 'school' => $in['school'], 'request' => $in['request'], 'files' => $files,
            'refs' => slackai_port_refs($pb, $files)];
}

/** 화면용: 지금 [수정안 만들기] 를 누를 수 있는지와 안 되는 이유 */
function slackai_port_can(PDO $pdo, array $cfg, string $rid): array {
    if (empty($cfg['fix_enabled'])) return ['can' => false, 'why' => ''];
    try {
        $r = slackai_port_resolve($pdo, $cfg, $rid);
        return ['can' => true, 'why' => '', 'playbook' => $r['playbook']['name'], 'playbook_id' => (int)$r['playbook']['id'], 'auto' => (int)$r['playbook']['auto'],
                'baseline' => trim($r['baseline']['school'] . ' ' . $r['baseline']['ver']), 'same_ver' => $r['baseline']['same_ver']];
    } catch (SlackAiError $e) {
        // 같은 건으로 잡히지 않은 티켓(대부분)은 이유를 보이지 않는다. 잡혔는데 못 거는 경우만 이유를 알린다
        return ['can' => false, 'why' => $e->getMessage() === SLACKAI_PORT_NO_TOPIC ? '' : $e->getMessage()];
    }
}

/** 패치 옮기기를 일감으로 등록한다. @return array{id:int, created:bool} */
function slackai_port_request(PDO $pdo, int $now, array $cfg, string $rid, string $by): array {
    $r = slackai_port_resolve($pdo, $cfg, $rid, $by !== 'scan');   // 자동으로 걸 때는 이 티켓 자신의 기록을 쓰지 않는다
    $job = slackai_enqueue($pdo, $now, 'port', $rid, ['source' => $by === 'scan' ? 'auto' : 'user', 'playbook_id' => (int)$r['playbook']['id']], $by, 4);
    if ($job['created']) {
        slackai_event($pdo, $now, $by, 'port.requested', $rid, $job['id'],
                      ['topic' => $r['topic'], 'playbook_id' => $r['playbook']['id'], 'baseline' => $r['baseline']['id'], 'same_ver' => (int)$r['baseline']['same_ver']]);
    }
    return $job;
}

/** 화면용: [수정안 취소] 를 누를 수 있는지 — 만드는 중인 일감이 있거나, 아직 승인하지 않은 수정안(검토 대기 · 반려 · 못 옮김)이 있을 때 */
function slackai_port_cancellable(PDO $pdo, string $rid): bool {
    $st = $pdo->prepare("SELECT (SELECT COUNT(*) FROM slackai_jobs WHERE request_id = ? AND kind = 'port' AND status IN ('queued', 'running'))
                              + (SELECT COUNT(*) FROM slackai_proposals WHERE request_id = ? AND status IN ('proposed', 'rejected', 'blocked'))");
    $st->execute([$rid, $rid]);
    return (int)$st->fetchColumn() > 0;
}

/**
 * 수정안 취소: 만드는 중인 패치 옮기기 일감을 취소하고, 아직 승인하지 않은 수정안을 지운다(다시 만들 수 있다).
 * 승인·반영에 들어간 수정안은 지우지 않는다. 취소된 일감은 작업기가 뒤늦게 보고해도 받지 않는다(실행 중인 일감이 아니다).
 * @return array{jobs:int, proposal:bool}
 */
function slackai_port_cancel(PDO $pdo, int $now, string $rid, string $by): array {
    $cur = slackai_fix_get($pdo, $rid, false);
    if ($cur && in_array($cur['status'], ['committing', 'approved', 'committed'], true)) throw new SlackAiError('이미 승인·반영에 들어간 코드 수정은 취소할 수 없습니다');
    $st = $pdo->prepare("UPDATE slackai_jobs SET status = 'cancelled', open_key = NULL, finished_at = ?, lease_until = NULL, error = ? WHERE request_id = ? AND kind = 'port' AND status IN ('queued', 'running')");
    $st->execute([slackai_dt($now), slackai_cut('사람이 취소함: ' . $by, 500), $rid]);
    $jobs = $st->rowCount();
    $st = $pdo->prepare("DELETE FROM slackai_proposals WHERE request_id = ? AND status IN ('proposed', 'rejected', 'blocked')");
    $st->execute([$rid]);
    $gone = $st->rowCount() > 0;
    if (!$jobs && !$gone) throw new SlackAiError('취소할 코드 수정이 없습니다');
    slackai_event($pdo, $now, $by, 'port.cancelled', $rid, null, ['jobs' => $jobs, 'proposal' => (int)$gone, 'was' => $cur['status'] ?? '']);
    return ['jobs' => $jobs, 'proposal' => $gone];
}

/**
 * 접수 분석(대조)이 끝난 뒤: 수정 지침을 이어 둔 주제로 잡힌 티켓이면 패치 옮기기를 건다.
 * 수정안이 이미 있는 티켓(검토 대기·반려 포함)에는 다시 걸지 않는다 — 다시 만들려면 화면의 [수정안 만들기] 를 누른다.
 * @return string 무엇을 했는지(테스트·기록용)
 */
function slackai_port_after(PDO $pdo, int $now, array $cfg, int $jobId): string {
    if (empty($cfg['fix_enabled'])) return 'off';
    $st = $pdo->prepare("SELECT kind, status, request_id FROM slackai_jobs WHERE id = ?");
    $st->execute([$jobId]);
    $job = $st->fetch();
    if (!$job || $job['status'] !== 'done' || $job['kind'] !== 'triage') return 'skip';
    $rid = (string)$job['request_id'];
    if (slackai_fix_get($pdo, $rid, false)) return 'kept';
    try {
        return slackai_port_request($pdo, $now, $cfg, $rid, 'scan')['created'] ? 'queued' : 'open';
    } catch (SlackAiError $e) {
        return 'skip: ' . $e->getMessage();
    }
}

/** 작업기에게 줄 입력: 어느 저장소에서 어떤 파일을 받아 어떤 패치를 넣어 볼지. 절차(md)는 보내지 않는다 */
function slackai_port_input(PDO $pdo, array $cfg, string $rid): array {
    $r = slackai_port_resolve($pdo, $cfg, $rid);
    return ['request' => ['id' => $rid, 'title' => (string)$r['request']['title']],
            'school' => $r['school'],
            'baseline' => ['run_id' => $r['baseline']['id'], 'school' => $r['baseline']['school'], 'ver' => $r['baseline']['ver'],
                           'diff' => $r['baseline']['diff'], 'files' => $r['files']],
            'extra_files' => $r['refs'],   // 읽기만 하는 참고 파일(수정 지침의 "같이 볼 파일")
            'third_party' => SLACKAI_PORT_THIRD_PARTY];
}

function slackai_port_system(): string {
    return SLACKAI_T_ROLE . <<<'TXT'


임무: 예전에 다른 대학(또는 다른 무들 버전)의 소스에서 처리한 수정("기준 패치")을, 지금 문의가 들어온 대학의 **현재 소스**에 같은 뜻으로 옮긴다.
대학마다 소스가 조금씩 달라 기준 패치가 그대로 들어가지 않았다. 아래에 주는 현재 소스를 읽고 판단한다.

1. "절차"(개발자가 적어 둔 수정 지침과 자동화 문서)에 대상 확인 조건이 있으면 현재 소스로 하나씩 확인한다.
   - 조건이 맞지 않거나, 이미 같은 수정이 들어가 있거나, 기준 패치가 고치는 코드가 이 소스에 없으면 applicable=false 로 두고 reason 에 무엇이 맞지 않는지 쓴다. edits 는 빈 배열.
   - 소스만으로 확인할 수 없는 조건(운영 설정, 화면 숨김 처리 등)은 판단하지 말고 summary_md 에 "사람이 확인할 것" 으로 적는다.
2. 조건이 맞으면 기준 패치와 **같은 동작 변화**를 이 소스에 만든다. edits 의 각 항목은 {file, old_text, new_text} 다.
   - old_text: 현재 소스에 **글자 그대로, 한 번만** 나오는 연속된 줄. 들여쓰기·공백·빈 줄까지 그대로 옮긴다. 한 번만 나오도록 앞뒤 줄을 필요한 만큼만 포함한다.
   - new_text: old_text 를 대신할 내용. 줄을 더하기만 할 때도 old_text 에 기준이 되는 줄을 넣고 new_text 에 그 줄과 더할 줄을 함께 쓴다.
   - "고칠 파일" 로 준 파일만 고친다. "참고 파일" 은 조건을 확인하려고 준 것이라 고치지 않는다. 새 파일을 만들거나 파일을 지우지 않는다. file 은 준 경로 그대로 쓴다.
   - 이 소스의 변수·함수·클래스 이름과 코딩 방식을 따른다. 기준 패치의 이름이 이 소스와 다르면 이 소스의 것을 쓴다.
   - 기준 패치에 다른 대학 고유의 값(주소, 대학 코드, 문구)이 있으면 가져오지 않는다. 그 자리에는 이 소스에 이미 있는 값을 쓴다.
   - 기준 패치에 없는 정리·개선·주석 추가는 하지 않는다. 타 업체 플러그인(csmsibt · csmsmedia · ruauth · talk) 폴더의 파일은 고치지 않는다.
3. 확신이 없으면 applicable=false 다. 잘못 옮긴 수정이 운영 소스에 들어가는 것보다 사람에게 넘기는 것이 낫다.
4. form: 절차가 소스의 형태를 나눠 두었으면(예: A형·B형) 이 소스가 어느 것인지. 없으면 빈 문자열.
5. summary_md: 어떤 조건을 확인했고 무엇을 어떻게 옮겼는지(기준 패치와 달라진 점 포함) 마크다운 불릿 2~5줄. title: 커밋 메시지 첫 줄(60자 이내, 태그 없이).


TXT . SLACKAI_T_FENCE_RULE . "\n마지막 출력은 스키마에 맞는 JSON 하나다.";
}

/** @param array $files [{file, content}] 현재 소스 */
function slackai_port_user(array $r, array $files, string $applyError = ''): string {
    $b = $r['baseline']; $pb = $r['playbook']; $s = $r['school'];
    $lines = ["## 문의\n- 대학: {$s['name']} / 무들 버전: " . ((string)$s['ver'] !== '' ? $s['ver'] : '-') . "\n"
              . slackai_fence('inquiry', "제목: " . ($r['request']['title'] ?? '') . "\n\n" . ($r['request']['body'] ?? ''), 4000)];
    $recipe = trim("이름: {$pb['name']}\n\n수정 지침:\n" . (string)($pb['guide'] ?? '') . "\n\n자동화 문서:\n" . (string)($pb['doc_md'] ?? ''));
    $lines[] = "## 절차(개발자가 적어 둔 것)\n" . slackai_fence('recipe', $recipe, 40000);
    $lines[] = "## 기준 패치를 만든 처리 기록\n- 대학: " . ($b['school'] !== '' ? $b['school'] : '-') . " / 무들 버전: " . ($b['ver'] !== '' ? $b['ver'] : '-')
             . ($b['same_ver'] ? ' (이 대학과 같은 버전)' : ' (이 대학과 다른 버전일 수 있다)') . "\n"
             . slackai_fence('record', "요약: {$b['summary']}\n원인: {$b['cause']}\n조치: {$b['resolution']}\n절차: {$b['steps']}", 6000);
    $lines[] = "## 기준 패치\n" . slackai_fence('baseline_patch', $b['diff'], 60000);
    if (trim($applyError) !== '') $lines[] = "## 기준 패치를 그대로 넣었을 때의 오류\n" . slackai_fence('apply_error', $applyError, 2000);
    $given = array_column($files, 'file');
    $lines[] = "## 이 대학의 현재 소스 — 고칠 파일";
    foreach ($files as $f) if (in_array($f['file'], $r['files'], true)) $lines[] = "### {$f['file']}\n" . slackai_fence('src', $f['content']);
    $missing = array_values(array_diff($r['files'], $given));
    if ($missing) $lines[] = "이 대학 소스에 없는 파일: " . implode(', ', $missing);
    $refs = (array)($r['refs'] ?? []);
    if ($refs) {
        $lines[] = "## 이 대학의 현재 소스 — 참고 파일(절차가 같이 보라고 한 것. 고치지 않는다)";
        foreach ($files as $f) if (in_array($f['file'], $refs, true)) $lines[] = "### {$f['file']}\n" . slackai_fence('ref', $f['content']);
        $missing = array_values(array_diff($refs, $given));
        if ($missing) $lines[] = "이 대학 소스에 없는 참고 파일: " . implode(', ', $missing);
    }
    $lines[] = "## 요구 출력\nfile 은 \"고칠 파일\" 로 준 경로만 쓴다. 스키마에 맞는 JSON 하나.";
    return implode("\n\n", $lines);
}

/** 작업기가 보낸 현재 소스를 확인해 정리한다. 기준 패치가 건드리는 파일과 수정 지침의 "같이 볼 파일" 만 받는다 */
function slackai_port_files_clean($files, array $allowed): array {
    $out = []; $total = 0;
    foreach ((array)$files as $f) {
        if (!is_array($f) || !is_string($f['content'] ?? null)) continue;
        $file = slackai_repo_path($f['file'] ?? '');
        if ($file === '' || !in_array($file, $allowed, true) || isset($out[$file])) continue;
        $content = str_replace("\r\n", "\n", mb_scrub($f['content'], 'UTF-8'));
        $total += strlen($content);
        if ($total > SLACKAI_PORT_BYTES_MAX) throw new SlackAiError('대상 파일이 너무 커서 모델에게 줄 수 없습니다');
        $out[$file] = ['file' => $file, 'content' => $content];
    }
    if (!$out) throw new SlackAiError('작업기가 보낸 소스가 없습니다');
    return array_values($out);
}

/** 모델의 답을 정리한다. 준 파일 밖을 고치려 한 것, 빈 old_text, 바뀌는 것이 없는 항목은 버린다 */
function slackai_port_clean(array $d, array $allowed): array {
    $edits = [];
    foreach (array_slice((array)($d['edits'] ?? []), 0, SLACKAI_PORT_EDITS_MAX) as $e) {
        if (!is_array($e) || !is_string($e['old_text'] ?? null) || !is_string($e['new_text'] ?? null)) continue;
        $file = slackai_repo_path($e['file'] ?? '');
        $old = str_replace("\r\n", "\n", $e['old_text']); $new = str_replace("\r\n", "\n", $e['new_text']);
        if ($file === '' || !in_array($file, $allowed, true) || slackai_port_third_party($file) || $old === '' || $old === $new) continue;
        $edits[] = ['file' => $file, 'old_text' => $old, 'new_text' => $new];
    }
    $ok = ($d['applicable'] ?? null) === true && $edits;
    $reason = slackai_cut($d['reason'] ?? '', 500);
    if (($d['applicable'] ?? null) === true && !$edits) $reason = '모델이 옮길 수 있다고 했지만 쓸 수 있는 수정 내용이 없습니다. ' . $reason;
    return ['applicable' => (bool)$ok, 'reason' => $reason, 'form' => slackai_cut($d['form'] ?? '', 120), 'edits' => $ok ? $edits : [],
            'summary_md' => slackai_cut($d['summary_md'] ?? '', 2000), 'title' => slackai_cut(preg_replace('/\s+/u', ' ', (string)($d['title'] ?? '')), 80)];
}

/** 작업기와 주고받는 중간 값(slackai_jobs.aux). 모델의 답이 준비될 때까지 작업기가 물어본다 */
function slackai_port_aux_set(PDO $pdo, int $jobId, array $aux): void {
    $pdo->prepare("UPDATE slackai_jobs SET aux = ? WHERE id = ?")->execute([json_encode($aux, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $jobId]);
}

/**
 * 작업기의 요청을 받는다(?r=worker/port_llm): 실행 중인 그 작업기의 port 일감인지 확인하고, 모델에게 물을 준비를 해 돌려준다.
 * 실제 호출은 응답을 보낸 뒤에 한다(오래 걸려 중간 서버가 연결을 끊을 수 있다) — 돌려준 $run 을 부르면 답이 aux 에 적힌다.
 * @return callable(): void
 */
function slackai_port_llm_begin(PDO $pdo, int $now, array $cfg, array $body, ?callable $generate = null, ?callable $clock = null): callable {
    $job = slackai_running_job($pdo, (int)($body['job_id'] ?? 0), (string)($body['worker'] ?? ''));
    if ($job['kind'] !== 'port') throw new SlackAiError('패치 옮기기 일감이 아닙니다');
    if ((string)($cfg['api_key'] ?? '') === '') throw new SlackAiError('Claude API 키가 없어 패치를 옮길 수 없습니다(config.php 의 slackai_api_key)');
    $rid = (string)$job['request_id'];
    $r = slackai_port_resolve($pdo, $cfg, $rid);
    $st = $pdo->prepare("SELECT body FROM requests WHERE id = ?");
    $st->execute([$rid]);
    $r['request']['body'] = (string)$st->fetchColumn();
    $files = slackai_port_files_clean($body['files'] ?? [], array_merge($r['files'], $r['refs']));
    if (!array_intersect(array_column($files, 'file'), $r['files'])) throw new SlackAiError('작업기가 보낸 소스가 없습니다');
    $applyError = slackai_cut($body['apply_error'] ?? '', 2000);
    $jobId = (int)$job['id'];
    slackai_port_aux_set($pdo, $jobId, ['state' => 'wait']);
    $pdo->prepare("UPDATE slackai_jobs SET progress = ?, lease_until = ? WHERE id = ?")
        ->execute(['모델이 이 대학 소스에 맞춰 옮기는 중', slackai_dt($now + SLACKAI_LEASE_SEC), $jobId]);

    $generate = $generate ?? 'slackai_llm_generate';
    $clock = $clock ?? 'time';
    $model = (string)(slackai_settings_get($pdo)['model_port'] ?? 'opus');
    return function () use ($pdo, $cfg, $r, $files, $applyError, $jobId, $generate, $clock, $model) {
        $usage = null;
        try {
            $res = $generate((string)$cfg['api_key'], ['system' => slackai_port_system(), 'user' => slackai_port_user($r, $files, $applyError),
                                                        'schema' => SLACKAI_PORT_SCHEMA, 'model' => $model, 'effort' => 'high', 'max_tokens' => 24000, 'timeout' => 420]);
            $usage = $res;
            $aux = ['state' => 'ready', 'data' => slackai_port_clean((array)$res['data'], array_values(array_intersect($r['files'], array_column($files, 'file'))))];
        } catch (SlackAiLlmError $e) {
            if ($e instanceof SlackAiLlmUsageError) $usage = $e->usage;
            $aux = ['state' => 'error', 'error' => slackai_cut($e->getMessage(), 500), 'retryable' => $e->retryable];
        } catch (Throwable $e) {
            error_log('slackai port: ' . $e->getMessage());
            $aux = ['state' => 'error', 'error' => '서버 오류로 모델에게 묻지 못했습니다', 'retryable' => false];
        }
        // 그 사이 일감이 다른 곳으로 넘어갔으면(시간 초과) 적지 않는다
        if ($usage) {
            $pdo->prepare("UPDATE slackai_jobs SET model = ?, tokens_in = COALESCE(tokens_in,0) + ?, tokens_out = COALESCE(tokens_out,0) + ?, cost_usd = COALESCE(cost_usd,0) + ? WHERE id = ?")
                ->execute([slackai_cut($usage['model'] ?? '', 60) ?: null, (int)($usage['tokens_in'] ?? 0), (int)($usage['tokens_out'] ?? 0), round((float)($usage['cost_usd'] ?? 0), 4), $jobId]);
        }
        $pdo->prepare("UPDATE slackai_jobs SET aux = ?, lease_until = ? WHERE id = ? AND status = 'running'")
            ->execute([json_encode($aux, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), slackai_dt($clock() + SLACKAI_LEASE_SEC), $jobId]);
    };
}

/** 작업기가 답을 기다리며 물어본다(?r=worker/port_llm_poll). @return array{state: string, data?: array, error?: string, retryable?: bool} */
function slackai_port_llm_poll(PDO $pdo, int $now, array $body): array {
    $job = slackai_running_job($pdo, (int)($body['job_id'] ?? 0), (string)($body['worker'] ?? ''));
    if ($job['kind'] !== 'port') throw new SlackAiError('패치 옮기기 일감이 아닙니다');
    $aux = json_decode((string)($job['aux'] ?? ''), true);
    if (!is_array($aux) || !in_array($aux['state'] ?? '', ['wait', 'ready', 'error'], true)) return ['state' => 'none'];
    if ($aux['state'] === 'wait') {
        $pdo->prepare("UPDATE slackai_jobs SET lease_until = ? WHERE id = ?")->execute([slackai_dt($now + SLACKAI_LEASE_SEC), (int)$job['id']]);
    }
    return $aux;
}

/** 작업기 보고(done) 저장: 수정안으로 올린다. 옮길 수 없었으면 이유만 남는다(수정안은 보이지 않는다) */
function slackai_save_port(PDO $pdo, int $now, array $job, array $result, array $usage): array {
    $rid = (string)$job['request_id'];
    $p = is_array($result['port'] ?? null) ? $result['port'] : null;
    if (!$p || !in_array($p['state'] ?? '', SLACKAI_PORT_STATES, true)) throw new SlackAiError('패치 옮기기 결과가 없습니다');
    $cur = slackai_fix_get($pdo, $rid, false);
    if ($cur && in_array($cur['status'], ['committing', 'approved', 'committed'], true)) throw new SlackAiError('이미 승인·반영에 들어간 코드 수정이 있습니다');
    $in = slackai_school_input($pdo, $rid);
    $state = (string)$p['state'];
    $made = in_array($state, ['same', 'ported'], true);
    $diff = $made ? (string)($p['diff'] ?? '') : '';
    if ($made && trim($diff) === '') throw new SlackAiError('패치가 비어 있습니다');
    $base = is_array($p['baseline'] ?? null) ? $p['baseline'] : [];
    $from = trim(slackai_cut($base['school'] ?? '', 60) . ' ' . slackai_cut($base['ver'] ?? '', 20));
    $reason = slackai_cut($p['reason'] ?? '', 500);
    $head = ['same' => "- 기준 패치(" . ($from ?: '처리 기록') . ")가 이 대학 소스에 그대로 들어갑니다.",
             'ported' => "- 기준 패치(" . ($from ?: '처리 기록') . ")를 이 대학 소스에 맞춰 옮겼습니다" . (trim((string)($p['form'] ?? '')) !== '' ? ' — 형태: ' . slackai_cut($p['form'], 120) : '') . '.',
             'applied_already' => '- 이 대학 소스에는 같은 수정이 이미 들어가 있습니다.',
             'not_applicable' => '- 이 대학 소스에는 자동으로 옮길 수 없습니다.'][$state];
    $why = $made ? [] : [$state === 'applied_already' ? '이미 같은 수정이 들어가 있음' : ('자동으로 옮길 수 없음' . ($reason !== '' ? ': ' . $reason : ''))];
    $title = slackai_cut(preg_replace('/\s+/u', ' ', (string)($p['title'] ?? '')), 80) ?: slackai_cut((string)($base['title'] ?? ''), 80) ?: '처리 기록의 수정 적용';
    $files = [];
    foreach ((array)($p['files'] ?? []) as $f) $files[] = ['file' => is_array($f) ? ($f['file'] ?? '') : $f];
    // 모델 비용은 서버가 물을 때 일감에 적어 두었다(작업기의 보고에는 사용량이 없다)
    $u = [$job['model'] ?? null, 0, 0, round((float)($job['cost_usd'] ?? 0), 4)];
    $out = slackai_save_fix($pdo, $now, ['id' => (int)$job['id'], 'request_id' => $rid], [
        'proposal' => ['diff' => $diff, 'files' => $files, 'blocked' => (array)($p['blocked'] ?? []),
                       'lint' => $made ? (array)($p['lint'] ?? []) : $why, 'base' => 'school',
                       'commit_msg' => "{$title} {$rid} #bugfix",
                       'summary_md' => trim($head . "\n" . (string)($p['summary_md'] ?? '') . ($made && $reason !== '' ? "\n- 판단: {$reason}" : ''))],
        'basis' => ['school' => $in['school']['name'], 'repo' => $in['school']['repo'], 'vcs' => $in['school']['vcs'], 'revision' => (string)($p['revision'] ?? '')],
    ], $u);
    // 어느 처리 지침으로 만든 것인지 적어 둔다(적용 방식을 그 지침에서 읽는다). 다시 만들었으면 앞선 커밋·배포 기록은 지운다
    $pbId = (int)((json_decode((string)($job['params'] ?? ''), true) ?: [])['playbook_id'] ?? 0);
    $pdo->prepare("UPDATE slackai_proposals SET playbook_id = ?, ship = NULL WHERE request_id = ?")->execute([$pbId ?: null, $rid]);
    return ['kind' => 'port', 'state' => $state, 'status' => $out['status'], 'files' => $out['files'], 'baseline' => (int)($base['run_id'] ?? 0)];
}
