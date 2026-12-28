<?php
/**
 * SiteBlog 모듈 DB — 블루소프트 홈페이지 블로그 글의 초안과 등록 이력. 연결은 sitehub_db() 를 그대로 쓰고 표는 sb_* 로 따로 둔다.
 * 본문(body)의 사진은 src="photo:<sb_photos.id>" 로 적어 두고, 화면에서는 api.php?photo=, 홈페이지에 올릴 때는 올린 주소로 바꾼다.
 */

require_once __DIR__ . '/../sitehub/db.php';

function sb_schema(): array {
  return [
    'sb_posts' => [
      'comment' => '블로그 글 — 1행 = 홈페이지에 올릴 글 하나. home_id 가 있으면 홈페이지에 등록된 글',
      'cols' => [
        'id'           => "INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '글 id'",
        'topic'        => "VARCHAR(300) NOT NULL DEFAULT '' COMMENT 'AI 에게 준 주제'",
        'memo'         => "TEXT NULL COMMENT 'AI 에게 준 메모 (날짜 · 장소 · 사람 · 있었던 일)'",
        'tone'         => "VARCHAR(20) NOT NULL DEFAULT 'blue' COMMENT '지금 보이는 글의 톤 — lib.php 의 SB_TONES 키'",
        'tones'        => "MEDIUMTEXT NULL COMMENT '다른 톤으로 쓴 글들 JSON {톤: {title, subtitle, summary, body, at}} — 지금 보이는 톤은 여기에 없고 위 칸들에 있다'",
        'category'     => "INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '홈페이지 category.id'",
        'cate_name'    => "VARCHAR(100) NOT NULL DEFAULT '' COMMENT '홈페이지 카테고리 이름 (본문 상단에 찍힘)'",
        'post_date'    => "DATE NULL COMMENT '글 날짜'",
        'title'        => "VARCHAR(200) NOT NULL DEFAULT '' COMMENT '제목'",
        'subtitle'     => "VARCHAR(300) NOT NULL DEFAULT '' COMMENT '상단 배경 위 부제 (줄바꿈 가능)'",
        'summary'      => "VARCHAR(300) NOT NULL DEFAULT '' COMMENT '목록 카드의 요약'",
        'body'         => "MEDIUMTEXT NULL COMMENT '본문 HTML — 상단 · 하단 틀을 뺀 가운데 구획들. 사진은 src=\"photo:<id>\"'",
        'top_photo'    => "INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '상단 배경 sb_photos.id (0 = 없음)'",
        'bottom_photo' => "INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '하단 배경 sb_photos.id (0 = 없음)'",
        'card_photo'   => "INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '목록 카드(썸네일) sb_photos.id (0 = 없음)'",
        'card_pos'     => "VARCHAR(9) NOT NULL DEFAULT '50 50' COMMENT '썸네일로 자를 때 사진의 어디를 남길지 — 가로 세로 % (50 50 = 가운데)'",
        'top_pos'      => "VARCHAR(9) NOT NULL DEFAULT '50 50' COMMENT '상단 배경(1920×300)으로 자를 때 남길 곳 — 가로 세로 %'",
        'bottom_pos'   => "VARCHAR(9) NOT NULL DEFAULT '50 50' COMMENT '하단 배경(1920×300)으로 자를 때 남길 곳 — 가로 세로 %'",
        'ai'           => "TEXT NULL COMMENT '마지막 AI 초안 · 수정 JSON {at, model, request(수정 요청이면 그 글), refs, refs_total, in, out, cache_read, cache_write, seconds, notes[]}'",
        'undo'         => "MEDIUMTEXT NULL COMMENT 'AI 가 바꾸기 직전의 글 JSON {title, subtitle, summary, body, top_photo, bottom_photo, card_photo, ai} — 되돌리기 한 번'",
        'ver'          => "INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '저장할 때마다 1씩 — 두 사람이 같이 고칠 때 뒤에 저장한 쪽이 덮지 않게 견준다'",
        'home_id'      => "INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '홈페이지 data.id (0 = 아직 등록 안 함)'",
        'home_print'   => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT '홈페이지에 출력 중인가 (마지막으로 확인한 값)'",
        'home_hash'    => "CHAR(40) NOT NULL DEFAULT '' COMMENT '마지막으로 올린 뒤 홈페이지가 돌려준 내용 지문 — 홈페이지에서 직접 고쳤는지 견준다'",
        'home_ver'     => "INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '홈페이지에 올라간 ver — ver 와 다르면 아직 안 올린 수정이 있다'",
        'home_at'      => "DATETIME NULL COMMENT '마지막으로 올린 시각'",
        'card_src'     => "INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '홈페이지 카드 이미지를 만든 sb_photos.id'",
        'card_eim'     => "INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '홈페이지 카드 이미지 editor_image.eim_id'",
        'top_key'      => "VARCHAR(160) NOT NULL DEFAULT '' COMMENT '홈페이지 상단 배경(1920×300)을 만든 사진 · 위치 · 파일 — 달라지면 다시 만든다'",
        'top_bg'       => "VARCHAR(300) NOT NULL DEFAULT '' COMMENT '홈페이지 상단 배경 주소 (루트 상대)'",
        'bottom_key'   => "VARCHAR(160) NOT NULL DEFAULT '' COMMENT '홈페이지 하단 배경(1920×300)을 만든 사진 · 위치 · 파일'",
        'bottom_bg'    => "VARCHAR(300) NOT NULL DEFAULT '' COMMENT '홈페이지 하단 배경 주소 (루트 상대)'",
        'card_key'     => "VARCHAR(160) NOT NULL DEFAULT '' COMMENT '홈페이지 카드 이미지를 만든 사진 · 위치 · 파일 — 달라지면 다시 만든다 (card_src 는 예전 칸)'",
        'created_at'   => "DATETIME NOT NULL COMMENT '만든 시각'",
        'created_by'   => "VARCHAR(200) NOT NULL DEFAULT '' COMMENT '만든 사람 portal_users.email'",
        'created_name' => "VARCHAR(100) NOT NULL DEFAULT '' COMMENT '만든 사람 이름 (그때 이름)'",
        'updated_at'   => "DATETIME NOT NULL COMMENT '마지막 저장 시각'",
      ],
      'keys' => ['PRIMARY KEY (`id`)', 'KEY `ix_home` (`home_id`)'],
    ],
    'sb_photos' => [
      'comment' => '글에 붙인 사진 · 영상 — 사진은 브라우저가 줄인 JPEG 두 벌(폭 1920 · AI 와 목록용 1024). 영상은 그 한 장면을 같은 두 벌로 두고 영상 파일을 따로 둔다. 파일은 var/siteblog/photos',
      'cols' => [
        'id'         => "INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '사진 id'",
        'post_id'    => "INT UNSIGNED NOT NULL COMMENT 'sb_posts.id'",
        'sort_no'    => "INT NOT NULL DEFAULT 0 COMMENT '순서'",
        'file'       => "VARCHAR(100) NOT NULL COMMENT '큰 것 파일 이름'",
        'small'      => "VARCHAR(100) NOT NULL COMMENT '작은 것 파일 이름'",
        'name'       => "VARCHAR(200) NOT NULL DEFAULT '' COMMENT '올린 파일 이름'",
        'w'          => "INT NOT NULL DEFAULT 0 COMMENT '큰 것 폭'",
        'h'          => "INT NOT NULL DEFAULT 0 COMMENT '큰 것 높이'",
        'home_url'   => "VARCHAR(300) NOT NULL DEFAULT '' COMMENT '홈페이지에 올린 주소 (루트 상대, 빈값 = 아직)'",
        'home_eim'   => "INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '홈페이지 editor_image.eim_id'",
        'kind'       => "VARCHAR(10) NOT NULL DEFAULT 'image' COMMENT 'image=사진 · video=영상 (file · small 은 영상의 한 장면)'",
        'vfile'      => "VARCHAR(100) NOT NULL DEFAULT '' COMMENT '영상 파일 이름'",
        'vbytes'     => "BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '영상 크기(바이트)'",
        'dur'        => "INT NOT NULL DEFAULT 0 COMMENT '영상 길이(초)'",
        'vmode'      => "VARCHAR(10) NOT NULL DEFAULT '' COMMENT '영상을 보여 주는 방식 — loop=소리 없이 자동 반복(기존 글 방식) · controls=재생 단추'",
        'home_vurl'  => "VARCHAR(300) NOT NULL DEFAULT '' COMMENT '홈페이지에 올린 영상 주소 (루트 상대, 빈값 = 아직)'",
        'orig'       => "VARCHAR(100) NOT NULL DEFAULT '' COMMENT '보정한 사진의 원본 파일 이름 (빈값 = 보정 안 함). 보정은 늘 이 원본에서 다시 만든다'",
        'edit'       => "VARCHAR(300) NOT NULL DEFAULT '' COMMENT '보정 값 JSON {rot(90도 단위), t(기울기 도), b, c, s, crop[x,y,w,h]}'",
        'created_at' => "DATETIME NOT NULL COMMENT '올린 시각'",
      ],
      'keys' => ['PRIMARY KEY (`id`)', 'KEY `ix_post` (`post_id`, `sort_no`)'],
    ],
    'sb_events' => [
      'comment' => '글마다 한 일 — 초안 · 등록 · 출력을 누가 언제',
      'cols' => [
        'id'        => "INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '기록 id'",
        'post_id'   => "INT UNSIGNED NOT NULL COMMENT 'sb_posts.id'",
        'at'        => "DATETIME NOT NULL COMMENT '시각'",
        'user_name' => "VARCHAR(100) NOT NULL DEFAULT '' COMMENT '한 사람'",
        'text'      => "VARCHAR(500) NOT NULL DEFAULT '' COMMENT '한 일'",
      ],
      'keys' => ['PRIMARY KEY (`id`)', 'KEY `ix_post` (`post_id`, `id`)'],
    ],
  ];
}

