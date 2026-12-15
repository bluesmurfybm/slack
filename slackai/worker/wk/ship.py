"""커밋 → 운영 배포(일감 종류 ship): 확인된(또는 "곧바로 적용" 지침의) 패치를 그 대학 저장소에 커밋하고 운영 서버에 올린다.

  1. 커밋   svn: 고칠 파일만 받은 작은 작업 사본(var/ship/…)에 패치를 넣고 svn commit
            git: 작업기 전용 사본(var/repos/…)을 원격과 맞춘 뒤 패치를 넣고 commit → push
            넣은 뒤 바뀐 파일이 승인된 파일 목록과 다르면 커밋하지 않는다.
  2. 배포   blue-app 의 safepush 로 이번 커밋의 파일만(--only) 운영에 올린다.
            먼저 계획만 받아 이번 파일이 모두 들어 있고 충돌/확인불가가 없는지 본다. 다르면 올리지 않고 그 내용을 보고한다(mismatch).
모델은 부르지 않는다. 커밋이 된 뒤에는 무슨 일이 있어도 커밋 번호를 보고한다(배포만 실패로 남는다).

시험 실행(iWorks 의 slackai_ship_live 가 꺼져 있을 때 일감에 dry 가 붙어 온다): 저장소를 받아 패치가 지금 소스에 들어가는지와
바뀌는 파일이 승인된 목록과 같은지만 확인한다. 커밋 · push · 배포는 하지 않는다.

.env 의 SLACKAI_SHIP_ALLOW 가 dry(시험 실행만) · commit(커밋까지) · deploy(배포까지)일 때만 돈다. dry 인 작업기는 실제 커밋 일감을 거절한다.
iWorks 쪽은 slackai_commit_enabled(커밋) · slackai_deploy_enabled(배포)가 켜져 있어야 한다.
"""

from __future__ import annotations

import os
import re
import shutil
import stat
import subprocess
import sys
import tempfile
from pathlib import Path

from wk.port import CRED_RE, PREFIXES, URL_RE, GitSource, Tools, diff_files, ok_path

FILES_MAX = 8
OUTPUT_MAX = 6000
PLAN_TIMEOUT_SEC = 600
DEPLOY_TIMEOUT_SEC = 1200


class ShipError(Exception):
    """커밋·배포를 할 수 없다. 다시 해도 같은 결과이므로 재시도하지 않는다."""


def code_prefix(files: list[str]) -> str:
    """저장소 안에서 무들 폴더가 놓인 자리(패치의 파일 경로에서 읽는다). 무들에는 trunk · moodle 이라는 맨 위 폴더가 없다."""
    for prefix in sorted(PREFIXES, key=len, reverse=True):
        if prefix and all(f.startswith(prefix) for f in files):
            return prefix
    return ""


def new_files(diff: str) -> set[str]:
    """패치가 새로 만드는 파일"""
    out, lines = set(), diff.splitlines()
    for i, line in enumerate(lines[:-1]):
        if line.startswith("--- /dev/null") and lines[i + 1].startswith("+++ "):
            out.add(re.sub(r"^b/", "", lines[i + 1][4:].split("\t")[0].strip()))
    return out


def clean(text: str) -> str:
    """화면에 보일 실행 출력: 접속 주소 줄과 주소 속 계정은 뺀다."""
    lines = [ln for ln in text.replace("\r\n", "\n").split("\n") if not ln.lstrip().startswith("▶")]
    return CRED_RE.sub("://", "\n".join(lines)).strip()[-OUTPUT_MAX:]


def remove_tree(path: str) -> None:
    """폴더를 지운다. svn 작업 사본에는 읽기 전용 파일이 있어 Windows 에서는 풀고 지워야 한다."""
    def retry(func, p, _exc):
        try:
            os.chmod(p, stat.S_IWRITE)
            func(p)
        except OSError:
            pass

    shutil.rmtree(path, onerror=retry)


