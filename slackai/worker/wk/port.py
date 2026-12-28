"""패치 옮기기(일감 종류 port): 다른 대학에서 처리한 수정(기준 패치)을 이 대학 소스에 넣어 보고 수정안으로 올린다.

저장소에는 아무것도 쓰지 않는다(커밋·push 없음). 하는 일은 읽기와 비교뿐이다.
  1. 그 대학 저장소에서 기준 패치가 건드리는 파일만 받는다(svn 은 그 파일만 svn cat, git 은 작업기 전용 얕은 사본).
  2. 임시 폴더에서 기준 패치를 넣어 본다.
       그대로 들어간다            → 그 결과를 수정안으로 (state same)
       거꾸로 들어간다            → 이미 고쳐진 소스다. 수정안을 만들지 않는다 (applied_already)
       둘 다 아니다               → 받은 파일을 iWorks 로 보내 모델에게 "이 소스에 맞게 옮긴 바꿀 곳" 을 받는다.
                                     옮길 수 없다는 답이면 그만둔다(not_applicable).
                                     받은 바꿀 곳은 글자 그대로 한 번만 있는 곳에만 넣는다 (ported)
  3. 바뀐 php 파일의 문법을 검사하고(php -l) 패치(unified diff)를 만들어 올린다.
모델은 여기서 부르지 않는다. 대학 소스가 나가는 곳은 iWorks 서버 하나다.

.env 의 SLACKAI_PORT_ALLOW=1 일 때만 돈다. iWorks 쪽은 slackai_fix_enabled 가 켜져 있어야 이 일감이 생긴다.
"""

from __future__ import annotations

import difflib
import hashlib
import os
import re
import shutil
import subprocess
import tempfile
import time
from pathlib import Path

# 명령 옵션으로 읽히거나 셸 기호가 섞인 주소는 받지 않는다
URL_RE = re.compile(r"^(?:https?|svn(?:\+ssh)?)://[A-Za-z0-9\[][^\s'\"<>|&;`$\\]*$")
CRED_RE = re.compile(r"://[^/@\s]+@")
PATH_RE = re.compile(r"^[A-Za-z0-9_][A-Za-z0-9_./+-]*$")
PREFIXES = ("", "moodle/", "trunk/", "trunk/moodle/")   # 저장소 안에서 무들 폴더가 놓이는 자리(앞에서부터 찾는다)
FILES_MAX = 8
REFS_MAX = 8
FILE_BYTES_MAX = 400_000
LLM_WAIT_SEC = 600
LLM_POLL_SEC = 5


class PortError(Exception):
    """패치를 옮길 수 없다. 다시 해도 같은 결과이므로 재시도하지 않는다."""


def ok_path(p: str) -> bool:
    return bool(PATH_RE.match(p)) and ".." not in p.split("/") and not p.endswith("/") and len(p) <= 300


def third_party(file: str, names) -> bool:
    return any(part in names for part in file.split("/"))


def diff_files(diff: str) -> list[str]:
    """패치가 건드리는 파일. git(a/ b/) · svn(경로 뒤에 탭과 리비전) 모두 읽는다."""
    out: list[str] = []
    for line in diff.splitlines():
        if not (line.startswith("+++ ") or line.startswith("--- ")):
            continue
        p = line[4:].split("\t")[0].strip().replace("\\", "/")
        if p == "/dev/null":
            continue
        p = re.sub(r"^[ab]/", "", p)
        if p and p not in out:
            out.append(p)
    return out


def strip_level(diff: str) -> int:
    """git apply 의 -p 값. git 패치(--- a/…)면 1, svn 패치(경로 그대로)면 0."""
    return 1 if re.search(r"^--- a/", diff, re.M) and re.search(r"^\+\+\+ b/", diff, re.M) else 0


def unified(file: str, old: str | None, new: str) -> str:
    """파일 하나의 unified diff(git 머리 포함). 끝에 줄바꿈이 없는 줄은 git 과 같은 표시를 붙인다."""
    a = (old or "").splitlines(keepends=True)
    b = new.splitlines(keepends=True)
    head = f"diff --git a/{file} b/{file}\n" + ("new file mode 100644\n" if old is None else "")
    body = []
    for ln in difflib.unified_diff(a, b, "/dev/null" if old is None else f"a/{file}", f"b/{file}", n=3):
        body.append(ln if ln.endswith("\n") else ln + "\n\\ No newline at end of file\n")
    return head + "".join(body) if body else ""


