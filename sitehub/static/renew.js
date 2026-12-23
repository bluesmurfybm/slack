/* 유지보수 재계약 보드 (임시) — renew.php. 데이터는 renew_api.php, 공통 도구($ · esc · showToast · askConfirm · ddayText)는 core.js */
const RN = { rows: [], filter: "all", sel: null, soon: 60, today: "", upKind: "" };
const RN_STAGES = [["quote_made", "견적서 생성"], ["quote_sent", "견적서 발송"], ["contract_sent", "계약서 발송"], ["signed", "계약 체결"]];
const RN_SRC = { quote: "SiteQuote", contract: "계약 탭" };

async function rnApi(qs, opts) {
  const r = await fetch("renew_api.php" + (qs || ""), Object.assign({ credentials: "same-origin", cache: "no-store" }, opts || {}));
  if (r.status === 401) { location.href = "../index.php?need_login=sitehub"; throw new Error("unauthenticated"); }
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error("응답을 읽지 못했습니다 (" + r.status + ")"); }
  if (!j || j.ok === false) throw new Error((j && j.error) || "요청이 실패했습니다");
  return j;
}
const rnPost = body => rnApi("", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });

function rnTake(j) {
  RN.rows = j.rows; RN.soon = j.soon_days; RN.today = j.today; RN.maxMb = j.max_mb; RN.ext = j.ext;
  if (!RN.rows.some(r => r.site_id === RN.sel)) RN.sel = null;
  rnRender();
}
const rnKey = r => r.site_id;
const rnDone = r => r.step >= 4;
const rnSoon = r => !rnDone(r) && r.dday <= RN.soon;
const rnMD = d => (d ? (d.slice(0, 4) === RN.today.slice(0, 4) ? d.slice(5) : d) : "");
const rnShown = () => RN.rows.filter(r => RN.filter === "all" || (RN.filter === "soon" && rnSoon(r)) || (RN.filter === "doing" && !rnDone(r)) || (RN.filter === "done" && rnDone(r)));

function rnDday(r) {
  if (rnDone(r)) return `<span class="rn-dd">${r.next_end ? "갱신됨" : "체결"}</span>`;
  const cls = r.dday <= 30 ? "red" : r.dday <= RN.soon ? "warn" : "";
  return `<span class="rn-dd ${cls}">${r.dday < 0 ? "만료 " + -r.dday + "일 지남" : ddayText(r.dday)}</span>`;
}

function rnRender() {
  const rows = RN.rows, open = rows.filter(r => !rnDone(r));
  const soon = rows.filter(rnSoon), near = soon.length ? Math.min(...soon.map(r => r.dday)) : null;
  const cnt = n => open.filter(r => r.step === n).length;
  $("rnKpis").innerHTML = [
    ["rn-soon", RN.soon + "일 안에 만료", soon.length, near === null ? "없음" : "가장 가까운 곳 " + (near < 0 ? "만료 지남" : ddayText(near))],
    ["", "견적서 아직", cnt(0), "생성 전"],
    ["", "견적서 준비 · 보냄", cnt(1) + cnt(2), "생성 " + cnt(1) + " · 발송 " + cnt(2)],
    ["", "계약서 보냄", cnt(3), "서명 기다리는 중"],
    ["rn-done", "계약 완료", rows.length - open.length, "이번 재계약"],
  ].map(k => `<div class="stat ${k[0]}"><span>${k[1]}</span><b>${k[2]}</b><i>${k[3]}</i></div>`).join("");

  $("rnBar").innerHTML = [["all", "전체", rows.length], ["soon", "만료 임박", soon.length], ["doing", "진행 중", open.length], ["done", "계약 완료", rows.length - open.length]]
    .map(f => `<button type="button" class="rn-chip ${RN.filter === f[0] ? "on" : ""}" onclick="rnFilter('${f[0]}')">${f[1]} ${f[2]}</button>`).join("")
    + `<span class="rn-hint">만료일 빠른 순</span>`;

  const shown = rnShown();
  $("rnBody").innerHTML = shown.length ? shown.map(r => {
    const cells = RN_STAGES.map(([k], i) => {
      const s = r.stages[k];
      if (s.on) return `<td class="rn-ok" title="${esc(s.on)}${RN_SRC[s.src] ? " · " + RN_SRC[s.src] + "에서" : ""}">✓ ${esc(rnMD(s.on))}</td>`;
      if (i === r.step) return `<td class="rn-wait">대기</td>`;
      return `<td class="rn-no">—</td>`;
    }).join("");
    const q = r.files.quote.length, c = r.files.contract.length;
    const files = [q ? "견적 " + q : "", c ? "계약 " + c : ""].filter(Boolean).join(" · ") || "—";
    return `<tr class="${RN.sel === rnKey(r) ? "on" : ""}" onclick="rnPick(${r.site_id})">
      <td class="rn-name"><b>${esc(r.name)}</b><span>${esc(r.kind)}${r.amount !== null ? " · 연 " + fmtAmount(r.amount) : ""}</span></td>
      <td>${esc(r.end)}${rnDday(r)}</td>${cells}<td>${files}</td></tr>`;
  }).join("") : `<tr><td colspan="7" class="rn-empty">${rows.length ? "이 조건에 맞는 사이트가 없습니다" : "계약 탭에 종료일이 있는 연간 · 월간 계약이 없습니다"}</td></tr>`;
  rnSide();
}

function rnFilter(f) { RN.filter = f; rnRender(); }
function rnPick(id) { RN.sel = id; rnRender(); }

