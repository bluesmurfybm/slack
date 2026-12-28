<?php
/**
 * SiteBlog 처리 — 글 · 사진 저장, 본문 HTML 정리, 홈페이지 블로그 API(blog_api.php) 호출, 등록.
 *
 * 기존 글은 모두 같은 틀(<style> 배경 두 개 + .wrap > 상단 · 구획들 · 하단)이다. 틀은 sb_shell() 이 만들고
 * 사람과 AI 가 쓰는 것은 가운데 구획(.inner / .bg_gray)뿐이다 — 틀이 깨질 일이 없고 배경 사진을 따로 고를 수 있다.
 */

const SB_MAX_PHOTOS = 20;
const SB_MAX_BYTES = 6 * 1024 * 1024;   // 브라우저가 1920px 로 줄여 보내므로 보통 1MB 아래
const SB_MAX_VIDEO = 100 * 1024 * 1024; // 영상 하나. 줄이지 않고 그대로 올라가 방문자가 그대로 받는다
const SB_CHUNK = 1024 * 1024;           // 영상은 이만큼씩 잘라 주고받는다 — PHP 기본 upload_max_filesize(2M) · post_max_size(8M) 안에 들게
const SB_VIDEO_LOOP_MAX = 30;           // 이 길이(초)까지는 기존 글처럼 소리 없이 자동 반복, 넘으면 재생 단추
const SB_VIDEO_ATTRS = ['loop' => ['autoplay', 'loop', 'muted', 'playsinline'], 'controls' => ['controls', 'playsinline']];
const SB_SITE_DEFAULT = 'https://bluesoft.co.kr';
const SB_MONTHS = ['Jan.', 'Feb.', 'Mar.', 'Apr.', 'May.', 'Jun.', 'Jul.', 'Aug.', 'Sept.', 'Oct.', 'Nov.', 'Dec.'];   // 기존 글의 표기

/** 글쓰기 톤 — 키 => [화면 이름, AI 에게 주는 말]. 첫 번째가 기본. 어느 톤이든 HTML 구성은 기존 글을 따른다 */
const SB_TONES = [
  'blue'   => ['블루 오리지널 — 지금까지의 블루로그 그대로', '기존 글(<posts>)의 말투 그대로. 옆자리 동료가 들려주듯 친근하고 유쾌하게, 감탄과 글자 이모티콘도 기존 글만큼 쓴다.'],
  'lively' => ['블루 하이텐션 — 더 신나고 발랄하게', '기존 글(<posts>)의 말투를 바탕으로 텐션을 한 단계 올린다. 문장은 더 짧고 리듬감 있게, 감탄 · 의성어 · 의태어 · 글자 이모티콘과 "~!!" 를 기존 글보다 넉넉히 쓰고, 독자에게 말을 거는 문장("궁금하시죠?", "같이 가 보실까요~?")을 자주 넣는다. 장면마다 신나는 한 줄(txt-26)로 시작한다. 들뜬 말투여도 사실은 메모와 사진 그대로다.'],
  'bgrade' => ['B급 — 능청스러운 병맛 유머로', '능청스럽고 뻔뻔한 B급 감성으로 쓴다. 사소한 일을 블록버스터 예고편이나 다큐 내레이션처럼 거창하게 부풀리고("그날, 블루는 전설이 되었다"), 스스로 딴지를 걸고(괄호 속 혼잣말), 예능 자막 같은 한 줄 드립을 txt-26 · txt-22 로 박는다. 썰렁한 말장난과 자학 개그를 환영한다. 다만 웃음의 대상은 상황과 글쓴이 자신이다 — 특정 직원의 외모 · 실수를 놀리거나 비하하지 않고, 비속어 · 선정적인 말은 쓰지 않는다. 과장은 말투에만 하고 날짜 · 장소 · 있었던 일은 지어내지 않는다.'],
  'genz'   => ['젠지 — 요즘 SNS 말투로 짧고 가볍게', '요즘 20대가 SNS 에 올리는 말투로 쓴다. 문장은 아주 짧게 끊고, "~했는데요", "이거 진짜임", "갓생", "폼 미쳤다", "실화냐", "TMI 지만" 같은 요즘 표현과 줄임말을 자연스럽게 섞는다. 해시태그풍 한 줄(#블루로그 #워크샵)이나 "(진지)" · "(아님)" 같은 괄호 추임새를 가끔 넣는다. 그림 이모지는 쓸 수 없으니 "ㅋㅋㅋ", "ㅠㅠ", ";;" 와 글자 이모티콘으로 대신한다. 유행어는 문단마다 한두 개까지만 — 읽는 사람이 뜻을 몰라 막히면 안 되고, 회사 블로그이니 비속어 · 누군가를 깎아내리는 밈은 쓰지 않는다.'],
  'calm'   => ['담백 — 차분하고 깔끔하게, 감탄 · 이모티콘 없이', '친근한 존댓말(~했습니다, ~였어요)은 유지하되 차분하고 담백하게 쓴다. 느낌표는 글 전체에 한두 번까지, 이모티콘 · 카오모지 · "ㅋㅋ" · "~~" 는 쓰지 않는다. 과장 없이 있었던 일과 느낀 점을 짧게 적는다.'],
  'formal' => ['포멀 — 격식 있게, 정색하고 던지는 한마디를 살짝', '격식 있는 문어체(~했습니다, ~입니다)로 공지나 보도자료처럼 쓴다. 누가 · 언제 · 어디서 · 무엇을 했는지를 정확하게 적고, 필요하면 왜 · 어떻게 했는지를 순서대로 설명한다. 직원은 메모에 적힌 직함과 이름으로만 부른다. 느낌표 · 이모티콘 · "ㅋㅋ" 는 쓰지 않는다. 다만 딱딱하기만 하지 않게, 정색한 말투 그대로 능청스러운 한마디를 구획마다 한 번쯤만 섞는다 — 사소한 일을 보도자료처럼 엄숙하게 적거나("이로써 본 회식의 주인공은 삼겹살로 확정되었습니다"), 괄호 속 짧은 덧붙임, 요즘 말 한 단어를 격식체에 얹는 식이다("그야말로 폼이 좋았다는 평가입니다"). 웃기려고 말투를 풀지 않는다 — 끝까지 진지한 척하는 것이 요령이고, 양은 글 전체에서 서너 번을 넘기지 않는다. 사람을 놀리거나 비속어를 쓰지 않는다.'],
];

