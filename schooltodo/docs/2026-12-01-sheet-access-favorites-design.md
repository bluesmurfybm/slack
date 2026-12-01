# TaskSheet 탭 공개 범위 · 즐겨찾기 설계

2026-12-01

## 왜

지금은 포털에 로그인한 사람이면 누구나 모든 탭을 보고 고친다. 보안 조치처럼 대학별 취약 여부가 드러나는 탭까지
전원에게 보여, 필요 이상으로 정보가 노출된다. 탭마다 볼 사람을 좁힐 수 있어야 한다.

즐겨찾기는 탭이 늘어도 자기가 보는 탭을 앞에 두려는 것이다.

## 목표

- 탭마다 `전체 공개` 와 `지정한 사람만` 을 고른다. 기존 탭과 새 탭의 기본은 `전체 공개`.
- 명단에 없는 사람에게 제한한 탭은 **없는 탭**이다. 탭 줄·보관함·링크 주소·CSV·모든 API 에서 404(`없는 시트입니다`).
- 사람마다 탭에 별표를 붙이고, 별표한 탭은 탭 줄 맨 앞에 모인다.

## 하지 않는 것

- 보기와 고치기를 나누지 않는다. 볼 수 있으면 고칠 수 있다.
- 팀·그룹 단위 지정은 없다. 사람(계정) 단위로만 고른다.
- 열(VPN·메모 등) 단위로 가리지 않는다. 탭 단위다.
- `tools/tasksheet.py` 에 공개 범위·즐겨찾기 명령을 더하지 않는다.

## 이렇게 되면 실패

- 화면에서만 가리고 API·링크로는 열리는 것.
- 제한한 탭이 목록의 개수·이름으로 새는 것.
- 명단의 사람이 모두 빠져 아무도 못 여는 탭이 생기는 것.
- 기존 탭이나 봇·스킬 호출이 배포만으로 달라지는 것(전체 공개 탭의 동작은 그대로여야 한다).

## 제약

- 운영 중이다. 스키마는 추가만 한다(`schooltodo_migrate` 의 "나중에 붙은 열" 방식).
- 모양은 지금과 같다 — `schooltodo_` 접두사 전역 함수, 라우트는 `['status','data']` 반환, 타입 힌트 없이 docblock.
- 봇·스킬(apply-svn-projects, bcve-2026-005 등)은 같은 API 를 개인/봇 토큰으로 부른다. 제한한 탭은 그 계정이
  명단에 있어야 보인다.
- 봇 계정(`bluecluster-bot`, 하나뿐)의 토큰은 `GET` 만 통과한다(`PORTAL_API_SCOPES`). 명단에 넣어도 봇은 조회만 하고,
  상태 갱신은 지금처럼 사람의 개인 토큰으로 한다 — 그 사람이 명단에 있어야 한다.
- 기존 탭은 만든 사람이 이름(`created_by`)으로만 남아 있어 계정 번호를 알 수 없다.

## 방법 비교

| 방법 | 내용 | 장단 |
|---|---|---|
| **A. 탭마다 명단 (선택)** | 탭별로 전체 공개/지정한 사람만 | 민감한 탭만 좁힌다. 봇도 명단에 넣어야 한다 |
| B. 모듈 전체 명단 | TaskSheet 입구에서 한 번 막는다 | 가장 단순하나 탭별로 다르게 못 준다 |
| C. 관리자 전용 표시 | 체크한 탭은 포털 관리자만 | 명단 관리가 없으나 관리자 아닌 담당자에게 못 보여 준다 |

A 를 골랐다. 좁힐 탭과 모두가 체크할 탭이 섞여 있어 탭 단위여야 한다.

## 정한 것 (사용자 확인)

- 만든 사람은 항상 명단에 든다.
- 명단에 있는 사람이면 누구나 명단을 고친다.
- 포털 관리자(`board_is_admin`)는 명단에 없어도 본다 — 잠긴 탭을 풀 사람이 늘 있게.
- 즐겨찾기는 본인에게만 적용되고 별표한 탭이 탭 줄 맨 앞에 온다.
- 명단·만든 사람·즐겨찾기는 계정 번호(portal_users.id)로 저장한다 — 이메일은 본인이 바꿀 수 있어 권한 키로 쓰지 않는다(최종 검토 반영).

## 설계

### 표

`schooltodo_sheets` 에 열 둘을 더한다.

- `visibility` VARCHAR(10) NOT NULL DEFAULT 'all' — `all` | `members`
- `created_uid` INT UNSIGNED NOT NULL DEFAULT 0 — 만든 사람 `portal_users.id`. 기존 탭은 0(모름)

새 표 둘.

- `schooltodo_sheet_viewers` (`sheet_id`, `user_id`, `added_by`, `added_at`), UNIQUE(`sheet_id`, `user_id`)
- `schooltodo_favorites` (`user_id`, `sheet_id`, `created_at`), UNIQUE(`user_id`, `sheet_id`)

탭을 지울 때 두 표의 그 탭 행도 지운다. `전체 공개` 로 되돌려도 명단 행은 남겨 두어 다시 좁힐 때 그대로 쓴다.

### 볼 수 있는지 판정

한 곳에서만 판정한다. `schooltodo_sheet_find` 가 `$ctx`(identity)를 받아, 볼 수 없으면 없는 탭과 똑같이
404 를 던진다. 탭 번호를 받는 모든 경로(상세·수정·삭제·cells·history·versions·status·favorite)가 이 함수를 거친다.
목록(`schooltodo_sheets_all`)은 볼 수 있는 탭만 준다.

