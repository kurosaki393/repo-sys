@echo off
REM نسخة احتياطية يومية: قاعدة البيانات + الصور. جدولها في "جدولة المهام" مرة يومياً.
set ROOT=%~dp0..
set DEST=%ROOT%\storage\backups
if not exist "%DEST%" mkdir "%DEST%"
for /f %%i in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd"') do set D=%%i
C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --triggers reports_system > "%DEST%\db-%D%.sql"
powershell -NoProfile -Command "Compress-Archive -Path '%ROOT%\storage\uploads\*' -DestinationPath '%DEST%\uploads-%D%.zip' -Force"
echo Backup done: %DEST%
