@echo off
setlocal
cd /d "%~dp0"

REM Caption build: EXE opsional memudahkan komputer yang tidak ingin menjalankan source Python langsung.
if not exist ".venv\Scripts\python.exe" (
  echo Jalankan install-xc3000s-ui.bat terlebih dahulu.
  exit /b 2
)

".venv\Scripts\python.exe" -m pip install "pyinstaller==6.22.2"
if errorlevel 1 exit /b 3
".venv\Scripts\python.exe" -m PyInstaller --noconfirm --clean --onefile --windowed --name "BCM-Monitor-XC3000S" --collect-all pywinauto "xc3000s_operator.py"
if errorlevel 1 exit /b 4

echo [OK] EXE tersedia di dist\BCM-Monitor-XC3000S.exe
exit /b 0
