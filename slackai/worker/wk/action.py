"""운영 조치: action 플레이북을 대학 서버에서 실행한다. 모델은 부르지 않는다.

실행하는 것은 iWorks 가 준 두 가지뿐이다.
  builtin cronfix   운영 1번 서버의 root crontab 에서 주석 처리된 무들 크론 줄을 되살린다(wk/cronfix.py 가 고칠 글을 만든다)
  등록된 스크립트    플레이북에 적힌 경로 + 인자. 경로와 인자는 여기서 형식을 다시 확인하고 따옴표로 감싼다

단계
  preview  서버를 읽기만 한다. 무엇을 바꿀지 돌려준다
  apply    미리 본 것과 같은 상태일 때만 바꾼다. crontab 은 서버에 백업을 남기고, 쓴 뒤 다시 읽어 확인한다
  verify   (cronfix) 크론이 실제로 돌았는지 /var/log/cron 의 실행 횟수로 확인한다

서버 접속은 blue-app ai-coach 의 접속 코드(coach/remote.py: 테스트 서버 → checkWeb → 운영 서버)를 그대로 쓴다.
SLACKAI_ACTION_ALLOW 가 그 단계를 허용하지 않으면 접속하지 않는다(preview: 미리 보기만, apply: 실행까지).
"""

from __future__ import annotations

import hashlib
import re
import shlex
import sys
import time
from dataclasses import dataclass, field
from pathlib import Path

from wk import cronfix

SCRIPT_RE = re.compile(r"^[A-Za-z0-9_./-]+$")     # 서버의 스크립트 경로. 공백·따옴표·셸 기호 없음
ARG_NAME_RE = re.compile(r"^[a-z][a-z0-9_]{0,29}$")
CRON_LOGS = ("/var/log/cron", "/var/log/syslog")
SCRIPT_TIMEOUT = 300


def ellipsis(s: str | None, n: int) -> str:
    s = (s or "").replace("\n", " ").strip()
    return s if len(s) <= n else s[: n - 1] + "…"


class ActionError(Exception):
    """조치를 할 수 없다. 다시 해도 같은 결과이므로 재시도하지 않는다."""


@dataclass
class Session:
    """열어 둔 서버. server 는 run(command, stdin=None, timeout=…) → (rc, out, err) 와 user, label, host 를 가진다."""
    server: object
    moodle_dir: str = ""
    php: str = ""
    password: str = ""
    closers: list = field(default_factory=list)
    _sudo_nopass: bool | None = None

    def close(self) -> None:
        for c in self.closers:
            try:
                c()
            except Exception:
                pass

    @property
    def label(self) -> str:
        return f"{getattr(self.server, 'label', '')} {getattr(self.server, 'host', '')}".strip()

    def root(self, command: str, data: str = "", timeout: int = 60) -> tuple[int, str, str]:
        """root 권한으로 실행. root 로 붙었으면 그대로, 아니면 sudo(비밀번호는 stdin 첫 줄)."""
        if getattr(self.server, "user", "") == "root":
            return self.server.run(command, stdin=data.encode("utf-8") if data else None, timeout=timeout)
        if self._sudo_nopass is None:
            # 비밀번호를 묻지 않는 sudo 면 stdin 에 비밀번호를 넣지 않는다(넣으면 명령의 입력으로 들어간다)
            self._sudo_nopass = self.server.run("sudo -n true")[0] == 0
        if self._sudo_nopass:
            return self.server.run("sudo -n " + command, stdin=data.encode("utf-8") if data else None, timeout=timeout)
        return self.server.run("sudo -S -p '' " + command, stdin=(self.password + "\n" + data).encode("utf-8"), timeout=timeout)


