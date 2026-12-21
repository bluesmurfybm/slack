"""작업기 설정. slackai/worker/.env (git 에 올리지 않는다) 와 환경변수에서 읽는다. 환경변수가 우선한다."""

from __future__ import annotations

import os
import sys
from dataclasses import dataclass
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
ENV_PATH = ROOT / ".env"

# IWORKS_URL 을 적지 않았을 때 붙는 운영 iWorks. 주소는 envlog/daemon/iworks_url.py 한 곳에 있다(도메인이 바뀌면 거기만 고친다)
_SHARED = ROOT.parent.parent / "envlog" / "daemon"
if str(_SHARED) not in sys.path:
    sys.path.append(str(_SHARED))
from iworks_url import DEFAULT_IWORKS_URL  # noqa: E402


def read_env_file(path: Path) -> dict[str, str]:
    """KEY=값 줄만 읽는다. # 주석과 빈 줄은 건너뛰고, 값을 감싼 따옴표는 벗긴다."""
    out: dict[str, str] = {}
    try:
        text = path.read_text(encoding="utf-8")
    except OSError:
        return out
    for line in text.splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, value = line.split("=", 1)
        value = value.strip()
        if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
            value = value[1:-1]
        out[key.strip()] = value
    return out


@dataclass(frozen=True)
class Settings:
    iworks_url: str          # 포털 주소. IWORKS_URL 이 없으면 운영 주소. 로컬 시험 때만 따로 적는다
    iworks_token: str        # iWorks 개인 API 토큰(iwk_…)
    action_allow: str        # ""(안 함) | preview(미리 보기만) | apply(실행까지). 지침 문서대로 실행도 이 값을 따른다
    coach_dir: str           # blue-app ai-coach 스킬 폴더(coach.py 가 있는 곳). 서버 접속 코드를 빌려 쓴다
    poll_sec: int
    http_timeout_sec: int
    work_dir: Path           # 로그가 놓이는 곳
    port_allow: bool = False     # 패치 옮기기(코드 수정 지침의 패치 만들기)를 받는다. 저장소를 읽기만 한다
    ship_allow: str = ""         # 커밋·운영 배포: ""(안 함) | dry(시험 실행만) | commit(커밋·push 까지) | deploy(safepush 로 운영 배포까지)
    safepush_py: str = ""        # blue-app safepush 스킬의 safepush.py. 비우면 coach_dir 옆의 safepush/safepush.py
    git_bin: str = "git"
    svn_bin: str = "svn"
    php_bin: str = ""            # 문법 검사에 쓸 php. 비우면 PATH 에서 찾는다
    repo_timeout_sec: int = 600  # 저장소에서 받는 데 기다리는 시간
    repo_keep_days: int = 30     # 이 일수 동안 쓰지 않은 git 사본은 지운다

    @property
    def repos_path(self) -> Path:
        """패치 옮기기가 쓰는 git 저장소의 작업기 전용 사본이 놓이는 곳."""
        return self.work_dir / "repos"

    @property
    def api_url(self) -> str:
        return self.iworks_url.rstrip("/") + "/slackai/api.php"


def load(env_file: Path | None = None, environ: dict | None = None) -> Settings:
    values = read_env_file(env_file or ENV_PATH)
    values.update({k: v for k, v in (os.environ if environ is None else environ).items() if v != ""})

    def get(key: str, default: str = "") -> str:
        return str(values.get(key, default)).strip()

    allow = get("SLACKAI_ACTION_ALLOW").lower()
    ship = get("SLACKAI_SHIP_ALLOW").lower()
    return Settings(
        iworks_url=get("IWORKS_URL") or DEFAULT_IWORKS_URL,
        iworks_token=get("IWORKS_API_TOKEN"),
        action_allow=allow if allow in ("preview", "apply") else "",
        coach_dir=get("SLACKAI_COACH_DIR"),
        poll_sec=max(5, int(get("SLACKAI_POLL_SEC", "15"))),
        http_timeout_sec=int(get("SLACKAI_HTTP_TIMEOUT_SEC", "120")),
        work_dir=Path(get("SLACKAI_WORK_DIR") or ROOT / "var"),
        port_allow=get("SLACKAI_PORT_ALLOW").lower() in ("1", "true", "yes", "on"),
        ship_allow=ship if ship in ("dry", "commit", "deploy") else "",
        safepush_py=get("SLACKAI_SAFEPUSH"),
        git_bin=get("SLACKAI_GIT_BIN") or "git",
        svn_bin=get("SLACKAI_SVN_BIN") or "svn",
        php_bin=get("SLACKAI_PHP_BIN"),
        repo_timeout_sec=max(30, int(get("SLACKAI_REPO_TIMEOUT_SEC", "600"))),
        repo_keep_days=max(0, int(get("SLACKAI_REPO_KEEP_DAYS", "30"))),
    )
