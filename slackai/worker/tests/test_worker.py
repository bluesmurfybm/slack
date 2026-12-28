import io
import json
import sys
import urllib.error
from pathlib import Path
from types import SimpleNamespace

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import slackai_worker  # noqa: E402
from wk import action, config  # noqa: E402
from wk.action import ActionError, Session  # noqa: E402
from wk.api import Api, ApiError  # noqa: E402


def test_config_reads_env_file_and_keeps_only_known_allow_values(tmp_path):
    f = tmp_path / ".env"
    f.write_text('# 주석\nIWORKS_URL="http://localhost/iworks/"\nIWORKS_API_TOKEN=iwk_file\nSLACKAI_POLL_SEC=1\n'
                 "SLACKAI_ACTION_ALLOW=Apply\nCLAUDE_BIN=claude\n", encoding="utf-8")
    s = config.load(f, {"IWORKS_API_TOKEN": "iwk_env", "SLACKAI_COACH_DIR": ""})
    assert s.api_url == "http://localhost/iworks/slackai/api.php"
    assert s.iworks_token == "iwk_env" and s.poll_sec == 5 and s.action_allow == "apply" and s.coach_dir == ""
    f.write_text("IWORKS_URL=\nIWORKS_API_TOKEN=iwk_x\nSLACKAI_ACTION_ALLOW=everything\n", encoding="utf-8")
    s = config.load(f, environ={})
    assert s.api_url == config.DEFAULT_IWORKS_URL + "/slackai/api.php" and s.action_allow == ""
    assert config.DEFAULT_IWORKS_URL.startswith("https://")                     # 토큰은 https 로만 보낸다


# ── api ──────────────────────────────────────────────────────────────────────
class Resp:
    def __init__(self, body):
        self.body = body

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False

    def read(self):
        return self.body


def test_api_sends_bearer_and_route():
    seen = {}

    def opener(req, timeout):
        seen.update(url=req.full_url, auth=req.get_header("Authorization"), body=json.loads(req.data), timeout=timeout)
        return Resp(b'{"ok":true,"job":{"id":3}}')

    assert Api("http://x/api.php", "iwk_t", 9, opener).claim("pc:1", ["action"]) == {"id": 3}
    assert seen == {"url": "http://x/api.php?r=worker/claim", "auth": "Bearer iwk_t",
                    "body": {"worker": "pc:1", "kinds": ["action"]}, "timeout": 9}


def test_api_errors():
    def http_error(req, timeout):
        raise urllib.error.HTTPError(req.full_url, 409, "x", {}, io.BytesIO('{"detail":"다른 워커의 일감"}'.encode()))

    with pytest.raises(ApiError) as e:
        Api("http://x", "t", opener=http_error).poll("w")
    assert e.value.status == 409 and "다른 워커" in str(e.value)

    with pytest.raises(ApiError):
        Api("http://x", "t", opener=lambda req, timeout: Resp(b"<html>")).poll("w")

    def down(req, timeout):
        raise OSError("refused")

    with pytest.raises(ApiError):
        Api("http://x", "t", opener=down).poll("w")


    with pytest.raises(ApiError):                 # 종류를 비우면 서버가 다른 일감까지 내준다
        Api("http://x", "t", opener=down).claim("w", [])



# ── 크론 줄 되살리기 ─────────────────────────────────────────────────────────
CRON = "*/15 * * * * su - moocron -c '/usr/local/php/bin/php /home/m/moodle/admin/cli/cron.php' > /dev/null 2>&1"
HAKSA = "0,30 * * * * su - moocron -c '/usr/local/php/bin/php /home/m/moodle/local/manager/modules/haksa/alldemon.php' > /dev/null 2>&1"


def test_cronfix_restores_only_commented_moodle_lines():
    from wk import cronfix

    text = f"MAILTO=\"\"\n# 무들 크론\n#{CRON}\n{HAKSA}\n# 0 3 * * * /root/backup.sh\n#  설명만 있는 줄\n"
    p = cronfix.plan(text)
    assert [(ln.no, ln.target) for ln in p.restore] == [(3, "cron")] and p.changed
    assert (p.status("cron"), p.status("haksa")) == ("restore", "active")
    assert p.fixed == text.replace("#" + CRON, CRON)         # 다른 줄(백업 작업, 설명)은 그대로다
    assert cronfix.plan(p.fixed).changed is False

    ok = cronfix.plan(f"{CRON}\n{HAKSA}\n")
    assert not ok.changed and ok.fixed == f"{CRON}\n{HAKSA}\n" and ok.notes == []


def test_cronfix_leaves_unclear_cases_to_a_person():
    from wk import cronfix

    old = CRON.replace("*/15", "*/5")
    # 돌고 있는 줄이 있으면 주석 줄(옛 설정)은 되살리지 않는다
    p = cronfix.plan(f"#{old}\n{CRON}\n")
    assert not p.changed and p.status("cron") == "active"
    # 주석 줄이 여럿이면 고르지 않는다
    p = cronfix.plan(f"# {old}\n##{CRON}\n#{HAKSA}\r\n")
    assert [ln.target for ln in p.restore] == ["haksa"] and p.status("cron") == "ambiguous" and "2개" in p.notes[0]
    assert p.fixed.split("\n")[2] == HAKSA
    # 줄이 아예 없거나, 무들 크론이 아닌 줄, 형식이 다른 줄은 건드리지 않는다
    p = cronfix.plan("#0 3 * * * /root/backup.sh\n# cron.php 는 15분마다\n#@reboot php /m/admin/cli/cron.php\n")
    assert not p.changed and p.status("cron") == "missing" and len(p.notes) == 2


# --------------------------------------------------------------------------- 운영 조치
CRON_OFF = """MAILTO=""
#*/15 * * * * su - moocron -c '/usr/local/php/bin/php /data/WebRoot/moodle/admin/cli/cron.php' > /dev/null 2>&1
0,30 * * * * su - moocron -c '/usr/local/php/bin/php /data/WebRoot/moodle/local/manager/modules/haksa/alldemon.php' > /dev/null 2>&1
"""


class FakeServer:
    """root crontab 하나와 크론 로그 횟수를 가진 서버. 실행한 명령을 적어 둔다."""

    def __init__(self, crontab=CRON_OFF, user="root", counts=None, nopass=False, crond=True, files=()):
        self.crontab, self.user, self.label, self.host = crontab, user, "운영서버 1", "10.0.0.1"
        self.counts = {"cron": 5, "haksa": 9} if counts is None else counts
        self.nopass, self.crond, self.files = nopass, crond, set(files)
        self.commands, self.backups, self.script_out = [], [], (0, "ok\nhttps://lms/x/123\n", "")

    def run(self, command, stdin=None, timeout=60):
        self.commands.append(command)
        data = (stdin or b"").decode("utf-8")
        if command == "sudo -n true":
            return (0 if self.nopass else 1), "", ""
        if command.startswith("sudo -S -p '' "):
            assert data.startswith("pw\n"), "sudo 에는 비밀번호가 먼저 가야 한다"
            command, data = command[len("sudo -S -p '' "):], data[3:]
        elif command.startswith("sudo -n "):
            command = command[len("sudo -n "):]
        elif self.user != "root" and command.startswith(("crontab", "grep", "sh -c")):
            return 1, "", "permission denied"
        if command == "crontab -l -u root":
            return 0, self.crontab, ""
        if command == "crontab -u root -":
            self.crontab = data
            return 0, "", ""
        if command.startswith("sh -c 'crontab -l -u root > /root/crontab.slackai."):
            self.backups.append(self.crontab)
            return 0, "", ""
        if command.startswith("grep -c -- "):
            if self.counts is None:
                return 2, "", "No such file"
            name = "cron" if "admin/cli/cron.php" in command else "haksa"
            return (0 if self.counts[name] else 1), f"{self.counts[name]}\n", ""
        if command.startswith("pgrep"):
            return (0 if self.crond else 1), "", ""
        if command.startswith("test -f "):
            return (0 if command[8:].strip("'") in self.files else 1), "", ""
        if command.startswith("cd "):
            return self.script_out
        raise AssertionError(f"예상하지 못한 명령: {command}")


class FakeConnector:
    def __init__(self, server, **kw):
        self.server, self.kw, self.opened = server, kw, []

    def open(self, access_id, target):
        self.opened.append((access_id, target))
        return Session(server=self.server, password="pw", **self.kw)


ALLOW = SimpleNamespace(action_allow="apply", coach_dir="")


def act(step, server, spec=None, previous=None, settings=ALLOW, target="ops", **kw):
    job = {"step": step, "target": target, "school": {"id": 7, "name": "가나대"}, "spec": spec or {"builtin": "cronfix"},
           "previous": previous or {}}
    return action.run(job, settings, connector=FakeConnector(server, **kw))["action"]


def test_action_respects_worker_allow_setting():
    srv = FakeServer()
    with pytest.raises(ActionError):
        act("preview", srv, settings=SimpleNamespace(action_allow="", coach_dir=""))
    with pytest.raises(ActionError):
        act("apply", srv, settings=SimpleNamespace(action_allow="preview", coach_dir=""))
    assert srv.commands == []   # 허용하지 않은 단계는 접속도 하지 않는다
    assert act("preview", srv, settings=SimpleNamespace(action_allow="preview", coach_dir=""))["changed"] is True
    with pytest.raises(ActionError):
        action.CoachConnector("")


