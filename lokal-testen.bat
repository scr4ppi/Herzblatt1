@echo off
chcp 65001 >nul
cd /d "%~dp0"

echo ================================================================
echo   Herzblatt - Lokale Vorschau & Team-Kalender Test
echo ================================================================
echo.

where php >nul 2>&1
if %errorlevel%==0 (
    echo [OK] PHP gefunden! Starte echten lokalen Webserver inkl. termine.php ...
    echo.
    echo   Website:    http://localhost:8000
    echo   Team-Panel: http://localhost:8000/#team  ^(oder 5x Klick aufs © im Footer^)
    echo   Passwort:   Herzblatt2026!
    echo.
    echo Zum Beenden einfach dieses Fenster schliessen ^(oder Strg+C druecken^).
    echo.
    start "" "http://localhost:8000"
    php -S localhost:8000
) else (
    echo [INFO] Kein lokales PHP installiert - oeffne index.html direkt im Browser.
    echo        Der eingebaute Lokal-Testmodus ist automatisch aktiv!
    echo.
    echo   Team-Panel oeffnen: 5x schnell auf das © ganz unten im Footer klicken
    echo                       ^(oder #team an die Adresse im Browser anhaengen^)
    echo   Test-Passwort:      Herzblatt2026!
    echo.
    echo Tipp: Alle Aenderungen werden lokal im Browser gespeichert ^(bleiben nach F5^).
    echo       Auf eurem Strato-Webspace speichert das Panel automatisch in termine.json.
    echo.
    start "" "%~dp0index.html"
    pause
)
