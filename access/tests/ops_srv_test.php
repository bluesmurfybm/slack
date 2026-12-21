<?php

namespace Access\Tests;

use Exception;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../db.php';

final class ops_srv_test extends TestCase
{
    /** access_parse_ops_srv: 빈 값 */
    public function test_parse_빈_값(): void
    {
        $this->assertSame(['username' => '', 'password' => '', 'servers' => []], access_parse_ops_srv(''));
        $this->assertSame(['username' => '', 'password' => '', 'servers' => []], access_parse_ops_srv(null));
    }

    /** access_parse_ops_srv: 예전 형식(공통 계정 한 줄)은 그대로 읽힌다 */
    public function test_parse_공통_계정만(): void
    {
        $this->assertSame(
            ['username' => 'ubion', 'password' => 'p/w/1', 'servers' => []],
            access_parse_ops_srv("  ubion  /  p/w/1 \r\n")
        );
    }

    /** access_parse_ops_srv: 공통 계정 + 서버별 계정 + 주석 */
    public function test_parse_서버별_계정(): void
    {
        $this->assertSame(
            ['username' => 'ubion', 'password' => 'common', 'servers' => [
                ['server' => 'ksulxp-web1', 'username' => 'ubion', 'password' => 'pw=1/2'],
                ['server' => '10.0.0.12:10022', 'username' => 'root', 'password' => 'pw2'],
            ]],
            access_parse_ops_srv("-- 2026.12 변경\nubion / common\nksulxp-web1 = ubion / pw=1/2\n10.0.0.12:10022=root/pw2")
        );
    }

    /** access_parse_ops_srv: 공통 계정은 첫 줄만, 그 밖의 글은 무시 */
    public function test_parse_첫_공통_줄만(): void
    {
        $this->assertSame(
            ['username' => 'root', 'password' => 'pw2', 'servers' => []],
            access_parse_ops_srv("주소는 배포 방법 참고\nroot / pw2\nubion / pw3")
        );
    }

    /** access_norm_ops_srv: 계정 줄만 띄어쓰기를 맞추고 나머지는 그대로 */
    public function test_norm_정리(): void
    {
        $this->assertSame(
            "-- 메모\nubion / pw\nweb1 = ubion / pw 2\n키로 접속하는 서버도 있음",
            access_norm_ops_srv("-- 메모\r\n\r\n ubion/pw \nweb1=ubion  /  pw 2\n키로 접속하는 서버도 있음\n")
        );
        $this->assertSame('', access_norm_ops_srv(" \r\n "));
    }

    /** access_norm_ops_srv: 같은 서버 두 줄은 거절(대소문자 무시) */
    public function test_norm_같은_서버_두_줄(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('같은 서버가 두 번');
        access_norm_ops_srv("web1 = ubion / a\nWEB1 = ubion / b");
    }
}
