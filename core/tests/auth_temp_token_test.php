<?php

namespace Core\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../bot.php';

/**
 * core/auth.php 는 include 하는 순간 세션 여부가 정해지고 거절하면 exit 하므로 테스트마다 따로 프로세스를 띄운다.
 */
final class auth_temp_token_test extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // portal_users 에 쓰고 지우므로 운영 DB 를 가리키는 config.php 에서는 돌지 않는다
        $cfg = require __DIR__ . '/../../config.php';
        if (($cfg['db']['driver'] ?? 'mysql') !== 'sqlite' && !str_ends_with($cfg['db']['name'], '_test')) {
            self::markTestSkipped('config.php 의 DB 가 시험용(sqlite 또는 *_test)이 아닙니다');
        }
        // 처음 연결할 때 남기는 로그가 자식 프로세스의 출력으로 잡히지 않도록 부모에서 먼저 연결한다
        portal_db();
    }

    protected function setUp(): void
    {
        $pdo = portal_db();
        $pdo->prepare("DELETE FROM portal_users WHERE email LIKE '%@bot.test' OR email = ?")->execute([PORTAL_BOT_EMAIL]);
        $pdo->exec("DELETE FROM portal_bot");
        $pdo->exec("DELETE FROM portal_api_temp_token");
        $pdo->exec("DELETE FROM portal_api_temp_token_log");
    }

    /** portal_token_user: 임시 토큰 + 선언 없는 진입점 → 403 본문, 호출 기록 한 줄 */
    public function test_임시_토큰_선언_없음_403(): void
    {
        $pdo = portal_db();
        $bot = portal_bot_create($pdo, 'admin@bot.test', time());
        // 발급할 때와 검사할 때의 시간대가 달라도 만료되지 않도록 하루로 둔다
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 86400, time());

        // 토큰은 명령줄에 남지 않게 표준 입력으로 넘긴다
        $child = proc_open([PHP_BINARY, '-r', '
            $_SERVER["HTTP_HOST"] = "iworks.example.com";
            $_SERVER["HTTPS"] = "on";
            $_SERVER["REQUEST_METHOD"] = "GET";
            $_SERVER["REQUEST_URI"] = "/api/deploy.php";
            $_SERVER["REMOTE_ADDR"] = "203.0.113.7";
            $_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . trim(stream_get_contents(STDIN));
            register_shutdown_function(function () { fwrite(STDERR, (string)http_response_code()); });
            require $argv[1] . "/auth.php";
            current_portal_user();
            echo "거절되지 않음";
        ', dirname(__DIR__)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], $token);
        fclose($pipes[0]);
        $body = stream_get_contents($pipes[1]);
        $status = stream_get_contents($pipes[2]);
        proc_close($child);

        $this->assertSame('403', $status);
        $this->assertSame('{"error":"이 토큰으로 쓸 수 없는 API 입니다"}', $body);
        $rows = portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10);
        $this->assertSame([['GET', '/api/deploy.php', '', 'scope', '203.0.113.7']], array_map(fn($r) => [$r['method'], $r['path'], $r['scope'], $r['result'], $r['ip']], $rows));
    }

    /** current_portal_user: 임시 토큰 + GET me 선언 → 봇 행, 호출 기록 result ok */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_임시_토큰_선언_me(): void
    {
        $pdo = portal_db();
        $bot = portal_bot_create($pdo, 'admin@bot.test', time());
        // 발급할 때와 검사할 때의 시간대가 달라도 만료되지 않도록 하루로 둔다
        $token = portal_api_temp_token_issue($pdo, $bot, 'bluecluster:job1', 86400, time());
        $_SERVER['HTTP_HOST'] = 'iworks.example.com';
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/me.php';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        define('PORTAL_API_SCOPES', ['GET' => 'me']);

        require __DIR__ . '/../auth.php';

        $this->assertSame([$bot, 'bluecluster-bot@bot.invalid'], [(int)current_portal_user()['id'], current_portal_user()['email']]);
        $this->assertSame(PHP_SESSION_NONE, session_status());
        $this->assertSame(['ok'], array_column(portal_api_temp_token_log_list($pdo, 'bluecluster:job1', 10), 'result'));
    }

    /** current_portal_user: 개인 토큰 + 선언 없는 진입점 POST → 토큰 주인, 호출 기록 없음 */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_개인_토큰_선언_없음(): void
    {
        $pdo = portal_db();
        $pdo->exec("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES ('김토큰', 't@bot.test', 'x', '2026-11-25 09:00:00')");
        $uid = (int)$pdo->lastInsertId();
        $token = portal_api_token_ensure($pdo, $uid);
        $_SERVER['HTTP_HOST'] = 'iworks.example.com';
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/deploy.php';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;

        require __DIR__ . '/../auth.php';

        $this->assertSame([$uid, '김토큰'], [(int)current_portal_user()['id'], current_portal_user()['name']]);
        $this->assertSame('203.0.113.7', portal_api_token_get($pdo, $uid)['last_used_ip']);
        $this->assertSame(0, (int)$pdo->query("SELECT COUNT(*) FROM portal_api_temp_token_log")->fetchColumn());
    }
}
