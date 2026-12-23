<?php
/**
 * SiteBlog AI 초안 — 주제 · 메모 · 사진을 받아, 홈페이지에 출력 중인 기존 블로그 글 전부의 문체와 HTML 관행대로 글을 쓴다.
 * Anthropic Messages API 를 sitequote · sitecms 와 같은 방식(개인 키 → 회사 공용 키)으로 직접 부른다.
 * 기존 글은 system 의 뒤쪽 블록에 넣고 캐시한다 — 5분 안에 다시 만들면 그 부분은 캐시 값으로 계산된다.
 *
 * 초안이 있는 글에는 수정 요청을 보낼 수 있다 — 지금의 글과 요청을 같은 규칙 · 같은 기존 글과 함께 보내 글 전체를 다시 받는다.
 * 톤 바꿔 쓰기도 같은 길이다 — 지금의 글을 고른 톤으로 다시 쓰게 하고, 바꾸기 전의 글은 제 톤의 자리(sb_posts.tones)에 남겨 톤마다 볼 수 있게 한다.
 * 수정 요청은 user 쪽에만 들어가 system(규칙 + 기존 글)이 초안 때와 같다. 그래서 5분 안의 수정은 캐시를 그대로 쓴다.
 *
 * 사진과 메모가 API 로 나간다. 결과는 초안일 뿐이고 등록 · 출력은 사람이 한다.
 */

const SB_AI_URL = 'https://api.anthropic.com/v1/messages';
const SB_AI_MODELS = [   // 첫 번째가 기본. config siteblog_ai_model 로 바꾼다
  'claude-sonnet-5-6' => 'Sonnet 5.6 — 기본 · 품질과 속도의 균형',
  'claude-opus-5-6'   => 'Opus 5.6 — 가장 꼼꼼함 · 느리고 비용이 큼',
  'claude-haiku-5-5'  => 'Haiku 5.5 — 빠르고 저렴',
];
const SB_AI_MAX_TOKENS = 32000;       // 생각 + 답. 생각을 끌 수 없는 모델이라 넉넉히 둔다
const SB_AI_TIMEOUT = 420;            // 초. api.php 의 set_time_limit 은 이보다 길게
const SB_AI_BEAT = 10;                // 초. 기다리는 동안 이 간격으로 $beat — nginx fastcgi_read_timeout(기본 60초)에 끊기지 않게
const SB_AI_REF_CHARS = 280000;       // 참고 글 합계 상한(글자) — 모델 입력 한도 안에 들게. 넘으면 오래된 글부터 뺀다 (2026-12 기준 46건 약 16만 자)
const SB_AI_BEGIN = '=====BODY-BEGIN=====';
const SB_AI_END = '=====BODY-END=====';

/** [키, 어디서 왔나(user|config|'')] */
function sb_ai_key(array $me): array {
  $k = !empty($me['anthropic_key_enc']) ? (string)dec_token($me['anthropic_key_enc']) : '';
  if ($k !== '') return [$k, 'user'];
  $k = (string)(sitehub_config()['anthropic_api_key'] ?? '');
  return $k !== '' ? [$k, 'config'] : ['', ''];
}

function sb_ai_model(): string {
  $m = trim((string)sb_local('siteblog_ai_model', ''));
  return $m !== '' ? $m : array_key_first(SB_AI_MODELS);
}

function sb_ai_models(): array {
  $all = SB_AI_MODELS;
  if (!isset($all[sb_ai_model()])) $all = [sb_ai_model() => sb_ai_model() . ' — 설정(config.local.php)의 모델'] + $all;
  return $all;
}

/** 기존 글 HTML 에서 문체 · 구조와 관계없는 것(주석 · 배경 CSS · 사진 주소)만 뺀다. 클래스와 스타일은 남긴다 */
function sb_ai_slim(string $html): string {
  $html = preg_replace(['#<style\b.*?</style>#is', '/<!--.*?-->/s', '#<video\b.*?</video>#is'], ['', '', '[동영상]'], $html) ?? $html;
  $html = preg_replace('/\s+(?:src|alt|id|width|height|title|onclick)\s*=\s*(?:"[^"]*"|\'[^\']*\')/i', '', $html) ?? $html;
  return trim(preg_replace('/\s+/u', ' ', $html) ?? $html);
}

