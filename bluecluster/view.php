<?php
/**
 * ClusterAgent — 작업 상세. 태스크별 시도 목록과 결과 내려받기.
 */
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/layout.php';
require_once BCL_PORTAL_ROOT . '/core/board.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib/repo.php';
require_once __DIR__ . '/lib/files.php';
require_once __DIR__ . '/lib/pages.php';

$me = bcl_require_login();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$job = bcl_page_job(bcl_db(), (string)($_GET['id'] ?? ''));
if (!$job) {
    http_response_code(404);
    bcl_page_head($me, 'ClusterAgent');
    echo '<div class="wrap narrow"><div class="card empty"><h2>작업을 찾을 수 없습니다</h2><p>지워졌거나 주소가 틀렸습니다. <a href="index.php">목록으로</a></p></div></div>';
    bcl_page_foot();
    exit;
}

bcl_page_head($me, $job['title'] . ' · ClusterAgent');
?>
<div class="wrap" <?= $job['state'] === 'open' ? 'data-refresh="5" data-sig="' . h(bcl_page_job_sig($job)) . '"' : '' ?>>
  <div class="crumb"><a href="index.php">ClusterAgent</a> <span>›</span> <span><?= h($job['job_id']) ?></span></div>

  <header class="vhead card">
    <div class="vtop">
      <div class="vtitle">
        <span class="pill st-<?= h($job['state']) ?>"><?= h(bcl_page_job_state_label($job['state'])) ?></span>
        <h1><?= h($job['title']) ?></h1>
      </div>
      <div class="vact">
        <?php if ($job['state'] === 'open' && bcl_job_cancelable($job, $me['email'], board_is_admin($me['email']))): ?>
          <form method="post" action="cancel.php" onsubmit="return confirm('이 작업을 취소할까요? 실행 중인 PC 도 곧 멈춥니다.')">
            <input type="hidden" name="_csrf" value="<?= h(bcl_csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= h($job['job_id']) ?>">
            <button type="submit" class="btn small">작업 취소</button>
          </form>
        <?php endif; ?>
        <?php if (bcl_job_retryable($job, $me['email'], board_is_admin($me['email']))): ?>
          <form method="post" action="retry.php" onsubmit="return confirm('끝나지 않은 태스크만 다시 시도할까요? 끝난 태스크의 결과는 그대로 씁니다.')">
            <input type="hidden" name="_csrf" value="<?= h(bcl_csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= h($job['job_id']) ?>">
            <button type="submit" class="btn small">실패한 태스크 다시 시도</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
    <div class="vmeta">
      <span><?= h($job['submitter']) ?> 등록 · <?= h(bcl_page_time($job['created_at'])) ?></span>
      <span>모델 <?= h(bcl_page_target_label($job['model'])) ?> · 추론 깊이 <?= h(bcl_page_target_label($job['effort'])) ?></span>
      <span>리더 PC <?= h($job['leader'] ?? '-') ?></span>
      <?php if ($job['finished_at']): ?><span><?= h(bcl_page_job_state_label($job['state'])) ?> <?= h(bcl_page_time($job['finished_at'])) ?></span><?php endif; ?>
    </div>
    <?php if ($job['pieces']): ?><div class="vprog"><?= bcl_progress_html(bcl_page_piece_progress($job['pieces'])) ?></div><?php endif; ?>
  </header>

  <?php if ($job['fail_reason'] !== null): ?>
    <div class="banner bad" role="status"><span>실패 이유: <?= h($job['fail_reason']) ?></span></div>
  <?php endif; ?>

  <?php $running_attempts = bcl_page_running_attempts($job); ?>
  <?php if ($running_attempts): ?>
    <section class="card" style="margin-bottom:12px">
      <h2 class="sec-h">지금 실행 중 <span class="muted"><?= count($running_attempts) ?>개</span></h2>
      <div class="live-grid">
      <?php foreach ($running_attempts as $run): ?>
        <div class="live compact on" data-attempt="<?= (int)$run['attempt_id'] ?>">
          <div class="live-bar">
            <span class="live-dot"></span>
            <span class="live-state"><?= h($run['piece_id']) ?></span>
            <span class="live-pc"><?= h($run['node_id']) ?></span>
            <label class="live-follow"><input type="checkbox" checked> 따라가기</label>
            <a class="live-open" href="attempt.php?id=<?= (int)$run['attempt_id'] ?>&amp;tab=live">크게 보기</a>
          </div>
          <pre class="live-out" tabindex="0"></pre>
          <p class="live-empty">아직 받은 출력이 없습니다. 노드가 보내는 대로 여기에 나옵니다.</p>
        </div>
      <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>

  <?php if ($job['summary'] !== null): ?>
    <section class="card job-summary" style="margin-bottom:12px">
      <h2 class="sec-h">리더 요약</h2>
      <pre class="md-src"><?= h(bcl_page_md_src($job['summary'])) ?></pre>
    </section>
  <?php endif; ?>

  <section class="card" style="margin-bottom:12px">
    <?php if ($job['repos']): ?>
      <h2 class="sec-h">저장소 <span class="muted"><?= count($job['repos']) ?>개</span></h2>
      <p style="margin:0 0 16px"><?= h(implode(', ', $job['repos'])) ?></p>
    <?php endif; ?>
    <h2 class="sec-h">지시</h2>
    <div class="prompt-box"><?= h($job['instructions']) ?></div>
  </section>

  <?php $graph = bcl_page_job_graph($job); ?>
  <section class="card">
    <div class="gtop">
      <h2 class="sec-h">태스크 <span class="muted"><?= count(bcl_pieces_in_plan($job['pieces'])) ?>개</span></h2>
      <?php if ($graph): ?>
        <div class="tabs" role="tablist">
          <button type="button" class="tab on" data-gtab="graph">그래프</button>
          <button type="button" class="tab" data-gtab="table">표</button>
        </div>
      <?php endif; ?>
    </div>
    <?php if ($graph): ?>
      <div id="bcl-pane-graph">
        <script type="application/json" id="bcl-graph"><?= bcl_page_graph_json($graph) ?></script>
        <div class="gwrap">
          <div id="bcl-graph-view"></div>
          <aside id="bcl-graph-panel" hidden></aside>
        </div>
      </div>
    <?php endif; ?>
    <div id="bcl-pane-table">
    <?php if (!$job['pieces']): ?><p class="muted">리더 PC 가 아직 태스크를 나누지 않았습니다.</p><?php endif; ?>
    <?php foreach ($job['pieces'] as $piece): ?>
      <?php $ok_label = bcl_page_piece_ok_label($piece); ?>
      <div class="piece<?= $piece['state'] === 'removed' ? ' piece-removed' : '' ?>" id="piece-<?= h($piece['piece_id']) ?>">
        <h3><?= h($piece['piece_id']) ?> <span class="muted"><?= $piece['repo'] === '' ? '' : '· ' . h($piece['repo']) . ' ' ?></span> <span class="pill st-<?= h($piece['state']) ?>"><?= h(bcl_page_status_label($piece['state'])) ?></span>
          <?php if ($ok_label !== ''): ?><span class="pill <?= $piece['ok'] ? 'st-done' : 'st-failed' ?>"><?= h($ok_label) ?></span><?php endif; ?>
          <?php if ($piece['after']): ?><span class="small muted">먼저 끝날 태스크: <?= h(implode(', ', $piece['after'])) ?></span><?php endif; ?>
          <?php if ($piece['model'] !== null || $piece['effort'] !== null): ?><span class="small muted">리더가 고른 모델: <?= h($piece['model'] ?? '-') ?>/<?= h($piece['effort'] ?? '-') ?></span><?php endif; ?>
        </h3>
        <details class="piece-fold"<?= in_array($piece['state'], ['done', 'removed'], true) ? '' : ' open' ?>>
          <summary>태스크 설명</summary>
          <div class="prompt-box piece-desc"><pre class="md-src"><?= h(bcl_page_md_src($piece['desc'])) ?></pre></div>
        </details>
        <?php if (!$piece['attempts']): ?><p class="small muted">시도가 아직 없습니다.</p><?php else: ?>
        <div class="tbl-wrap">
        <table class="tbl">
          <thead>
            <tr><th>시도</th><th>PC</th><th>상태</th><th>모델</th><th>시작</th><th>걸린 시간</th><th>결과</th></tr>
          </thead>
          <tbody>
          <?php foreach ($piece['attempts'] as $attempt): ?>
            <tr>
              <td>#<?= (int)$attempt['attempt_no'] ?></td>
              <td><?= h($attempt['node_id']) ?><?php if ($attempt['token_user']): ?><div class="small muted"><?= h($attempt['token_user']) ?></div><?php endif; ?></td>
              <td><span class="pill st-<?= h($attempt['status']) ?>"><?= h(bcl_page_status_label($attempt['status'])) ?></span></td>
              <td>
                <?php if ($attempt['model_used'] === null): ?>-<?php else: ?>
                  실제 <?= h($attempt['model_used']) ?>/<?= h($attempt['effort_used']) ?>
                  <?php if (bcl_page_lowered(bcl_page_piece_target($job, $piece), $attempt)): ?><span class="small muted">(상한으로 낮춤)</span><?php endif; ?>
                <?php endif; ?>
              </td>
              <td><?= h(bcl_page_time($attempt['started'])) ?></td>
              <td><?= h(bcl_page_duration($attempt['started'], $attempt['ended'] ?? time())) ?></td>
              <td>
                <?php if ($attempt['attempt_id'] === null): ?>-<?php else: ?>
                  <?php if ($attempt['status'] === 'running'): ?>
                    <a class="btn small peek" href="attempt.php?id=<?= (int)$attempt['attempt_id'] ?>&amp;tab=live">실시간 보기</a>
                  <?php else: ?>
                    <a class="btn small" href="attempt.php?id=<?= (int)$attempt['attempt_id'] ?>">보기</a>
                  <?php endif; ?>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
    </div>
  </section>

  <?php if (bcl_page_api_log_visible($job, $me['email'], board_is_admin($me['email']))): ?>
    <?php $api_log = bcl_page_api_log(bcl_db(), $job['job_id']); ?>
    <section class="card" style="margin-top:12px">
      <h2 class="sec-h">봇 API 기록 <span class="muted"><?= count($api_log) ?>줄</span></h2>
      <?php if (!$api_log): ?><p class="muted">봇 임시 토큰으로 온 요청이 없습니다.</p><?php else: ?>
      <div class="tbl-wrap">
      <table class="tbl">
        <thead>
          <tr><th>시각</th><th>메서드</th><th>경로</th><th>묶음</th><th>결과</th></tr>
        </thead>
        <tbody>
        <?php foreach ($api_log as $row): ?>
          <tr>
            <td><?= h($row['created_at']) ?></td>
            <td><?= h($row['method']) ?></td>
            <td><?= h($row['path']) ?></td>
            <td><?= h($row['scope'] === '' ? '-' : $row['scope']) ?></td>
            <td><?= h(bcl_page_api_result_label($row['result'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</div>
<?php if ($job['summary'] !== null || $job['pieces']): ?>
<script src="https://cdn.jsdelivr.net/npm/marked@15/marked.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/dompurify@3/dist/purify.min.js"></script>
<?php endif; ?>
<?php
bcl_page_foot();
