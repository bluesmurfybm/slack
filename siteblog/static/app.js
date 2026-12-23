// 인라인 onclick 이 전역 함수를 찾으므로 클래식 스크립트로 둔다 (sitehub 와 같다)
const APP = { posts: [], cfg: {}, cates: null, homeError: "", q: "", post: null, photos: [], events: [], dirty: false, busy: "", source: false };

const $ = id => document.getElementById(id);
const esc = s => (s == null ? "" : String(s)).replace(/[&<>"]/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
const num = n => Number(n || 0).toLocaleString("ko-KR");
const STATES = { draft: "초안", hidden: "등록 · 출력안함", live: "출력 중", changed: "안 올린 수정" };
const ROLES = [["card_photo", "썸네일", "r11", "목록 카드 800×800 (1:1)"], ["top_photo", "상단", "rbg", "제목 뒤 배경 1920×300"], ["bottom_photo", "하단", "rbg", "글 끝 배경 1920×300"]];
const toneName = t => ((APP.cfg.tones || {})[t] || t).split(" — ")[0];
const posKey = k => k.replace("photo", "pos");
const pv = id => { const f = APP.photos.find(x => x.id === Number(id)); return f ? f.v : ""; };   // 사진을 보정 · 교체하면 주소가 달라져야 브라우저가 새로 받는다
/** 상단 · 하단 배경 미리 보기 — 홈페이지가 만들 1920×300 과 같은 곳을 잘라 보인다. 사진을 아직 못 읽었으면 빈값을 주고, 읽은 뒤 틀을 다시 그린다 */
const BG = {};
function bgUrl(k) {
  const id = APP.post[k], key = id + ":" + pv(id), im = BG[key];
  if (!id) return "";
  if (!im) { const n = BG[key] = new Image(); n.onload = () => { if (APP.post && frameDoc()) frameHead(); }; n.src = purl(id, 1); return ""; }
  if (!im.complete || !im.naturalWidth) return "";
  const [fx, fy] = APP.post[posKey(k)].split(" ").map(Number), cv = document.createElement("canvas"), s = Math.max(960 / im.naturalWidth, 150 / im.naturalHeight), cw = 960 / s, ch = 150 / s;
  cv.width = 960;
  cv.height = 150;
  cv.getContext("2d").drawImage(im, (im.naturalWidth - cw) * fx / 100, (im.naturalHeight - ch) * fy / 100, cw, ch, 0, 0, 960, 150);
  return cv.toDataURL("image/jpeg", .8);
}
const purl = (id, small) => `api.php?photo=${id}${small ? "&s=1" : ""}&v=${pv(id)}`;
const VMODES = { loop: ["자동 반복", ["autoplay", "loop", "muted", "playsinline"]], controls: ["재생 단추", ["controls", "playsinline"]] };   // lib.php 의 SB_VIDEO_ATTRS 와 같다
const isVideo = f => /^video\//.test(f.type) || /\.(mov|mp4|m4v)$/i.test(f.name);
const clock = s => Math.floor(s / 60) + ":" + String(s % 60).padStart(2, "0");

async function api(qs, opts) {
  const r = await fetch("api.php" + (qs || ""), Object.assign({ credentials: "same-origin", cache: "no-store" }, opts || {}));
  if (r.status === 401) { location.href = "../index.php?need_login=siteblog"; throw new Error("로그인이 필요합니다"); }
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error("응답을 읽지 못했습니다 (" + r.status + ")"); }
  if (!j || j.ok === false) throw Object.assign(new Error((j && j.error) || "요청이 실패했습니다"), { data: j || {} });
  return j;
}
const post = body => api("", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });

let toastT;
function showToast(m, ms) {
  $("toast").textContent = m;
  $("toast").classList.add("show");
  clearTimeout(toastT);
  toastT = setTimeout(() => $("toast").classList.remove("show"), ms || 2800);
}
const fail = e => showToast(e.message, 6000);

let askResolver = null;
function ask(title, text, ok) {
  $("askTitle").textContent = title;
  $("askText").textContent = text;
  $("askOk").textContent = ok || "확인";
  $("askOverlay").classList.add("open");
  $("askOk").focus();
  return new Promise(r => { askResolver = r; });
}
function closeAsk(ok) {
  $("askOverlay").classList.remove("open");
  if (askResolver) { const r = askResolver; askResolver = null; r(ok); }
}
document.addEventListener("keydown", e => {
  if (e.key !== "Escape") return;
  if ($("askOverlay").classList.contains("open")) closeAsk(false);
  else if ($("editOverlay").classList.contains("open")) closeEdit();
  else if ($("overlay").classList.contains("open")) closePost();
});
window.addEventListener("beforeunload", e => { if (APP.dirty || APP.busy) e.preventDefault(); });

/* ── 목록 ── */

function renderList() {
  const q = APP.q.trim().toLowerCase();
  const rows = APP.posts.filter(p => !q || [p.title, p.topic, p.created_name, p.cate_name].some(v => (v || "").toLowerCase().includes(q)));
  $("count").textContent = rows.length + "건";
  $("rows").innerHTML = rows.length ? rows.map(p => `<a class="sb-item" href="?post=${p.id}" onclick="event.preventDefault();openPost(${p.id})">
      <span class="sb-thumb">${p.card_photo ? `<img src="api.php?photo=${p.card_photo}&s=1&v=${p.ver}" alt="" loading="lazy" style="object-position:${p.card_pos.replace(" ", "% ")}%">` : ""}</span>
      <span class="sb-main"><b>${esc(p.title || p.topic || "제목 없음")}</b><span>${esc(p.summary || p.topic)}</span></span>
      <span class="sb-tag s-${p.state}">${STATES[p.state]}</span>
      <span class="sb-meta">${esc(p.cate_name || "—")}<br>${esc(p.post_date || "")}</span>
      <span class="sb-meta">사진 ${p.photos}장<br>${esc(p.created_name)}</span></a>`).join("")
    : `<p class="sb-empty">${APP.posts.length ? "찾는 글이 없습니다." : "아직 글이 없습니다. ‘새 글’에서 사진과 주제를 넣어 시작하세요."}</p>`;
}

async function loadList() {
  const j = await api("?all=1");
  APP.posts = j.posts;
  APP.cfg = j;
  renderList();
}

async function loadHome() {
  if (!APP.cfg.secret_ready) return;
  $("homeState").textContent = "홈페이지 확인 중…";
  try {
    const j = await api("?home=1");
    APP.cates = j.categories;
    APP.homeError = "";
    $("homeState").innerHTML = `<i class="ok"></i>홈페이지 연결됨 · 참고할 기존 글 ${j.count}건`;
    if (APP.post) fillCates();
  } catch (e) {
    APP.homeError = e.message;
    $("homeState").innerHTML = `<i class="no"></i>${esc(e.message)} <button type="button" class="btn-mini" onclick="loadHome()">다시</button>`;
  }
}

/* ── 글 한 건 ── */

const today = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);

async function openPost(id) {
  try {
    const j = id ? await api("?post=" + id) : { post: { id: 0, ver: 0, post_date: today(), state: "draft", body: "", card_pos: "50 50", top_pos: "50 50", bottom_pos: "50 50" }, photos: [], events: [] };
    APP.source = false;
    take(j);
    history.replaceState(null, "", id ? "?post=" + id : location.pathname);
    $("overlay").classList.add("open", "sb-full");
    document.documentElement.classList.add("sb-lock");
    if (!id) $("f_topic").focus();
  } catch (e) { fail(e); }
}

