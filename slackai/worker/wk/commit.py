"""코드 반영(2차): 개발자가 승인한 수정안의 패치를 **워커 전용 사본**에 적용해 커밋하고 origin 에 push 한다. 모델을 쓰지 않는다.

- 커밋하는 곳: 수정안이 csms45 기준(base=csms45)이면 SLACKAI_CSMS45_REPO, 아니면 그 대학 저장소. git 만 한다.
- 이 PC 의 개발자 작업 사본은 쓰지 않는다. 사본을 최신으로 맞추지 못하면 커밋하지 않는다.
- 패치가 그대로 들어가지 않거나(그 사이 소스가 바뀜) 바뀐 파일이 승인한 목록과 다르면 아무것도 남기지 않고 끝낸다.
- 커밋 메시지는 개발자가 승인할 때 확정한 그대로다(끝에 #bugfix 등, 공동 작성자 줄 없음).
- 지식방(blue-knowledge) 기록: push 가 된 뒤, 대학 저장소의 post-commit hook 이 하는 것과 같은 명령
  (`claude -p "/blue-app:know-record <해시> --auto"`)을 그 사본에서 실행한다(SLACKAI_KNOW_RECORD, 기본 켬).
  커밋할 때는 hook 을 끄고(BLUE_APP_NO_RECORD=1) 여기서 한 번만 기록한다. push 전에 기록되는 일이 없게 하려는 것이다.
  기록이 실패해도 커밋은 그대로이고, 실패했다는 것과 직접 기록하는 명령을 화면에 알린다.
- push 가 실패하면 만든 커밋을 지우고 실패로 보고한다.
- SLACKAI_COMMIT_ALLOW 가 켜져 있어야 한다.
"""

from __future__ import annotations

import json
import os
import re
import secrets
import shutil
import subprocess
import time
from pathlib import Path

from wk.claude_cli import LlmResult, claude_env
from wk.repos import RepoError, Repos
from wk.text import decode_best
from wk.triage import Outcome, Usage
from wk.workcopy import THIRD_PARTY, Workcopy, third_party

TAG_RE = re.compile(r"#(improve|bugfix|security)$")
FILE_RE = re.compile(r"^[^\x00-\x1f\\:*?\"<>|]{1,300}$")


def knowledge_dir(settings, home: Path | None = None) -> str:
    """지식 저장소 경로: SLACKAI_KNOW_DIR, 없으면 개인 설정(~/.claude/blue-app.conf)의 dir. hook 과 같은 곳을 본다."""
    if getattr(settings, "know_dir", ""):
        return str(settings.know_dir)
    try:
        text = ((home or Path.home()) / ".claude" / "blue-app.conf").read_text(encoding="utf-8", errors="replace")
    except OSError:
        return ""
    m = re.search(r"^[ \t]*dir[ \t]*=[ \t]*(.*?)[ \t]*(?:#.*)?$", text, re.M)
    return m.group(1).strip().replace("\\", "/") if m else ""


