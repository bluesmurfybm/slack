"""접수 분석: 요약·유형·긴급도·난이도·개발자 작업 필요 여부 + 유사 과거 문의 상위 5건과 그때의 처리 내용
+ 처리 방안(원인 분석, 조치, 바로 답변 가능 여부, 답변 초안).

입력은 iWorks 가 준 것(티켓, 키워드로 뽑은 후보, 댓글)뿐이다. 이 단계는 소스·DB·서버를 보지 않는다.
"""

from __future__ import annotations

from dataclasses import dataclass, field

from wk import prompts
from wk.claude_cli import LlmError, LlmResult
from wk.text import cap, ellipsis

UNKNOWN_RESOLUTION = "처리 내용 미확인"


@dataclass
class Usage:
    model: str = ""
    tokens_in: int = 0
    tokens_out: int = 0
    cost_usd: float = 0.0

    def add(self, r: LlmResult) -> None:
        self.model = self.model or r.model
        self.tokens_in += r.tokens_in
        self.tokens_out += r.tokens_out
        self.cost_usd += r.cost_usd

    def as_dict(self) -> dict:
        return {"model": self.model, "tokens_in": self.tokens_in, "tokens_out": self.tokens_out,
                "cost_usd": round(self.cost_usd, 4)}


@dataclass
class Outcome:
    result: dict
    usage: Usage
    warnings: list[str] = field(default_factory=list)


def clean_analysis(d: dict, content_hash: str | None) -> dict:
    try:
        difficulty = min(5, max(1, int(d.get("difficulty") or 3)))
    except (TypeError, ValueError):
        difficulty = 3
    customer = d.get("customer")
    return {
        "summary_md": str(d.get("summary_md") or "").strip(),
        "customer": ellipsis(str(customer), 120) if isinstance(customer, str) and customer.strip() else None,
        "problem_type": d.get("problem_type") if d.get("problem_type") in prompts.PROBLEM_TYPES else "other",
        "urgency": d.get("urgency") if d.get("urgency") in prompts.URGENCIES else "normal",
        "affected_area": ellipsis(str(d.get("affected_area") or ""), 200),
        "difficulty": difficulty,
        "difficulty_reason": ellipsis(str(d.get("difficulty_reason") or ""), 300),
        "needs_dev": bool(d.get("needs_dev", True)),
        "needs_dev_reason": ellipsis(str(d.get("needs_dev_reason") or ""), 300),
        "questions": [ellipsis(str(q), 300) for q in (d.get("needs_more_info") or []) if str(q).strip()][:10],
        "cause_md": "",
        "action_md": "",
        "can_answer": False,
        "can_answer_reason": "",
        "reply_md": "",
        "ask_md": "",
        "playbook_id": 0,
        "playbook_args": {},
        "playbook_conf": 0.0,
        "content_hash": content_hash,
    }


def clean_playbook(d: dict, playbooks: list[dict]) -> dict:
    """모델이 고른 플레이북. 목록에 없는 id 는 버리고, 인자는 그 플레이북의 이름만 {이름: 값} 으로 남긴다.
    값이 규칙(정규식)에 맞는지는 iWorks 가 다시 확인한다."""
    none = {"playbook_id": 0, "playbook_args": {}, "playbook_conf": 0.0}
    try:
        pid = int(d.get("playbook_id") or 0)
    except (TypeError, ValueError):
        return none
    pb = next((p for p in playbooks if isinstance(p, dict) and p.get("id") == pid), None)
    if not pid or not pb:
        return none
    names = {str(a.get("name")) for a in (pb.get("args") or []) if isinstance(a, dict)}
    args: dict[str, str] = {}
    for a in d.get("playbook_args") or []:
        if isinstance(a, dict) and str(a.get("name")) in names and str(a.get("value") or "").strip():
            args.setdefault(str(a["name"]), ellipsis(str(a["value"]), 300))
    try:
        conf = min(1.0, max(0.0, float(d.get("playbook_confidence") or 0)))
    except (TypeError, ValueError):
        conf = 0.0
    return {"playbook_id": pid, "playbook_args": args, "playbook_conf": round(conf, 3)}


