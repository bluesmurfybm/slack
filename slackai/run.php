<?php
/**
 * 티켓 AI 서버 실행(명령줄 전용). 새 티켓을 찾아 접수 분석을 돌리고 시험 채널에 알린다. 워커 PC 가 필요 없다.
 *
 *   php slackai/run.php            한 번 돌고 끝난다(대기 중인 분석을 최대 5건)
 *   php slackai/run.php --max 10   한 번에 돌릴 건수
 *
 * 서버 cron 에 1분마다 걸어 둔다. 앞의 실행이 아직 돌고 있으면 아무것도 하지 않고 끝난다.
 *   * * * * * php /경로/slackai/run.php >> /var/log/slackai-run.log 2>&1
 * config.php 의 slackai_enabled 와 slackai_api_key(회사 Claude API 키)가 있어야 돈다.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('Asia/Seoul');
set_time_limit(0);

require_once __DIR__ . '/enabled.php';
$say = fn(string $m) => fwrite(STDOUT, date('Y-m-d H:i:s') . ' ' . $m . "\n");

$cfg = slackai_cfg();
if (!$cfg['enabled']) { $say('꺼져 있습니다(slackai_enabled)'); exit(0); }
if ($cfg['api_key'] === '') { $say('Claude API 키가 없습니다(config.php 의 slackai_api_key)'); exit(1); }

$max = 5;
foreach ($argv as $i => $a) {
    if ($a === '--max' && isset($argv[$i + 1])) $max = max(1, min(50, (int)$argv[$i + 1]));
}

try {
    require_once __DIR__ . '/db.php';
    require_once __DIR__ . '/../slack/slack_lib.php';
    require_once __DIR__ . '/lib/runner.php';
    $pdo = slackai_db();
    $listUrl = (string)((require __DIR__ . '/../config.php')['list_url'] ?? '');
    $boards = require __DIR__ . '/../slack/boards.php';
    $cfg = slackai_settings_apply($pdo, slackai_cfg());   // boards.php 가 같은 이름($cfg)을 쓰므로 다시 읽는다
    $cfg['board_channels'] = array_map(fn($b) => (string)($b['comment_channel'] ?? ''), $boards);
    $cfg['list_url'] = $listUrl;

    // 댓글 읽기: 토큰이 설정돼 있을 때만. 한 티켓의 댓글을 못 읽어도 분석은 계속한다
    $comments = null;
    if ($cfg['slack_token'] !== '') {
        require_once __DIR__ . '/lib/comments.php';
        $comments = function (array $row) use ($cfg, $boards) {
            try {
                return slackai_comments_plain($cfg['slack_token'], $boards, $row);
            } catch (Throwable $e) {
                return '';
            }
        };
    }

    $r = slackai_runner_pass($pdo, $cfg, ['max' => $max, 'seconds' => 600, 'comments' => $comments,
                                          'log' => fn($m) => $say($m)]);
    if ($r['skipped'] === 'busy') exit(0);   // 앞의 실행이 돌고 있다
    if ($r['ran'] || $r['queued'] || $r['skipped'] !== '') {
        $say("새 티켓 {$r['queued']}건 등록 · 분석 {$r['done']}건 완료 · 실패 {$r['failed']}건" . ($r['skipped'] === 'over_budget' ? ' · 하루 비용 상한에 도달' : ''));
    }
    exit($r['failed'] ? 2 : 0);
} catch (Throwable $e) {
    $say('오류: ' . $e->getMessage());
    exit(1);
}
