"""moodle.com 뉴스. 사이트가 Next.js 로 바뀌며 RSS(/feed/)가 없어져 사이트맵으로 읽는다.

사이트맵에는 주소와 수정일(lastmod)만 있다. 수정일이 구간 시작 이후인 글만 열어 발행일
(article:published_time)·제목·설명을 읽고, 발행일이 구간 안인 글만 남긴다 — 예전 글을 고친 것은
새 소식이 아니다. 수정일은 발행일보다 늦을 수 없으므로 이 기준으로 구간 안의 글을 놓치지 않는다.
"""

import re
import xml.etree.ElementTree as ET
from html import unescape

import requests

from collectors.base import Context, Result
from core.items import Item, _parse_iso, clip, is_focus, iso

SITEMAP = "https://moodle.com/sitemaps/news.xml"
# 한 번에 여는 글 수 상한. 사이트 전체가 한꺼번에 다시 저장돼도 수백 건을 열지 않는다.
MAX_PAGES = 40

_NS = {"sm": "http://www.sitemaps.org/schemas/sitemap/0.9"}
_META = re.compile(r"<meta\s[^>]*>", re.IGNORECASE)
_ATTR = re.compile(r'([\w:-]+)\s*=\s*"([^"]*)"')


def _parse(s: str):
    try:
        return _parse_iso(s)
    except ValueError:
        return None


def page_meta(html: str) -> dict:
    """<meta property|name="..." content="..."> 를 사전으로. 같은 키는 먼저 나온 것을 쓴다."""
    out: dict[str, str] = {}
    for tag in _META.findall(html):
        attrs = {k.lower(): v for k, v in _ATTR.findall(tag)}
        key = attrs.get("property") or attrs.get("name")
        if key and "content" in attrs:
            out.setdefault(key.lower(), unescape(attrs["content"]).strip())
    return out


def collect(ctx: Context) -> Result:
    root = ET.fromstring(ctx.http.get_bytes(SITEMAP))  # noqa: S314 moodle.com 이 주는 사이트맵
    candidates = []
    total = 0
    for node in root.findall("sm:url", _NS):
        total += 1
        url = (node.findtext("sm:loc", "", _NS) or "").strip()
        mod = _parse(node.findtext("sm:lastmod", "", _NS) or "")
        if url and mod and mod >= ctx.since:
            candidates.append((mod, url))
    candidates.sort(reverse=True)
    skipped = max(0, len(candidates) - MAX_PAGES)

    items, errors = [], []
    for mod, url in candidates[:MAX_PAGES]:
        try:
            meta = page_meta(ctx.http.get_text(url))
        except requests.RequestException as e:
            errors.append(f"{url}: {type(e).__name__}")
            continue
        pub = _parse(meta.get("article:published_time", "")) or mod
        if pub < ctx.since or pub > ctx.until:
            continue
        title = (re.sub(r"\s+[-|]\s+Moodle$", "", meta.get("og:title", ""))
                 or url.rstrip("/").rsplit("/", 1)[-1])
        desc = meta.get("description") or meta.get("og:description", "")
        items.append(Item(
            source="moodlecom", kind="news", title=title, url=url,
            published_at=iso(pub), excerpt=clip(desc, 600),
            is_focus=is_focus(title, desc)))

    notes = []
    if errors:
        notes.append(f"글 {len(errors)}건을 열지 못함: " + ", ".join(errors[:5]))
    if skipped:
        notes.append(f"수정된 글이 많아 최근 {MAX_PAGES}건만 확인({skipped}건 건너뜀)")
    stats = {"sitemap_urls": total, "checked": min(len(candidates), MAX_PAGES),
             "in_period": len(items)}
    return Result("moodlecom", items, stats, note=" / ".join(notes))
