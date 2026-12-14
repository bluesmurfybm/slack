<?php

namespace SlackAi\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../lib/files.php';
require_once __DIR__ . '/../lib/comments.php';

/** 슬랙 첨부 파일을 화면에 보낼 모양으로 고르는 규칙 */
final class files_test extends TestCase
{
    private const HOST = 'https://files.slack.com/';

    public function test_댓글에_붙은_그림(): void
    {
        $f = slackai_file_view(['name' => '스크린샷 2026-12-11 14.33.24.png', 'mimetype' => 'image/png', 'size' => 48211,
            'url_private' => self::HOST . 'files-pri/T1-F1/shot.png', 'url_private_download' => self::HOST . 'files-pri/T1-F1/download/shot.png',
            'thumb_360' => self::HOST . 'files-tmb/T1-F1-abc/shot_360.png', 'thumb_160' => self::HOST . 'files-tmb/T1-F1-abc/shot_160.png',
            'permalink' => 'https://example.slack.com/files/U1/F1/shot.png']);

        $this->assertSame([
            'name' => '스크린샷 2026-12-11 14.33.24.png', 'kind' => 'image', 'size' => 48211,
            'thumb' => self::HOST . 'files-tmb/T1-F1-abc/shot_360.png',
            'view' => self::HOST . 'files-pri/T1-F1/shot.png', 'play' => '',
            'url' => self::HOST . 'files-pri/T1-F1/download/shot.png',
            'link' => 'https://example.slack.com/files/U1/F1/shot.png',
        ], $f);
    }

    /** requests.attachments 는 slackResolveFiles 가 저장한 이름(mime · url · download · thumb)을 쓴다 */
    public function test_티켓_본문의_첨부(): void
    {
        $json = json_encode([
            ['name' => '오류.jpg', 'mime' => 'image/jpeg', 'size' => 1200, 'is_image' => true, 'url' => self::HOST . 'a.jpg', 'download' => self::HOST . 'dl/a.jpg', 'thumb' => self::HOST . 'a_360.jpg'],
            ['name' => 'FDEAD', 'mime' => '', 'url' => '', 'gone' => true],
            '깨진 값',
            ['name' => '명단.xlsx', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'size' => 90000, 'url' => self::HOST . 'b.xlsx',
             'download' => self::HOST . 'dl/b.xlsx', 'thumb' => self::HOST . 'b.xlsx', 'thumb_pdf' => self::HOST . 'b_thumb.png'],
        ]);

        $files = slackai_request_files($json);

        $this->assertSame(['오류.jpg', '명단.xlsx'], array_column($files, 'name'));           // 지워진 파일과 깨진 값은 뺀다
        $this->assertSame(['image', 'file'], array_column($files, 'kind'));
        $this->assertSame([self::HOST . 'a_360.jpg', self::HOST . 'b_thumb.png'], array_column($files, 'thumb'));
        $this->assertSame([self::HOST . 'a.jpg', ''], array_column($files, 'view'));           // 그림만 크게 본다. 엑셀은 내려받기만
        $this->assertSame([self::HOST . 'dl/a.jpg', self::HOST . 'dl/b.xlsx'], array_column($files, 'url'));
        $this->assertSame([], slackai_request_files(''));
        $this->assertSame([], slackai_request_files('{'));
        $this->assertCount(2, slackai_request_files(json_encode(array_fill(0, 5, ['name' => 'a.png'])), 2));
    }

    public function test_동영상과_pdf(): void
    {
        $v = slackai_file_view(['name' => '재현.mov', 'mimetype' => 'video/quicktime', 'url_private' => self::HOST . 'v.mov',
                                'mp4' => self::HOST . 'v.mp4', 'thumb_video' => self::HOST . 'v_poster.jpg']);
        $this->assertSame(['video', self::HOST . 'v_poster.jpg', '', self::HOST . 'v.mp4'], [$v['kind'], $v['thumb'], $v['view'], $v['play']]);

        $noMp4 = slackai_file_view(['name' => 'clip.mp4', 'mimetype' => 'application/octet-stream', 'url_private' => self::HOST . 'c.mp4']);
        $this->assertSame(['video', self::HOST . 'c.mp4'], [$noMp4['kind'], $noMp4['play']]);   // 변환본이 없으면 원본을 재생한다

        $p = slackai_file_view(['name' => '공문.PDF', 'mimetype' => 'application/pdf', 'url_private' => self::HOST . 'p.pdf', 'thumb_pdf' => self::HOST . 'p_thumb.png']);
        $this->assertSame(['pdf', self::HOST . 'p_thumb.png', self::HOST . 'p.pdf', ''], [$p['kind'], $p['thumb'], $p['view'], $p['play']]);
    }

