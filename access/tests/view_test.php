<?php

namespace Access\Tests;

use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../db.php';

final class view_test extends TestCase
{
    /** @var PDO */
    private $pdo;

    protected function setUp(): void
    {
        $portal = require __DIR__ . '/../../config.php';
        $d = $portal['db'];
        $name = getenv('ACCESS_TEST_DB') ?: 'slackapi_test';
        $this->pdo = new PDO(
            "mysql:host={$d['host']};port={$d['port']};charset={$d['charset']}",
            $d['user'],
            $d['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        $this->pdo->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $this->pdo->exec("USE `{$name}`");
        $this->pdo->exec("SET time_zone = '+09:00'");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS `schools` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(200) NOT NULL,
            `ver` VARCHAR(20) NOT NULL DEFAULT '',
            `active` TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        access_view_ensure($this->pdo);

        $this->pdo->exec("DELETE FROM school_access_view");
        $this->pdo->exec("DELETE FROM schools");
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '강원대', '4.5', 1), (2, '부산대', '3.9', 1), (3, '한림대', '3.2', 0)");
    }

    /** access_view_touch: 처음 본 학교 행 생성 */
    public function test_touch_처음_본_학교(): void
    {
        access_view_touch($this->pdo, 10, 1);

        $rows = $this->pdo->query("SELECT user_id, school_id, last_viewed_at FROM school_access_view")->fetchAll();
        $this->assertCount(1, $rows);
        $this->assertSame([10, 1], [(int)$rows[0]['user_id'], (int)$rows[0]['school_id']]);
        $this->assertEqualsWithDelta(strtotime(date('Y-m-d H:i:s')), strtotime($rows[0]['last_viewed_at']), 5);
    }

    /** access_view_touch: 같은 학교 다시 보면 행 하나 유지, last_viewed_at 갱신 */
    public function test_touch_같은_학교_다시(): void
    {
        access_view_touch($this->pdo, 10, 1);
        $id = (int)$this->pdo->query("SELECT id FROM school_access_view")->fetchColumn();
        $this->pdo->exec("UPDATE school_access_view SET last_viewed_at = '2020-01-01 00:00:00'");

        access_view_touch($this->pdo, 10, 1);

        $rows = $this->pdo->query("SELECT id, last_viewed_at FROM school_access_view")->fetchAll();
        $this->assertCount(1, $rows);
        $this->assertSame($id, (int)$rows[0]['id']);
        $this->assertGreaterThan(strtotime('2020-01-01 00:00:00'), strtotime($rows[0]['last_viewed_at']));
    }

    /** access_view_touch: schools 에 없는 school_id */
    public function test_touch_없는_학교(): void
    {
        access_view_touch($this->pdo, 10, 99999);

        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM school_access_view")->fetchColumn());
    }

    /** access_db_set_time_zone: 연결 time_zone +09:00 */
    public function test_db_time_zone(): void
    {
        $this->pdo->exec("SET time_zone = '+00:00'");

        access_db_set_time_zone($this->pdo);

        $this->assertSame('+09:00', $this->pdo->query("SELECT @@session.time_zone")->fetchColumn());
    }

    /** access_view_clear_school_id: school_id 키 없음 */
    public function test_clear_school_id_키_없음(): void
    {
        $this->assertSame(0, access_view_clear_school_id([]));
        $this->assertSame(0, access_view_clear_school_id(['action' => 'view_clear']));
    }

    /** access_view_clear_school_id: 양의 정수 */
    public function test_clear_school_id_정수(): void
    {
        $this->assertSame(7, access_view_clear_school_id(['school_id' => 7]));
    }

    /** access_view_clear_school_id: 숫자로만 된 문자열 */
    public function test_clear_school_id_숫자_문자열(): void
    {
        $this->assertSame(7, access_view_clear_school_id(['school_id' => '7']));
    }

    /** access_view_clear_school_id: school_id 로 읽을 수 없는 값 */
    public function test_clear_school_id_잘못된_값(): void
    {
        foreach (['abc', '', '7abc', '1e3', ' 7', "7\n", '-1', '0', '01', '12345678901', [], [1], null, 0, -1, 1.5, 1.0, true, false] as $v) {
            try {
                access_view_clear_school_id(['school_id' => $v]);
                $this->fail('예외가 나와야 합니다: ' . var_export($v, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('school_id 가 올바르지 않습니다', $e->getMessage());
            }
        }
    }

    /** access_view_touch: 다른 학교 별도 행 */
    public function test_touch_다른_학교(): void
    {
        access_view_touch($this->pdo, 10, 1);
        access_view_touch($this->pdo, 10, 2);

        $this->assertSame([1, 2], array_map('intval', $this->pdo->query("SELECT school_id FROM school_access_view ORDER BY school_id")->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** access_view_touch: 같은 학교 다른 user_id 별도 행 */
    public function test_touch_다른_사용자(): void
    {
        access_view_touch($this->pdo, 10, 1);
        access_view_touch($this->pdo, 11, 1);

        $this->assertSame([10, 11], array_map('intval', $this->pdo->query("SELECT user_id FROM school_access_view ORDER BY user_id")->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** access_view_touch: user_id 0, 음수 */
    public function test_touch_user_id_0_이하(): void
    {
        access_view_touch($this->pdo, 0, 1);
        access_view_touch($this->pdo, -1, 1);

        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM school_access_view")->fetchColumn());
    }

    /** access_view_touch: school_id 0, 음수 */
    public function test_touch_school_id_0_이하(): void
    {
        access_view_touch($this->pdo, 10, 0);
        access_view_touch($this->pdo, 10, -1);

        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM school_access_view")->fetchColumn());
    }

    /** access_view_list: 반환 필드와 타입 */
    public function test_list_반환_필드(): void
    {
        access_view_touch($this->pdo, 10, 1);
        $this->pdo->exec("UPDATE school_access_view SET last_viewed_at = '2026-12-18 14:03:22'");

        $rows = access_view_list($this->pdo, 10, 30);

        $this->assertSame([['school_id' => 1, 'name' => '강원대', 'ver' => '4.5', 'active' => 1, 'last_viewed_at' => '2026-12-18 14:03:22']], $rows);
    }

    /** access_view_list: last_viewed_at 내림차순 */
    public function test_list_최근_순(): void
    {
        access_view_touch($this->pdo, 10, 1);
        access_view_touch($this->pdo, 10, 2);
        access_view_touch($this->pdo, 10, 3);
        $this->pdo->exec("UPDATE school_access_view SET last_viewed_at = '2026-12-01 09:00:00' WHERE school_id = 1");
        $this->pdo->exec("UPDATE school_access_view SET last_viewed_at = '2026-12-03 09:00:00' WHERE school_id = 2");
        $this->pdo->exec("UPDATE school_access_view SET last_viewed_at = '2026-12-02 09:00:00' WHERE school_id = 3");

        $rows = access_view_list($this->pdo, 10, 30);

        $this->assertSame([2, 3, 1], array_column($rows, 'school_id'));
    }

    /** access_view_list: 다시 본 학교 맨 앞 */
    public function test_list_다시_본_학교(): void
    {
        access_view_touch($this->pdo, 10, 1);
        access_view_touch($this->pdo, 10, 2);
        $this->pdo->exec("UPDATE school_access_view SET last_viewed_at = '2026-12-01 09:00:00'");
        $this->pdo->exec("UPDATE school_access_view SET last_viewed_at = '2026-12-02 09:00:00' WHERE school_id = 2");

        access_view_touch($this->pdo, 10, 1);

        $this->assertSame([1, 2], array_column(access_view_list($this->pdo, 10, 30), 'school_id'));
    }

    /** access_view_list: limit 건수 제한 */
    public function test_list_limit(): void
    {
        for ($i = 1; $i <= 32; $i++) {
            $this->pdo->exec("INSERT IGNORE INTO schools (id, name, ver, active) VALUES ({$i}, '학교{$i}', '4.5', 1)");
            $this->pdo->exec("INSERT INTO school_access_view (user_id, school_id, last_viewed_at) VALUES (10, {$i}, '2026-12-01 00:00:00' + INTERVAL {$i} MINUTE)");
        }

        $rows = access_view_list($this->pdo, 10, 30);

        $this->assertCount(30, $rows);
        $this->assertSame(32, $rows[0]['school_id']);
        $this->assertSame(3, $rows[29]['school_id']);
        $this->assertCount(5, access_view_list($this->pdo, 10, 5));
    }

    /** access_view_list: schools 에 없는 school_id 제외 */
    public function test_list_지워진_학교(): void
    {
        access_view_touch($this->pdo, 10, 1);
        access_view_touch($this->pdo, 10, 2);
        $this->pdo->exec("DELETE FROM schools WHERE id = 1");

        $rows = access_view_list($this->pdo, 10, 30);

        $this->assertSame([2], array_column($rows, 'school_id'));
    }

    /** access_view_list: active 0 학교 포함 */
    public function test_list_미사용_학교(): void
    {
        access_view_touch($this->pdo, 10, 3);

        $rows = access_view_list($this->pdo, 10, 30);

        $this->assertSame([3], array_column($rows, 'school_id'));
        $this->assertSame(0, $rows[0]['active']);
    }

    /** access_view_list: 다른 user_id 기록 제외 */
    public function test_list_다른_사용자_격리(): void
    {
        access_view_touch($this->pdo, 10, 1);
        access_view_touch($this->pdo, 11, 2);

        $this->assertSame([1], array_column(access_view_list($this->pdo, 10, 30), 'school_id'));
        $this->assertSame([2], array_column(access_view_list($this->pdo, 11, 30), 'school_id'));
        $this->assertSame([], access_view_list($this->pdo, 12, 30));
    }

    /** access_view_list: user_id 0, 음수 */
    public function test_list_user_id_0_이하(): void
    {
        access_view_touch($this->pdo, 10, 1);

        $this->assertSame([], access_view_list($this->pdo, 0, 30));
        $this->assertSame([], access_view_list($this->pdo, -1, 30));
    }

    /** access_view_list: limit 0, 음수 */
    public function test_list_limit_0_이하(): void
    {
        access_view_touch($this->pdo, 10, 1);

        $this->assertSame([], access_view_list($this->pdo, 10, 0));
        $this->assertSame([], access_view_list($this->pdo, 10, -1));
    }

    /** access_view_clear: school_id 한 학교만 삭제 */
    public function test_clear_한_학교(): void
    {
        access_view_touch($this->pdo, 10, 1);
        access_view_touch($this->pdo, 10, 2);

        access_view_clear($this->pdo, 10, 1);

        $this->assertSame([2], array_column(access_view_list($this->pdo, 10, 30), 'school_id'));
    }

    /** access_view_clear: school_id 한 학교 삭제, 다른 user_id 기록 유지 */
    public function test_clear_한_학교_다른_사용자_유지(): void
    {
        access_view_touch($this->pdo, 10, 1);
        access_view_touch($this->pdo, 11, 1);

        access_view_clear($this->pdo, 10, 1);

        $this->assertSame([], access_view_list($this->pdo, 10, 30));
        $this->assertSame([1], array_column(access_view_list($this->pdo, 11, 30), 'school_id'));
    }

    /** access_view_clear: school_id 0 본인 기록 전체 삭제 */
    public function test_clear_전체(): void
    {
        access_view_touch($this->pdo, 10, 1);
        access_view_touch($this->pdo, 10, 2);

        access_view_clear($this->pdo, 10, 0);

        $this->assertSame([], access_view_list($this->pdo, 10, 30));
    }

    /** access_view_clear: school_id 0 전체 삭제, 다른 user_id 기록 유지 */
    public function test_clear_전체_다른_사용자_유지(): void
    {
        access_view_touch($this->pdo, 10, 1);
        access_view_touch($this->pdo, 11, 1);
        access_view_touch($this->pdo, 11, 2);

        access_view_clear($this->pdo, 10, 0);

        $this->assertSame([], access_view_list($this->pdo, 10, 30));
        $this->assertCount(2, access_view_list($this->pdo, 11, 30));
    }

    /** access_view_clear: user_id 0, 음수 */
    public function test_clear_user_id_0_이하(): void
    {
        access_view_touch($this->pdo, 10, 1);

        access_view_clear($this->pdo, 0, 0);
        access_view_clear($this->pdo, -1, 1);

        $this->assertSame(1, (int)$this->pdo->query("SELECT COUNT(*) FROM school_access_view")->fetchColumn());
    }

    /** access_view_clear: school_id 음수 */
    public function test_clear_school_id_음수(): void
    {
        access_view_touch($this->pdo, 10, 1);

        access_view_clear($this->pdo, 10, -1);

        $this->assertSame(1, (int)$this->pdo->query("SELECT COUNT(*) FROM school_access_view")->fetchColumn());
    }
}