def test_cron_preview_reads_only():
    srv = FakeServer()
    out = act("preview", srv)
    assert out["changed"] is True and len(out["hash"]) == 64
    assert [(ln["target"], ln["active"], ln["restore"]) for ln in out["lines"]] == [("cron", False, True), ("haksa", True, False)]
    assert srv.crontab == CRON_OFF and not any(c.startswith("crontab -u root -") for c in srv.commands)

    out = act("preview", FakeServer(crontab=CRON_OFF.replace("#*/15", "*/15"), crond=False))
    assert out["changed"] is False and "crond" in out["notes"][0]


def test_cron_apply_backs_up_restores_line_and_verify_checks_log():
    srv = FakeServer()
    pre = act("preview", srv)
    out = act("apply", srv, previous={"hash": pre["hash"]})
    assert out["ok"] and out["changed"] and out["restored"] == ["cron"] and out["baseline"] == {"cron": 5, "haksa": 9}
    assert srv.backups == [CRON_OFF] and out["backup"].startswith("/root/crontab.slackai.")
    assert srv.crontab == CRON_OFF.replace("#*/15", "*/15")   # 그 줄의 주석만 풀리고 나머지는 그대로

    prev = {"restored": out["restored"], "baseline": out["baseline"]}
    v = act("verify", srv, previous=prev)
    assert v["ok"] is False and v["pending"] is True           # 아직 돌지 않았다
    srv.counts["cron"] = 6
    assert act("verify", srv, previous=prev)["ok"] is True
    srv.counts["cron"] = 1                                     # 로그가 돌아갔어도 새 로그에 기록이 있으면 된다
    assert act("verify", srv, previous=prev)["ok"] is True
    srv.counts = None                                          # 로그를 못 읽으면 약한 확인
    v = act("verify", srv, previous=prev)
    assert v["ok"] is True and v["weak"] is True
    srv.crond = False
    assert act("verify", srv, previous=prev)["ok"] is False
    srv.crond, srv.crontab = True, CRON_OFF
    assert act("verify", srv, previous=prev)["ok"] is False    # 다시 주석 처리됨


def test_cron_apply_refuses_when_crontab_changed_since_preview():
    srv = FakeServer()
    pre = act("preview", srv)
    srv.crontab += "# someone edited\n"
    with pytest.raises(ActionError):
        act("apply", srv, previous={"hash": pre["hash"]})
    assert srv.backups == [] and "#*/15" in srv.crontab


def test_cron_apply_rolls_back_when_written_crontab_differs():
    class Broken(FakeServer):
        def run(self, command, stdin=None, timeout=60):
            if command == "crontab -u root -" and b"#*/15" not in (stdin or b""):
                self.commands.append(command)
                self.crontab = "garbage\n"
                return 0, "", ""
            return super().run(command, stdin, timeout)

    srv = Broken()
    pre = act("preview", srv)
    with pytest.raises(ActionError) as e:
        act("apply", srv, previous={"hash": pre["hash"]})
    assert "되돌렸습니다" in str(e.value) and srv.crontab == CRON_OFF


def test_cron_uses_sudo_and_never_feeds_password_to_the_command():
    srv = FakeServer(user="moodle")
    pre = act("preview", srv)
    act("apply", srv, previous={"hash": pre["hash"]})
    assert srv.crontab == CRON_OFF.replace("#*/15", "*/15") and "pw" not in srv.crontab

    srv = FakeServer(user="moodle", nopass=True)   # 비밀번호를 묻지 않는 sudo: stdin 에 비밀번호를 넣지 않는다
    pre = act("preview", srv)
    act("apply", srv, previous={"hash": pre["hash"]})
    assert srv.crontab == CRON_OFF.replace("#*/15", "*/15")
    assert not any(c.startswith("sudo -S") for c in srv.commands)


def test_script_action_builds_quoted_command_and_runs_only_after_same_preview():
    spec = {"script": "local/tools/make_link.php",
            "args": [{"name": "course", "value": "12"}, {"name": "title", "value": "a b'; rm -rf /"}]}
    srv = FakeServer(files={"/data/moodle/local/tools/make_link.php"})
    kw = {"moodle_dir": "/data/moodle", "php": "/usr/bin/php"}
    pre = act("preview", srv, spec=spec, target="test", **kw)
    assert pre["changed"] is True
    assert pre["command"] == "cd /data/moodle && /usr/bin/php local/tools/make_link.php --course=12 --title='a b'\"'\"'; rm -rf /'"
    assert not any(c.startswith("cd ") for c in srv.commands)   # 미리 보기는 실행하지 않는다

    out = act("apply", srv, spec=spec, previous={"hash": pre["hash"]}, target="test", **kw)
    assert out["ok"] and out["value"] == "https://lms/x/123"
    with pytest.raises(ActionError):
        act("apply", srv, spec={**spec, "args": []}, previous={"hash": pre["hash"]}, target="test", **kw)

    srv.script_out = (3, "", "boom")
    assert act("apply", srv, spec=spec, previous={"hash": pre["hash"]}, target="test", **kw)["ok"] is False
    assert act("preview", FakeServer(), spec=spec, target="test", **kw)["changed"] is False   # 서버에 스크립트가 없다
    for bad in ("../x.php", "a b.php", "x.php; id", ""):
        with pytest.raises(ActionError):
            act("preview", srv, spec={"script": bad}, target="test", **kw)
    with pytest.raises(ActionError):
        act("preview", srv, spec={"builtin": "other"})


# --------------------------------------------------------------------------- 학기세팅
CS_SPEC = {"builtin": "coursesetting", "args": [{"name": "example", "value": "9453"}, {"name": "host", "value": "cyber.oo.ac.kr"},
                                                {"name": "numsections", "value": "0"}]}
CS_HASH = "ab" * 32


def cs_settings(tmp_path, allow="apply"):
    script = tmp_path / "course-setting" / "scripts" / "cs_remote.py"
    script.parent.mkdir(parents=True)
    script.write_text("", encoding="utf-8")
    return SimpleNamespace(action_allow=allow, coach_dir=str(tmp_path / "ai-coach")), str(script)


def cs_act(step, settings, reply, spec=CS_SPEC, previous=None, target="ops"):
    calls = []

    def call(argv, progress):
        calls.append(argv)
        return reply

    job = {"step": step, "target": target, "school": {"id": 7, "name": "가나대"}, "spec": spec, "previous": previous or {}}
    return action.run(job, settings, cs=call)["action"], calls


def test_coursesetting_previews_then_applies_with_the_same_hash(tmp_path):
    settings, script = cs_settings(tmp_path)
    server = {"school": "가나대", "server": "ubion@10.0.0.1:22"}
    preview = {"server": server, "exit_code": 0, "ran_as": "apache", "result": {
        "ok": True, "summary": "처리 가능 — 17개 강좌", "preview_hash": CS_HASH, "target": {"apply_count": 17},
        "checks": [{"key": "rows", "status": "warn", "label": "바뀔 수 있는 범위", "text": "…"},
                   {"key": "readiness", "status": "warn", "label": "적용 준비", "text": "실행 계정…"},
                   {"key": "site", "status": "ok", "label": "사이트", "text": "같습니다"}]}}
    pre, calls = cs_act("preview", settings, preview)
    # 주차 수 0 은 넘기지 않는다. 늘 나오는 안내(rows, readiness)는 사람 확인 사유가 아니다
    assert calls == [[script, "preview", "--school", "7", "--target", "ops", "--", "--example=9453", "--host=cyber.oo.ac.kr"]]
    assert pre["ok"] and pre["changed"] and pre["hash"] == CS_HASH and pre["notes"] == [] and "apache" in pre["server"]

    applied = {"server": server, "exit_code": 0, "result": {"ok": True, "status": "applied", "summary": "적용 완료 — 17개 강좌",
                                                               "backup_dir": "/data/moodledata/course_setting_backup/x"}}
    out, calls = cs_act("apply", settings, applied, previous={"hash": pre["hash"]})
    assert calls[0][1:8] == ["apply", "--school", "7", "--target", "ops", "--approve", CS_HASH]
    assert out["ok"] and out["changed"] and out["value"] == "적용 완료 — 17개 강좌" and out["backup"].endswith("/x")


def test_coursesetting_leaves_doubtful_cases_to_a_person(tmp_path):
    settings, _ = cs_settings(tmp_path)
    server = {"school": "가나대", "server": "s"}
    # 사용 중인 강좌 경고는 사람 확인 사유로 남는다
    warn = {"server": server, "exit_code": 0, "result": {"ok": True, "summary": "처리 가능", "preview_hash": CS_HASH, "target": {"apply_count": 2},
            "checks": [{"key": "in_use", "status": "warn", "label": "사용 중인 강좌", "text": "활동 3개"}]}}
    assert cs_act("preview", settings, warn)[0]["notes"] == ["사용 중인 강좌: 활동 3개"]
    # 처리 불가(종료코드 3)와 바뀔 것 없음은 실행으로 이어지지 않는다
    blocked = {"server": server, "exit_code": 3, "result": {"ok": False, "summary": "처리 불가 — 사이트가 다름", "reasons": ["사이트가 다름"]}}
    pre = cs_act("preview", settings, blocked)[0]
    assert pre["ok"] is False and pre["changed"] is False and pre["hash"] == "" and pre["notes"] == ["사이트가 다름"]
    same = {"server": server, "exit_code": 0, "result": {"ok": True, "summary": "이미 같음", "preview_hash": CS_HASH, "target": {"apply_count": 0}}}
    assert cs_act("preview", settings, same)[0]["changed"] is False

    # 적용: 확인값 없이는 부르지 않고, 도중에 멈춘 것(5)은 실패로 알린다
    with pytest.raises(ActionError):
        cs_act("apply", settings, {}, previous={"hash": ""})
    partial = {"server": server, "exit_code": 5, "result": {"ok": False, "status": "partial", "summary": "도중에 멈춤", "backup_dir": "/b"}}
    out = cs_act("apply", settings, partial, previous={"hash": CS_HASH})[0]
    assert out["ok"] is False and "복원" in out["summary"] and out["backup"] == "/b"
    nochange = {"server": server, "exit_code": 0, "result": {"ok": True, "status": "no_change", "summary": "바뀔 것 없음"}}
    assert cs_act("apply", settings, nochange, previous={"hash": CS_HASH})[0]["changed"] is False


