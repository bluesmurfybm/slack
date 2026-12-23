"""슬랙 티켓 AI 의 작업기. iWorks 에서 일감을 가져와 사무실 안에서만 할 수 있는 일을 하고 결과를 올린다.

    action  조치 지침 실행: 대학 서버에서 등록된 스크립트·내장 조치를 실행한다           (.env 의 SLACKAI_ACTION_ALLOW)
    port    패치 옮기기: 대학 저장소에서 파일을 읽어 처리 기록의 패치를 이 대학 소스에 맞춰 옮긴다   (.env 의 SLACKAI_PORT_ALLOW)
    ship    커밋 · 운영 배포: 확인된 패치를 대학 저장소에 커밋하고 safepush 로 운영에 올린다       (.env 의 SLACKAI_SHIP_ALLOW)
    docrun  지침 문서대로 실행: 포털 서버의 모델이 처리 지침 문서를 따라 부르는 명령을 대학 서버에서 실행한다 (.env 의 SLACKAI_ACTION_ALLOW)

모델은 부르지 않는다(접수 분석, 패치를 옮길 때의 판단, 지침 문서를 따르는 판단은 포털 서버가 돌린다). 커밋·push 는 ship 일감에서만 한다.

따로 띄우지 않는다 — EnvLog 엔진(envlog/daemon/envlogd.py)이 시작할 때 start_in_thread() 를 불러 같은 프로세스의
스레드로 돌린다. 사무실 중계(office_relay) 하나만 실행하면 EnvLog·비밀번호 정기 변경·이 작업기가 같이 돈다.
이 폴더에 .env 가 있고 SLACKAI_ACTION_ALLOW(preview · apply) · SLACKAI_PORT_ALLOW · SLACKAI_SHIP_ALLOW 중
하나라도 켜져 있을 때만 켜진다(.env.example 참고).

    python slackai_worker.py --selftest     설정과 iWorks 연결 점검
    python slackai_worker.py --once         일감 하나만 처리
"""

from __future__ import annotations

import logging
import os
import socket
import sys
import threading
from logging.handlers import RotatingFileHandler
from pathlib import Path

HERE = Path(__file__).resolve().parent
if str(HERE) not in sys.path:
    sys.path.insert(0, str(HERE))

from wk import action, config, docrun, port, ship  # noqa: E402
from wk.action import ActionError  # noqa: E402
from wk.api import Api, ApiError  # noqa: E402
from wk.docrun import DocRunError  # noqa: E402
from wk.port import PortError  # noqa: E402
from wk.ship import ShipError  # noqa: E402

KINDS = ["action"]    # 조치만 켰을 때 받는 일감. 실제로 받는 종류는 kinds(settings) 가 정한다
HEARTBEAT_SEC = 240   # iWorks 는 15분 동안 소식이 없으면 작업기가 멈춘 것으로 본다

LOG = logging.getLogger("slackai.worker")
STOP = threading.Event()


def setup_log(settings) -> None:
    if LOG.handlers:
        return
    settings.work_dir.mkdir(parents=True, exist_ok=True)
    fmt = logging.Formatter("%(asctime)s %(levelname)s %(message)s")
    for h in (logging.StreamHandler(sys.stdout),
              RotatingFileHandler(settings.work_dir / "worker.log", maxBytes=1_000_000, backupCount=3, encoding="utf-8")):
        h.setFormatter(fmt)
        LOG.addHandler(h)
    LOG.setLevel(logging.INFO)
    LOG.propagate = False


def kinds(settings) -> list[str]:
    """이 작업기가 받을 일감 종류. 비우면 서버가 다른 종류까지 내주므로, 빈 목록으로는 일감을 받지 않는다."""
    out = ["action", "docrun"] if settings.action_allow else []   # 지침 문서대로 실행은 조치와 같은 허용 값을 따른다
    if getattr(settings, "port_allow", False):
        out.append("port")
    if getattr(settings, "ship_allow", ""):
        out.append("ship")
    return out


