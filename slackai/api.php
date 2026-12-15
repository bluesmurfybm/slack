<?php
/**
 * 티켓 AI 1차 응대 API. 경로는 ?r= 로 준다.
 *
 * 화면 (포털 로그인 세션)
 *   GET  ?r=state&id=Rec…            분석·유사 문의·처리 지침·수정안·최근 일감
 *   GET  ?r=stats&days=30            지표
 *   GET  ?r=playbooks                처리 지침 목록과 채택 기록
 *   POST ?r=action  {id, action:'reanalyze', note}   다시 분석(추가 지시를 함께 줄 수 있다)
 *   POST ?r=action  {id, action:'reply', text}       답변 등록: 고친 답변을 봇이 그 티켓 스레드에 단다
 *   POST ?r=action  {id, action:'reject', reason}    이 분석을 쓰지 않는다고 표시
 *   POST ?r=action  {id, action:'act_preview'}       조치 지침 미리 보기(서버를 읽기만 한다)
 *   POST ?r=action  {id, action:'act_apply'}         미리 본 조치를 실행
 *   POST ?r=action  {id, action:'fix_port'}          수정안 만들기: 처리 기록의 패치를 이 대학 소스에 맞춰 옮긴다(작업기)
 *   POST ?r=action  {id, action:'fix_approve', message}  승인하고 코드 반영(워커가 커밋·push) · 'fix_reject' · 'fix_commit' {commit}(직접 커밋한 경우)
 *   GET  ?r=settings                                 설정 화면: 모델·비용 상한의 지금 값과 선택지
 *   POST ?r=settings {values:{key:값}}               저장. 빈 값이면 원래 값(config.php · 워커 .env)으로
 *   POST ?r=mykey   {key}                            내 개인 Anthropic API 키 등록(빈 값이면 삭제). 내가 요청한 분석은 이 키로 돈다
 *   POST ?r=action  {id, action:'reply_make'}        반영된 수정 내용으로 완료 답변 초안을 다시 만든다(적용이 끝나면 자동으로 만들어진다)
 *   POST ?r=action  {id, action:'deploy_preview', target:'one'|'all'} · 'deploy_run'   적용(해당 대학에만)·모든 대학 긴급 패치: 미리 보기 → 확인
 *   GET  ?r=patch&id=Rec…            수정안 패치 파일
 *   GET  ?r=comments&id=Rec…         슬랙 티켓 스레드의 실제 댓글(읽기만. 보는 사람의 슬랙 토큰, 없으면 slackai_slack_token)
 *   GET  ?r=people                   댓글에서 @멘션할 수 있는 사람들(티켓의 요청자·담당자로 나온 적이 있는 슬랙 사용자)
 *   POST ?r=playbook/save   {id?, kind, name, …}     처리 지침 등록·수정
 *   POST ?r=playbook/delete {id}
 * ai-coach 처리 기록 (화면 slackai/coach.php 와 ai-coach 스킬. 스킬은 Authorization: Bearer <개인 API 토큰>)
 *   GET  ?r=coach[&topic=&handling=&q=&wrong=1&limit=]   주제별 집계 + 기록 목록
 *   GET  ?r=coach/topics             주제 목록만(스킬이 기존 주제 키를 고르려고 부른다)
 *   GET  ?r=coach/run&id=N           기록 한 건(패치 포함)
 *   POST ?r=coach/record {…}         분석 1건 저장(같은 사람·같은 티켓은 덮어씀)
 *   POST ?r=coach/recall {title, body, school_name, ticket_url, limit}   비슷한 과거 기록
 *   POST ?r=coach/link   {ticket, commit, repo, diff}    그 티켓의 기록에 커밋을 붙인다
 *   POST ?r=coach/commit {id, commit, diff}               기록에 커밋 아이디·리비전을 직접 적는다(빈 값이면 지움). diff 는 선택
 *   POST ?r=ticket/commit     {ticket, commit, diff, note}   티켓에 커밋을 붙인다(ai-coach 기록이 없어도 된다). 같은 커밋이면 고침
 *   POST ?r=ticket/commit-del {id}                            붙인 커밋 지우기
 *   POST ?r=coach/mark   {id, wrong, note}               틀림 표시(대조·집계에서 뺀다)·해제
 *   POST ?r=coach/decide {topic_key, decision, note, label, auto_on}   주제에 사람의 판정
 *   POST ?r=coach/merge  {from, to}                      키가 갈린 주제 합치기
 * 서버 실행기: slackai_api_key 가 있으면 GET ?r=inbox · POST ?r=action 응답을 보낸 뒤 같은 요청에서 접수 분석을 이어 돌린다(lib/runner.php).
 *   화면이 닫혀 있을 때는 서버 cron 의 slackai/run.php 가 돌린다.
 * 워커 (사내망 PC. Authorization: Bearer <개인 API 토큰>)
 *   POST ?r=worker/poll    {worker}                  살아 있음 알림. 새 티켓을 찾아 일감으로 쌓는다
 *   POST ?r=worker/claim   {worker}                  대기 일감 하나 + 그 일감의 입력
 *   POST ?r=worker/report  {job_id, worker, event…}  진행·완료·실패
 *   POST ?r=worker/port_llm {job_id, worker, files:[{file, content}], apply_error}   패치 옮기기: 현재 소스로 모델에게 묻는다(답은 나중에)
 *   POST ?r=worker/port_llm_poll {job_id, worker}                                  그 답: {state: wait|ready|error, data}
 *   POST ?r=worker/preview {id}                      일감 없이 접수 분석 입력만(워커 --dry-run 용). 아무것도 저장하지 않는다
 *
 * slackai_enabled 가 꺼져 있으면 모든 경로가 404 다. POST 는 JSON 본문만 받는다(CSRF 방지).
 */
