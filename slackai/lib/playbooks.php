<?php
/**
 * 처리 지침: 개발자가 미리 정해 둔 처리 방식.
 *   reply   정해진 안내 답변(틀에 인자를 넣어 만든다)
 *   action  등록된 스크립트 + 인자 규칙. 봇은 임의 명령을 만들지 않고, 등록된 경로에 검증된 인자만 붙인다
 *   fix     수정 지침. 분석 모델과 개발자에게 보여 주는 글이다. 처리 기록 주제에 이어 두면 그 주제의 패치를 다른 대학 소스에 옮길 때 절차로 쓴다(lib/port.php)
 * 인자는 [{name, regex, desc}] 이고, 값은 문의에서 모델이 뽑은 뒤 여기서 정규식으로 다시 확인한다.
 */
require_once __DIR__ . '/jobs.php';

const SLACKAI_PLAYBOOK_KINDS = ['reply', 'action', 'fix'];
const SLACKAI_PLAYBOOK_DOC_MAX = 100000;   // 자동화 문서(md) 크기 한도(바이트)
const SLACKAI_PLAYBOOK_DOC_MODEL = 4000;  // 분석 모델에게는 문서의 앞부분만 준다
const SLACKAI_PLAYBOOK_MIN_CONF = 0.8;   // 이보다 낮게 맞은 것은 자동으로 쓰지 않는다

/** 인자 규칙 JSON 을 확인해 정리한다. 잘못된 것이 있으면 SlackAiError */
function slackai_playbook_args_clean($args) {
    if (is_string($args)) $args = json_decode($args, true);
    if ($args === null || $args === '') return [];
    if (!is_array($args)) throw new SlackAiError('인자 규칙은 목록이어야 합니다');
    $out = []; $seen = [];
    foreach ($args as $a) {
        if (!is_array($a)) throw new SlackAiError('인자 규칙 형식이 다릅니다');
        $name = trim((string)($a['name'] ?? ''));
        $regex = trim((string)($a['regex'] ?? ''));
        if (!preg_match('/^[a-z][a-z0-9_]{0,29}$/', $name)) throw new SlackAiError("인자 이름은 영문 소문자·숫자·_ 입니다: {$name}");
        if (isset($seen[$name])) throw new SlackAiError("인자 이름이 겹칩니다: {$name}");
        if ($regex === '' || strlen($regex) > 200) throw new SlackAiError("인자 {$name} 의 정규식을 넣어 주세요(200자 이내)");
        if (@preg_match('~^(?:' . str_replace('~', '\~', $regex) . ')$~u', '') === false) throw new SlackAiError("인자 {$name} 의 정규식이 올바르지 않습니다");
        $seen[$name] = 1;
        $out[] = ['name' => $name, 'regex' => $regex, 'desc' => slackai_cut($a['desc'] ?? '', 200)];
    }
    if (count($out) > 12) throw new SlackAiError('인자는 12개까지입니다');
    return $out;
}

function slackai_playbook_row(array $r) {
    $r['id'] = (int)$r['id'];
    $r['auto'] = (int)$r['auto'];
    $r['enabled'] = (int)$r['enabled'];
    $r['args'] = json_decode((string)($r['args'] ?? ''), true) ?: [];
    return $r;
}

function slackai_playbooks(PDO $pdo, bool $enabledOnly = false) {
    $rows = $pdo->query("SELECT * FROM slackai_playbooks" . ($enabledOnly ? " WHERE enabled = 1" : "") . " ORDER BY id")->fetchAll();
    return array_map('slackai_playbook_row', $rows);
}

function slackai_playbook(PDO $pdo, int $id) {
    $st = $pdo->prepare("SELECT * FROM slackai_playbooks WHERE id = ?");
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ? slackai_playbook_row($r) : null;
}

