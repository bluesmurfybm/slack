<?php
/**
 * ClusterAgent — 시도 하나의 결과·리더와 문답·패치 보기.
 */
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib/repo.php';
require_once __DIR__ . '/lib/files.php';
require_once __DIR__ . '/lib/pages.php';

$me = bcl_require_login();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$attempt = bcl_page_attempt(bcl_db(), (int)($_GET['id'] ?? 0));
if (!$attempt) {
    http_response_code(404);
    bcl_page_head($me, 'ClusterAgent');
    echo '<div class="wrap narrow"><div class="card empty"><h2>시도를 찾을 수 없습니다</h2><p>지워졌거나 주소가 틀렸습니다. <a href="index.php">목록으로</a></p></div></div>';
    bcl_page_foot();
    exit;
}

$messages = $attempt['log'] === null ? [] : bcl_page_conversation($attempt['log']['text']);
$patch_lines = $attempt['patch'] === null ? [] : bcl_page_patch_lines($attempt['patch']['text']);
$download = fn($kind) => 'download.php?attempt=' . $attempt['attempt_id'] . '&kind=' . $kind;

bcl_page_head($me, "{$attempt['piece_id']} #{$attempt['attempt_no']} · {$attempt['job_title']} · ClusterAgent");
?>
<div class="wrap" <?= $attempt['status'] === 'running' ? 'data-refresh="5"' : '' ?>>
  <div class="crumb">
    <a href="index.php">ClusterAgent</a> <span>›</span>
    <a href="view.php?id=<?= h(urlencode($attempt['job_id'])) ?>"><?= h($attempt['job_id']) ?></a> <span>›</span>
    <span><?= h($attempt['piece_id']) ?> #<?= h($attempt['attempt_no']) ?></span>
  </div>

  <header class="vhead card">
    <div class="vtitle">
      <span class="pill st-<?= h($attempt['status']) ?>"><?= h(bcl_page_status_label($attempt['status'])) ?></span>
      <h1><?= h($attempt['piece_id']) ?> #<?= h($attempt['attempt_no']) ?></h1>
      <span class="muted"><?= h($attempt['job_title']) ?></span>
    </div>
    <div class="vmeta">
      <span>PC <?= h($attempt['node_id']) ?></span>
      <span>계정 <?= h($attempt['account']) ?></span>
      <?php if ($attempt['model_used'] !== null): ?><span>모델 <?= h($attempt['model_used']) ?>/<?= h($attempt['effort_used']) ?></span><?php endif; ?>
      <span>시작 <?= h(bcl_page_time($attempt['started'])) ?></span>
      <span>종료 <?= h(bcl_page_time($attempt['ended'])) ?></span>
    </div>
    <?php if ($attempt['files']): ?>
      <div class="links">
        <?php foreach ($attempt['files'] as $kind): ?>
          <a class="btn small" href="<?= h($download($kind)) ?>"><?= h(BCL_DOWNLOAD_KINDS[$kind]['label']) ?> 내려받기</a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </header>

  <section class="card" style="margin-bottom:12px">
    <h2 class="sec-h">결과</h2>
    <?php if ($attempt['result'] === null): ?>
      <p class="muted">결과 파일이 없습니다.</p>
    <?php elseif ($attempt['result']['text'] === ''): ?>
      <p class="muted">결과가 비어 있습니다.</p>
    <?php else: ?>
      <pre class="md-src"><?= h($attempt['result']['text']) ?></pre>
      <?php if ($attempt['result']['cut']): ?><p class="cut-note">앞부분만 보입니다. 전체는 <a href="<?= h($download('result')) ?>">내려받아</a> 확인하세요.</p><?php endif; ?>
    <?php endif; ?>
  </section>

  <section class="card" style="margin-bottom:12px">
    <h2 class="sec-h">리더와 문답 <?php if ($messages): ?><span class="muted"><?= count($messages) ?>개</span><?php endif; ?></h2>
    <?php if ($messages === null): ?>
      <p class="muted">대화 기록을 읽을 수 없습니다. <a href="<?= h($download('log')) ?>">내려받아</a> 확인하세요.</p>
    <?php elseif (!$messages): ?>
      <p class="muted">문답 없음</p>
    <?php else: ?>
      <div class="chat">
        <?php foreach ($messages as $message): ?>
          <div class="msg <?= $message['from'] === $attempt['node_id'] ? 'ask' : 'answer' ?>">
            <div class="msg-meta"><?= h($message['from']) ?> → <?= h($message['to']) ?> · <?= h(bcl_page_time($message['t'])) ?></div>
            <div class="msg-text"><?= h($message['text']) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2 class="sec-h">패치</h2>
    <?php if (!$patch_lines): ?>
      <p class="muted">변경 없음</p>
    <?php else: ?>
      <pre class="diff"><?php foreach ($patch_lines as $line): ?><span class="d-<?= $line['kind'] ?>"><?= h($line['text']) ?></span><?php endforeach; ?></pre>
      <?php if ($attempt['patch']['cut']): ?><p class="cut-note">앞부분만 보입니다. 전체는 <a href="<?= h($download('patch')) ?>">내려받아</a> 확인하세요.</p><?php endif; ?>
    <?php endif; ?>
  </section>
</div>
<script src="https://cdn.jsdelivr.net/npm/marked@15/marked.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/dompurify@3/dist/purify.min.js"></script>
<?php
bcl_page_foot();