async function closePost() {
  if (APP.busy) return showToast(APP.busy + " — 끝날 때까지 기다려 주세요");
  if (APP.dirty && !await ask("저장하지 않은 수정이 있습니다", "닫으면 마지막 저장 뒤에 고친 내용이 사라집니다.", "저장하지 않고 닫기")) return;
  $("overlay").classList.remove("open", "sb-full");
  document.documentElement.classList.remove("sb-lock");
  APP.post = null;
  APP.dirty = false;
  history.replaceState(null, "", location.pathname);
  loadList().catch(fail);
}

/** 서버가 돌려준 것으로 화면을 다시 그린다 */
function take(j) {
  APP.post = j.post;
  APP.photos = j.photos;
  APP.events = j.events;
  APP.dirty = false;
  renderPost();
}

function renderPost() {
  const p = APP.post, c = APP.cfg, ai = p.ai;
  const scroll = $("sbSide") ? $("sbSide").scrollTop : 0;
  $("sheet").innerHTML = `
  <div class="sheet-head">
    <div><span class="k">블로그 글</span><h2>${esc(p.title || p.topic || "새 글")}</h2></div>
    <div class="sb-head-act"><span class="sb-tag s-${p.state}">${STATES[p.state]}</span>
      ${p.view_url ? `<a class="btn-mini" href="${esc(p.view_url)}" target="_blank" rel="noopener">홈페이지에서 보기</a><a class="btn-mini" href="${esc(p.admin_url)}" target="_blank" rel="noopener">홈페이지 관리자</a>` : ""}
      <button type="button" class="btn-mini" onclick="closePost()">닫기</button></div>
  </div>
  <div class="sb-cols">
    <div class="sheet-body sb-side" id="sbSide">
      <div class="field"><label for="f_topic">주제</label><input type="text" id="f_topic" maxlength="300" value="${esc(p.topic)}" placeholder="예: 2026 가을 워크숍 — 속리산 등반"></div>
      <div class="field"><label for="f_memo">메모 <span class="fhint">날짜 · 장소 · 누가 · 있었던 일. 몇 번 사진이 누구인지도 적으면 이름을 씁니다</span></label>
        <textarea id="f_memo" rows="5" maxlength="8000" placeholder="적은 만큼만 글에 나옵니다. 비워 두면 사진에 보이는 것만으로 씁니다.">${esc(p.memo)}</textarea></div>
      <div class="two">
        <div class="field"><label for="f_category">카테고리</label><select id="f_category"></select></div>
        <div class="field"><label for="f_post_date">글 날짜</label><input type="date" id="f_post_date" value="${esc(p.post_date)}"></div>
      </div>
      <div class="field"><span class="sb-lbl">사진 · 영상 <b>${APP.photos.length}</b>/${c.max_photos} <span class="fhint">순서가 이야기의 순서입니다 — 끌거나 화살표로 바꿉니다</span></span>
        <div class="sb-photos" id="photos"></div><input type="file" id="f_swap" accept="image/jpeg,image/png,image/webp,image/gif" hidden></div>
      <div class="sb-rolebox" id="roles"></div>
      <div class="field"><label for="f_tone">글쓰기 톤</label><select id="f_tone">${Object.entries(c.tones).map(([k, v]) => `<option value="${esc(k)}"${k === (p.tone || "blue") ? " selected" : ""}>${esc(v)}</option>`).join("")}</select>
        ${p.body ? `<button type="button" class="btn-ghost sb-make" onclick="makeDraft(false, true)">이 톤으로 바꿔 쓰기</button>
        <div class="sb-tones" role="group" aria-label="톤별 글 보기"><span class="fhint">톤별 글</span>${p.tone_versions.map(t => `<button type="button" class="${t === p.tone ? "on" : ""}" aria-pressed="${t === p.tone}" onclick="viewTone('${esc(t)}')">${esc(toneName(t))}</button>`).join("")}
          ${p.tone_versions.length < 2 ? `<span class="fhint">— 다른 톤으로 바꿔 쓰면 여기서 오가며 볼 수 있습니다</span>` : ""}</div>` : ""}</div>
      <div class="field"><label for="f_model">AI 모델</label><select id="f_model">${Object.entries(c.models).map(([k, v]) => `<option value="${esc(k)}"${k === ((ai && ai.model) || c.model) ? " selected" : ""}>${esc(v)}</option>`).join("")}</select></div>
      ${p.body ? `<div class="field"><label for="f_req">AI 에게 수정 요청 <span class="fhint">지금의 글에서 요청한 곳만 고칩니다</span></label>
        <textarea id="f_req" rows="3" maxlength="2000" placeholder="예: 전체를 조금 짧게 / 둘째 구획을 더 유쾌하게 / 3번 사진 옆 글에 ‘김○○ 선임’ 이름 넣기 / 마지막 사진 두 장을 나란히"></textarea></div>
      <button type="button" class="btn-submit sb-make" onclick="makeDraft(true)">수정 요청 보내기</button>
      <button type="button" class="btn-ghost sb-make" id="btnDraft" onclick="makeDraft()">초안을 처음부터 다시 만들기</button>`
      : `<button type="button" class="btn-submit sb-make" id="btnDraft" onclick="makeDraft()">AI 초안 만들기</button>`}
      ${!c.ai_ready ? `<p class="sb-warn">Anthropic API 키가 없습니다 — config.local.php 의 anthropic_api_key 를 넣어 주세요.</p>` : ""}
      ${ai ? `<div class="sb-ai"><b>${esc(ai.at)} ${ai.retone ? "톤 바꿔 쓰기" : ai.request ? "수정" : "초안"}</b>${p.has_undo ? ` <button type="button" class="btn-mini" onclick="undoAI()">이전 글로 되돌리기</button>` : ""}
        ${ai.request ? `<p class="sb-req">요청: ${esc(ai.request)}</p>` : ""}<span class="fhint">${esc(ai.model)}${ai.tone ? " · " + esc(ai.tone) : ""} · 기존 글 ${ai.refs}건 참고 · ${ai.seconds}초 · 입력 ${num(ai.in + ai.cache_write + ai.cache_read)}(캐시 ${num(ai.cache_read)}) · 출력 ${num(ai.out)} 토큰</span>
        ${ai.notes && ai.notes.length ? `<ul>${ai.notes.map(n => `<li>${esc(n)}</li>`).join("")}</ul>` : ""}</div>` : ""}
      ${APP.events.length ? `<details class="sb-events"><summary>기록 ${APP.events.length}</summary><ul>${APP.events.map(e => `<li><i>${esc(e.at.slice(0, 16))}</i> ${esc(e.user_name)} — ${esc(e.text)}</li>`).join("")}</ul></details>` : ""}
    </div>
    <div class="sheet-body sb-main-col">
      <div class="field"><label for="f_title">제목</label><input type="text" id="f_title" maxlength="200" value="${esc(p.title)}"></div>
      <div class="two">
        <div class="field"><label for="f_subtitle">부제 <span class="fhint">상단 배경 위</span></label><textarea id="f_subtitle" rows="2" maxlength="300">${esc(p.subtitle)}</textarea></div>
        <div class="field"><label for="f_summary">요약 <span class="fhint" id="sumLen"></span></label><textarea id="f_summary" rows="2" maxlength="300">${esc(p.summary)}</textarea></div>
      </div>
      <div class="sb-view-head"><span class="sb-lbl">본문 <span class="fhint">미리 보기의 글을 눌러 바로 고칩니다</span></span>
        <div class="seg sb-seg"><button type="button" data-w="pc" onclick="setView('pc')">PC</button><button type="button" data-w="m" onclick="setView('m')">모바일</button><button type="button" data-w="src" onclick="setView('src')">HTML</button></div></div>
      <div class="sb-frame" id="frameBox"><iframe id="frame" title="홈페이지 모양 미리 보기" sandbox="allow-same-origin"></iframe><textarea id="f_src" spellcheck="false" aria-label="본문 HTML" hidden></textarea></div>
    </div>
  </div>
  <div class="sheet-foot">
    ${p.id ? `<button type="button" class="btn-ghost danger" onclick="removePost()">지우기</button>` : ""}
    <span class="sb-foot-note" id="footNote"></span>
    <button type="button" class="btn-ghost" onclick="openPreview()"${p.body ? "" : " disabled"} title="홈페이지에 올라가면 어떻게 보일지 새 창으로 — 목록 카드와 글 화면">미리 보기</button>
    <button type="button" class="btn-ghost" onclick="save().then(() => showToast('저장했습니다'), fail)">저장</button>
    ${c.can_publish ? `${p.home_id && p.state !== "changed" ? `<button type="button" class="btn-ghost" onclick="setPrint(${p.home_print ? 0 : 1})">${p.home_print ? "출력 끄기" : "홈페이지에 출력"}</button>` : ""}
      <button type="button" class="btn-submit" onclick="publish()"${p.body ? "" : " disabled"}>${p.home_id ? "홈페이지 글 고치기" : "홈페이지에 등록"}</button>` : ""}
  </div>`;
  fillCates();
  renderPhotos();
  renderRoles();
  renderFrame();
  $("f_src").value = p.body || "";   // HTML 보기인 채로 다시 그릴 때 빈 칸이 본문으로 저장되지 않게
  setView(APP.source ? "src" : "pc");
  summaryLen();
  footNote();
  $("sbSide").scrollTop = scroll;

  $("sheet").oninput = e => {
    if (!e.target.id || !e.target.id.startsWith("f_") || ["f_files", "f_model", "f_req", "f_swap"].includes(e.target.id) || (e.target.id === "f_tone" && APP.post.body)) return;
    markDirty();
    if (e.target.id === "f_summary") summaryLen();
    if (["f_title", "f_subtitle", "f_post_date", "f_category"].includes(e.target.id)) frameHead();
  };
  $("f_swap").onchange = e => { const f = e.target.files[0]; e.target.value = ""; if (f) replacePhoto(APP.swapId, "swap", f); };
}

