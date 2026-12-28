# schooltodo (Coursemos TaskSheet · 대학 일괄 할일)

대학마다 하나씩 해야 하는 일(예: 취약점 조치)을 **탭**으로 만들고, 탭 안에서 대학별 조치 상태를 체크한다.
화면은 `schooltodo/index.php`, 포털 로그인한 사람은 전체 공개 탭을 누구나 보고 고친다. 지정한 사람만 보게 좁힌 탭은 명단에 든 사람(과 만든 사람·포털 관리자)만 본다.

## 구조
- **모양은 book·dti 와 같다** — `lib/`·`routes/` 에 `schooltodo_` 접두사 전역 함수, 라우트는 `['status','data']` 를
  돌려주고 출력은 `api.php` 한 곳.
- **대학 목록은 `schools`(EnvHub 와 같은 표)** 의 `active=1` 행이다. 따로 입력하지 않는다. 같은 이름에 버전이
  여럿이면 행도 여럿이다. **VPN** 열은 EnvHub 의 `school_access.vpn` 을 보여 주기만 한다(접속정보가 두 벌이면 합쳐서,
  표가 없으면 빈 값). 고치려면 EnvHub 에서 고친다. 대학 이름 뒤 괄호의 **학교 코드**(`code`)는 `school_access.repo` 의
  저장소 이름이고, 없으면 `schools.dev` 의 moodler.kr 앞머리다.
- **표는 다섯** — `schooltodo_sheets`(탭), `schooltodo_cells`(탭 × 대학의 상태·메모), `schooltodo_cell_history`(셀이
  바뀌기 전 상태·메모·갱신한 사람·시각), `schooltodo_sheet_viewers`(탭을 볼 수 있는 사람 명단, `user_id`),
  `schooltodo_favorites`(사람별 즐겨찾기 탭, `user_id`). 셀 행이 없는 대학은 `미조치` 이고, 탭을 만든 뒤에 등록된 대학(`schools.created_at` 이 탭의 `created_at` 보다 늦은 대학)만 `해당없음` 이다. 탭에는 `visibility`(`all`|`members`)와
  `created_uid`(만든 사람 `portal_users.id`, 모르면 0)가 있다. 명단·만든 사람·즐겨찾기는 계정 번호로 저장해 이메일을 바꿔도 유지된다.
- **이력** — 상태나 메모가 실제로 바뀔 때만 바뀌기 전 값을 남기고, 셀마다 최근 10건(`SCHOOLTODO_HISTORY_MAX`)만 둔다.
  같은 값을 다시 보내면 이력도 갱신 시각도 그대로다. 화면에서는 갱신 열을 누르면 보인다.
- **상태** — 기본 단계는 `미조치` → `진행중` → `개발반영` → `운영반영`, 그리고 `해당없음`. 탭마다 단계를 더할 수 있다(기본 단계는 빼거나 순서를 바꿀 수 없다).
  개발 주소·테스트 서버가 없는 대학은 `개발반영`을, 운영 주소가 없는 대학은 `운영반영`을 고르지 못한다.
  대학이 고를 수 있는 마지막 단계까지 가면 완료다. 진행률은 `완료 / (전체 − 해당없음)`.
- **탭** — 탭마다 ⋮ 메뉴에서 이름·설명 수정, 링크 복사, 공개 범위, 보관, 삭제를 한다. 탭 이름 옆 ☆/★ 로 즐겨찾기를 켜고 끈다. 보관한 탭은 탭 줄에서 빠지고
  머리의 **보관함** 에서 보고, 꺼내거나 지운다. 목록 API(`GET /sheets`)는 보관한 것을 빼고 주므로 봇·스킬(apply-svn-projects 등)에는
  끝난 할일이 보이지 않는다. 화면은 `all=1` 로 전부 받아 `archived_at` 으로 가른다.
