@echo off
setlocal
REM Caption operator: satu klik memasang update ke disk lokal lalu membuka BCM Print Agent.
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0bcm_print_agent.ps1" -SyncToLocal
if errorlevel 1 (
  echo.
  echo Instalasi BCM Print Agent gagal. Baca pesan yang tampil lalu coba lagi.
  pause
  exit /b 1
)
exit /b 0
