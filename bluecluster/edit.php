<?php
/**
 * ClusterAgent — 새 작업 등록.
 */
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib/repo.php';
require_once __DIR__ . '/lib/pages.php';

$me = bcl_require_login();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$input = ['title' => '', 'instructions' => '', 'model' => BCL_MODEL_DEFAULT, 'effort' => BCL_EFFORT_DEFAULT];
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = array_merge($input, array_intersect_key($_POST, $input));
    if (!bcl_csrf_valid((string)($_POST['_csrf'] ?? ''))) {
        $errors[] = '요청이 만료되었습니다. 새로고침 후 다시 시도하세요.';
    } else {
        $result = bcl_page_submit(bcl_db(), $me['email'], $input);
        if ($result['job_key']) {
            header('Location: view.php?id=' . urlencode($result['job_key']));
            exit;
        }
        $errors = $result['errors'];
    }
}

bcl_page_head($me, '새 작업 · ClusterAgent');
?>
<div class="wrap narrow">
  <div class="crumb"><a href="index.php">ClusterAgent</a> <span>›</span> <span>새 작업</span></div>

  <?php if ($errors): ?>
    <div class="banner bad" role="alert"><?php foreach ($errors as $error): ?><span><?= h($error) ?></span><?php endforeach; ?></div>
  <?php endif; ?>

  <form class="form" method="post">
    <input type="hidden" name="_csrf" value="<?= h(bcl_csrf_token()) ?>">
    <div class="card">
      <div class="field">
        <label for="f_title">제목</label>
        <input type="text" id="f_title" name="title" maxlength="200" required value="<?= h($input['title']) ?>">
      </div>
      <div class="field">
        <label for="f_instructions">지시</label>
        <textarea id="f_instructions" name="instructions" rows="12" required><?= h($input['instructions']) ?></textarea>
      </div>
      <div class="field">
        <div class="field-row">
          <div class="field">
            <label for="f_model">모델</label>
            <select id="f_model" name="model">
              <?php foreach ([BCL_AUTO, ...BCL_MODELS] as $model): ?>
                <option value="<?= h($model) ?>"<?= $model === $input['model'] ? ' selected' : '' ?>><?= h($model === BCL_AUTO ? '자동 (리더가 고름)' : $model) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label for="f_effort">추론 깊이</label>
            <select id="f_effort" name="effort">
              <?php foreach ([BCL_AUTO, ...BCL_EFFORTS] as $effort): ?>
                <option value="<?= h($effort) ?>"<?= $effort === $input['effort'] ? ' selected' : '' ?>><?= h($effort === BCL_AUTO ? '자동 (리더가 고름)' : $effort) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <p class="help">자동이면 리더가 태스크마다 일에 맞는 모델과 추론 깊이를 고릅니다. 직접 고르면 모든 태스크에 그 값을 씁니다. 고른 값이 PC 주인이 정한 상한보다 높으면 그 PC에서는 상한까지 낮춰 실행합니다.</p>
      </div>
    </div>
    <div class="form-foot">
      <a class="back" href="index.php">← 목록</a>
      <button type="submit" class="btn primary">작업 올리기</button>
    </div>
  </form>
</div>
<?php
bcl_page_foot();
