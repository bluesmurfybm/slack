<?php
/**
 * SiteQuote API (포털 로그인 필요, 아니면 401). GET 은 쿼리, 쓰기는 POST JSON {action}.
 *   GET  ?all=1                 → 견적 전체 + 담당자 목록 + 양식 정보 + 계약 종료가 60일 안인데 견적 없는 사이트(renew_due)
 *   GET  ?quote=<id>            → 한 건 + 진행 기록 + 유지보수 견적이 이어 받는 직전 계약(prev) (그 견적의 알림을 읽음으로)
 *   GET  ?renew_sites=1         → 유지보수 갱신 견적을 만들 사이트 목록 (계약 종료일 순)
 *   GET  ?file=<id>             → 견적서 파일 / ?contract_file=<id> → 만든 계약서(.hwpx)
 *   POST {action:save, id?, …}  → 저장 (id 없으면 새 견적)
 *   POST {action:status, id, status} / {action:contract_state, id, state}
 *   POST {action:build, id}     → 표준 양식 견적서(xlsx) 발행
 *   POST multipart {action:upload, id, file} → 따로 만든 견적서 파일 붙이기
 *   POST multipart {action:ai_draft, preset, budget, scope, customer, subject, files[]} → 견적 범위(글·파일)를 AI 가 품목 초안으로 (저장은 안 함)
 *                                 1~3분 걸려 기다리는 동안 공백을 흘린다 — 늘 200 이고 성패는 본문의 ok
 *   POST multipart {action:ref_upload, id, file} / POST {action:ref_delete, id, ref} → 유지보수 견적의 이전 견적서. GET ?ref=<파일 id> 로 받는다
 *   POST {action:renew_draft, id, customer, subject, period_from, period_to, ask, model} → 붙여 둔 이전 견적서로 품목 · 조건 초안 (저장은 안 함, 응답 방식은 ai_draft 와 같다)
 *   POST {action:renew_create, site_id} → 그 사이트의 다음 계약 기간 견적 초안
 *   POST {action:contract_build, id}    → 계약서 양식 채우기
 *   POST multipart {action:cref_upload, id, file} → 이전 계약서(hwpx · docx) 붙이기 (한 건에 하나) · 빼기는 ref_delete
 *   POST {action:contract_draft, id, ask, sign_date, model} → 이전 계약서를 AI 가 이번 기간 · 금액으로 고쳐 쓴 새 계약서
 *   POST {action:ai_stop, job} → 기다리는 AI 작성 멈추기 (job = ai_draft · renew_draft · contract_draft 를 부를 때 함께 보낸 32자 난수)
 *   POST multipart {action:contract_upload, id, file} → 손본 계약서 올려 바꾸기
 *   POST {action:contract_register, id} → 수주한 견적을 SiteHub 계약 탭에 넣기
 *   POST {action:delete, id}
 */
require_once __DIR__ . '/guard.php';