class SbConflict extends Exception {}       // 이 글을 다른 창 · 다른 사람이 먼저 저장했다
class SbHomeConflict extends Exception {}   // 홈페이지 관리자 화면에서 직접 고쳤다 — 확인하고 덮을 수 있다

function sb_site_url(): string {
  return rtrim((string)sb_local('siteblog_site_url', SB_SITE_DEFAULT), '/');
}

/* ── 본문 HTML ── */

/** 본문에서 살리는 클래스 — 홈페이지 blog.css · bootstrap 에서 기존 글이 쓰는 것 */
const SB_CLASS_RE = '/^(inner|inner-845|bg_gray|row|col-(xs|sm|md|lg)-\d{1,2}|gap(10|30|40|50|60)|txt-(16|19|22|26)|txt-underline|plum|green|blue|black|orange|pink|p-relative|p-right|tip|Left|Right|clear|img-fluid)$/';
const SB_STYLE_RE = '/^(text-align\s*:\s*(left|center|right)|padding-(left|right|top)\s*:\s*\d{1,3}px|top\s*:\s*\d{1,4}px)$/i';
const SB_TAGS = ['div', 'p', 'span', 'br', 'strong', 'b', 'em', 'i', 'u', 'a', 'img', 'ul', 'ol', 'li'];

/**
 * 허용한 태그 · 클래스 · 스타일만 남긴다. 사진은 src="photo:<id>" 와 이미 홈페이지에 있는 editor 사진만 남고, 이 글의 사진이 아니면 지운다.
 * 영상은 <video src="video:<id>"> 만 남기고 속성은 그 영상의 방식(vmode)대로 다시 적는다.
 * @param int[] $photoIds 이 글의 사진 · 영상 id
 * @param array $videos   그 가운데 영상 [id => vmode]
 */
function sb_clean_body(string $html, array $photoIds, array $videos = []): string {
  if (trim($html) === '') return '';
  $doc = new DOMDocument('1.0', 'UTF-8');
  $prev = libxml_use_internal_errors(true);
  $doc->loadHTML('<?xml encoding="UTF-8"><html><body><div id="sbroot">' . $html . '</div></body></html>', LIBXML_NONET);
  libxml_clear_errors();
  libxml_use_internal_errors($prev);
  $root = null;
  foreach ($doc->getElementsByTagName('div') as $d) { if ($d->getAttribute('id') === 'sbroot') { $root = $d; break; } }
  if (!$root) return '';
  sb_clean_node($root, $photoIds, $videos);
  $out = '';
  foreach ($root->childNodes as $c) $out .= $doc->saveHTML($c);
  return trim($out);
}

function sb_clean_node(DOMNode $node, array $ids, array $videos): void {
  foreach (iterator_to_array($node->childNodes) as $c) {
    if ($c instanceof DOMText) continue;
    if (!$c instanceof DOMElement) { $node->removeChild($c); continue; }
    $tag = strtolower($c->tagName);
    if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'template', 'noscript', 'title', 'link', 'meta'], true)) { $node->removeChild($c); continue; }
    if ($tag === 'video') {
      $src = $c->getAttribute('src');
      if ($src === '' && ($s = $c->getElementsByTagName('source')->item(0))) $src = $s->getAttribute('src');
      $attrs = null;
      if (preg_match('/^(?:video:|[^"]*\bapi\.php\?video=)(\d+)/', $src, $m) && isset($videos[(int)$m[1]])) {
        $attrs = ['src' => 'video:' . (int)$m[1], 'poster' => 'photo:' . (int)$m[1]] + array_fill_keys(SB_VIDEO_ATTRS[$videos[(int)$m[1]]] ?? SB_VIDEO_ATTRS['loop'], '');
      } elseif (preg_match('#^/Web/(uploads_data/editor|images/blog)/[\w./-]+\.(mp4|webm)$#', $src) && !str_contains($src, '..')) {
        $attrs = ['src' => $src] + array_fill_keys(SB_VIDEO_ATTRS[$c->hasAttribute('controls') ? 'controls' : 'loop'], '');
      }
      if (!$attrs) { $node->removeChild($c); continue; }
      while ($c->firstChild) $c->removeChild($c->firstChild);
      foreach (iterator_to_array($c->attributes) as $a) $c->removeAttribute($a->nodeName);
      foreach ($attrs + ['style' => 'width:100%; height:auto'] as $k => $v) $c->setAttribute($k, $v);
      continue;
    }
    sb_clean_node($c, $ids, $videos);
    if (!in_array($tag, SB_TAGS, true)) {   // 모르는 태그는 벗기고 글만 남긴다
      while ($c->firstChild) $node->insertBefore($c->firstChild, $c);
      $node->removeChild($c);
      continue;
    }
    $keep = [];
    $class = implode(' ', array_filter(preg_split('/\s+/', $c->getAttribute('class')), fn($x) => preg_match(SB_CLASS_RE, $x)));
    $style = implode('; ', array_filter(array_map('trim', explode(';', $c->getAttribute('style'))), fn($x) => preg_match(SB_STYLE_RE, $x)));
    if ($tag === 'img') {
      $src = $c->getAttribute('src');
      if (preg_match('/^(?:photo:|[^"]*\bapi\.php\?photo=)(\d+)/', $src, $m) && in_array((int)$m[1], $ids, true)) $src = 'photo:' . (int)$m[1];
      elseif (!preg_match('#^/Web/uploads_data/editor/[\w./-]+$#', $src) || str_contains($src, '..')) { $node->removeChild($c); continue; }
      $keep = ['class' => 'img-fluid', 'src' => $src, 'alt' => $c->getAttribute('alt')];
    } else {
      if ($class !== '') $keep['class'] = $class;
      if ($tag === 'a' && preg_match('#^(https?://|mailto:|/(?!/))#i', $c->getAttribute('href'))) $keep += ['href' => $c->getAttribute('href'), 'target' => '_blank', 'rel' => 'noopener'];
    }
    if ($style !== '') $keep['style'] = $style;
    foreach (iterator_to_array($c->attributes) as $a) $c->removeAttribute($a->nodeName);
    foreach ($keep as $k => $v) $c->setAttribute($k, $v);
  }
}

