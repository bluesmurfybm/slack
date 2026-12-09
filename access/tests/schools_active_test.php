<?php

namespace Access\Tests;

use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../db.php';

final class schools_active_test extends TestCase
{
    /** @var PDO */
    private $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec("CREATE TABLE schools (id INTEGER PRIMARY KEY, name TEXT NOT NULL, ver TEXT NOT NULL DEFAULT '', active INTEGER NOT NULL DEFAULT 1, updated_at TEXT)");
    }

    /** access_schools_set_active: active 1 에서 0 으로 변경 */
    public function test_set_active_미사용(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active, updated_at) VALUES (49, '경기', '3.5', 1, '2026-01-01 00:00:00')");

        $rows = access_schools_set_active($this->pdo, [49], 0, '2026-12-09 10:00:00');

        $this->assertSame([['school_id' => 49, 'name' => '경기', 'ver' => '3.5', 'before' => 1, 'active' => 0]], $rows);
        $this->assertSame(['active' => 0, 'updated_at' => '2026-12-09 10:00:00'],
            $this->pdo->query("SELECT active, updated_at FROM schools WHERE id = 49")->fetch(PDO::FETCH_ASSOC));
    }

    /** access_schools_set_active: active 0 에서 1 로 변경 */
    public function test_set_active_사용(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active, updated_at) VALUES (49, '경기', '3.5', 0, '2026-01-01 00:00:00')");

        $rows = access_schools_set_active($this->pdo, [49], 1, '2026-12-09 10:00:00');

        $this->assertSame([['school_id' => 49, 'name' => '경기', 'ver' => '3.5', 'before' => 0, 'active' => 1]], $rows);
        $this->assertSame(1, (int)$this->pdo->query("SELECT active FROM schools WHERE id = 49")->fetchColumn());
    }

    /** access_schools_set_active: school_id 여러 개 변경, 넘기지 않은 school_id 유지 */
    public function test_set_active_여러_school_id(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (49, '경기', '3.5', 1), (50, '광주', '3.5', 1), (51, '부산', '3.5', 1)");

        $rows = access_schools_set_active($this->pdo, [49, 50], 0, '2026-12-09 10:00:00');

        $this->assertSame([49, 50], array_column($rows, 'school_id'));
        $this->assertSame([[49, 0], [50, 0], [51, 1]],
            $this->pdo->query("SELECT id, active FROM schools ORDER BY id")->fetchAll(PDO::FETCH_NUM));
    }

    /** access_schools_set_active: 중복 school_id 한 번만 변경 */
    public function test_set_active_중복_school_id(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (49, '경기', '3.5', 1)");

        $rows = access_schools_set_active($this->pdo, [49, 49], 0, '2026-12-09 10:00:00');

        $this->assertCount(1, $rows);
    }

    /** access_schools_set_active: school_id 없음 오류 */
    public function test_set_active_school_id_없음(): void
    {
        $this->expectException(InvalidArgumentException::class);

        access_schools_set_active($this->pdo, [], 0, '2026-12-09 10:00:00');
    }

    /** access_schools_set_active: school_id 0 오류 */
    public function test_set_active_school_id_0(): void
    {
        $this->expectException(InvalidArgumentException::class);

        access_schools_set_active($this->pdo, [0], 0, '2026-12-09 10:00:00');
    }

    /** access_schools_set_active: active 0·1 아님 오류 */
    public function test_set_active_잘못된_active(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (49, '경기', '3.5', 1)");
        $this->expectException(InvalidArgumentException::class);

        access_schools_set_active($this->pdo, [49], 'false', '2026-12-09 10:00:00');
    }

    /** access_schools_set_active: 없는 school_id 포함 오류, 다른 school_id 의 active 유지 */
    public function test_set_active_없는_school_id(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (49, '경기', '3.5', 1)");

        try {
            access_schools_set_active($this->pdo, [49, 999], 0, '2026-12-09 10:00:00');
            $this->fail('InvalidArgumentException 이 나야 합니다');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('없는 school_id: 999', $e->getMessage());
        }
        $this->assertSame(1, (int)$this->pdo->query("SELECT active FROM schools WHERE id = 49")->fetchColumn());
    }
}