/** 새로 만들거나(id 없음) 고친다. @return int id */
function slackai_playbook_save(PDO $pdo, int $now, array $in, string $by) {
    $kind = (string)($in['kind'] ?? '');
    if (!in_array($kind, SLACKAI_PLAYBOOK_KINDS, true)) throw new SlackAiError('종류는 reply · action · fix 중 하나입니다');
    $name = slackai_cut($in['name'] ?? '', 120);
    $hint = slackai_cut($in['match_hint'] ?? '', 2000);
    if ($name === '' || $hint === '') throw new SlackAiError('이름과 "어떤 문의에 쓰는지" 는 꼭 적어야 합니다');
    $args = slackai_playbook_args_clean($in['args'] ?? []);
    $tpl = slackai_cut($in['reply_tpl'] ?? '', 3000);
    $script = slackai_cut($in['script'] ?? '', 300);
    $guide = slackai_cut($in['guide'] ?? '', 4000);
    $doc = is_string($in['doc_md'] ?? null) ? trim(str_replace("\r\n", "\n", mb_scrub($in['doc_md'], 'UTF-8'))) : '';
    if (strlen($doc) > SLACKAI_PLAYBOOK_DOC_MAX) throw new SlackAiError('자동화 문서(md)가 너무 큽니다(100KB 이하)');
    if ($kind === 'reply' && $tpl === '') throw new SlackAiError('안내 답변의 틀을 적어 주세요');
    if ($kind === 'action') {
        // 꺼 둔 지침(AI 가 등록한 초안 등)은 경로가 비어 있어도 된다. 켜려면 적어야 한다
        $off = isset($in['enabled']) && empty($in['enabled']);
        if ($script === '' && !$off) throw new SlackAiError('실행할 스크립트 경로를 적어 주세요(경로 없이 두려면 사용을 끕니다)');
        // 경로만 받는다. 공백·따옴표·셸 기호가 들어가면 명령을 덧붙일 수 있다
        if ($script !== '' && !preg_match('~^[A-Za-z0-9_./\\\\:-]+$~', $script)) throw new SlackAiError('스크립트 경로에는 공백이나 기호를 쓸 수 없습니다');
        if (strpos($script, '..') !== false) throw new SlackAiError('스크립트 경로에 .. 은 쓸 수 없습니다');
        if (strncmp($script, 'builtin:', 8) === 0 && slackai_action_builtin($script) === '') {
            throw new SlackAiError('내장 조치는 builtin:' . implode(' · builtin:', SLACKAI_ACTION_BUILTINS) . ' 뿐입니다');
        }
    }
    if ($kind === 'fix' && $guide === '') throw new SlackAiError('수정 지침을 적어 주세요');
    // 처리 기록의 주제에 잇는 것은 조치 지침(서버 조치)과 수정 지침(패치 옮기기, lib/port.php)이다. 주제 키는 영문 소문자·숫자·- 이다
    $topic = in_array($kind, ['action', 'fix'], true) && is_string($in['topic_key'] ?? null) ? substr(trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($in['topic_key']))), '-'), 0, 60) : '';
    $names = array_column($args, 'name');
    preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $tpl, $m);
    $unknown = array_diff(array_unique($m[1]), $names, ['result']);
    if ($unknown) throw new SlackAiError('답변 틀에 인자 규칙에 없는 자리가 있습니다: {' . implode('}, {', $unknown) . '}');
    // 설정은 세 가지다: 미사용(enabled=0) · 테스트(enabled=1, auto=0 — 실제로 하지 않고 시험 채널에 알린다) · 자동화(enabled=1, auto=1)
    $auto = (int)!empty($in['auto']);
    $vals = [$kind, $name, $hint, $tpl ?: null, $script ?: null, $topic !== '' ? $topic : null, json_encode($args, JSON_UNESCAPED_UNICODE), $guide ?: null, $doc !== '' ? $doc : null,
             $auto, (int)(!isset($in['enabled']) || !empty($in['enabled'])), slackai_cut($by, 190), slackai_dt($now)];

    $id = (int)($in['id'] ?? 0);
    if ($id) {
        if (!slackai_playbook($pdo, $id)) throw new SlackAiError('없는 처리 지침입니다', 404);
        $pdo->prepare("UPDATE slackai_playbooks SET kind=?, name=?, match_hint=?, reply_tpl=?, script=?, topic_key=?, args=?, guide=?, doc_md=?, auto=?, enabled=?, updated_by=?, updated_at=? WHERE id=?")
            ->execute([...$vals, $id]);
    } else {
        $pdo->prepare("INSERT INTO slackai_playbooks (kind, name, match_hint, reply_tpl, script, topic_key, args, guide, doc_md, auto, enabled, updated_by, updated_at, created_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute([...$vals, slackai_dt($now)]);
        $id = (int)$pdo->lastInsertId();
    }
    slackai_event($pdo, $now, $by, 'playbook.saved', null, null, ['id' => $id, 'name' => $name, 'kind' => $kind, 'auto' => $auto]);
    return $id;
}

/**
 * 처리 지침이 새로 생겼거나 AI 초안이 승인됐을 때 시험 채널에 올리는 글(슬랙 mrkdwn). 누가 만들었는지 첫 줄에서 갈린다.
 * @param string $what ai(AI 가 초안을 등록 — 사람이 확인해야 한다) | new(사람이 만듦) | approved(사람이 AI 초안을 켬)
 */
