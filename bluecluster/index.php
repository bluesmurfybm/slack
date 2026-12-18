<?php
/**
 * ClusterAgent — 작업 목록.
 */
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib/repo.php';
require_once __DIR__ . '/lib/pages.php';

$me = bcl_require_login();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$now = time();
$pdo = bcl_db();
$tab = bcl_page_tab($_GET['tab'] ?? null);
$jobs = bcl_page_jobs($pdo, $tab);
$tabs = ['open' => '진행 중', 'closed' => '완료'];
$tiles = bcl_page_cluster($pdo, $now)['tiles'];

bcl_page_head($me, 'ClusterAgent');
?>
<div class="wrap" data-refresh="5">
  <div class="hero">
    <div>
      <h1><span class="hero-ic"><?= file_get_contents(BCL_PORTAL_ROOT . '/styles/icons/bluecluster.svg') ?></span>ClusterAgent</h1>
      <p>PC 여러 대가 나눠 맡는 코딩 작업. 작업을 올리면 리더 PC 가 조각으로 나누고 각 PC 가 시도합니다.</p>
    </div>
    <div class="hero-links">
      <a class="btn" href="nodes.php">PC 목록</a>
      <a class="btn primary" href="edit.php">＋ 새 작업</a>
      <a class="back" href="../index.php">← 대시보드</a>
    </div>
  </div>

  <a class="strip" href="nodes.php">
    <span class="strip-item<?= $tiles['live_nodes'] ? ' live' : '' ?>"><b><?= h($tiles['live_nodes']) ?></b> 살아 있는 PC</span>
    <span class="strip-item"><b><?= h($tiles['running_pieces']) ?></b> 실행 중 조각</span>
    <span class="strip-item"><b><?= h($tiles['pending_pieces']) ?></b> 대기 조각</span>
    <span class="strip-item"><b><?= h($tiles['open_jobs']) ?></b> 열린 작업</span>
    <span class="strip-go">PC 목록 →</span>
  </a>

  <div class="toolbar">
    <nav class="tabs" aria-label="보기">
      <?php foreach ($tabs as $key => $label): ?>
        <a class="tab<?= $tab === $key ? ' on' : '' ?>" href="?tab=<?= h($key) ?>"><?= h($label) ?></a>
      <?php endforeach; ?>
    </nav>
  </div>

<?php if (!$jobs): ?>
  <div class="card empty">
    <h2><?= $tab === 'open' ? '진행 중인 작업이 없습니다' : '완료된 작업이 없습니다' ?></h2>
    <?php if ($tab === 'open'): ?><p>새 작업을 올리면 PC 가 맡아 시작합니다.</p><a class="btn primary" href="edit.php">＋ 새 작업</a><?php endif; ?>
  </div>
<?php else: ?>
  <div class="tbl-wrap">
  <table class="tbl">
    <thead>
      <tr><th>작업</th><th>상태</th><th>조각 진행</th><th class="col-opt">리더 PC</th><th class="col-opt">등록</th><th class="col-opt">완료</th></tr>
    </thead>
    <tbody>
    <?php foreach ($jobs as $job): ?>
      <tr>
        <td class="job-cell">
          <a class="job-title" href="view.php?id=<?= h(urlencode($job['job_id'])) ?>"><?= h($job['title']) ?></a>
          <span class="job-sub"><?= h($job['job_id']) ?> · <?= h($job['submitter']) ?></span>
        </td>
        <td><span class="pill st-<?= h($job['state']) ?>"><?= h(bcl_page_job_state_label($job['state'])) ?></span></td>
        <td><?= bcl_progress_html(bcl_page_piece_progress($job['pieces'])) ?></td>
        <td class="col-opt"><?= h($job['leader'] ?? '-') ?></td>
        <td class="col-opt"><time title="<?= h(bcl_page_time($job['created_at'])) ?>"><?= h(bcl_page_ago($job['created_at'], $now)) ?></time></td>
        <td class="col-opt"><?php if ($job['finished_at'] === null): ?>-<?php else: ?><time title="<?= h(bcl_page_time($job['finished_at'])) ?>"><?= h(bcl_page_ago($job['finished_at'], $now)) ?></time><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php endif; ?>
</div>
<?php
bcl_page_foot();
