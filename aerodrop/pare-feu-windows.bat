@echo off
rem Autorise AeroDrop dans le pare-feu Windows (a lancer une seule fois, en administrateur).
net session >nul 2>&1
if errorlevel 1 (
    powershell -Command "Start-Process '%~f0' -Verb RunAs"
    exit /b
)
netsh advfirewall firewall delete rule name="AeroDrop TCP" >nul 2>&1
netsh advfirewall firewall delete rule name="AeroDrop UDP" >nul 2>&1
netsh advfirewall firewall add rule name="AeroDrop TCP" dir=in action=allow protocol=TCP localport=47800 profile=any
netsh advfirewall firewall add rule name="AeroDrop UDP" dir=in action=allow protocol=UDP localport=47801 profile=any
echo.
echo Pare-feu configure pour AeroDrop.
pause
