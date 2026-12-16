<?php

namespace Schooltodo\Tests;

use Schooltodo\Tests\Support\TestCase;

require_once __DIR__ . '/Support/TestCase.php';

final class school_test extends TestCase
{
    /** schooltodo_schools_list: 대학별 total, done, excluded, target, sheets 조회 */
    public function test_목록_counts(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES
            (1, '가대', '3.9', 1), (2, '나대', '4.5', 1), (3, '다대', '4.5', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title) VALUES (10, 'jQuery'), (11, 'MFA'), (12, 'XSS')");
        $this->pdo->exec("INSERT INTO schooltodo_cells (sheet_id, school_id, status, note) VALUES
            (10, 1, '운영반영', 'r3210'), (11, 1, '해당없음', ''), (10, 2, '진행중', '')");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame(['가대', '나대'], array_column($res['data'], 'name'));
        $this->assertSame(
            ['school_id' => 1, 'name' => '가대', 'code' => '', 'ver' => '3.9', 'vpn' => '', 'total' => 3, 'done' => 1, 'excluded' => 1, 'target' => 2, 'sheets' => [
                ['id' => 10, 'status' => '운영반영', 'done' => true, 'note' => 'r3210'],
                ['id' => 11, 'status' => '해당없음', 'done' => false, 'note' => ''],
                ['id' => 12, 'status' => '미조치', 'done' => false, 'note' => ''],
            ]],
            $res['data'][0]
        );
        $this->assertSame(['total' => 3, 'done' => 0, 'excluded' => 0, 'target' => 3], array_slice($res['data'][1], 5, 4));
    }

    /** schooltodo_schools_list: all 조건별 보관한 시트 포함 여부 조회 */
    public function test_목록_all(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.9', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, archived_at) VALUES (10, 'jQuery', ''), (11, 'MFA', '2026-12-01 10:00:00')");
        $this->pdo->exec("INSERT INTO schooltodo_cells (sheet_id, school_id, status) VALUES (11, 1, '운영반영')");

        $active = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools'], 'body' => [], 'query' => []]
        );
        $all = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools'], 'body' => [], 'query' => ['all' => '1']]
        );