SHIP_TEXT = {"dry": "dry(시험 실행만)", "commit": "commit(커밋까지)", "deploy": "deploy(운영 배포까지)"}


def allow_text(settings) -> str:
    """시작 로그·점검에 적는 허용 범위."""
    return (f"조치: {settings.action_allow or '꺼짐'}, 패치 옮기기: {'켜짐' if getattr(settings, 'port_allow', False) else '꺼짐'}, "
            f"커밋·배포: {SHIP_TEXT.get(getattr(settings, 'ship_allow', ''), '꺼짐')}")


def check_settings(settings) -> list[str]:
    problems = []
    if not settings.iworks_token:
        problems.append("IWORKS_API_TOKEN 이 없습니다(iWorks 마이페이지 → API 토큰)")
    if not kinds(settings):
        problems.append("SLACKAI_ACTION_ALLOW 가 비어 있습니다(preview 또는 apply). "
                        "패치 옮기기만 쓰려면 SLACKAI_PORT_ALLOW=1, 커밋·배포는 SLACKAI_SHIP_ALLOW")
    if settings.action_allow and not (Path(settings.coach_dir or "-") / "coach" / "remote.py").is_file():
        problems.append("SLACKAI_COACH_DIR 에 ai-coach 스킬 폴더(coach.py 가 있는 곳)를 적어야 합니다")
    return problems


def process(job: dict, api, settings, worker: str) -> bool:
    """일감 하나 처리. 성공하면 True."""
    job_id = int(job["id"])
    job.pop("llm_key", None)   # 모델을 부르지 않는다. 서버가 실어 보냈더라도 쓰지 않고 남기지 않는다
    LOG.info("일감 %s %s %s (시도 %s)", job_id, job.get("kind"), job.get("request_id"), job.get("attempts"))
    if job.get("kind") not in ("action", "port", "ship", "docrun"):   # 허용하지 않은 종류가 오면 그 일감의 run 이 이유를 적어 거절한다
        api.failed(job_id, worker, f"이 작업기가 모르는 일감입니다: {job.get('kind')}")
        return False

    last = {"text": ""}

    def progress(text: str) -> None:
        last["text"] = text
        try:
            api.progress(job_id, worker, text)
        except ApiError as e:
            LOG.warning("진행 보고 실패: %s", e)

    # 서버 접속이 길어져도 일감을 빼앗기지 않게 같은 진행 글을 다시 보낸다
    done = threading.Event()

    def heartbeat() -> None:
        while not done.wait(HEARTBEAT_SEC):
            progress(last["text"])

    threading.Thread(target=heartbeat, name="slackai-heartbeat", daemon=True).start()
    try:
        if job.get("kind") == "port":
            result = port.run(job, settings, api, worker, progress)
        elif job.get("kind") == "ship":
            result = ship.run(job, settings, progress)
        elif job.get("kind") == "docrun":
            result = docrun.run(job, settings, api, worker, progress)
        else:
            result = action.run(job.get("input") or {}, settings, progress)
    except (ActionError, PortError, ShipError, DocRunError) as e:       # 다시 해도 같은 결과다
        LOG.warning("일감 %s 실패: %s", job_id, e)
        api.failed(job_id, worker, str(e))
        return False
    except Exception as e:         # 예상하지 못한 오류도 iWorks 에 남겨 화면에서 보이게 한다
        LOG.exception("일감 %s 오류", job_id)
        api.failed(job_id, worker, f"{type(e).__name__}: {e}")
        return False
    finally:
        done.set()
    api.done(job_id, worker, result)
    done_ship = result.get("ship") or {}
    what = ((result.get("action") or {}).get("summary") or (result.get("port") or {}).get("state")
            or (result.get("docrun") or {}).get("summary")
            or (done_ship.get("dry") or done_ship.get("deploy") or done_ship.get("commit") or {}).get("summary") or "")
    LOG.info("일감 %s 완료: %s", job_id, str(what)[:200])
    return True