def record_knowledge(commit: str, cwd: Path, llm, settings, run) -> tuple[dict, LlmResult | None]:
    """커밋을 지식방에 기록한다. ({state: ok|failed|off, summary}, 비용)"""
    if not getattr(settings, "know_record", True):
        return {"state": "off", "summary": "지식방 자동 기록이 꺼져 있습니다(SLACKAI_KNOW_RECORD)"}, None
    claude = list(getattr(llm, "claude", None) or [])
    if not claude:
        return {"state": "failed", "summary": "claude 실행 파일을 찾지 못해 지식방에 기록하지 못했습니다"}, None
    model = str(getattr(settings, "know_model", "") or "sonnet")
    argv = [*claude, "-p", f"/blue-app:know-record {commit} --auto", "--model", model, "--permission-mode", "acceptEdits",
            "--output-format", "json"]
    kdir = knowledge_dir(settings)
    if kdir:   # 지식방 폴더 이름이 blue-knowledge 로 끝나지 않아도 그 경로의 git 명령이 거부되지 않게 한다(hook 과 같다)
        argv += ["--add-dir", kdir, "--allowedTools", f"Bash(git -C {kdir}*)"]
    env = claude_env(api_key=str(getattr(llm, "api_key", "") or ""))
    if not env.get("CLAUDE_CODE_GIT_BASH_PATH") and os.name == "nt" and shutil.which("bash"):
        env["CLAUDE_CODE_GIT_BASH_PATH"] = shutil.which("bash")
    timeout = int(getattr(settings, "know_timeout_sec", 900) or 900)
    try:
        c = run(argv, capture_output=True, cwd=str(cwd), env=env, timeout=timeout, stdin=subprocess.DEVNULL)
    except subprocess.TimeoutExpired:
        return {"state": "failed", "summary": f"지식방 기록이 {timeout}초 안에 끝나지 않았습니다"}, None
    except OSError as e:
        return {"state": "failed", "summary": f"지식방 기록을 실행하지 못했습니다: {e}"}, None
    out = decode_best(c.stdout).strip()
    try:
        data = json.loads(out)
    except ValueError:
        data = {}
    data = data if isinstance(data, dict) else {}
    text = str(data.get("result") or out or decode_best(c.stderr)).strip()
    cost = LlmResult(data={}, model=model, cost_usd=float(data.get("total_cost_usd") or 0))
    ok = c.returncode == 0 and not data.get("is_error")
    return {"state": "ok" if ok else "failed", "summary": text[-600:]}, cost


def practice(job_input: dict, progress, pause=None) -> Outcome:
    """연습 모드: 저장소를 건드리지 않고 화면이 다음 단계로 가도록 가짜 결과만 돌려준다. 입력에는 패치도 저장소 주소도 없다."""
    p = job_input.get("proposal") or {}
    target = "csms45" if p.get("base") == "csms45" else "school"
    progress("(연습) 커밋·push 하는 척")
    (pause or time.sleep)(3)
    files = [str(f) for f in (p.get("files") or [])]
    return Outcome(result={"commit": {
        "ok": True, "practice": True, "commit_id": "0000000" + secrets.token_hex(3), "target": target, "branch": "practice",
        "record": {"state": "off", "summary": "연습 모드라 지식방에 기록하지 않았습니다."},
        "summary": f"(연습) 실제로는 커밋하지 않았습니다. 파일 {len(files)}개", "output": "\n".join(files)}}, usage=Usage())


