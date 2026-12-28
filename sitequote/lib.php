<?php
/**
 * SiteQuote — 견적 저장·발행·계약.
 *
 *  - 견적서 파일은 블루소프트 표준 견적 양식이다. 양식을 그리는 것은 builder/build_quote.py(파이썬 + openpyxl) —
 *    사내 견적서 스킬(bluesoft-quote)의 빌더를 그대로 옮겨 둔 것이라 손으로 고치지 않고 스킬이 바뀌면 다시 복사한다.
 *    여기서는 견적 값을 그 빌더의 spec.json 으로 바꿔 넘기기만 한다. 시트는 견적서 + 견적상세내역 둘.
 *  - 단가는 VAT 별도(공급가)로 적고 bq_quotes.total 에는 VAT 포함 총계를 둔다.
 *  - 계약서는 templates/contract.hwpx 의 {{이름}} 자리를 바꿔 만든다. 양식 파일이 없으면 진행 상태와 링크만 적는다.
 */

require_once __DIR__ . '/../sitehub/bill_lib.php';   // 사이트별 수신·기관 규칙, 한글 금액, 날짜 다듬기, 파일 보내기

const BQ_CONTRACT_TPL = __DIR__ . '/templates/contract.hwpx';
const BQ_CONTRACT_TOKENS = ['고객사', '사이트명', '건명', '견적번호', '계약시작', '계약종료', '계약금액', '계약금액한글', '계약일', '고객담당자'];
const BQ_REF_EXT = ['pdf', 'xlsx', 'docx', 'hwpx', 'png', 'jpg', 'jpeg', 'webp'];   // ai_lib.php 의 bq_ai_file_block 이 읽는 것만
const BQ_REF_MAX = 5;                         // 견적 한 건에 붙이는 이전 견적서 수
const BQ_REF_BYTES = 20 * 1024 * 1024;
const BQ_CREF_EXT = ['hwpx', 'docx'];          // 이전 계약서 — 글자를 찾아 바꿔 새 파일로 만들 수 있는 형식만
const BQ_CONTRACT_UP_EXT = ['hwpx', 'docx', 'pdf', 'hwp'];   // 사람이 손본 계약서를 올릴 때
const BQ_MAX_ITEMS = 80;
const BQ_ROUNDINGS = [0, 1000, 10000, 100000];
const BQ_LINE_CAP  = 70;   // 견적서 세부내용 한 줄에 들어가는 반각 수 — 빌더가 실측한 값(CAP_ITEM 71)에서 여유 1
const BQ_FULL_CAP  = 112;  // full 행(특기사항 — 금액칸까지 가로 전체 병합)의 한 줄 반각 수 (빌더 실측 CAP_FULL 115 에서 여유)
const BQ_ARCHIVE_DEFAULT = 'W:/공용 드라이브/블루견적';   // 견적서를 함께 보관하는 공용 드라이브(연도 폴더). config.local.php 의 sitequote_archive_dir 로 바꾼다
/**
 * 원가산출_공공(SW사업 대가산정 방식)의 등급별 월 노임단가와 배분 비율 — 견적 공급가에서 M/M 을 역산할 때 쓴다.
 * ※ 월 노임단가는 예시값이다. KOSA(한국인공지능·소프트웨어산업협회) 공표 SW기술자 평균임금의 적용 연도 값으로 갱신해 쓴다
 *    (config.local.php 의 sitequote_cost_grades 에 같은 모양의 배열을 두면 그것을 쓴다). share 는 직접인건비 배분 비율(합 1.0).
 */
const BQ_COST_GRADES = [
  ['grade' => '고급기술자 (PM · 기획 · 설계)',   'basis' => '요구사항 정의 · 화면설계, 발주처 협의', 'monthly' => 7200000, 'share' => 0.25],
  ['grade' => '중급기술자 (응용SW 개발)',        'basis' => 'CMS 커스터마이징 및 기능 · 모듈 개발',                   'monthly' => 6300000, 'share' => 0.40],
  ['grade' => '중급기술자 (디자인)',             'basis' => '메인 · 서브 디자인, 반응형 대응',                          'monthly' => 5500000, 'share' => 0.15],
  ['grade' => '초급기술자 (퍼블리싱 · QA)',      'basis' => '퍼블리싱 · 접근성 · 통합 시험',                            'monthly' => 4800000, 'share' => 0.20],
];
const BQ_COST_GRADES_RENEW = [
  ['grade' => '중급기술자 (유지보수 · 운영 지원)', 'basis' => '오류 수정 · 보안 패치 · 콘텐츠 지원 · 장애 대응', 'monthly' => 6300000, 'share' => 0.80],
  ['grade' => '고급기술자 (기술 지원 · 관리)',     'basis' => '서버 · 보안 점검, 운영 협의, 기술 자문',            'monthly' => 7200000, 'share' => 0.20],
];
/** 직접경비 실비 항목 — 공급가 500만원 이상 구축 건에만 넣는다 (작은 건·유지보수 건은 직접경비 없음) */
const BQ_COST_DIRECT = [
  ['name' => '국내 출장비',                 'basis' => '착수 · 중간 · 검수 · 오픈 협의 방문', 'qty' => 4, 'unit' => '회', 'price' => 80000],
  ['name' => '산출물 인쇄 · 제본',          'basis' => '화면설계서 · 사용 매뉴얼',           'qty' => 1, 'unit' => '식', 'price' => 150000],
  ['name' => '테스트 환경 · 디바이스',      'basis' => '크로스브라우징 · 실기기 테스트',     'qty' => 1, 'unit' => '식', 'price' => 150000],
];

/* ── 읽기 ──────────────────────────────────────────────────────────────────────── */