def step(api, settings, worker: str) -> bool:
    """한 바퀴: 일감 하나. 처리한 일감이 있으면 True."""
    job = api.claim(worker, kinds(settings) or KINDS)
    if not job:
        return False
    process(job, api, settings, worker)
    return True


def serve(settings) -> None:
    setup_log(settings)
    api = Api(settings.api_url, settings.iworks_token, settings.http_timeout_sec)
    worker = f"{socket.gethostname()}:{os.getpid()}"
    LOG.info("작업기 시작 %s → %s (%s)", worker, settings.api_url, allow_text(settings))
    if settings.port_allow:
        try:
            removed = port.prune_repos(settings)
            if removed:
                LOG.info("오래 쓰지 않은 저장소 사본 %s개를 지웠습니다", len(removed))
        except OSError as e:
            LOG.warning("저장소 사본 정리 실패: %s", e)
    wait = settings.poll_sec
    while not STOP.is_set():
        try:
            worked = step(api, settings, worker)
            wait = settings.poll_sec
        except ApiError as e:      # iWorks 가 잠시 안 열려도 엔진과 이 스레드는 계속 돈다
            worked = False
            wait = min(300, wait * 2)
            LOG.warning("iWorks: %s (%s초 뒤 다시 시도)", e, wait)
        except Exception as e:
            worked = False
            LOG.error("한 바퀴 실패: %s: %s", type(e).__name__, str(e)[:200])
        if not worked:
            STOP.wait(wait)
    LOG.info("조치 작업기 종료")


def start_in_thread(log=print):
    """envlog 엔진이 부른다. 켤 조건이 되면 데몬 스레드로 돌리고 스레드를, 아니면 None 을 돌려준다."""
    if not config.ENV_PATH.is_file():
        return None
    settings = config.load()
    problems = check_settings(settings)
    if problems:
        log("[slackai] 조치 작업기는 켜지 않습니다: " + " / ".join(problems))
        return None
    STOP.clear()
    t = threading.Thread(target=serve, args=(settings,), name="slackai-serve", daemon=True)
    t.start()
    log(f"[slackai] 티켓 AI 작업기를 같이 돌립니다 (포털 {settings.iworks_url}, 조치 {settings.action_allow or '꺼짐'}, "
        f"패치 옮기기 {'켜짐' if settings.port_allow else '꺼짐'}, 로그 slackai/worker/var/worker.log)")
    return t


def stop() -> None:
    STOP.set()


# --------------------------------------------------------------------------- 단독 실행
def main(argv=None) -> int:
    argv = list(sys.argv[1:] if argv is None else argv)
    for stream in (sys.stdout, sys.stderr):
        try:
            stream.reconfigure(encoding="utf-8", errors="replace")
        except (AttributeError, ValueError):
            pass
    if not config.ENV_PATH.is_file():
        print(f".env 가 없습니다: {config.ENV_PATH} (.env.example 을 복사해 채우세요)")
        return 1
    settings = config.load()
    problems = check_settings(settings)
    for p in problems:
        print("[실패]", p)
    if problems:
        return 1
    api = Api(settings.api_url, settings.iworks_token, settings.http_timeout_sec)
    try:
        if "--selftest" in argv:
            api.poll("selftest")
            print(f"[확인] iWorks 연결 정상 ({settings.iworks_url}), {allow_text(settings)}")
            return 0
        if "--once" in argv:
            setup_log(settings)
            worked = step(api, settings, f"{socket.gethostname()}:{os.getpid()}")
            print("일감 하나를 처리했습니다" if worked else "대기 중인 조치 일감이 없습니다")
            return 0
    except ApiError as e:
        print(f"[실패] iWorks: {e}" + (f" (HTTP {e.status})" if e.status else ""))
        return 1
    print(__doc__)
    return 0


if __name__ == "__main__":
    sys.exit(main())