def apply_patch(tools: Tools, root: Path, diff: str, files: list[str]) -> None:
    """작업 사본에 패치를 넣는다. 줄 끝이 CRLF 인 파일은 LF 로 바꿔 넣은 뒤 되돌린다(패치는 LF 로 만들어져 있다)."""
    crlf = []
    for f in files:
        p = root / f
        if p.is_file():
            raw = p.read_bytes()
            if b"\r\n" in raw and raw.count(b"\n") == raw.count(b"\r\n"):
                p.write_bytes(raw.replace(b"\r\n", b"\n"))
                crlf.append(p)
    env = {"GIT_CEILING_DIRECTORIES": str(root.parent)}
    patch = diff.replace("\r\n", "\n").encode("utf-8")
    base = [tools.s.git_bin, "apply", "-p1", "--whitespace=nowarn"]
    try:
        rc, _, err = tools.exec([*base, "--check", "-"], 60, cwd=str(root), env=env, data=patch)
        if rc == 0:
            rc, _, err = tools.exec([*base, "-"], 60, cwd=str(root), env=env, data=patch)
        if rc != 0:
            raise ShipError(f"패치가 지금 소스에 들어가지 않습니다(패치를 만든 뒤 소스가 바뀌었을 수 있습니다): {err[-400:]}")
    finally:
        for p in crlf:
            if p.is_file():
                p.write_bytes(p.read_bytes().replace(b"\r\n", b"\n").replace(b"\n", b"\r\n"))


def same_files(changed: set[str], files: list[str]) -> None:
    if changed != set(files):
        raise ShipError("바뀐 파일이 승인된 파일 목록과 다릅니다. 승인: " + ", ".join(sorted(files))
                        + " / 실제: " + (", ".join(sorted(changed)) or "없음"))


class SvnCopy:
    """svn: 고칠 파일만 받은 작업 사본. 일감이 끝나면 지운다."""

    def __init__(self, tools: Tools, url: str, files: list[str], diff: str = ""):
        self.t, self.url, self.files, self.diff = tools, url.rstrip("/"), files, diff
        self.root = Path()
        self._tmp = ""

    def _svn(self, args: list[str], timeout: int | None = None) -> tuple[int, str, str]:
        rc, out, err = self.t.exec([self.t.s.svn_bin, *args, "--non-interactive"], timeout or self.t.s.repo_timeout_sec,
                                   cwd=str(self.root) if self._tmp else None)
        return rc, out.decode("utf-8", "replace"), err

    def open(self) -> None:
        base = self.t.s.work_dir / "ship"
        base.mkdir(parents=True, exist_ok=True)
        tmp = tempfile.mkdtemp(prefix="wc-", dir=base)
        rc, _, err = self.t.exec([self.t.s.svn_bin, "checkout", "--depth", "empty", "-q", "--non-interactive", "--", self.url, tmp],
                                 self.t.s.repo_timeout_sec)
        self._tmp, self.root = tmp, Path(tmp)
        if rc != 0:
            raise ShipError(f"svn 작업 사본을 받지 못했습니다: {err[-300:] or f'종료코드 {rc}'}")
        fresh = new_files(self.diff)
        have = [f for f in self.files if f not in fresh]
        if have:
            rc, _, err = self._svn(["update", "--parents", "-q", "--", *have])
            if rc != 0:
                raise ShipError(f"svn 에서 파일을 받지 못했습니다: {err[-300:]}")
        for f in fresh:   # 새 파일이 놓일 폴더(있으면 받아 둔다. 없으면 svn add 가 만든다)
            if "/" in f:
                self._svn(["update", "--parents", "--depth", "empty", "-q", "--", f.rsplit("/", 1)[0]])

    def stage(self) -> None:
        """패치를 넣고 바뀐 파일이 승인된 목록과 같은지 확인한다(커밋은 하지 않는다)."""
        apply_patch(self.t, self.root, self.diff, self.files)
        fresh = [f for f in self.files if f in new_files(self.diff)]
        if fresh:
            rc, _, err = self._svn(["add", "--parents", "--force", "-q", "--", *fresh])
            if rc != 0:
                raise ShipError(f"svn add 실패: {err[-300:]}")
        rc, out, err = self._svn(["status"])
        if rc != 0:
            raise ShipError(f"svn status 실패: {err[-300:]}")
        changed = set()
        for line in out.splitlines():
            path = line[8:].strip().replace("\\", "/") if len(line) > 8 else ""
            if path and not (self.root / path).is_dir():
                changed.add(path)
        same_files(changed, self.files)

    def check(self) -> None:
        """시험 실행: 넣어 보기만 한다. 작업 사본은 일감이 끝나면 지워진다."""
        self.stage()

    def commit(self, message: str) -> str:
        self.stage()
        msg = self.root.parent / (self.root.name + ".msg")
        msg.write_bytes(message.encode("utf-8"))
        try:
            rc, out, err = self._svn(["commit", "-F", str(msg), "--encoding", "UTF-8"])
        finally:
            msg.unlink(missing_ok=True)
        m = re.search(r"Committed revision (\d+)", out)
        if rc != 0 or not m:
            raise ShipError(f"svn commit 실패: {(err or out)[-400:] or f'종료코드 {rc}'}")
        self._svn(["update", "-q"])   # 작업 사본을 방금 커밋한 리비전으로 맞춘다(배포가 이력을 읽는다)
        return "r" + m.group(1)

    def close(self) -> None:
        if self._tmp:
            remove_tree(self._tmp)


