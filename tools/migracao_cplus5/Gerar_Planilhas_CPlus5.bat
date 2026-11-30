@echo off
rem Nexa Prospero - gera as planilhas de migracao do CPlus5 (somente leitura do banco).
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0GerarPlanilhasCPlus5.ps1"
echo.
pause
