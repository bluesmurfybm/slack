<?php
/**
 * 유사 문의 점수 계산 (순수 함수 — 인증·DB 접속 없음).
 * slack/similar/similar_api.php 와 같은 계산이다: 제목+내용 토큰 IDF² 가중 코사인, 제목 0.6 + 전체(제목+본문 400자) 0.4.
 * 보관된 항목도 대상이다.
 */

/** 토큰 집합: 소문자, 문자·숫자가 아닌 것은 버림, 2글자 이상 */
function slackai_sim_toks($text) {
    $t = mb_strtolower((string)$text, 'UTF-8');
    $t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);
    $o = [];
    foreach (preg_split('/\s+/u', trim((string)$t)) as $w) {
        if ($w !== '' && mb_strlen($w, 'UTF-8') >= 2) $o[$w] = 1;
    }
    return $o;
}

/**
 * @param array $rows requests 행 [{id,list_id,board,archived,title,body,status,req,asg,created,done,cmt_count}]
 * @return array ['N'=>int, 'df'=>[tok=>n], 'docs'=>[...]]
 */
function slackai_sim_index(array $rows) {
    $df = []; $docs = [];
    foreach ($rows as $r) {
        $tt  = slackai_sim_toks($r['title'] ?? '');
        $all = $tt + slackai_sim_toks(mb_substr((string)($r['body'] ?? ''), 0, 400, 'UTF-8'));
        foreach ($all as $k => $_) $df[$k] = ($df[$k] ?? 0) + 1;
        $docs[] = [
            'id' => $r['id'], 'list_id' => $r['list_id'] ?? '', 'board' => $r['board'] ?? '',
            'archived' => (int)($r['archived'] ?? 0),
            'title' => $r['title'] ?? '', 'status' => $r['status'] ?? '', 'req' => $r['req'] ?? '', 'asg' => $r['asg'] ?? '',
            'done' => $r['done'] ?? null, 'created' => (int)($r['created'] ?? 0),
            'cmt_count' => (int)($r['cmt_count'] ?? 0),
            'body' => mb_substr((string)($r['body'] ?? ''), 0, 1500, 'UTF-8'),
            'tt' => $tt, 'all' => $all,
        ];
    }
    return ['N' => count($rows), 'df' => $df, 'docs' => $docs];
}

function slackai_sim_load_index(PDO $pdo) {
    $rows = $pdo->query("SELECT id, list_id, board, archived, title, body, status, req, asg, created, `done`, cmt_count FROM requests")->fetchAll();
    return slackai_sim_index($rows);
}

/**
 * 색인에 있는 항목 $id 와 비슷한 것을 점수순으로. 자기 자신은 뺀다.
 * @return array [...docs(tt/all 제외) + score]
 */
function slackai_sim_query(array $index, $id, $min = 0.15, $limit = 20) {
    $df = $index['df']; $N = $index['N'];
    $w = fn($t) => log(1 + $N / max(1, ($df[$t] ?? 1)));
    $wcos = function ($qv, $d) use ($w) {
        if (!$qv || !$d) return 0.0;
        $dot = 0; $nq = 0; $nd = 0;
        foreach ($qv as $t => $_) { $x = $w($t); $x *= $x; $nq += $x; if (isset($d[$t])) $dot += $x; }
        foreach ($d as $t => $_) { $x = $w($t); $nd += $x * $x; }
        return ($nq && $nd) ? $dot / sqrt($nq * $nd) : 0.0;
    };

    $self = null;
    foreach ($index['docs'] as $d) {
        if ($d['id'] === $id) { $self = $d; break; }
    }
    if (!$self) return [];

    $res = [];
    foreach ($index['docs'] as $d) {
        if ($d['id'] === $id) continue;
        $s = 0.6 * $wcos($self['tt'], $d['tt']) + 0.4 * $wcos($self['all'], $d['all']);
        if ($s >= $min) {
            unset($d['tt'], $d['all']);
            $d['score'] = round($s, 3);
            $res[] = $d;
        }
    }
    usort($res, fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice($res, 0, max(1, (int)$limit));
}
