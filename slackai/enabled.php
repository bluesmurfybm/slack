<?php
/**
 * 티켓 AI 1차 응대(slackai) 설정 읽기. DB 에 접속하지 않는다 — 화면이 켜짐 여부만 볼 때 쓴다.
 *
 * 루트 config.php 의 키 (모두 선택, 없으면 꺼짐):
 *   'slackai_enabled'     => true            켜야 표를 만들고 화면에 패널이 붙는다
 *   'slackai_boards'      => ['F…', …]       새 티켓을 자동 분석할 리스트 ID. 비어 있으면 자동 분석 없음
 *   'slackai_new_days'    => 7               이 일수 안에 만들어진 티켓만 자동 분석
 *   'slackai_daily_usd'   => 10              하루 비용 상한(USD). 넘으면 워커에 일감을 주지 않는다
 *   'slackai_api_key'     => 'sk-ant-…'       회사 Claude API 키. 있으면 서버가 접수 분석을 직접 돌린다(워커 PC 불필요, 쓴 만큼 비용).
 *                                            없으면 분석이 돌지 않는다(요청은 대기로 남는다). 서버 cron: php slackai/run.php
 *   'slackai_slack_token' => 'xox…'          과거 문의의 댓글(처리 내용)을 읽을 토큰. 없으면 댓글 없이 분석
 *   'slackai_post_channel' => 'C…'           분석이 끝나면 요약을 올릴 채널(시험 채널). 티켓 댓글에는 쓰지 않는다
 *   'slackai_post_token'   => 'xoxb-…'       그 채널에 글을 올릴 봇 토큰(chat:write). 둘 중 하나라도 없으면 올리지 않는다
 *   'slackai_post_boards'  => ['F…', …]      실제 티켓 스레드에 답변을 달아도 되는 리스트 ID. 기본은 비어 있다(시험 채널에만 올린다).
 *                                            여기에 넣은 리스트의 티켓은 시험 채널이 아니라 그 티켓의 댓글 스레드에 봇이 단다
 *   'slackai_promote_after'=> 10             초안이 이 횟수만큼 연속으로 고치지 않고 등록돼야 처리 지침을 자동으로 바꿀 수 있다
 *   'slackai_action_mode'  => 'off'          조치 지침 실행: off(기본) | preview(미리 보기만) | apply(실행까지). slackai/lib/actions.php 참고
 *   'slackai_action_target'=> 'test'         조치가 도는 서버: test(기본, 테스트 서버) | ops(운영 1번 서버)
 *   'slackai_action_auto'  => false          자동 조건을 채운 조치를 사람 없이 실행하고 완료 답변까지 단다
 *   'slackai_repeats_weekly' => false        처리 지침에 없는데 자주 들어오는 유형을 주 1회 slackai_post_channel 에 알린다
 *   'slackai_reactions'    => false          봇 답변에 달린 👍/👎 반응을 세어 지표에 넣는다(봇 토큰에 reactions:read 필요)
 *   'slackai_fix_enabled'  => false          수정안: ai-coach 처리 기록의 패치를 이 대학 소스에 맞춰 옮겨(패치 옮기기, lib/port.php) 화면에 올리고 승인·커밋·적용으로 잇는다. 수정 지침을 이어 둔 주제의 티켓에만 생긴다
 *   'slackai_fix_auto'       => false        수정 지침의 적용 방식 "곧바로 운영 서버에 적용" 을 허용한다(꺼져 있으면 확인 후 진행으로 동작)
 *   'slackai_ship_live'      => false        처리 지침 실행의 커밋·운영 배포를 실제로 한다. 꺼져 있으면 시험 실행(저장소·서버를 건드리지 않고 결과를 slackai_post_channel 에 알림)
 *   'slackai_commit_enabled' => false        [승인하고 코드 반영]: 개발자가 승인하면 워커가 커밋·push 한다(git 만). 꺼져 있으면 개발자가 직접 커밋
 *   'slackai_user_key'     => 'off'          사람이 버튼으로 요청한 분석(다시 분석·완료 답변)에 쓸 계정. 기본 off(항상 워커 계정) —
 *                                             개인 API 키는 쓴 만큼 비용이 나가므로 기본으로 쓰지 않는다.
 *                                             prefer: 요청한 사람의 개인 Anthropic 키(portal_users.anthropic_key_enc, EnvLog 에서 등록)가 있으면 그것으로,
 *                                             없으면 워커 계정으로. require: 개인 키가 없으면 요청을 받지 않는다. off: 항상 워커 계정
 *   'slackai_deploy_enabled' => false        [적용(해당 대학에만)] · [모든 대학에 긴급 패치]: 커밋된 수정안을 deploy.py 로 병합·운영 배포
 *   'slackai_practice'     => false          연습 모드: [승인하고 코드 반영]·[적용]·[긴급 패치] 버튼이 모두 나오고 화면은 끝까지 진행되지만,
 *                                             워커는 저장소·서버에 아무것도 하지 않고 가짜 결과(커밋 아이디 0000000…)를 돌려준다. 위 두 설정보다 우선한다
 * 토큰과 API 키는 저장소에 올리지 않는다(config.local.php 에 두고 config.php 가 넘겨받는다).
 */

