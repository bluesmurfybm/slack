<?php

/**
 * 지표마다 실제로 반영되는 비중(%). 합은 100 이다(켜진 지표가 없으면 빈 배열).
 *
 *  - 영역 안에서 꺼진 지표의 몫은 같은 영역의 켜진 지표가 비중대로 나눠 갖는다.
 *  - 영역이 통째로 꺼지면 그 몫은 AX 를 뺀 나머지 영역이 나눠 갖는다. AX 가 저절로 커지면 안 되기 때문이다.
 *
 * @param array<array{code:string, area:string, enabled:bool, weight:int}> $indicators
 * @return array<string, float>
 */
function bpulse_effective_weights(array $indicators): array {
    $area = $on = [];
    foreach ($indicators as $i) {
        $area[$i['area']] = ($area[$i['area']] ?? 0) + $i['weight'];
        if ($i['enabled'] && $i['weight'] > 0) $on[$i['area']] = ($on[$i['area']] ?? 0) + $i['weight'];
    }
    if (!$on) return [];

    $total = array_sum($area);
    $live = array_intersect_key($area, $on);
    $grow = array_diff_key($live, ['AX' => 1]) ?: $live;   // AX 만 켜져 있으면 AX 가 전부 받는다
    $spare = $total - array_sum($live);
    foreach ($grow as $k => $w) $live[$k] += $spare * $w / array_sum($grow);

    $out = [];
    foreach ($indicators as $i) {
        if ($i['enabled'] && $i['weight'] > 0) {
            $out[$i['code']] = $live[$i['area']] * $i['weight'] / $on[$i['area']] / $total * 100;
        }
    }
    return $out;
}