def test_coursesetting_compares_the_ticket_with_the_example_course(tmp_path):
    settings, script = cs_settings(tmp_path)
    values = [{"label": "진도처리 사용여부", "value": "예"}, {"label": "온라인출석부 사용여부", "value": "예 (인정방식: 출석인정 진도)"},
              {"label": "지각기능 사용여부", "value": "아니오"}, {"label": "오프라인 출석부", "value": "아니오"}]
    reply = {"server": {"school": "가나대", "server": "s"}, "exit_code": 0, "result": {
        "ok": True, "summary": "처리 가능", "preview_hash": CS_HASH, "target": {"apply_count": 3, "year": 2026, "semester_code": "21"},
        "operations": [{"type": "completion_setting", "values": values}]}}

    def spec(**want):
        return {"builtin": "coursesetting", "args": CS_SPEC["args"] + [{"name": k, "value": v} for k, v in want.items()]}

    # 티켓과 같거나 티켓에 적혀 있지 않으면(0 · x) 그대로 진행한다. 견주는 인자는 묶음에 넘기지 않는다
    pre, calls = cs_act("preview", settings, reply, spec=spec(year="2026", term="21", progress="x", online="y", late="n", offline="x"))
    assert pre["notes"] == [] and pre["changed"] and calls[0][-2:] == ["--example=9453", "--host=cyber.oo.ac.kr"]
    assert cs_act("preview", settings, reply, spec=spec(year="0", term="0"))[0]["notes"] == []
    # 다르면 사람이 확인한다
    notes = cs_act("preview", settings, reply, spec=spec(year="2026", term="11", online="n", late="n"))[0]["notes"]
    assert len(notes) == 2 and "여름학기(11)" in notes[0] and "겨울학기(21)" in notes[0] and "온라인출석부 사용여부: 티켓 '아니오'" in notes[1]
    assert "연도: 티켓 2025, 예시 강좌 2026" in cs_act("preview", settings, reply, spec=spec(year="2025"))[0]["notes"][0]
    # 예전 묶음처럼 그 값이 미리 보기에 없으면 견주지 못했다고 알린다
    old = {**reply, "result": {**reply["result"], "operations": [{"type": "completion_setting", "values": values[1:]}]}}
    assert "견주지 못했습니다" in cs_act("preview", settings, old, spec=spec(progress="y"))[0]["notes"][0]
    with pytest.raises(ActionError):
        cs_act("preview", settings, reply, spec=spec(term="30"))


def test_coursesetting_narrows_the_target_and_asks_a_person(tmp_path):
    settings, _ = cs_settings(tmp_path)
    reply = {"server": {"school": "가나대", "server": "s"}, "exit_code": 0, "result": {
        "ok": True, "summary": "처리 가능", "preview_hash": CS_HASH,
        "target": {"apply_count": 3, "semester_total": 17, "target_count": 6, "by_type": {"R_OFF": 8, "R_ON": 9}, "course_types": ["R_OFF"]}}}

    def spec(**more):
        return {"builtin": "coursesetting", "args": CS_SPEC["args"] + [{"name": k, "value": v} for k, v in more.items()]}

    # 좁히지 않으면(0 · all) 묶음에 넘기지 않고, 확인 사유도 없다
    pre, calls = cs_act("preview", settings, reply, spec=spec(exclude="0", scope="all"))
    assert calls[0][-2:] == ["--example=9453", "--host=cyber.oo.ac.kr"] and pre["notes"] == []
    # 제외 강좌 · 같은 강좌 타입만: 묶음 인자로 넘기고, 사람이 대상을 확인하게 한다. 적용 때도 같은 인자
    pre, calls = cs_act("preview", settings, reply, spec=spec(exclude="32758,32759", scope="type"))
    assert calls[0][-2:] == ["--exclude-ids=32758,32759", "--course-types=example"]
    assert len(pre["notes"]) == 1 and "대상 6개" in pre["notes"][0] and "R_OFF" in pre["notes"][0] and "32758,32759" in pre["notes"][0]
    applied = {"server": {}, "exit_code": 0, "result": {"ok": True, "status": "applied", "summary": "적용 완료"}}
    _, calls = cs_act("apply", settings, applied, spec=spec(exclude="32758,32759", scope="type"), previous={"hash": CS_HASH})
    assert calls[0][-2:] == ["--exclude-ids=32758,32759", "--course-types=example"]
    for bad in ({"exclude": "1,a"}, {"exclude": "1;id"}, {"scope": "R_OFF"}):
        with pytest.raises(ActionError):
            cs_act("preview", settings, reply, spec=spec(**bad))


def test_coursesetting_rejects_bad_arguments_and_respects_allow(tmp_path):
    settings, _ = cs_settings(tmp_path)
    for args in ([{"name": "example", "value": "9453"}],                                                   # host 없음
                 [{"name": "example", "value": "1; id"}, {"name": "host", "value": "a.kr"}],
                 [{"name": "example", "value": "1"}, {"name": "host", "value": "a.kr"}, {"name": "run", "value": "1"}]):
        with pytest.raises(ActionError):
            cs_act("preview", settings, {}, spec={"builtin": "coursesetting", "args": args})
    with pytest.raises(ActionError):                                                                      # 묶음이 결과를 내지 않음
        cs_act("preview", settings, {"server": {}, "exit_code": 255, "output_tail": "PHP Fatal error"})
    with pytest.raises(ActionError):                                                                      # 워커가 미리 보기만 허용
        cs_act("apply", SimpleNamespace(action_allow="preview", coach_dir=settings.coach_dir), {}, previous={"hash": CS_HASH})
    with pytest.raises(ActionError):                                                                      # 스킬이 없는 PC
        cs_act("preview", SimpleNamespace(action_allow="apply", coach_dir=str(tmp_path / "none" / "ai-coach")), {})


# --------------------------------------------------------------------------- 작업기
class FakeApi:
    def __init__(self, job=None):
        self.job, self.log, self.kinds = job, [], None

    def claim(self, worker, kinds):
        self.kinds = kinds
        job, self.job = self.job, None
        return job

    def progress(self, job_id, worker, text):
        self.log.append(("progress", text))

    def done(self, job_id, worker, result):
        self.log.append(("done", result))

    def failed(self, job_id, worker, error, retryable=False):
        self.log.append(("failed", error, retryable))


def make_job(kind="action"):
    return {"id": 7, "kind": kind, "request_id": "RecNEW", "attempts": 1, "params": {}, "llm_key": "sk-x",
            "input": {"step": "preview", "target": "ops", "school": {"id": 7}, "spec": {"builtin": "cronfix"}}}


def test_step_claims_only_action_jobs_and_reports_result(monkeypatch):
    monkeypatch.setattr(action, "CoachConnector", lambda coach_dir: FakeConnector(FakeServer()))
    api = FakeApi(make_job())
    assert slackai_worker.step(api, SimpleNamespace(action_allow="preview", coach_dir="x"), "pc:1") is True
    assert api.kinds == ["action", "docrun"]                             # 지침 문서대로 실행은 조치와 같은 허용 값을 따른다
    assert api.log[-1][0] == "done" and api.log[-1][1]["action"]["changed"] is True
    assert slackai_worker.step(api, ALLOW, "pc:1") is False            # 일감이 없으면 아무것도 하지 않는다

    api = FakeApi(make_job())                                           # 허용하지 않은 단계는 다시 시도하지 않는 실패
    slackai_worker.step(api, SimpleNamespace(action_allow="", coach_dir="x"), "pc:1")
    assert api.log[-1][0] == "failed" and "SLACKAI_ACTION_ALLOW" in api.log[-1][1] and api.log[-1][2] is False

    for other in ("triage", "commit", "deploy", "reply"):               # 다른 종류가 와도 실행하지 않는다
        api = FakeApi(make_job(other))
        slackai_worker.step(api, ALLOW, "pc:1")
        assert api.log == [("failed", f"이 작업기가 모르는 일감입니다: {other}", False)]

    def boom(coach_dir):
        raise RuntimeError("버그")

    monkeypatch.setattr(action, "CoachConnector", boom)
    api = FakeApi(make_job())
    slackai_worker.step(api, ALLOW, "pc:1")
    assert api.log[-1][0] == "failed" and "RuntimeError" in api.log[-1][1]


