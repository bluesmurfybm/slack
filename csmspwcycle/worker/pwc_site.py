# -*- coding: utf-8 -*-
"""대학 LMS(Coursemos/Moodle) 사이트에 웹으로 로그인해 관리자 비밀번호·아이디를 바꾼다.

손으로 돌리던 도구(admin_rename/web_rename.py)의 Site 를 옮긴 것이다. 사이트마다 다른 로그인 화면을
받아 주는 예외 처리가 모두 이 안에 있다(README 의 "로그인 예외" 절).

  비밀번호: /login/change_password.php      아이디: /user/editadvanced.php

지키는 것
  - 로그인 화면이 정해진 뒤 응답이 다른 호스트로 넘어가면 멈춘다. 아이디·비밀번호는 EnvHub 에 적힌 호스트로만 보낸다.
  - 화면 읽기(GET)와 로그인 요청만 다시 보낸다. 비밀번호·아이디 저장 요청은 한 번만 보낸다.
  - 비밀번호와 프로필 값은 어디에도 출력하지 않는다. 오류 문구에는 사이트가 보여 준 안내 문구만 싣는다.
표준 라이브러리만 쓴다(envlog 엔진의 파이썬으로 그대로 돈다).
"""
from __future__ import annotations

import html
import http.cookiejar
import re
import socket
import ssl
import subprocess
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from html.parser import HTMLParser

# 아이디 칸을 화면에서만 잠가 둔(disabled) 사이트에서 잠긴 칸의 값도 같이 보낸다(worker.py 가 .env 로 정한다)
UNLOCK_USERNAME = True
TIMEOUT = 40


class Stop(Exception):
    """진행할 수 없는 사유. code 는 포털의 실패 사유 코드(csmspwcycle/db.php PWC_REASONS)."""

    def __init__(self, message: str, code: str = "error", submitted: bool = False):
        super().__init__(message)
        self.code = code
        self.submitted = submitted      # 저장 요청을 보낸 뒤에 난 오류(사이트가 바뀌었을 수 있다)


def host_of(url) -> str:
    u = (url or "").strip()
    if not u:
        return ""
    u = u.split()[0]
    if "://" not in u:
        u = "http://" + u
    try:
        h = (urllib.parse.urlparse(u).hostname or "").lower()
    except ValueError:
        return ""
    return h[4:] if h.startswith("www.") else h


# --------------------------------------------------------------------------- 폼 읽기
class FormParser(HTMLParser):
    """페이지의 form 들을 브라우저가 제출하는 것과 같은 (이름, 값) 목록으로 읽는다."""

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.forms: list[dict] = []
        self._form = None
        self._select = None
        self._option = None
        self._textarea = None

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "form":
            self._form = {"action": a.get("action") or "", "id": a.get("id") or "", "fields": [], "submits": [],
                          "kinds": {}}
            self.forms.append(self._form)
            return
        f = self._form
        if f is None:
            return
        name = a.get("name")
        if tag == "input" and name:
            kind = (a.get("type") or "text").lower()
            f["kinds"][name] = kind
            if "disabled" in a:
                f.setdefault("disabled", {})[name] = a.get("value") or ""
                return
            if kind in ("submit", "button", "image", "reset"):
                if kind == "submit":
                    f["submits"].append((name, a.get("value") or ""))
            elif kind in ("checkbox", "radio"):
                if "checked" in a:
                    f["fields"].append((name, a.get("value") if a.get("value") is not None else "on"))
            elif kind != "file":
                f["fields"].append((name, a.get("value") or ""))
        elif tag == "button" and name and (a.get("type") or "submit").lower() == "submit":
            f["submits"].append((name, a.get("value") or ""))
        elif tag == "select" and name:
            f["kinds"][name] = "select"
            self._select = {"name": name, "multiple": "multiple" in a, "options": [], "disabled": "disabled" in a}
        elif tag == "option" and self._select is not None:
            self._option = {"value": a.get("value"), "selected": "selected" in a, "text": ""}
            self._select["options"].append(self._option)
        elif tag == "textarea" and name:
            f["kinds"][name] = "textarea"
            self._textarea = {"name": name, "text": "", "disabled": "disabled" in a}

    def handle_data(self, data):
        if self._textarea is not None:
            self._textarea["text"] += data
        elif self._option is not None:
            self._option["text"] += data

    def handle_endtag(self, tag):
        f = self._form
        if tag == "form":
            self._form = None
        elif tag == "option":
            self._option = None
        elif tag == "select" and self._select is not None and f is not None:
            s, self._select = self._select, None
            if s["disabled"]:
                return
            opts = s["options"]
            chosen = [o for o in opts if o["selected"]]
            if not chosen and not s["multiple"] and opts:
                chosen = [opts[0]]
            for o in chosen:
                f["fields"].append((s["name"], o["value"] if o["value"] is not None else o["text"]))
        elif tag == "textarea" and self._textarea is not None and f is not None:
            t, self._textarea = self._textarea, None
            if not t["disabled"]:
                text = t["text"]
                f["fields"].append((t["name"], text[1:] if text.startswith("\n") else text))


