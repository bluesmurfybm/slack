<?php
/**
 * 작업 상세의 태스크 그래프 계산. DB 와 파일을 쓰지 않는 순수 함수다.
 */

/** 태스크 상자 폭·높이 */
const BCL_GRAPH_BOX_W = 220;
const BCL_GRAPH_BOX_H = 60;
/** 상자 사이 가로·세로 간격 */
const BCL_GRAPH_GAP_X = 40;
const BCL_GRAPH_GAP_Y = 56;
/** 그림 둘레 여백 */
const BCL_GRAPH_PAD = 24;
/** "시작"·"끝" 표시 높이 */
const BCL_GRAPH_MARK_H = 28;

/**
 * 태스크 사이의 화살표를 구한다.
 * @param array[] $pieces piece_id 와 after(없을 수 있음)를 가진 태스크 목록
 * @return array{from: string, to: string}[] from 이 먼저 끝나야 to 를 한다
 */
function bcl_graph_edges($pieces)
{
    $names = array_column($pieces, 'piece_id');
    $next = [];
    $edges = [];
    foreach ($pieces as $piece) {
        $to = $piece['piece_id'];
        foreach ($piece['after'] ?? [] as $from) {
            if ($from === $to || !in_array($from, $names, true)) continue;
            if (in_array(['from' => $from, 'to' => $to], $edges, true)) continue;
            // to 에서 from 으로 이미 이어져 있으면 이 관계가 고리를 닫는다
            if (bcl_graph_reaches($next, $to, $from)) continue;
            $edges[] = ['from' => $from, 'to' => $to];
            $next[$from][] = $to;
        }
    }

    return $edges;
}

/**
 * 화살표를 따라 한 태스크에서 다른 태스크에 닿는지.
 * @param array<string, string[]> $next 태스크 => 바로 뒤 태스크들
 * @param string $start
 * @param string $goal
 * @return bool
 */
function bcl_graph_reaches($next, $start, $goal)
{
    $seen = [$start => true];
    $stack = [$start];
    while ($stack) {
        $name = array_pop($stack);
        if ($name === $goal) return true;
        foreach ($next[$name] ?? [] as $following) {
            if (isset($seen[$following])) continue;
            $seen[$following] = true;
            $stack[] = $following;
        }
    }

    return false;
}

/**
 * 태스크 이름 => 바로 앞 태스크 이름들.
 * @param array[] $pieces
 * @return array<string, string[]>
 */
function bcl_graph_before($pieces)
{
    $before = [];
    foreach (bcl_graph_edges($pieces) as $edge) {
        $before[$edge['to']][] = $edge['from'];
    }

    return $before;
}

/**
 * 태스크를 놓을 층을 구한다.
 * @param array[] $pieces
 * @return string[][] 층마다 태스크 이름(태스크 목록 순서)
 */
function bcl_graph_layers($pieces)
{
    $before = bcl_graph_before($pieces);
    $depth = [];
    // 고리를 버린 뒤라 앞 태스크를 거슬러 가면 반드시 끝난다
    $depth_of = function ($name) use (&$depth_of, &$depth, $before) {
        if (!isset($depth[$name])) {
            $depth[$name] = 0;
            foreach ($before[$name] ?? [] as $from) {
                $depth[$name] = max($depth[$name], 1 + $depth_of($from));
            }
        }

        return $depth[$name];
    };

    $layers = [];
    foreach ($pieces as $piece) {
        $layers[$depth_of($piece['piece_id'])][] = $piece['piece_id'];
    }
    ksort($layers);

    return array_values($layers);
}

/**
 * 태스크 하나의 화면 상태.
 * @param array $piece piece_id, after, state, ok
 * @param array[] $pieces 같은 작업의 태스크 목록
 * @param string $job_state 작업 상태(open|done|failed)
 * @return string succeeded|failed|running|waiting|blocked|skipped
 */
function bcl_graph_state($piece, $pieces, $job_state)
{
    $own = bcl_graph_own_state($piece);
    if ($own !== 'pending') return $own;

    $before = bcl_graph_before($pieces);
    $by_name = array_column($pieces, null, 'piece_id');
    $name = $piece['piece_id'];

    $seen = [];
    $stack = $before[$name] ?? [];
    $failed_before = false;
    while ($stack) {
        $ancestor = array_pop($stack);
        if (isset($seen[$ancestor])) continue;
        $seen[$ancestor] = true;
        if (bcl_graph_own_state($by_name[$ancestor]) === 'failed') $failed_before = true;
        foreach ($before[$ancestor] ?? [] as $from) $stack[] = $from;
    }
    if ($job_state !== 'open' || $failed_before) return 'skipped';

    foreach ($before[$name] ?? [] as $from) {
        if (bcl_graph_own_state($by_name[$from]) !== 'succeeded') return 'blocked';
    }

    return 'waiting';
}

