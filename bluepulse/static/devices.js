/* 본 화면의 '잠금' 칸 */
const LOG_NAMES = {
  unlock: "열기", unlock_fail: "열기 실패", password_fail: "비밀번호 틀림",
  approve: "기기 추가 허락", register: "기기 등록", remove: "기기 지움", reset: "서버에서 초기화",
};

function renderLock({ devices, log }) {
  $("deviceWarn").hidden = devices.length > 1;
  $("devices").innerHTML = devices.map((d) =>
    `<tr><td>${esc(d.label)}</td><td>${esc(d.last_used_at.slice(0, 16))}</td><td>${devices.length > 1
      ? `<button type="button" class="link" data-device="${d.id}">지우기</button>` : ""}</td></tr>`).join("");
  $("lockLog").innerHTML = log.map((l) =>
    `<tr class="${/fail|reset/.test(l.kind) ? "alert" : ""}"><td>${esc(l.created_at)}</td><td>${esc(LOG_NAMES[l.kind] ?? l.kind)}</td>
      <td>${esc(l.detail)}<small title="${esc(l.ua)}">${esc(l.ip)}</small></td></tr>`).join("");
}

if ($("devices")) {
  $("devices").onclick = run(async (e) => {
    const id = e.target.dataset.device;
    if (id && confirm("이 기기를 지울까요? 이 기기로는 더 이상 열 수 없습니다.")) renderLock(await api("lock/devices/" + id, "DELETE"));
  });
  // 브라우저는 확인 창 하나에 누름 하나를 요구한다. 그래서 허락과 등록을 두 번에 나눠 누른다
  $("addDevice").onclick = run(async () => {
    say("이미 등록한 기기로 본인 확인을 해 주세요.");
    await confirmDevice("approve");
    $("addDevice").hidden = true;
    $("addForm").hidden = false;
    $("addForm").label.focus();
    say("확인했습니다. 새 기기의 이름을 적고 등록해 주세요.");
  });
  $("addForm").onsubmit = run(async (e) => {
    await registerDevice(e.target.label.value);
    e.target.reset();
    e.target.hidden = true;
    $("addDevice").hidden = false;
    renderLock(await api("lock"));
    say("기기를 등록했습니다.");
  });
  $("lockNow").onclick = run(async () => {
    await api("lock/now", "POST", {});
    hideAndReload();
  });
  const lockWhenIdle = () => { if (Date.now() - lastUsed >= BPULSE_BOOT.idle * 1000) hideAndReload(); };
  setInterval(lockWhenIdle, 15000);
  document.addEventListener("visibilitychange", lockWhenIdle);
  // 뒤로 가기로 돌아오면 브라우저가 예전 화면을 그대로 되살릴 수 있다
  window.addEventListener("pageshow", (e) => { if (e.persisted) hideAndReload(); });
  run(async () => renderLock(await api("lock")))();
}