/** 본문에 나오는 사진 · 영상 id (나온 순서, 겹치면 겹친 대로) */
function sb_body_photos(string $body): array {
  preg_match_all('/\b(?:src|poster)="(?:photo|video):(\d+)"/', $body, $m);
  return array_map('intval', $m[1]);
}

/** 이 글의 사진 · 영상 → [모든 id, 영상 [id => vmode]] */
function sb_media(PDO $pdo, int $postId): array {
  $ids = [];
  $videos = [];
  foreach (sb_photos($pdo, $postId) as $p) {
    $ids[] = (int)$p['id'];
    if ($p['kind'] === 'video') $videos[(int)$p['id']] = $p['vmode'];
  }
  return [$ids, $videos];
}

/** 기존 글과 같은 틀. [[…]] 자리는 sb_compile() 과 화면(static/app.js 의 미리 보기)이 채운다 */
function sb_shell(): string {
  return <<<'HTML'
<style type="text/css">
.blog-detail-top { background-color:#4b6a8f; [[TOP_CSS]] }
.bottom { [[BOTTOM_CSS]] }
</style>
<div class="wrap">
<div class="blog-detail-top">
<div class="inner">
<p class="date Left">[[CATE]]<span class="date-line">|</span>[[DATE]]</p>
<p class="clear"></p>
<p class="title-l">[[TITLE]]</p>
<p class="title-line"></p>
<p class="title-s">[[SUBTITLE]]</p>
</div>
</div>
[[BODY]]
<div class="bottom"></div>
</div>
HTML;
}

/** 배경 CSS — 상단은 흰 제목이 읽히도록 사진 위에 어두운 막을 한 겹 깐다 */
function sb_bg_css(string $url, bool $top): string {
  if ($url === '') return $top ? '' : 'height:0;';
  return $top ? "background-image:linear-gradient(rgba(0,0,0,.42),rgba(0,0,0,.42)),url({$url});" : "background-image:url({$url}); height:300px;";
}

/** 사진의 어디를 남길지 '가로 세로'(0~100) — 어긋난 값은 가운데로 */
function sb_pos(string $v): string {
  return preg_match('/^(\d{1,3}) (\d{1,3})$/', $v, $m) ? min(100, (int)$m[1]) . ' ' . min(100, (int)$m[2]) : '50 50';
}

function sb_date_label(?string $date): string {
  $t = strtotime((string)$date) ?: time();
  return SB_MONTHS[(int)date('n', $t) - 1] . ' ' . date('Y', $t);
}

/** 글 한 건 → 홈페이지 contents. $url: 사진 id → 주소, $vurl: 영상 id → 주소. 상단 · 하단 배경은 1920×300 으로 잘라 둔 것($p 의 top_bg · bottom_bg) */
function sb_compile(array $p, callable $url, callable $vurl): string {
  $h = fn($s) => htmlspecialchars((string)$s, ENT_NOQUOTES, 'UTF-8');
  $body = preg_replace_callback('/\b(src|poster)="(photo|video):(\d+)"/', fn($m) => $m[1] . '="' . htmlspecialchars($m[2] === 'video' ? $vurl((int)$m[3]) : $url((int)$m[3])) . '"', (string)$p['body']);
  return strtr(sb_shell(), [
    '[[TOP_CSS]]' => sb_bg_css($p['top_photo'] ? (string)$p['top_bg'] : '', true),
    '[[BOTTOM_CSS]]' => sb_bg_css($p['bottom_photo'] ? (string)$p['bottom_bg'] : '', false),
    '[[CATE]]' => $h(mb_strtoupper($p['cate_name'])), '[[DATE]]' => sb_date_label($p['post_date']),
    '[[TITLE]]' => $h($p['title']), '[[SUBTITLE]]' => str_replace("\n", '<br>', $h($p['subtitle'])), '[[BODY]]' => $body,
  ]);
}

/* ── 글 · 사진 ── */

function sb_raw(PDO $pdo, int $id): array {
  $st = $pdo->prepare("SELECT * FROM sb_posts WHERE id = ?");
  $st->execute([$id]);
  $r = $st->fetch();
  if (!$r) throw new Exception('그 글이 없습니다.');
  return $r;
}

function sb_photos(PDO $pdo, int $postId): array {
  $st = $pdo->prepare("SELECT * FROM sb_photos WHERE post_id = ? ORDER BY sort_no, id");
  $st->execute([$postId]);
  return $st->fetchAll();
}

function sb_state(array $r): string {
  if (!$r['home_id']) return 'draft';
  if ((int)$r['ver'] !== (int)$r['home_ver']) return 'changed';
  return $r['home_print'] ? 'live' : 'hidden';
}

function sb_row(array $r): array {
  foreach (['id', 'category', 'top_photo', 'bottom_photo', 'card_photo', 'ver', 'home_id', 'home_print', 'home_ver'] as $k) $r[$k] = (int)$r[$k];
  $r['ai'] = json_decode((string)$r['ai'], true) ?: null;
  $r['has_undo'] = (string)($r['undo'] ?? '') !== '';
  // 볼 수 있는 톤 — SB_TONES 의 순서로, 지금 보이는 것 포함
  $have = array_keys(json_decode((string)($r['tones'] ?? ''), true) ?: []);
  $r['tone_versions'] = trim((string)($r['body'] ?? '')) === '' && !$have ? [] : array_values(array_filter(array_keys(SB_TONES), fn($t) => $t === $r['tone'] || in_array($t, $have, true)));
  $r['state'] = sb_state($r);
  $site = sb_site_url();
  $r['view_url'] = $r['home_id'] ? "{$site}/blog_view.php?id={$r['home_id']}" . ($r['home_print'] ? '' : '&admin=1') : '';
  $r['admin_url'] = $r['home_id'] ? "{$site}/Web/admins/admin_write.php?blue=3&roll=2&mode=modify&id={$r['home_id']}" : '';
  unset($r['home_hash'], $r['card_src'], $r['card_eim'], $r['card_key'], $r['top_key'], $r['top_bg'], $r['bottom_key'], $r['bottom_bg'], $r['created_by'], $r['undo'], $r['tones']);
  return $r;
}

function sb_one(PDO $pdo, int $id): array {
  $photos = array_map(fn($p) => ['id' => (int)$p['id'], 'name' => $p['name'], 'w' => (int)$p['w'], 'h' => (int)$p['h'],
                               'kind' => $p['kind'], 'dur' => (int)$p['dur'], 'vmode' => $p['vmode'], 'bytes' => (int)$p['vbytes'],
                               'v' => substr(md5($p['file']), 0, 6), 'edit' => json_decode((string)$p['edit'], true) ?: null], sb_photos($pdo, $id));
  $st = $pdo->prepare("SELECT at, user_name, text FROM sb_events WHERE post_id = ? ORDER BY id DESC LIMIT 30");
  $st->execute([$id]);
  return ['ok' => true, 'post' => sb_row(sb_raw($pdo, $id)), 'photos' => $photos, 'events' => $st->fetchAll()];
}

function sb_list(PDO $pdo): array {
  $rows = $pdo->query("SELECT p.*, (SELECT COUNT(*) FROM sb_photos f WHERE f.post_id = p.id) AS photos FROM sb_posts p ORDER BY p.id DESC")->fetchAll();
  return array_map(function ($r) {
    unset($r['memo'], $r['undo']);
    $r = sb_row($r);
    unset($r['body']);
    return $r;
  }, $rows);
}

/** 화면이 보낸 칸을 저장한다. id 가 없으면 새 글. ver 가 어긋나면 다른 사람이 먼저 저장한 것이다 */
function sb_save(PDO $pdo, array $me, array $in): int {
  $id = (int)($in['id'] ?? 0);
  $line = fn($k, $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($in[$k] ?? ''))), 0, $n);
  $date = (string)($in['post_date'] ?? '');
  if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) $date = date('Y-m-d');
  $f = [
    'topic' => $line('topic', 300), 'memo' => mb_substr(trim((string)($in['memo'] ?? '')), 0, 8000),
    'tone' => isset(SB_TONES[(string)($in['tone'] ?? '')]) ? (string)$in['tone'] : array_key_first(SB_TONES),
    'category' => max(0, (int)($in['category'] ?? 0)), 'cate_name' => $line('cate_name', 100), 'post_date' => $date,
    'title' => $line('title', 200), 'summary' => $line('summary', 300),
    'subtitle' => mb_substr(trim(preg_replace('/\R+/u', "\n", (string)($in['subtitle'] ?? ''))), 0, 300),
  ];
  if ($id === 0) {
    $f += ['created_by' => strtolower((string)$me['email']), 'created_name' => (string)$me['name']];
    $cols = array_keys($f);
    $pdo->prepare("INSERT INTO sb_posts (" . implode(', ', $cols) . ", created_at, updated_at) VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ", NOW(), NOW())")->execute(array_values($f));
    return (int)$pdo->lastInsertId();
  }
  [$ids, $videos] = sb_media($pdo, $id);
  $f['body'] = sb_clean_body((string)($in['body'] ?? ''), $ids, $videos);
  foreach (['top_photo', 'bottom_photo', 'card_photo'] as $k) $f[$k] = in_array((int)($in[$k] ?? 0), $ids, true) ? (int)$in[$k] : 0;
  foreach (['card_pos', 'top_pos', 'bottom_pos'] as $k) $f[$k] = sb_pos((string)($in[$k] ?? ''));
  $cur = sb_raw($pdo, $id);
  if (trim((string)$cur['body']) !== '') $f['tone'] = $cur['tone'];   // 글이 생긴 뒤의 톤은 '톤 바꿔 쓰기'로만 바뀐다 — 고르기만 한 것이 지금 글의 톤으로 적히지 않게
  if ((int)($in['ver'] ?? 0) !== (int)$cur['ver']) throw new SbConflict('그사이 다른 창이나 다른 사람이 이 글을 저장했습니다. 다시 열어 확인해 주세요.');
  $same = true;
  foreach ($f as $k => $v) if ((string)$cur[$k] !== (string)$v) { $same = false; break; }
  if ($same) return $id;   // 바뀐 것이 없으면 판을 올리지 않는다 — '안 올린 수정' 표시가 헛되이 켜지지 않게
  sb_update($pdo, $id, (int)$cur['ver'], $f);
  return $id;
}

