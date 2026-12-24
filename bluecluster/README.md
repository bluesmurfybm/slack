# ClusterAgent (test)

사무실 PC(노드)들이 Claude 작업을 나눠 처리하도록 작업을 모으고 나눠 주는 iWorks 모듈이다. 설계 아이디어는 blue-cluster 저장소의 `docs/2026-11-26-blue-cluster-design.md`, 노드와 주고받는 규약은 같은 저장소의 `docs/iworks-api.md` 를 따른다.

## 화면

- 작업 목록(`index.php`): 진행 중·완료 탭. 완료 탭에는 끝난 작업(`done`)과 실패·취소된 작업(`failed`)이 함께 나온다. 옛 주소 `?tab=done` 도 완료 탭이다.
- 작업 상세(`view.php`): 태스크와 시도, 리더, 리스. 실패한 작업은 상태 "실패"와 실패 이유를 보여 준다. 등록한 사람과 포털 관리자에게는 "봇 API 기록"(그 작업의 봇 임시 토큰으로 온 요청 최근 200줄: 시각, 메서드, 경로, 묶음, 결과 `허용`/`묶음 없음`/`만료`)도 보인다. 경로에 든 `iwk_` 토큰은 가려 보인다. `peer_key`·봇 임시 토큰 값은 어느 화면에도 나오지 않는다.
- 작업 취소(`cancel.php`, POST 전용): 상세 화면의 "작업 취소" 버튼. 진행 중인 작업을 등록한 사람과 포털 관리자만 보이고, 누르면 작업이 `failed`, 이유 "취소됨" 이 된다. 노드 API 로는 취소할 수 없다.
- 다시 시도(`retry.php`, POST 전용): 실패한 작업의 상세 화면에 "실패한 태스크 다시 시도" 버튼이 등록한 사람과 포털 관리자에게 보인다. 누르면 작업이 다시 `open` 이 되고, 끝난 태스크는 그대로 둔 채 끝나지 않은 태스크만 다시 배정된다. 그 태스크의 지난 `lost` 시도는 `closed_by` 가 `(재시도)` 로 채워져 3번 실패 횟수에서 빠진다.
- 작업 등록(`edit.php`)
- PC 목록(`nodes.php`): 살아 있는 PC(마지막 신호 30초 안), 3초마다 새로 고침. 주소가 빈 PC(태스크를 받지 않는 대기 노드)는 주소 칸에 "대기" 로 나온다.
- 내려받기(`download.php?attempt=&kind=`): 시도의 결과·패치·로그 원본

## API

