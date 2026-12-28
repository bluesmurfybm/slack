<?php
/**
 * SiteBlog 미리 보기 — 저장된 글이 홈페이지에 올라가면 어떻게 보일지를 새 창 한 장으로 보여 준다(홈페이지에는 아무것도 올리지 않는다).
 * 위는 메인 화면 Blue Log 목록의 카드, 아래는 글 화면(blog_view). 홈페이지의 CSS 를 그대로 불러 쓴다.
 * 썸네일(800×500) · 상단 · 하단 배경(1920×300)은 홈페이지가 등록 때 자르는 것과 같은 자리를 이 화면의 스크립트가 잘라 보인다.
 */
require_once __DIR__ . '/guard.php';
$me = sb_require_login();
sitehub_session_release();
header('Cache-Control: no-store');
header('X-Frame-Options: SAMEORIGIN');
$h = 'sitehub_h';
try {
  $pdo = sb_db();
  $p = sb_raw($pdo, (int)($_GET['post'] ?? 0));
} catch (Throwable $e) {
  http_response_code(404);
  exit('글을 찾지 못했습니다.');
}
$v = [];
foreach (sb_photos($pdo, (int)$p['id']) as $f) $v[(int)$f['id']] = substr(md5($f['file']), 0, 6);
$photo = fn($id, $small = false) => "api.php?photo={$id}" . ($small ? '&s=1' : '') . '&v=' . ($v[$id] ?? '');
$p['top_bg'] = $p['bottom_bg'] = '';   // 배경은 아래 스크립트가 잘라 넣는다
$contents = sb_compile($p, $photo, fn($id) => "api.php?video={$id}");
$site = sb_site_url();
// 목록 카드의 요약은 홈페이지(lib/get_newdata.php)가 190바이트를 넘으면 이렇게 자른다
$summary = strlen($p['summary']) > 190 ? mb_strcut($p['summary'], 0, 194) . '...' : $p['summary'];
$crops = [];
foreach (['card' => [800, 500], 'top' => [1920, 300], 'bottom' => [1920, 300]] as $k => [$w, $hh]) {
  if ((int)$p["{$k}_photo"]) $crops[$k] = ['src' => $photo((int)$p["{$k}_photo"]), 'pos' => sb_pos((string)$p["{$k}_pos"]), 'w' => $w, 'h' => $hh];
}
$state = ['draft' => '아직 홈페이지에 올리지 않은 글입니다', 'changed' => '홈페이지에 올라간 글과 다릅니다 — 아직 올리지 않은 수정이 있습니다',
          'hidden' => '홈페이지에 등록됨 · 출력안함', 'live' => '홈페이지에 출력 중'][sb_state($p)];
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>미리 보기 — <?= $h($p['title'] ?: $p['topic']) ?></title>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/siteblog.svg">
<?php foreach (['bootstrap.min', 'style', 'blog'] as $css): ?>
<link rel="stylesheet" href="<?= $h($site) ?>/Web/css/<?= $css ?>.css">
<?php endforeach; ?>
<style>
  body{background:#fff;margin:0}
  .sbp-bar{position:sticky;top:0;z-index:1000;display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding:10px 20px;background:#161819;color:#fff;font:500 13px/1.5 Pretendard,'Malgun Gothic',sans-serif;letter-spacing:0}
  .sbp-bar b{font-weight:700}
  .sbp-bar span{color:#c4c8cc}
  .sbp-bar a,.sbp-bar button{margin:0;padding:6px 12px;border:1px solid #6d767e;border-radius:6px;background:none;color:#fff;font:inherit;cursor:pointer;text-decoration:none}
  .sbp-bar a:hover,.sbp-bar button:hover{background:#2c2f32;color:#fff}
  .sbp-bar .sp{flex:1}
  .sbp-h{max-width:1140px;margin:0 auto;padding:28px 15px 10px;font:700 13px/1.5 Pretendard,'Malgun Gothic',sans-serif;color:#6d767e;letter-spacing:0}
  .sbp-list{background:#fff;padding-bottom:30px;border-bottom:8px solid #f0f1f2}
  .sbp-list .blog_img img{aspect-ratio:8/5;object-fit:cover;background:#eeeff0}
  body.sbp-m .sbp-frame{max-width:390px;margin:0 auto;box-shadow:0 0 0 1px #dadde0}
</style>
</head>
<body>
<div class="sbp-bar">
  <b>미리 보기</b><span><?= $h($state) ?> · 마지막 저장 <?= $h(substr((string)$p['updated_at'], 5, 11)) ?></span>
  <span class="sp"></span>
  <a href="#sbpCard">목록 카드</a><a href="#sbpView">글 화면</a>
  <button type="button" onclick="location.reload()">새로 고침</button>
</div>

<div class="sbp-list" id="sbpCard">
  <p class="sbp-h">메인 화면 Blue Log 목록에서</p>
  <div class="container blog"><div class="row">
    <div class="col-lg-4 col-6">
      <div class="blog_box">
        <div class="blog_img"><img id="sbpCardImg" src="data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==" alt="" class="img-fluid mx-auto d-block"></div>
        <div class="blog_detail d-flex flex-column">
          <a class="blog_detail_badge">View</a>
          <a class="blog_detail_title"><?= $h($p['title']) ?></a>
          <div class="blog_detail_txt"><?= $h($summary) ?></div>
          <div class="blog_detail_devider"></div>
          <div class="blog_detail_bottom d-flex align-items-center justify-content-between">
            <span class="blog_detail_cate"><?= $h(mb_strtoupper($p['cate_name'])) ?></span>
            <span class="blog_detail_date"><?= $h(str_replace('-', '.', substr((string)$p['post_date'], 0, 7))) ?></span>
          </div>
        </div>
      </div>
    </div>
  </div></div>
</div>

<p class="sbp-h" id="sbpView">글 화면</p>
<div class="sbp-frame">
<div class="blog_view bg-grey">
  <div class="blog_list_top">
    <div class="row"><div class="col-lg-12"><div class="text-center"><h2>Blog</h2><p class="sec_subtitle">블루소프트의 소통과 휴식 공간입니다.</p></div></div></div>
  </div>
  <div class="blog_view_con">
    <?= $contents ?>
  </div>
</div>
<div class="blog_detail-nav"><div class="inner clear"><ul>
  <li><a class="prev disabled">PREV BLOG</a></li><li><a class="list">BLOG LIST</a></li><li><a class="next disabled">NEXT BLOG</a></li>
</ul></div></div>
</div>

<script>
  // 홈페이지 blog_api.php 의 sbapi_crop 과 같은 계산 — 고른 자리(pos)를 남기고 w×h 로 자른다
  const CROPS = <?= json_encode($crops, JSON_UNESCAPED_SLASHES) ?>;
  function crop(c) {
    return new Promise(ok => {
      const im = new Image();
      im.onload = () => {
        const [fx, fy] = c.pos.split(" ").map(Number), s = Math.max(c.w / im.naturalWidth, c.h / im.naturalHeight), cw = c.w / s, ch = c.h / s, cv = document.createElement("canvas");
        cv.width = c.w;
        cv.height = c.h;
        cv.getContext("2d").drawImage(im, (im.naturalWidth - cw) * fx / 100, (im.naturalHeight - ch) * fy / 100, cw, ch, 0, 0, c.w, c.h);
        ok(cv.toDataURL("image/jpeg", .88));
      };
      im.onerror = () => ok("");
      im.src = c.src;
    });
  }
  (async () => {
    if (CROPS.card) document.getElementById("sbpCardImg").src = await crop(CROPS.card) || CROPS.card.src;
    const top = document.querySelector(".blog-detail-top"), bottom = document.querySelector(".blog_view_con .bottom");
    if (CROPS.top && top) top.style.backgroundImage = `linear-gradient(rgba(0,0,0,.42),rgba(0,0,0,.42)),url(${await crop(CROPS.top)})`;
    if (CROPS.bottom && bottom) { bottom.style.backgroundImage = `url(${await crop(CROPS.bottom)})`; bottom.style.height = "300px"; }
  })();
  document.addEventListener("click", e => { if (e.target.closest(".blog_view_con a, .blog_box a, .blog_detail-nav a")) e.preventDefault(); });
</script>
</body>
</html>
