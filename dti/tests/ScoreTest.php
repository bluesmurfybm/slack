<?php

namespace Dti\Tests;

use Dti\Tests\Support\TestCase;

final class ScoreTest extends TestCase
{
    private function topic(array $over = []): int
    {
        return $this->post(['topics'], $this->admin(), ['title' => '점수 검증', 'field' => 'AX', ...$over])['data']['id'];
    }

    private function done(?array $who = null, string $doneDate = '2026-09-01', array $over = []): int
    {
        $who ??= $this->user();
        $tid = $this->topic($over);
        $this->post(['topics', (string)$tid, 'claim'], $who);
        $this->post(['topics', (string)$tid, 'complete'], $this->admin(), ['done_date' => $doneDate]);
        return $tid;
    }

    private function scores(array $query = []): array
    {
        return $this->get(['score'], $this->admin(), $query)['data'];
    }

    private function of(array $rows, string $email): array
    {
        foreach ($rows as $row) {
            if ($row['email'] === $email) return $row;
        }
        $this->fail("{$email} 이 점수표에 없다");
    }

    public function test_로그인하지_않으면_점수는_401이고_구성원에게는_200을_준다(): void
    {
        $this->assertSame(401, $this->call('GET', ['score'], null)['status']);
        $this->assertSame(401, $this->call('GET', ['score', 'member'], null)['status']);
        $this->assertSame(200, $this->get(['score'], $this->user())['status']);
    }

    public function test_발표완료는_10점(): void
    {
        $this->done();
        $me = $this->of($this->scores(), 'siyu@bluesoft.co.kr');
        $this->assertSame(10, $me['total']);
        $this->assertSame(10, $me['breakdown']['done']);
    }

    public function test_필수_아티클은_5점_보너스(): void
    {
        $this->done(over: ['requirement' => 'required']);
        $me = $this->of($this->scores(), 'siyu@bluesoft.co.kr');
        $this->assertSame(5, $me['breakdown']['required']);
        $this->assertSame(15, $me['total']);
    }

    public function test_자료를_올리면_3점(): void
    {
        $tid = $this->done();
        $this->post(['topics', (string)$tid, 'material', 'link'], $this->admin(),
            ['url' => 'https://x', 'name' => '슬라이드']);

        $me = $this->of($this->scores(), 'siyu@bluesoft.co.kr');
        $this->assertSame(3, $me['breakdown']['material']);
        $this->assertSame(13, $me['total']);
    }

    public function test_같은_자료를_여러_번_여러_형식으로_올려도_한_번만_센다(): void
    {
        $tid = $this->done();
        $this->post(['topics', (string)$tid, 'material', 'file'], $this->user(), [], $this->upload('발표.pdf', '%PDF-1.4 a'));
        $this->post(['topics', (string)$tid, 'material', 'file'], $this->user(), [], $this->upload('발표.pdf', '%PDF-1.4 a'));
        $this->post(['topics', (string)$tid, 'material', 'link'], $this->user(), ['url' => 'https://x', 'name' => '발표 슬라이드']);

        $this->assertSame(3, $this->of($this->scores(), 'siyu@bluesoft.co.kr')['breakdown']['material']);
    }

    public function test_발표가_끝나기_전에는_자료_점수가_없다(): void
    {
        $tid = $this->topic();
        $this->post(['topics', (string)$tid, 'claim'], $this->user());
        $this->post(['topics', (string)$tid, 'material', 'link'], $this->user(), ['url' => 'https://x', 'name' => '슬라이드']);
        $this->assertSame(0, $this->of($this->scores(), 'siyu@bluesoft.co.kr')['total']);

        $this->post(['topics', (string)$tid, 'complete'], $this->admin(), ['done_date' => '2026-09-01']);
        $me = $this->member('siyu@bluesoft.co.kr')['data'];
        $this->assertSame(3, $me['breakdown']['material']);
        $this->assertSame('2026-09-01', $me['events'][1]['date']);
    }

    public function test_스캔_원본은_자료_점수가_아니다(): void
    {
        $tid = $this->done();
        $this->post(['topics', (string)$tid, 'scan', 'link'], $this->user(), ['url' => 'https://example.com/scan.pdf']);

        $this->assertSame(0, $this->of($this->scores(), 'siyu@bluesoft.co.kr')['breakdown']['material']);
    }

    public function test_반응은_하루_3점까지(): void
    {
        $tid = $this->topic();
        $this->post(['topics', (string)$tid, 'complete'], $this->admin());
        foreach (['like', 'apply', 'easy', 'new'] as $kind) {
            $this->post(['topics', (string)$tid, 'emotions', $kind], $this->user());
        }

        $me = $this->of($this->scores(), 'siyu@bluesoft.co.kr');
        $this->assertSame(3, $me['breakdown']['reaction']);
        $this->assertSame(3, $me['total']);
    }

