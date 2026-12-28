"""Moodle Marketplace(marketplace.moodle.com) 플러그인 수집.

공개 HTML 만 읽는다. robots.txt 가 /api 를 막고 Crawl-delay 10 을 요구하므로 요청 사이를
market_delay 초(기본 10) 띄우고 /api 는 부르지 않는다.

 - 목록 `/?s=recently_published&p=N` : 신규 등록 순. 카드에 설치 사이트 수·최근 릴리스일이 있다.
 - 목록 `/?s=aggsites&p=N`           : 설치 사이트 수 순.
 - 상세 `/plugins/{component}`       : 최근 90일 다운로드, 분류, 설명, 수상 배지.
 - 등록일은 페이지에 없어서 download.moodle.org 의 pluglist(버전별 timecreated)에서 가장 이른
   버전 날짜를 쓴다. 오래된 플러그인이 옛 버전을 지우면 날짜가 늦게 잡히므로, 신규 여부는
   '신규 등록 순 목록에 나온 순서'와 함께 본다(절반 넘게 기간 밖인 쪽이 나오면 거기서 멈춘다).

좋아요(즐겨찾기) 수는 로그인한 본인 표시만 있고 공개 수치가 없어 수집하지 않는다.
"""

import logging
import re
import time
from dataclasses import asdict, dataclass, field
from datetime import UTC, datetime, timedelta
from html import unescape

from core.items import clip, html_to_text

logger = logging.getLogger(__name__)

SITE = "https://marketplace.moodle.com"
PLUGLIST = "https://download.moodle.org/api/1.3/pluglist.php"
DESC_CLIP = 2500

_CARD = re.compile(r'<article class="catalogue-plugin-card.*?</article>', re.DOTALL)
_SLUG = re.compile(r'href="/plugins/([a-z0-9_]+)"')
_INT = re.compile(r"\d[\d,]*")


@dataclass
class Plugin:
    component: str
    name: str = ""
    category: str = "new" # new(기간 내 신규 등록) | top(설치 수 상위)
    rank: int = 0 # 그 목록에서의 순서(1부터)
    price: str = ""
    versions: str = ""
    short_desc: str = ""
    released_at: str = "" # 최근 릴리스일(ISO)
    registered_at: str = "" # 가장 이른 버전 날짜(ISO). 등록일 추정
    installs: int | None = None
    downloads_90d: int | None = None
    plugin_type: str = ""
    maintainer: str = ""
    description: str = ""
    awards: list[str] = field(default_factory=list)
    detailed: bool = False # 상세 페이지까지 읽었는가

    @property
    def url(self) -> str:
        return f"{SITE}/plugins/{self.component}"

    def to_dict(self) -> dict:
        return asdict(self) | {"url": self.url}


def _text(html: str) -> str:
    return re.sub(r"\s+", " ", unescape(re.sub(r"<[^>]+>", " ", html))).strip()


def _num(s: str | None) -> int | None:
    m = _INT.search(s or "")
    return int(m.group(0).replace(",", "")) if m else None


def _date(s: str) -> str:
    """'27 Dec 2026' → ISO. 못 읽으면 빈 문자열."""
    try:
        return datetime.strptime(s.strip(), "%d %b %Y").replace(tzinfo=UTC).isoformat(
            timespec="seconds")
    except ValueError:
        return ""


def _first(pattern: str, html: str) -> str:
    m = re.search(pattern, html, re.DOTALL)
    return _text(m.group(1)) if m else ""


def parse_listing(html: str) -> list[Plugin]:
    """목록 한 쪽의 카드들. 위쪽 'Certified Integrations' 띠의 카드는 뺀다."""
    start = html.find('id="catalogue-results-heading"')
    body = html[start:] if start >= 0 else html
    out = []
    for card in _CARD.findall(body):
        slug = _SLUG.search(card)
        if not slug:
            continue
        out.append(Plugin(
            component=slug.group(1),
            name=_first(r'class="catalogue-plugin-card__link[^>]*>(.*?)</a>', card),
            price=_first(r'class="catalogue-plugin-card__price[^>]*>(.*?)</p>', card),
            short_desc=clip(_first(r'class="catalogue-plugin-card__description[^>]*>(.*?)</p>',
                                   card), 500),
            versions=_first(r"Moodle versions this plugin supports: </span>\s*<span>(.*?)</span>",
                            card).removeprefix("Moodle "),
            released_at=_date(_first(r"Latest release: </span>\s*<span>(.*?)</span>", card)),
            installs=_num(_first(r"installed on: </span>\s*<span>(.*?)</span>", card))))
    return out


