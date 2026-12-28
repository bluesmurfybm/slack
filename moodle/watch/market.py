"""Moodle Marketplace 주목 플러그인: 수집 → 검토(요약 모델) → 저장.

주간 배치(run_weekly.py) 가 리포트를 저장한 뒤 이어서 부르고, `run_weekly.py --market` 으로 따로
돌릴 수도 있다. 요청 간격이 10초라 한 번에 10분쯤 걸린다. 여기서 난 실패는 주간 리포트에 영향을
주지 않는다.
"""

import json
import logging
import time
from datetime import UTC, datetime

import notify
import summarizer
from collectors import marketplace
from collectors.marketplace import Plugin
from core import marketstore, store
from core.config import Settings
from core.http import Http
from core.items import clip
from core.snapshot import KST

logger = logging.getLogger(__name__)

DESC_CHARS = 1200
TOTAL_CHARS = 150_000


def _num(v: int | None) -> str:
    return "?" if v is None else str(v)


def build_digest(plugins: list[Plugin], stats: dict) -> str:
    """검토 모델에 넘길 글. 상세를 읽은 플러그인만 넣는다 — 이름만으로는 검토할 수 없다."""
    head = (f"기준: 최근 {stats.get('window_days')}일 안에 새로 등록된 플러그인"
            f" {stats.get('new')}개, 설치 수 상위 {stats.get('top')}개 가운데 상세를 읽은 것만"
            " 나열한다.")
    out = [head, ""]
    for cat, label in (("new", "신규 등록"), ("top", "설치 수 상위")):
        rows = [p for p in plugins if p.category == cat and p.detailed]
        rows.sort(key=lambda p: (-(p.downloads_90d or 0), -(p.installs or 0)))
        out.append(f"## {label} — {len(rows)}개")
        for p in rows:
            out.append(
                f"- component: {p.component} | 이름: {p.name} | 분류: {p.plugin_type or '?'}"
                f" | 가격: {p.price or '?'} | 지원: Moodle {p.versions or '?'}"
                f" | 설치 사이트: {_num(p.installs)} | 90일 다운로드: {_num(p.downloads_90d)}"
                f" | 등록(추정): {p.registered_at[:10] or '?'}"
                f" | 최근 릴리스: {p.released_at[:10] or '?'}"
                f" | 배지: {', '.join(p.awards) or '없음'} | <{p.url}>")
            body = clip(p.description or p.short_desc, DESC_CHARS).replace("\n", "\n    ")
            if body:
                out.append(f"    {body}")
        out.append("")
    return clip("\n".join(out), TOTAL_CHARS)


def _notify(settings: Settings, report: dict, plugins: list[Plugin]) -> None:
    picks = [p for p in plugins if report["reviews"].get(p.component, {}).get("watch") == "고"]
    picks.sort(key=lambda p: -(p.downloads_90d or 0))
    icon = ":white_check_mark:" if report["status"] == "ok" else ":warning:"
    lines = [f"{icon} *MoodleUp? 마켓플레이스 주목 플러그인* — {report['status']}"]
    if report.get("headline"):
        lines.append(f"> {report['headline']}")
    lines.extend(f"• <{p.url}|{p.name}> — 90일 다운로드 {_num(p.downloads_90d)},"
                 f" 설치 {_num(p.installs)}" for p in picks[:5])
    if report.get("note"):
        lines.append(f"• :small_red_triangle: {report['note'].splitlines()[0][:300]}")
    lines.append(f"• 보기: {settings.portal_url.rstrip('/')}/moodle/market.php")
    notify.send(settings, "\n".join(lines))


def _with_conn(conn_factory, settings: Settings, fn):
    conn = conn_factory(settings.db_params())
    try:
        return fn(conn)
    finally:
        conn.close()


def _known(conn) -> dict[str, str]:
    marketstore.ensure_schema(conn)
    return marketstore.known_details(conn)


def run(settings: Settings, *, dry_run: bool = False, conn_factory=None, http=None,
        sleep=time.sleep) -> dict:
    """DB 연결은 읽을 때와 쓸 때만 잠깐 연다. 수집이 10분 넘게 걸리는데 그동안 트랜잭션을 열어
    두면 화면(db.php)의 CREATE TABLE IF NOT EXISTS 가 메타데이터 잠금에 걸려 멈춘다."""
    conn_factory = conn_factory or store.connect
    now = datetime.now(UTC)
    known = {} if dry_run else _with_conn(conn_factory, settings, _known)
    try:
        plugins, stats = marketplace.collect(settings, http or Http(settings), known,
                                             now=now, sleep=sleep)
    except Exception as e:
        logger.exception("[marketplace] 수집 실패")
        note = f"{type(e).__name__}: {e}"
        if not dry_run:
            _with_conn(conn_factory, settings, lambda conn: marketstore.save_failed(
                conn, now, settings.market_days, note))
        return {"status": "failed", "note": note, "plugins": 0}
    logger.info("[marketplace] %s", json.dumps(stats, ensure_ascii=False))

    review, why = None, "검토할 플러그인이 없다"
    if any(p.detailed for p in plugins):
        review, why = summarizer.review_market(settings, build_digest(plugins, stats))
        if review is None:
            logger.warning("[marketplace] 검토 없음: %s", why)
    report = {
        "ran_at": now.isoformat(timespec="seconds"), "window_days": settings.market_days,
        "status": "ok" if review and not stats["detail_failed"] else "partial",
        "headline": review.headline if review else "",
        "overview_md": review.overview_md if review else None,
        "stats": stats, "model": f"{review.backend}:{review.model}" if review else "",
        "note": None if review else f"검토 없음: {why}",
        "reviews": review.reviews if review else {},
    }
    snap = settings.data_path / "snapshots"
    snap.mkdir(parents=True, exist_ok=True)
    (snap / f"market-{now.astimezone(KST):%Y-%m-%d}.json").write_text(
        json.dumps({"report": report, "plugins": [p.to_dict() for p in plugins]},
                   ensure_ascii=False, indent=1), encoding="utf-8")
    if not dry_run:
        report["id"] = _with_conn(conn_factory, settings,
                                  lambda conn: marketstore.save(conn, plugins, report))
    _notify(settings, report, plugins)
    return {"status": report["status"], "headline": report["headline"], "plugins": len(plugins),
            "reviewed": len(report["reviews"]), "model": report["model"], "note": report["note"],
            **stats}