class CoachConnector:
    """ai-coach 의 접속 코드로 서버를 연다. coach_dir 는 ai-coach 스킬 폴더(coach.py 가 있는 곳)."""

    def __init__(self, coach_dir: str):
        if not coach_dir or not (Path(coach_dir) / "coach" / "remote.py").is_file():
            raise ActionError("SLACKAI_COACH_DIR 에 ai-coach 스킬 폴더(coach.py 가 있는 곳)를 적어야 합니다")
        if coach_dir not in sys.path:
            sys.path.insert(0, coach_dir)

    def open(self, access_id: int, target: str) -> Session:
        from coach import cli  # noqa: PLC0415 — 경로를 넣은 뒤에야 불러올 수 있다

        try:
            school = cli._school(int(access_id))
            opened, server, directory, php, _key = cli._open_target(school, "ops" if target == "ops" else "test", 0)
        except cli.Exit as e:
            raise ActionError(str(e)) from e
        return Session(server=server, moodle_dir=directory, php=php, password=getattr(server, "_password", ""),
                       closers=[s.close for s in reversed(opened)])


# --------------------------------------------------------------------------- cronfix
def _read_crontab(s: Session) -> str:
    rc, out, err = s.root("crontab -l -u root")
    if rc != 0:
        if "no crontab" in (out + err).lower():
            return ""
        raise ActionError(f"{s.label}: root crontab 을 읽지 못했습니다: {(err or out).strip()[:200]}")
    return out


def _sha(text: str) -> str:
    return hashlib.sha256(text.encode("utf-8")).hexdigest()


def _plan_view(p: cronfix.Plan) -> dict:
    restore = {ln.no for ln in p.restore}
    return {"lines": [{"no": ln.no, "target": ln.target, "active": ln.active, "restore": ln.no in restore, "text": ln.text}
                      for ln in p.lines],
            "notes": list(p.notes)}


def _cron_counts(s: Session) -> dict | None:
    """크론 로그에서 무들 크론 스크립트가 실행된 횟수. 로그를 읽지 못하면 None."""
    for log in CRON_LOGS:
        counts = {}
        for name, tail in cronfix.TARGETS.items():
            rc, out, _ = s.root(f"grep -c -- {shlex.quote(tail)} {log}")
            text = out.strip().splitlines()[-1] if out.strip() else ""
            if rc > 1 or not text.isdigit():     # grep: 0 찾음, 1 없음(횟수 0), 2 오류(파일 없음·권한)
                counts = None
                break
            counts[name] = int(text)
        if counts is not None:
            return counts
    return None


def _crond_alive(s: Session) -> bool:
    rc, _, _ = s.server.run("pgrep -x crond >/dev/null 2>&1 || pgrep -x cron >/dev/null 2>&1")
    return rc == 0


def cron_preview(s: Session) -> dict:
    text = _read_crontab(s)
    p = cronfix.plan(text)
    view = _plan_view(p)
    if p.changed:
        where = ", ".join(f"{ln.target}(줄 {ln.no})" for ln in p.restore)
        summary = f"주석 처리된 크론 줄 {len(p.restore)}개를 되살립니다: {where}"
    elif not p.notes:
        summary = "무들 크론 줄이 모두 활성화돼 있습니다. 바꿀 것이 없습니다"
    else:
        summary = "자동으로 고칠 수 없습니다. 사람이 확인해야 합니다"
    if not _crond_alive(s):
        view["notes"].append("crond(cron) 프로세스가 보이지 않습니다. 크론 데몬이 꺼져 있을 수 있습니다")
    return {"ok": True, "changed": p.changed, "server": s.label, "summary": summary, "hash": _sha(text), **view}


