@echo off
setlocal

set "PROJECT_ROOT=%~dp0"
set "BACKEND_DIR=%PROJECT_ROOT%backend"
set "FRONTEND_DIR=%PROJECT_ROOT%frontend"

if not exist "%BACKEND_DIR%\artisan" (
    echo [ERROR] Laravel entry point was not found: "%BACKEND_DIR%\artisan"
    exit /b 1
)
if not exist "%FRONTEND_DIR%\package.json" (
    echo [ERROR] Frontend package.json was not found: "%FRONTEND_DIR%\package.json"
    exit /b 1
)
if not exist "%BACKEND_DIR%\vendor\autoload.php" (
    echo [ERROR] Backend dependencies are missing. Run "composer install" in the backend folder first.
    exit /b 1
)
if not exist "%FRONTEND_DIR%\node_modules\.bin\vite.cmd" (
    echo [ERROR] Frontend dependencies are missing. Run "npm install" in the frontend folder first.
    exit /b 1
)
where php >nul 2>&1
if errorlevel 1 (
    echo [ERROR] PHP is not available in PATH.
    exit /b 1
)
where npm >nul 2>&1
if errorlevel 1 (
    echo [ERROR] npm is not available in PATH.
    exit /b 1
)

echo Starting the local HGH Restaurant servers...
start "HGH Backend - localhost:8000" /D "%BACKEND_DIR%" cmd /d /k "php artisan serve --host=127.0.0.1 --port=8000 --tries=1"
start "HGH Vite - localhost:5173" /D "%FRONTEND_DIR%" cmd /d /k "npm run dev"

echo Backend and Vite consoles have been opened.
echo Open http://localhost:8000 after both servers are ready.
echo Vite serves frontend assets on port 5173; the app and callbacks use port 8000.
exit /b 0
