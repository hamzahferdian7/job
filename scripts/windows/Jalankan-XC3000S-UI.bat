@echo off
setlocal
cd /d "%~dp0"

REM Caption launcher: UI memakai pythonw agar operator tidak mendapat jendela console tambahan.
if not exist ".venv\Scripts\pythonw.exe" (
  echo Dependency belum terpasang. Jalankan install-xc3000s-ui.bat dahulu.
  pause
  exit /b 2
)

start "BCM Monitor XC3000S" ".venv\Scripts\pythonw.exe" "xc3000s_operator.py"
exit /b 0
