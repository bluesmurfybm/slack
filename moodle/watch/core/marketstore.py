"""Marketplace 주목 플러그인 저장. 플러그인당 1행(최신 값) + 날짜별 수치 + 실행 이력.

플러그인 행은 실행마다 덮어쓴다. 상세 페이지를 못 읽은 실행은 상세 컬럼(90일 다운로드·설명 등)을
건드리지 않고, 검토가 없는 실행은 이전 검토를 그대로 둔다. 수치는 moodle_market_stat 에 날짜별로
남겨 화면이 '기간 내 설치 증가'를 계산한다.
DDL 은 moodle/db.php::moodle_market_db 와 같다 — 컬럼을 바꾸면 두 곳을 같이 고칠 것.
"""

import json
from datetime import datetime

from core.store import _dt, _iso

DDL = [
    """
    CREATE TABLE IF NOT EXISTS `moodle_market_plugin` (
        `component`     VARCHAR(100) NOT NULL COMMENT 'frankenstyle 이름 예: mod_attendance',
        `name`          VARCHAR(300) NOT NULL DEFAULT '',
        `url`           VARCHAR(300) NOT NULL DEFAULT '',
        `category`      VARCHAR(8)   NOT NULL DEFAULT 'new' COMMENT 'new | top',
        `list_rank`     INT UNSIGNED NOT NULL DEFAULT 0,
        `plugin_type`   VARCHAR(100) NOT NULL DEFAULT '',
        `price`         VARCHAR(100) NOT NULL DEFAULT '',
        `versions`      VARCHAR(60)  NOT NULL DEFAULT '' COMMENT '지원 무들 버전 예: 4.5 ~ 5.3',
        `maintainer`    VARCHAR(200) NOT NULL DEFAULT '',
        `short_desc`    TEXT         NULL,
        `description`   TEXT         NULL,
        `awards_json`   TEXT         NULL,
        `registered_at` DATETIME     NULL COMMENT '가장 이른 버전 날짜(UTC). 등록일 추정',
        `released_at`   DATETIME     NULL COMMENT '최근 릴리스일(UTC)',
        `installs`      INT UNSIGNED NULL COMMENT '설치 사이트 수',
        `downloads_90d` INT UNSIGNED NULL COMMENT '최근 90일 다운로드',
        `detail_at`     DATETIME     NULL COMMENT '상세 페이지를 마지막으로 읽은 시각',
        `summary_ko`    TEXT         NULL COMMENT '검토: 무엇을 하는 플러그인인가',
        `watch`         VARCHAR(4)   NULL COMMENT '검토: 고 | 중 | 저',
        `reason`        TEXT         NULL COMMENT '검토: 코스모스 관점 이유',
        `tags`          VARCHAR(200) NOT NULL DEFAULT '',
        `reviewed_at`   DATETIME     NULL,
        `first_seen_at` DATETIME     NOT NULL,
        `updated_at`    DATETIME     NOT NULL,
        `last_run_id`   INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (`component`),
        KEY `ix_registered` (`registered_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    """,
    """
    CREATE TABLE IF NOT EXISTS `moodle_market_stat` (
        `component`     VARCHAR(100) NOT NULL,
        `captured_on`   DATE         NOT NULL,
        `installs`      INT UNSIGNED NULL,
        `downloads_90d` INT UNSIGNED NULL,
        PRIMARY KEY (`component`, `captured_on`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    """,
    """
    CREATE TABLE IF NOT EXISTS `moodle_market_run` (
        `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `ran_at`      DATETIME     NOT NULL,
        `window_days` INT UNSIGNED NOT NULL DEFAULT 30,
        `status`      VARCHAR(12)  NOT NULL COMMENT 'ok | partial | failed',
        `headline`    VARCHAR(300) NOT NULL DEFAULT '',
        `overview_md` MEDIUMTEXT   NULL,
        `stats_json`  TEXT         NULL,
        `model`       VARCHAR(80)  NOT NULL DEFAULT '',
        `note`        TEXT         NULL,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    """,
]

BASE_COLS = ["name", "url", "category", "list_rank", "price", "versions", "short_desc",
             "registered_at", "released_at", "installs", "updated_at", "last_run_id"]
