<?php

namespace SlackAi\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../lib/proposals.php';

/** 수정안은 개발자 PC 까지 가지 않고 고칠 수 있다고 판단된 티켓에만 보인다 */
final class fix_visible_test extends TestCase
{
    private const SCHOOL = ['status' => 'confirmed', 'repo' => 'http://git/univ.git'];
    private const CFG = ['fix_enabled' => true];
    private const OK = ['status' => 'proposed', 'diff_size' => 120, 'lint' => []];

    public static function cases(): array
    {
        return [
            '조건을 모두 채움' => [self::OK, self::SCHOOL, self::CFG, true],
            '수정안 없음' => [null, self::SCHOOL, self::CFG, false],
            '기능 꺼짐' => [self::OK, self::SCHOOL, ['fix_enabled' => false], false],
            '패치 없음' => [['diff_size' => 0] + self::OK, self::SCHOOL, self::CFG, false],
            '수정안을 낼 수 없음' => [['status' => 'blocked'] + self::OK, self::SCHOOL, self::CFG, false],
            '문법 오류' => [['lint' => ['a.php: syntax error']] + self::OK, self::SCHOOL, self::CFG, false],
            '반려함' => [['status' => 'rejected'] + self::OK, self::SCHOOL, self::CFG, false],
            '대학 미확정' => [self::OK, ['status' => 'ambiguous', 'repo' => ''], self::CFG, false],
            '저장소 없음' => [self::OK, ['status' => 'confirmed', 'repo' => ''], self::CFG, false],
            '이미 반영 중' => [['status' => 'committed', 'lint' => ['x']] + self::OK, ['status' => 'none'], self::CFG, true],
        ];
    }

    /** slackai_fix_visible: 보일지 여부, 수정안이 있는데 숨길 때만 이유 */
    #[DataProvider('cases')]
    public function test_fix_visible(?array $proposal, array $school, array $cfg, bool $show): void
    {
        $out = slackai_fix_visible($proposal, $school, $cfg);

        $this->assertSame($show, $out['show']);
        $this->assertSame(!$show && $proposal !== null && !empty($cfg['fix_enabled']), $out['why'] !== '');
    }
}