def test_worker_starts_only_when_env_allows_it(tmp_path, monkeypatch):
    said = []
    started = []
    monkeypatch.setattr(slackai_worker, "serve", lambda settings: started.append(settings.action_allow))
    coach = tmp_path / "ai-coach"
    (coach / "coach").mkdir(parents=True)
    (coach / "coach" / "remote.py").write_text("", encoding="utf-8")
    env = tmp_path / ".env"
    monkeypatch.setattr(config, "ENV_PATH", env)
    for key in ("IWORKS_URL", "IWORKS_API_TOKEN", "SLACKAI_ACTION_ALLOW", "SLACKAI_COACH_DIR"):
        monkeypatch.delenv(key, raising=False)

    assert slackai_worker.start_in_thread(said.append) is None and said == []      # .env 가 없으면 조용히 넘어간다

    env.write_text(f"IWORKS_API_TOKEN=iwk_x\nSLACKAI_COACH_DIR={coach}\n", encoding="utf-8")
    assert slackai_worker.start_in_thread(said.append) is None                    # 허용 단계를 적지 않았다
    assert "SLACKAI_ACTION_ALLOW" in said[-1] and started == []

    env.write_text("IWORKS_API_TOKEN=iwk_x\nSLACKAI_ACTION_ALLOW=preview\n", encoding="utf-8")
    assert slackai_worker.start_in_thread(said.append) is None                    # 접속 코드 폴더가 없다
    assert "SLACKAI_COACH_DIR" in said[-1] and started == []

    env.write_text(f"IWORKS_API_TOKEN=iwk_x\nSLACKAI_ACTION_ALLOW=preview\nSLACKAI_COACH_DIR={coach}\n", encoding="utf-8")
    t = slackai_worker.start_in_thread(said.append)
    t.join(5)
    assert started == ["preview"] and "같이 돌립니다" in said[-1]


# ── 패치 옮기기(port) ─────────────────────────────────────────────────────────
from wk import port  # noqa: E402
from wk.port import PortError  # noqa: E402

OLD_VIEW = "<?php\n$a = 1;\necho start_url();\n$b = 2;\n"
BASE_DIFF = ("diff --git a/mod/quiz/view.php b/mod/quiz/view.php\n--- a/mod/quiz/view.php\n+++ b/mod/quiz/view.php\n"
             "@@ -1,4 +1,4 @@\n <?php\n $a = 1;\n-echo start_url();\n+echo checked_url();\n $b = 2;\n")


class FakeSource:
    prefix = ""

    def __init__(self, files, revision="r77"):
        self.files, self.revision = files, revision

    def open(self):
        return self.revision

    def read(self, file):
        v = self.files.get(file)
        return v.encode("utf-8") if isinstance(v, str) else v


class PortApi:
    """모델의 답을 한 번 기다리게 한 뒤 돌려준다."""

    def __init__(self, answer=None, error=None):
        self.answer, self.error, self.calls = answer, error, []

    def post(self, route, body):
        self.calls.append((route, body))
        if route == "worker/port_llm":
            return {"ok": True, "state": "wait"}
        if sum(1 for r, _ in self.calls if r == "worker/port_llm_poll") < 2:
            return {"state": "wait"}
        return {"state": "error", "error": self.error} if self.error else {"state": "ready", "data": self.answer}


def port_settings(tmp_path, **over):
    base = dict(port_allow=True, git_bin="git", svn_bin="svn", php_bin="", repo_timeout_sec=30, repo_keep_days=30,
                repos_path=tmp_path / "repos")
    return SimpleNamespace(**{**base, **over})


def port_job(diff=BASE_DIFF, vcs="svn", repo="svn://10.0.0.1/gana"):
    return {"id": 9, "kind": "port", "input": {
        "school": {"id": 1, "name": "가나대", "ver": "3.5", "repo": repo, "vcs": vcs, "vpn": ""},
        "baseline": {"run_id": 2, "school": "다라대", "ver": "3.2", "diff": diff}}}


def port_run(tmp_path, files, api=None, job=None, lint=lambda tools, changed: [], **settings):
    orig = port.lint_php
    port.lint_php = lint
    try:
        return port.run(job or port_job(), port_settings(tmp_path, **settings), api or PortApi(), "pc:1",
                        source=FakeSource(files), sleep=lambda sec: None)["port"]
    finally:
        port.lint_php = orig


def test_port_diff_helpers():
    svn = ("Index: mod/quiz/view.php\n===\n--- mod/quiz/view.php\t(revision 10)\n+++ mod/quiz/view.php\t(working copy)\n"
           "@@ -1 +1 @@\n-a\n+b\n")
    assert port.diff_files(BASE_DIFF) == ["mod/quiz/view.php"] and port.strip_level(BASE_DIFF) == 1
    assert port.diff_files(svn) == ["mod/quiz/view.php"] and port.strip_level(svn) == 0
    assert port.diff_files("--- /dev/null\n+++ b/lib/new.php\n@@ -0,0 +1 @@\n+x\n") == ["lib/new.php"]
    assert port.ok_path("mod/quiz/view.php") and not port.ok_path("../etc/passwd")
    assert not port.ok_path("-rf") and not port.ok_path("a b.php")
    assert port.third_party("local/csmsibt/classes/Ibt.php", ("csmsibt",)) and not port.third_party("mod/quiz/view.php", ("csmsibt",))
    d = port.unified("a.php", "x\ny", "x\nz")
    assert d.startswith("diff --git a/a.php b/a.php\n--- a/a.php\n+++ b/a.php\n") and d.count("\\ No newline at end of file") == 2
    assert port.unified("a.php", "x\n", "x\n") == ""


def test_port_edits_must_match_exactly_once():
    assert port.apply_edits({"a.php": "one\ntwo\n"}, [{"file": "a.php", "old_text": "two", "new_text": "2"}]) == {"a.php": "one\n2\n"}
    for edit in ({"file": "a.php", "old_text": "zzz", "new_text": "x"},      # 없는 글
                 {"file": "a.php", "old_text": "o", "new_text": "x"},        # 여러 번 나오는 글
                 {"file": "a.php", "old_text": "", "new_text": "x"},
                 {"file": "b.php", "old_text": "one", "new_text": "x"}):     # 받지 않은 파일
        with pytest.raises(PortError):
            port.apply_edits({"a.php": "one\ntwo\n"}, [edit])


def test_port_uses_baseline_patch_as_is_when_it_applies(tmp_path):
    api = PortApi()
    out = port_run(tmp_path, {"mod/quiz/view.php": OLD_VIEW.replace("\n", "\r\n")}, api)      # 줄 끝이 달라도 넣어 본다
    assert out["state"] == "same" and out["revision"] == "r77" and out["files"] == [{"file": "mod/quiz/view.php"}]
    assert "-echo start_url();\n+echo checked_url();\n" in out["diff"] and out["lint"] == [] and out["blocked"] == []
    assert api.calls == []                                                                   # 그대로 들어가면 모델에게 묻지 않는다


def test_port_skips_source_that_is_already_fixed_or_has_no_target_file(tmp_path):
    api = PortApi()
    out = port_run(tmp_path, {"mod/quiz/view.php": OLD_VIEW.replace("start_url", "checked_url")}, api)
    assert out["state"] == "applied_already" and "diff" not in out and api.calls == []
    out = port_run(tmp_path, {}, api)
    assert out["state"] == "not_applicable" and "mod/quiz/view.php" in out["reason"] and api.calls == []


def test_port_asks_server_when_patch_does_not_apply_and_uses_exact_edits(tmp_path):
    other = "<?php\n$a = 1;\n\n// 다른 대학\necho \\ibt\\url();\n$b = 2;\n"
    api = PortApi({"applicable": True, "reason": "B형", "form": "B형", "summary_md": "- 옮김", "title": "검증 추가",
                   "edits": [{"file": "mod/quiz/view.php", "old_text": "echo \\ibt\\url();", "new_text": "echo \\ibt\\checked();"}]})
    out = port_run(tmp_path, {"mod/quiz/view.php": other}, api, lint=lambda tools, changed: ["mod/quiz/view.php: Parse error"])
    assert out["state"] == "ported" and out["form"] == "B형" and out["title"] == "검증 추가"
    assert "-echo \\ibt\\url();\n+echo \\ibt\\checked();\n" in out["diff"]
    assert out["lint"] == ["mod/quiz/view.php: Parse error"]
    sent = api.calls[0]
    assert sent[0] == "worker/port_llm" and sent[1]["job_id"] == 9
    assert sent[1]["files"] == [{"file": "mod/quiz/view.php", "content": other}]
    assert sent[1]["apply_error"] != "" and [r for r, _ in api.calls[1:]] == ["worker/port_llm_poll", "worker/port_llm_poll"]

    api = PortApi({"applicable": False, "reason": "대상 코드가 없음", "edits": []})
    out = port_run(tmp_path, {"mod/quiz/view.php": other}, api)
    assert out["state"] == "not_applicable" and out["reason"] == "대상 코드가 없음"

    with pytest.raises(PortError, match="소스와 맞지 않습니다"):                                # 모델이 준 글이 소스에 없으면 넣지 않는다
        port_run(tmp_path, {"mod/quiz/view.php": other},
                 PortApi({"applicable": True, "edits": [{"file": "mod/quiz/view.php", "old_text": "없는 줄", "new_text": "x"}]}))
    with pytest.raises(PortError, match="혼잡"):
        port_run(tmp_path, {"mod/quiz/view.php": other}, PortApi(error="Claude API 가 혼잡합니다"))


def test_port_sends_reference_files_from_the_playbook_for_reading_only(tmp_path):
    other = "<?php\n$other = 1;\n"
    job = port_job()
    job["input"]["extra_files"] = ["local/csmsibt/classes/Ibt.php", "../etc/passwd", "local/none.php", "mod/quiz/view.php"]
    api = PortApi({"applicable": False, "reason": "조건 불일치", "edits": []})
    out = port_run(tmp_path, {"mod/quiz/view.php": other, "local/csmsibt/classes/Ibt.php": "<?php class Ibt {}\n"}, api, job=job)
    assert [f["file"] for f in api.calls[0][1]["files"]] == ["mod/quiz/view.php", "local/csmsibt/classes/Ibt.php"]
    assert out["state"] == "not_applicable"