def apply_edits(texts: dict[str, str], edits: list[dict]) -> dict[str, str]:
    """모델이 준 바꿀 곳을 넣는다. 고칠 글이 그 파일에 글자 그대로 한 번만 있어야 한다."""
    out = dict(texts)
    for e in edits:
        file, old, new = str(e.get("file") or ""), str(e.get("old_text") or ""), str(e.get("new_text") or "")
        if file not in out:
            raise PortError(f"모델이 받지 않은 파일을 고치려 했습니다: {file}")
        n = out[file].count(old) if old else 0
        if n != 1:
            raise PortError(f"옮긴 수정이 소스와 맞지 않습니다({file}: 고칠 곳이 {n}번 나옵니다). 사람이 확인해야 합니다")
        out[file] = out[file].replace(old, new, 1)
    return out


class Tools:
    """git · svn · php 실행. 묻는 창이 뜨지 않게 하고, 저장된 자격 증명이 없으면 실패로 끝낸다."""

    def __init__(self, settings, run=subprocess.run):
        self.s = settings
        self._run = run

    def exec(self, argv: list[str], timeout: int = 60, cwd: str | None = None, env: dict | None = None,
             data: bytes | None = None) -> tuple[int, bytes, str]:
        full = {**os.environ, **(env or {}), "GIT_TERMINAL_PROMPT": "0", "LC_ALL": "C"}
        try:
            c = self._run(argv, capture_output=True, timeout=timeout, cwd=cwd, env=full,
                          **({"input": data} if data is not None else {"stdin": subprocess.DEVNULL}))
        except subprocess.TimeoutExpired:
            return 124, b"", f"{timeout}초 안에 끝나지 않았습니다"
        except OSError as e:
            return 127, b"", str(e)
        return c.returncode, c.stdout or b"", CRED_RE.sub("://", (c.stderr or b"").decode("utf-8", "replace")).strip()


def decode(raw: bytes, file: str) -> str:
    try:
        text = raw.decode("utf-8")
    except UnicodeDecodeError as e:
        raise PortError(f"UTF-8 이 아닌 파일은 옮기지 않습니다: {file}") from e
    if "\x00" in text:
        raise PortError(f"글 파일이 아닙니다: {file}")
    return text.replace("\r\n", "\n")


class SvnSource:
    """svn 저장소에서 파일을 하나씩 읽는다(작업 사본을 만들지 않는다)."""

    def __init__(self, tools: Tools, url: str):
        self.t, self.url, self.prefix = tools, url.rstrip("/"), ""

    def _cat(self, path: str) -> bytes | None:
        rc, out, err = self.t.exec([self.t.s.svn_bin, "cat", "--non-interactive", "--", f"{self.url}/{path}"], self.t.s.repo_timeout_sec)
        if rc == 0:
            return out
        if re.search(r"E200009|E160013|E170000|E195012|non-existent|not found|path not found", err, re.I):
            return None
        raise PortError(f"svn 에서 파일을 읽지 못했습니다: {err[-300:] or f'종료코드 {rc}'}")

    def open(self) -> str:
        for prefix in PREFIXES:
            if self._cat(prefix + "version.php") is not None:
                self.prefix = prefix
                break
        else:
            raise PortError("저장소에서 무들 폴더(version.php)를 찾지 못했습니다")
        rc, out, _ = self.t.exec([self.t.s.svn_bin, "info", "--non-interactive", "--show-item", "revision", "--", self.url], 60)
        rev = out.decode("ascii", "replace").strip()
        return "r" + rev if rc == 0 and rev.isdigit() else ""

    def read(self, file: str) -> bytes | None:
        return self._cat(self.prefix + file)


