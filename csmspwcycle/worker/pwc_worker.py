# -*- coding: utf-8 -*-
"""비밀번호 정기 변경 작업기 — 포털(csmspwcycle/api.php)에 물어 일감을 받아 대학 사이트에서 처리한다.

상주 실행은 따로 하지 않는다. 사무실의 envlog 엔진(envlog/daemon/envlogd.py)이 시작할 때
start_in_thread() 를 불러 같은 프로세스 안에서 스레드로 돈다(office_relay.sh / office_relay.bat 하나만 실행).
이 폴더에 .env 가 없으면 켜지지 않는다.

단독 실행(점검·시험용):
  python pwc_worker.py --selftest          설정·포털 연결 확인
  python pwc_worker.py --once              한 바퀴만 돌고 끝낸다
  python pwc_worker.py --once --fake ok    사이트에 접속하지 않고 결과만 흉내 낸다(ok 또는 실패 사유 코드). 시험용

일정은 포털 DB 가 갖는다 — 이 작업기는 POLL_SECONDS 마다 poll 을 부를 뿐이고, 주기가 됐는지는 포털이 판단한다.
비밀번호는 로그에 쓰지 않는다.
"""
from __future__ import annotations

import http.cookiejar
import json
import logging
import logging.handlers
import os
import socket
import sys
import threading
import time
import urllib.error
import urllib.request
from concurrent.futures import ThreadPoolExecutor

HERE = os.path.dirname(os.path.abspath(__file__))
if HERE not in sys.path:
    sys.path.insert(0, HERE)

import pwc_site  # noqa: E402
from pwc_site import Site, Stop, can_login, host_of, login_any  # noqa: E402

ENV_PATH = os.path.join(HERE, ".env")
LOG = logging.getLogger("csmspwcycle")
STOP = threading.Event()


# --------------------------------------------------------------------------- 설정
def default_url() -> str:
    """운영 포털 주소. envlog/daemon/iworks_url.py 한 곳에 적혀 있다(도메인이 바뀌면 거기만 고친다)."""
    folder = os.path.normpath(os.path.join(HERE, "..", "..", "envlog", "daemon"))
    if folder not in sys.path:
        sys.path.append(folder)
    from iworks_url import DEFAULT_IWORKS_URL
    return DEFAULT_IWORKS_URL


def load_env(path: str = ENV_PATH) -> dict:
    """.env 를 읽는다. 파일이 없으면 빈 dict. IWORKS_URL 이 비어 있으면 운영 포털 주소를 채운다."""
    if not os.path.isfile(path):
        return {}
    out = {}
    try:
        with open(path, "r", encoding="utf-8") as f:
            for line in f:
                line = line.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                k, v = line.split("=", 1)
                out[k.strip()] = v.strip().strip('"').strip("'")
    except FileNotFoundError:
        return {}
    if not out.get("IWORKS_URL"):
        out["IWORKS_URL"] = default_url()
    return out


def setup_log() -> None:
    if LOG.handlers:
        return
    os.makedirs(os.path.join(HERE, "var"), exist_ok=True)
    h = logging.handlers.RotatingFileHandler(os.path.join(HERE, "var", "worker.log"), maxBytes=1_000_000,
                                             backupCount=3, encoding="utf-8")
    h.setFormatter(logging.Formatter("%(asctime)s %(levelname)s %(message)s"))
    LOG.addHandler(h)
    LOG.setLevel(logging.INFO)
    LOG.propagate = False


