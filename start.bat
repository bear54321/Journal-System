@echo off
cd /d "%~dp0"

set "PHP="
set "OPTS="
if exist "%~dp0php\php.exe" (
  set "PHP=%~dp0php\php.exe"
  set OPTS=-c "%~dp0php\php.ini" -d extension_dir="%~dp0php\ext" -d extension=intl -d curl.cainfo="%~dp0php\cacert.pem" -d openssl.cafile="%~dp0php\cacert.pem"
)
if not defined PHP (
  where php >nul 2>nul
  if not errorlevel 1 set "PHP=php"
)
if not defined PHP (
  if exist "C:\xampp\php\php.exe" set "PHP=C:\xampp\php\php.exe"
)
if not defined PHP (
  echo PHP not found.
  echo Put a portable PHP in the "php" folder next to this file, or install PHP / XAMPP.
  pause
  exit /b 1
)

rem OCR uses Chandra only (GPU host, reached through an SSH tunnel on port 8767). Tesseract (ocr\server.py) is no longer started.
rem The tunnel starts only when the key file exists, so no password prompt pops up. See ocr\deploy\README.txt for the one-time setup.
if exist "%USERPROFILE%\.ssh\id_ed25519_chandra_leo" (
  if exist "%~dp0ocr\start-chandra-tunnel.bat" start "Chandra Tunnel" /min cmd /c "%~dp0ocr\start-chandra-tunnel.bat"
) else (
  echo [Note] Chandra key file not found - OCR is off. Run ocr\setup-chandra-auto.bat once, or start ocr\start-chandra-tunnel.bat by hand.
)

rem Allow large uploads (cropped TOC PDF built in the browser is sent to uploadToc.php; PHP default is only 2M)
set OPTS=%OPTS% -d upload_max_filesize=100M -d post_max_size=110M

echo Journal system: http://localhost:8080/index.php
echo Close this window to stop the server.
start "" http://localhost:8080/index.php
"%PHP%" %OPTS% -S localhost:8080 -t "%~dp0"
pause