function bq_row(array $r): array {
  foreach (['id', 'total', 'file_made'] as $k) $r[$k] = (int)$r[$k];
  foreach (['site_id', 'contract_id'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
  $r['data'] = json_decode((string)($r['data'] ?? ''), true) ?: [];
  $r['has_file'] = $r['file_path'] !== '';
  $r['has_contract_file'] = $r['contract_file'] !== '';
  unset($r['file_path'], $r['contract_file']);
  return $r;
}

function bq_select(): string {
  // cur_end — 유지보수 견적이 이어 받는 지금 계약의 종료일 (이 견적으로 넣은 계약은 빼고, 견적 기간보다 먼저 끝나는 것)
  return "SELECT q.*, s.name AS site_name, COALESCE(u.name, q.assignee) AS assignee_name,
                 (SELECT MAX(c.end_date) FROM lab_site_contracts c
                   WHERE q.site_id IS NOT NULL AND c.site_id = q.site_id AND c.id <> COALESCE(q.contract_id, 0)
                     AND (q.period_from IS NULL OR c.end_date < q.period_from)) AS cur_end
          FROM bq_quotes q
          LEFT JOIN lab_sites s ON s.id = q.site_id
          LEFT JOIN portal_users u ON u.email = q.assignee AND q.assignee <> ''";
}

function bq_list(PDO $pdo): array {
  return array_map('bq_row', $pdo->query(bq_select() . " ORDER BY q.id DESC LIMIT 2000")->fetchAll());
}

function bq_raw(PDO $pdo, int $id): array {
  $st = $pdo->prepare(bq_select() . " WHERE q.id = ?");
  $st->execute([$id]);
  $r = $st->fetch();
  if (!$r) throw new Exception('견적을 찾을 수 없습니다.');
  return $r;
}

function bq_events(PDO $pdo, int $id): array {
  $st = $pdo->prepare("SELECT at, user_name, text FROM bq_events WHERE quote_id = ? ORDER BY id DESC LIMIT 100");
  $st->execute([$id]);
  return $st->fetchAll();
}

/** 화면이 쓰는 기본값 — 담당자는 가장 최근 견적에 적은 사람 */
function bq_tpl_info(PDO $pdo): array {
  $manager = '';
  foreach ($pdo->query("SELECT data FROM bq_quotes WHERE data IS NOT NULL ORDER BY id DESC LIMIT 30") as $r) {
    $manager = (string)((json_decode((string)$r['data'], true) ?: [])['manager'] ?? '');
    if ($manager !== '') break;
  }
  return ['item_rows' => BQ_MAX_ITEMS, 'manager' => $manager, 'roundings' => BQ_ROUNDINGS,
          'ref_ext' => BQ_REF_EXT, 'ref_max' => BQ_REF_MAX, 'ref_bytes' => bq_ref_bytes(),
          'contract_tpl' => is_file(BQ_CONTRACT_TPL), 'contract_tokens' => BQ_CONTRACT_TOKENS,
          'cref_ext' => BQ_CREF_EXT, 'contract_up_ext' => BQ_CONTRACT_UP_EXT];
}

/* ── 저장 ──────────────────────────────────────────────────────────────────────── */

/** 화면이 보낸 견적서 값 다듬기 — 품목 줄은 구분(대분류)·세부 항목·단위·수량·단가(VAT 별도)·소요일·비고 */
function bq_clean_doc(array $in): array {
  $line = fn($v, int $n) => mb_substr(trim(str_replace(["\r", "\n"], ' ', (string)$v)), 0, $n);
  $n = fn($v) => ($v ?? '') === '' ? null : (float)str_replace(',', '', (string)$v);
  $items = [];
  foreach ((array)($in['items'] ?? []) as $x) {
    $name = $line($x['name'] ?? '', 200);
    $qty = $n($x['qty'] ?? null); $price = $n($x['price'] ?? null);
    if ($name === '' && !$qty && !$price) continue;
    $items[] = ['group' => $line($x['group'] ?? '', 60), 'name' => $name, 'unit' => $line($x['unit'] ?? '', 10), 'qty' => $qty, 'price' => $price,
                'days' => $n($x['days'] ?? null), 'note' => $line($x['note'] ?? '', 100)];
    if (count($items) >= BQ_MAX_ITEMS) break;
  }
  $rounding = (int)($in['rounding'] ?? 0);
  return [
    'manager' => $line($in['manager'] ?? '', 100), 'items' => $items,
    'discount' => max(0, min(100, (float)($in['discount'] ?? 0))), 'rounding' => in_array($rounding, BQ_ROUNDINGS, true) ? $rounding : 0,
    'remarks' => mb_substr(trim((string)($in['remarks'] ?? '')), 0, 3000), 'schedule' => $line($in['schedule'] ?? '', 200),
    'excluded' => mb_substr(trim((string)($in['excluded'] ?? '')), 0, 2000),
    'basis' => mb_substr(trim((string)($in['basis'] ?? '')), 0, 3000),
    'cost_public' => !empty($in['cost_public']) ? 1 : 0,
    'split_amount' => !empty($in['split_amount']) ? 1 : 0,   // 견적서 시트의 금액: 0 합쳐서 한 번 · 1 구분마다 각각
  ] + bq_clean_ai($in['ai'] ?? null);
}

/**
 * 신규 견적의 AI 초안 기록 — 마지막으로 초안을 받은 시각·모델과 그때 넣은 단가 기준·예산·범위 글.
 * 목록의 'AI 초안' 칸과 2단계 화면을 다시 열 때 쓴다. 비어 있으면 data 에 남기지 않는다.
 */
function bq_clean_ai($ai): array {
  if (!is_array($ai)) return [];
  $at = trim((string)($ai['at'] ?? ''));
  $out = [
    'at' => preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $at) ? str_replace('T', ' ', substr($at, 0, 19)) : '',
    'model' => mb_substr(trim((string)($ai['model'] ?? '')), 0, 60),
    'preset' => in_array($ai['preset'] ?? '', ['A', 'B', 'C'], true) ? $ai['preset'] : '',
    'budget' => substr(preg_replace('/[^\d]/', '', (string)($ai['budget'] ?? '')), 0, 15),
    'scope' => mb_substr(trim((string)($ai['scope'] ?? '')), 0, 5000),
  ];
  return array_filter($out, fn($v) => $v !== '') ? ['ai' => $out] : [];
}

/** 소계 → 할인 → 단수조정 → 공급가 → 부가세 → 총계. 빌더가 엑셀 수식으로 내는 값과 같은 식이다 */
function bq_calc(array $doc): array {
  $sub = 0;
  foreach ($doc['items'] ?? [] as $x) $sub += (float)($x['qty'] ?? 0) * (float)($x['price'] ?? 0);
  $sub = (int)round($sub);
  $disc = -(int)round($sub * ((float)($doc['discount'] ?? 0) / 100));
  $r = (int)($doc['rounding'] ?? 0);
  $rnd = $r > 0 ? -(($sub + $disc) % $r) : 0;
  $supply = $sub + $disc + $rnd;
  $vat = (int)round($supply * 0.1);
  return ['sub' => $sub, 'disc' => $disc, 'rnd' => $rnd, 'supply' => $supply, 'vat' => $vat, 'total' => $supply + $vat];
}

function bq_date(?string $s): ?string {
  $s = trim((string)$s);
  return $s === '' ? null : sitehub_report_parse_date($s);
}

/** 화면이 보낸 견적 한 건 저장 — id 가 없으면 새로 만든다. 품목이 있으면 합계는 품목에서, 없으면(올린 파일) 적은 값 */
function bq_save(PDO $pdo, array $me, array $in): int {
  $id = (int)($in['id'] ?? 0);
  $old = $id ? bq_raw($pdo, $id) : null;
  $clip = fn(string $k, int $n) => mb_substr(trim((string)($in[$k] ?? '')), 0, $n);
  $type = isset(BQ_TYPES[$in['type'] ?? '']) ? $in['type'] : ($old['type'] ?? 'new');
  $doc = bq_clean_doc($in);
  $data = $doc;
  $total = $doc['items'] ? bq_calc($doc)['total'] : max(0, (int)preg_replace('/[^\d]/', '', (string)($in['total'] ?? '0')));
  $customer = $clip('customer', 200);
  $subject = $clip('subject', 300);
  if ($customer === '' && $subject === '') throw new Exception('업체명이나 건명을 적어 주세요.');
  $siteId = (int)($in['site_id'] ?? 0) ?: null;
  $from = bq_date($in['period_from'] ?? ''); $to = bq_date($in['period_to'] ?? '');
  if ($from && $to && $from > $to) throw new Exception('계약 기간을 확인하세요.');
  $no = $clip('quote_no', 30);
  if ($no !== '' && $no !== ($old['quote_no'] ?? '')) {
    $st = $pdo->prepare("SELECT id FROM bq_quotes WHERE quote_no = ? AND id <> ?");
    $st->execute([$no, $id]);
    if ($st->fetchColumn()) throw new Exception("견적번호 {$no} 는 이미 다른 견적이 쓰고 있습니다.");
  }
  $vals = [
    'type' => $type, 'quote_no' => $no, 'site_id' => $siteId, 'customer' => $customer,
    'contact_name' => $clip('contact_name', 100), 'contact_phone' => $clip('contact_phone', 60), 'contact_email' => $clip('contact_email', 200),
    'subject' => $subject, 'inquiry' => trim((string)($in['inquiry'] ?? '')), 'period_from' => $from, 'period_to' => $to,
    'quote_date' => bq_date($in['quote_date'] ?? ''), 'data' => json_encode($data, JSON_UNESCAPED_UNICODE), 'total' => $total,
    'contract_url' => $clip('contract_url', 500), 'assignee' => strtolower($clip('assignee', 200)), 'note' => trim((string)($in['note'] ?? '')),
  ];
  if ($old) {
    // 접수만 된 문의에 금액을 넣기 시작하면 작성 중으로 넘긴다
    if ($old['status'] === 'received' && $doc['items']) $vals['status'] = 'draft';
    $set = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($vals)));
    $pdo->prepare("UPDATE bq_quotes SET {$set}, updated_at = NOW(), updated_by = ? WHERE id = ?")
        ->execute([...array_values($vals), (string)$me['email'], $id]);
    return $id;
  }
  $vals += ['status' => 'draft', 'source' => $type === 'renew' ? 'renew' : 'manual', 'created_by' => (string)$me['email']];
  if ($vals['assignee'] === '') $vals['assignee'] = strtolower((string)$me['email']);
  $cols = implode(', ', array_map(fn($k) => "`{$k}`", array_keys($vals)));
  $pdo->prepare("INSERT INTO bq_quotes ({$cols}, created_at) VALUES (" . rtrim(str_repeat('?, ', count($vals)), ', ') . ", NOW())")->execute(array_values($vals));
  $id = (int)$pdo->lastInsertId();
  bq_event($pdo, $id, $me, BQ_TYPES[$type] . ' 견적을 등록했습니다.');
  return $id;
}

function bq_set_status(PDO $pdo, array $me, int $id, string $status): void {
  if (!isset(BQ_STATUSES[$status])) throw new Exception('알 수 없는 상태입니다.');
  $old = bq_raw($pdo, $id);
  if ($old['status'] === $status) return;
  $pdo->prepare("UPDATE bq_quotes SET status = ?, updated_at = NOW(), updated_by = ? WHERE id = ?")->execute([$status, (string)$me['email'], $id]);
  bq_event($pdo, $id, $me, '상태: ' . BQ_STATUSES[$old['status']] . ' → ' . BQ_STATUSES[$status]);
}

function bq_set_contract_state(PDO $pdo, array $me, int $id, string $state): void {
  if (!isset(BQ_CONTRACT_STATES[$state])) throw new Exception('알 수 없는 계약 상태입니다.');
  $old = bq_raw($pdo, $id);
  if ($old['contract_state'] === $state) return;
  $pdo->prepare("UPDATE bq_quotes SET contract_state = ?, updated_at = NOW(), updated_by = ? WHERE id = ?")->execute([$state, (string)$me['email'], $id]);
  bq_event($pdo, $id, $me, '계약: ' . ($state === '' ? '진행 표시를 지웠습니다' : BQ_CONTRACT_STATES[$state]));
}

function bq_delete(PDO $pdo, int $id): void {
  $q = bq_raw($pdo, $id);
  if ($q['file_path'] !== '') @unlink(bq_dir('quote') . '/' . $q['file_path']);
  if ($q['contract_file'] !== '') @unlink(bq_dir('contract') . '/' . $q['contract_file']);
  foreach (bq_ref_rows($pdo, $id, null) as $r) @unlink(bq_dir('ref') . '/' . $r['stored']);
  $pdo->prepare("DELETE FROM bq_refs WHERE quote_id = ?")->execute([$id]);
  $pdo->prepare("DELETE FROM bq_events WHERE quote_id = ?")->execute([$id]);
  $pdo->prepare("DELETE FROM bq_quotes WHERE id = ?")->execute([$id]);
}

/* ── 견적서 발행 ───────────────────────────────────────────────────────────────── */

/** BLUE{YYMM}-{NNN} — 그 달에 이 모듈이 매긴 번호 다음. 같은 번호가 동시에 나가지 않게 GET_LOCK 안에서 부른다 */
function bq_next_no(PDO $pdo, string $ymd): string {
  $prefix = 'BLUE' . date('ym', strtotime($ymd)) . '-';
  $st = $pdo->prepare("SELECT quote_no FROM bq_quotes WHERE quote_no LIKE ?");
  $st->execute([$prefix . '%']);
  $max = 0;
  foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $no) if (preg_match('/-(\d+)$/', $no, $m)) $max = max($max, (int)$m[1]);
  // 공용 드라이브 블루견적/<연도> 에 사람이 따로 쓴 견적서(YYYYMMDD_NNN_…)와 번호가 겹치지 않게 그 달 파일의 순번도 본다
  $dir = bq_archive_dir($ymd);
  if ($dir !== '' && is_dir($dir)) {
    $ym = date('Ym', strtotime($ymd));
    foreach ((array)@scandir($dir) as $f) if (preg_match('/^' . $ym . '\d{2}_(\d{3})_/u', $f, $m)) $max = max($max, (int)$m[1]);
  }
  return $prefix . sprintf('%03d', $max + 1);
}