    public function test_기간으로_거른다(): void
    {
        $this->done(doneDate: '2025-12-31');
        $this->done(doneDate: '2026-01-01');

        $this->assertSame(20, $this->of($this->scores(), 'siyu@bluesoft.co.kr')['total']);
        $this->assertSame(10, $this->of($this->scores(['start' => '2026-01-01']), 'siyu@bluesoft.co.kr')['total']);
        $this->assertSame(10, $this->of($this->scores(['end' => '2025-12-31']), 'siyu@bluesoft.co.kr')['total']);
        $this->assertSame(0, $this->of($this->scores(['start' => '2026-02-01', 'end' => '2026-02-28']), 'siyu@bluesoft.co.kr')['total']);
    }

    public function test_형식이_틀린_기간은_422(): void
    {
        $this->assertSame(422, $this->get(['score'], $this->admin(), ['start' => '2026'])['status']);
        $this->assertSame(422, $this->get(['score'], $this->admin(), ['end' => '2026-1-1'])['status']);
    }

    public function test_발표자_없는_완료는_아무에게도_점수를_주지_않는다(): void
    {
        $tid = $this->topic();
        $this->post(['topics', (string)$tid, 'complete'], $this->admin());

        foreach ($this->scores() as $row) {
            $this->assertSame(0, $row['total'], $row['email']);
        }
    }

    public function test_명단에_없는_발표자도_점수표에_나온다(): void
    {
        $ghost = ['email' => 'ghost@bluesoft.co.kr', 'name' => '유령'];
        $this->done($ghost);

        $rows = $this->scores();
        $this->assertCount(count(self::PORTAL_USERS) + 1, $rows);
        $this->assertSame(10, $this->of($rows, 'ghost@bluesoft.co.kr')['total']);
    }

    public function test_명단_전체가_총점_순으로_나온다(): void
    {
        $this->done($this->other());

        $rows = $this->scores();
        $this->assertSame(count(self::PORTAL_USERS), count($rows));
        $this->assertSame('hjlee@bluesoft.co.kr', $rows[0]['email']);

        $totals = array_column($rows, 'total');
        $sorted = $totals;
        rsort($sorted);
        $this->assertSame($sorted, $totals);
    }

    public function test_이름은_포털_계정에서_가져온다(): void
    {
        $this->done();
        $this->assertSame('유승인', $this->of($this->scores(), 'siyu@bluesoft.co.kr')['name']);
    }

    /* ---------- 한 사람의 점수 근거 ---------- */

    private function member(string $email, array $query = []): array
    {
        return $this->get(['score', 'member'], $this->admin(), ['email' => $email, ...$query]);
    }

    public function test_근거마다_어느_발표에서_왔는지_싣는다(): void
    {
        $tid = $this->done(over: ['title' => '근거 아티클', 'requirement' => 'required']);
        $this->post(['topics', (string)$tid, 'material', 'link'], $this->user(), ['url' => 'https://x', 'name' => '슬라이드']);
        $this->post(['topics', (string)$tid, 'material', 'link'], $this->user(), ['url' => 'https://y', 'name' => '슬라이드 PDF']);

        $res = $this->member('siyu@bluesoft.co.kr');
        $this->assertSame(200, $res['status']);
        $me = $res['data'];
        $this->assertSame(18, $me['total']);
        $this->assertSame(['done', 'required', 'material'], array_column($me['events'], 'kind'));
        foreach ($me['events'] as $event) {
            $this->assertSame($tid, $event['topic_id']);
            $this->assertSame('근거 아티클', $event['title']);
            $this->assertSame('2026-09-01', $event['date']);
        }
        $this->assertSame(['슬라이드', '슬라이드 PDF'], $me['events'][2]['files']);
    }

    public function test_한_사람_합계는_점수표와_같다(): void
    {
        $this->done(doneDate: '2025-12-31');
        $tid = $this->done(doneDate: '2026-03-02');
        $this->post(['topics', (string)$tid, 'emotions', 'like'], $this->user());

        foreach ([[], ['start' => '2026-01-01', 'end' => '2026-12-31']] as $query) {
            $row = $this->of($this->scores($query), 'siyu@bluesoft.co.kr');
            $me = $this->member('siyu@bluesoft.co.kr', $query)['data'];
            $this->assertSame($row['total'], $me['total']);
            $this->assertSame($row['breakdown'], $me['breakdown']);
        }
    }

    public function test_반응_근거에는_그날_남긴_수를_싣는다(): void
    {
        $tid = $this->topic();
        $this->post(['topics', (string)$tid, 'complete'], $this->admin());
        foreach (['like', 'apply', 'easy', 'new'] as $kind) {
            $this->post(['topics', (string)$tid, 'emotions', $kind], $this->user());
        }

        $event = $this->member('siyu@bluesoft.co.kr')['data']['events'][0];
        $this->assertSame('reaction', $event['kind']);
        $this->assertSame(4, $event['count']);
        $this->assertSame(3, $event['points']);
    }

