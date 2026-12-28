"""운영 iWorks(포털) 주소. 사무실 중계에서 같이 도는 작업기들(csmspwcycle, slackai)이 .env 에 IWORKS_URL 을
적지 않았을 때 이 주소로 붙는다. **도메인이 바뀌면 여기 한 곳만 고친다** — 각 작업기의 .env 는 그대로 둔다.
(.env 의 IWORKS_URL 은 로컬 환경에서 시험할 때만 적는다)"""

DEFAULT_IWORKS_URL = "https://iworks.bizblue.co.kr"