def clean_resolve(d: dict, playbooks: list[dict] | None = None) -> dict:
    """처리 방안. 답변이 비었으면 바로 답변할 수 없는 것으로 본다. 바로 답변할 수 있으면 묻지 않는다."""
    reply = cap(str(d.get("reply") or "").strip(), prompts.REPLY_CAP)
    can_answer = d.get("can_answer") is True and bool(reply)
    return {
        "cause_md": cap(str(d.get("cause_md") or "").strip(), prompts.SECTION_CAP),
        "action_md": cap(str(d.get("action_md") or "").strip(), prompts.SECTION_CAP),
        "can_answer": can_answer,
        "can_answer_reason": ellipsis(str(d.get("can_answer_reason") or ""), 300),
        "reply_md": reply,
        "ask_md": "" if can_answer else cap(str(d.get("ask") or "").strip(), 1500),
        **clean_playbook(d, playbooks or []),
    }


def merge_similar(candidates: list[dict], top: list) -> list[dict]:
    """후보 전부를 rank 0 으로 두고, 모델이 고른 것에 순위 1~5 를 매긴다. 후보에 없는 id 는 버린다."""
    rows = {c["id"]: {"id": c["id"], "score_tfidf": round(float(c.get("score") or 0), 3), "rank": 0} for c in candidates}
    rank = 0
    for t in top or []:
        if not isinstance(t, dict):
            continue
        row = rows.get(str(t.get("id") or ""))
        if not row or row["rank"]:
            continue
        rank += 1
        try:
            score = min(1.0, max(0.0, float(t.get("score") or 0)))
        except (TypeError, ValueError):
            score = 0.0
        row.update({"rank": rank, "score_llm": round(score, 3),
                    "why_similar": ellipsis(str(t.get("why_similar") or ""), 300),
                    "resolution": str(t.get("resolution_note") or "").strip() or UNKNOWN_RESOLUTION})
        if rank >= 5:
            break
    return list(rows.values())


def run(job_input: dict, params: dict, llm, settings, progress=lambda text: None) -> Outcome:
    req = job_input["request"]
    candidates = [c for c in (job_input.get("candidates") or []) if isinstance(c, dict) and c.get("id")]
    playbooks = [p for p in (job_input.get("playbooks") or []) if isinstance(p, dict) and p.get("id")]
    note = str(params.get("note") or "")
    answer = str(params.get("answer") or "")   # 봇이 물은 것에 요청자가 단 답글(다시 분석할 때만 온다)
    usage = Usage()
    warnings: list[str] = []

    progress("접수 분석")
    r = llm.generate(system=prompts.TRIAGE_SYSTEM, user=prompts.triage_user(req, note, answer),
                     schema=prompts.TRIAGE_SCHEMA, model=settings.model_triage, budget=settings.budget_triage_usd)
    usage.add(r)
    analysis = clean_analysis(r.data, req.get("content_hash"))
    if not analysis["summary_md"]:
        raise LlmError("분석 결과에 요약이 없습니다")

    similar = merge_similar(candidates, [])
    if candidates:
        progress(f"유사 문의 {len(candidates)}건 비교")
        try:
            rr = llm.generate(system=prompts.RERANK_SYSTEM, user=prompts.rerank_user(req, candidates),
                              schema=prompts.RERANK_SCHEMA, model=settings.model_rerank, budget=settings.budget_rerank_usd)
            usage.add(rr)
            similar = merge_similar(candidates, rr.data.get("top") or [])
        except LlmError as e:
            # 분석은 끝났으므로 버리지 않는다. 유사 문의는 키워드 후보만 남긴다
            warnings.append(f"유사 문의 재정렬 실패: {e}")

    progress("처리 방안")
    by_id = {c["id"]: c for c in candidates}
    picked = [{**s, "title": by_id[s["id"]].get("title") or ""} for s in sorted(similar, key=lambda s: s["rank"]) if s["rank"]]
    try:
        rs = llm.generate(system=prompts.RESOLVE_SYSTEM,
                          user=prompts.resolve_user(req, analysis, picked, note, playbooks=playbooks, answer=answer),
                          schema=prompts.RESOLVE_SCHEMA, model=settings.model_triage, budget=settings.budget_triage_usd)
        usage.add(rs)
        analysis.update(clean_resolve(rs.data, playbooks))
        if answer:
            analysis["ask_md"] = ""   # 한 번 물은 티켓에는 다시 묻지 않는다
        if not analysis["reply_md"]:
            warnings.append("답변 초안이 비어 있습니다")
    except LlmError as e:
        # 분석과 유사 문의는 끝났으므로 버리지 않는다. 처리 방안 없이 올린다
        warnings.append(f"처리 방안 실패: {e}")

    return Outcome(result={"analysis": analysis, "similar": similar}, usage=usage, warnings=warnings)
