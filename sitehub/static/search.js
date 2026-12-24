// 검색창 오른쪽 끝의 × — sitehub(감시) · sitequote · sitecms · siteblog 가 함께 쓴다. 나중에 그려진 검색창에도 먹게 문서에서 받는다
document.addEventListener("click", e => {
  const b = e.target.closest(".search [data-clear]");
  if (!b) return;
  const input = b.parentElement.querySelector("input");
  input.value = "";
  input.dispatchEvent(new Event("input", { bubbles: true }));   // 거르기는 각 화면의 input 처리에 맡긴다
  input.focus();
});