function markDirty() { APP.dirty = true; footNote(); }
function footNote() {
  const p = APP.post;
  if (!$("footNote")) return;
  $("footNote").textContent = APP.busy ? APP.busy : APP.dirty ? "저장하지 않은 수정이 있습니다"
    : p.state === "changed" ? "저장한 수정이 아직 홈페이지에 올라가지 않았습니다"
    : p.state === "hidden" ? "홈페이지에 등록했지만 방문자에게는 보이지 않습니다" : p.state === "live" ? "홈페이지에 출력 중입니다" : "";
}
function summaryLen() {
  const n = [...$("f_summary").value].length;
  $("sumLen").textContent = `목록 카드 · ${n}자` + (n > 60 ? " — 60자쯤에서 잘립니다" : "");
  $("sumLen").classList.toggle("over", n > 60);
}
function fillCates() {
  const p = APP.post, list = APP.cates || (p.category ? [{ id: p.category, title: p.cate_name }] : []);
  const cur = $("f_category").value ? Number($("f_category").value) : p.category;
  $("f_category").innerHTML = `<option value="0">${APP.cates ? "선택하세요" : "홈페이지 연결 뒤 고를 수 있습니다"}</option>` + list.map(c => `<option value="${c.id}"${c.id === cur ? " selected" : ""}>${esc(c.title)}</option>`).join("");
}

/* ── 사진 ── */

/** 본문에 들어 있는 사진 · 영상 id (영상의 한 장면으로만 쓰인 것은 세지 않는다) */
function bodyPhotoIds() { return [...bodyHtml().matchAll(/\ssrc="(?:photo:|video:|[^"]*api\.php\?(?:photo|video)=)(\d+)/g)].map(m => Number(m[1])); }

function renderPhotos() {
  const p = APP.post, used = bodyPhotoIds(), last = APP.photos.length - 1;
  $("photos").innerHTML = APP.photos.map((f, i) => `<div class="sb-photo" draggable="true" data-i="${i}">
    <div class="sb-pic"><img src="${purl(f.id, 1)}" alt="${esc(f.name)}" draggable="false"><b>${i + 1}</b>${f.kind === "video" ? `<i>▶ ${clock(f.dur)} · ${(f.bytes / 1048576).toFixed(1)}MB</i>` : ""}
      <button type="button" class="x" onclick="deletePhoto(${f.id})" aria-label="${i + 1}번 사진 지우기">✕</button></div>
    <div class="sb-pic-act"><button type="button" onclick="movePhoto(${i},-1)"${i ? "" : " disabled"} aria-label="${i + 1}번 사진 앞으로">◀</button>
      <button type="button" class="ins${used.includes(f.id) ? " used" : ""}" onclick="insertPhoto(${f.id})" title="커서 자리(없으면 본문 끝)에 넣습니다">${used.includes(f.id) ? "본문에 있음" : "본문에 넣기"}</button>
      <button type="button" onclick="movePhoto(${i},1)"${i < last ? "" : " disabled"} aria-label="${i + 1}번 사진 뒤로">▶</button></div>
    ${f.kind === "video" ? `<div class="sb-roles sb-vmode" title="영상을 보여 주는 방식">${Object.entries(VMODES).map(([k, v]) => `<button type="button" class="${f.vmode === k ? "on" : ""}" aria-pressed="${f.vmode === k}" onclick="setVmode(${f.id},'${k}')">${v[0]}</button>`).join("")}</div>` : ""}
    <div class="sb-roles sb-fix">${f.kind === "video" ? "" : `<button type="button" onclick="openEdit(${f.id})" title="회전 · 기울기 · 자르기 · 밝기">${f.edit ? "보정함" : "보정"}</button>`}
      <button type="button" onclick="reText(${i + 1})" title="이 ${f.kind === "video" ? "영상" : "사진"}에 붙은 글만 AI 가 다시 씁니다">글 다시</button>
      ${f.kind === "video" ? "" : `<button type="button" onclick="swapPhoto(${f.id})" title="본문의 자리는 그대로 두고 다른 사진으로 바꿉니다">교체</button>`}</div>
    <div class="sb-roles">${ROLES.map(([k, l]) => `<button type="button" class="${p[k] === f.id ? "on" : ""}" aria-pressed="${p[k] === f.id}" onclick="setRole('${k}',${f.id})">${l}</button>`).join("")}</div></div>`).join("");
  // 올리는 자리는 목록의 마지막 칸 — 다 찼으면 없다
  if (APP.photos.length < APP.cfg.max_photos) {
    $("photos").insertAdjacentHTML("beforeend", `<label class="sb-drop" id="drop" title="사진은 자동으로 줄이고 위치 정보를 지웁니다. 영상은 mp4 · mov ${APP.cfg.max_video >> 20}MB 까지 그대로 올라갑니다">
      <input type="file" id="f_files" accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/quicktime,.mov,.mp4,.m4v" multiple>
      <i aria-hidden="true">+</i><b>사진 · 영상 추가</b><span>끌어다 놓거나 눌러서 고르세요<br>영상은 mp4 · mov ${APP.cfg.max_video >> 20}MB 까지</span></label>`);
    const d = $("drop");
    $("f_files").onchange = e => { const files = [...e.target.files]; e.target.value = ""; addPhotos(files); };
    d.ondragover = e => { if (APP.drag == null) { e.preventDefault(); d.classList.add("over"); } };
    d.ondragleave = () => d.classList.remove("over");
    d.ondrop = e => { e.preventDefault(); d.classList.remove("over"); if (APP.drag == null) addPhotos([...e.dataTransfer.files]); };
  }
  $("photos").querySelectorAll(".sb-photo").forEach(el => {
    el.ondragstart = e => { APP.drag = Number(el.dataset.i); e.dataTransfer.effectAllowed = "move"; e.dataTransfer.setData("text/plain", ""); };
    el.ondragover = e => { if (APP.drag != null) { e.preventDefault(); el.classList.add("over"); } };
    el.ondragleave = () => el.classList.remove("over");
    el.ondragend = () => { APP.drag = null; };
    el.ondrop = e => { e.preventDefault(); const from = APP.drag, to = Number(el.dataset.i); APP.drag = null; if (from != null && from !== to) reorder(from, to); else el.classList.remove("over"); };
  });
}