date_default_timezone_set('Asia/Seoul');
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/enabled.php';
require_once __DIR__ . '/lib/jobs.php';
require_once __DIR__ . '/lib/similar.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** 응답을 보낸 뒤 같은 요청에서 이어서 할 일(서버 실행기). 없으면 null */
$slackaiAfter = null;

/** 처리 지침 목록 + 고친 사람의 이름(updated_name). 포털 계정의 이름을 쓰고, AI 가 등록한 것은 'AI' 다 */
function slackai_playbooks_named(PDO $pdo): array {
    $list = slackai_playbooks($pdo);
    // 이메일이 그대로 맞는 계정을 먼저, 없으면 아이디(@ 앞)가 같은 계정의 이름을 쓴다(계정의 도메인이 다른 환경)
    $byEmail = []; $byId = [];
    try {
        foreach (portal_db()->query("SELECT email, name FROM portal_users ORDER BY id")->fetchAll() as $r) {
            $email = strtolower(trim((string)$r['email']));
            $byEmail[$email] = (string)$r['name'];
            $byId[explode('@', $email)[0]] ??= (string)$r['name'];
        }
    } catch (Throwable $e) {
        error_log('slackai playbooks names: ' . $e->getMessage());
    }
    foreach ($list as &$p) {
        $by = strtolower(trim((string)($p['updated_by'] ?? '')));
        $p['updated_name'] = $by === 'ai' ? 'AI' : ($byEmail[$by] ?? $byId[explode('@', $by)[0]] ?? '');
    }
    unset($p);
    return $list;
}

function slackai_out($data, int $status = 200) {
    global $slackaiAfter;
    http_response_code($status);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    if (!$slackaiAfter || $status !== 200) {
        echo $json;
        exit;
    }
    // 화면이 기다리지 않게 응답을 먼저 끝내고, 접수 분석을 이어서 돌린다
    $after = $slackaiAfter;
    $slackaiAfter = null;
    ignore_user_abort(true);
    if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
    @ini_set('zlib.output_compression', '0');
    header('Content-Length: ' . strlen($json));
    header('Connection: close');
    echo $json;
    while (ob_get_level() > 0) ob_end_flush();
    flush();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    try {
        $after();
    } catch (Throwable $e) {
        error_log('slackai runner: ' . $e->getMessage());
    }
    exit;
}

$user = current_portal_user();
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (!$user) slackai_out(['detail' => '로그인이 필요합니다'], 401);

$cfg = slackai_cfg();
if (!$cfg['enabled']) slackai_out(['detail' => '없는 API 입니다'], 404);