/** 견적서를 함께 보관하는 공용 드라이브의 연도 폴더. 설정이 없거나 드라이브가 안 보이면 '' */
function bq_archive_dir(string $ymd): string {
  $root = rtrim(str_replace('\\', '/', (string)(bq_local('sitequote_archive_dir') ?: BQ_ARCHIVE_DEFAULT)), '/');
  if ($root === '' || !is_dir($root)) return '';
  return $root . '/' . date('Y', strtotime($ymd));
}

/** 발행한 견적서를 공용 드라이브 연도 폴더에도 복사한다(사내 규칙: 견적서 파일은 블루견적 연도 폴더에 함께 보관). 실패해도 발행은 그대로 */
function bq_archive_copy(string $src, string $name, string $ymd): string {
  $dir = bq_archive_dir($ymd);
  if ($dir === '') return '';
  if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return '';
  return @copy($src, $dir . '/' . $name) ? $dir . '/' . $name : '';
}

function bq_file_name(array $q, string $date, string $ext): string {
  $safe = fn(string $s) => trim(preg_replace('/[\\\\\/:*?"<>|\s]+/u', '', str_replace(['(주)', '㈜', '주식회사'], '', $s)));
  $seq = preg_match('/-(\d+)$/', (string)$q['quote_no'], $m) ? $m[1] : '000';
  $parts = array_filter([str_replace('-', '', $date), $seq, $safe((string)$q['customer']), mb_substr($safe((string)$q['subject']), 0, 40), '견적서']);
  return implode('_', $parts) . '.' . $ext;
}

/** 한글·전각은 2, 그 밖은 1 로 센 표시 폭 (빌더의 disp_len 과 같다) */
function bq_disp_len(string $t): int {
  $n = 0;
  foreach (mb_str_split($t) as $ch) $n += mb_ord($ch) > 0x1100 ? 2 : 1;
  return $n;
}

/** 긴 줄을 폭에 맞춰 끊는다 — 엑셀이 알아서 접으면 이어지는 줄이 들여쓰기를 잃는다 */
function bq_wrap(string $text, string $first, string $next, int $cap = BQ_LINE_CAP): array {
  $out = []; $cur = $first; $empty = true;
  foreach (preg_split('/(?<=\s)/u', $text) as $word) {
    if (!$empty && bq_disp_len($cur . rtrim($word)) > $cap) { $out[] = rtrim($cur); $cur = $next; $empty = true; }
    foreach (mb_str_split($word) as $ch) {
      if (!$empty && bq_disp_len($cur . $ch) > $cap) {
        if (trim($ch) === '') continue;                 // 줄 끝에 걸린 띄어쓰기는 다음 줄 머리에 끌고 가지 않는다
        $out[] = rtrim($cur); $cur = $next;
      }
      $cur .= $ch; $empty = false;
    }
  }
  if (!$empty) $out[] = rtrim($cur);
  return $out;
}

/** 품목 줄을 구분(대분류)별로 묶는다 — 구분을 비운 줄은 윗줄의 구분을 따른다. 번호는 순서대로 다시 매긴다 */
function bq_groups(array $items): array {
  $groups = []; $cur = null;
  foreach ($items as $x) {
    $g = trim(preg_replace('/^\d+\s*[.)]\s*/u', '', (string)($x['group'] ?? '')));
    if ($g !== '') $cur = $g;
    $cur ??= '견적 내역';
    $groups[$cur][] = $x;
  }
  $out = []; $i = 0;
  foreach ($groups as $name => $rows) $out[] = ['group' => ++$i . '. ' . $name, 'rows' => $rows];
  return $out;
}

/** 견적 한 건 → 빌더의 spec.json */
function bq_spec(array $q, array $data): array {
  $groups = bq_groups($data['items']);
  $items = []; $detail = [];
  foreach ($groups as $g) {
    $sum = 0; $rows = []; $body = [];
    foreach ($g['rows'] as $x) {
      array_push($body, ...bq_wrap((string)$x['name'], '     - ', '       '));
      $sum += (float)($x['qty'] ?? 0) * (float)($x['price'] ?? 0);
      $rows[] = ['name' => (string)$x['name'], 'unit' => (string)($x['unit'] ?? '') !== '' ? (string)$x['unit'] : '식', 'qty' => (float)($x['qty'] ?? 0),
                 'price' => (float)($x['price'] ?? 0), 'days' => $x['days'] ?? null, 'note' => (string)($x['note'] ?? '')];
    }
    // 금액이 0인 구분(다른 항목에 포함되는 검수·지원 등)은 제목 옆에 표시 — 금액칸에는 빌더가 '-' 를 찍는다
    $title = '**  ' . $g['group'] . (round($sum) == 0 && count($groups) > 1 && !preg_match('/포함/u', $g['group']) ? '   (본 견적가에 포함)' : '');
    // 설계·기획은 고객 제출본(견적서 시트)에서 감춘다 — 금액은 총액에 그대로 들어가고 상세내역에는 남는다
    $hide = count($groups) > 1 && preg_match('/설계.*기획/u', $g['group']);
    $items[] = ['desc' => implode("\n", array_merge([$title], $body)), 'amount' => (int)round($sum)] + ($hide ? ['hide_in_quote' => true] : []);
    $detail[] = ['group' => $g['group'], 'rows' => $rows];
  }
  if (trim((string)$data['remarks']) !== '') {
    $lines = ['**  * 특기사항'];
    foreach (bq_lines((string)$data['remarks']) as $l) array_push($lines, ...bq_wrap($l, '   - ', '     ', BQ_FULL_CAP));
    $items[] = ['desc' => implode("\n", $lines), 'full' => true];   // full: 금액칸까지 가로 전체 병합 (한 줄 112 반각)
  }
  $schedule = trim(preg_replace('/^[-·*]\s*/u', '', trim((string)$data['schedule'])));
  if ($schedule !== '') {
    if (!preg_match('/기간/u', $schedule)) $schedule = '예상 제작 기간 : ' . $schedule;   // "착수 후 10주" 처럼 적어도 표준 문구가 된다
    $items[] = ['desc' => implode("\n", bq_wrap($schedule, '**   * ', '       '))];
  }
  $excluded = bq_lines((string)$data['excluded']);
  $calc = bq_calc($data);
  $spec = [
    'quote_no' => 'NO. ' . $q['quote_no'], 'client' => (string)$q['customer'], 'project' => (string)$q['subject'], 'date' => (string)$q['quote_date'],
    'manager' => (string)$data['manager'], 'font' => 'Pretendard Medium', 'supplier' => new stdClass(),
    'discount_rate' => (float)$data['discount'] / 100, 'rounding' => (int)$data['rounding'],
    'author' => '블루소프트 ' . trim(preg_replace('/\(.*$/u', '', (string)$data['manager'])),
    'items' => $items, 'detail' => $detail, 'excluded' => $excluded, 'split_amount' => !empty($data['split_amount']),
    'basis' => bq_basis($q, $data, $excluded),
  ];
  if (!empty($data['cost_public'])) $spec['cost_public'] = bq_cost_public($q, $data, $calc);
  return $spec;
}

/** 여러 줄 입력을 줄 목록으로 — 앞의 -·* 글머리를 떼고 빈 줄은 버린다 */
function bq_lines(string $text): array {
  $out = [];
  foreach (preg_split('/\R/u', trim($text)) as $l) {
    $l = trim(preg_replace('/^[-·*]\s*/u', '', trim($l)));
    if ($l !== '') $out[] = $l;
  }
  return $out;
}

/** 견적상세내역 시트 아래 "※ 산출 기준" — 적은 것이 있으면 그것을, 없으면 표준 문장을 넣는다 */
function bq_basis(array $q, array $data, array $excluded): array {
  $lines = bq_lines((string)($data['basis'] ?? ''));
  if (!$lines) {
    $lines[] = $q['type'] === 'renew'
      ? '금액은 직전 계약 조건과 당사 표준 유지보수 단가를 기준으로 산정하였습니다(VAT 별도).'
      : '단가는 당사 표준 공수 단가 기준(VAT 별도)이며, 수량은 협의된 페이지 · 모듈 수를 기준으로 산정하였습니다.';
    if ($q['type'] !== 'renew') $lines[] = '소요일수는 각 작업의 순수 작업일이며, 디자인 · 구축 · 검수는 일부 병행 진행합니다.';
    if ((float)$data['discount'] > 0) $lines[] = sprintf('소계에서 %s%% 할인을 적용한 뒤 %s원 미만을 절사하였습니다.', rtrim(rtrim(number_format((float)$data['discount'], 1), '0'), '.'), number_format((int)$data['rounding']));
  }
  // 이전 견적서에서 옮긴 산출 기준에는 이 문장이 이미 들어 있을 수 있다
  if ($excluded && !preg_grep('/^별도 비용 항목\(/u', $lines)) $lines[] = '별도 비용 항목(' . implode(', ', array_slice($excluded, 0, 4)) . ($excluded && count($excluded) > 4 ? ' 등' : '') . ')은 본 견적에 포함되지 않습니다.';
  return $lines;
}

/**
 * 원가산출_공공 — SW사업 대가산정 방식(직접인건비 + 제경비 110% + 기술료 20% + 직접경비). 견적 공급가에서 M/M 을 역산한다.
 *   목표 직접인건비 = (공급가 − 직접경비) ÷ (2.1 × 1.2),  등급별 M/M = 목표 × 배분비율 ÷ 월 노임단가 (소수 둘째 자리)
 * 둘째 자리 반올림 잔차는 시트의 "협의 조정" 행이 흡수해 합계가 견적가와 정확히 맞는다.
 */