def find_form(page: str, action_part: str, code: str) -> dict:
    p = FormParser()
    p.feed(page)
    for f in p.forms:
        if action_part in f["action"]:
            return f
    raise Stop(f"화면에서 {action_part} 폼을 찾지 못했습니다", code)


def set_field(fields: list, name: str, value: str, code: str) -> None:
    for i, (n, _) in enumerate(fields):
        if n == name:
            fields[i] = (name, value)
            return
    raise Stop(f"폼에 {name} 칸이 없습니다", code)


def get_field(fields: list, name: str):
    for n, v in fields:
        if n == name:
            return v
    return None


# 화면을 열 때마다 새로 발급되는 값(세션 키, 첨부 임시 번호, 접힘 상태)은 비교하지 않는다
_VOLATILE = re.compile(r"^(sesskey|imagefile|returnto|mform_isexpanded_.*|.*\[itemid\]|newpassword)$")


def snapshot(fields: list) -> dict:
    """칸 이름 -> 값 목록. 프로필 값이 들어 있으므로 출력하지 않고 비교에만 쓴다."""
    out: dict = {}
    for n, v in fields:
        if not _VOLATILE.match(n):
            out.setdefault(n, []).append(v)
    return out


def diff_names(before: dict, after: dict, ignore: tuple = ()) -> list:
    """값이 달라진 칸의 이름만(값은 내지 않는다)"""
    return sorted(n for n in set(before) | set(after) if n not in ignore and before.get(n) != after.get(n))


def page_errors(page: str) -> list:
    """폼 검증 오류 문구(개인정보가 아닌 안내 문구)"""
    found = re.findall(r'<(?:span|div)[^>]*(?:class="[^"]*(?:invalid-feedback|error)[^"]*"|id="id_error_[^"]*")[^>]*>(.*?)</(?:span|div)>',
                       page, re.S)
    out = []
    for x in found:
        text = re.sub(r"<[^>]+>", " ", x)
        text = re.sub(r"\s+", " ", html.unescape(text)).strip()
        if text and text not in out:
            out.append(text[:150])
    return out[:8]


# --------------------------------------------------------------------------- 이름 풀이 보완
# 기본 DNS 가 "없는 도메인"이라고 답하는데 국내 통신사 DNS 는 찾아 주는 주소가 있다(lms.kongju.ac.kr).
# 기본 DNS 가 못 찾을 때만 통신사 DNS(KT, SK)에 한 번 더 물어본다.
# 이 파일은 envlog 엔진 프로세스 안에서 돈다 — 엔진의 다른 접속에는 손대지 않게, 이 작업의 스레드에서만 보완한다.
_orig_getaddrinfo = socket.getaddrinfo
_dns_cache: dict = {}
_dns_scope = threading.local()


def dns_fallback(on: bool) -> None:
    """지금 스레드에서 통신사 DNS 보완을 켜거나 끈다."""
    _dns_scope.on = on


def _getaddrinfo(host, *args, **kwargs):
    try:
        return _orig_getaddrinfo(host, *args, **kwargs)
    except socket.gaierror:
        if not getattr(_dns_scope, "on", False) or not isinstance(host, str) or re.fullmatch(r"[\d.]+", host):
            raise
        if host not in _dns_cache:
            _dns_cache[host] = ""
            for server in ("168.126.63.1", "210.220.163.82"):
                try:
                    out = subprocess.run(["nslookup", host, server], capture_output=True, timeout=15).stdout.decode("cp949", "replace")
                except Exception:
                    continue
                ips = [ip for ip in re.findall(r"\d{1,3}(?:\.\d{1,3}){3}", out) if ip != server]
                if ips:
                    _dns_cache[host] = ips[0]
                    break
        if not _dns_cache[host]:
            raise
        return _orig_getaddrinfo(_dns_cache[host], *args, **kwargs)