function sb_update(PDO $pdo, int $id, int $ver, array $f): void {
  $set = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($f)));
  $st = $pdo->prepare("UPDATE sb_posts SET {$set}, ver = ver + 1, updated_at = NOW() WHERE id = ? AND ver = ?");
  $st->execute([...array_values($f), $id, $ver]);
  if ($st->rowCount() === 0) throw new SbConflict('그사이 다른 창이나 다른 사람이 이 글을 저장했습니다. 다시 열어 확인해 주세요.');
}

/** 지금 보이는 글을 톤별 보관함에 넣을 모양으로 */
function sb_tone_pack(array $p): array {
  return ['title' => $p['title'], 'subtitle' => $p['subtitle'], 'summary' => $p['summary'], 'body' => (string)$p['body'], 'at' => date('Y-m-d H:i')];
}

/** 다른 톤으로 써 둔 글을 꺼내 보인다. 지금 보이던 글은 제 톤의 자리에 넣어 둔다(직접 고친 것도 그대로) */
function sb_tone_view(PDO $pdo, array $me, int $id, int $ver, string $tone): void {
  $p = sb_raw($pdo, $id);
  $all = json_decode((string)$p['tones'], true) ?: [];
  if ($tone === $p['tone']) return;
  if (!isset($all[$tone], SB_TONES[$tone])) throw new Exception('그 톤으로 쓴 글이 아직 없습니다 — ‘이 톤으로 바꿔 쓰기’로 만들어 주세요.');
  $to = $all[$tone];
  unset($all[$tone]);
  $all[$p['tone']] = sb_tone_pack($p);
  [$ids, $videos] = sb_media($pdo, $id);
  sb_update($pdo, $id, $ver, ['tone' => $tone, 'tones' => json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'title' => (string)$to['title'], 'subtitle' => (string)$to['subtitle'],
    'summary' => (string)$to['summary'], 'body' => sb_clean_body((string)$to['body'], $ids, $videos)]);   // 그사이 지운 사진은 빠진다
}