def test_port_refuses_bad_input_and_disabled_worker(tmp_path):
    files = {"mod/quiz/view.php": OLD_VIEW}
    with pytest.raises(PortError, match="SLACKAI_PORT_ALLOW"):
        port_run(tmp_path, files, port_allow=False)
    with pytest.raises(PortError, match="타 업체"):
        port_run(tmp_path, files, job=port_job(BASE_DIFF.replace("mod/quiz/view.php", "local/csmsibt/x.php")))
    with pytest.raises(PortError, match="파일 목록"):
        port_run(tmp_path, files, job=port_job(BASE_DIFF.replace("mod/quiz/view.php", "../../etc/x.php")))
    with pytest.raises(PortError, match="저장소 주소"):
        port_run(tmp_path, files, job=port_job(repo="svn://x/y; rm -rf /"))
    with pytest.raises(PortError, match="UTF-8"):
        port_run(tmp_path, {"mod/quiz/view.php": "한글".encode("cp949")})


def test_port_lint_reports_php_errors(tmp_path):
    php = shutil_which_php()
    if not php:
        pytest.skip("php 가 없다")
    tools = port.Tools(port_settings(tmp_path, php_bin=php))
    assert port.lint_php(tools, {"a.php": "<?php echo 1;\n", "b.txt": "<?php ("}) == []
    out = port.lint_php(tools, {"mod/x.php": "<?php echo (;\n"})
    assert len(out) == 1 and out[0].startswith("mod/x.php: ")
    with pytest.raises(PortError, match="php"):
        port.lint_php(port.Tools(port_settings(tmp_path, php_bin=str(tmp_path / "nope.exe"))), {"a.php": "<?php\n"})


def shutil_which_php():
    import shutil
    for cand in (shutil.which("php"), r"D:\wamp64\bin\php\php8.3.28\php.exe"):
        if cand and Path(cand).is_file():
            return cand
    return ""


def test_worker_takes_port_jobs_only_when_allowed():
    on = SimpleNamespace(action_allow="", coach_dir="", port_allow=True, iworks_token="iwk_x")
    assert slackai_worker.kinds(on) == ["port"] and slackai_worker.check_settings(on) == []
    both = SimpleNamespace(action_allow="apply", coach_dir="", port_allow=True, iworks_token="iwk_x")
    assert slackai_worker.kinds(both) == ["action", "docrun", "port"] and "SLACKAI_COACH_DIR" in slackai_worker.check_settings(both)[0]
    api = FakeApi(make_job("port"))
    slackai_worker.step(api, SimpleNamespace(action_allow="apply", coach_dir="x", port_allow=False), "pc:1")
    assert api.kinds == ["action", "docrun"] and api.log[-1][0] == "failed" and "SLACKAI_PORT_ALLOW" in api.log[-1][1]


# ---------------------------------------------------------------- 커밋 → 운영 배포(ship)

import shutil  # noqa: E402
import subprocess  # noqa: E402

from wk import ship  # noqa: E402
from wk.ship import ShipError  # noqa: E402

SHIP_DIFF = ("diff --git a/moodle/mod/quiz/view.php b/moodle/mod/quiz/view.php\n"
             "--- a/moodle/mod/quiz/view.php\n+++ b/moodle/mod/quiz/view.php\n"
             "@@ -1,4 +1,4 @@\n <?php\n $a = 1;\n-echo start_url();\n+echo checked_url();\n $b = 2;\n")
SHIP_FILE = "moodle/mod/quiz/view.php"


def ship_settings(tmp_path, **over):
    base = dict(ship_allow="deploy", git_bin="git", svn_bin=shutil.which("svn") or "svn", php_bin="", repo_timeout_sec=60,
                repo_keep_days=30, work_dir=tmp_path / "var", repos_path=tmp_path / "var" / "repos", coach_dir="",
                safepush_py="")
    return SimpleNamespace(**{**base, **over})


def ship_job(step="all", deploy=True, vcs="svn", diff=SHIP_DIFF, files=(SHIP_FILE,), message="시험 비밀번호 검증 RecX #bugfix", dry=False):
    return {"id": 11, "kind": "ship", "input": {
        "school": {"id": 1, "name": "가나대", "ver": "3.5", "repo": "svn://10.0.0.1/gana", "vcs": vcs, "vpn": "사무실"},
        "step": step, "deploy": deploy, "dry": dry, "commit_id": "",
        "proposal": {"diff": diff, "files": list(files), "revision": "r1", "message": message}}}


class FakeCopy:
    def __init__(self, commit="r78", fail_open=None, fail_commit=None):
        self.root, self.commit_id, self.fail_open, self.fail_commit, self.log = Path("."), commit, fail_open, fail_commit, []

    def open(self):
        self.log.append("open")
        if self.fail_open:
            raise ShipError(self.fail_open)

    def commit(self, message):
        self.log.append("commit:" + message)
        if self.fail_commit:
            raise ShipError(self.fail_commit)
        return self.commit_id

    def check(self):
        self.log.append("check")
        if self.fail_commit:
            raise ShipError(self.fail_commit)

    def close(self):
        self.log.append("close")


def test_ship_helpers():
    assert ship.code_prefix(["moodle/a.php", "moodle/b/c.php"]) == "moodle/"
    assert ship.code_prefix(["trunk/moodle/a.php"]) == "trunk/moodle/"
    assert ship.code_prefix(["mod/a.php", "moodle/b.php"]) == ""
    new = "diff --git a/x/n.php b/x/n.php\nnew file mode 100644\n--- /dev/null\n+++ b/x/n.php\n@@ -0,0 +1 @@\n+<?php\n"
    assert ship.new_files(new + SHIP_DIFF) == {"x/n.php"}
    assert ship.clean("▶ 가나대 — u@h:22\n계획\nsvn://u:pw@h/x") == "계획\nsvn://h/x"


def test_ship_commits_then_deploys_and_reports_both(tmp_path):
    copy, seen = FakeCopy(), []

    def deployer(settings, root, school, files, progress):
        seen.append(files)
        return {"state": "deployed", "files": files, "missing": [], "summary": "올림", "output": "ok"}

    out = ship.run(ship_job(), ship_settings(tmp_path), copy=copy, deployer=deployer)["ship"]
    assert out["commit"]["ok"] and out["commit"]["id"] == "r78" and out["deploy"]["state"] == "deployed"
    assert seen == [[SHIP_FILE]] and copy.log == ["open", "commit:시험 비밀번호 검증 RecX #bugfix", "close"]


def test_ship_commit_failure_is_reported_and_nothing_is_deployed(tmp_path):
    called = []
    for copy in (FakeCopy(fail_commit="패치가 지금 소스에 들어가지 않습니다"), FakeCopy(fail_open="svn 작업 사본을 받지 못했습니다")):
        out = ship.run(ship_job(), ship_settings(tmp_path), copy=copy, deployer=lambda *a: called.append(1))["ship"]
        assert out["commit"]["ok"] is False and "deploy" not in out and copy.log[-1] == "close"
    assert called == [] and "VPN: 사무실" in out["commit"]["summary"]


def test_ship_keeps_the_commit_when_deploy_breaks_or_is_not_allowed(tmp_path):
    def boom(*a):
        raise RuntimeError("끊김")

    out = ship.run(ship_job(), ship_settings(tmp_path), copy=FakeCopy(), deployer=boom)["ship"]
    assert out["commit"]["id"] == "r78" and out["deploy"]["state"] == "failed" and "끊김" in out["deploy"]["summary"]
    out = ship.run(ship_job(), ship_settings(tmp_path, ship_allow="commit"), copy=FakeCopy(), deployer=boom)["ship"]
    assert out["commit"]["ok"] and out["deploy"]["state"] == "skipped"
    out = ship.run(ship_job(deploy=False), ship_settings(tmp_path), copy=FakeCopy(), deployer=boom)["ship"]
    assert out["commit"]["ok"] and "deploy" not in out


def test_ship_redeploy_does_not_commit_again(tmp_path):
    copy = FakeCopy()
    out = ship.run(ship_job(step="deploy"), ship_settings(tmp_path), copy=copy,
                   deployer=lambda *a: {"state": "deployed", "files": [], "missing": [], "summary": "", "output": ""})["ship"]
    assert "commit" not in out and out["deploy"]["state"] == "deployed" and copy.log == ["open", "close"]
    with pytest.raises(ShipError, match="SLACKAI_SHIP_ALLOW=deploy"):
        ship.run(ship_job(step="deploy"), ship_settings(tmp_path, ship_allow="commit"), copy=FakeCopy())


def test_ship_refuses_bad_input_and_disabled_worker(tmp_path):
    with pytest.raises(ShipError, match="SLACKAI_SHIP_ALLOW"):
        ship.run(ship_job(), ship_settings(tmp_path, ship_allow=""), copy=FakeCopy())
    for job in (ship_job(files=("moodle/other.php",)), ship_job(files=("../x.php",)), ship_job(diff="")):
        with pytest.raises(ShipError, match="파일 목록"):
            ship.run(job, ship_settings(tmp_path), copy=FakeCopy())
    with pytest.raises(ShipError, match="커밋 메시지"):
        ship.run(ship_job(message=""), ship_settings(tmp_path), copy=FakeCopy())
    bad = ship_job()
    bad["input"]["school"]["repo"] = "--upload-pack=x"
    with pytest.raises(ShipError, match="저장소 주소"):
        ship.run(bad, ship_settings(tmp_path), copy=FakeCopy())