/**
 * 태스크 자신의 상태만으로 정한 화면 상태. 아직 시작 전이면 pending.
 * @param array $piece state, ok
 * @return string succeeded|failed|running|pending
 */
function bcl_graph_own_state($piece)
{
    if ($piece['state'] === 'done') return ($piece['ok'] ?? null) === false ? 'failed' : 'succeeded';

    return $piece['state'] === 'running' ? 'running' : 'pending';
}

/**
 * 그래프 좌표를 구한다.
 * @param array[] $pieces
 * @return array{width: int, height: int, start: array{x: int, y: int}, end: array{x: int, y: int}, nodes: array{id: string, x: int, y: int, w: int, h: int}[], edges: array{from: string, to: string, x1: int, y1: int, x2: int, y2: int}[]}
 */
function bcl_graph_layout($pieces)
{
    $layers = bcl_graph_layers($pieces);
    $widest = $layers ? max(array_map('count', $layers)) : 1;
    $width = $widest * BCL_GRAPH_BOX_W + ($widest - 1) * BCL_GRAPH_GAP_X + 2 * BCL_GRAPH_PAD;
    $center = intdiv($width, 2);

    $top = BCL_GRAPH_PAD + BCL_GRAPH_MARK_H + BCL_GRAPH_GAP_Y;
    $nodes = [];
    $placed = [];
    foreach ($layers as $row => $names) {
        $row_width = count($names) * BCL_GRAPH_BOX_W + (count($names) - 1) * BCL_GRAPH_GAP_X;
        $x = intdiv($width - $row_width, 2);
        $y = $top + $row * (BCL_GRAPH_BOX_H + BCL_GRAPH_GAP_Y);
        foreach ($names as $name) {
            $placed[$name] = ['id' => $name, 'x' => $x, 'y' => $y, 'w' => BCL_GRAPH_BOX_W, 'h' => BCL_GRAPH_BOX_H];
            $x += BCL_GRAPH_BOX_W + BCL_GRAPH_GAP_X;
        }
    }
    // 노드는 태스크 목록 순서로 준다
    foreach ($pieces as $piece) {
        $nodes[] = $placed[$piece['piece_id']];
    }

    $end_y = $top + count($layers) * (BCL_GRAPH_BOX_H + BCL_GRAPH_GAP_Y) - ($layers ? 0 : BCL_GRAPH_BOX_H + BCL_GRAPH_GAP_Y);
    $start = ['x' => $center, 'y' => BCL_GRAPH_PAD];
    $end = ['x' => $center, 'y' => $end_y];

    $graph_edges = bcl_graph_edges($pieces);
    $has_next = array_flip(array_column($graph_edges, 'from'));
    $has_before = array_flip(array_column($graph_edges, 'to'));
    $mid = fn($node) => $node['x'] + intdiv($node['w'], 2);

    $edges = [];
    foreach ($pieces as $piece) {
        $name = $piece['piece_id'];
        if (!isset($has_before[$name])) {
            $edges[] = ['from' => '', 'to' => $name, 'x1' => $start['x'], 'y1' => $start['y'] + BCL_GRAPH_MARK_H, 'x2' => $mid($placed[$name]), 'y2' => $placed[$name]['y']];
        }
    }
    foreach ($graph_edges as $edge) {
        $from = $placed[$edge['from']];
        $to = $placed[$edge['to']];
        $edges[] = $edge + ['x1' => $mid($from), 'y1' => $from['y'] + $from['h'], 'x2' => $mid($to), 'y2' => $to['y']];
    }
    foreach ($pieces as $piece) {
        $name = $piece['piece_id'];
        if (!isset($has_next[$name])) {
            $edges[] = ['from' => $name, 'to' => '', 'x1' => $mid($placed[$name]), 'y1' => $placed[$name]['y'] + $placed[$name]['h'], 'x2' => $end['x'], 'y2' => $end['y']];
        }
    }

    return [
        'width' => $width,
        'height' => $end_y + BCL_GRAPH_MARK_H + BCL_GRAPH_PAD,
        'start' => $start,
        'end' => $end,
        'nodes' => $nodes,
        'edges' => $edges,
    ];
}
