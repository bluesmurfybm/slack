"""claude CLI 로 단발 구조화 호출을 한다(claude 2.1.210 의 옵션 기준).

generate()    도구 없는 호출. 글만 읽고 JSON 하나를 낸다.

- 로그인(OAuth)을 그대로 쓰도록 ANTHROPIC_API_KEY 는 넘기지 않는다.
- 실행 폴더는 워커의 빈 폴더다. 대학 소스 폴더에서 실행하지 않는다(그 저장소의 CLAUDE.md 가 끼어들지 않게).
- --tools "" 로 모든 도구를 끈다. 이 호출은 글만 읽고 JSON 하나를 낸다.
- --safe-mode --strict-mcp-config --disable-slash-commands --system-prompt 로 이 PC 사용자의 설정(CLAUDE.md, 플러그인, MCP, 스킬)과
  기본 시스템 프롬프트를 싣지 않는다. 싣게 두면 호출마다 입력이 4만 토큰 넘게 붙는다(2026-12 측정: 43,176 → 963).
"""

from __future__ import annotations

import json
import os
import re
import shutil
import subprocess
from dataclasses import dataclass
from pathlib import Path

from wk.text import decode_best, json_block

SYSTEM_PROMPT_CAP = 20_000   # Windows 명령줄 길이 한도 안에 들도록
_CMD_PATH_RE = re.compile(r'"?%~?dp0%?\\?([^"\r\n]*?(?:cli\.js|claude\.exe|claude\.js|\.js))"?', re.IGNORECASE)


class LlmError(Exception):
    def __init__(self, message: str, *, retryable: bool = True):
        super().__init__(message)
        self.retryable = retryable


@dataclass
class LlmResult:
    data: dict
    model: str = ""
    tokens_in: int = 0
    tokens_out: int = 0
    cost_usd: float = 0.0


def resolve_claude(name: str = "claude", node_bin: str = "node", which=shutil.which, read_text=None) -> list[str]:
    """실행 명령의 앞부분. Windows 의 npm .cmd 심은 실제 실행 파일로 풀어 쓴다(cmd.exe 를 거치면 인자가 깨지고 종료 시 node 가 남는다)."""
    p = Path(name)
    exe = str(p) if (p.suffix and p.is_file()) else which(name)
    if not exe and os.name == "nt":
        exe = which(name + ".cmd") or which(name + ".exe")
    if not exe:
        raise FileNotFoundError(f"claude CLI({name}) 를 찾을 수 없습니다")
    if exe.lower().endswith((".cmd", ".bat")):
        try:
            text = (read_text or (lambda path: Path(path).read_text(encoding="utf-8", errors="replace")))(exe)
        except OSError:
            text = ""
        for line in text.splitlines():
            m = _CMD_PATH_RE.search(line)
            if m:
                target = str(Path(exe).parent / m.group(1).lstrip("\\/"))
                if target.lower().endswith(".js"):
                    return [which(node_bin) or node_bin, target]
                return [target]
    return [exe]


def llm_argv(claude: list[str], *, schema: dict, model: str, budget: float, system: str) -> list[str]:
    if len(system) > SYSTEM_PROMPT_CAP:
        system = system[: SYSTEM_PROMPT_CAP - 20] + "\n…(생략)…"
    return [*claude, "-p", "--output-format", "json", "--json-schema", json.dumps(schema, ensure_ascii=False),
            "--tools", "", "--permission-mode", "dontAsk", "--no-session-persistence",
            "--model", model, "--max-budget-usd", f"{max(0.05, budget):.2f}",
            "--safe-mode", "--strict-mcp-config", "--disable-slash-commands", "--system-prompt", system]


def claude_env(base: dict | None = None, api_key: str = "") -> dict:
    """api_key 가 있으면(사람이 요청한 일감: 그 사람의 개인 키) 그 키로, 없으면 이 PC 의 로그인(OAuth)으로 돌린다."""
    env = dict(os.environ if base is None else base)
    env["NO_COLOR"] = "1"
    env.pop("ANTHROPIC_API_KEY", None)
    if api_key:
        env["ANTHROPIC_API_KEY"] = api_key
    return env


def find_result(stdout: str) -> dict | None:
    """출력 끝에서부터 "type":"result" 인 JSON 을 찾는다(앞에 경고 줄이 붙을 수 있다)."""
    for line in reversed((stdout or "").strip().splitlines()):
        s = line.strip()
        if s.startswith("{") and '"type"' in s:
            try:
                d = json.loads(s)
            except ValueError:
                continue
            if isinstance(d, dict) and d.get("type") == "result":
                return d
    return None


def parse_result(stdout: str, rc: int, stderr: str = "") -> LlmResult:
    d = find_result(stdout)
    if d is None:
        tail = (stderr or stdout or "").strip()[-500:] or f"종료코드 {rc}"
        raise LlmError(f"claude 출력에서 결과를 찾지 못했습니다: {tail}", retryable=rc != 1)
    data = d.get("structured_output")
    if isinstance(data, str):
        try:
            data = json.loads(data)
        except ValueError:
            data = None
    result_text = d.get("result") if isinstance(d.get("result"), str) else ""
    if not isinstance(data, dict):
        try:
            data = json_block(result_text)
        except ValueError as e:
            subtype = str(d.get("subtype") or "")
            raise LlmError(f"구조화 출력이 없습니다({subtype or 'no output'}): {result_text[:300]}",
                           retryable=not d.get("is_error")) from e
    usage = d.get("usage") or {}
    tokens_in = sum(int(usage.get(k) or 0) for k in ("input_tokens", "cache_read_input_tokens", "cache_creation_input_tokens"))
    model = ""
    mu = d.get("modelUsage")
    if isinstance(mu, dict) and mu:
        model = max(mu.items(), key=lambda kv: (kv[1] or {}).get("outputTokens", 0) if isinstance(kv[1], dict) else 0)[0]
    return LlmResult(data=data, model=model, tokens_in=tokens_in, tokens_out=int(usage.get("output_tokens") or 0),
                     cost_usd=float(d.get("total_cost_usd") or 0))


class ClaudeCli:
    def __init__(self, claude: list[str], work_dir: Path, timeout: int, run=subprocess.run):
        self.claude = claude
        self.work_dir = work_dir
        self.timeout = timeout
        self._run = run
        self.api_key = ""   # 지금 일감에만 쓰는 개인 키. run_worker 가 일감마다 넣고 지운다. 기록하지 않는다

    def generate(self, *, system: str, user: str, schema: dict, model: str, budget: float) -> LlmResult:
        self.work_dir.mkdir(parents=True, exist_ok=True)
        argv = llm_argv(self.claude, schema=schema, model=model, budget=budget, system=system)
        try:
            c = self._run(argv, input=user.encode("utf-8"), capture_output=True, cwd=str(self.work_dir),
                          env=claude_env(api_key=self.api_key), timeout=self.timeout)
        except subprocess.TimeoutExpired as e:
            raise LlmError(f"claude 가 {self.timeout}초 안에 끝나지 않았습니다") from e
        except OSError as e:
            raise LlmError(f"claude 를 실행하지 못했습니다: {e}", retryable=False) from e
        result = parse_result(decode_best(c.stdout), c.returncode, decode_best(c.stderr))
        result.model = result.model or model
        return result