# --------------------------------------------------------------------------- 포털
class Portal:
    """포털 API. 개인 API 토큰(HTTPS 전용)을 쓰고, 토큰이 없으면 이메일·비밀번호로 세션 로그인한다."""

    def __init__(self, env: dict):
        self.base = env.get("IWORKS_URL", "").rstrip("/")
        self.token = env.get("IWORKS_TOKEN", "")
        self.email = env.get("IWORKS_EMAIL", "")
        self.password = env.get("IWORKS_PASSWORD", "")
        if not self.base:
            raise RuntimeError(".env 에 IWORKS_URL 이 없습니다")
        if not self.token and not (self.email and self.password):
            raise RuntimeError(".env 에 IWORKS_TOKEN 또는 IWORKS_EMAIL/IWORKS_PASSWORD 가 필요합니다")
        if self.token and not self.base.startswith("https://") and "//localhost" not in self.base and "//127.0.0.1" not in self.base:
            raise RuntimeError("개인 API 토큰은 HTTPS 에서만 통합니다. IWORKS_URL 을 https 로 적거나 IWORKS_EMAIL/IWORKS_PASSWORD 를 쓰세요")
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.lock = threading.Lock()
        self.logged_in = False

    def _send(self, url: str, body: dict, auth: bool = True):
        req = urllib.request.Request(url, data=json.dumps(body).encode("utf-8"), method="POST",
                                     headers={"Content-Type": "application/json"})
        if auth and self.token:
            req.add_header("Authorization", "Bearer " + self.token)
        with self.opener.open(req, timeout=60) as r:
            return json.loads(r.read().decode("utf-8") or "{}")

    def _login(self) -> None:
        self._send(self.base + "/api/login.php", {"email": self.email, "password": self.password}, auth=False)
        self.logged_in = True

    def call(self, path: str, body: dict | None = None) -> dict:
        url = self.base + "/csmspwcycle/api.php?p=" + path
        with self.lock:
            if not self.token and not self.logged_in:
                self._login()
            try:
                return self._send(url, body or {})
            except urllib.error.HTTPError as e:
                if e.code == 401 and not self.token:
                    self._login()            # 세션이 끊겼다 — 한 번 다시 로그인
                    return self._send(url, body or {})
                detail = ""
                try:
                    detail = json.loads(e.read().decode("utf-8")).get("detail", "")
                except Exception:
                    pass
                raise RuntimeError(f"포털 응답 {e.code} {path} {detail}".strip()) from None


# --------------------------------------------------------------------------- 일감 처리
class Reporter:
    def __init__(self, portal: Portal, job: dict):
        self.portal = portal
        self.job = job

    def send(self, event: str, **extra) -> dict:
        return self.portal.call("/worker/report", dict(extra, item_id=self.job["item_id"], event=event))

    def fail(self, code: str, detail: str, pw_state: str, login_id: str = "") -> None:
        LOG.info("실패 item=%s %s %s [%s] %s", self.job["item_id"], self.job["school"], self.job["env"], code, detail)
        self.send("failed", code=code, detail=detail[:480], pw_state=pw_state, login_id=login_id)


def errors_text(errors: list) -> str:
    return " / ".join(errors[:3]) if errors else ""


def fake_job(job: dict, rep: Reporter, outcome: str) -> None:
    """사이트에 접속하지 않고 결과만 만든다(--fake). 포털 쪽 흐름과 화면을 확인하는 용도."""
    login_id = job["ids"][0]
    if outcome != "ok":
        rep.fail(outcome, "시험용 실패(--fake)", "unchanged", login_id)
        return
    if job["mode"] == "check":
        plan = job["rename_to"] if job["rename_to"] and login_id == job["rename_from"] else ""
        rep.send("done", login_id=login_id, plan_id=plan, note="시험(--fake)")
        return
    if not job["pw_done"] and not rep.send("password_changed", login_id=login_id).get("ok"):
        return
    if job["rename_to"] and login_id == job["rename_from"] and not rep.send("username_changed", new_id=job["rename_to"]).get("ok"):
        return
    rep.send("done", login_id=login_id, note="시험(--fake)")


def check_job(job: dict, rep: Reporter) -> None:
    """사전 점검 — 로그인해서 두 화면이 열리는지만 본다. 저장 요청은 보내지 않는다."""
    url, expect = job["url"], host_of(job["url"])
    site, login_id, err = login_any(url, expect, job["ids"], job["password"])
    if not site:
        rep.fail(err.code, str(err), "unchanged")
        return
    try:
        site.password_form()
        plan = ""
        if job["rename_to"]:
            form, _ = site.user_form()
            name_now = pwc_site.get_field(form["fields"], "username")
            if name_now is None:
                raise Stop("수정 화면에 아이디(username) 칸이 없습니다(이 사이트에서는 웹으로 아이디를 바꿀 수 없음)", "id_form")
            if name_now == job["rename_from"]:
                plan = job["rename_to"]
    except Stop as e:
        rep.fail(e.code, str(e), "unchanged", login_id)
        return
    finally:
        site.logout()
    rep.send("done", login_id=login_id, plan_id=plan,
             note=f"비밀번호 + 아이디 {job['rename_from']} → {plan}" if plan else "비밀번호만")