function setRole(k, id) {
  APP.post[k] = APP.post[k] === id ? 0 : id;
  APP.post[posKey(k)] = "50 50";
  markDirty();
  renderPhotos();
  renderRoles();
  frameHead();
}

/** 썸네일 · 상단 · 하단 — 실제로 잘리는 모양으로 보여 주고, 끌어서 남길 곳을 옮긴다 */
function renderRoles() {
  const p = APP.post;
  $("roles").innerHTML = `<span class="sb-lbl">썸네일 · 상단 · 하단 <span class="fhint">사진의 단추로 고르고, 아래 그림을 끌어 위치를 맞춥니다</span></span>` + ROLES.map(([k, l, shape, hint]) =>
    `<div class="sb-role"><span class="fhint"><b>${l}</b> ${hint}</span>${p[k]
      ? `<div class="sb-crop ${shape}" data-k="${k}" role="img" aria-label="${l} 미리 보기" style="background-image:url(${purl(p[k], 1)});background-position:${p[posKey(k)].replace(" ", "% ")}%"></div>`
      : `<div class="sb-crop ${shape} none">사진의 ‘${l}’ 단추로 고릅니다</div>`}</div>`).join("");
  $("roles").querySelectorAll(".sb-crop[data-k]").forEach(el => {
    el.onpointerdown = e => {
      const k = posKey(el.dataset.k), [x0, y0] = APP.post[k].split(" ").map(Number), r = el.getBoundingClientRect();
      el.setPointerCapture(e.pointerId);
      el.onpointermove = m => {
        const cl = v => Math.max(0, Math.min(100, Math.round(v)));
        APP.post[k] = cl(x0 - (m.clientX - e.clientX) / r.width * 100) + " " + cl(y0 - (m.clientY - e.clientY) / r.height * 100);
        el.style.backgroundPosition = APP.post[k].replace(" ", "% ") + "%";
      };
      el.onpointerup = () => { el.onpointermove = null; markDirty(); if (k !== "card_pos") frameHead(); };
    };
  });
}

/* ── 사진 한 장: 글 다시 쓰기 · 교체 · 보정 ── */

function reText(n) {
  if (!$("f_req")) return showToast("초안을 만든 뒤에 요청할 수 있습니다");
  $("f_req").value = `${n}번 ${APP.photos[n - 1].kind === "video" ? "영상" : "사진"}에 붙은 글만 다시 써 줘. `;
  $("f_req").scrollIntoView({ block: "center" });
  $("f_req").focus();
  showToast("어떻게 바꿀지 덧붙여 ‘수정 요청 보내기’를 누르세요 (그대로 보내도 됩니다)", 5000);
}

function swapPhoto(id) {
  if (APP.busy) return;
  APP.swapId = id;
  $("f_swap").click();
}

/** 사진을 같은 자리에서 바꾼다. mode: swap(파일) · edit(큰 것 · 작은 것 · 보정 값) · reset(작은 것) */
async function replacePhoto(id, mode, file, blobs, params) {
  if (APP.busy) return;
  try {
    await save();
    setBusy(mode === "swap" ? "사진을 바꾸는 중" : "보정한 사진을 저장하는 중");
    const [full, small] = blobs || await shrink(file);
    const fd = new FormData();
    fd.append("action", "photo_replace");
    fd.append("id", id);
    fd.append("mode", mode);
    fd.append("name", file ? file.name : "");
    if (params) fd.append("edit", JSON.stringify(params));
    if (full) fd.append("full", full, "full.jpg");
    fd.append("small", small, "small.jpg");
    const j = await api("", { method: "POST", headers: { "X-SB": "1" }, body: fd });
    setBusy("");
    take(j);
    showToast(mode === "swap" ? "사진을 바꿨습니다 — 옆의 글이 새 사진과 맞는지 확인해 주세요" : mode === "reset" ? "원본으로 돌렸습니다" : "보정했습니다", 4000);
  } catch (e) { setBusy(""); fail(e); }
}

const ED = { id: 0, img: null, p: null };
const edIdentity = p => !p.rot && !p.t && p.b === 100 && p.c === 100 && p.s === 100 && !p.crop;
const ED_SLIDERS = { t: 0, b: 100, c: 100, s: 100 };   // 기울기(도) · 밝기 · 대비 · 채도와 손대지 않은 값

async function openEdit(id) {
  if (APP.busy) return;
  const f = APP.photos.find(x => x.id === id), img = new Image();
  img.src = `api.php?photo=${id}&o=1&v=${f.v}`;
  try { await img.decode(); } catch (e) { return showToast("사진을 불러오지 못했습니다"); }
  Object.assign(ED, { id, img, p: Object.assign({ rot: 0, t: 0, b: 100, c: 100, s: 100, crop: null }, f.edit || {}) });
  Object.keys(ED_SLIDERS).forEach(k => { $("ed_" + k).value = ED.p[k]; $("ed_" + k).oninput = e => { ED.p[k] = Number(e.target.value); edDraw(); }; });
  document.querySelector(".sb-edit-reset").hidden = !f.edit;
  $("editOverlay").classList.add("open");
  edDraw();
}
function closeEdit() { $("editOverlay").classList.remove("open"); ED.img = null; }
const edSize = () => ED.p.rot % 180 ? [ED.img.naturalHeight, ED.img.naturalWidth] : [ED.img.naturalWidth, ED.img.naturalHeight];