/** [참고 글 묶음, 쓴 건수, 전체 건수] — 새 글부터 */
function sb_ai_refs_text(array $posts): array {
  $t = '';
  $n = 0;
  foreach ($posts as $p) {
    $one = "<post date=\"{$p['date']}\" category=\"{$p['cate']}\">\n제목: {$p['title']}\n요약: {$p['summary']}\n" . sb_ai_slim((string)$p['contents']) . "\n</post>\n";
    if ($n > 0 && mb_strlen($t) + mb_strlen($one) > SB_AI_REF_CHARS) break;
    $t .= $one;
    $n++;
  }
  return [$t, $n, count($posts)];
}

function sb_ai_rules(): string {
  return <<<'TXT'
너는 (주)블루소프트(충북 청주의 웹 에이전시) 홈페이지 블로그 'Blue Log' 의 필자다. 직원이 준 주제 · 메모 · 사진으로 새 글의 초안을 쓴다.
뒤에 붙은 <posts> 는 지금까지 홈페이지에 실린 글 전부다(새 글부터). 이 글들과 나란히 놓았을 때 같은 필자가 쓴 것처럼 보여야 한다.

# 문체
- <posts> 의 문체를 따른다: 회사 동료의 일상을 옆에서 들려주는 말투, 짧은 문장, 줄바꿈이 잦은 문단, 가벼운 농담과 감탄. 연도가 가까운 글일수록 더 닮게 쓴다.
- 이모티콘 · 카오모지 · 느낌표는 기존 글만큼만 쓴다. 이모지(그림 문자)는 홈페이지 DB 에 저장되지 않으니 쓰지 않는다. 기존 글처럼 글자로 된 것만 쓴다.
- 기존 글의 문장을 그대로 옮기지 않는다. 문체만 닮게 하고 이번 일을 새로 쓴다.
- 광고 문구, 보고서 말투, "~에 대해 알아보겠습니다" 같은 AI 상투어를 쓰지 않는다.

# 사실
- 날짜 · 장소 · 이름 · 숫자 · 있었던 일은 주제와 메모, 그리고 사진에 분명히 보이는 것만 쓴다. 지어내지 않는다.
- 글에 꼭 필요한데 모르는 것은 [확인: 무엇] 으로 남긴다. 많아도 세 개를 넘기지 말고, 없이도 되는 것은 아예 쓰지 않는다.
- 사진 속 사람이 누구인지 얼굴로 짐작하지 않는다. 이름은 메모가 어느 사진의 누구인지 알려 준 경우에만 쓴다. 외모를 평가하지 않는다.

# 사진
- 사진은 붙인 순서대로 1번부터다. 대체로 있었던 일의 순서다. 내용의 흐름에 맞춰 본문에 넣는다.
- 붙인 사진은 모두 정확히 한 번씩 쓴다. 거의 같은 장면이거나 심하게 흔들린 것은 빼도 되고, 뺐으면 NOTES 에 번호와 까닭을 적는다.
- 사진 옆이나 아래의 글은 그 사진에 실제로 보이는 것과 맞아야 한다.
- "영상의 한 장면" 이라고 적힌 번호는 영상이다. 사진과 똑같이 <img src="photo:번호"> 로 넣으면 시스템이 그 자리에 영상을 넣는다. 너는 한 장면만 보았으니, 영상 속에서 벌어진 일을 그 장면과 메모 이상으로 단정하지 않는다. 영상은 .row 의 한 칸에 넣으면 보기 좋다.

# 본문 HTML
- 상단(카테고리 · 날짜 · 제목 · 부제)과 하단 배경은 시스템이 만든다. BODY 에는 그 사이의 구획만 쓴다. <style>, .wrap, .blog-detail-top, .bottom, 제목을 쓰지 않는다.
- 최근 글의 구성을 따른다. 구획은 흰 바탕 <div class="inner">…</div> 와 회색 바탕 <div class="bg_gray"><div class="inner">…</div></div> 를 장면이 바뀔 때마다 번갈아 놓는다. 보통 3~5개.
- 흰 구획은 <p class="gap50"></p> (또는 최근 글처럼 gap60)로 시작하고 끝낸다. 회색 구획은 위아래 여백이 이미 있으므로 넣지 않는다.
- 간격은 빈 문단으로 준다: <p class="gap10"></p> <p class="gap30"></p> <p class="gap50"></p> <p class="gap60"></p>. 어느 것을 어디에 쓰는지는 가장 최근 글을 따른다.
- 강조 문장은 <p class="txt-26"> (장면의 첫 줄), <p class="txt-22"> (그다음 강조). 보통 문장은 클래스 없는 <p>. 문단 안의 일부만 키울 때는 <span class="txt-22">. 줄바꿈은 <br>.
- 사진 한 장을 크게: <p><img src="photo:3" alt="사진에 보이는 것을 짧게"></p>
- 나란히: <div class="row"><p class="col-md-6">글이나 사진</p><p class="col-md-6"><img src="photo:4" alt="…"></p></div>. 두 칸의 합은 12 (6+6, 5+7, 4+8, 3+9). 글이 오른쪽 칸이면 그 칸에 style="padding-left:20px", 왼쪽 칸이면 style="padding-right:20px".
- 세로로 긴 사진은 크게 넣으면 화면을 다 차지하므로 반드시 .row 의 한 칸에 넣는다. 가로 사진도 두 장씩 나란히 놓으면 좋다.
- p 안에 p 나 div 를 넣지 않는다. 이 밖의 태그 · 클래스 · 스타일은 지워진다.

# 출력
아래 형식 그대로, 다른 말 없이.
TITLE: 글 제목 (35자 안)
SUBTITLE: 상단 배경 위에 놓이는 부제 한 문장 (60자 안)
SUMMARY: 목록 카드의 요약 (공백 포함 60자 안 — 넘으면 카드에서 잘린다)
TOP: 상단 배경으로 쓸 사진 번호 (가로로 넓고 얼굴이 가운데에 크게 없는 풍경 · 전경)
BOTTOM: 하단 배경으로 쓸 사진 번호 (가로로 넓게 잘라도 되는 것. TOP 과 다른 사진)
CARD: 목록 카드로 쓸 사진 번호 (글을 가장 잘 보여 주는 것)
NOTES: 쓴 사람에게 알릴 것 — 비워 둔 사실, 뺀 사진과 까닭. 없으면 "없음"
=====BODY-BEGIN=====
(본문 HTML)
=====BODY-END=====
TXT;
}

