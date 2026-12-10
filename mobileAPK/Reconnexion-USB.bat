@echo off
setlocal
set "ADB=%ANDROID_HOME%\platform-tools\adb.exe"
if not exist "%ADB%" set "ADB=%LOCALAPPDATA%\Android\Sdk\platform-tools\adb.exe"
if not exist "%ADB%" (
    echo ADB introuvable. Verifie le SDK Android du PC.
    pause
    exit /b 1
)

"%ADB%" -d reverse tcp:8000 tcp:8000
if errorlevel 1 (
    echo Telephone USB indisponible. Deverrouille-le et accepte le debogage USB si demande.
    pause
    exit /b 1
)

echo Tunnel OMtek remis en place sur le port 8000.
echo Tu peux relancer la connexion dans l'application.