- **공개 범위** — 탭마다 ⋮ 메뉴의 「공개 범위」 창에서 `전체 공개`(기본) 와 `지정한 사람만` 을 고른다. 제한한 탭은
  이름 앞에 🔒 가 붙는다. 탭을 볼 수 있는 경우는 넷이다 — `visibility` 가 `all` / 명단에 내 계정 번호 / `created_uid` 가
  내 계정 번호 / 포털 관리자. 그 밖의 사람에게는 없는 탭이라 목록·보관함·링크·모든 API 가 404(`없는 시트입니다`)다.
  보기와 고치기는 나누지 않는다. 처음 좁힐 때 창에서 봇 계정이 미리 체크되어 있다(서버가 강제로 넣지는 않는다).
  `지정한 사람만` 으로 저장하면 서버가 저장하는 본인과 만든 사람을 명단에 넣으므로 본인은 명단에서 뺄 수 없다.
  `viewers`(이메일 배열)를 보내면 그 배열이 명단 전체가 되고, `visibility`·`viewers` 를 보내지 않는 수정(이름·설명·보관·단계)은 명단을 바꾸지 않으며, `전체 공개` 로 되돌려도 명단은 남아 다시 좁힐 때 그대로 쓴다.
  탭을 지우면 명단도 지운다.
- **즐겨찾기** — 탭 이름 옆 ☆/★ 로 켜고 끈다. 사람마다 따로이고, 별표한 탭이 탭 줄 맨 앞에 온다(그 안에서는 만든 순서).
- **표** — 첫 정렬 기준이 버전이면 버전별로 나뉘고, 묶음 안에서는 다음 기준 순으로 보인다. 열 머리 ▾ 메뉴에서 정렬·거르기를 하고, 상태·메모 열 메뉴에서는 지금 보이는 대학을 일괄 변경한다.
  열 머리를 누르면 그 열로 오름차순 정렬하고, 다시 누르면 내림차순, 한 번 더 누르면 정렬에서 뺀다. 여러 열을 누르면 누른 순서대로 정렬 기준이 되고, 기준이 둘 이상이면 머리에 ▲1, ▼2 처럼 순번이 붙는다.
  기본 정렬은 버전이고, 기준이 다 빠지면 버전 정렬로 돌아간다. 상태만으로 정렬하려면 상태 열을 누른 뒤 버전 열을 두 번 눌러 뺀다.
  ▾ 메뉴에서도 기준을 넣거나 방향을 바꾸거나 뺄 수 있고, 「정렬 초기화」를 누르면 버전 정렬로 돌아간다. 정렬은 주소에 `sort=ver,-status` 처럼 남는다.
  **버전별 일괄 변경**(보기 줄 오른쪽)은 무들 버전을 여러 개 골라 그 버전 대학 전부의 상태를 바꾼다 — 거르기·숨김과 무관.
  버전 묶음 머리줄의 ▾ 도 그 버전 전부를 바꾸는 지름길이다. 해당 없는 버전(예: 3.2)을 통째로 `해당없음` 으로 돌릴 때 쓴다.
  `해당없음 숨기기`(기본 켬, 브라우저에 기억)가 켜져 있으면 해당없음 대학은 표에서 빠지고, 상태 거르기에서 해당없음을
  고르면 그때만 보인다. 일괄 변경은 보이는 대학만 대상이라 숨긴 해당없음은 건드리지 않는다.