class GitCopy:
    """git: 작업기 전용 사본(var/repos/…, 패치 옮기기와 같은 곳)에서 커밋하고 push 한다."""

    def __init__(self, tools: Tools, url: str, files: list[str], diff: str = ""):
        self.t, self.files, self.diff = tools, files, diff
        self.src = GitSource(tools, url)
        self.root = Path()

    def _git(self, args: list[str], timeout: int = 300) -> tuple[int, str, str]:
        # 줄 끝 설정(core.autocrlf)은 사본을 받을 때와 같아야 한다. 여기서 바꾸면 손대지 않은 파일까지 바뀐 것으로 보인다
        rc, out, err = self.t.exec([self.t.s.git_bin, "-c", "core.longpaths=true", "-C", str(self.root), *args], timeout)
        return rc, out.decode("utf-8", "replace").rstrip(), err

    def open(self) -> None:
        self.src.open()          # 원격의 지금 상태로 맞춘다
        self.root = self.src.path

    def check(self) -> None:
        """시험 실행: 패치를 넣어 보고 바뀐 파일을 확인한 뒤 사본을 되돌린다. 커밋 · push 는 하지 않는다."""
        try:
            apply_patch(self.t, self.root, self.diff, self.files)
            self._git(["add", "--", *self.files])
            rc, out, err = self._git(["status", "--porcelain", "--untracked-files=all"])
            if rc != 0:
                raise ShipError(f"git status 실패: {err[-300:]}")
            same_files({ln[3:].strip().strip('"').replace("\\", "/") for ln in out.splitlines() if len(ln) > 3}, self.files)
        finally:
            self._git(["reset", "-q", "--hard", "HEAD"])
            self._git(["clean", "-fdq"])

    def commit(self, message: str) -> str:
        rc, branch, err = self._git(["rev-parse", "--abbrev-ref", "HEAD"])
        rc2, before, _ = self._git(["rev-parse", "HEAD"])
        if rc != 0 or rc2 != 0 or branch in ("", "HEAD"):
            raise ShipError(f"저장소의 브랜치를 알 수 없습니다: {err[-200:]}")
        try:
            apply_patch(self.t, self.root, self.diff, self.files)
            rc, _, err = self._git(["add", "--", *self.files])
            if rc != 0:
                raise ShipError(f"git add 실패: {err[-300:]}")
            rc, out, err = self._git(["status", "--porcelain", "--untracked-files=all"])
            if rc != 0:
                raise ShipError(f"git status 실패: {err[-300:]}")
            same_files({ln[3:].strip().strip('"').replace("\\", "/") for ln in out.splitlines() if len(ln) > 3}, self.files)
            msg = self.root.parent / (self.root.name + ".msg")
            msg.write_bytes(message.encode("utf-8"))
            try:
                rc, out, err = self._git(["-c", "i18n.commitEncoding=utf-8", "commit", "-q", "-F", str(msg)])
            finally:
                msg.unlink(missing_ok=True)
            if rc != 0:
                raise ShipError(f"git commit 실패(이 PC 의 git 사용자 이름·메일 설정을 확인하세요): {(err or out)[-400:]}")
            rc, _, err = self._git(["push", "-q", "origin", f"HEAD:refs/heads/{branch}"], self.t.s.repo_timeout_sec)
            if rc != 0:
                raise ShipError(f"git push 실패: {err[-400:]}")
        except ShipError:
            # 올리지 못한 것은 사본에 남기지 않는다
            self._git(["reset", "-q", "--hard", before])
            self._git(["clean", "-fdq"])
            raise
        rc, commit, _ = self._git(["rev-parse", "HEAD"])
        if rc != 0 or not re.fullmatch(r"[0-9a-f]{40}", commit):
            raise ShipError("커밋 번호를 읽지 못했습니다")
        self._git(["fetch", "-q", "--deepen", "200", "origin"], self.t.s.repo_timeout_sec)   # 배포가 이력을 읽는다(안 되면 그대로 둔다)
        return commit

    def close(self) -> None:
        pass


