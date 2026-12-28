<?php
/**
 * 슬랙 첨부 파일(티켓 본문의 첨부, 댓글에 붙은 파일)을 화면에 보낼 모양으로 고른다. 슬랙에서는 읽기만 한다.
 * 파일 내용은 화면이 slack/file.php 로 받는다 — 로그인한 사람의 슬랙 토큰으로 대신 받아 주는 곳이고 files.slack.com 주소만 받는다.
 * AI 입력(워커)에는 파일 이름만 가고 주소는 가지 않는다(slackai_triage_input · slackai_comment_line).
 */
const SLACKAI_FILE_HOST = 'https://files.slack.com/';
/** 브라우저가 <img> 로 바로 그릴 수 있는 그림. svg 는 새 탭으로 열면 스크립트가 돌 수 있어 넣지 않는다(내려받기만) */
const SLACKAI_FILE_IMAGES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp'];

/**
 * @param array $f 슬랙 파일 한 건: conversations.replies 의 files[] 또는 requests.attachments(slackResolveFiles 가 저장한 것)
 * @return array name  파일 이름
 *               kind  image(그림) · video(동영상) · pdf · file(그 밖 — 내려받기만)
 *               size  바이트(모르면 0)
 *               thumb 작은 미리 보기 그림 주소
 *               view  크게 볼 주소(그림 원본, pdf)
 *               play  동영상 재생 주소
 *               url   내려받을 주소
 *               link  슬랙에서 이 파일을 여는 주소
 *               주소는 files.slack.com 것만 싣고 나머지는 '' 이다. 주소가 모두 비면 화면은 이름만 보여 준다
 */
function slackai_file_view(array $f): array {
    $own = fn($u) => is_string($u) && strncmp($u, SLACKAI_FILE_HOST, strlen(SLACKAI_FILE_HOST)) === 0 ? $u : '';
    $name = trim((string)($f['name'] ?? ($f['title'] ?? '')));
    if ($name === '') $name = 'file';
    $mime = strtolower((string)($f['mimetype'] ?? ($f['mime'] ?? '')));
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $raw = $own($f['url_private'] ?? ($f['url'] ?? ''));
    $kind = in_array($mime, SLACKAI_FILE_IMAGES, true) ? 'image'
          : (strncmp($mime, 'video/', 6) === 0 || in_array($ext, ['mp4', 'mov', 'webm', 'm4v'], true) ? 'video'
          : ($mime === 'application/pdf' || $ext === 'pdf' ? 'pdf' : 'file'));

    $thumb = '';
    if ($kind === 'video') {
        $thumb = $own($f['thumb_video'] ?? '');
    } elseif (strncmp($mime, 'image/', 6) === 0) {
        foreach (['thumb_360', 'thumb_480', 'thumb_240', 'thumb_160', 'thumb'] as $k) {
            $thumb = $own($f[$k] ?? '');
            if ($thumb !== '' && ($kind === 'image' || $thumb !== $raw)) break;   // 바로 못 그리는 그림(svg · heic)은 슬랙이 만든 작은 그림만 쓴다
            $thumb = '';
        }
        if ($thumb === '' && $kind === 'image') $thumb = $raw;
    } else {
        $thumb = $own($f['thumb_pdf'] ?? '');   // pdf · 오피스 문서의 첫 쪽
    }

    $link = (string)($f['permalink'] ?? '');
    return [
        'name'  => mb_strcut($name, 0, 200, 'UTF-8'),
        'kind'  => $kind,
        'size'  => max(0, (int)($f['size'] ?? 0)),
        'thumb' => $thumb,
        'view'  => $kind === 'image' || $kind === 'pdf' ? $raw : '',
        'play'  => $kind === 'video' ? ($own($f['mp4'] ?? '') ?: $raw) : '',
        'url'   => $own($f['url_private_download'] ?? ($f['download'] ?? '')) ?: $raw,
        'link'  => preg_match('#^https://[a-z0-9.-]+\.slack\.com/#i', $link) ? $link : '',
    ];
}

/**
 * 티켓 본문의 첨부(requests.attachments 의 JSON)를 화면에 보낼 목록으로. 슬랙에서 지워진 파일은 뺀다
 * @return array<int, array> slackai_file_view 의 반환값들
 */
function slackai_request_files(string $json, int $max = 30): array {
    $out = [];
    foreach ((json_decode($json, true) ?: []) as $f) {
        if (!is_array($f) || !empty($f['gone'])) continue;
        $out[] = slackai_file_view($f);
        if (count($out) >= $max) break;
    }
    return $out;
}
