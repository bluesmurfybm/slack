<?php
/**
 * SiteQuote 모듈 DB — 견적 한 건 = bq_quotes 한 행. 신규 견적(new)과 유지보수 갱신(renew)이 같은 표에 있고 화면은 탭으로 가른다.
 *
 *  연결은 sitehub_db() 를 그대로 쓴다 — 유지보수 견적이 lab_sites · lab_site_contracts · lab_site_contacts 를 읽고,
 *  수주하면 계약 탭(lab_site_contracts)에 행을 넣기 때문. 표는 bq_* 로 따로 둔다.
 */

require_once __DIR__ . '/../sitehub/db.php';

const BQ_TYPES    = ['new' => '신규', 'renew' => '유지보수'];   // 진행 기록 '○○ 견적을 등록했습니다' · 화면 탭 이름과 같다
const BQ_STATUSES = ['received' => '접수', 'draft' => '작성 중', 'issued' => '발행', 'won' => '수주', 'lost' => '종결'];
const BQ_CONTRACT_STATES = ['' => '—', 'requested' => '계약서 요청', 'sent' => '계약서 발송', 'signed' => '계약 체결'];

function bq_schema(): array {
  return [
    'bq_quotes' => [
      'comment' => '견적 — 1행 = 견적 1건. 홈페이지 문의로 들어온 신규(new)와 기존 사이트의 유지보수 갱신(renew)',
      'cols' => [
        'id'             => "INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '견적 id'",
        'type'           => "VARCHAR(10) NOT NULL DEFAULT 'new' COMMENT 'new=신규 문의 · renew=유지보수 갱신'",
        'status'         => "VARCHAR(10) NOT NULL DEFAULT 'draft' COMMENT 'received=접수(문의만 들어옴) · draft=작성 중 · issued=발행 · won=수주 · lost=종결'",
        'quote_no'       => "VARCHAR(30) NOT NULL DEFAULT '' COMMENT '견적번호 BLUE{YYMM}-{NNN} — 처음 발행할 때 매긴다'",
        'site_id'        => "INT UNSIGNED NULL COMMENT 'lab_sites.id — 유지보수 견적의 사이트 (신규는 NULL)'",
        'customer'       => "VARCHAR(200) NOT NULL DEFAULT '' COMMENT '업체·기관명'",
        'contact_name'   => "VARCHAR(100) NOT NULL DEFAULT '' COMMENT '고객 담당자'",
        'contact_phone'  => "VARCHAR(60) NOT NULL DEFAULT '' COMMENT '고객 연락처'",
        'contact_email'  => "VARCHAR(200) NOT NULL DEFAULT '' COMMENT '고객 이메일'",
        'subject'        => "VARCHAR(300) NOT NULL DEFAULT '' COMMENT '건명'",
        'inquiry'        => "MEDIUMTEXT NULL COMMENT '문의 원문 (홈페이지에서 받은 글) 또는 요청 메모'",
        'source'         => "VARCHAR(40) NOT NULL DEFAULT 'manual' COMMENT 'manual=직접 등록 · renew=유지보수 갱신 · homepage:<문의 종류>=홈페이지 수신'",
        'ext_id'         => "VARCHAR(80) NULL COMMENT '홈페이지 쪽 글 번호 — 같은 글이 두 번 들어오지 않게 (source, ext_id)'",
        'ext_url'        => "VARCHAR(500) NOT NULL DEFAULT '' COMMENT '홈페이지 관리자 화면의 그 글 주소'",
        'period_from'    => "DATE NULL COMMENT '유지보수 견적의 계약 기간 시작'",
        'period_to'      => "DATE NULL COMMENT '유지보수 견적의 계약 기간 끝'",
        'quote_date'     => "DATE NULL COMMENT '견적일'",
        'data'           => "MEDIUMTEXT NULL COMMENT '견적서 값 JSON {manager, items[{group, name, unit, qty, price(VAT 별도), days, note}], discount(%), rounding, remarks, schedule, excluded, basis, cost_public(0/1), split_amount(0/1)}'",
        'total'          => "BIGINT NOT NULL DEFAULT 0 COMMENT '합계 (원, VAT 포함)'",
        'file_name'      => "VARCHAR(255) NOT NULL DEFAULT '' COMMENT '견적서 파일 이름 (.xlsx 또는 올린 파일)'",
        'file_path'      => "VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'var/sitequote/quote/ 안의 저장 이름'",
        'file_made'      => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=표준 양식으로 만든 파일 · 0=사람이 올린 파일'",
        'contract_state' => "VARCHAR(10) NOT NULL DEFAULT '' COMMENT '계약서 진행 — 빈값 · requested · sent · signed'",
        'contract_url'   => "VARCHAR(500) NOT NULL DEFAULT '' COMMENT '계약서 링크 (공유 드라이브)'",
        'contract_file'  => "VARCHAR(255) NOT NULL DEFAULT '' COMMENT '양식으로 만든 계약서 — var/sitequote/contract/ 안의 저장 이름'",
        'contract_name'  => "VARCHAR(255) NOT NULL DEFAULT '' COMMENT '계약서 파일 이름'",
        'contract_id'    => "INT UNSIGNED NULL COMMENT '수주 뒤 계약 탭에 넣은 lab_site_contracts.id — 두 번 넣지 않게'",
        'assignee'       => "VARCHAR(200) NOT NULL DEFAULT '' COMMENT '우리 담당자 portal_users.email'",
        'note'           => "TEXT NULL COMMENT '내부 메모'",
        'created_at'     => "DATETIME NOT NULL COMMENT '등록(수신) 시각'",
        'created_by'     => "VARCHAR(200) NOT NULL DEFAULT '' COMMENT '등록한 사람 portal_users.email · inbound(홈페이지)'",
        'updated_at'     => "DATETIME NULL COMMENT '마지막 수정 시각'",
        'updated_by'     => "VARCHAR(200) NULL COMMENT '마지막 수정자 portal_users.email'",
        'issued_at'      => "DATETIME NULL COMMENT '마지막 발행 시각'",
      ],
      'keys' => ['PRIMARY KEY (`id`)', 'UNIQUE KEY `uq_ext` (`source`, `ext_id`)', 'KEY `ix_status` (`status`)', 'KEY `ix_site` (`site_id`)', 'KEY `ix_no` (`quote_no`)'],
    ],
    'bq_events' => [
      'comment' => '견적 진행 기록 — 누가 언제 무엇을 (수신·발행·상태 변경·계약)',
      'cols' => [
        'id'        => "BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '기록 id'",
        'quote_id'  => "INT UNSIGNED NOT NULL COMMENT 'bq_quotes.id'",
        'at'        => "DATETIME NOT NULL COMMENT '시각'",
        'user_name' => "VARCHAR(100) NOT NULL DEFAULT '' COMMENT '한 사람 이름 (홈페이지 수신은 홈페이지)'",
        'text'      => "VARCHAR(500) NOT NULL DEFAULT '' COMMENT '한 일'",
      ],
      'keys' => ['PRIMARY KEY (`id`)', 'KEY `ix_quote` (`quote_id`, `id`)'],
    ],
    'bq_refs' => [
      'comment' => '유지보수 견적에 붙인 이전 견적서 — AI 가 품목 · 조건을 옮겨 적을 때 읽는 참고 파일 (고객에게 나가지 않는다)',
      'cols' => [
        'id'         => "INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '파일 id'",
        'quote_id'   => "INT UNSIGNED NOT NULL COMMENT 'bq_quotes.id'",
        'kind'       => "VARCHAR(10) NOT NULL DEFAULT 'quote' COMMENT 'quote=이전 견적서 · contract=이전 계약서(AI 가 고쳐 쓸 바탕)'",
        'name'       => "VARCHAR(255) NOT NULL COMMENT '올린 파일 이름'",
        'stored'     => "VARCHAR(80) NOT NULL COMMENT 'var/sitequote/ref/ 안의 저장 이름(난수)'",
        'size'       => "INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '바이트'",
        'created_at' => "DATETIME NOT NULL COMMENT '올린 시각'",
        'created_by' => "VARCHAR(200) NOT NULL DEFAULT '' COMMENT '올린 사람 portal_users.email'",
      ],
      'keys' => ['PRIMARY KEY (`id`)', 'KEY `ix_quote` (`quote_id`, `id`)'],
    ],
  ];
}