def change_job(job: dict, rep: Reporter) -> None:
    url, expect = job["url"], host_of(job["url"])
    password, new = job["password"], job["new_password"]
    login_id = ""

    # 1) 비밀번호 — 새 비밀번호는 포털이 미리 적어 두었다(pending). 바뀐 것이 확인되면 포털이 school_access 에 쓴다
    if job["pw_done"]:
        login_id = job["ids"][0]          # 앞선 시도에서 비밀번호까지는 끝났다. password 가 이미 새 값이다
    else:
        site, login_id, err = login_any(url, expect, job["ids"], password)
        if not site and job["had_pending"] and err.code == "login_failed":
            # 앞선 시도에서 사이트에는 들어갔는데 확인을 못 한 경우 — 새 비밀번호로 한 번 로그인해 본다
            site2, login_id2, _ = login_any(url, expect, job["ids"], new)
            if site2:
                site2.logout()
                if not rep.send("password_changed", login_id=login_id2).get("ok"):
                    return
                login_id, password, site = login_id2, new, None
                err = None
        if err:
            rep.fail(err.code, str(err), "unknown" if job["had_pending"] else "unchanged")
            return
        if site:
            try:
                result = site.change_password(password, new)
            except Stop as e:
                site.logout()
                if not e.submitted:
                    rep.fail(e.code, str(e), "unchanged", login_id)
                    return
                result = {"form_again": False, "errors": [str(e)]}
            else:
                site.logout()
            if can_login(url, expect, login_id, new):
                if not rep.send("password_changed", login_id=login_id).get("ok"):
                    return
                password = new
            elif can_login(url, expect, login_id, password):
                # 이전 비밀번호가 그대로 통한다 = 사이트는 바뀌지 않았다
                rep.fail("pw_rejected", "사이트가 비밀번호 변경을 받지 않았습니다. " + errors_text(result["errors"]), "unchanged", login_id)
                return
            else:
                rep.fail("pw_unverified", "변경 요청 뒤 새 비밀번호·이전 비밀번호 어느 쪽으로도 로그인되지 않습니다. "
                         "사이트에서 직접 확인한 뒤 다시 시도하세요", "unknown", login_id)
                return

    # 2) 아이디 — 운영에서 admin 일 때만 csmsathena 로 바꾼다(중복이면 무들이 저장을 거부한다)
    note = ""
    if job["rename_to"] and login_id == job["rename_from"]:
        try:
            site = Site(url, expect)
            site.login(login_id, password)
        except Stop as e:
            rep.fail(e.code, "아이디 변경 전 로그인 실패: " + str(e), "changed", login_id)
            return
        try:
            result = site.set_username(job["rename_to"])
        except Stop as e:
            rep.fail(e.code, str(e), "changed", login_id)
            return
        finally:
            site.logout()
        if not result["changed"]:
            text = errors_text(result["errors"])
            exists = any(w in text for w in ("이미", "already", "exists", "사용 중"))
            rep.fail("id_exists" if exists else "id_rejected",
                     f"아이디를 {job['rename_to']} 로 바꾸지 못했습니다. {text}".strip(), "changed", login_id)
            return
        if not can_login(url, expect, job["rename_to"], password):
            rep.fail("id_rejected", f"아이디 저장 뒤 {job['rename_to']} 로 로그인되지 않습니다. 사이트에서 직접 확인하세요", "changed", login_id)
            return
        if not rep.send("username_changed", new_id=job["rename_to"]).get("ok"):
            return
        if result["other_fields_changed"]:
            note = "아이디 저장 때 다른 프로필 칸도 달라짐: " + ", ".join(result["other_fields_changed"][:6])

    rep.send("done", login_id=login_id, note=note)
    LOG.info("완료 item=%s %s %s", job["item_id"], job["school"], job["env"])


def run_job(portal: Portal, job: dict, fake: str = "") -> None:
    rep = Reporter(portal, job)
    pwc_site.dns_fallback(True)
    try:
        if fake:
            fake_job(job, rep, fake)
        elif job["mode"] == "check":
            check_job(job, rep)
        else:
            change_job(job, rep)
    except Stop as e:
        _safe_fail(rep, e.code, str(e))
    except Exception as e:      # 비밀값이 든 traceback 을 남기지 않는다
        LOG.error("오류 item=%s %s: %s", job["item_id"], type(e).__name__, str(e)[:200])
        _safe_fail(rep, "error", f"{type(e).__name__}: {str(e)[:200]}")
    finally:
        pwc_site.dns_fallback(False)


