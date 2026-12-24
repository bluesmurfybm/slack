<?php
/**
 * 답변을 슬랙 채널 한 곳에 올린다(시험 채널용). 실제 티켓 댓글에는 쓰지 않는다.
 *  - 티켓을 새 글(제목과 티켓 주소만)로 올리고, 답변은 그 글의 스레드 댓글로 단다. 전에 올린 티켓이면 그 스레드에 댓글만 단다.
 *  - 봇이 스스로 다는 것은 "바로 답변할 수 있다"(can_answer)고 판단한 문의뿐이다. 그 밖은 업무 화면에서
 *    개발자가 답변 초안을 고쳐 [등록] 을 눌렀을 때 올라간다.
 * slackai_post_channel · slackai_post_token 이 둘 다 있어야 올린다.
 *  - 실제 채널 전환: slackai_post_boards 에 넣은 리스트의 티켓은 시험 채널이 아니라 그 티켓의 댓글 스레드에 단다.
 *    기본은 비어 있어 모든 답변이 시험 채널로 간다. 목록에 없는 리스트의 실제 스레드에는 어떤 경우에도 쓰지 않는다.
 * 올리지 못해도 분석 결과는 이미 저장돼 있으므로 예외를 던지지 않고 이유만 돌려준다.
 */
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/school.php';

const SLACKAI_REPLY_MAX       = 3000;   // 답변 글자 수
const SLACKAI_AI_FOOTER       = '_AI 가 작성한 답변입니다. 담당자가 확인하기 전의 내용입니다._';

/** 슬랙 mrkdwn 에서 뜻이 있는 글자를 그대로 보이게 한다 */
function slackai_mrkdwn_escape($s) {
    return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string)$s);
}

/** 마크다운으로 쓴 글을 슬랙 mrkdwn 으로: 굵게·제목·글머리표만 바꾼다 */
function slackai_mrkdwn_from_md($md) {
    $out = [];
    foreach (preg_split('/\R/u', slackai_mrkdwn_escape($md)) as $ln) {
        $ln = rtrim($ln);
        if (preg_match('/^\s*#{1,6}\s+(.*)$/u', $ln, $m)) {
            $ln = '*' . trim(str_replace('*', '', $m[1])) . '*';
        } else {
            $ln = preg_replace('/\*\*(.+?)\*\*/u', '*$1*', $ln);
            $ln = preg_replace('/^(\s*)[-*]\s+/u', '$1• ', $ln);
        }
        $out[] = $ln;
    }
    return trim(implode("\n", $out));
}

/**
 * 슬랙 리스트에서 그 티켓을 여는 주소. 기준 주소(config 의 list_url)에서 리스트 ID 만 바꿔 쓴다.
 * @return string 기준 주소가 없으면 ''
 */
function slackai_ticket_url(string $listUrl, string $listId, string $rid) {
    if ($listUrl === '') return '';
    $base = $listId !== '' ? preg_replace('~/F[0-9A-Z]+/?$~', '/' . $listId, $listUrl) : $listUrl;
    return rtrim($base, '/') . '?record_id=' . rawurlencode($rid);
}

/**
 * 채널에 새 글로 올릴 티켓: 제목과 그 티켓의 주소만. 본문은 싣지 않는다(주소로 열어 본다).
 * @param array $req requests 행 (id, title, list_id)
 */
function slackai_notify_ticket_text(array $req, string $listUrl) {
    $rid = (string)$req['id'];
    $title = trim((string)($req['title'] ?? '')) ?: $rid;
    $lines = [':ticket: *' . slackai_mrkdwn_escape(str_replace(["\n", "\r"], [' ', ''], slackai_cut($title, 150))) . '*'];
    $url = slackai_ticket_url($listUrl, (string)($req['list_id'] ?? ''), $rid);
    if ($url !== '') $lines[] = $url;
    return implode("\n", $lines);
}