- `api.php?p=/jobs`, `p=/jobs/open`, `p=/jobs/{id}/claim` 처럼 `p` 로 경로를 준다. 경로 목록은 `api.php` 머리 주석과 `apidocs/openapi.php` 에 있다.
- 작업 결과는 `GET p=/jobs/{id}/result` 로 한 번에 받는다. 리더 요약(`summary`)과 태스크별 결과(`pieces[].result`)를 준다. 상세 화면처럼 로그인한 직원이면 누구나 볼 수 있다.
- 인증은 마이페이지의 개인 API 토큰을 `Authorization: Bearer <토큰>` 으로 보낸다. HTTPS 전용이다.
- POST 는 `Content-Type: application/json` 만 받는다(그 밖은 415). 다른 사이트의 폼이 로그인 세션으로 API 를 부르지 못하게 하려는 것이다.
- 오류 응답은 항상 JSON `{"reason": "..."}` 이다. `ok: false` 는 오류가 아니라 거절이라 200 이다.
- 리스(`LEASE_S`)와 노드 생존(`NODE_TTL_S`)은 PHP `time()` 한 가지로만 판단한다.
- `node_id` 는 하트비트를 보낸 토큰 주인의 것이다. 살아 있는 동안 다른 사용자의 토큰으로 하트비트를 보내면 403 이고, 시도는 시작한 토큰 주인만 `finish` 할 수 있다.
- 리더 `claim` 과 태스크 `start` 는 `node_id` 가 요청한 토큰 주인의 살아 있는 노드(마지막 하트비트가 `NODE_TTL_S` 안)일 때만 받고, 아니면 다른 거절과 같은 `ok: false` 다. `claim` 이 성공하면 그 토큰 주인을 `bcl_jobs.leader_user` 에 남기고(다음 성공한 `claim` 이 덮어씀), 리더만 보내는 요청(`lease`, `pieces`, 태스크 `close`, 작업 `finish`·`fail`)은 현재 리더·epoch 에 더해 요청한 토큰 주인이 `leader_user` 여야 한다.
- `node_id`, `piece_id` 는 대소문자를 구분한다(열 정렬 규칙 `utf8mb4_bin`).
- 작업 비밀값(`GET /jobs/{id}` 의 `peer_key`·`bot_token`, `GET /jobs/open` 의 `peer_key`)은 Bearer 토큰 요청에만 준다. 로그인 세션 요청은 늘 `null` 이다.
  - `peer_key`: PC 끼리 요청을 서명하는 작업 키(16진수 64자). 요청한 토큰 주인의 살아 있는 노드가 하나라도 있으면 준다. 열이 생기기 전 작업은 처음 줄 때 채운다.
  - `peer_key` 는 노드를 돌리는(또는 하트비트만 보내 돌리는 척하는) 직원이면 누구나 받는다. iWorks 토큰이 없는 호스트, 브라우저 로그인 세션, Claude 계정(봇 토큰은 이 API 를 부를 수 없다)은 막지만 동료는 막지 않는다. 노드는 PC 로 받은 태스크를 iWorks 의 작업·태스크와 맞춰 봐야 한다.
  - `bot_token`: 작업 봇 임시 토큰(`iwk_` + 16진수 64자, ref `bluecluster:<job_id>`). 토큰이 만료되지 않았고, 요청한 토큰 주인이 그 작업의 `leader_user` 이면서 그 주인의 살아 있는 노드가 `leader` 이거나, 그 주인이 시작한 그 작업의 `running` 시도가 그 주인의 살아 있는 노드에 있을 때만 준다. 꺼진 리더의 노드 이름을 다른 사용자가 하트비트로 넘겨받아도 받지 못한다. `/jobs/open` 에는 키가 없다.
  - 봇 임시 토큰은 리더 `claim` 이 성공했을 때 그 작업의 행이 아예 없고 봇 계정(포털 관리 → 봇 권한)이 있으면 발급한다. 재선출은 같은 토큰이고, 만료(`BCL_BOT_TOKEN_TTL_S` 12시간)된 행은 다시 발급하지 않는다. 작업 `finish`·`fail`·취소 때 지운다. 봇 계정이 없으면 작업은 그대로 돌고 `bot_token` 만 `null` 이다.
  - 만료된 행은 작업이 끝날 때까지 남아 재발급을 막는다. 끝나지 않고 버려진 작업의 행은 만료된 채 남지만 쓸 수 없다.

## 데이터

