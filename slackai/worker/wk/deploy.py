"""적용·긴급 패치(2차): blue-app 의 deploy.py 를 **모델 없이, 정해진 인자로** 실행한다.

    one  적용(해당 대학에만)      plan --no-sheet --commits <커밋> --only <대학>  →  apply --run <id> --preview|--deploy --only <대학>
    all  모든 대학에 긴급 패치    plan --no-sheet --commits <커밋>                →  apply --run <id> --preview|--deploy
         (LXP·git 만. 등록된 git 대학 전체가 대상이다)
    svn  deploy-svn-projects/deploy.py plan --no-sheet --files <버전>=<파일,…> --only <대학>  →  apply …   (one 만)
         (svn 쪽 스킬에 --no-sheet 옵션이 있을 때만. 없으면 실행하지 않고 그 사실을 알린다)

deploy.py 가 대학의 PC 저장소에 커밋을 병합(cherry-pick)·push 하고 운영에 배포한다. iWorks 의 "서버 일괄 배포 허용" 확인,
커밋 파일 밖 변경 차단, VPN 대학 제외는 deploy.py 가 하는 그대로다.
SLACKAI_DEPLOY_ALLOW 가 그 단계를 허용하지 않으면 실행하지 않는다(preview: 미리 보기만, deploy: 실제 배포까지).
"""

from __future__ import annotations

import json
import re
import subprocess
import sys
import time
from pathlib import Path

from wk.text import decode_best
from wk.triage import Outcome, Usage

COMMIT_RE = re.compile(r"^(?:[0-9a-f]{7,40}|r\d{1,9})$")
RUN_ID_RE = re.compile(r"^[A-Za-z0-9_.-]{1,80}$")
NAME_RE = re.compile(r"^[^\x00-\x1f\"'`$\\|&;<>]{1,60}$")
FILE_RE = re.compile(r"^[A-Za-z0-9_./-]{1,300}$")
VER_RE = re.compile(r"^\d+(?:\.\d+)?$")


class DeployError(Exception):
    """배포를 할 수 없다. 재시도하지 않는다."""


def _call(argv: list[str], run, timeout: int = 1500) -> tuple[int, dict, str]:
    """(종료코드, 출력 JSON, 출력 글)"""
    try:
        c = run(argv, capture_output=True, timeout=timeout, stdin=subprocess.DEVNULL)
    except subprocess.TimeoutExpired as e:
        raise DeployError(f"deploy.py 가 {timeout}초 안에 끝나지 않았습니다") from e
    except OSError as e:
        raise DeployError(f"deploy.py 를 실행하지 못했습니다: {e}") from e
    out = decode_best(c.stdout).strip()
    try:
        data = json.loads(out) if out else {}
    except ValueError:
        data = {}
    text = out or decode_best(c.stderr).strip()
    return c.returncode, data if isinstance(data, dict) else {}, text


def _passed(rc: int, data: dict) -> bool:
    return rc == 0 and data.get("ok") is not False


def _names(items) -> list[str]:
    out = []
    for x in items if isinstance(items, list) else []:
        n = x.get("name") or x.get("school") or x.get("univ") if isinstance(x, dict) else x
        if n:
            out.append(str(n)[:40])
    return out


def _digest(data: dict) -> str:
    """deploy.py 결과에서 결과별 수와 문제 있는 대학을 한 줄로."""
    parts = []
    counts = data.get("counts")
    if isinstance(counts, dict) and counts:
        parts.append("결과: " + ", ".join(f"{k} {v}" for k, v in counts.items() if not isinstance(v, (dict, list))))
    for key, label in (("local_not_ready", "PC 저장소 없음"), ("check_timeout", "checkWeb 시간 초과"), ("problems", "확인 필요")):
        names = _names(data.get(key))
        if names:
            parts.append(f"{label} {len(names)}곳({', '.join(names[:15])}{' …' if len(names) > 15 else ''})")
    return " · ".join(parts)


def practice(job_input: dict, progress, pause=None) -> Outcome:
    """연습 모드: deploy.py 를 부르지 않고 가짜 결과만 돌려준다. 저장소·서버에 아무것도 하지 않는다."""
    step = str(job_input.get("step") or "preview")
    who = "모든 대학" if str(job_input.get("target") or "one") == "all" else str((job_input.get("school") or {}).get("name") or "대학")
    files = [str(f) for f in (job_input.get("files") or [])]
    progress(f"(연습) {who}: {'미리 보기' if step == 'preview' else '병합·배포'} 하는 척")
    (pause or time.sleep)(3)
    summary = (f"(연습) {who}: 미리 보기가 끝났습니다. 병합 가능 · 올라갈 파일 {len(files)}개" if step == "preview"
               else f"(연습) {who}: 병합·배포를 실행한 것으로 표시했습니다. 실제로는 아무것도 하지 않았습니다")
    return Outcome(result={"deploy": {"ok": True, "practice": True, "run_id": "practice", "summary": summary,
                                      "output": "(연습 모드 — 실제 실행 결과가 아닙니다)\n" + "\n".join(files)}}, usage=Usage())