def run(job_input: dict, params: dict, llm, settings, progress=lambda text: None, repos: Repos | None = None) -> Outcome:
    if job_input.get("practice"):
        return practice(job_input, progress)
    if not getattr(settings, "commit_allow", False):
        raise RepoError("이 워커는 코드 반영(커밋·push)을 허용하지 않습니다(.env 의 SLACKAI_COMMIT_ALLOW)")
    school = job_input.get("school") or {}
    p = job_input.get("proposal") or {}
    diff, message = str(p.get("diff") or ""), str(p.get("message") or "").strip()
    files = sorted(str(f) for f in (p.get("files") or []))
    if str(school.get("vcs") or "") != "git":
        raise RepoError("svn 대학은 봇이 커밋하지 않습니다. 패치를 받아 직접 커밋한 뒤 리비전을 기록하세요")
    if not diff.strip() or not files:
        raise RepoError("반영할 패치가 없습니다")
    if not TAG_RE.search(message) or "co-authored-by" in message.lower():
        raise RepoError("커밋 메시지가 규칙에 맞지 않습니다(끝에 #bugfix · #improve · #security, 공동 작성자 줄 없음)")
    if any(not FILE_RE.match(f) or ".." in f.split("/") or f.startswith("/") for f in files):
        raise RepoError("파일 목록을 쓸 수 없습니다")
    if any(third_party(f) for f in files):
        raise RepoError(f"타 업체 플러그인({', '.join(THIRD_PARTY)})은 커밋하지 않습니다")

    target = "csms45" if p.get("base") == "csms45" else "school"
    if target == "csms45":
        url = str(getattr(settings, "csms45_repo", "") or "")
        if not url:
            raise RepoError("csms45 저장소 주소가 없습니다(.env 의 SLACKAI_CSMS45_REPO)")
        where = {"repo": url, "vcs": "git", "name": "csms45"}
    else:
        where = school
    repos = repos or Repos(settings)
    name = "csms45" if target == "csms45" else str(school.get("name") or "-")

    progress(f"저장소 준비({name}, 워커 전용 사본)")
    repo = repos.prepare(where, progress)
    if repo.stale:
        raise RepoError("저장소 사본을 최신으로 맞추지 못해 커밋하지 않았습니다")
    wc = Workcopy(repos, repo.path)
    git = wc.git

    def must(argv: list[str], what: str, timeout: int = 120, env: dict | None = None) -> str:
        rc, out, err = repos._exec(argv, timeout, env=env)
        if rc != 0:
            raise RepoError(f"{what}: {(err or out)[-300:]}")
        return out

    # 전에 하다 만 것(고친 파일, push 하지 못한 커밋)이 남아 있으면 origin 과 같게 맞추고 시작한다
    wc.restore()
    rc, ahead, _ = repos._exec([*git, "rev-list", "--count", "@{upstream}..HEAD"])
    if rc != 0:
        raise RepoError("이 사본의 브랜치가 origin 을 따라가지 않아 커밋할 수 없습니다")
    if ahead.strip() != "0":
        must([*git, "reset", "-q", "--hard", "@{upstream}"], "사본을 origin 과 맞추지 못했습니다")
    branch = must([*git, "branch", "--show-current"], "브랜치를 읽지 못했습니다")
    if not branch:
        raise RepoError("브랜치가 정해지지 않은 사본입니다")

    work = settings.work_dir
    work.mkdir(parents=True, exist_ok=True)
    patch, msgfile = work / "commit.patch", work / "commit.msg"
    patch.write_bytes((diff if diff.endswith("\n") else diff + "\n").encode("utf-8"))
    msgfile.write_bytes((message + "\n").encode("utf-8"))
    try:
        progress(f"패치 적용 ({name} {branch})")
        rc, out, err = repos._exec([*git, "apply", "--index", "--whitespace=nowarn", str(patch)], 120)
        if rc != 0:
            wc.restore()
            raise RepoError("패치가 지금 소스에 그대로 들어가지 않습니다(그 사이 소스가 바뀌었을 수 있습니다). 수정안을 다시 만드세요: "
                            + (err or out)[-300:])
        changed = sorted(wc.changed())
        if changed != files:
            wc.restore()
            raise RepoError("적용된 파일이 승인한 수정안과 다릅니다: " + ", ".join(changed)[:300])
        progress("커밋")
        try:
            must([*git, "-c", "i18n.commitEncoding=utf-8", "commit", "-q", "-F", str(msgfile)], "커밋하지 못했습니다",
                 env={"BLUE_APP_NO_RECORD": "1"})
        except RepoError:
            wc.restore()
            raise
        commit = must([*git, "rev-parse", "HEAD"], "커밋 아이디를 읽지 못했습니다")
        progress("push")
        rc, out, err = repos._exec([*git, "push", "-q", "origin", f"HEAD:refs/heads/{branch}"], 600)
        if rc != 0:
            repos._exec([*git, "reset", "-q", "--hard", "@{upstream}"])
            return Outcome(result={"commit": {"ok": False, "target": target, "branch": branch,
                                              "summary": "push 가 되지 않아 커밋을 지웠습니다. 수정안은 그대로 있습니다",
                                              "output": (err or out)[-1500:]}}, usage=Usage())
    finally:
        patch.unlink(missing_ok=True)
        msgfile.unlink(missing_ok=True)
    progress("지식방 기록")
    usage = Usage()
    record, cost = record_knowledge(commit, repo.path, llm, settings, repos._run)
    if cost:
        usage.add(cost)
    wc.restore()   # 기록 중에 사본이 바뀌었으면 되돌린다
    warnings = [] if record["state"] != "failed" else ["지식방 기록 실패: " + record["summary"][:200]]
    return Outcome(result={"commit": {"ok": True, "commit_id": commit, "target": target, "branch": branch, "record": record,
                                      "summary": f"{name} 저장소 {branch} 에 커밋하고 push 했습니다 ({commit[:9]})",
                                      "output": ""}}, usage=usage, warnings=warnings)