/** 돌리고 · 색을 바꾸고 · 자른 그림을 cv 에 그린다. 긴 쪽이 max 를 넘지 않게 줄인다 */
function edRender(cv, max, crop, tall) {
  const [W, H] = edSize(), c = crop || [0, 0, 1, 1], sw = W * c[2], sh = H * c[3], k = Math.min(1, max / sw, max * (tall || 1.6) / sh), x = cv.getContext("2d");
  cv.width = Math.max(1, Math.round(sw * k));
  cv.height = Math.max(1, Math.round(sh * k));
  x.fillStyle = "#fff";
  x.fillRect(0, 0, cv.width, cv.height);
  x.filter = `brightness(${ED.p.b}%) contrast(${ED.p.c}%) saturate(${ED.p.s}%)`;
  x.imageSmoothingQuality = "high";
  x.save();
  x.scale(k, k);
  x.translate(W / 2 - W * c[0], H / 2 - H * c[1]);
  // 기울기를 맞추면 네 귀퉁이가 비므로, 빈 곳이 없어질 만큼만 키운다
  const a = Math.abs(ED.p.t || 0) * Math.PI / 180, z = Math.cos(a) + Math.max(W / H, H / W) * Math.sin(a);
  x.rotate((ED.p.rot + (ED.p.t || 0)) * Math.PI / 180);
  x.scale(z, z);
  x.drawImage(ED.img, -ED.img.naturalWidth / 2, -ED.img.naturalHeight / 2);
  x.restore();
  x.filter = "none";
  return x;
}

function edDraw() {
  const cv = $("edCanvas"), x = edRender(cv, 560, null, .75), c = ED.p.crop;
  Object.keys(ED_SLIDERS).forEach(k => { $("ed_" + k).nextElementSibling.textContent = k === "t" ? (ED.p.t > 0 ? "+" : "") + ED.p.t + "°" : ED.p[k] + "%"; });
  if (ED.p.t) {   // 수평 · 수직을 맞춰 볼 격자
    x.strokeStyle = "rgba(255,255,255,.55)";
    x.lineWidth = 1;
    x.beginPath();
    for (let i = 1; i < 6; i++) { x.moveTo(0, cv.height * i / 6); x.lineTo(cv.width, cv.height * i / 6); x.moveTo(cv.width * i / 6, 0); x.lineTo(cv.width * i / 6, cv.height); }
    x.stroke();
  }
  if (c) {   // 잘려 나갈 곳을 어둡게
    const [W, H] = [cv.width, cv.height], [l, t, w, h] = [c[0] * W, c[1] * H, c[2] * W, c[3] * H];
    x.fillStyle = "rgba(0,0,0,.55)";
    x.fillRect(0, 0, W, t); x.fillRect(0, t + h, W, H - t - h); x.fillRect(0, t, l, h); x.fillRect(l + w, t, W - l - w, h);
    x.strokeStyle = "#fff"; x.lineWidth = 2; x.strokeRect(l + 1, t + 1, w - 2, h - 2);
  }
  cv.onpointerdown = e => {
    const r = cv.getBoundingClientRect(), at = m => [Math.max(0, Math.min(1, (m.clientX - r.left) / r.width)), Math.max(0, Math.min(1, (m.clientY - r.top) / r.height))];
    const [x0, y0] = at(e), c0 = ED.p.crop, inside = c0 && x0 > c0[0] && x0 < c0[0] + c0[2] && y0 > c0[1] && y0 < c0[1] + c0[3];
    cv.setPointerCapture(e.pointerId);
    cv.onpointermove = m => {
      const [x1, y1] = at(m);
      ED.p.crop = inside   // 안쪽을 끌면 옮기고, 바깥에서 끌면 새로 그린다
        ? [Math.max(0, Math.min(1 - c0[2], c0[0] + x1 - x0)), Math.max(0, Math.min(1 - c0[3], c0[1] + y1 - y0)), c0[2], c0[3]]
        : [Math.min(x0, x1), Math.min(y0, y1), Math.abs(x1 - x0), Math.abs(y1 - y0)];
      edDraw();
    };
    cv.onpointerup = () => {
      cv.onpointermove = null;
      const c1 = ED.p.crop;
      if (c1 && (c1[2] < .05 || c1[3] < .05)) { ED.p.crop = inside ? c0 : null; edDraw(); }
      else if (c1) ED.p.crop = c1.map(v => Math.round(v * 1000) / 1000);
    };
  };
}

function edRotate(d) { ED.p.rot = (ED.p.rot + d + 360) % 360; ED.p.crop = null; edDraw(); }
/** 가운데에 그 비율로 가장 크게. 0 이면 자르지 않는다 */
function edCrop(a) {
  const [W, H] = edSize();
  if (!a) ED.p.crop = null;
  else { const w = Math.min(1, a * H / W), h = Math.min(1, W / (a * H)); ED.p.crop = [(1 - w) / 2, (1 - h) / 2, w, h].map(v => Math.round(v * 1000) / 1000); }
  edDraw();
}
const edBlob = (max, q, crop) => new Promise((ok, no) => { const cv = document.createElement("canvas"); edRender(cv, max, crop); cv.toBlob(b => b ? ok(b) : no(new Error("사진을 만들지 못했습니다")), "image/jpeg", q); });

async function edApply() {
  const f = APP.photos.find(x => x.id === ED.id), p = ED.p, id = ED.id;
  if (edIdentity(p) && !f.edit) return closeEdit();
  try {
    const blobs = edIdentity(p) ? [null, await edBlob(1024, .82, null)] : [await edBlob(1920, .88, p.crop), await edBlob(1024, .82, p.crop)];
    closeEdit();
    await replacePhoto(id, edIdentity(p) ? "reset" : "edit", null, blobs, edIdentity(p) ? null : p);
  } catch (e) { fail(e); }
}
function edReset() { Object.assign(ED.p, { rot: 0, crop: null }, ED_SLIDERS); Object.keys(ED_SLIDERS).forEach(k => { $("ed_" + k).value = ED_SLIDERS[k]; }); edDraw(); }
async function setVmode(id, mode) {
  if (APP.busy) return;
  try { await save(); take(await post({ action: "video_mode", id, mode })); } catch (e) { fail(e); }
}
const movePhoto = (i, d) => reorder(i, i + d);
async function reorder(from, to) {
  const list = [...APP.photos];
  list.splice(to, 0, list.splice(from, 1)[0]);
  APP.photos = list;
  renderPhotos();
  try { await post({ action: "photo_sort", post: APP.post.id, ids: list.map(f => f.id) }); } catch (e) { fail(e); }
}