def cron_apply(s: Session, previous: dict, now=time.time) -> dict:
    text = _read_crontab(s)
    if _sha(text) != str(previous.get("hash") or ""):
        raise ActionError("미리 보기 뒤에 crontab 이 바뀌었습니다. 미리 보기를 다시 하세요")
    p = cronfix.plan(text)
    if not p.changed:
        return {"ok": True, "changed": False, "server": s.label, "summary": "바꿀 것이 없습니다", **_plan_view(p)}

    baseline = _cron_counts(s)
    backup = f"/root/crontab.slackai.{time.strftime('%Y%m%d%H%M%S', time.localtime(now()))}.bak"
    rc, out, err = s.root(f"sh -c {shlex.quote('crontab -l -u root > ' + backup)}")
    if rc != 0:
        raise ActionError(f"{s.label}: crontab 백업을 만들지 못해 바꾸지 않았습니다: {(err or out).strip()[:200]}")

    fixed = p.fixed if p.fixed.endswith("\n") else p.fixed + "\n"
    rc, out, err = s.root("crontab -u root -", data=fixed)
    after = _read_crontab(s)
    if rc != 0 or after.rstrip("\n") != fixed.rstrip("\n"):
        # 쓴 것이 기대와 다르면 원래대로 되돌린다
        s.root("crontab -u root -", data=text if text.endswith("\n") else text + "\n")
        detail = (err or out).strip()[:200]
        raise ActionError(f"{s.label}: crontab 을 쓴 뒤 확인이 맞지 않아 원래대로 되돌렸습니다(백업 {backup}): {detail}")

    restored = [ln.target for ln in p.restore]
    return {"ok": True, "changed": True, "server": s.label, "backup": backup, "baseline": baseline, "restored": restored,
            "summary": f"크론 줄 {len(restored)}개를 되살렸습니다({', '.join(restored)}). 백업: {backup}",
            **_plan_view(cronfix.plan(after))}


def cron_verify(s: Session, previous: dict) -> dict:
    """되살린 작업이 실행 뒤에 실제로 돌았는지 본다."""
    restored = [t for t in (previous.get("restored") or []) if t in cronfix.TARGETS]
    p = cronfix.plan(_read_crontab(s))
    off = [t for t in restored if p.status(t) != "active"]
    if off:
        return {"ok": False, "server": s.label, "summary": "되살린 줄이 다시 꺼져 있습니다: " + ", ".join(off)}
    if not _crond_alive(s):
        return {"ok": False, "server": s.label, "summary": "crond(cron) 프로세스가 없습니다. 크론 데몬을 확인해야 합니다"}
    counts = _cron_counts(s)
    base = previous.get("baseline")
    if counts is None or not isinstance(base, dict):
        return {"ok": True, "weak": True, "server": s.label,
                "summary": "크론 로그를 읽지 못해 실행 기록은 확인하지 못했습니다. "
                           "crontab 줄이 활성이고 크론 데몬이 돌고 있는 것까지 확인했습니다"}
    waiting = []
    for t in restored:
        before, nowc = int(base.get(t) or 0), int(counts.get(t) or 0)
        # 로그가 돌아가 횟수가 줄었으면(로테이션) 새 로그에 한 번이라도 있으면 된다
        ran = nowc > before or (nowc < before and nowc > 0)
        if not ran:
            waiting.append(t)
    if waiting:
        return {"ok": False, "pending": True, "server": s.label, "summary": "아직 실행 기록이 없습니다: " + ", ".join(waiting)}
    return {"ok": True, "server": s.label, "summary": "실행 뒤 크론 로그에 실행 기록이 생긴 것을 확인했습니다: " + ", ".join(restored)}


# --------------------------------------------------------------------------- 등록된 스크립트
def script_command(spec: dict, s: Session) -> str:
    script = str(spec.get("script") or "")
    if not SCRIPT_RE.match(script) or ".." in script.split("/"):
        raise ActionError("스크립트 경로를 쓸 수 없습니다")
    if not s.moodle_dir:
        raise ActionError(f"{s.label}: 무들 폴더를 찾지 못했습니다")
    parts = []
    if script.endswith(".php"):
        if not s.php:
            raise ActionError(f"{s.label}: php 실행 파일을 찾지 못했습니다")
        parts.append(shlex.quote(s.php))
    parts.append(shlex.quote(script))
    for a in spec.get("args") or []:
        name, value = str(a.get("name") or ""), str(a.get("value") or "")
        if not ARG_NAME_RE.match(name) or "\n" in value or "\x00" in value or len(value) > 300:
            raise ActionError(f"인자를 쓸 수 없습니다: {name}")
        parts.append(f"--{name}={shlex.quote(value)}")
    return f"cd {shlex.quote(s.moodle_dir)} && " + " ".join(parts)


