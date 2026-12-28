<?php
/**
 * API 문서 명세(OpenAPI JSON). .json 파일로 두면 nginx 가 로그인 없이 내주므로 PHP 안에 둔다.
 */
return <<<'JSON'
{
  "openapi": "3.0.3",
  "info": {
    "title": "iWorks API",
    "version": "1.0.0",
    "description": "마이페이지 → API 토큰의 개인 토큰을 `Authorization: Bearer` 로 보냅니다(HTTPS 전용).\n\n```bash\ncurl -H \"Authorization: Bearer $IWORKS_API_TOKEN\" https://iworks.bizblue.co.kr/api/me.php\n```\n\n이 화면의 Try it out 은 GET 만 보냅니다."
  },
  "servers": [{"url": ".."}],
  "tags": [
    {"name": "계정"},
    {"name": "EnvHub", "description": "응답에 비밀번호가 평문으로 들어 있습니다."},
    {"name": "TaskSheet"},
    {"name": "ClusterAgent","description": "사무실 PC(노드)용. 모든 오류 응답 본문은 `{\"reason\": \"...\"}` 이고, `ok: false` 는 오류가 아니라 거절이라 200 입니다. 필수 본문 필드가 없으면 `400 {\"reason\": \"필수 값 없음: <필드>\"}` 입니다. 규약 원문은 blue-cluster 저장소의 docs/iworks-api.md."}
  ],
  "paths": {
    "/api/me.php": {
      "get": {
        "tags": ["계정"],
        "summary": "내 계정",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/Me"}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"}
        }
      },
      "put": {
        "tags": ["계정"],
        "summary": "내 계정 수정",
        "description": "브라우저 로그인 전용. 비밀번호를 바꾸면 API 토큰이 폐기됩니다.",
        "security": [{"sessionCookie": []}],
        "requestBody": {"content": {"application/json": {"schema": {"$ref": "#/components/schemas/MeInput"}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/Me"}}}},
          "403": {"$ref": "#/components/responses/SessionOnly"}
        }
      }
    },
    "/api/token.php": {
      "get": {
        "tags": ["계정"],
        "summary": "내 API 토큰",
        "description": "브라우저 로그인 전용.",
        "security": [{"sessionCookie": []}],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/TokenInfo"}}}},
          "403": {"$ref": "#/components/responses/SessionOnly"}
        }
      },
      "post": {
        "tags": ["계정"],
        "summary": "API 토큰 발급(ensure)·갱신(rotate)",
        "description": "브라우저 로그인 전용.",
        "security": [{"sessionCookie": []}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["action"], "properties": {"action": {"type": "string", "enum": ["ensure", "rotate"]}}}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"ok": {"type": "boolean"}, "token": {"type": "string"}}}}}},
          "403": {"$ref": "#/components/responses/SessionOnly"}
        }
      },
      "delete": {
        "tags": ["계정"],
        "summary": "API 토큰 폐기",
        "description": "브라우저 로그인 전용.",
        "security": [{"sessionCookie": []}],
        "responses": {
          "200": {"description": "OK"},
          "403": {"$ref": "#/components/responses/SessionOnly"}
        }
      }
    },
    "/access/access_api.php": {
      "get": {
        "tags": ["EnvHub"],
        "summary": "대학별 접속 정보 전체",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"$ref": "#/components/parameters/All"}],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"ok": {"type": "boolean"}, "rows": {"type": "array", "items": {"$ref": "#/components/schemas/AccessRow"}}}}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"}
        }
      },
      "post": {
        "tags": ["EnvHub"],
        "summary": "접속 정보 저장·등록·삭제(`action` 으로 구분)",
        "description": "`action` 값에 따라 하는 일이 다릅니다. `save_field` 는 칸 하나만 저장하고 다른 칸은 건드리지 않습니다. `key` 가 `name`·`ver`·`dev`·`ops`·`active` 면 대학 마스터(`schools`)를 고칩니다. `create` 는 새 대학을 등록하며, 이름·버전이 같은 대학이 이미 있으면 거절합니다. `save` 는 한 대학의 접속 정보 전체를 저장하므로 보내지 않은 칸은 빈 값으로 덮어씁니다. 칸 하나만 고칠 때는 `save_field` 를 씁니다. `delete` 는 접속 정보만 지우고 대학은 남깁니다. `notice_seen` 은 그 대학의 변경 알림을 읽음으로 표시합니다. 실패해도 HTTP 200 으로 답하며, 본문에 `ok: false` 와 `error`(이유)를 담습니다. 사용하지 않는 대학은 GET 에 `all` 을 줘야 `school_id`·`access_id` 를 알 수 있습니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["action"], "properties": {
          "action": {"type": "string", "enum": ["save_field", "create", "save", "delete", "notice_seen"]},
          "school_id": {"type": "integer", "example": 272},
          "access_id": {"type": "integer", "example": 265, "description": "고칠 접속 정보 행입니다. 0 이면 행을 새로 만듭니다(`save_field`·`save`)."},
          "key": {"type": "string", "example": "test_srv", "description": "`save_field` 에서 고칠 칸 이름입니다. `name`·`ver`·`dev`·`ops`·`active` 면 `schools` 를 고칩니다."},
          "value": {"type": "string", "description": "`save_field` 에서 저장할 값입니다. 비밀번호 칸은 암호화해서 저장합니다."},
          "notify": {"type": "boolean", "default": true, "description": "`save_field` 에서 false 면 변경 알림을 보내지 않습니다. 여러 대학을 한꺼번에 채울 때 씁니다. 학교 정보 칸(`name`·`ver`·`dev`·`ops`·`active`)에는 적용되지 않습니다."},
          "name": {"type": "string"}, "ver": {"type": "string"}, "dev": {"type": "string"}, "ops": {"type": "string"},
          "test_srv": {"type": "string", "example": "10.0.0.12:22\nubion / 비밀번호", "description": "1줄 `아이피[:포트]`, 2줄 `아이디 / 비밀번호`, 3줄 프로젝트 폴더 위치(생략 가능) 순서로 적습니다. `--` 로 시작하는 줄은 메모입니다."},
          "ops_srv": {"type": "string", "example": "ubion / 비밀번호", "description": "운영 서버 SSH 접속 정보입니다. `아이디 / 비밀번호` 를 적습니다. 형식 검사는 하지 않습니다."},
          "ops_db_srv": {"type": "string", "example": "10.0.0.20:22\nubion / 비밀번호", "description": "운영 DB 서버 SSH 접속 정보입니다. 1줄 `아이피[:포트]`, 2줄 `아이디 / 비밀번호` 순서로 적습니다. `--` 로 시작하는 줄은 메모입니다."},
          "cache_srv": {"type": "string", "example": "10.0.0.21:22\nubion / 비밀번호", "description": "캐시(redis) 서버 SSH 접속 정보입니다. 형식은 `ops_db_srv` 와 같습니다."},
          "session_srv": {"type": "string", "example": "10.0.0.22:22\nubion / 비밀번호", "description": "세션(redis) 서버 SSH 접속 정보입니다. 형식은 `ops_db_srv` 와 같습니다. 캐시 서버와 같으면 비워 둡니다."}
        }, "additionalProperties": {"type": "string", "description": "`create`·`save` 에서는 AccessRow 의 다른 칸(`repo`, `vpn`, `deploy`, `note` 등)도 같은 이름으로 보냅니다."}}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {
            "ok": {"type": "boolean"}, "error": {"type": "string"},
            "school_id": {"type": "integer"}, "access_id": {"type": "integer"},
            "value": {"type": "string", "description": "`save_field` 가 정리해서 저장한 값입니다."}
          }}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"}
        }
      }
    },
    "/access/api_schools.php": {
      "get": {
        "tags": ["EnvHub"],
        "summary": "대학 이름·버전·저장소·테스트 서버",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [
          {"$ref": "#/components/parameters/All"},
          {"$ref": "#/components/parameters/Ver"},
          {"name": "q", "in": "query", "description": "대학명 일부", "schema": {"type": "string"}},
          {"name": "school_id", "in": "query", "schema": {"type": "integer"}}
        ],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"ok": {"type": "boolean"}, "count": {"type": "integer"}, "rows": {"type": "array", "items": {"$ref": "#/components/schemas/SchoolApiRow"}}}}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"}
        }
      },
      "post": {
        "tags": ["EnvHub"],
        "summary": "대학 사용 여부 변경",
        "description": "없는 school_id 가 하나라도 있으면 아무것도 바꾸지 않습니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["school_id", "active"], "properties": {
          "school_id": {"oneOf": [{"type": "integer"}, {"type": "array", "items": {"type": "integer"}}], "example": [49, 50]},
          "active": {"type": "integer", "enum": [0, 1], "description": "1=사용, 0=미사용"}
        }}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"ok": {"type": "boolean"}, "rows": {"type": "array", "items": {"type": "object", "properties": {
            "school_id": {"type": "integer"}, "name": {"type": "string"}, "ver": {"type": "string"},
            "before": {"type": "integer", "description": "바꾸기 전 active"}, "active": {"type": "integer"}
          }}}}}}}},
          "400": {"description": "school_id·active 누락, 없는 school_id, 0·1 이 아닌 active"},
          "401": {"$ref": "#/components/responses/Unauthorized"}
        }
      }
    },
    "/schooltodo/api.php?p=/sheets": {
      "get": {
        "tags": ["TaskSheet"],
        "summary": "시트 목록",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "all", "in": "query", "description": "1 이면 보관한 시트 포함", "schema": {"type": "string"}}],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "array", "items": {"$ref": "#/components/schemas/Sheet"}}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"}
        }
      },
      "post": {
        "tags": ["TaskSheet"],
        "summary": "시트 만들기",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["title"], "properties": {"title": {"type": "string"}, "description": {"type": "string"}, "visibility": {"$ref": "#/components/schemas/Visibility"}, "viewers": {"$ref": "#/components/schemas/ViewerEmails"}, "stages": {"$ref": "#/components/schemas/Stages"}}}}}},
        "responses": {
          "201": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/SheetDetail"}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"}
        }
      }
    },
    "/schooltodo/api.php?p=/sheets/:id": {
      "get": {
        "tags": ["TaskSheet"],
        "summary": "시트 상세",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [
          {"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/sheets/1"}},
          {"name": "status", "in": "query", "schema": {"$ref": "#/components/schemas/StatusKo"}},
          {"name": "sort", "in": "query", "description": "열 이름, 앞에 `-` 면 내림차순", "schema": {"type": "string", "example": "-updated_at"}}
        ],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/SheetDetail"}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/SheetNotFound"}
        }
      },
      "put": {
        "tags": ["TaskSheet"],
        "summary": "시트 수정·보관",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/sheets/1"}}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "properties": {
          "title": {"type": "string"},
          "description": {"type": "string"},
          "archived": {"type": "boolean"},
          "visibility": {"$ref": "#/components/schemas/Visibility"},
          "viewers": {"$ref": "#/components/schemas/ViewerEmails"},
          "stages": {"$ref": "#/components/schemas/Stages"},
          "renames": {"type": "object", "additionalProperties": {"type": "string"}, "description": "이전 단계 이름 → 새 이름", "example": {"검수": "검수완료"}}
        }}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/SheetDetail"}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/SheetNotFound"}
        }
      }
    },
    "/schooltodo/api.php?p=/sheets/:id/cells": {
      "put": {
        "tags": ["TaskSheet"],
        "summary": "대학별 상태·메모 저장",
        "description": "한 건이라도 틀리면 전부 되돌립니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/sheets/1/cells"}}],
        "requestBody": {"content": {"application/json": {"schema": {"$ref": "#/components/schemas/CellItems"}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"updated": {"type": "integer"}, "rows": {"type": "array", "items": {"$ref": "#/components/schemas/SheetRow"}}, "sheet": {"$ref": "#/components/schemas/Sheet"}}}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/SheetNotFound"}
        }
      }
    },
    "/schooltodo/api.php?p=/sheets/:id/cells/:school_id/history": {
      "get": {
        "tags": ["TaskSheet"],
        "summary": "셀 이력(최근 10건)",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/sheets/1/cells/12/history"}}],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"school_id": {"type": "integer"}, "history": {"type": "array", "items": {"$ref": "#/components/schemas/Cell"}}}}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/SheetNotFound"}
        }
      }
    },
    "/schooltodo/api.php?p=/sheets/:id/versions": {
      "get": {
        "tags": ["TaskSheet"],
        "summary": "버전별 대학 상태",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [
          {"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/sheets/1/versions"}},
          {"$ref": "#/components/parameters/Ver"},
          {"name": "status", "in": "query", "schema": {"$ref": "#/components/schemas/Status"}}
        ],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/VersionsResult"}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/SheetNotFound"}
        }
      }
    },
    "/schooltodo/api.php?p=/sheets/:id/status": {
      "put": {
        "tags": ["TaskSheet"],
        "summary": "대학별 상태 변경(도구용)",
        "description": "`cells` 와 같지만 `status` 가 필수이고 영문 코드도 받습니다. 추가한 단계는 이름 그대로 씁니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/sheets/1/status"}}],
        "requestBody": {"content": {"application/json": {"schema": {"$ref": "#/components/schemas/StatusItems"}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"updated": {"type": "integer"}, "schools": {"type": "array", "items": {"$ref": "#/components/schemas/SchoolStatus"}}}}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/SheetNotFound"}
        }
      }
    },
    "/schooltodo/api.php?p=/sheets/:id/favorite": {
      "put": {
        "tags": ["TaskSheet"],
        "summary": "내 즐겨찾기 켜고 끄기",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/sheets/1/favorite"}}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["favorite"], "properties": {"favorite": {"type": "boolean"}}}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"id": {"type": "integer"}, "favorite": {"type": "boolean"}}}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/SheetNotFound"}
        }
      }
    },
    "/schooltodo/api.php?p=/members": {
      "get": {
        "tags": ["TaskSheet"],
        "summary": "공개 범위 명단 후보(포털 계정 전원)",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "array", "items": {"$ref": "#/components/schemas/Member"}}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"}
        }
      }
    },
    "/bluecluster/api.php?p=/jobs": {
      "post": {
        "tags": ["ClusterAgent"],
        "summary": "작업 등록",
        "description": "등록자(submitter)는 본문으로 받지 않고 인증된 사용자(토큰 주인)로 정해집니다. repos 는 생략하거나 빈 목록으로 보낼 수 있고(지시만 있는 작업), 보낸다면 빈 문자열이 없는 문자열 목록이어야 합니다. model·effort 는 목표값입니다. 생략하면 auto 이고, auto 면 리더가 태스크마다 고릅니다. 각 PC 는 주인이 정한 상한보다 높으면 상한으로 낮춰 실행합니다. 목록에 없는 값(null 포함)은 400 입니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/jobs"}}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["title", "instructions"], "properties": {"title": {"type": "string"}, "repos": {"type": "array", "items": {"type": "string", "minLength": 1}}, "instructions": {"type": "string"}, "model": {"type": "string", "enum": ["auto", "haiku", "sonnet", "opus", "fable", "mythos"], "default": "auto"}, "effort": {"type": "string", "enum": ["auto", "low", "medium", "high", "xhigh", "max"], "default": "auto"}}}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"job_id": {"type": "string"}}}}}},
          "400": {"$ref": "#/components/responses/BclError"},
          "401": {"$ref": "#/components/responses/Unauthorized"}
        }
      }
    },
    "/bluecluster/api.php?p=/jobs/open": {
      "get": {
        "tags": ["ClusterAgent"],
        "summary": "리더가 필요한 작업",
        "description": "`state` 가 `open` 이고 리더가 없거나 리스가 끝난 작업입니다. 작업마다 `peer_key` 가 붙고 `bot_token` 키는 없습니다(BclJob 참고).",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/jobs/open"}}],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"jobs": {"type": "array", "items": {"$ref": "#/components/schemas/BclJob"}}}}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"}
        }
      }
    },
    "/bluecluster/api.php?p=/jobs/:id": {
      "get": {
        "tags": ["ClusterAgent"],
        "summary": "작업 하나",
        "description": "`peer_key`, `bot_token` 을 받는 사람은 BclJob 을 참고하세요. 봇 임시 토큰으로 이 API 를 부르면 포털이 403 `{\"error\": \"이 토큰으로 쓸 수 없는 API 입니다\"}`(만료면 `\"만료된 토큰입니다\"`)로 거절합니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/jobs/job-1"}}],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/BclJob"}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/BclError"}
        }
      }
    },
    "/bluecluster/api.php?p=/jobs/:id/result": {
      "get": {
        "tags": ["ClusterAgent"],
        "summary": "작업 결과",
        "description": "리더 요약과 태스크별 결과를 한 번에 돌려줍니다. 진행 중이거나 실패한 작업도 볼 수 있고, 그때 `summary` 는 null 일 수 있습니다. 태스크의 `result` 는 마지막으로 끝난 시도의 글이고, 끝난 시도가 없으면 null 입니다. 결과가 65536 바이트를 넘으면 뒤쪽만 주고 `truncated` 가 true 입니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/jobs/job-1/result"}}],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"job_id": {"type": "string"}, "title": {"type": "string"}, "submitter": {"type": "string"}, "state": {"type": "string", "enum": ["open", "done", "failed"]}, "summary": {"type": "string", "nullable": true, "description": "마크다운"}, "fail_reason": {"type": "string", "nullable": true}, "pieces": {"type": "array", "items": {"type": "object", "properties": {"piece_id": {"type": "string"}, "desc": {"type": "string"}, "state": {"type": "string", "enum": ["pending", "running", "done"]}, "ok": {"type": "boolean", "nullable": true}, "attempt_no": {"type": "integer", "nullable": true}, "result": {"type": "string", "nullable": true}, "truncated": {"type": "boolean"}}}}}}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/BclError"}
        }
      }
    },
    "/bluecluster/api.php?p=/jobs/:id/claim": {
      "post": {
        "tags": ["ClusterAgent"],
        "summary": "리더 차지",
        "description": "작업이 `open` 이고 리더가 없거나 리스가 끝났고 `node_id` 가 요청한 토큰 주인의 살아 있는 노드일 때만 `ok: true` 이고 `epoch` 가 1 늘며 리스가 30초 늘어납니다. 아니면 `ok: false` 와 현재 `leader`, `epoch` 를 돌려줍니다. 성공한 사용자만 이 작업의 리더 요청(lease, pieces, 조각 close, 작업 finish·fail)을 보낼 수 있습니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/jobs/job-1/claim"}}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["node_id"], "properties": {"node_id": {"type": "string"}}}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"ok": {"type": "boolean"}, "leader": {"type": "string", "nullable": true}, "epoch": {"type": "integer"}}}}}},
          "400": {"$ref": "#/components/responses/BclError"},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/BclError"}
        }
      }
    },
    "/bluecluster/api.php?p=/jobs/:id/lease": {
      "post": {
        "tags": ["ClusterAgent"],
        "summary": "리스 연장",
        "description": "작업이 `open` 이고 현재 리더이고 `epoch` 가 같을 때만 `ok: true` 이며 리스가 30초 늘어납니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/jobs/job-1/lease"}}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["node_id", "epoch"], "properties": {"node_id": {"type": "string"}, "epoch": {"type": "integer"}}}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/BclOk"}}}},
          "400": {"$ref": "#/components/responses/BclError"},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/BclError"}
        }
      }
    },
    "/bluecluster/api.php?p=/jobs/:id/pieces": {
      "post": {
        "tags": ["ClusterAgent"],
        "summary": "조각 등록",
        "description": "작업이 `open` 이 아니거나 현재 리더·epoch 가 아니면 `ok: false`. 이미 조각이 있으면 바꾸지 않고 `ok: true` 입니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/jobs/job-1/pieces"}}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["node_id", "epoch", "pieces"], "properties": {"node_id": {"type": "string"}, "epoch": {"type": "integer"}, "pieces": {"type": "array", "items": {"type": "object", "required": ["piece_id", "repo", "desc"], "properties": {"piece_id": {"type": "string", "pattern": "^[A-Za-z0-9](?:[A-Za-z0-9._-]{0,78}[A-Za-z0-9])?$", "description": "Windows 예약 이름(CON, PRN, AUX, NUL, COM1~9, LPT1~9, 확장자가 붙어도)은 안 됩니다"}, "repo": {"type": "string", "description": "지시만 있는 조각은 빈 문자열"}, "desc": {"type": "string"}}}}}}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/BclOk"}}}},
          "400": {"$ref": "#/components/responses/BclError"},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/BclError"}
        }
      }
    },
    "/bluecluster/api.php?p=/jobs/:id/pieces/:pid/start": {
      "post": {
        "tags": ["ClusterAgent"],
        "summary": "조각 시도 시작",
        "description": "조각이 `pending` 이 아니거나 작업이 `open` 이 아니거나 `node_id` 가 요청한 토큰 주인의 살아 있는 노드가 아니거나 서버가 결과 파일을 저장할 수 없으면 `ok: false`, `attempt_no: null` 이고 시도를 만들지 않습니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/jobs/job-1/pieces/p1/start"}}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["node_id", "account"], "properties": {"node_id": {"type": "string"}, "account": {"type": "string"}}}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"ok": {"type": "boolean"}, "attempt_no": {"type": "integer", "nullable": true, "description": "조각별 1부터"}}}}}},
          "400": {"$ref": "#/components/responses/BclError"},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/BclError"}
        }
      }
    },
    "/bluecluster/api.php?p=/jobs/:id/pieces/:pid/finish": {
      "post": {
        "tags": ["ClusterAgent"],
        "summary": "조각 시도 끝",
        "description": "`result`, `patch`, `log` 는 서버 `files_dir` 에 원본 그대로 저장되어 수 MB 일 수 있습니다. 시도를 시작한 토큰 주인이 아니면 403, 이미 끝난 시도이거나 `node_id` 가 시도의 노드가 아니면 `ok: false` 입니다. `status` 는 `done`, `stopped_by_owner`, `lost` 만 받습니다(그 밖은 400). `model_used`, `effort_used` 는 노드가 실제로 쓴 값이고 생략하면 null 로 기록하며, 보냈는데 목록에 없으면(null 포함) 400 입니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/jobs/job-1/pieces/p1/finish"}}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["node_id", "attempt_no", "status", "result", "patch", "log"], "properties": {
          "node_id": {"type": "string"},
          "attempt_no": {"type": "integer"},
          "status": {"type": "string", "enum": ["done", "stopped_by_owner", "lost"]},
          "result": {"type": "string"},
          "patch": {"type": "string"},
          "log": {"type": "array", "items": {}},
          "redactions": {"type": "object", "additionalProperties": {"type": "integer"}, "description": "노드가 올리기 전에 가린 횟수(종류별)", "example": {"secret_assign": 2}},
          "model_used": {"type": "string", "enum": ["haiku", "sonnet", "opus", "fable"], "description": "실제로 쓴 모델"},
          "effort_used": {"type": "string", "enum": ["low", "medium", "high", "xhigh", "max"], "description": "실제로 쓴 추론 깊이"}
        }}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/BclOk"}}}},
          "400": {"$ref": "#/components/responses/BclError"},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "403": {"$ref": "#/components/responses/BclError"},
          "404": {"$ref": "#/components/responses/BclError"}
        }
      }
    },
    "/bluecluster/api.php?p=/jobs/:id/pieces/:pid/close": {
      "post": {
        "tags": ["ClusterAgent"],
        "summary": "리더가 조각 시도 닫기",
        "description": "조각은 다시 `pending`, 시도는 `lost` 가 됩니다. 현재 리더·epoch 가 아니거나 이미 끝난 시도면 `ok: false` 입니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/jobs/job-1/pieces/p1/close"}}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["node_id", "epoch", "attempt_no", "status"], "properties": {"node_id": {"type": "string"}, "epoch": {"type": "integer"}, "attempt_no": {"type": "integer"}, "status": {"type": "string", "enum": ["lost"]}}}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/BclOk"}}}},
          "400": {"$ref": "#/components/responses/BclError"},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/BclError"}
        }
      }
    },
    "/bluecluster/api.php?p=/jobs/:id/finish": {
      "post": {
        "tags": ["ClusterAgent"],
        "summary": "작업 끝",
        "description": "작업이 `open` 이 아니거나 현재 리더·epoch 가 아니면 `ok: false`. 성공하면 `state` 가 `done` 이 됩니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/jobs/job-1/finish"}}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["node_id", "epoch", "summary"], "properties": {"node_id": {"type": "string"}, "epoch": {"type": "integer"}, "summary": {"type": "string"}}}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/BclOk"}}}},
          "400": {"$ref": "#/components/responses/BclError"},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/BclError"}
        }
      }
    },
    "/bluecluster/api.php?p=/jobs/:id/fail": {
      "post": {
        "tags": ["ClusterAgent"],
        "summary": "작업 실패",
        "description": "리더가 작업을 실패로 닫습니다. 작업이 `open` 이 아니거나 현재 리더·epoch 가 아니면 `ok: false`. 성공하면 `state` 가 `failed`, `fail_reason` 이 `reason` 이 됩니다. `reason` 이 문자열이 아니거나 비었거나 공백뿐이거나 200 글자를 넘으면 400 입니다. 작업 취소는 화면 전용이라 API 가 없습니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/jobs/job-1/fail"}}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["node_id", "epoch", "reason"], "properties": {"node_id": {"type": "string"}, "epoch": {"type": "integer"}, "reason": {"type": "string", "minLength": 1, "maxLength": 200}}}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/BclOk"}}}},
          "400": {"$ref": "#/components/responses/BclError"},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "404": {"$ref": "#/components/responses/BclError"}
        }
      }
    },
    "/bluecluster/api.php?p=/nodes/heartbeat": {
      "post": {
        "tags": ["ClusterAgent"],
        "summary": "노드 하트비트",
        "description": "`attempts` 는 이 노드가 실행 중인 시도이고 각 항목은 `<job_id>/<piece_id>/<attempt_no>` 입니다. 같은 `node_id` 가 다른 토큰 주인으로 살아 있으면(마지막 하트비트 30초 안) 403 입니다. `addr` 가 빈 문자열이면 조각을 받지 않는 대기 노드입니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/nodes/heartbeat"}}],
        "requestBody": {"content": {"application/json": {"schema": {"type": "object", "required": ["node_id", "account", "addr", "free_cpu", "free_mem", "running", "attempts"], "properties": {
          "node_id": {"type": "string"},
          "account": {"type": "string"},
          "addr": {"type": "string", "description": "빈 문자열이면 대기 노드"},
          "free_cpu": {"type": "number", "description": "남은 CPU %"},
          "free_mem": {"type": "number", "description": "남은 메모리 %"},
          "running": {"type": "integer"},
          "attempts": {"type": "array", "items": {"type": "string", "example": "job-1/p1/1"}}
        }}}}},
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"$ref": "#/components/schemas/BclOk"}}}},
          "400": {"$ref": "#/components/responses/BclError"},
          "401": {"$ref": "#/components/responses/Unauthorized"},
          "403": {"$ref": "#/components/responses/BclError"}
        }
      }
    },
    "/bluecluster/api.php?p=/nodes/live": {
      "get": {
        "tags": ["ClusterAgent"],
        "summary": "살아 있는 노드",
        "description": "마지막 하트비트가 30초 안인 노드입니다. 각 항목은 하트비트 본문 필드와 `last_seen` 입니다.",
        "security": [{"bearerAuth": []}, {"sessionCookie": []}],
        "parameters": [{"name": "p", "in": "query", "required": true, "schema": {"type": "string", "example": "/nodes/live"}}],
        "responses": {
          "200": {"description": "OK", "content": {"application/json": {"schema": {"type": "object", "properties": {"nodes": {"type": "array", "items": {"type": "object", "properties": {"node_id": {"type": "string"}, "account": {"type": "string"}, "addr": {"type": "string"}, "free_cpu": {"type": "number"}, "free_mem": {"type": "integer"}, "running": {"type": "integer"}, "attempts": {"type": "array", "items": {"type": "string"}}, "last_seen": {}}}}}}}}},
          "401": {"$ref": "#/components/responses/Unauthorized"}
        }
      }
    }
  },
  "components": {
    "securitySchemes": {
      "bearerAuth": {"type": "http", "scheme": "bearer", "bearerFormat": "iwk_…"},
      "sessionCookie": {"type": "apiKey", "in": "cookie", "name": "BLUEIWORK_SESSID"}
    },
    "parameters": {
      "All": {"name": "all", "in": "query", "description": "있으면 사용하지 않는 대학 포함", "schema": {"type": "string"}},
      "Ver": {"name": "ver", "in": "query", "schema": {"type": "string", "example": "4.5"}}
    },
    "responses": {
      "Unauthorized": {"description": "토큰 없음·틀림"},
      "SessionOnly": {"description": "토큰으로는 불가"},
      "SheetNotFound": {"description": "없는 시트이거나 볼 수 없는 시트. 응답은 둘 다 `{\"detail\": \"없는 시트입니다\"}` 로 같습니다"},
      "BclError": {"description": "`{\"reason\": \"...\"}` (필수 값 없음·값 오류·JSON 형식 오류·등록되지 않은 작업·없는 조각·없는 시도 등). `node_id` 는 앞뒤 공백 없는 1~80 글자 문자열이어야 합니다. POST 는 `Content-Type: application/json` 만 받습니다(그 밖은 415)", "content": {"application/json": {"schema": {"type": "object", "properties": {"reason": {"type": "string"}}}}}}
    },
    "schemas": {
      "BclOk": {"type": "object", "properties": {"ok": {"type": "boolean", "description": "false 는 오류가 아니라 거절(상태 200)"}}},
      "BclAttempt": {"type": "object", "properties": {"attempt_no": {"type": "integer"}, "node_id": {"type": "string"}, "account": {"type": "string"}, "status": {"type": "string", "enum": ["running", "done", "stopped_by_owner", "lost"]}, "started": {}, "ended": {"nullable": true}, "result_path": {"type": "string", "nullable": true}, "patch_path": {"type": "string", "nullable": true}, "log_path": {"type": "string", "nullable": true}, "redactions": {"type": "object", "nullable": true, "additionalProperties": {"type": "integer"}}, "closed_by": {"type": "string", "nullable": true}, "model_used": {"type": "string", "nullable": true, "enum": ["haiku", "sonnet", "opus", "fable", null], "description": "노드가 실제로 쓴 모델(작업 목표와 PC 주인 상한 중 낮은 쪽). 기록하지 않았으면 null"}, "effort_used": {"type": "string", "nullable": true, "enum": ["low", "medium", "high", "xhigh", "max", null], "description": "노드가 실제로 쓴 추론 깊이. 기록하지 않았으면 null"}}},
      "BclPiece": {"type": "object", "properties": {"piece_id": {"type": "string"}, "repo": {"type": "string"}, "desc": {"type": "string"}, "state": {"type": "string", "enum": ["pending", "running", "done"]}, "attempts": {"type": "array", "items": {"$ref": "#/components/schemas/BclAttempt"}}}},
      "BclJob": {"type": "object", "properties": {"job_id": {"type": "string"}, "title": {"type": "string"}, "submitter": {"type": "string"}, "repos": {"type": "array", "items": {"type": "string"}}, "instructions": {"type": "string"}, "model": {"type": "string", "enum": ["auto", "haiku", "sonnet", "opus", "fable", "mythos"], "description": "목표 모델"}, "effort": {"type": "string", "enum": ["auto", "low", "medium", "high", "xhigh", "max"], "description": "목표 추론 깊이"}, "state": {"type": "string", "enum": ["open", "done", "failed"]}, "leader": {"type": "string", "nullable": true}, "epoch": {"type": "integer"}, "lease_until": {}, "summary": {"type": "string", "nullable": true, "description": "리더가 끝낼 때 남긴 요약"}, "fail_reason": {"type": "string", "nullable": true, "maxLength": 200, "description": "실패·취소 이유(취소는 \"취소됨\")"}, "pieces": {"type": "array", "items": {"$ref": "#/components/schemas/BclPiece"}}, "peer_key": {"type": "string", "nullable": true, "pattern": "^[0-9a-f]{64}$", "example": null, "description": "PC 끼리 요청을 서명하는 작업 키. Bearer 토큰 요청이고 요청한 토큰 주인의 살아 있는 노드(마지막 하트비트 30초 안)가 하나라도 있을 때만 값이고, 그 밖과 로그인 세션 요청은 null 입니다. 노드를 돌리는 직원이면 누구나 받으므로 동료를 막는 값은 아닙니다"}, "bot_token": {"type": "string", "nullable": true, "pattern": "^iwk_[0-9a-f]{64}$", "example": null, "description": "작업 봇 임시 토큰. `/jobs/{id}` 에만 있고 `/jobs/open` 에는 키가 없습니다. Bearer 토큰 요청이고 토큰이 만료되지 않았으며, 요청한 토큰 주인이 리더를 차지한 사용자이면서 그 주인의 살아 있는 노드가 리더이거나, 그 주인이 시작한 이 작업의 running 시도가 그 주인의 살아 있는 노드에 있을 때만 값이고 그 밖은 null 입니다. 리더 claim 이 처음 성공할 때 작업마다 한 번만 발급하고(재선출은 같은 토큰, 만료된 토큰은 다시 발급하지 않음) 12시간 뒤 만료되며 작업 finish·fail·취소 때 지웁니다. 봇 계정이 없으면 발급하지 않아 null 입니다"}}},
      "Me": {
        "type": "object",
        "properties": {
          "name": {"type": "string"},
          "email": {"type": "string"},
          "slack_email": {"type": "string", "nullable": true},
          "gmail_user": {"type": "string", "nullable": true},
          "color": {"type": "string"},
          "bg_pref": {"type": "string"},
          "has_api_token": {"type": "boolean"}
        }
      },
      "MeInput": {
        "type": "object",
        "description": "보낸 칸만 고칩니다.",
        "properties": {
          "name": {"type": "string"},
          "email": {"type": "string"},
          "password": {"type": "string"},
          "slack_token": {"type": "string"},
          "slack_email": {"type": "string"},
          "gmail_user": {"type": "string"},
          "gmail_pass": {"type": "string"},
          "bg_pref": {"type": "string", "enum": ["weather", "plain"]},
          "color": {"type": "string", "example": "#3b82f6"}
        }
      },
      "TokenInfo": {
        "type": "object",
        "properties": {
          "has": {"type": "boolean"},
          "token": {"type": "string"},
          "created_at": {"type": "string", "nullable": true},
          "last_used_at": {"type": "string", "nullable": true},
          "last_used_ip": {"type": "string", "nullable": true}
        }
      },
      "AccessRow": {
        "type": "object",
        "properties": {
          "school_id": {"type": "integer"},
          "name": {"type": "string"},
          "ver": {"type": "string"},
          "dev": {"type": "string"},
          "ops": {"type": "string"},
          "repo": {"type": "string"},
          "vpn": {"type": "string"},
          "test_srv": {"type": "string", "description": "`아이피:포트`, `아이디 / 비밀번호`, 프로젝트 폴더"},
          "ops_srv": {"type": "string", "description": "운영 서버 SSH 접속 정보. `아이디 / 비밀번호`"},
          "ops_db_srv": {"type": "string", "description": "운영 DB 서버 SSH 접속 정보. `아이피:포트`, `아이디 / 비밀번호`"},
          "cache_srv": {"type": "string", "description": "캐시(redis) 서버 SSH 접속 정보. `아이피:포트`, `아이디 / 비밀번호`"},
          "session_srv": {"type": "string", "description": "세션(redis) 서버 SSH 접속 정보. `아이피:포트`, `아이디 / 비밀번호`"},
          "login_dev_id": {"type": "string"},
          "login_dev": {"type": "string"},
          "login_ops_id": {"type": "string"},
          "login_ops": {"type": "string"},
          "dev_db": {"type": "string"},
          "ops_db": {"type": "string"},
          "haksa_db": {"type": "string"}
        }
      },
      "SshServer": {
        "type": "object",
        "description": "서버 SSH 접속 정보입니다. 비어 있으면 각 칸이 빈 문자열이고 port 는 null 입니다.",
        "properties": {
          "ip": {"type": "string"},
          "port": {"type": "integer", "nullable": true},
          "username": {"type": "string"},
          "password": {"type": "string"}
        }
      },
      "SchoolApiRow": {
        "type": "object",
        "properties": {
          "name": {"type": "string"},
          "ver": {"type": "string"},
          "dev": {"type": "string", "description": "개발 URL. 없으면 빈 문자열"},
          "ops": {"type": "string", "description": "운영 URL. 없으면 빈 문자열"},
          "repo": {"type": "string"},
          "test_server": {
            "type": "object",
            "properties": {
              "ip": {"type": "string"},
              "port": {"type": "integer", "nullable": true},
              "username": {"type": "string"},
              "password": {"type": "string"},
              "project_root": {"type": "string"}
            }
          },
          "ops_server": {
            "type": "object",
            "description": "테스트 서버에서 운영 서버로 들어가는 SSH 계정입니다. username·password 는 모든 운영 서버 공통 계정이고 비어 있으면 빈 문자열입니다. servers 는 비밀번호가 다른 서버만 따로 적은 것이며, 맞는 서버가 있으면 공통 계정 대신 그것을 씁니다.",
            "properties": {
              "username": {"type": "string"},
              "password": {"type": "string"},
              "servers": {
                "type": "array",
                "items": {
                  "type": "object",
                  "properties": {
                    "server": {"type": "string", "description": "ssh 별칭이나 아이피[:포트]"},
                    "username": {"type": "string"},
                    "password": {"type": "string"}
                  }
                }
              }
            }
          },
          "ops_db_server": {"$ref": "#/components/schemas/SshServer"},
          "cache_server": {"$ref": "#/components/schemas/SshServer"},
          "session_server": {"$ref": "#/components/schemas/SshServer"}
        }
      },
      "Stages": {
        "type": "array",
        "items": {"type": "string", "maxLength": 20},
        "description": "미조치·해당없음 사이 단계. 진행중·개발반영·운영반영은 이 순서로 꼭 들어가고, 나머지는 어디든 넣는다.",
        "example": ["진행중", "개발반영", "운영반영", "검수완료"]
      },
      "StatusKo": {"type": "string", "enum": ["미조치", "진행중", "개발반영", "운영반영", "해당없음"]},
      "StatusCode": {"type": "string", "enum": ["todo", "in_progress", "dev_applied", "prod_applied", "not_applicable"]},
      "Status": {"oneOf": [{"$ref": "#/components/schemas/StatusCode"}, {"$ref": "#/components/schemas/StatusKo"}]},
      "SchoolRef": {
        "type": "object",
        "description": "`school_id` 또는 `school`(대학명). 대학명이 여러 버전이면 `ver` 도 보냅니다.",
        "properties": {
          "school_id": {"type": "integer"},
          "school": {"type": "string"},
          "ver": {"type": "string"},
          "note": {"type": "string"}
        }
      },
      "CellItems": {
        "type": "object",
        "properties": {
          "items": {"type": "array", "items": {"allOf": [{"$ref": "#/components/schemas/SchoolRef"}, {"properties": {"status": {"$ref": "#/components/schemas/StatusKo"}}}]}}
        }
      },
      "StatusItems": {
        "type": "object",
        "properties": {
          "items": {"type": "array", "items": {"allOf": [{"$ref": "#/components/schemas/SchoolRef"}, {"required": ["status"], "properties": {"status": {"$ref": "#/components/schemas/Status"}}}]}}
        }
      },
      "Sheet": {
        "type": "object",
        "properties": {
          "id": {"type": "integer"},
          "title": {"type": "string"},
          "description": {"type": "string"},
          "archived_at": {"type": "string"},
          "visibility": {"$ref": "#/components/schemas/Visibility"},
          "favorite": {"type": "boolean", "description": "요청한 사람의 즐겨찾기 여부"},
          "stages": {"type": "array", "items": {"type": "string"}},
          "total": {"type": "integer"},
          "counts": {"type": "object", "additionalProperties": {"type": "integer"}},
          "done": {"type": "integer"},
          "target": {"type": "integer", "description": "해당없음을 뺀 대학 수"}
        }
      },
      "Visibility": {"type": "string", "enum": ["all", "members"], "description": "`members` 면 명단에 든 사람·만든 사람·관리자만 봅니다"},
      "ViewerEmails": {"type": "array", "items": {"type": "string"}, "description": "명단 이메일 전체. 포털 계정에 없는 이메일은 422. `members` 로 저장하면 저장하는 본인과 만든 사람이 명단에 더해집니다", "example": ["user1@bluesoft.co.kr"]},
      "Member": {
        "type": "object",
        "properties": {
          "email": {"type": "string"},
          "name": {"type": "string"},
          "bot": {"type": "boolean"}
        }
      },
      "School": {
        "type": "object",
        "properties": {
          "school_id": {"type": "integer"},
          "name": {"type": "string"},
          "ver": {"type": "string"}
        }
      },
      "Cell": {
        "type": "object",
        "properties": {
          "status": {"$ref": "#/components/schemas/StatusKo"},
          "note": {"type": "string"},
          "updated_by": {"type": "string"},
          "updated_at": {"type": "string"}
        }
      },
      "SheetRow": {
        "allOf": [
          {"$ref": "#/components/schemas/School"},
          {"$ref": "#/components/schemas/Cell"},
          {"properties": {"stages": {"type": "array", "items": {"type": "string"}, "description": "이 대학이 고를 수 있는 단계"}, "done": {"type": "boolean"}}}
        ]
      },
      "SchoolStatus": {
        "allOf": [
          {"$ref": "#/components/schemas/School"},
          {"properties": {"status": {"$ref": "#/components/schemas/StatusCode"}, "status_label": {"$ref": "#/components/schemas/StatusKo"}, "updated_by": {"type": "string"}, "updated_at": {"type": "string"}}}
        ]
      },
      "SheetDetail": {
        "allOf": [
          {"$ref": "#/components/schemas/Sheet"},
          {"properties": {"rows": {"type": "array", "items": {"$ref": "#/components/schemas/SheetRow"}}, "viewers": {"type": "array", "items": {"type": "object", "properties": {"email": {"type": "string"}, "name": {"type": "string"}}}}}}
        ]
      },
      "VersionsResult": {
        "allOf": [
          {"$ref": "#/components/schemas/Sheet"},
          {
            "properties": {
              "versions": {
                "type": "array",
                "items": {
                  "type": "object",
                  "properties": {
                    "ver": {"type": "string"},
                    "total": {"type": "integer"},
                    "counts": {"type": "object", "additionalProperties": {"type": "integer"}},
                    "schools": {"type": "array", "items": {"$ref": "#/components/schemas/SchoolStatus"}}
                  }
                }
              }
            }
          }
        ]
      }
    }
  }
}
JSON;