- **대학별 보기** — 탭 줄 맨 앞 「🏫 대학별」 탭을 누르면 표 자리에 행이 대학, 열이 할일(탭)인 표가 나온다.
  칸은 그 대학의 상태를 상태 색으로 보인다. 메모가 있는 칸은 엑셀 메모처럼 오른쪽 위에 빨간 세모가 붙고, 칸에 마우스를 올리면 할일 이름과 메모가 뜬다.
  처음 열면 대학 이름 순이다. 열 머리(대학·버전·할일 열·「남은」)를 누르면 그 열로 오름차순 정렬하고, 다시 누르면 내림차순, 한 번 더 누르면 정렬에서 뺀다. 기준이 다 빠지면 대학 이름 순으로 돌아간다.
  여러 열을 누르면 누른 순서대로 정렬 기준이 되고, 기준이 둘 이상이면 머리에 ▲1, ▼2 처럼 순번이 붙는다.
  할일 열은 단계 순서(미조치 → … → 해당없음)로 정렬하고, 「남은」은 처음 누르면 많은 순, 다시 누르면 적은 순이다.
  할일 열 머리에는 할일 이름, 완료/대상, ↗ 단추가 있고, ↗ 를 누르면 그 탭으로 간다. 열 순서는 탭 줄과 같다(즐겨찾기 먼저).
  맨 끝 「남은」 열은 대학별 남은 할일 수(대상 − 완료)다. 이 화면에서는 페이지 폭 제한을 풀어 창 너비를 다 쓴다.
  머리 줄과 대학 열은 스크롤해도 남는다. 칸을 누르면 그 탭으로 옮겨 가고, 그 대학만 보이도록 버전 거르기와 검색어가 걸린다
  (그 칸이 해당없음이면 상태 거르기도 해당없음). 할일 탭 표의 대학 이름을 누르면 대학별 탭으로 와서 검색어에 그 대학 이름이 들어간다.
  이름·코드·버전으로 검색하고 「전체 / 남은 할일 있음 / 다 끝냄」 칩으로 거른다. 보관한 탭은 「보관한 할일 포함」(기본 끔)을 켜야 열과 개수에 들어가고,
  공개 범위 때문에 볼 수 없는 탭은 나오지도 세지도 않는다. 완료 기준은 위 "상태" 와 같다. 이 화면에서는 보기만 하고 고치지 않는다.
  자동 갱신을 켜 두면 이 화면도 30초마다 다시 받는다. 주소에 `view=schools` 가 남아, 그 주소를 열면 같은 화면이 나온다.
- **화면** — 상태는 고르는 즉시, 메모는 칸을 벗어나거나 Enter 를 누르면 저장된다. 단추는 역할별로 나뉜다 — 머리(엑셀(CSV) 내려받기·보관함·새 할일), 탭 줄 맨 앞(🏫 대학별),
  탭의 ⋮(수정·링크 복사·공개 범위·보관·삭제)·☆/★(즐겨찾기), 진행률 줄(갱신·자동), 보기 줄(검색·상태 거르기 | 해당없음 숨기기·버전별 일괄 변경).
- **따라가기** — `static/sync.js` 가 30초마다 탭 목록과 지금 탭의 행을 다시 받아 다른 사람(봇)이 바꾼 것만 다시 그린다.
  표 안의 칸을 편집 중이면 칸을 벗어날 때까지 미루고, 창이 숨겨지면 멈췄다가 다시 보이면 바로 한 번 받는다.
  `자동 갱신` 체크는 기본이 꺼져 있어 `지금 갱신` 단추로만 받고, 켜면 30초마다 받는다(브라우저에 기억).

## API
화면과 AI 도구가 같은 API 를 쓴다. 화면은 포털 로그인 세션으로, 도구는 **개인 API 토큰**으로 부른다
(아래 "개인 API 토큰"). 둘 다 같은 사람으로 처리되므로 같은 경로가 열리고, 갱신한 사람은 언제나 그 계정 이름으로 남는다.
제한한 탭은 그 계정이 명단에 있어야 보인다(위 "공개 범위").

