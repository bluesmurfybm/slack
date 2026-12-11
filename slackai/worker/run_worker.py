"""티켓 AI 1차 응대 워커. 사내망 PC 에서 돌며 iWorks 에서 일감을 가져와 분석하고 결과를 올린다.

    python run_worker.py --selftest          설정·claude·iWorks 연결 점검 (--llm 을 붙이면 모델 호출까지)
    python run_worker.py --dry-run Rec…      그 티켓을 접수 분석해 결과만 출력(아무것도 저장하지 않는다)
    python run_worker.py --once              일감 하나만 처리
    python run_worker.py                     계속 실행

설정은 같은 폴더의 .env (.env.example 참고).
"""

from __future__ import annotations

import argparse
import dataclasses
import json
import logging
import os
import re
import socket
import sys
import threading
import time
from logging.handlers import RotatingFileHandler

from wk import action, commit, config, deploy, reply, triage
from wk.action import ActionError
from wk.api import Api, ApiError
from wk.claude_cli import ClaudeCli, LlmError, resolve_claude
from wk.deploy import DeployError
from wk.repos import RepoError, Repos

RUNNERS = {"triage": triage.run, "action": action.run, "commit": commit.run, "deploy": deploy.run,
           "reply": reply.run}   # 일감 종류 → 처리 함수
HEARTBEAT_SEC = 240   # iWorks 는 15분 동안 소식이 없으면 워커가 멈춘 것으로 본다

log = logging.getLogger("slackai")


def setup_logging(settings) -> None:
    for stream in (sys.stdout, sys.stderr):
        try:
            stream.reconfigure(encoding="utf-8", errors="replace")
        except (AttributeError, ValueError):
            pass
    settings.work_dir.mkdir(parents=True, exist_ok=True)
    fmt = logging.Formatter("%(asctime)s %(levelname)s %(message)s")
    handlers = [logging.StreamHandler(sys.stdout),
                RotatingFileHandler(settings.work_dir / "worker.log", maxBytes=1_000_000, backupCount=3, encoding="utf-8")]
    for h in handlers:
        h.setFormatter(fmt)
    logging.basicConfig(level=logging.INFO, handlers=handlers)


def check_settings(settings) -> list[str]:
    problems = []
    if not settings.iworks_url:
        problems.append("iWorks 주소가 없습니다(IWORKS_URL)")
    if not settings.iworks_token:
        problems.append("IWORKS_API_TOKEN 이 없습니다(iWorks 마이페이지 → API 토큰)")
    return problems


def build(settings):
    api = Api(settings.api_url, settings.iworks_token, settings.http_timeout_sec)
    llm = ClaudeCli(resolve_claude(settings.claude_bin, settings.node_bin), settings.work_dir / "llm_cwd",
                    settings.llm_timeout_sec)
    return api, llm


# 설정 화면에서 바꿀 수 있는 값. 그 밖의 값(허용 스위치·경로·토큰)은 서버가 무엇을 보내도 바뀌지 않는다
OVERRIDABLE = {"model_triage": str, "model_rerank": str, "budget_triage_usd": float, "budget_rerank_usd": float}
MODEL_RE = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._\-\[\]]{1,59}$")


def override(settings, values):
    """iWorks 설정 화면의 모델·일감당 상한을 이 일감에만 덮는다. 모양이 틀린 값은 버리고 .env 값을 쓴다."""
    clean = {}
    for key, kind in OVERRIDABLE.items():
        v = (values or {}).get(key) if isinstance(values, dict) else None
        if v is None or not hasattr(settings, key):
            continue
        if kind is str:
            if isinstance(v, str) and MODEL_RE.match(v):
                clean[key] = v
        elif isinstance(v, (int, float)) and not isinstance(v, bool) and 0.05 <= float(v) <= 20:
            clean[key] = float(v)
    if not clean:
        return settings
    if dataclasses.is_dataclass(settings):
        return dataclasses.replace(settings, **clean)
    return type(settings)(**{**vars(settings), **clean})


def process(job: dict, api: Api, llm, settings, worker: str) -> bool:
    """일감 하나 처리. 성공하면 True."""
    job_id = int(job["id"])
    log.info("일감 %s %s %s (시도 %s)", job_id, job.get("kind"), job.get("request_id"), job.get("attempts"))

    last = {"text": ""}

    def progress(text: str) -> None:
        last["text"] = text
        try:
            api.progress(job_id, worker, text)
        except ApiError as e:
            log.warning("진행 보고 실패: %s", e)

    # 저장소 받기나 배포처럼 한 단계가 길어도 일감을 빼앗기지 않게 같은 진행 글을 다시 보낸다
    stop = threading.Event()

    def heartbeat() -> None:
        while not stop.wait(HEARTBEAT_SEC):
            progress(last["text"])

    run = RUNNERS.get(str(job.get("kind")))
    if not run:
        api.failed(job_id, worker, f"이 워커가 모르는 일감입니다: {job.get('kind')}", retryable=False)
        return False
    beat = threading.Thread(target=heartbeat, daemon=True)
    beat.start()
    key = str(job.pop("llm_key", "") or "")   # 사람이 요청한 일감이면 그 사람의 개인 키. 기록·보고에 남기지 않는다
    if key:
        log.info("일감 %s: %s 의 개인 키로 실행", job_id, str(job.get("llm_owner") or "요청자").split("@")[0])
    try:
        llm.api_key = key
        out = run(job["input"], job.get("params") or {}, llm, override(settings, job.get("settings")), progress)
    except LlmError as e:
        text = str(e).replace(key, "***") if key else str(e)
        log.warning("일감 %s 실패: %s", job_id, text)
        api.failed(job_id, worker, text, retryable=e.retryable)
        return False
    except (RepoError, ActionError, DeployError) as e:
        log.warning("일감 %s 실패: %s", job_id, e)
        api.failed(job_id, worker, str(e), retryable=False)
        return False
    except Exception as e:   # 예상하지 못한 오류도 iWorks 에 남겨 화면에서 보이게 한다
        log.exception("일감 %s 오류", job_id)
        api.failed(job_id, worker, f"{type(e).__name__}: {e}", retryable=False)
        return False
    finally:
        llm.api_key = ""
        stop.set()
    for w in out.warnings:
        log.warning("일감 %s: %s", job_id, w)
    api.done(job_id, worker, out.result, out.usage.as_dict())
    log.info("일감 %s 완료 (비용 $%.4f)", job_id, out.usage.cost_usd)
    return True