function bq_cost_public(array $q, array $data, array $calc): array {
  $renew = $q['type'] === 'renew';
  $grades = (array)(bq_local($renew ? 'sitequote_cost_grades_renew' : 'sitequote_cost_grades') ?: ($renew ? BQ_COST_GRADES_RENEW : BQ_COST_GRADES));
  $direct = (!$renew && $calc['supply'] >= 5000000) ? BQ_COST_DIRECT : [];
  $directSum = 0;
  foreach ($direct as $d) $directSum += $d['qty'] * $d['price'];
  $target = max(0, ($calc['supply'] - $directSum) / (2.1 * 1.2));
  $labor = []; $got = 0; $big = 0;
  foreach ($grades as $i => $g) {
    $mm = round($target * (float)$g['share'] / (float)$g['monthly'], 2);
    $labor[] = ['grade' => $g['grade'], 'basis' => $g['basis'], 'persons' => 1, 'mm' => $mm, 'monthly' => (int)$g['monthly']];
    $got += $mm * (float)$g['monthly'];
    if ((float)$g['share'] > (float)$grades[$big]['share']) $big = $i;
  }
  // 둘째 자리 반올림으로 생긴 차이는 배분 비율이 가장 큰 등급의 M/M 으로 한 번 더 맞춘다 → 협의 조정액이 월 단가의 ±0.005 안으로 든다
  if ($labor) $labor[$big]['mm'] = max(0, round($labor[$big]['mm'] + ($target - $got) / (float)$grades[$big]['monthly'], 2));
  return [
    'overhead_rate' => 1.10, 'tech_fee_rate' => 0.20, 'workdays_per_month' => 20.9, 'adjust' => true, 'adjust_label' => '협의 조정',
    'labor' => $labor, 'direct' => $direct,
    'basis' => [
      'SW사업 대가산정 가이드의 투입공수 방식(직접인건비 + 제경비 + 기술료 + 직접경비)을 적용하였습니다.',
      '제경비는 직접인건비의 110%, 기술료는 (직접인건비 + 제경비)의 20%, 1 M/M = 20.9일 기준입니다.',
      '투입 M/M 은 견적 공급가 기준 역산치이며, 협의 조정 행이 산출 합계와 견적가의 차액을 흡수합니다.',
      '※ 등급별 월 노임단가는 예시값입니다. 제출 전 한국인공지능·소프트웨어산업협회(KOSA) 공표 「SW기술자 평균임금」의 적용 연도 값으로 반드시 갱신하십시오.',
    ],
  ];
}

/**
 * spec → xlsx. 예전에는 builder/build_quote.py 를 파이썬으로 돌렸지만 서버마다 파이썬 · openpyxl 이 있어야 해서
 * 같은 양식을 PHP 로 옮긴 xlsx_lib.php 로 만든다(파이썬 결과와 칸마다 같음을 확인 — README 의 견적서 절).
 */
function bq_run_builder(array $spec, string $out): void {
  require_once __DIR__ . '/xlsx_lib.php';
  bq_quote_xlsx($spec, $out, __DIR__ . '/builder/assets');
  if (!is_file($out) || filesize($out) < 1000) throw new Exception('견적서 파일을 만들지 못했습니다.');
}

/** 저장된 값으로 표준 양식 견적서(xlsx)를 만든다(다시 만들면 앞의 파일을 바꾼다) */
function bq_build(PDO $pdo, array $me, int $id): array {
  $q = bq_raw($pdo, $id);
  $data = (json_decode((string)$q['data'], true) ?: []) + ['items' => [], 'manager' => '', 'discount' => 0, 'rounding' => 0, 'remarks' => '', 'schedule' => '', 'excluded' => '', 'basis' => '', 'cost_public' => 1];
  if (!$data['items']) throw new Exception('품목을 한 줄 이상 넣고 저장한 뒤 발행하세요.');
  if (trim((string)$q['subject']) === '' || trim((string)$q['customer']) === '') throw new Exception('업체명과 건명을 적어 주세요.');
  if (trim((string)$data['manager']) === '') throw new Exception('견적서의 담당자를 적어 주세요. 예: 홍길동 책임(043-219-0000)');
  $q['quote_date'] = $q['quote_date'] ?: date('Y-m-d');
  $pdo->query("SELECT GET_LOCK('bq_quote_no', 10)");
  try {
    if ($q['quote_no'] === '') {
      $q['quote_no'] = bq_next_no($pdo, $q['quote_date']);
      $pdo->prepare("UPDATE bq_quotes SET quote_no = ? WHERE id = ?")->execute([$q['quote_no'], $id]);
    }
  } finally {
    $pdo->query("SELECT RELEASE_LOCK('bq_quote_no')");
  }
  $stored = 'q' . $id . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)) . '.xlsx';
  bq_run_builder(bq_spec($q, $data), bq_dir('quote') . '/' . $stored);
  if ($q['file_path'] !== '') @unlink(bq_dir('quote') . '/' . $q['file_path']);
  $calc = bq_calc($data);
  $name = bq_file_name($q, $q['quote_date'], 'xlsx');
  $pdo->prepare("UPDATE bq_quotes SET file_name = ?, file_path = ?, file_made = 1, total = ?, quote_date = ?, issued_at = NOW(),
                        status = IF(status IN ('received', 'draft'), 'issued', status), updated_at = NOW(), updated_by = ? WHERE id = ?")
      ->execute([$name, $stored, $calc['total'], $q['quote_date'], (string)$me['email'], $id]);
  $archived = bq_archive_copy(bq_dir('quote') . '/' . $stored, $name, $q['quote_date']);
  bq_event($pdo, $id, $me, "견적서 발행 {$q['quote_no']} · " . number_format($calc['total']) . '원 (VAT 포함)' . ($archived !== '' ? ' · 공용 드라이브 보관' : ''));
  return ['quote_no' => $q['quote_no'], 'total' => $calc['total'], 'archived' => $archived];
}

/** 따로 만든 견적서(xlsx·pdf·hwpx)를 올려 이 견적의 파일로 붙인다 */
function bq_upload(PDO $pdo, array $me, int $id, ?array $file): void {
  $q = bq_raw($pdo, $id);
  if (!$file || ($file['error'] ?? 1) !== UPLOAD_ERR_OK) throw new Exception('파일을 받지 못했습니다.');
  $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
  if (!in_array($ext, ['xlsx', 'pdf', 'hwpx'], true)) throw new Exception('xlsx · pdf · hwpx 파일만 올릴 수 있습니다.');
  if ($file['size'] > 20 * 1024 * 1024) throw new Exception('20MB 까지 올릴 수 있습니다.');
  $stored = 'q' . $id . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
  if (!move_uploaded_file($file['tmp_name'], bq_dir('quote') . '/' . $stored)) throw new Exception('파일을 저장하지 못했습니다 (var/sitequote 쓰기 권한).');
  if ($q['file_path'] !== '') @unlink(bq_dir('quote') . '/' . $q['file_path']);
  $name = mb_substr(preg_replace('/[\\\\\/:*?"<>|\r\n]+/u', '_', (string)$file['name']), 0, 255);
  $pdo->prepare("UPDATE bq_quotes SET file_name = ?, file_path = ?, file_made = 0, issued_at = NOW(),
                        status = IF(status IN ('received', 'draft'), 'issued', status), updated_at = NOW(), updated_by = ? WHERE id = ?")
      ->execute([$name, $stored, (string)$me['email'], $id]);
  bq_event($pdo, $id, $me, "견적서 파일을 올렸습니다: {$name}");
}

/* ── 이전 견적서 (유지보수) ────────────────────────────────────────────────────── */

/** 파일 하나의 실제 상한 — php.ini 가 더 작으면 그 값 */
function bq_ref_bytes(): int {
  $post = ini_parse_quantity((string)ini_get('post_max_size'));
  $caps = [BQ_REF_BYTES, ini_parse_quantity((string)ini_get('upload_max_filesize')), $post > 0 ? $post - 65536 : 0];
  return min(array_filter($caps, fn($n) => $n > 0));
}

/** $kind: quote=이전 견적서 · contract=이전 계약서 · null=둘 다 */
function bq_ref_rows(PDO $pdo, int $quoteId, ?string $kind = 'quote'): array {
  $st = $pdo->prepare("SELECT * FROM bq_refs WHERE quote_id = ?" . ($kind === null ? '' : ' AND kind = ?') . " ORDER BY id");
  $st->execute($kind === null ? [$quoteId] : [$quoteId, $kind]);
  return $st->fetchAll();
}

function bq_refs(PDO $pdo, int $quoteId, string $kind = 'quote'): array {
  return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'size' => (int)$r['size'], 'at' => $r['created_at']], bq_ref_rows($pdo, $quoteId, $kind));
}

function bq_ref_get(PDO $pdo, int $refId): array {
  $st = $pdo->prepare("SELECT * FROM bq_refs WHERE id = ?");
  $st->execute([$refId]);
  $r = $st->fetch();
  if (!$r) throw new Exception('붙인 파일을 찾을 수 없습니다.');
  return $r;
}

function bq_ref_upload(PDO $pdo, array $me, int $id, ?array $file, string $kind = 'quote'): void {
  $q = bq_raw($pdo, $id);
  $what = $kind === 'contract' ? '이전 계약서' : '이전 견적서';
  if ($q['type'] !== 'renew') throw new Exception($what . '는 유지보수 견적에만 붙입니다.');
  $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
  $mb = rtrim(rtrim(number_format(bq_ref_bytes() / 1048576, 1), '0'), '.');
  if (in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($err === UPLOAD_ERR_OK && $file['size'] > bq_ref_bytes())) throw new Exception("파일이 너무 큽니다. 이 서버는 파일 하나에 {$mb}MB 까지 받습니다.");
  if ($err !== UPLOAD_ERR_OK) throw new Exception('파일을 받지 못했습니다.');
  $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
  if ($kind === 'contract') {
    if (!in_array($ext, BQ_CREF_EXT, true)) throw new Exception('이전 계약서는 hwpx · docx 만 고쳐 쓸 수 있습니다. 구형 hwp 는 한글에서 hwpx 로, PDF 는 원본 문서로 올려 주세요.');
  } else {
    if (!in_array($ext, BQ_REF_EXT, true)) throw new Exception('읽을 수 없는 형식입니다. 구형 xls · hwp 는 xlsx · hwpx 나 PDF 로 저장해 올려 주세요.');
    if (count(bq_ref_rows($pdo, $id)) >= BQ_REF_MAX) throw new Exception('이전 견적서는 ' . BQ_REF_MAX . '개까지 붙입니다.');
  }
  $stored = 'r' . $id . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
  if (!move_uploaded_file($file['tmp_name'], bq_dir('ref') . '/' . $stored)) throw new Exception('파일을 저장하지 못했습니다 (var/sitequote 쓰기 권한).');
  $name = mb_substr(preg_replace('/[\\\\\/:*?"<>|\r\n]+/u', '_', (string)$file['name']), -255);
  // 이전 계약서는 한 건에 하나 — 새로 붙이면 앞의 것을 바꾼다
  $old = $kind === 'contract' ? bq_ref_rows($pdo, $id, 'contract') : [];
  $pdo->prepare("INSERT INTO bq_refs (quote_id, kind, name, stored, size, created_at, created_by) VALUES (?, ?, ?, ?, ?, NOW(), ?)")
      ->execute([$id, $kind, $name, $stored, (int)$file['size'], (string)$me['email']]);
  foreach ($old as $o) {
    $pdo->prepare("DELETE FROM bq_refs WHERE id = ?")->execute([(int)$o['id']]);
    @unlink(bq_dir('ref') . '/' . $o['stored']);
  }
  bq_event($pdo, $id, $me, "{$what}를 붙였습니다: {$name}");
}