def _safe_fail(rep: Reporter, code: str, detail: str) -> None:
    try:
        # 어디서 끊겼는지 모른다 — 새 비밀번호를 버리지 않게 unknown 으로 보고한다
        rep.fail(code, detail, "unknown")
    except Exception as e:
        LOG.error("보고 실패 item=%s: %s", rep.job["item_id"], str(e)[:200])


def run_school(portal: Portal, jobs: list, fake: str) -> None:
    """한 대학의 줄은 차례로(테스트 → 운영) 처리한다."""
    for job in jobs:
        if STOP.is_set():
            return       # 가져가 놓고 못 한 줄은 포털이 30분 뒤 '작업기 중단'으로 돌린다
        run_job(portal, job, fake)


def run_once(portal: Portal, threads: int = 4, fake: str = "") -> int:
    """한 바퀴: poll → 대기 줄이 있으면 다 없어질 때까지 claim·처리. 처리한 줄 수를 돌려준다."""
    state = portal.call("/worker/poll", {"host": socket.gethostname()})
    if state.get("created_run"):
        LOG.info("주기가 되어 자동 회차 %s 를 만들었습니다", state["created_run"])
    done = 0
    while state.get("pending") and not STOP.is_set():
        jobs = portal.call("/worker/claim", {"limit": threads * 2}).get("jobs", [])
        if not jobs:
            break        # 남은 줄은 다른 작업기가 처리 중인 대학의 것이다
        by_school: dict = {}
        for j in jobs:
            by_school.setdefault(j["school_id"], []).append(j)
        with ThreadPoolExecutor(max_workers=threads, thread_name_prefix="pwcycle") as pool:
            for group in by_school.values():
                pool.submit(run_school, portal, group, fake)
        done += len(jobs)
        state = portal.call("/worker/poll", {"host": socket.gethostname()})
    return done


def serve(env: dict) -> None:
    setup_log()
    poll = max(20, int(env.get("POLL_SECONDS", "60") or 60))
    threads = max(1, min(8, int(env.get("THREADS", "4") or 4)))
    pwc_site.UNLOCK_USERNAME = env.get("UNLOCK_USERNAME", "1") != "0"
    portal = None
    LOG.info("작업기 시작 (포털 %s, %s초마다, 동시 %s곳)", env.get("IWORKS_URL", ""), poll, threads)
    while not STOP.is_set():
        try:
            portal = portal or Portal(env)
            n = run_once(portal, threads)
            if n:
                LOG.info("%s줄 처리", n)
        except Exception as e:      # 포털이 잠시 안 열려도 엔진과 이 스레드는 계속 돈다
            LOG.error("한 바퀴 실패: %s: %s", type(e).__name__, str(e)[:200])
        STOP.wait(poll)
    LOG.info("작업기 종료")


def start_in_thread(log=print):
    """envlog 엔진이 부른다. .env 가 있으면 데몬 스레드로 돌리고 스레드를, 없으면 None 을 돌려준다."""
    env = load_env()
    if not env:
        log("[csmspwcycle] csmspwcycle/worker/.env 가 없어 비밀번호 정기 변경 작업기는 켜지 않습니다")
        return None
    t = threading.Thread(target=serve, args=(env,), name="pwcycle-serve", daemon=True)
    t.start()
    log(f"[csmspwcycle] 비밀번호 정기 변경 작업기를 같이 돌립니다 (포털 {env['IWORKS_URL']}, 로그 csmspwcycle/worker/var/worker.log)")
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
    env = load_env()
    if not env:
        print(f".env 가 없습니다: {ENV_PATH} (.env.example 을 복사해 채우세요)")
        return 1
    setup_log()
    pwc_site.UNLOCK_USERNAME = env.get("UNLOCK_USERNAME", "1") != "0"
    try:
        portal = Portal(env)
        if "--selftest" in argv:
            state = portal.call("/worker/poll", {"host": socket.gethostname()})
            print(f"포털 연결 정상. 대기 줄 {state.get('pending', 0)}개, 포털 시각 {state.get('now', '')}")
            return 0
        if "--once" in argv:
            fake = argv[argv.index("--fake") + 1] if "--fake" in argv and argv.index("--fake") + 1 < len(argv) else ""
            n = run_once(portal, max(1, min(8, int(env.get("THREADS", "4") or 4))), fake)
            print(f"{n}줄 처리" + (f" (시험: {fake})" if fake else ""))
            return 0
    except Exception as e:
        print(f"오류: {type(e).__name__}: {str(e)[:300]}")
        return 1
    print(__doc__)
    return 0


if __name__ == "__main__":
    sys.exit(main())
