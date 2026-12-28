<?php
/**
 * 유지보수 재계약 보드 (임시) — 지정 계정만(renew_lib.php sitehub_can_renew: 김지안 · 김태주 · 포털 고정 관리자).
 *  - 사이트마다 만료일과 네 단계(견적서 생성 · 견적서 발송 · 계약서 발송 · 계약 체결), 견적서·계약서 파일을 한 줄로.
 *  - 데이터는 renew_api.php, 그림은 static/renew.js.
 */
require_once __DIR__ . '/renew_lib.php';
$me = sitehub_require_login();
sitehub_session_release();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$canRenew    = sitehub_can_renew($me);
$canSync     = false;
$pageTitle   = '유지보수 재계약 보드';
$pageLede    = '사이트마다 견적서 · 계약서가 어디까지 갔는지와 만료일';
$headActions = '<a class="btn-ghost sh-statlink" href="index.php">← 사이트 목록</a>';

if (!$canRenew) {
    http_response_code(403);
    $pageLede = '';
    include __DIR__ . '/views/head.php';
    echo '<main class="wrap"><ul class="list" style="margin-top:24px"><li class="empty"><div class="big">재계약 보드는 지정된 계정만 볼 수 있습니다</div>'
       . '사이트 목록은 <a href="index.php">SiteHub</a> 에서 볼 수 있습니다.</li></ul></main>';
    $scripts = ['core'];
    include __DIR__ . '/views/foot.php';
    exit;
}
include __DIR__ . '/views/head.php';
?>
  <style>
    .rn-top{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:18px 0 12px}
    .rn-temp{background:var(--warn90);color:var(--warn30);font-size:12px;font-weight:700;padding:3px 9px;border-radius:999px}
    .rn-lock{margin-left:auto;font-size:12.5px;color:var(--tx-tertiary);background:var(--bg-card);border:1px solid var(--bo-primary);border-radius:var(--r8);padding:7px 12px}
    .rn-lock b{color:var(--tx-primary)}
    .rn-kpis{grid-template-columns:repeat(5,minmax(0,1fr));margin-bottom:16px}
    .rn-kpis .stat b{font-size:26px}
    .rn-kpis .stat.rn-soon b{color:var(--nega40)}
    .rn-kpis .stat.rn-done b{color:var(--posi40)}
    .rn-kpis .stat i{color:var(--tx-quaternary);font-weight:600}
    .rn-grid{display:grid;grid-template-columns:minmax(0,1fr) 380px;gap:16px;align-items:start}
    .rn-card{background:var(--bg-card);border:1px solid var(--bo-primary);border-radius:var(--r12)}
    .rn-bar{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:14px 16px;border-bottom:1px solid var(--bo-primary)}
    .rn-chip{border:1px solid var(--bo-secondary,var(--bo-primary));background:var(--bg-card);color:var(--tx-secondary);border-radius:999px;padding:6px 13px;font-size:13px;font-weight:600;cursor:pointer;font-family:inherit}
    .rn-chip.on{border-color:var(--cos50);background:var(--cos95);color:var(--cos40)}
    .rn-bar .rn-hint{margin-left:auto;font-size:12px;color:var(--tx-quaternary)}
    .rn-scroll{overflow-x:auto}
    .rn-tbl{width:100%;border-collapse:collapse;font-size:13.5px;min-width:760px}
    .rn-tbl th{text-align:left;font-size:12px;font-weight:600;color:var(--tx-quaternary);padding:11px 16px;border-bottom:1px solid var(--bo-primary);white-space:nowrap}
    .rn-tbl td{padding:13px 16px;border-bottom:1px solid var(--bo-primary);vertical-align:middle;white-space:nowrap}
    .rn-tbl tbody tr{cursor:pointer}
    .rn-tbl tbody tr:hover{background:var(--bg-subtle)}
    .rn-tbl tbody tr.on{background:var(--cos95)}
    .rn-tbl td.rn-name{white-space:normal;min-width:150px}
    .rn-name b{display:block;font-weight:700;color:var(--tx-primary)}
    .rn-name span{font-size:12px;color:var(--tx-quaternary)}
    .rn-dd{display:inline-block;margin-left:6px;font-size:11.5px;font-weight:700;padding:2px 7px;border-radius:999px;background:var(--bg-subtle);color:var(--tx-tertiary)}
    .rn-dd.red{background:var(--nega95);color:var(--nega40)}
    .rn-dd.warn{background:var(--warn90);color:var(--warn30)}
    .rn-ok{color:var(--posi40);font-weight:600}
    .rn-wait{color:var(--cos40);font-weight:700}
    .rn-no{color:var(--tx-quinary)}
    .rn-foot{padding:11px 16px;font-size:12px;color:var(--tx-quaternary)}
    .rn-empty{padding:40px 16px;text-align:center;color:var(--tx-quaternary)}
    .rn-side{padding:18px;position:sticky;top:84px}
    .rn-side .eyebrow{margin:0}
    .rn-side h2{font-size:19px;margin:2px 0 4px;color:var(--tx-primary)}
    .rn-side .rn-meta{font-size:12.5px;color:var(--tx-tertiary);margin:0 0 14px;line-height:1.6}
    .rn-stage{display:flex;align-items:center;gap:10px;border:1px solid var(--bo-primary);border-radius:var(--r8);padding:9px 12px;margin-bottom:8px;min-height:44px}
    .rn-stage.now{border-color:var(--cos50);box-shadow:0 0 0 3px var(--cos95)}
    .rn-stage input[type=checkbox]{width:17px;height:17px;flex:none;accent-color:var(--cos50)}
    .rn-stage label{font-weight:600;color:var(--tx-primary);flex:1;min-width:0;cursor:pointer}
    .rn-stage.todo label{color:var(--tx-tertiary);font-weight:500}
    .rn-stage input[type=date]{font:inherit;font-size:13px;padding:4px 6px;border:1px solid var(--bo-primary);border-radius:var(--r6);background:var(--bg-card);color:var(--tx-primary)}
    .rn-src{font-size:11.5px;font-weight:700;color:var(--info40,var(--cos40));background:var(--info93,var(--cos95));border-radius:999px;padding:2px 8px;white-space:nowrap}
    .rn-nowtag{font-size:12px;font-weight:700;color:var(--cos40);white-space:nowrap}
    .rn-side h3{font-size:13px;margin:16px 0 8px;color:var(--tx-primary)}
    .rn-file{display:flex;align-items:center;gap:8px;background:var(--bg-subtle);border-radius:var(--r8);padding:8px 10px;margin-bottom:6px}
    .rn-file div{flex:1;min-width:0}
    .rn-file a{display:block;font-size:13px;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .rn-file small{font-size:11.5px;color:var(--tx-quaternary)}
    .rn-up{display:block;width:100%;border:1px dashed var(--bo-tertiary);background:none;border-radius:var(--r8);padding:10px;font:inherit;font-size:13px;color:var(--tx-secondary);cursor:pointer}
    .rn-up:hover{border-color:var(--cos50);color:var(--cos40)}
    .rn-none{font-size:12.5px;color:var(--tx-quaternary);margin:0 0 8px}
    .rn-side textarea{width:100%;box-sizing:border-box;min-height:72px;font:inherit;font-size:13px;padding:8px 10px;border:1px solid var(--bo-primary);border-radius:var(--r8);background:var(--bg-card);color:var(--tx-primary);resize:vertical}
    .rn-links{margin-top:12px;font-size:12.5px;display:flex;gap:12px;flex-wrap:wrap}
    @media (max-width:1080px){.rn-grid{grid-template-columns:minmax(0,1fr)}.rn-side{position:static}.rn-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.rn-lock{margin-left:0}}
  </style>
  <main class="wrap" id="renewRoot">
    <div class="rn-top">
      <span class="rn-temp">임시</span>
      <span class="rn-lock">이 화면은 <b>김지안 책임 · 김태주 책임 · iWorks 최고관리자</b>만 볼 수 있습니다</span>
    </div>
    <div class="stats rn-kpis" id="rnKpis"></div>
    <div class="rn-grid">
      <section class="rn-card">
        <div class="rn-bar" id="rnBar"></div>
        <div class="rn-scroll"><table class="rn-tbl">
          <thead><tr><th>사이트</th><th>현 계약 만료일</th><th>견적서 생성</th><th>견적서 발송</th><th>계약서 발송</th><th>계약 체결</th><th>파일</th></tr></thead>
          <tbody id="rnBody"></tbody>
        </table></div>
        <div class="rn-foot">날짜 = 끝난 단계 · 「대기」 = 지금 할 차례 · — = 아직. 만료일은 SiteHub 계약 탭에서 가져옵니다(연간 · 월간 계약, 보관함 제외).</div>
      </section>
      <aside class="rn-card rn-side" id="rnSide"></aside>
    </div>
    <input type="file" id="rnFile" hidden>
  </main>
<?php $scripts = ['core', 'renew']; include __DIR__ . '/views/foot.php'; ?>