def parse_detail(html: str, plugin: Plugin) -> Plugin:
    """상세 페이지 값을 plugin 에 채운다. 페이지에 없는 값은 목록에서 읽은 것을 그대로 둔다."""
    plugin.name = _first(r'<h1 id="plugin-title"[^>]*>(.*?)</h1>', html) or plugin.name
    plugin.maintainer = _first(r"<span>Maintained by</span>\s*<span>(.*?)</span>", html)
    # 유료는 상세의 가격 칸이 요금제 여러 줄이라 목록 카드의 한 줄 표기를 우선한다
    plugin.price = plugin.price or _first(r"Price option: </span>(.*?)</div>", html)
    plugin.versions = (_first(r">\s*Supports Moodle ([^<]+)<", html) or plugin.versions)
    plugin.released_at = _date(_first(r"Latest release: ([^<]+)<", html)) or plugin.released_at
    installs = _num(_first(r"Installations: ([^<]+)<", html))
    plugin.installs = installs if installs is not None else plugin.installs
    plugin.downloads_90d = _num(_first(r"Downloads \(last 90 days\): ([^<]+)<", html))
    plugin.plugin_type = _first(r'aria-label="Plugin type or category: ([^"]+)"', html)
    m = re.search(r'id="pdp-description-content">(.*?)<section class="mb-5"', html, re.DOTALL)
    if m:
        plugin.description = clip(html_to_text(m.group(1)), DESC_CLIP)
    # 'Early bird 4.5' 는 버전마다 하나씩 붙어 수십 개가 되고 지원 버전과 겹친다
    plugin.awards = [unescape(a) for a in
                     re.findall(r'<img class="award-image"[^>]*alt="([^"]+)"', html)
                     if not a.startswith("Early bird")]
    plugin.detailed = True
    return plugin


def first_release_dates(pluglist: dict) -> dict[str, datetime]:
    """component → 가장 이른 버전의 등록 시각."""
    out = {}
    for p in pluglist.get("plugins") or []:
        stamps = [int(v["timecreated"]) for v in p.get("versions") or [] if v.get("timecreated")]
        if p.get("component") and stamps:
            out[p["component"]] = datetime.fromtimestamp(min(stamps), tz=UTC)
    return out


class Crawler:
    """요청 사이를 delay 초 띄운다(사이트의 Crawl-delay)."""

    def __init__(self, http, delay: float, sleep=time.sleep):
        self.http, self.delay, self.sleep = http, delay, sleep
        self.requests = 0

    def page(self, path: str, params: dict | None = None) -> str:
        if self.requests and self.delay > 0:
            self.sleep(self.delay)
        self.requests += 1
        return self.http.get_text(SITE + path, params)


def collect_new(crawler: Crawler, firsts: dict[str, datetime], since: datetime,
                max_pages: int) -> list[Plugin]:
    """신규 등록 순 목록을 앞에서부터 읽어 since 이후에 등록된 것만 모은다."""
    out: list[Plugin] = []
    seen: set[str] = set()
    for page in range(1, max_pages + 1):
        cards = parse_listing(crawler.page("/", {"s": "recently_published", "p": page}))
        if not cards:
            break
        inside = 0
        for c in cards:
            first = firsts.get(c.component)
            if c.component in seen or (first is not None and first < since):
                continue
            seen.add(c.component)
            inside += 1
            c.category, c.rank = "new", len(out) + 1
            c.registered_at = first.isoformat(timespec="seconds") if first else ""
            out.append(c)
        if inside * 2 < len(cards):
            break
    return out


def collect_top(crawler: Crawler, firsts: dict[str, datetime], pages: int) -> list[Plugin]:
    out: list[Plugin] = []
    for page in range(1, pages + 1):
        cards = parse_listing(crawler.page("/", {"s": "aggsites", "p": page}))
        if not cards:
            break
        for c in cards:
            first = firsts.get(c.component)
            c.category, c.rank = "top", len(out) + 1
            c.registered_at = first.isoformat(timespec="seconds") if first else ""
            out.append(c)
    return out


def pick_for_detail(plugins: list[Plugin], known: dict[str, str], new_max: int,
                    top_max: int) -> list[Plugin]:
    """상세 페이지를 읽을 대상. known 은 component → 지난번 상세 수집 시각(ISO).

    신규는 아직 상세를 못 읽은 것부터(설치 수 많은 순, 같으면 최근 등록 순), 그다음 읽은 지
    오래된 것 순으로 new_max 개. 설치 상위는 순위대로 top_max 개.
    """
    new = [p for p in plugins if p.category == "new"]
    new.sort(key=lambda p: (known.get(p.component, ""), -(p.installs or 0), p.rank))
    top = sorted((p for p in plugins if p.category == "top"), key=lambda p: p.rank)
    return new[:new_max] + top[:top_max]


def collect(settings, http, known: dict[str, str] | None = None, *, now: datetime | None = None,
            sleep=time.sleep) -> tuple[list[Plugin], dict]:
    """(플러그인 목록, 통계). 상세를 못 읽은 플러그인도 목록 값만으로 돌려준다."""
    now = now or datetime.now(UTC)
    since = now - timedelta(days=settings.market_days)
    firsts = first_release_dates(http.get_json(PLUGLIST))
    crawler = Crawler(http, settings.market_delay, sleep)

    new = collect_new(crawler, firsts, since, settings.market_max_pages)
    new_names = {p.component for p in new}
    top = [p for p in collect_top(crawler, firsts, settings.market_top_pages)
           if p.component not in new_names]
    plugins = new + top

    failed = 0
    targets = pick_for_detail(plugins, known or {}, settings.market_detail_new,
                              settings.market_detail_top)
    for p in targets:
        try:
            parse_detail(crawler.page(f"/plugins/{p.component}"), p)
        except Exception:
            failed += 1
            logger.warning("[marketplace] 상세 수집 실패: %s", p.component, exc_info=True)
    stats = {"window_days": settings.market_days, "new": len(new), "top": len(top),
             "detailed": sum(1 for p in plugins if p.detailed), "detail_failed": failed,
             "requests": crawler.requests, "catalogue": len(firsts)}
    return plugins, stats
