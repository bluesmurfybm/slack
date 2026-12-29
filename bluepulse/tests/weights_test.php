<?php

namespace Bluepulse\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

final class weights_test extends TestCase
{
    /** 기본 지표에서 $off 를 끈 영역별 실제 비중 */
    private function areas(array $off): array
    {
        $inds = [];
        foreach (BPULSE_INDICATORS as $code => $d) {
            $inds[] = ['code' => $code, 'area' => $d['area'], 'weight' => $d['weight'], 'enabled' => !in_array($code, $off, true)];
        }
        $out = [];
        foreach (bpulse_effective_weights($inds) as $code => $w) {
            $area = BPULSE_INDICATORS[$code]['area'];
            $out[$area] = ($out[$area] ?? 0) + $w;
        }
        return array_map(static fn ($w) => round($w, 1), $out);
    }

    public function test_all_on(): void
    {
        $this->assertSame(['W' => 40.0, 'AX' => 25.0, 'R' => 15.0, 'K' => 10.0, 'G' => 5.0, 'I' => 5.0], $this->areas([]));
    }

    public function test_share_stays_inside_the_area(): void
    {
        $this->assertSame($this->areas([]), $this->areas(['W2', 'W3', 'AX1']));
    }

    public function test_ax_does_not_grow_when_an_area_is_off(): void
    {
        $this->assertSame(['W' => 42.9, 'AX' => 25.0, 'R' => 16.1, 'K' => 10.7, 'G' => 5.4], $this->areas(['I1', 'I2']));
        $this->assertSame(['W' => 75.0, 'AX' => 25.0], $this->areas(['I1', 'I2', 'K1', 'G1', 'R1']));
    }

    public function test_edges(): void
    {
        $codes = array_keys(BPULSE_INDICATORS);
        $this->assertSame([], $this->areas($codes));
        $this->assertSame(['AX' => 100.0], $this->areas(array_diff($codes, ['AX2'])));
    }
}