DETAIL_COLS = ["plugin_type", "maintainer", "description", "awards_json", "downloads_90d",
               "detail_at"]
REVIEW_COLS = ["summary_ko", "watch", "reason", "tags", "reviewed_at"]


def ensure_schema(conn) -> None:
    with conn.cursor() as cur:
        for ddl in DDL:
            cur.execute(ddl)
    conn.commit()


def known_details(conn) -> dict[str, str]:
    """component → 상세를 마지막으로 읽은 시각(ISO). 아직 못 읽은 플러그인은 없다."""
    with conn.cursor() as cur:
        cur.execute("SELECT component, detail_at FROM moodle_market_plugin"
                    " WHERE detail_at IS NOT NULL")
        return {c: _iso(at) for c, at in cur.fetchall()}


def plugin_row(p, review: dict | None, ran_at: str, run_id: int) -> dict:
    """INSERT 에 쓸 컬럼 → 값. 상세·검토가 없으면 그 컬럼은 넣지 않는다(기존 값 유지)."""
    row = {"name": p.name[:300], "url": p.url, "category": p.category, "list_rank": p.rank,
           "price": p.price[:100], "versions": p.versions[:60], "short_desc": p.short_desc or None,
           "registered_at": _dt(p.registered_at), "released_at": _dt(p.released_at),
           "installs": p.installs, "updated_at": ran_at, "last_run_id": run_id}
    if p.detailed:
        row.update({"plugin_type": p.plugin_type[:100], "maintainer": p.maintainer[:200],
                    "description": p.description or None,
                    "awards_json": json.dumps(p.awards, ensure_ascii=False) if p.awards else None,
                    "downloads_90d": p.downloads_90d, "detail_at": ran_at})
    if review:
        row.update({"summary_ko": review["summary"], "watch": review["watch"],
                    "reason": review["reason"],
                    "tags": ", ".join(review.get("tags") or [])[:200], "reviewed_at": ran_at})
    return row


def save(conn, plugins: list, report: dict) -> int:
    """실행 1행 + 플러그인 upsert + 오늘 수치. report: ran_at(ISO)·window_days·status·headline·
    overview_md·stats·model·note·reviews(component → 검토). 실행 id 를 돌려준다."""
    ran_at = _dt(report["ran_at"])
    reviews = report.get("reviews") or {}
    with conn.cursor() as cur:
        cur.execute(
            "INSERT INTO moodle_market_run (ran_at, window_days, status, headline, overview_md,"
            " stats_json, model, note) VALUES (%s,%s,%s,%s,%s,%s,%s,%s)",
            (ran_at, report["window_days"], report["status"], report.get("headline", "")[:300],
             report.get("overview_md"), json.dumps(report.get("stats") or {}, ensure_ascii=False),
             report.get("model", "")[:80], report.get("note")))
        run_id = cur.lastrowid
        for p in plugins:
            row = plugin_row(p, reviews.get(p.component), ran_at, run_id)
            cols = ["component", "first_seen_at", *row]
            updates = ", ".join(f"`{c}`=VALUES(`{c}`)" for c in row)
            cur.execute(
                f"INSERT INTO moodle_market_plugin ({', '.join(f'`{c}`' for c in cols)})" # noqa: S608 상수 컬럼명
                f" VALUES ({', '.join(['%s'] * len(cols))}) ON DUPLICATE KEY UPDATE {updates}",
                (p.component, ran_at, *row.values()))
            cur.execute(
                "INSERT INTO moodle_market_stat (component, captured_on, installs, downloads_90d)"
                " VALUES (%s,%s,%s,%s) ON DUPLICATE KEY UPDATE installs=VALUES(installs),"
                " downloads_90d=COALESCE(VALUES(downloads_90d), downloads_90d)",
                (p.component, ran_at[:10], p.installs, p.downloads_90d))
    conn.commit()
    return run_id


def save_failed(conn, ran_at: datetime, window_days: int, note: str) -> None:
    with conn.cursor() as cur:
        cur.execute("INSERT INTO moodle_market_run (ran_at, window_days, status, note)"
                    " VALUES (%s,%s,'failed',%s)",
                    (_dt(ran_at.isoformat(timespec="seconds")), window_days, note[:2000]))
    conn.commit()