def script_preview(spec: dict, s: Session) -> dict:
    command = script_command(spec, s)
    script = str(spec["script"])
    path = script if script.startswith("/") else f"{s.moodle_dir}/{script}"
    rc, _, _ = s.server.run(f"test -f {shlex.quote(path)}")
    if rc != 0:
        return {"ok": True, "changed": False, "server": s.label, "command": command,
                "summary": "서버에 스크립트가 없습니다", "notes": [f"{path} 가 없습니다"], "hash": _sha(command)}
    return {"ok": True, "changed": True, "server": s.label, "command": command, "hash": _sha(command),
            "summary": "아래 명령을 실행합니다(아직 실행하지 않았습니다)"}


def script_apply(spec: dict, s: Session, previous: dict) -> dict:
    command = script_command(spec, s)
    if _sha(command) != str(previous.get("hash") or ""):
        raise ActionError("미리 보기와 명령이 달라졌습니다. 미리 보기를 다시 하세요")
    rc, out, err = s.server.run(command, timeout=SCRIPT_TIMEOUT)
    lines = [ln.strip() for ln in out.splitlines() if ln.strip()]
    output = (out.strip() + ("\n[stderr]\n" + err.strip() if err.strip() else ""))[-3000:]
    if rc != 0:
        return {"ok": False, "changed": False, "server": s.label, "command": command, "output": output,
                "summary": f"스크립트가 종료코드 {rc} 로 끝났습니다"}
    return {"ok": True, "changed": True, "server": s.label, "command": command, "output": output,
            "value": ellipsis(lines[-1], 500) if lines else "", "summary": "스크립트를 실행했습니다"}


# --------------------------------------------------------------------------- 일감
def allowed(settings, step: str) -> bool:
    allow = str(getattr(settings, "action_allow", "") or "").lower()
    return allow == "apply" or (allow == "preview" and step == "preview")


def run(job_input: dict, settings, progress=lambda text: None, connector=None) -> dict:
    """조치 일감 하나. iWorks 에 올릴 결과({"action": …})를 돌려준다."""
    step = str(job_input.get("step") or "preview")
    spec = job_input.get("spec") or {}
    previous = job_input.get("previous") or {}
    school = job_input.get("school") or {}
    target = "ops" if job_input.get("target") == "ops" else "test"
    builtin = str(spec.get("builtin") or "")
    if step not in ("preview", "apply", "verify"):
        raise ActionError(f"모르는 단계입니다: {step}")
    if builtin and builtin != "cronfix":
        raise ActionError(f"이 워커가 모르는 내장 조치입니다: {builtin}")
    if not allowed(settings, step):
        raise ActionError(f"이 워커는 조치의 {step} 단계를 허용하지 않습니다(.env 의 SLACKAI_ACTION_ALLOW)")

    progress(f"서버 접속 ({school.get('name') or '-'} {'운영 1번' if target == 'ops' else '테스트'})")
    session = (connector or CoachConnector(getattr(settings, "coach_dir", ""))).open(int(school.get("id") or 0), target)
    try:
        progress({"preview": "미리 보기", "apply": "조치 실행", "verify": "실행 확인"}[step])
        if builtin == "cronfix":
            if step == "preview":
                out = cron_preview(session)
            elif step == "apply":
                out = cron_apply(session, previous)
            else:
                out = cron_verify(session, previous)
        elif step == "preview":
            out = script_preview(spec, session)
        elif step == "apply":
            out = script_apply(spec, session, previous)
        else:
            raise ActionError("스크립트 조치에는 확인 단계가 없습니다")
    finally:
        session.close()
    return {"action": out}
