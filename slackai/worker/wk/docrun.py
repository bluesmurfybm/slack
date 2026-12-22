"""지침 문서대로 실행: 처리 지침의 자동화 문서를 Claude 가 읽고 부르는 도구를 이 PC 가 대학 서버에서 대신 실행한다.

모델은 여기서 부르지 않는다. 차례마다 iWorks 에 묻고(worker/docrun_step → worker/docrun_poll), 모델이 부른 도구만 실행해 결과를 돌려준다.
문서·티켓·대화·마지막 답은 iWorks 서버에 있다. 이 PC 가 올리는 것은 도구 결과와 실행한 명령의 목록뿐이다.

도구
  server_command  그 대학 운영 1번 서버에서 셸 명령 하나. 접속 계정 그대로 실행한다.
                  run_as 를 주면 그 계정(root 또는 웹서버 계정)으로 실행한다. 비밀번호는 작업기가 넣고 모델에게는 가지 않는다
  db_query        그 서버의 무들 DB 조회. ai-coach 의 조회 전용 검사와 실행기를 그대로 쓴다

지키는 것
  - 테스트(mode=test)에서는 읽기 명령만 통과시킨다(허용 목록). 통과하지 못한 명령은 실행하지 않고 모델에게 이유를 돌려준다.
  - 자동화(mode=apply)에서도 서버 자체를 건드리는 명령(재시작·계정·크론·패키지·DB 직접 접속 등)과 범위가 불분명한 rm -r 은 막는다.
  - root 로는 조회 명령과 링크 만들기(ln -s)·링크 소유자 바꾸기(chown -h)·폴더 만들기(mkdir)만 한다. 그 밖의 일은 웹서버 계정으로 한다.
  - VPN 이 필요한 대학으로 등록돼 있으면 접속하지 않는다.
  - SLACKAI_ACTION_ALLOW(조치 지침과 같은 설정)가 그 방식을 허용하지 않으면 시작하지 않는다(preview: 조회만, apply: 실제 실행까지).
서버 접속은 조치 지침과 같은 접속 코드(wk/action.py 의 CoachConnector)를 쓴다. 접속은 모델이 처음 도구를 부를 때 한다.
"""

from __future__ import annotations

import json
import re
import shlex
import time

from wk.action import CoachConnector

POLL_SEC = 3
TURN_WAIT_SEC = 600          # 모델의 한 차례를 기다리는 시간
TIMEOUT_DEFAULT, TIMEOUT_MAX = 90, 600
OUT_MAX, ERR_MAX = 8000, 2000

# 테스트에서 실행해도 되는 명령(읽기만 한다)
READ_ONLY = frozenset("""ls cat head tail grep egrep fgrep zgrep df du stat test [ [[ find wc echo printf date hostname whoami id pwd cd
sort uniq cut tr file readlink basename dirname ps pgrep free uptime uname which type true false sleep curl""".split())
SHELL_WORDS = frozenset("do then else elif if while until ! { ( time".split())
SHELL_ENDS = frozenset("done fi } ) esac".split())
FIND_WRITES = frozenset("-delete -exec -execdir -ok -okdir -fprint -fprint0 -fprintf -fls".split())
CURL_READS = re.compile(r"^(-[sSIkLfv]+|--head|--silent|--insecure|--location|-m|--max-time|\d+)$")
# 자동화에서도 문서대로 실행이 건드리지 않는 것
NEVER = frozenset("""shutdown reboot halt poweroff init telinit mkfs fdisk parted dd mount umount iptables firewall-cmd setenforce
passwd useradd userdel usermod groupadd visudo su crontab systemctl service chkconfig yum dnf apt apt-get rpm pip
mysql mysqldump mariadb psql sqlplus git svn scp sftp rsync ssh nc ncat telnet eval source .""".split())
WHOLE_FILE = frozenset("cat head tail less more strings nl tac od xxd base64 cp".split())
SECRET_FILES = re.compile(r"config\.php|checkWeb\w*\.sh")       # 비밀번호가 들어 있는 파일
PREFIXES = frozenset("nohup exec time env command nice ionice".split())
# root 로 실행해도 되는 것: 조회 명령과 아래 셋뿐이다(권한을 넓히는 chmod, 지우는 rm 은 없다)
ROOT_WRITES = frozenset("ln chown mkdir".split())
ACCOUNT = re.compile(r"^[a-z_][a-z0-9_-]{0,31}$")
PLAIN_PATH = re.compile(r"^/[\w.-]+(/[\w.-]+)+/?$")


