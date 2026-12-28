<?php
/**
 * ClusterAgent — 살아 있는 PC 목록.
 */
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib/repo.php';
require_once __DIR__ . '/lib/pages.php';

$me = bcl_require_login();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$cluster = bcl_page_cluster(bcl_db(), time());
$tiles = [
    'live_nodes' => '살아 있는 PC',
    'running_pieces' => '실행 중 태스크',
    'pending_pieces' => '대기 태스크',
    'open_jobs' => '열린 작업',
];

bcl_page_head($me, 'PC 목록 · ClusterAgent');
?>
<div class="wrap" data-refresh="3">
  <div class="hero">
    <div>
      <h1><span class="hero-ic"><?= file_get_contents(BCL_PORTAL_ROOT . '/styles/icons/bluecluster.svg') ?></span>PC 목록</h1>
      <p>마지막 신호가 <?= h(BCL_NODE_TTL_S) ?>초 안에 온 PC 를 살아 있다고 봅니다.</p>
    </div>
    <div class="hero-links">
      <a class="back" href="index.php">← 작업 목록</a>
    </div>
  </div>

  <div class="tiles">
  <?php foreach ($tiles as $key => $label): ?>
    <div class="tile t-<?= h($key) ?>"><b><?= h($cluster['tiles'][$key]) ?></b><span><?= h($label) ?></span></div>
  <?php endforeach; ?>
  </div>

<?php if (!$cluster['cards']): ?>
  <div class="card empty"><h2>살아 있는 PC 가 없습니다</h2><p>PC 에서 노드를 켜면 여기에 나타납니다.</p></div>
<?php else: ?>
  <div class="ncards">
  <?php foreach ($cluster['cards'] as $card): ?>
    <?php $state = !$card['live'] ? 'off' : ($card['idle'] ? 'idle' : 'run'); ?>
    <div class="ncard <?= h($state) ?>">
      <div class="ncard-head">
        <b class="ncard-name"><?= h($card['node_id']) ?></b>
        <span class="pill nst-<?= h($state) ?>"><?= $state === 'off' ? '꺼짐' : ($state === 'idle' ? '쉬는 중' : '실행 중') ?></span>
      </div>
      <div class="muted small"><?= h($card['account']) ?> · <?= $card['addr'] === '' ? '대기 모드' : h($card['addr']) ?></div>
      <?php foreach ($card['leading'] as $job_id): ?>
        <div class="ncard-line">★ 리더 <a href="view.php?id=<?= h(urlencode($job_id)) ?>"><?= h($job_id) ?></a></div>
      <?php endforeach; ?>
      <?php foreach ($card['pieces'] as $piece): ?>
        <div class="ncard-line">▣ <a href="view.php?id=<?= h(urlencode($piece['job_id'])) ?>#tab=graph&amp;piece=<?= h(urlencode($piece['piece_id'])) ?>"><?= h($piece['job_id'] . '/' . $piece['piece_id']) ?></a></div>
      <?php endforeach; ?>
      <?php foreach (['CPU' => $card['used_cpu'], '메모리' => $card['used_mem']] as $name => $used): ?>
        <div class="nbar"><span class="nbar-name"><?= h($name) ?></span><span class="nbar-track"><i class="load-<?= bcl_page_load_level($used) ?>" style="width:<?= h(max(0, min(100, $used))) ?>%"></i></span><span class="nbar-val"><?= h($used) ?>%</span></div>
      <?php endforeach; ?>
      <div class="muted small">마지막 신호 <?= h($card['last_seen']) ?></div>
    </div>
  <?php endforeach; ?>
  </div>
<?php endif; ?>

</div>
<?php
bcl_page_foot();
