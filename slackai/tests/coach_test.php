<?php

namespace SlackAi\Tests;

use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../lib/coach.php';

/**
 * ai-coach 처리 기록: 저장·덮어쓰기, 주제 집계와 자동화 단계, 비슷한 기록 찾기, 커밋 연결, 틀림 표시.
 * 메모리 sqlite 에서 돈다(표는 여기서 만든다 — 칸 이름은 slackai_coach_migrate 와 같다).
 */
final class coach_test extends TestCase
{
    private const NOW = '2026-12-11 10:00:00';
    private const USER = ['id' => 7, 'name' => '김개발'];

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->pdo->exec("CREATE TABLE slackai_coach_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, ticket_id TEXT NOT NULL, ticket_url TEXT DEFAULT '', title TEXT DEFAULT '',
            school_name TEXT DEFAULT '', access_id INTEGER DEFAULT 0, project TEXT DEFAULT '', moodle_ver TEXT DEFAULT '', user_id INTEGER NOT NULL, user_name TEXT DEFAULT '',
            route TEXT DEFAULT '', handling TEXT NOT NULL, topic_key TEXT NOT NULL, source_dep TEXT NOT NULL, auto_level TEXT NOT NULL, auto_reason TEXT DEFAULT '',
            auto_steps TEXT, auto_params TEXT DEFAULT '', summary TEXT, cause TEXT, resolution TEXT, reply TEXT, files TEXT, queries TEXT, diff TEXT,
            commit_id TEXT DEFAULT '', commit_repo TEXT DEFAULT '', commit_diff TEXT, commit_by TEXT DEFAULT '', commit_at TEXT, db_queries INTEGER DEFAULT 0, used_logs INTEGER DEFAULT 0, fixed INTEGER DEFAULT 0,
            resolved INTEGER DEFAULT 0, wrong INTEGER DEFAULT 0, wrong_note TEXT DEFAULT '', wrong_by TEXT DEFAULT '', created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
            UNIQUE (ticket_id, user_id))");
        $this->pdo->exec("CREATE TABLE slackai_coach_topics (topic_key TEXT PRIMARY KEY, label TEXT NOT NULL, decision TEXT DEFAULT '', note TEXT DEFAULT '',
            decided_by TEXT DEFAULT '', decided_at TEXT, auto_off INTEGER DEFAULT 0, auto_off_reason TEXT DEFAULT '', created_at TEXT NOT NULL)");
        $this->pdo->exec("CREATE TABLE slackai_ticket_commits (id INTEGER PRIMARY KEY AUTOINCREMENT, ticket_id TEXT NOT NULL, commit_id TEXT NOT NULL, commit_repo TEXT DEFAULT '',
            diff TEXT, note TEXT DEFAULT '', user_name TEXT DEFAULT '', created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (ticket_id, commit_id))");
    }

    private function input(array $over = []): array
    {
        return $over + [
            'ticket_url' => 'https://coursemos.slack.com/lists/T1/F1?record_id=Rec0AAAAAA1',
            'title' => '[가나대] 크론이 돌지 않습니다', 'school_name' => '가나대', 'moodle_ver' => '3.9',
            'route' => 'b', 'handling' => 'server', 'topic_key' => 'Cron Stopped', 'topic_label' => '크론 멈춤',
            'source_dep' => 'none', 'auto_level' => 'approve', 'summary' => '운영 서버 크론이 멈춰 학사 동기화가 되지 않음',
            'cause' => 'root crontab 줄이 주석 처리됨', 'resolution' => '주석을 풀고 실행 확인', 'files' => ['admin/cli/cron.php', ''],
            'queries' => ['SELECT 1 FROM {user} WHERE username = :학번'],
        ];
    }

    private function record(array $over = [], array $user = self::USER, string $now = self::NOW): int
    {
        return slackai_coach_record($this->pdo, slackai_coach_clean($this->input($over)), $user, $now);
    }

    /** slackai_coach_clean: 주제 키 정규화, 티켓 ID 추출, 빈 파일 제거, 패치가 있으면 fixed */
    public function test_clean_정리(): void
    {
        $row = slackai_coach_clean($this->input(['diff' => "--- a/x\n+++ b/x\n"]));

        $this->assertSame('Rec0AAAAAA1', $row['ticket_id']);
        $this->assertSame('cron-stopped', $row['topic_key']);
        $this->assertSame('B', $row['route']);
        $this->assertSame('["admin/cli/cron.php"]', $row['files']);
        $this->assertSame(1, $row['fixed']);
    }

    /** slackai_coach_clean: 정해진 값이 아니면 거절 */
    public function test_clean_거절(): void
    {
        $this->expectException(InvalidArgumentException::class);
        slackai_coach_clean($this->input(['handling' => 'magic']));
    }

    /** slackai_coach_clean: 주소에 레코드 ID 가 없으면 거절 */
    public function test_clean_티켓_없음(): void
    {
        $this->expectException(InvalidArgumentException::class);
        slackai_coach_clean($this->input(['ticket_url' => 'https://example.com/']));
    }

    /** slackai_coach_record: 같은 사람·같은 티켓은 덮어쓰고 틀림 표시가 풀림 */
    public function test_record_덮어쓰기(): void
    {
        $id = $this->record();
        slackai_coach_mark($this->pdo, $id, true, '원인이 다름', '박검수', self::NOW);
        $again = $this->record(['summary' => '다시 분석한 요약'], self::USER, '2026-12-12 09:00:00');

        $this->assertSame($id, $again);
        $run = slackai_coach_run($this->pdo, $id);
        $this->assertSame('다시 분석한 요약', $run['summary']);
        $this->assertSame(0, $run['wrong']);
        $this->assertSame(self::NOW, $run['created_at']);
        $this->assertSame('김개발', $run['user_name']);
    }

    /** slackai_coach_topics: 티켓 3건·방식 일치면 ready, 틀림 표시는 세지 않음 */
    public function test_topics_후보(): void
    {
        $this->record();
        $this->record(['ticket_url' => 'x?record_id=Rec0AAAAAA2', 'school_name' => '다라대']);
        $wrong = $this->record(['ticket_url' => 'x?record_id=Rec0AAAAAA3', 'school_name' => '마바대']);

        $this->assertSame('ready', slackai_coach_topics($this->pdo)[0]['tier']);

        slackai_coach_mark($this->pdo, $wrong, true, '', '박검수', self::NOW);
        $t = slackai_coach_topics($this->pdo)[0];
        $this->assertSame(['크론 멈춤', 2, 2, 'server', 'watch'], [$t['label'], $t['tickets'], $t['schools'], $t['handling'], $t['tier']]);
    }

    /** slackai_coach_topics: 대학별 소스에 기대는 주제는 건수가 많아도 후보가 아님 */
    public function test_topics_대학별_소스(): void
    {
        foreach ([1, 2, 3] as $i) {
            $this->record(['ticket_url' => "x?record_id=Rec0AAAAAA{$i}", 'handling' => 'code_school', 'source_dep' => 'school', 'topic_key' => 'custom-report']);
        }

        $this->assertSame('watch', slackai_coach_topics($this->pdo)[0]['tier']);
    }

    /** slackai_coach_topics: 같은 티켓을 두 사람이 분석하면 한 건 */
    public function test_topics_같은_티켓(): void
    {
        $this->record();
        $this->record([], ['id' => 8, 'name' => '이개발']);

        $this->assertSame(1, slackai_coach_topics($this->pdo)[0]['tickets']);
    }

    /** slackai_coach_recall: 비슷한 기록만, 틀림 표시와 같은 티켓은 제외, 같은 대학 표시 */
    public function test_recall(): void
    {
        $this->record();
        $this->record(['ticket_url' => 'x?record_id=Rec0AAAAAA2', 'title' => '[다라대] 과제 제출 버튼 문구 변경', 'handling' => 'text', 'topic_key' => 'text-change',
                       'topic_label' => '문구 변경', 'summary' => '과제 제출 버튼의 문구를 바꿔 달라는 요청']);
        $wrong = $this->record(['ticket_url' => 'x?record_id=Rec0AAAAAA3', 'title' => '크론이 돌지 않습니다 확인 부탁']);
        slackai_coach_mark($this->pdo, $wrong, true, '', '박검수', self::NOW);

        $found = slackai_coach_recall($this->pdo, '크론이 돌지 않습니다', '학사 동기화가 멈췄습니다', '가나대');
        $this->assertSame(['Rec0AAAAAA1'], array_column($found, 'ticket_id'));
        $this->assertTrue($found[0]['same_school']);
        $this->assertSame('크론 멈춤', $found[0]['topic_label']);
        $this->assertArrayNotHasKey('diff', $found[0]);

        $this->assertSame([], slackai_coach_recall($this->pdo, '크론이 돌지 않습니다', '', '', 'Rec0AAAAAA1'));
    }

    private const AI_DIFF = "--- a/local/ubion/lib.php\n+++ b/local/ubion/lib.php\n@@ -1,3 +1,3 @@\n context\n-    \$limit = 10;\n+    \$limit = 20;\n";

    /** slackai_coach_link: 커밋과 그 diff 는 따로 두고 AI 가 제안한 패치는 덮어쓰지 않음 */
    public function test_link(): void
    {
        $id = $this->record(['diff' => self::AI_DIFF]);

        $this->assertSame(1, slackai_coach_link($this->pdo, '(슬랙 Rec0AAAAAA1)', '0a1b2c3d', 'http://git/csms45.git', "+고친 줄\n", self::NOW, '김개발'));
        $run = slackai_coach_run($this->pdo, $id);
        $this->assertSame(['0a1b2c3d', 'http://git/csms45.git', 1, self::AI_DIFF, "+고친 줄\n", '김개발'],
            [$run['commit_id'], $run['commit_repo'], $run['fixed'], $run['diff'], $run['commit_diff'], $run['commit_by']]);

        // 같은 커밋을 diff 없이 다시 붙이면 전 diff 가 남고, 다른 커밋이면 지워진다
        slackai_coach_link($this->pdo, 'Rec0AAAAAA1', '0a1b2c3d', '', '', self::NOW);
        $this->assertSame("+고친 줄\n", slackai_coach_run($this->pdo, $id)['commit_diff']);
        slackai_coach_link($this->pdo, 'Rec0AAAAAA1', 'r1234', '', '', self::NOW);
        $this->assertNull(slackai_coach_run($this->pdo, $id)['commit_diff']);
        $this->assertSame(0, slackai_coach_link($this->pdo, 'Rec0ZZZZZZ9', 'r1', '', '', self::NOW));
    }

    /** slackai_coach_commit_set: 화면에서 커밋 직접 입력 — 숫자는 리비전으로, 비우면 지움, 형식이 아니면 거절 */
    public function test_commit_set(): void
    {
        $id = $this->record(['diff' => self::AI_DIFF]);

        slackai_coach_commit_set($this->pdo, $id, ' 4321 ', self::AI_DIFF, '박검수', self::NOW);
        $run = slackai_coach_run($this->pdo, $id);
        $this->assertSame(['r4321', self::AI_DIFF, '박검수', 1], [$run['commit_id'], $run['commit_diff'], $run['commit_by'], $run['fixed']]);

        $row = slackai_coach_for_ticket($this->pdo, 'Rec0AAAAAA1')[0];
        $this->assertSame('same', $row['compare']['verdict']);

        slackai_coach_commit_set($this->pdo, $id, '', '', '박검수', self::NOW);
        $run = slackai_coach_run($this->pdo, $id);
        $this->assertSame(['', null, self::AI_DIFF], [$run['commit_id'], $run['commit_diff'], $run['diff']]);
        $this->assertNull(slackai_coach_for_ticket($this->pdo, 'Rec0AAAAAA1')[0]['compare']);

        $this->expectException(InvalidArgumentException::class);
        slackai_coach_commit_set($this->pdo, $id, 'HEAD~1', '', '박검수', self::NOW);
    }

    /** slackai_coach_commit_set: 없는 기록이면 거절 */
    public function test_commit_set_없는_기록(): void
    {
        $this->expectException(InvalidArgumentException::class);
        slackai_coach_commit_set($this->pdo, 999, 'r1', '', '박검수', self::NOW);
    }

    /** slackai_ticket_commit_set: ai-coach 기록이 없는 티켓에도 커밋을 붙임 — 여러 개, 같은 커밋은 고침, 지우기 */
    public function test_ticket_commit(): void
    {
        $a = slackai_ticket_commit_set($this->pdo, 'x?record_id=Rec0BBBBBB1', '77', '', self::AI_DIFF, '설정 파일 수정', '김개발', self::NOW);
        $b = slackai_ticket_commit_set($this->pdo, 'Rec0BBBBBB1', '0A1B2C3D', 'http://git/x.git', '', '', '이개발', '2026-12-12 09:00:00');
        $this->assertSame($a, slackai_ticket_commit_set($this->pdo, 'Rec0BBBBBB1', 'r77', '', '', '', '박검수', '2026-12-12 08:00:00'));

        $list = slackai_ticket_commits($this->pdo, 'Rec0BBBBBB1', self::AI_DIFF);
        $this->assertSame(['0a1b2c3d', 'r77'], array_column($list, 'commit_id'));
        $this->assertSame([self::AI_DIFF, '설정 파일 수정', '박검수', 'same'], [$list[1]['diff'], $list[1]['note'], $list[1]['user_name'], $list[1]['compare']['verdict']]);
        $this->assertNull($list[0]['compare']);
        $this->assertSame([], slackai_ticket_commits($this->pdo, 'Rec0ZZZZZZ9'));

        slackai_ticket_commit_del($this->pdo, $b);
        $this->assertCount(1, slackai_ticket_commits($this->pdo, 'Rec0BBBBBB1'));

        $this->expectException(InvalidArgumentException::class);
        slackai_ticket_commit_set($this->pdo, 'Rec0BBBBBB1', 'main', '', '', '', '김개발', self::NOW);
    }

    /** slackai_coach_compare: 파일별 판정 — 같음·일부·AI 만·커밋에만, 저장소가 달라 경로 앞이 달라도 같은 파일 */
    public function test_compare(): void
    {
        $ai = self::AI_DIFF . "--- a/lang/ko/a.php\n+++ b/lang/ko/a.php\n@@\n-\$s['x'] = '가';\n+\$s['x'] = '나';\n"
            . "--- a/only_ai.php\n+++ b/only_ai.php\n@@\n+echo 1;\n";
        // svn diff 꼴, 경로 앞에 폴더가 하나 더 있고 들여쓰기가 다르다
        $commit = "Index: htdocs/local/ubion/lib.php\n--- htdocs/local/ubion/lib.php\t(revision 10)\n+++ htdocs/local/ubion/lib.php\t(revision 11)\n@@ -1,3 +1,3 @@\n-\t\$limit = 10;\n+\t\$limit = 20;\n"
            . "--- htdocs/lang/ko/a.php\t(revision 10)\n+++ htdocs/lang/ko/a.php\t(revision 11)\n@@\n-\$s['x'] = '가';\n+\$s['x'] = '다';\n"
            . "--- htdocs/extra.php\t(revision 10)\n+++ htdocs/extra.php\t(revision 11)\n@@\n+echo 2;\n";

        $c = slackai_coach_compare($ai, $commit);
        $this->assertSame('partial', $c['verdict']);
        $this->assertSame(['local/ubion/lib.php' => 'same', 'lang/ko/a.php' => 'partial', 'only_ai.php' => 'ai_only', 'htdocs/extra.php' => 'commit_only'],
            array_column($c['files'], 'verdict', 'file'));
        $this->assertSame(0.429, $c['similarity']);   // 같은 줄 3 / 전체 7

        $this->assertSame('same', slackai_coach_compare(self::AI_DIFF, self::AI_DIFF)['verdict']);
        $this->assertSame('different', slackai_coach_compare(self::AI_DIFF, "--- a/z.php\n+++ b/z.php\n@@\n+x\n")['verdict']);
        $this->assertNull(slackai_coach_compare(self::AI_DIFF, ''));
    }

    /** slackai_coach_link: 커밋 아이디 형식이 아니면 거절 */
    public function test_link_거절(): void
    {
        $this->expectException(InvalidArgumentException::class);
        slackai_coach_link($this->pdo, 'Rec0AAAAAA1', 'HEAD; rm -rf', '', '', self::NOW);
    }

    /** slackai_coach_merge: 기록을 옮기고 원래 주제는 삭제 */
    public function test_merge(): void
    {
        $this->record();
        $this->record(['ticket_url' => 'x?record_id=Rec0AAAAAA2', 'topic_key' => 'cron-not-running', 'topic_label' => '크론 안 돎']);

        $this->assertSame(1, slackai_coach_merge($this->pdo, 'cron-not-running', 'cron-stopped'));
        $topics = slackai_coach_topics($this->pdo);
        $this->assertSame([['cron-stopped', 2]], array_map(fn($t) => [$t['key'], $t['tickets']], $topics));
    }

    /** slackai_coach_decide: 판정·이름 변경·자동 다시 켜기 */
    public function test_decide(): void
    {
        $this->record();
        $this->pdo->exec("UPDATE slackai_coach_topics SET auto_off = 1, auto_off_reason = '재문의'");

        slackai_coach_decide($this->pdo, 'cron-stopped', 'adopted', '크론 되살리기로', '크론 중단', '박검수', self::NOW, true);

        $t = slackai_coach_topics($this->pdo)[0];
        $this->assertSame(['adopted', '크론 중단', '박검수', 0], [$t['decision'], $t['label'], $t['decided_by'], $t['auto_off']]);
    }

    /** slackai_coach_runs: 검색어·주제·틀림 필터 */
    public function test_runs_필터(): void
    {
        $this->record();
        $id = $this->record(['ticket_url' => 'x?record_id=Rec0AAAAAA2', 'title' => '100% 진도율 표시 오류', 'topic_key' => 'progress', 'handling' => 'data']);
        slackai_coach_mark($this->pdo, $id, true, '', '박검수', self::NOW);

        $this->assertSame(['Rec0AAAAAA2'], array_column(slackai_coach_runs($this->pdo, ['q' => '100%']), 'ticket_id'));
        $this->assertSame(['Rec0AAAAAA1'], array_column(slackai_coach_runs($this->pdo, ['topic' => 'cron-stopped']), 'ticket_id'));
        $this->assertSame(['Rec0AAAAAA2'], array_column(slackai_coach_runs($this->pdo, ['wrong' => 1]), 'ticket_id'));
        $this->assertCount(2, slackai_coach_runs($this->pdo));
    }
}