/** 브라우저에서 줄여 JPEG 두 벌로 — 휴대폰 사진의 방향을 바로잡고 위치 정보(EXIF)를 떼어 낸다 */
async function shrink(file) {
  let bmp;
  try { bmp = await createImageBitmap(file, { imageOrientation: "from-image" }); }
  catch (e) { throw new Error(`${file.name}: 읽지 못하는 형식입니다 — JPG 나 PNG 로 바꿔 주세요 (아이폰 HEIC 포함)`); }
  const make = (max, q) => new Promise((ok, no) => {
    const s = Math.min(1, max / bmp.width, max * 1.6 / bmp.height), cv = document.createElement("canvas");
    cv.width = Math.max(1, Math.round(bmp.width * s));
    cv.height = Math.max(1, Math.round(bmp.height * s));
    const x = cv.getContext("2d");
    x.fillStyle = "#fff";
    x.fillRect(0, 0, cv.width, cv.height);
    x.imageSmoothingQuality = "high";
    x.drawImage(bmp, 0, 0, cv.width, cv.height);
    cv.toBlob(b => b ? ok(b) : no(new Error(file.name + ": 줄이지 못했습니다")), "image/jpeg", q);
  });
  const out = [await make(1920, .88), await make(1024, .82)];
  bmp.close();
  return out;
}

/** 영상 → [한 장면 큰 것, 작은 것, 길이(초), 알릴 말]. 이 브라우저가 재생하지 못하는 영상은 받지 않는다 — 방문자도 못 볼 가능성이 크다 */
async function videoPrep(file) {
  if (file.size > APP.cfg.max_video) throw new Error(`${file.name}: 영상은 ${APP.cfg.max_video >> 20}MB 까지입니다 (${(file.size / 1048576).toFixed(0)}MB)`);
  const v = document.createElement("video"), url = URL.createObjectURL(file);
  const wait = (ev, ms) => new Promise((ok, no) => {
    const t = setTimeout(() => no(new Error("timeout")), ms);
    v.addEventListener(ev, () => { clearTimeout(t); ok(); }, { once: true });
    v.addEventListener("error", () => { clearTimeout(t); no(new Error("decode")); }, { once: true });
  });
  try {
    v.muted = true;
    v.playsInline = true;
    v.preload = "auto";
    v.src = url;
    await wait("loadeddata", 20000);
    if (!v.videoWidth) throw new Error("no picture");
    v.currentTime = Math.min(1, (v.duration || 0) / 4);
    await wait("seeked", 20000);
    const make = (max, q) => new Promise((ok, no) => {
      const s = Math.min(1, max / v.videoWidth, max * 1.6 / v.videoHeight), cv = document.createElement("canvas");
      cv.width = Math.max(1, Math.round(v.videoWidth * s));
      cv.height = Math.max(1, Math.round(v.videoHeight * s));
      cv.getContext("2d").drawImage(v, 0, 0, cv.width, cv.height);
      cv.toBlob(b => b ? ok(b) : no(new Error("poster")), "image/jpeg", q);
    });
    // 아이폰 기본 설정(고효율)의 HEVC 는 이 PC 에서 보여도 못 여는 브라우저가 있다 — 파일 앞뒤의 코덱 이름으로 가린다
    const ends = await Promise.all([file.slice(0, 4 << 20), file.slice(Math.max(0, file.size - (4 << 20)))].map(b => b.arrayBuffer()));
    const hevc = ends.some(b => /hvc1|hev1/.test(new TextDecoder("latin1").decode(b)));
    return [await make(1920, .88), await make(1024, .82), v.duration || 0,
      hevc ? `${file.name}: HEVC(고효율) 영상입니다 — 일부 방문자의 브라우저에서 안 보일 수 있습니다. 아이폰은 설정 › 카메라 › 포맷 › ‘높은 호환성’으로 찍으면 됩니다` : ""];
  } catch (e) {
    throw new Error(`${file.name}: 이 브라우저에서 재생되지 않는 영상입니다 — H.264 mp4 로 바꿔 올려 주세요 (아이폰은 설정 › 카메라 › 포맷 › ‘높은 호환성’)`);
  } finally {
    v.removeAttribute("src");
    v.load();
    URL.revokeObjectURL(url);
  }
}

/** 영상을 조각내 올리고 토큰을 돌려준다 */
async function sendVideo(file, label) {
  const token = [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, "0")).join(""), size = APP.cfg.chunk;
  for (let off = 0; off < file.size; off += size) {
    setBusy(`${label} — 영상 ${Math.round(off / file.size * 100)}%`);
    const fd = new FormData();
    fd.append("action", "video_chunk");
    fd.append("post", APP.post.id);
    fd.append("token", token);
    fd.append("offset", off);
    fd.append("chunk", file.slice(off, off + size), "chunk.bin");
    await api("", { method: "POST", headers: { "X-SB": "1" }, body: fd });
  }
  return token;
}

async function addPhotos(files) {
  if (APP.busy || !files.length) return;
  const room = APP.cfg.max_photos - APP.photos.length;
  if (files.length > room) showToast(`사진 · 영상은 ${APP.cfg.max_photos}개까지입니다 — 앞의 ${Math.max(0, room)}개만 붙입니다`, 5000);
  files = files.slice(0, Math.max(0, room));
  const errors = [];
  try {
    await save();   // 사진은 저장된 글에 붙는다
    for (let i = 0; i < files.length; i++) {
      const label = `올리는 중 ${i + 1}/${files.length}`;
      setBusy(label);
      try {
        const video = isVideo(files[i]);
        const [full, small, dur, note] = video ? await videoPrep(files[i]) : await shrink(files[i]);
        const fd = new FormData();
        if (video) {
          fd.append("token", await sendVideo(files[i], label));
          fd.append("dur", dur);
          if (note) errors.push(note);
        }
        fd.append("action", "photo_add");
        fd.append("post", APP.post.id);
        fd.append("name", files[i].name);
        fd.append("full", full, "full.jpg");
        fd.append("small", small, "small.jpg");
        APP.photos = (await api("", { method: "POST", headers: { "X-SB": "1" }, body: fd })).photos;
        renderPhotos();
      } catch (e) { errors.push(e.message); }
    }
  } catch (e) { errors.push(e.message); }
  setBusy("");
  document.querySelector(".sb-lbl b").textContent = APP.photos.length;
  if (errors.length) showToast(errors.join(" / "), 8000);
}

async function deletePhoto(id) {
  if (APP.busy) return;
  const used = bodyPhotoIds().includes(id);
  const what = APP.photos.some(f => f.id === id && f.kind === "video") ? "영상" : "사진";
  if (!await ask(what + "을 지웁니다", used ? "본문에서도 빠집니다." : `이 글에서 ${what}을 지웁니다.`, "지우기")) return;
  try { await save(); take(await post({ action: "photo_delete", id })); } catch (e) { fail(e); }
}

/* ── 본문 미리 보기 = 편집기. 스크립트는 막고(sandbox) 이쪽에서만 만진다 ── */