/** AI 가 바꾸기 직전의 글로 되돌린다 (한 번) */
function sb_undo(PDO $pdo, array $me, int $id, int $ver): void {
  $p = sb_raw($pdo, $id);
  $u = json_decode((string)$p['undo'], true);
  if (!is_array($u)) throw new Exception('되돌릴 것이 없습니다.');
  [$ids, $videos] = sb_media($pdo, $id);
  $f = ['undo' => null, 'ai' => $u['ai'] ?? null, 'tone' => isset(SB_TONES[(string)($u['tone'] ?? '')]) ? $u['tone'] : $p['tone'], 'body' => sb_clean_body((string)$u['body'], $ids, $videos)];   // 그사이 지운 사진은 빠진다
  foreach (['title', 'subtitle', 'summary'] as $k) $f[$k] = (string)$u[$k];
  foreach (['top_photo', 'bottom_photo', 'card_photo'] as $k) $f[$k] = in_array((int)$u[$k], $ids, true) ? (int)$u[$k] : 0;
  foreach (['card_pos', 'top_pos', 'bottom_pos'] as $k) if (isset($u[$k])) $f[$k] = sb_pos((string)$u[$k]);
  sb_update($pdo, $id, $ver, $f);
  sb_event($pdo, $id, $me, 'AI 가 바꾸기 전의 글로 되돌렸습니다');
}

function sb_video_part(int $postId, string $token): string {
  if (!preg_match('/^[a-f0-9]{32}$/', $token)) throw new Exception('요청 형식이 올바르지 않습니다.');
  return sb_dir('tmp') . "/{$postId}_{$token}.part";
}

/** 영상 조각 하나를 이어 붙인다. $offset 은 이 조각이 놓일 자리 — 같은 조각을 다시 보내도 겹쳐 쓰지 않게 그 자리에서 자르고 붙인다 */
function sb_video_chunk(PDO $pdo, int $postId, string $token, int $offset, ?array $f): int {
  sb_raw($pdo, $postId);
  if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new Exception('영상 조각을 받지 못했습니다 (php.ini 의 upload_max_filesize 가 1M 보다 작지 않은지 확인).');
  $part = sb_video_part($postId, $token);
  $have = is_file($part) ? filesize($part) : 0;
  if ($offset > $have || $offset < 0) throw new Exception('영상 조각의 순서가 맞지 않습니다 — 다시 올려 주세요.');
  if ($offset + $f['size'] > SB_MAX_VIDEO) throw new Exception('영상은 ' . (SB_MAX_VIDEO >> 20) . 'MB 까지 올릴 수 있습니다.');
  $h = fopen($part, 'c+b');
  ftruncate($h, $offset);
  fseek($h, $offset);
  fwrite($h, (string)file_get_contents($f['tmp_name']));
  fclose($h);
  foreach (glob(sb_dir('tmp') . '/*.part') ?: [] as $old) if (filemtime($old) < time() - 86400) @unlink($old);   // 올리다 만 것
  return $offset + (int)$f['size'];
}

/**
 * 사진 한 장, 또는 영상 하나를 붙인다. 브라우저가 줄여 보낸 JPEG 두 벌(큰 것 · 작은 것)은 사진이면 그 사진, 영상이면 영상의 한 장면이다.
 * @param array|null $video 영상이면 {token(sb_video_chunk 로 올린 것), dur(초)}
 */
