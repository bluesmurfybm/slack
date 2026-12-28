<?php
/**
 * ClusterAgent — 시도 하나의 결과·리더와 문답·서버 명령·변경 내용 보기.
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

$running = $attempt['status'] === 'running';
$tab = bcl_page_attempt_tab($_GET['tab'] ?? null, $running);
$live = bcl_page_live(bcl_db(), $attempt['attempt_id'], 0);
$messages = $attempt['log'] === null ? [] : bcl_page_conversation($attempt['log']['text']);
$talk = bcl_page_split_conversation($messages ?? []);
$patch_lines = $attempt['patch'] === null ? [] : bcl_page_patch_lines($attempt['patch']['text']);
$patch_files = count(array_filter($patch_lines, fn($line) => str_starts_with($line['text'], '+++ ')));
$has_result = $attempt['result'] !== null && $attempt['result']['text'] !== '';

$counts = ['live' => null, 'result' => null, 'chat' => intdiv(count($talk['chat']) + 1, 2) ?: null, 'remote' => count($talk['remote']) ?: null, 'patch' => $patch_files ?: null];
$filled = ['live' => $running || $live['next'] > 0, 'result' => $has_result, 'chat' => $talk['chat'] !== [], 'remote' => $talk['remote'] !== [], 'patch' => $patch_lines !== []];
$file_kind = ['live' => '', 'result' => 'result', 'chat' => 'log', 'remote' => 'log', 'patch' => 'patch'];
$notes = [
    'live' => '작업 PC 의 Claude 가 하는 말과 도구 사용을 몇 초 간격으로 받아 보여 줍니다.',
    'result' => '작업 PC 의 Claude 가 마지막에 남긴 답입니다.',
    'chat' => '태스크를 맡은 Claude 가 막혔을 때 묻고 리더가 답한 내용입니다.',
    'remote' => '이 태스크가 대학 서버에서 실행한 명령입니다.',
    'patch' => '이 시도가 바꾼 코드입니다.' . ($patch_files ? " 파일 {$patch_files}개." : ''),
];
$kind = $file_kind[$tab];
$download = 'download.php?attempt=' . $attempt['attempt_id'] . '&kind=' . $kind;

bcl_page_head($me, "{$attempt['piece_id']} #{$attempt['attempt_no']} · {$attempt['job_title']} · ClusterAgent");
?>
<div class="wrap" <?= $running && $tab !== 'live' ? 'data-refresh="5"' : '' ?>>
  <div class="crumb">
    <a href="index.php">ClusterAgent</a> <span>›</span>
    <a href="view.php?id=<?= h(urlencode($attempt['job_id'])) ?>"><?= h($attempt['job_title']) ?></a> <span>›</span>
    <span><?= h($attempt['piece_id']) ?> 시도 #<?= h($attempt['attempt_no']) ?></span>
  </div>

  <header class="vhead card">
    <div class="vtitle">
      <h1><?= h($attempt['piece_id']) ?> · 시도 #<?= h($attempt['attempt_no']) ?></h1>
      <span class="pill st-<?= h($attempt['status']) ?>"><?= h(bcl_page_status_label($attempt['status'])) ?></span>
    </div>
    <div class="vmeta">
      <span><b>PC</b><?= h($attempt['node_id']) ?></span>
      <span><b>계정</b><?= h($attempt['account']) ?></span>
      <?php if ($attempt['model_used'] !== null): ?><span><b>모델</b><?= h($attempt['model_used']) ?> / <?= h($attempt['effort_used']) ?></span><?php endif; ?>
      <span><b>시작</b><?= h(bcl_page_time($attempt['started'])) ?></span>
      <span><b>종료</b><?= h(bcl_page_time($attempt['ended'])) ?></span>
      <?php if ($attempt['closed_by'] !== null): ?><span><b>닫은 노드</b><?= h($attempt['closed_by']) ?></span><?php endif; ?>
      <?php if ($attempt['redactions']): ?><span><b>마스킹</b><?= h(bcl_page_redactions($attempt['redactions'])) ?></span><?php endif; ?>
    </div>
  </header>

  <nav class="tabs atabs" aria-label="보기">
    <?php foreach (BCL_ATTEMPT_TABS as $key => $label): ?>
      <a class="tab<?= $tab === $key ? ' on' : '' ?><?= $filled[$key] ? '' : ' dim' ?>" href="?id=<?= (int)$attempt['attempt_id'] ?>&amp;tab=<?= h($key) ?>"><?= h($label) ?><?php if ($counts[$key] !== null): ?> <span class="n"><?= (int)$counts[$key] ?></span><?php endif; ?></a>
    <?php endforeach; ?>
  </nav>

  <section class="card">
    <div class="panel-bar">
      <p><?= h($notes[$tab]) ?></p>
      <?php if (in_array($kind, $attempt['files'], true)): ?><a class="btn small" href="<?= h($download) ?>">원본 내려받기</a><?php endif; ?>
    </div>

    <?php if ($tab === 'live'): ?>
      <div class="live<?= $running ? ' on' : '' ?>" data-attempt="<?= (int)$attempt['attempt_id'] ?>"<?= $running ? ' data-reload-on-end' : '' ?>>
        <div class="live-bar">
          <span class="live-dot"></span>
          <span class="live-state"><?= $running ? '실행 중' : '끝난 시도' ?></span>
          <span class="live-pc"><?= h($attempt['node_id']) ?></span>
          <label class="live-follow"><input type="checkbox" checked> 새 출력 따라가기</label>
        </div>
        <pre class="live-out" tabindex="0" aria-live="off"></pre>
        <p class="live-empty"><?= $running ? '아직 받은 출력이 없습니다. 노드가 보내는 대로 여기에 나옵니다.' : '이 시도는 실시간 출력을 남기지 않았습니다. 노드 프로그램이 옛 버전이면 보내지 않습니다.' ?></p>
      </div>
    <?php elseif ($tab === 'result'): ?>
      <?php if ($has_result): ?>
        <pre class="md-src"><?= h(bcl_page_md_src($attempt['result']['text'])) ?></pre>
        <?php if ($attempt['result']['cut']): ?><p class="cut-note">앞부분만 보입니다. 전체는 원본을 내려받아 확인하세요.</p><?php endif; ?>
      <?php else: ?>
        <p class="panel-empty"><?= $running ? '아직 진행 중입니다. 끝나면 여기에 결과가 나옵니다.' : '남긴 결과가 없습니다.' ?></p>
      <?php endif; ?>

    <?php elseif ($tab === 'chat'): ?>
      <?php if ($messages === null): ?>
        <p class="panel-empty">대화 기록을 읽을 수 없습니다. 원본을 내려받아 확인하세요.</p>
      <?php elseif (!$talk['chat']): ?>
        <p class="panel-empty">리더에게 물은 것이 없습니다.</p>
      <?php else: ?>
        <div class="chat">
          <?php foreach ($talk['chat'] as $i => $message): ?>
            <?php $ask = $i % 2 === 0; ?>
            <div class="msg <?= $ask ? 'ask' : 'answer' ?>">
              <div class="msg-meta"><b><?= $ask ? '질문' : '리더의 답' ?></b> <?= h(bcl_page_time($message['t'])) ?></div>
              <pre class="md-src msg-text"><?= h(bcl_page_md_src($message['text'])) ?></pre>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

    <?php elseif ($tab === 'remote'): ?>
      <?php if ($messages === null): ?>
        <p class="panel-empty">대화 기록을 읽을 수 없습니다. 원본을 내려받아 확인하세요.</p>
      <?php elseif (!$talk['remote']): ?>
        <p class="panel-empty"><?= $running ? '아직 진행 중입니다. 끝나면 여기에 나옵니다.' : '서버에서 실행한 명령이 없습니다.' ?></p>
      <?php else: ?>
        <div class="cmds">
          <?php foreach ($talk['remote'] as $command): ?>
            <details class="cmd">
              <summary><b><?= h($command['target']) ?></b><code><?= h(mb_strimwidth($command['command'], 0, 160, '…', 'UTF-8')) ?></code><span><?= h(bcl_page_time($command['t'])) ?></span></summary>
              <pre><?= h($command['command']) ?></pre>
              <p><?= h($command['outcome']) ?></p>
            </details>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

    <?php else: ?>
      <?php if (!$patch_lines): ?>
        <p class="panel-empty"><?= $running ? '아직 진행 중입니다.' : '바꾼 코드가 없습니다.' ?></p>
      <?php else: ?>
        <pre class="diff"><?php foreach ($patch_lines as $line): ?><span class="d-<?= $line['kind'] ?>"><?= h($line['text']) ?></span><?php endforeach; ?></pre>
        <?php if ($attempt['patch']['cut']): ?><p class="cut-note">앞부분만 보입니다. 전체는 원본을 내려받아 확인하세요.</p><?php endif; ?>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>
<?php if (($tab === 'result' && $has_result) || ($tab === 'chat' && $talk['chat'])): ?>
<script src="https://cdn.jsdelivr.net/npm/marked@15/marked.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/dompurify@3/dist/purify.min.js"></script>
<?php endif; ?>
<?php
bcl_page_foot();