const toView = b => (b || "").replace(/(src|poster)="(photo|video):(\d+)"/g, (m, a, t, id) => `${a}="api.php?${t}=${id}&v=${pv(id)}"`).replace(/src="\/Web\//g, `src="${esc(APP.cfg.site)}/Web/`);
const toStore = b => b.replace(/(src|poster)="[^"]*api\.php\?(photo|video)=(\d+)[^"]*"/g, '$1="$2:$3"').split(`src="${esc(APP.cfg.site)}/Web/`).join('src="/Web/');
const frameDoc = () => $("frame") && $("frame").contentDocument;
function bodyHtml() {
  if (APP.source && $("f_src")) return $("f_src").value;
  const el = frameDoc() && frameDoc().getElementById("sbBody");
  return el ? toStore(el.innerHTML) : (APP.post && APP.post.body) || "";
}

function shellParts() {
  const p = APP.post, d = ($("f_post_date").value || today()).split("-"), o = $("f_category").selectedOptions[0];
  return {
    TOP_CSS: p.top_photo ? `background-image:linear-gradient(rgba(0,0,0,.42),rgba(0,0,0,.42)),url(${bgUrl("top_photo")});` : "",
    BOTTOM_CSS: p.bottom_photo ? `background-image:url(${bgUrl("bottom_photo")}); height:300px;` : "height:0;",
    CATE: esc(o && Number(o.value) ? o.textContent.toUpperCase() : "카테고리"), DATE: APP.cfg.months[d[1] - 1] + " " + d[0],
    TITLE: esc($("f_title").value), SUBTITLE: esc($("f_subtitle").value).replace(/\n/g, "<br>"),
  };
}
function fillShell(body) {
  const v = Object.assign(shellParts(), { BODY: `<div id="sbBody" contenteditable="true" spellcheck="false">${body}</div>` });
  return APP.cfg.shell.replace(/\[\[(\w+)\]\]/g, (m, k) => v[k] ?? "");
}

function renderFrame() {
  const css = ["bootstrap.min", "style", "blog"].map(f => `<link rel="stylesheet" href="${esc(APP.cfg.site)}/Web/css/${f}.css">`).join("");
  const body = toView(APP.post.body) || `<div class="inner"><p class="gap50"></p><p>초안을 만들면 여기에 홈페이지와 같은 모양으로 보입니다.</p><p class="gap50"></p></div>`;
  const doc = frameDoc();
  doc.open();
  doc.write(`<!DOCTYPE html><html><head><meta charset="UTF-8"><base href="${esc(location.href.replace(/[?#].*/, ""))}">${css}<style>#sbBody:focus{outline:none} #sbBody img{cursor:default} body{background:#fff}</style></head><body><div class="blog_view bg-grey"><div class="blog_view_con">${fillShell(body)}</div></div></body></html>`);
  doc.close();
  const el = doc.getElementById("sbBody");
  if (!APP.post.body) el.contentEditable = "false";
  let t;
  el.addEventListener("input", () => { markDirty(); clearTimeout(t); t = setTimeout(renderPhotos, 400); });
  el.addEventListener("paste", e => {   // 다른 문서의 서식이 딸려 오지 않게 글자만
    e.preventDefault();
    doc.execCommand("insertText", false, e.clipboardData.getData("text/plain"));
  });
  doc.addEventListener("click", e => { if (e.target.closest("a")) e.preventDefault(); });
  playLoops();
  doc.addEventListener("keydown", e => { if (e.key === "Escape") closePost(); });
}

/** 미리 보기 틀은 스크립트가 꺼져 있어 autoplay 가 듣지 않는다 — 자동 반복 영상은 이쪽에서 틀어 준다 */
function playLoops() {
  frameDoc().querySelectorAll("video[autoplay]").forEach(v => { v.muted = true; v.play().catch(() => {}); });
}

/** 제목 · 부제 · 날짜 · 배경만 바뀌었을 때 — 고치던 본문은 그대로 두고 틀만 바꾼다 */
function frameHead() {
  const doc = frameDoc(), v = shellParts(), t = document.createElement("template");
  t.innerHTML = fillShell("");
  doc.querySelector(".blog-detail-top").innerHTML = t.content.querySelector(".blog-detail-top").innerHTML;
  doc.querySelector(".blog_view_con > style").textContent = `.blog-detail-top { background-color:#4b6a8f; ${v.TOP_CSS} } .bottom { ${v.BOTTOM_CSS} }`;
}

function setView(w) {
  const src = w === "src";
  if (src && !APP.source) $("f_src").value = APP.post.body ? bodyHtml() : "";
  if (!src && APP.source) { APP.post.body = $("f_src").value; APP.source = false; renderFrame(); renderPhotos(); }
  APP.source = src;
  $("f_src").hidden = !src;
  $("frame").hidden = src;
  $("frameBox").classList.toggle("m", w === "m");
  document.querySelectorAll(".sb-seg button").forEach(b => { b.classList.toggle("on", b.dataset.w === w); b.setAttribute("aria-pressed", b.dataset.w === w); });
}

function insertPhoto(id) {
  if (APP.source) return showToast("미리 보기(PC · 모바일)에서 넣어 주세요");
  const doc = frameDoc(), root = doc.getElementById("sbBody");
  if (!APP.post.body) return showToast("초안을 만든 뒤에 넣을 수 있습니다");
  const box = doc.createElement("p"), f = APP.photos.find(x => x.id === id);
  if (f.kind === "video") {   // 저장할 때 서버(sb_clean_body)가 같은 모양으로 다시 적는다
    const v = doc.createElement("video");
    v.setAttribute("src", "api.php?video=" + id);
    v.setAttribute("poster", purl(id));
    (VMODES[f.vmode] || VMODES.loop)[1].forEach(a => v.setAttribute(a, ""));
    v.muted = f.vmode !== "controls";
    v.setAttribute("style", "width:100%; height:auto");
    box.append(v);
    setTimeout(playLoops);
  } else {
    const img = doc.createElement("img");
    img.className = "img-fluid";
    img.setAttribute("src", purl(id));
    img.alt = "";
    box.append(img);
  }
  const sel = doc.getSelection();
  let at = sel && sel.rangeCount && root.contains(sel.anchorNode) ? sel.anchorNode : null;
  if (at) at = (at.nodeType === 1 ? at : at.parentElement).closest(".row, p, li");
  if (at && at.closest(".row")) at = at.closest(".row");
  if (at && root.contains(at) && at !== root) at.after(box);
  else ([...root.querySelectorAll(".inner, .inner-845")].pop() || root).append(box);
  box.scrollIntoView({ block: "center" });
  markDirty();
  renderPhotos();
}

/* ── 저장 · 초안 · 등록 ── */

function setBusy(m) {
  APP.busy = m;
  $("sheet").classList.toggle("sb-busy", !!m);
  if (APP.post) footNote();
}

/** 고친 것이 있으면 저장한다. 새 글이면 만든다. 저장 뒤의 글이 APP.post 다 */
async function save() {
  const p = APP.post;
  if (APP.busy) throw new Error(APP.busy + " — 끝난 뒤에 해 주세요");
  if (p.id && !APP.dirty) return;
  const o = $("f_category").selectedOptions[0], cat = Number($("f_category").value) || 0;
  const body = p.body || APP.source ? bodyHtml() : "";
  const j = await post({
    action: "save", id: p.id, ver: p.ver, topic: $("f_topic").value, memo: $("f_memo").value, tone: $("f_tone").value, category: cat, cate_name: cat ? o.textContent : "", post_date: $("f_post_date").value,
    title: $("f_title").value, subtitle: $("f_subtitle").value, summary: $("f_summary").value, body, top_photo: p.top_photo, bottom_photo: p.bottom_photo, card_photo: p.card_photo, card_pos: p.card_pos, top_pos: p.top_pos, bottom_pos: p.bottom_pos,
  });
  take(j);
  history.replaceState(null, "", "?post=" + j.post.id);
}

async function undoAI() {
  if (APP.busy) return;
  if (!await ask("이전 글로 되돌립니다", "AI 가 마지막으로 바꾸기 전의 제목 · 부제 · 요약 · 본문으로 돌아갑니다. 그 뒤에 고친 내용은 사라집니다.", "되돌리기")) return;
  try { await save(); take(await post({ action: "undo", id: APP.post.id, ver: APP.post.ver })); showToast("되돌렸습니다"); } catch (e) { fail(e); }
}

/** 써 둔 다른 톤의 글을 본다 — 지금 보던 글은 제 톤의 자리에 남는다 */
async function viewTone(tone) {
  if (APP.busy || tone === APP.post.tone) return;
  try { await save(); take(await post({ action: "tone_view", id: APP.post.id, ver: APP.post.ver, tone })); showToast(`‘${toneName(tone)}’으로 쓴 글입니다`); } catch (e) { fail(e); }
}

/** revise 가 참이면 지금의 글에 수정 요청을, retone 이 참이면 지금의 글을 고른 톤으로 바꿔 쓰기, 둘 다 아니면 새 초안 */
/** 저장하고 새 창에서 본다. 창은 누른 순간에 먼저 열어야 브라우저가 막지 않는다 */
async function openPreview() {
  if (APP.busy) return;
  const w = window.open("", "sb_preview_" + APP.post.id);
  try { await save(); if (w) w.location = "preview.php?post=" + APP.post.id; else showToast("브라우저가 새 창을 막았습니다 — 이 사이트의 팝업을 허용해 주세요", 6000); }
  catch (e) { if (w) w.close(); fail(e); }
}

async function makeDraft(revise, retone) {
  if (APP.busy) return;
  const request = revise ? $("f_req").value.trim() : "", tone = $("f_tone").value;
  if (retone && !await ask(`‘${toneName(tone)}’으로 바꿔 씁니다`, tone === APP.post.tone ? "AI 가 지금의 글을 같은 톤으로 한 번 더 다듬어 씁니다. 지금의 글은 ‘이전 글로 되돌리기’로 되살릴 수 있습니다."
    : `AI 가 지금의 글을 이 톤으로 다시 씁니다. 지금의 글(${toneName(APP.post.tone)})은 그대로 남아 ‘톤별 글’에서 오가며 볼 수 있습니다.`, "바꿔 쓰기")) return;
  if (revise && !request) { $("f_req").focus(); return showToast("무엇을 고칠지 적어 주세요"); }
  if (!$("f_topic").value.trim()) { $("f_topic").focus(); return showToast("주제를 적어 주세요"); }
  if (!APP.photos.length) return showToast("사진이나 영상을 하나 이상 붙여 주세요");
  if (!Number($("f_category").value) && APP.cates) { $("f_category").focus(); return showToast("카테고리를 골라 주세요"); }
  if (!revise && !retone && APP.post.body && !await ask("초안을 처음부터 다시 만듭니다", "지금의 제목 · 부제 · 요약 · 본문과 배경 사진이 새 초안으로 바뀝니다. 고친 내용은 ‘이전 글로 되돌리기’로 한 번 되살릴 수 있습니다.", "다시 만들기")) return;
  const model = $("f_model").value;
  try { await save(); } catch (e) { return fail(e); }
  const t0 = Date.now(), tick = () => {
    setBusy(`AI 가 ${retone ? "톤을 바꿔 쓰는" : revise ? "글을 고치는" : "기존 글을 읽고 쓰는"} 중 ${Math.round((Date.now() - t0) / 1000)}초`);
  };
  tick();
  const timer = setInterval(tick, 1000);
  try {
    const j = await post({ action: "draft", id: APP.post.id, ver: APP.post.ver, model, request, tone, retone: !!retone });
    APP.source = false;
    take(j);
    showToast(retone ? `‘${toneName(tone)}’으로 바꿔 썼습니다 — ‘톤별 글’에서 다른 톤과 견줘 보세요` : revise ? "고쳤습니다 — 바뀐 곳을 확인해 주세요" : "초안을 만들었습니다 — 사실과 이름을 확인해 주세요", 5000);
  } catch (e) { fail(e); if (revise && $("f_req")) $("f_req").value = request; }
  clearInterval(timer);
  setBusy("");
}

async function publish(force) {
  if (APP.busy) return;
  try { await save(); } catch (e) { return fail(e); }
  const p = APP.post;
  if (!force && !await ask(p.home_id ? "홈페이지 글을 고칩니다" : "홈페이지에 등록합니다",
    p.home_id ? (p.home_print ? "지금 방문자에게 보이는 글이 바로 바뀝니다." : "출력안함 상태 그대로 내용만 바뀝니다.") : "본문에 쓴 사진과 글을 올립니다. ‘출력안함’으로 등록되어 방문자에게는 아직 보이지 않습니다.", p.home_id ? "고치기" : "등록")) return;
  setBusy("홈페이지에 올리는 중 — 사진이 많거나 영상이 있으면 조금 걸립니다");
  try {
    const j = await post({ action: "publish", id: p.id, ver: p.ver, force: !!force });
    setBusy("");
    take(j);
    showToast(p.home_id ? "홈페이지 글을 고쳤습니다" : "등록했습니다 — 확인한 뒤 ‘홈페이지에 출력’을 누르면 공개됩니다", 5000);
  } catch (e) {
    setBusy("");
    if (e.data && e.data.home_conflict) {
      if (await ask("홈페이지에서 직접 고친 글입니다", "계속하면 홈페이지 관리자 화면에서 고친 내용이 이 화면의 내용으로 덮입니다.", "덮어쓰기")) return publish(true);
    } else fail(e);
  }
}

async function setPrint(on) {
  if (APP.busy) return;
  if (APP.dirty) return showToast("저장하지 않은 수정이 있습니다 — 먼저 저장하고 홈페이지에 올려 주세요", 5000);
  if (!await ask(on ? "홈페이지에 공개합니다" : "홈페이지에서 내립니다", on ? "방문자가 볼 수 있게 됩니다. 사진 속 사람들의 동의와 이름을 확인하셨나요?" : "글은 남고 방문자에게만 보이지 않게 됩니다.", on ? "공개" : "내리기")) return;
  setBusy("홈페이지에 알리는 중");
  try { const j = await post({ action: "print", id: APP.post.id, on: !!on }); setBusy(""); take(j); showToast(on ? "공개했습니다" : "내렸습니다"); }
  catch (e) { setBusy(""); fail(e); }
}

async function removePost() {
  if (APP.busy) return;
  if (!await ask("글을 지웁니다", "이 화면의 초안과 사진이 지워지고 되돌릴 수 없습니다." + (APP.post.home_id ? " 홈페이지에 올라간 글은 그대로 남습니다." : ""), "지우기")) return;
  try { await post({ action: "delete", id: APP.post.id }); APP.dirty = false; closePost(); showToast("지웠습니다"); } catch (e) { fail(e); }
}

$("q").addEventListener("input", e => { APP.q = e.target.value; renderList(); });
loadList().then(() => {
  loadHome();
  const id = Number(new URLSearchParams(location.search).get("post"));
  if (id) openPost(id);
}).catch(fail);