    /** svg 는 새 탭으로 열면 스크립트가 돌 수 있어 그림으로 다루지 않는다. heic 처럼 브라우저가 못 그리는 그림도 같다 */
    public function test_바로_그릴_수_없는_그림은_내려받기만(): void
    {
        $svg = slackai_file_view(['name' => 'logo.svg', 'mimetype' => 'image/svg+xml', 'url_private' => self::HOST . 'logo.svg', 'thumb_360' => self::HOST . 'logo_360.png']);
        $this->assertSame(['file', self::HOST . 'logo_360.png', '', self::HOST . 'logo.svg'], [$svg['kind'], $svg['thumb'], $svg['view'], $svg['url']]);

        // 저장된 첨부의 thumb 가 원본 주소 그대로면(작은 그림이 없으면) 미리 보기 없이 이름만
        $heic = slackai_file_view(['name' => 'IMG_0001.heic', 'mime' => 'image/heic', 'url' => self::HOST . 'i.heic', 'thumb' => self::HOST . 'i.heic']);
        $this->assertSame(['file', '', ''], [$heic['kind'], $heic['thumb'], $heic['view']]);
    }

    /** 슬랙 파일 서버가 아닌 주소는 화면으로 보내지 않는다(slack/file.php 가 받지 않는 주소이고, 임의 주소를 src 에 싣지 않는다) */
    public function test_슬랙_파일_서버_주소만_싣는다(): void
    {
        $f = slackai_file_view(['name' => '기획서', 'mimetype' => 'application/vnd.google-apps.document', 'url_private' => 'https://docs.google.com/document/d/abc',
                                'thumb_360' => 'https://evil.example/x.png', 'permalink' => 'https://example.slack.com/files/U1/F2/doc']);
        $this->assertSame(['file', '', '', '', '', 'https://example.slack.com/files/U1/F2/doc'], [$f['kind'], $f['thumb'], $f['view'], $f['play'], $f['url'], $f['link']]);

        $bad = slackai_file_view(['name' => 'x.png', 'mimetype' => 'image/png', 'url_private' => 'javascript:alert(1)', 'permalink' => 'https://slack.com.evil.example/files/x']);
        $this->assertSame(['', '', '', ''], [$bad['thumb'], $bad['view'], $bad['url'], $bad['link']]);

        $empty = slackai_file_view([]);
        $this->assertSame(['file', 'file', 0], [$empty['name'], $empty['kind'], $empty['size']]);
    }

    /** AI 입력에는 파일 이름만 간다 */
    public function test_댓글_평문에는_파일_이름만(): void
    {
        $c = ['at' => '2026-12-11 14:33', 'who' => '홍길동', 'text' => '확인했습니다. 감사합니다!',
              'files' => [slackai_file_view(['name' => '스크린샷.png', 'mimetype' => 'image/png', 'url_private' => self::HOST . 's.png'])]];

        $line = slackai_comment_line($c);

        $this->assertSame('[2026-12-11 14:33] 홍길동: 확인했습니다. 감사합니다! [파일: 스크린샷.png]', $line);
        $this->assertStringNotContainsString('files.slack.com', $line);
        $this->assertSame('[2026-12-11 14:33] 홍길동: [파일: a.pdf] [파일: b.pdf]',
            slackai_comment_line(['at' => '2026-12-11 14:33', 'who' => '홍길동', 'text' => '', 'files' => [['name' => 'a.pdf'], ['name' => 'b.pdf']]]));
        $this->assertSame('[2026-12-11 14:33] 홍길동: 글만', slackai_comment_line(['at' => '2026-12-11 14:33', 'who' => '홍길동', 'text' => '글만']));
    }
}
