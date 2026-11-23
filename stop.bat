@echo off
rem Stop the PHP server on port 8080 (use this if start.bat says the port is in use)
for /f "tokens=5" %%p in ('netstat -ano ^| findstr ":8080" ^| findstr "LISTENING"') do taskkill /F /PID %%p
rem Also stop the local OCR service on port 8765
for /f "tokens=5" %%p in ('netstat -ano ^| findstr ":8765" ^| findstr "LISTENING"') do taskkill /F /PID %%p
rem Stop the Chandra tunnel: close its retry-loop window first, then the ssh process on port 8767
taskkill /F /FI "WINDOWTITLE eq Chandra Tunnel*" >nul 2>nul
for /f "tokens=5" %%p in ('netstat -ano ^| findstr ":8767" ^| findstr "LISTENING"') do taskkill /F /PID %%p
echo Done.
pause