/** 지금의 글을 AI 가 쓰는 형식 그대로 — 사진 · 영상 id 를 번호로 되돌린다 */
function sb_ai_current(array $p, array $photos): string {
  $no = array_flip(array_map(fn($x) => (int)$x['id'], array_values($photos)));
  $n = fn($id) => isset($no[(int)$id]) ? $no[(int)$id] + 1 : 0;
  // 사진부터 — 영상을 먼저 <img src="photo:번호"> 로 바꾸면 그 번호가 id 로 읽혀 한 번 더 바뀐다
  $body = preg_replace_callback('/\bsrc="photo:(\d+)"/', fn($m) => 'src="photo:' . $n($m[1]) . '"', (string)$p['body']);
  $body = preg_replace_callback('#<video\b[^>]*\bsrc="video:(\d+)"[^>]*>\s*</video>#', fn($m) => $n($m[1]) ? '<img src="photo:' . $n($m[1]) . '" alt="영상">' : '', $body);
  return "TITLE: {$p['title']}\nSUBTITLE: " . str_replace("\n", ' ', (string)$p['subtitle']) . "\nSUMMARY: {$p['summary']}\nTOP: {$n($p['top_photo'])}\nBOTTOM: {$n($p['bottom_photo'])}\nCARD: {$n($p['card_photo'])}\n"
       . SB_AI_BEGIN . "\n{$body}\n" . SB_AI_END;
}

