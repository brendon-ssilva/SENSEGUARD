@echo off
setlocal DisableDelayedExpansion
title SenseGuard - Gerador de dados
pushd "%~dp0" || goto failed
if exist ".venv\Scripts\python.exe" goto dependencies
echo Criando ambiente Python local...
py -3.13 -m venv .venv
if not errorlevel 1 goto dependencies
py -3.12 -m venv .venv
if not errorlevel 1 goto dependencies
python -c "import sys; sys.exit(0 if sys.version_info[:2] in [(3,12),(3,13)] else 1)"
if errorlevel 1 goto python_missing
python -m venv .venv
if errorlevel 1 goto failed
:dependencies
".venv\Scripts\python.exe" -c "import sys, tkinter; sys.exit(0 if sys.version_info[:2] in [(3,12),(3,13)] else 1)"
if errorlevel 1 goto python_missing
if not exist ".venv\senseguard-requirements.txt" goto install
fc /b "requirements.txt" ".venv\senseguard-requirements.txt" >nul
if errorlevel 1 goto install
".venv\Scripts\python.exe" -c "import mysql.connector, bcrypt"
if errorlevel 1 goto install
goto run
:install
echo Instalando dependencias do gerador; internet pode ser necessaria.
".venv\Scripts\python.exe" -m pip install -r requirements.txt
if errorlevel 1 goto failed
copy /y "requirements.txt" ".venv\senseguard-requirements.txt" >nul
if errorlevel 1 goto failed
:run
echo Use o banco de TESTE indicado por PREPARAR_TESTE.bat.
".venv\Scripts\python.exe" main.py
if errorlevel 1 goto failed
popd
exit /b 0
:python_missing
echo Instale Python 3.12 ou 3.13 com Tkinter. Se a .venv estiver invalida, renomeie a pasta e tente novamente.
goto failed
:failed
echo Nao foi possivel iniciar o gerador. Confira as mensagens acima.
pause
exit /b 1
