"""워커 전용 저장소 사본(git)에서 바뀐 파일을 읽고, 받은 그대로 되돌린다. 코드 반영(wk/commit.py)이 쓴다."""

from __future__ import annotations

from pathlib import Path

from wk.repos import RepoError, Repos

THIRD_PARTY = ("csmsibt", "csmsmedia", "ruauth", "talk")   # 타 업체 플러그인 폴더 이름. 봇이 커밋하지 않는다


def third_party(file: str) -> bool:
    return any(part in THIRD_PARTY for part in file.split("/"))


class Workcopy:
    def __init__(self, repos: Repos, path: Path):
        self.r, self.path = repos, path
        self.git = [repos.s.git_bin, "-C", str(path), "-c", "core.autocrlf=false", "-c", "core.quotepath=false"]

    def changed(self) -> list[str]:
        self.r._exec([*self.git, "add", "-A"])
        rc, out, err = self.r._exec([*self.git, "diff", "--cached", "--name-only", "HEAD"])
        if rc != 0:
            raise RepoError(f"바뀐 파일을 읽지 못했습니다: {err[-200:]}")
        return [ln.strip() for ln in out.splitlines() if ln.strip()]

    def restore(self) -> None:
        """사본을 받은 그대로 되돌린다(고친 것, 새로 만든 파일 모두)."""
        self.r._exec([*self.git, "reset", "-q", "--hard", "HEAD"], 300)
        self.r._exec([*self.git, "clean", "-fdq"], 300)
