@echo off
rem Upload cataloguing Excel files to the dalib backend. See dalib_upload.py for options.
rem Default: check only (no data written). Examples:
rem   dalib_upload.bat excel\file.xlsx
rem   dalib_upload.bat excel\file.xlsx --mode insert
cd /d "%~dp0"
if "%~1"=="" (
  "%~dp0ocr\python\python.exe" "%~dp0dalib_upload.py" "%~dp0excel"
) else (
  "%~dp0ocr\python\python.exe" "%~dp0dalib_upload.py" %*
)
pause
