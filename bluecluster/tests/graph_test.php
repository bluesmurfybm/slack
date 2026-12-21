<?php

namespace Bluecluster\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../lib/graph.php';

final class graph_test extends TestCase
{
    /** bcl_graph_layers: a, b←a, c←b 는 층 셋 */
    public function test_bcl_graph_layers_사슬()
    {
        $pieces = [
            ['piece_id' => 'a', 'after' => []],
            ['piece_id' => 'b', 'after' => ['a']],
            ['piece_id' => 'c', 'after' => ['b']],
        ];

        $this->assertSame([['a'], ['b'], ['c']], bcl_graph_layers($pieces));
    }

    /** bcl_graph_layers: 관계 없는 태스크는 0층에 목록 순서로 */
    public function test_bcl_graph_layers_무관한_태스크()
    {
        $pieces = [
            ['piece_id' => 'a', 'after' => []],
            ['piece_id' => 'b', 'after' => ['a']],
            ['piece_id' => 'n', 'after' => []],
        ];

        $this->assertSame([['a', 'n'], ['b']], bcl_graph_layers($pieces));
    }

    /** bcl_graph_layers: 앞 태스크가 여럿이면 가장 깊은 층 다음 */
    public function test_bcl_graph_layers_가장_깊은_앞_태스크()
    {
        $pieces = [
            ['piece_id' => 'a', 'after' => []],
            ['piece_id' => 'b', 'after' => ['a']],
            ['piece_id' => 'c', 'after' => ['a', 'b']],
        ];

        $this->assertSame([['a'], ['b'], ['c']], bcl_graph_layers($pieces));
    }

    /** bcl_graph_layers: after 키가 없는 태스크는 0층 */
    public function test_bcl_graph_layers_after_없음()
    {
        $pieces = [['piece_id' => 'a'], ['piece_id' => 'b']];

        $this->assertSame([['a', 'b']], bcl_graph_layers($pieces));
    }

    /** bcl_graph_edges: 목록에 없는 이름은 버림 */
    public function test_bcl_graph_edges_없는_이름()
    {
        $pieces = [['piece_id' => 'b', 'after' => ['x']]];

        $this->assertSame([], bcl_graph_edges($pieces));
    }

    /** bcl_graph_edges: 자기 자신은 버림 */
    public function test_bcl_graph_edges_자기_자신()
    {
        $pieces = [['piece_id' => 'a', 'after' => ['a']]];

        $this->assertSame([], bcl_graph_edges($pieces));
    }

    /** bcl_graph_edges: 순환은 고리를 닫는 관계만 버리고 bcl_graph_layers 는 두 층 */
    public function test_bcl_graph_edges_순환()
    {
        $pieces = [
            ['piece_id' => 'a', 'after' => ['b']],
            ['piece_id' => 'b', 'after' => ['a']],
        ];

        $this->assertSame([['from' => 'b', 'to' => 'a']], bcl_graph_edges($pieces));
        $this->assertSame([['b'], ['a']], bcl_graph_layers($pieces));
    }

    /** bcl_graph_state: 태스크·작업 상태와 앞 태스크에 따른 화면 상태 */
    #[DataProvider('stateCases')]
    public function test_bcl_graph_state_값마다($pieces, $target, $jobState, $expected)
    {
        $this->assertSame($expected, bcl_graph_state($pieces[$target], $pieces, $jobState));
    }

