<?php

namespace Core\Tests;

use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../api_token.php';
require_once __DIR__ . '/../bot.php';

/**
 * 봇 계정·묶음 권한·작업 임시 토큰·호출 기록.
 * 루트 config.php 의 DB 가 운영이어도 돌도록 시험 DB 에 직접 붙는다.
 */
final class bot_test extends TestCase
{
    /** @var PDO */
    private static $pdo;
    /** @var string 테스트가 바꾼 시간대를 되돌릴 값 */
    private static $timezone;

    public static function setUpBeforeClass(): void
    {
        $cfg = require __DIR__ . '/../../config.php';
        $d = $cfg['db'];
        $d['name'] = getenv('BLUECLUSTER_TEST_DB') ?: 'slackapi_test';
        $pdo = db_connect("mysql:host={$d['host']};port={$d['port']};charset={$d['charset']}", $d['user'], $d['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ], $d['name']);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$d['name']}` CHARACTER SET {$d['charset']} COLLATE {$d['charset']}_unicode_ci");
        $pdo->exec("USE `{$d['name']}`");
        // 실제 portal_users 중 쓰는 열만 만든다
        $pdo->exec("CREATE TABLE IF NOT EXISTS `portal_users` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(60) NOT NULL,
            `email` VARCHAR(190) NOT NULL,
            `pw_hash` VARCHAR(255) NOT NULL,
            `slack_token_enc` TEXT NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_email` (`email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        portal_api_token_migrate($pdo);
        portal_bot_migrate($pdo);
        self::$pdo = $pdo;
        self::$timezone = date_default_timezone_get();
    }

    protected function setUp(): void
    {
        $pdo = self::$pdo;
        $pdo->prepare("DELETE FROM portal_users WHERE email LIKE '%@bot.test' OR email = ?")->execute([PORTAL_BOT_EMAIL]);
        $pdo->exec("DELETE FROM portal_bot");
        $pdo->exec("DELETE FROM portal_api_temp_token");
        $pdo->exec("DELETE FROM portal_api_temp_token_log");
    }

    protected function tearDown(): void
    {
        date_default_timezone_set(self::$timezone);
    }

    /**
     * HTTPS 로 보는 요청과 아닌 요청.
     * @return array[]
     */
    public static function https_servers()
    {
        return [
            'HTTPS on' => [['HTTP_HOST' => 'iworks.example.com', 'HTTPS' => 'on'], true],
            'HTTPS ON' => [['HTTP_HOST' => 'iworks.example.com', 'HTTPS' => 'ON'], true],
            'HTTPS off' => [['HTTP_HOST' => 'iworks.example.com', 'HTTPS' => 'off'], false],
            'HTTPS 빈 값' => [['HTTP_HOST' => 'iworks.example.com', 'HTTPS' => ''], false],
            'X-Forwarded-Proto https' => [['HTTP_HOST' => 'iworks.example.com', 'HTTP_X_FORWARDED_PROTO' => 'https'], true],
            'X-Forwarded-Proto HTTPS' => [['HTTP_HOST' => 'iworks.example.com', 'HTTP_X_FORWARDED_PROTO' => 'HTTPS'], true],
            'X-Forwarded-Proto http' => [['HTTP_HOST' => 'iworks.example.com', 'HTTP_X_FORWARDED_PROTO' => 'http'], false],
            'http' => [['HTTP_HOST' => 'iworks.example.com'], false],
            'HTTP_HOST 없음' => [[], false],
            'localhost' => [['HTTP_HOST' => 'localhost'], true],
            'LOCALHOST:8080' => [['HTTP_HOST' => 'LOCALHOST:8080'], true],
            '127.0.0.1:18080' => [['HTTP_HOST' => '127.0.0.1:18080'], true],
            '[::1]' => [['HTTP_HOST' => '[::1]'], true],
            '[::1]:8080' => [['HTTP_HOST' => '[::1]:8080'], true],
            'iworks.localhost' => [['HTTP_HOST' => 'iworks.localhost'], true],
            'localhost.example.com' => [['HTTP_HOST' => 'localhost.example.com'], false],
        ];
    }

    /** portal_server_is_https: HTTPS·X-Forwarded-Proto·HTTP_HOST 값별 판정 */
    #[DataProvider('https_servers')]
    public function test_server_is_https($server, $expected)
    {
        $this->assertSame($expected, portal_server_is_https($server));
    }

    /** portal_api_scope_for: 선언된 메서드의 묶음 */
    public function test_scope_for_get()
    {
        $this->assertSame('me', portal_api_scope_for(['GET' => 'me'], 'GET'));
    }

    /** portal_api_scope_for: 선언에 없는 메서드 → '' */
    public function test_scope_for_없는_메서드()
    {
        $this->assertSame('', portal_api_scope_for(['GET' => 'me'], 'POST'));
    }

    /** portal_api_scope_for: 선언 없음 → '' */
    public function test_scope_for_선언_없음()
    {
        $this->assertSame('', portal_api_scope_for([], 'GET'));
    }

    /** portal_api_deny_body: scope → 쓸 수 없는 API */
    public function test_deny_body_scope()
    {
        $this->assertSame('{"error":"이 토큰으로 쓸 수 없는 API 입니다"}', portal_api_deny_body('scope'));
    }

    /** portal_api_deny_body: expired → 만료된 토큰 */
    public function test_deny_body_expired()
    {
        $this->assertSame('{"error":"만료된 토큰입니다"}', portal_api_deny_body('expired'));
    }

    /** portal_bot_create: portal_users 행(이름·이메일·로그인 불가 pw_hash·서울 시각 created_at)과 portal_bot 행 */
    public function test_bot_create_이메일()
    {
        $pdo = self::$pdo;

        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        $st = $pdo->prepare("SELECT name, email, pw_hash, created_at FROM portal_users WHERE id = ?");
        $st->execute([$id]);
        $this->assertSame(['name' => 'ClusterAgent 봇', 'email' => 'bluecluster-bot@bot.invalid', 'pw_hash' => '!', 'created_at' => '2027-01-15 17:00:00'], $st->fetch());
        $st = $pdo->prepare("SELECT updated_by, updated_at FROM portal_bot WHERE user_id = ?");
        $st->execute([$id]);
        $this->assertSame(['updated_by' => 'admin@bot.test', 'updated_at' => '2027-01-15 17:00:00'], $st->fetch());
        $this->assertSame($id, portal_bot_user_id($pdo));
    }

    /** portal_bot_create: 묶음은 me, tasksheet.read 만 켠다 */
    public function test_bot_create_기본_묶음()
    {
        $pdo = self::$pdo;

        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        $this->assertSame(['me', 'tasksheet.read'], portal_bot_scopes($pdo, $id));
    }

    /** portal_bot_create: 이미 있으면 InvalidArgumentException */
    public function test_bot_create_두_번()
    {
        $pdo = self::$pdo;
        portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('봇 계정이 이미 있습니다');

        portal_bot_create($pdo, 'admin@bot.test', 1800000001);
    }

    /** portal_bot_create: 봇 이메일의 portal_users 행만 있고 portal_bot 행이 없어도 InvalidArgumentException */
    public function test_bot_create_이메일만_있음()
    {
        $pdo = self::$pdo;
        $pdo->prepare("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES ('옛 봇', ?, '!', '2026-11-25 09:00:00')")->execute([PORTAL_BOT_EMAIL]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('봇 계정이 이미 있습니다');

        portal_bot_create($pdo, 'admin@bot.test', 1800000000);
    }

    /** portal_bot_user_id: 봇이 없으면 null */
    public function test_bot_user_id_없음()
    {
        $this->assertNull(portal_bot_user_id(self::$pdo));
    }

    /** portal_bot_set_scopes: 묶음·바꾼 사람·서울 시각 저장 */
    public function test_bot_set_scopes_저장()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        portal_bot_set_scopes($pdo, $id, ['me', 'envhub.read'], 'other@bot.test', 1800000100);

        $this->assertSame(['envhub.read', 'me'], portal_bot_scopes($pdo, $id));
        $st = $pdo->prepare("SELECT scopes, updated_by, updated_at FROM portal_bot WHERE user_id = ?");
        $st->execute([$id]);
        $this->assertSame(['scopes' => 'envhub.read,me', 'updated_by' => 'other@bot.test', 'updated_at' => '2027-01-15 17:01:40'], $st->fetch());
    }

    /** portal_bot_set_scopes: 없는 이름 → InvalidArgumentException */
    public function test_bot_set_scopes_없는_이름()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('없는 묶음: deploy');

        portal_bot_set_scopes($pdo, $id, ['me', 'deploy'], 'admin@bot.test', 1800000100);
    }

    /** portal_bot_set_scopes: 겹친 이름은 하나로, 정렬해 저장 */
    public function test_bot_set_scopes_겹침()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        portal_bot_set_scopes($pdo, $id, ['tasksheet.read', 'me', 'tasksheet.read'], 'admin@bot.test', 1800000100);

        $this->assertSame(['me', 'tasksheet.read'], portal_bot_scopes($pdo, $id));
        $st = $pdo->prepare("SELECT scopes FROM portal_bot WHERE user_id = ?");
        $st->execute([$id]);
        $this->assertSame('me,tasksheet.read', $st->fetchColumn());
    }

    /** portal_bot_set_scopes: 빈 목록 → scopes '', 묶음 없음 */
    public function test_bot_set_scopes_빈_목록()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        portal_bot_set_scopes($pdo, $id, [], 'admin@bot.test', 1800000100);

        $this->assertSame([], portal_bot_scopes($pdo, $id));
        $st = $pdo->prepare("SELECT scopes FROM portal_bot WHERE user_id = ?");
        $st->execute([$id]);
        $this->assertSame('', $st->fetchColumn());
    }