class DocRunError(Exception):
    """실행을 이어 갈 수 없다. 다시 해도 같은 결과이므로 재시도하지 않는다."""


def skeleton(command: str) -> str:
    """따옴표 안의 글자를 가린 명령. 구분 기호(| ; & > 등)를 따옴표 밖의 것만 보게 한다. 명령 치환이 있으면 ValueError."""
    out, quote, i = [], "", 0
    while i < len(command):
        c = command[i]
        if quote == "'":
            quote = "" if c == "'" else quote
            out.append("'" if c == "'" else "_")
        elif c == "\\" and i + 1 < len(command):
            out.append("__")
            i += 1
        elif c == "`" or command.startswith("$(", i) or (not quote and command[i:i + 2] in ("<(", ">(")):
            raise ValueError("명령 치환($( ), ` `)은 쓰지 않습니다. 앞 명령의 결과를 보고 값을 직접 적으세요")
        elif quote == '"':
            quote = "" if c == '"' else quote
            out.append('"' if c == '"' else "_")
        elif c in "'\"":
            quote = c
            out.append(c)
        else:
            out.append(c)
        i += 1
    if quote:
        raise ValueError("따옴표가 닫히지 않았습니다")
    return "".join(out)


def segments(skel: str) -> list[list[str]]:
    """파이프·연결 기호로 나눈 명령들. 각 명령은 낱말 목록이고, 앞의 셸 낱말(do · then · VAR=값 등)은 뗀다."""
    out = []
    for part in re.split(r"\|\||&&|[|;&\n]", skel):
        words = part.split()
        while words and (words[0] in SHELL_WORDS or re.match(r"^[A-Za-z_][A-Za-z0-9_]*=", words[0])):
            words = words[1:]
        if words and words[0] == "for":           # for 이름 in 값 … : 실행하는 것이 없다
            continue
        if words and words[0] not in SHELL_ENDS:
            out.append(words)
    return out


def _name(word: str) -> str:
    return word.rsplit("/", 1)[-1]


def read_only_problem(command: str) -> str:
    """테스트에서 실행하면 안 되는 명령이면 그 이유, 괜찮으면 ''."""
    try:
        skel = skeleton(command)
    except ValueError as e:
        return str(e)
    if re.search(r">(?!\s*&\d|\s*/dev/null(?![\w/.-]))", re.sub(r"\d?>&\d", "", skel)):
        return "파일로 내보내는 것(>)은 테스트에서 하지 않습니다"
    for words in segments(skel):
        name = _name(words[0])
        if name not in READ_ONLY:
            return f"테스트에서는 조회 명령만 실행합니다({words[0]} 는 허용 목록에 없습니다)"
        if name == "find" and FIND_WRITES.intersection(words):
            return "find 의 -delete · -exec 는 테스트에서 실행하지 않습니다"
        if name == "curl" and any(w.startswith("-") and not CURL_READS.match(w) for w in words[1:]):
            return "curl 은 테스트에서 머리글 확인(-sI)만 합니다"
    return ""


def _commands(words: list[str]) -> list[list[str]]:
    """명령 하나에서 실제로 실행되는 명령들: 앞에 붙는 것(sudo -u 계정 · nohup · env)을 떼고, find -exec 와 xargs 뒤의 명령도 꺼낸다."""
    while words:
        name = _name(words[0])
        if name == "sudo":
            words = words[1:]
            while words and words[0].startswith("-"):
                words = words[2:] if words[0] in ("-u", "-g") else words[1:]
        elif name in PREFIXES:
            words = words[1:]
            while words and (words[0].startswith("-") or "=" in words[0]):
                words = words[1:]
        else:
            break
    if not words:
        return []
    out = [words]
    name = _name(words[0])
    if name == "xargs":
        rest = words[1:]
        while rest and rest[0].startswith("-"):
            rest = rest[1:]
        out += _commands(rest)
    if name == "find":
        for flag in ("-exec", "-execdir", "-ok", "-okdir"):
            for i, w in enumerate(words):
                if w == flag:
                    out += _commands(words[i + 1:])
    return out