지금 `$pdo` 만 받는 `schooltodo_sheets_all`·`schooltodo_sheet_rows`·`schooltodo_sheet_detail`·`schooltodo_sheet_by_version`
과 이를 부르는 `routes/sheets.php` 는 `$ctx` 를 받도록 시그니처를 함께 바꾼다. CSV 는 브라우저가 상세 응답으로 만들므로
따로 막을 것이 없다.

요청의 이메일을 소문자로 맞춰 계정을 찾는다 — identity 의 `email` 을 소문자로 만들고(`bluevegas/guard.php` 와 같이),
`viewers` 의 이메일도 소문자로 맞춰 `portal_users` 에서 찾아 계정 번호로 저장한다. 명단·만든 사람·즐겨찾기는 이메일이 아니라
계정 번호(`portal_users.id`)로 저장한다.

볼 수 있는 경우: `visibility = all` / 명단에 내 계정 번호 / `created_uid` 가 내 계정 번호 / 포털 관리자. 번호 0(identity 에 `id` 가
없음)은 `members` 탭을 통과하지 못한다.

identity 에 `id`(`portal_users.id`)와 `admin`(bool)을 더한다 — `schooltodo_session_identity` 에서 `board_is_admin` 으로 채우고, 테스트는
identity 를 직접 넣는다.

### API

| 호출 | 하는 일 |
|---|---|
| `GET /sheets`, `GET /sheets/{id}` | 응답에 `visibility`, `favorite`(bool) 추가. 상세에는 `viewers: [{email, name}]` 도 |
| `POST /sheets` | `visibility`, `viewers`(이메일 배열)를 받는다. 안 보내면 `all` |
| `PUT /sheets/{id}` | `visibility`, `viewers` 를 받는다. 보낸 것만 바꾼다 |
| `PUT /sheets/{id}/favorite` `{favorite: true/false}` | 내 별표 켜고 끄기 |
| `GET /members` | 명단 후보 — 포털 계정 전원 `[{email, name, bot}]` |

- `visibility` 는 `all`·`members` 가 아니면 422. `viewers` 의 이메일이 포털 계정에 없으면 422.
- `viewers` 를 저장하면 보낸 배열이 명단 전체가 된다(빠진 사람은 명단에서 빠진다).
- `visibility`·`viewers` 를 보낸 요청에서 저장한 결과가 `members` 이면(`viewers` 만 보낸 때도) 서버가 만든 사람(`created_uid` 가 0 보다 크면)과
  **저장하는 본인**을 명단에 넣는다. 이름·설명·보관·단계만 바꾸는 요청은 명단을 건드리지 않는다. 명단 밖 관리자가 저장해도 명단에 든다.
  기존 탭은 만든 사람 계정 번호가 없으므로 좁히는 사람이 그 자리를 맡는다. 자기 자신을 빼는 것은 다른 명단 사람이 한다.
- `/members` 는 `GET` 이라 `tasksheet.read` 범위로 열린다.

### 화면

- 탭 ⋮ 메뉴에 **공개 범위** 를 더한다. 누르면 창에서 `전체 공개`/`지정한 사람만` 을 고르고, 지정이면 계정 목록에서
  체크한다(이름 검색, 봇은 「봇」 표시). 새 할일 창에는 넣지 않는다 — 만든 뒤 ⋮ 에서 좁힌다.
- 봇은 대학별 미조치를 점검하는 데 쓰므로, 탭을 처음 `지정한 사람만` 으로 바꿀 때 창에서 봇 계정이 미리 체크되어 있다.
  빼려면 체크를 끈다(서버가 강제로 넣지는 않는다).
- 제한한 탭은 탭 이름 앞에 🔒, 보관함 목록에도 같다.
- 탭 이름 옆 ☆/★ 를 눌러 별표를 켜고 끈다. 별표한 탭이 먼저, 그 안에서는 지금 순서(id)대로.
- 따라가기(`sync.js`) 중에 보고 있던 탭이 404 가 되면(명단에서 빠짐) 첫 탭으로 옮기고 토스트로 알린다.
  지금 `api()`(`core.js`)는 상태 코드 없이 메시지만 던지고 `sync.js` 는 오류를 삼키므로, 404 를 구분하도록 고친다.

### 테스트

`tests/access_test.php`, `tests/favorite_test.php` 를 더한다. 지금 테스트 형식(각 테스트 안에 값 전부, 헬퍼 없음)을 따른다.

- `tests/Support/TestCase.php` 에 쓰는 열만 가진 `portal_users` 를 `schools` 와 같은 요령으로 만들고, 새 표 둘과 함께
  `setUp` 에서 비운다. `admin` 은 테스트가 identity 배열에 직접 적는다.
- 판정 조건마다: `all`, 명단, 만든 사람, 관리자, 명단 밖(404).
- 명단 밖 사람이 경로마다 404 를 받는지: 목록에서 빠짐, 상세, 수정, 삭제, cells, history, versions, status, favorite.
- `visibility`·`viewers` 검증 오류(422), 저장하는 본인·만든 사람 자동 포함, `all` 로 되돌린 뒤 명단 유지.
- 즐겨찾기: 켜기·끄기, 다른 사람에게 안 보임, 볼 수 없는 탭은 404, 탭 삭제 시 정리.

### 문서

`README.md` 의 구조·탭·API 절에 공개 범위와 즐겨찾기를 적고, 봇 계정을 명단에 넣어야 한다는 것을 적는다.

## 만드는 사람이 정할 것

- 함수·파일 나누기(예: `lib/access.php`), 창의 세부 배치와 문구.
- 같은 이름의 숨은 탭이 있을 때 새 탭 만들기가 409 로 이름 존재를 알리는 것은 그대로 둔다(`uq_title` 유지).

## 배포

`version` 개념 없음. 스키마는 첫 요청에서 `schooltodo_migrate` 가 더한다. 배포 직후 모든 탭은 `전체 공개` 다.
