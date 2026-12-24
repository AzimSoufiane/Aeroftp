@echo off
rem AeroFTP - double-cliquez pour lancer (Windows).
setlocal
cd /d "%~dp0aeroftp"
set "PHP=php"
if exist "php\php.exe" set "PHP=php\php.exe"
"%PHP%" -v >nul 2>&1
if errorlevel 1 (
    echo.
    echo  PHP est introuvable ou ne demarre pas.
    echo  Telechargez "PHP for Windows" ^(Zip, x64 Thread Safe^) sur windows.php.net,
    echo  puis decompressez-le dans le dossier : %~dp0aeroftp\php
    echo  Si une erreur parle de VCRUNTIME140.dll, installez "Microsoft Visual C++ Redistributable" x64.
    echo.
    pause
    exit /b 1
)
rem Le PHP fourni n'a pas de php.ini : les extensions du client FTP sont chargees ici.
set "EXT="
if exist "php\ext\php_curl.dll" if not exist "php\php.ini" set "EXT=-d extension_dir=php\ext -d extension=curl -d extension=openssl -d extension=sodium"
if "%AEROFTP_PORT%"=="" set "AEROFTP_PORT=47800"
if not exist data mkdir data
title AeroFTP
echo.
echo   AeroFTP est lance. Ne fermez pas cette fenetre.
echo   Interface : http://localhost:%AEROFTP_PORT%
echo.
start "" /b "%PHP%" bin\discovery.php
start "" /b "%PHP%" %EXT% bin\ftp-worker.php
if "%AEROFTP_NO_BROWSER%"=="" start "" cmd /c "timeout /t 2 >nul & start http://localhost:%AEROFTP_PORT%"
"%PHP%" %EXT% -d post_max_size=64M -d enable_post_data_reading=0 -d memory_limit=512M -d max_execution_time=0 -d display_errors=0 -S 0.0.0.0:%AEROFTP_PORT% -t public public\index.php 2> data\server.log