def never_problem(command: str) -> str:
    """어느 방식에서도 실행하지 않는 명령이면 그 이유, 괜찮으면 ''."""
    try:
        skel = skeleton(command)
    except ValueError as e:
        return str(e)
    for seg in segments(skel):
        for words in _commands(seg):
            name = _name(words[0])
            if name in NEVER or name in ("sh", "bash", "zsh", "ksh", "python", "python3", "perl"):
                return f"{name} 은(는) 지침 문서대로 실행에서 쓰지 않습니다"
            if name in WHOLE_FILE and SECRET_FILES.search(command):
                return "config.php · checkWeb*.sh 는 통째로 읽지 않습니다. 필요한 줄만 grep 으로 읽으세요"
            if name == "rm" and any(re.match(r"^-[A-Za-z]*[rR]|^--recursive$", w) for w in words[1:]):
                targets = [w for w in words[1:] if not w.startswith("-") and w not in ("+", "__")]
                bad = [t for t in targets if t != "{}" and not re.match(r"^/[\w.-]+(/[\w.-]+){2,}/?$", t)]
                if bad or not targets:
                    return "rm -r 의 대상은 변수·별표 없이 끝까지 적은 절대 경로(세 단계 이상)여야 합니다"
    return ""


def root_problem(command: str) -> str:
    """root 로 실행하면 안 되는 명령이면 그 이유, 괜찮으면 ''. 조회 명령과 ln -s · chown -h · mkdir 만 된다."""
    try:
        skel = skeleton(command)
    except ValueError as e:
        return str(e)
    if re.search(r">(?!\s*&\d|\s*/dev/null(?![\w/.-]))", re.sub(r"\d?>&\d", "", skel)):
        return "root 로는 파일로 내보내지(>) 않습니다"
    for words in segments(skel):
        name = _name(words[0])
        if name in ("sudo", *PREFIXES):
            return f"root 로 실행할 때는 {name} 을(를) 붙이지 않습니다"
        if name not in READ_ONLY and name not in ROOT_WRITES:
            return f"root 로는 조회 명령과 ln -s · chown -h · mkdir 만 실행합니다({words[0]} 는 웹서버 계정으로 실행하세요)"
        if name == "find" and FIND_WRITES.intersection(words):
            return "root 로는 find 의 -delete · -exec 를 실행하지 않습니다"
        if name == "curl" and any(w.startswith("-") and not CURL_READS.match(w) for w in words[1:]):
            return "root 로는 curl 을 머리글 확인(-sI)에만 씁니다"
        if name in ROOT_WRITES:
            flags = [w for w in words[1:] if w.startswith("-")]
            real = shlex.split(command) if len(segments(skel)) == 1 else []
            paths = [w for w in real[1:] if not w.startswith("-")]
            if not real or _name(real[0]) != name:
                return f"root 로 실행하는 {name} 은(는) 다른 명령과 잇지 않고 한 줄에 하나만 적습니다"
            if name == "ln" and (flags != ["-s"] or len(paths) != 2):
                return "root 로는 ln -s <대상> <링크> 형태만 실행합니다"
            if name == "chown" and (flags != ["-h"] or len(paths) != 2 or not re.match(r"^[a-z_][a-z0-9_-]*(:[a-z_][a-z0-9_-]*)?$", paths[0])):
                return "root 로는 chown -h <계정>[:<그룹>] <링크> 형태만 실행합니다(링크 자신의 소유자만 바꾼다)"
            if name == "mkdir" and (flags or len(paths) != 1):
                return "root 로는 mkdir <폴더> 형태만 실행합니다"
            targets = paths[1:] if name == "chown" else paths
            if any(not PLAIN_PATH.match(t) for t in targets):
                return f"root 로 실행하는 {name} 의 경로는 변수·별표 없이 끝까지 적은 절대 경로여야 합니다"
    return ""


