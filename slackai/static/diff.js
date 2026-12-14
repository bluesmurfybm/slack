/**
 * 패치(diff) 보기: 파일별로 나누고 줄 번호와 더한 줄·뺀 줄 색을 붙인다. 티켓 화면(app.js)과 처리 기록 화면(coach.php)이 같이 쓴다.
 * 모양은 static/base.css 의 .sa-diff · .sa-file.
 *   SlackAiDiff.parse(diff) → [{name, rows, a, d}]      SlackAiDiff.html({diff, files?}, names?) → HTML
 */
window.SlackAiDiff = (function () {
  function h(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  }

  function parseDiff(diff) {
    const files = [];
    let f = null, o = 0, n = 0;
    String(diff || "").split("\n").forEach(l => {
      let m;
      if ((m = /^diff --git a\/(.+?) b\/(.+)$/.exec(l)) || (m = /^Index: (.+)$/.exec(l))) {
        f = { name: m[2] || m[1], rows: [], a: 0, d: 0 }; files.push(f); return;
      }
      if (!f) { if (/^--- /.test(l)) { f = { name: l.slice(4).replace(/^a\//, "").split("\t")[0], rows: [], a: 0, d: 0 }; files.push(f); } return; }
      if ((m = /^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@/.exec(l))) { o = +m[1]; n = +m[2]; f.rows.push({ t: "h", text: l }); return; }
      if (!f.rows.length) return;                    // 파일 머리(index, ---, +++, mode …)
      if (l[0] === "+") { f.rows.push({ t: "a", n: n++, text: l.slice(1) }); f.a++; }
      else if (l[0] === "-") { f.rows.push({ t: "d", o: o++, text: l.slice(1) }); f.d++; }
      else if (l[0] === "\\") f.rows.push({ t: "h", text: l });
      else if (l !== "" || f.rows.length) f.rows.push({ t: "c", o: o++, n: n++, text: l.slice(1) });
    });
    files.forEach(x => { while (x.rows.length && x.rows[x.rows.length - 1].t === "c" && x.rows[x.rows.length - 1].text === "") x.rows.pop(); });
    return files;
  }
  function diffHtml(p, names) {
    const files = parseDiff(p.diff);
    if (!files.length) return `<pre class="sa-diff-raw">${h(p.diff)}</pre>`;
    const info = {};
    (p.files || []).forEach(f => { info[f.file] = f.csms45; });
    const name = f => { const i = f.name.lastIndexOf("/"); return `<span class="sa-file-dir">${h(f.name.slice(0, i + 1))}</span><span class="sa-file-name">${h(f.name.slice(i + 1))}</span>`; };
    const stat = f => `<span class="sa-file-stat"><span class="sa-add">+${f.a}</span> <span class="sa-del">-${f.d}</span></span>`;
    const toc = `<div class="sa-diff-sum"><div class="sa-diff-sum-h"><b>변경 파일 ${files.length}개</b>
        <span class="sa-add">+${files.reduce((n, f) => n + f.a, 0)}</span> <span class="sa-del">-${files.reduce((n, f) => n + f.d, 0)}</span></div>
      ${files.length > 1 ? `<ol class="sa-diff-toc">${files.map((f, i) => `<li><span class="sa-file-no">${i + 1}</span>${name(f)}${stat(f)}</li>`).join("")}</ol>` : ""}</div>`;
    return toc + files.map((f, i) => `<details class="sa-file" open><summary><span class="sa-file-no" title="${files.length}개 중 ${i + 1}번째 파일">${i + 1}/${files.length}</span>${name(f)}
        ${info[f.name] ? `<span class="sa-chip">${h((names || {})[info[f.name]] || info[f.name])}</span>` : ""}${stat(f)}</summary>
      <div class="sa-diff"><table>${f.rows.map(r => r.t === "h"
        ? `<tr class="h"><td class="n"></td><td class="n"></td><td class="c">${h(r.text)}</td></tr>`
        : `<tr class="${r.t}"><td class="n">${r.o || ""}</td><td class="n">${r.n || ""}</td><td class="c">${r.t === "a" ? "+" : r.t === "d" ? "-" : " "}${h(r.text)}</td></tr>`).join("")}</table></div></details>`).join("");
  }

  return { parse: parseDiff, html: diffHtml };
})();