def safepush_path(settings) -> Path:
    given = getattr(settings, "safepush_py", "")
    return Path(given) if given else Path(settings.coach_dir or "-").parent / "safepush" / "safepush.py"


def deploy(settings, root: Path, school: dict, files: list[str], progress=lambda text: None, run=subprocess.run) -> dict:
    """safepush 로 이번 커밋의 파일만 운영에 올린다. 결과: {state: deployed|failed|mismatch, files, missing, summary, output}"""
    script = safepush_path(settings)
    if not script.is_file():
        return {"state": "failed", "files": [], "missing": [], "output": "",
                "summary": "safepush 를 찾지 못했습니다(.env 의 SLACKAI_SAFEPUSH 또는 SLACKAI_COACH_DIR)"}
    prefix = code_prefix(files)
    rel = [f[len(prefix):] for f in files]
    cmd = [sys.executable, str(script), str(school.get("name") or ""), "--subdir", prefix.rstrip("/") or "."]
    for f in rel:
        cmd += ["--only", f]
    env = {**os.environ, "PYTHONIOENCODING": "utf-8", "PYTHONUTF8": "1"}

    def call(extra: list[str], timeout: int) -> tuple[int, str]:
        try:
            c = run([*cmd, *extra], cwd=str(root), env=env, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                    timeout=timeout)
        except subprocess.TimeoutExpired:
            return 124, f"{timeout}초 안에 끝나지 않았습니다"
        except OSError as e:
            return 127, str(e)
        return c.returncode, (c.stdout or b"").decode("utf-8", "replace")

    progress("운영 배포 계획 확인(safepush)")
    rc, plan = call([], PLAN_TIMEOUT_SEC)
    out = clean(plan)
    listed = [f for f in rel if f in plan]
    missing = [f for f in rel if f not in plan]
    base = {"files": listed, "missing": missing, "output": out}
    if "🛑" in plan:
        return {**base, "state": "mismatch", "summary": "배포 계획에 충돌/확인불가가 있어 운영에 올리지 않았습니다"}
    if "취소했습니다" not in plan:
        return {**base, "state": "failed", "summary": f"배포 계획을 받지 못했습니다(safepush 종료코드 {rc})"}
    if missing:
        return {**base, "state": "mismatch",
                "summary": "배포 계획에 이번 커밋의 파일이 다 들어 있지 않아 운영에 올리지 않았습니다. 빠진 파일: " + ", ".join(missing)}
    progress("운영 서버에 올리기(safepush)")
    rc, done = call(["--yes"], DEPLOY_TIMEOUT_SEC)
    out = clean(done)
    if rc != 0:
        return {**base, "state": "failed", "output": out,
                "summary": f"운영 배포가 실패했습니다(safepush 종료코드 {rc}). 일부 서버만 반영됐을 수 있습니다"}
    return {**base, "state": "deployed", "output": out, "summary": f"운영 서버에 파일 {len(rel)}개를 올렸습니다"}


