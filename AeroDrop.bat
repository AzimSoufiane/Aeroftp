@echo off
rem AeroDrop - double-cliquez pour lancer (Windows).
setlocal
cd /d "%~dp0aerodrop"
set "PHP=php"
if exist "php\php.exe" set "PHP=php\php.exe"
"%PHP%" -v >nul 2>&1
if errorlevel 1 (
    echo.
    echo  PHP est introuvable.
    echo  Telechargez "PHP for Windows" ^(Zip, x64 Thread Safe^) sur windows.php.net,
    echo  puis decompressez-le dans le dossier : %~dp0aerodrop\php
    echo.
    pause
    exit /b 1
)
if "%AERODROP_PORT%"=="" set "AERODROP_PORT=47800"
if not exist data mkdir data
title AeroDrop
echo.
echo   AeroDrop est lance. Ne fermez pas cette fenetre.
echo   Interface : http://localhost:%AERODROP_PORT%
echo.
start "" /b "%PHP%" bin\discovery.php
start "" cmd /c "timeout /t 2 >nul & start http://localhost:%AERODROP_PORT%"
"%PHP%" -d post_max_size=64M -d memory_limit=512M -d max_execution_time=0 -d display_errors=0 -S 0.0.0.0:%AERODROP_PORT% -t public public\index.php 2> data\server.log