$route = (string)($_GET['r'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$now = time();
$listUrl = (string)((require __DIR__ . '/../config.php')['list_url'] ?? '');

try {
    require_once __DIR__ . '/db.php';
    require_once __DIR__ . '/../slack/slack_lib.php';
    require_once __DIR__ . '/lib/view.php';
    require_once __DIR__ . '/lib/stats.php';
    require_once __DIR__ . '/lib/inbox.php';
    require_once __DIR__ . '/lib/runner.php';
    $pdo = slackai_db();

    // 리스트별 댓글 채널: 실제 티켓 스레드에 답변을 달 때(허용 목록의 리스트)와 과거 댓글을 읽을 때 쓴다
    $boards = require __DIR__ . '/../slack/boards.php';
    $cfg = slackai_cfg();   // boards.php 가 같은 이름($cfg)에 포털 설정을 넣으므로 다시 읽는다
    $baseCfg = $cfg;                               // config.php 그대로(설정 화면이 원래 값을 보여 줄 때 쓴다)
    $cfg = slackai_settings_apply($pdo, $cfg);     // 설정 화면에서 바꾼 값(하루 비용 상한)을 덮는다
    $cfg['board_channels'] = array_map(fn($b) => (string)($b['comment_channel'] ?? ''), $boards);
    $cfg['list_url'] = $listUrl;
    $cfg['my_key'] = !empty($user['anthropic_key_enc']);   // 로그인한 사람이 개인 Anthropic 키를 등록해 두었는가

    $ticketId = function ($v) {
        $id = (string)$v;
        if (!preg_match('/^Rec[0-9A-Z]{6,}$/', $id)) throw new SlackAiError('티켓 ID 가 아닙니다');
        return $id;
    };

    // 댓글 읽기: 토큰이 설정돼 있을 때만. 한 티켓의 댓글을 못 읽어도 분석은 계속한다
    $comments = null;
    if ($cfg['slack_token'] !== '') {
        require_once __DIR__ . '/lib/comments.php';
        $comments = function (array $row) use ($cfg, $boards) {
            try {
                return slackai_comments_plain($cfg['slack_token'], $boards, $row);
            } catch (Throwable $e) {
                return '';
            }
        };
    }

    // 회사 API 키가 있으면 서버가 접수 분석을 직접 돌린다: 목록을 읽을 때와 버튼을 눌렀을 때, 응답을 보낸 뒤에
    if ($cfg['api_key'] !== '' && (($method === 'GET' && $route === 'inbox') || ($method === 'POST' && $route === 'action'))) {
        $slackaiAfter = function () use ($pdo, $cfg, $comments) {
            set_time_limit(900);
            slackai_runner_pass($pdo, $cfg, ['max' => 2, 'seconds' => 240, 'comments' => $comments, 'key_lookup' => function (string $email) {
                $st = portal_db()->prepare("SELECT anthropic_key_enc FROM portal_users WHERE email = ? LIMIT 1");
                $st->execute([$email]);
                return dec_token((string)$st->fetchColumn());
            }]);
        };
    }

    if ($method === 'GET') {
        if ($route === 'settings') slackai_out(slackai_settings_view($pdo, $baseCfg, $now, require __DIR__ . '/../config.php'));
        if ($route === 'inbox') slackai_out(slackai_inbox($pdo, $cfg, in_array($_GET['filter'] ?? '', ['todo', 'unasg', 'open', 'done', 'all'], true) ? $_GET['filter'] : 'todo', (string)($_GET['q'] ?? ''),
                                                           slackai_inbox_filters(json_decode((string)($_GET['f'] ?? ''), true))));
        if ($route === 'state') slackai_out(slackai_view($pdo, $cfg, $ticketId($_GET['id'] ?? '')));
        if ($route === 'patch') {
            $p = slackai_fix_get($pdo, $ticketId($_GET['id'] ?? ''));
            if (!$p || (string)$p['diff'] === '') throw new SlackAiError('패치가 없습니다', 404);
            header('Content-Type: text/x-diff; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $p['request_id'] . '.patch"');
            echo $p['diff'];
            exit;
        }
        if ($route === 'comments') {
            // 슬랙 티켓 스레드의 실제 댓글(읽기만). 보는 사람의 슬랙 토큰으로 읽고, 없으면 slackai_slack_token 으로 읽는다
            $rid = $ticketId($_GET['id'] ?? '');
            $tok = (string)($_SESSION['slack_cache']['token'] ?? '') ?: (string)$cfg['slack_token'];
            if ($tok === '') slackai_out(['ok' => false, 'why' => '슬랙 토큰이 없어 댓글을 읽지 못합니다', 'comments' => []]);
            $st = $pdo->prepare("SELECT id, list_id, created FROM requests WHERE id = ?");
            $st->execute([$rid]);
            $row = $st->fetch();
            if (!$row) throw new SlackAiError('없는 티켓입니다', 404);
            require_once __DIR__ . '/lib/comments.php';
            try {
                slackai_out(['ok' => true, 'comments' => slackai_comments_list($tok, $boards, $row, 100)]);
            } catch (Throwable $e) {
                slackai_out(['ok' => false, 'why' => '슬랙에서 댓글을 읽지 못했습니다', 'comments' => []]);
            }
        }
        if ($route === 'people') {
            require_once __DIR__ . '/lib/comments.php';
            slackai_out(['people' => slackai_people($pdo)]);
        }
        if ($route === 'coach' || $route === 'coach/topics') {
            $out = ['ok' => true, 'topics' => slackai_coach_topics($pdo), 'handlings' => SLACKAI_COACH_HANDLINGS];
            if ($route === 'coach') {
                $out += ['runs' => slackai_coach_runs($pdo, $_GET), 'auto_levels' => SLACKAI_COACH_AUTO_LEVELS, 'source_deps' => SLACKAI_COACH_SOURCE_DEPS,
                         'routes' => SLACKAI_COACH_ROUTES, 'decisions' => SLACKAI_COACH_DECISIONS,
                         'rule' => ['tickets' => SLACKAI_COACH_READY_TICKETS, 'share' => SLACKAI_COACH_READY_SHARE, 'school_max' => SLACKAI_COACH_SCHOOL_MAX]];
            }
            slackai_out($out);
        }
        if ($route === 'coach/run') {
            $run = slackai_coach_run($pdo, (int)($_GET['id'] ?? 0));
            if (!$run) throw new SlackAiError('없는 기록입니다', 404);
            slackai_out(['ok' => true, 'run' => $run]);
        }
        if ($route === 'results') {
            require_once __DIR__ . '/lib/results.php';
            slackai_portal_url_learn($pdo, $now);
            slackai_out(['results' => slackai_results($pdo, $_GET)]);
        }
        if ($route === 'stats') slackai_out(slackai_stats($pdo, $cfg, $now, (int)($_GET['days'] ?? 30)));
        if ($route === 'playbooks') {
            slackai_out(['playbooks' => slackai_playbooks_named($pdo), 'adoption' => (object)slackai_playbook_adoption($pdo),
                         'promote_after' => $cfg['promote_after'], 'min_conf' => SLACKAI_PLAYBOOK_MIN_CONF,
                         // 지침을 이을 수 있는 처리 기록 주제('제외' 판정은 뺀다). 조치 지침은 서버 조치 주제에, 수정 지침은 소스·문구 수정 주제에 잇는다(화면이 고른다)
                         'topics' => array_values(array_map(fn($t) => ['key' => $t['key'], 'label' => (string)$t['label'], 'decision' => $t['decision'], 'tickets' => (int)$t['tickets'], 'handling' => (string)$t['handling']],
                                                            array_filter(slackai_coach_topics($pdo), fn($t) => in_array($t['handling'], ['server', 'code_common', 'code_school', 'text'], true) && $t['decision'] !== 'rejected')))]);
        }
        throw new SlackAiError('없는 API 입니다', 404);
    }

    if ($method !== 'POST') throw new SlackAiError('없는 API 입니다', 404);
    if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) {
        throw new SlackAiError('JSON 으로 보내야 합니다', 415);
    }
    $body = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($body)) $body = [];

    switch ($route) {
        case 'settings':
            // 설정 화면: 모델·비용 상한 저장. 준 키만 바꾸고, 빈 값은 원래 값(config.php · 워커 .env)으로 되돌린다
            slackai_settings_save($pdo, $now, is_array($body['values'] ?? null) ? $body['values'] : [], $user['email']);
            slackai_out(['ok' => true] + slackai_settings_view($pdo, $baseCfg, $now, require __DIR__ . '/../config.php'));

        case 'mykey':
            // 내 개인 Anthropic API 키 등록·삭제. EnvLog 의 AI 상자와 같은 칸(portal_users.anthropic_key_enc)에 암호화해 둔다. 키는 화면으로 다시 내려가지 않는다
            $key = trim((string)($body['key'] ?? ''));
            if ($key !== '' && !preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,}$/', $key)) throw new SlackAiError('Anthropic API 키 형식이 아닙니다 (sk-ant-… 로 시작)');
            portal_db()->prepare("UPDATE portal_users SET anthropic_key_enc = ? WHERE id = ?")->execute([$key === '' ? null : enc_token($key), (int)$user['id']]);
            slackai_event($pdo, $now, $user['email'], $key === '' ? 'mykey.removed' : 'mykey.saved');
            slackai_out(['ok' => true, 'my_key' => $key !== '']);

        case 'action':
            $id = $ticketId($body['id'] ?? '');
            $act = (string)($body['action'] ?? '');
            if (!in_array($act, ['reanalyze', 'reply', 'reject', 'act_preview', 'act_apply',
                                 'fix_approve', 'fix_reject', 'fix_commit', 'fix_port', 'fix_cancel', 'ship_run', 'ship_redeploy', 'ship_dismiss', 'deploy_preview', 'deploy_run', 'reply_make', 'practice_reset'], true)) throw new SlackAiError('모르는 동작입니다');
            $st = $pdo->prepare("SELECT 1 FROM requests WHERE id = ?");
            $st->execute([$id]);
            if (!$st->fetchColumn()) throw new SlackAiError('없는 티켓입니다', 404);

            if ($act === 'reply') {
                $text = trim((string)($body['text'] ?? ''));
                if ($text === '') throw new SlackAiError('답변 내용을 입력하세요');
                if (mb_strlen($text, 'UTF-8') > SLACKAI_REPLY_MAX) throw new SlackAiError('답변은 ' . SLACKAI_REPLY_MAX . '자까지입니다');
                $st = $pdo->prepare("SELECT reply_md, playbook_id FROM slackai_analysis WHERE request_id = ?");
                $st->execute([$id]);
                $a = $st->fetch() ?: [];
                $draft = trim(str_replace("\r", '', (string)($a['reply_md'] ?? '')));
                $r = slackai_notify_reply($pdo, $now, $cfg, $id, $text, $listUrl, $user['email'],
                                          ['edited' => str_replace("\r", '', $text) !== $draft, 'playbook_id' => $a['playbook_id'] ?? null],
                                          'slackPost', 'slackFindRecordThread');
                if (!$r['posted']) {
                    $why = ['off' => '답변을 올릴 채널이 설정되지 않았습니다(slackai_post_channel · slackai_post_token)',
                            'no_thread' => '이 티켓에는 아직 댓글 스레드가 없어 봇이 달 수 없습니다',
                            'no_board_channel' => '이 리스트의 댓글 채널이 설정되지 않았습니다'][$r['reason']] ?? ('슬랙에 올리지 못했습니다: ' . $r['reason']);
                    throw new SlackAiError($why, $r['reason'] === 'off' ? 400 : 502);
                }
                slackai_out(['ok' => true] + slackai_view($pdo, $cfg, $id));
            }

            if ($act === 'reject') {
                slackai_reject($pdo, $now, $id, $user['email'], (string)($body['reason'] ?? ''));
                slackai_out(['ok' => true] + slackai_view($pdo, $cfg, $id));
            }

            if ($act === 'act_preview' || $act === 'act_apply') {
                $r = slackai_action_request($pdo, $now, $cfg, $id, $act === 'act_apply' ? 'apply' : 'preview', $user['email']);
                slackai_out(['ok' => true, 'job_id' => $r['id'], 'created' => $r['created']] + slackai_view($pdo, $cfg, $id));
            }

            if ($act === 'reply_make') {
                if ($cfg['user_key'] === 'require' && !$cfg['my_key']) throw new SlackAiError('개인 Anthropic API 키가 등록되어 있지 않습니다');
                $r = slackai_reply_request($pdo, $now, $id, $user['email']);
                slackai_out(['ok' => true, 'job_id' => $r['id'], 'created' => $r['created']] + slackai_view($pdo, $cfg, $id));
            }

            if (strncmp($act, 'ship_', 5) === 0) {
                // 처리 지침 실행의 커밋·운영 배포(lib/ship.php)
                if ($act === 'ship_run') slackai_ship_request($pdo, $now, $cfg, $id, 'all', (string)($body['message'] ?? ''), $user['email']);
                elseif ($act === 'ship_redeploy') slackai_ship_request($pdo, $now, $cfg, $id, 'deploy', '', $user['email']);
                else slackai_ship_dismiss($pdo, $now, $id, $user['email']);
                slackai_out(['ok' => true] + slackai_view($pdo, $cfg, $id));
            }

            if (strncmp($act, 'fix_', 4) === 0 || strncmp($act, 'deploy_', 7) === 0) {
                if (!$cfg['fix_enabled']) throw new SlackAiError('수정안 기능이 꺼져 있습니다(slackai_fix_enabled)');
                if ($act === 'fix_port') slackai_port_request($pdo, $now, $cfg, $id, $user['email']);
                elseif ($act === 'fix_cancel') slackai_port_cancel($pdo, $now, $id, $user['email']);
                elseif ($act === 'fix_approve') slackai_fix_decide($pdo, $now, $cfg, $id, 'approve', (string)($body['message'] ?? ''), $user['email']);
                elseif ($act === 'fix_reject') slackai_fix_decide($pdo, $now, $cfg, $id, 'reject', '', $user['email']);
                elseif ($act === 'fix_commit') {
                    slackai_fix_commit($pdo, $now, $id, (string)($body['commit'] ?? ''), $user['email']);
                    slackai_reply_after($pdo, $now, $cfg, ['kind' => 'commit', 'request_id' => $id]);
                }
                else slackai_deploy_request($pdo, $now, $cfg, $id, $act === 'deploy_run' ? 'deploy' : 'preview', (string)($body['target'] ?? 'one'), $user['email']);
                slackai_out(['ok' => true] + slackai_view($pdo, $cfg, $id));
            }

            $note = slackai_cut($body['note'] ?? '', 2000);
            if ($cfg['user_key'] === 'require' && !$cfg['my_key']) {
                throw new SlackAiError('개인 Anthropic API 키가 등록되어 있지 않습니다. EnvLog 의 AI 상자 → API 키에서 등록한 뒤 다시 요청하세요');
            }
            if ($act === 'practice_reset') {
                slackai_practice_reset($pdo, $now, $cfg, $id, $user['email']);
                slackai_out(['ok' => true] + slackai_view($pdo, $cfg, $id));
            }
            $r = slackai_enqueue($pdo, $now, 'triage', $id, ['source' => 'user', 'force' => 1, 'note' => $note], $user['email'], 5);
            if ($r['created']) slackai_event($pdo, $now, $user['email'], 'reanalyze', $id, $r['id'], $note !== '' ? ['note' => $note] : []);
            slackai_out(['ok' => true, 'job_id' => $r['id'], 'created' => $r['created']] + slackai_view($pdo, $cfg, $id));

        case 'coach/record':
            $row = slackai_coach_clean($body);
            $rid = slackai_coach_record($pdo, $row, $user, slackai_dt($now));
            slackai_event($pdo, $now, $user['email'], 'coach.recorded', $row['ticket_id'], null,
                          ['run' => $rid, 'topic' => $row['topic_key'], 'handling' => $row['handling'], 'auto' => $row['auto_level']]);
            $topic = null;
            foreach (slackai_coach_topics($pdo) as $t) {
                if ($t['key'] === $row['topic_key']) { $topic = $t; break; }
            }
            slackai_out(['ok' => true, 'id' => $rid, 'topic' => $topic]);

        case 'coach/recall':
            $text = fn($k, $n) => mb_substr(is_string($body[$k] ?? null) ? $body[$k] : '', 0, $n, 'UTF-8');
            slackai_out(['ok' => true, 'topics' => array_map(fn($t) => ['key' => $t['key'], 'label' => $t['label'], 'handling' => $t['handling'], 'tickets' => $t['tickets']],
                                                           slackai_coach_topics($pdo)),
                         'records' => slackai_coach_recall($pdo, $text('title', 300), $text('body', 4000), $text('school_name', 120),
                                                           slackai_coach_ticket_id($body['ticket_url'] ?? ''), (int)($body['limit'] ?? 5))]);

        case 'coach/link':
            $str = fn($k) => is_string($body[$k] ?? null) ? $body[$k] : '';
            $n = slackai_coach_link($pdo, $str('ticket'), trim($str('commit')), $str('repo'), $str('diff'), slackai_dt($now), (string)$user['name']);
            if ($n) slackai_event($pdo, $now, $user['email'], 'coach.linked', slackai_coach_ticket_id($str('ticket')), null, ['commit' => trim($str('commit'))]);
            // "이 티켓의 커밋" 에도 늘 남긴다: ai-coach 기록이 있든 없든 커밋 아이디를 한곳에서 찾을 수 있게(기록에는 마지막 커밋 하나만 남는다)
            slackai_ticket_commit_set($pdo, $str('ticket'), trim($str('commit')), $str('repo'), $str('diff'), '', (string)$user['name'], slackai_dt($now));
            slackai_event($pdo, $now, $user['email'], 'ticket.commit', slackai_coach_ticket_id($str('ticket')), null, ['commit' => trim($str('commit')), 'via' => 'link']);
            slackai_out(['ok' => true, 'linked' => $n, 'ticket_commit' => true]);

        case 'ticket/commit':
            $str = fn($k) => is_string($body[$k] ?? null) ? $body[$k] : '';
            $cid = slackai_ticket_commit_set($pdo, $str('ticket'), $str('commit'), '', $str('diff'), trim($str('note')), (string)$user['name'], slackai_dt($now));
            slackai_event($pdo, $now, $user['email'], 'ticket.commit', slackai_coach_ticket_id($str('ticket')), null, ['commit' => slackai_coach_commit_id($str('commit'))]);
            slackai_out(['ok' => true, 'id' => $cid]);

        case 'ticket/commit-del':
            slackai_ticket_commit_del($pdo, (int)($body['id'] ?? 0));
            slackai_event($pdo, $now, $user['email'], 'ticket.commit_del', null, null, ['row' => (int)($body['id'] ?? 0)]);
            slackai_out(['ok' => true]);

        case 'coach/commit':
            slackai_coach_commit_set($pdo, (int)($body['id'] ?? 0), is_string($body['commit'] ?? null) ? $body['commit'] : '',
                                     is_string($body['diff'] ?? null) ? $body['diff'] : '', (string)$user['name'], slackai_dt($now));
            // 기록에 직접 적은 커밋도 "이 티켓의 커밋" 에 남긴다(지울 때는 그대로 둔다 — 거기서 따로 지운다)
            if (slackai_coach_commit_id($body['commit'] ?? '') !== '' && ($crun = slackai_coach_run($pdo, (int)($body['id'] ?? 0)))) {
                slackai_ticket_commit_set($pdo, (string)$crun['ticket_id'], (string)$body['commit'], '', is_string($body['diff'] ?? null) ? $body['diff'] : '', '', (string)$user['name'], slackai_dt($now));
            }
            slackai_event($pdo, $now, $user['email'], 'coach.commit', null, null, ['run' => (int)($body['id'] ?? 0), 'commit' => slackai_coach_commit_id($body['commit'] ?? '')]);
            slackai_out(['ok' => true]);

        case 'coach/mark':
            slackai_coach_mark($pdo, (int)($body['id'] ?? 0), !empty($body['wrong']), (string)($body['note'] ?? ''), (string)$user['name'], slackai_dt($now));
            slackai_event($pdo, $now, $user['email'], 'coach.marked', null, null, ['run' => (int)($body['id'] ?? 0), 'wrong' => (int)!empty($body['wrong'])]);
            slackai_out(['ok' => true]);

        case 'coach/decide':
            slackai_coach_decide($pdo, (string)($body['topic_key'] ?? ''), (string)($body['decision'] ?? ''), (string)($body['note'] ?? ''),
                                 (string)($body['label'] ?? ''), (string)$user['name'], slackai_dt($now), !empty($body['auto_on']));
            slackai_out(['ok' => true]);

        case 'coach/merge':
            slackai_out(['ok' => true, 'moved' => slackai_coach_merge($pdo, (string)($body['from'] ?? ''), (string)($body['to'] ?? ''))]);

        case 'playbook/save':
            // 자동은 초안이 기준 횟수만큼 연속으로 그대로 채택된 뒤에만 켤 수 있다(이미 켜져 있던 것은 그대로 둘 수 있다)
            $pid = (int)($body['id'] ?? 0);
            $was = $pid ? slackai_playbook($pdo, $pid) : null;
            if (!empty($body['auto']) && ($body['kind'] ?? '') !== 'fix' && !($was && $was['auto']) && $cfg['promote_after'] > 0) {
                $streak = $pid ? (slackai_playbook_adoption($pdo)[$pid]['unedited_streak'] ?? 0) : 0;
                if ($streak < $cfg['promote_after']) {
                    throw new SlackAiError("자동으로 바꾸려면 초안이 연속 {$cfg['promote_after']}건 고치지 않고 등록돼야 합니다(지금 {$streak}건)");
                }
            }
            $pid = slackai_playbook_save($pdo, $now, $body, $user['email']);
            slackai_out(['ok' => true, 'id' => $pid, 'playbooks' => slackai_playbooks_named($pdo)]);

        case 'playbook/delete':
            slackai_playbook_delete($pdo, $now, (int)($body['id'] ?? 0), $user['email']);
            slackai_out(['ok' => true, 'playbooks' => slackai_playbooks_named($pdo)]);

        case 'worker/poll':
            slackai_stale_sweep($pdo, $now);
            $queued = slackai_scan_new($pdo, $cfg, $now);
            try {
                slackai_repeats_notify($pdo, $now, $cfg, 'slackPost');
                slackai_reactions_check($pdo, $now, $cfg, 'slackGet');
            } catch (Throwable $e) {
                error_log('slackai weekly: ' . $e->getMessage());
            }
            slackai_out(['ok' => true, 'queued' => $queued, 'over_budget' => slackai_over_budget($pdo, $cfg, $now),
                         'daily_cost' => slackai_daily_cost($pdo, $now), 'daily_usd' => $cfg['daily_usd']]);

        case 'worker/claim':
            $worker = slackai_cut($body['worker'] ?? '', 60);
            if ($worker === '') throw new SlackAiError('worker 가 필요합니다');
            $job = slackai_claim($pdo, $cfg, $now, $worker, array_filter((array)($body['kinds'] ?? []), 'is_string'));
            if (!$job) slackai_out(['job' => null]);
            $rid = (string)$job['request_id'];
            try {
                if ($job['kind'] === 'commit') $input = slackai_commit_input($pdo, $rid);
                elseif ($job['kind'] === 'reply') $input = slackai_reply_input($pdo, $rid, $comments);
                elseif ($job['kind'] === 'deploy') $input = slackai_deploy_input($pdo, $rid, json_decode((string)$job['params'], true) ?: []);
                elseif ($job['kind'] === 'port') $input = slackai_port_input($pdo, $cfg, $rid);
                elseif ($job['kind'] === 'ship') $input = slackai_ship_input($pdo, $rid, json_decode((string)$job['params'], true) ?: []);
                elseif ($job['kind'] === 'action') $input = slackai_action_input($pdo, $cfg, $rid, json_decode((string)$job['params'], true) ?: []);
                else $input = slackai_triage_input($pdo, $rid, $comments);
                if (!$input) throw new SlackAiError('티켓이 없습니다');
                // 사람이 요청한 분석은 그 사람의 개인 키로 돌린다(키는 이 응답에만 싣고 저장하지 않는다)
                $jk = slackai_job_key($cfg, $job, function (string $email) {
                    $st = portal_db()->prepare("SELECT anthropic_key_enc FROM portal_users WHERE email = ? LIMIT 1");
                    $st->execute([$email]);
                    return dec_token((string)$st->fetchColumn());
                });
                if ($jk['error'] !== '') throw new SlackAiError($jk['error']);
                if ($jk['key'] !== '') slackai_event($pdo, $now, $jk['owner'], 'job.user_key', $rid, (int)$job['id'], []);
            } catch (SlackAiError $e) {
                slackai_report($pdo, $now, ['job_id' => $job['id'], 'worker' => $worker, 'event' => 'failed', 'error' => $e->getMessage()]);
                slackai_out(['job' => null]);
            }
            slackai_out(['job' => ['id' => (int)$job['id'], 'kind' => $job['kind'], 'request_id' => $rid,
                                   'attempts' => (int)$job['attempts'], 'params' => json_decode((string)$job['params'], true) ?: [],
                                   'input' => $input, 'llm_key' => $jk['key'], 'llm_owner' => $jk['owner'],
                                   'settings' => slackai_settings_worker($pdo)]]);   // 설정 화면에서 바꾼 모델·상한(없으면 워커 .env)

        case 'worker/report':
            $out = slackai_report($pdo, $now, $body);
            if (($body['event'] ?? '') === 'done') {
                // 알림 → 조치 지침 → 완료 답변 초안. 어느 것이 실패해도 보고는 성공이다
                slackai_job_done_after($pdo, $now, $cfg, (int)($body['job_id'] ?? 0), $listUrl);
            }
            slackai_out($out);

        case 'worker/port_llm':
            // 패치 옮기기: 작업기가 받은 현재 소스로 모델에게 묻는다. 오래 걸리므로 받았다는 응답을 먼저 보내고 이어서 부른다(답은 port_llm_poll 로 받아 간다)
            $slackaiAfter = slackai_port_llm_begin($pdo, $now, $cfg, $body);
            set_time_limit(900);
            slackai_out(['ok' => true, 'state' => 'wait']);

        case 'worker/port_llm_poll':
            slackai_out(['ok' => true] + slackai_port_llm_poll($pdo, $now, $body));

        case 'worker/preview':
            $rid = $ticketId($body['id'] ?? '');
            $input = slackai_triage_input($pdo, $rid, $comments);
            if (!$input) throw new SlackAiError('없는 티켓입니다', 404);
            slackai_out(['input' => $input]);
    }
    throw new SlackAiError('없는 API 입니다', 404);
} catch (SlackAiError $e) {
    slackai_out(['detail' => $e->getMessage()], $e->status());
} catch (InvalidArgumentException $e) {
    slackai_out(['detail' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('slackai api: ' . $e->getMessage());
    slackai_out(['detail' => '서버 오류'], 500);
}
