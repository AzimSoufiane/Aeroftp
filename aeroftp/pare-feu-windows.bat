@echo off
rem Autorise AeroFTP dans le pare-feu Windows (a lancer une seule fois, en administrateur).
net session >nul 2>&1
if errorlevel 1 (
    powershell -Command "Start-Process '%~f0' -Verb RunAs"
    exit /b
)
netsh advfirewall firewall delete rule name="AeroFTP TCP" >nul 2>&1
netsh advfirewall firewall delete rule name="AeroFTP UDP" >nul 2>&1
netsh advfirewall firewall add rule name="AeroFTP TCP" dir=in action=allow protocol=TCP localport=47800 profile=any
netsh advfirewall firewall add rule name="AeroFTP UDP" dir=in action=allow protocol=UDP localport=47801 profile=any
echo.
echo Pare-feu configure pour AeroFTP.
pause