function rnFiles(r, kind, label) {
  const list = r.files[kind];
  const items = list.map(f => {
    const href = f.src === "quote" ? `renew_api.php?qfile=${f.qid}&kind=${kind}` : `renew_api.php?file=${f.id}`;
    const del = f.src === "upload" ? `<button type="button" class="btn-mini" onclick="rnFileDelete(${f.id})">지우기</button>` : `<span class="rn-src">SiteQuote</span>`;
    return `<div class="rn-file"><div><a href="${href}" title="${esc(f.name)}">${esc(f.name)}</a><small>${esc(f.at)} · ${esc(f.by)}</small></div>${del}</div>`;
  }).join("");
  return `<h3>${label} 파일</h3>${items || `<p class="rn-none">아직 올린 파일이 없습니다.</p>`}
    <button type="button" class="rn-up" onclick="rnUpload('${kind}')">+ ${label} 파일 올리기</button>`;
}

function rnSide() {
  const r = RN.rows.find(x => rnKey(x) === RN.sel);
  if (!r) { $("rnSide").innerHTML = `<p class="rn-none" style="margin:0">왼쪽 표에서 사이트를 누르면 단계와 파일이 여기 열립니다.</p>`; return; }
  const stages = RN_STAGES.map(([k, label], i) => {
    const s = r.stages[k], auto = !!RN_SRC[s.src];
    const cls = s.on ? "" : i === r.step ? "now" : "todo";
    const right = auto ? `<span title="${esc(s.on)}">${esc(s.on)}</span><span class="rn-src">${RN_SRC[s.src]}</span>`
      : s.on ? `<input type="date" value="${esc(s.on)}" onchange="rnStage('${k}', this.value)" aria-label="${label} 날짜">`
      : i === r.step ? `<span class="rn-nowtag">지금 할 차례</span>` : "";
    return `<div class="rn-stage ${cls}"><input type="checkbox" id="rnS_${k}" ${s.on ? "checked" : ""} ${auto ? "disabled" : ""} onchange="rnStage('${k}', this.checked ? RN.today : '')">
      <label for="rnS_${k}">${label}</label>${right}</div>`;
  }).join("");
  const meta = [`현 계약 ${r.start ? esc(r.start) + " ~ " : ""}${esc(r.end)}`, r.amount !== null ? "연 " + fmtAmount(r.amount) + (r.vat_included ? " (VAT 포함)" : " (VAT 별도)") : "",
    r.next_end ? "다음 계약 ~ " + esc(r.next_end) : ""].filter(Boolean).join(" · ");
  const links = [`<a href="index.php?site=${r.site_id}">SiteHub 에서 사이트 열기</a>`,
    r.quote ? `<a href="../sitequote/index.php">SiteQuote 견적${r.quote.no ? " " + esc(r.quote.no) : ""}</a>` : "",
    r.quote && r.quote.contract_url ? `<a href="${esc(r.quote.contract_url)}" target="_blank" rel="noopener">계약서 링크</a>` : ""].filter(Boolean).join("");
  $("rnSide").innerHTML = `<p class="eyebrow">고른 사이트</p><h2>${esc(r.name)}</h2><p class="rn-meta">${meta}</p>
    ${stages}
    <p class="rn-none" style="margin-top:4px">SiteQuote · 계약 탭에 값이 있으면 그 값을 쓰고, 없는 단계만 여기서 체크합니다.</p>
    ${rnFiles(r, "quote", "견적서")}${rnFiles(r, "contract", "계약서")}
    <h3>메모</h3><textarea id="rnNote" maxlength="5000" placeholder="담당자 회신, 금액 조정 같은 진행 메모" onchange="rnNote(this.value)">${esc(r.note)}</textarea>
    <div class="rn-links">${links}</div>`;
}

async function rnSend(body, okMsg) {
  const r = RN.rows.find(x => rnKey(x) === RN.sel);
  if (!r) return;
  try { rnTake(await rnPost(Object.assign({ site_id: r.site_id, contract_id: r.contract_id }, body))); if (okMsg) showToast(okMsg); }
  catch (e) { showToast(e.message); rnLoad(); }
}
const rnStage = (k, v) => rnSend({ action: "save", [k]: v }, "저장했습니다");
const rnNote = v => rnSend({ action: "save", note: v }, "메모를 저장했습니다");

function rnUpload(kind) { RN.upKind = kind; const f = $("rnFile"); f.value = ""; f.click(); }
async function rnUploadPicked(file) {
  const r = RN.rows.find(x => rnKey(x) === RN.sel);
  if (!r || !file) return;
  const ext = (file.name.split(".").pop() || "").toLowerCase();
  if (!RN.ext.includes(ext)) return showToast("올릴 수 있는 파일: " + RN.ext.join(" · "));
  if (file.size > RN.maxMb * 1048576) return showToast("파일은 " + RN.maxMb + "MB 까지 올릴 수 있습니다");
  const fd = new FormData();
  fd.append("action", "upload"); fd.append("site_id", r.site_id); fd.append("contract_id", r.contract_id); fd.append("kind", RN.upKind); fd.append("file", file);
  try { rnTake(await rnApi("", { method: "POST", body: fd })); showToast("파일을 올렸습니다"); }
  catch (e) { showToast(e.message); }
}
async function rnFileDelete(id) {
  if (!(await askConfirm("파일을 지울까요?", "올린 파일이 서버에서 완전히 지워지고 되돌릴 수 없습니다.", "지우기"))) return;
  try { rnTake(await rnPost({ action: "file_delete", id })); showToast("파일을 지웠습니다"); }
  catch (e) { showToast(e.message); }
}

async function rnLoad() {
  try { rnTake(await rnApi("?board=1")); }
  catch (e) { $("rnBody").innerHTML = `<tr><td colspan="7" class="rn-empty">${esc(e.message)}</td></tr>`; }
}
$("rnFile").addEventListener("change", e => rnUploadPicked(e.target.files[0]));
rnLoad();
