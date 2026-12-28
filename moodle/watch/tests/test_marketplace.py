import json
from datetime import UTC, datetime

import market
import summarizer
from collectors import marketplace
from collectors.marketplace import Plugin
from conftest import FakeHttp, make_settings
from core import marketstore

NOW = datetime(2026, 12, 28, tzinfo=UTC)


def _card(slug, name, installs=None, released="27 Dec 2026", price="Free"):
    stat = "" if installs is None else (
        '<span class="visually-hidden">Sites this plugin is installed on: </span>'
        f"<span>{installs} installs</span>")
    return f"""<article class="catalogue-plugin-card w-100 card" data-item-id="1">
      <h3><a href="/plugins/{slug}" class="catalogue-plugin-card__link stretched-link"
             aria-label="x">{name}</a></h3>
      <p class="catalogue-plugin-card__price mb-0 lh-base">{price}</p>
      <p class="catalogue-plugin-card__description mb-0">{name} 설명 &amp; more</p>
      <span class="visually-hidden">Moodle versions this plugin supports: </span>
      <span>Moodle 4.5\u20135.3</span>
      <span class="visually-hidden">Latest release: </span>
      <span>{released}</span>{stat}</article>"""


def _listing(*cards):
    promo = _card("local_promo", "Certified strip card", 9)
    return (f'<section class="catalogue-cip">{promo}</section>'
            f'<h2 id="catalogue-results-heading">Results</h2>{"".join(cards)}')


DETAIL = """<h1 id="plugin-title" class="fs-1 mb-2">Login CAPTCHA</h1>
<span>Maintained by</span> <span> <a href="/user/1" class="text-muted">Jane Doe</a> </span>
<div class="fs-3"><span class="visually-hidden">Price option: </span>Free </div>
<span class="fw-normal text-muted small">Supports Moodle 4.3\u20135.3</span>
<span class="fw-normal text-muted small"> Latest release: 20 Dec 2026 </span>
<span class="fw-normal text-muted small"> Installations: 1,204 </span>
<span class="fw-normal text-muted small"> Downloads (last 90 days): 3,380 </span>
<a href="/?type=3" aria-label="Plugin type or category: Authentication">Authentication</a>
<div class="mb-6" id="pdp-description-content"><p>Adds a <strong>CAPTCHA</strong> to login.</p>
<script>bad()</script></div>
<section class="mb-5" aria-labelledby="pdp-contributors-title"></section>
<img class="award-image" src="/a.png" alt="Privacy friendly" aria-hidden="true" />
<img class="award-image" src="/b.png" alt="Early bird 4.5" aria-hidden="true" />"""


def _pluglist(**first_days):
    """component → 가장 이른 버전이 NOW 로부터 며칠 전인지."""
    return {"plugins": [
        {"component": c, "versions": [{"timecreated": str(int(NOW.timestamp()) - d * 86400)},
                                      {"timecreated": str(int(NOW.timestamp()) - 3600)}]}
        for c, d in first_days.items()]}


def test_listing_skips_certified_strip_and_reads_card_fields():
    cards = marketplace.parse_listing(_listing(_card("auth_captcha", "Login CAPTCHA", "1,204"),
                                               _card("local_paid", "Paid", None, price="US$5")))
    assert [c.component for c in cards] == ["auth_captcha", "local_paid"]
    c = cards[0]
    assert (c.name, c.price, c.versions, c.installs) == ("Login CAPTCHA", "Free", "4.5\u20135.3", 1204)
    assert c.released_at == "2026-12-27T00:00:00+00:00"
    assert c.short_desc == "Login CAPTCHA 설명 & more"
    assert cards[1].installs is None
    assert c.url == "https://marketplace.moodle.com/plugins/auth_captcha"