function bq_db(): PDO {
  static $ready = false;
  $pdo = sitehub_db();
  if (!$ready) {
    foreach (bq_schema() as $table => $def) $pdo->exec(sitehub_create_sql($table, $def));
    // 2026-12-24 이전 계약서도 같은 표에 둔다 — 먼저 만들어진 표에는 kind 칸이 없다
    if (!$pdo->query("SHOW COLUMNS FROM bq_refs LIKE 'kind'")->fetch()) {
      $pdo->exec("ALTER TABLE bq_refs ADD COLUMN `kind` " . bq_schema()['bq_refs']['cols']['kind'] . " AFTER `quote_id`");
    }
    $ready = true;
    bq_rename_once();
  }
  return $pdo;
}

/**
 * 모듈 이름이 bluequote 였을 때 포털에 남긴 것을 새 이름으로 한 번 옮긴다 (2026-12-17 SiteQuote 로 이름을 바꿨다).
 *  포털 쪽 표에는 모듈 key 가 글자로 들어 있다 — 알림함(kind · url) · 알림 설정(kind) · 카드 순서 · 카드 묶음.
 *  옮기지 않으면 예전 알림을 눌렀을 때 없는 주소로 가고, 카드가 정해 둔 자리 · 묶음에서 빠진다.
 *  한 번 하고 나면 var/sitequote/.renamed 에 결과를 적고 다시 하지 않는다(다시 하려면 그 파일을 지운다). 실패해도 견적 화면은 열린다.
 */
