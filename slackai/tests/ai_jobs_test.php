<?php

namespace SlackAi\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use SlackAiError;

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../lib/jobs.php';
require_once __DIR__ . '/../lib/notify.php';
require_once __DIR__ . '/../lib/stats.php';
require_once __DIR__ . '/../lib/view.php';

/**
 * 티켓 AI 일감 큐·새 티켓 감지·분석 결과 저장. 시험 DB(이름이 _test 로 끝나는 것)에서만 돈다.
 * requests 는 업무 화면의 표라서 여기서는 AI 쪽이 읽는 칸만 가진 표를 만들어 쓴다.
 */
final class ai_jobs_test extends TestCase
{
    private const NOW = 1796000000;
    private const BOARD = 'F0TESTBOARD';
    private const CFG = ['enabled' => true, 'boards' => [self::BOARD], 'new_days' => 7, 'daily_usd' => 10.0, 'slack_token' => ''];

    private PDO $pdo;

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Seoul');
        $db = (require __DIR__ . '/../../config.php')['db'];
        $name = getenv('SLACKAI_TEST_DB') ?: 'slackapi_test';
        if (!preg_match('/^\w+_test$/', $name)) {
            $this->fail('시험 DB 이름은 _test 로 끝나야 합니다');
        }
        $this->pdo = new PDO("mysql:host={$db['host']};port={$db['port']};charset={$db['charset']}", $db['user'], $db['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->pdo->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $this->pdo->exec("USE `{$name}`");

        $this->pdo->exec("DROP TABLE IF EXISTS `requests`");
        $this->pdo->exec("CREATE TABLE `requests` (
            `id` VARCHAR(32) NOT NULL, `title` VARCHAR(500) NOT NULL DEFAULT '', `body` MEDIUMTEXT NULL,
            `lms` VARCHAR(500) NOT NULL DEFAULT '', `req` VARCHAR(120) NOT NULL DEFAULT '—', `asg` VARCHAR(255) NOT NULL DEFAULT '—',
            `status` VARCHAR(60) NOT NULL DEFAULT '', `priority` VARCHAR(40) NOT NULL DEFAULT '', `team` VARCHAR(60) NOT NULL DEFAULT '',
            `cmt_count` INT UNSIGNED NOT NULL DEFAULT 0, `date` DATE NULL, `done` DATE NULL, `created` INT UNSIGNED NOT NULL DEFAULT 0,
            `attachments` MEDIUMTEXT NULL, `list_id` VARCHAR(32) NULL, `board` VARCHAR(40) NULL, `archived` TINYINT(1) NOT NULL DEFAULT 0,
            `kind` VARCHAR(60) NOT NULL DEFAULT '',
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        foreach (['slackai_seen', 'slackai_jobs', 'slackai_analysis', 'slackai_similar', 'slackai_events', 'slackai_results',
                  'slackai_playbooks', 'slackai_code', 'slackai_lessons', 'slackai_asks', 'slackai_actions', 'slackai_feedback', 'slackai_proposals', 'slackai_qna', 'slackai_settings',
                  'slackai_coach_runs', 'slackai_coach_topics', 'slackai_ticket_commits', 'school_access', 'schools'] as $t) {
            $this->pdo->exec("DROP TABLE IF EXISTS `{$t}`");
        }
        slackai_migrate($this->pdo);
        require_once __DIR__ . '/../lib/coach.php';
        slackai_coach_migrate($this->pdo);
    }

    private function ticket(string $id, array $o = []): void
    {
        $o += ['title' => "[가나대] 문의 {$id}", 'body' => '본문', 'list_id' => self::BOARD, 'board' => '시험', 'archived' => 0,
               'created' => self::NOW - 3600, 'cmt_count' => 0, 'attachments' => null];
        $this->pdo->prepare("INSERT INTO requests (id, title, body, list_id, board, archived, created, cmt_count, attachments) VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([$id, $o['title'], $o['body'], $o['list_id'], $o['board'], $o['archived'], $o['created'], $o['cmt_count'], $o['attachments']]);
    }

    private function job(int $id): array
    {
        $st = $this->pdo->prepare("SELECT * FROM slackai_jobs WHERE id = ?");
        $st->execute([$id]);
        return $st->fetch();
    }

    private function one(string $sql, array $args = [])
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    }

    private function claimed(string $rid, string $worker = 'pc:1', int $now = self::NOW): array
    {
        slackai_enqueue($this->pdo, $now, 'triage', $rid, [], 'user@example.com');
        return slackai_claim($this->pdo, self::CFG, $now, $worker);
    }

    private function done(array $job, array $result, int $now = self::NOW, string $worker = 'pc:1'): array
    {
        return slackai_report($this->pdo, $now, ['job_id' => $job['id'], 'worker' => $worker, 'event' => 'done', 'result' => $result,
                                                 'usage' => ['model' => 'sonnet', 'tokens_in' => 100, 'tokens_out' => 20, 'cost_usd' => 0.05]]);
    }

    public function test_설정_기본값은_꺼짐(): void
    {
        $c = slackai_cfg([]);
        $this->assertFalse($c['enabled']);
        $this->assertSame([], $c['boards']);
        $this->assertSame(7, $c['new_days']);
        $this->assertSame(['F1'], slackai_cfg(['slackai_enabled' => 1, 'slackai_boards' => ['F1', '']])['boards']);
    }

    public function test_표를_만들어도_requests_는_그대로다(): void
    {
        $before = $this->pdo->query("SHOW CREATE TABLE requests")->fetch()['Create Table'];
        slackai_migrate($this->pdo);   // 두 번 불러도 된다
        $this->assertSame($before, $this->pdo->query("SHOW CREATE TABLE requests")->fetch()['Create Table']);
        $this->assertSame(14, (int)$this->one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'slackai\\_%'"));
    }

    public function test_열린_일감은_티켓당_하나(): void
    {
        $a = slackai_enqueue($this->pdo, self::NOW, 'triage', 'Rec1', ['note' => 'x'], 'u');
        $b = slackai_enqueue($this->pdo, self::NOW, 'triage', 'Rec1', [], 'u');
        $this->assertTrue($a['created']);
        $this->assertFalse($b['created']);
        $this->assertSame($a['id'], $b['id']);
        $this->assertTrue(slackai_enqueue($this->pdo, self::NOW, 'triage', 'Rec2', [], 'u')['created']);

        $this->ticket('Rec1');
        $job = slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:1');
        $this->assertFalse(slackai_enqueue($this->pdo, self::NOW, 'triage', 'Rec1', [], 'u')['created']);   // 실행 중에도 하나
        $this->done($job, ['analysis' => ['summary_md' => '- 요약']]);
        $this->assertTrue(slackai_enqueue($this->pdo, self::NOW, 'triage', 'Rec1', [], 'u')['created']);    // 끝나면 다시 등록 가능
    }

    public function test_모르는_일감_종류는_거절(): void
    {
        // 같은 티켓이라도 종류가 다르면 따로 열린다
        $this->assertTrue(slackai_enqueue($this->pdo, self::NOW, 'triage', 'Rec1', [], 'u')['created']);
        $this->assertTrue(slackai_enqueue($this->pdo, self::NOW, 'reply', 'Rec1', [], 'u')['created']);
        // 뺀 기능의 일감(소스 분석·수정안 작성·질문·처리 결과 정리)도 받지 않는다
        foreach (['shell', 'code', 'fix', 'qna', 'lesson'] as $kind) {
            try {
                slackai_enqueue($this->pdo, self::NOW, $kind, 'Rec1', [], 'u');
                $this->fail("거절돼야 한다: {$kind}");
            } catch (SlackAiError $e) {
                $this->addToAssertionCount(1);
            }
        }
    }


    /** 사람이 ai-coach 로 처리한 기록 하나(다른 티켓의 것) */
    private function coachRun(array $o = []): int
    {
        return slackai_coach_record($this->pdo, slackai_coach_clean($o + [
            'ticket_id' => 'RecPAST001', 'title' => '과제 제출 오류', 'school_name' => '다라대', 'handling' => 'guide', 'topic_key' => 'assign-submit',
            'topic_label' => '과제 제출 오류', 'source_dep' => 'none', 'auto_level' => 'auto', 'summary' => '과제 제출이 안 된다는 문의',
            'cause' => '제출 용량 제한', 'resolution' => '과제 설정에서 최대 용량을 올린다', 'reply' => '과제 설정에서 최대 제출 용량을 올리시면 됩니다.',
        ]), ['id' => 7, 'name' => '홍길동'], slackai_dt(self::NOW - 86400));
    }

    public function test_처음_켠_때의_티켓은_분석하지_않는다(): void
    {
        $this->ticket('RecOld1');
        $this->ticket('RecOld2');
        $this->assertSame(0, slackai_scan_new($this->pdo, self::CFG, self::NOW));
        $this->assertSame(0, (int)$this->one("SELECT COUNT(*) FROM slackai_jobs"));
        $this->assertSame(3, (int)$this->one("SELECT COUNT(*) FROM slackai_seen WHERE reason = 'baseline'"));

        // ai-coach 처리 기록이 하나도 없으면 새 티켓도 일감을 만들지 않는다(모델을 부르지 않는다)
        $this->ticket('RecNoHit');
        $this->assertSame(0, slackai_scan_new($this->pdo, self::CFG, self::NOW));
        // 기록이 있으면 새 티켓을 대조 일감으로 올린다(전체 분석이 아니다)
        $this->coachRun();
        $this->ticket('RecNew', ['title' => '[가나대] 과제 제출 오류 문의']);
        $this->ticket('RecOther', ['list_id' => 'F0OTHER']);                          // 대상 보드가 아님
        $this->ticket('RecArchived', ['archived' => 1]);
        $this->ticket('RecStale', ['created' => self::NOW - 8 * 86400]);
        $this->ticket('RecEmpty', ['title' => ' ']);
        $this->assertSame(1, slackai_scan_new($this->pdo, self::CFG, self::NOW));
        $this->assertSame('RecNew', $this->one("SELECT request_id FROM slackai_jobs"));
        $this->assertSame(['source' => 'scan', 'mode' => 'match'], json_decode($this->one("SELECT params FROM slackai_jobs"), true));
        $this->assertSame('nomatch', $this->one("SELECT reason FROM slackai_seen WHERE request_id = 'RecNoHit'"));
        $this->assertSame(3, (int)$this->one("SELECT COUNT(*) FROM slackai_seen WHERE reason = 'skipped'"));
        $this->assertFalse($this->one("SELECT 1 FROM slackai_seen WHERE request_id = 'RecOther'"));

        $this->assertSame(0, slackai_scan_new($this->pdo, self::CFG, self::NOW + 15));   // 같은 티켓을 두 번 등록하지 않는다
        $this->assertSame(1, (int)$this->one("SELECT COUNT(*) FROM slackai_jobs"));
    }

    public function test_대상_보드가_없으면_자동_분석_없음(): void
    {
        slackai_scan_new($this->pdo, self::CFG, self::NOW);
        $this->ticket('RecNew');
        $this->assertSame(0, slackai_scan_new($this->pdo, ['boards' => []] + self::CFG, self::NOW));
        $this->assertSame(0, (int)$this->one("SELECT COUNT(*) FROM slackai_jobs"));
    }

    public function test_가져가기는_우선순위_순이고_리스를_건다(): void
    {
        $low = slackai_enqueue($this->pdo, self::NOW, 'triage', 'Rec1', [], 'scan')['id'];
        $high = slackai_enqueue($this->pdo, self::NOW, 'triage', 'Rec2', [], 'u', 5)['id'];

        $job = slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:1');
        $this->assertSame($high, (int)$job['id']);
        $row = $this->job($high);
        $this->assertSame('running', $row['status']);
        $this->assertSame(1, (int)$row['attempts']);
        $this->assertSame(slackai_dt(self::NOW + SLACKAI_LEASE_SEC), $row['lease_until']);

        $this->assertSame($low, (int)slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:2')['id']);
        $this->assertNull(slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:3'));
    }

    public function test_하루_비용_상한을_넘으면_일감을_주지_않는다(): void
    {
        $this->ticket('Rec1');
        $job = $this->claimed('Rec1');
        slackai_report($this->pdo, self::NOW, ['job_id' => $job['id'], 'worker' => 'pc:1', 'event' => 'done',
                                               'result' => ['analysis' => ['summary_md' => '- 요약']], 'usage' => ['cost_usd' => 10]]);
        slackai_enqueue($this->pdo, self::NOW, 'triage', 'Rec2', [], 'u');
        $this->assertTrue(slackai_over_budget($this->pdo, self::CFG, self::NOW));
        $this->assertNull(slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:1'));
        $this->assertNotNull(slackai_claim($this->pdo, self::CFG, self::NOW + 86400, 'pc:1'));   // 다음 날에는 다시 준다
    }

    public function test_진행_보고는_리스를_늘리고_남의_일감은_거절(): void
    {
        $job = $this->claimed('Rec1');
        slackai_report($this->pdo, self::NOW + 100, ['job_id' => $job['id'], 'worker' => 'pc:1', 'event' => 'progress', 'progress' => '접수 분석']);
        $row = $this->job((int)$job['id']);
        $this->assertSame('접수 분석', $row['progress']);
        $this->assertSame(slackai_dt(self::NOW + 100 + SLACKAI_LEASE_SEC), $row['lease_until']);

        try {
            slackai_report($this->pdo, self::NOW, ['job_id' => $job['id'], 'worker' => 'pc:9', 'event' => 'progress']);
            $this->fail('다른 워커의 보고가 통과했다');
        } catch (SlackAiError $e) {
            $this->assertSame(409, $e->status());
        }
        try {
            slackai_report($this->pdo, self::NOW, ['job_id' => 99999, 'worker' => 'pc:1', 'event' => 'progress']);
            $this->fail('없는 일감 보고가 통과했다');
        } catch (SlackAiError $e) {
            $this->assertSame(404, $e->status());
        }
    }

    public function test_실패는_한_번_다시_시도하고_그다음은_실패로_끝난다(): void
    {
        $job = $this->claimed('Rec1');
        $fail = ['job_id' => $job['id'], 'worker' => 'pc:1', 'event' => 'failed', 'error' => '시간 초과', 'retryable' => true,
                 'usage' => ['cost_usd' => 0.02]];
        $this->assertTrue(slackai_report($this->pdo, self::NOW, $fail)['retry']);
        $row = $this->job((int)$job['id']);
        $this->assertSame('queued', $row['status']);
        $this->assertNull(slackai_claim($this->pdo, self::CFG, self::NOW + 10, 'pc:1'));                 // 대기 시간 전
        $again = slackai_claim($this->pdo, self::CFG, self::NOW + SLACKAI_RETRY_WAIT_SEC, 'pc:1');
        $this->assertSame(2, $again['attempts']);

        $this->assertFalse(slackai_report($this->pdo, self::NOW + 100, $fail)['retry']);
        $row = $this->job((int)$job['id']);
        $this->assertSame('failed', $row['status']);
        $this->assertNull($row['open_key']);
        $this->assertSame('0.0400', $row['cost_usd']);                                                   // 두 시도의 비용 합
        $this->assertSame(1, (int)$this->one("SELECT COUNT(*) FROM slackai_events WHERE type = 'job.failed'"));
    }

    public function test_다시_시도할_수_없는_실패는_바로_끝난다(): void
    {
        $job = $this->claimed('Rec1');
        $r = slackai_report($this->pdo, self::NOW, ['job_id' => $job['id'], 'worker' => 'pc:1', 'event' => 'failed', 'error' => 'x', 'retryable' => false]);
        $this->assertFalse($r['retry']);
        $this->assertSame('failed', $this->job((int)$job['id'])['status']);
    }

    public function test_소식이_끊긴_일감_정리(): void
    {
        $job = $this->claimed('Rec1');
        slackai_stale_sweep($this->pdo, self::NOW + SLACKAI_LEASE_SEC - 1);
        $this->assertSame('running', $this->job((int)$job['id'])['status']);

        slackai_stale_sweep($this->pdo, self::NOW + SLACKAI_LEASE_SEC + 1);
        $this->assertSame('queued', $this->job((int)$job['id'])['status']);

        $t = self::NOW + SLACKAI_LEASE_SEC + 1 + SLACKAI_RETRY_WAIT_SEC;
        $this->assertNotNull(slackai_claim($this->pdo, self::CFG, $t, 'pc:2'));
        slackai_stale_sweep($this->pdo, $t + SLACKAI_LEASE_SEC + 1);
        $row = $this->job((int)$job['id']);
        $this->assertSame('failed', $row['status']);
        $this->assertNull($row['open_key']);
    }

    public function test_분석_결과_저장은_값을_확인한다(): void
    {
        $this->ticket('Rec1');
        $this->ticket('RecA');
        $this->ticket('RecB', ['archived' => 1]);
        $job = $this->claimed('Rec1');
        $this->done($job, [
            'analysis' => ['summary_md' => "\n- 과제 제출이 안 됨\n- 전체 강좌", 'customer' => '가나대', 'problem_type' => '이상한값', 'urgency' => 'high',
                           'difficulty' => 9, 'needs_dev' => false, 'questions' => ['강좌 주소', '', 3], 'content_hash' => 'zz'],
            'similar' => [
                ['id' => 'RecA', 'score_tfidf' => 0.4, 'score_llm' => 3, 'rank' => 1, 'why_similar' => '같은 증상', 'resolution' => '설정 변경'],
                ['id' => 'RecB', 'score_tfidf' => 0.3, 'rank' => 0],
                ['id' => 'RecGhost', 'rank' => 2],    // 없는 티켓
                ['id' => 'Rec1', 'rank' => 3],        // 자기 자신
                ['id' => 'RecA', 'rank' => 4],        // 중복
                '문자열',
            ],
        ]);

        $s = slackai_state($this->pdo, 'Rec1');
        $a = $s['analysis'];
        $this->assertSame('과제 제출이 안 됨', $a['summary_short']);
        $this->assertSame(['other', 'high', 5, 0], [$a['problem_type'], $a['urgency'], (int)$a['difficulty'], $a['needs_dev']]);
        $this->assertSame(['강좌 주소'], $a['questions']);
        $this->assertNull($a['content_hash']);
        $this->assertSame(1, (int)$a['version']);
        $this->assertSame(['RecA', 'RecB'], array_column($s['similar'], 'id'));          // 순위 있는 것이 먼저, 보관 항목도 포함
        $this->assertSame('1.000', $s['similar'][0]['score_llm']);
        $this->assertSame(1, (int)$s['similar'][1]['archived']);
        $this->assertSame('done', $s['job']['status']);
        $this->assertSame('0.0500', $s['job']['cost_usd']);

        // 다시 분석하면 덮어쓰고 version 이 오른다
        $job2 = $this->claimed('Rec1', 'pc:1', self::NOW + 60);
        $this->done($job2, ['analysis' => ['summary_md' => '- 새 요약', 'needs_dev' => true], 'similar' => []], self::NOW + 60);
        $s = slackai_state($this->pdo, 'Rec1');
        $this->assertSame(['새 요약', 2, 1], [$s['analysis']['summary_short'], (int)$s['analysis']['version'], $s['analysis']['needs_dev']]);
        $this->assertSame([], $s['similar']);
    }

    public function test_분석이_없는_완료_보고는_저장하지_않는다(): void
    {
        $job = $this->claimed('Rec1');
        try {
            $this->done($job, ['similar' => []]);
            $this->fail('분석 없는 결과가 통과했다');
        } catch (SlackAiError $e) {
            $this->assertSame('running', $this->job((int)$job['id'])['status']);
            $this->assertSame(0, (int)$this->one("SELECT COUNT(*) FROM slackai_analysis"));
        }
    }

    public function test_워커에게_주는_입력(): void
    {
        $this->ticket('Rec1', ['title' => '[가나대] 대용량 과제 제출 링크 생성 요청', 'body' => '과제 파일이 커서 올라가지 않습니다', 'cmt_count' => 2,
                               'attachments' => json_encode([['name' => 'a.png', 'url' => 'https://files.example/secret'], ['x' => 1]])]);
        $this->ticket('RecSame', ['title' => '[다라대] 대용량 과제 제출 링크 생성', 'body' => '과제 파일 용량 초과', 'archived' => 1, 'cmt_count' => 3]);
        $this->ticket('RecNoCmt', ['title' => '[가나대] 대용량 과제 링크 생성 요청', 'body' => '과제 파일']);
        $this->ticket('RecFar', ['title' => '성적 엑셀 내려받기 오류', 'body' => '성적부']);

        $asked = [];
        $in = slackai_triage_input($this->pdo, 'Rec1', function (array $row) use (&$asked) {
            $asked[] = $row['id'];
            return "[1] 홍길동: 처리 완료";
        });

        $this->assertSame(md5('[가나대] 대용량 과제 제출 링크 생성 요청과제 파일이 커서 올라가지 않습니다'), $in['request']['content_hash']);
        $this->assertSame(['a.png'], $in['request']['attachment_names']);
        $this->assertArrayNotHasKey('attachments', $in['request']);                      // 첨부 주소는 워커로 보내지 않는다
        $this->assertStringContainsString('처리 완료', $in['request']['comments']);
        $ids = array_column($in['candidates'], 'id');
        $this->assertContains('RecSame', $ids);                                          // 보관된 문의도 후보
        $this->assertContains('RecNoCmt', $ids);
        $this->assertNotContains('RecFar', $ids);
        $this->assertNotContains('Rec1', $ids);
        $this->assertSame(['Rec1', 'RecSame'], $asked);                                  // 댓글이 있는 것만 읽는다

        $this->assertNull(slackai_triage_input($this->pdo, 'RecNone'));
        $this->assertSame('', slackai_triage_input($this->pdo, 'Rec1')['request']['comments']);
    }

    private const POST_CFG = ['post_channel' => 'C0TEST', 'post_token' => 'xoxb-test'];
    private const LIST_URL = 'https://example.slack.com/lists/T1/F0OTHER';

    /** 끝난 분석 일감 하나를 만들고 그 id 를 준다. $resolve 로 처리 방안 값을 바꾼다 */
    private function analyzed(array $resolve = []): int
    {
        $this->ticket('Rec1', ['title' => '[가나대] 과제 <제출> 오류 & 문의']);
        $job = $this->claimed('Rec1');
        $this->done($job, [
            'analysis' => $resolve + ['summary_md' => '- 과제 제출이 안 됨', 'customer' => '가나대', 'problem_type' => 'question',
                           'cause_md' => '- 용량 제한 (추정)', 'action_md' => '- 설정 확인', 'can_answer' => true, 'can_answer_reason' => '안내만으로 끝남',
                           'reply_md' => "안녕하세요. **설정**에서 바꾸시면 됩니다.\n- <강좌> 설정"],
            'similar' => [],
        ]);
        return (int)$job['id'];
    }

    /** 슬랙 대신 부를 것: 부른 내용을 $calls 에 쌓고 ts 를 차례로 준다 */
    private function slack(array &$calls, array $errors = []): callable
    {
        return function ($method, $token, $fields) use (&$calls, $errors) {
            $calls[] = [$method, $token, $fields];
            $n = count($calls);
            return isset($errors[$n]) ? ['ok' => false, 'error' => $errors[$n]] : ['ok' => true, 'ts' => "1796000000.00000{$n}"];
        };
    }

    public function test_처리_방안을_저장하고_화면에_준다(): void
    {
        $this->analyzed();
        $s = slackai_state($this->pdo, 'Rec1');
        $a = $s['analysis'];
        $this->assertSame(['- 용량 제한 (추정)', '- 설정 확인', 1, '안내만으로 끝남'], [$a['cause_md'], $a['action_md'], $a['can_answer'], $a['can_answer_reason']]);
        $this->assertStringStartsWith('안녕하세요.', $a['reply_md']);
        $this->assertNull($s['reply_posted']);
        $this->assertSame(1, json_decode((string)$this->one("SELECT result FROM slackai_jobs WHERE request_id = 'Rec1'"), true)['can_answer']);
    }

    public function test_바로_답변은_참이고_답변이_있을_때만(): void
    {
        foreach ([['can_answer' => 1], ['can_answer' => 'true'], ['can_answer' => false], ['reply_md' => ' ']] as $i => $resolve) {
            $this->pdo->exec("DELETE FROM requests");
            $this->analyzed($resolve);
            $this->assertSame(0, slackai_state($this->pdo, 'Rec1')['analysis']['can_answer'], "경우 {$i}");
        }
        // 처리 방안이 없는 옛 결과도 그대로 저장된다
        $job = $this->claimed('Rec1', 'pc:1', self::NOW + 60);
        $this->done($job, ['analysis' => ['summary_md' => '- 요약'], 'similar' => []], self::NOW + 60);
        $a = slackai_state($this->pdo, 'Rec1')['analysis'];
        $this->assertSame([null, null, null, 0], [$a['cause_md'], $a['action_md'], $a['reply_md'], $a['can_answer']]);
    }

    public function test_먼저_만든_표에는_처리_방안_칸을_더한다(): void
    {
        $this->pdo->exec("ALTER TABLE slackai_analysis DROP COLUMN cause_md, DROP COLUMN can_answer");
        slackai_migrate($this->pdo);
        slackai_migrate($this->pdo);
        $cols = $this->pdo->query("SHOW COLUMNS FROM slackai_analysis")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([], array_diff(['cause_md', 'action_md', 'reply_md', 'can_answer', 'can_answer_reason'], $cols));
    }

    public function test_채널_설정이_없으면_올리지_않는다(): void
    {
        $c = slackai_cfg(['slackai_post_channel' => ' C1 ', 'slackai_post_token' => 'xoxb-1']);
        $this->assertSame(['C1', 'xoxb-1'], [$c['post_channel'], $c['post_token']]);
        $this->assertSame(['', ''], [slackai_cfg([])['post_channel'], slackai_cfg([])['post_token']]);

        $jobId = $this->analyzed();
        $never = function () { $this->fail('설정이 없는데 슬랙을 불렀다'); };
        foreach ([[], ['post_channel' => 'C0TEST'], ['post_token' => 'xoxb-test']] as $cfg) {
            $this->assertSame(['posted' => false, 'reason' => 'off'], slackai_notify_job($this->pdo, self::NOW, $cfg, $jobId, self::LIST_URL, $never));
            $this->assertSame('off', slackai_notify_reply($this->pdo, self::NOW, $cfg, 'Rec1', '답변', self::LIST_URL, 'a@example.com', [], $never)['reason']);
        }
    }

    public function test_바로_답변할_수_있는_문의만_봇이_답변을_단다(): void
    {
        $jobId = $this->analyzed();
        $calls = [];
        $r = slackai_notify_job($this->pdo, self::NOW, self::POST_CFG, $jobId, self::LIST_URL, $this->slack($calls));

        $this->assertSame(['posted' => true, 'mode' => 'channel', 'channel' => 'C0TEST', 'thread_ts' => '1796000000.000001', 'ts' => '1796000000.000002'], $r);
        $this->assertCount(2, $calls);
        $this->assertSame(['chat.postMessage', 'xoxb-test', 'C0TEST'], [$calls[0][0], $calls[0][1], $calls[0][2]['channel']]);

        // 새 글: 티켓 제목(<>& 는 풀어 쓴다)과 그 티켓의 리스트로 가는 주소뿐이다. 본문은 싣지 않는다. 스레드가 아니다
        $this->assertArrayNotHasKey('thread_ts', $calls[0][2]);
        $this->assertSame(":ticket: *[가나대] 과제 &lt;제출&gt; 오류 &amp; 문의*\nhttps://example.slack.com/lists/T1/" . self::BOARD . '?record_id=Rec1', $calls[0][2]['text']);

        // 댓글: 봇의 답변. AI 가 썼다는 꼬리말이 붙고 내부 분석은 들어가지 않는다
        $reply = $calls[1][2]['text'];
        $this->assertSame('1796000000.000001', $calls[1][2]['thread_ts']);
        $this->assertSame("안녕하세요. *설정*에서 바꾸시면 됩니다.\n• &lt;강좌&gt; 설정\n\n" . SLACKAI_AI_FOOTER, $reply);
        $posted = slackai_state($this->pdo, 'Rec1')['reply_posted'];
        $this->assertSame(['bot', 1, 0], [$posted['by'], $posted['auto'], $posted['edited']]);
    }

    public function test_바로_답변할_수_없으면_초안으로만_남는다(): void
    {
        $jobId = $this->analyzed(['can_answer' => false]);
        $never = function () { $this->fail('초안인데 슬랙에 올렸다'); };
        $this->assertSame(['posted' => false, 'reason' => 'draft'], slackai_notify_job($this->pdo, self::NOW, self::POST_CFG, $jobId, self::LIST_URL, $never));
        $this->assertSame(0, (int)$this->one("SELECT COUNT(*) FROM slackai_events WHERE type LIKE 'notify.%' OR type = 'reply.posted'"));

        // 끝나지 않은 일감, 없는 일감도 올리지 않는다
        $this->ticket('Rec2');
        $running = $this->claimed('Rec2', 'pc:1', self::NOW + 60);
        $this->assertSame('not_done', slackai_notify_job($this->pdo, self::NOW, self::POST_CFG, (int)$running['id'], '', $never)['reason']);
        $this->assertSame('not_done', slackai_notify_job($this->pdo, self::NOW, self::POST_CFG, 99999, '', $never)['reason']);
    }

    public function test_개발자가_등록한_답변은_같은_스레드에_꼬리말_없이_달린다(): void
    {
        $jobId = $this->analyzed();
        $calls = [];
        slackai_notify_job($this->pdo, self::NOW, self::POST_CFG, $jobId, self::LIST_URL, $this->slack($calls));

        $r = slackai_notify_reply($this->pdo, self::NOW + 60, self::POST_CFG, 'Rec1', "고쳐 쓴 답변\n- 하나", self::LIST_URL, 'dev@example.com',
                                  ['edited' => true], $this->slack($calls));
        $this->assertCount(3, $calls);                                                        // 새 글 없이 댓글 하나만
        $this->assertSame(['1796000000.000001', "고쳐 쓴 답변\n• 하나"], [$calls[2][2]['thread_ts'], $calls[2][2]['text']]);
        $this->assertSame('1796000000.000001', $r['thread_ts']);
        $posted = slackai_state($this->pdo, 'Rec1')['reply_posted'];
        $this->assertSame(['dev@example.com', 0, 1], [$posted['by'], $posted['auto'], $posted['edited']]);

        // 다른 채널로 바꾸면 그 채널에 새 글부터
        $other = [];
        slackai_notify_reply($this->pdo, self::NOW + 60, ['post_channel' => 'C0OTHER'] + self::POST_CFG, 'Rec1', '답변', self::LIST_URL, 'dev@example.com', [], $this->slack($other));
        $this->assertCount(2, $other);
        $this->assertArrayNotHasKey('thread_ts', $other[0][2]);

        // 전에 올린 글이 지워졌으면 새 글을 올리고 거기에 단다
        $gone = [];
        $r = slackai_notify_reply($this->pdo, self::NOW + 120, self::POST_CFG, 'Rec1', '답변', self::LIST_URL, 'dev@example.com', [], $this->slack($gone, [1 => 'thread_not_found']));
        $this->assertCount(3, $gone);
        $this->assertArrayNotHasKey('thread_ts', $gone[1][2]);
        $this->assertSame(['1796000000.000002', '1796000000.000003'], [$r['thread_ts'], $r['ts']]);

        // 빈 답변과 없는 티켓은 슬랙을 부르지 않는다
        $never = function () { $this->fail('올릴 것이 없는데 슬랙을 불렀다'); };
        $this->assertSame('empty', slackai_notify_reply($this->pdo, self::NOW, self::POST_CFG, 'Rec1', "  \n", '', 'dev@example.com', [], $never)['reason']);
        $this->assertSame('no_ticket', slackai_notify_reply($this->pdo, self::NOW, self::POST_CFG, 'RecNone', '답변', '', 'dev@example.com', [], $never)['reason']);
    }

    public function test_올리지_못해도_예외_없이_이유를_남긴다(): void
    {
        $jobId = $this->analyzed();
        $r = slackai_notify_job($this->pdo, self::NOW, self::POST_CFG, $jobId, '', fn() => ['ok' => false, 'error' => 'not_in_channel']);
        $this->assertSame(['posted' => false, 'reason' => 'not_in_channel'], $r);
        $r = slackai_notify_job($this->pdo, self::NOW, self::POST_CFG, $jobId, '', fn() => null);
        $this->assertSame('no_response', $r['reason']);
        $r = slackai_notify_job($this->pdo, self::NOW, self::POST_CFG, $jobId, '', function () { throw new \RuntimeException('끊김'); });
        $this->assertSame('exception: 끊김', $r['reason']);
        $this->assertSame(3, (int)$this->one("SELECT COUNT(*) FROM slackai_events WHERE type = 'notify.failed'"));
        $this->assertSame(0, (int)$this->one("SELECT COUNT(*) FROM slackai_events WHERE type IN ('notify.posted', 'reply.posted')"));
        $this->assertStringNotContainsString('xoxb', (string)$this->one("SELECT GROUP_CONCAT(detail) FROM slackai_events WHERE type = 'notify.failed'"));
        $this->assertNull(slackai_state($this->pdo, 'Rec1')['reply_posted']);

        // 새 글은 올라갔는데 답변이 실패하면, 다음에는 그 글의 스레드에 단다
        $calls = [];
        $r = slackai_notify_job($this->pdo, self::NOW, self::POST_CFG, $jobId, '', $this->slack($calls, [2 => 'ratelimited']));
        $this->assertSame(['posted' => false, 'reason' => 'ratelimited'], $r);
        $r = slackai_notify_job($this->pdo, self::NOW, self::POST_CFG, $jobId, '', $this->slack($calls));
        $this->assertCount(3, $calls);
        $this->assertSame('1796000000.000001', $calls[2][2]['thread_ts']);
        $this->assertTrue($r['posted']);
    }

    // ---------- 대학 찾기 (EnvHub) ----------

    /** EnvHub 표를 AI 쪽이 읽는 칸만 만들어 채운다 */
    private function envhub(): void
    {
        $this->pdo->exec("CREATE TABLE schools (id INT PRIMARY KEY, name VARCHAR(100), ver VARCHAR(20), dev VARCHAR(300), ops VARCHAR(300),
                          log VARCHAR(300), active TINYINT NOT NULL DEFAULT 1) DEFAULT CHARSET=utf8mb4");
        $this->pdo->exec("CREATE TABLE school_access (id INT PRIMARY KEY, school_id INT, repo TEXT, vpn VARCHAR(100)) DEFAULT CHARSET=utf8mb4");
        $this->pdo->exec("INSERT INTO schools (id, name, ver, dev, ops, active) VALUES
            (1, '가나대학교', '3.9', 'https://dev.gana.example', 'https://lms.gana.example', 1),
            (2, '다라대', '4.5', '', 'https://lms.dara.example', 1),
            (3, '다라대', '3.9', '', 'https://old.dara.example, https://old2.dara.example', 1),
            (4, '마바대', '3.9', '', 'https://lms.maba.example', 0)");
        $this->pdo->exec("INSERT INTO school_access (id, school_id, repo, vpn) VALUES
            (1, 1, 'svn://user:pw@10.0.0.1/gana/moodle', 'Arcon'),
            (2, 2, 'git clone https://git.example/dara/lxp.git lxp', ''),
            (3, 3, '담당자에게 문의', ''),
            (4, 4, 'svn://10.0.0.4/maba', '')");
    }

    public function test_저장소_칸에서_주소만_꺼낸다(): void
    {
        $this->assertSame('가나대', slackai_school_norm(' 가나 대학교 '));
        $this->assertSame('가나대', slackai_title_customer(' [가나대] 과제 문의 [긴급]'));
        $this->assertSame('', slackai_title_customer('과제 [가나대] 문의'));
        $this->assertSame(['url' => 'svn://10.0.0.1/gana/moodle', 'vcs' => 'svn'], slackai_repo_parse('svn://user:pw@10.0.0.1/gana/moodle'));
        $this->assertSame(['url' => 'https://git.example/dara/lxp.git', 'vcs' => 'git'], slackai_repo_parse('git clone https://tok@git.example/dara/lxp.git lxp'));
        $this->assertSame('svn', slackai_repo_parse('http://10.0.0.2/svn/abc')['vcs']);
        $this->assertSame(['url' => '', 'vcs' => ''], slackai_repo_parse('담당자에게 문의'));
    }

    public function test_티켓의_대학은_제목_다음_LMS_주소로_찾는다(): void
    {
        $this->assertSame('none', slackai_school_resolve($this->pdo, '[가나대] 문의')['status']);   // EnvHub 표가 없는 DB
        $this->envhub();

        $s = slackai_school_resolve($this->pdo, '[가나대] 과제 문의', '');
        $this->assertSame(['confirmed', 'title', '가나대학교', '3.9', 'svn://10.0.0.1/gana/moodle', 'svn', 'Arcon'],
                          [$s['status'], $s['by'], $s['name'], $s['ver'], $s['repo'], $s['vcs'], $s['vpn']]);

        $s = slackai_school_resolve($this->pdo, '[다라대] 문의', 'https://old.dara.example/');
        $this->assertSame(['ambiguous', ['다라대 4.5', '다라대 3.9']], [$s['status'], $s['candidates']]);   // 이름이 겹치면 고르지 않는다

        $s = slackai_school_resolve($this->pdo, '로그인 오류', 'old2.dara.example/course/view.php?id=3');
        $this->assertSame(['confirmed', 'lms', '3.9', ''], [$s['status'], $s['by'], $s['ver'], $s['repo']]);

        // LMS 칸이 비어 있으면 본문의 주소로. 슬랙 링크 표기(<주소|글>)와 다른 사이트 주소가 섞여 있어도 된다
        $s = slackai_school_resolve($this->pdo, '[유니] 문의', '', "관련 <https://coursemos.slack.com/x|티켓>\nhttps://lms.gana.example/\n확인 부탁");
        $this->assertSame(['confirmed', 'lms', '가나대학교'], [$s['status'], $s['by'], $s['name']]);
        $this->assertSame('none', slackai_school_resolve($this->pdo, '문의', 'https://nowhere.example', 'https://lms.gana.example/')['status']);   // LMS 칸이 있으면 그것만
        $this->assertSame('none', slackai_school_resolve($this->pdo, '[없는대] 문의', 'https://nowhere.example')['status']);
        $this->assertSame('none', slackai_school_resolve($this->pdo, '[마바대] 문의', 'https://lms.maba.example')['status']);   // 쓰지 않는 대학
    }

    public function test_댓글에서_멘션할_수_있는_사람들(): void
    {
        require_once __DIR__ . '/../lib/comments.php';
        $this->assertSame([], slackai_people($this->pdo));   // 사용자 아이디 칸이 없는 DB
        $this->pdo->exec("ALTER TABLE requests ADD COLUMN req_id VARCHAR(32) NULL, ADD COLUMN asg_id VARCHAR(255) NULL");
        $add = function (string $id, string $reqId, string $req, string $asgId, string $asg): void {
            $this->pdo->prepare("INSERT INTO requests (id, title, req_id, req, asg_id, asg) VALUES (?,?,?,?,?,?)")->execute([$id, '문의', $reqId, $req, $asgId, $asg]);
        };
        $add('RecP1', 'U0REQ1', '정요청', 'U0DEV1,U0DEV2', '김개발, 이지원');
        $add('RecP2', 'U0REQ1', '정요청', 'U0DEV1', '김개발');
        $add('RecP3', 'U0REQ2', '오학사', '', '—');
        $add('RecP4', 'U0GONE', 'U0GONE', 'U0DEV1', '김개발');   // 이름을 못 찾은 사람은 뺀다
        $add('RecP5', '', '—', 'bad id', '누군가');              // 슬랙 아이디가 아니면 뺀다

        // 요청자와 담당자를 합쳐 한 사람은 한 번만. 티켓에 자주 나온 사람이 앞에 온다
        $this->assertSame([['id' => 'U0DEV1', 'name' => '김개발'], ['id' => 'U0REQ1', 'name' => '정요청'],
                           ['id' => 'U0REQ2', 'name' => '오학사'], ['id' => 'U0DEV2', 'name' => '이지원']], slackai_people($this->pdo));
        $this->assertSame([['id' => 'U0DEV1', 'name' => '김개발']], slackai_people($this->pdo, 1));
    }

    public function test_접속정보를_열어_볼_대학(): void
    {
        $this->assertSame([], slackai_access_schools($this->pdo, ['status' => 'none'], 'https://lms.gana.example'));   // EnvHub 표가 없는 DB
        $this->envhub();
        $pick = fn($title, $lms = '', $body = '') => slackai_access_schools($this->pdo, slackai_school_resolve($this->pdo, $title, $lms, $body), $lms);

        $this->assertSame([['id' => 1, 'name' => '가나대학교 3.9']], $pick('[가나대] 과제 문의'));   // 제목으로 찾은 대학
        $this->assertSame([['id' => 2, 'name' => '다라대 4.5'], ['id' => 3, 'name' => '다라대 3.9']], $pick('[다라대] 문의'));   // 여럿이면 모두
        $this->assertSame([['id' => 3, 'name' => '다라대 3.9']], $pick('로그인 오류', 'old2.dara.example/course/view.php?id=3'));
        $this->assertSame([['id' => 1, 'name' => '가나대학교 3.9']], $pick('[유니] 문의', '', "https://lms.gana.example/\n확인 부탁"));   // 본문의 주소

        // 대학을 못 찾은 티켓: 업무 화면과 같은 규칙(LMS 칸 주소의 호스트 = 운영 주소의 호스트, www. 는 무시, 접속 정보가 아직 없는 대학도)
        $this->pdo->exec("INSERT INTO schools (id, name, ver, dev, ops, active) VALUES (5, '사아대', '4.5', '', 'https://www.lms.saa.example', 1)");
        $this->assertSame([['id' => 5, 'name' => '사아대 4.5']], $pick('문의', 'https://lms.saa.example/login/index.php'));
        $this->assertSame([['id' => 1, 'name' => '가나대학교 3.9']], $pick('문의', 'https://www.lms.gana.example/'));
        $this->assertSame([], $pick('문의', 'https://nowhere.example'));
        $this->assertSame([], $pick('[마바대] 문의', 'https://lms.maba.example'));   // 쓰지 않는 대학
        $this->assertSame([], $pick('문의'));

        // 화면이 받는 티켓 상태에는 번호와 이름만 실린다(접속 정보는 싣지 않는다)
        $this->ticket('RecAcc', ['title' => '[가나대] 접속 문의']);
        $v = slackai_view($this->pdo, self::CFG, 'RecAcc');
        $this->assertSame([['id' => 1, 'name' => '가나대학교 3.9']], $v['access']);
    }

    // ---------- 처리 지침 ----------

    private function playbook(array $o = []): int
    {
        return slackai_playbook_save($this->pdo, self::NOW, $o + [
            'kind' => 'reply', 'name' => '강좌 안내', 'match_hint' => '강좌 번호를 주고 안내를 요청하는 문의',
            'reply_tpl' => '안녕하세요. {course} 강좌는 설정에서 바꾸실 수 있습니다.',
            'args' => [['name' => 'course', 'regex' => '\d{1,6}', 'desc' => '강좌 번호']], 'auto' => 1,
        ], 'dev@example.com');
    }

    /** 처리 지침마다 자동화 문서(md)를 붙인다: 저장·비우기, 모델에게는 앞부분만, 너무 크면 거절 */
    public function test_처리_지침에_자동화_문서를_붙인다(): void
    {
        $id = $this->playbook(['doc_md' => "# 처리 순서\r\n1. 강좌 번호 확인\r\n"]);
        $this->assertSame("# 처리 순서\n1. 강좌 번호 확인", slackai_playbook($this->pdo, $id)['doc_md']);

        $forModel = slackai_playbooks_for_worker($this->pdo)[0];
        $this->assertSame("# 처리 순서\n1. 강좌 번호 확인", $forModel['doc']);
        require_once __DIR__ . '/../lib/triage.php';
        $this->assertStringContainsString('1. 강좌 번호 확인', slackai_t_playbooks_block([$forModel]));

        $this->playbook(['id' => $id, 'doc_md' => str_repeat('가', 5000)]);
        $this->assertSame(SLACKAI_PLAYBOOK_DOC_MODEL, strlen(slackai_playbooks_for_worker($this->pdo)[0]['doc']) + 1);   // 한글 3바이트 경계에서 자른다
        $this->playbook(['id' => $id]);
        $this->assertNull(slackai_playbook($this->pdo, $id)['doc_md']);

        $this->expectException(SlackAiError::class);
        $this->playbook(['id' => $id, 'doc_md' => str_repeat('a', SLACKAI_PLAYBOOK_DOC_MAX + 1)]);
    }

    public function test_처리_지침은_값을_확인하고_저장한다(): void
    {
        $bad = [
            ['kind' => 'shell'],
            ['name' => ' '],
            ['reply_tpl' => ''],
            ['reply_tpl' => '{course} {other}'],
            ['args' => [['name' => 'Course', 'regex' => '\d+']]],
            ['args' => [['name' => 'course', 'regex' => '(']]],
            ['args' => [['name' => 'course', 'regex' => '\d+'], ['name' => 'course', 'regex' => '\d+']]],
            ['kind' => 'action', 'script' => ''],
            ['kind' => 'action', 'script' => 'cli/run.php; rm -rf /'],
            ['kind' => 'action', 'script' => 'cli/run.php --all'],
            ['kind' => 'fix', 'guide' => ''],
            ['id' => 999],
        ];
        foreach ($bad as $i => $o) {
            try {
                $this->playbook($o);
                $this->fail("잘못된 처리 지침이 저장됐다: {$i}");
            } catch (SlackAiError $e) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, (int)$this->one("SELECT COUNT(*) FROM slackai_playbooks"));

        $id = $this->playbook();
        $fix = $this->playbook(['kind' => 'fix', 'name' => '문구 수정', 'guide' => 'lang 파일만 고친다', 'reply_tpl' => '', 'args' => [], 'auto' => 0]);
        $this->assertSame(0, slackai_playbook($this->pdo, $fix)['auto']);                       // 적용 방식: 개발자 확인 후 진행
        $this->playbook(['id' => $id, 'name' => '강좌 안내 2', 'enabled' => 0]);
        $this->assertSame(['강좌 안내 2', 0], [slackai_playbook($this->pdo, $id)['name'], slackai_playbook($this->pdo, $id)['enabled']]);

        // 워커에게는 고를 때 필요한 것만 간다(꺼진 것, 답변 틀, 스크립트, 정규식은 보내지 않는다)
        $w = slackai_playbooks_for_worker($this->pdo);
        $this->assertSame([$fix], array_column($w, 'id'));
        $this->assertSame(['id', 'kind', 'name', 'match_hint', 'guide', 'doc', 'args'], array_keys($w[0]));
        $this->assertSame('lang 파일만 고친다', $w[0]['guide']);

        slackai_playbook_delete($this->pdo, self::NOW, $fix, 'dev@example.com');
        $this->assertNull(slackai_playbook($this->pdo, $fix));
    }

    public function test_처리_지침_인자는_정규식으로_다시_확인한다(): void
    {
        $pb = slackai_playbook($this->pdo, $this->playbook());
        $ok = slackai_playbook_apply($pb, ['course' => ' 123 ', 'extra' => 'x']);
        $this->assertSame([true, ['course' => '123'], '안녕하세요. 123 강좌는 설정에서 바꾸실 수 있습니다.', ''], [$ok['ok'], $ok['args'], $ok['reply'], $ok['command']]);
        foreach ([[], ['course' => ''], ['course' => '12a'], ['course' => "1\n2"], ['course' => ['1']]] as $v) {
            $r = slackai_playbook_apply($pb, $v);
            $this->assertSame([false, '', ''], [$r['ok'], $r['reply'], $r['command']]);
            $this->assertCount(1, $r['errors']);
        }

        // 스크립트: 등록된 경로에 확인된 인자만 붙는다. 값은 따옴표로 감싼다
        $act = slackai_playbook($this->pdo, $this->playbook(['kind' => 'action', 'name' => '링크 생성', 'script' => 'local/ubion/cli/make_link.php',
            'reply_tpl' => '링크입니다: {result}', 'args' => [['name' => 'course', 'regex' => '\d+'], ['name' => 'title', 'regex' => '[^\n]{1,50}']]]));
        $r = slackai_playbook_apply($act, ['course' => '7', 'title' => 'a b; echo x']);
        $this->assertTrue($r['ok']);
        $this->assertSame('local/ubion/cli/make_link.php --course=' . escapeshellarg('7') . ' --title=' . escapeshellarg('a b; echo x'), $r['command']);
        $this->assertSame('', slackai_playbook_apply($act, ['course' => '7'])['command']);
    }

    public function test_맞은_처리_지침이_답변과_자동_여부를_정한다(): void
    {
        $id = $this->playbook();
        $cases = [
            // [모델이 보낸 값, 바로 답변, 답변 시작]
            [['playbook_args' => ['course' => '123'], 'playbook_conf' => 0.9, 'can_answer' => false], 1, '안녕하세요. 123 강좌는'],
            [['playbook_args' => ['course' => '123'], 'playbook_conf' => 0.5], 0, '안녕하세요. 123 강좌는'],     // 신뢰도 낮음
            [['playbook_args' => ['course' => '12; x'], 'playbook_conf' => 0.9], 0, '안녕하세요. **설정**'],     // 인자 확인 실패: 모델의 초안이 남고 자동은 아니다
            [['playbook_args' => 'course=1', 'playbook_conf' => 0.9], 0, '안녕하세요. **설정**'],
        ];
        foreach ($cases as $i => [$resolve, $can, $starts]) {
            $this->pdo->exec("DELETE FROM requests");
            $this->analyzed($resolve + ['playbook_id' => $id]);
            $a = slackai_state($this->pdo, 'Rec1')['analysis'];
            $this->assertSame([$id, $can], [(int)$a['playbook_id'], $a['can_answer']], "경우 {$i}");
            $this->assertStringStartsWith($starts, $a['reply_md'], "경우 {$i}");
        }
        $v = slackai_playbook_for_analysis($this->pdo, $a);
        $this->assertSame([false, false, ['인자 확인 실패', '실행 결과가 들어가야 하는 답변']], [$v['ok'], $v['auto_ready'], $v['auto_blockers']]);

        // 자동이 꺼진 처리 지침: 답변 틀은 쓰지만 봇이 스스로 달지는 않는다(모델이 바로 답변할 수 있다고 해도)
        $this->playbook(['id' => $id, 'auto' => 0]);
        $this->pdo->exec("DELETE FROM requests");
        $this->analyzed(['playbook_id' => $id, 'playbook_args' => ['course' => '5'], 'playbook_conf' => 1, 'can_answer' => true]);
        $s = slackai_state($this->pdo, 'Rec1');
        $this->assertSame(0, $s['analysis']['can_answer']);
        $this->assertSame(['테스트로 설정돼 있음'], slackai_playbook_for_analysis($this->pdo, $s['analysis'])['auto_blockers']);
        // 테스트 지침: 실제 티켓에는 달지 않고, 달았을 답변을 시험 채널에 알린다
        $sent = [];
        $post = function ($method, $token, $fields) use (&$sent) { $sent[] = $fields; return ['ok' => true, 'ts' => '1700000000.' . count($sent)]; };
        $jobId = (int)$this->one("SELECT job_id FROM slackai_analysis WHERE request_id = 'Rec1'");
        $r = slackai_notify_job($this->pdo, self::NOW, ['post_token' => 'xoxb-test', 'post_channel' => 'C0TEST'] + self::CFG, $jobId, '', $post);
        $this->assertSame([true, 'note', 'C0TEST'], [$r['posted'], $r['mode'], end($sent)['channel']]);
        $this->assertStringContainsString('[테스트] 안내 답변', end($sent)['text']);
        $this->assertStringContainsString('5 강좌', end($sent)['text']);
        $this->assertSame(0, (int)$this->one("SELECT COUNT(*) FROM slackai_events WHERE type = 'reply.posted'"));

        // 없는·꺼진 처리 지침 번호는 버린다
        $this->playbook(['id' => $id, 'enabled' => 0]);
        foreach ([$id, 9999, 'x'] as $pid) {
            $this->pdo->exec("DELETE FROM requests");
            $this->analyzed(['playbook_id' => $pid, 'playbook_args' => ['course' => '5'], 'playbook_conf' => 1]);
            $a = slackai_state($this->pdo, 'Rec1')['analysis'];
            $this->assertSame([null, null, 1], [$a['playbook_id'], $a['playbook_args'], $a['can_answer']]);
        }
    }

    public function test_스크립트_처리_지침은_명령만_보여_주고_실행하지_않는다(): void
    {
        $this->envhub();
        $id = $this->playbook(['kind' => 'action', 'name' => '링크 생성', 'script' => 'cli/make_link.php', 'reply_tpl' => '링크입니다: {result}']);
        $this->analyzed(['playbook_id' => $id, 'playbook_args' => ['course' => '77'], 'playbook_conf' => 0.95, 'can_answer' => true]);
        $s = slackai_state($this->pdo, 'Rec1');
        $this->assertSame(0, $s['analysis']['can_answer']);
        $v = slackai_playbook_for_analysis($this->pdo, $s['analysis'], slackai_school_resolve($this->pdo, '[가나대] 문의'));
        $this->assertSame('cli/make_link.php --course=' . escapeshellarg('77'), $v['command']);
        $this->assertSame([false, ['조치를 실행한 뒤에 답변한다', '실행 결과가 들어가야 하는 답변']], [$v['auto_ready'], $v['auto_blockers']]);
        $this->assertContains('대학이 하나로 정해지지 않음', slackai_playbook_for_analysis($this->pdo, $s['analysis'], ['status' => 'ambiguous'])['auto_blockers']);
    }

    public function test_커밋과_적용은_대학과_저장소가_정해져야_한다(): void
    {
        $this->ticket('Rec1');
        $msg = function (string $rid) {
            try {
                slackai_school_input($this->pdo, $rid);
            } catch (SlackAiError $e) {
                return $e->getMessage();
            }
            return '';
        };
        $this->assertStringContainsString('찾지 못했습니다', $msg('Rec1'));
        $this->envhub();
        $this->ticket('Rec2', ['title' => '[다라대] 문의']);
        $this->ticket('Rec3', ['title' => '주소로 찾는 문의']);
        $this->pdo->exec("UPDATE requests SET lms = 'https://old.dara.example/x' WHERE id = 'Rec3'");
        $this->assertStringContainsString('하나로 정해지지', $msg('Rec2'));
        $this->assertStringContainsString('저장소 주소가 없습니다', $msg('Rec3'));
        $this->assertStringContainsString('티켓이 없습니다', $msg('RecNone'));

        $in = slackai_school_input($this->pdo, 'Rec1', fn() => '댓글');
        $this->assertSame(['id' => 1, 'name' => '가나대학교', 'ver' => '3.9', 'repo' => 'svn://10.0.0.1/gana/moodle', 'vcs' => 'svn', 'vpn' => 'Arcon'], $in['school']);
        $this->assertSame(['request', 'school'], array_keys($in));
        $this->assertSame('', $in['request']['comments']);   // 댓글이 없는 티켓은 읽지 않는다
    }

    // ---------- 반려 ----------

    public function test_반려는_다시_분석하면_풀린다(): void
    {
        $this->ticket('Rec1');
        try {
            slackai_reject($this->pdo, self::NOW, 'Rec1', 'dev@example.com', '');
            $this->fail('분석이 없는데 반려됐다');
        } catch (SlackAiError $e) {
            $this->addToAssertionCount(1);
        }
        $this->pdo->exec("DELETE FROM requests");
        $this->analyzed();
        slackai_reject($this->pdo, self::NOW + 10, 'Rec1', 'dev@example.com', '원인이 다름');
        $a = slackai_state($this->pdo, 'Rec1')['analysis'];
        $this->assertSame(['dev@example.com', '원인이 다름'], [$a['rejected_by'], $a['reject_reason']]);
        $this->assertSame(1, (int)$this->one("SELECT COUNT(*) FROM slackai_events WHERE type = 'analysis.rejected'"));

        $job = $this->claimed('Rec1', 'pc:1', self::NOW + 60);
        $this->done($job, ['analysis' => ['summary_md' => '- 새 요약'], 'similar' => []], self::NOW + 60);
        $this->assertNull(slackai_state($this->pdo, 'Rec1')['analysis']['rejected_at']);
    }

    // ---------- 실제 티켓 스레드 ----------

    public function test_허용한_리스트만_실제_티켓_스레드에_단다(): void
    {
        $c = slackai_cfg(['slackai_post_boards' => [self::BOARD, ''], 'slackai_ask_info' => 1, 'slackai_code_auto' => 'yes']);
        $this->assertSame([self::BOARD], $c['post_boards']);
        $this->assertArrayNotHasKey('ask_info', $c);   // 뺀 기능의 설정은 읽지 않는다
        $this->assertArrayNotHasKey('code_auto', $c);
        $this->assertSame([], slackai_cfg([])['post_boards']);

        $cfg = ['post_token' => 'xoxb-test', 'post_boards' => [self::BOARD], 'board_channels' => [self::BOARD => 'C0REAL']];
        $this->assertSame(['mode' => 'ticket', 'channel' => 'C0REAL'], slackai_notify_target($cfg, ['list_id' => self::BOARD]));
        $this->assertSame('off', slackai_notify_target($cfg, ['list_id' => 'F0OTHER'])['mode']);                       // 목록에 없고 시험 채널도 없다
        $this->assertSame('channel', slackai_notify_target($cfg + self::POST_CFG, ['list_id' => 'F0OTHER'])['mode']);
        $this->assertSame('off', slackai_notify_target(['post_token' => ''] + $cfg, ['list_id' => self::BOARD])['mode']);

        $jobId = $this->analyzed();
        $calls = []; $asked = [];
        $find = function ($token, $channel, $created, $rid) use (&$asked) {
            $asked[] = [$token, $channel, $created, $rid];
            return '1795990000.000100';
        };
        $r = slackai_notify_job($this->pdo, self::NOW, $cfg, $jobId, self::LIST_URL, $this->slack($calls), $find);
        $this->assertSame(['posted' => true, 'mode' => 'ticket', 'channel' => 'C0REAL', 'thread_ts' => '1795990000.000100', 'ts' => '1796000000.000001'], $r);
        $this->assertSame([['xoxb-test', 'C0REAL', self::NOW - 3600, 'Rec1']], $asked);
        $this->assertCount(1, $calls);                                                          // 티켓 글을 새로 올리지 않는다
        $this->assertSame(['C0REAL', '1795990000.000100'], [$calls[0][2]['channel'], $calls[0][2]['thread_ts']]);
        $this->assertSame(0, (int)$this->one("SELECT COUNT(*) FROM slackai_events WHERE type = 'notify.posted'"));

        // 댓글 스레드가 없거나 채널을 모르면 올리지 않는다
        $never = function () { $this->fail('스레드가 없는데 슬랙에 올렸다'); };
        $this->assertSame('no_thread', slackai_notify_reply($this->pdo, self::NOW, $cfg, 'Rec1', '답변', '', 'dev@example.com', [], $never, fn() => null)['reason']);
        $this->assertSame('no_thread', slackai_notify_reply($this->pdo, self::NOW, $cfg, 'Rec1', '답변', '', 'dev@example.com', [], $never)['reason']);
        $this->assertSame('no_board_channel', slackai_notify_reply($this->pdo, self::NOW, ['board_channels' => []] + $cfg, 'Rec1', '답변', '', 'dev@example.com', [], $never, $find)['reason']);
    }

    public function test_자동화_지침이_실제_티켓에_답하면_시험_채널에도_알린다(): void
    {
        $id = $this->playbook();   // 자동화로 둔 안내 지침
        $jobId = $this->analyzed(['playbook_id' => $id, 'playbook_args' => ['course' => '5'], 'playbook_conf' => 1, 'can_answer' => true]);
        $cfg = self::POST_CFG + ['post_boards' => [self::BOARD], 'board_channels' => [self::BOARD => 'C0REAL'], 'ticket_mark' => false];
        $calls = [];
        $r = slackai_notify_job($this->pdo, self::NOW, $cfg, $jobId, self::LIST_URL, $this->slack($calls), fn() => '1795990000.000100');
        $this->assertSame([true, 'ticket'], [$r['posted'], $r['mode']]);
        // 답변은 실제 티켓 스레드에, 알림은 시험 채널(티켓 글 + 그 스레드의 알림)에
        $this->assertSame(['C0REAL', 'C0TEST', 'C0TEST'], array_map(fn($c) => $c[2]['channel'], $calls));
        $this->assertStringContainsString('5 강좌는 설정에서 바꾸실 수 있습니다', $calls[0][2]['text']);
        $note = $calls[2][2]['text'];
        $this->assertStringContainsString('*[자동화] 안내 답변 — 실제 티켓에 답변을 달았습니다*', $note);
        $this->assertStringContainsString('처리 지침: 강좌 안내 (자동화)', $note);
        $this->assertStringContainsString('처리 결과 #' . $this->one("SELECT id FROM slackai_results WHERE mode = 'auto'"), $note);
        $this->assertStringNotContainsString('테스트 실행입니다', $note);
    }

    // ---------- 지표·화면 ----------

    public function test_지표(): void
    {
        $empty = slackai_stats($this->pdo, self::CFG, self::NOW);
        $this->assertSame([0, null, null, ['test' => 0, 'auto' => 0, 'manual' => 0, 'failed' => 0], []], [$empty['tickets'], $empty['cost_per_ticket'], $empty['reactions'], $empty['results'], $empty['types']]);

        $jobId = $this->analyzed();
        $calls = [];
        slackai_notify_job($this->pdo, self::NOW, self::POST_CFG, $jobId, self::LIST_URL, $this->slack($calls));
        slackai_notify_reply($this->pdo, self::NOW + 60, self::POST_CFG, 'Rec1', '답변', self::LIST_URL, 'dev@example.com', [], $this->slack($calls));
        slackai_notify_reply($this->pdo, self::NOW + 60, self::POST_CFG, 'Rec1', '답변', self::LIST_URL, 'dev@example.com', ['edited' => true], $this->slack($calls));
        slackai_reject($this->pdo, self::NOW + 90, 'Rec1', 'dev@example.com', '');

        $s = slackai_stats($this->pdo, self::CFG, self::NOW + 100);
        $this->assertSame(['done' => 1, 'failed' => 0], $s['jobs']['triage']);
        $this->assertSame([1, 0.05, 0.05, 10.0], [$s['tickets'], $s['cost_usd'], $s['cost_per_ticket'], $s['daily_usd']]);
        $this->assertSame(['auto' => 1], $s['replies']);   // 사람이 단 답변은 세지 않는다
        $this->assertSame(1, $s['rejected']);
        $this->assertSame([['type' => 'question', 'count' => 1, 'can_answer' => 1, 'needs_dev' => 0, 'playbook' => 0]], $s['types']);
        $this->assertSame(0, slackai_stats($this->pdo, self::CFG, self::NOW + 40 * 86400)['tickets']);   // 기간 밖
    }

    public function test_패널이_받는_상태(): void
    {
        require_once __DIR__ . '/../lib/view.php';
        $v = slackai_view($this->pdo, [], 'RecNone');
        $this->assertSame([null, null, null, null, 'none'], [$v['analysis'], $v['proposal'], $v['ship_job'], $v['playbook'], $v['school']['status']]);
        foreach (['code', 'code_job', 'fix_job', 'qna', 'qna_job', 'ask', 'post', 'can_post', 'fix_enabled', 'commit_job', 'deploy_job', 'practice', 'commit_enabled', 'deploy_enabled'] as $gone) $this->assertArrayNotHasKey($gone, $v);

        $this->envhub();
        $id = $this->playbook();
        $this->analyzed(['playbook_id' => $id, 'playbook_args' => ['course' => '5'], 'playbook_conf' => 1]);
        slackai_enqueue($this->pdo, self::NOW, 'reply', 'Rec1', [], 'dev@example.com');
        slackai_enqueue($this->pdo, self::NOW + 1, 'reply', 'Rec1', [], 'dev@example.com');   // 열린 일감은 하나
        $v = slackai_view($this->pdo, self::POST_CFG, 'Rec1');
        $this->assertSame(['queued', true], [$v['reply_job']['status'], $v['playbook']['auto_ready']]);
        $this->assertArrayNotHasKey('kind', $v['reply_job']);
        $this->assertSame(['confirmed', '가나대학교', 'svn', true, 'Arcon'], [$v['school']['status'], $v['school']['name'], $v['school']['vcs'], $v['school']['has_repo'], $v['school']['vpn']]);
        $this->assertStringNotContainsString('10.0.0.1', json_encode($v));                      // 저장소 주소는 화면으로 보내지 않는다
        $this->assertSame('triage', $v['job']['kind']);

        // 사람이 ai-coach 로 처리한 기록은 그 티켓에 바로 실린다(이름표와 패치 포함, 다른 티켓의 기록은 빼고)
        $this->assertSame([], $v['coach']);
        $rec = fn($ticket, $over = []) => slackai_coach_record($this->pdo, ['ticket_id' => $ticket] + slackai_coach_clean($over + [
            'ticket_url' => 'https://x.slack.com/lists/T1/F1?record_id=RecAAAAAA1', 'summary' => '요약', 'cause' => '원인', 'handling' => 'code_common',
            'topic_key' => 'api-param', 'topic_label' => 'API 매개 변수 오류', 'source_dep' => 'common', 'auto_level' => 'approve', 'route' => 'B',
            'diff' => "--- a/x.php\n+++ b/x.php\n@@ -1 +1 @@\n-a\n+b\n"]), ['id' => 7, 'name' => '홍길동'], '2026-12-12 10:00:00');
        $rec('Rec1');
        $rec('Rec2', ['summary' => '다른 티켓']);
        $c = slackai_view($this->pdo, self::POST_CFG, 'Rec1')['coach'];
        $this->assertCount(1, $c);
        $this->assertSame(['요약', '홍길동', '공통 소스 수정', '공통 소스', '승인 뒤 자동', '코드 확인', 'API 매개 변수 오류', true, false],
                          [$c[0]['summary'], $c[0]['user_name'], $c[0]['handling_label'], $c[0]['source_label'], $c[0]['auto_label'], $c[0]['route_label'],
                           $c[0]['topic_label'], str_contains($c[0]['diff'], '+b'), $c[0]['diff_cut']]);
    }

    // ------------------------------------------------------------------ 운영 조치
    private const ACT = ['action_mode' => 'apply',
                         'post_channel' => 'C0TEST', 'post_token' => 'xoxb-test'];

    private function cronTicket(array $pb = []): int
    {
        $this->envhub();
        $id = $this->playbook($pb + ['kind' => 'action', 'name' => '크론 되살리기', 'match_hint' => '크론이 돌지 않는다는 문의',
                                     'script' => 'builtin:cronfix', 'reply_tpl' => '', 'args' => [], 'auto' => 1]);
        $this->analyzed(['playbook_id' => $id, 'playbook_args' => [], 'playbook_conf' => 0.95]);
        return $id;
    }

    private function actionJob(int $now = self::NOW): ?array
    {
        return slackai_claim($this->pdo, self::CFG, $now, 'pc:1') ?: null;
    }

    public function test_크론_조치는_미리_보기_실행_확인을_거쳐_완료_답변을_단다(): void
    {
        $cfg = self::CFG + self::ACT;
        $this->cronTicket();
        $triage = (int)$this->one("SELECT id FROM slackai_jobs WHERE kind = 'triage'");
        $this->assertSame(0, slackai_state($this->pdo, 'Rec1')['analysis']['can_answer']);   // 조치 전에는 답변하지 않는다
        $calls = [];
        $this->assertSame('preview', slackai_action_after($this->pdo, self::NOW, $cfg, $triage, '', $this->slack($calls)));

        $job = $this->actionJob();
        $this->assertSame(['action', 'preview'], [$job['kind'], json_decode($job['params'], true)['step']]);
        $in = slackai_action_input($this->pdo, $cfg, 'Rec1', json_decode($job['params'], true));
        $this->assertSame(['preview', 'ops', ['builtin' => 'cronfix', 'args' => []], 1], [$in['step'], $in['target'], $in['spec'], $in['school']['id']]);
        $hash = str_repeat('a', 64);
        $this->done($job, ['action' => ['ok' => true, 'changed' => true, 'hash' => $hash, 'server' => '운영서버 1 10.0.0.1', 'summary' => '줄 1개를 되살립니다',
                                        'lines' => [['no' => 2, 'target' => 'cron', 'active' => false, 'restore' => true, 'text' => '#*/15 * * * * …']]]]);
        $a = slackai_action_get($this->pdo, 'Rec1');
        $this->assertSame(['previewed', true, $hash], [$a['state'], $a['preview']['changed'], $a['preview']['hash']]);

        // 자동 조건(자동 실행 켜짐 · 처리 지침 자동 · 신뢰도 · 운영 허용)을 채웠으므로 실행으로 잇는다
        $this->assertSame('apply', slackai_action_after($this->pdo, self::NOW, $cfg, (int)$job['id'], '', $this->slack($calls)));
        $this->assertStringStartsWith('*[자동화] 서버 조치 — 진행중*', end($calls)[2]['text']);
        $job = $this->actionJob();
        $in = slackai_action_input($this->pdo, $cfg, 'Rec1', json_decode($job['params'], true));
        $this->assertSame(['apply', $hash], [$in['step'], $in['previous']['hash']]);
        $this->done($job, ['action' => ['ok' => true, 'changed' => true, 'backup' => '/root/crontab.slackai.x.bak', 'restored' => ['cron', 'evil'],
                                        'baseline' => ['cron' => 5, 'haksa' => 9], 'summary' => '되살렸습니다']]);
        $this->assertSame('verify_wait', slackai_action_get($this->pdo, 'Rec1')['state']);
        $this->assertSame('verify', slackai_action_after($this->pdo, self::NOW, $cfg, (int)$job['id'], '', $this->slack($calls)));
        $this->assertNull($this->actionJob());   // 확인은 15분 뒤에야 가져갈 수 있다

        $later = self::NOW + SLACKAI_ACTION_VERIFY_WAIT + 1;
        $job = $this->actionJob($later);
        $in = slackai_action_input($this->pdo, $cfg, 'Rec1', json_decode($job['params'], true));
        $this->assertSame(['verify', ['cron' => 5, 'haksa' => 9]], [$in['step'], $in['previous']['baseline']]);
        $this->done($job, ['action' => ['ok' => false, 'pending' => true, 'summary' => '아직 실행 기록이 없습니다']], $later);
        $this->assertSame(['verify_wait', 1], [slackai_action_get($this->pdo, 'Rec1')['state'], slackai_action_get($this->pdo, 'Rec1')['verify_tries']]);
        $this->assertSame('verify', slackai_action_after($this->pdo, $later, $cfg, (int)$job['id'], '', $this->slack($calls)));

        $later2 = $later + SLACKAI_ACTION_VERIFY_WAIT + 1;
        $job = $this->actionJob($later2);
        $this->done($job, ['action' => ['ok' => true, 'summary' => '실행 기록 확인']], $later2);
        $a = slackai_action_get($this->pdo, 'Rec1');
        $this->assertSame(['done', '/root/crontab.slackai.x.bak', true], [$a['state'], $a['result']['backup'], $a['result']['verify_ok']]);
        $this->assertStringContainsString('다시 활성화', $a['reply_md']);
        $this->assertSame($a['reply_md'], slackai_state($this->pdo, 'Rec1')['analysis']['reply_md']);   // 답변 초안 자리에도 들어간다
        $this->assertCount(2, $calls);   // 티켓 글 + 진행중 알림(실행을 시작할 때 올라간 것)

        $this->assertSame('replied', slackai_action_after($this->pdo, $later2, $cfg, (int)$job['id'], '', $this->slack($calls)));
        $this->assertCount(4, $calls);   // 티켓 글 + 진행중 알림 + 완료 답변 + 처리 완료 알림
        $this->assertStringContainsString('다시 활성화', $calls[2][2]['text']);
        // 자동화로 실제 처리한 건은 시험 채널의 그 티켓 스레드에 알린다(답변이 어디에 달렸는지 함께 적는다)
        // 봇이 실제 티켓에 쓸 수 없는 리스트: 채널을 불러 사람이 티켓에 답변을 달게 한다. 달 답변을 통째로 적어 준다
        $this->assertStringStartsWith('<!channel> *[자동화] 서버 조치 — 처리 완료: 아래 답변을 티켓에 달아 주세요*', $calls[3][2]['text']);
        $this->assertStringContainsString('확인요청(운영서버반영)', $calls[3][2]['text']);
        $this->assertStringContainsString("*티켓에 달 답변*\n" . slackai_mrkdwn_from_md($a['reply_md']), $calls[3][2]['text']);
        $this->assertSame('true', $calls[3][2]['reply_broadcast']);
        $this->assertArrayNotHasKey('reply_broadcast', $calls[2][2]);
        $this->assertSame($calls[2][2]['thread_ts'], $calls[3][2]['thread_ts']);
        $this->assertStringNotContainsString('테스트 실행입니다', $calls[3][2]['text']);
        $this->assertSame('posted_before', slackai_action_after($this->pdo, $later2, $cfg, (int)$job['id'], '', $this->slack($calls)));
        $this->assertSame(1, slackai_stats($this->pdo, $cfg, $later2)['replies']['auto']);
    }

    public function test_조치는_설정과_미리_보기_없이는_실행되지_않는다(): void
    {
        $this->cronTicket(['auto' => 0]);
        $by = 'dev@example.com';
        $fails = function (array $cfg, string $step, string $msg) use ($by) {
            try {
                slackai_action_request($this->pdo, self::NOW, self::CFG + $cfg, 'Rec1', $step, $by);
                $this->fail("거절돼야 한다: {$msg}");
            } catch (SlackAiError $e) {
                $this->assertStringContainsString($msg, $e->getMessage());
            }
        };
        $fails([], 'preview', '꺼져');                                                        // 기본은 꺼짐
        $fails(['action_mode' => 'preview'], 'apply', '미리 보기만');
        $fails(self::ACT, 'apply', '미리 보기를 먼저');
        $fails(self::ACT, 'rm', '모르는 단계');

        $cfg = self::CFG + self::ACT;
        $r = slackai_action_request($this->pdo, self::NOW, $cfg, 'Rec1', 'preview', $by);
        $this->assertTrue($r['created']);
        $job = $this->actionJob();
        // 판단이 갈리는 경우(주석 줄이 여러 개): 바꿀 것이 없다고 나오면 실행을 받지 않는다
        $this->done($job, ['action' => ['ok' => true, 'changed' => false, 'hash' => str_repeat('b', 64), 'notes' => ['cron: 주석 처리된 줄이 2개']]]);
        $fails(self::ACT, 'apply', '바꿀 것이 없다');
        $this->assertSame('wait_human', slackai_action_after($this->pdo, self::NOW, $cfg, (int)$job['id'], '', fn() => null));

        // 바꿀 것이 있어도 처리 지침의 자동이 꺼져 있으면 사람이 [실행] 을 눌러야 한다
        slackai_action_request($this->pdo, self::NOW, $cfg, 'Rec1', 'preview', $by);
        $job = $this->actionJob();
        $this->done($job, ['action' => ['ok' => true, 'changed' => true, 'hash' => str_repeat('c', 64)]]);
        // 테스트 지침: 실행하지 않고 미리 보기 결과를 시험 채널에 알린다
        $sent = [];
        $post = function ($method, $token, $fields) use (&$sent) { $sent[] = $fields; return ['ok' => true, 'ts' => '1700000000.' . count($sent)]; };
        $this->assertSame('wait_human', slackai_action_after($this->pdo, self::NOW, ['post_token' => 'xoxb-test', 'post_channel' => 'C0TEST'] + $cfg, (int)$job['id'], '', $post));
        $this->assertStringContainsString('[테스트] 서버 조치 미리 보기', end($sent)['text']);
        $this->assertStringContainsString('실행하지 않았습니다', end($sent)['text']);
        $this->pdo->exec("UPDATE slackai_actions SET updated_at = '" . slackai_dt(self::NOW - 3700) . "'");
        $fails(self::ACT, 'apply', '1시간');
        $this->pdo->exec("UPDATE slackai_actions SET updated_at = '" . slackai_dt(self::NOW) . "'");
        $this->assertTrue(slackai_action_request($this->pdo, self::NOW, $cfg, 'Rec1', 'apply', $by)['created']);
        $fails(self::ACT, 'preview', '실행 중');

        // 워커가 실패로 끝내면 조치도 실패로 남는다
        $job = $this->actionJob();
        slackai_report($this->pdo, self::NOW, ['job_id' => $job['id'], 'worker' => 'pc:1', 'event' => 'failed', 'error' => '미리 보기 뒤에 crontab 이 바뀌었습니다']);
        $a = slackai_action_get($this->pdo, 'Rec1');
        $this->assertSame(['failed', false], [$a['state'], $a['result']['ok']]);
        $v = slackai_view($this->pdo, $cfg + ['post_boards' => []], 'Rec1');
        $this->assertSame(['failed', 'apply'], [$v['action']['state'], $v['action_mode']]);
    }

    public function test_스크립트_조치는_등록된_경로와_확인한_인자만_워커에_간다(): void
    {
        $this->envhub();
        $cfg = self::CFG + ['action_mode' => 'apply'];
        $id = $this->playbook(['kind' => 'action', 'name' => '링크 생성', 'script' => 'local/tools/make_link.php', 'reply_tpl' => '{course} 강좌 링크입니다: {result}', 'auto' => 0]);
        $this->analyzed(['playbook_id' => $id, 'playbook_args' => ['course' => '77', 'extra' => 'x'], 'playbook_conf' => 0.95]);
        slackai_action_request($this->pdo, self::NOW, $cfg, 'Rec1', 'preview', 'dev@example.com');
        $job = $this->actionJob();
        $in = slackai_action_input($this->pdo, $cfg, 'Rec1', json_decode($job['params'], true));
        $this->assertSame(['ops', ['script' => 'local/tools/make_link.php', 'args' => [['name' => 'course', 'value' => '77']]]], [$in['target'], $in['spec']]);
        $this->done($job, ['action' => ['ok' => true, 'changed' => true, 'hash' => str_repeat('d', 64), 'command' => 'cd /m && php local/tools/make_link.php --course=77']]);
        slackai_action_request($this->pdo, self::NOW, $cfg, 'Rec1', 'apply', 'dev@example.com');
        $job = $this->actionJob();
        $this->done($job, ['action' => ['ok' => true, 'changed' => true, 'value' => 'https://lms/x/1', 'output' => "ok\nhttps://lms/x/1"]]);
        $a = slackai_action_get($this->pdo, 'Rec1');
        $this->assertSame(['done', '77 강좌 링크입니다: https://lms/x/1'], [$a['state'], $a['reply_md']]);
        $calls = [];
        // 테스트로 둔 지침은 사람이 실행했어도 봇이 답변을 달지 않는다(초안으로 남는다)
        $this->assertSame('none', slackai_action_after($this->pdo, self::NOW, $cfg + ['post_channel' => 'C0TEST', 'post_token' => 'x'], (int)$job['id'], '', $this->slack($calls)));
        $this->assertSame([], $calls);

        foreach (['builtin:rm', '../x.sh', 'a b.sh'] as $bad) {
            try {
                $this->playbook(['kind' => 'action', 'script' => $bad]);
                $this->fail("거절돼야 한다: {$bad}");
            } catch (SlackAiError $e) {
                $this->addToAssertionCount(1);
            }
        }
        // 대학이 하나로 정해지지 않는 티켓은 조치하지 않는다
        $this->ticket('Rec2', ['title' => '[다라대] 링크 문의']);
        $this->pdo->exec("INSERT INTO slackai_analysis (request_id, playbook_id, playbook_args, playbook_conf, created_at, updated_at)
                          VALUES ('Rec2', {$id}, '{\"course\":\"5\"}', 0.9, NOW(), NOW())");
        $this->expectException(SlackAiError::class);
        slackai_action_request($this->pdo, self::NOW, $cfg, 'Rec2', 'preview', 'dev@example.com');
    }

    public function test_반복_유형은_주_1회_알리고_반응은_봇_답변만_센다(): void
    {
        $cfg = self::CFG + ['post_channel' => 'C0TEST', 'post_token' => 'xoxb-test', 'repeats_weekly' => true, 'reactions' => true];
        $calls = [];
        $this->assertSame('off', slackai_repeats_notify($this->pdo, self::NOW, self::CFG, $this->slack($calls)));
        $this->assertSame('none', slackai_repeats_notify($this->pdo, self::NOW, $cfg, $this->slack($calls)));
        $this->assertSame('wait', slackai_repeats_notify($this->pdo, self::NOW + 3600, $cfg, $this->slack($calls)));
        foreach (['RecA', 'RecB'] as $rid) {
            $this->pdo->prepare("INSERT INTO slackai_analysis (request_id, problem_type, affected_area, created_at, updated_at) VALUES (?, 'question', '과제 제출', ?, ?)")
                ->execute([$rid, slackai_dt(self::NOW), slackai_dt(self::NOW)]);
        }
        $week = self::NOW + SLACKAI_REPEATS_EVERY_SEC + 1;
        $this->assertSame('posted', slackai_repeats_notify($this->pdo, $week, $cfg, $this->slack($calls)));
        $this->assertCount(1, $calls);
        $this->assertSame('C0TEST', $calls[0][2]['channel']);
        $this->assertStringContainsString('과제 제출 (question) — 2건', $calls[0][2]['text']);

        slackai_event($this->pdo, self::NOW, 'bot', 'reply.posted', 'RecA', null, ['channel' => 'C0TEST', 'ts' => '1.1', 'auto' => 1]);
        slackai_event($this->pdo, self::NOW, 'dev@example.com', 'reply.posted', 'RecB', null, ['channel' => 'C0TEST', 'ts' => '2.2', 'auto' => 0]);
        $asked = [];
        $get = function ($method, $token, $params) use (&$asked) {
            $asked[] = $params['timestamp'];
            return ['ok' => true, 'message' => ['reactions' => [['name' => '+1::skin-tone-2', 'count' => 2], ['name' => 'thumbsdown', 'count' => 1], ['name' => 'eyes', 'count' => 5]]]];
        };
        $this->assertSame(0, slackai_reactions_check($this->pdo, self::NOW, self::CFG + ['post_token' => 'x'], $get));
        $this->assertSame(1, slackai_reactions_check($this->pdo, self::NOW + 60, $cfg, $get));
        $this->assertSame(0, slackai_reactions_check($this->pdo, self::NOW + 120, $cfg, $get));   // 6시간 안에는 다시 세지 않는다
        $this->assertSame(['1.1'], $asked);
        $s = slackai_stats($this->pdo, $cfg, self::NOW + 120);
        $this->assertSame(['up' => 2, 'down' => 1], $s['reactions']);
    }

    // ------------------------------------------------------------------ 수정안 · 긴급 배포(2차)
    private function proposed(array $proposal = [], string $vcs = 'git'): array
    {
        $this->envhub();
        $rid = $vcs === 'git' ? 'Rec2' : 'Rec1';
        $this->ticket($rid, ['title' => $vcs === 'git' ? '[다라대 4.5] 오타' : '[가나대] 오타', 'body' => $vcs === 'git' ? 'https://lms.dara.example/x' : '본문']);
        if ($vcs === 'git') $this->pdo->exec("UPDATE requests SET lms = 'https://lms.dara.example' WHERE id = 'Rec2'");
        // 수정안을 만드는 일감은 없다. 패치를 바로 저장한다(처리 기록의 패치가 올라오는 길과 같다)
        slackai_save_fix($this->pdo, self::NOW, ['request_id' => $rid], ['proposal' => $proposal + ['summary_md' => '- 오타를 고쳤다', 'commit_msg' => "인사말 오타 수정 #bugfix\nCo-Authored-By: x <x@example.com>", 'diff' => "--- a/lib/greet.php\n+++ b/lib/greet.php\n-Helo\n+Hello\n", 'base' => 'csms45',
                                                       'files' => [['file' => 'lib/greet.php', 'csms45' => 'same'], ['file' => '../etc/passwd', 'csms45' => 'x']]],
                           'basis' => ['school' => 'x', 'vcs' => $vcs, 'revision' => 'abc1234']], [null, 0, 0, 0.0]);
        return [$rid, slackai_fix_get($this->pdo, $rid)];
    }

    private function refuses(callable $fn, string $msg): void
    {
        try { $fn(); $this->fail("거절돼야 한다: {$msg}"); } catch (SlackAiError $e) { $this->assertStringContainsString($msg, $e->getMessage()); }
    }

    public function test_완료_답변_초안은_코드가_반영된_뒤에_만든다(): void
    {
        [$rid] = $this->proposed();
        $by = 'dev@example.com';
        $on = self::CFG + ['fix_enabled' => true, 'commit_enabled' => true, 'deploy_enabled' => true];
        $this->pdo->prepare("INSERT INTO slackai_analysis (request_id, summary_md, reply_md, created_at, updated_at) VALUES (?, '- x', '옛 초안', NOW(), NOW())")->execute([$rid]);
        $this->refuses(fn() => slackai_reply_request($this->pdo, self::NOW, $rid, $by), '반영(커밋)된 뒤');

        // 처리 지침 실행이 커밋하고 운영에 올린 상태
        $this->pdo->prepare("UPDATE slackai_proposals SET status = 'committed', commit_id = 'abc1234', decided_at = '2026-12-11 10:20:00', ship = ?")
            ->execute([json_encode(['state' => 'deployed', 'at' => self::NOW, 'deploy' => ['summary' => '운영 서버에 파일 1개를 올렸습니다']], JSON_UNESCAPED_UNICODE)]);
        $this->assertTrue(slackai_reply_request($this->pdo, self::NOW, $rid, $by)['created']);
        $this->assertFalse(slackai_reply_request($this->pdo, self::NOW, $rid, $by)['created']);   // 열린 일감은 하나뿐
        $job = slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:1');
        $this->assertSame(['reply', 'user'], [$job['kind'], json_decode($job['params'], true)['source']]);
        $in = slackai_reply_input($this->pdo, $rid);
        $this->assertSame(['이 대학 운영 서버에 반영', '2026-12-11 10:20', '운영 서버에 파일 1개를 올렸습니다', ''],
                          [$in['applied']['운영 반영'], $in['applied']['소스 반영(커밋) 시각'], $in['applied']['운영 반영 결과'], $in['applied']['참고']]);
        $this->assertNotSame('', $in['applied']['운영 반영 시각']);
        $this->assertSame(['- 오타를 고쳤다', '공통 소스(모든 대학 공통)'], [$in['fix']['summary_md'], $in['applied']['소스 반영한 곳']]);
        $this->assertStringContainsString('+Hello', $in['fix']['diff']);
        $this->done($job, ['reply' => ['reply_md' => '안녕하세요. 인사말 오타를 수정해 12월 11일에 반영했습니다.']]);
        $this->assertSame('안녕하세요. 인사말 오타를 수정해 12월 11일에 반영했습니다.', $this->one("SELECT reply_md FROM slackai_analysis WHERE request_id = ?", [$rid]));
        $this->assertSame(0, (int)$this->one("SELECT COUNT(*) FROM slackai_events WHERE type = 'reply.posted'"));   // 슬랙에는 올리지 않는다
        $v = slackai_view($this->pdo, $on, $rid);
        $this->assertSame(['done', true], [$v['reply_job']['status'], $v['proposal']['reply_md'] !== null]);

        // 커밋만 된 상태면 아직 운영에 안 나갔다는 것을 알려 준다
        $this->pdo->prepare("UPDATE slackai_proposals SET ship = ?")->execute([json_encode(['state' => 'committed', 'at' => self::NOW])]);
        $this->assertStringContainsString('아직 운영 서버에는', slackai_reply_input($this->pdo, $rid)['applied']['참고']);
    }

    public function test_사람이_요청한_분석은_그_사람의_개인_키로_돌린다(): void
    {
        $keys = ['dev@example.com' => 'sk-ant-dev'];
        $lookup = fn(string $email) => $keys[$email] ?? '';
        $user = ['kind' => 'triage', 'requested_by' => 'dev@example.com', 'params' => json_encode(['source' => 'user'])];
        $this->assertSame(['key' => 'sk-ant-dev', 'owner' => 'dev@example.com', 'error' => ''], slackai_job_key(['user_key' => 'prefer'], $user, $lookup));
        $this->assertSame('', slackai_job_key(['user_key' => 'off'], $user, $lookup)['key']);
        // 봇이 스스로 만든 일감, 모델을 쓰지 않는 일감은 워커 계정 그대로
        $this->assertSame('', slackai_job_key(['user_key' => 'prefer'], ['params' => json_encode(['source' => 'auto'])] + $user, $lookup)['key']);
        $this->assertSame('', slackai_job_key(['user_key' => 'prefer'], ['kind' => 'ship'] + $user, $lookup)['key']);
        $this->assertSame('', slackai_job_key(['user_key' => 'prefer'], ['requested_by' => 'auto'] + $user, $lookup)['key']);
        // 키가 없는 사람: prefer 는 워커 계정으로, require 는 거절
        $other = ['requested_by' => 'new@example.com'] + $user;
        $this->assertSame(['key' => '', 'owner' => '', 'error' => ''], slackai_job_key(['user_key' => 'prefer'], $other, $lookup));
        $this->assertStringContainsString('개인 Anthropic', slackai_job_key(['user_key' => 'require'], $other, $lookup)['error']);
        // 키는 일감에 저장하지 않는다
        slackai_enqueue($this->pdo, self::NOW, 'triage', 'Rec1', ['source' => 'user'], 'dev@example.com');
        $this->assertStringNotContainsString('sk-ant', json_encode($this->pdo->query("SELECT * FROM slackai_jobs")->fetchAll()));
    }

    public function test_타_업체_플러그인을_건드린_코드_수정은_쓰지_않고_반려할_수_있다(): void
    {
        [$rid, $p] = $this->proposed(['blocked' => ['local/csmsibt/lib.php'], 'diff' => 'x'], 'svn');
        $this->assertSame(['blocked', '', 'school', ['타 업체 플러그인: local/csmsibt/lib.php']], [$p['status'], $p['diff'], $p['base'], $p['lint']]);
        $this->refuses(fn() => slackai_fix_reject($this->pdo, self::NOW, $rid, 'dev@example.com'), '바꿀 수 없습니다');
        $this->pdo->exec("UPDATE slackai_proposals SET status = 'proposed'");
        slackai_fix_reject($this->pdo, self::NOW, $rid, 'dev@example.com');
        $p = slackai_fix_get($this->pdo, $rid);
        $this->assertSame(['rejected', 'dev@example.com'], [$p['status'], $p['decided_by']]);
        foreach (['deploy', 'commit_info', 'scope'] as $gone) $this->assertArrayNotHasKey($gone, $p);
    }

    public function test_목록의_AI_처리중은_지금_할_일로_나눈다(): void
    {
        require_once __DIR__ . '/../lib/inbox.php';
        $on = self::CFG + ['fix_enabled' => true, 'deploy_enabled' => true];
        [$rid] = $this->proposed();                                   // Rec2: 수정안 검토 대기
        $this->ticket('Rec5', ['title' => '답변만 남은 티켓']);
        $this->ticket('Rec6', ['title' => 'AI 가 다루지 않은 티켓']);
        $this->pdo->exec("INSERT INTO slackai_analysis (request_id, summary_md, reply_md, customer, created_at, updated_at) VALUES ('Rec5', '- x', '답변 초안', '가나대', NOW(), NOW())");
        $stage = function (string $filter = 'all', string $q = '') use ($on) {
            $r = slackai_inbox($this->pdo, $on, $filter, $q);
            return [array_column($r['items'], 'stage', 'id'), $r['counts']];
        };
        [$items, $counts] = $stage();
        $this->assertSame(['review', 'reply'], [$items[$rid], $items['Rec5']]);
        $this->assertSame('new', $items['Rec6']);                      // 전체에는 AI 가 다루지 않은 티켓도 나온다
        $this->assertSame([2, (int)$this->one('SELECT COUNT(*) FROM requests')], [$counts['todo'], $counts['all']]);
        $this->assertArrayNotHasKey('Rec6', $stage('todo')[0]);
        $this->assertSame(['Rec5'], array_keys($stage('all', '가나대')[0]));
        // 기능이 꺼져 있으면 수정안 검토는 할 일이 아니다
        $this->assertSame(1, slackai_inbox($this->pdo, self::CFG, 'todo')['counts']['todo']);
        // 진행상태가 완료·처리불가로 바뀐 티켓은 AI 쪽에 할 일이 남아 있어도 처리중에서 빠진다(전체에는 그대로 나온다)
        foreach (['완료', '처리불가'] as $end) {
            $this->pdo->prepare("UPDATE requests SET status = ? WHERE id = 'Rec5'")->execute([$end]);
            [$items, $counts] = $stage('todo');
            $this->assertSame([[$rid], 1], [array_keys($items), $counts['todo']]);
        }
        $this->assertSame('reply', $stage()[0]['Rec5']);
        $this->pdo->exec("UPDATE requests SET status = '진행중' WHERE id = 'Rec5'");
        $this->assertSame(2, $stage('todo')[1]['todo']);

        // 커밋·배포를 실행하는 동안은 진행 중, 커밋만 되면 적용 대기, 답변을 등록하면 완료
        $this->pdo->exec("UPDATE slackai_proposals SET status = 'committing', ship = '{\"state\":\"wait\"}' WHERE request_id = '{$rid}'");
        $this->assertSame('working', $stage('todo')[0][$rid]);          // 워커가 처리 중인 것도 할 일 탭에 보인다
        $this->pdo->exec("UPDATE slackai_proposals SET status = 'committed', commit_id = 'abc1234', ship = '{\"state\":\"committed\"}' WHERE request_id = '{$rid}'");
        $this->assertSame('apply', $stage()[0][$rid]);
        slackai_event($this->pdo, self::NOW, 'dev@example.com', 'reply.posted', $rid, null, ['channel' => 'C0TEST', 'ts' => '1.1']);
        [$items, $counts] = $stage();
        $this->assertSame('done', $items[$rid]);                       // 답변을 등록한 티켓은 할 일에서 빠진다
        $this->assertSame(1, $counts['todo']);
        $this->assertArrayNotHasKey($rid, $stage('todo')[0]);
        // 등록한 뒤에 완료 답변 초안이 새로 만들어지면 다시 할 일(답변 등록)이다
        slackai_event($this->pdo, self::NOW + 60, 'auto', 'reply.drafted', $rid, null, ['from' => 'applied']);
        $this->pdo->exec("INSERT INTO slackai_analysis (request_id, summary_md, reply_md, created_at, updated_at) VALUES ('{$rid}', '- x', '새 초안', NOW(), NOW()) ON DUPLICATE KEY UPDATE reply_md = '새 초안'");
        $this->pdo->exec("UPDATE slackai_proposals SET ship = '{\"state\":\"deployed\"}' WHERE request_id = '{$rid}'");
        $this->assertSame('reply', $stage('todo')[0][$rid]);
        $this->assertTrue(slackai_state($this->pdo, $rid)['reply_redraft']);
    }

    public function test_목록_필터(): void
    {
        require_once __DIR__ . '/../lib/inbox.php';
        $this->ticket('Rec1', ['board' => '블루소프트']);
        $this->ticket('Rec2', ['board' => '블루소프트']);
        $this->ticket('Rec3', ['board' => '와이오즈']);
        $this->ticket('Rec4', ['board' => '블루소프트', 'archived' => 1]);
        $this->pdo->exec("UPDATE requests SET status = '등록', priority = '긴급', asg = '김가, 이나' WHERE id = 'Rec1'");
        $this->pdo->exec("UPDATE requests SET status = '완료', priority = '일반', asg = '이나' WHERE id = 'Rec2'");
        $this->pdo->exec("UPDATE requests SET status = '진행중', asg = '—' WHERE id = 'Rec3'");
        $ids = function (array $raw) {
            $r = slackai_inbox($this->pdo, self::CFG, 'all', '', slackai_inbox_filters($raw));
            $got = array_column($r['items'], 'id');
            sort($got);
            $this->assertSame(count($got), $r['counts']['all']);
            return $got;
        };
        $this->assertSame(['Rec1', 'Rec2', 'Rec3'], $ids([]));                              // 보관된 것은 기본으로 빠진다
        $this->assertSame(['Rec1', 'Rec2', 'Rec3', 'Rec4'], $ids(['arch' => true]));
        $this->assertSame(['Rec1', 'Rec2'], $ids(['board' => '블루소프트']));
        $this->assertSame(['Rec1', 'Rec3'], $ids(['status' => ['등록', '진행중']]));
        $this->assertSame(['Rec1'], $ids(['priority' => ['긴급'], 'asg' => ['이나']]));
        $this->assertSame(['Rec1', 'Rec2'], $ids(['asg' => ['이나']]));                     // 여러 담당자 중 하나여도 맞는다
        $this->assertSame(['Rec3'], $ids(['asg' => ['—']]));                                // 미지정
        $this->assertSame(['Rec1', 'Rec2', 'Rec3'], $ids(['status' => "x' OR 1=1", 'board' => ['x']]));   // 모양이 틀린 값은 버린다
        $f = slackai_inbox($this->pdo, self::CFG, 'all', '', slackai_inbox_filters(['board' => '블루소프트', 'status' => ['등록']]))['facets'];
        $this->assertSame(['블루소프트', '와이오즈'], $f['board']);
        $this->assertEqualsCanonicalizing(['등록', '완료'], $f['status']);                  // 고른 보드의 값 전부(자기 선택으로 줄지 않는다)
        $this->assertSame(['—', '이나', '김가'], $f['asg']);
        // 미지정 탭: 담당자가 없고 처리 전인 것만. 담당자·진행상태 필터와 상관없고 보드 필터는 따른다
        $this->pdo->exec("UPDATE requests SET status = '시작 전' WHERE id = 'Rec3'");
        $this->ticket('Rec7', ['board' => '블루소프트']);
        $this->pdo->exec("UPDATE requests SET status = '완료', asg = '—' WHERE id = 'Rec7'");
        $un = slackai_inbox($this->pdo, self::CFG, 'unasg', '', slackai_inbox_filters(['asg' => ['이나'], 'status' => ['완료']]));
        $this->assertSame([['Rec3'], 1], [array_column($un['items'], 'id'), $un['counts']['unasg']]);
        // 진행 중·완료 탭은 티켓의 진행상태 기준이다(분석 여부와 상관없다)
        $tab = fn(string $t) => array_column(slackai_inbox($this->pdo, self::CFG, $t, '', slackai_inbox_filters([]))['items'], 'id');
        $this->assertEqualsCanonicalizing(['Rec2', 'Rec7'], $tab('done'));
        $this->assertSame(['Rec1'], $tab('open'));
        $this->assertSame(['unasg' => 1, 'open' => 1, 'done' => 2, 'all' => 4], array_diff_key(slackai_inbox($this->pdo, self::CFG, 'all', '', slackai_inbox_filters([]))['counts'], ['todo' => 1]));
        $this->assertSame(0, slackai_inbox($this->pdo, self::CFG, 'unasg', '', slackai_inbox_filters(['board' => '블루소프트']))['counts']['unasg']);
        // 할 일 수도 필터를 따른다
        $this->pdo->exec("INSERT INTO slackai_analysis (request_id, summary_md, reply_md, created_at, updated_at) VALUES ('Rec1', '- x', '초안', NOW(), NOW())");
        $this->assertSame(1, slackai_inbox($this->pdo, self::CFG, 'todo', '', slackai_inbox_filters([]))['counts']['todo']);
        $this->assertSame(0, slackai_inbox($this->pdo, self::CFG, 'todo', '', slackai_inbox_filters(['board' => '와이오즈']))['counts']['todo']);
    }

    public function test_설정_화면의_모델과_하루_상한은_기본값보다_우선한다(): void
    {
        $by = 'dev@example.com';
        $base = self::CFG + ['daily_usd' => 10.0];
        $this->assertSame([[], 10.0], [slackai_settings_get($this->pdo), slackai_settings_apply($this->pdo, $base)['daily_usd']]);
        // 하나라도 틀리면 아무것도 저장하지 않는다
        foreach ([['model_rerank' => 'opus; rm -rf'], ['budget_rerank_usd' => '99'], ['model_code' => 'opus'], ['budget_fix_usd' => '1'], ['daily_usd' => 'abc'], ['fix_enabled' => '1'], ['iworks_token' => 'x']] as $bad) {
            try { slackai_settings_save($this->pdo, self::NOW, ['model_triage' => 'haiku'] + $bad, $by); $this->fail('거절돼야 한다'); } catch (SlackAiError $e) { $this->addToAssertionCount(1); }
        }
        $this->assertSame([], slackai_settings_get($this->pdo));

        $changed = slackai_settings_save($this->pdo, self::NOW, ['daily_usd' => '25', 'model_rerank' => 'claude-opus-5-5', 'model_triage' => ''], $by);
        $this->assertEqualsCanonicalizing(['daily_usd', 'model_rerank'], $changed);
        $this->assertSame(25.0, slackai_settings_apply($this->pdo, $base)['daily_usd']);
        $this->assertSame(1, (int)$this->one("SELECT COUNT(*) FROM slackai_events WHERE type = 'settings.saved'"));

        // 상한을 낮추면 바로 일감을 주지 않는다
        $this->ticket('Rec1');
        slackai_enqueue($this->pdo, self::NOW, 'triage', 'Rec1', [], $by);
        $this->pdo->exec("UPDATE slackai_jobs SET cost_usd = 3, finished_at = '" . slackai_dt(self::NOW) . "'");
        slackai_settings_save($this->pdo, self::NOW, ['daily_usd' => '2'], $by);
        $this->assertTrue(slackai_over_budget($this->pdo, slackai_settings_apply($this->pdo, $base), self::NOW));
        // 비우면 원래 값으로
        slackai_settings_save($this->pdo, self::NOW, ['daily_usd' => '', 'model_rerank' => ''], $by);
        $this->assertSame([10.0, []], [slackai_settings_apply($this->pdo, $base)['daily_usd'], slackai_settings_get($this->pdo)]);
        $v = slackai_settings_view($this->pdo, $base, self::NOW);
        // 칸을 비웠을 때 쓰이는 기본값을 함께 준다
        $this->assertSame([5, ['daily_usd' => 10.0, 'model_triage' => 'sonnet', 'model_rerank' => 'haiku', 'model_docrun' => 'opus', 'model_port' => 'opus']],
                          [count($v['spec']), array_column($v['spec'], 'default', 'key')]);
        // config.php 값은 보기 전용으로 주고, 토큰은 값 대신 있는지만 알린다
        $rows = slackai_settings_config(slackai_cfg(['slackai_enabled' => true, 'slackai_post_token' => 'xoxb-secret', 'slackai_deploy_enabled' => true, 'slackai_boards' => ['F1', 'F2']]));
        $base2 = array_column($rows, null, 'key');
        // 기본값과, 기본값과 다르게 설정했는지
        $this->assertSame([['꺼짐', true], ['꺼짐', false], ['켜짐', false], ['7', false], ['10', false], ['없음', true]],
                          array_map(fn($k) => [$base2[$k]['default'], $base2[$k]['changed']],
                                    ['slackai_deploy_enabled', 'slackai_commit_enabled', 'slackai_ticket_mark', 'slackai_new_days', 'slackai_daily_usd', 'slackai_post_token']));
        $rows = array_column($rows, 'value', 'key');
        $this->assertSame(['켜짐', '설정됨 (값은 보이지 않음)', '없음', 'F1, F2', '꺼짐', '켜짐'],
                          [$rows['slackai_enabled'], $rows['slackai_post_token'], $rows['slackai_slack_token'], $rows['slackai_boards'], $rows['slackai_commit_enabled'], $rows['slackai_deploy_enabled']]);
        $this->assertStringNotContainsString('xoxb-secret', json_encode($rows));
    }

    // ------------------------------------------------------------------ 패치 옮기기(port)
    private const PORT_DIFF = "--- a/mod/quiz/startattempt.php\n+++ b/mod/quiz/startattempt.php\n@@ -1,3 +1,4 @@\n <?php\n \$a = 1;\n+\$accessmanager->validate();\n \$b = 2;\n";
    private const PORT_ON = self::CFG + ['fix_enabled' => true, 'api_key' => 'sk-test'];

    /** 가나대(3.9, svn) 티켓 Rec1 이 코드 수정 기록(다라대 3.2)과 같은 건으로 잡힌 상태. @return array{0:int,1:int} [기록 id, 수정 지침 id] */
    private function portTicket(array $run = [], bool $withPlaybook = true, int $auto = 0): array
    {
        $this->envhub();
        $this->ticket('Rec1', ['title' => '[가나대] 시험 비밀번호 검증 오류']);
        $runId = $this->coachRun($run + ['handling' => 'code_school', 'topic_key' => 'ibt-quiz-password-bypass', 'topic_label' => 'IBT 시험 비밀번호',
                                         'moodle_ver' => '3.2', 'auto_level' => 'manual', 'diff' => self::PORT_DIFF]);
        $pb = $withPlaybook ? $this->playbook(['kind' => 'fix', 'name' => 'IBT 비밀번호 검증', 'guide' => 'startattempt.php 에 검증을 넣는다', 'doc_md' => '## 형태 A / B',
                                               'reply_tpl' => '', 'args' => [], 'topic_key' => 'ibt-quiz-password-bypass', 'auto' => $auto]) : 0;
        $this->pdo->exec("INSERT INTO slackai_analysis (request_id, match_run_id, match_route, created_at, updated_at) VALUES ('Rec1', {$runId}, 'code', NOW(), NOW())");
        return [$runId, $pb];
    }

    private function portJob(): array
    {
        $this->assertTrue(slackai_port_request($this->pdo, self::NOW, self::PORT_ON, 'Rec1', 'dev@example.com')['created']);
        return slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:1', ['port']);
    }

    public function test_패치_옮기기는_수정_지침을_이어_둔_주제의_티켓에만_건다(): void
    {
        [$runId] = $this->portTicket([], false);
        $this->refuses(fn() => slackai_port_resolve($this->pdo, self::CFG, 'Rec1'), 'slackai_fix_enabled');
        $this->refuses(fn() => slackai_port_resolve($this->pdo, self::PORT_ON, 'Rec1'), '수정 지침이 없습니다');
        $this->assertSame(['can' => false, 'why' => ''], slackai_port_can($this->pdo, self::CFG, 'Rec1'));
        $this->assertStringContainsString('수정 지침이 없습니다', slackai_port_can($this->pdo, self::PORT_ON, 'Rec1')['why']);   // 잡혔는데 못 거는 이유는 화면에 알린다

        // 수정 지침에도 처리 기록 주제를 이어 둘 수 있다(답변 지침에는 남지 않는다)
        $pb = $this->playbook(['kind' => 'fix', 'name' => 'IBT 비밀번호 검증', 'guide' => '검증을 넣는다', 'reply_tpl' => '', 'args' => [], 'topic_key' => ' IBT quiz_password-bypass ']);
        $this->assertSame('ibt-quiz-password-bypass', slackai_playbook($this->pdo, $pb)['topic_key']);
        $this->assertSame('', (string)slackai_playbook($this->pdo, $this->playbook(['name' => '안내', 'topic_key' => 'x']))['topic_key']);

        $r = slackai_port_resolve($this->pdo, self::PORT_ON, 'Rec1');
        $this->assertSame([$pb, 'ibt-quiz-password-bypass', $runId, false, ['mod/quiz/startattempt.php'], 'svn'],
                          [(int)$r['playbook']['id'], $r['topic'], $r['baseline']['id'], $r['baseline']['same_ver'], $r['files'], $r['school']['vcs']]);
        $can = slackai_port_can($this->pdo, self::PORT_ON, 'Rec1');
        $this->assertSame([true, 'IBT 비밀번호 검증', '다라대 3.2'], [$can['can'], $can['playbook'], $can['baseline']]);

        // 같은 무들 버전의 기록이 있으면 그것을, 실제 커밋이 붙어 있으면 커밋의 변경 내용을 기준으로 쓴다
        $same = $this->coachRun(['ticket_id' => 'RecPAST002', 'handling' => 'code_school', 'topic_key' => 'ibt-quiz-password-bypass', 'moodle_ver' => 'Moodle 3.9.2',
                                 'school_name' => '마바대', 'diff' => str_replace('validate()', 'check()', self::PORT_DIFF)]);
        $this->pdo->prepare("UPDATE slackai_coach_runs SET commit_diff = ? WHERE id = ?")->execute([str_replace('validate()', 'committed()', self::PORT_DIFF), $same]);
        $b = slackai_port_resolve($this->pdo, self::PORT_ON, 'Rec1')['baseline'];
        $this->assertSame([$same, true], [$b['id'], $b['same_ver']]);
        $this->assertStringContainsString('committed()', $b['diff']);
        // 틀림으로 표시한 기록, 이 티켓 자신의 기록은 쓰지 않는다
        $this->pdo->exec("UPDATE slackai_coach_runs SET wrong = 1 WHERE id = {$same}");
        $this->assertSame($runId, slackai_port_resolve($this->pdo, self::PORT_ON, 'Rec1')['baseline']['id']);
        $this->assertNull(slackai_port_baseline($this->pdo, 'ibt-quiz-password-bypass', '3.9', 0, 'RecPAST001'));

        // 타 업체 플러그인을 고치는 패치, 자동 처리를 끈 주제, 꺼 둔 지침은 걸지 않는다
        $this->pdo->prepare("UPDATE slackai_coach_runs SET diff = ? WHERE id = ?")->execute([str_replace('mod/quiz/', 'local/csmsibt/', self::PORT_DIFF), $runId]);
        $this->refuses(fn() => slackai_port_resolve($this->pdo, self::PORT_ON, 'Rec1'), '타 업체 플러그인');
        $this->pdo->prepare("UPDATE slackai_coach_runs SET diff = ? WHERE id = ?")->execute([self::PORT_DIFF, $runId]);
        $this->pdo->exec("UPDATE slackai_coach_topics SET auto_off = 1 WHERE topic_key = 'ibt-quiz-password-bypass'");
        $this->refuses(fn() => slackai_port_resolve($this->pdo, self::PORT_ON, 'Rec1'), '자동 처리가 꺼져');
        $this->pdo->exec("UPDATE slackai_coach_topics SET auto_off = 0");
        $this->pdo->exec("UPDATE slackai_playbooks SET enabled = 0 WHERE id = {$pb}");
        $this->refuses(fn() => slackai_port_resolve($this->pdo, self::PORT_ON, 'Rec1'), '수정 지침이 없습니다');
    }

    public function test_접수_대조가_끝나면_패치_옮기기_일감이_생기고_작업기는_패치와_저장소만_받는다(): void
    {
        [$runId, $pb] = $this->portTicket();
        $this->pdo->exec("INSERT INTO slackai_jobs (kind, request_id, status, priority, created_at, finished_at) VALUES ('triage', 'Rec1', 'done', 5, NOW(), NOW())");
        $tid = (int)$this->pdo->lastInsertId();
        $this->assertSame('off', slackai_port_after($this->pdo, self::NOW, self::CFG, $tid));
        $this->assertSame('queued', slackai_port_after($this->pdo, self::NOW, self::PORT_ON, $tid));
        $this->assertSame('open', slackai_port_after($this->pdo, self::NOW, self::PORT_ON, $tid));     // 이미 걸려 있다
        $this->assertSame(1, (int)$this->one("SELECT COUNT(*) FROM slackai_jobs WHERE kind = 'port' AND request_id = 'Rec1'"));
        $ev = json_decode((string)$this->one("SELECT detail FROM slackai_events WHERE type = 'port.requested'"), true);
        $this->assertSame(['ibt-quiz-password-bypass', $pb, $runId], [$ev['topic'], (int)$ev['playbook_id'], (int)$ev['baseline']]);

        $in = slackai_port_input($this->pdo, self::PORT_ON, 'Rec1');
        $this->assertSame(['Rec1', 'svn', $runId, ['mod/quiz/startattempt.php']], [$in['request']['id'], $in['school']['vcs'], $in['baseline']['run_id'], $in['baseline']['files']]);
        $this->assertStringNotContainsString('형태 A', json_encode($in, JSON_UNESCAPED_UNICODE));   // 절차(md)는 서버에만 둔다

        // 수정안이 이미 있는 티켓에는 자동으로 다시 걸지 않는다
        $job = slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:1', ['port']);
        $this->assertSame('port', $job['kind']);
        $this->done($job, ['port' => ['state' => 'same', 'diff' => self::PORT_DIFF, 'files' => ['mod/quiz/startattempt.php'], 'baseline' => ['run_id' => $runId, 'school' => '다라대', 'ver' => '3.2']]]);
        $this->assertSame('kept', slackai_port_after($this->pdo, self::NOW, self::PORT_ON, $tid));
    }

    public function test_서버가_모델에게_물어_옮길_곳을_받고_작업기는_답을_기다렸다_받는다(): void
    {
        $this->portTicket();
        $job = $this->portJob();
        $src = "<?php\n\$a = 1;\n\$c = 3;\n\$b = 2;\n";
        $body = ['job_id' => $job['id'], 'worker' => 'pc:1', 'apply_error' => 'patch does not apply',
                 'files' => [['file' => 'mod/quiz/startattempt.php', 'content' => $src], ['file' => 'config.php', 'content' => 'secret']]];
        $this->refuses(fn() => slackai_port_llm_begin($this->pdo, self::NOW, self::CFG + ['fix_enabled' => true], $body), 'API 키');
        $this->refuses(fn() => slackai_port_llm_begin($this->pdo, self::NOW, self::PORT_ON, ['worker' => 'pc:2'] + $body), '실행 중인 일감이 아닙니다');
        $this->refuses(fn() => slackai_port_llm_begin($this->pdo, self::NOW, self::PORT_ON, ['files' => [['file' => 'config.php', 'content' => 'x']]] + $body), '보낸 소스가 없습니다');
        $this->assertSame(['state' => 'none'], slackai_port_llm_poll($this->pdo, self::NOW, $body));

        $asked = null;
        $run = slackai_port_llm_begin($this->pdo, self::NOW, self::PORT_ON, $body, function (string $key, array $o) use (&$asked) {
            $asked = $o;
            return ['data' => ['applicable' => true, 'reason' => '조건이 맞음', 'form' => 'A형', 'summary_md' => '- 옮김', 'title' => "IBT  비밀번호\n검증",
                               'edits' => [['file' => 'mod/quiz/startattempt.php', 'old_text' => "\$a = 1;\r\n", 'new_text' => "\$a = 1;\n\$accessmanager->validate();\n"],
                                           ['file' => 'config.php', 'old_text' => 'a', 'new_text' => 'b'],                     // 준 파일이 아니다
                                           ['file' => 'mod/quiz/startattempt.php', 'old_text' => 'x', 'new_text' => 'x']]],   // 바뀌는 것이 없다
                    'model' => 'claude-opus', 'tokens_in' => 1000, 'tokens_out' => 200, 'cost_usd' => 0.12];
        }, fn() => self::NOW + 60);
        $this->assertSame('wait', slackai_port_llm_poll($this->pdo, self::NOW, $body)['state']);
        $run();
        // 모델에게는 절차·기준 패치·현재 소스를 주고, 작업기가 보낸 다른 파일은 주지 않는다
        $this->assertSame(['opus', 'high'], [$asked['model'], $asked['effort']]);
        foreach (['## 형태 A / B', 'startattempt.php 에 검증을 넣는다', '+$accessmanager->validate();', '$c = 3;', 'patch does not apply', '가나대학교'] as $needle) {
            $this->assertStringContainsString($needle, $asked['user']);
        }
        $this->assertStringNotContainsString('secret', $asked['user']);
        $got = slackai_port_llm_poll($this->pdo, self::NOW + 61, $body);
        $this->assertSame(['ready', true, 'A형', 'IBT 비밀번호 검증', [['file' => 'mod/quiz/startattempt.php', 'old_text' => "\$a = 1;\n", 'new_text' => "\$a = 1;\n\$accessmanager->validate();\n"]]],
                          [$got['state'], $got['data']['applicable'], $got['data']['form'], $got['data']['title'], $got['data']['edits']]);
        $j = $this->job((int)$job['id']);
        $this->assertSame(['running', 'claude-opus', 1000, 0.12], [$j['status'], $j['model'], (int)$j['tokens_in'], (float)$j['cost_usd']]);

        // 모델 호출이 실패하면 이유를 돌려준다. 옮길 수 있다면서 쓸 수정이 없으면 못 옮긴 것으로 본다
        slackai_port_llm_begin($this->pdo, self::NOW, self::PORT_ON, $body, function () { throw new RuntimeException('boom'); })();
        $this->assertSame(['error', false], array_values(array_intersect_key(slackai_port_llm_poll($this->pdo, self::NOW, $body), ['state' => 1, 'retryable' => 1])));
        $c = slackai_port_clean(['applicable' => true, 'reason' => 'r', 'edits' => [['file' => 'local/csmsibt/x.php', 'old_text' => 'a', 'new_text' => 'b']]], ['local/csmsibt/x.php']);
        $this->assertSame([false, []], [$c['applicable'], $c['edits']]);
        $this->assertStringContainsString('쓸 수 있는 수정 내용이 없습니다', $c['reason']);
    }

    public function test_수정_지침의_같이_볼_파일은_읽기만_하고_고치지_않는다(): void
    {
        [, $pb] = $this->portTicket();
        $this->playbook(['id' => $pb, 'kind' => 'fix', 'name' => 'IBT 비밀번호 검증', 'guide' => 'startattempt.php 에 검증을 넣는다', 'reply_tpl' => '', 'args' => [],
                         'topic_key' => 'ibt-quiz-password-bypass',
                         'doc_md' => "## 대상 확인\n- mod/quiz/other.php 는 목록이 아니다\n\n## 같이 볼 파일\n- `local/csmsibt/classes/Ibt.php` IBT 주소\n* mod/quiz/view.php\n- mod/quiz/startattempt.php\n- ../../etc/passwd\n- 그냥 글\n\n## 형태\n- mod/quiz/lib.php"]);
        $refs = ['local/csmsibt/classes/Ibt.php', 'mod/quiz/view.php'];   // 고칠 파일과 겹치는 것, 저장소 밖 경로, 다른 절의 목록은 뺀다
        $this->assertSame($refs, slackai_port_resolve($this->pdo, self::PORT_ON, 'Rec1')['refs']);
        $this->assertSame($refs, slackai_port_input($this->pdo, self::PORT_ON, 'Rec1')['extra_files']);

        $job = $this->portJob();
        $body = ['job_id' => $job['id'], 'worker' => 'pc:1',
                 'files' => [['file' => 'mod/quiz/startattempt.php', 'content' => "<?php\n\$a = 1;\n"], ['file' => 'local/csmsibt/classes/Ibt.php', 'content' => "<?php class Ibt {}\n"]]];
        // 참고 파일만 보내면 받지 않는다
        $this->refuses(fn() => slackai_port_llm_begin($this->pdo, self::NOW, self::PORT_ON, ['files' => [$body['files'][1]]] + $body), '보낸 소스가 없습니다');
        $asked = null;
        slackai_port_llm_begin($this->pdo, self::NOW, self::PORT_ON, $body, function (string $key, array $o) use (&$asked) {
            $asked = $o;
            return ['data' => ['applicable' => true, 'reason' => 'r', 'form' => '', 'summary_md' => '', 'title' => 't',
                               'edits' => [['file' => 'local/csmsibt/classes/Ibt.php', 'old_text' => 'class Ibt', 'new_text' => 'class X'],
                                           ['file' => 'mod/quiz/startattempt.php', 'old_text' => "\$a = 1;", 'new_text' => "\$a = 2;"]]]];
        })();
        foreach (['참고 파일(절차가 같이 보라고 한 것', 'class Ibt {}', '이 대학 소스에 없는 참고 파일: mod/quiz/view.php'] as $needle) $this->assertStringContainsString($needle, $asked['user']);
        $this->assertSame(['mod/quiz/startattempt.php'], array_column(slackai_port_llm_poll($this->pdo, self::NOW, $body)['data']['edits'], 'file'));
    }

    /** 사람이 ai-coach 로 처리한 그 티켓: 대조에는 잡히지 않지만 버튼으로는 자기 기록의 패치를 수정안으로 올릴 수 있다 */
    public function test_사람이_처리한_티켓은_버튼으로만_자기_기록의_패치를_쓴다(): void
    {
        $this->envhub();
        $this->ticket('RecOWN00001', ['title' => '[가나대] 시험 비밀번호 검증 오류']);
        $this->ticket('RecOTHER001', ['title' => '[가나대] 다른 문의']);
        $runId = $this->coachRun(['ticket_id' => 'RecOWN00001', 'handling' => 'code_school', 'topic_key' => 'ibt-quiz-password-bypass', 'moodle_ver' => '3.9', 'diff' => self::PORT_DIFF]);
        $this->playbook(['kind' => 'fix', 'name' => 'IBT 비밀번호 검증', 'guide' => '검증을 넣는다', 'reply_tpl' => '', 'args' => [], 'topic_key' => 'ibt-quiz-password-bypass']);

        $r = slackai_port_resolve($this->pdo, self::PORT_ON, 'RecOWN00001');
        $this->assertSame(['ibt-quiz-password-bypass', $runId], [$r['topic'], $r['baseline']['id']]);
        $this->assertTrue(slackai_port_can($this->pdo, self::PORT_ON, 'RecOWN00001')['can']);
        // 같은 건으로 잡히지 않은 다른 티켓에는 이유도 버튼도 없다
        $this->assertSame(['can' => false, 'why' => ''], slackai_port_can($this->pdo, self::PORT_ON, 'RecOTHER001'));
        // 자동으로는 걸지 않는다
        $this->pdo->exec("INSERT INTO slackai_jobs (kind, request_id, status, priority, created_at, finished_at) VALUES ('triage', 'RecOWN00001', 'done', 5, NOW(), NOW())");
        $this->assertStringStartsWith('skip', slackai_port_after($this->pdo, self::NOW, self::PORT_ON, (int)$this->pdo->lastInsertId()));
        $this->assertTrue(slackai_port_request($this->pdo, self::NOW, self::PORT_ON, 'RecOWN00001', 'dev@example.com')['created']);
    }

    public function test_옮긴_패치는_검토_대기_수정안이_되고_못_옮기면_이유만_남는다(): void
    {
        [$runId] = $this->portTicket();
        $base = ['run_id' => $runId, 'school' => '다라대', 'ver' => '3.2'];
        $job = $this->portJob();
        $out = $this->done($job, ['port' => ['state' => 'ported', 'diff' => self::PORT_DIFF, 'files' => ['mod/quiz/startattempt.php'], 'lint' => [], 'form' => 'B형',
                                             'reason' => '조건이 맞음', 'summary_md' => '- 검증 호출을 넣음', 'title' => 'IBT 시험 비밀번호 검증', 'revision' => '1234', 'baseline' => $base]]);
        $this->assertSame('done', $this->job((int)$job['id'])['status']);
        $p = slackai_fix_get($this->pdo, 'Rec1');
        $this->assertSame(['proposed', 'school', 'svn', '1234', 'IBT 시험 비밀번호 검증 Rec1 #bugfix', [['file' => 'mod/quiz/startattempt.php', 'csms45' => '']]],
                          [$p['status'], $p['base'], $p['vcs'], $p['revision'], $p['commit_msg'], $p['files']]);
        foreach (['다라대 3.2', '형태: B형', '- 검증 호출을 넣음', '판단: 조건이 맞음'] as $needle) $this->assertStringContainsString($needle, $p['summary_md']);
        $this->assertStringContainsString('+$accessmanager->validate();', $p['diff']);

        // 다시 만들었는데 옮길 수 없으면 패치 없이 이유만 남는다
        foreach ([['not_applicable', '자동으로 옮길 수 없음: IBT 코드가 없음'], ['applied_already', '이미 같은 수정이 들어가 있음']] as [$state, $why]) {
            $job = $this->portJob();
            $this->done($job, ['port' => ['state' => $state, 'diff' => self::PORT_DIFF, 'reason' => 'IBT 코드가 없음', 'baseline' => $base]]);
            $p = slackai_fix_get($this->pdo, 'Rec1');
            $this->assertSame(['blocked', '', [$why]], [$p['status'], (string)$p['diff'], $p['lint']]);
        }
        // 결과가 없거나 패치가 빈 보고는 받지 않는다(수정안은 그대로다)
        $job = $this->portJob();
        $this->refuses(fn() => $this->done($job, ['port' => ['state' => 'weird']]), '결과가 없습니다');
        $this->refuses(fn() => $this->done($job, ['port' => ['state' => 'same', 'diff' => ' ']]), '패치가 비어');
        $this->assertSame('blocked', slackai_fix_get($this->pdo, 'Rec1')['status']);
        // 수정안 취소: 만드는 중인 일감은 취소되고(뒤늦은 보고는 받지 않는다), 승인하지 않은 수정안은 지워진다
        $this->assertTrue(slackai_port_cancellable($this->pdo, 'Rec1'));
        $this->assertSame(['jobs' => 1, 'proposal' => true], slackai_port_cancel($this->pdo, self::NOW, 'Rec1', 'dev@example.com'));
        $this->assertSame('cancelled', $this->job((int)$job['id'])['status']);
        $this->assertNull(slackai_fix_get($this->pdo, 'Rec1'));
        $this->refuses(fn() => $this->done($job, ['port' => ['state' => 'same', 'diff' => self::PORT_DIFF, 'baseline' => $base]]), '실행 중인 일감이 아닙니다');
        $this->assertFalse(slackai_port_cancellable($this->pdo, 'Rec1'));
        $this->refuses(fn() => slackai_port_cancel($this->pdo, self::NOW, 'Rec1', 'dev@example.com'), '취소할 코드 수정이 없습니다');
        $this->done($this->portJob(), ['port' => ['state' => 'same', 'diff' => self::PORT_DIFF, 'baseline' => $base]]);
        // 승인·반영에 들어간 수정안이 있으면 다시 만들지 않는다
        $this->pdo->exec("UPDATE slackai_proposals SET status = 'committed' WHERE request_id = 'Rec1'");
        $this->refuses(fn() => slackai_port_request($this->pdo, self::NOW, self::PORT_ON, 'Rec1', 'dev@example.com'), '이미 승인·반영');
        $this->refuses(fn() => slackai_port_cancel($this->pdo, self::NOW, 'Rec1', 'dev@example.com'), '취소할 수 없습니다');
    }

    // ------------------------------------------------------------------ 처리 지침 실행의 뒤 절반: 커밋 → 운영 배포(ship)

    private const SHIP_ON = self::PORT_ON + ['commit_enabled' => true, 'deploy_enabled' => true];

    /** 패치가 만들어진 상태(확인 대기)까지. @return int port 일감 번호 */
    private function shipReady(int $auto): int
    {
        [$runId] = $this->portTicket([], true, $auto);
        $job = $this->portJob();
        $this->done($job, ['port' => ['state' => 'same', 'diff' => self::PORT_DIFF, 'files' => ['mod/quiz/startattempt.php'], 'lint' => [],
                                      'baseline' => ['run_id' => $runId, 'school' => '다라대', 'ver' => '3.2']]]);
        return (int)$job['id'];
    }

    private function ship(): array
    {
        return slackai_ship_of(slackai_fix_get($this->pdo, 'Rec1', false));
    }

    public function test_자동화_지침을_사람이_승인하면_커밋하고_배포_결과를_남긴다(): void
    {
        $portJob = $this->shipReady(1);
        $p = slackai_fix_get($this->pdo, 'Rec1', false);
        $this->assertSame('proposed', $p['status']);
        $this->assertSame(['IBT 비밀번호 검증', 1], [slackai_ship_playbook($this->pdo, $p)['name'], slackai_ship_playbook($this->pdo, $p)['auto']]);
        $this->assertTrue(slackai_view($this->pdo, self::SHIP_ON, 'Rec1')['ship_can']['live']);
        $by = 'dev@example.com';
        $this->refuses(fn() => slackai_ship_request($this->pdo, self::NOW, self::PORT_ON, 'Rec1', 'all', '', $by), 'slackai_commit_enabled');
        $this->refuses(fn() => slackai_ship_request($this->pdo, self::NOW, self::SHIP_ON, 'Rec1', 'all', '태그 없는 메시지', $by), '#bugfix');
        $this->refuses(fn() => slackai_ship_request($this->pdo, self::NOW, self::SHIP_ON, 'Rec1', 'deploy', '', $by), '커밋된 뒤에만');

        // 승인: 커밋·배포 일감이 생기고, 작업기는 패치·파일·커밋 메시지를 받는다
        $this->assertTrue(slackai_ship_request($this->pdo, self::NOW, self::SHIP_ON, 'Rec1', 'all', '', $by)['created']);
        $this->assertSame(['committing', 'wait'], [slackai_fix_get($this->pdo, 'Rec1', false)['status'], $this->ship()['state']]);
        $this->refuses(fn() => slackai_ship_request($this->pdo, self::NOW, self::SHIP_ON, 'Rec1', 'all', '', $by), '이미 실행 중');
        $job = slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:1', ['ship']);
        $in = slackai_ship_input($this->pdo, 'Rec1', json_decode((string)$this->job((int)$job['id'])['params'], true));
        $this->assertSame(['all', true, 'svn', ['mod/quiz/startattempt.php'], '처리 기록의 수정 적용 Rec1 #bugfix'],
                          [$in['step'], $in['deploy'], $in['school']['vcs'], $in['proposal']['files'], $in['proposal']['message']]);
        $this->assertStringContainsString('validate', $in['proposal']['diff']);

        // 커밋은 됐는데 배포 계획의 파일이 다르면: 커밋 번호는 남고, 다른 내용이 화면에 남는다
        $this->done($job, ['ship' => ['commit' => ['ok' => true, 'id' => 'r1351', 'summary' => 'svn 커밋 r1351'],
                                      'deploy' => ['state' => 'mismatch', 'files' => [], 'missing' => ['mod/quiz/startattempt.php', '../x'], 'summary' => '배포 계획에 파일이 없음', 'output' => '본인작업 0개']]]);
        $p = slackai_fix_get($this->pdo, 'Rec1', false);
        $ship = $this->ship();
        $this->assertSame(['committed', 'r1351', 'mismatch', ['mod/quiz/startattempt.php'], '본인작업 0개', false],
                          [$p['status'], $p['commit_id'], $ship['state'], $ship['deploy']['missing'], $ship['deploy']['output'], $ship['hidden']]);
        $this->assertSame(0, (int)$this->one("SELECT auto_off FROM slackai_coach_topics WHERE topic_key = 'ibt-quiz-password-bypass'"));   // 사람이 승인한 건은 자동 처리를 끄지 않는다
        $view = slackai_view($this->pdo, self::SHIP_ON, 'Rec1');
        $this->assertSame(['mismatch', 'committed', 'r1351', true], [$view['ship']['state'], $view['fix_status'], $view['fix_commit'], $view['ship_can']['deploy']]);

        // 메시지 지우기: 글만 숨기고 상태는 그대로다. 재배포: 커밋은 다시 하지 않는다
        slackai_ship_dismiss($this->pdo, self::NOW, 'Rec1', $by);
        $this->assertSame([true, 'mismatch'], [$this->ship()['hidden'], $this->ship()['state']]);
        $this->refuses(fn() => slackai_ship_request($this->pdo, self::NOW, ['deploy_enabled' => false] + self::SHIP_ON, 'Rec1', 'deploy', '', $by), 'slackai_deploy_enabled');
        $this->assertTrue(slackai_ship_request($this->pdo, self::NOW, self::SHIP_ON, 'Rec1', 'deploy', '', $by)['created']);
        $job = slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:1', ['ship']);
        $in = slackai_ship_input($this->pdo, 'Rec1', json_decode((string)$this->job((int)$job['id'])['params'], true));
        $this->assertSame(['deploy', 'r1351'], [$in['step'], $in['commit_id']]);
        $this->done($job, ['ship' => ['deploy' => ['state' => 'deployed', 'files' => ['mod/quiz/startattempt.php'], 'missing' => [], 'summary' => '올림']]]);
        $ship = $this->ship();
        $this->assertSame(['deployed', 'r1351', ['mod/quiz/startattempt.php']], [$ship['state'], $ship['commit']['id'], $ship['deploy']['files']]);
        $this->refuses(fn() => slackai_ship_dismiss($this->pdo, self::NOW, 'Rec1', $by), '지울 메시지가 없습니다');
    }

    public function test_곧바로_적용_지침은_사람_없이_커밋하고_실패하면_자동_처리를_끈다(): void
    {
        $portJob = $this->shipReady(1);
        // 커밋 실행이 꺼져 있으면 자동화 지침이어도 아무것도 걸지 않는다
        $this->assertSame('off', slackai_ship_after($this->pdo, self::NOW, ['commit_enabled' => false] + self::SHIP_ON, $portJob));
        $this->assertSame([], $this->ship());
        $this->assertSame('queued', slackai_ship_after($this->pdo, self::NOW, self::SHIP_ON, $portJob));
        $this->assertSame(['wait', 1, 'auto'], [$this->ship()['state'], $this->ship()['auto'], $this->ship()['by']]);

        // 작업기가 일감을 실패로 끝내면(예: 허용하지 않은 작업기) 확인 대기로 돌아가고 그 주제의 자동 처리가 꺼진다
        $job = slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:1', ['ship']);
        slackai_report($this->pdo, self::NOW, ['job_id' => $job['id'], 'worker' => 'pc:1', 'event' => 'failed', 'error' => '패치가 지금 소스에 들어가지 않습니다']);
        $this->assertSame(['proposed', 'commit_failed'], [slackai_fix_get($this->pdo, 'Rec1', false)['status'], $this->ship()['state']]);
        $this->assertStringContainsString('들어가지 않습니다', $this->ship()['commit']['summary']);
        $this->assertSame(1, (int)$this->one("SELECT auto_off FROM slackai_coach_topics WHERE topic_key = 'ibt-quiz-password-bypass'"));
        // 한 번 실행한 것은 다시 스스로 걸지 않는다(사람이 본다). 사람은 다시 승인할 수 있고, git 커밋 번호도 받는다
        $this->assertSame('review', slackai_ship_after($this->pdo, self::NOW, self::SHIP_ON, $portJob));
        slackai_ship_request($this->pdo, self::NOW, self::SHIP_ON, 'Rec1', 'all', '', 'dev@example.com');
        $job = slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:1', ['ship']);
        $this->refuses(fn() => $this->done($job, ['ship' => 'x']), '결과가 없습니다');
        $this->done($job, ['ship' => ['commit' => ['ok' => true, 'id' => str_repeat('ab12', 10)], 'deploy' => ['state' => 'skipped', 'summary' => '작업기가 배포를 허용하지 않음']]]);
        $this->assertSame(['committed', str_repeat('ab12', 10)], [$this->ship()['state'], slackai_fix_get($this->pdo, 'Rec1', false)['commit_id']]);
    }

    public function test_수정_지침의_적용_방식이_저장된다(): void
    {
        $id = $this->playbook(['kind' => 'fix', 'name' => '곧바로', 'guide' => 'x', 'reply_tpl' => '', 'args' => [], 'auto' => 1]);
        $this->assertSame(1, (int)slackai_playbook($this->pdo, $id)['auto']);
        $id = $this->playbook(['kind' => 'fix', 'name' => '확인 후', 'guide' => 'x', 'reply_tpl' => '', 'args' => [], 'auto' => 0]);
        $this->assertSame(0, (int)slackai_playbook($this->pdo, $id)['auto']);
    }

    public function test_테스트_지침은_커밋하지_않고_결과를_시험_채널에_알린다(): void
    {
        $portJob = $this->shipReady(0);
        $dry = ['post_token' => 'xoxb-test', 'post_channel' => 'C0TEST'] + self::SHIP_ON;
        // 테스트 지침: 스스로 걸리지만 시험 실행이다. 패치는 확인 대기 그대로다
        $this->assertSame('test', slackai_ship_after($this->pdo, self::NOW, $dry, $portJob));
        $this->assertSame(['proposed', 'wait', true], [slackai_fix_get($this->pdo, 'Rec1', false)['status'], $this->ship()['state'], $this->ship()['dry']]);
        $job = slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:1', ['ship']);
        $in = slackai_ship_input($this->pdo, 'Rec1', json_decode((string)$this->job((int)$job['id'])['params'], true));
        $this->assertSame(['all', true], [$in['step'], $in['dry']]);
        // 작업기가 실수로 커밋 결과를 보내도 시험 실행은 커밋으로 기록하지 않는다
        $this->done($job, ['ship' => ['dry' => ['ok' => true, 'summary' => 'svn 저장소의 지금 소스에 파일 1개가 그대로 바뀝니다', 'files' => ['mod/quiz/startattempt.php']],
                                      'commit' => ['ok' => true, 'id' => 'r9']]]);
        $p = slackai_fix_get($this->pdo, 'Rec1', false);
        $this->assertSame(['proposed', '', 'dry', true], [$p['status'], (string)$p['commit_id'], $this->ship()['state'], $this->ship()['result']['ok']]);
        $this->assertSame(0, (int)$this->one("SELECT auto_off FROM slackai_coach_topics WHERE topic_key = 'ibt-quiz-password-bypass'"));

        // 시험 채널에 "실제였다면" 을 알린다
        $sent = [];
        $post = function ($method, $token, $fields) use (&$sent) { $sent[] = $fields; return ['ok' => true, 'ts' => '1700000000.' . count($sent)]; };
        $this->assertTrue(slackai_ship_notify($this->pdo, self::NOW, $dry, (int)$job['id'], '', $post)['posted']);
        $text = end($sent)['text'];
        // 채널에는 요약과 처리 결과 화면의 주소만, 전체 내용은 처리 결과에 남는다
        foreach (['시험 실행', '아무것도 하지 않았습니다', '그대로 들어갑니다', 'IBT 비밀번호 검증', '(테스트)', 'mod/quiz/startattempt.php', '처리 결과 #'] as $needle) {
            $this->assertStringContainsString($needle, $text);
        }
        $this->assertStringNotContainsString('#bugfix', $text);
        $res = slackai_results($this->pdo, ['mode' => 'test', 'kind' => 'fix']);
        $this->assertSame([1, 'Rec1', 'IBT 비밀번호 검증', 1], [count($res), $res[0]['request_id'], $res[0]['playbook_name'], $res[0]['ok']]);
        foreach (['SVN 저장소에 커밋', 'safepush', 'mod/quiz/startattempt.php', '#bugfix'] as $needle) $this->assertStringContainsString($needle, $res[0]['body_md']);
        $this->pdo->exec("INSERT INTO slackai_settings (k, v, updated_by, updated_at) VALUES ('portal_url', 'https://portal.example/slackai/', 'auto', NOW())");
        $this->assertStringContainsString('https://portal.example/slackai/results.php#r7', slackai_result_note($this->pdo, $dry, 7, '제목', ['한 줄']));
        $this->assertStringContainsString('https://x.example/s/results.php#r7', slackai_result_note($this->pdo, ['portal_url' => 'https://x.example/s'] + $dry, 7, '제목', []));
        $this->assertSame('C0TEST', end($sent)['channel']);
        $this->assertFalse(slackai_view($this->pdo, $dry, 'Rec1')['ship_can']['live']);

        // 시험 실행이 실패해도 패치는 그대로다. 글은 지울 수 있고, 지침을 자동화로 바꾼 뒤에는 승인하면 커밋으로 간다
        slackai_ship_request($this->pdo, self::NOW, $dry, 'Rec1', 'all', '', 'dev@example.com');
        $job = slackai_claim($this->pdo, self::CFG, self::NOW, 'pc:1', ['ship']);
        slackai_report($this->pdo, self::NOW, ['job_id' => $job['id'], 'worker' => 'pc:1', 'event' => 'failed', 'error' => '저장소를 받지 못했습니다']);
        $this->assertSame(['proposed', 'dry', false], [slackai_fix_get($this->pdo, 'Rec1', false)['status'], $this->ship()['state'], $this->ship()['result']['ok']]);
        slackai_ship_dismiss($this->pdo, self::NOW, 'Rec1', 'dev@example.com');
        $this->assertTrue($this->ship()['hidden']);
        $this->pdo->exec("UPDATE slackai_playbooks SET auto = 1 WHERE kind = 'fix'");
        slackai_ship_request($this->pdo, self::NOW, self::SHIP_ON, 'Rec1', 'all', '', 'dev@example.com');
        $this->assertSame(['committing', false], [slackai_fix_get($this->pdo, 'Rec1', false)['status'], $this->ship()['dry']]);
    }

    // ------------------------------------------------------------------ 진행상태 · 처리담당자(lib/ticket.php)

    public function test_자동화로_처리한_티켓은_진행중과_확인요청으로_바꾸고_담당자에_봇을_넣는다(): void
    {
        $this->ticket('Rec1');
        $this->pdo->exec("ALTER TABLE requests ADD COLUMN asg_id VARCHAR(255) NULL, ADD COLUMN status_id VARCHAR(40) NULL");
        $this->pdo->exec("UPDATE requests SET status = '등록', asg_id = 'U1', asg = '김개발' WHERE id = 'Rec1'");
        $cfg = ['ticket_mark' => true, 'post_token' => 'xoxb-bot', 'slack_token' => 'xoxp-user'] + self::CFG;
        $calls = [];
        $io = ['col' => ['status' => 'ColS', 'asg' => 'ColA'],
               'maps' => fn() => ['ColS' => ['Opt1' => '등록', 'Opt2' => '진행중', 'Opt3' => '확인요청(운영서버반영)', 'Opt4' => '완료']],
               'post' => function ($method, $token, $fields) use (&$calls) {
                   if ($method === 'auth.test') return ['ok' => true, 'user_id' => 'UBOT', 'user' => 'workhubai'];
                   $calls[] = [$token, json_decode($fields['cells'], true)[0]];
                   return ['ok' => true];
               }];
        $row = fn() => $this->pdo->query("SELECT status, status_id, asg_id, asg FROM requests WHERE id = 'Rec1'")->fetch(PDO::FETCH_NUM);

        // 꺼져 있으면(테스트 설정 포함) 아무것도 하지 않는다
        $this->assertSame('off', slackai_ticket_mark($this->pdo, self::NOW, self::CFG, 'Rec1', 'start', $io)['reason']);
        $this->assertSame([], $calls);

        // 시작: 진행중 + 담당자에 봇을 더한다(있던 담당자는 그대로). 봇 토큰으로 적는다
        $r = slackai_ticket_mark($this->pdo, self::NOW, $cfg, 'Rec1', 'start', $io);
        $this->assertSame(['진행중', true], [$r['status'], $r['asg']]);
        $this->assertSame(['진행중', 'Opt2', 'U1,UBOT', '김개발, workhubai'], $row());
        $this->assertSame([['xoxb-bot', ['row_id' => 'Rec1', 'column_id' => 'ColA', 'user' => ['U1', 'UBOT']]],
                           ['xoxb-bot', ['row_id' => 'Rec1', 'column_id' => 'ColS', 'select' => ['Opt2']]]], $calls);
        // 끝: 확인요청(운영서버반영). 완료로는 바꾸지 않는다. 같은 값이면 다시 적지 않는다
        $calls = [];
        slackai_ticket_mark($this->pdo, self::NOW, $cfg, 'Rec1', 'done', $io);
        slackai_ticket_mark($this->pdo, self::NOW, $cfg, 'Rec1', 'done', $io);
        $this->assertSame(['확인요청(운영서버반영)', 'Opt3', 'U1,UBOT'], array_slice($row(), 0, 3));
        $this->assertCount(1, $calls);

        // 사람이 이미 진행시킨 티켓은 시작 때 되돌리지 않고, 끝난 티켓은 건드리지 않는다
        $calls = [];
        slackai_ticket_mark($this->pdo, self::NOW, $cfg, 'Rec1', 'start', $io);
        $this->pdo->exec("UPDATE requests SET status = '완료' WHERE id = 'Rec1'");
        slackai_ticket_mark($this->pdo, self::NOW, $cfg, 'Rec1', 'done', $io);
        $this->assertSame([[], '완료'], [$calls, $row()[0]]);

        // 그 리스트에 없는 진행상태면 진행상태는 두고 사유를 남긴다. 봇 토큰에 권한이 없으면 다른 토큰으로 적는다
        $this->pdo->exec("UPDATE requests SET status = '진행중', asg_id = NULL, asg = NULL WHERE id = 'Rec1'");
        $io['maps'] = fn() => ['ColS' => ['Opt2' => '진행중']];
        $io['post'] = function ($method, $token, $fields) use (&$calls) {
            if ($method === 'auth.test') return ['ok' => true, 'user_id' => 'UBOT', 'user' => 'workhubai'];
            $calls[] = $token;
            return $token === 'xoxb-bot' ? ['ok' => false, 'error' => 'missing_scope'] : ['ok' => true];
        };
        $r = slackai_ticket_mark($this->pdo, self::NOW, $cfg, 'Rec1', 'done', $io);
        $this->assertSame([['xoxb-bot', 'xoxp-user'], true, '', '진행중', 'UBOT', 'workhubai'], [$calls, $r['asg'], $r['status'], $row()[0], $row()[2], $row()[3]]);
        $this->assertStringContainsString('확인요청(운영서버반영)', $r['errors'][0]);
        $this->assertSame(1, (int)$this->one("SELECT COUNT(*) FROM slackai_events WHERE type = 'ticket.mark_failed'"));
    }

    // ------------------------------------------------------------------ 처리 지침 초안 자동 등록(lib/draft.php)

    /** 새 티켓 Rec5 가 처리 기록과 같은 건으로 대조된 상태 */
    private function matched(int $runId, string $route, string $rid = 'Rec5'): void
    {
        $this->ticket($rid, ['title' => '[마바대] 같은 요청']);
        $this->pdo->exec("INSERT INTO slackai_analysis (request_id, match_run_id, match_route, match_conf, created_at, updated_at) VALUES ('{$rid}', {$runId}, '{$route}', 0.85, NOW(), NOW())");
    }

    public function test_자동화_후보로_분류된_주제에_지침이_없으면_꺼진_초안을_등록한다(): void
    {
        require_once __DIR__ . '/../lib/draft.php';
        $runId = $this->coachRun(['handling' => 'server', 'topic_key' => 'season-attendance-bulk-setting', 'topic_label' => '계절학기 출석부 일괄 설정',
                                  'auto_level' => 'approve', 'auto_steps' => "1. 예시 강좌를 조회한다\n2. 스크립트로 적용한다", 'auto_params' => '연도, 학기 코드, 예시 강좌 번호']);
        $sent = [];
        $post = function ($m, $t, $f) use (&$sent) { $sent[] = $f; return ['ok' => true, 'ts' => '1700000000.' . count($sent)]; };
        $cfg = self::CFG + ['api_key' => 'sk-test', 'post_token' => 'xoxb-test', 'post_channel' => 'C0TEST'];
        // 대조된 티켓이 없으면 아무것도 하지 않는다
        $this->assertSame('none', slackai_draft_scan($this->pdo, self::NOW, $cfg, null, $post, '')['state']);
        $this->matched($runId, 'action');

        $asked = [];
        $gen = function ($key, $opt) use (&$asked) {
            $asked[] = $opt;
            return ['data' => ['name' => '계절학기 온라인 출석부 일괄 설정', 'match_hint' => "[맞는 문의]\n- 학사반입 뒤 예시 강좌 기준 일괄 설정 요청", 'guide' => '',
                               'doc_md' => "## 처리 순서\n1. 예시 강좌 조회", 'reply_tpl' => '안녕하세요. {요청한 학기} 강좌에 일괄 적용했습니다.'], 'cost_usd' => 0.02];
        };
        $made = slackai_draft_scan($this->pdo, self::NOW, $cfg, $gen, $post, '', 'sonnet');
        $this->assertSame(['created', 'action', 'model'], [$made['state'], $made['kind'], $made['by']]);
        $this->assertStringContainsString('계절학기 출석부 일괄 설정', $asked[0]['user']);
        $pb = slackai_playbook($this->pdo, $made['id']);
        // 꺼진 상태 · 자동 아님 · 그 주제에 이어 둠 · 스크립트는 비어 있음 · AI 등록 표시
        $this->assertSame([0, 0, 'season-attendance-bulk-setting', '', 'ai', 'action'],
                          [$pb['enabled'], $pb['auto'], $pb['topic_key'], (string)$pb['script'], $pb['source'], $pb['kind']]);
        $this->assertSame('안녕하세요. (요청한 학기) 강좌에 일괄 적용했습니다.', $pb['reply_tpl']);   // 중괄호는 인자 자리로 읽히므로 바꾼다
        $this->assertStringContainsString('AI 가 처리 기록', $pb['doc_md']);
        $this->assertSame([], slackai_playbooks_by_topic($this->pdo));                              // 꺼져 있어 대조·실행에 쓰이지 않는다
        $this->assertSame([], slackai_playbooks($this->pdo, true));
        // 시험 채널에 새 글(스레드 아님)로 "승인 필요" 를 알린다
        $this->assertStringContainsString('[승인 필요] AI 가 처리 지침 초안을 등록했습니다', end($sent)['text']);
        $this->assertStringContainsString('계절학기 온라인 출석부 일괄 설정', end($sent)['text']);
        $this->assertSame(['C0TEST', false, 1], [end($sent)['channel'], isset(end($sent)['thread_ts']), count($sent)]);
        // 사람이 만든 것 · AI 초안을 켠 것은 첫 줄이 다르다. 주소를 알면 그 지침으로 가는 링크를 붙인다
        $this->pdo->exec("INSERT INTO slackai_settings (k, v, updated_by, updated_at) VALUES ('portal_url', 'https://portal.test/slackai/', 'auto', NOW())");
        $mine = $this->playbook(['kind' => 'reply', 'name' => '과제 <용량> 안내', 'auto' => 1]);
        $this->assertSame('posted', slackai_playbook_announce($this->pdo, self::NOW, $cfg, $mine, 'new', '홍길동', $post));
        $this->assertStringContainsString('[새 처리 지침] 홍길동 님이 처리 지침을 만들었습니다', end($sent)['text']);
        $this->assertStringContainsString('과제 &lt;용량&gt; 안내', end($sent)['text']);
        $this->assertStringContainsString('실행 방식: 자동화', end($sent)['text']);
        $this->assertStringContainsString("<https://portal.test/slackai/playbooks.php#p{$mine}|", end($sent)['text']);
        $this->assertStringNotContainsString('승인 필요', end($sent)['text']);
        slackai_playbook_announce($this->pdo, self::NOW, $cfg, $made['id'], 'approved', '홍길동', $post);
        $this->assertStringContainsString('[승인됨] 홍길동 님이 AI 가 등록한 처리 지침 초안을 켰습니다', end($sent)['text']);
        // 시험 채널이 없으면 올리지 않는다
        $this->assertSame('off', slackai_playbook_announce($this->pdo, self::NOW, self::CFG, $mine, 'new', '홍길동', $post));
        $this->pdo->exec("DELETE FROM slackai_playbooks WHERE id = {$mine}");
        $this->pdo->exec("DELETE FROM slackai_settings WHERE k = 'portal_url'");

        // 주제마다 한 번만: 다시 돌아도, 사람이 지워도 다시 만들지 않는다
        $this->assertSame('none', slackai_draft_scan($this->pdo, self::NOW, $cfg, $gen, $post, '')['state']);
        slackai_playbook_delete($this->pdo, self::NOW, $made['id'], 'dev@example.com');
        $this->assertSame('none', slackai_draft_scan($this->pdo, self::NOW, $cfg, $gen, $post, '')['state']);
        $this->assertCount(1, $asked);
        // 켜려면 스크립트 경로를 적어야 한다
        $this->refuses(fn() => $this->playbook(['kind' => 'action', 'name' => 'x', 'script' => '', 'reply_tpl' => '', 'args' => [], 'enabled' => 1]), '스크립트 경로');
    }

    public function test_초안의_종류는_처리_방식을_따르고_이미_지침이_있는_주제는_건너뛴다(): void
    {
        require_once __DIR__ . '/../lib/draft.php';
        $post = fn() => ['ok' => true, 'ts' => '1.1'];
        // 코드 수정 주제: 모델을 못 쓰면 처리 기록의 글로 수정 지침 초안을 만든다
        $code = $this->coachRun(['ticket_id' => 'RecPAST002', 'handling' => 'code_school', 'topic_key' => 'excel-sort', 'topic_label' => '엑셀 정렬', 'diff' => self::PORT_DIFF,
                                 'resolution' => 'export.php 의 정렬 조건을 화면과 맞춘다']);
        $this->matched($code, 'code', 'Rec5');
        $made = slackai_draft_scan($this->pdo, self::NOW, self::CFG, null, $post, '');
        $pb = slackai_playbook($this->pdo, $made['id']);
        $this->assertSame(['created', 'fix', 'record', 0, 'excel-sort', '엑셀 정렬', 'export.php 의 정렬 조건을 화면과 맞춘다'],
                          [$made['state'], $made['kind'], $made['by'], $pb['enabled'], $pb['topic_key'], $pb['name'], $pb['guide']]);
        // 꺼져 있으므로 패치 옮기기도 걸리지 않는다
        $this->refuses(fn() => slackai_port_resolve($this->pdo, self::PORT_ON, 'Rec5'), '수정 지침이 없습니다');

        // 안내 주제 → 정해진 안내
        $guide = $this->coachRun(['ticket_id' => 'RecPAST003', 'handling' => 'guide', 'topic_key' => 'assign-size', 'topic_label' => '과제 용량']);
        $this->matched($guide, 'answer', 'Rec6');
        $made = slackai_draft_scan($this->pdo, self::NOW, self::CFG, null, $post, '');
        $this->assertSame(['created', 'reply', '과제 설정에서 최대 제출 용량을 올리시면 됩니다.'], [$made['state'], $made['kind'], slackai_playbook($this->pdo, $made['id'])['reply_tpl']]);

        // 사람이 이미 지침을 이어 둔 주제, 사람이 처리할 것으로 분류된 티켓, 제외 판정 주제는 만들지 않는다
        $srv = $this->coachRun(['ticket_id' => 'RecPAST004', 'handling' => 'server', 'topic_key' => 'cron-dead', 'topic_label' => '크론']);
        $this->playbook(['kind' => 'action', 'name' => '크론 되살리기', 'script' => 'builtin:cronfix', 'reply_tpl' => '', 'args' => [], 'topic_key' => 'cron-dead', 'auto' => 0]);
        $this->matched($srv, 'action', 'Rec7');
        $this->assertSame('linked', slackai_draft_scan($this->pdo, self::NOW, self::CFG, null, $post, '')['state']);
        $manual = $this->coachRun(['ticket_id' => 'RecPAST005', 'handling' => 'data', 'topic_key' => 'grade-reimport', 'topic_label' => '성적 재반입']);
        $this->matched($manual, 'manual', 'Rec8');
        $this->assertSame('none', slackai_draft_scan($this->pdo, self::NOW, self::CFG, null, $post, '')['state']);
        $this->assertSame(3, (int)$this->one("SELECT COUNT(*) FROM slackai_playbooks"));
    }

    /** 사람이 만든 "정해진 안내" 는 주제에 이을 수 없다. 주제만 보고 가리면 같은 문의의 초안이 또 생긴다 */
    public function test_같은_문의를_다루는_지침이_이미_있으면_주제에_이어_두지_않았어도_초안을_만들지_않는다(): void
    {
        require_once __DIR__ . '/../lib/draft.php';
        $sent = [];
        $post = function ($m, $t, $f) use (&$sent) { $sent[] = $f; return ['ok' => true, 'ts' => '1.' . count($sent)]; };
        $cfg = self::CFG + ['api_key' => 'sk-test', 'post_token' => 'xoxb-test', 'post_channel' => 'C0TEST'];
        $mine = $this->playbook(['kind' => 'reply', 'name' => '대용량 과제 다운로드 주소 생성', 'match_hint' => "[맞는 문의]\n- 과제 제출 파일을 압축해서 다운로드 링크로 달라는 요청",
                                 'reply_tpl' => "안녕하세요. 아래 주소에서 받으실 수 있습니다.\n\n{result}", 'args' => [], 'auto' => 1]);
        $this->assertNull(slackai_playbook($this->pdo, $mine)['topic_key']);
        $count = fn() => (int)$this->one("SELECT COUNT(*) FROM slackai_playbooks");
        $skipped = fn() => json_decode((string)$this->one("SELECT detail FROM slackai_events WHERE type = 'playbook.draft_skipped' ORDER BY id DESC LIMIT 1"), true);

        // ② 그 티켓에 이미 그 지침이 붙어 있다(대조가 직접 맞춘 것): 모델에게 묻지도 않는다
        $run = $this->coachRun(['ticket_id' => 'RecPAST010', 'handling' => 'server', 'topic_key' => 'assign-large-download-link', 'topic_label' => '대용량 과제 다운로드 링크 생성']);
        $this->matched($run, 'action', 'Rec5');
        $this->pdo->exec("UPDATE slackai_analysis SET playbook_id = {$mine} WHERE request_id = 'Rec5'");
        $never = function () { $this->fail('모델을 불렀다'); };
        $this->assertSame(['state' => 'linked', 'id' => $mine, 'by' => 'ticket'], slackai_draft_scan($this->pdo, self::NOW, $cfg, $never, $post, ''));
        $this->assertSame([1, 1, []], [$count(), (int)$this->one("SELECT pb_drafted FROM slackai_coach_topics WHERE topic_key = 'assign-large-download-link'"), $sent]);
        $this->assertSame(['assign-large-download-link', $mine, 'ticket'], [$skipped()['topic'], $skipped()['same_as'], $skipped()['by']]);
        $this->assertSame('none', slackai_draft_scan($this->pdo, self::NOW, $cfg, $never, $post, '')['state']);   // 주제마다 한 번만

        // ③ 티켓에는 붙지 않았지만(꺼 둔 지침 등) 모델이 지금 있는 지침 목록에서 같은 문의를 다루는 것을 찾았다
        $this->pdo->exec("UPDATE slackai_playbooks SET enabled = 0 WHERE id = {$mine}");
        $run2 = $this->coachRun(['ticket_id' => 'RecPAST011', 'handling' => 'server', 'topic_key' => 'assign-zip-link', 'topic_label' => '과제 제출물 압축 링크']);
        $this->matched($run2, 'action', 'Rec6');
        $asked = [];
        $gen = function ($key, $opt) use (&$asked, &$same) {
            $asked[] = $opt;
            return ['data' => ['same_as' => $same, 'name' => $same ? '' : '과제 제출물 압축 링크 전달', 'match_hint' => $same ? '' : "[맞는 문의]\n- 압축 링크 요청", 'guide' => '', 'doc_md' => '', 'reply_tpl' => ''],
                    'cost_usd' => 0.01];
        };
        $same = $mine;
        $this->assertSame(['state' => 'linked', 'id' => $mine, 'by' => 'model'], slackai_draft_scan($this->pdo, self::NOW, $cfg, $gen, $post, ''));
        // 모델에는 지금 있는 지침의 id · 종류 · 이름 · "어떤 문의에 쓰는지" 가 간다
        $this->assertStringContainsString("# 이미 있는 처리 지침\n- id {$mine} | 정해진 안내 | 대용량 과제 다운로드 주소 생성\n  어떤 문의에 쓰는지: [맞는 문의]\n  - 과제 제출 파일을 압축해서", $asked[0]['user']);
        $this->assertContains('same_as', $asked[0]['schema']['required']);
        $this->assertSame([1, [], 'model', 0.01], [$count(), $sent, $skipped()['by'], $skipped()['cost_usd']]);

        // 목록에 없는 id 를 대면 믿지 않고 초안을 만든다. 같은 것이 없다고 하면(0) 예전처럼 만든다
        $run3 = $this->coachRun(['ticket_id' => 'RecPAST012', 'handling' => 'server', 'topic_key' => 'quiz-reopen', 'topic_label' => '퀴즈 재응시 열기']);
        $this->matched($run3, 'action', 'Rec7');
        $same = 9999;
        $made = slackai_draft_scan($this->pdo, self::NOW, $cfg, $gen, $post, '');
        $this->assertSame(['created', 'action', 2], [$made['state'], $made['kind'], $count()]);
        $this->assertStringContainsString('[승인 필요] AI 가 처리 지침 초안을 등록했습니다', end($sent)['text']);
    }

    // ---------- 지침 문서대로 실행 ----------

    private const DOC = ['action_mode' => 'apply', 'api_key' => 'sk-test', 'post_token' => 'xoxb-test', 'post_channel' => 'C0TEST', 'post_boards' => [], 'board_channels' => []];

    /** 답변에 실행 결과가 들어가고 자동화 문서가 있는 "정해진 안내" 지침이 붙은 티켓 */
    private function docTicket(int $auto = 1): int
    {
        $this->envhub();
        $id = $this->playbook(['name' => '대용량 과제 다운로드 주소 생성', 'match_hint' => '과제 제출물을 한꺼번에 받게 해 달라는 문의', 'reply_tpl' => "안녕하세요.\n{result}",
                               'args' => [['name' => 'cmids', 'regex' => '[0-9]+(,[0-9]+)*', 'desc' => '과제 번호']], 'auto' => $auto,
                               'doc_md' => "# 절차\n1. 무들 폴더 확인\n2. 압축 실행"]);
        $this->analyzed(['playbook_id' => $id, 'playbook_args' => ['cmids' => '15888'], 'playbook_conf' => 0.95]);
        return $id;
    }

    /** 모델의 차례를 정해 둔 대로 돌려준다 */
    private function docTurn(array &$seen, array $answers): callable
    {
        return function (string $key, array $opt) use (&$seen, &$answers) {
            $seen[] = $opt;
            $a = array_shift($answers);
            if ($a instanceof \Throwable) throw $a;
            return $a + ['model' => 'claude-opus-5-5', 'tokens_in' => 1000, 'tokens_out' => 100, 'cost_usd' => 0.01];
        };
    }

    private function docFinal(string $status, string $reply = ''): array
    {
        return ['stop' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode(
            ['status' => $status, 'summary' => '과제 1개를 압축했습니다', 'reply_md' => $reply, 'record_md' => '- cmid 15888: 1.2GB'], JSON_UNESCAPED_UNICODE)]]];
    }

    public function test_지침_문서대로_실행은_모델이_부른_명령을_작업기가_실행하게_하고_끝나면_답변을_단다(): void
    {
        $cfg = self::CFG + self::DOC;
        $pb = $this->docTicket();
        $triage = (int)$this->one("SELECT id FROM slackai_jobs WHERE kind = 'triage'");
        $calls = [];
        $this->assertSame('off', slackai_docrun_after($this->pdo, self::NOW, self::CFG + ['action_mode' => 'off'], $triage, '', $this->slack($calls)));   // 기본은 꺼짐
        $this->assertSame('off', slackai_cfg([])['action_mode']);
        $this->assertSame('queued:apply', slackai_docrun_after($this->pdo, self::NOW, $cfg, $triage, '', $this->slack($calls)));
        // 실제 처리를 시작하면 시험 채널의 그 티켓 스레드에 진행중이라고 적는다(티켓 하나에 글 하나, 진행 상황은 스레드)
        $this->assertStringStartsWith('*[자동화] 지침 문서대로 실행 — 진행중*', end($calls)[2]['text']);
        $this->assertNotSame('', (string)(end($calls)[2]['thread_ts'] ?? ''));
        $this->assertArrayNotHasKey('reply_broadcast', end($calls)[2]);

        $job = slackai_claim($this->pdo, $cfg, self::NOW, 'pc:1', ['docrun']);
        $params = json_decode($job['params'], true);
        // 작업기에게는 어느 대학에 어떤 방식으로 붙는지만 준다(문서·티켓 글은 주지 않는다)
        $this->assertSame(['request' => ['id' => 'Rec1', 'title' => '[가나대] 과제 <제출> 오류 & 문의'], 'mode' => 'apply',
                           'school' => ['id' => 1, 'name' => '가나대학교', 'vpn' => 'Arcon'], 'playbook' => ['id' => $pb, 'name' => '대용량 과제 다운로드 주소 생성']],
                          slackai_docrun_input($this->pdo, $cfg, 'Rec1', $params));

        $seen = [];
        $turn = $this->docTurn($seen, [
            ['stop' => 'tool_use', 'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig=='],
                                                 ['type' => 'tool_use', 'id' => 't1', 'name' => 'server_command', 'input' => ['command' => 'ls /data/WebRoot']]]],
            $this->docFinal('done', "안녕하세요.\n- 과제 : https://lms.gana.example/_assigndownload/15888.zip (1.2GB)"),
        ]);
        $me = ['job_id' => $job['id'], 'worker' => 'pc:1'];
        $run = slackai_docrun_step_begin($this->pdo, self::NOW, $cfg, $me, null, $turn, fn() => self::NOW);
        $this->assertSame(['state' => 'wait'], slackai_docrun_step_poll($this->pdo, self::NOW, $me));
        $run();
        $this->assertSame(['state' => 'calls', 'calls' => [['id' => 't1', 'name' => 'server_command', 'input' => ['command' => 'ls /data/WebRoot']]]],
                          slackai_docrun_step_poll($this->pdo, self::NOW, $me));
        // 지시는 문서(시스템 글)이고, 티켓은 자료로 첫 글에 들어간다
        $this->assertStringContainsString("# 처리 지침 문서: 대용량 과제 다운로드 주소 생성\n\n# 절차\n1. 무들 폴더 확인\n2. 압축 실행", $seen[0]['system']);
        $this->assertStringContainsString('지금은 **자동화**다', $seen[0]['system']);
        $first = $seen[0]['messages'][0]['content'];
        foreach (['자동화(실제로 실행한다)', '- cmids: 15888', 'VPN: 필요(Arcon)', '- 제목: [가나대] 과제 <제출> 오류 & 문의', "{result}"] as $part) $this->assertStringContainsString($part, $first);
        $this->assertSame(['server_command', 'db_query'], array_column($seen[0]['tools'], 'name'));
        $this->assertSame('opus', $seen[0]['model']);

        // 결과를 받을 차례가 아니면 받지 않는다. 작업기가 보낸 결과는 모델이 부른 도구에 맞춰 붙인다
        $run = slackai_docrun_step_begin($this->pdo, self::NOW, $cfg, $me + ['results' => [['id' => 't1', 'content' => "exit=0\nmoodle", 'is_error' => false], ['id' => 'x9', 'content' => '끼워 넣은 것']]], null, $turn, fn() => self::NOW);
        $run();
        $this->assertSame(['state' => 'final', 'final' => ['status' => 'done', 'summary' => '과제 1개를 압축했습니다']], slackai_docrun_step_poll($this->pdo, self::NOW, $me));
        $this->assertSame(['user', 'assistant', 'user'], array_column($seen[1]['messages'], 'role'));
        $this->assertSame('sig==', $seen[1]['messages'][1]['content'][0]['signature']);   // 모델의 글은 그대로 돌려보낸다
        $this->assertSame([['type' => 'tool_result', 'tool_use_id' => 't1', 'content' => "exit=0\nmoodle", 'is_error' => false]], $seen[1]['messages'][2]['content']);
        $this->refuses(fn() => slackai_docrun_step_begin($this->pdo, self::NOW, $cfg, $me + ['results' => []], null, $turn), '받을 차례가 아닙니다');

        // 끝: 답변과 기록은 서버가 모델에게 받은 것을 쓴다(작업기가 보낸 글은 쓰지 않는다)
        $this->done($this->job((int)$job['id']), ['docrun' => ['status' => 'done', 'reply_md' => '작업기가 끼워 넣은 답변', 'server' => '운영서버 1 10.0.0.1',
                                                             'log' => [['tool' => 'server_command', 'command' => 'ls /data/WebRoot', 'rc' => 'exit 0', 'sec' => 1]]]]);
        $done = $this->job((int)$job['id']);
        $this->assertSame(['kind' => 'docrun', 'mode' => 'apply', 'status' => 'done', 'playbook_id' => $pb, 'summary' => '과제 1개를 압축했습니다', 'steps' => 1], json_decode($done['result'], true));
        $this->assertEqualsWithDelta(0.07, (float)$done['cost_usd'], 0.0001);                    // 모델 두 차례 + 보고
        $this->assertStringNotContainsString('messages', (string)$done['aux']);                  // 대화는 남기지 않는다
        $this->assertStringContainsString('15888.zip', slackai_state($this->pdo, 'Rec1')['analysis']['reply_md']);

        $calls = [];
        $this->assertSame('replied', slackai_docrun_after($this->pdo, self::NOW, $cfg, (int)$job['id'], '', $this->slack($calls)));
        $texts = array_map(fn($c) => $c[2]['text'], $calls);
        $this->assertNotEmpty(array_filter($texts, fn($t) => str_contains($t, '_assigndownload/15888.zip') && !str_contains($t, '끼워 넣은')));
        $this->assertNotEmpty(array_filter($texts, fn($t) => str_contains($t, '[자동화] 지침 문서대로 실행')));
        $res = slackai_results($this->pdo, ['mode' => 'auto', 'kind' => 'action'])[0];
        $this->assertSame([1, $pb], [$res['ok'], $res['playbook_id']]);
        $this->assertStringContainsString("## 실행한 명령 — 운영서버 1 10.0.0.1\n1. `ls /data/WebRoot` → exit 0", $res['body_md']);
        $this->assertSame('published_before', slackai_docrun_after($this->pdo, self::NOW, $cfg, (int)$job['id'], '', $this->slack($calls)));
        // 이미 실제로 처리한 티켓은 다시 분석해도 또 실행하지 않는다
        $this->assertSame('kept', slackai_docrun_after($this->pdo, self::NOW, $cfg, $triage, '', $this->slack($calls)));
    }

    public function test_지침_문서대로_실행의_테스트는_조회만_하고_시험_채널에만_알린다(): void
    {
        $cfg = self::CFG + self::DOC;
        $pb = $this->docTicket(0);                      // 테스트로 둔 지침
        $triage = (int)$this->one("SELECT id FROM slackai_jobs WHERE kind = 'triage'");
        $calls = [];
        // 접수 분석 뒤의 "실행하지 않았습니다" 보고는 올리지 않는다(문서대로 실행이 끝난 뒤에 결과를 알린다)
        $this->assertSame(['posted' => false, 'reason' => 'docrun'], slackai_notify_job($this->pdo, self::NOW, $cfg, $triage, '', $this->slack($calls)));
        $this->assertSame('queued:test', slackai_docrun_after($this->pdo, self::NOW, $cfg, $triage, '', $this->slack($calls)));
        $job = slackai_claim($this->pdo, $cfg, self::NOW, 'pc:1', ['docrun']);
        $me = ['job_id' => $job['id'], 'worker' => 'pc:1'];
        $seen = [];
        $run = slackai_docrun_step_begin($this->pdo, self::NOW, $cfg, $me, null, $this->docTurn($seen, [$this->docFinal('stopped', '달았을 답변')]), fn() => self::NOW);
        $run();
        $this->assertStringContainsString('지금은 **테스트**다. 서버를 조회만 한다', $seen[0]['system']);
        $before = slackai_state($this->pdo, 'Rec1')['analysis']['reply_md'];
        $this->done($this->job((int)$job['id']), ['docrun' => ['log' => []]]);
        $this->assertSame($before, slackai_state($this->pdo, 'Rec1')['analysis']['reply_md']);   // 만들지 않은 결과가 든 답변을 초안에 넣지 않는다
        $calls = [];
        $this->assertSame('tested:stopped', slackai_docrun_after($this->pdo, self::NOW, $cfg, (int)$job['id'], '', $this->slack($calls)));
        $note = end($calls)[2]['text'];
        $this->assertStringContainsString('[테스트] 지침 문서대로 실행 — 멈춤: 서버는 조회만 했습니다', $note);
        $this->assertStringContainsString('테스트 실행입니다', $note);
        $this->assertSame(0, (int)$this->one("SELECT COUNT(*) FROM slackai_events WHERE type = 'reply.posted'"));
        $this->assertStringContainsString('(서버에 접속하지 않았습니다)', slackai_results($this->pdo, ['mode' => 'test'])[0]['body_md']);

        // 서버 설정이 미리 보기까지만이면 자동화로 둔 지침도 조회만 한다. 테스트로 끝난 티켓은 다시 걸 수 있다
        $this->playbook(['id' => $pb, 'name' => '대용량 과제 다운로드 주소 생성', 'match_hint' => '과제', 'reply_tpl' => "안녕하세요.\n{result}", 'doc_md' => '# 절차', 'auto' => 1,
                         'args' => [['name' => 'cmids', 'regex' => '[0-9]+(,[0-9]+)*', 'desc' => '과제 번호']]]);
        $this->assertSame('queued:test', slackai_docrun_after($this->pdo, self::NOW, ['action_mode' => 'preview'] + $cfg, $triage, '', $this->slack($calls)));
        $this->pdo->exec("UPDATE slackai_jobs SET status = 'cancelled', open_key = NULL WHERE kind = 'docrun' AND status = 'queued'");

        // 실제 실행으로 건 뒤 지침이 테스트로 바뀌었으면 실행하지 않는다
        $this->assertSame('queued:apply', slackai_docrun_after($this->pdo, self::NOW, $cfg, $triage, '', $this->slack($calls)));
        $job = slackai_claim($this->pdo, $cfg, self::NOW, 'pc:1', ['docrun']);
        $me = ['job_id' => $job['id'], 'worker' => 'pc:1'];
        $params = json_decode($job['params'], true);
        $this->refuses(fn() => slackai_docrun_input($this->pdo, ['action_mode' => 'preview'] + $cfg, 'Rec1', $params), '허용되지 않게 바뀌었습니다');
        $this->refuses(fn() => slackai_docrun_input($this->pdo, ['action_mode' => 'off'] + $cfg, 'Rec1', $params), '꺼져 있습니다');
        // 모델 오류는 작업기에 오류로 알린다. 그 비용은 일감에 적힌다
        $run = slackai_docrun_step_begin($this->pdo, self::NOW, $cfg, $me, null,
                                         $this->docTurn($seen, [new \SlackAiLlmUsageError('모델이 이 요청에 답하지 않았습니다(refusal)', ['model' => 'm', 'tokens_in' => 10, 'tokens_out' => 1, 'cost_usd' => 0.02])]), fn() => self::NOW);
        $run();
        $this->assertSame(['state' => 'error', 'error' => '모델이 이 요청에 답하지 않았습니다(refusal)'], slackai_docrun_step_poll($this->pdo, self::NOW, $me));
        $this->assertEqualsWithDelta(0.02, (float)$this->job((int)$job['id'])['cost_usd'], 0.0001);
        $this->refuses(fn() => $this->done($this->job((int)$job['id']), ['docrun' => ['log' => []]]), '실행이 끝나지 않았습니다');
        // 차례 한도, 그리고 실제 실행이 끊겼다 다시 잡힌 일감은 처음부터 돌리지 않는다
        $this->pdo->prepare("UPDATE slackai_jobs SET aux = ? WHERE id = ?")->execute([json_encode(['state' => 'calls', 'calls' => [], 'turns' => SLACKAI_DOCRUN_MAX_TURNS, 'messages' => [['role' => 'user', 'content' => 'x']], 'system' => 's']), $job['id']]);
        $this->refuses(fn() => slackai_docrun_step_begin($this->pdo, self::NOW, $cfg, $me, null, $this->docTurn($seen, [])), '차례 한도');
        $this->pdo->prepare("UPDATE slackai_jobs SET aux = NULL, attempts = 2 WHERE id = ?")->execute([$job['id']]);
        $this->refuses(fn() => slackai_docrun_step_begin($this->pdo, self::NOW, $cfg, $me, null, $this->docTurn($seen, [])), '앞선 실행이 중간에 끊겼습니다');

        // 실패로 끝난 실행도 묻히지 않게 시험 채널에 알린다
        slackai_report($this->pdo, self::NOW, $me + ['event' => 'failed', 'error' => '앞선 실행이 중간에 끊겼습니다']);
        $calls = [];
        $this->assertSame('noted', slackai_docrun_failed_after($this->pdo, self::NOW, $cfg, (int)$job['id'], '', $this->slack($calls)));
        $this->assertStringContainsString('[자동화] 지침 문서대로 실행 — 끝내지 못했습니다', end($calls)[2]['text']);
        $this->assertStringContainsString('서버 상태를 확인하세요', end($calls)[2]['text']);
    }

    public function test_문서대로_실행하는_지침은_답변에_실행_결과가_들어가고_문서가_있는_정해진_안내뿐이다(): void
    {
        $pb = ['enabled' => 1, 'kind' => 'reply', 'reply_tpl' => "안내\n{result}", 'doc_md' => '# 절차'];
        $this->assertTrue(slackai_docrun_playbook($pb));
        foreach ([['enabled' => 0], ['kind' => 'action'], ['kind' => 'fix'], ['reply_tpl' => '안내'], ['doc_md' => ' ']] as $change) {
            $this->assertFalse(slackai_docrun_playbook($change + $pb), json_encode($change));
        }
        $this->assertFalse(slackai_docrun_playbook(null));
    }

    public function test_도구를_쓰는_대화의_한_차례를_Claude_API_에_보낸다(): void
    {
        $sent = null;
        $http = function (array $headers, string $body, int $timeout) use (&$sent) {
            $sent = json_decode($body, true);
            return ['status' => 200, 'retry_after' => 0, 'body' => json_encode(['model' => 'claude-opus-5-5', 'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 100, 'cache_read_input_tokens' => 900, 'output_tokens' => 50],
                'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'server_command', 'input' => ['command' => 'ls']]]])];
        };
        $messages = [['role' => 'user', 'content' => '티켓']];
        $r = slackai_llm_turn('sk-test', ['model' => 'opus', 'system' => '문서', 'messages' => $messages, 'tools' => SLACKAI_DOCRUN_TOOLS,
                                          'schema' => SLACKAI_DOCRUN_SCHEMA, 'effort' => 'high'], $http, fn() => null);
        $this->assertSame(['tool_use', 't1', 1000, 50], [$r['stop'], $r['content'][0]['id'], $r['tokens_in'], $r['tokens_out']]);
        $this->assertSame(['claude-opus-5-5', '문서', $messages, 'default'], [$sent['model'], $sent['system'], $sent['messages'], $sent['fallbacks']]);
        $this->assertSame(['server_command', 'db_query'], array_column($sent['tools'], 'name'));
        $this->assertSame(['json_schema', 'high'], [$sent['output_config']['format']['type'], $sent['output_config']['effort']]);
        $this->assertSame(['type' => 'ephemeral'], $sent['cache_control']);
        $this->assertArrayNotHasKey('thinking', $sent);

        $refuse = fn() => ['status' => 200, 'retry_after' => 0, 'body' => json_encode(['stop_reason' => 'refusal', 'content' => [], 'usage' => ['input_tokens' => 5, 'output_tokens' => 0]])];
        try {
            slackai_llm_turn('sk-test', ['model' => 'opus', 'system' => '', 'messages' => $messages, 'tools' => [], 'schema' => SLACKAI_DOCRUN_SCHEMA], $refuse, fn() => null);
            $this->fail('거절은 오류다');
        } catch (\SlackAiLlmUsageError $e) {
            $this->assertSame(5, $e->usage['tokens_in']);
        }
    }
}
