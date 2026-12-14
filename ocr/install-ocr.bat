@echo off
rem Sets up local OCR: portable Python (ocr\python) and Tesseract 5 (ocr\tesseract).
rem Safe to run again: anything already there is kept. This file must stay ASCII-only.
cd /d "%~dp0"

set "TESSDATA_URL=https://github.com/tesseract-ocr/tessdata_best/raw/4.1.0"
set "TESS_SETUP_URL=https://github.com/UB-Mannheim/tesseract/releases/download/v5.4.0.20240606/tesseract-ocr-w64-setup-5.4.0.20240606.exe"
set "TESS_INSTALLED=%ProgramFiles%\Tesseract-OCR"

echo [1/3] Portable Python
if exist "python\python.exe" goto packages
echo       Downloading Python 3.11 (about 11 MB) ...
call :get https://www.python.org/ftp/python/3.11.9/python-3.11.9-embed-amd64.zip py.zip
if errorlevel 1 goto failed
powershell -NoProfile -Command "Expand-Archive py.zip -DestinationPath python -Force; Remove-Item py.zip; (Get-Content python\python311._pth) -replace '^#import site','import site' | Set-Content python\python311._pth"
if not exist "python\python.exe" goto failed

:packages
python\python.exe -c "import numpy, cv2" >nul 2>nul
if not errorlevel 1 goto tesseract
echo       Installing numpy and OpenCV (about 60 MB) ...
call :get https://bootstrap.pypa.io/get-pip.py get-pip.py
if errorlevel 1 goto failed
python\python.exe get-pip.py --no-warn-script-location
del get-pip.py
python\python.exe -m pip install --no-warn-script-location numpy==2.4.6 opencv-python-headless==5.0.0.93
if errorlevel 1 goto failed

:tesseract
echo [2/3] Tesseract program
if exist "tesseract\tesseract.exe" goto languages
if not exist "%TESS_INSTALLED%\tesseract.exe" goto need_tesseract
echo       Copying from "%TESS_INSTALLED%" ...
xcopy "%TESS_INSTALLED%" "tesseract\" /E /I /Y /Q >nul
if errorlevel 1 goto failed
rem The installer ships a smaller English model; drop it so step 3 fetches the one we use.
if exist "tesseract\tessdata\eng.traineddata" del "tesseract\tessdata\eng.traineddata"

:languages
echo [3/3] Language files (about 80 MB in total)
if not exist "tesseract\tessdata" mkdir "tesseract\tessdata"
for %%L in (chi_tra chi_sim chi_tra_vert eng rus osd) do call :lang %%L

set "MISSING="
for %%L in (chi_tra chi_sim chi_tra_vert eng rus osd) do if not exist "tesseract\tessdata\%%L.traineddata" set "MISSING=1"
if defined MISSING goto failed
if not exist "tesseract\tessdata\configs\tsv" goto bad_copy
tesseract\tesseract.exe --version >nul 2>nul
if errorlevel 1 goto bad_copy
python\python.exe -c "import numpy, cv2" >nul 2>nul
if errorlevel 1 goto failed
echo.
echo Done. Start the system with start.bat
pause
exit /b 0

:need_tesseract
echo.
echo Tesseract is not installed yet. Do ONE of these, then run this file again:
echo   A. Copy the folder ocr\tesseract from a computer that already works.
echo   B. Download and run this installer, keeping the default folder:
echo      %TESS_SETUP_URL%
pause
exit /b 1

:bad_copy
echo.
echo The ocr\tesseract folder is incomplete. Delete it and run this file again.
pause
exit /b 1

:failed
echo.
echo Setup did not finish. Check the network connection and run this file again.
pause
exit /b 1

:lang
if exist "tesseract\tessdata\%1.traineddata" exit /b 0
echo       %1
call :get %TESSDATA_URL%/%1.traineddata tesseract\tessdata\%1.traineddata
exit /b

rem :get URL FILE  (downloads to FILE.part first, so a broken download is never used)
:get
powershell -NoProfile -Command "$ErrorActionPreference='Stop'; $ProgressPreference='SilentlyContinue'; Invoke-WebRequest -UseBasicParsing '%~1' -OutFile '%~2.part'; Move-Item -Force '%~2.part' '%~2'"
exit /b