def test_detail_fills_numbers_and_keeps_listing_values_when_missing():
    p = marketplace.parse_detail(DETAIL, Plugin("auth_captcha", short_desc="짧은 설명"))
    assert (p.installs, p.downloads_90d) == (1204, 3380)
    assert (p.plugin_type, p.maintainer, p.versions) == ("Authentication", "Jane Doe", "4.3\u20135.3")
    assert p.description == "Adds a CAPTCHA to login."
    assert p.awards == ["Privacy friendly"]
    assert p.detailed
    kept = marketplace.parse_detail(DETAIL, Plugin("x_y", price="US$5", installs=7))
    assert kept.price == "US$5" # 목록 카드의 가격 표기를 우선한다
    kept = marketplace.parse_detail("<html></html>", Plugin("x_y", name="N", installs=7))
    assert (kept.name, kept.installs, kept.downloads_90d) == ("N", 7, None)


def test_collect_new_stops_where_the_listing_leaves_the_window():
    since = datetime(2026, 11, 28, tzinfo=UTC)
    firsts = marketplace.first_release_dates(
        _pluglist(mod_a=1, mod_b=5, mod_old=400, mod_c=10, mod_old2=500, mod_old3=600, mod_d=2))
    pages = {1: _listing(_card("mod_a", "A", 3), _card("mod_b", "B", 0), _card("mod_old", "Old")),
             2: _listing(_card("mod_c", "C"), _card("mod_old2", "O2"), _card("mod_old3", "O3")),
             3: _listing(_card("mod_d", "D"))}
    http = FakeHttp({marketplace.SITE + "/": lambda p: pages[p["p"]]})
    crawler = marketplace.Crawler(http, 10, sleep=lambda s: None)
    got = marketplace.collect_new(crawler, firsts, since, max_pages=5)
    # 2쪽은 절반 넘게 기간 밖이라 거기서 멈춘다 — 3쪽은 읽지 않는다
    assert [p.component for p in got] == ["mod_a", "mod_b", "mod_c"]
    assert [p.rank for p in got] == [1, 2, 3]
    assert got[0].registered_at.startswith("2026-12-27")
    assert crawler.requests == 2


def test_pick_for_detail_prefers_unread_then_oldest_read():
    plugins = [Plugin("a", rank=1, installs=0), Plugin("b", rank=2, installs=50),
               Plugin("c", rank=3, installs=9), Plugin("d", rank=4, installs=99),
               Plugin("t1", category="top", rank=1), Plugin("t2", category="top", rank=2)]
    known = {"d": "2026-12-21T00:00:00+00:00", "c": "2026-12-01T00:00:00+00:00"}
    picked = marketplace.pick_for_detail(plugins, known, new_max=3, top_max=1)
    assert [p.component for p in picked] == ["b", "a", "c", "t1"]


def test_crawler_waits_between_requests_only():
    waits = []
    crawler = marketplace.Crawler(FakeHttp({marketplace.SITE: "x"}), 10, sleep=waits.append)
    crawler.page("/")
    crawler.page("/plugins/a")
    assert waits == [10]


def test_review_parse_drops_unknown_grades():
    raw = json.dumps({"headline": "h", "overview_md": "### 이번 흐름", "reviews": [
        {"component": "auth_captcha", "summary": "s", "watch": "고", "reason": "r",
         "tags": ["보안", "로그인", "a", "b"]},
        {"component": "x", "summary": "s", "watch": "최고", "reason": "r", "tags": []}]})
    r = summarizer.parse_market(raw, "anthropic", "m")
    assert list(r.reviews) == ["auth_captcha"]
    assert r.reviews["auth_captcha"]["tags"] == ["보안", "로그인", "a"]


def test_digest_lists_only_detailed_plugins_by_downloads():
    plugins = [Plugin("a_low", name="Low", detailed=True, downloads_90d=5),
               Plugin("a_high", name="High", detailed=True, downloads_90d=900, description="본문"),
               Plugin("a_none", name="NoDetail"),
               Plugin("t_top", name="Top", category="top", detailed=True, installs=70000)]
    text = market.build_digest(plugins, {"window_days": 30, "new": 3, "top": 1})
    assert text.index("a_high") < text.index("a_low")
    assert "NoDetail" not in text
    assert "## 설치 수 상위 — 1개" in text
    assert "90일 다운로드: ?" in text