        $this->assertSame(['total' => 1, 'done' => 0], ['total' => $active['data'][0]['total'], 'done' => $active['data'][0]['done']]);
        $this->assertSame(['total' => 2, 'done' => 1], ['total' => $all['data'][0]['total'], 'done' => $all['data'][0]['done']]);
    }

    /** schooltodo_school_sheets: 시트별 status, done, note, updated_by, updated_at 조회 */
    public function test_상세_sheets(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, dev, ops, active) VALUES (1, '가대', '3.9', 'https://gadae.moodler.kr', 'https://lms.gadae.ac.kr', 1)");
        $this->pdo->exec("INSERT INTO school_access (school_id, vpn) VALUES (1, 'FortiClient')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title) VALUES (10, 'jQuery'), (11, 'MFA')");
        $this->pdo->exec("INSERT INTO schooltodo_cells (sheet_id, school_id, status, note, updated_by, updated_at) VALUES
            (10, 1, '운영반영', '3.5.1 반영', '홍길동', '2026-12-01 10:00:00')");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools', '1'], 'body' => [], 'query' => []]
        );

        $this->assertSame(200, $res['status']);
        $this->assertSame(
            ['school_id' => 1, 'name' => '가대', 'code' => 'gadae', 'ver' => '3.9', 'vpn' => 'FortiClient', 'total' => 2, 'done' => 1, 'excluded' => 0, 'target' => 2],
            array_diff_key($res['data'], ['sheets' => true])
        );
        $this->assertSame([
            ['id' => 10, 'title' => 'jQuery', 'visibility' => 'all', 'archived_at' => '', 'favorite' => false,
             'status' => '운영반영', 'stages' => ['미조치', '진행중', '개발반영', '운영반영', '해당없음'], 'done' => true,
             'note' => '3.5.1 반영', 'updated_by' => '홍길동', 'updated_at' => '2026-12-01 10:00:00'],
            ['id' => 11, 'title' => 'MFA', 'visibility' => 'all', 'archived_at' => '', 'favorite' => false,
             'status' => '미조치', 'stages' => ['미조치', '진행중', '개발반영', '운영반영', '해당없음'], 'done' => false,
             'note' => '', 'updated_by' => '', 'updated_at' => ''],
        ], $res['data']['sheets']);
    }

    /** schooltodo_school_sheets: 셀 없는 시트의 status 는 schools.created_at 이 시트 created_at 보다 늦으면 해당없음, 아니면 미조치 */
    public function test_상세_시트보다_나중에_등록된_대학(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active, created_at) VALUES (1, '가대', '4.5', 1, '2026-12-01 09:00:00')");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, created_at) VALUES
            (10, 'jQuery', '2026-11-17 10:00:00'), (11, 'MFA', '2026-12-10 10:00:00')");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools', '1'], 'body' => [], 'query' => []]
        );

        $this->assertSame(['해당없음', '미조치'], array_column($res['data']['sheets'], 'status'));
        $this->assertSame(['total' => 2, 'done' => 0, 'excluded' => 1, 'target' => 1], array_slice($res['data'], 5, 4));
    }

    /** schooltodo_school_sheets: 운영 주소가 없는 대학은 개발반영에서 done 조회 */
    public function test_상세_운영_주소_없으면_개발반영에서_완료(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, dev, ops, active) VALUES (1, '가대', '3.9', 'https://gadae.moodler.kr', '', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title) VALUES (10, 'jQuery')");
        $this->pdo->exec("INSERT INTO schooltodo_cells (sheet_id, school_id, status) VALUES (10, 1, '개발반영')");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools', '1'], 'body' => [], 'query' => []]
        );

        $this->assertSame(['미조치', '진행중', '개발반영', '해당없음'], $res['data']['sheets'][0]['stages']);
        $this->assertTrue($res['data']['sheets'][0]['done']);
        $this->assertSame(1, $res['data']['done']);
    }

    /** schooltodo_school_sheets: all 조건별 보관한 시트 포함 여부 조회 */
    public function test_상세_all(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.9', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, archived_at) VALUES (10, 'jQuery', ''), (11, 'MFA', '2026-12-01 10:00:00')");

        $active = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools', '1'], 'body' => [], 'query' => []]
        );
        $all = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools', '1'], 'body' => [], 'query' => ['all' => '1']]
        );

        $this->assertSame(['jQuery'], array_column($active['data']['sheets'], 'title'));
        $this->assertSame(['jQuery', 'MFA'], array_column($all['data']['sheets'], 'title'));
        $this->assertSame('2026-12-01 10:00:00', $all['data']['sheets'][1]['archived_at']);
    }

    /** schooltodo_school_sheets: visibility=members 시트는 명단에 든 사람에게만 조회 */
    public function test_상세_제한한_시트(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.9', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, 'jQuery', 'all', 0), (11, '제한', 'members', 0)");
        $this->pdo->exec("INSERT INTO schooltodo_sheet_viewers (sheet_id, user_id) VALUES (11, 2)");

        $member = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user2@bluesoft.co.kr', 'name' => '명단', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools', '1'], 'body' => [], 'query' => []]
        );
        $other = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 3, 'email' => 'user3@bluesoft.co.kr', 'name' => '남', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools', '1'], 'body' => [], 'query' => []]
        );

        $this->assertSame(['jQuery', '제한'], array_column($member['data']['sheets'], 'title'));
        $this->assertSame(['jQuery'], array_column($other['data']['sheets'], 'title'));
        $this->assertSame(1, $other['data']['total']);
    }

    /** schooltodo_schools_list: visibility=members 시트는 명단 밖 사람의 counts 에서 제외 */
    public function test_목록_제한한_시트(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.9', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title, visibility, created_uid) VALUES (10, 'jQuery', 'all', 0), (11, '제한', 'members', 0)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 3, 'email' => 'user3@bluesoft.co.kr', 'name' => '남', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools'], 'body' => [], 'query' => []]
        );

        $this->assertSame(1, $res['data'][0]['total']);
        $this->assertSame([10], array_column($res['data'][0]['sheets'], 'id'));
    }

    /** schooltodo_school_sheets: 즐겨찾기한 시트의 favorite 조회 */
    public function test_상세_favorite(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.9', 1)");
        $this->pdo->exec("INSERT INTO schooltodo_sheets (id, title) VALUES (10, 'jQuery'), (11, 'MFA')");
        $this->pdo->exec("INSERT INTO schooltodo_favorites (sheet_id, user_id) VALUES (11, 2)");

        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['id' => 2, 'email' => 'user2@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools', '1'], 'body' => [], 'query' => []]
        );

        $this->assertSame([false, true], array_column($res['data']['sheets'], 'favorite'));
    }

    /** schooltodo_school_sheets: 없는 대학·사용하지 않는 대학 오류 */
    public function test_상세_없는_대학_404(): void
    {
        $this->pdo->exec("INSERT INTO schools (id, name, ver, active) VALUES (1, '가대', '3.9', 0)");

        $inactive = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools', '1'], 'body' => [], 'query' => []]
        );
        $missing = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools', '99'], 'body' => [], 'query' => []]
        );

        $this->assertSame(404, $inactive['status']);
        $this->assertSame(404, $missing['status']);
    }

    /** schooltodo_route_schools: school_id 가 숫자가 아니거나 GET 이 아닌 요청 오류 */
    public function test_없는_API_404(): void
    {
        $badId = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'GET', 'seg' => ['schools', 'abc'], 'body' => [], 'query' => []]
        );
        $post = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']],
            ['method' => 'POST', 'seg' => ['schools'], 'body' => [], 'query' => []]
        );

        $this->assertSame(404, $badId['status']);
        $this->assertSame(404, $post['status']);
    }

    /** schooltodo_route_schools: identity 없는 요청 오류 */
    public function test_identity_없으면_401(): void
    {
        $res = schooltodo_handle(
            ['config' => $this->config, 'pdo' => $this->pdo, 'identity' => null],
            ['method' => 'GET', 'seg' => ['schools'], 'body' => [], 'query' => []]
        );

        $this->assertSame(401, $res['status']);
    }
}
