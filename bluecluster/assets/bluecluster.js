/* ClusterAgent 화면 동작. */
(function () {
  "use strict";

  // 사용자 메뉴 여닫기는 core/usermenu.php 가 한다

  // "G1~G4 … G1~G3" 의 물결표 사이가 취소선이 되지 않게 ~~ 만 취소선으로 본다
  if (window.marked) {
    marked.use({ tokenizer: { del: function (src) { return src.startsWith("~~") ? false : undefined; } } });
  }

  // 마크다운 원문을 그린다. 스크립트를 못 불러오면 원문을 그대로 둔다
  function mdBox(text) {
    if (!window.marked || !window.DOMPurify) return null;
    var box = document.createElement("div");
    box.className = "md";
    // 이미지는 빼서 결과에 적힌 외부 주소를 보는 사람 브라우저가 불러오지 않게 한다
    box.innerHTML = DOMPurify.sanitize(marked.parse(text, { gfm: true, breaks: true }), {
      ALLOWED_TAGS: ["p", "br", "strong", "em", "del", "a", "ul", "ol", "li", "code", "pre", "blockquote",
        "h1", "h2", "h3", "h4", "hr", "table", "thead", "tbody", "tr", "th", "td"],
      ALLOWED_ATTR: ["href"],
    });
    box.querySelectorAll("a").forEach(function (a) { a.target = "_blank"; a.rel = "noopener"; });
    return box;
  }

  document.querySelectorAll("pre.md-src").forEach(function (src) {
    var box = mdBox(src.textContent);
    if (box) src.replaceWith(box);
  });

  // 리더 요약은 제목마다 칸으로 묶는다
  document.querySelectorAll(".job-summary .md > h2").forEach(function (head) {
    var part = document.createElement("div");
    part.className = "sum-part";
    if (head.textContent.trim() === "결론") part.classList.add("lead");
    if (head.textContent.trim() === "남은 것") part.classList.add("left");
    head.before(part);
    do { part.append(part.nextSibling); } while (part.nextSibling && part.nextSibling.nodeName !== "H2");
  });

  // 작업 상세의 태스크 그래프. 서버가 준 JSON 으로 SVG 를 그린다
  var graphData = document.getElementById("bcl-graph");
  if (graphData) {
    (function () {
      var NS = "http://www.w3.org/2000/svg";
      var data;
      try { data = JSON.parse(graphData.textContent); } catch (e) { return; }
      var view = document.getElementById("bcl-graph-view");
      var panel = document.getElementById("bcl-graph-panel");
      var paneGraph = document.getElementById("bcl-pane-graph");
      var paneTable = document.getElementById("bcl-pane-table");
      var tabButtons = document.querySelectorAll("[data-gtab]");
      var STATES = [["succeeded", "성공"], ["failed", "실패"], ["running", "실행 중"], ["waiting", "대기"], ["blocked", "앞 태스크 대기"], ["skipped", "실행 안 함"]];
      var pieces = Object.create(null);
      data.pieces.forEach(function (piece) { pieces[piece.id] = piece; });

      var ui = { tab: "graph", piece: "", zoom: 1, panX: 0, panY: 0 };
      var saved = new URLSearchParams(location.hash.slice(1));
      if (saved.get("tab") === "table") ui.tab = "table";
      if (pieces[saved.get("piece")]) ui.piece = saved.get("piece");
      var zoom = parseFloat(saved.get("zoom"));
      var zoomSaved = zoom >= 0.3 && zoom <= 3;
      if (zoomSaved) ui.zoom = zoom;

      function saveHash() {
        var parts = ["tab=" + ui.tab];
        if (ui.piece) parts.push("piece=" + encodeURIComponent(ui.piece));
        parts.push("zoom=" + ui.zoom);
        history.replaceState(null, "", "#" + parts.join("&"));
      }

      function svg(name, attrs, text) {
        var node = document.createElementNS(NS, name);
        Object.keys(attrs || {}).forEach(function (key) { node.setAttribute(key, attrs[key]); });
        if (text !== undefined) node.textContent = text;
        return node;
      }

      function html(name, className, text) {
        var node = document.createElement(name);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
      }

      function clip(text, max) {
        return text.length > max ? text.slice(0, max - 1) + "…" : text;
      }

      function duration(seconds) {
        if (seconds === null) return "-";
        return seconds >= 60 ? Math.floor(seconds / 60) + "분 " + (seconds % 60) + "초" : seconds + "초";
      }

      function edgePath(edge) {
        if (edge.x1 === edge.x2) return "M" + edge.x1 + " " + edge.y1 + " L" + edge.x2 + " " + edge.y2;
        var mid = (edge.y1 + edge.y2) / 2;
        return "M" + edge.x1 + " " + edge.y1 + " C" + edge.x1 + " " + mid + " " + edge.x2 + " " + mid + " " + edge.x2 + " " + edge.y2;
      }

      function mark(point, label) {
        var group = svg("g", { "class": "gmark" });
        group.appendChild(svg("rect", { x: point.x - 32, y: point.y, width: 64, height: 28, rx: 14 }));
        group.appendChild(svg("text", { x: point.x, y: point.y + 18, "text-anchor": "middle" }, label));
        return group;
      }

      function clampZoom(zoom) {
        return Math.min(3, Math.max(0.3, Math.round(zoom * 100) / 100));
      }

      function fitZoom() {
        var room = view.clientWidth - 16;
        if (room <= 0) return 1;
        var most = view.parentNode.classList.contains("gfull") ? 2 : 1;
        return clampZoom(Math.min(most, Math.floor(room / data.layout.width * 20) / 20));
      }

      var drawn = null;
      var canvasHeight = null;
      // 범례나 단추 위에서 돌려도 브라우저가 페이지 전체를 확대하지 않게 막는다
      view.addEventListener("wheel", function (event) {
        if (!event.ctrlKey || !drawn) return;
        event.preventDefault();
        ui.zoom = clampZoom(ui.zoom + (event.deltaY < 0 ? 0.1 : -0.1));
        drawn.root.setAttribute("width", data.layout.width * ui.zoom);
        drawn.root.setAttribute("height", data.layout.height * ui.zoom);
        drawn.percent.textContent = Math.round(ui.zoom * 100) + "%";
        saveHash();
      }, { passive: false });

      document.addEventListener("keydown", function (event) {
        var wrap = view.parentNode;
        if (event.key !== "Escape" || !wrap.classList.contains("gfull")) return;
        wrap.classList.remove("gfull");
        document.body.classList.remove("gfull-open");
        ui.zoom = fitZoom();
        ui.panX = ui.panY = 0;
        saveHash();
        drawGraph();
      });

      function drawGraph() {
        var layout = data.layout;
        view.textContent = "";

        var bar = html("div", "gbar");
        [["−", "축소", -0.25], ["+", "확대", 0.25], ["맞춤", "맞춤", 0]].forEach(function (spec) {
          var button = html("button", "btn small", spec[0]);
          button.type = "button";
          button.title = spec[1];
          button.addEventListener("click", function () {
            ui.zoom = spec[2] === 0 ? fitZoom() : clampZoom(ui.zoom + spec[2]);
            if (spec[2] === 0) ui.panX = ui.panY = 0;
            saveHash();
            drawGraph();
          });
          bar.appendChild(button);
        });
        var percent = html("span", "small muted", Math.round(ui.zoom * 100) + "%");
        bar.appendChild(percent);
        bar.appendChild(html("span", "small muted ghint", "Ctrl+휠로 확대 · 끌어서 이동"));
        var wrap = view.parentNode;
        var full = html("button", "btn small gfull-btn", wrap.classList.contains("gfull") ? "닫기" : "크게 보기");
        full.type = "button";
        full.addEventListener("click", function () {
          wrap.classList.toggle("gfull");
          document.body.classList.toggle("gfull-open", wrap.classList.contains("gfull"));
          ui.zoom = fitZoom();
          ui.panX = ui.panY = 0;
          saveHash();
          drawGraph();
        });
        bar.appendChild(full);
        view.appendChild(bar);

        var canvas = html("div", "gcanvas");
        if (canvasHeight === null) canvasHeight = Math.round(Math.min(window.innerHeight * 0.7, Math.max(260, layout.height * ui.zoom + 14)));
        if (!view.parentNode.classList.contains("gfull")) canvas.style.height = canvasHeight + "px";
        var root = svg("svg", {
          viewBox: "0 0 " + layout.width + " " + layout.height,
          width: layout.width * ui.zoom,
          height: layout.height * ui.zoom,
          role: "img",
          "aria-label": "태스크 순서 그래프"
        });
        var defs = svg("defs");
        var arrow = svg("marker", { id: "bcl-arrow", viewBox: "0 0 10 10", refX: 9, refY: 5, markerWidth: 8, markerHeight: 8, orient: "auto" });
        arrow.appendChild(svg("path", { d: "M0 0 L10 5 L0 10 z", "class": "garrow" }));
        defs.appendChild(arrow);
        var stripe = svg("pattern", { id: "bcl-stripe", width: 8, height: 8, patternUnits: "userSpaceOnUse", patternTransform: "rotate(45)" });
        stripe.appendChild(svg("rect", { width: 8, height: 8, "class": "gstripe-bg" }));
        stripe.appendChild(svg("rect", { width: 4, height: 8, "class": "gstripe-fg" }));
        defs.appendChild(stripe);
        root.appendChild(defs);

        layout.edges.forEach(function (edge) {
          root.appendChild(svg("path", { d: edgePath(edge), "class": "gedge", "marker-end": "url(#bcl-arrow)" }));
        });
        root.appendChild(mark(layout.start, "시작"));
        root.appendChild(mark(layout.end, "끝"));

        layout.nodes.forEach(function (node) {
          var piece = pieces[node.id];
          var group = svg("g", { "class": "gnode g-" + piece.state + (ui.piece === node.id ? " sel" : ""), tabindex: 0, role: "button" });
          group.appendChild(svg("title", {}, node.id + " · " + piece.label));
          group.appendChild(svg("rect", { x: node.x, y: node.y, width: node.w, height: node.h, rx: 8 }));
          group.appendChild(svg("text", { x: node.x + 12, y: node.y + 25, "class": "gname" }, clip(node.id, 26)));
          var second = piece.state === "blocked" ? "대기: " + piece.waits.join(", ") : piece.label + (piece.pc ? " · " + piece.pc : "");
          group.appendChild(svg("text", { x: node.x + 12, y: node.y + 45, "class": "gsub" }, clip(second, 30)));
          function open() { ui.piece = node.id; saveHash(); drawGraph(); drawPanel(); }
          group.addEventListener("click", open);
          group.addEventListener("keydown", function (event) {
            if (event.key === "Enter" || event.key === " ") { event.preventDefault(); open(); }
          });
          root.appendChild(group);
        });
        canvas.appendChild(root);
        drawn = { root: root, percent: percent };

        root.style.transform = "translate(" + ui.panX + "px," + ui.panY + "px)";
        var drag = null;
        canvas.addEventListener("mousedown", function (event) {
          if (event.button !== 0) return;
          drag = { x: event.clientX, y: event.clientY, panX: ui.panX, panY: ui.panY, moved: false };
          event.preventDefault();
        });
        canvas.addEventListener("mousemove", function (event) {
          if (!drag) return;
          var dx = event.clientX - drag.x, dy = event.clientY - drag.y;
          if (!drag.moved && Math.abs(dx) + Math.abs(dy) < 5) return;
          drag.moved = true;
          canvas.classList.add("dragging");
          ui.panX = drag.panX + dx;
          ui.panY = drag.panY + dy;
          root.style.transform = "translate(" + ui.panX + "px," + ui.panY + "px)";
        });
        function endDrag() {
          var moved = drag && drag.moved;
          drag = null;
          canvas.classList.remove("dragging");
          return moved;
        }
        canvas.addEventListener("mouseleave", endDrag);
        // 끌고 난 뒤의 클릭이 태스크를 열지 않게 한다
        canvas.addEventListener("click", function (event) {
          if (endDrag()) { event.stopPropagation(); event.preventDefault(); }
        }, true);
        view.appendChild(canvas);

        var legend = html("div", "glegend");
        STATES.forEach(function (state) {
          var item = html("span", "glegend-item");
          item.appendChild(html("i", "gswatch g-" + state[0]));
          item.appendChild(document.createTextNode(state[1]));
          legend.appendChild(item);
        });
        view.appendChild(legend);
      }

      function drawPanel() {
        var piece = pieces[ui.piece];
        panel.textContent = "";
        panel.hidden = !piece;
        if (!piece) return;

        var head = html("div", "gp-head");
        head.appendChild(html("h3", "", piece.id));
        var close = html("button", "btn small", "닫기");
        close.type = "button";
        close.addEventListener("click", function () { ui.piece = ""; saveHash(); drawGraph(); drawPanel(); });
        head.appendChild(close);
        panel.appendChild(head);

        var list = html("dl", "kv");
        [["상태", piece.label], ["실행 PC", piece.pc || "-"], ["시도 횟수", piece.attempts + "회"], ["시작", piece.started || "-"],
          ["종료", piece.ended || "-"], ["걸린 시간", duration(piece.seconds)], ["먼저 끝날 태스크", piece.after.length ? piece.after.join(", ") : "-"]
        ].forEach(function (row) {
          list.appendChild(html("dt", "", row[0]));
          list.appendChild(html("dd", "", row[1]));
        });
        panel.appendChild(list);

        panel.appendChild(html("h4", "", "결과"));
        var rendered = piece.result ? mdBox(piece.result) : null;
        if (rendered) {
          rendered.classList.add("gp-md");
          panel.appendChild(rendered);
        } else {
          panel.appendChild(piece.result ? html("pre", "gp-result", piece.result) : html("p", "small muted", "결과가 아직 없습니다."));
        }
        var links = html("div", "links");
        if (piece.state === "running" && piece.attempt_url) {
          var peek = html("a", "btn small peek", "실시간 보기");
          peek.href = piece.attempt_url + "&tab=live";
          links.appendChild(peek);
        }
        if (piece.result_more && piece.attempt_url) {
          var more = html("a", "btn small", "전체 보기");
          more.href = piece.attempt_url;
          links.appendChild(more);
        }
        var inTable = html("a", "btn small", "표에서 보기");
        inTable.href = "#piece-" + piece.id;
        inTable.addEventListener("click", function (event) {
          event.preventDefault();
          ui.tab = "table";
          showTab();
          saveHash();
          var row = document.getElementById("piece-" + piece.id);
          if (row) row.scrollIntoView();
        });
        links.appendChild(inTable);
        panel.appendChild(links);
      }

      function showTab() {
        paneGraph.hidden = ui.tab !== "graph";
        paneTable.hidden = ui.tab !== "table";
        tabButtons.forEach(function (button) {
          button.classList.toggle("on", button.getAttribute("data-gtab") === ui.tab);
        });
      }

      tabButtons.forEach(function (button) {
        button.addEventListener("click", function () {
          ui.tab = button.getAttribute("data-gtab");
          showTab();
          saveHash();
        });
      });

      showTab();
      if (!zoomSaved && ui.tab === "graph") ui.zoom = fitZoom();
      drawGraph();
      drawPanel();
    })();
  }

  // 시도의 실시간 출력. 받은 자리부터 이어 받아 끝에 붙인다
  document.querySelectorAll(".live[data-attempt]").forEach(function (live) {
    var out = live.querySelector(".live-out");
    var empty = live.querySelector(".live-empty");
    var follow = live.querySelector(".live-follow input");
    var next = 0;
    var rest = "";

    var append = function (text) {
      var lines = (rest + text).split("\n");
      // 줄이 끝나지 않은 꼬리는 다음에 받은 것과 이어 붙인다
      rest = lines.pop();
      lines.forEach(function (line) {
        var row = document.createElement("span");
        if (line.indexOf("▶") === 0) row.className = "lt";
        else if (line.indexOf("  ↳") === 0) row.className = "lr";
        row.textContent = line + "\n";
        out.appendChild(row);
      });
      if (out.childNodes.length) empty.hidden = true;
      if (follow.checked) out.scrollTop = out.scrollHeight;
    };

    // 위로 올려 읽는 동안에는 따라가지 않는다
    out.addEventListener("scroll", function () {
      follow.checked = out.scrollHeight - out.scrollTop - out.clientHeight < 40;
    });
    follow.addEventListener("change", function () {
      if (follow.checked) out.scrollTop = out.scrollHeight;
    });

    var poll = function () {
      fetch("live.php?attempt=" + live.getAttribute("data-attempt") + "&from=" + next, { credentials: "same-origin" })
        .then(function (res) { return res.ok ? res.json() : Promise.reject(res.status); })
        .then(function (data) {
          next = data.next;
          if (data.text) append(data.text);
          if (data.running) return setTimeout(poll, 2000);
          if (rest) append("\n");
          live.classList.remove("on");
          if (live.hasAttribute("data-reload-on-end")) location.reload();
        })
        .catch(function () { setTimeout(poll, 5000); });
    };
    poll();
  });

  // data-refresh="초" 가 붙은 본문은 그 간격으로 새로 불러 진행 상황을 따라간다.
  // data-sig 가 있으면 그 값이 바뀌었을 때만 새로 부른다. 읽고 있던 출력 창이 매번 비워지지 않게 한다
  var main = document.querySelector("[data-refresh]");
  if (main) {
    var every = parseInt(main.getAttribute("data-refresh"), 10) * 1000;
    var sig = main.getAttribute("data-sig");
    var reload = function () {
      if (!document.hidden) location.reload();
      else document.addEventListener("visibilitychange", function () { location.reload(); }, { once: true });
    };
    var watch = function () {
      fetch(location.href, { credentials: "same-origin" })
        .then(function (res) { return res.text(); })
        .then(function (page) {
          var found = /data-sig="([0-9a-f]+)"/.exec(page);
          if (!found || found[1] !== sig) reload();
          else setTimeout(watch, every);
        })
        .catch(function () { setTimeout(watch, every); });
    };
    setTimeout(sig ? watch : reload, every);
  }
})();