def clip(text: str, n: int) -> str:
    text = (text or "").replace("\r\n", "\n")
    if len(text) <= n:
        return text
    return text[: n // 3] + "\n…(가운데 잘림)…\n" + text[-(n - n // 3):]


class Tools:
    """모델이 부르는 도구. 접속은 처음 부를 때 한다."""

    def __init__(self, job_input: dict, settings, connector=None, clock=time.time):
        self.mode = "apply" if job_input.get("mode") == "apply" else "test"
        self.school = job_input.get("school") or {}
        self.settings = settings
        self.connector = connector
        self.clock = clock
        self.session = None
        self.log: list[dict] = []
        self._greeted = False

    def close(self) -> None:
        if self.session:
            self.session.close()

    @property
    def server(self) -> str:
        return self.session.label if self.session else ""

    def _open(self):
        if self.session is None:
            if str(self.school.get("vpn") or "").strip():
                raise DocRunError(f"VPN 이 필요한 대학으로 등록돼 있어 접속하지 않습니다({self.school.get('vpn')})")
            connector = self.connector or CoachConnector(getattr(self.settings, "coach_dir", ""))
            self.session = connector.open(int(self.school.get("id") or 0), "ops")
        return self.session

    def _greeting(self) -> str:
        if self._greeted:
            return ""
        self._greeted = True
        s = self.session
        return (f"[접속: {s.label} · 계정 {getattr(s.server, 'user', '')} · "
                f"접속 코드가 찾은 무들 폴더 {s.moodle_dir or '-'} · php {s.php or '-'}]\n")

    def call(self, name: str, args: dict) -> tuple[str, bool]:
        """(모델에게 돌려줄 글, 오류인가)"""
        started = self.clock()
        entry = {"tool": name, "command": "", "rc": ""}
        try:
            if name == "server_command":
                entry["command"] = str(args.get("command") or "").strip()
                run_as = str(args.get("run_as") or "").strip()
                if run_as:
                    entry["command"] = f"({run_as}) {entry['command']}"   # 기록에 어느 계정으로 했는지 남긴다
                text, rc = self._command(str(args.get("command") or "").strip(), args.get("timeout_sec"), run_as)
            elif name == "db_query":
                entry["command"] = str(args.get("sql") or "").strip()
                text, rc = self._query(entry["command"])
            else:
                return f"없는 도구입니다: {name}", True
        except DocRunError as e:
            text, rc = str(e), "거절"
        except Exception as e:                      # 접속 실패·시간 초과 등: 모델이 문서의 중단 조건으로 판단하게 돌려준다
            text, rc = f"{type(e).__name__}: {e}", "오류"
        entry["rc"] = str(rc)
        entry["sec"] = int(self.clock() - started)
        self.log.append(entry)
        return text, rc in ("거절", "오류")

    def _command(self, command: str, timeout, run_as: str = "") -> tuple[str, str]:
        if not command or len(command) > 4000 or "\x00" in command:
            raise DocRunError("명령이 비었거나 너무 깁니다")
        if run_as and not ACCOUNT.match(run_as):
            raise DocRunError("run_as 는 계정 이름 하나입니다(root 또는 웹서버 계정)")
        problem = never_problem(command) or (read_only_problem(command) if self.mode == "test" else "")
        if not problem and run_as == "root":
            problem = root_problem(command)
        if problem:
            raise DocRunError("실행하지 않았습니다: " + problem)
        try:
            seconds = min(TIMEOUT_MAX, max(5, int(timeout or TIMEOUT_DEFAULT)))
        except (TypeError, ValueError):
            seconds = TIMEOUT_DEFAULT
        s = self._open()
        if not run_as or run_as == getattr(s.server, "user", ""):
            rc, out, err = s.server.run(command, timeout=seconds)
        else:
            # 다른 계정으로: root 권한을 얻은 뒤(비밀번호는 접속 코드가 넣는다) 그 계정의 셸에서 실행한다
            inner = "sh -c " + shlex.quote(command)
            rc, out, err = s.root(inner if run_as == "root" else f"sudo -u {run_as} {inner}", timeout=seconds)
        text = self._greeting() + f"exit={rc}\n" + clip(out, OUT_MAX)
        if err.strip():
            text += "\n[stderr]\n" + clip(err, ERR_MAX)
        return text, f"exit {rc}"

    def _query(self, sql: str) -> tuple[str, str]:
        s = self._open()                            # 접속 코드를 불러온 뒤에야 coach 모듈을 쓸 수 있다
        from coach import paths, remote, sqlguard  # noqa: PLC0415

        try:
            checked = sqlguard.check(sql, paths.DEFAULT_MAX_ROWS, paths.HARD_MAX_ROWS)
        except sqlguard.Rejected as e:
            raise DocRunError(f"조회 전용 규칙에 걸려 실행하지 않았습니다: {e}") from e
        r = remote.run_runner(s.server, {"mode": "query", "dir": s.moodle_dir, "sqls": [checked], "max_rows": paths.DEFAULT_MAX_ROWS,
                                         "hard_max": paths.HARD_MAX_ROWS + 1, "timeout": paths.QUERY_TIMEOUT_SECONDS},
                              timeout=paths.QUERY_TIMEOUT_SECONDS + 60, php=s.php)
        res = (r.get("results") or [{}])[0]
        if not r.get("ok") or not res.get("ok"):
            return self._greeting() + "조회 실패: " + str(res.get("error") or r.get("error") or r.get("code") or "알 수 없는 오류"), "실패"
        keep = {k: res.get(k) for k in ("columns", "rows", "row_count", "truncated") if k in res}
        return self._greeting() + clip(json.dumps(keep, ensure_ascii=False, default=str), OUT_MAX), f"{res.get('row_count', '?')}행"


def ask(api, job_id: int, worker: str, results: list[dict], sleep=time.sleep, wait_sec: int = TURN_WAIT_SEC) -> dict:
    """iWorks 에 한 차례를 묻고 답을 기다린다: {"state": "calls", "calls": […]} 또는 {"state": "final", "final": {…}}."""
    api.post("worker/docrun_step", {"job_id": job_id, "worker": worker, "results": results})
    waited = 0
    while waited < wait_sec:
        sleep(POLL_SEC)
        waited += POLL_SEC
        r = api.post("worker/docrun_poll", {"job_id": job_id, "worker": worker})
        state = r.get("state")
        if state in ("calls", "final"):
            return r
        if state == "error":
            raise DocRunError(str(r.get("error") or "모델에게 묻지 못했습니다"))
        if state != "wait":
            raise DocRunError("모델의 답이 사라졌습니다(일감이 다시 시작됐을 수 있습니다)")
    raise DocRunError(f"모델의 답을 {wait_sec}초 동안 받지 못했습니다")


def allowed(settings, mode: str) -> bool:
    allow = str(getattr(settings, "action_allow", "") or "").lower()
    return allow == "apply" or (allow == "preview" and mode == "test")


def run(job: dict, settings, api, worker: str, progress=lambda text: None, connector=None, sleep=time.sleep) -> dict:
    """지침 문서대로 실행 일감 하나. iWorks 에 올릴 결과({"docrun": …})를 돌려준다."""
    inp = job.get("input") or {}
    mode = "apply" if inp.get("mode") == "apply" else "test"
    if not allowed(settings, mode):
        raise DocRunError(f"이 작업기는 지침 문서대로 실행의 {mode} 방식을 허용하지 않습니다(.env 의 SLACKAI_ACTION_ALLOW)")
    job_id = int(job["id"])
    name = (inp.get("school") or {}).get("name") or "-"
    tools = Tools(inp, settings, connector)
    results: list[dict] = []
    try:
        while True:
            progress(f"{name}: 지침 문서대로 진행 중({'실제 실행' if mode == 'apply' else '조회만'}, 명령 {len(tools.log)}개)")
            r = ask(api, job_id, worker, results, sleep)
            if r["state"] == "final":
                final = r.get("final") or {}
                return {"docrun": {"status": final.get("status"), "summary": final.get("summary"),
                                   "server": tools.server, "log": tools.log}}
            results = []
            for c in r.get("calls") or []:
                text, is_error = tools.call(str(c.get("name") or ""), c.get("input") or {})
                results.append({"id": c.get("id"), "content": text, "is_error": is_error})
    finally:
        tools.close()