- DB 테이블: `bcl_jobs`, `bcl_pieces`, `bcl_attempts`, `bcl_nodes` (`db.php` 가 `CREATE TABLE IF NOT EXISTS` 로 만든다). 봇 임시 토큰 표(`portal_bot`, `portal_api_temp_token`, `portal_api_temp_token_log`)도 `bcl_migrate` 가 `core/bot.php` 의 `portal_bot_migrate` 로 만든다. 나중에 붙인 열(`bcl_jobs.model`·`effort`·`fail_reason`·`leader_user`·`peer_key`, `bcl_pieces.after_keys`, `bcl_attempts.model_used`·`effort_used`·`ok`)은 `bcl_schema_alters()` 에 두고 `add_column_if_missing()` 으로 붙이므로 이미 있는 테이블에도 첫 요청 때 생긴다.
- 실시간 출력: 작업 PC 는 시도가 도는 동안 Claude 의 말과 도구 사용을 태스크 `progress` 로 몇 초마다 보낸다. 서버는 `files_dir/{job_id}/{piece_id}-{attempt_no}.live.txt` 에 이어 붙이고(시도 하나에 `BCL_LIVE_MAX_BYTES` 1MB 까지), 시도 보기 화면의 '실시간 출력' 탭이 `live.php` 로 2초마다 이어 받아 보여 준다. 노드는 올리기 전에 결과와 같은 규칙으로 가린다. `progress` 를 보내지 않는 옛 노드의 시도는 탭이 비어 있다.
- 모델·추론 깊이: 작업은 목표 `model`(`auto` 또는 `haiku` < `sonnet` < `opus` < `fable` < `mythos`)과 `effort`(`auto` 또는 `low` < `medium` < `high` < `xhigh` < `max`)를 가진다. 기본은 둘 다 `auto` 이고, 그러면 리더가 태스크마다 골라 `bcl_pieces.model`·`effort` 에 남긴다. 목록은 `inc/settings.php` 에 있다. 목표는 거절 사유가 아니다. 각 PC 는 주인이 설치 때 정한 상한(기본 `opus`/`high`)과 비교해 축마다 낮은 쪽으로 실행하고, 실제로 쓴 값을 태스크 `finish` 의 `model_used`, `effort_used` 로 보낸다. 상세 화면은 시도마다 실제 값을 보여 주고 목표보다 낮으면 "(상한으로 낮춤)" 을 붙인다.
- 저장소는 선택이다. `repos` 를 생략하거나 빈 목록으로 보내면 `[]` 로 저장하는 지시만 있는 작업이고, 태스크의 `repo` 도 빈 문자열일 수 있다. 두 열 모두 `NOT NULL` 이라 빈 값이 들어가며 테이블 변경은 필요 없다.
- 작업 상태: `open`(진행 중), `done`(리더가 끝냄), `failed`(리더가 `fail` 로 실패를 알렸거나 화면에서 취소됨, 이유는 `fail_reason`). `open` 이 아닌 작업은 리더 차지·리스·태스크 등록·태스크 시작·작업 끝·실패가 모두 `ok: false` 이고, 이미 실행 중이던 시도의 `finish`·`close` 만 받아 기록한다.
- 태스크 구성 바꾸기: 리더는 작업이 진행되는 중에 `POST /jobs/{id}/pieces/revise` 로 태스크를 더하고 빼고 `after` 를 바꾼다. 뺄 수 있는 태스크는 `pending` 과 `ok` 가 `false` 인 `done` 뿐이고, 한 작업의 태스크는 뺀 것까지 30개(`BCL_JOB_PIECES_MAX`)다. 받을 수 없는 변경은 400 이고 하나도 반영하지 않는다.
- 뺀 태스크는 `bcl_pieces.state` 가 `removed` 로 남는다. 노드 API 응답과 그래프·진행률·태스크 수에서는 빠지고, 작업 상세의 표 보기에만 흐리게 보인다.
- 시도 결과 원본 파일: `files_dir/{job_id}/{piece_id}-{attempt_no}.{result.txt,patch,log.json}`

## 서버에서 처음 한 번 할 일

`amitoa` 반영 = 운영 배포다. 아래를 배포 전에 서버에 해 둔다.

1. `files_dir` 폴더를 만들고 PHP 실행 사용자(php-fpm, 보통 `www-data`)에게 넘긴다. 폴더가 없거나 쓸 수 없으면 태스크 `start` 가 모두 `ok: false` 로 거절되어 작업이 진행되지 않는다. 기본은 `/var/www/iworks-data/bluecluster` 이고, 바꾸려면 `config.php` 의 `bluecluster.files_dir` 에 적는다. 웹 루트 밖에 둔다.

   ```bash
   sudo mkdir -p /var/www/iworks-data/bluecluster
   sudo chown www-data:www-data /var/www/iworks-data/bluecluster
   ```

2. 태스크 `finish` 본문(결과·패치·로그)이 수 MB 일 수 있다. nginx server 블록에 `client_max_body_size 64m;`, php.ini 에 `post_max_size = 64M`, `memory_limit = 256M` 을 둔다(본문을 JSON 으로 두 번 읽으므로 `memory_limit` 은 `post_max_size` 보다 넉넉해야 한다). 작으면 413 이나 500 이 난다.
3. nginx 는 `bluecluster/.htaccess` 를 읽지 않으므로 server 블록에 아래를 넣는다. `^~` 접두 location 은 `\.php$` 정규식 location 보다 먼저 적용되어 `lib/*.php` 같은 파일도 실행되지 않는다.

   ```nginx
   location ^~ /bluecluster/inc/    { deny all; }
   location ^~ /bluecluster/lib/    { deny all; }
   location ^~ /bluecluster/routes/ { deny all; }
   location ^~ /bluecluster/tests/  { deny all; }
   location ^~ /bluecluster/var/    { deny all; }
   location ~ ^/bluecluster/.*\.md$ { deny all; }
   ```

4. 노드는 iWorks 를 HTTPS 로 불러야 한다. Bearer 개인 토큰은 localhost 가 아니면 http 로는 거절되어, 노드가 http 주소를 쓰면 401 `인증 필요` 가 온다. 노드의 기준 주소는 `https://<iWorks 주소>/bluecluster/api.php?p=` 형태다.
