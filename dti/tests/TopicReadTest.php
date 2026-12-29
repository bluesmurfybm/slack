<?php

namespace Dti\Tests;

use Dti\Tests\Support\TestCase;

final class TopicReadTest extends TestCase
{
    public function test_목록은_로그인이_필요하다(): void
    {
        $this->assertSame(401, $this->call('GET', ['topics'], null)['status']);
    }

    public function test_상세는_없으면_404(): void
    {
        $res = $this->get(['topics', '99999']);
        $this->assertSame(404, $res['status']);
        $this->assertSame('없는 아티클입니다', $res['data']['detail']);
    }

    public function test_응답은_화면_계약을_지킨다(): void
    {
        $tid = $this->makeTopic(['title' => '주제', 'field' => 'AX']);
        $row = $this->get(['topics', (string)$tid])['data'];

        $this->assertSame($tid, $row['id']);
        $this->assertSame('주제', $row['title']);
        $this->assertSame('미지정', $row['status']);
        $this->assertSame(['like' => 0, 'apply' => 0, 'easy' => 0, 'new' => 0], $row['emotions']);
        $this->assertSame([], $row['my_emotions']);
        // 자료 없음은 빈 문자열이 아니라 null 이다 — 화면이 이 구분에 기댄다
        $this->assertNull($row['material_kind']);
        $this->assertNull($row['material_name']);
        $this->assertNull($row['scan_url']);
        $this->assertNull($row['year']);
        $this->assertSame(1, $row['active']);
        $this->assertSame(0, $row['archived']);
        // 발표가 없으면 발표 관련 문자열은 빈 문자열이다
        $this->assertSame('', $row['presenter']);
        $this->assertSame('', $row['presenter_email']);
        $this->assertSame('', $row['planned_date']);
        $this->assertSame('', $row['done_date']);
    }

    public function test_상태는_저장하지_않고_파생한다(): void
    {
        $open = $this->makeTopic(['title' => '미지정']);

        $planned = $this->makeTopic(['title' => '예정']);
        $this->makePresentation($planned, ['presenter_email' => 'siyu@bluesoft.co.kr', 'presenter' => '유승인']);

        $done = $this->makeTopic(['title' => '완료']);
        $this->makePresentation($done, ['presenter_email' => 'siyu@bluesoft.co.kr', 'done_date' => '2026-03-01']);

        $this->assertSame('미지정', $this->get(['topics', (string)$open])['data']['status']);
        $this->assertSame('발표예정', $this->get(['topics', (string)$planned])['data']['status']);
        $this->assertSame('발표완료', $this->get(['topics', (string)$done])['data']['status']);
    }

    public function test_발표_행의_값이_아티클_값을_덮는다(): void
    {
        // 발표 분리 뒤에도 topics 에 옛 컬럼이 남아 있다. 화면은 발표 행의 값을 봐야 한다
        $tid = $this->makeTopic(['title' => '주제', 'presenter' => '옛발표자', 'planned_date' => '2020-01-01']);
        $this->makePresentation($tid, ['presenter' => '유승인', 'presenter_email' => 'siyu@bluesoft.co.kr',
                                       'planned_date' => '2026-09-01']);

        $row = $this->get(['topics', (string)$tid])['data'];
        $this->assertSame('유승인', $row['presenter']);
        $this->assertSame('2026-09-01', $row['planned_date']);
    }

    public function test_비관리자_목록에서는_숨김과_보관이_빠진다(): void
    {
        $this->makeTopic(['title' => '보임']);
        $this->makeTopic(['title' => '숨김', 'active' => 0]);
        $this->makeTopic(['title' => '보관', 'archived' => 1]);

        $mine = array_column($this->get(['topics'], $this->user())['data'], 'title');
        $this->assertSame(['보임'], $mine);
        $this->assertCount(3, $this->get(['topics'], $this->admin())['data']);
    }

    public function test_본인이_발표한_보관_아티클은_본인에게_보인다(): void
    {
        $me = $this->user();
        $own = $this->makeTopic(['title' => '내 보관', 'archived' => 1]);
        $this->makePresentation($own, ['presenter' => $me['name'], 'presenter_email' => $me['email']]);
        $other = $this->makeTopic(['title' => '남의 보관', 'archived' => 1]);
        $this->makePresentation($other, ['presenter' => '김지안', 'presenter_email' => 'jian@bluesoft.co.kr']);
        $hidden = $this->makeTopic(['title' => '내 숨김', 'active' => 0]);
        $this->makePresentation($hidden, ['presenter' => $me['name'], 'presenter_email' => $me['email']]);

        $mine = array_column($this->get(['topics'], $me)['data'], 'title');
        $this->assertSame(['내 보관'], $mine);
    }

