/* ClusterAgent 화면 동작. */
(function () {
  "use strict";

  // 사용자 메뉴 여닫기는 core/usermenu.php 가 한다

  // 마크다운 원문을 그린다. 스크립트를 못 불러오면 원문을 그대로 둔다
  if (window.marked && window.DOMPurify) {
    document.querySelectorAll("pre.md-src").forEach(function (src) {
      var box = document.createElement("div");
      box.className = "md";
      // 이미지는 빼서 결과에 적힌 외부 주소를 보는 사람 브라우저가 불러오지 않게 한다
      box.innerHTML = DOMPurify.sanitize(marked.parse(src.textContent, { gfm: true, breaks: true }), {
        ALLOWED_TAGS: ["p", "br", "strong", "em", "del", "a", "ul", "ol", "li", "code", "pre", "blockquote",
          "h1", "h2", "h3", "h4", "hr", "table", "thead", "tbody", "tr", "th", "td"],
        ALLOWED_ATTR: ["href"],
      });
      box.querySelectorAll("a").forEach(function (a) { a.target = "_blank"; a.rel = "noopener"; });
      src.replaceWith(box);
    });
  }

  // data-refresh="초" 가 붙은 본문은 그 간격으로 새로 불러 진행 상황을 따라간다
  var main = document.querySelector("[data-refresh]");
  if (main) {
    setTimeout(function () {
      if (!document.hidden) location.reload();
      else document.addEventListener("visibilitychange", function () { location.reload(); }, { once: true });
    }, parseInt(main.getAttribute("data-refresh"), 10) * 1000);
  }
})();
