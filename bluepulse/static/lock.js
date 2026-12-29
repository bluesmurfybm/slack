/* 잠긴 화면. 평가 자료는 이 화면에 오지 않는다 */
if ($("unlock")) {
  $("unlock").onclick = run(async () => {
    say("기기에서 본인 확인을 해 주세요.");
    await confirmDevice("unlock");
    location.reload();
  });
}
if ($("codeForm")) {
  $("codeForm").onsubmit = run(async (e) => {
    await api("lock/redeem", "POST", { code: e.target.code.value });
    e.target.reset();
    allowEnroll(e.target);
  });
}
if ($("passwordForm")) {
  $("passwordForm").onsubmit = run(async (e) => {
    await api("lock/password", "POST", { password: e.target.password.value });
    e.target.reset();
    allowEnroll(e.target);
  });
}
function allowEnroll(asked) {
  asked.hidden = true;
  $("enrollForm").hidden = false;
  $("enrollForm").label.focus();
  say("확인했습니다. 이름을 적고 이 기기를 등록해 주세요.");
}
if ($("enrollForm")) {
  $("enrollForm").onsubmit = run(async (e) => {
    await registerDevice(e.target.label.value);
    location.reload();
  });
}
