"""워커 설정. slackai/worker/.env (git 에 올리지 않는다) 와 환경변수에서 읽는다. 환경변수가 우선한다."""

from __future__ import annotations

import os
from dataclasses import dataclass
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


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


# IWORKS_URL 을 적지 않았을 때 붙는 운영 iWorks. 도메인이 바뀌면 여기 한 곳만 고친다(워커 PC 의 .env 는 그대로)
DEFAULT_IWORKS_URL = "https://iworks.bizblue.co.kr"


@dataclass(frozen=True)
class Settings:
    iworks_url: str          # 포털 주소. IWORKS_URL 이 없으면 운영 주소(DEFAULT_IWORKS_URL). 로컬 시험 때만 따로 적는다
    iworks_token: str        # iWorks 개인 API 토큰(iwk_…)
    claude_bin: str
    node_bin: str
    model_triage: str        # 접수 분석 모델
    model_rerank: str        # 유사 문의 재정렬 모델
    budget_triage_usd: float
    budget_rerank_usd: float
    llm_timeout_sec: int
    poll_sec: int
    http_timeout_sec: int
    work_dir: Path           # claude 실행 폴더와 로그. 대학 소스가 아닌 빈 폴더여야 한다
    repos_dir: Path | None = None     # 커밋할 저장소를 받아 두는 워커 전용 폴더. 비우면 work_dir/repos
    repo_timeout_sec: int = 1800      # clone·pull 한 번의 제한 시간
    git_bin: str = "git"
    action_allow: str = ""            # 운영 조치: ""(안 함) | preview(미리 보기만) | apply(실행까지)
    coach_dir: str = ""               # blue-app ai-coach 스킬 폴더(coach.py 가 있는 곳). 서버 접속 코드를 빌려 쓴다
    commit_allow: bool = False        # 코드 반영: 승인된 수정안을 워커 전용 사본에서 커밋·push 한다(git 만)
    know_record: bool = True          # 코드 반영 뒤 지식방(blue-knowledge)에 기록한다(/blue-app:know-record <해시> --auto)
    know_model: str = "sonnet"
    know_dir: str = ""                # 지식 저장소 경로. 비우면 ~/.claude/blue-app.conf 의 dir
    csms45_repo: str = ""             # csms45 git 주소. csms45 기준 수정안(base=csms45)을 커밋할 곳
    deploy_allow: str = ""            # 긴급 배포: ""(안 함) | preview(미리 보기만) | deploy(실제 배포까지)
    deploy_lxp_dir: str = ""          # blue-app deploy-lxp-projects 스킬 폴더(deploy.py 가 있는 곳)
    deploy_svn_dir: str = ""          # blue-app deploy-svn-projects 스킬 폴더
    repo_keep_days: int = 30          # 이 일수 동안 쓰지 않은 워커 전용 저장소 사본은 지운다(0 이면 지우지 않는다)

    @property
    def repos_path(self) -> Path:
        return self.repos_dir or self.work_dir / "repos"

    @property
    def api_url(self) -> str:
        return self.iworks_url.rstrip("/") + "/slackai/api.php"


def load(env_file: Path | None = None, environ: dict | None = None) -> Settings:
    values = read_env_file(env_file or ROOT / ".env")
    values.update({k: v for k, v in (os.environ if environ is None else environ).items() if v != ""})

    def get(key: str, default: str = "") -> str:
        return str(values.get(key, default)).strip()

    work = Path(get("SLACKAI_WORK_DIR") or ROOT / "var")
    return Settings(
        iworks_url=get("IWORKS_URL") or DEFAULT_IWORKS_URL,
        iworks_token=get("IWORKS_API_TOKEN"),
        claude_bin=get("CLAUDE_BIN", "claude"),
        node_bin=get("NODE_BIN", "node"),
        model_triage=get("SLACKAI_MODEL_TRIAGE", "sonnet"),
        model_rerank=get("SLACKAI_MODEL_RERANK", "haiku"),
        budget_triage_usd=float(get("SLACKAI_BUDGET_TRIAGE_USD", "0.6")),
        budget_rerank_usd=float(get("SLACKAI_BUDGET_RERANK_USD", "0.3")),
        llm_timeout_sec=int(get("SLACKAI_LLM_TIMEOUT_SEC", "600")),
        poll_sec=max(5, int(get("SLACKAI_POLL_SEC", "15"))),
        http_timeout_sec=int(get("SLACKAI_HTTP_TIMEOUT_SEC", "120")),
        work_dir=work,
        repos_dir=Path(get("SLACKAI_REPOS_DIR")) if get("SLACKAI_REPOS_DIR") else None,
        repo_timeout_sec=int(get("SLACKAI_REPO_TIMEOUT_SEC", "1800")),
        git_bin=get("GIT_BIN", "git"),
        action_allow=get("SLACKAI_ACTION_ALLOW").lower(),
        coach_dir=get("SLACKAI_COACH_DIR"),
        commit_allow=get("SLACKAI_COMMIT_ALLOW").lower() in ("1", "true", "yes", "on"),
        know_record=get("SLACKAI_KNOW_RECORD", "1").lower() not in ("0", "false", "no", "off"),
        know_model=get("SLACKAI_KNOW_MODEL", "sonnet"),
        know_dir=get("SLACKAI_KNOW_DIR"),
        csms45_repo=get("SLACKAI_CSMS45_REPO"),
        deploy_allow=get("SLACKAI_DEPLOY_ALLOW").lower() if get("SLACKAI_DEPLOY_ALLOW").lower() in ("preview", "deploy") else "",
        deploy_lxp_dir=get("SLACKAI_DEPLOY_LXP_DIR"),
        deploy_svn_dir=get("SLACKAI_DEPLOY_SVN_DIR"),
        repo_keep_days=max(0, int(get("SLACKAI_REPO_KEEP_DAYS", "30"))),
    )