def run(job_input: dict, params: dict, llm, settings, progress=lambda text: None, runner=subprocess.run) -> Outcome:
    if job_input.get("practice"):
        return practice(job_input, progress)
    step = str(job_input.get("step") or "preview")
    school = job_input.get("school") or {}
    name, vcs = str(school.get("name") or ""), str(school.get("vcs") or "")
    commit = str(job_input.get("commit") or "")
    allow = str(getattr(settings, "deploy_allow", "") or "")
    everyone = str(job_input.get("target") or "one") == "all"
    if everyone and vcs != "git":
        raise DeployError("모든 대학 긴급 패치는 LXP(git) 만 됩니다")
    only = [] if everyone else ["--only", name]
    who = "모든 대학" if everyone else name
    if step not in ("preview", "deploy"):
        raise DeployError(f"모르는 단계입니다: {step}")
    if allow not in ("preview", "deploy") or (step == "deploy" and allow != "deploy"):
        raise DeployError(f"이 워커는 긴급 배포의 {step} 단계를 허용하지 않습니다(.env 의 SLACKAI_DEPLOY_ALLOW)")
    if not COMMIT_RE.match(commit) or not NAME_RE.match(name) or vcs not in ("git", "svn"):
        raise DeployError("배포 대상(대학·커밋)을 쓸 수 없습니다")
    base = str(getattr(settings, "deploy_lxp_dir" if vcs == "git" else "deploy_svn_dir", "") or "")
    script = Path(base) / "deploy.py"
    if not base or not script.is_file():
        raise DeployError("deploy.py 를 찾지 못했습니다(.env 의 SLACKAI_DEPLOY_LXP_DIR · SLACKAI_DEPLOY_SVN_DIR)")
    py = [sys.executable, str(script)]

    if step == "deploy":
        run_id = str(job_input.get("run_id") or "")
        if not RUN_ID_RE.match(run_id):
            raise DeployError("미리 보기의 실행 번호가 없습니다. 미리 보기를 다시 하세요")
        progress(f"병합·배포 실행 ({who})")
        rc, data, text = _call([*py, "apply", "--run", run_id, "--deploy", *only], runner, 3300 if everyone else 1500)
        ok = _passed(rc, data)
        head = f"{who}: 병합·배포를 실행했습니다. 아래 결과를 확인하세요" if ok else f"{who}: 배포가 끝나지 않았습니다"
        summary = " · ".join(x for x in (head, _digest(data)) if x)
        return Outcome(result={"deploy": {"ok": ok, "run_id": run_id, "output": text[-6000:], "summary": summary}}, usage=Usage())

    progress(f"대상 확인 ({who})")
    if vcs == "git":
        plan = [*py, "plan", "--no-sheet", "--commits", commit, *only]
    else:
        _, _, help_text = _call([*py, "plan", "--help"], runner, 60)
        if "--no-sheet" not in help_text:
            raise DeployError("deploy-svn-projects 에 시트 없이 실행하는 옵션(--no-sheet)이 아직 없어 svn 대학은 여기서 배포할 수 없습니다")
        files = [f for f in (job_input.get("files") or []) if FILE_RE.match(str(f)) and ".." not in str(f).split("/")]
        ver = str(school.get("ver") or "")
        if not files or not VER_RE.match(ver):
            raise DeployError("배포할 파일 목록이나 무들 버전이 없습니다")
        plan = [*py, "plan", "--no-sheet", "--files", f"{ver}={','.join(files)}", "--only", name]
    rc, data, text = _call(plan, runner, 300)
    planned = _digest(data)
    run_id = str(data.get("run_id") or "")
    if not _passed(rc, data) or not RUN_ID_RE.match(run_id):
        return Outcome(result={"deploy": {"ok": False, "summary": "배포 대상을 정하지 못했습니다", "output": text[-6000:]}}, usage=Usage())
    progress(f"미리 보기: 병합 가능 여부·checkWeb ({who})")
    rc, data, text2 = _call([*py, "apply", "--run", run_id, "--preview", *only], runner, 3300 if everyone else 1500)
    ok = _passed(rc, data)
    head = (f"{who}: 미리 보기가 끝났습니다. 병합 가능 여부와 올라갈 파일을 확인한 뒤 [확인하고 실행] 을 누르세요" if ok
            else f"{who}: 미리 보기가 통과하지 않았습니다")
    summary = " · ".join(x for x in (head, _digest(data) or planned) if x)
    return Outcome(result={"deploy": {"ok": ok, "run_id": run_id, "output": text2[-6000:], "summary": summary}}, usage=Usage())
