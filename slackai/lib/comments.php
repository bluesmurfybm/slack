<?php
/**
 * 티켓 댓글 스레드를 읽는다(AI 입력용 평문, 목록 화면의 댓글 보기). 슬랙에서는 읽기만 한다.
 * 과거 문의가 어떻게 처리됐는지는 대부분 댓글에 있다.
 */
require_once __DIR__ . '/../../slack/slack_lib.php';

/**
 * 댓글을 하나씩: [['at' => 'Y-m-d H:i', 'who' => 이름, 'text' => 내용], …] (오래된 것부터)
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
        foreach (($m['files'] ?? []) as $f) $text .= ' [파일: ' . ($f['name'] ?? 'file') . ']';
        $out[] = ['at' => date('Y-m-d H:i', (int)floor((float)($m['ts'] ?? 0))), 'who' => (string)$who, 'text' => trim($text)];
    }
    return $out;
}

/** 같은 댓글을 "[시각] 이름: 내용" 평문으로(AI 입력용). 없으면 빈 문자열 */
function slackai_comments_plain(string $token, array $boards, array $row, int $maxMessages = 40) {
    return implode("\n", array_map(fn($c) => "[{$c['at']}] {$c['who']}: {$c['text']}", slackai_comments_list($token, $boards, $row, $maxMessages)));
}