class GitSource:
    """git 저장소의 작업기 전용 얕은 사본(var/repos/…)에서 읽는다. 개발자의 작업 사본은 쓰지 않는다."""

    def __init__(self, tools: Tools, url: str):
        self.t, self.url, self.prefix, self.path = tools, url, "", Path()

    def open(self) -> str:
        s = self.t.s
        norm = CRED_RE.sub("://", self.url).rstrip("/").lower()
        norm = norm[:-4] if norm.endswith(".git") else norm
        tail = re.sub(r"[^A-Za-z0-9._-]+", "_", norm.split("://", 1)[-1]).strip("_")[:60]
        name = f"{tail}_{hashlib.sha1(norm.encode()).hexdigest()[:8]}"
        root = s.repos_path
        root.mkdir(parents=True, exist_ok=True)
        self.path = root / name
        marker = root / (name + ".ok")   # 한 번 끝까지 받았다는 표시
        git = [s.git_bin, "-c", "core.longpaths=true"]
        if marker.is_file() and self.path.is_dir():
            # 받아 둔 사본을 원격의 지금 상태로 맞춘다(여기서 고친 것은 없다)
            rc, _, err = self.t.exec([*git, "-C", str(self.path), "fetch", "--depth", "1", "-q", "origin"], s.repo_timeout_sec)
            if rc == 0:
                rc, _, err = self.t.exec([*git, "-C", str(self.path), "reset", "-q", "--hard", "FETCH_HEAD"], 300)
            if rc != 0:
                raise PortError(f"저장소를 최신으로 맞추지 못했습니다: {err[-300:]}")
        else:
            if self.path.exists():
                shutil.rmtree(self.path, ignore_errors=True)
            rc, _, err = self.t.exec([*git, "clone", "--depth", "1", "-q", "--", self.url, str(self.path)], s.repo_timeout_sec)
            if rc != 0 and self.url.lower().startswith("http://"):
                # EnvHub 에 http 로 적혀 있어도 https 만 받는 서버가 있다
                shutil.rmtree(self.path, ignore_errors=True)
                https = "https://" + self.url[7:]
                rc, _, err = self.t.exec([*git, "clone", "--depth", "1", "-q", "--", https, str(self.path)], s.repo_timeout_sec)
            if rc != 0:
                raise PortError(f"저장소를 받지 못했습니다: {err[-300:] or f'종료코드 {rc}'}")
            marker.write_text(norm, encoding="utf-8")
        os.utime(marker)
        for prefix in PREFIXES:
            if (self.path / prefix / "version.php").is_file():
                self.prefix = prefix
                break
        else:
            raise PortError("저장소에서 무들 폴더(version.php)를 찾지 못했습니다")
        rc, out, _ = self.t.exec([s.git_bin, "-C", str(self.path), "rev-parse", "--short=10", "HEAD"], 30)
        return out.decode("ascii", "replace").strip() if rc == 0 else ""

    def read(self, file: str) -> bytes | None:
        p = self.path / self.prefix / file
        return p.read_bytes() if p.is_file() else None


def prune_repos(settings, now: float | None = None) -> list[str]:
    """작업기 전용 git 사본 중 repo_keep_days 동안 쓰지 않은 것을 지운다."""
    root, days = settings.repos_path, int(getattr(settings, "repo_keep_days", 0) or 0)
    if days <= 0 or not root.is_dir():
        return []
    limit = (now if now is not None else time.time()) - days * 86400
    removed = []
    for marker in sorted(root.glob("*.ok")):
        path = root / marker.name[:-3]
        if marker.stat().st_mtime >= limit or path.resolve().parent != root.resolve():
            continue
        shutil.rmtree(path, ignore_errors=True)
        if not path.exists():
            marker.unlink(missing_ok=True)
            removed.append(path.name)
    return removed


