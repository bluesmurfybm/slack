// 배경을 눌러 창 닫기 — sitehub · siteblog · sitequote · sitecms 가 같이 쓴다
// 창 안에서 누른 채 배경에서 떼도 브라우저는 배경의 click 으로 알린다 — 누른 곳도 배경이고 끌지 않았을 때만 닫는다
let pressAt = null;
document.addEventListener("pointerdown", e => { pressAt = { el: e.target, x: e.clientX, y: e.clientY }; }, true);
function isBackdropClick(e) {
  return e.target === e.currentTarget && !!pressAt && pressAt.el === e.currentTarget
    && Math.hypot(e.clientX - pressAt.x, e.clientY - pressAt.y) < 6;
}