function bq_out(array $o, int $status = 200): void {
  http_response_code($status);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

$me = current_portal_user();
if (!$me) bq_out(['ok' => false, 'error' => '로그인이 필요합니다'], 401);
sitehub_session_release();

function bq_one(PDO $pdo, int $id): array {
  $raw = bq_raw($pdo, $id);
  return ['ok' => true, 'quote' => bq_row($raw) + ['refs' => bq_refs($pdo, $id), 'crefs' => bq_refs($pdo, $id, 'contract'), 'contract_src' => bq_contract_src_public(bq_contract_source($pdo, $raw))], 'events' => bq_events($pdo, $id), 'prev' => bq_prev_contract($pdo, $raw)];
}

try {
  $pdo = bq_db();

  if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['all'])) {
      $staff = $pdo->query("SELECT name, LOWER(email) AS email FROM portal_users ORDER BY name")->fetchAll();
      require_once __DIR__ . '/ai_lib.php';
      bq_out(['ok' => true, 'quotes' => bq_list($pdo), 'staff' => $staff, 'tpl' => bq_tpl_info($pdo) + ['ai_models' => bq_ai_model_choices(), 'ai_model' => bq_ai_model(), 'ai_model_contract' => bq_ai_contract_model()], 'renew_due' => bq_renew_due($pdo),
              'inbound' => strlen((string)bq_local('siteblog_api_secret', '')) >= 32]);
    }
    if (isset($_GET['quote'])) {
      $id = (int)$_GET['quote'];
      $one = bq_one($pdo, $id);
      try {
        require_once __DIR__ . '/../core/push.php';
        push_inbox_mark_read_url((int)$me['id'], 'sitequote.', bq_quote_url($id));
      } catch (Throwable $e) {
        error_log('[sitequote] 알림 읽음: ' . $e->getMessage());
      }
      bq_out($one);
    }
    if (isset($_GET['renew_sites'])) bq_out(['ok' => true, 'sites' => bq_renew_sites($pdo)]);
    if (isset($_GET['file'])) {
      $q = bq_raw($pdo, (int)$_GET['file']);
      if ($q['file_path'] === '') throw new Exception('아직 견적서 파일이 없습니다.');
      sitehub_report_send(bq_dir('quote') . '/' . $q['file_path'], $q['file_name']);
    }
    if (isset($_GET['ref'])) {
      $r = bq_ref_get($pdo, (int)$_GET['ref']);
      sitehub_report_send(bq_dir('ref') . '/' . $r['stored'], $r['name']);
    }
    if (isset($_GET['contract_file'])) {
      $q = bq_raw($pdo, (int)$_GET['contract_file']);
      if ($q['contract_file'] === '') throw new Exception('아직 만든 계약서가 없습니다.');
      sitehub_report_send(bq_dir('contract') . '/' . $q['contract_file'], $q['contract_name']);
    }
    throw new Exception('알 수 없는 요청입니다.');
  }

  $in = stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data') === 0 ? $_POST : json_decode((string)file_get_contents('php://input'), true);
  if (!is_array($in)) throw new Exception('요청 형식이 올바르지 않습니다.');
  $action = (string)($in['action'] ?? '');
  $id = (int)($in['id'] ?? 0);

  switch ($action) {
    case 'save':
      bq_out(bq_one($pdo, bq_save($pdo, $me, $in)));
    case 'status':
      bq_set_status($pdo, $me, $id, (string)($in['status'] ?? ''));
      bq_out(bq_one($pdo, $id));
    case 'contract_state':
      bq_set_contract_state($pdo, $me, $id, (string)($in['state'] ?? ''));
      bq_out(bq_one($pdo, $id));
    case 'build':
      $res = bq_build($pdo, $me, $id);
      bq_out(bq_one($pdo, $id) + ['built' => $res]);
    case 'ai_stop':
      require_once __DIR__ . '/ai_lib.php';
      bq_ai_stop((string)($in['job'] ?? ''));
      bq_out(['ok' => true]);
    case 'ai_draft':
    case 'renew_draft':
      require_once __DIR__ . '/ai_lib.php';
      set_time_limit(BQ_AI_TIMEOUT + 30);   // 생각 + 품목 JSON 은 1~3분 걸린다 (윈도우는 curl 대기 시간도 실행 시간에 든다)
      // 답이 올 때까지 아무것도 안 보내면 nginx(fastcgi_read_timeout 기본 60초)가 504 로 끊는다 — 머리글을 먼저 보내고
      // 기다리는 동안 공백 한 글자씩 흘린다(JSON 앞의 공백은 파서가 무시). 그래서 여기는 상태 코드가 늘 200 이고 성패는 본문의 ok 로 본다.
      header('Content-Type: application/json; charset=utf-8');
      header('Cache-Control: no-store');
      header('X-Accel-Buffering: no');
      while (ob_get_level()) ob_end_flush();
      try {
        $beat = function () { echo ' '; flush(); };
        if ($action === 'renew_draft') {
          $raw = bq_raw($pdo, $id);
          if ($raw['type'] !== 'renew') throw new Exception('유지보수 견적이 아닙니다.');
          $res = bq_ai_renew_draft($me, $in, bq_ref_rows($pdo, $id), bq_prev_contract($pdo, $raw), $beat);
        } else {
          $res = bq_ai_draft($me, $in, $_FILES['files'] ?? null, $beat);
        }
        $res['draft'] = bq_clean_doc($res['draft'] + ['manager' => (string)($in['manager'] ?? ''), 'cost_public' => 1]);
        $res['calc'] = bq_calc($res['draft']);
        if ($id > 0) {
          try { bq_event($pdo, $id, $me, ($action === 'renew_draft' ? '이전 견적서로 AI 초안 작성 (' : 'AI 초안 작성 (') . $res['model'] . ', 입력 ' . number_format($res['usage']['input']) . ' · 출력 ' . number_format($res['usage']['output']) . ' 토큰) — ' . mb_substr((string)$res['summary'], 0, 300)); } catch (Throwable $e) {}
        }
        $out = ['ok' => true] + $res;
      } catch (Throwable $e) {
        $out = ['ok' => false, 'error' => $e->getMessage()];
      }
      echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      exit;
    case 'upload':
      bq_upload($pdo, $me, $id, $_FILES['file'] ?? null);
      bq_out(bq_one($pdo, $id));
    case 'ref_upload':
      bq_ref_upload($pdo, $me, $id, $_FILES['file'] ?? null);
      bq_out(['ok' => true, 'refs' => bq_refs($pdo, $id)]);
    case 'ref_delete':
      bq_ref_delete($pdo, $me, $id, (int)($in['ref'] ?? 0));
      bq_out(['ok' => true, 'refs' => bq_refs($pdo, $id)]);
    case 'cref_upload':
      bq_ref_upload($pdo, $me, $id, $_FILES['file'] ?? null, 'contract');
      bq_out(bq_one($pdo, $id));
    case 'contract_upload':
      bq_contract_upload($pdo, $me, $id, $_FILES['file'] ?? null);
      bq_out(bq_one($pdo, $id));
    case 'contract_draft':
      // 이전 계약서 → AI 가 고칠 곳을 찾고 → 그대로 고친 새 계약서를 만든다. ai_draft 와 같이 기다리는 동안 공백을 흘린다
      require_once __DIR__ . '/ai_lib.php';
      set_time_limit(BQ_AI_TIMEOUT + 30);
      header('Content-Type: application/json; charset=utf-8');
      header('Cache-Control: no-store');
      header('X-Accel-Buffering: no');
      while (ob_get_level()) ob_end_flush();
      try {
        $raw = bq_raw($pdo, $id);
        if ($raw['type'] !== 'renew') throw new Exception('유지보수 견적이 아닙니다.');
        $src = bq_contract_source($pdo, $raw);
        if (!$src) throw new Exception('이전 계약서가 없습니다 — 계약서 파일(hwpx · docx)을 먼저 붙여 주세요.');
        $res = bq_ai_contract_draft($me, $in, $raw, $src, bq_prev_contract($pdo, $raw), function () { echo ' '; flush(); });
        $made = bq_contract_rewrite($pdo, $me, $id, $src, $res['edits']);
        unset($res['edits']);
        $out = bq_one($pdo, $id) + ['contract_ai' => $res + $made];
      } catch (Throwable $e) {
        $out = ['ok' => false, 'error' => $e->getMessage()];
      }
      echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      exit;
    case 'renew_create':
      bq_out(bq_one($pdo, bq_renew_create($pdo, $me, (int)($in['site_id'] ?? 0))));
    case 'contract_build':
      $res = bq_contract_build($pdo, $me, $id);
      bq_out(bq_one($pdo, $id) + ['built' => $res]);
    case 'contract_register':
      sitehub_notice_start($me);
      bq_contract_register($pdo, $me, $id);
      bq_out(bq_one($pdo, $id));
    case 'delete':
      bq_delete($pdo, $id);
      bq_out(['ok' => true]);
  }
  throw new Exception('알 수 없는 요청입니다.');
} catch (PDOException $e) {
  error_log('[sitequote] ' . $e->getMessage());
  bq_out(['ok' => false, 'error' => 'DB 오류가 났습니다. 잠시 뒤 다시 해 주세요.'], 500);
} catch (Throwable $e) {
  bq_out(['ok' => false, 'error' => $e->getMessage()], 400);
}