def try_patch(tools: Tools, texts: dict[str, str], diff: str) -> tuple[str, dict[str, str], str]:
    """임시 폴더에서 기준 패치를 넣어 본다. → (same | reversed | no, 넣은 뒤의 파일들, 오류 글)"""
    tmp = tempfile.mkdtemp(prefix="slackai-port-")
    try:
        for file, text in texts.items():
            p = Path(tmp) / file
            p.parent.mkdir(parents=True, exist_ok=True)
            p.write_bytes(text.encode("utf-8"))
        # 임시 폴더가 다른 git 저장소 안에 있어도 그 저장소를 찾아 올라가지 않게 한다
        env = {"GIT_CEILING_DIRECTORIES": str(Path(tmp).parent)}
        patch = diff.replace("\r\n", "\n").encode("utf-8")
        base = [tools.s.git_bin, "apply", f"-p{strip_level(diff)}", "--whitespace=nowarn"]
        rc, _, err = tools.exec([*base, "--check", "-"], 60, cwd=tmp, env=env, data=patch)
        if rc == 0:
            rc, _, err = tools.exec([*base, "-"], 60, cwd=tmp, env=env, data=patch)
            if rc != 0:
                raise PortError(f"기준 패치를 넣지 못했습니다: {err[-300:]}")
            after = {}
            for file in diff_files(diff):
                p = Path(tmp) / file
                if p.is_file():
                    after[file] = decode(p.read_bytes(), file)
            return "same", after, ""
        rc2, _, _ = tools.exec([*base, "-R", "--check", "-"], 60, cwd=tmp, env=env, data=patch)
        return ("reversed" if rc2 == 0 else "no"), {}, err[-1500:]
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


def lint_php(tools: Tools, changed: dict[str, str]) -> list[str]:
    """바뀐 php 파일의 문법 검사. 오류가 있으면 그 글을 돌려준다(있으면 수정안이 화면에 보이지 않는다)."""
    files = {f: t for f, t in changed.items() if f.lower().endswith(".php")}
    if not files:
        return []
    php = tools.s.php_bin or shutil.which("php") or ""
    if not php:
        raise PortError("php 실행 파일을 찾지 못해 문법 검사를 할 수 없습니다(.env 의 SLACKAI_PHP_BIN)")
    out = []
    tmp = tempfile.mkdtemp(prefix="slackai-lint-")
    try:
        for i, (file, text) in enumerate(files.items()):
            p = Path(tmp) / f"f{i}.php"
            p.write_bytes(text.encode("utf-8"))
            rc, so, err = tools.exec([php, "-l", str(p)], 60)
            if rc == 127:
                raise PortError(f"php 를 실행하지 못했습니다: {err[:200]}")
            if rc != 0:
                msg = (so.decode("utf-8", "replace") + "\n" + err).replace(str(p), file).strip().splitlines()
                out.append(f"{file}: {(msg[0] if msg else '문법 오류')[:250]}")
    finally:
        shutil.rmtree(tmp, ignore_errors=True)
    return out


def ask_llm(api, job_id: int, worker: str, files: list[dict], apply_error: str, sleep=time.sleep, wait_sec: int = LLM_WAIT_SEC) -> dict:
    """iWorks 에 현재 소스를 보내 모델의 답(바꿀 곳)을 받는다. 서버가 응답을 먼저 보내고 모델을 부르므로 답은 물어서 받는다."""
    api.post("worker/port_llm", {"job_id": job_id, "worker": worker, "files": files, "apply_error": apply_error})
    waited = 0
    while waited < wait_sec:
        sleep(LLM_POLL_SEC)
        waited += LLM_POLL_SEC
        r = api.post("worker/port_llm_poll", {"job_id": job_id, "worker": worker})
        state = r.get("state")
        if state == "ready":
            return r.get("data") or {}
        if state == "error":
            raise PortError(str(r.get("error") or "모델에게 묻지 못했습니다"))
        if state != "wait":
            raise PortError("모델의 답이 사라졌습니다(일감이 다시 시작됐을 수 있습니다)")
    raise PortError(f"모델의 답을 {wait_sec}초 동안 받지 못했습니다")


