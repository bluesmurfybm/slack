@echo off
rem 티켓 AI 워커 실행. 설정은 같은 폴더의 .env
chcp 65001 >nul
cd /d "%~dp0"
python run_worker.py %*
