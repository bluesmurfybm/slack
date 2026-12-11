"""프롬프트용 텍스트 도구.

문의·댓글·과거 사례처럼 믿을 수 없는 글은 무작위 토큰이 붙은 구분 블록으로 감싼다.
  <<<DATA:label:tok
  …
  >>>DATA:label:tok
글 안의 '<<<' '>>>' 는 전각 문자로 바꿔 구분자를 흉내 낼 수 없게 하고, 제어문자를 지우고, 길이를 자른다.
"""

from __future__ import annotations

import json
import re
import secrets

_CTL_RE = re.compile(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]")


def cap(s: str | None, n: int, marker: str = "\n…(생략)…") -> str:
    s = s or ""
    if len(s) <= n:
        return s
    return s[: max(0, n - len(marker))] + marker


def ellipsis(s: str | None, n: int) -> str:
    s = (s or "").replace("\n", " ").strip()
    return s if len(s) <= n else s[: n - 1] + "…"


def fence(label: str, text: str | None, limit: int | None = None, tok: str | None = None) -> str:
    tok = tok or secrets.token_hex(3)
    body = _CTL_RE.sub("", text or "").replace("<<<", "＜＜＜").replace(">>>", "＞＞＞")
    if limit is not None:
        body = cap(body, limit)
    label = re.sub(r"[^A-Za-z0-9_.-]", "_", label)[:40] or "data"
    return f"<<<DATA:{label}:{tok}\n{body}\n>>>DATA:{label}:{tok}"


def json_block(text: str | None) -> dict:
    """모델 출력에서 JSON 객체 하나를 꺼낸다(```json 블록이나 앞뒤 설명이 붙어 있어도 된다)."""
    raw = (text or "").strip()
    m = re.search(r"```(?:json)?\s*(\{.*\})\s*```", raw, re.DOTALL)
    if m:
        raw = m.group(1)
    elif not raw.startswith("{"):
        start, end = raw.find("{"), raw.rfind("}")
        if start >= 0 and end > start:
            raw = raw[start : end + 1]
    data = json.loads(raw)
    if not isinstance(data, dict):
        raise ValueError("JSON 객체가 아닙니다")
    return data


def decode_best(b: bytes | None) -> str:
    if not b:
        return ""
    for enc in ("utf-8", "cp949"):
        try:
            return b.decode(enc)
        except UnicodeDecodeError:
            continue
    return b.decode("utf-8", "replace")
