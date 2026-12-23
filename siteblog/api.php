<?php
/**
 * SiteBlog API (포털 로그인 필요, 아니면 401). 쓰기는 POST JSON {action}, 사진 올리기만 multipart.
 *   GET  ?all=1            → 글 목록 + 모델 · 틀 · 연결 설정
 *   GET  ?home=1           → 홈페이지에 연결해 카테고리와 기존 글 수를 받는다
 *   GET  ?post=<id>        → 한 건 + 사진 + 기록
 *   GET  ?photo=<id>[&s=1|&o=1] → 사진 파일 (s=1 작은 것 · o=1 보정 전 원본). 영상이면 그 한 장면
 *   GET  ?video=<id>       → 영상 파일 (Range 요청을 받는다)
 *   POST {action:save, id?, ver, …}      저장 (id 없으면 새 글)
 *   POST multipart {action:photo_add, post, name, full, small}   X-SB: 1 머리글 필요.  영상이면 token · dur 를 더한다(full · small 은 한 장면)
 *   POST multipart {action:photo_replace, id, mode(edit|reset|swap), name, full, small, edit}   사진을 같은 자리에서 보정 · 원본으로 · 교체
 *   POST multipart {action:video_chunk, post, token, offset, chunk}   영상을 1MB 씩 — 다 올린 뒤 photo_add
 *   POST {action:video_mode, id, mode}   영상을 보여 주는 방식 loop | controls
 *   POST {action:photo_delete, id} · {action:photo_sort, post, ids[]}
 *   POST {action:draft, id, ver, model, request?}  AI 초안 — 1~3분. 기다리는 동안 공백을 흘리므로 늘 200 이고 성패는 본문의 ok.
 *                                        request(수정 요청)가 있으면 새로 쓰지 않고 지금의 글을 그 요청대로 고친다
 *                                        tone(쓸 톤) · retone(참이면 지금의 글을 그 톤으로 바꿔 쓰고, 바꾸기 전 글은 제 톤으로 남긴다)
 *   POST {action:tone_view, id, ver, tone}   다른 톤으로 써 둔 글을 꺼내 보인다 (AI 를 부르지 않는다)
 *   POST {action:undo, id, ver}          AI 가 바꾸기 직전의 글로 되돌린다 (한 번)
 *   POST {action:publish, id, ver, force?}   (등록 계정) 홈페이지에 등록 · 수정.  홈페이지에서 직접 고친 글이면 409 home_conflict
 *   POST {action:print, id, on}              (등록 계정) 홈페이지 출력 켜기 · 끄기
 *   POST {action:delete, id}                 초안과 사진 지우기 (홈페이지 글은 그대로)
 */
require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/ai_lib.php';