function slackai_playbook_announce_text(array $pb, string $what, string $who, string $url, string $topic = ''): string {
    $esc = fn($s) => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string)$s);
    $kinds = ['reply' => '정해진 안내', 'action' => '스크립트 (서버 조치)', 'fix' => '수정 지침 (코드 수정)'];
    $mode = empty($pb['enabled']) ? '미사용' : (empty($pb['auto']) ? '테스트 (슬랙 채널에 보고)' : '자동화');
    $who = $esc($who !== '' ? $who : '누군가');
    $lines = [];
    if ($what === 'ai') {
        $lines[] = ':rotating_light: *[승인 필요] AI 가 처리 지침 초안을 등록했습니다*';
        $lines[] = '_아직 쓰이지 않습니다(미사용). 내용을 확인하고 실행 방식을 테스트나 자동화로 바꿔야 다음 문의부터 적용됩니다._';
    } elseif ($what === 'approved') {
        $lines[] = ":white_check_mark: *[승인됨] {$who} 님이 AI 가 등록한 처리 지침 초안을 켰습니다*";
    } else {
        $lines[] = ":bust_in_silhouette: *[새 처리 지침] {$who} 님이 처리 지침을 만들었습니다*";
    }
    $lines[] = '• 이름: ' . $esc($pb['name'] ?? '');
    $lines[] = '• 종류: ' . ($kinds[$pb['kind'] ?? ''] ?? $esc($pb['kind'] ?? ''));
    if ($what !== 'ai') $lines[] = '• 실행 방식: ' . $mode;
    if ($topic !== '') $lines[] = '• 주제: ' . $esc($topic);
    if ($what === 'ai' && ($pb['kind'] ?? '') === 'action') $lines[] = '• 스크립트 경로가 비어 있습니다. 경로를 적어야 켤 수 있습니다.';
    $where = $url !== '' ? "<{$url}|처리 지침 #" . (int)$pb['id'] . ' 열기>' : 'AI-WorkHub › 처리 지침 #' . (int)$pb['id'];
    $lines[] = ($what === 'ai' ? ':point_right: 확인하고 승인하기: ' : '• 보기: ') . $where;
    return implode("\n", $lines);
}

/**
 * 위 글을 시험 채널(slackai_post_channel)에 새 글로 올린다. 올리지 못해도 지침 저장에는 영향을 주지 않는다.
 * @return string posted | off | 오류 이름
 */
function slackai_playbook_announce(PDO $pdo, int $now, array $cfg, int $id, string $what, string $who, callable $post, string $topic = ''): string {
    if (($cfg['post_token'] ?? '') === '' || ($cfg['post_channel'] ?? '') === '') return 'off';
    $pb = slackai_playbook($pdo, $id);
    if (!$pb) return 'off';
    require_once __DIR__ . '/results.php';
    $base = slackai_portal_url($pdo, $cfg);
    $text = slackai_playbook_announce_text($pb, $what, $who, $base !== '' ? "{$base}playbooks.php#p{$id}" : '', $topic);
    try {
        $res = $post('chat.postMessage', $cfg['post_token'], ['channel' => $cfg['post_channel'], 'text' => $text, 'unfurl_links' => 'false', 'unfurl_media' => 'false']);
        $out = is_array($res) && !empty($res['ok']) ? 'posted' : (string)($res['error'] ?? 'no_response');
    } catch (Throwable $e) {
        $out = 'exception: ' . $e->getMessage();
    }
    slackai_event($pdo, $now, 'notify', 'playbook.announced', null, null, ['id' => $id, 'what' => $what, 'result' => slackai_cut($out, 100)]);
    return $out;
}

function slackai_playbook_delete(PDO $pdo, int $now, int $id, string $by) {
    $pdo->prepare("DELETE FROM slackai_playbooks WHERE id = ?")->execute([$id]);
    slackai_event($pdo, $now, $by, 'playbook.deleted', null, null, ['id' => $id]);
}

/**
 * 처리 기록의 주제에 이어 둔 조치 지침(켜져 있는 것). 대조 모델에게 줄 것만 담는다 — 스크립트 경로는 보내지 않는다.
 * 한 주제에 여럿이면 먼저 만든 것 하나만 쓴다.
 * @return array<string, array{id:int, name:string, args:array}> 주제 키 → 지침
 */
function slackai_playbooks_by_topic(PDO $pdo): array {
    $out = [];
    foreach (slackai_playbooks($pdo, true) as $p) {
        $k = (string)($p['topic_key'] ?? '');
        if ($p['kind'] !== 'action' || $k === '' || isset($out[$k])) continue;
        $out[$k] = ['id' => $p['id'], 'name' => $p['name'], 'args' => array_map(fn($a) => ['name' => $a['name'], 'desc' => $a['desc']], $p['args'])];
    }
    return $out;
}