function bq_rename_once(): void {
  $mark = dirname(__DIR__) . '/var/sitequote/.renamed';
  if (is_file($mark) || !function_exists('portal_db')) return;
  $old = 'bluequote'; $new = 'sitequote'; $n = strlen($old);
  $result = 'ok';
  try {
    $pdo = portal_db();
    // 알림함 — 종류와, 누르면 가는 주소
    $up = $pdo->prepare("UPDATE portal_notification SET kind = ?, url = ? WHERE id = ?");
    foreach ($pdo->query("SELECT id, kind, url FROM portal_notification WHERE kind LIKE '{$old}.%'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
      $url = $r['url'];
      if (is_string($url) && strncmp($url, $old . '/', $n + 1) === 0) $url = $new . substr($url, $n);
      $up->execute([$new . substr((string)$r['kind'], $n), $url, $r['id']]);
    }
    // 알림 설정 — 새 이름으로 이미 정한 사람은 그대로 둔다
    $has = $pdo->prepare("SELECT 1 FROM portal_push_pref WHERE user_id = ? AND kind = ?");
    $up  = $pdo->prepare("UPDATE portal_push_pref SET kind = ? WHERE user_id = ? AND kind = ?");
    foreach ($pdo->query("SELECT user_id, kind FROM portal_push_pref WHERE kind LIKE '{$old}.%'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
      $to = $new . substr((string)$r['kind'], $n);
      $has->execute([$r['user_id'], $to]);
      if (!$has->fetchColumn()) $up->execute([$to, $r['user_id'], $r['kind']]);
    }
    // 카드 순서 — 사람마다 key 를 콤마로 이어 둔 값
    $up = $pdo->prepare("UPDATE portal_users SET tile_order = ? WHERE id = ?");
    foreach ($pdo->query("SELECT id, tile_order FROM portal_users WHERE tile_order LIKE '%{$old}%'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
      $keys = array_map('trim', explode(',', (string)$r['tile_order']));
      if (!in_array($old, $keys, true)) continue;
      $keys = in_array($new, $keys, true)
        ? array_values(array_diff($keys, [$old]))
        : array_map(function ($k) use ($old, $new) { return $k === $old ? $new : $k; }, $keys);
      $up->execute([implode(',', $keys), $r['id']]);
    }
    // 카드 묶음 · 묶음 힌트 적용 기록 — key 가 기본키다. 새 이름이 이미 어딘가에 들어 있으면 그대로 둔다
    foreach (['portal_tile_group_item', 'portal_tile_group_hint'] as $t) {
      $has = $pdo->prepare("SELECT 1 FROM `{$t}` WHERE sys_key = ?");
      $has->execute([$new]);
      if (!$has->fetchColumn()) $pdo->prepare("UPDATE `{$t}` SET sys_key = ? WHERE sys_key = ?")->execute([$new, $old]);
    }
  } catch (Throwable $e) {
    $result = '실패: ' . $e->getMessage();
    error_log('[sitequote] 예전 이름(bluequote)으로 남은 것을 옮기지 못했습니다: ' . $e->getMessage());
  }
  if (!is_dir(dirname($mark))) @mkdir(dirname($mark), 0775, true);
  @file_put_contents($mark, date('Y-m-d H:i:s') . " bluequote → sitequote {$result}\n");
}

function bq_dir(string $sub): string {
  $d = dirname(__DIR__) . '/var/sitequote/' . $sub;
  if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) throw new Exception("저장 폴더를 만들 수 없습니다: var/sitequote/{$sub} (웹서버 계정의 쓰기 권한)");
  return $d;
}

function bq_event(PDO $pdo, int $quoteId, ?array $me, string $text): void {
  $pdo->prepare("INSERT INTO bq_events (quote_id, at, user_name, text) VALUES (?, NOW(), ?, ?)")
      ->execute([$quoteId, (string)($me['name'] ?? '홈페이지'), mb_substr($text, 0, 500)]);
}

/**
 * config.php 는 config.local.php 의 값을 골라서만 넘기므로(그 파일은 고치지 않는다) 이 모듈 설정은 직접 읽는다.
 * 모듈 이름이 bluequote 였을 때 넣어 둔 키(bluequote_*)도 읽는다 — 새 이름(sitequote_*)이 있으면 그것이 먼저다.
 */
function bq_local(string $key, $default = null) {
  static $cfg = null;
  if ($cfg === null) {
    $f = dirname(__DIR__) . '/config.local.php';
    $cfg = is_file($f) ? (array)(require $f) : [];
  }
  if (isset($cfg[$key])) return $cfg[$key];
  if (strncmp($key, 'sitequote_', 10) === 0) return $cfg['bluequote_' . substr($key, 10)] ?? $default;
  return $default;
}