function sb_out(array $o, int $status = 200): void {
  http_response_code($status);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

/** 파일을 내보낸다. 영상은 브라우저가 Range 로 나눠 받는다(없으면 앞뒤로 옮겨 볼 수 없다) */
function sb_send(string $f, string $type): void {
  $size = filesize($f);
  $start = 0;
  $end = $size - 1;
  if (preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
    if ($m[1] === '') $start = max(0, $size - (int)$m[2]);
    else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
    if ($start > $end) { http_response_code(416); header("Content-Range: bytes */{$size}"); exit; }
    http_response_code(206);
    header("Content-Range: bytes {$start}-{$end}/{$size}");
  }
  while (ob_get_level()) ob_end_clean();
  header('Content-Type: ' . $type);
  header('Content-Length: ' . ($end - $start + 1));
  header('Accept-Ranges: bytes');
  header('Cache-Control: private, max-age=86400');
  header('X-Content-Type-Options: nosniff');
  $h = fopen($f, 'rb');
  fseek($h, $start);
  for ($left = $end - $start + 1; $left > 0 && !feof($h) && !connection_aborted(); $left -= strlen($buf)) {
    echo $buf = fread($h, min(262144, $left));
    flush();
  }
  exit;
}

$me = current_portal_user();
if (!$me) sb_out(['ok' => false, 'error' => '로그인이 필요합니다'], 401);
sitehub_session_release();
$canPublish = sb_can_publish($me);

try {
  $pdo = sb_db();

  if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['all'])) {
      sb_out(['ok' => true, 'posts' => sb_list($pdo), 'site' => sb_site_url(), 'shell' => sb_shell(), 'months' => SB_MONTHS, 'max_photos' => SB_MAX_PHOTOS,
              'tones' => array_map(fn($t) => $t[0], SB_TONES), 'max_video' => SB_MAX_VIDEO, 'chunk' => SB_CHUNK, 'models' => sb_ai_models(), 'model' => sb_ai_model(), 'ai_ready' => sb_ai_key($me)[0] !== '', 'can_publish' => $canPublish,
              'secret_ready' => strlen((string)sb_local('siteblog_api_secret', '')) >= 32]);
    }
    if (isset($_GET['home'])) {
      $r = sb_refs(false);
      sb_out(['ok' => true, 'categories' => $r['categories'], 'count' => count($r['posts'])]);
    }
    if (isset($_GET['post'])) sb_out(sb_one($pdo, (int)$_GET['post']));
    if (isset($_GET['photo'])) {
      $p = sb_photo_get($pdo, (int)$_GET['photo']);
      $f = sb_dir('photos') . '/' . basename($p[!empty($_GET['s']) ? 'small' : (!empty($_GET['o']) && $p['orig'] !== '' ? 'orig' : 'file')]);
      if (!is_file($f)) sb_out(['ok' => false, 'error' => '사진 파일이 없습니다'], 404);
      sb_send($f, 'image/jpeg');
    }
    if (isset($_GET['video'])) {
      $p = sb_photo_get($pdo, (int)$_GET['video']);
      $f = sb_dir('photos') . '/' . basename((string)$p['vfile']);
      if ($p['kind'] !== 'video' || !is_file($f)) sb_out(['ok' => false, 'error' => '영상 파일이 없습니다'], 404);
      sb_send($f, 'video/mp4');
    }
    throw new Exception('알 수 없는 요청입니다.');
  }

  // 다른 사이트의 폼이 로그인한 사람 몰래 보내지 못하게 — 폼은 application/json 도, 따로 만든 머리글도 붙일 수 없다
  $type = (string)($_SERVER['CONTENT_TYPE'] ?? '');
  if (stripos($type, 'multipart/form-data') === 0 && !empty($_SERVER['HTTP_X_SB'])) {
    if (!$_POST) throw new Exception('파일이 너무 커서 서버가 받지 못했습니다 (php.ini 의 post_max_size).');
    $in = $_POST;
  } elseif (stripos($type, 'application/json') === 0) {
    $in = json_decode((string)file_get_contents('php://input'), true);
  } else {
    sb_out(['ok' => false, 'error' => '요청 형식이 올바르지 않습니다.'], 415);
  }
  if (!is_array($in)) throw new Exception('요청 형식이 올바르지 않습니다.');
  $id = (int)($in['id'] ?? 0);
  $needPublish = function () use ($canPublish) {
    if (!$canPublish) sb_out(['ok' => false, 'error' => '홈페이지 등록 · 출력은 지정된 계정만 할 수 있습니다.'], 403);
  };

  switch ((string)($in['action'] ?? '')) {
    case 'save':
      sb_out(sb_one($pdo, sb_save($pdo, $me, $in)));
    case 'photo_add':
      $video = isset($in['token']) ? ['token' => (string)$in['token'], 'dur' => (float)($in['dur'] ?? 0)] : null;
      $pid = sb_photo_add($pdo, (int)($in['post'] ?? 0), (string)($in['name'] ?? ''), $_FILES['full'] ?? null, $_FILES['small'] ?? null, $video);
      sb_out(sb_one($pdo, (int)$in['post']) + ['added' => $pid]);
    case 'photo_replace':
      sb_out(sb_one($pdo, sb_photo_replace($pdo, $id, (string)($in['mode'] ?? ''), (string)($in['name'] ?? ''), $_FILES['full'] ?? null, $_FILES['small'] ?? null, (string)($in['edit'] ?? ''))));
    case 'video_chunk':
      sb_out(['ok' => true, 'have' => sb_video_chunk($pdo, (int)($in['post'] ?? 0), (string)($in['token'] ?? ''), (int)($in['offset'] ?? -1), $_FILES['chunk'] ?? null)]);
    case 'video_mode':
      sb_out(sb_one($pdo, sb_video_mode($pdo, $id, (string)($in['mode'] ?? ''))));
    case 'photo_delete':
      sb_out(sb_one($pdo, sb_photo_delete($pdo, $id)));
    case 'photo_sort':
      sb_photo_sort($pdo, (int)($in['post'] ?? 0), (array)($in['ids'] ?? []));
      sb_out(sb_one($pdo, (int)($in['post'] ?? 0)));
    case 'draft':
      set_time_limit(SB_AI_TIMEOUT + 60);
      ignore_user_abort(true);   // 창을 닫아도 받은 초안은 저장한다 — 비용은 이미 나갔다
      header('Content-Type: application/json; charset=utf-8');
      header('Cache-Control: no-store');
      header('X-Accel-Buffering: no');
      while (ob_get_level()) ob_end_flush();
      try {
        sb_ai_draft($pdo, $me, $id, (int)($in['ver'] ?? 0), (string)($in['model'] ?? ''), function () { echo ' '; flush(); }, (string)($in['request'] ?? ''), (string)($in['tone'] ?? ''), !empty($in['retone']));
        $out = sb_one($pdo, $id);
      } catch (PDOException $e) {
        error_log('[siteblog] ' . $e->getMessage());
        $out = ['ok' => false, 'error' => 'DB 오류가 났습니다. 잠시 뒤 다시 해 주세요.'];
      } catch (Throwable $e) {
        $out = ['ok' => false, 'error' => $e->getMessage()];
      }
      echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      exit;
    case 'tone_view':
      sb_tone_view($pdo, $me, $id, (int)($in['ver'] ?? 0), (string)($in['tone'] ?? ''));
      sb_out(sb_one($pdo, $id));
    case 'undo':
      sb_undo($pdo, $me, $id, (int)($in['ver'] ?? 0));
      sb_out(sb_one($pdo, $id));
    case 'publish':
      $needPublish();
      set_time_limit(3600);   // 영상을 조각내 올리는 시간까지
      ignore_user_abort(true);
      sb_publish($pdo, $me, $id, (int)($in['ver'] ?? 0), !empty($in['force']));
      sb_out(sb_one($pdo, $id));
    case 'print':
      $needPublish();
      sb_print($pdo, $me, $id, !empty($in['on']));
      sb_out(sb_one($pdo, $id));
    case 'delete':
      sb_locked($pdo, $id, fn() => sb_delete($pdo, $id));
      sb_out(['ok' => true]);
  }
  throw new Exception('알 수 없는 요청입니다.');
} catch (PDOException $e) {
  error_log('[siteblog] ' . $e->getMessage());
  sb_out(['ok' => false, 'error' => 'DB 오류가 났습니다. 잠시 뒤 다시 해 주세요.'], 500);
} catch (SbHomeConflict $e) {
  sb_out(['ok' => false, 'error' => $e->getMessage(), 'home_conflict' => true], 409);
} catch (SbConflict $e) {
  sb_out(['ok' => false, 'error' => $e->getMessage()], 409);
} catch (Throwable $e) {
  sb_out(['ok' => false, 'error' => $e->getMessage()], 400);
}