/** 이 티켓을 그 채널에 올린 적이 있으면 그 글의 ts(스레드). 없으면 ''. */
function slackai_notify_thread(PDO $pdo, string $rid, string $channel) {
    $st = $pdo->prepare("SELECT detail FROM slackai_events WHERE request_id = ? AND type = 'notify.posted' ORDER BY id DESC LIMIT 20");
    $st->execute([$rid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $detail) {
        $d = json_decode((string)$detail, true) ?: [];
        if (($d['channel'] ?? '') === $channel && !empty($d['thread_ts'])) return (string)$d['thread_ts'];
    }
    return '';
}

/**
 * 이 티켓의 답변이 갈 곳.
 * @param array $cfg slackai_cfg() + board_channels([list_id => 댓글 채널])
 * @return array{mode:string, channel:string} mode: ticket(실제 티켓 스레드) | channel(시험 채널) | off
 */
function slackai_notify_target(array $cfg, array $req) {
    if ((string)($cfg['post_token'] ?? '') === '') return ['mode' => 'off', 'channel' => ''];
    $list = (string)($req['list_id'] ?? '');
    if ($list !== '' && in_array($list, (array)($cfg['post_boards'] ?? []), true)) {
        return ['mode' => 'ticket', 'channel' => (string)(($cfg['board_channels'] ?? [])[$list] ?? '')];
    }
    $channel = (string)($cfg['post_channel'] ?? '');
    return $channel !== '' ? ['mode' => 'channel', 'channel' => $channel] : ['mode' => 'off', 'channel' => ''];
}

/**
 * 글 하나를 그 티켓의 스레드에 단다.
 *  - 시험 채널: 티켓 글이 없으면(또는 지워졌으면) 먼저 새 글로 올리고 그 스레드에 단다.
 *  - 실제 티켓(허용 목록의 리스트): 그 티켓의 댓글 스레드를 찾아 단다. 스레드가 없으면 올리지 않는다.
 * @param array    $cfg     slackai_cfg() + board_channels
 * @param string   $text    올릴 글(마크다운). 슬랙 mrkdwn 으로 바꿔 올린다
 * @param string   $actor   누가 올렸나: 포털 이메일 | 'bot'
 * @param array    $meta    auto(봇이 스스로), edited(초안을 고쳤는가), job_id, playbook_id
 * @param callable $post    fn(string $method, string $token, array $fields): ?array — 슬랙 호출
 * @param callable|null $find fn(string $token, string $channel, int $created, string $rid): ?string — 실제 티켓의 댓글 스레드 찾기
 * @return array{posted:bool, reason?:string, mode?:string, channel?:string, thread_ts?:string, ts?:string}
 */
function slackai_notify_reply(PDO $pdo, int $now, array $cfg, string $rid, string $text, string $listUrl, string $actor, array $meta, callable $post, ?callable $find = null) {
    $token = (string)($cfg['post_token'] ?? '');
    $auto = !empty($meta['auto']);
    $jobId = isset($meta['job_id']) ? (int)$meta['job_id'] : null;

    $st = $pdo->prepare("SELECT id, title, body, list_id, board, req, created FROM requests WHERE id = ?");
    $st->execute([$rid]);
    $req = $st->fetch();
    $target = slackai_notify_target($cfg, $req ?: []);
    if ($target['mode'] === 'off') return ['posted' => false, 'reason' => 'off'];
    $body = slackai_mrkdwn_from_md(slackai_cut($text, SLACKAI_REPLY_MAX));
    if ($body === '') return ['posted' => false, 'reason' => 'empty'];
    if (!$req) return ['posted' => false, 'reason' => 'no_ticket'];
    if ($auto) $body .= "\n\n" . SLACKAI_AI_FOOTER;
    $channel = $target['channel'];

    $fail = function (string $error) use ($pdo, $now, $rid, $jobId) {
        slackai_event($pdo, $now, 'notify', 'notify.failed', $rid, $jobId, ['error' => slackai_cut($error, 300)]);
        return ['posted' => false, 'reason' => $error];
    };
    // 슬랙 호출 한 번. 실패하면 ['', 이유], 성공하면 [ts, '']
    $send = function (string $text, string $threadTs = '') use ($post, $token, $channel) {
        $fields = ['channel' => $channel, 'text' => $text, 'unfurl_links' => 'false', 'unfurl_media' => 'false'];
        if ($threadTs !== '') $fields['thread_ts'] = $threadTs;
        try {
            $res = $post('chat.postMessage', $token, $fields);
        } catch (Throwable $e) {
            return ['', 'exception: ' . $e->getMessage()];
        }
        if (!is_array($res)) return ['', 'no_response'];
        if (empty($res['ok'])) return ['', (string)($res['error'] ?? 'unknown')];
        return [(string)($res['ts'] ?? ''), ''];
    };

    $ts = ''; $error = '';
    if ($target['mode'] === 'ticket') {
        if ($channel === '') return $fail('no_board_channel');
        try {
            $thread = $find ? (string)$find($token, $channel, (int)$req['created'], $rid) : '';
        } catch (Throwable $e) {
            return $fail('exception: ' . $e->getMessage());
        }
        if ($thread === '') return $fail('no_thread');   // 댓글 스레드가 아직 없는 티켓
        [$ts, $error] = $send($body, $thread);
    } else {
        $thread = slackai_notify_thread($pdo, $rid, $channel);
        $fresh = false;   // 이번에 새 글을 올렸는가
        if ($thread !== '') {
            [$ts, $error] = $send($body, $thread);
            if ($error === 'thread_not_found') $thread = '';   // 전에 올린 글이 지워졌다 → 새로 올린다
        }
        if ($thread === '') {
            [$thread, $error] = $send(slackai_notify_ticket_text($req, $listUrl));
            if ($error === '' && $thread === '') $error = 'no_ts';
            if ($error === '') {
                $fresh = true;
                [$ts, $error] = $send($body, $thread);
            }
        }
        // 새 글이 올라갔으면 답변이 실패했어도 적어 둔다 — 다음에 그 스레드를 다시 쓴다
        if ($fresh) slackai_event($pdo, $now, 'notify', 'notify.posted', $rid, $jobId, ['channel' => $channel, 'thread_ts' => $thread]);
    }
    if ($error !== '') return $fail($error);

    $detail = ['mode' => $target['mode'], 'channel' => $channel, 'thread_ts' => $thread, 'ts' => $ts, 'auto' => (int)$auto];
    $detail['edited'] = (int)!empty($meta['edited']);
    if (!empty($meta['playbook_id'])) $detail['playbook_id'] = (int)$meta['playbook_id'];
    slackai_event($pdo, $now, $actor, 'reply.posted', $rid, $jobId, $detail);
    return ['posted' => true, 'mode' => $target['mode'], 'channel' => $channel, 'thread_ts' => $thread, 'ts' => $ts];
}

/**
 * 끝난 접수 분석 일감:
 *  - 바로 답변할 수 있는 문의(모델의 판단, 또는 자동 조건을 채운 처리 지침)면 봇이 답변을 단다.
 *  - 그 밖에는 아무것도 올리지 않는다(초안으로만 남는다).
 * @return array{posted:bool, reason?:string, thread_ts?:string, ts?:string}
 */
function slackai_notify_job(PDO $pdo, int $now, array $cfg, int $jobId, string $listUrl, callable $post, ?callable $find = null) {
    if ((string)($cfg['post_token'] ?? '') === '') return ['posted' => false, 'reason' => 'off'];

    $st = $pdo->prepare("SELECT kind, status, request_id, params FROM slackai_jobs WHERE id = ?");
    $st->execute([$jobId]);
    $job = $st->fetch();
    if (!$job || $job['kind'] !== 'triage' || $job['status'] !== 'done') return ['posted' => false, 'reason' => 'not_done'];

    $rid = (string)$job['request_id'];
    $st = $pdo->prepare("SELECT can_answer, reply_md, playbook_id, playbook_result, match_run_id, match_conf, match_route, match_reason, action_md FROM slackai_analysis WHERE request_id = ? AND job_id = ?");
    $st->execute([$rid, $jobId]);
    $a = $st->fetch();
    if (!$a) return ['posted' => false, 'reason' => 'no_analysis'];

    if ((int)$a['can_answer'] && trim((string)$a['reply_md']) !== '') {
        $r = slackai_notify_reply($pdo, $now, $cfg, $rid, (string)$a['reply_md'], $listUrl, 'bot',
                                  ['auto' => true, 'job_id' => $jobId, 'playbook_id' => $a['playbook_id']], $post, $find);
        // 실제 티켓 스레드에 답변을 달았으면 티켓을 확인요청(운영서버반영)으로 바꾼다(시험 채널에만 올린 것은 건드리지 않는다)
        if (!empty($r['posted']) && ($r['mode'] ?? '') === 'ticket') slackai_ticket_mark_quiet($pdo, $now, $cfg, $rid, 'done');
        // 자동화 지침이 단 답변은 처리 결과에 남긴다
        $auto = (int)$a['playbook_id'] ? slackai_playbook($pdo, (int)$a['playbook_id']) : null;
        if ($auto) {
            require_once __DIR__ . '/results.php';
            $resId = slackai_result_add($pdo, $now, $rid, $auto, 'reply', 'auto', !empty($r['posted']), '안내 답변 — ' . (!empty($r['posted']) ? '봇이 답변을 달았습니다' : '답변을 달지 못했습니다'),
                               !empty($r['posted']) ? '' : (string)($r['reason'] ?? ''), trim((string)$a['reply_md']), $jobId);
            slackai_result_auto_note($pdo, $now, $cfg, $rid, $resId, '안내 답변', $auto, $r, trim((string)$a['reply_md']), $listUrl, $jobId, $post);
        }
        return $r;
    }
    // 테스트로 둔 안내 답변 지침: 실제 티켓에는 달지 않고, 달았을 답변을 시험 채널에 알린다(답변 초안으로도 남아 있다)
    $pb = (int)$a['playbook_id'] ? slackai_playbook($pdo, (int)$a['playbook_id']) : null;
    if ($pb && $pb['enabled'] && !$pb['auto'] && $pb['kind'] === 'reply' && trim((string)$a['reply_md']) !== '') {
        require_once __DIR__ . '/results.php';
        // 문서대로 실행할 지침이면 그 실행(조회만 하는 테스트)이 끝난 뒤에 결과를 알린다 — 여기서 "실행하지 않았습니다" 를 따로 올리지 않는다
        if (slackai_docrun_wanted($pdo, $cfg, $rid)) return ['posted' => false, 'reason' => 'docrun'];
        $reply = trim((string)$a['reply_md']);
        // 실행 결과가 들어갈 자리({result})는 실행하지 않아 비어 있다. 모델이 지침 문서의 틀로 채운 예상 결과물(주소·경로)이 있으면 그것을 보여 준다
        $expect = trim((string)($a['playbook_result'] ?? ''));
        $pending = strpos($reply, '{result}') !== false;
        if ($pending) {
            $reply = str_replace('{result}', $expect !== '' ? "[예상 결과 — 실제로 만들지는 않았습니다]\n{$expect}" : '[실행 결과가 들어갈 자리 — 실행하지 않아 비어 있습니다]', $reply);
        }
        $title = '[테스트] 안내 답변 — 실제 티켓에는 답변을 달지 않았습니다';
        $id = slackai_result_add($pdo, $now, $rid, $pb, 'reply', 'test', true, $title,
                                 $pending ? '실행 결과가 들어가야 하는 답변입니다. 실제로 실행하지는 않았습니다' : '자동화였다면 이 답변을 달았을 것입니다', $reply, $jobId);
        $text = slackai_result_note($pdo, $cfg, $id, $title, ["처리 지침: {$pb['name']} (테스트)",
                                    $pending && $expect !== '' ? '예상 결과: ' . slackai_cut($expect, 150) : '달았을 답변: ' . slackai_cut($reply, 150)]);
        return slackai_notify_note($pdo, $now, $cfg, $rid, $text, $listUrl, $jobId, $post);
    }
    // 처리 기록과 같은 건으로 본 티켓(서버 조치 · 같은 코드 수정 · 문구 수정)은 시험 채널에 "자동화 후보" 로만 알린다. 실행하지 않는다
    require_once __DIR__ . '/match.php';
    if (in_array((string)$a['match_route'], SLACKAI_MATCH_NOTE_ROUTES, true)) {
        $text = slackai_match_note_text($pdo, $a);
        if ($text !== '') return slackai_notify_note($pdo, $now, $cfg, $rid, $text, $listUrl, $jobId, $post);
    }
    return ['posted' => false, 'reason' => 'draft'];
}

/**
 * 내부 알림 글을 시험 채널(slackai_post_channel)의 그 티켓 스레드에 단다. 답변이 아니므로 실제 티켓 스레드에는 어떤 설정에서도 쓰지 않는다.
 * 티켓 하나에 글 하나이고, 진행 상황은 모두 그 글의 스레드에 달린다.
 * @param bool $alert 사람이 이어서 할 일이 있는 글: 채널 전체를 부르고(@channel) 스레드 글을 채널에도 보이게 한다
 * @return array{posted:bool, reason?:string, thread_ts?:string, ts?:string}
 */
function slackai_notify_note(PDO $pdo, int $now, array $cfg, string $rid, string $text, string $listUrl, ?int $jobId, callable $post, bool $alert = false) {
    $token = (string)($cfg['post_token'] ?? '');
    $channel = (string)($cfg['post_channel'] ?? '');
    if ($token === '' || $channel === '') return ['posted' => false, 'reason' => 'off'];
    $st = $pdo->prepare("SELECT id, title, list_id FROM requests WHERE id = ?");
    $st->execute([$rid]);
    $req = $st->fetch();
    if (!$req) return ['posted' => false, 'reason' => 'no_ticket'];
    $send = function (string $t, string $threadTs = '') use ($post, $token, $channel, $alert) {
        $fields = ['channel' => $channel, 'text' => $t, 'unfurl_links' => 'false', 'unfurl_media' => 'false'];
        if ($threadTs !== '') $fields['thread_ts'] = $threadTs;
        if ($threadTs !== '' && $alert) $fields['reply_broadcast'] = 'true';
        try {
            $res = $post('chat.postMessage', $token, $fields);
        } catch (Throwable $e) {
            return ['', 'exception: ' . $e->getMessage()];
        }
        if (!is_array($res)) return ['', 'no_response'];
        if (empty($res['ok'])) return ['', (string)($res['error'] ?? 'unknown')];
        return [(string)($res['ts'] ?? ''), ''];
    };
    // 알리는 글에는 티켓에 달 답변 전문이 들어가므로 더 길게 둔다
    $body = slackai_mrkdwn_from_md(slackai_cut($text, $alert ? SLACKAI_REPLY_MAX * 2 : SLACKAI_REPLY_MAX));
    if ($alert) $body = "<!channel> " . $body;
    $thread = slackai_notify_thread($pdo, $rid, $channel);
    $ts = ''; $error = '';
    if ($thread !== '') {
        [$ts, $error] = $send($body, $thread);
        if ($error === 'thread_not_found') $thread = '';
    }
    if ($thread === '') {
        [$thread, $error] = $send(slackai_notify_ticket_text($req, $listUrl));
        if ($error === '' && $thread === '') $error = 'no_ts';
        if ($error === '') {
            slackai_event($pdo, $now, 'notify', 'notify.posted', $rid, $jobId, ['channel' => $channel, 'thread_ts' => $thread]);
            [$ts, $error] = $send($body, $thread);
        }
    }
    if ($error !== '') {
        slackai_event($pdo, $now, 'notify', 'notify.failed', $rid, $jobId, ['error' => slackai_cut($error, 300)]);
        return ['posted' => false, 'reason' => $error];
    }
    slackai_event($pdo, $now, 'bot', 'match.noted', $rid, $jobId, ['channel' => $channel, 'thread_ts' => $thread, 'ts' => $ts]);
    return ['posted' => true, 'mode' => 'note', 'channel' => $channel, 'thread_ts' => $thread, 'ts' => $ts];
}
