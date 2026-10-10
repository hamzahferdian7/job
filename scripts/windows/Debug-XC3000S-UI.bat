@echo off
setlocal
cd /d "%~dp0"

REM Caption debugging: mode console mempertahankan traceback bila UI gagal dibuka.
if not exist ".venv\Scripts\python.exe" (
  echo Dependency belum terpasang. Jalankan install-xc3000s-ui.bat dahulu.
  pause
  exit /b 2
)

".venv\Scripts\python.exe" "xc3000s_operator.py"
set "BCM_XC_EXIT=%ERRORLEVEL%"
if not "%BCM_XC_EXIT%"=="0" pause
exit /b %BCM_XC_EXIT%