/** 요청 본문. $photos: sb_photos 의 행, $request: 수정 요청(빈값이면 새 초안) */
function sb_ai_request(array $p, array $photos, array $refs, string $model, string $request = ''): array {
  [$text, $used, $total] = sb_ai_refs_text($refs['posts']);
  $content = [];
  foreach (array_values($photos) as $i => $ph) {
    $bin = @file_get_contents(sb_dir('photos') . '/' . $ph['small']);
    if ($bin === false) throw new Exception('사진 파일을 읽지 못했습니다: ' . $ph['name']);
    $shape = $ph['h'] > $ph['w'] * 1.05 ? '세로' : '가로';
    $what = $ph['kind'] === 'video' ? "영상의 한 장면 — 영상 길이 {$ph['dur']}초, {$shape}" : "{$shape}, {$ph['w']}×{$ph['h']}";
    $content[] = ['type' => 'text', 'text' => '사진 ' . ($i + 1) . " ({$what})"];
    $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode($bin)]];
  }
  $tone = SB_TONES[$p['tone']] ?? SB_TONES[array_key_first(SB_TONES)];
  $content[] = ['type' => 'text', 'text' => "주제: {$p['topic']}\n카테고리: {$p['cate_name']}\n글 날짜: {$p['post_date']}\n"
    . "글쓰기 톤: {$tone[1]} (말투는 이 톤이 규칙의 '문체' 보다 먼저다. 구획 · 간격 · 사진 배치 같은 HTML 구성은 톤과 관계없이 기존 글을 따른다.)\n\n[메모]\n" . (trim((string)$p['memo']) !== '' ? $p['memo'] : '(없음)')
    . ($request === '' ? "\n\n위 사진 " . count($photos) . '장과 메모로 새 글을 정해진 형식으로 써라.'
       : "\n\n[지금의 글 — 사람이 이미 고친 곳이 있다]\n" . sb_ai_current($p, $photos) . "\n\n[수정 요청]\n{$request}\n\n"
       . "지금의 글을 수정 요청대로 고쳐, 정해진 형식으로 글 전체를 다시 출력하라. 요청과 관계없는 문장 · 구획 · 사진 자리 · TOP · BOTTOM · CARD 는 글자 하나 바꾸지 말고 그대로 둔다. "
       . "문체 · 사실 · 사진 · HTML 규칙은 그대로 지킨다. 요청이 규칙과 부딪치면(메모에 없는 사실을 지어 달라는 등) 그 부분은 하지 말고 NOTES 에 까닭을 적는다. NOTES 의 첫 줄에는 무엇을 고쳤는지 한 문장으로 적는다.")];
  $body = [
    'model' => $model, 'max_tokens' => SB_AI_MAX_TOKENS,
    'system' => [
      ['type' => 'text', 'text' => sb_ai_rules()],
      ['type' => 'text', 'text' => "<posts>\n{$text}</posts>", 'cache_control' => ['type' => 'ephemeral']],
    ],
    'messages' => [['role' => 'user', 'content' => $content]],
  ];
  $effort = (string)sb_local('siteblog_ai_effort', '');
  if (in_array($effort, ['low', 'medium', 'high'], true)) $body['output_config'] = ['effort' => $effort];
  return [$body, $used, $total];
}

/** AI 의 답 → 저장할 칸. $ids: 사진 번호(1부터) 순서의 sb_photos.id, $videos: 그 가운데 영상 [id => vmode] */
function sb_ai_parse(string $text, array $ids, array $videos = []): array {
  $text = str_replace("\r\n", "\n", $text);
  $b = strpos($text, SB_AI_BEGIN);
  $e = strrpos($text, SB_AI_END);
  if ($b === false || $e === false || $e < $b) throw new Exception('AI 의 답이 정한 형식이 아닙니다 — 다시 시도해 주세요.');
  $head = substr($text, 0, $b);
  $get = function (string $k) use ($head) {
    return preg_match('/^' . $k . ':[ \t]*(.*?)(?=^\s*(?:TITLE|SUBTITLE|SUMMARY|TOP|BOTTOM|CARD|NOTES):|\z)/msu', $head, $m) ? trim($m[1]) : '';
  };
  $photo = fn(string $k) => $ids[(int)preg_replace('/\D/', '', $get($k)) - 1] ?? 0;
  $body = substr($text, $b + strlen(SB_AI_BEGIN), $e - $b - strlen(SB_AI_BEGIN));
  $seen = [];
  $notes = [];
  // 번호 → id. 없는 번호와 두 번째로 나온 사진은 뺀다
  $body = preg_replace_callback('/<img\b[^>]*>/i', function ($m) use ($ids, $videos, &$seen) {
    if (!preg_match('/photo:\s*(\d+)/', $m[0], $n) || !isset($ids[(int)$n[1] - 1]) || isset($seen[(int)$n[1]])) return '';
    $seen[(int)$n[1]] = true;
    $id = $ids[(int)$n[1] - 1];
    return isset($videos[$id]) ? "<video src=\"video:{$id}\"></video>" : preg_replace('/photo:\s*\d+/', 'photo:' . $id, $m[0]);
  }, $body);
  $body = sb_clean_body(preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $body), $ids, $videos);
  $title = $get('TITLE');
  if ($title === '' || trim(strip_tags($body)) === '') throw new Exception('AI 의 답에 제목이나 본문이 없습니다 — 다시 시도해 주세요.');
  $left = array_diff(range(1, count($ids)), array_keys($seen));
  if ($ids && $left) $notes[] = '본문에 넣지 않은 사진: ' . implode(', ', $left) . '번';
  $n = $get('NOTES');
  if ($n !== '' && !preg_match('/^없음\.?$/u', $n)) foreach (preg_split('/\n+/', $n) as $l) if (trim($l, " -•\t") !== '') $notes[] = trim($l, " -•\t");
  return [
    'title' => mb_substr($title, 0, 200), 'subtitle' => mb_substr($get('SUBTITLE'), 0, 300), 'summary' => mb_substr(preg_replace('/\s+/u', ' ', $get('SUMMARY')), 0, 300),
    'body' => $body, 'top_photo' => $photo('TOP'), 'bottom_photo' => $photo('BOTTOM'), 'card_photo' => $photo('CARD') ?: ($ids[0] ?? 0), 'notes' => $notes,
  ];
}

