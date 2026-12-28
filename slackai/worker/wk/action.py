"""운영 조치: action 플레이북을 대학 서버에서 실행한다. 모델은 부르지 않는다.

실행하는 것은 iWorks 가 준 것뿐이다.
  builtin cronfix   운영 1번 서버의 root crontab 에서 주석 처리된 무들 크론 줄을 되살린다(wk/cronfix.py 가 고칠 글을 만든다)
  builtin coursesetting  학기세팅. blue-app course-setting 스킬의 cs_remote.py 를 불러 미리보기 → 같은 확인값으로 적용한다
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
import json
import re
import shlex
import subprocess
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
    _sudo_tty: bool = False   # 터미널이 있어야 sudo 가 되는 서버(sudoers 의 requiretty)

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
            rc, _, err = self.server.run("sudo -n true")
            self._sudo_nopass = rc == 0
            # "sudo: sorry, you must have a tty to run sudo": 터미널을 붙여서 다시 알아본다
            if rc != 0 and "tty" in err.lower():
                probe = self._pty("sudo -n true")
                if probe is not None:
                    self._sudo_tty, self._sudo_nopass = True, probe[0] == 0
        if self._sudo_tty and not data:
            # 터미널에서는 명령에 줄 입력(data)을 따로 넣을 수 없다. 입력이 없는 명령만 이 길로 간다
            if self._sudo_nopass:
                return self._pty("sudo -n " + command, timeout=timeout)
            return self._pty("sudo -S -p '' " + command, secret=self.password, timeout=timeout)
        if self._sudo_nopass:
            return self.server.run("sudo -n " + command, stdin=data.encode("utf-8") if data else None, timeout=timeout)
        return self.server.run("sudo -S -p '' " + command, stdin=(self.password + "\n" + data).encode("utf-8"), timeout=timeout)


def _session_pty(self, command: str, secret: str = "", timeout: int = 60):
    """터미널을 붙여 실행한다(requiretty 인 서버의 sudo). 접속 코드가 터미널을 붙여 주지 않으므로 그 접속을 직접 쓴다.
    터미널은 출력과 오류가 한 줄기로 나오고 입력을 되비추므로, 되비춤을 끄고 그래도 섞여 나온 비밀번호는 지운다.
    접속을 꺼낼 수 없으면 None."""
    client = getattr(self.server, "_client", None)
    if client is None:
        return None
    chan_in, chan_out, _ = client.exec_command("stty -echo 2>/dev/null; " + command, timeout=timeout, get_pty=True)
    if secret:
        chan_in.write((secret + "\n").encode("utf-8"))
    out = chan_out.read().decode("utf-8", "replace").replace("\r\n", "\n")
    rc = chan_out.channel.recv_exit_status()
    if secret:
        out = out.replace(secret, "")
    return rc, out, ""


Session._pty = _session_pty


def allow_old_host_keys() -> None:
    """옛 서버(무들 2.9 세대, OpenSSH 5.x)의 호스트 키 ssh-rsa 도 받는다.

    새 paramiko 는 ssh-rsa(SHA1 서명) 확인을 빼서 그런 서버에 'no acceptable host key' 로 붙지 못한다.
    목록 맨 끝에 넣으므로 새 방식을 주는 서버는 지금처럼 새 방식으로 붙는다. 이미 받는 paramiko 면 아무것도 하지 않는다.
    """
    import paramiko  # noqa: PLC0415 — 접속할 때만 필요하다
    from cryptography.hazmat.primitives import hashes  # noqa: PLC0415

    transport = paramiko.Transport
    if "ssh-rsa" in transport._key_info:
        return

    class OldRSAKey(paramiko.RSAKey):
        HASHES = {**paramiko.RSAKey.HASHES, "ssh-rsa": hashes.SHA1}

    transport._key_info = {**transport._key_info, "ssh-rsa": OldRSAKey}
    transport._preferred_keys = (*transport._preferred_keys, "ssh-rsa")


class CoachConnector:
    """ai-coach 의 접속 코드로 서버를 연다. coach_dir 는 ai-coach 스킬 폴더(coach.py 가 있는 곳)."""

    def __init__(self, coach_dir: str):
        if not coach_dir or not (Path(coach_dir) / "coach" / "remote.py").is_file():
            raise ActionError("SLACKAI_COACH_DIR 에 ai-coach 스킬 폴더(coach.py 가 있는 곳)를 적어야 합니다")
        if coach_dir not in sys.path:
            sys.path.insert(0, coach_dir)

    def open(self, access_id: int, target: str) -> Session:
        from coach import cli  # noqa: PLC0415 — 경로를 넣은 뒤에야 불러올 수 있다

        allow_old_host_keys()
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


# --------------------------------------------------------------------------- 학기세팅 (blue-app course-setting)
# 묶음을 올리고·웹 서버 계정으로 다시 실행하고·지우는 일은 cs_remote.py 가 한다. 여기서는 인자를 다시 확인하고 결과만 옮긴다.
CS_ARGS = {"example": re.compile(r"[1-9][0-9]{0,9}"), "host": re.compile(r"[A-Za-z0-9.-]{1,200}"),
           "numsections": re.compile(r"[0-9]{1,2}"),
           # 대상 좁히기. exclude: 빼는 강좌 ID(쉼표, 없으면 0). scope: all 학기 전체 / type 예시 강좌와 같은 강좌 타입만
           "exclude": re.compile(r"0|[1-9][0-9]{0,9}(,[1-9][0-9]{0,9}){0,49}"), "scope": re.compile(r"all|type")}
# 티켓에 적힌 값(AI 가 읽은 것). 묶음에는 넘기지 않고, 미리 보기가 읽은 예시 강좌의 값과 견준다. 0 · x 는 "티켓에 적혀 있지 않음"
CS_EXPECT = {"year": re.compile(r"0|20[0-9]{2}"), "term": re.compile(r"0|10|11|20|21"),
             "progress": re.compile(r"[ynx]"), "online": re.compile(r"[ynx]"), "late": re.compile(r"[ynx]"), "offline": re.compile(r"[ynx]")}
CS_TERMS = {"10": "1학기", "11": "여름학기", "20": "2학기", "21": "겨울학기"}
CS_EXPECT_ROWS = {"progress": "진도처리 사용여부", "online": "온라인출석부 사용여부", "late": "지각기능 사용여부", "offline": "오프라인 출석부"}
CS_TIMEOUT = 1800
CS_QUIET_CHECKS = ("rows", "readiness")   # 늘 나오는 안내(함께 바뀌는 테이블, 접속 계정). 적용은 cs_remote 가 웹 서버 계정으로 한다


def cs_script(settings) -> Path:
    path = Path(getattr(settings, "coach_dir", "") or "-").parent / "course-setting" / "scripts" / "cs_remote.py"
    if not path.is_file():
        raise ActionError("blue-app 의 course-setting 스킬을 찾지 못했습니다(SLACKAI_COACH_DIR 옆의 course-setting/scripts/cs_remote.py)")
    return path


def cs_bundle_args(spec: dict) -> list[str]:
    """지침의 인자 → 묶음 인자. numsections 가 0 이면 주차 수를 바꾸지 않는다(넘기지 않는다)."""
    out, seen = [], set()
    for a in spec.get("args") or []:
        name, value = str(a.get("name") or ""), str(a.get("value") or "").strip()
        rule = CS_ARGS.get(name) or CS_EXPECT.get(name)
        if not rule or name in seen or not rule.fullmatch(value):
            raise ActionError(f"인자를 쓸 수 없습니다: {name}")
        seen.add(name)
        if name in CS_EXPECT or (name == "numsections" and int(value) == 0):
            continue
        if name == "exclude":
            if value != "0":
                out.append(f"--exclude-ids={value}")
            continue
        if name == "scope":
            if value == "type":
                out.append("--course-types=example")
            continue
        out.append(f"--{name}={value}")
    if "example" not in seen or "host" not in seen:
        raise ActionError("학기세팅에는 example(예시 강좌 ID)과 host(LMS 주소) 인자가 있어야 합니다")
    return out


def cs_call(argv: list[str], progress=lambda text: None, popen=subprocess.Popen) -> dict:
    """cs_remote.py 를 실행하고 JSON 결과를 돌려준다. 1분마다 진행을 알려 일감이 멈춘 것으로 보이지 않게 한다."""
    proc = popen([sys.executable, *argv], stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    started = time.time()
    while True:
        try:
            out, err = proc.communicate(timeout=60)
            break
        except subprocess.TimeoutExpired:
            if time.time() - started > CS_TIMEOUT:
                proc.kill()
                proc.communicate()
                raise ActionError("학기세팅이 제한 시간 안에 끝나지 않았습니다. 서버 상태를 사람이 확인해야 합니다") from None
            progress(f"학기세팅 실행 중 ({int((time.time() - started) / 60)}분)")
    text = (out or b"").decode("utf-8", "replace")
    start = text.find("{")
    try:
        data = json.loads(text[start:]) if start >= 0 else None
    except ValueError:
        data = None
    if not isinstance(data, dict):
        raise ActionError("학기세팅 결과를 읽지 못했습니다: " + ellipsis(text or (err or b"").decode("utf-8", "replace"), 300))
    if data.get("error"):
        raise ActionError(ellipsis(str(data["error"]), 500))
    return data


def _cs_parts(data: dict) -> tuple[int, dict, str]:
    info = data.get("server") or {}
    result = data.get("result")
    if not isinstance(result, dict):
        raise ActionError("학기세팅 묶음이 결과를 내지 않았습니다: " + ellipsis(str(data.get("output_tail") or ""), 300))
    label = f"{info.get('school', '')} {info.get('server', '')}".strip()
    if data.get("ran_as"):
        label += f" ({data['ran_as']} 계정)"
    return int(data.get("exit_code", 1)), result, label


def _cs_reasons(result: dict) -> list[str]:
    return [str(x) for x in (result.get("reasons") or result.get("problems") or []) if str(x).strip()]


def cs_mismatches(spec: dict, result: dict) -> list[str]:
    """티켓에 적힌 값과 예시 강좌에서 읽은 값이 다른 것. 하나라도 있으면 사람이 확인한다(자동으로 실행하지 않는다)."""
    want = {str(a.get("name") or ""): str(a.get("value") or "").strip() for a in spec.get("args") or []}
    want = {k: v for k, v in want.items() if k in CS_EXPECT and v not in ("", "0", "x")}
    if not want:
        return []
    out = []
    target = result.get("target") or {}
    year, term = str(target.get("year") or ""), str(target.get("semester_code") or "")
    if "year" in want and want["year"] != year:
        out.append(f"티켓과 예시 강좌가 다릅니다 — 연도: 티켓 {want['year']}, 예시 강좌 {year or '알 수 없음'}")
    if "term" in want and want["term"] != term:
        out.append(f"티켓과 예시 강좌가 다릅니다 — 학기: 티켓 {CS_TERMS[want['term']]}({want['term']}), "
                   f"예시 강좌 {CS_TERMS.get(term, '학기 코드')}({term or '알 수 없음'})")
    rows = {}
    for op in result.get("operations") or []:
        if isinstance(op, dict) and op.get("type") == "completion_setting":
            rows = {str(v.get("label") or ""): str(v.get("value") or "") for v in op.get("values") or [] if isinstance(v, dict)}
    for key, label in CS_EXPECT_ROWS.items():
        if key not in want:
            continue
        asked = "예" if want[key] == "y" else "아니오"
        got = rows.get(label, "")
        if not got:
            out.append(f"티켓에 적힌 {label}('{asked}')를 예시 강좌와 견주지 못했습니다(미리 보기에 그 값이 없음)")
        elif got.startswith("예") != (asked == "예"):
            out.append(f"티켓과 예시 강좌가 다릅니다 — {label}: 티켓 '{asked}', 예시 강좌대로 넣으면 '{got}'")
    return out


def cs_narrowed(args: list[str], result: dict) -> list[str]:
    """대상을 좁힌 요청(제외 강좌 · 같은 강좌 타입만)은 사람이 대상을 확인한다(자동으로 실행하지 않는다)."""
    how = []
    for a in args:
        if a.startswith("--exclude-ids="):
            how.append("제외 강좌 " + a.split("=", 1)[1])
        elif a == "--course-types=example":
            how.append("예시 강좌와 같은 강좌 타입만")
    if not how:
        return []
    target = result.get("target") or {}
    types = ", ".join(f"{k} {v}개" for k, v in (target.get("by_type") or {}).items())
    picked = ", ".join(str(x) for x in target.get("course_types") or [])
    return [f"대상을 좁힌 요청입니다({' · '.join(how)}). 학기 전체 {target.get('semester_total', '?')}개 가운데 대상 {target.get('target_count', '?')}개"
            + (f", 고른 타입 {picked}" if picked else "") + (f" (학기의 타입: {types})" if types else "") + " — 요청과 맞는지 확인하세요"]


def cs_preview(spec: dict, school_id: int, target: str, settings, progress=lambda text: None, call=cs_call) -> dict:
    args = cs_bundle_args(spec)
    data = call([str(cs_script(settings)), "preview", "--school", str(int(school_id)), "--target", target, "--", *args], progress)
    code, r, label = _cs_parts(data)
    notes = _cs_reasons(r)
    for c in r.get("checks") or []:
        if isinstance(c, dict) and (c.get("status") == "block" or (c.get("status") == "warn" and c.get("key") not in CS_QUIET_CHECKS)):
            notes.append(f"{c.get('label', '')}: {c.get('text', '')}")
    count = int((r.get("target") or {}).get("apply_count") or 0)
    ok = code == 0 and bool(r.get("ok"))
    if ok:
        notes.extend(cs_mismatches(spec, r))
        notes.extend(cs_narrowed(args, r))
    digest = str(r.get("preview_hash") or "")
    changed = ok and count > 0 and bool(re.fullmatch(r"[0-9a-f]{64}", digest))
    return {"ok": ok, "changed": changed, "server": label, "notes": notes, "hash": digest if changed else "",
            "command": "course-setting " + " ".join(args),
            "summary": str(r.get("summary") or "") or ("처리 불가" if not ok else "바꿀 것이 없습니다")}


def cs_apply(spec: dict, school_id: int, target: str, previous: dict, settings, progress=lambda text: None, call=cs_call) -> dict:
    digest = str(previous.get("hash") or "")
    if not re.fullmatch(r"[0-9a-f]{64}", digest):
        raise ActionError("미리 보기의 확인값이 없습니다. 미리 보기를 다시 하세요")
    args = cs_bundle_args(spec)
    data = call([str(cs_script(settings)), "apply", "--school", str(int(school_id)), "--target", target,
                 "--approve", digest, "--", *args], progress)
    code, r, label = _cs_parts(data)
    summary = str(r.get("summary") or "")
    backup = str(r.get("backup_dir") or "")
    base = {"server": label, "command": "course-setting " + " ".join(args), "backup": backup}
    if code == 0 and r.get("status") == "applied":
        return {**base, "ok": True, "changed": True, "value": ellipsis(summary, 500), "summary": summary or "학기세팅을 적용했습니다"}
    if code == 0:
        return {**base, "ok": True, "changed": False, "summary": summary or "바꿀 것이 없습니다"}
    why = " / ".join(_cs_reasons(r)) or summary
    head = "도중에 멈춰 바뀐 값이 남았습니다. 백업으로 복원해야 합니다" if code == 5 else f"학기세팅이 종료코드 {code} 로 끝났습니다(바뀐 것 없음)"
    return {**base, "ok": False, "changed": False, "summary": ellipsis(f"{head}: {why}", 1400)}


# --------------------------------------------------------------------------- 일감
def allowed(settings, step: str) -> bool:
    allow = str(getattr(settings, "action_allow", "") or "").lower()
    return allow == "apply" or (allow == "preview" and step == "preview")


def run(job_input: dict, settings, progress=lambda text: None, connector=None, cs=cs_call) -> dict:
    """조치 일감 하나. iWorks 에 올릴 결과({"action": …})를 돌려준다."""
    step = str(job_input.get("step") or "preview")
    spec = job_input.get("spec") or {}
    previous = job_input.get("previous") or {}
    school = job_input.get("school") or {}
    target = "ops" if job_input.get("target") == "ops" else "test"
    builtin = str(spec.get("builtin") or "")
    if step not in ("preview", "apply", "verify"):
        raise ActionError(f"모르는 단계입니다: {step}")
    if builtin and builtin not in ("cronfix", "coursesetting"):
        raise ActionError(f"이 워커가 모르는 내장 조치입니다: {builtin}")
    if not allowed(settings, step):
        raise ActionError(f"이 워커는 조치의 {step} 단계를 허용하지 않습니다(.env 의 SLACKAI_ACTION_ALLOW)")

    if builtin == "coursesetting":
        # 서버 접속·묶음 올리기·지우기는 cs_remote.py 가 한다(여기서 서버를 열지 않는다)
        sid = int(school.get("id") or 0)
        if step == "preview":
            progress(f"학기세팅 미리 보기 ({school.get('name') or '-'} {'운영' if target == 'ops' else '테스트'})")
            return {"action": cs_preview(spec, sid, target, settings, progress, cs)}
        if step == "apply":
            progress(f"학기세팅 적용 ({school.get('name') or '-'} {'운영' if target == 'ops' else '테스트'})")
            return {"action": cs_apply(spec, sid, target, previous, settings, progress, cs)}
        raise ActionError("학기세팅에는 확인 단계가 없습니다")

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
