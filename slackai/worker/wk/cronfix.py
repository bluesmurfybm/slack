"""크론 작동 여부 문의의 조치: 운영 1번 서버의 root crontab 에서 주석 처리된 무들 크론 줄을 되살린다.

이 파일은 crontab **글을 읽고 고칠 글을 만드는 부분**만 가진다(서버 접속 없음, 모델 호출 없음).
되살리는 대상은 아래 두 스크립트를 부르는 줄뿐이고, 판단이 갈리는 경우에는 고치지 않고 사람에게 넘긴다.

    */15 * * * * su - moocron -c '/usr/local/php/bin/php /경로/moodle/admin/cli/cron.php' > /dev/null 2>&1
    0,30 * * * * su - moocron -c '/usr/local/php/bin/php /경로/moodle/local/manager/modules/haksa/alldemon.php' > /dev/null 2>&1
"""

from __future__ import annotations

import re
from dataclasses import dataclass, field

# 되살려도 되는 스크립트: 이름 → 명령 안에서 찾을 경로 끝부분
TARGETS = {
    "cron": "/admin/cli/cron.php",
    "haksa": "/local/manager/modules/haksa/alldemon.php",
}

_FIELD = r"[0-9*/,\-]+"
_SCHEDULE_RE = re.compile(rf"^({_FIELD})\s+({_FIELD})\s+({_FIELD})\s+({_FIELD})\s+({_FIELD})\s+(\S.*)$")
_COMMENT_RE = re.compile(r"^\s*#+\s*(.*)$")


@dataclass
class Line:
    no: int            # 1부터 센 줄 번호
    target: str        # cron | haksa
    active: bool       # 주석이 아닌 줄인가
    text: str          # 원래 줄
    restored: str      # 주석을 벗긴 줄(active 면 text 와 같다)


@dataclass
class Plan:
    lines: list[Line] = field(default_factory=list)
    restore: list[Line] = field(default_factory=list)   # 되살릴 줄
    fixed: str = ""                                     # 고친 crontab 전체. 바꿀 것이 없으면 원문 그대로
    notes: list[str] = field(default_factory=list)      # 사람이 봐야 하는 것

    @property
    def changed(self) -> bool:
        return bool(self.restore)

    def status(self, target: str) -> str:
        """active(돌고 있음) | restore(되살림) | ambiguous(사람 확인) | missing(줄이 없음)"""
        if any(ln.target == target and ln.active for ln in self.lines):
            return "active"
        if any(ln.target == target for ln in self.restore):
            return "restore"
        return "ambiguous" if any(ln.target == target for ln in self.lines) else "missing"


def _target_of(command: str) -> str:
    for name, tail in TARGETS.items():
        if tail in command:
            return name
    return ""


def _parse(no: int, raw: str) -> Line | None:
    text = raw.rstrip("\r")
    m = _COMMENT_RE.match(text)
    body = m.group(1) if m else text.strip()
    s = _SCHEDULE_RE.match(body)
    if not s:
        return None
    target = _target_of(s.group(6))
    if not target:
        return None
    return Line(no=no, target=target, active=not m, text=text, restored=body)


def plan(crontab: str) -> Plan:
    """crontab 글에서 무들 크론 줄을 찾아, 주석 처리된 것을 되살린 글을 만든다.

    - 이미 돌고 있는 줄이 있는 스크립트는 건드리지 않는다(주석 줄은 옛 설정을 남겨 둔 것일 수 있다).
    - 주석 줄이 하나뿐일 때만 되살린다. 여러 개면 어느 것이 맞는지 알 수 없으므로 고치지 않는다.
    - 그 밖의 줄(다른 작업, 설명 주석, 환경 변수)은 한 글자도 바꾸지 않는다.
    """
    rows = crontab.split("\n")
    p = Plan()
    for i, raw in enumerate(rows, 1):
        ln = _parse(i, raw)
        if ln:
            p.lines.append(ln)

    for target in TARGETS:
        mine = [ln for ln in p.lines if ln.target == target]
        if any(ln.active for ln in mine):
            continue
        if len(mine) == 1:
            p.restore.append(mine[0])
        elif len(mine) > 1:
            where = ", ".join(str(ln.no) for ln in mine)
            p.notes.append(f"{target}: 주석 처리된 줄이 {len(mine)}개라 어느 것을 되살릴지 정할 수 없습니다(줄 {where})")
        else:
            p.notes.append(f"{target}: crontab 에 이 작업의 줄이 없습니다")

    for ln in p.restore:
        rows[ln.no - 1] = ln.restored
    p.fixed = "\n".join(rows)
    return p
