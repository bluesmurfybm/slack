# csmspwcycle (Coursemos PwdCycle)

대학 LMS(Coursemos/Moodle) 사이트의 **관리자 비밀번호를 주기적으로 바꾸고**, 회차별 결과를 한 화면에서 본다.
손으로 돌리던 도구(`admin_rename`, 2026-11)의 웹 로그인·변경 코드를 옮겨 포털 메뉴로 만든 것이다.

| 환경 | 하는 일 |
|---|---|
| 테스트 서버 | 비밀번호만 변경 |
| 운영 서버 | 비밀번호 변경 + 아이디가 `admin` 이면 `csmsathena` 로 변경 |

- 바뀐 아이디·비밀번호는 곧바로 iWorks(EnvHub)의 `school_access` 에 쓴다(`login_dev`, `login_ops`, `login_ops_id`). EnvHub 화면과 csmspwdlog 봇이 새 값을 본다.
- 비밀번호 값은 이 화면 어디에도 보이지 않는다. 로그·보고에도 남기지 않는다.
- 로그인한 사람 누구나 설정·실행·다시 시도를 할 수 있다(schooltodo 와 같음).
- 자동 변경은 **꺼진 채**로 시작한다. 아래 "처음 켤 때" 순서를 따른다.

## 구조

```
포털(GCP)  csmspwcycle/                          사무실  envlogd.py 프로세스 (office_relay 가 띄움)
  index.php + static/*.js   화면                   └ 스레드: worker/pwc_worker.py  60초마다 포털에 물어봄
  api.php?p=/...            화면·작업기 API                   worker/pwc_site.py    대학 사이트 웹 로그인·변경
        │                                                │
        └── /worker/poll · /worker/claim · /worker/report ◄─┘  (HTTPS + 개인 API 토큰)
  schools / school_access (읽기·계정 저장) · csmspwcycle_* (설정·이력)
```

- **크론이 없다.** 일정(자동 여부·주기·다음 실행일)은 포털 DB 가 갖고, 사무실의 작업기가 60초마다 `poll` 을 부른다.
  다음 실행일이 지났으면 그때 포털이 자동 회차를 만든다. 작업기가 며칠 꺼져 있었으면 다시 뜬 순간 밀린 회차를 시작하고,
  다음 실행일은 원래 예정일에서 주기만큼 뒤로 잡는다.
- **작업기는 사무실에서 돈다.** 대학 사이트는 사무실 IP 에서만 열리는 곳이 많다. 따로 띄우는 프로세스는 없고,
  envlog 사무실 중계(`envlog/daemon/office_relay.sh` / `.bat`)가 띄우는 엔진 `envlogd.py` 안에서 스레드로 같이 돈다.
- **비밀번호 생성·암호화·저장은 포털(PHP)이 한다.** 암호화 키와 `access_enc()` 가 PHP 쪽에 있다. 작업기는 "현재 계정 + 새 비밀번호"를
  받아 사이트에서 바꾸고 결과만 보고한다.

| 파일 | 역할 |
|---|---|
| `db.php` | 상수(상태·실패 사유), 표 생성(요청마다 `CREATE TABLE IF NOT EXISTS`) |
| `lib/settings.php` | 설정, 주기 판정(`pwc_due`), 변경 제외 대학 |
| `lib/runs.php` | 회차 생성·목록·대학별 행, 다시 시도·취소·보관·삭제, 멈춘 줄 정리 |
| `lib/password.php` | 새 비밀번호 규칙 |
| `lib/access_save.php` | `school_access` 계정 읽기·쓰기 |
| `lib/worker.php` | 작업기 API: `poll` / `claim` / `report` |
| `worker/pwc_worker.py` | 작업기. 엔진이 `start_in_thread()` 를 부른다 |
| `worker/pwc_site.py` | 사이트 세션(`Site`): 로그인, 비밀번호·아이디 변경, 로그인 예외 처리 |

## 작업기 설치 (사무실 중계 PC/서버)

1. 저장소를 받아 둔 곳에서 `csmspwcycle/worker/.env.example` 을 `.env` 로 복사해 채운다.
   - `IWORKS_URL`: 비워 둔다(운영 포털 주소는 `envlog/daemon/iworks_url.py` 한 곳에 있다. 로컬 시험 때만 적는다). `IWORKS_TOKEN`: 포털 마이페이지의 개인 API 토큰(HTTPS 에서만 통한다).
   - 포털 주소가 http 뿐이면 `IWORKS_EMAIL` / `IWORKS_PASSWORD` 로 세션 로그인한다.