| 호출 | 하는 일 |
|---|---|
| `GET api.php?p=/sheets` | 볼 수 있는 탭 목록과 상태별 대학 수(`visibility`, `favorite` 포함). 보관한 탭은 `&all=1` 일 때만 |
| `POST api.php?p=/sheets` `{title, description, visibility, viewers}` | 탭 만들기. 같은 이름이 있으면 409(내가 볼 수 없는 탭과 같은 이름이어도 409, 이름 바꾸기도 같다). `visibility`·`viewers` 를 안 보내면 `all` |
| `GET api.php?p=/sheets/{id}` | 탭 + 대학별 행 + `viewers: [{email, name}]`. `&status=미조치` 로 거른다 |
| `PUT api.php?p=/sheets/{id}` `{title, description, archived, visibility, viewers}` | 이름·설명·공개 범위·명단 수정. `archived: true/false` 로 보관·꺼내기(`archived_at` 에 시각) |
| `PUT api.php?p=/sheets/{id}/favorite` `{favorite: true/false}` | 내 즐겨찾기 켜고 끄기 |
| `GET api.php?p=/members` | 명단 후보 — 포털 계정 전원 `[{email, name, bot}]` |
| `PUT api.php?p=/sheets/{id}/cells` `{items: [...]}` | 대학별 상태·메모 채우기 |
| `GET api.php?p=/sheets/{id}/cells/{school_id}/history` | 그 대학 셀의 이전 값, 최근 것부터 |
| `GET api.php?p=/sheets/{id}/versions` | 버전별 대학 상태·갱신 날짜(키·상태는 영문 코드). `&ver=4.5`·`&status=todo` 로 거른다 |
| `PUT api.php?p=/sheets/{id}/status` `{items: [...]}` | 대학별 상태 변경(도구용, 상태는 영문 코드·한글 둘 다) |
| `DELETE api.php?p=/sheets/{id}` | 탭 삭제 |
| `GET api.php?p=/schools` | 대학 목록 `[{school_id, name, code, ver, vpn, total, done, excluded, target, sheets}]`. `sheets` 는 내가 볼 수 있는 탭마다 그 대학의 상태 `[{id, status, done, note}]`. 개수도 내가 볼 수 있는 탭만 센다. 보관한 탭은 `&all=1` 일 때만 |
| `GET api.php?p=/schools/{school_id}` | 대학 정보와 위와 같은 개수 + `sheets: [{id, title, visibility, archived_at, favorite, status, stages, done, note, updated_by, updated_at}]`. 보관한 탭은 `&all=1` 일 때만. 없거나 사용하지 않는 대학은 404 |

`items` 한 건은 `{school_id}` 또는 `{school, ver}` 로 대학을 가리키고 `status`·`note` 중 보낸 것만 바꾼다.
이름이 같은 대학이 여럿인데 `ver` 가 없으면 409, 한 건이라도 오류면 전부 저장하지 않고 `items[n]:` 으로 알려 준다.
`visibility` 는 `all`·`members` 가 아니면, `viewers`(이메일 배열)는 목록이 아니거나 없는 계정이 있으면 422(`viewers[n]: 없는 계정입니다`)다.
`PUT` 은 보낸 것만 바꾼다.

### 개인 API 토큰
도구·스크립트는 iWorks **마이페이지 → API 토큰**에서 받은 자기 토큰을 `Authorization: Bearer` 로 보낸다.
포털 공통 규칙(루트 `readme.md` 의 "개인 API 토큰")을 그대로 따르고, 이 모듈에 따로 두는 토큰은 없다.
봇·서버처럼 사람이 아닌 호출자는 봇 계정을 만들어 그 계정의 토큰을 쓴다.

봇 계정(`bluecluster-bot`, 하나뿐)의 토큰은 `GET` 만 통과한다(`PORTAL_API_SCOPES`). 제한한 탭은 봇을 명단에 넣어야
봇에게 보인다. 스킬이 상태를 바꾸는 호출(`PUT`)은 사람의 개인 토큰으로 나가므로, 그 사람도 명단에 있어야 한다.

```bash
curl -s -H "Authorization: Bearer $TOKEN" "https://<포털>/schooltodo/api.php?p=/sheets/1/versions"
curl -s -H "Authorization: Bearer $TOKEN" "https://<포털>/schooltodo/api.php?p=/sheets/1/versions&ver=4.5&status=todo"
```