/** @return array{enabled:bool,boards:string[],new_days:int,daily_usd:float,slack_token:string,post_channel:string,post_token:string,post_boards:string[],promote_after:int} */
function slackai_cfg(?array $cfg = null) {
    if ($cfg === null) $cfg = require __DIR__ . '/../config.php';
    $boards = $cfg['slackai_boards'] ?? [];
    if (!is_array($boards)) $boards = [];
    $postBoards = $cfg['slackai_post_boards'] ?? [];
    if (!is_array($postBoards)) $postBoards = [];
    return [
        'enabled'     => !empty($cfg['slackai_enabled']),
        'boards'      => array_values(array_filter(array_map('strval', $boards), fn($b) => $b !== '')),
        'new_days'    => max(1, (int)($cfg['slackai_new_days'] ?? 7)),
        'daily_usd'   => max(0.0, (float)($cfg['slackai_daily_usd'] ?? 10)),
        'api_key'     => trim((string)($cfg['slackai_api_key'] ?? '')),
        'slack_token' => (string)($cfg['slackai_slack_token'] ?? ''),
        'post_channel' => trim((string)($cfg['slackai_post_channel'] ?? '')),
        'post_token'   => trim((string)($cfg['slackai_post_token'] ?? '')),
        'post_boards'  => array_values(array_filter(array_map('strval', $postBoards), fn($b) => $b !== '')),
        'promote_after' => max(0, (int)($cfg['slackai_promote_after'] ?? 10)),
        'action_mode'  => in_array($cfg['slackai_action_mode'] ?? '', ['preview', 'apply'], true) ? $cfg['slackai_action_mode'] : 'off',
        'action_target' => ($cfg['slackai_action_target'] ?? '') === 'ops' ? 'ops' : 'test',
        'action_auto'  => !empty($cfg['slackai_action_auto']),
        'fix_enabled'  => !empty($cfg['slackai_fix_enabled']),
        'fix_auto'     => !empty($cfg['slackai_fix_auto']),   // 수정 지침의 "곧바로 운영 서버에 적용" 을 허용한다(사람 확인 없이 커밋·배포)
        'user_key'     => in_array($cfg['slackai_user_key'] ?? 'off', ['off', 'prefer', 'require'], true) ? ($cfg['slackai_user_key'] ?? 'off') : 'off',
        // 연습 모드에서는 버튼을 모두 보여 주되 실제로는 아무것도 하지 않는다(slackai/lib/proposals.php 의 practice)
        'practice'     => !empty($cfg['slackai_practice']),
        // 처리 지침 실행의 커밋·운영 배포를 실제로 한다. 꺼져 있으면(기본) 시험 실행: 작업기가 패치가 들어가는지만 확인하고 저장소·서버는 건드리지 않으며, 결과를 시험 채널에 알린다
        'ship_live'    => !empty($cfg['slackai_ship_live']),
        'commit_enabled' => !empty($cfg['slackai_commit_enabled']) || !empty($cfg['slackai_practice']),
        'deploy_enabled' => !empty($cfg['slackai_deploy_enabled']) || !empty($cfg['slackai_practice']),
        'repeats_weekly' => !empty($cfg['slackai_repeats_weekly']),
        'reactions'    => !empty($cfg['slackai_reactions']),
    ];
}

function slackai_enabled() {
    return slackai_cfg()['enabled'];
}