    public function test_구성원이_남의_근거를_요청하면_200이고_email이_없으면_422를_준다(): void
    {
        $this->assertSame(200, $this->get(['score', 'member'], $this->user(), ['email' => 'hjlee@bluesoft.co.kr'])['status']);
        $this->assertSame(422, $this->get(['score', 'member'], $this->admin())['status']);
    }

    public function test_round_id를_주면_해당_회차의_발표_점수만_더하고_반응_점수는_뺀다()
    {
        // given
        $first = $this->post(['rounds'], $this->admin(), ['no' => 1])['data']['id'];
        $second = $this->post(['rounds'], $this->admin(), ['no' => 2])['data']['id'];
        $in = $this->makeTopic(['round_id' => $first, 'requirement' => 'required']);
        $this->makePresentation($in, ['presenter_email' => 'siyu@bluesoft.co.kr', 'done_date' => '2026-09-01']);
        $this->post(['topics', (string)$in, 'material', 'link'], $this->admin(), ['url' => 'https://x']);
        $this->post(['topics', (string)$in, 'emotions', 'like'], $this->user());
        $other = $this->makeTopic(['round_id' => $second]);
        $this->makePresentation($other, ['presenter_email' => 'siyu@bluesoft.co.kr', 'done_date' => '2026-09-01']);
        $none = $this->makeTopic();
        $this->makePresentation($none, ['presenter_email' => 'siyu@bluesoft.co.kr', 'done_date' => '2026-09-01']);

        // when
        $rows = $this->get(['score'], $this->user(), ['round_id' => (string)$first])['data'];

        // then
        $me = array_column($rows, null, 'email')['siyu@bluesoft.co.kr'];
        $this->assertSame(['done' => 10, 'required' => 5, 'material' => 3, 'reaction' => 0], $me['breakdown']);
        $this->assertSame(18, $me['total']);
    }

    public function test_round_id가_1_이상의_정수가_아니면_422를_준다()
    {
        // when, then
        foreach (['0', '-1', '1.5', 'abc', '', ['1']] as $value) {
            $this->assertSame(422, $this->get(['score'], $this->user(), ['round_id' => $value])['status'], var_export($value, true));
        }
    }

    public function test_presenter_email의_대소문자만_다르면_한_행으로_합산한다()
    {
        // given
        $first = $this->makeTopic();
        $this->makePresentation($first, ['presenter_email' => 'SIYU@bluesoft.co.kr', 'done_date' => '2026-09-01']);
        $second = $this->makeTopic();
        $this->makePresentation($second, ['presenter_email' => 'ghost@bluesoft.co.kr', 'done_date' => '2026-09-01']);
        $third = $this->makeTopic();
        $this->makePresentation($third, ['presenter_email' => 'Ghost@bluesoft.co.kr', 'done_date' => '2026-09-01']);

        // when
        $rows = $this->get(['score'], $this->user())['data'];

        // then
        $this->assertCount(count(self::PORTAL_USERS) + 1, $rows);
        $totals = [];
        foreach ($rows as $row) {
            $totals[strtolower($row['email'])] = $row['total'];
        }
        $this->assertSame(10, $totals['siyu@bluesoft.co.kr']);
        $this->assertSame(20, $totals['ghost@bluesoft.co.kr']);
    }

    public function test_구성원의_근거에서는_숨김_아티클의_title과_files를_가린다()
    {
        // given
        $hidden = $this->makeTopic(['title' => '숨김', 'active' => 0]);
        $this->makePresentation($hidden, ['presenter_email' => 'hjlee@bluesoft.co.kr', 'done_date' => '2026-09-01']);
        $this->post(['topics', (string)$hidden, 'material', 'link'], $this->admin(), ['url' => 'https://x', 'name' => '비밀 1']);
        $this->post(['topics', (string)$hidden, 'material', 'link'], $this->admin(), ['url' => 'https://y', 'name' => '비밀 2']);

        // when
        $mine = $this->get(['score', 'member'], $this->user(), ['email' => 'hjlee@bluesoft.co.kr'])['data']['events'];
        $all = $this->get(['score', 'member'], $this->admin(), ['email' => 'hjlee@bluesoft.co.kr'])['data']['events'];

        // then
        $this->assertSame(['비공개 아티클', '비공개 아티클'], array_column($mine, 'title'));
        $this->assertSame(['파일', '파일'], $mine[1]['files']);
        $this->assertSame(['date', 'kind', 'points', 'topic_id', 'title', 'files'], array_keys($mine[1]));
        $this->assertSame(['숨김', '숨김'], array_column($all, 'title'));
        $this->assertSame(['비밀 1', '비밀 2'], $all[1]['files']);
    }