응답 — 버전은 숫자 순(3.9 → 3.10 → 4.5), 버전이 빈 학교는 맨 뒤. `total`·`counts` 는 `status` 로 거르기 전 기준이다.
셀이 없는 대학은 `todo`, `updated_at`·`updated_by` 는 빈 값이다.

**키와 상태는 영문 코드다**(이 경로만 — 화면이 쓰는 다른 API 는 한글 그대로). 한글 이름은 `status_label` 에 있고,
`?status=` 는 영문 코드와 한글을 둘 다 받는다(`SCHOOLTODO_STATUS_CODES`).

| 코드 | 상태 |
|---|---|
| `todo` | 미조치 |
| `in_progress` | 진행중 |
| `dev_applied` | 개발반영 |
| `prod_applied` | 운영반영 |
| `not_applicable` | 해당없음 |

```json
{"id": 1, "title": "jQuery 3.5.1", "description": "", "archived_at": "", "total": 260,
 "counts": {"todo": 120, "in_progress": 10, "dev_applied": 5, "prod_applied": 100, "not_applicable": 25},
 "versions": [
   {"ver": "3.9", "total": 80, "counts": {"todo": 30, …},
    "schools": [{"school_id": 12, "name": "가대", "code": "gadae", "status": "prod_applied", "status_label": "운영반영",
                 "updated_at": "2026-11-20 10:00:00", "updated_by": "홍길동"}, …]}
 ]}
```

### 상태 변경 (`PUT /sheets/{id}/status`)
배포 스크립트가 조치 상태를 바꿀 때 쓴다. 개인 API 토큰으로 부른다.

`items` 한 건은 `/cells` 처럼 `{school_id}` 또는 `{school, ver}` 로 대학을 가리키고, **`status` 는 꼭 있어야 한다**
(영문 코드 `todo`·`in_progress`·`dev_applied`·`prod_applied`·`not_applicable` 또는 한글). `note` 는 보낼 때만 바꾼다.
갱신한 사람은 토큰 주인(또는 로그인한 사람)의 계정 이름이다. 본문의 `by` 는 받지 않는다.
한 건이라도 오류면 전부 저장하지 않고 `items[n]:` 으로 알려 주며, 이력은 화면에서 바꿀 때와 똑같이 남는다.

```bash
curl -s -X PUT -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  "https://<포털>/schooltodo/api.php?p=/sheets/1/status" \
  -d '{"items": [
        {"school_id": 12, "status": "prod_applied", "note": "3.5.1 반영"},
        {"school": "한림대", "ver": "3.5", "status": "dev_applied"}]}'
```

응답 — 바뀐(또는 보낸) 대학만, 상태는 영문 코드.
```json
{"updated": 2,
 "schools": [{"school_id": 12, "name": "가대", "ver": "3.9", "code": "gadae", "status": "prod_applied",
              "status_label": "운영반영", "note": "3.5.1 반영", "updated_at": "2026-11-24 10:00:00", "updated_by": "홍길동"}, …]}
```

`tools/tasksheet.py` 가 호출을 묶어 둔 명령이다. 토큰은 환경변수 `IWORKS_API_TOKEN`(마이페이지 → API 토큰),
포털 주소는 `IWORKS_URL`(기본 `https://iworks.bizblue.co.kr`)이다. 시트는 번호나 이름으로 가리킨다.

```bash
python3 schooltodo/tools/tasksheet.py sheets            # --all 이면 보관한 시트도
python3 schooltodo/tools/tasksheet.py create "jQuery 3.5.1" --description "전 대학 반영"
python3 schooltodo/tools/tasksheet.py rows "jQuery 3.5.1" --status 미조치
python3 schooltodo/tools/tasksheet.py fill "jQuery 3.5.1" --school 한림대 --ver 3.5 --status 운영반영 --note "3.5.1 반영"
python3 schooltodo/tools/tasksheet.py archive "jQuery 3.5.1"     # unarchive 로 꺼낸다
```