def run(job: dict, settings, api, worker: str, progress=lambda text: None, tools: Tools | None = None, source=None,
        sleep=time.sleep) -> dict:
    """패치 옮기기 일감 하나. iWorks 에 올릴 결과({"port": …})를 돌려준다."""
    if not getattr(settings, "port_allow", False):
        raise PortError("이 작업기는 패치 옮기기를 허용하지 않습니다(.env 의 SLACKAI_PORT_ALLOW)")
    inp = job.get("input") or {}
    school, base = inp.get("school") or {}, inp.get("baseline") or {}
    diff = str(base.get("diff") or "")
    names = tuple(inp.get("third_party") or ("csmsibt", "csmsmedia", "ruauth", "talk"))
    files = diff_files(diff)
    if not files or len(files) > FILES_MAX or not all(ok_path(f) for f in files):
        raise PortError("기준 패치의 파일 목록을 쓸 수 없습니다")
    if any(third_party(f, names) for f in files):
        raise PortError("기준 패치가 타 업체 플러그인을 고칩니다")
    url, vcs = str(school.get("repo") or "").strip(), str(school.get("vcs") or "")
    if not URL_RE.match(url) or vcs not in ("git", "svn"):
        raise PortError("저장소 주소를 쓸 수 없습니다(EnvHub 의 저장소 칸을 확인하세요)")
    tools = tools or Tools(settings)
    info = {"run_id": base.get("run_id"), "school": base.get("school"), "ver": base.get("ver")}
    skip = lambda state, reason: {"port": {"state": state, "reason": reason, "baseline": info, "revision": revision}}   # noqa: E731

    progress(f"{school.get('name') or '-'} 저장소에서 대상 파일 {len(files)}개 받기")
    src = source or (SvnSource(tools, url) if vcs == "svn" else GitSource(tools, url))
    revision = ""
    try:
        revision = src.open()
    except PortError as e:
        vpn = f" (VPN: {school.get('vpn')})" if school.get("vpn") else ""
        raise PortError(f"{e}{vpn}") from e
    texts: dict[str, str] = {}
    for f in files:
        raw = src.read(f)
        if raw is None:
            continue
        if len(raw) > FILE_BYTES_MAX:
            raise PortError(f"파일이 너무 큽니다: {f}")
        texts[f] = decode(raw, f)
    if not texts:
        return skip("not_applicable", "이 대학 소스에 기준 패치가 고치는 파일이 없습니다: " + ", ".join(files))
    # 수정 지침의 "같이 볼 파일": 조건 확인용으로 읽기만 한다. 없거나 못 읽는 것은 빼고 보낸다(서버가 없는 파일로 알린다)
    refs: dict[str, str] = {}
    for f in [f for f in (inp.get("extra_files") or []) if isinstance(f, str) and ok_path(f) and f not in files][:REFS_MAX]:
        raw = src.read(f)
        if raw is None or len(raw) > FILE_BYTES_MAX:
            continue
        try:
            refs[f] = decode(raw, f)
        except PortError:
            continue

    progress("기준 패치를 그대로 넣어 보기")
    how, after, err = try_patch(tools, texts, diff)
    extra: dict = {}
    if how == "reversed":
        return skip("applied_already", "기준 패치가 거꾸로 들어갑니다(이미 고쳐진 소스)")
    if how == "same":
        state = "same"
    else:
        progress("이 대학 소스에 맞춰 옮기기(모델)")
        ans = ask_llm(api, int(job["id"]), worker, [{"file": f, "content": t} for f, t in {**texts, **refs}.items()], err, sleep)
        if not ans.get("applicable"):
            return skip("not_applicable", str(ans.get("reason") or "모델이 이 소스에는 옮길 수 없다고 판단했습니다"))
        after = apply_edits(texts, list(ans.get("edits") or []))
        state = "ported"
        extra = {"reason": str(ans.get("reason") or ""), "form": str(ans.get("form") or ""),
                 "summary_md": str(ans.get("summary_md") or ""), "title": str(ans.get("title") or "")}

    changed = {f: t for f, t in after.items() if texts.get(f) != t}
    if not changed:
        return skip("not_applicable", "옮긴 뒤에 바뀐 것이 없습니다")
    blocked = [f for f in changed if third_party(f, names)]
    progress("문법 검사")
    lint = lint_php(tools, changed)
    prefix = getattr(src, "prefix", "")
    patch = "".join(unified(prefix + f, texts.get(f), t) for f, t in changed.items())
    return {"port": {"state": state, "diff": patch, "files": [{"file": prefix + f} for f in changed], "lint": lint, "blocked": blocked,
                     "revision": revision, "baseline": info, **extra}}
