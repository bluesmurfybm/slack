@echo off
chcp 65001 >nul
rem ============================================================================
rem  EnvLog 사무실 중계 — 대학 테스트서버는 블루소프트 사무실 IP 에서만 접속을 받으므로
rem  SSH 엔진(envlogd)을 사무실 PC 에서 돌리고, 포털 서버가 그 엔진을 역방향 SSH 터널로 쓴다.
rem
rem    브라우저 → 포털 api.php → 127.0.0.1:8766 ──(역방향 터널)──▶ 이 PC 의 envlogd → 대학 테스트서버
rem
rem  이 창 하나가 ① envlogd(127.0.0.1:8766, 유휴 종료 없음) ② plink 역방향 터널(끊기면 다시 연결) 을 돌린다.
rem  포털 서버 config.php 에는 'envlog_autostart' => false 를 둔다(서버에서 자기 데몬을 띄우지 않도록).
rem  서버 sshd 는 기본값(AllowTcpForwarding yes)이면 된다. 터널은 서버의 127.0.0.1 에만 묶인다.
rem  엔진 출력은 var\relay.log 에 남는다 (접속 실패 원인을 나중에 볼 수 있게).
rem
rem  비밀번호 정기 변경(csmspwcycle)도 이 엔진 프로세스 안에서 같이 돈다 — 따로 띄울 것이 없다.
rem  ..\..\csmspwcycle\worker\.env 가 있을 때만 켜진다(.env.example 참고). 로그는 csmspwcycle\worker\var\worker.log
rem  슬랙 티켓 AI 의 조치 작업기(slackai)도 같다 — ..\..\slackai\worker\.env 에 SLACKAI_ACTION_ALLOW 를 적었을 때만 켜진다.
rem ============================================================================
setlocal
set PORTAL_HOST=8.230.4.174
rem 서버 호스트키 지문 — 서버를 옮기면 IP 와 함께 바꾼다. -batch 는 저장된 호스트키가 없으면 바로 끝나므로 여기서 직접 준다
set PORTAL_HOSTKEY=SHA256:t9uUFRBZRUsfqdKuD3mIY5+QkCdXhedQYOXzmjQxGLI
set PORTAL_USER=amitoa
set PORTAL_KEY=G:\01_Bluesoft\0000_iWorks\02_산출물\gcp_key.ppk
set PORT=8766
set PLINK=plink
rem PATH 에 없으면 흔한 설치 위치를 차례로 본다 (PuTTY, HeidiSQL 동봉 plink). 뒤에 있는 것이 이긴다 — HeidiSQL 쪽이 더 새 버전(0.83)이라 마지막에
where plink >nul 2>&1 || for %%P in ("C:\Program Files (x86)\PuTTY\plink.exe" "C:\Program Files\PuTTY\plink.exe" "D:\Program Files\PuTTY\plink.exe" "%LOCALAPPDATA%\Programs\HeidiSQL\plink.exe" "C:\Program Files\HeidiSQL\plink.exe" "D:\Program Files\HeidiSQL\plink.exe") do if exist "%%~P" set "PLINK=%%~P"

cd /d "%~dp0"
if not exist "%PLINK%" where "%PLINK%" >nul 2>&1 || (
  echo [알림] plink 를 찾지 못했습니다. PuTTY 를 설치하거나 위 PLINK 변수에 plink.exe 경로를 적어 주세요.
  pause & exit /b 1
)
if not exist "%PORTAL_KEY%" (
  echo [알림] 키 파일이 없습니다: %PORTAL_KEY%
  pause & exit /b 1
)
if not exist venv\Scripts\python.exe (
  echo [준비] 파이썬 가상환경을 만들고 패키지를 설치합니다 ^(처음 한 번^)...
  python -m venv venv && venv\Scripts\python.exe -m pip install -q -r requirements.txt || (echo [오류] 준비 실패 & pause & exit /b 1)
)
if not exist var mkdir var

title EnvLog 사무실 중계 (envlogd + 터널 → %PORTAL_HOST%)
echo ========================================================
echo   EnvLog 사무실 중계 실행 중 - 이 창을 닫으면 포털의 EnvLog 가 멈춥니다.
echo   엔진: 127.0.0.1:%PORT%  (로그: var\relay.log)
echo   터널: %PORTAL_USER%@%PORTAL_HOST% 의 127.0.0.1:%PORT% ← 이 PC
echo ========================================================

rem ① 엔진 — 최소화된 창에서 백그라운드. 유휴 종료 끔(중계 PC 는 계속 떠 있어야 한다)
set ENVLOG_EXIT_IDLE=0
set ENVLOG_PORT=%PORT%
del var\status.txt >nul 2>&1
start "EnvLog 엔진 (envlogd)" /min cmd /c "venv\Scripts\python.exe envlogd.py --port %PORT% >> var\relay.log 2>&1"

rem ② 역방향 터널 — 끊기면 10초 뒤 다시 연결
rem 엔진이 시작하면서 적어 둔 동작 상태(var\status.txt)를 보여 준다. 20초 안에 안 생기면 엔진이 뜨지 못한 것이다
set WAITED=0
:waitstatus
if exist var\status.txt goto showstatus
if %WAITED% geq 20 goto nostatus
set /a WAITED+=1
timeout /t 1 /nobreak >nul
goto waitstatus
:showstatus
echo   지금 이 엔진에서 도는 것:
type var\status.txt
echo ========================================================
goto loop
:nostatus
echo   [알림] 엔진이 20초 안에 뜨지 않았습니다. var\relay.log 끝부분을 확인하세요.
echo ========================================================

:loop
echo [%date% %time%] 터널 연결...
"%PLINK%" -ssh -batch -N -hostkey "%PORTAL_HOSTKEY%" -i "%PORTAL_KEY%" -R 127.0.0.1:%PORT%:127.0.0.1:%PORT% %PORTAL_USER%@%PORTAL_HOST%
echo [%date% %time%] 터널이 끊겼습니다 ^(plink 종료 코드 %errorlevel%^). 10초 뒤 다시 연결합니다. (Ctrl+C 로 종료)
timeout /t 10 /nobreak >nul
goto loop
