<?php

namespace Access\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../db.php';

final class account_test extends TestCase
{
    /** access_parse_account: 빈 값 */
    public function test_parse_빈_값(): void
    {
        $this->assertSame(['username' => '', 'password' => ''], access_parse_account(''));
        $this->assertSame(['username' => '', 'password' => ''], access_parse_account(null));
    }

    /** access_parse_account: 아이디 / 비밀번호 한 줄 */
    public function test_parse_한_줄(): void
    {
        $this->assertSame(['username' => 'ubion', 'password' => 'pw'], access_parse_account('ubion / pw'));
    }

    /** access_parse_account: 앞뒤·가운데 공백, 줄바꿈 \r 정리 */
    public function test_parse_공백_정리(): void
    {
        $this->assertSame(['username' => 'ubion', 'password' => 'pw'], access_parse_account("  ubion  /  pw  \r\n"));
    }

    /** access_parse_account: 비밀번호의 / 는 그대로 */
    public function test_parse_비밀번호_슬래시(): void
    {
        $this->assertSame(['username' => 'ubion', 'password' => 'p/w/1'], access_parse_account('ubion / p/w/1'));
    }

    /** access_parse_account: -- 주석 줄은 건너뛰고 첫 계정 줄 */
    public function test_parse_주석_건너뜀(): void
    {
        $this->assertSame(
            ['username' => 'root', 'password' => 'pw2'],
            access_parse_account("-- ubion / 예전 비번\nroot / pw2\nubion / pw3")
        );
    }

    /** access_parse_account: 계정 줄이 없는 글 */
    public function test_parse_계정_줄_없음(): void
    {
        $this->assertSame(['username' => '', 'password' => ''], access_parse_account("키로 접속\n-- 비번 없음"));
    }
}
