<?php
/**
 * ClusterAgent 설정값.
 */

const BCL_MODULE_KEY = 'bluecluster';

/** 리더 리스 유지 시간(초) */
const BCL_LEASE_S = 30;
/** 노드 생존 판정 시간(초) */
const BCL_NODE_TTL_S = 30;
/** 꺼진 PC 를 목록에 남겨 두는 시간(초) */
const BCL_NODE_RECENT_S = 600;

/** 시도 결과 원본을 쌓는 기본 폴더 */
const BCL_FILES_DIR_DEFAULT = '/var/www/iworks-data/bluecluster';

/** piece_id 형식 */
const BCL_PIECE_ID_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9._-]{0,78}[A-Za-z0-9])?$/D';
/** Windows 예약 파일 이름. 확장자가 붙어도 예약이다 */
const BCL_RESERVED_NAME_PATTERN = '/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/iD';
/** node_id 최대 글자 수(bcl_nodes.node_id 길이) */
const BCL_NODE_ID_MAX = 80;

/** 태스크 finish 가 받는 status */
const BCL_FINISH_STATUSES = ['done', 'stopped_by_owner', 'lost'];
/** 태스크 close 가 받는 status */
const BCL_CLOSE_STATUSES = ['lost'];
/** 작업 fail_reason 최대 글자 수(bcl_jobs.fail_reason 길이) */
const BCL_FAIL_REASON_MAX = 200;
/** 작업 취소의 fail_reason */
const BCL_CANCEL_REASON = '취소됨';
const BCL_RETRY_CLOSED_BY = '(재시도)';

/** 태스크 결과 API 가 주는 본문 최대 바이트 */
const BCL_RESULT_MAX_BYTES = 65536;
const BCL_JOB_PIECES_MAX = 30;

/** 실시간 출력을 한 번에 받는 최대 바이트 */
const BCL_LIVE_CHUNK_MAX_BYTES = 65536;
/** 시도 하나에 쌓는 실시간 출력 최대 바이트 */
const BCL_LIVE_MAX_BYTES = 1048576;

/** 작업 봇 임시 토큰 유지 시간(초). 12시간 */
const BCL_BOT_TOKEN_TTL_S = 43200;
/** 작업 봇 임시 토큰 ref 앞부분 */
const BCL_BOT_TOKEN_REF_PREFIX = 'bluecluster:';
/** 작업마다 보여 주는 봇 API 기록 최대 줄 수 */
const BCL_API_LOG_LIMIT = 200;

/** 리더가 태스크마다 고른다는 목표값 */
const BCL_AUTO = 'auto';
/** 모델. 뒤로 갈수록 사용량이 많다 */
const BCL_MODELS = ['haiku', 'sonnet', 'opus', 'fable', 'mythos'];
/** 추론 깊이. 뒤로 갈수록 높다 */
const BCL_EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];
/** 목표 모델을 고르지 않았을 때 */
const BCL_MODEL_DEFAULT = BCL_AUTO;
/** 목표 추론 깊이를 고르지 않았을 때 */
const BCL_EFFORT_DEFAULT = BCL_AUTO;