function bq_ref_delete(PDO $pdo, array $me, int $id, int $refId): void {
  $r = bq_ref_get($pdo, $refId);
  if ((int)$r['quote_id'] !== $id) throw new Exception('이 견적의 파일이 아닙니다.');
  $pdo->prepare("DELETE FROM bq_refs WHERE id = ?")->execute([$refId]);
  @unlink(bq_dir('ref') . '/' . $r['stored']);
  bq_event($pdo, $id, $me, ($r['kind'] === 'contract' ? '이전 계약서' : '이전 견적서') . "를 뺐습니다: {$r['name']}");
}

/* ── 유지보수 갱신 ─────────────────────────────────────────────────────────────── */

/** 사용 중 사이트와 가장 늦게 끝나는 계약 — 갱신 견적을 고르는 목록. 종료일이 가까운 순 */
function bq_renew_sites(PDO $pdo): array {
  $sites = $pdo->query("SELECT id, name, customer FROM lab_sites WHERE archived = 0 ORDER BY name")->fetchAll();
  $last = [];
  foreach ($pdo->query("SELECT site_id, kind, start_date, end_date, amount, vat_included FROM lab_site_contracts ORDER BY (end_date IS NULL), end_date, id") as $c) {
    $last[(int)$c['site_id']] = $c;
  }
  $open = [];
  foreach ($pdo->query("SELECT site_id, MAX(period_to) AS period_to FROM bq_quotes WHERE type = 'renew' AND site_id IS NOT NULL AND status <> 'lost' GROUP BY site_id") as $r) {
    $open[(int)$r['site_id']] = $r['period_to'];
  }
  $out = [];
  foreach ($sites as $s) {
    $c = $last[(int)$s['id']] ?? null;
    $end = $c['end_date'] ?? null;
    $quoted = $open[(int)$s['id']] ?? null;
    $out[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'customer' => $s['customer'], 'kind' => $c['kind'] ?? 'none', 'start' => $c['start_date'] ?? null, 'end' => $end,
              'dday' => $end ? (int)floor((strtotime($end) - strtotime(date('Y-m-d'))) / 86400) : null,
              'amount' => $c && $c['amount'] !== null ? (int)$c['amount'] : null, 'vat_included' => (int)($c['vat_included'] ?? 0),
              'quoted' => $quoted && (!$end || $quoted > $end) ? 1 : 0];
  }
  usort($out, fn($a, $b) => [$a['end'] === null, (string)$a['end'], $a['name']] <=> [$b['end'] === null, (string)$b['end'], $b['name']]);
  return $out;
}

/** 계약이 60일 안에 끝나는데 아직 다음 기간 견적이 없는 사이트 — 유지보수 탭 위 안내 */
function bq_renew_due(PDO $pdo, int $days = 60): array {
  $out = [];
  foreach (bq_renew_sites($pdo) as $s) {
    if ($s['dday'] !== null && $s['dday'] >= 0 && $s['dday'] <= $days && !$s['quoted']) $out[] = ['id' => $s['id'], 'name' => $s['name'], 'dday' => $s['dday']];
  }
  return $out;
}

/**
 * 유지보수 견적이 이어 받는 직전 계약 — 화면의 '직전 계약' 상자와 직전 대비 금액 차이에 쓴다.
 * 이 견적으로 넣은 계약은 빼고, 견적 기간이 있으면 그보다 먼저 끝난 것 중 가장 늦은 것.
 */
function bq_prev_contract(PDO $pdo, array $q): ?array {
  if (empty($q['site_id'])) return null;
  $st = $pdo->prepare("SELECT kind, start_date, end_date, amount, vat_included FROM lab_site_contracts
                       WHERE site_id = ? AND id <> ? AND (? IS NULL OR end_date IS NULL OR end_date < ?)
                       ORDER BY (end_date IS NULL), end_date DESC, id DESC LIMIT 1");
  $from = $q['period_from'] ?: null;
  $st->execute([(int)$q['site_id'], (int)($q['contract_id'] ?? 0), $from, $from]);
  $c = $st->fetch();
  if (!$c) return null;
  $amount = $c['amount'] === null ? null : (int)$c['amount'];
  return [
    'kind' => sitehub_contract_kinds()[$c['kind']] ?? (string)$c['kind'], 'start' => $c['start_date'], 'end' => $c['end_date'],
    'amount' => $amount, 'vat_included' => (int)$c['vat_included'],
    // 견적 합계(VAT 포함)와 견주는 값 — 계약 탭 금액이 VAT 별도면 1.1 을 곱한다
    'total' => $amount === null ? null : ((int)$c['vat_included'] ? $amount : (int)round($amount * 1.1)),
    'dday' => $c['end_date'] ? (int)floor((strtotime($c['end_date']) - strtotime(date('Y-m-d'))) / 86400) : null,
  ];
}

/** 사이트의 다음 계약 기간 견적 초안 — 기간은 마지막 계약 다음 날부터 1년, 금액은 그 계약의 연간 금액(VAT 포함) */
function bq_renew_create(PDO $pdo, array $me, int $siteId): int {
  $st = $pdo->prepare("SELECT * FROM lab_sites WHERE id = ?");
  $st->execute([$siteId]);
  $site = $st->fetch();
  if (!$site) throw new Exception('사이트를 찾을 수 없습니다.');
  $st = $pdo->prepare("SELECT * FROM lab_site_contracts WHERE site_id = ? ORDER BY (end_date IS NULL), end_date DESC, id DESC LIMIT 1");
  $st->execute([$siteId]);
  $c = $st->fetch() ?: null;
  if ($c && $c['end_date']) {
    $from = date('Y-m-d', strtotime($c['end_date'] . ' +1 day'));
  } else {
    $from = (date('Y') + 1) . '-01-01';
  }
  $to = date('Y-m-d', strtotime($from . ' +1 year -1 day'));
  $year = (int)date('Y', strtotime($from . ' +6 months'));   // 12월에 시작하는 계약은 다음 해 것으로 부른다
  $items = [];
  if ($c && (int)$c['amount'] > 0) {
    // 계약 탭 금액이 VAT 포함이면 공급가로 되돌린다 — 견적서 단가는 VAT 별도
    $supply = (int)$c['vat_included'] ? (int)round((int)$c['amount'] / 1.1) : (int)$c['amount'];
    $span = date('Y.m', strtotime($from)) . ' ~ ' . date('Y.m', strtotime($to));
    $row = ['group' => '홈페이지 유지보수', 'name' => "홈페이지 유지보수 ({$span})", 'days' => null, 'note' => ''];
    $items[] = $row + ($supply % 12 === 0 ? ['unit' => '개월', 'qty' => 12, 'price' => intdiv($supply, 12)] : ['unit' => '식', 'qty' => 1, 'price' => $supply]);
  }
  $st = $pdo->prepare("SELECT name, phone, mobile, email FROM lab_site_contacts WHERE site_id = ? ORDER BY sort_no, id LIMIT 1");
  $st->execute([$siteId]);
  $ct = $st->fetch() ?: [];
  $cfg = sitehub_bill_cfg($pdo, $siteId)['settings'];
  $id = bq_save($pdo, $me, [
    'type' => 'renew', 'site_id' => $siteId, 'customer' => trim((string)$site['customer']) ?: (string)$site['name'],
    'contact_name' => $ct['name'] ?? '', 'contact_phone' => ($ct['mobile'] ?? '') ?: ($ct['phone'] ?? ''), 'contact_email' => $ct['email'] ?? '',
    'subject' => "{$year}년 " . sitehub_bill_org($site, $cfg) . ' 홈페이지 유지보수 견적의 건',
    'period_from' => $from, 'period_to' => $to, 'quote_date' => date('Y-m-d'),
    'manager' => bq_tpl_info($pdo)['manager'], 'items' => $items, 'rounding' => 0,
    'schedule' => '계약 기간 : ' . date('Y.m.d', strtotime($from)) . ' ~ ' . date('Y.m.d', strtotime($to)),
    'inquiry' => $c ? '직전 계약 ' . ($c['start_date'] ?: '?') . ' ~ ' . ($c['end_date'] ?: '?') . ' · 연 ' . number_format((int)$c['amount']) . '원'
                      . ((int)$c['vat_included'] ? ' (VAT 포함)' : ' (VAT 별도)') : '계약 탭에 직전 계약이 없습니다 — 금액을 직접 넣으세요.',
  ]);
  return $id;
}

/** 수주한 유지보수 견적을 SiteHub 계약 탭에 새 계약으로 넣는다 (한 번만) */
function bq_contract_register(PDO $pdo, array $me, int $id): int {
  $q = bq_raw($pdo, $id);
  if (!$q['site_id']) throw new Exception('사이트가 연결된 견적만 계약 탭에 넣을 수 있습니다.');
  if ($q['contract_id']) throw new Exception('이미 계약 탭에 넣은 견적입니다.');
  if (!$q['period_from'] || !$q['period_to']) throw new Exception('계약 기간을 적고 저장한 뒤 다시 하세요.');
  $st = $pdo->prepare("SELECT kind, billing FROM lab_site_contracts WHERE site_id = ? ORDER BY (end_date IS NULL), end_date DESC, id DESC LIMIT 1");
  $st->execute([(int)$q['site_id']]);
  $prev = $st->fetch() ?: [];
  $kind = in_array($prev['kind'] ?? '', ['annual', 'monthly'], true) ? $prev['kind'] : 'annual';
  $pdo->prepare("INSERT INTO lab_site_contracts (site_id, kind, start_date, end_date, amount, vat_included, billing, doc_url, note, created_at, updated_at, updated_by)
                 VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, NOW(), NOW(), ?)")
      ->execute([(int)$q['site_id'], $kind, $q['period_from'], $q['period_to'], (int)$q['total'], (string)($prev['billing'] ?? ''),
                 (string)$q['contract_url'], '견적 ' . ($q['quote_no'] ?: '#' . $id) . ' 수주', (string)$me['email']]);
  $cid = (int)$pdo->lastInsertId();
  sitehub_audit($pdo, $me, (int)$q['site_id'], 'create', 'contracts', $cid, sitehub_contract_kinds()[$kind] . " {$q['period_from']} ~ {$q['period_to']}", [], 'SiteQuote 견적 수주');
  sitehub_touch($pdo, (int)$q['site_id'], $me);
  $pdo->prepare("UPDATE bq_quotes SET contract_id = ?, updated_at = NOW(), updated_by = ? WHERE id = ?")->execute([$cid, (string)$me['email'], $id]);
  bq_event($pdo, $id, $me, 'SiteHub 계약 탭에 새 계약으로 넣었습니다.');
  return $cid;
}

/* ── 계약서 ────────────────────────────────────────────────────────────────────── */

function bq_contract_values(array $q): array {
  $d = fn(?string $s) => $s ? date('Y년 n월 j일', strtotime($s)) : '';
  return [
    '고객사' => (string)$q['customer'], '사이트명' => (string)($q['site_name'] ?? ''), '건명' => (string)$q['subject'], '견적번호' => (string)$q['quote_no'],
    '계약시작' => $d($q['period_from']), '계약종료' => $d($q['period_to']), '계약금액' => number_format((int)$q['total']),
    '계약금액한글' => sitehub_won_hangul((int)$q['total']), '계약일' => $d(date('Y-m-d')), '고객담당자' => (string)$q['contact_name'],
  ];
}

/**
 * 계약서 양식(.hwpx)의 {{이름}} 을 견적 값으로 바꾼 파일을 만든다.
 * 한글이 한 낱말을 여러 조각으로 나눠 저장하면 못 찾는다 — 양식의 {{…}} 는 서식을 섞지 말고 한 번에 쳐 넣는다.
 */
function bq_contract_build(PDO $pdo, array $me, int $id): array {
  $q = bq_raw($pdo, $id);
  if (!is_file(BQ_CONTRACT_TPL)) throw new Exception('계약서 양식이 없습니다 — sitequote/templates/contract.hwpx 를 넣어 주세요 (README 의 계약서 절).');
  $stored = 'c' . $id . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)) . '.hwpx';
  $out = bq_dir('contract') . '/' . $stored;
  if (!@copy(BQ_CONTRACT_TPL, $out)) throw new Exception('계약서 파일을 만들 수 없습니다 (var/sitequote 쓰기 권한).');
  $zip = new ZipArchive();
  if ($zip->open($out) !== true) throw new Exception('계약서 양식(.hwpx)을 열 수 없습니다.');
  $map = [];
  foreach (bq_contract_values($q) as $k => $v) $map['{{' . $k . '}}'] = htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
  $hits = 0; $parts = [];
  for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = $zip->getNameIndex($i);
    if (preg_match('#^Contents/section\d+\.xml$#', $name)) $parts[] = $name;
  }
  foreach ($parts as $name) {
    $xml = $zip->getFromName($name);
    $new = str_replace(array_keys($map), array_values($map), $xml, $n);
    if (!$n) continue;
    $hits += $n;
    // 줄 배치 캐시를 남기면 바뀐 글이 옛 폭으로 겹쳐 보인다 — 지우면 한글이 열 때 다시 계산한다
    $zip->addFromString($name, preg_replace('#<hp:linesegarray>.*?</hp:linesegarray>#s', '', $new));
  }
  $zip->close();
  if (!$hits) { @unlink($out); throw new Exception('계약서 양식에서 {{고객사}} 같은 자리를 하나도 찾지 못했습니다.'); }
  if ($q['contract_file'] !== '') @unlink(bq_dir('contract') . '/' . $q['contract_file']);
  $safe = trim(preg_replace('/[\\\\\/:*?"<>|\s]+/u', '_', (string)$q['customer']), '_');
  $name = ($safe !== '' ? $safe . '_' : '') . '유지보수계약서_' . substr((string)($q['period_from'] ?: date('Y-m-d')), 0, 4) . '.hwpx';
  $pdo->prepare("UPDATE bq_quotes SET contract_file = ?, contract_name = ?, contract_state = IF(contract_state = '', 'requested', contract_state),
                        updated_at = NOW(), updated_by = ? WHERE id = ?")->execute([$stored, $name, (string)$me['email'], $id]);
  bq_event($pdo, $id, $me, "계약서를 만들었습니다: {$name}");
  return ['contract_name' => $name, 'replaced' => $hits];
}