class FakeSafepush:
    """safepush 실행을 흉내 낸다: 계획(표준 입력 없음 → 취소) 한 번, --yes 한 번."""

    def __init__(self, plan, rc=0, done="✅ 완료"):
        self.plan, self.rc, self.done, self.calls = plan, rc, done, []

    def __call__(self, cmd, **kw):
        self.calls.append(cmd)
        yes = "--yes" in cmd
        return SimpleNamespace(returncode=self.rc if yes else 1, stdout=(self.done if yes else self.plan).encode("utf-8"))


def safepush_settings(tmp_path):
    script = tmp_path / "safepush.py"
    script.write_text("", encoding="utf-8")
    return ship_settings(tmp_path, safepush_py=str(script))


def test_deploy_runs_only_when_the_plan_lists_every_committed_file(tmp_path):
    s, school = safepush_settings(tmp_path), {"name": "가나대"}
    ok = FakeSafepush("▶ 가나대 — u@h:22\n🎯 배포 범위: mod/quiz/view.php\n✅ 본인작업 1개\n  mod/quiz/view.php\n"
                      "✋ 취소했습니다. 아무것도 반영되지 않았습니다.")
    out = ship.deploy(s, tmp_path, school, [SHIP_FILE], run=ok)
    assert out["state"] == "deployed" and out["files"] == ["mod/quiz/view.php"] and len(ok.calls) == 2
    assert ok.calls[0][2:] == ["가나대", "--subdir", "moodle", "--only", "mod/quiz/view.php"] and ok.calls[1][-1] == "--yes"
    assert "u@h" not in out["output"]

    none = FakeSafepush("✅ 본인작업 0개\n✋ 취소했습니다. 아무것도 반영되지 않았습니다.")
    out = ship.deploy(s, tmp_path, school, [SHIP_FILE], run=none)
    assert out["state"] == "mismatch" and out["missing"] == ["mod/quiz/view.php"] and len(none.calls) == 1
    assert "본인작업 0개" in out["output"]

    conflict = FakeSafepush("mod/quiz/view.php\n🛑 [충돌/확인불가]가 있어 배포를 전체 중단\n")
    out = ship.deploy(s, tmp_path, school, [SHIP_FILE], run=conflict)
    assert out["state"] == "mismatch" and "충돌" in out["summary"] and len(conflict.calls) == 1

    noplan = FakeSafepush("ssh connect failed")
    out = ship.deploy(s, tmp_path, school, [SHIP_FILE], run=noplan)
    assert out["state"] == "failed" and len(noplan.calls) == 1 and "ssh connect failed" in out["output"]

    broke = FakeSafepush("mod/quiz/view.php\n✋ 취소했습니다.", rc=1, done="1개 서버 배포 실패")
    out = ship.deploy(s, tmp_path, school, [SHIP_FILE], run=broke)
    assert out["state"] == "failed" and "배포 실패" in out["output"]

    out = ship.deploy(ship_settings(tmp_path), tmp_path, school, [SHIP_FILE], run=ok)
    assert out["state"] == "failed" and "safepush" in out["summary"]


def sh(args, cwd=None):
    c = subprocess.run(args, cwd=cwd, capture_output=True)
    assert c.returncode == 0, (args, c.stderr.decode("utf-8", "replace"))
    return c.stdout.decode("utf-8", "replace")


def test_svn_copy_commits_only_the_approved_file_to_a_real_repository(tmp_path):
    svn, admin = shutil.which("svn"), shutil.which("svnadmin")
    if not svn or not admin:
        pytest.skip("svn · svnadmin 이 없다")
    sh([admin, "create", str(tmp_path / "repo")])
    url = (tmp_path / "repo").as_uri()
    seed = tmp_path / "seed"
    sh([svn, "checkout", "-q", url, str(seed)])
    (seed / "moodle" / "mod" / "quiz").mkdir(parents=True)
    (seed / "moodle" / "mod" / "quiz" / "view.php").write_bytes(OLD_VIEW.replace("\n", "\r\n").encode())   # 줄 끝이 CRLF 인 파일
    (seed / "moodle" / "other.php").write_bytes(b"<?php\n")
    sh([svn, "add", "-q", str(seed / "moodle")])
    sh([svn, "commit", "-q", "-m", "seed", str(seed)])

    tools = port.Tools(ship_settings(tmp_path))
    wc = ship.SvnCopy(tools, url, [SHIP_FILE], SHIP_DIFF)
    wc.open()
    try:
        assert not (wc.root / "moodle" / "other.php").exists()   # 고칠 파일만 받는다
        assert wc.commit("시험 비밀번호 검증 RecX #bugfix") == "r2"
    finally:
        wc.close()
    assert not wc.root.exists()
    assert sh([svn, "cat", url + "/" + SHIP_FILE]).replace("\r\n", "\n") == OLD_VIEW.replace("start_url", "checked_url")
    assert b"checked_url();\r\n" in subprocess.run([svn, "cat", url + "/" + SHIP_FILE], capture_output=True).stdout
    assert "시험 비밀번호 검증 RecX #bugfix" in sh([svn, "log", "-r", "2", "--xml", url])

    again = ship.SvnCopy(tools, url, [SHIP_FILE], SHIP_DIFF)   # 이미 들어간 패치는 다시 커밋되지 않는다
    again.open()
    try:
        with pytest.raises(ShipError, match="들어가지 않습니다"):
            again.commit("다시 #bugfix")
    finally:
        again.close()
    assert sh([svn, "info", "--show-item", "revision", url]).strip() == "2"


def test_git_copy_commits_and_pushes_to_a_real_repository(tmp_path):
    git = shutil.which("git")
    if not git:
        pytest.skip("git 이 없다")
    bare, seed = tmp_path / "gana.git", tmp_path / "seed"
    sh([git, "init", "-q", "--bare", "-b", "main", str(bare)])
    sh([git, "clone", "-q", str(bare), str(seed)])
    (seed / "moodle" / "mod" / "quiz").mkdir(parents=True)
    (seed / "moodle" / "mod" / "quiz" / "view.php").write_bytes(OLD_VIEW.encode())
    (seed / "moodle" / "version.php").write_bytes(b"<?php\n")
    ident = ["-c", "user.name=t", "-c", "user.email=t@example.com"]
    sh([git, "-C", str(seed), "add", "-A"])
    sh([git, "-C", str(seed), *ident, "commit", "-q", "-m", "seed"])
    sh([git, "-C", str(seed), "push", "-q", "origin", "HEAD:main"])

    tools = port.Tools(ship_settings(tmp_path))
    wc = ship.GitCopy(tools, bare.as_uri(), [SHIP_FILE], SHIP_DIFF)
    wc.open()
    sh([git, "-C", str(wc.root), "config", "user.name", "t"])
    sh([git, "-C", str(wc.root), "config", "user.email", "t@example.com"])
    commit = wc.commit("시험 비밀번호 검증 RecX #bugfix")
    assert len(commit) == 40 and sh([git, "-C", str(bare), "rev-parse", "main"]).strip() == commit
    assert "checked_url" in sh([git, "-C", str(bare), "show", "main:" + SHIP_FILE])
    assert "RecX #bugfix" in sh([git, "-C", str(bare), "log", "-1", "--format=%s", "main"])

    with pytest.raises(ShipError, match="들어가지 않습니다"):   # 실패하면 사본에 아무것도 남기지 않는다
        wc.commit("다시 #bugfix")
    assert sh([git, "-C", str(wc.root), "status", "--porcelain"]) == ""
    assert sh([git, "-C", str(wc.root), "rev-parse", "HEAD"]).strip() == commit


def test_worker_takes_ship_jobs_only_when_allowed():
    on = SimpleNamespace(action_allow="", coach_dir="", port_allow=False, ship_allow="commit", iworks_token="iwk_x")
    assert slackai_worker.kinds(on) == ["ship"] and slackai_worker.check_settings(on) == []
    api = FakeApi(make_job("ship"))
    slackai_worker.step(api, SimpleNamespace(action_allow="apply", coach_dir="x", port_allow=False, ship_allow=""), "pc:1")
    assert api.log[-1][0] == "failed" and "SLACKAI_SHIP_ALLOW" in api.log[-1][1]
    s = config.load(Path("nope.env"), {"SLACKAI_SHIP_ALLOW": "DEPLOY", "SLACKAI_SAFEPUSH": "x/safepush.py"})
    assert s.ship_allow == "deploy" and s.safepush_py == "x/safepush.py"
    assert config.load(Path("nope.env"), {"SLACKAI_SHIP_ALLOW": "yes"}).ship_allow == ""


def test_ship_dry_run_checks_the_patch_and_never_commits_or_deploys(tmp_path):
    called = []
    for allow in ("dry", "commit", "deploy"):
        copy = FakeCopy()
        out = ship.run(ship_job(dry=True), ship_settings(tmp_path, ship_allow=allow), copy=copy,
                       deployer=lambda *a: called.append(1))["ship"]
        assert out["dry"]["ok"] and out["dry"]["files"] == [SHIP_FILE] and "commit" not in out and "deploy" not in out
        assert copy.log == ["open", "check", "close"]
    bad = FakeCopy(fail_commit="패치가 지금 소스에 들어가지 않습니다")
    out = ship.run(ship_job(dry=True), ship_settings(tmp_path), copy=bad, deployer=lambda *a: called.append(1))["ship"]
    assert out["dry"]["ok"] is False and "들어가지 않습니다" in out["dry"]["summary"] and called == []
    out = ship.run(ship_job(dry=True), ship_settings(tmp_path), copy=FakeCopy(fail_open="받지 못했습니다"))["ship"]
    assert out["dry"]["ok"] is False and "VPN: 사무실" in out["dry"]["summary"]
    # 시험 실행만 허용한 작업기는 실제 커밋·배포 일감을 받지 않는다
    for job in (ship_job(), ship_job(step="deploy")):
        copy = FakeCopy()
        with pytest.raises(ShipError, match="시험 실행만"):
            ship.run(job, ship_settings(tmp_path, ship_allow="dry"), copy=copy)
        assert copy.log == []
    assert config.load(Path("nope.env"), {"SLACKAI_SHIP_ALLOW": "dry"}).ship_allow == "dry"