def step(api: Api, llm, settings, worker: str, kinds: list[str] | None = None) -> bool:
    """한 바퀴: 살아 있음 알림 → 일감 하나. 처리한 일감이 있으면 True."""
    state = api.poll(worker)
    if state.get("queued"):
        log.info("새 티켓 %s건을 일감으로 등록", state["queued"])
    if state.get("over_budget"):
        log.warning("하루 비용 상한에 도달해 쉽니다 ($%.2f / $%.2f)", state.get("daily_cost", 0), state.get("daily_usd", 0))
        return False
    job = api.claim(worker, kinds) if kinds else api.claim(worker)
    if not job:
        return False
    process(job, api, llm, settings, worker)
    return True


def selftest(settings, with_llm: bool) -> int:
    ok = True
    for p in check_settings(settings):
        print("[실패]", p)
        ok = False
    try:
        claude = resolve_claude(settings.claude_bin, settings.node_bin)
        print("[확인] claude:", " ".join(claude))
    except FileNotFoundError as e:
        print("[실패]", e)
        return 1
    if not ok:
        return 1
    api, llm = build(settings)
    try:
        state = api.poll("selftest")
        print(f"[확인] iWorks 연결: 오늘 비용 ${state.get('daily_cost', 0):.2f} / 상한 ${state.get('daily_usd', 0):.2f}")
    except ApiError as e:
        print(f"[실패] iWorks: {e} (HTTP {e.status})")
        ok = False
    if with_llm:
        schema = {"type": "object", "properties": {"ok": {"type": "boolean"}}, "required": ["ok"], "additionalProperties": False}
        try:
            r = llm.generate(system="점검용 호출이다.", user='{"ok": true} 를 그대로 출력한다.', schema=schema,
                             model=settings.model_rerank, budget=0.05)
            print(f"[확인] 모델 호출: {r.model} 응답 {r.data} 비용 ${r.cost_usd:.4f}")
        except LlmError as e:
            print("[실패] 모델 호출:", e)
            ok = False
    return 0 if ok else 1


def main(argv=None) -> int:
    p = argparse.ArgumentParser(description="티켓 AI 1차 응대 워커")
    p.add_argument("--selftest", action="store_true")
    p.add_argument("--llm", action="store_true", help="--selftest 에서 모델 호출까지 확인")
    p.add_argument("--dry-run", metavar="REC_ID", help="그 티켓을 접수 분석해 결과만 출력")
    p.add_argument("--note", default="", help="--dry-run 에서 함께 줄 추가 지시")
    p.add_argument("--once", action="store_true")
    p.add_argument("--kinds", default="",
                   help="이 종류의 일감만 처리(쉼표로 구분). 예: triage,reply (긴 배포 뒤에 줄 서지 않게 빠른 일감 전용 워커를 띄울 때)")
    args = p.parse_args(argv)

    settings = config.load()
    setup_logging(settings)
    if args.selftest:
        return selftest(settings, args.llm)

    problems = check_settings(settings)
    if problems:
        for msg in problems:
            log.error(msg)
        return 1
    try:
        api, llm = build(settings)
    except FileNotFoundError as e:
        log.error("%s", e)
        return 1
    worker = f"{socket.gethostname()}:{os.getpid()}"
    kinds = [k.strip() for k in args.kinds.split(",") if k.strip() in RUNNERS]

    if args.dry_run:
        try:
            out = triage.run(api.preview(args.dry_run), {"note": args.note}, llm, settings, lambda text: log.info("%s", text))
        except (ApiError, LlmError) as e:
            log.error("%s", e)
            return 1
        print(json.dumps({"result": out.result, "usage": out.usage.as_dict(), "warnings": out.warnings},
                         ensure_ascii=False, indent=1))
        return 0

    if args.once:
        try:
            step(api, llm, settings, worker, kinds)
        except ApiError as e:
            log.error("iWorks: %s", e)
            return 1
        return 0

    log.info("워커 시작 %s → %s%s", worker, settings.api_url, f" (일감: {', '.join(kinds)})" if kinds else "")
    wait = settings.poll_sec
    pruned_at = 0.0
    while True:
        if time.time() - pruned_at > 6 * 3600:   # 오래 쓰지 않은 저장소 사본 정리
            pruned_at = time.time()
            for name in Repos(settings).prune():
                log.info("오래 쓰지 않은 저장소 사본을 지웠습니다: %s", name)
        try:
            worked = step(api, llm, settings, worker, kinds)
            wait = min(settings.poll_sec, 5) if kinds else settings.poll_sec
        except ApiError as e:
            worked = False
            wait = min(300, wait * 2)   # iWorks 가 안 열리면 간격을 늘려 다시 시도
            log.warning("iWorks: %s (%s초 뒤 다시 시도)", e, wait)
        except KeyboardInterrupt:
            log.info("워커 종료")
            return 0
        if not worked:
            try:
                time.sleep(wait)
            except KeyboardInterrupt:
                log.info("워커 종료")
                return 0


if __name__ == "__main__":
    sys.exit(main())
