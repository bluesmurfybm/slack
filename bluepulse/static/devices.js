/* 본 화면의 '잠금' 칸 */
const LOG_NAMES = {
  unlock: "열기", unlock_fail: "열기 실패", password_fail: "비밀번호 틀림",
  approve: "기기 추가 허락", code: "등록 코드 받음", code_ok: "등록 코드 확인", code_fail: "등록 코드 틀림", code_cancel: "등록 코드 버림", register: "기기 등록", remove: "기기 지움", reset: "서버에서 초기화", period_delete: "평가 지움",
  bonus_confirm: "성과급 확정", bonus_reopen: "성과급 확정 취소", bonus_export: "성과급 파일 받음",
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

let codeTimer;
function endAdding() {
  clearInterval(codeTimer);
  $("codeText").textContent = "";
  $("codeBox").hidden = $("addBox").hidden = true;
  $("addDevice").hidden = false;
}

/* 남은 시간을 보여 주고, 새 기기가 등록되면 스스로 닫는다 */
function watchCode(before, until) {
  let tick = 0, used = false;
  const end = (text, bad) => { endAdding(); say(text, bad); };
  const show = () => {
    const left = Math.max(0, Math.ceil((until - Date.now()) / 1000));
    if (!used) $("codeState").textContent = `새 기기의 잠금 화면에 넣어 주세요. 남은 시간 ${Math.floor(left / 60)}:${String(left % 60).padStart(2, "0")}`;
    return left;
  };
  show();
  clearInterval(codeTimer);
  const timer = codeTimer = setInterval(run(async () => {
    const left = show();
    if (left && ++tick % 3) return;
    const lock = await api("lock");
    if (timer !== codeTimer || $("codeBox").hidden) return;   // 기다리는 사이에 닫았다
    renderLock(lock);
    if (lock.devices.length > before) return end("새 기기를 등록했습니다.");
    if (!lock.code && !used && left) {
      const failed = lock.log[0]?.kind === "code_fail";
      if (failed) return end("코드를 여러 번 틀려 버렸습니다. 직접 하신 일이 아니라면 iWorks 비밀번호를 바꿔 주세요.", true);
      used = true;
      until = Date.now() + 300000;
      $("codeText").textContent = "";
      $("codeState").textContent = "코드를 확인했습니다. 새 기기에서 이름을 적고 등록을 마쳐 주세요.";
      return;
    }
    if (!left) end(used ? "새 기기의 등록이 끝나지 않았습니다. 다시 해 주세요." : "등록 코드의 시간이 지났습니다. 다시 받아 주세요.", true);
  }), 1000);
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
    $("addBox").hidden = false;
    $("getCode").focus();
    say("확인했습니다. 등록 코드를 받아 새 기기에 넣어 주세요.");
  });
  $("addForm").onsubmit = run(async (e) => {
    await registerDevice(e.target.label.value);
    e.target.reset();
    endAdding();
    renderLock(await api("lock"));
    say("기기를 등록했습니다.");
  });
  $("getCode").onclick = run(async () => {
    const before = (await api("lock")).devices.length;
    const { code, seconds } = await api("lock/code", "POST", {});
    say("");
    $("addBox").hidden = true;
    $("codeBox").hidden = false;
    $("codeText").textContent = code.slice(0, 4) + " " + code.slice(4);
    watchCode(before, Date.now() + seconds * 1000);
  });
  $("codeCancel").onclick = run(async () => {
    renderLock(await api("lock/code", "DELETE"));
    endAdding();
    say("등록 코드를 버렸습니다.");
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