def test_dry_check_leaves_real_repositories_untouched(tmp_path):
    svn, admin, git = shutil.which("svn"), shutil.which("svnadmin"), shutil.which("git")
    if not svn or not admin or not git:
        pytest.skip("svn · svnadmin · git 이 없다")
    tools = port.Tools(ship_settings(tmp_path))
    sh([admin, "create", str(tmp_path / "repo")])
    url = (tmp_path / "repo").as_uri()
    seed = tmp_path / "seed"
    sh([svn, "checkout", "-q", url, str(seed)])
    (seed / "moodle" / "mod" / "quiz").mkdir(parents=True)
    (seed / "moodle" / "mod" / "quiz" / "view.php").write_bytes(OLD_VIEW.encode())
    sh([svn, "add", "-q", str(seed / "moodle")])
    sh([svn, "commit", "-q", "-m", "seed", str(seed)])
    wc = ship.SvnCopy(tools, url, [SHIP_FILE], SHIP_DIFF)
    wc.open()
    try:
        wc.check()
    finally:
        wc.close()
    assert sh([svn, "info", "--show-item", "revision", url]).strip() == "1" and "start_url" in sh([svn, "cat", url + "/" + SHIP_FILE])

    bare, gseed = tmp_path / "gana.git", tmp_path / "gseed"
    sh([git, "init", "-q", "--bare", "-b", "main", str(bare)])
    sh([git, "clone", "-q", str(bare), str(gseed)])
    (gseed / "moodle" / "mod" / "quiz").mkdir(parents=True)
    (gseed / "moodle" / "mod" / "quiz" / "view.php").write_bytes(OLD_VIEW.encode())
    (gseed / "moodle" / "version.php").write_bytes(b"<?php\n")
    sh([git, "-C", str(gseed), "add", "-A"])
    sh([git, "-C", str(gseed), "-c", "user.name=t", "-c", "user.email=t@example.com", "commit", "-q", "-m", "seed"])
    sh([git, "-C", str(gseed), "push", "-q", "origin", "HEAD:main"])
    head = sh([git, "-C", str(bare), "rev-parse", "main"]).strip()
    gc = ship.GitCopy(tools, bare.as_uri(), [SHIP_FILE], SHIP_DIFF)
    gc.open()
    gc.check()
    assert sh([git, "-C", str(bare), "rev-parse", "main"]).strip() == head
    assert sh([git, "-C", str(gc.root), "status", "--porcelain"]) == ""
    assert sh([git, "-C", str(gc.root), "rev-parse", "HEAD"]).strip() == head


def test_start_log_tells_what_the_worker_is_allowed_to_do():
    on = SimpleNamespace(action_allow="preview", port_allow=True, ship_allow="dry")
    assert slackai_worker.allow_text(on) == "조치: preview, 패치 옮기기: 켜짐, 커밋·배포: dry(시험 실행만)"
    assert slackai_worker.allow_text(SimpleNamespace(action_allow="", port_allow=False)).endswith("커밋·배포: 꺼짐")


# ── 지침 문서대로 실행 ───────────────────────────────────────────────────────
from wk import docrun  # noqa: E402
from wk.docrun import DocRunError  # noqa: E402


def test_docrun_test_mode_lets_only_read_commands_through():
    ok = [
        'for b in /data/WebRoot /home/WebRoot; do\n  for d in "$b"/*/moodle "$b"/moodle; do\n'
        '    [ -f "$d/config.php" ] && [ -f "$d/version.php" ] && echo "$d"\n  done\ndone',
        r'grep -E "^\s*\\\$CFG->(wwwroot|dataroot)\s*=" /data/WebRoot/a/moodle/config.php',    # 따옴표 안의 | 와 > 는 기호가 아니다
        'grep -rhsE "_assigndownload" /etc/httpd /etc/nginx 2>/dev/null',
        "find /d/dl -maxdepth 1 -type f -regextype posix-extended -regex '.*/[0-9]+\\.zip' -mtime +7 -ls",
        "df -h /data/moodledata /data/dl", "curl -sI https://lms.x.ac.kr/_assigndownload/12.zip | head -5", "sleep 30; ls -lh /data/dl",
    ]
    for c in ok:
        assert docrun.read_only_problem(c) == "" and docrun.never_problem(c) == "", c
    bad = ["touch /tmp/a", "find /d -mtime +7 -delete", "echo x > /tmp/a", "nohup php a.php cmid=1 > /tmp/l 2>&1 &",
           "ls $(cat /etc/passwd)",
           "ls `id`", "curl -o /tmp/x http://a", "ls; rm -f /tmp/x", "$X /tmp", "php -r 'unlink(1);'", 'echo "a']
    for c in bad:
        assert docrun.read_only_problem(c), c


def test_docrun_blocks_server_level_commands_even_when_applying():
    ok = ['MARK=/tmp/assigndown_12.mark; touch "$MARK"',
          "nohup php /a/moodle/local/ubion/mod/assign/assigndown.php cmid=12 > /tmp/assigndown_12.log 2>&1 &",
          "find /data/moodledata/assigndownload -mindepth 1 -maxdepth 1 -type d -regex '.*/[0-9]+' -mtime +7 -exec rm -rf {} +",
          "mv /data/moodledata/assigndownload/12/*.zip /data/dl/12.zip", "rm -rf /data/moodledata/assigndownload/12",
          "chmod 644 /data/dl/12.zip",
          "cd /data/moodledata/assigndownload && zip -r -0 -q /data/dl/12.zip 12", "sudo -n -u apache php /a/assigndown.php cmid=12"]
    for c in ok:
        assert docrun.never_problem(c) == "", c
    bad = ["rm -rf /", 'rm -rf "$D"/x', "rm -rf /data/*", "rm -r /data/dl", "sudo systemctl restart httpd",
           'mysql -uroot -e "drop database x"',
           'bash -c "rm -rf /"', "crontab -e", "find / -exec rm -rf / \\;", "echo a | xargs -n1 rm -rf", "cat /a/moodle/config.php",
           "git reset --hard", "ls && reboot"]
    for c in bad:
        assert docrun.never_problem(c), c


def test_docrun_root_runs_only_reads_and_link_making():
    ok = ["ls -ld /data/Contents/a/assigndownload", "stat -c '%U:%G' /data/Contents/a",
          "ln -s /data/Contents/a/assigndownload /data/WebRoot/a/moodle/_assigndownload",
          "chown -h daemon:daemon /data/WebRoot/a/moodle/_assigndownload", "mkdir /data/Contents/a/assigndownload"]
    for c in ok:
        assert docrun.root_problem(c) == "", c
    bad = ["chmod 777 /data/Contents/a/assigndownload", "rm -f /tmp/x", "php /a/assigndown.php cmid=12", "mv /a/b /c/d",
           "chown -R daemon /data/Contents/a", "chown daemon /data/WebRoot/a/moodle/config.php", "ln /a/b /c/d",
           "ln -s /a/b /c/d; chmod 777 /c/d", 'ln -s "$T" /c/d', "ln -s /a/* /c/d", "mkdir -p -m 777 /a/b",
           "sudo -u daemon ls /a", "echo x > /etc/cron.d/x", "find /a -delete"]
    for c in bad:
        assert docrun.root_problem(c), c


def test_docrun_runs_as_another_account_with_the_password_kept_on_the_worker():
    class SudoServer:                                    # 비밀번호를 묻는 sudo 를 가진 서버
        label, host, user = "운영서버 1", "10.0.0.1", "ubion"

        def __init__(self):
            self.commands = []

        def run(self, command, stdin=None, timeout=90):
            self.commands.append(command)
            if command == "sudo -n true":
                return 1, "", "a password is required"
            if command.startswith("sudo -S -p '' "):
                assert stdin == b"pw\n", "sudo 에는 비밀번호만 간다"
            return 0, "", ""

    srv = SudoServer()
    conn = FakeConnector(srv, moodle_dir="/data/WebRoot/a/moodle", php="/usr/bin/php")
    calls = [call(1, "mkdir -m 777 /data/Contents/a/assigndownload/12", run_as="daemon"),
             call(2, "chown -h daemon:daemon /data/WebRoot/a/moodle/_assigndownload", run_as="root"),
             call(3, "chmod 777 /data/Contents/a", run_as="root"), call(4, "ls /a", run_as="a b"), call(5, "id", run_as="ubion")]
    api = DocApi([{"state": "calls", "calls": calls}, FINAL])
    out = docrun.run(doc_job("apply"), SimpleNamespace(action_allow="apply", coach_dir=""), api, "pc:1", connector=conn, sleep=lambda s: None)

    assert srv.commands == ["sudo -n true",
                            "sudo -S -p '' sudo -u daemon sh -c 'mkdir -m 777 /data/Contents/a/assigndownload/12'",
                            "sudo -S -p '' sh -c 'chown -h daemon:daemon /data/WebRoot/a/moodle/_assigndownload'",
                            "id"]                         # 막힌 명령은 서버에 가지 않고, 접속 계정과 같으면 그대로 실행한다
    sent = api.sent[1]
    assert [r["is_error"] for r in sent] == [False, False, True, True, False]
    assert "pw" not in json.dumps(out) and "pw" not in json.dumps(sent)
    assert [e["command"] for e in out["docrun"]["log"]][:2] == [
        "(daemon) mkdir -m 777 /data/Contents/a/assigndownload/12", "(root) chown -h daemon:daemon /data/WebRoot/a/moodle/_assigndownload"]


