@echo off
setlocal
cd /d "%~dp0"
if not defined PHP_BIN set "PHP_BIN=php"
if exist "%~dp0runtime\php\php.exe" set "PHP_BIN=%~dp0runtime\php\php.exe"
"%PHP_BIN%" -r "exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 3 && extension_loaded('pdo_sqlite') ? 0 : 1);" >nul 2>nul
if errorlevel 1 (
    echo PHP 8.3 with pdo_sqlite is required.
    echo Enable extension=pdo_sqlite in php.ini and add PHP to PATH.
    echo Or set PHP_BIN to the full path of php.exe.
    pause
    exit /b 1
)
echo http://127.0.0.1:5500
echo Press Ctrl+C to stop.
"%PHP_BIN%" -d post_max_size=150M -d memory_limit=512M -S 127.0.0.1:5500 router.php
pause
