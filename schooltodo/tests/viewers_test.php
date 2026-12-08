<?php

namespace Schooltodo\Tests;

use Schooltodo\Tests\Support\TestCase;

require_once __DIR__ . '/Support/TestCase.php';

final class viewers_test extends TestCase
{
    /** schooltodo_sheet_update: visibility members 저장 */
    public function test_update_visibility_members(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10'], 'body' => ['visibility' => 'members', 'viewers' => ['user2@bluesoft.co.kr']], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $emails = array_column($res['data']['viewers'], 'email');
        sort($emails);
        $this->assertSame(['user1@bluesoft.co.kr', 'user2@bluesoft.co.kr'], $emails);
        $this->assertSame('members', $res['data']['visibility']);
    }

    /** schooltodo_sheet_update: created_uid 자동 포함 */
    public function test_update_created_uid_자동_포함(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 3)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10'], 'body' => ['visibility' => 'members', 'viewers' => []], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $emails = array_column($res['data']['viewers'], 'email');
        sort($emails);
        $this->assertSame(['maker@bluesoft.co.kr', 'user1@bluesoft.co.kr'], $emails);
    }

    /** schooltodo_sheet_update: viewers 만 저장 */
    public function test_update_viewers_만_저장(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '제한', 'members', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (10, 1), (10, 2)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10'], 'body' => ['viewers' => []], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame(['user1@bluesoft.co.kr'], array_column($res['data']['viewers'], 'email'));
    }

    /** schooltodo_sheet_update: admin 저장 */
    public function test_update_admin_저장(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '제한', 'members', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (10, 3)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user2@bluesoft.co.kr', 'name' => '사용자2', 'color' => '', 'admin' => true]],
            ['method' => 'PUT', 'seg' => ['sheets', '10'], 'body' => ['viewers' => ['user1@bluesoft.co.kr']], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $emails = array_column($res['data']['viewers'], 'email');
        sort($emails);
        $this->assertSame(['user1@bluesoft.co.kr', 'user2@bluesoft.co.kr'], $emails);
    }

    /** schooltodo_sheet_update: visibility all 복귀 */
    public function test_update_visibility_all_복귀(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '제한', 'members', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (10, 1), (10, 2)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10'], 'body' => ['visibility' => 'all'], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame('all', $res['data']['visibility']);
        $this->assertSame(2, (int)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_sheet_viewers WHERE sheet_id = 10")->fetchColumn());
    }

    /** schooltodo_sheet_update: visibility all 의 viewers 저장 */
    public function test_update_visibility_all_의_viewers_저장(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10'], 'body' => ['viewers' => ['user2@bluesoft.co.kr']], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame([['2']], array_map(fn($r) => [(string)$r['user_id']], $this->pdo->query("SELECT user_id FROM schooltodo_sheet_viewers WHERE sheet_id = 10")->fetchAll()));
    }

    /** schooltodo_sheet_update: title 만 저장 */
    public function test_update_title_만_저장(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '제한', 'members', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id, added_by, added_at) VALUES (10, 1, '원래', '2026-01-01 00:00:00')");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user2@bluesoft.co.kr', 'name' => '사용자2', 'color' => '', 'admin' => true]],
            ['method' => 'PUT', 'seg' => ['sheets', '10'], 'body' => ['title' => '새 이름'], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame([['1', '원래', '2026-01-01 00:00:00']], array_map(fn($r) => [(string)$r['user_id'], $r['added_by'], $r['added_at']], $this->pdo->query("SELECT user_id, added_by, added_at FROM schooltodo_sheet_viewers WHERE sheet_id = 10")->fetchAll()));
    }

    /** schooltodo_want_viewers: 중복 email */
    public function test_want_viewers_중복_email(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10'], 'body' => ['viewers' => ['user2@bluesoft.co.kr', 'USER2@bluesoft.co.kr']], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame('1', (string)$this->pdo->query("SELECT COUNT(*) FROM schooltodo_sheet_viewers WHERE sheet_id = 10 AND user_id = 2")->fetchColumn());
    }

    /** schooltodo_want_visibility: 없는 값 오류 */
    public function test_want_visibility_없는_값_오류(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10'], 'body' => ['visibility' => 'team'], 'query' => []]
        );

        $this->assertSame(422, $res['status']);
        $this->assertSame('visibility 는 all, members 중 하나여야 합니다', $res['data']['detail']);
    }

    /** schooltodo_want_viewers: 목록 아닌 값 오류 */
    public function test_want_viewers_목록_아닌_값_오류(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10'], 'body' => ['viewers' => 'user2@bluesoft.co.kr'], 'query' => []]
        );

        $this->assertSame(422, $res['status']);
        $this->assertSame('viewers 는 목록이어야 합니다', $res['data']['detail']);
    }

    /** schooltodo_want_viewers: 연관 배열 오류 */
    public function test_want_viewers_연관_배열_오류(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '공개', 'all', 0)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10'], 'body' => ['viewers' => ['a' => 'user2@bluesoft.co.kr']], 'query' => []]
        );

        $this->assertSame(422, $res['status']);
        $this->assertSame('viewers 는 목록이어야 합니다', $res['data']['detail']);
    }

    /** schooltodo_want_viewers: 없는 계정 오류 */
    public function test_want_viewers_없는_계정_오류(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '제한', 'members', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (10, 1)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'PUT', 'seg' => ['sheets', '10'], 'body' => ['viewers' => ['none@bluesoft.co.kr']], 'query' => []]
        );

        $this->assertSame(422, $res['status']);
        $this->assertStringStartsWith('viewers[0]:', $res['data']['detail']);
        $this->assertSame([['1']], array_map(fn($r) => [(string)$r['user_id']], $this->pdo->query("SELECT user_id FROM schooltodo_sheet_viewers WHERE sheet_id = 10")->fetchAll()));
    }

    /** schooltodo_sheet_create: visibility members 등록 */
    public function test_create_visibility_members_등록(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'POST', 'seg' => ['sheets'], 'body' => ['title' => '제한', 'visibility' => 'members', 'viewers' => ['user2@bluesoft.co.kr']], 'query' => []]
        );

        $this->assertSame(201, $res['status']);
        $emails = array_column($res['data']['viewers'], 'email');
        sort($emails);
        $this->assertSame(['user1@bluesoft.co.kr', 'user2@bluesoft.co.kr'], $emails);
        $this->assertSame('1', (string)$this->pdo->query("SELECT created_uid FROM schooltodo_sheets WHERE title = '제한'")->fetchColumn());
    }

    /** schooltodo_viewers: name 조회 */
    public function test_viewers_name(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '제한', 'members', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (10, 1)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets', '10'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame([['email' => 'user1@bluesoft.co.kr', 'name' => '사용자1']], $res['data']['viewers']);
    }

    /** schooltodo_viewers: 없는 user_id 제외 */
    public function test_viewers_없는_user_id_제외(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.5', 1)");
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, '제한', 'members', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (10, 1), (10, 99)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'GET', 'seg' => ['sheets', '10'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame(['user1@bluesoft.co.kr'], array_column($res['data']['viewers'], 'email'));
    }

    /** schooltodo_members: 계정 목록 */
    public function test_members_계정_목록(): void
    {
        $this->pdo->exec("INSERT INTO portal_users (id, name, email) VALUES (1, '사용자1', 'user1@bluesoft.co.kr'), (2, '사용자2', 'user2@bluesoft.co.kr'), (3, '만든이', 'maker@bluesoft.co.kr'), (9, 'ClusterAgent 봇', 'bluecluster-bot@bot.invalid')");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'GET', 'seg' => ['members'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertCount(4, $res['data']);
        $this->assertSame(['bluecluster-bot@bot.invalid'], array_column(array_filter($res['data'], fn($m) => $m['bot'] === true), 'email'));
    }

    /** schooltodo_route_members: GET 아닌 요청 오류 */
    public function test_route_members_GET_아닌_요청_오류(): void
    {
        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 1, 'email' => 'user1@bluesoft.co.kr', 'name' => '사용자1', 'color' => '']],
            ['method' => 'POST', 'seg' => ['members'], 'body' => [], 'query' => []]
        );

        $this->assertSame(404, $res['status']);
    }
}