def test_sudo_that_needs_a_terminal_runs_with_one_and_hides_the_password():
    class Chan:
        def __init__(self, rc):
            self.channel = SimpleNamespace(recv_exit_status=lambda: rc)

    class Out(Chan):
        def __init__(self, rc, text):
            super().__init__(rc)
            self.text = text

        def read(self):
            return self.text.encode("utf-8")

    class In:
        def __init__(self):
            self.wrote = b""

        def write(self, data):
            self.wrote += data

    class Client:                                         # paramiko 접속 대신
        def __init__(self):
            self.calls = []

        def exec_command(self, command, timeout=None, get_pty=False):
            assert get_pty, "터미널을 붙여야 한다"
            stdin = In()
            self.calls.append((command, stdin))
            if command.endswith("sudo -n true"):
                return stdin, Out(1, "sudo: a password is required\r\n"), None
            return stdin, Out(0, "s3cret\r\nstarted\r\ndaemon\r\n"), None     # 되비친 비밀번호가 섞여 나온 경우

    class TtyServer:                                      # sudoers 에 requiretty 가 있는 서버
        label, host, user = "운영서버 1", "10.0.0.1", "ubion"

        def __init__(self):
            self._client = Client()
            self.commands = []

        def run(self, command, stdin=None, timeout=90):
            self.commands.append(command)
            return 1, "", "sudo: sorry, you must have a tty to run sudo"

    srv = TtyServer()
    s = action.Session(server=srv, password="s3cret")
    rc, out, err = s.root("sudo -u daemon sh -c 'whoami'")
    assert (rc, out, err) == (0, "\nstarted\ndaemon\n", "")          # 비밀번호는 지워지고 줄바꿈은 맞춘다
    assert srv.commands == ["sudo -n true"]                             # 터미널 없는 길로는 알아보기만 한다
    cmds = [c for c, _ in srv._client.calls]
    assert cmds == ["stty -echo 2>/dev/null; sudo -n true", "stty -echo 2>/dev/null; sudo -S -p '' sudo -u daemon sh -c 'whoami'"]
    assert srv._client.calls[1][1].wrote == b"s3cret\n"
    # 명령에 줄 입력이 있으면(crontab - 등) 터미널로 보내지 않는다
    s.root("crontab -u root -", data="x\n")
    assert srv.commands[-1] == "sudo -S -p '' crontab -u root -" and len(srv._client.calls) == 2


class DocServer:
    label, host, user = "운영서버 1", "10.0.0.1", "moodle"

    def __init__(self):
        self.commands = []

    def run(self, command, stdin=None, timeout=90):
        self.commands.append((command, timeout))
        return 0, "x" * 20000 if command == "ls /big" else "/data/WebRoot/a/moodle\n", "warn" if command == "ls /warn" else ""


class DocApi:
    """모델의 차례를 정해 둔 대로 돌려준다. 작업기가 보낸 도구 결과를 적어 둔다."""

    def __init__(self, turns):
        self.turns, self.sent = list(turns), []

    def post(self, route, body):
        if route == "worker/docrun_step":
            self.sent.append(body["results"])
            return {"ok": True, "state": "wait"}
        assert route == "worker/docrun_poll"
        return {"ok": True, **self.turns.pop(0)}


def doc_job(mode="test", vpn=""):
    return {"id": 9, "kind": "docrun", "input": {"mode": mode, "school": {"id": 7, "name": "가나대", "vpn": vpn}}}


def call(i, command, **more):
    return {"id": f"t{i}", "name": "server_command", "input": {"command": command, **more}}


FINAL = {"state": "final", "final": {"status": "done", "summary": "끝"}}


def test_docrun_runs_the_tools_the_model_calls_and_returns_only_the_command_log():
    srv = DocServer()
    conn = FakeConnector(srv, moodle_dir="/data/WebRoot/a/moodle", php="/usr/bin/php")
    calls = [call(1, "ls /data/WebRoot"), call(2, "touch /tmp/x"), call(3, "ls /big", timeout_sec=9999)]
    api = DocApi([{"state": "wait"}, {"state": "calls", "calls": calls},
                  {"state": "calls", "calls": [{"id": "t4", "name": "nope", "input": {}}]}, FINAL])
    out = docrun.run(doc_job(), SimpleNamespace(action_allow="preview", coach_dir=""), api, "pc:1", connector=conn, sleep=lambda s: None)

    assert api.sent[0] == [] and conn.opened == [(7, "ops")]                     # 처음에는 결과 없이 묻고, 접속은 운영 서버 한 번
    first, refused, big = api.sent[1]
    assert first["content"].startswith("[접속: 운영서버 1 10.0.0.1 · 계정 moodle · 접속 코드가 찾은 무들 폴더 /data/WebRoot/a/moodle")
    assert "exit=0" in first["content"] and first["is_error"] is False
    assert refused["is_error"] is True and "실행하지 않았습니다" in refused["content"]   # 테스트에서 바꾸는 명령은 서버에 가지 않는다
    assert [c for c, _ in srv.commands] == ["ls /data/WebRoot", "ls /big"] and srv.commands[1][1] == 600
    assert len(big["content"]) < 9000 and "가운데 잘림" in big["content"] and "[접속" not in big["content"]
    assert api.sent[2][0]["is_error"] is True and "없는 도구" in api.sent[2][0]["content"]
    assert out["docrun"]["server"] == "운영서버 1 10.0.0.1" and out["docrun"]["status"] == "done"
    assert [(e["command"], e["rc"]) for e in out["docrun"]["log"]] == [
        ("ls /data/WebRoot", "exit 0"), ("touch /tmp/x", "거절"), ("ls /big", "exit 0")]
    assert "content" not in json.dumps(out) and "xxxx" not in json.dumps(out)     # 출력은 올리지 않는다(개인정보가 섞일 수 있다)


def test_docrun_applies_only_when_this_worker_allows_it_and_never_connects_to_vpn_schools():
    srv = DocServer()
    conn = FakeConnector(srv)
    with pytest.raises(DocRunError, match="SLACKAI_ACTION_ALLOW"):
        docrun.run(doc_job("apply"), SimpleNamespace(action_allow="preview"), DocApi([]), "pc:1", connector=conn)
    with pytest.raises(DocRunError, match="SLACKAI_ACTION_ALLOW"):
        docrun.run(doc_job("test"), SimpleNamespace(action_allow=""), DocApi([]), "pc:1", connector=conn)

    api = DocApi([{"state": "calls", "calls": [call(1, "touch /tmp/x"), call(2, "reboot")]}, FINAL])
    docrun.run(doc_job("apply"), SimpleNamespace(action_allow="apply"), api, "pc:1", connector=conn, sleep=lambda s: None)
    assert [c for c, _ in srv.commands] == ["touch /tmp/x"] and api.sent[1][1]["is_error"] is True

    api = DocApi([{"state": "calls", "calls": [call(1, "ls /")]}, FINAL])          # VPN 대학: 접속하지 않고 이유를 모델에게 돌려준다
    conn = FakeConnector(DocServer())
    out = docrun.run(doc_job("test", vpn="FortiClient"), SimpleNamespace(action_allow="preview"), api, "pc:1", connector=conn,
                     sleep=lambda s: None)
    assert conn.opened == [] and "VPN" in api.sent[1][0]["content"] and out["docrun"]["server"] == ""

    with pytest.raises(DocRunError, match="한도"):                                  # 서버가 모델에게 묻지 못했으면 다시 시도하지 않는 실패
        docrun.run(doc_job(), SimpleNamespace(action_allow="preview"), DocApi([{"state": "error", "error": "차례 한도"}]), "pc:1",
                   sleep=lambda s: None)


def test_worker_takes_docrun_jobs_only_when_allowed():
    assert slackai_worker.kinds(SimpleNamespace(action_allow="preview")) == ["action", "docrun"]   # 조치와 같은 허용 값을 따른다
    assert slackai_worker.kinds(SimpleNamespace(action_allow="", port_allow=True)) == ["port"]


def test_old_server_host_key_is_accepted_and_new_ones_stay_first(monkeypatch):
    import paramiko
    from cryptography.hazmat.primitives import hashes
    from cryptography.hazmat.primitives.asymmetric import padding
    from paramiko.message import Message

    monkeypatch.setattr(paramiko.Transport, "_key_info", dict(paramiko.Transport._key_info))
    monkeypatch.setattr(paramiko.Transport, "_preferred_keys", tuple(paramiko.Transport._preferred_keys))
    before = tuple(k for k in paramiko.Transport._preferred_keys if k != "ssh-rsa")
    action.allow_old_host_keys()
    action.allow_old_host_keys()   # 두 번 불러도 한 번만 들어간다
    keys = paramiko.Transport._preferred_keys
    assert keys.count("ssh-rsa") == 1 and tuple(k for k in keys if k != "ssh-rsa") == before

    private = paramiko.RSAKey.generate(2048)
    host_key = paramiko.Transport._key_info["ssh-rsa"](Message(private.asbytes()))
    sig = Message()
    sig.add_string("ssh-rsa")
    sig.add_string(private.key.sign(b"data", padding.PKCS1v15(), hashes.SHA1()))
    assert host_key.verify_ssh_sig(b"data", Message(sig.asbytes()))
    assert not host_key.verify_ssh_sig(b"other", Message(sig.asbytes()))