## 워커
TaskSheet 는 값만 저장하고, 외부 시트 기록·슬랙 알림·다른 탭 갱신 같은 뒷일은 워커가 한다. 워커는 `workers/` 의 Python 스크립트이고
`workers/workers.json` 에 등록한다. 화면에서 바꾸든 API 로 바꾸든 칸이 실제로 바뀌면 같은 트랜잭션에서 `schooltodo_worker_jobs` 에 일감이 쌓인다.

```json
[
  {"name": "sec2_report", "script": "sec2_report.py", "on": {"sheets": ["secpatch-2026-002-a"], "status": "운영반영"}},
  {"name": "security_requests", "script": "security_requests.py", "every_minutes": 10}
]
```

- `on` — `sheets`(탭 이름) 의 칸이 바뀌면 부른다. `status` 를 적으면 그 상태가 아니던 칸이 그 상태가 될 때만, 빼면 상태·메모가 바뀔 때마다.
- `every_minutes` — 그 간격으로 부른다. `on` 과 같이 적어도 된다.

**입력(stdin, JSON)** — `trigger` 는 `change` 또는 `schedule`. `change` 일 때만 `change` 가 있다.
```json
{"trigger": "change",
 "change": {"sheet_id": 3, "sheet": "secpatch-2026-002-a",
            "school": {"school_id": 12, "name": "가대", "ver": "3.9", "dev": "…", "ops": "…"},
            "old_status": "개발반영", "old_note": "", "status": "운영반영", "note": "", "by": "홍길동", "at": "2026-12-07 10:00:00"},
 "api": {"url": "https://<포털>/schooltodo/api.php", "token": "stw_…"}}
```

**API** — 워커는 `api.token` 을 `Authorization: Bearer` 로 보내 위 "API" 의 모든 경로를 부른다. 제한한 탭도 보이고, 탭 만들기·수정·삭제도 된다.
토큰은 그 실행에만 쓰는 것으로 워커 제한 시간이 지나면 만료된다. 워커가 바꾼 칸은 `worker:<name>` 이름으로 이력에 남고,
그 변경이 다른 워커의 일감이 된다(자기 변경은 자기를 다시 부르지 않는다). 즐겨찾기처럼 계정에 묶인 경로는 계정이 없어 401 이다.

종료코드가 0 이 아니면 실패다. 실패한 일감은 다음 실행 때 다시 돌고, 5번(`SCHOOLTODO_WORKER_ATTEMPTS_MAX`) 실패하면
`failed` 로 멈추며 stderr 가 `error` 에 남는다. 같은 일감으로 두 번 불릴 수 있으므로 워커는 몇 번 돌아도 결과가 같아야 한다.
워커 하나는 120초(`SCHOOLTODO_WORKER_TIMEOUT_S`)를 넘기면 끊긴다. 끝난 일감은 30일 뒤 지운다.

**실행기** — cron 이 1분마다 부른다. 앞 실행이 안 끝났으면 건너뛴다.
```
* * * * *  /usr/bin/php <포털 루트>/schooltodo/cron/run_workers.php >> /var/log/schooltodo_workers.log 2>&1
```
루트 `config.php` 에 적는 값(둘 다 선택) — `schooltodo_python`(기본 `workers/venv/bin/python`), `schooltodo_api_url`(워커에게 알려 줄 API 주소,
기본 `https://iworks.bizblue.co.kr/schooltodo/api.php`).

## 포털 등록
`core/worksystems.json`(`key: schooltodo`), `styles/icons/schooltodo.svg` → `python dev/gen_favicons.py`.

## 테스트
`docker exec -u 1000:1000 -w /var/www/repos/slack php83 php vendor/bin/phpunit --testsuite schooltodo`
— `slackapi_test` 의 `schooltodo_*`·`schools` 를 매번 비운다(`SCHOOLTODO_TEST_DB` 로 바꾼다).