def test_plugin_row_leaves_detail_and_review_columns_alone_when_absent():
    bare = marketstore.plugin_row(Plugin("a", name="A", installs=1), None, "2026-12-28 00:00:00", 3)
    assert "downloads_90d" not in bare
    assert "watch" not in bare
    assert bare["last_run_id"] == 3
    full = marketstore.plugin_row(
        Plugin("a", detailed=True, downloads_90d=9, awards=["x"]),
        {"summary": "s", "watch": "중", "reason": "r", "tags": ["AI", "출결"]},
        "2026-12-28 00:00:00", 3)
    assert (full["downloads_90d"], full["watch"], full["tags"]) == (9, "중", "AI, 출결")
    assert full["awards_json"] == '["x"]'


class FakeCursor:
    def __init__(self, log):
        self.log, self.lastrowid = log, 7

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False

    def execute(self, sql, args=None):
        self.log.append((" ".join(sql.split()), args))

    def fetchall(self):
        return []


class FakeConn:
    def __init__(self, log=None):
        self.log, self.closed = [] if log is None else log, False

    def cursor(self):
        return FakeCursor(self.log)

    def commit(self):
        pass

    def close(self):
        self.closed = True


def test_run_collects_reviews_and_saves(tmp_path, monkeypatch):
    settings = make_settings(tmp_path, market_days=30, market_top_pages=1, market_detail_new=5,
                             market_detail_top=5)
    lists = {"recently_published": _listing(_card("auth_captcha", "Login CAPTCHA", 12)),
             "aggsites": _listing(_card("mod_big", "Big", "70,000"),
                                  _card("auth_captcha", "Login CAPTCHA", 12))}
    http = FakeHttp({
        marketplace.PLUGLIST: _pluglist(auth_captcha=3, mod_big=3000),
        marketplace.SITE + "/plugins/": DETAIL,
        marketplace.SITE + "/": lambda p: lists[p["s"]] if p["p"] == 1 else "",
    })
    review = summarizer.MarketReview("헤드라인", "### 이번 흐름", {
        "auth_captcha": {"summary": "s", "watch": "고", "reason": "r", "tags": ["보안"]}},
        "anthropic", "m")
    monkeypatch.setattr(summarizer, "review_market", lambda s, d: (review, ""))
    log, conns = [], []

    def factory(params):
        conns.append(FakeConn(log))
        return conns[-1]

    class Http(FakeHttp):
        def _find(self, url, params):
            # 수집하는 동안에는 열린 연결이 없어야 한다(화면의 CREATE TABLE 이 잠금에 걸린다)
            assert all(c.closed for c in conns)
            return super()._find(url, params)

    out = market.run(settings, conn_factory=factory, http=Http(http.routes), sleep=lambda s: None)
    conn = FakeConn(log)
    conn.closed = len(conns) == 2 and all(c.closed for c in conns)

    assert (out["status"], out["plugins"], out["reviewed"]) == ("ok", 2, 1)
    assert (out["new"], out["top"], out["detailed"]) == (1, 1, 2) # 신규에 있는 것은 상위에서 뺀다
    inserts = [(sql, args) for sql, args in conn.log if sql.startswith("INSERT INTO moodle_market_plugin")]
    assert [args[0] for _, args in inserts] == ["auth_captcha", "mod_big"]
    assert "`watch`" in inserts[0][0]
    assert "`watch`" not in inserts[1][0]
    assert conn.closed
    assert list((tmp_path / "var" / "snapshots").glob("market-*.json"))


def test_run_records_failure_when_site_is_down(tmp_path):
    settings = make_settings(tmp_path)

    class Down:
        def get_json(self, url, params=None, headers=None):
            raise ConnectionError("down")

    conn = FakeConn()
    out = market.run(settings, conn_factory=lambda params: conn, http=Down(), sleep=lambda s: None)
    assert out["status"] == "failed"
    assert any("'failed'" in sql for sql, _ in conn.log)