    public static function stateCases()
    {
        $open = 'open';

        return [
            'done ok true' => [[['piece_id' => 'a', 'after' => [], 'state' => 'done', 'ok' => true]], 0, $open, 'succeeded'],
            'done ok null' => [[['piece_id' => 'a', 'after' => [], 'state' => 'done', 'ok' => null]], 0, $open, 'succeeded'],
            'done ok false' => [[['piece_id' => 'a', 'after' => [], 'state' => 'done', 'ok' => false]], 0, $open, 'failed'],
            'running' => [[['piece_id' => 'a', 'after' => [], 'state' => 'running', 'ok' => null]], 0, $open, 'running'],
            'pending after 없음' => [[['piece_id' => 'a', 'after' => [], 'state' => 'pending', 'ok' => null]], 0, $open, 'waiting'],
            'pending after running' => [[
                ['piece_id' => 'a', 'after' => [], 'state' => 'running', 'ok' => null],
                ['piece_id' => 'b', 'after' => ['a'], 'state' => 'pending', 'ok' => null],
            ], 1, $open, 'blocked'],
            'pending after failed' => [[
                ['piece_id' => 'a', 'after' => [], 'state' => 'done', 'ok' => false],
                ['piece_id' => 'b', 'after' => ['a'], 'state' => 'pending', 'ok' => null],
            ], 1, $open, 'skipped'],
            'pending 앞의 앞이 failed' => [[
                ['piece_id' => 'a', 'after' => [], 'state' => 'done', 'ok' => false],
                ['piece_id' => 'b', 'after' => ['a'], 'state' => 'pending', 'ok' => null],
                ['piece_id' => 'c', 'after' => ['b'], 'state' => 'pending', 'ok' => null],
            ], 2, $open, 'skipped'],
            'pending 작업 failed' => [[['piece_id' => 'a', 'after' => [], 'state' => 'pending', 'ok' => null]], 0, 'failed', 'skipped'],
        ];
    }

    /** bcl_graph_layout: 사슬은 위에서 아래, 같은 x, 선은 아래 변 가운데에서 위 변 가운데 */
    public function test_bcl_graph_layout_사슬_좌표()
    {
        $pieces = [
            ['piece_id' => 'a', 'after' => []],
            ['piece_id' => 'b', 'after' => ['a']],
        ];

        $layout = bcl_graph_layout($pieces);

        [$a, $b] = $layout['nodes'];
        $this->assertLessThan($b['y'], $a['y']);
        $this->assertSame($a['x'], $b['x']);
        $line = array_values(array_filter($layout['edges'], fn($edge) => $edge['from'] === 'a' && $edge['to'] === 'b'))[0];
        $this->assertSame($a['x'] + intdiv($a['w'], 2), $line['x1']);
        $this->assertSame($a['y'] + $a['h'], $line['y1']);
        $this->assertSame($b['x'] + intdiv($b['w'], 2), $line['x2']);
        $this->assertSame($b['y'], $line['y2']);
    }

    /** bcl_graph_layout: 층은 가로 가운데 정렬, width 는 두 상자 폭 */
    public function test_bcl_graph_layout_층_가운데_정렬()
    {
        $pieces = [
            ['piece_id' => 'a', 'after' => []],
            ['piece_id' => 'b', 'after' => ['a']],
            ['piece_id' => 'c', 'after' => ['a']],
        ];

        $layout = bcl_graph_layout($pieces);

        [$a, $b, $c] = $layout['nodes'];
        $this->assertSame(2 * $a['x'] + $a['w'], $b['x'] + $c['x'] + $b['w']);
        $this->assertSame(2 * 220 + 40 + 2 * 24, $layout['width']);
    }

    /** bcl_graph_layout: 시작에서 0층 태스크로, 나가는 선 없는 태스크에서 끝으로 */
    public function test_bcl_graph_layout_시작_끝_선()
    {
        $pieces = [
            ['piece_id' => 'a', 'after' => []],
            ['piece_id' => 'b', 'after' => ['a']],
        ];

        $edges = bcl_graph_layout($pieces)['edges'];

        $fromStart = array_values(array_filter($edges, fn($edge) => $edge['from'] === ''));
        $toEnd = array_values(array_filter($edges, fn($edge) => $edge['to'] === ''));
        $this->assertCount(1, $fromStart);
        $this->assertSame('a', $fromStart[0]['to']);
        $this->assertCount(1, $toEnd);
        $this->assertSame('b', $toEnd[0]['from']);
    }
}