function sb_db(): PDO {
  static $ready = false;
  $pdo = sitehub_db();
  if (!$ready) {
    $schema = sb_schema();
    foreach ($schema as $table => $def) $pdo->exec(sitehub_create_sql($table, $def));
    foreach (['kind', 'vfile', 'vbytes', 'dur', 'vmode', 'home_vurl'] as $c) {   // 2026-12-23 영상
      add_column_if_missing($pdo, "ALTER TABLE sb_photos ADD COLUMN `{$c}` {$schema['sb_photos']['cols'][$c]}");
    }
    foreach (['orig', 'edit'] as $c) add_column_if_missing($pdo, "ALTER TABLE sb_photos ADD COLUMN `{$c}` {$schema['sb_photos']['cols'][$c]}");   // 2026-12-23 사진 보정
    foreach (['tone', 'tones', 'card_pos', 'top_pos', 'bottom_pos', 'card_key', 'top_key', 'top_bg', 'bottom_key', 'bottom_bg'] as $c) add_column_if_missing($pdo, "ALTER TABLE sb_posts ADD COLUMN `{$c}` {$schema['sb_posts']['cols'][$c]}");
    add_column_if_missing($pdo, "ALTER TABLE sb_posts ADD COLUMN `undo` {$schema['sb_posts']['cols']['undo']} AFTER `ai`");   // 2026-12-23 수정 요청
    // 2026-12-23 '가이드(info)' 톤을 포멀에 합쳤다. 톤 기능 전에 쓴 글(ai 에 tone 이 없다)은 실제로는 블루 오리지널로 쓴 것이다
    $pdo->exec("UPDATE sb_posts SET tone = IF(ai LIKE '%\"tone\"%', 'formal', 'blue') WHERE tone = 'info'");
    $pdo->exec("UPDATE sb_posts SET tones = REPLACE(tones, '\"info\":{', '\"formal\":{') WHERE tones LIKE '%\"info\":{%' AND tones NOT LIKE '%\"formal\":{%' AND tone <> 'formal'");
    $ready = true;
  }
  return $pdo;
}

function sb_dir(string $sub): string {
  $d = dirname(__DIR__) . '/var/siteblog/' . $sub;
  if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) throw new Exception("저장 폴더를 만들 수 없습니다: var/siteblog/{$sub} (웹서버 계정의 쓰기 권한)");
  return $d;
}

function sb_event(PDO $pdo, int $postId, array $me, string $text): void {
  $pdo->prepare("INSERT INTO sb_events (post_id, at, user_name, text) VALUES (?, NOW(), ?, ?)")->execute([$postId, (string)($me['name'] ?? ''), mb_substr($text, 0, 500)]);
}

/** config.php 는 값을 골라서만 넘기므로(그 파일은 고치지 않는다) 이 모듈 설정은 config.local.php 를 직접 읽는다 */
function sb_local(string $key, $default = null) {
  static $cfg = null;
  if ($cfg === null) {
    $f = dirname(__DIR__) . '/config.local.php';
    $cfg = is_file($f) ? (array)(require $f) : [];
  }
  return $cfg[$key] ?? $default;
}
