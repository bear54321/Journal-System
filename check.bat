@echo off
rem Run all checks (read-only): PHP syntax, JS syntax, tests and code conventions.
rem Usage: double-click, or run "check.bat" in a terminal. Exit code 0 = all passed.
cd /d "%~dp0"

where node >nul 2>nul
if errorlevel 1 (
  echo Node.js not found. Install Node.js, then run this again.
  if not "%CHECK_NOPAUSE%"=="1" pause
  exit /b 1
)

set "PHP="
if exist "%~dp0php\php.exe" set "PHP=%~dp0php\php.exe"
if not defined PHP (
  where php >nul 2>nul
  if not errorlevel 1 set "PHP=php"
)
if not defined PHP (
  if exist "C:\xampp\php\php.exe" set "PHP=C:\xampp\php\php.exe"
)
if not defined PHP (
  echo PHP not found. Put a portable PHP in the "php" folder, or install PHP / XAMPP.
  if not "%CHECK_NOPAUSE%"=="1" pause
  exit /b 1
)

node "%~dp0eval\tools\check-all.js" "%PHP%"
set "RC=%errorlevel%"
if not "%CHECK_NOPAUSE%"=="1" pause
exit /b %RC%