2. 점검: `python csmspwcycle/worker/pwc_worker.py --selftest` → "포털 연결 정상".
3. envlog 사무실 중계를 다시 띄운다(`office_relay.sh` 또는 `office_relay.bat`, systemd 면 `systemctl restart envlog-relay`).
   시작할 때 "비밀번호 정기 변경 작업기를 같이 돌립니다" 가 찍히고, 포털 화면 오른쪽 위가 **작업기 정상**으로 바뀐다.

- `.env` 가 없으면 작업기는 켜지지 않고 엔진은 지금처럼 돈다. 포털 서버에는 `.env` 를 두지 않는다.
- 표준 라이브러리만 쓴다(envlog venv 의 파이썬으로 그대로 돈다).
- 로그: `csmspwcycle/worker/var/worker.log` (1MB 회전). 비밀번호는 쓰지 않는다.
- `worker/` 는 웹에서 열리면 안 된다. Apache 는 `worker/.htaccess` 가 막고, nginx 는 `location ^~ /csmspwcycle/worker/ { deny all; }`.
- **엔진을 다시 띄우면 진행 중이던 변경도 멈춘다.** 멈춘 줄은 30분 뒤 "작업기 중단"으로 남고(새 비밀번호는 보관), 다시 시도로 이어 간다.
- 단독 실행(점검용): `--once` 한 바퀴, `--once --fake ok` 는 사이트에 접속하지 않고 결과만 흉내 낸다.
  **`--fake` 도 포털의 `school_access` 에는 실제로 쓴다** — 운영 포털을 가리킨 채 쓰지 않는다.

## 처음 켤 때

1. **사전 점검**: `지금 실행` → 종류 `사전 점검`. EnvHub 계정으로 로그인해 비밀번호·아이디 변경 화면이 열리는지만 본다.
   저장 요청은 보내지 않고 새 비밀번호도 만들지 않는다. 결과는 노란 탭에 `변경 가능` / `변경 불가`(사유)로 나온다.
2. 점검 탭의 **변경 가능한 곳 실제 변경**, 또는 `지금 실행` → `실제 변경` 으로 대학 몇 곳만 골라 돌려 본다. 테스트 → 운영 순으로 넓힌다.
3. 문제없으면 `설정` 에서 **자동 변경**을 켠다. 다음 실행일은 오늘 + 주기로 잡힌다(켜자마자 전체가 바뀌지 않는다). 날짜는 고칠 수 있다.

사전 점검도 로그인을 한 번 하므로 사이트에 관리자 로그인 기록이 남고, EnvHub 비밀번호가 틀렸으면 실패 횟수가 1 늘어난다.
`csmsathena` 계정이 이미 따로 있는지는 저장해 봐야 알 수 있어 점검에서 걸러지지 않는다.

## 화면

- **탭 = 회차**(최신이 앞). 자동 `2026-11-27 자동`, 수동 `11/27 14:00 수동`, 사전 점검은 노란 탭.
- **한 시트에 테스트·운영을 같이** 둔다. 열: 대학 · 버전 · 테스트 · 운영 · 운영 아이디 · 사유 · 처리 시각. 버전별로 묶는다.
- 상태: `대기` `진행 중` `완료` `실패` `제외`(설정에서 뺀 대학) `서버 없음`(주소 없음·운영과 같은 사이트) `대상 없음`.
- **대상 없음**: 그 회차에 줄이 없는 대학 — 회차 뒤에 추가된 대학, 수동 실행에서 고르지 않은 대학. `대상 없음 제외`(기본 체크)로 감춘다.
- 실패한 줄은 사유 옆 ↻ 로 한 줄씩, 또는 `실패 N곳 다시 시도` 로 한꺼번에 다시 시도한다. **자동 재시도는 없다**(계정 잠금 방지).
- **보관·삭제**(끝난 회차만): `보관`은 탭에서 빼 탭 줄 오른쪽 끝 `보관함`으로 옮긴다. 기록은 그대로이고 `보관 해제`로 되돌린다. `삭제`는 회차와 결과를 지우며 되돌릴 수 없다. 사이트에 들어갔을 수 있는 새 비밀번호가 EnvHub 에 저장되지 않은 줄이 남은 회차는 삭제되지 않는다(그 값이 이 회차에만 있다) — 다시 시도로 마무리하거나 보관한다.
- `설정`: 자동 변경 스위치, 주기(개월), 다음 실행일, 변경 제외 대학(검색 + 버전별 묶음 체크 + 사유).

## 변경 순서와 안전장치

한 줄(대학 × 계정 × 환경)의 처리:

1. `claim` 때 포털이 새 비밀번호를 만들어 `csmspwcycle_items.pending_pw` 에 **암호문으로 먼저 적는다**. 응답을 못 받고 끊겨도 잃지 않는다.
2. 작업기가 로그인 → `/login/change_password.php` 로 변경 → 새 비밀번호로 로그인되는지 확인.
3. `password_changed` 보고 → 포털이 `school_access` 에 쓰고 다시 읽어 확인한 뒤 `pending_pw` 를 지운다.
4. 운영이고 로그인된 아이디가 `admin` 이면 `/user/editadvanced.php` 로 아이디 변경 → `csmsathena` 로 로그인 확인 → `username_changed` 보고 → `login_ops_id` 저장.

- 새 비밀번호: `Csms` + 저장소 프로젝트명 앞 영문 3자(없으면 사이트 주소 앞 3자) + 무작위 12자(대·소·숫자 각 1자 이상, `!@#%^*` 2자 이상). 모두 19자.
- 로그인은 아이디마다 한 번만 시도한다. EnvHub 아이디 칸이 비었으면 테스트는 `csmsdev`·`admin`·`csmsathena`, 운영은 `admin`·`csmsathena` 순.
- 로그인 화면이 정해진 뒤 응답이 다른 호스트로 넘어가면 멈춘다. 비밀번호·아이디 저장 요청은 다시 보내지 않는다.
- 비밀번호는 바뀌었는데 아이디 변경만 실패하면 `실패` + "비밀번호는 변경됨". 다시 시도하면 아이디만 한다.
- 변경 뒤 확인이 안 되면(`pw_unverified`) 새 비밀번호를 남겨 둔다. 다시 시도 때 현재 값 → 새 값 순으로 한 번씩 로그인해 본다.
- 같은 대학의 테스트·운영은 동시에 하지 않는다. 같은 계정을 접속 정보 두 줄에 적어 둔 대학은 한 번만 바꾸고 두 줄을 같이 고친다.

### 실패 사유

| 코드 | 뜻 | 조치 |
|---|---|---|
| `unreachable` | 접속 불가(응답 없음, 연결 거부, 도메인 없음) | 시간을 두고 다시 시도. VPN 이 필요한 곳은 수동 |
| `login_form` | 로그인 화면이 404·503 | 사이트 확인 |
| `redirected` | 로그인 화면이 다른 주소(통합로그인)로 넘어감 | EnvHub 주소를 일반 로그인 주소로 |
| `login_failed` | 아이디·비밀번호가 다르거나 로그인 화면이 표준이 아님 | EnvHub 값 확인 후 다시 시도 |
| `extra_confirm` | 관리자 추가 확인 화면(`local/ubadminaccesscontrol`) | 자동 처리 불가 — 수동 변경 |
| `no_password` / `multi_account` | EnvHub 비밀번호가 없음 / 여러 줄 | EnvHub 정리 |
| `pw_form` / `pw_rejected` | 변경 화면 없음 / 사이트가 거부(문구 포함) | 사이트 정책 확인 |
| `pw_unverified` | 변경 요청 뒤 어느 비밀번호로도 로그인 안 됨 | 사이트에서 직접 확인 후 다시 시도 |
| `id_form` / `id_exists` / `id_rejected` | 수정 화면 없음 / `csmsathena` 가 이미 있음 / 저장 거부 | 수동 변경 |
| `save_failed` | 사이트는 바뀌었는데 EnvHub 저장 실패 | 다시 시도(저장부터 한다) |
| `worker_lost` | 처리 중 작업기가 멈춤 | 사이트 로그인 확인 후 다시 시도 |

로그인 화면이 사이트마다 달라 넣은 예외 처리(주소 끝 파일명, `/login.php`, https 전환, 통합로그인 버튼, 숨은 칸, 대학 선택 칸,
Referer, 만료 인증서, 오래된 TLS, 통신사 DNS 보완, 잠긴 아이디 칸)는 모두 `worker/pwc_site.py` 의 `Site` 에 주석과 함께 있다.
아직 처리하지 못하는 형태: `local/manager/` 로그인 화면(삼성DS), 관리자 추가 확인 화면.

## 표

| 표 | 내용 |
|---|---|
| `csmspwcycle_settings` | `k`/`v`(JSON): `enabled`, `interval_months`, `next_run_at`, `worker_seen_at`, `worker_host` |
| `csmspwcycle_exclude` | 변경 제외 대학(`school_id`, `reason`). 처음 한 번 K-MOOC·SaaS Run 을 넣는다 |
| `csmspwcycle_runs` | 회차(`kind` auto·manual·check, `env`, `title`, `finished_at`) |
| `csmspwcycle_items` | 회차 × 대학 × 접속 정보 × 환경 한 줄: `status`, `reason_code`, `reason`, `id_before`, `id_after`, `pw_done`, `pending_pw`(암호문), `attempt` |

## 시험

```bash
php vendor/bin/phpunit --testsuite csmspwcycle     # slackapi_test DB (CSMSPWCYCLE_TEST_DB 로 바꿀 수 있다)
```