function sb_photo_add(PDO $pdo, int $postId, string $name, ?array $full, ?array $small, ?array $video = null): int {
  sb_raw($pdo, $postId);
  if (count(sb_photos($pdo, $postId)) >= SB_MAX_PHOTOS) throw new Exception('사진 · 영상은 ' . SB_MAX_PHOTOS . '개까지 붙일 수 있습니다.');
  $part = $video ? sb_video_part($postId, (string)$video['token']) : '';
  if ($video) {
    $head = is_file($part) ? (string)file_get_contents($part, false, null, 0, 12) : '';
    if (!in_array(substr($head, 4, 4), ['ftyp', 'moov', 'mdat', 'wide', 'free', 'skip'], true)) throw new Exception("mp4 · mov 영상이 아닙니다: {$name}");
  }
  $size = null;
  $files = [];
  foreach (['full' => $full, 'small' => $small] as $k => $f) {
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new Exception("사진을 받지 못했습니다: {$name}");
    $s = @getimagesize($f['tmp_name']);
    if (!$s || $s[2] !== IMAGETYPE_JPEG || $f['size'] > SB_MAX_BYTES || $s[0] > 2600 || $s[1] > 6000) throw new Exception("사진 형식이나 크기가 맞지 않습니다: {$name}");
    if ($k === 'full') $size = $s;
    $files[$k] = $postId . '_' . bin2hex(random_bytes(8)) . ($k === 'small' ? '_s' : '') . '.jpg';
    if (!move_uploaded_file($f['tmp_name'], sb_dir('photos') . '/' . $files[$k])) throw new Exception('사진을 저장하지 못했습니다 (var/siteblog/photos 쓰기 권한).');
  }
  $v = ['kind' => 'image', 'vfile' => '', 'vbytes' => 0, 'dur' => 0, 'vmode' => ''];
  if ($video) {
    // mov 도 mp4 이름으로 둔다 — 같은 계열의 그릇이라 그대로 재생되고, video/quicktime 으로 나가면 못 여는 브라우저가 있다
    $dur = max(0, (int)round((float)$video['dur']));
    $v = ['kind' => 'video', 'vfile' => $postId . '_' . bin2hex(random_bytes(8)) . '.mp4', 'vbytes' => filesize($part), 'dur' => $dur, 'vmode' => $dur <= SB_VIDEO_LOOP_MAX ? 'loop' : 'controls'];
    if (!rename($part, sb_dir('photos') . '/' . $v['vfile'])) throw new Exception('영상을 저장하지 못했습니다 (var/siteblog/photos 쓰기 권한).');
  }
  $pdo->prepare("INSERT INTO sb_photos (post_id, sort_no, file, small, name, w, h, kind, vfile, vbytes, dur, vmode, created_at)
                 SELECT ?, COALESCE(MAX(sort_no), 0) + 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW() FROM sb_photos WHERE post_id = ?")
      ->execute([$postId, $files['full'], $files['small'], mb_substr($name, 0, 200), $size[0], $size[1], ...array_values($v), $postId]);
  return (int)$pdo->lastInsertId();
}

function sb_photo_get(PDO $pdo, int $id): array {
  $st = $pdo->prepare("SELECT * FROM sb_photos WHERE id = ?");
  $st->execute([$id]);
  $r = $st->fetch();
  if (!$r) throw new Exception('그 사진이 없습니다.');
  return $r;
}

function sb_photo_unlink(array $p): void {
  foreach (['file', 'small', 'vfile', 'orig'] as $k) if ((string)$p[$k] !== '') @unlink(sb_dir('photos') . '/' . basename((string)$p[$k]));
}

/** 사진을 지운다. 본문 · 배경 · 카드에서 쓰던 자리도 비운다 */
function sb_photo_delete(PDO $pdo, int $id): int {
  $p = sb_photo_get($pdo, $id);
  $post = sb_raw($pdo, (int)$p['post_id']);
  $f = [];
  foreach (['top_photo', 'bottom_photo', 'card_photo'] as $k) if ((int)$post[$k] === $id) $f[$k] = 0;
  [$ids, $videos] = sb_media($pdo, (int)$post['id']);
  unset($videos[$id]);
  if (in_array($id, sb_body_photos((string)$post['body']), true)) $f['body'] = sb_clean_body((string)$post['body'], array_values(array_diff($ids, [$id])), $videos);
  if ($f) sb_update($pdo, (int)$post['id'], (int)$post['ver'], $f);
  $pdo->prepare("DELETE FROM sb_photos WHERE id = ?")->execute([$id]);
  sb_photo_unlink($p);
  return (int)$post['id'];
}

/** 올라온 JPEG 하나를 확인하고 사진 폴더에 둔다 → [파일 이름, 크기] */
function sb_take_jpeg(?array $f, int $postId, string $suffix, string $name): array {
  if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new Exception("사진을 받지 못했습니다: {$name}");
  $s = @getimagesize($f['tmp_name']);
  if (!$s || $s[2] !== IMAGETYPE_JPEG || $f['size'] > SB_MAX_BYTES || $s[0] > 2600 || $s[1] > 6000) throw new Exception("사진 형식이나 크기가 맞지 않습니다: {$name}");
  $file = $postId . '_' . bin2hex(random_bytes(8)) . $suffix . '.jpg';
  if (!move_uploaded_file($f['tmp_name'], sb_dir('photos') . '/' . $file)) throw new Exception('사진을 저장하지 못했습니다 (var/siteblog/photos 쓰기 권한).');
  return [$file, $s];
}

/**
 * 사진 한 장을 같은 자리(같은 id)에서 바꾼다 — 본문 · 썸네일 · 배경에 쓴 자리는 그대로 따라온다.
 *   edit  = 보정(회전 · 기울기 · 자르기 · 밝기…). 원본은 orig 로 남기고 다음 보정도 그 원본에서 다시 만든다(거듭 고쳐도 화질이 깎이지 않게)
 *   reset = 원본으로
 *   swap  = 다른 사진으로 교체
 * 홈페이지에 이미 올린 것이 있으면 다음에 올릴 때 새로 올린다.
 */
function sb_photo_replace(PDO $pdo, int $id, string $mode, string $name, ?array $full, ?array $small, string $edit): int {
  $p = sb_photo_get($pdo, $id);
  $post = (int)$p['post_id'];
  if ($p['kind'] !== 'image' || !in_array($mode, ['edit', 'reset', 'swap'], true)) throw new Exception('요청 형식이 올바르지 않습니다.');
  if ($mode === 'reset' && $p['orig'] === '') throw new Exception('보정하지 않은 사진입니다.');
  if ($mode === 'edit' && (strlen($edit) > 300 || !is_array(json_decode($edit, true)))) throw new Exception('요청 형식이 올바르지 않습니다.');
  $dir = sb_dir('photos') . '/';
  $f = ['orig' => '', 'edit' => '', 'name' => $p['name']];
  [$f['small']] = sb_take_jpeg($small, $post, '_s', $name);
  if ($mode === 'reset') {
    $f['file'] = $p['orig'];
    $size = getimagesize($dir . $p['orig']);
    $drop = [$p['file'], $p['small']];
  } else {
    [$f['file'], $size] = sb_take_jpeg($full, $post, '', $name);
    if ($mode === 'edit') {
      $f['orig'] = $p['orig'] !== '' ? $p['orig'] : $p['file'];
      $f['edit'] = $edit;
      $drop = [$p['orig'] !== '' ? $p['file'] : '', $p['small']];
    } else {
      $f['name'] = mb_substr($name, 0, 200);
      $drop = [$p['file'], $p['small'], $p['orig']];
    }
  }
  $pdo->prepare("UPDATE sb_photos SET file = ?, small = ?, orig = ?, edit = ?, name = ?, w = ?, h = ?, home_url = '', home_eim = 0 WHERE id = ?")
      ->execute([$f['file'], $f['small'], $f['orig'], $f['edit'], $f['name'], $size[0], $size[1], $id]);
  foreach (array_filter($drop) as $old) @unlink($dir . basename($old));
  $pdo->prepare("UPDATE sb_posts SET ver = ver + 1, updated_at = NOW() WHERE id = ?")->execute([$post]);   // 올린 뒤라면 '안 올린 수정'이 된다
  return $post;
}

/** 영상을 보여 주는 방식을 바꾼다 — 본문에 이미 들어 있는 그 영상의 속성도 함께 바뀐다 */
function sb_video_mode(PDO $pdo, int $id, string $mode): int {
  $p = sb_photo_get($pdo, $id);
  if ($p['kind'] !== 'video' || !isset(SB_VIDEO_ATTRS[$mode])) throw new Exception('요청 형식이 올바르지 않습니다.');
  $pdo->prepare("UPDATE sb_photos SET vmode = ? WHERE id = ?")->execute([$mode, $id]);
  $post = sb_raw($pdo, (int)$p['post_id']);
  [$ids, $videos] = sb_media($pdo, (int)$post['id']);
  $body = sb_clean_body((string)$post['body'], $ids, $videos);
  if ($body !== (string)$post['body']) sb_update($pdo, (int)$post['id'], (int)$post['ver'], ['body' => $body]);
  return (int)$post['id'];
}

/** 순서대로 온 사진 id 로 sort_no 를 다시 매긴다 — AI 는 이 순서를 있었던 일의 순서로 읽는다 */
function sb_photo_sort(PDO $pdo, int $postId, array $ids): void {
  $st = $pdo->prepare("UPDATE sb_photos SET sort_no = ? WHERE id = ? AND post_id = ?");
  foreach (array_values($ids) as $i => $id) $st->execute([$i + 1, (int)$id, $postId]);
}

/** 초안과 사진을 지운다. 홈페이지에 올라간 글은 그대로 남는다 */
function sb_delete(PDO $pdo, int $id): void {
  sb_raw($pdo, $id);
  foreach (sb_photos($pdo, $id) as $p) sb_photo_unlink($p);
  foreach (['sb_photos', 'sb_events'] as $t) $pdo->prepare("DELETE FROM {$t} WHERE post_id = ?")->execute([$id]);
  $pdo->prepare("DELETE FROM sb_posts WHERE id = ?")->execute([$id]);
}

/** 같은 글에 초안 · 등록이 겹쳐 돌지 않게 — 홈페이지에 같은 글이 두 번 만들어지거나 AI 비용이 두 번 나간다 */
function sb_locked(PDO $pdo, int $id, callable $fn) {
  $name = 'siteblog_' . $id;
  $st = $pdo->prepare("SELECT GET_LOCK(?, 0)");
  $st->execute([$name]);
  if ((int)$st->fetchColumn() !== 1) throw new Exception('이 글은 지금 초안을 만들거나 등록하는 중입니다. 잠시 뒤 다시 해 주세요.');
  try {
    return $fn();
  } finally {
    $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$name]);
  }
}