/** 워커에게 줄 목록: 고를 때 필요한 것만(스크립트 경로와 답변 틀은 보내지 않는다) */
function slackai_playbooks_for_worker(PDO $pdo) {
    return array_map(fn($p) => ['id' => $p['id'], 'kind' => $p['kind'], 'name' => $p['name'], 'match_hint' => $p['match_hint'],
                                'guide' => $p['kind'] === 'fix' ? (string)$p['guide'] : '',
                                'doc' => mb_strcut((string)($p['doc_md'] ?? ''), 0, SLACKAI_PLAYBOOK_DOC_MODEL, 'UTF-8'),
                                'args' => array_map(fn($a) => ['name' => $a['name'], 'desc' => $a['desc']], $p['args'])],
                     slackai_playbooks($pdo, true));
}

/**
 * 모델이 뽑은 인자를 규칙으로 다시 확인하고, 답변과 실행할 명령을 만든다.
 * @param array $values {이름: 값}
 * @return array{ok:bool, errors:string[], args:array, reply:string, command:string}
 *         ok 는 인자가 모두 있고 정규식에 맞을 때만 true
 */
function slackai_playbook_apply(array $pb, array $values) {
    $errors = []; $args = [];
    foreach ($pb['args'] as $rule) {
        $v = $values[$rule['name']] ?? null;
        $v = is_scalar($v) ? trim((string)$v) : '';
        if ($v === '') { $errors[] = "{$rule['name']}: 문의에서 찾지 못했습니다"; continue; }
        if (!preg_match('~^(?:' . str_replace('~', '\~', $rule['regex']) . ')$~u', $v)) { $errors[] = "{$rule['name']}: 형식이 맞지 않습니다 ({$v})"; continue; }
        $args[$rule['name']] = $v;
    }
    $ok = !$errors;
    $reply = '';
    if ($ok && (string)($pb['reply_tpl'] ?? '') !== '') {
        $reply = preg_replace_callback('/\{([a-z][a-z0-9_]*)\}/', fn($m) => $args[$m[1]] ?? $m[0], (string)$pb['reply_tpl']);
    }
    $command = '';
    if ($ok && $pb['kind'] === 'action') {
        // 값은 정규식을 통과했어도 셸에서 뜻이 바뀌지 않게 따옴표로 감싼다
        $parts = [(string)$pb['script']];
        foreach ($pb['args'] as $rule) $parts[] = '--' . $rule['name'] . '=' . escapeshellarg($args[$rule['name']]);
        $command = implode(' ', $parts);
    }
    return ['ok' => $ok, 'errors' => $errors, 'args' => $args, 'reply' => $reply, 'command' => $command];
}

/**
 * 분석에 붙은 처리 지침을 화면용으로 푼다. 처리 지침이 지워졌거나 꺼졌으면 null.
 * auto_ready: 봇이 스스로 답변해도 되는 조건을 모두 채웠는가(자동 켜짐, 인자 통과, 신뢰도, 대학 확정, 실행 결과가 필요 없는 답변)
 */
function slackai_playbook_for_analysis(PDO $pdo, ?array $analysis, ?array $school = null) {
    $id = (int)($analysis['playbook_id'] ?? 0);
    if (!$id) return null;
    $pb = slackai_playbook($pdo, $id);
    if (!$pb || !$pb['enabled']) return null;
    $conf = (float)($analysis['playbook_conf'] ?? 0);
    $applied = slackai_playbook_apply($pb, json_decode((string)($analysis['playbook_args'] ?? ''), true) ?: []);
    $why = [];
    if (!$pb['auto']) $why[] = '테스트로 설정돼 있음';
    if (!$applied['ok']) $why[] = '인자 확인 실패';
    if ($conf < SLACKAI_PLAYBOOK_MIN_CONF) $why[] = '매칭 신뢰도 낮음';
    if ($pb['kind'] === 'action') {
        if (($school['status'] ?? '') !== 'confirmed') $why[] = '대학이 하나로 정해지지 않음';
        $why[] = '조치를 실행한 뒤에 답변한다';
    }
    if ($pb['kind'] === 'fix') $why[] = '코드 수정은 답변을 자동으로 달지 않음';
    if ($applied['reply'] === '' || strpos($applied['reply'], '{result}') !== false) $why[] = '실행 결과가 들어가야 하는 답변';
    return ['id' => $pb['id'], 'kind' => $pb['kind'], 'name' => $pb['name'], 'auto' => $pb['auto'], 'topic_key' => (string)($pb['topic_key'] ?? ''), 'guide' => (string)($pb['guide'] ?? ''), 'doc_md' => (string)($pb['doc_md'] ?? ''),
            'conf' => $conf, 'min_conf' => SLACKAI_PLAYBOOK_MIN_CONF, 'ok' => $applied['ok'], 'errors' => $applied['errors'], 'args' => $applied['args'],
            'reply' => $applied['reply'], 'command' => $applied['command'],
            'auto_ready' => !$why, 'auto_blockers' => array_values(array_unique($why))];
}
