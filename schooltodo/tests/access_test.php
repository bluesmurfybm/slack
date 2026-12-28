<?php

namespace Schooltodo\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Schooltodo\Tests\Support\TestCase;

require_once __DIR__ . '/Support/TestCase.php';

final class access_test extends TestCase
{
    /** schooltodo_can_view: visibility all 조회 */
    public function test_visibility_all(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES
            (10, '공개', 'all', 0), (11, '제한', 'members', 3)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 1)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user2@bluesoft.co.kr', 'name' => '사용자2', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets', '10'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame('all', $res['data']['visibility']);
    }

    /** schooltodo_can_view: viewers 의 user_id 조회 */
    public function test_viewers_user_id(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES
            (10, '공개', 'all', 0), (11, '제한', 'members', 3)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 1)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets', '11'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame('members', $res['data']['visibility']);
    }

    /** schooltodo_can_view: created_uid 조회 */
    public function test_created_uid(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES
            (10, '공개', 'all', 0), (11, '제한', 'members', 3)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 1)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 3, 'email' => 'maker@bluesoft.co.kr', 'name' => '만든이', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets', '11'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
    }

    /** schooltodo_can_view: admin 조회 */
    public function test_admin(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES
            (10, '공개', 'all', 0), (11, '제한', 'members', 3)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 1)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user2@bluesoft.co.kr', 'name' => '사용자2', 'color' => '', 'admin' => true]],
            ['method' => 'GET', 'seg' => ['sheets', '11'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
    }

    /** schooltodo_can_view: viewers 밖 user_id 오류 */
    public function test_viewers_밖_user_id(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES
            (10, '공개', 'all', 0), (11, '제한', 'members', 3)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 1)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user2@bluesoft.co.kr', 'name' => '사용자2', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets', '11'], 'body' => [], 'query' => []]
        );

        $this->assertSame(404, $res['status']);
        $this->assertSame('없는 시트입니다', $res['data']['detail']);
    }

    /** schooltodo_can_view: id 없는 identity 오류 */
    public function test_id_없는_identity_오류(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (11, '제한', 'members', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 1)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => '', 'name' => '', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets', '11'], 'body' => [], 'query' => []]
        );

        $this->assertSame(404, $res['status']);
        $this->assertSame('없는 시트입니다', $res['data']['detail']);
    }

    /** schooltodo_can_view: email 바꾼 user_id 조회 */
    public function test_email_바꾼_user_id(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (11, '제한', 'members', 3)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 1)");
        $this->pdo->exec("UPDATE portal_users SET email = 'changed@bluesoft.co.kr' WHERE id = 1");

        $moved = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'changed@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets', '11'], 'body' => [], 'query' => []]
        );
        $taken = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자2', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets', '11'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $moved['status']);
        $this->assertSame(404, $taken['status']);
    }

    /** schooltodo_want_viewers: email 대소문자 */
    public function test_email_대소문자(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (11, '제한', 'members', 0)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '', 'admin' => true]],
            ['method' => 'PUT', 'seg' => ['sheets', '11'], 'body' => ['viewers' => ['User2@Bluesoft.co.kr']], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $userIds = array_map(fn($r) => (int)$r['user_id'], $this->pdo->query("SELECT user_id FROM schooltodo_sheet_viewers WHERE sheet_id = 11 ORDER BY user_id")->fetchAll());
        $this->assertSame([1, 2], $userIds);
    }

    /** schooltodo_sheets_all: viewers 밖 시트 제외 */
    public function test_목록_viewers_밖_시트_제외(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES
            (10, '공개', 'all', 0), (11, '제한', 'members', 3)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 1)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user2@bluesoft.co.kr', 'name' => '사용자2', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets'], 'body' => [], 'query' => ['all' => '1']]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame(['공개'], array_column($res['data'], 'title'));
    }

    /**
     * schooltodo_sheet_find: viewers 밖 경로별 오류
     * @param string $method
     * @param string[] $seg
     * @param array $body
     */
    #[DataProvider('hiddenRoutes')]
    public function test_viewers_밖_경로별_오류($method, $seg, $body): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES
            (10, '공개', 'all', 0), (11, '제한', 'members', 3)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 1)");
        $this->pdo->exec("INSERT INTO schooltodo_cells (sheet_id, school_id, status) VALUES (11, 1, '미조치')");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user2@bluesoft.co.kr', 'name' => '사용자2', 'color' => '']],
            ['method' => $method, 'seg' => $seg, 'body' => $body, 'query' => []]
        );

        $this->assertSame(404, $res['status']);
        $this->assertSame('없는 시트입니다', $res['data']['detail']);
        $this->assertSame([['제한', 'members']], array_map('array_values', $this->pdo->query("SELECT title, visibility FROM schooltodo_sheets WHERE id = 11")->fetchAll()));
        $this->assertSame([['미조치']], array_map('array_values', $this->pdo->query("SELECT status FROM schooltodo_cells WHERE sheet_id = 11")->fetchAll()));
    }

    /**
     * @return array[]
     */
    public static function hiddenRoutes(): array
    {
        return [
            'PUT visibility' => ['PUT', ['sheets', '11'], ['visibility' => 'all']],
            'PUT title' => ['PUT', ['sheets', '11'], ['title' => 'x']],
            'DELETE' => ['DELETE', ['sheets', '11'], []],
            'PUT cells' => ['PUT', ['sheets', '11', 'cells'], ['items' => [['school_id' => 1, 'status' => '진행중']]]],
            'GET history' => ['GET', ['sheets', '11', 'cells', '1', 'history'], []],
            'GET versions' => ['GET', ['sheets', '11', 'versions'], []],
            'PUT status' => ['PUT', ['sheets', '11', 'status'], ['items' => [['school_id' => 1, 'status' => 'todo']]]],
        ];
    }
}
