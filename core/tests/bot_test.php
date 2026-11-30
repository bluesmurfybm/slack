<?php

namespace Core\Tests;

use InvalidArgumentException;
use PDO;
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
    }

    protected function setUp(): void
    {
        $pdo = self::$pdo;
        $pdo->prepare("DELETE FROM portal_users WHERE email LIKE '%@bot.test' OR email = ?")->execute([PORTAL_BOT_EMAIL]);
        $pdo->exec("DELETE FROM portal_bot");
        $pdo->exec("DELETE FROM portal_api_temp_token");
        $pdo->exec("DELETE FROM portal_api_temp_token_log");
    }

    /** portal_api_scope_for: 선언된 메서드의 묶음 */
    public function test_scope_for_get(): void
    {
        $this->assertSame('me', portal_api_scope_for(['GET' => 'me'], 'GET'));
    }

    /** portal_api_scope_for: 선언에 없는 메서드 → '' */
    public function test_scope_for_없는_메서드(): void
    {
        $this->assertSame('', portal_api_scope_for(['GET' => 'me'], 'POST'));
    }

    /** portal_api_scope_for: 선언 없음 → '' */
    public function test_scope_for_선언_없음(): void
    {
        $this->assertSame('', portal_api_scope_for([], 'GET'));
    }

    /** portal_bot_create: portal_users 행(이름·이메일·로그인 불가 pw_hash)과 portal_bot 행 */
    public function test_bot_create_이메일(): void
    {
        $pdo = self::$pdo;

        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        $st = $pdo->prepare("SELECT name, email, pw_hash FROM portal_users WHERE id = ?");
        $st->execute([$id]);
        $this->assertSame(['name' => 'ClusterAgent 봇', 'email' => 'bluecluster-bot@bot.invalid', 'pw_hash' => '!'], $st->fetch());
        $st = $pdo->prepare("SELECT updated_by, updated_at FROM portal_bot WHERE user_id = ?");
        $st->execute([$id]);
        $this->assertSame(['updated_by' => 'admin@bot.test', 'updated_at' => date('Y-m-d H:i:s', 1800000000)], $st->fetch());
        $this->assertSame($id, portal_bot_user_id($pdo));
    }

    /** portal_bot_create: 묶음은 me, tasksheet.read 만 켠다 */
    public function test_bot_create_기본_묶음(): void
    {
        $pdo = self::$pdo;

        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        $this->assertSame(['me', 'tasksheet.read'], portal_bot_scopes($pdo, $id));
    }

    /** portal_bot_create: 이미 있으면 InvalidArgumentException */
    public function test_bot_create_두_번(): void
    {
        $pdo = self::$pdo;
        portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('봇 계정이 이미 있습니다');

        portal_bot_create($pdo, 'admin@bot.test', 1800000001);
    }

    /** portal_bot_user_id: 봇이 없으면 null */
    public function test_bot_user_id_없음(): void
    {
        $this->assertNull(portal_bot_user_id(self::$pdo));
    }

    /** portal_bot_set_scopes: 묶음·바꾼 사람·시각 저장 */
    public function test_bot_set_scopes_저장(): void
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        portal_bot_set_scopes($pdo, $id, ['me', 'envhub.read'], 'other@bot.test', 1800000100);

        $this->assertSame(['envhub.read', 'me'], portal_bot_scopes($pdo, $id));
        $st = $pdo->prepare("SELECT scopes, updated_by, updated_at FROM portal_bot WHERE user_id = ?");
        $st->execute([$id]);
        $this->assertSame(['scopes' => 'envhub.read,me', 'updated_by' => 'other@bot.test', 'updated_at' => date('Y-m-d H:i:s', 1800000100)], $st->fetch());
    }

    /** portal_bot_set_scopes: 없는 이름 → InvalidArgumentException */
    public function test_bot_set_scopes_없는_이름(): void
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('없는 묶음: deploy');

        portal_bot_set_scopes($pdo, $id, ['me', 'deploy'], 'admin@bot.test', 1800000100);
    }

    /** portal_bot_set_scopes: 겹친 이름은 하나로, 정렬해 저장 */
    public function test_bot_set_scopes_겹침(): void
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        portal_bot_set_scopes($pdo, $id, ['tasksheet.read', 'me', 'tasksheet.read'], 'admin@bot.test', 1800000100);

        $this->assertSame(['me', 'tasksheet.read'], portal_bot_scopes($pdo, $id));
        $st = $pdo->prepare("SELECT scopes FROM portal_bot WHERE user_id = ?");
        $st->execute([$id]);
        $this->assertSame('me,tasksheet.read', $st->fetchColumn());
    }

    /** portal_api_temp_token_issue: iwk_ + 16진수 64자, 행에 해시·만료 */
    public function test_temp_token_issue_형식(): void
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
            'created_at' => date('Y-m-d H:i:s', 1800000000),
            'expires_at' => date('Y-m-d H:i:s', 1800043200),
        ], $st->fetch());
    }

    /** portal_api_temp_token_issue: ref 가 비면 InvalidArgumentException */
    public function test_temp_token_issue_빈_ref(): void
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);

        $this->expectException(InvalidArgumentException::class);

        portal_api_temp_token_issue($pdo, $id, '', 43200, 1800000000);
    }

    /** portal_api_temp_token_get: 만료 전 → 발급한 원문 */
    public function test_temp_token_get_유효(): void
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 100, 1800000000);

        $this->assertSame($token, portal_api_temp_token_get($pdo, 'bluecluster:job1', 1800000099));
    }

    /** portal_api_temp_token_get: 만료 시각이 되면 '' */
    public function test_temp_token_get_만료(): void
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 100, 1800000000);

        $this->assertSame('', portal_api_temp_token_get($pdo, 'bluecluster:job1', 1800000100));
    }

    /** portal_api_temp_token_issue: 같은 ref 로 다시 발급하면 그 행을 새 값으로, 옛 값은 무효 */
    public function test_temp_token_issue_다시(): void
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
    public function test_temp_token_delete(): void
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 100, 1800000000);

        portal_api_temp_token_delete($pdo, 'bluecluster:job1');

        $this->assertSame('', portal_api_temp_token_get($pdo, 'bluecluster:job1', 1800000050));
        $this->assertFalse(portal_api_temp_token_exists($pdo, 'bluecluster:job1'));
    }

    /** portal_api_temp_token_exists: 만료된 행도 true */
    public function test_temp_token_exists_만료(): void
    {
        $pdo = self::$pdo;
        $id = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        portal_api_temp_token_issue($pdo, $id, 'bluecluster:job1', 100, 1000000000);

        $this->assertSame('', portal_api_temp_token_get($pdo, 'bluecluster:job1', 1800000000));
        $this->assertTrue(portal_api_temp_token_exists($pdo, 'bluecluster:job1'));
    }

    /** portal_api_temp_token_exists: 행이 없으면 false */
    public function test_temp_token_exists_없음(): void
    {
        $this->assertFalse(portal_api_temp_token_exists(self::$pdo, 'bluecluster:job1'));
    }

    /** portal_token_lookup: 개인 토큰은 선언·메서드를 보지 않고 portal_users 행 그대로 */
    public function test_lookup_개인_토큰_선언_무시(): void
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

    /** portal_token_lookup: 개인 토큰은 temp null, 호출 기록 없음 */
    public function test_lookup_개인_토큰_temp_없음(): void
    {
        $pdo = self::$pdo;
        $pdo->exec("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES ('홍길동', 'a@bot.test', 'x', '2026-11-25 09:00:00')");
        $uid = (int)$pdo->lastInsertId();
        $token = portal_api_token_ensure($pdo, $uid);

        $found = portal_token_lookup($pdo, $token, 'GET', ['GET' => 'me'], '203.0.113.7', 1800000000);

        $this->assertSame('a@bot.test', $found['user']['email']);
        $this->assertNull($found['temp']);
        $this->assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM portal_api_temp_token_log")->fetchColumn());
    }

    /** portal_token_lookup: 개인 토큰 처음 쓰면 last_used_at·last_used_ip 기록 */
    public function test_lookup_개인_토큰_last_used_처음(): void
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
    public function test_lookup_개인_토큰_last_used_1분_안(): void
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
    public function test_lookup_개인_토큰_last_used_1분_지남(): void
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
    public function test_lookup_형식_아님(): void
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
    public function test_lookup_임시_토큰_허용(): void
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

    /** portal_token_lookup: 임시 토큰 + 선언 없는 진입점 → result scope, user null */
    public function test_lookup_임시_토큰_선언_없음(): void
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', [], '203.0.113.7', 1800000050);

        $this->assertNull($found['user']);
        $this->assertSame(['', 'scope'], [$found['temp']['scope'], $found['temp']['result']]);
    }

    /** portal_token_lookup: 임시 토큰 + 선언에 없는 메서드 → result scope, user null */
    public function test_lookup_임시_토큰_메서드_없음(): void
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'PUT', ['GET' => 'me'], '203.0.113.7', 1800000050);

        $this->assertNull($found['user']);
        $this->assertSame(['', 'scope'], [$found['temp']['scope'], $found['temp']['result']]);
    }

    /** portal_token_lookup: 임시 토큰 + 봇에 꺼진 묶음(envhub.read) → result scope, user null */
    public function test_lookup_임시_토큰_묶음_꺼짐(): void
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', ['GET' => 'envhub.read'], '203.0.113.7', 1800000050);

        $this->assertNull($found['user']);
        $this->assertSame(['envhub.read', 'scope'], [$found['temp']['scope'], $found['temp']['result']]);
    }

    /** portal_token_lookup: 임시 토큰 만료 시각이 되면 result expired, user null */
    public function test_lookup_임시_토큰_만료(): void
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', ['GET' => 'me'], '203.0.113.7', 1800000100);

        $this->assertNull($found['user']);
        $this->assertSame(['me', 'expired'], [$found['temp']['scope'], $found['temp']['result']]);
    }

    /** portal_token_lookup: 만료가 선언 없음보다 먼저 → result expired */
    public function test_lookup_임시_토큰_만료_선언_없음(): void
    {
        $pdo = self::$pdo;
        $bot = portal_bot_create($pdo, 'admin@bot.test', 1800000000);
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 100, 1800000000);

        $found = portal_token_lookup($pdo, $token, 'GET', [], '203.0.113.7', 1800000100);

        $this->assertNull($found['user']);
        $this->assertSame('expired', $found['temp']['result']);
    }

    /** portal_token_lookup: 봇이 아닌 사람에게 발급된 임시 토큰은 묶음이 없어 result scope, user null */
    public function test_lookup_임시_토큰_거절_user(): void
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
    public function test_lookup_모르는_토큰(): void
    {
        $this->assertSame(['user' => null, 'temp' => null], portal_token_lookup(self::$pdo, 'iwk_' . str_repeat('0', 64), 'GET', ['GET' => 'me'], '203.0.113.7', 1800000000));
    }

    /** portal_api_temp_token_log: 한 줄의 열 값, path 는 앞 255자 */
    public function test_log_열(): void
    {
        $pdo = self::$pdo;

        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/api/me.php?x=' . str_repeat('a', 300), '203.0.113.7', 1800000000);

        $rows = portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10);
        unset($rows[0]['id']);
        $this->assertSame([[
            'ref' => 'bluecluster:job1',
            'user_id' => 7,
            'method' => 'GET',
            'path' => substr('/api/me.php?x=' . str_repeat('a', 300), 0, 255),
            'scope' => 'me',
            'result' => 'ok',
            'ip' => '203.0.113.7',
            'created_at' => date('Y-m-d H:i:s', 1800000000),
        ]], $rows);
    }

    /** portal_api_temp_token_log_list: 그 ref 의 줄만 */
    public function test_log_list_ref_만(): void
    {
        $pdo = self::$pdo;
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/api/me.php', '203.0.113.7', 1800000000);
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job2', 'scope' => '', 'result' => 'scope'], 'GET', '/api/deploy.php', '203.0.113.7', 1800000001);

        $rows = portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10);

        $this->assertSame([['bluecluster:job1', '/api/me.php']], array_map(fn($r) => [$r['ref'], $r['path']], $rows));
    }

    /** portal_api_temp_token_log_list: 최신 줄이 먼저 */
    public function test_log_list_최신_먼저(): void
    {
        $pdo = self::$pdo;
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/first', '203.0.113.7', 1800000000);
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/second', '203.0.113.7', 1800000000);

        $rows = portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10);

        $this->assertSame(['/second', '/first'], array_column($rows, 'path'));
    }

    /** portal_api_temp_token_log_list: limit 만큼 최신 줄 */
    public function test_log_list_limit(): void
    {
        $pdo = self::$pdo;
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/first', '203.0.113.7', 1800000000);
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/second', '203.0.113.7', 1800000001);
        portal_api_temp_token_log($pdo, ['user' => null, 'user_id' => 7, 'ref' => 'bluecluster:job1', 'scope' => 'me', 'result' => 'ok'], 'GET', '/third', '203.0.113.7', 1800000002);

        $rows = portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 2);

        $this->assertSame(['/third', '/second'], array_column($rows, 'path'));
    }
}