/**
 * 저장된 글의 주제 · 메모 · 사진으로 초안을 만들어 그 글에 바로 저장한다(창을 닫아도 남게).
 * $request 가 있으면 새로 쓰지 않고 지금의 글을 그 요청대로 고친다. 바꾸기 직전의 글은 undo 에 남긴다.
 * $tone 은 쓸 톤. $retone 이 참이면 지금의 글을 그 톤으로 바꿔 쓰고(바꾸기 전 글은 제 톤의 자리에 보관), 아니면 새 초안을 그 톤으로 쓴다.
 */
function sb_ai_draft(PDO $pdo, array $me, int $id, int $ver, string $want, ?callable $beat = null, string $request = '', string $tone = '', bool $retone = false): void {
  $request = $retone ? '' : mb_substr(trim($request), 0, 2000);
  sb_locked($pdo, $id, function () use ($pdo, $me, $id, $ver, $want, $beat, $request, $tone, $retone) {
    [$key, $src] = sb_ai_key($me);
    if ($key === '') throw new Exception('Anthropic API 키가 없습니다 — config.local.php 의 anthropic_api_key 를 넣거나 EnvLog 의 AI 상자에서 개인 키를 등록해 주세요.');
    $p = sb_raw($pdo, $id);
    if ((int)$p['ver'] !== $ver) throw new SbConflict('그사이 글이 바뀌었습니다. 다시 열어 확인해 주세요.');
    if ($p['topic'] === '') throw new Exception('주제를 적어 주세요.');
    if (($request !== '' || $retone) && trim((string)$p['body']) === '') throw new Exception('먼저 초안을 만들어 주세요.');
    $from = $p['tone'];
    $kept = null;
    if ($retone) {
      if (!isset(SB_TONES[$tone])) throw new Exception('요청 형식이 올바르지 않습니다.');
      $kept = json_decode((string)$p['tones'], true) ?: [];
      if ($tone !== $from) $kept[$from] = sb_tone_pack($p);
      unset($kept[$tone]);
      $request = "글 전체의 말투를 위 ‘글쓰기 톤’으로 바꿔 다시 써 줘. 있었던 일 · 사실 · 이름 · 구획의 순서 · 사진 자리 · TOP · BOTTOM · CARD 는 그대로 두고, 본문 문장의 말투와 제목 · 부제 · 요약의 어조만 그 톤에 맞게 바꾼다.";
    }
    if (($retone || $request === '') && isset(SB_TONES[$tone])) $p['tone'] = $tone;   // 새 초안 · 톤 바꿔 쓰기는 고른 톤으로, 수정 요청은 지금 글의 톤 그대로
    $photos = sb_photos($pdo, $id);
    if (!$photos) throw new Exception('사진이나 영상을 하나 이상 붙여 주세요.');
    $refs = sb_refs(true);
    if (!$refs['posts']) throw new Exception('홈페이지에 출력 중인 글이 없어 문체를 참고할 수 없습니다.');
    $model = isset(sb_ai_models()[$want]) ? $want : sb_ai_model();
    $toneName = explode(' — ', (SB_TONES[$p['tone']] ?? SB_TONES['blue'])[0])[0];
    [$body, $used, $total] = sb_ai_request($p, $photos, $refs, $model, $request);
    $t0 = microtime(true);
    $j = sb_ai_call($body, $key, $src, $beat);
    $text = '';
    foreach ($j['content'] ?? [] as $blk) if (($blk['type'] ?? '') === 'text') $text .= $blk['text'];
    $u = $j['usage'] ?? [];
    $usage = ['in' => (int)($u['input_tokens'] ?? 0), 'cache_write' => (int)($u['cache_creation_input_tokens'] ?? 0), 'cache_read' => (int)($u['cache_read_input_tokens'] ?? 0), 'out' => (int)($u['output_tokens'] ?? 0)];
    try {
      $d = sb_ai_parse($text, ...sb_media($pdo, $id));
    } catch (Throwable $e) {
      error_log("[siteblog] AI 답을 읽지 못함: " . mb_strimwidth($text, 0, 300, '…'));
      throw $e;
    }
    $notes = $d['notes'];
    unset($d['notes']);
    if (!empty($refs['stale'])) $notes[] = "홈페이지에 연결하지 못해 {$refs['at']} 에 받아 둔 기존 글로 썼습니다";
    if ($used < $total) $notes[] = "기존 글이 많아 최근 {$used}건만 참고했습니다 (전체 {$total}건)";
    $d['tone'] = $p['tone'];
    if ($kept !== null) $d['tones'] = json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($request === '') $d += ['card_pos' => '50 50', 'top_pos' => '50 50', 'bottom_pos' => '50 50'];   // 새로 고른 사진이니 위치도 가운데부터
    if (trim((string)$p['body']) !== '') {
      $d['undo'] = json_encode(array_intersect_key($p, array_flip(['title', 'subtitle', 'summary', 'body', 'top_photo', 'bottom_photo', 'card_photo', 'card_pos', 'top_pos', 'bottom_pos', 'ai'])) + ['tone' => $from], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $d['ai'] = json_encode(['at' => date('Y-m-d H:i'), 'model' => $model, 'request' => $retone ? '' : $request, 'retone' => $retone, 'tone' => $toneName, 'refs' => $used, 'refs_total' => $total, 'seconds' => (int)round(microtime(true) - $t0), 'notes' => $notes] + $usage, JSON_UNESCAPED_UNICODE);
    sb_update($pdo, $id, $ver, $d);
    sb_event($pdo, $id, $me, $retone ? "지금의 글을 ‘{$toneName}’으로 바꿔 썼습니다" : ($request !== '' ? 'AI 에게 수정을 요청했습니다: ' . mb_strimwidth(preg_replace('/\s+/u', ' ', $request), 0, 300, '…')
      : "AI 초안을 만들었습니다 ({$model} · {$toneName} · 기존 글 {$used}건 참고 · 사진 " . count($photos) . '장)'));
  });
}

function sb_ai_call(array $body, string $key, string $src, ?callable $beat): array {
  $ch = curl_init((string)sb_local('siteblog_ai_url', SB_AI_URL));
  curl_setopt_array($ch, [
    CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['content-type: application/json', 'Expect:', 'x-api-key: ' . $key, 'anthropic-version: 2023-06-01'],
    CURLOPT_TIMEOUT => SB_AI_TIMEOUT, CURLOPT_CONNECTTIMEOUT => 15,
  ] + sb_ssl_opts());
  if ($beat) {
    $last = time();
    curl_setopt($ch, CURLOPT_NOPROGRESS, false);
    curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function () use (&$last, $beat) {
      if (time() - $last >= SB_AI_BEAT) { $last = time(); $beat(); }
      return 0;
    });
  }
  $res = curl_exec($ch);
  $err = curl_error($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  if ($res === false) throw new Exception('Anthropic API 연결 실패: ' . $err);
  $j = json_decode((string)$res, true);
  if ($http >= 400 || !is_array($j)) {
    $msg = (string)($j['error']['message'] ?? mb_strimwidth((string)$res, 0, 200, '…'));
    error_log("[siteblog] AI {$http}: {$msg}");
    $where = $src === 'user' ? 'EnvLog AI 상자의 개인 키' : 'config.local.php 의 anthropic_api_key';
    $hint = match (true) {
      $http === 401 || $http === 403 => " — {$where}를 확인하세요.",
      $http === 404 => ' — 모델 이름(siteblog_ai_model)을 확인하세요.',
      $http === 413 => ' — 사진 수를 줄여 주세요.',
      $http === 429 || $http >= 500 => ' — 잠시 뒤 다시 해 주세요.',
      stripos($msg, 'credit balance') !== false => ' — Anthropic 콘솔에서 크레딧을 충전해야 합니다.',
      default => '',
    };
    throw new Exception("Anthropic API 오류({$http}): {$msg}{$hint}");
  }
  $stop = (string)($j['stop_reason'] ?? '');
  if ($stop === 'max_tokens') throw new Exception('AI 의 답이 길이 상한에서 잘렸습니다 — 다시 시도해 주세요.');
  if ($stop === 'refusal') throw new Exception('AI 가 이 요청에는 답하지 않았습니다 — 주제 · 메모 · 사진을 확인해 주세요.');
  return $j;
}