    public function test_목록은_날짜_없는_것부터_그다음_최신순(): void
    {
        $a = $this->makeTopic(['title' => '날짜없음1']);
        $b = $this->makeTopic(['title' => '날짜없음2']);
        $c = $this->makeTopic(['title' => '옛날']);
        $this->makePresentation($c, ['planned_date' => '2026-01-01']);
        $d = $this->makeTopic(['title' => '최근']);
        $this->makePresentation($d, ['done_date' => '2026-06-01']);

        $titles = array_column($this->get(['topics'])['data'], 'title');
        $this->assertSame(['날짜없음2', '날짜없음1', '최근', '옛날'], $titles);
    }

    public function test_발표일이_예정일보다_우선한다(): void
    {
        $tid = $this->makeTopic(['title' => '주제']);
        $this->makePresentation($tid, ['planned_date' => '2026-01-01', 'done_date' => '2026-05-05']);

        $row = $this->get(['topics'])['data'][0];
        $this->assertSame('2026-05-05', $row['done_date']);
        $this->assertSame('발표완료', $row['status']);
    }

    public function test_남이_발표한_보관_아티클은_구성원의_기본_목록에는_없고_scope_stats에는_있다()
    {
        // given
        $tid = $this->makeTopic(['title' => '보관 완료', 'archived' => 1]);
        $this->makePresentation($tid, ['presenter_email' => 'hjlee@bluesoft.co.kr', 'done_date' => '2026-03-01']);

        // when
        $stats = $this->get(['topics'], $this->user(), ['scope' => 'stats']);
        $list = $this->get(['topics'], $this->user());

        // then
        $this->assertSame(200, $stats['status']);
        $this->assertSame([$tid], array_column($stats['data'], 'id'));
        $this->assertSame([], $list['data']);
    }

    public function test_scope_stats는_구성원에게_숨김과_남의_보관_아티클의_title_magazine_volume을_가린다()
    {
        // given
        $values = ['magazine' => 'DBR', 'volume' => '410'];
        $open = $this->makeTopic(['title' => '공개'] + $values);
        $hidden = $this->makeTopic(['title' => '내 숨김', 'active' => 0] + $values);
        $this->makePresentation($hidden, ['presenter_email' => 'siyu@bluesoft.co.kr']);
        $others = $this->makeTopic(['title' => '남의 보관', 'archived' => 1] + $values);
        $this->makePresentation($others, ['presenter_email' => 'hjlee@bluesoft.co.kr']);
        $empty = $this->makeTopic(['title' => '발표 없는 보관', 'archived' => 1] + $values);
        $own = $this->makeTopic(['title' => '내 보관', 'archived' => 1] + $values);
        $this->makePresentation($own, ['presenter_email' => 'SIYU@bluesoft.co.kr']);

        // when
        $mine = array_column($this->get(['topics'], $this->user(), ['scope' => 'stats'])['data'], null, 'id');
        $all = array_column($this->get(['topics'], $this->admin(), ['scope' => 'stats'])['data'], null, 'id');

        // then
        foreach ([$hidden, $others, $empty] as $tid) {
            $this->assertSame('비공개 아티클', $mine[$tid]['title']);
            $this->assertSame('', $mine[$tid]['magazine']);
            $this->assertSame('', $mine[$tid]['volume']);
        }
        $this->assertSame('공개', $mine[$open]['title']);
        $this->assertSame('내 보관', $mine[$own]['title']);
        $this->assertSame('DBR', $mine[$own]['magazine']);
        $this->assertSame('410', $mine[$own]['volume']);
        $this->assertSame('내 숨김', $all[$hidden]['title']);
        $this->assertSame('남의 보관', $all[$others]['title']);
        $this->assertSame('410', $all[$others]['volume']);
    }

    public function test_scope_stats는_정해진_필드와_자료_종류만_싣는다()
    {
        // given
        $tid = $this->makeTopic(['title' => '자료 있음']);
        $this->post(['topics', (string)$tid, 'material', 'link'], $this->admin(), ['url' => 'https://x', 'name' => '슬라이드']);
        $this->post(['topics', (string)$tid, 'scan', 'link'], $this->admin(), ['url' => 'https://y']);

        // when
        $row = $this->get(['topics'], $this->user(), ['scope' => 'stats'])['data'][0];

        // then
        $keys = array_keys($row);
        sort($keys);
        $this->assertSame(['active', 'archived', 'done_date', 'emotions', 'field', 'id', 'magazine', 'materials',
            'planned_date', 'presenter', 'presenter_email', 'round_id', 'status', 'team', 'title', 'volume'], $keys);
        $this->assertSame([['kind' => 'link']], $row['materials']);
    }

    public function test_scope가_stats가_아니면_422를_준다()
    {
        // when, then
        $this->assertSame(422, $this->get(['topics'], $this->user(), ['scope' => 'all'])['status']);
        $this->assertSame(422, $this->get(['topics'], $this->user(), ['scope' => ''])['status']);
    }
}
