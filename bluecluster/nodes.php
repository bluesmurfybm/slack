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

$now = time();
$pdo = bcl_db();
$nodes = bcl_nodes_live($pdo, $now);
$cluster = bcl_page_cluster($pdo, $now);
$tiles = [
    'live_nodes' => '살아 있는 PC',
    'running_pieces' => '실행 중 조각',
    'pending_pieces' => '대기 조각',
    'open_jobs' => '열린 작업',
];

bcl_page_head($me, 'PC 목록 · ClusterAgent');
?>
<div class="wrap" data-refresh="3">
  <div class="crumb"><a href="index.php">ClusterAgent</a> <span>›</span> <span>PC 목록</span></div>
  <h1 class="sec-h">살아 있는 PC <span class="muted"><?= count($nodes) ?>대 · 마지막 신호 <?= h(BCL_NODE_TTL_S) ?>초 안</span></h1>

  <div class="tiles">
  <?php foreach ($tiles as $key => $label): ?>
    <div class="tile"><b><?= h($cluster['tiles'][$key]) ?></b><span><?= h($label) ?></span></div>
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
      <?php foreach ($card['leading'] as $job_id): ?>
        <div class="ncard-line">★ 리더 <a href="view.php?id=<?= h(urlencode($job_id)) ?>"><?= h($job_id) ?></a></div>
      <?php endforeach; ?>
      <div class="muted small"><?= h($card['account']) ?></div>
      <?php foreach ($card['pieces'] as $piece): ?>
        <div class="ncard-line">▣ <a href="view.php?id=<?= h(urlencode($piece['job_id'])) ?>#tab=graph&amp;piece=<?= h(urlencode($piece['piece_id'])) ?>"><?= h($piece['job_id'] . '/' . $piece['piece_id']) ?></a></div>
      <?php endforeach; ?>
      <?php foreach (['CPU' => $card['used_cpu'], '메모리' => $card['used_mem']] as $name => $used): ?>
        <div class="nbar"><span class="nbar-name"><?= h($name) ?></span><span class="nbar-track"><i style="width:<?= h(max(0, min(100, $used))) ?>%"></i></span><span class="nbar-val"><?= h($used) ?>%</span></div>
      <?php endforeach; ?>
      <div class="muted small">마지막 신호 <?= h($card['last_seen']) ?></div>
    </div>
  <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php if ($nodes): ?>
  <div class="tbl-wrap">
  <table class="tbl">
    <thead>
      <tr><th>PC</th><th>계정</th><th>주소</th><th>남은 CPU</th><th>남은 메모리</th><th>실행 중</th><th>마지막 신호</th></tr>
    </thead>
    <tbody>
    <?php foreach ($nodes as $node): ?>
      <tr>
        <td><?= h($node['node_id']) ?></td>
        <td><?= h($node['account']) ?></td>
        <td><?= $node['addr'] === '' ? '<span class="muted">대기</span>' : h($node['addr']) ?></td>
        <td><?= h(bcl_page_percent($node['free_cpu'])) ?></td>
        <td><?= h(bcl_page_percent($node['free_mem'])) ?></td>
        <td><?= h($node['running']) ?></td>
        <td><?= h(bcl_page_time($node['last_seen'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php endif; ?>
</div>
<?php
bcl_page_foot();
