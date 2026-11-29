@echo off
chcp 65001 > nul
title Emploi du Temps - Serveur Web
echo ================================================================
echo   🎓 Application Emploi du Temps (PlanifProf)
echo ================================================================
echo.
echo Base utilisee : bddipeig
echo Demarrage du serveur sur http://127.0.0.1:8000
echo.
echo Ouverture automatique dans votre navigateur...
start http://127.0.0.1:8000
echo.
echo Appuyez sur Ctrl+C pour arreter le serveur.
echo ================================================================
cd /d "%~dp0"
php -S 127.0.0.1:8000 server.php
pause