    /** portal_api_temp_token_issue: iwk_ + 16진수 64자, 행에 해시·서울 시각 created_at·expires_at */
    public function test_temp_token_issue_형식()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        $token = portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 43200, 1800000000);

        $this->assertMatchesRegularExpression('/^iwk_[0-9a-f]{64}$/', $token);
        $st = $pdo->prepare("SELECT user_id, token_hash, created_at, expires_at FROM portal_api_temp_token WHERE ref = ?");
        $st->execute(['bluecluster:job1']);
        $this->assertSame([
            'user_id' => $id,
            'token_hash' => hash('sha256', $token),
            'created_at' => '2027-01-15 17:00:00',
            'expires_at' => '2027-01-16 05:00:00',
        ], $st->fetch());
    }

    /** portal_api_temp_token_issue: ref 가 비면 InvalidArgumentException */
    public function test_temp_token_issue_빈_ref()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        $this->expectException(InvalidArgumentException::class);

        portal_api_temp_token_issue($pdo, $id, '', 43200, 1800000000);
    }

    /** portal_api_temp_token_get: 만료 전 → 발급한 원문 */
    public function test_temp_token_get_유효()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 100, 1800000000);

        $this->assertSame($token, portal_api_temp_token_get($pdo, 'bluecluster:job1', 1800000099));
    }

    /** portal_api_temp_token_get: 만료 시각이 되면 '' */
    public function test_temp_token_get_만료()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 100, 1800000000);

        $this->assertSame('', portal_api_temp_token_get($pdo, 'bluecluster:job1', 1800000100));
    }

    /** portal_api_temp_token_get·portal_bot_resolve: UTC 프로세스에서 발급, 서울 프로세스에서 검사해도 TTL 그대로 */
    public function test_temp_token_시간대_UTC_발급_서울_검사()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        date_default_timezone_set('UTC');
        $token = portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 100, 1800000000);

        date_default_timezone_set('Asia/Seoul');

        $this->assertSame($token, portal_api_temp_token_get($pdo, 'bluecluster:job1', 1800000099));
        $this->assertSame('ok', portal_bot_resolve($pdo, $token, 'GET', ['GET' => 'me'], 1800000099)['result']);
        $this->assertSame('expired', portal_bot_resolve($pdo, $token, 'GET', ['GET' => 'me'], 1800000100)['result']);
    }

    /** portal_api_temp_token_get·portal_bot_resolve: 서울 프로세스에서 발급, UTC 프로세스에서 검사해도 TTL 그대로 */
    public function test_temp_token_시간대_서울_발급_UTC_검사()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        date_default_timezone_set('Asia/Seoul');
        $token = portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 100, 1800000000);

        date_default_timezone_set('UTC');

        $this->assertSame($token, portal_api_temp_token_get($pdo, 'bluecluster:job1', 1800000099));
        $this->assertSame('ok', portal_bot_resolve($pdo, $token, 'GET', ['GET' => 'me'], 1800000099)['result']);
        $this->assertSame('expired', portal_bot_resolve($pdo, $token, 'GET', ['GET' => 'me'], 1800000100)['result']);
    }

    /** portal_api_temp_token_issue: 같은 ref 로 다시 발급하면 그 행을 새 값으로, 옛 값은 무효 */
    public function test_temp_token_issue_다시()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $old = portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 100, 1800000000);

        $new = portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 100, 1800000200);

        $this->assertNotSame($old, $new);
        $this->assertSame($new, portal_api_temp_token_get($pdo, 'bluecluster:job1', 1800000250));
        $st = $pdo->prepare("SELECT COUNT(*) FROM portal_api_temp_token WHERE ref = ?");
        $st->execute(['bluecluster:job1']);
        $this->assertSame(1, (int)$st->fetchColumn());
        $this->assertNull(portal_bot_resolve($pdo, $old, 'GET', ['GET' => 'me'], 1800000250));
    }

    /** portal_api_temp_token_delete: 지우면 get '', exists false */
    public function test_temp_token_delete()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 100, 1800000000);

        portal_api_temp_token_delete($pdo, 'bluecluster:job1');

        $this->assertSame('', portal_api_temp_token_get($pdo, 'bluecluster:job1', 1800000050));
        $this->assertFalse(portal_api_temp_token_exists($pdo, 'bluecluster:job1'));
    }

    /** portal_api_temp_token_exists: 만료된 행도 true */
    public function test_temp_token_exists_만료()
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 100, 1000000000);

        $this->assertSame('', portal_api_temp_token_get($pdo, 'bluecluster:job1', 1800000000));
        $this->assertTrue(portal_api_temp_token_exists($pdo, 'bluecluster:job1'));
    }

    /** portal_api_temp_token_exists: 행이 없으면 false */
    public function test_temp_token_exists_없음()
    {
        $this->assertFalse(portal_api_temp_token_exists(self::$pdo, 'bluecluster:job1'));
    }

    /** portal_token_lookup: 개인 토큰은 선언·메서드를 보지 않고 portal_users 행 그대로 */
    public function test_lookup_개인_토큰_선언_무시()
    {
        $pdo = self::$pdo;
        $pdo->exec("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES ('홍길동', 'a@bot.test', 'x', '2026-11-25 09:00:00')");
        $uid = (int)$pdo->lastInsertId();
        $token = portal_api_token_ensure($pdo, $uid);

        $found = portal_token_lookup($pdo, $token, 'POST', [], '203.0.113.7', 1800000000);

        $st = $pdo->prepare("SELECT * FROM portal_users WHERE id = ?");
        $st->execute([$uid]);
        $this->assertSame(['user' => $st->fetch(), 'temp' => null], $found);
    }

    /** portal_token_lookup: 개인 토큰은 선언된 묶음이 있어도 temp null */
    public function test_lookup_개인_토큰_temp_없음()
    {
        $pdo = self::$pdo;
        $pdo->exec("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES ('홍길동', 'a@bot.test', 'x', '2026-11-25 09:00:00')");
        $uid = (int)$pdo->lastInsertId();
        $token = portal_api_token_ensure($pdo, $uid);

        $found = portal_token_lookup($pdo, $token, 'GET', ['GET' => 'me'], '203.0.113.7', 1800000000);

        $this->assertSame('a@bot.test', $found['user']['email']);
        $this->assertNull($found['temp']);
    }

    /** portal_token_lookup: 개인 토큰 처음 쓰면 last_used_at·last_used_ip 기록 */
    public function test_lookup_개인_토큰_last_used_처음()
    {
        $pdo = self::$pdo;
        $pdo->exec("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES ('홍길동', 'a@bot.test', 'x', '2026-11-25 09:00:00')");
        $uid = (int)$pdo->lastInsertId();
        $token = portal_api_token_ensure($pdo, $uid);

        $before = time();
        portal_token_lookup($pdo, $token, 'GET', [], '203.0.113.7', 1800000000);

        $have = portal_api_token_get($pdo, $uid);
        $this->assertSame('203.0.113.7', $have['last_used_ip']);
        $this->assertGreaterThanOrEqual($before, strtotime($have['last_used_at']));
    }

    /** portal_token_lookup: 개인 토큰 마지막 사용이 1분 안이면 고치지 않음 */
    public function test_lookup_개인_토큰_last_used_1분_안()
    {
        $pdo = self::$pdo;
        $pdo->exec("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES ('홍길동', 'a@bot.test', 'x', '2026-11-25 09:00:00')");
        $uid = (int)$pdo->lastInsertId();
        $token = portal_api_token_ensure($pdo, $uid);
        $used = date('Y-m-d H:i:s', time() - 30);
        $pdo->prepare("UPDATE portal_api_token SET last_used_at = ?, last_used_ip = '198.51.100.1' WHERE user_id = ?")->execute([$used, $uid]);

        portal_token_lookup($pdo, $token, 'GET', [], '203.0.113.7', 1800000000);

        $have = portal_api_token_get($pdo, $uid);
        $this->assertSame([$used, '198.51.100.1'], [$have['last_used_at'], $have['last_used_ip']]);
    }

    /** portal_token_lookup: 개인 토큰 마지막 사용이 1분 지났으면 새로 기록 */
    public function test_lookup_개인_토큰_last_used_1분_지남()
    {
        $pdo = self::$pdo;
        $pdo->exec("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES ('홍길동', 'a@bot.test', 'x', '2026-11-25 09:00:00')");
        $uid = (int)$pdo->lastInsertId();
        $token = portal_api_token_ensure($pdo, $uid);
        $used = date('Y-m-d H:i:s', time() - 120);
        $pdo->prepare("UPDATE portal_api_token SET last_used_at = ?, last_used_ip = '198.51.100.1' WHERE user_id = ?")->execute([$used, $uid]);

        portal_token_lookup($pdo, $token, 'GET', [], '203.0.113.7', 1800000000);

        $have = portal_api_token_get($pdo, $uid);
        $this->assertSame('203.0.113.7', $have['last_used_ip']);
        $this->assertGreaterThan(strtotime($used), strtotime($have['last_used_at']));
    }

    /** portal_token_lookup: iwk_ 형식이 아니면 두 표 어디에 해시가 있어도 user·temp null */
    public function test_lookup_형식_아님()
    {
        $pdo = self::$pdo;
        $pdo->exec("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES ('홍길동', 'a@bot.test', 'x', '2026-11-25 09:00:00')");
        $uid = (int)$pdo->lastInsertId();
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        // 형식을 안 보고 찾으면 걸리도록 'abc123' 의 해시를 넣어 둔다
        $pdo->prepare("INSERT INTO portal_api_token (user_id, token_hash, token_enc, created_at) VALUES (?, ?, 'x', '2026-11-25 09:00:00')")
            ->execute([$uid, hash('sha256', 'abc123')]);
        $pdo->prepare("INSERT INTO portal_api_temp_token (user_id, ref, token_hash, token_enc, created_at, expires_at) VALUES (?, 'bluecluster:job1', ?, 'x', '2026-11-25 09:00:00', '2099-01-01 00:00:00')")
            ->execute([$bot, hash('sha256', 'abc123')]);

        $this->assertSame(['user' => null, 'temp' => null], portal_token_lookup($pdo, 'abc123', 'GET', ['GET' => 'me'], '203.0.113.7', 1800000000));
        $this->assertSame(['user' => null, 'temp' => null], portal_token_lookup($pdo, '', 'GET', ['GET' => 'me'], '203.0.113.7', 1800000000));
    }

    /** portal_token_lookup: 임시 토큰 + 선언된 묶음이 봇에 켜져 있으면 봇 행, result ok */
    public function test_lookup_임시_토큰_허용()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', ['GET' => 'me'], '203.0.113.7', 1800000050);

        $st = $pdo->prepare("SELECT * FROM portal_users WHERE id = ?");
        $st->execute([$bot]);
        $row = $st->fetch();
        $this->assertSame([
            'user' => $row,
            'temp' => ['user' => $row, 'user_id' => $bot, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'],
        ], $found);
    }

    /** portal_token_lookup: 임시 토큰 + tasksheet.read 선언(기본으로 켜짐) → result ok */
    public function test_lookup_임시_토큰_tasksheet_read()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', ['GET' => 'tasksheet.read'], '203.0.113.7', 1800000050);

        $this->assertSame($bot, (int)$found['user']['id']);
        $this->assertSame(['tasksheet.read', 'ok'], [$found['temp']['scope'], $found['temp']['result']]);
    }

    /** portal_token_lookup: 임시 토큰 + envhub.read 를 켠 봇 → result ok */
    public function test_lookup_임시_토큰_envhub_켬()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        portal_bot_set_scopes($pdo, $bot, ['envhub.read'], 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', ['GET' => 'envhub.read'], '203.0.113.7', 1800000050);

        $this->assertSame($bot, (int)$found['user']['id']);
        $this->assertSame(['envhub.read', 'ok'], [$found['temp']['scope'], $found['temp']['result']]);
    }

    /** portal_token_lookup: 임시 토큰 + 선언 없는 진입점 → result scope, user null */
    public function test_lookup_임시_토큰_선언_없음()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', [], '203.0.113.7', 1800000050);

        $this->assertNull($found['user']);
        $this->assertSame(['', 'scope'], [$found['temp']['scope'], $found['temp']['result']]);
    }

    /** portal_token_lookup: 임시 토큰 + 선언에 없는 메서드 → result scope, user null */
    public function test_lookup_임시_토큰_메서드_없음()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'PUT', ['GET' => 'me'], '203.0.113.7', 1800000050);

        $this->assertNull($found['user']);
        $this->assertSame(['', 'scope'], [$found['temp']['scope'], $found['temp']['result']]);
    }

    /** portal_token_lookup: 임시 토큰 + 봇에 꺼진 묶음(envhub.read) → result scope, user null */
    public function test_lookup_임시_토큰_묶음_꺼짐()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', ['GET' => 'envhub.read'], '203.0.113.7', 1800000050);

        $this->assertNull($found['user']);
        $this->assertSame(['envhub.read', 'scope'], [$found['temp']['scope'], $found['temp']['result']]);
    }

    /** portal_token_lookup: 묶음을 모두 끈 봇의 임시 토큰 + me 선언 → result scope, user null */
    public function test_lookup_임시_토큰_묶음_비움()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        portal_bot_set_scopes($pdo, $bot, [], 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', ['GET' => 'me'], '203.0.113.7', 1800000050);

        $this->assertNull($found['user']);
        $this->assertSame(['me', 'scope'], [$found['temp']['scope'], $found['temp']['result']]);
    }

    /** portal_token_lookup: 임시 토큰 만료 시각이 되면 result expired, user null */
    public function test_lookup_임시_토큰_만료()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', ['GET' => 'me'], '203.0.113.7', 1800000100);

        $this->assertNull($found['user']);
        $this->assertSame(['me', 'expired'], [$found['temp']['scope'], $found['temp']['result']]);
    }

    /** portal_token_lookup: 만료가 선언 없음보다 먼저 → result expired */
    public function test_lookup_임시_토큰_만료_선언_없음()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', [], '203.0.113.7', 1800000100);

        $this->assertNull($found['user']);
        $this->assertSame('expired', $found['temp']['result']);
    }

    /** portal_token_lookup: 봇이 아닌 사람에게 발급된 임시 토큰은 묶음이 없어 result scope, user null */
    public function test_lookup_임시_토큰_거절_user()
    {
        $pdo = self::$pdo;
        $pdo->exec("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES ('홍길동', 'a@bot.test', 'x', '2026-11-25 09:00:00')");
        $uid = (int)$pdo->lastInsertId();
        $token = portal_api_temp_token_issue($pdo, $uid, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', ['GET' => 'me'], '203.0.113.7', 1800000050);

        $this->assertNull($found['user']);
        $this->assertSame([$uid, 'me', 'scope'], [$found['temp']['user_id'], $found['temp']['scope'], $found['temp']['result']]);
    }

    /** portal_token_lookup: 어느 표에도 없는 iwk_ 토큰 → user·temp null */
    public function test_lookup_모르는_토큰()
    {
        $this->assertSame(['user' => null, 'temp' => null], portal_token_lookup(self::$pdo, 'iwk_' . str_repeat('0', 64), 'GET', ['GET' => 'me'], '203.0.113.7', 1800000000));
    }

    /** portal_token_decide: Bearer 없음 → user null, deny '', DB 를 열지 않음 */
    public function test_decide_토큰_없음()
    {
        $decided = portal_token_decide(fn() => $this->fail('DB 를 열면 안 됩니다'), '', ['HTTP_HOST' => 'iworks.example.com', 'HTTPS' => 'on'], ['GET' => 'me'], 1800000000);

        $this->assertSame(['user' => null, 'deny' => ''], $decided);
    }

    /** portal_token_decide: HTTPS 아님 → 맞는 개인 토큰도 user null, deny '', DB 를 열지 않고 last_used_at 그대로 */
    public function test_decide_http_거절()
    {
        $pdo = self::$pdo;
        $pdo->exec("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES ('홍길동', 'a@bot.test', 'x', '2026-11-25 09:00:00')");
        $uid = (int)$pdo->lastInsertId();
        $token = portal_api_token_ensure($pdo, $uid);

        $decided = portal_token_decide(fn() => $this->fail('DB 를 열면 안 됩니다'), $token, ['HTTP_HOST' => 'iworks.example.com', 'REQUEST_METHOD' => 'GET'], ['GET' => 'me'], 1800000000);

        $this->assertSame(['user' => null, 'deny' => ''], $decided);
        $this->assertNull(portal_api_token_get($pdo, $uid)['last_used_at']);
    }

    /** portal_token_decide: 개인 토큰 + 선언 없는 POST → portal_users 행 그대로, deny '', 호출 기록 없음 */
    public function test_decide_개인_토큰()
    {
        $pdo = self::$pdo;
        $pdo->exec("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES ('홍길동', 'a@bot.test', 'x', '2026-11-25 09:00:00')");
        $uid = (int)$pdo->lastInsertId();
        $token = portal_api_token_ensure($pdo, $uid);

        $decided = portal_token_decide(fn() => $pdo, $token, ['HTTP_HOST' => 'iworks.example.com', 'HTTPS' => 'on', 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/api/deploy.php', 'REMOTE_ADDR' => '203.0.113.7'], [], 1800000000);

        $st = $pdo->prepare("SELECT * FROM portal_users WHERE id = ?");
        $st->execute([$uid]);
        $this->assertSame(['user' => $st->fetch(), 'deny' => ''], $decided);
        $this->assertSame('203.0.113.7', portal_api_token_get($pdo, $uid)['last_used_ip']);
        $this->assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM portal_api_temp_token_log")->fetchColumn());
    }

    /** portal_token_decide: 모르는 iwk_ 토큰 → user null, deny '', 호출 기록 없음 */
    public function test_decide_모르는_토큰()
    {
        $pdo = self::$pdo;

        $decided = portal_token_decide(fn() => $pdo, 'iwk_' . str_repeat('0', 64), ['HTTP_HOST' => 'iworks.example.com', 'HTTPS' => 'on', 'REQUEST_METHOD' => 'GET'], ['GET' => 'me'], 1800000000);

        $this->assertSame(['user' => null, 'deny' => ''], $decided);
        $this->assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM portal_api_temp_token_log")->fetchColumn());
    }

    /** portal_token_decide: 임시 토큰 허용 → 봇 행, deny '', 호출 기록 한 줄(method·path·scope·result·ip·created_at) */
    public function test_decide_임시_토큰_허용()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $decided = portal_token_decide(fn() => $pdo, $token, ['HTTP_HOST' => 'iworks.example.com', 'HTTPS' => 'on', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/me.php', 'REMOTE_ADDR' => '203.0.113.7'], ['GET' => 'me'], 1800000050);

        $this->assertSame([$bot, ''], [(int)$decided['user']['id'], $decided['deny']]);
        $rows = portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10);
        unset($rows[0]['id']);
        $this->assertSame([[
            'ref' => 'bluecluster:job1',
            'user_id' => $bot,
            'method' => 'GET',
            'path' => '/api/me.php',
            'scope' => 'me',
            'result' => 'ok',
            'ip' => '203.0.113.7',
            'created_at' => '2027-01-15 17:00:50',
        ]], $rows);
    }

    /** portal_token_decide: REQUEST_METHOD 없음 → GET 으로 보고 허용, REQUEST_URI·REMOTE_ADDR 없으면 path·ip '' */
    public function test_decide_메서드_기본_get()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $decided = portal_token_decide(fn() => $pdo, $token, ['HTTP_HOST' => 'iworks.example.com', 'HTTPS' => 'on'], ['GET' => 'me'], 1800000050);

        $this->assertSame([$bot, ''], [(int)$decided['user']['id'], $decided['deny']]);
        $rows = portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10);
        $this->assertSame([['GET', '', '', 'ok']], array_map(fn($r) => [$r['method'], $r['path'], $r['ip'], $r['result']], $rows));
    }

    /** portal_token_decide: 임시 토큰 + 선언 없는 진입점 → user null, deny scope, 호출 기록 한 줄 */
    public function test_decide_임시_토큰_scope()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $decided = portal_token_decide(fn() => $pdo, $token, ['HTTP_HOST' => 'iworks.example.com', 'HTTPS' => 'on', 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/api/deploy.php', 'REMOTE_ADDR' => '203.0.113.7'], [], 1800000050);

        $this->assertSame(['user' => null, 'deny' => 'scope'], $decided);
        $rows = portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10);
        $this->assertSame([['POST', '/api/deploy.php', '', 'scope']], array_map(fn($r) => [$r['method'], $r['path'], $r['scope'], $r['result']], $rows));
    }

    /** portal_token_decide: 만료된 임시 토큰 → user null, deny expired, 호출 기록 한 줄 */
    public function test_decide_임시_토큰_expired()
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $decided = portal_token_decide(fn() => $pdo, $token, ['HTTP_HOST' => 'iworks.example.com', 'HTTPS' => 'on', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/me.php', 'REMOTE_ADDR' => '203.0.113.7'], ['GET' => 'me'], 1800000100);

        $this->assertSame(['user' => null, 'deny' => 'expired'], $decided);
        $this->assertSame(['expired'], array_column(portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10), 'result'));
    }

    /** portal_api_temp_token_log: 한 줄의 열 값, 여러 바이트 글자 path 는 앞 255자 */
    public function test_log_열()
    {
        $pdo = self::$pdo;

        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/api/me.php?q=' . str_repeat('가', 300), '203.0.113.7', 1800000000);

        $rows = portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10);
        unset($rows[0]['id']);
        $this->assertSame([[
            'ref' => 'bluecluster:job1',
            'user_id' => 7,
            'method' => 'GET',
            'path' => '/api/me.php?q=' . str_repeat('가', 241),
            'scope' => 'me',
            'result' => 'ok',
            'ip' => '203.0.113.7',
            'created_at' => '2027-01-15 17:00:00',
        ]], $rows);
    }

    /** portal_api_temp_token_log: UTF-8 이 아닌 바이트가 섞인 path 도 기록 */
    public function test_log_path_잘못된_utf8()
    {
        $pdo = self::$pdo;

        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => '', 'result' => 'scope'], 'GET', "/api/x.php?q=\xff\xfe", '203.0.113.7', 1800000000);

        $this->assertSame(['/api/x.php?q=??'], array_column(portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10), 'path'));
    }

    /** portal_api_temp_token_log_list: 그 ref 의 줄만 */
    public function test_log_list_ref_만()
    {
        $pdo = self::$pdo;
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/api/me.php', '203.0.113.7', 1800000000);
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job2', 'scope' => '', 'result' => 'scope'], 'GET', '/api/deploy.php', '203.0.113.7', 1800000001);

        $rows = portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10);

        $this->assertSame([['bluecluster:job1', '/api/me.php']], array_map(fn($r) => [$r['ref'], $r['path']], $rows));
    }

    /** portal_api_temp_token_log_list: 최신 줄이 먼저 */
    public function test_log_list_최신_먼저()
    {
        $pdo = self::$pdo;
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/first', '203.0.113.7', 1800000000);
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/second', '203.0.113.7', 1800000000);

        $rows = portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10);

        $this->assertSame(['/second', '/first'], array_column($rows, 'path'));
    }

    /** portal_api_temp_token_log_list: limit 만큼 최신 줄 */
    public function test_log_list_limit()
    {
        $pdo = self::$pdo;
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/first', '203.0.113.7', 1800000000);
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/second', '203.0.113.7', 1800000001);
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/third', '203.0.113.7', 1800000002);

        $rows = portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 2);

        $this->assertSame(['/third', '/second'], array_column($rows, 'path'));
    }
}
