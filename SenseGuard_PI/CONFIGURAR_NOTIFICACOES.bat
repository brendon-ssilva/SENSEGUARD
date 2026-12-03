@echo off
setlocal DisableDelayedExpansion
title SenseGuard - Notificacoes
set "SG_ROOT=%~dp0"
set "SG_SEARCH=%~dp0"
:find_xampp
if exist "%SG_SEARCH%php\php.exe" if exist "%SG_SEARCH%mysql\bin\mysqldump.exe" if exist "%SG_SEARCH%htdocs\" goto found
for %%I in ("%SG_SEARCH%..") do set "SG_PARENT=%%~fI\"
if /i "%SG_PARENT%"=="%SG_SEARCH%" goto missing
set "SG_SEARCH=%SG_PARENT%"
goto find_xampp
:found
powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File "%SG_ROOT%bin\configurar-notificacoes.ps1" "%SG_SEARCH%."
if errorlevel 1 (
    echo.
    echo Configuracao interrompida. Leia a mensagem acima.
    pause
    exit /b 1
)
echo.
echo Confira o resultado acima.
pause
exit /b 0
:missing
echo XAMPP nao encontrado. Extraia o projeto dentro da pasta htdocs do XAMPP.
pause
exit /b 1
