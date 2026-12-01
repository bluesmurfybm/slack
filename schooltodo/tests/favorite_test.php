<?php

namespace Schooltodo\Tests;

use Schooltodo\Tests\Support\TestCase;

require_once __DIR__ . '/Support/TestCase.php';

final class favorite_test extends TestCase
{
    /** schooltodo_favorite_set: favorite true 저장 */
    public function test_set_favorite_true_저장(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0)");
        $ctx = ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']];

        $req = ['method' => 'PUT', 'seg' => ['sheets', '10', 'favorite'], 'body' => ['favorite' => true], 'query' => []];
        $first = schooltodo_handle($ctx, $req);
        $second = schooltodo_handle($ctx, $req);

        $this->assertSame(200, $first['status']);
        $this->assertSame(['id' => 10, 'favorite' => true], $first['data']);
        $this->assertSame(200, $second['status']);
        $this->assertSame(['id' => 10, 'favorite' => true], $second['data']);
        $this->assertSame([['1', '10']], array_map(fn($r) => [(string)$r['user_id'], (string)$r['sheet_id']], $this->pdo->query("SELECT user_id, sheet_id FROM schooltodo_favorites")->fetchAll()));
    }

    /** schooltodo_favorite_set: favorite false 저장 */
    public function test_set_favorite_false_저장(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_favorites (user_id, sheet_id) VALUES (1, 10)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10', 'favorite'], 'body' => ['favorite' => false], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame(['id' => 10, 'favorite' => false], $res['data']);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_favorites")->fetchColumn());
    }

    /** schooltodo_favorite_set: favorite 없는 요청 오류 */
    public function test_set_favorite_없는_요청_오류(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10', 'favorite'], 'body' => [], 'query' => []]
        );

        $this->assertSame(422, $res['status']);
        $this->assertSame('favorite 는 true/false 여야 합니다', $res['data']['detail']);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_favorites")->fetchColumn());
    }

    /** schooltodo_favorite_set: id 없는 identity 오류 */
    public function test_set_id_없는_identity_오류(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10', 'favorite'], 'body' => ['favorite' => true], 'query' => []]
        );

        $this->assertSame(401, $res['status']);
        $this->assertSame('로그인이 필요합니다', $res['data']['detail']);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_favorites")->fetchColumn());
    }

    /** schooltodo_favorite_set: viewers 밖 user_id 오류 */
    public function test_set_viewers_밖_user_id_오류(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (11, '제한', 'members', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 1)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user2@bluesoft.co.kr', 'name' => '사용자2', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '11', 'favorite'], 'body' => ['favorite' => true], 'query' => []]
        );

        $this->assertSame(404, $res['status']);
        $this->assertSame('없는 시트입니다', $res['data']['detail']);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_favorites")->fetchColumn());
    }

    /** schooltodo_sheets_all: favorite 의 user_id 구분 */
    public function test_sheets_all_favorite_의_user_id_구분(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_favorites (user_id, sheet_id) VALUES (1, 10)");

        $res1 = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets'], 'body' => [], 'query' => []]
        );
        $res2 = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user2@bluesoft.co.kr', 'name' => '사용자2', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res1['status']);
        $this->assertTrue($res1['data'][0]['favorite']);
        $this->assertSame(200, $res2['status']);
        $this->assertFalse($res2['data'][0]['favorite']);
    }

    /** schooltodo_sheets_all: viewers 밖 favorite 제외 */
    public function test_sheets_all_viewers_밖_favorite_제외(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0), (11, '제한', 'members', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 1)");
        $this->pdo->exec("INSERT INTO schooltodo_favorites (user_id, sheet_id) VALUES (2, 11)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user2@bluesoft.co.kr', 'name' => '사용자2', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame([10], array_column($res['data'], 'id'));
    }

    /** schooltodo_sheet_detail: favorite 조회 */
    public function test_sheet_detail_favorite_조회(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_favorites (user_id, sheet_id) VALUES (1, 10)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets', '10'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertTrue($res['data']['favorite']);
    }

    /** schooltodo_sheet_delete: favorites, viewers 정리 */
    public function test_sheet_delete_favorites_viewers_정리(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (11, '제한', 'members', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 1)");
        $this->pdo->exec("INSERT INTO schooltodo_favorites (user_id, sheet_id) VALUES (1, 11)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'DELETE', 'seg' => ['sheets', '11'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_favorites WHERE sheet_id = 11")->fetchColumn());
        $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_sheet_viewers WHERE sheet_id = 11")->fetchColumn());
    }
}