/* ── 홈페이지 ── */

/** 인증서 묶음이 있으면 검증하고, 없을 때만 sitecms · envlog 와 같은 규칙(윈도우 · envlog_ai_insecure_ssl)으로 끈다 */
function sb_ssl_opts(): array {
  if (!empty(sitehub_config()['envlog_ai_insecure_ssl'])) return [CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0];
  $ca = ini_get('curl.cainfo') ?: (ini_get('openssl.cafile') ?: '');
  if ($ca === '' && is_file(__DIR__ . '/../core/cacert.pem')) $ca = __DIR__ . '/../core/cacert.pem';
  if ($ca !== '' && is_file($ca)) return [CURLOPT_SSL_VERIFYPEER => true, CURLOPT_CAINFO => $ca];
  return PHP_OS_FAMILY === 'Windows' ? [CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0] : [];
}

function sb_home(string $act, array $data = [], int $timeout = 60): array {
  $secret = (string)sb_local('siteblog_api_secret', '');
  if (strlen($secret) < 32) throw new Exception('홈페이지 연결 비밀키가 없습니다 — config.local.php 의 siteblog_api_secret (siteblog/README.md).');
  $raw = json_encode(['act' => $act] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  $ts = (string)time();
  $ch = curl_init(sb_site_url() . '/blog_api.php');
  curl_setopt_array($ch, [
    CURLOPT_POST => true, CURLOPT_POSTFIELDS => $raw, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Expect:', "X-SB-Timestamp: {$ts}", 'X-SB-Signature: ' . hash_hmac('sha256', $ts . '.' . $raw, $secret)],
  ] + sb_ssl_opts());
  $res = curl_exec($ch);
  $err = curl_error($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  if ($res === false) throw new Exception('홈페이지에 연결하지 못했습니다: ' . $err);
  $j = json_decode((string)$res, true);
  if (!is_array($j)) throw new Exception("홈페이지가 알 수 없는 답을 했습니다 ({$http}) — " . sb_site_url() . '/blog_api.php 가 올라가 있는지 확인하세요.');
  if (!empty($j['conflict'])) throw new SbHomeConflict((string)$j['error']);
  if (empty($j['ok'])) throw new Exception('홈페이지: ' . (string)($j['error'] ?? "오류 {$http}"));
  return $j;
}

/** 영상 하나를 조각내 홈페이지에 올리고 주소를 받는다 */
function sb_home_video(string $file, string $name): string {
  $size = @filesize($file);
  $h = $size ? @fopen($file, 'rb') : false;
  if (!$h) throw new Exception('영상 파일을 읽지 못했습니다: ' . $name);
  $token = bin2hex(random_bytes(16));
  for ($off = 0; $off < $size; $off += SB_CHUNK) {
    sb_home('vchunk', ['token' => $token, 'offset' => $off, 'data' => base64_encode((string)fread($h, SB_CHUNK))], 120);
  }
  fclose($h);
  return (string)sb_home('vdone', ['token' => $token, 'bytes' => $size, 'sha1' => sha1_file($file)], 120)['url'];
}

/** 출력 중인 기존 글과 카테고리. 받을 때마다 var/siteblog/refs.json 에 남겨, 홈페이지가 잠깐 안 될 때 초안에 쓴다 */
function sb_refs(bool $allowCache): array {
  $file = sb_dir('') . 'refs.json';
  try {
    $j = sb_home('posts', [], 40);
    $out = ['at' => date('Y-m-d H:i'), 'posts' => $j['posts'], 'categories' => $j['categories']];
    @file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    return $out;
  } catch (Throwable $e) {
    $old = $allowCache && is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (!is_array($old) || empty($old['posts'])) throw $e;
    return $old + ['stale' => $e->getMessage()];
  }
}

/** 홈페이지에 등록하거나, 이미 등록한 글이면 고친다. 출력 여부는 건드리지 않는다(새 글은 출력안함) */
function sb_publish(PDO $pdo, array $me, int $id, int $ver, bool $force): void {
  sb_locked($pdo, $id, function () use ($pdo, $me, $id, $ver, $force) {
    $p = sb_raw($pdo, $id);
    if ((int)$p['ver'] !== $ver) throw new SbConflict('그사이 글이 바뀌었습니다. 다시 열어 확인해 주세요.');
    foreach (['title' => '제목', 'summary' => '요약', 'body' => '본문', 'category' => '카테고리', 'card_photo' => '썸네일 사진'] as $k => $label) {
      if (trim((string)$p[$k]) === '' || (string)$p[$k] === '0') throw new Exception("{$label}이(가) 비어 있습니다.");
    }
    if ($p['home_print']) sb_check_marks($p);

    $photos = array_column(sb_photos($pdo, $id), null, 'id');
    $need = array_unique(array_filter([...sb_body_photos((string)$p['body']), (int)$p['top_photo'], (int)$p['bottom_photo'], (int)$p['card_photo']]));
    foreach ($need as $pid) {   // 한 장 올릴 때마다 적어 둔다 — 도중에 끊겨도 다음에 이어서 올린다
      if (!isset($photos[$pid])) throw new Exception('본문에 쓴 사진 가운데 지워진 것이 있습니다.');
      if ($photos[$pid]['home_url'] !== '') continue;
      $bin = @file_get_contents(sb_dir('photos') . '/' . $photos[$pid]['file']);
      if ($bin === false) throw new Exception('사진 파일을 읽지 못했습니다: ' . $photos[$pid]['name']);
      $r = sb_home('upload', ['name' => $photos[$pid]['name'], 'data' => base64_encode($bin)], 90);
      $pdo->prepare("UPDATE sb_photos SET home_url = ?, home_eim = ? WHERE id = ?")->execute([$r['url'], (int)$r['eim_id'], $pid]);
      $photos[$pid]['home_url'] = $r['url'];
      $photos[$pid]['home_eim'] = (int)$r['eim_id'];
    }
    foreach ($photos as $pid => $ph) {   // 본문에 넣은 영상
      if ($ph['kind'] !== 'video' || $ph['home_vurl'] !== '' || !str_contains((string)$p['body'], "src=\"video:{$pid}\"")) continue;
      $photos[$pid]['home_vurl'] = sb_home_video(sb_dir('photos') . '/' . $ph['vfile'], $ph['name']);
      $pdo->prepare("UPDATE sb_photos SET home_vurl = ? WHERE id = ?")->execute([$photos[$pid]['home_vurl'], $pid]);
    }
    $card = (int)$p['card_eim'];
    $cardNote = '';
    $key = 'card800x500:' . $p['card_photo'] . ':' . sb_pos((string)$p['card_pos']) . ':' . $photos[$p['card_photo']]['file'];
    if ($p['card_key'] !== $key || !$card) {   // 사진을 바꾸었거나, 보정했거나, 자를 위치를 옮겼다
      [$x, $y] = explode(' ', sb_pos((string)$p['card_pos']));
      $c = sb_home('card', ['eim_id' => (int)$photos[$p['card_photo']]['home_eim'], 'x' => (int)$x, 'y' => (int)$y]);
      $card = (int)$c['eim_id'];
      if ((int)($c['w'] ?? 0) !== 800 || (int)($c['h'] ?? 0) !== 500) {   // 홈페이지의 blog_api.php 가 예전 판이다 — 다 된 것으로 적으면 새 판이 올라가도 다시 만들지 않는다
        $key = '';
        $cardNote = ' — 썸네일은 예전 크기입니다. 홈페이지의 blog_api.php 를 새 판으로 올린 뒤 다시 고쳐 주세요';
      }
      $pdo->prepare("UPDATE sb_posts SET card_key = ?, card_eim = ? WHERE id = ?")->execute([$key, $card, $id]);
    }
    foreach (['top', 'bottom'] as $w) {   // 배경은 고른 사진에서 1920×300 으로 잘라 만든다 — 사진 · 위치 · 보정이 바뀌었을 때만 다시
      $pid = (int)$p["{$w}_photo"];
      if (!$pid) continue;
      $key = '1920x300:' . $pid . ':' . sb_pos((string)$p["{$w}_pos"]) . ':' . $photos[$pid]['file'];   // 크기를 바꾸면 앞의 표시도 바꾼다 — 먼저 만든 것을 다시 만들게
      if ($p["{$w}_key"] === $key && $p["{$w}_bg"] !== '') continue;
      [$x, $y] = explode(' ', sb_pos((string)$p["{$w}_pos"]));
      $p["{$w}_bg"] = (string)sb_home('bg', ['eim_id' => (int)$photos[$pid]['home_eim'], 'x' => (int)$x, 'y' => (int)$y])['url'];
      $pdo->prepare("UPDATE sb_posts SET {$w}_key = ?, {$w}_bg = ? WHERE id = ?")->execute([$key, $p["{$w}_bg"], $id]);
    }
    $data = ['category' => (int)$p['category'], 'date' => $p['post_date'], 'title' => $p['title'], 'summary' => $p['summary'], 'eim_id' => $card,
             'contents' => sb_compile($p, fn($pid) => (string)($photos[$pid]['home_url'] ?? ''), fn($pid) => (string)($photos[$pid]['home_vurl'] ?? ''))];
    $r = $p['home_id'] ? sb_home('update', ['id' => (int)$p['home_id'], 'expect' => $force ? '' : $p['home_hash']] + $data) : sb_home('create', $data);
    $pdo->prepare("UPDATE sb_posts SET home_id = ?, home_print = ?, home_hash = ?, home_ver = ?, home_at = NOW() WHERE id = ?")
        ->execute([(int)$r['id'], (int)$r['print_yn'], $r['hash'], $ver, $id]);
    sb_event($pdo, $id, $me, ($p['home_id'] ? '홈페이지 글을 고쳤습니다' . ($force ? ' (홈페이지에서 직접 고친 내용을 덮음)' : '') : "홈페이지에 등록했습니다 (출력안함 · 글번호 {$r['id']})") . $cardNote);
  });
}

/** AI 가 메모에 없어서 비워 둔 [확인: …] 표시가 남은 채로 공개되지 않게 */
function sb_check_marks(array $p): void {
  if (preg_match('/\[\s*확인/u', $p['title'] . $p['subtitle'] . $p['summary'] . strip_tags((string)$p['body']))) throw new Exception('본문에 [확인] 표시가 남아 있습니다 — 채우거나 지운 뒤에 공개해 주세요.');
}

function sb_print(PDO $pdo, array $me, int $id, bool $on): void {
  sb_locked($pdo, $id, function () use ($pdo, $me, $id, $on) {
    $p = sb_raw($pdo, $id);
    if (!$p['home_id']) throw new Exception('먼저 홈페이지에 등록해 주세요.');
    if ($on) {
      if ((int)$p['ver'] !== (int)$p['home_ver']) throw new Exception('아직 홈페이지에 올리지 않은 수정이 있습니다 — 먼저 올려 주세요.');
      sb_check_marks($p);
    }
    $r = sb_home('print', ['id' => (int)$p['home_id'], 'print_yn' => $on ? 1 : 0]);
    $pdo->prepare("UPDATE sb_posts SET home_print = ? WHERE id = ?")->execute([(int)$r['print_yn'], $id]);
    sb_event($pdo, $id, $me, $on ? '홈페이지에 출력했습니다' : '출력을 껐습니다');
  });
}
