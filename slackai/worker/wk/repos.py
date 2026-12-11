"""코드 반영(wk/commit.py)이 커밋할 git 저장소의 **워커 전용 사본**을 준비한다. 여기서는 저장소에 쓰지 않는다.

워커 전용 폴더(var/repos/…)에 받는다. 이미 있으면 최신으로 갱신하고, 갱신하지 못하면 stale 로 알린다.
이 PC 의 개발자 작업 사본은 쓰지 않는다.

git 은 이 PC 에 저장된 자격 증명을 쓴다. 묻는 창이 뜨지 않게 하고, 없으면 실패로 끝낸다.
"""

from __future__ import annotations

import hashlib
import os
import re
import shutil
import subprocess
import time
from dataclasses import dataclass
from pathlib import Path

from wk.text import decode_best

# 주소는 iWorks(EnvHub)에서 온다. 명령 옵션으로 읽히거나 셸 기호가 섞인 것은 받지 않는다
_URL_RE = re.compile(r"^https?://[A-Za-z0-9\[][^\s'\"<>|&;`$\\]*$")
_CRED_RE = re.compile(r"://[^/@\s]+@")


def remove_tree(path: Path) -> None:
    """폴더를 통째로 지운다. Windows 에서 260자를 넘는 경로와 읽기 전용 파일(.git 의 pack)도 지운다."""
    def retry(func, p, _exc):
        try:
            os.chmod(p, 0o700)
            func(p)
        except OSError:
            pass

    target = str(Path(path).resolve())
    if os.name == "nt" and not target.startswith("\\\\?\\"):
        target = "\\\\?\\" + target
    shutil.rmtree(target, onerror=retry)


class RepoError(Exception):
    """저장소를 준비하지 못했다. 다시 해도 같은 결과이므로 재시도하지 않는다."""


@dataclass
class Repo:
    path: Path
    stale: bool = False    # 갱신하지 못해 전에 받은 것 그대로다


def norm_url(url: str) -> str:
    """비교용: 계정·끝의 / 와 .git 을 빼고 소문자로. http 와 https 는 같은 저장소로 본다."""
    u = _CRED_RE.sub("://", str(url or "").strip())
    u = u.rstrip("/")
    if u.lower().endswith(".git"):
        u = u[:-4]
    u = u.lower()
    return "https://" + u[7:] if u.startswith("http://") else u


def slug(url: str) -> str:
    tail = re.sub(r"[^A-Za-z0-9._-]+", "_", norm_url(url).split("://", 1)[-1]).strip("_")[:60]
    return f"{tail}_{hashlib.sha1(norm_url(url).encode()).hexdigest()[:8]}"


class Repos:
    def __init__(self, settings, run=subprocess.run):
        self.s = settings
        self._run = run

    def _exec(self, argv: list[str], timeout: int = 60, env: dict | None = None) -> tuple[int, str, str]:
        env = {**os.environ, **(env or {})}
        env["GIT_TERMINAL_PROMPT"] = "0"
        env["LC_ALL"] = "C"
        try:
            c = self._run(argv, capture_output=True, timeout=timeout, env=env, stdin=subprocess.DEVNULL)
        except subprocess.TimeoutExpired:
            return 124, "", f"{timeout}초 안에 끝나지 않았습니다"
        except OSError as e:
            return 127, "", str(e)
        return c.returncode, decode_best(c.stdout).strip(), decode_best(c.stderr).strip()

    def prepare(self, school: dict, progress=lambda text: None) -> Repo:
        url = str(school.get("repo") or "").strip()
        if not _URL_RE.match(url) or str(school.get("vcs") or "") != "git":
            raise RepoError("저장소 주소를 쓸 수 없습니다(EnvHub 의 저장소 칸을 확인하세요)")

        root = self.s.repos_path
        root.mkdir(parents=True, exist_ok=True)
        name = slug(url)
        path = root / name
        marker = root / (name + ".ok")   # 한 번 끝까지 받았다는 표시

        if marker.is_file() and path.is_dir():
            progress("저장소 갱신")
            rc, _, _ = self._exec([self.s.git_bin, "-C", str(path), "pull", "--ff-only", "-q"], self.s.repo_timeout_sec)
            os.utime(marker)   # 마지막으로 쓴 날. prune 이 이것으로 오래된 사본을 고른다
            return Repo(path=path, stale=rc != 0)

        progress("저장소 받기(처음이라 오래 걸릴 수 있습니다)")
        if path.exists():
            if path.resolve().parent != root.resolve():
                raise RepoError("저장소 폴더 위치가 올바르지 않습니다")
            remove_tree(path)
            if path.exists():
                raise RepoError("받다 만 저장소 폴더를 지우지 못했습니다(다른 프로그램이 열고 있는지 확인하세요)")
        # core.longpaths: Windows 에서 경로가 260자를 넘는 파일(글꼴 등)이 있어도 받게 한다
        clone = [self.s.git_bin, "clone", "-c", "core.longpaths=true", "--depth", "1", "-q", "--"]
        rc, _, err = self._exec([*clone, url, str(path)], self.s.repo_timeout_sec)
        if rc != 0 and url.lower().startswith("http://"):
            # EnvHub 에 http 로 적혀 있어도 실제로는 https 만 받는 서버가 있다. 같은 저장소이므로 https 로 한 번 더 받는다
            remove_tree(path)
            rc, _, err = self._exec([*clone, "https://" + url[7:], str(path)], self.s.repo_timeout_sec)
        if rc != 0:
            # 오류 글에 주소의 계정이 섞여 나오지 않게 지우고 짧게만 남긴다
            vpn = f" (VPN: {school.get('vpn')})" if school.get("vpn") else ""
            detail = _CRED_RE.sub("://", err)[-300:] or f"종료코드 {rc}"
            raise RepoError(f"저장소를 받지 못했습니다{vpn}: {detail}")
        marker.write_text(norm_url(url), encoding="utf-8")
        return Repo(path=path)

    def prune(self, now: float | None = None) -> list[str]:
        """워커 전용 폴더에서 repo_keep_days 동안 쓰지 않은 사본을 지운다."""
        days = int(getattr(self.s, "repo_keep_days", 0) or 0)
        root = self.s.repos_path
        if days <= 0 or not root.is_dir():
            return []
        limit = (now if now is not None else time.time()) - days * 86400
        removed = []
        for marker in sorted(root.glob("*.ok")):
            path = root / marker.name[:-3]
            try:
                if marker.stat().st_mtime >= limit or path.resolve().parent != root.resolve():
                    continue
            except OSError:
                continue
            remove_tree(path)
            if not path.exists():
                marker.unlink(missing_ok=True)
                removed.append(path.name)
        return removed
