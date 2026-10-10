@echo off
setlocal
cd /d "%~dp0"

REM Caption instalasi: virtual environment menjaga dependency monitor terpisah dari Python aplikasi lain.
where py >nul 2>nul
if errorlevel 1 (
  echo [ERROR] Python Windows tidak ditemukan. Install Python 3.11 atau lebih baru.
  exit /b 2
)

if not exist ".venv\Scripts\python.exe" (
  py -3 -m venv .venv
  if errorlevel 1 exit /b 3
)

".venv\Scripts\python.exe" -m pip install --upgrade pip
if errorlevel 1 exit /b 4
".venv\Scripts\python.exe" -m pip install -r requirements-xc3000s-ui.txt
if errorlevel 1 exit /b 5

REM Caption config: contoh hanya disalin pada pemasangan pertama dan tidak menimpa setting operator.
if not exist "xc3000s.operator.json" copy /Y "xc3000s.operator.example.json" "xc3000s.operator.json" >nul

".venv\Scripts\python.exe" xc3000s_operator.py --self-test
if errorlevel 1 exit /b 6

echo [OK] Instalasi selesai. Jalankan Jalankan-XC3000S-UI.bat
exit /b 0