/* ── 홈페이지 수신 ─────────────────────────────────────────────────────────────── */

/**
 * 홈페이지가 보낸 문의 한 건을 접수 상태의 견적으로 만든다. 같은 글(source + ext_id)이 다시 오면 그 견적 id 를 돌려준다.
 * @return array{id:int, duplicate:bool}
 */
function bq_inbound(PDO $pdo, array $p): array {
  $clip = fn(string $k, int $n) => mb_substr(trim((string)($p[$k] ?? '')), 0, $n);
  $kind = $clip('kind', 20) ?: '문의';
  $source = 'homepage:' . $kind;
  $ext = $clip('ext_id', 80);
  $company = $clip('company', 200); $name = $clip('name', 100);
  $message = trim((string)($p['message'] ?? ''));
  if ($company === '' && $name === '' && $message === '') throw new Exception('업체명·이름·내용이 모두 비어 있습니다.');
  $subject = $clip('title', 300) ?: trim(($company ?: $name) . ' ' . $kind);
  // 기존 고객사 이름과 같으면 그 사이트에 붙여 둔다(틀리면 화면에서 바꾼다)
  $siteId = null;
  if ($company !== '') {
    $st = $pdo->prepare("SELECT id FROM lab_sites WHERE archived = 0 AND (customer = ? OR name = ?) ORDER BY id LIMIT 1");
    $st->execute([$company, $company]);
    $siteId = $st->fetchColumn() ?: null;
  }
  try {
    $pdo->prepare("INSERT INTO bq_quotes (type, status, site_id, customer, contact_name, contact_phone, contact_email, subject, inquiry, source, ext_id, ext_url, created_at, created_by)
                   VALUES ('new', 'received', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'inbound')")
        ->execute([$siteId, $company ?: $name, $name, $clip('phone', 60), $clip('email', 200), $subject, $message, $source, $ext === '' ? null : $ext, $clip('url', 500)]);
  } catch (PDOException $e) {
    if ($e->getCode() !== '23000' || $ext === '') throw $e;
    $st = $pdo->prepare("SELECT id FROM bq_quotes WHERE source = ? AND ext_id = ?");
    $st->execute([$source, $ext]);
    return ['id' => (int)$st->fetchColumn(), 'duplicate' => true];
  }
  $id = (int)$pdo->lastInsertId();
  bq_event($pdo, $id, null, "홈페이지 {$kind} 수신");
  return ['id' => $id, 'duplicate' => false, 'kind' => $kind, 'title' => $subject, 'who' => trim($company . ' ' . $name)];
}

function bq_quote_url(int $id): string {
  return 'sitequote/index.php?quote=' . $id;
}

function bq_notify_inquiry(array $r): void {
  try {
    require_once __DIR__ . '/../core/push.php';
    push_send(['kind' => 'sitequote.inquiry', 'title' => "새 {$r['kind']} · " . mb_strimwidth((string)$r['title'], 0, 60, '…'),
               'body' => $r['who'] !== '' ? $r['who'] . ' 님의 문의가 들어왔습니다.' : '홈페이지 문의가 들어왔습니다.',
               'url' => bq_quote_url((int)$r['id']), 'tag' => 'sitequote-' . (int)$r['id']]);
  } catch (Throwable $e) {
    error_log('[sitequote] 알림 실패: ' . $e->getMessage());
  }
}

/* ── 계약서: 이전 계약서를 가져와 AI 가 고쳐 쓴다 (2026-12-24) ─────────────────────────────── */

/**
 * 고쳐 쓸 바탕이 되는 이전 계약서 — 이 견적에 직접 붙인 파일이 먼저, 없으면 같은 사이트의 앞선 유지보수 견적에 남은 계약서(hwpx · docx).
 * 돌려주는 값의 path 는 서버 경로라 화면에는 bq_contract_src_public() 으로 걸러 보낸다.
 */
function bq_contract_source(PDO $pdo, array $q): ?array {
  foreach (bq_ref_rows($pdo, (int)$q['id'], 'contract') as $r) {
    $path = bq_dir('ref') . '/' . $r['stored'];
    if (is_file($path)) return ['from' => 'ref', 'ref' => (int)$r['id'], 'name' => $r['name'], 'path' => $path, 'ext' => strtolower(pathinfo($r['stored'], PATHINFO_EXTENSION))];
  }
  if (empty($q['site_id'])) return null;
  $st = $pdo->prepare("SELECT id, quote_no, period_from, period_to, contract_file, contract_name FROM bq_quotes
                       WHERE type = 'renew' AND site_id = ? AND id <> ? AND contract_file <> ''
                       ORDER BY COALESCE(period_from, DATE(created_at)) DESC, id DESC");
  $st->execute([(int)$q['site_id'], (int)$q['id']]);
  foreach ($st as $p) {
    if ($q['period_from'] && $p['period_from'] && $p['period_from'] >= $q['period_from']) continue;   // 이 견적보다 뒤 기간의 계약서는 '이전'이 아니다
    $ext = strtolower(pathinfo($p['contract_file'], PATHINFO_EXTENSION));
    $path = bq_dir('contract') . '/' . $p['contract_file'];
    if (in_array($ext, BQ_CREF_EXT, true) && is_file($path)) {
      return ['from' => 'quote', 'quote_id' => (int)$p['id'], 'quote_no' => (string)$p['quote_no'], 'period' => trim(($p['period_from'] ?: '?') . ' ~ ' . ($p['period_to'] ?: '?')),
              'name' => $p['contract_name'], 'path' => $path, 'ext' => $ext];
    }
  }
  return null;
}

function bq_contract_src_public(?array $src): ?array {
  if (!$src) return null;
  unset($src['path']);
  return $src;
}

/**
 * 문서 XML 에서 글자를 찾아 바꾼다. hwpx(<hp:t>) · docx(<w:t>) 둘 다 한 낱말이 서식 조각 여러 개로 나뉘어 저장되므로,
 * 문단 하나의 조각을 이어 붙인 글에서 찾고, 바뀐 글은 첫 조각에 넣고 나머지 조각에서는 그 부분만 뺀다(서식은 첫 조각 것을 따른다).
 * 띄어쓰기가 다르게 적혀도 찾도록, 못 찾으면 공백을 빼고 한 번 더 찾는다.
 * @param array $edits [['find' => , 'replace' => ], …]  @return array [새 XML, 편집마다 바꾼 횟수]
 */
function bq_doc_replace(string $xml, array $edits, string $ext): array {
  $t = $ext === 'docx' ? 'w:t' : 'hp:t';
  $p = $ext === 'docx' ? 'w:p' : 'hp:p';
  $parts = preg_split('#(<' . $t . '(?:\s[^>]*)?>[^<]*</' . $t . '>)#u', $xml, -1, PREG_SPLIT_DELIM_CAPTURE);
  if ($parts === false) return [$xml, array_fill(0, count($edits), 0)];
  // 문단 묶기 — 글 조각 사이에 문단 경계나 (속에 다른 태그가 든) 복잡한 글 조각이 끼면 끊는다
  $lines = []; $cur = [];
  foreach ($parts as $i => $part) {
    if ($i % 2 === 1) { $cur[] = $i; continue; }
    if ($part !== '' && preg_match('#</?' . $p . '[\s>/]|<' . $t . '[\s>/]#', $part)) { if ($cur) $lines[] = $cur; $cur = []; }
  }
  if ($cur) $lines[] = $cur;
  $dec = fn(string $s) => html_entity_decode($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
  $enc = fn(string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
  $open = $ext === 'docx' ? '<w:t xml:space="preserve">' : '<hp:t>';
  $text = [];   // 조각 색인 → 글
  foreach ($lines as $line) foreach ($line as $i) $text[$i] = $dec(preg_replace('#^<[^>]+>|</[^>]+>$#', '', $parts[$i]));
  $changed = [];
  $hits = [];
  foreach ($edits as $n => $e) {
    $find = (string)$e['find']; $rep = (string)$e['replace'];
    $hits[$n] = 0;
    if (trim($find) === '' || $find === $rep) continue;
    foreach ([false, true] as $loose) {
      $needle = $loose ? preg_replace('/\s+/u', '', $find) : $find;
      if ($needle === '') continue;
      foreach ($lines as $line) {
        $guard = 0;
        $from = 0;
        while ($guard++ < 50) {
          // 문단 글과, 글자마다 [조각, 조각 안 자리] 지도
          $chars = []; $map = [];
          foreach ($line as $i) {
            $cs = preg_split('//u', $text[$i], -1, PREG_SPLIT_NO_EMPTY);
            foreach ($cs as $k => $c) { if ($loose && preg_match('/^\s$/u', $c)) continue; $chars[] = $c; $map[] = [$i, $k]; }
          }
          $hay = implode('', $chars);
          $pos = mb_strpos($hay, $needle, $from);
          if ($pos === false) break;
          $len = mb_strlen($needle);
          [$i0, $k0] = $map[$pos]; [$i1, $k1] = $map[$pos + $len - 1];
          foreach ($line as $i) {
            if ($i < $i0 || $i > $i1) continue;
            $cs = preg_split('//u', $text[$i], -1, PREG_SPLIT_NO_EMPTY);
            $a = $i === $i0 ? $k0 : 0; $b = $i === $i1 ? $k1 : count($cs) - 1;
            $text[$i] = implode('', array_slice($cs, 0, $a)) . ($i === $i0 ? $rep : '') . implode('', array_slice($cs, $b + 1));
            $changed[$i] = true;
          }
          $hits[$n]++;
          // 바꾼 글 뒤부터 다시 찾는다 — 바꾼 글 안에 찾는 말이 들어 있어도 되풀이하지 않게
          $from = $pos + mb_strlen($loose ? preg_replace('/\s+/u', '', $rep) : $rep);
        }
      }
      if ($hits[$n]) break;
    }
  }
  foreach (array_keys($changed) as $i) $parts[$i] = $open . $enc($text[$i]) . '</' . $t . '>';
  return [implode('', $parts), $hits];
}

/** 이전 계약서를 복사해 $edits 대로 고친 새 계약서를 이 견적의 계약서로 둔다. $edits 에 hits(바꾼 횟수)를 채워 돌려준다 */
function bq_contract_rewrite(PDO $pdo, array $me, int $id, array $src, array $edits): array {
  $q = bq_raw($pdo, $id);
  $ext = $src['ext'];
  if (!in_array($ext, BQ_CREF_EXT, true)) throw new Exception('hwpx · docx 계약서만 고쳐 쓸 수 있습니다.');
  $stored = 'c' . $id . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
  $out = bq_dir('contract') . '/' . $stored;
  if (!@copy($src['path'], $out)) throw new Exception('계약서 파일을 만들 수 없습니다 (var/sitequote 쓰기 권한).');
  $zip = new ZipArchive();
  if ($zip->open($out) !== true) { @unlink($out); throw new Exception('이전 계약서를 열 수 없습니다 (' . $ext . ' 형식이 아님).'); }
  $pick = $ext === 'docx' ? '#^word/(document|header\d*|footer\d*)\.xml$#' : '#^Contents/section\d+\.xml$#';
  $names = [];
  for ($i = 0; $i < $zip->numFiles; $i++) { $n = $zip->getNameIndex($i); if (preg_match($pick, $n)) $names[] = $n; }
  $total = array_fill(0, count($edits), 0);
  foreach ($names as $name) {
    $xml = (string)$zip->getFromName($name);
    [$new, $hits] = bq_doc_replace($xml, $edits, $ext);
    foreach ($hits as $k => $h) $total[$k] += $h;
    if ($new === $xml) continue;
    // hwpx 는 줄 배치 캐시를 지워야 바뀐 글이 옛 폭으로 겹쳐 보이지 않는다 (bq_contract_build 와 같다)
    if ($ext === 'hwpx') $new = preg_replace('#<hp:linesegarray>.*?</hp:linesegarray>#s', '', $new);
    $zip->addFromString($name, $new);
  }
  $zip->close();
  foreach ($edits as $k => $e) $edits[$k]['hits'] = $total[$k];
  $done = count(array_filter($total));
  if (!$done) { @unlink($out); throw new Exception('이전 계약서에서 바꿀 곳을 하나도 찾지 못했습니다 — 파일이 이 고객사의 계약서가 맞는지 확인해 주세요.'); }
  if ($q['contract_file'] !== '') @unlink(bq_dir('contract') . '/' . $q['contract_file']);
  $safe = trim(preg_replace('/[\\\\\/:*?"<>|\s]+/u', '_', (string)$q['customer']), '_');
  $name = ($safe !== '' ? $safe . '_' : '') . '유지보수계약서_' . substr((string)($q['period_from'] ?: date('Y-m-d')), 0, 4) . '.' . $ext;
  $pdo->prepare("UPDATE bq_quotes SET contract_file = ?, contract_name = ?, contract_state = IF(contract_state = '', 'requested', contract_state),
                        updated_at = NOW(), updated_by = ? WHERE id = ?")->execute([$stored, $name, (string)$me['email'], $id]);
  $miss = count($edits) - $done;
  bq_event($pdo, $id, $me, "이전 계약서({$src['name']})를 AI 로 고쳐 썼습니다: {$name} · 바꾼 곳 {$done}" . ($miss ? " · 못 찾은 곳 {$miss}" : ''));
  return ['name' => $name, 'edits' => $edits, 'done' => $done, 'miss' => $miss];
}

/** 사람이 한글 · 워드에서 손본 계약서를 올려 이 견적의 계약서로 바꾼다 */
function bq_contract_upload(PDO $pdo, array $me, int $id, ?array $file): void {
  $q = bq_raw($pdo, $id);
  $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
  if (in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($err === UPLOAD_ERR_OK && $file['size'] > bq_ref_bytes())) throw new Exception('파일이 너무 큽니다.');
  if ($err !== UPLOAD_ERR_OK) throw new Exception('파일을 받지 못했습니다.');
  $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
  if (!in_array($ext, BQ_CONTRACT_UP_EXT, true)) throw new Exception('계약서는 ' . implode(' · ', BQ_CONTRACT_UP_EXT) . ' 파일로 올려 주세요.');
  $stored = 'c' . $id . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
  if (!move_uploaded_file($file['tmp_name'], bq_dir('contract') . '/' . $stored)) throw new Exception('파일을 저장하지 못했습니다 (var/sitequote 쓰기 권한).');
  if ($q['contract_file'] !== '') @unlink(bq_dir('contract') . '/' . $q['contract_file']);
  $name = mb_substr(preg_replace('/[\\\\\/:*?"<>|\r\n]+/u', '_', (string)$file['name']), -255);
  $pdo->prepare("UPDATE bq_quotes SET contract_file = ?, contract_name = ?, contract_state = IF(contract_state = '', 'requested', contract_state),
                        updated_at = NOW(), updated_by = ? WHERE id = ?")->execute([$stored, $name, (string)$me['email'], $id]);
  bq_event($pdo, $id, $me, "계약서 파일을 올렸습니다: {$name}");
}

/* ── 산출물 내려받기: 견적서 · 계약서 (2026-12-24) ─────────────────────────────────────── */

/** 한 건의 견적서 · 계약서 — 파일이 하나면 그 파일, 둘이면 zip 으로 묶어 보낸다 */
function bq_outputs_send(PDO $pdo, int $id): void {
  $q = bq_raw($pdo, $id);
  $files = []; $notes = [];   // zip 안 이름 → 서버 경로
  foreach ([['quote', $q['file_path'], $q['file_name']], ['contract', $q['contract_file'], $q['contract_name']]] as [$kind, $stored, $name]) {
    if ($stored === '') continue;
    $path = bq_dir($kind) . '/' . $stored;
    if (is_file($path)) $files[isset($files[$name]) ? '(2) ' . $name : $name] = $path;
    else $notes[] = "{$name} — 서버에 파일이 없어 담지 못했습니다.";
  }
  if (!$files) throw new Exception('내려받을 견적서 · 계약서 파일이 없습니다.');
  if (count($files) === 1 && !$notes) sitehub_report_send(reset($files), (string)array_key_first($files));

  $tmp = bq_dir('tmp') . '/out_' . bin2hex(random_bytes(8)) . '.zip';
  register_shutdown_function(fn() => @unlink($tmp));   // 받다가 끊겨도 남지 않게
  $zip = new ZipArchive();
  if ($zip->open($tmp, ZipArchive::CREATE) !== true) throw new Exception('묶음 파일을 만들 수 없습니다 (var/sitequote 쓰기 권한).');
  foreach ($files as $as => $path) $zip->addFile($path, $as);
  if ($notes) $zip->addFromString('담지 못한 파일.txt', "\u{FEFF}" . implode("\r\n", $notes) . "\r\n");
  if (!$zip->close()) throw new Exception('묶음 파일을 만들지 못했습니다.');
  $name = trim(preg_replace('/[\\\\\/:*?"<>|\s]+/u', '_', (string)$q['customer']), '_. ') . '_산출물.zip';
  header('Content-Type: application/zip');
  header('Content-Length: ' . filesize($tmp));
  header("Content-Disposition: attachment; filename=\"outputs.zip\"; filename*=UTF-8''" . rawurlencode($name));
  header('Cache-Control: no-store');
  while (ob_get_level()) ob_end_clean();
  readfile($tmp);
  exit;
}

/* ── 검수: 발행 전에 화면으로 미리 본다 (2026-12-24) ─────────────────────────────────────── */

/** 발행하면 나올 견적서 · 견적상세내역의 내용 — 화면이 문서 모양으로 그린다. 파일은 만들지 않고 견적번호도 매기지 않는다 */
function bq_preview(array $q): array {
  $data = (json_decode((string)$q['data'], true) ?: []) + ['items' => [], 'manager' => '', 'discount' => 0, 'rounding' => 0, 'remarks' => '', 'schedule' => '', 'excluded' => '', 'basis' => '', 'cost_public' => 1];
  if (!$data['items']) throw new Exception('품목을 한 줄 이상 넣고 저장한 뒤 검수하세요.');
  if (trim((string)$q['subject']) === '' || trim((string)$q['customer']) === '') throw new Exception('업체명과 건명을 적어 주세요.');
  if (trim((string)$data['manager']) === '') throw new Exception('견적서의 담당자를 적어 주세요. 예: 홍길동 책임(043-219-0000)');
  $date = $q['quote_date'] ?: date('Y-m-d');
  $spec = bq_spec(['quote_date' => $date] + $q, $data);
  $blocks = [];
  foreach ($spec['items'] as $it) {
    $lines = explode("\n", (string)$it['desc']);
    $blocks[] = ['title' => trim(ltrim(array_shift($lines), '* ')), 'lines' => array_map(fn($l) => trim($l), $lines),
                 'amount' => array_key_exists('amount', $it) ? (int)$it['amount'] : null, 'hide' => !empty($it['hide_in_quote']), 'full' => !empty($it['full'])];
  }
  return [
    'quote_no' => (string)$q['quote_no'], 'customer' => (string)$q['customer'], 'subject' => (string)$q['subject'], 'date' => $date, 'manager' => (string)$data['manager'],
    'period' => $q['period_from'] && $q['period_to'] ? $q['period_from'] . ' ~ ' . $q['period_to'] : '',
    'blocks' => $blocks, 'detail' => $spec['detail'], 'excluded' => $spec['excluded'], 'basis' => $spec['basis'],
    'calc' => bq_calc($data), 'discount' => (float)$data['discount'], 'rounding' => (int)$data['rounding'], 'cost_public' => !empty($data['cost_public']), 'split' => $spec['split_amount'],
    'file_name' => bq_file_name(['quote_no' => $q['quote_no'] !== '' ? $q['quote_no'] : '-000'] + $q, $date, 'xlsx'), 'reissue' => $q['file_path'] !== '',
  ];
}

/** 검수에서 AI 가 고친 품목 · 조건을 저장한다 — 견적서의 담당자 · 원가산출 여부 · 소계 표시 방식 · AI 기록은 그대로 둔다. 돌려주는 값은 고치기 전 문서(되돌리기용) */
function bq_apply_doc(PDO $pdo, array $me, int $id, array $doc): array {
  $q = bq_raw($pdo, $id);
  $old = json_decode((string)$q['data'], true) ?: [];
  $keep = array_diff_key($old, array_flip(['items', 'discount', 'rounding', 'remarks', 'schedule', 'excluded', 'basis']));
  $new = bq_clean_doc($doc + ['manager' => (string)($old['manager'] ?? ''), 'cost_public' => $old['cost_public'] ?? 1, 'split_amount' => $old['split_amount'] ?? 0]);
  if (!$new['items']) throw new Exception('AI 가 품목을 비워 보냈습니다 — 저장하지 않았습니다.');
  $data = $new + $keep;
  $pdo->prepare("UPDATE bq_quotes SET data = ?, total = ?, updated_at = NOW(), updated_by = ? WHERE id = ?")
      ->execute([json_encode($data, JSON_UNESCAPED_UNICODE), bq_calc($new)['total'], (string)$me['email'], $id]);
  return array_intersect_key($old, array_flip(['items', 'discount', 'rounding', 'remarks', 'schedule', 'excluded', 'basis']));
}

/**
 * 계약서 검수용 본문 — 이전 계약서에 $edits 를 적용한 글을 문단마다 한 줄로. 바뀐 곳은 \u{E000}편집 번호\u{E002} 로 남겨 화면이 그 자리에 옛말 · 새말을 색으로 보인다.
 * 파일은 만들지 않는다. $edits 에 hits(바꾼 횟수)를 채워 함께 돌려준다.
 */
function bq_contract_preview(array $src, array $edits): array {
  $ext = $src['ext'];
  if (!in_array($ext, BQ_CREF_EXT, true)) throw new Exception('hwpx · docx 계약서만 고쳐 쓸 수 있습니다.');
  $zip = new ZipArchive();
  if ($zip->open($src['path']) !== true) throw new Exception('이전 계약서를 열 수 없습니다 (' . $ext . ' 형식이 아님).');
  $pick = $ext === 'docx' ? '#^word/document\.xml$#' : '#^Contents/section\d+\.xml$#';
  $all = $ext === 'docx' ? '#^word/(document|header\d*|footer\d*)\.xml$#' : $pick;
  $names = [];
  for ($i = 0; $i < $zip->numFiles; $i++) { $n = $zip->getNameIndex($i); if (preg_match($all, $n)) $names[] = $n; }
  natsort($names);
  // 자리 표시는 편집 번호만 — 옛말 · 새말을 본문에 넣으면 뒤의 편집이 그 글자에 또 걸린다
  $marked = [];
  foreach ($edits as $k => $e) $marked[] = ['find' => $e['find'], 'replace' => "\u{E000}{$k}\u{E002}"];
  $total = array_fill(0, count($edits), 0);
  $lines = [];
  foreach ($names as $name) {
    [$xml, $hits] = bq_doc_replace((string)$zip->getFromName($name), $marked, $ext);
    foreach ($hits as $k => $h) $total[$k] += $h;
    if (!preg_match($pick, $name)) continue;   // 머리글 · 바닥글은 횟수만 세고 본문에는 넣지 않는다
    $xml = preg_replace('#</(w:p|hp:p|hp:tc|w:tc)>#', "\n", $xml);
    $xml = preg_replace('#<(w:tab|hp:tab)[^>]*/>#', "\t", $xml);
    foreach (preg_split('/\R/u', html_entity_decode(preg_replace('#<[^>]+>#', '', $xml), ENT_QUOTES | ENT_XML1, 'UTF-8')) as $l) {
      $l = trim(preg_replace('/[ \t]+/u', ' ', $l));
      if ($l !== '') $lines[] = mb_substr($l, 0, 4000);
      if (count($lines) >= 3000) break 2;
    }
  }
  $zip->close();
  foreach ($edits as $k => $e) $edits[$k]['hits'] = $total[$k];
  $done = count(array_filter($total));
  return ['lines' => $lines, 'edits' => $edits, 'done' => $done, 'miss' => count($edits) - $done, 'src_name' => $src['name']];
}

/** 화면이 돌려보낸 편집 목록 다듬기 — 검수한 그대로 발행하되 모양만 확인한다 */
function bq_contract_edits($in): array {
  $out = [];
  foreach (is_array($in) ? $in : [] as $x) {
    if (!is_array($x)) continue;
    $find = (string)($x['find'] ?? ''); $rep = (string)($x['replace'] ?? '');
    if (trim($find) === '' || $find === $rep || mb_strlen($find) > 2000 || mb_strlen($rep) > 4000) continue;
    $out[] = ['find' => $find, 'replace' => $rep, 'why' => mb_substr((string)($x['why'] ?? ''), 0, 200)];
    if (count($out) >= 80) break;
  }
  return $out;
}