def run(job: dict, settings, progress=lambda text: None, tools: Tools | None = None, copy=None, deployer=deploy) -> dict:
    """커밋·배포 일감 하나. iWorks 에 올릴 결과({"ship": …})를 돌려준다."""
    allow = getattr(settings, "ship_allow", "")
    if allow not in ("dry", "commit", "deploy"):
        raise ShipError("이 작업기는 커밋·배포를 허용하지 않습니다(.env 의 SLACKAI_SHIP_ALLOW)")
    inp = job.get("input") or {}
    school, prop = inp.get("school") or {}, inp.get("proposal") or {}
    step = "deploy" if inp.get("step") == "deploy" else "all"
    dry = step == "all" and bool(inp.get("dry"))
    if allow == "dry" and not dry:
        raise ShipError("이 작업기는 시험 실행만 허용합니다(.env 의 SLACKAI_SHIP_ALLOW=dry). 실제 커밋·배포 일감은 받지 않습니다")
    want_deploy = bool(inp.get("deploy"))
    diff, message = str(prop.get("diff") or ""), str(prop.get("message") or "").strip()
    files = [str(f) for f in (prop.get("files") or [])]
    if not files or len(files) > FILES_MAX or not all(ok_path(f) for f in files) or set(diff_files(diff)) != set(files):
        raise ShipError("패치의 파일 목록을 쓸 수 없습니다")
    url, vcs = str(school.get("repo") or "").strip(), str(school.get("vcs") or "")
    if not URL_RE.match(url) or vcs not in ("git", "svn"):
        raise ShipError("저장소 주소를 쓸 수 없습니다(EnvHub 의 저장소 칸을 확인하세요)")
    if step == "deploy" and allow != "deploy":
        raise ShipError("이 작업기는 운영 배포를 허용하지 않습니다(.env 의 SLACKAI_SHIP_ALLOW=deploy)")
    if step == "all" and not message:
        raise ShipError("커밋 메시지가 없습니다")
    tools = tools or Tools(settings)
    wc = copy or (SvnCopy if vcs == "svn" else GitCopy)(tools, url, files, diff)
    out: dict = {}
    try:
        progress(f"{school.get('name') or '-'} 저장소 받기({vcs})")
        try:
            wc.open()
        except Exception as e:   # PortError(git 사본) 포함
            vpn = f" (VPN: {school.get('vpn')})" if school.get("vpn") else ""
            if dry:
                return {"ship": {"dry": {"ok": False, "summary": f"{e}{vpn}", "files": [], "output": ""}}}
            if step == "all":
                return {"ship": {"commit": {"ok": False, "id": "", "summary": f"{e}{vpn}", "output": ""}}}
            raise ShipError(f"{e}{vpn}") from e
        if dry:
            progress("시험 실행: 패치가 지금 소스에 들어가는지 확인(커밋하지 않음)")
            try:
                wc.check()
            except ShipError as e:
                return {"ship": {"dry": {"ok": False, "summary": str(e), "files": [], "output": ""}}}
            note = f"{vcs} 저장소의 지금 소스에 파일 {len(files)}개가 그대로 바뀝니다. 커밋 · 배포는 하지 않았습니다"
            return {"ship": {"dry": {"ok": True, "files": files, "output": "", "summary": note}}}
        if step == "all":
            progress("패치 넣고 커밋")
            try:
                commit_id = wc.commit(message)
            except ShipError as e:
                return {"ship": {"commit": {"ok": False, "id": "", "summary": str(e), "output": ""}}}
            out["commit"] = {"ok": True, "id": commit_id, "summary": f"{vcs} 커밋 {commit_id[:12]}", "output": ""}
        if not want_deploy:
            return {"ship": out}
        if allow != "deploy":
            out["deploy"] = {"state": "skipped", "files": [], "missing": [], "output": "",
                             "summary": "이 작업기는 운영 배포를 허용하지 않습니다(.env 의 SLACKAI_SHIP_ALLOW=deploy)"}
            return {"ship": out}
        try:
            out["deploy"] = deployer(settings, wc.root, school, files, progress)
        except Exception as e:   # 커밋은 이미 됐다. 배포 실패로만 남긴다
            out["deploy"] = {"state": "failed", "files": [], "missing": [], "output": "", "summary": f"{type(e).__name__}: {e}"}
        return {"ship": out}
    finally:
        wc.close()