socket.getaddrinfo = _getaddrinfo


# --------------------------------------------------------------------------- 사이트 세션
class Site:
    def __init__(self, site_url: str, expect_host: str):
        self.jar = http.cookiejar.CookieJar()
        # 인증서가 만료된 사이트가 있어 인증서 검사를 하지 않는다. 보낼 곳은 expect_host 로 따로 지킨다
        ctx = ssl.create_default_context()
        ctx.check_hostname = False
        ctx.verify_mode = ssl.CERT_NONE
        ctx.options |= 0x4      # OP_LEGACY_SERVER_CONNECT: 오래된 방식의 보안 연결만 받는 서버(오산대)
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar),
                                                  urllib.request.HTTPSHandler(context=ctx))
        self.opener.addheaders = [("User-Agent", "Mozilla/5.0 (iWorks csmspwcycle)")]
        url = site_url.split()[0]
        if "://" not in url:
            url = "http://" + url
        given = url if re.search(r"\.php", url) else ""     # EnvHub 에 로그인 화면 주소가 통째로 적힌 경우(고려사이버대)
        url = re.sub(r"/[^/]*\.php.*$", "", url)      # 주소 끝에 login.php 같은 파일명이 붙은 경우
        root = re.sub(r"/login/?$", "", url.rstrip("/"))     # 주소가 .../login 으로 끝나는 경우(초당대)
        self.expect_host = ""
        has_form = lambda pg: bool(re.search(r'<input[^>]*name="password"', pg))
        # 로그인 폼이 보일 때까지 /login/index.php, /login.php 순으로 연다.
        # http 주소가 https 첫 화면으로 넘어가며 경로가 사라지는 사이트가 있어 https 주소로도 한 번 더 연다.
        # 다른 주소(운영 통합로그인)로 넘어간 화면은 쓰지 않는다.
        final, self.login_page, first_err, other = "", "", None, ""
        roots = [root] + ([re.sub(r"^http:", "https:", root)] if root.startswith("http:") else [])
        for cand in ([given] if given else []) + [r + path for r in roots for path in ("/login/index.php", "/login.php")]:
            self.last_url = ""
            try:
                f2, p2 = self._open(cand)
            except Stop as e:
                first_err = first_err or e
                continue
            if host_of(f2) != expect_host:
                # 통합로그인 서버가 "로그인 안 됨" 결과를 원래 사이트로 되돌려 보내는 자동 제출 화면(인하대):
                # 아이디·비밀번호 칸이 없고 보낼 곳이 원래 사이트일 때만 그대로 되돌려 보낸다
                fp = FormParser()
                fp.feed(p2)
                back = [f for f in fp.forms if host_of(f["action"]) == expect_host
                        and not {"username", "password"} & {n for n, _ in f["fields"]}]
                if len(fp.forms) == 1 and back and ".submit()" in p2:
                    try:
                        self.last_url = ""
                        f2, p2 = self._open(back[0]["action"], back[0]["fields"])
                    except Stop as e:
                        first_err = first_err or e
                        continue
            if host_of(f2) != expect_host:
                other = other or host_of(f2)
                continue
            if not final or has_form(p2):
                final, self.login_page = f2, p2
            if has_form(p2):
                break
        self.last_url = final
        if not final:
            if other:
                raise Stop(f"로그인 화면이 다른 주소로 넘어갑니다: {other}", "redirected")
            raise first_err or Stop("로그인 화면을 열지 못했습니다", "login_form")
        if host_of(final) != expect_host:
            raise Stop(f"로그인 화면이 다른 주소로 넘어갑니다: {host_of(final)}", "redirected")
        self.expect_host = expect_host          # 이후 요청이 다른 주소로 넘어가면 멈춘다
        if not has_form(self.login_page):
            # 통합로그인/외부 로그인 버튼만 있는 화면: btn-person(외부·일반 로그인) 링크를 따라간다
            for tag in re.findall(r"<a\b[^>]*btn-person[^>]*>", self.login_page):
                h = re.search(r'href="([^"]+)"', tag)
                link = urllib.parse.urljoin(final, html.unescape(h.group(1))) if h else ""
                if link and host_of(link) == expect_host:
                    final, self.login_page = self._open(link)
                    break
        # 로그인 화면은 http 로 열렸는데 폼이 https 로 보내게 돼 있으면, 로그인 화면부터 https 로 다시 연다
        # (http 에서 받은 세션·logintoken 은 https 에서 통하지 않을 수 있다 - 광주과학기술원)
        if final.startswith("http://"):
            acts = [urllib.parse.urljoin(final, html.unescape(x)) for x in re.findall(r'<form[^>]*action="([^"]+)"', self.login_page)]
            if any(x.startswith("https://") and host_of(x) == expect_host and "login" in x for x in acts):
                try:
                    f2, p2 = self._open("https://" + final[len("http://"):])
                    if host_of(f2) == expect_host and has_form(p2):
                        final, self.login_page = f2, p2
                except Stop:
                    pass
        # 로그인 화면이 /login.php 로 넘어가는 사이트(2.9 등)도 있어 /login 앞까지만 사이트 주소로 쓴다
        self.base = re.sub(r"/login(?:/.*|\.php.*)?$", "", final.split("?")[0]).rstrip("/")
        self.sesskey = ""
        self.userid = 0

    def _open(self, url: str, data: list | None = None):
        # 응답 없이 연결을 끊는 일이 잦은 사이트(인하대)가 있어 화면 읽기와 로그인 요청은 몇 번 다시 보낸다.
        # 비밀번호·아이디 저장 요청은 두 번 보내지 않는다
        retry = 3 if data is None or url.split("?")[0].endswith("/login/index.php") else 0
        for n in range(retry + 1):
            try:
                return self._open_once(url, data)
            except Stop as e:
                if n == retry or not re.search(r"RemoteDisconnected|ConnectionReset|10054", str(e)):
                    raise
                time.sleep(2)

    def _open_once(self, url: str, data: list | None = None):
        body = urllib.parse.urlencode(data).encode("utf-8") if data is not None else None
        req = urllib.request.Request(url, data=body, method="POST" if data is not None else "GET")
        # 브라우저처럼 Referer·Origin 을 보낸다. 없으면 403 으로 거부하는 사이트가 있다(부산대 3.5)
        last = getattr(self, "last_url", "")
        if last:
            req.add_header("Referer", last)
        if data is not None:
            req.add_header("Origin", "/".join((last or url).split("/")[:3]))
        try:
            with self.opener.open(req, timeout=TIMEOUT) as r:
                self.last_url = r.geturl()
                if getattr(self, "expect_host", "") and host_of(r.geturl()) != self.expect_host:
                    raise Stop(f"다른 주소로 넘어가 멈춥니다: {host_of(r.geturl())}", "redirected")
                return r.geturl(), r.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as e:
            raise Stop(f"사이트 응답 오류: HTTP {e.code} ({url.split('?')[0]})", "login_form") from e
        except (OSError, urllib.error.URLError) as e:
            # 예외 문구에 주소의 질의 문자열이 섞일 수 있어 종류와 앞부분만 싣는다
            raise Stop(f"사이트에 접속하지 못했습니다: {repr(e)[:120]}", "unreachable") from e

    def get(self, path: str):
        return self._open(self.base + path)

    def post(self, path: str, data: list):
        return self._open(self.base + path, data)

    def login(self, username: str, password: str) -> None:
        form = [("username", username), ("password", password)]
        # 로그인 폼의 숨은 칸(sesskey, logintoken 등)을 브라우저처럼 같이 보낸다. 빠지면 로그인이 거부되는 사이트가 있다
        p = FormParser()
        p.feed(self.login_page)
        # 로그인 탭이 여러 개면(대학 구성원 / 일반) 관리자 계정이 쓰는 일반 탭을 먼저 쓴다
        for f in sorted(p.forms, key=lambda x: get_field(x["fields"], "logintab") == "univ"):
            names = [n for n, _ in f["fields"]]
            if "username" in names and "password" in names and "login" in f["action"] \
                    and get_field(f["fields"], "username") != "guest":
                form += [(n, v) for n, v in f["fields"] if n not in ("username", "password", "rememberusername")]
                # 폼이 https 주소로 보내게 돼 있으면 그 주소를 쓴다. http 로 보내면 https 로 넘어가면서 입력값이 사라진다(가톨릭성서모임)
                act = urllib.parse.urljoin(self.last_url or self.base, f["action"])
                if act.startswith("https://") and self.base.startswith("http://") and host_of(act) == host_of(self.base):
                    self.base = "https://" + self.base[len("http://"):]
                break
        else:
            m = re.search(r'name="logintoken"\s+value="([^"]+)"', self.login_page)
            if m:
                form.append(("logintoken", m.group(1)))
        # 대학 선택 칸(univcode/univid)이 있으면 일반사용자(manual)를 고른다
        for key in ("univcode", "univid"):
            m = re.search(r'<select[^>]*name="%s"[^>]*>(.*?)</select>' % key, self.login_page, re.S)
            manual = m and next((v for v in re.findall(r'<option[^>]*value="([^"]*)"', m.group(1)) if v.lower() == "manual"), None)
            if manual:
                form = [(n, v) for n, v in form if n != key] + [(key, manual)]
        final, page = self.post("/login/index.php", form)
        is_login = lambda u: bool(re.search(r"/login(?:/index)?\.php", u.split("?")[0]))
        # 로그인 뒤 관리자 추가 확인 화면(confirm.php, mfa.php)으로 넘어가는 사이트: 아이디·비밀번호는 맞지만 더 나아갈 수 없다
        if "ubadminaccesscontrol" in final:
            raise Stop("로그인은 됐지만 관리자 추가 확인 화면(ubadminaccesscontrol)이 떠서 자동으로 진행할 수 없습니다", "extra_confirm")
        if not is_login(final) and "login/logout.php" not in page:
            # 로그인 직후 관리 화면(admin/index.php) 등으로 넘어가 로그아웃 링크가 없는 사이트: 다른 화면으로 확인한다
            try:
                final, page = self.get("/user/profile.php")
            except Stop:
                final, page = self.get("/")
            if "ubadminaccesscontrol" in final:
                raise Stop("로그인은 됐지만 관리자 추가 확인 화면(ubadminaccesscontrol)이 떠서 자동으로 진행할 수 없습니다", "extra_confirm")
        # 로그아웃 링크가 다른 모양인 사이트(울산대 MOOC): 내 프로필 화면이 로그인 화면으로 넘어가지 않고 열리면 로그인된 것
        profile_ok = "/user/profile.php" in final and "sesskey" in page
        if is_login(final) or ("login/logout.php" not in page and not profile_ok):
            raise Stop("로그인하지 못했습니다(아이디·비밀번호가 다르거나 로그인 화면이 표준이 아님)", "login_failed")
        self._after_login(page)

    def _after_login(self, page: str) -> None:
        m = re.search(r'"sesskey":"([A-Za-z0-9]+)"', page) or re.search(r"sesskey=([A-Za-z0-9]+)", page)
        self.sesskey = m.group(1) if m else ""
        m = (re.search(r'data-userid="(\d+)"', page) or re.search(r'"userId":\s*"?(\d+)', page)
             or re.search(r"/user/profile\.php\?id=(\d+)", page))
        if m:
            self.userid = int(m.group(1))
        if not self.userid:
            final, p2 = self.get("/user/profile.php")
            m = (re.search(r"/user/editadvanced\.php\?id=([1-9]\d*)", p2)
                 or re.search(r"/user/(?:view|profile|edit)\.php\?id=([1-9]\d*)", p2))
            if m:
                self.userid = int(m.group(1))
        if not (self.sesskey and self.userid):
            raise Stop("로그인은 됐지만 세션 키 또는 사용자 번호를 찾지 못했습니다", "login_failed")

    def logout(self) -> None:
        try:
            self.get(f"/login/logout.php?sesskey={self.sesskey}")
        except Stop:
            pass

    # ------------------------------------------------------------------ 아이디
    def user_form(self):
        final, page = self.get(f"/user/editadvanced.php?id={self.userid}&course=1")
        if "editadvanced.php" not in final:
            raise Stop("사용자 수정 화면이 열리지 않습니다(관리자 권한이 없거나 다른 화면으로 넘어감)", "id_form")
        form = find_form(page, "editadvanced.php", "id_form")
        # 아이디 칸을 화면에서만 잠가 둔(disabled) 사이트: 잠긴 칸의 값도 같이 보낸다
        locked = form.get("disabled", {})
        if UNLOCK_USERNAME and get_field(form["fields"], "username") is None and "username" in locked:
            form["fields"].append(("username", locked["username"]))
        return form, page

    def current_username(self) -> str:
        form, _ = self.user_form()
        return get_field(form["fields"], "username") or ""

    def set_username(self, new_name: str) -> dict:
        form, _ = self.user_form()
        fields = list(form["fields"])
        before = get_field(fields, "username")
        if before is None:
            raise Stop("수정 화면에 아이디(username) 칸이 없습니다(이 사이트에서는 웹으로 아이디를 바꿀 수 없음)", "id_form")
        snap_before = snapshot(fields)
        set_field(fields, "username", new_name, "id_form")
        if get_field(fields, "newpassword") not in (None, ""):
            set_field(fields, "newpassword", "", "id_form")
        submit = next(((n, v) for n, v in form["submits"] if n == "submitbutton"), None)
        if not submit:
            raise Stop("수정 화면에 저장 버튼이 없습니다", "id_form")
        fields.append(submit)
        try:
            final, page = self.post("/user/editadvanced.php", fields)
        except Stop:
            page = ""       # 저장은 됐는데 저장 뒤 넘어가는 화면이 없는(404) 사이트가 있다. 아래에서 다시 읽어 판정한다
        form_after, _ = self.user_form()
        after = get_field(form_after["fields"], "username") or ""
        # 아이디 외의 프로필 칸이 제출 전과 같은지 대조한다
        other = diff_names(snap_before, snapshot(form_after["fields"]), ignore=("username",))
        result = {"before": before, "after": after, "changed": after == new_name,
                  "other_fields_changed": other, "errors": []}
        if after != new_name:
            result["errors"] = page_errors(page)
        return result

    # ------------------------------------------------------------------ 비밀번호
    def password_form(self) -> dict:
        final, page = self.get("/login/change_password.php?id=1")
        return find_form(page, "change_password.php", "pw_form")

    def change_password(self, current: str, new: str) -> dict:
        form = self.password_form()
        fields = list(form["fields"])
        set_field(fields, "password", current, "pw_form")
        set_field(fields, "newpassword1", new, "pw_form")
        set_field(fields, "newpassword2", new, "pw_form")
        submit = next(((n, v) for n, v in form["submits"] if n == "submitbutton"), None)
        if not submit:
            raise Stop("비밀번호 변경 화면에 저장 버튼이 없습니다", "pw_form")
        fields.append(submit)
        try:
            final, page = self.post("/login/change_password.php", fields)
        except Stop as e:
            # 저장 요청은 나갔다 — 바뀌었는지는 새 비밀번호로 로그인해 봐야 안다
            raise Stop(str(e), e.code, submitted=True) from e
        # 실패하면 같은 폼이 오류 문구와 함께 다시 나온다
        again = 'name="newpassword1"' in page
        return {"form_again": again, "errors": page_errors(page) if again else []}


# --------------------------------------------------------------------------- 로그인 도우미
def login_any(site_url: str, expect: str, ids: list, password: str):
    """아이디 후보를 순서대로 한 번씩 시도한다(계정 잠금 방지). (로그인된 Site | None, 아이디, 마지막 Stop)"""
    last = None
    for name in ids:
        try:
            site = Site(site_url, expect)
        except Stop as e:
            return None, "", e       # 사이트 자체가 안 열린다 — 다른 아이디로 다시 열어 볼 이유가 없다
        try:
            site.login(name, password)
        except Stop as e:
            last = e
            if e.code != "login_failed":
                return None, "", e   # 추가 확인 화면·접속 끊김 — 아이디를 바꿔도 같다
            continue
        return site, name, None
    return None, "", last or Stop("로그인하지 못했습니다", "login_failed")


def can_login(site_url: str, expect: str, username: str, password: str) -> bool:
    try:
        s = Site(site_url, expect)
        s.login(username, password)
        s.logout()
        return True
    except Stop:
        return False
