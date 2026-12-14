<?php

namespace Access\Tests;

use Exception;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../db.php';

final class ssh_srv_test extends TestCase
{
    /** access_norm_ssh_srv: 빈 값 */
    public function test_norm_빈_값(): void
    {
        $this->assertSame('', access_norm_ssh_srv('', '운영 DB 서버'));
        $this->assertSame('', access_norm_ssh_srv(" \r\n ", '운영 DB 서버'));
        $this->assertSame('', access_norm_ssh_srv(null, '운영 DB 서버'));
    }

    /** access_norm_ssh_srv: 아이피만(포트 없음) */
    public function test_norm_포트_없음(): void
    {
        $this->assertSame("10.0.0.20\nubion / pw", access_norm_ssh_srv("10.0.0.20\nubion / pw", '운영 DB 서버'));
    }

    /** access_norm_ssh_srv: 아이피:포트 */
    public function test_norm_포트_있음(): void
    {
        $this->assertSame("10.0.0.20:2222\nubion / pw", access_norm_ssh_srv("10.0.0.20:2222\nubion / pw", '운영 DB 서버'));
    }

    /** access_norm_ssh_srv: 공백 정리 */
    public function test_norm_공백_정리(): void
    {
        $this->assertSame(
            "10.0.0.20:22\nubion / pw",
            access_norm_ssh_srv("  10.0.0.20 : 022 \r\n\r\n ubion  /  pw  \n", '캐시 서버')
        );
    }

    /** access_norm_ssh_srv: 비밀번호에 / 포함 */
    public function test_norm_비밀번호_슬래시(): void
    {
        $this->assertSame("10.0.0.20\nubion / pa/ss/1", access_norm_ssh_srv("10.0.0.20\nubion / pa/ss/1", '캐시 서버'));
    }

    /** access_norm_ssh_srv: 주석 줄 제자리 유지 */
    public function test_norm_주석_줄(): void
    {
        $this->assertSame(
            "-- 앞 메모\n10.0.0.20:22\n-- 중간 메모\nubion / pw\n-- 끝 메모",
            access_norm_ssh_srv("-- 앞 메모\n10.0.0.20 : 22\n-- 중간 메모\nubion/pw\n-- 끝 메모", '운영 DB 서버')
        );
    }

    /** access_norm_ssh_srv: 주석만 */
    public function test_norm_주석만(): void
    {
        $this->assertSame("-- 아이피 확인 필요\n-- 2025.3 교체", access_norm_ssh_srv("-- 아이피 확인 필요\n\n-- 2025.3 교체", '운영 DB 서버'));
    }

    /** access_norm_ssh_srv: 1줄 오류 */
    public function test_norm_1줄(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('두 줄로 적어 주세요');

        access_norm_ssh_srv('10.0.0.20', '운영 DB 서버');
    }

    /** access_norm_ssh_srv: 3줄 오류 */
    public function test_norm_3줄(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('두 줄로 적어 주세요');

        access_norm_ssh_srv("10.0.0.20\nubion / pw\n/home/ubion/lms", '운영 DB 서버');
    }

    /** access_norm_ssh_srv: 아이피 형식 오류 */
    public function test_norm_아이피_형식(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('아이피 형식이 맞지 않습니다');

        access_norm_ssh_srv("db.example.com\nubion / pw", '운영 DB 서버');
    }

    /** access_norm_ssh_srv: 아이피 범위 오류 */
    public function test_norm_아이피_범위(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('아이피 범위를 벗어났습니다');

        access_norm_ssh_srv("10.0.0.256\nubion / pw", '운영 DB 서버');
    }

    /** access_norm_ssh_srv: 포트 범위 오류(0) */
    public function test_norm_포트_0(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('포트 범위를 벗어났습니다');

        access_norm_ssh_srv("10.0.0.20:0\nubion / pw", '운영 DB 서버');
    }

    /** access_norm_ssh_srv: 포트 범위 오류(65536) */
    public function test_norm_포트_65536(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('포트 범위를 벗어났습니다');

        access_norm_ssh_srv("10.0.0.20:65536\nubion / pw", '운영 DB 서버');
    }

    /** access_norm_ssh_srv: 둘째 줄 형식 오류 */
    public function test_norm_둘째_줄_형식(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('"아이디 / 비밀번호" 형식');

        access_norm_ssh_srv("10.0.0.20\nubion pw", '운영 DB 서버');
    }

    /** access_norm_ssh_srv: 오류 문구에 label 포함 */
    public function test_norm_오류_label(): void
    {
        foreach (["10.0.0.20", "abc\nubion / pw", "10.0.0.256\nubion / pw", "10.0.0.20:0\nubion / pw", "10.0.0.20\nubion pw"] as $v) {
            try {
                access_norm_ssh_srv($v, '캐시 서버');
                $this->fail('Exception 이 나야 합니다: ' . $v);
            } catch (Exception $e) {
                $this->assertStringContainsString('캐시 서버', $e->getMessage());
            }
        }
    }

    /** access_parse_ssh_srv: ip, port, username, password 분리 */
    public function test_parse_정상(): void
    {
        $this->assertSame(
            ['ip' => '10.0.0.20', 'port' => 2222, 'username' => 'ubion', 'password' => 'pa/ss'],
            access_parse_ssh_srv("10.0.0.20:2222\nubion / pa/ss")
        );
    }

    /** access_parse_ssh_srv: 포트 없음 null */
    public function test_parse_포트_없음(): void
    {
        $this->assertSame(
            ['ip' => '10.0.0.20', 'port' => null, 'username' => 'ubion', 'password' => 'pw'],
            access_parse_ssh_srv("10.0.0.20\nubion / pw")
        );
    }

    /** access_parse_ssh_srv: 주석 줄 무시 */
    public function test_parse_주석_줄(): void
    {
        $this->assertSame(
            ['ip' => '10.0.0.20', 'port' => 22, 'username' => 'ubion', 'password' => 'pw'],
            access_parse_ssh_srv("-- 메모\n10.0.0.20:22\n-- 메모\nubion / pw")
        );
    }

    /** access_parse_ssh_srv: 빈 값 */
    public function test_parse_빈_값(): void
    {
        $this->assertSame(
            ['ip' => '', 'port' => null, 'username' => '', 'password' => ''],
            access_parse_ssh_srv('')
        );
    }

    /** access_parse_ssh_srv: 형식 오류 값은 읽히는 칸만 */
    public function test_parse_형식_오류(): void
    {
        $this->assertSame(
            ['ip' => '', 'port' => null, 'username' => 'ubion', 'password' => 'pw'],
            access_parse_ssh_srv("abc\nubion / pw")
        );
        $this->assertSame(
            ['ip' => '10.0.0.20', 'port' => null, 'username' => '', 'password' => ''],
            access_parse_ssh_srv("10.0.0.20\nubion pw")
        );
    }
}