    public function test_본인이_발표한_보관_아티클의_근거는_title을_가리지_않는다()
    {
        // given
        $tid = $this->makeTopic(['title' => '내 보관', 'archived' => 1]);
        $this->makePresentation($tid, ['presenter_email' => 'siyu@bluesoft.co.kr', 'done_date' => '2026-09-01']);

        // when
        $events = $this->get(['score', 'member'], $this->user(), ['email' => 'siyu@bluesoft.co.kr'])['data']['events'];

        // then
        $this->assertSame(['내 보관'], array_column($events, 'title'));
    }

    /** 이한재(hjlee)를 유승인(siyu)에 합친다 */
    private function link(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS bpulse_alias (alias_id INT UNSIGNED NOT NULL PRIMARY KEY, user_id INT UNSIGNED NOT NULL)');
        $this->pdo->exec('DELETE FROM bpulse_alias');
        $this->pdo->exec("INSERT INTO bpulse_alias SELECT a.id, u.id FROM portal_users a, portal_users u
                          WHERE a.email = 'hjlee@bluesoft.co.kr' AND u.email = 'siyu@bluesoft.co.kr'");
    }

    public function test_합친_계정의_점수는_대표_계정_한_줄로_센다()
    {
        // given
        $this->done($this->user());
        $this->done($this->other(), '2026-09-02', ['requirement' => 'required']);
        $before = $this->scores();
        $this->link();

        try {
            // when
            $rows = $this->scores();
            $byAlias = $this->scoresOf('hjlee@bluesoft.co.kr');
            $members = array_column($this->get(['members'])['data'], null, 'email');

            // then
            $this->assertCount(count($before) - 1, $rows);
            $this->assertSame(25, $this->of($rows, 'siyu@bluesoft.co.kr')['total']);
            $this->assertNotContains('hjlee@bluesoft.co.kr', array_column($rows, 'email'));
            $this->assertSame(array_sum(array_column($before, 'total')), array_sum(array_column($rows, 'total')));
            $this->assertSame($this->scoresOf('siyu@bluesoft.co.kr'), $byAlias);
            $this->assertSame(25, $byAlias['total']);
            $this->assertSame(['siyu@bluesoft.co.kr', 'hjlee@bluesoft.co.kr'], $byAlias['emails']);
            $this->assertSame('siyu@bluesoft.co.kr', $members['hjlee@bluesoft.co.kr']['main_email']);
            $this->assertArrayNotHasKey('main_email', $members['siyu@bluesoft.co.kr']);
        } finally {
            $this->pdo->exec('DROP TABLE bpulse_alias');
        }
        $this->assertSame($before, $this->scores());
    }

    public function test_합친_계정의_반응은_더한_뒤에_하루_상한을_적용한다()
    {
        // given
        $pid = $this->makePresentation($this->makeTopic());
        $add = $this->pdo->prepare("INSERT INTO dti_emotions (presentation_id, email, kind, created_at) VALUES (?, ?, ?, '2026-09-01 10:00:00')");
        foreach (['siyu@bluesoft.co.kr', 'hjlee@bluesoft.co.kr'] as $email) {
            foreach (['like', 'apply'] as $kind) $add->execute([$pid, $email, $kind]);
        }
        $this->link();

        try {
            // when
            $me = $this->scoresOf('siyu@bluesoft.co.kr');

            // then
            $this->assertSame(3, $me['total']);
            $this->assertSame([4], array_column($me['events'], 'count'));
        } finally {
            $this->pdo->exec('DROP TABLE bpulse_alias');
        }
    }

    private function scoresOf(string $email): array
    {
        return $this->get(['score', 'member'], $this->admin(), ['email' => $email])['data'];
    }

    public function test_구성원과_관리자의_통계_행_수와_점수가_같다()
    {
        // given
        $hidden = $this->makeTopic(['active' => 0]);
        $this->makePresentation($hidden, ['presenter_email' => 'hjlee@bluesoft.co.kr', 'done_date' => '2026-09-01']);
        $archived = $this->makeTopic(['archived' => 1]);
        $this->makePresentation($archived, ['presenter_email' => 'jian@bluesoft.co.kr', 'done_date' => '2026-09-01']);

        // when
        $userRows = $this->get(['topics'], $this->user(), ['scope' => 'stats'])['data'];
        $adminRows = $this->get(['topics'], $this->admin(), ['scope' => 'stats'])['data'];
        $userScores = $this->get(['score'], $this->user())['data'];
        $adminScores = $this->get(['score'], $this->admin())['data'];

        // then
        $this->assertCount(2, $userRows);
        $this->assertCount(2, $adminRows);
        $this->assertSame($adminScores, $userScores);
    }
}
