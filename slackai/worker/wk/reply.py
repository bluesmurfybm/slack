"""완료 답변 초안: 코드 적용이 끝난 뒤, 실제로 반영된 수정 내용과 반영 기록(시각·범위)으로 요청자에게 달 답변을 쓴다.

슬랙에는 올리지 않는다. 목록 화면의 답변 칸에 초안으로 들어가고, 개발자가 고친 뒤 [슬랙에 등록] 을 눌러야 올라간다.
"""

from __future__ import annotations

from wk import prompts
from wk.claude_cli import LlmError
from wk.text import cap
from wk.triage import Outcome, Usage


def run(job_input: dict, params: dict, llm, settings, progress=lambda text: None) -> Outcome:
    progress("완료 답변 초안 작성")
    r = llm.generate(system=prompts.REPLY_SYSTEM,
                     user=prompts.reply_user(job_input["request"], job_input.get("fix") or {}, job_input.get("applied") or {}),
                     schema=prompts.REPLY_SCHEMA, model=settings.model_triage, budget=settings.budget_triage_usd)
    usage = Usage()
    usage.add(r)
    reply = cap(str(r.data.get("reply_md") or "").strip(), 3000)
    if not reply:
        raise LlmError("답변 초안이 비어 있습니다")
    return Outcome(result={"reply": {"reply_md": reply}}, usage=usage)
