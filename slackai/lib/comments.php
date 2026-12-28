<?php
/**
 * 티켓 댓글 스레드를 읽는다(AI 입력용 평문, 목록 화면의 댓글 보기). 슬랙에서는 읽기만 한다.
 * 과거 문의가 어떻게 처리됐는지는 대부분 댓글에 있다.
 */
require_once __DIR__ . '/../../slack/slack_lib.php';
require_once __DIR__ . '/files.php';

/**
 * 댓글을 하나씩: [['at' => 'Y-m-d H:i', 'who' => 이름, 'text' => 내용, 'files' => 붙은 파일(slackai_file_view)], …] (오래된 것부터)
 * @param array  $boards   slack/boards.php 의 반환값 (list_id => ['comment_channel' => …])
 * @param array  $row      requests 행 (id, list_id, created 필요)
 * @return array 댓글이 없거나 읽지 못하면 빈 배열
 */
function slackai_comments_list(string $token, array $boards, array $row, int $maxMessages = 40): array {
    $rid = (string)($row['id'] ?? '');
    $ch = (string)($boards[$row['list_id'] ?? '']['comment_channel'] ?? '');
    $created = (int)($row['created'] ?? 0);
    if ($token === '' || $rid === '' || $ch === '' || !$created) return [];

    $anchor = slackFindRecordThread($token, $ch, $created, $rid);
    if (!$anchor) return [];

    $msgs = []; $uids = []; $cursor = null; $guard = 0;
    do {
        $p = ['channel' => $ch, 'ts' => $anchor, 'limit' => 200];
        if ($cursor) $p['cursor'] = $cursor;
        $r = slackGet('conversations.replies', $token, $p);
        if (empty($r['ok'])) break;
        foreach (($r['messages'] ?? []) as $m) {
            if (($m['ts'] ?? '') === $anchor) continue;
            if (($m['subtype'] ?? '') === 'list_record_comment') continue;
            if (($m['user'] ?? '') === 'USLACKBOT') continue;
            if (trim($m['text'] ?? '') === '' && empty($m['files'])) continue;
            $msgs[] = $m;
            if (!empty($m['user'])) $uids[] = $m['user'];
            if (preg_match_all('/<@([UW][A-Z0-9]+)>/', $m['text'] ?? '', $mm)) $uids = array_merge($uids, $mm[1]);
        }
        $cursor = $r['response_metadata']['next_cursor'] ?? null;
    } while ($cursor && ++$guard < 5 && count($msgs) < $maxMessages);
    if (!$msgs) return [];

    $names = slackResolveUsers($token, array_values(array_unique($uids)));
    $out = [];
    foreach (array_slice($msgs, 0, $maxMessages) as $m) {
        $uid = $m['user'] ?? null;
        $who = $uid && isset($names[$uid]) ? $names[$uid] : ($uid ?: 'Slack');
        $text = (string)($m['text'] ?? '');
        $text = preg_replace_callback('/<@([UW][A-Z0-9]+)>/', fn($mm) => '@' . ($names[$mm[1]] ?? $mm[1]), $text);
        $text = preg_replace('/<(https?:\/\/[^|>]+)\|([^>]+)>/', '$2 ($1)', $text);
        $text = preg_replace('/<(https?:\/\/[^>]+)>/', '$1', $text);
        $files = array_map('slackai_file_view', array_values(array_filter((array)($m['files'] ?? []), 'is_array')));
        $out[] = ['at' => date('Y-m-d H:i', (int)floor((float)($m['ts'] ?? 0))), 'who' => (string)$who, 'text' => trim($text), 'files' => $files];
    }
    return $out;
}

/**
 * 댓글에서 @멘션할 수 있는 사람들. 업무 화면의 멘션 후보와 같은 기준이다: 티켓의 요청자·담당자로 나온 적이 있는 슬랙 사용자.
 * 슬랙에 묻지 않고 requests 표만 읽는다. 티켓에 자주 나온 사람이 앞에 온다.
 * @return array<int, array{id:string, name:string}> id 는 슬랙 사용자 아이디(U…)
 */
function slackai_people(PDO $pdo, int $max = 500): array {
    try {
        $rows = array_merge(
            $pdo->query("SELECT req_id AS ids, req AS names, COUNT(*) AS n FROM requests WHERE req_id IS NOT NULL AND req_id <> '' GROUP BY req_id, req")->fetchAll(PDO::FETCH_ASSOC),
            $pdo->query("SELECT asg_id AS ids, asg AS names, COUNT(*) AS n FROM requests WHERE asg_id IS NOT NULL AND asg_id <> '' GROUP BY asg_id, asg")->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        return [];   // 사용자 아이디 칸이 없는 DB
    }
    $seen = [];
    foreach ($rows as $r) {
        // 담당자는 여럿일 수 있다: 아이디는 쉼표로, 이름은 ", " 로 이어져 있고 순서가 같다
        $names = preg_split('/,\s*/', (string)$r['names']);
        foreach (explode(',', (string)$r['ids']) as $i => $id) {
            $id = trim($id);
            $name = trim((string)($names[$i] ?? ''));
            // 이름을 못 찾아 아이디가 그대로 적힌 사람은 뺀다
            if (!preg_match('/^[UW][A-Z0-9]{2,}$/', $id) || $name === '' || $name === '—' || $name === $id) continue;
            $seen[$id] = ['id' => $id, 'name' => $name, 'n' => ($seen[$id]['n'] ?? 0) + (int)$r['n']];
        }
    }
    usort($seen, fn($a, $b) => ($b['n'] <=> $a['n']) ?: strcmp($a['name'], $b['name']));
    return array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name']], array_slice($seen, 0, $max));
}

/** 댓글 한 건을 "[시각] 이름: 내용 [파일: 이름]" 한 줄로. 파일은 이름만 적는다(주소는 AI 입력에 넣지 않는다) */
function slackai_comment_line(array $c): string {
    $files = implode('', array_map(fn($f) => ' [파일: ' . ($f['name'] ?? 'file') . ']', (array)($c['files'] ?? [])));
    return "[{$c['at']}] {$c['who']}: " . trim((string)$c['text'] . $files);
}

/** 같은 댓글을 평문으로(AI 입력용). 없으면 빈 문자열 */
function slackai_comments_plain(string $token, array $boards, array $row, int $maxMessages = 40) {
    return implode("\n", array_map('slackai_comment_line', slackai_comments_list($token, $boards, $row, $maxMessages)));
}
