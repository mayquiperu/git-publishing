@echo off
rem ============================================================
rem  Publicador de plugins - GitHub   (Windows)
rem  Doble clic para arrancar. No necesita XAMPP ni instalar PHP:
rem  usa el PHP portatil que viene en la carpeta php\.
rem
rem  Uso desde una consola:
rem     Publicador.bat            inicia en el puerto 8123
rem     Publicador.bat 9000       inicia en otro puerto
rem ============================================================
chcp 65001 >nul
setlocal EnableExtensions

set "DIR=%~dp0"
set "PORT=8123"
if not "%~1"=="" set "PORT=%~1"
set "URL=http://127.0.0.1:%PORT%/"
set "PHP=%DIR%php\php.exe"

title Publicador de plugins - GitHub

if not exist "%PHP%" (
    echo.
    echo  No se encontro el PHP portatil en:
    echo     %PHP%
    echo.
    echo  Descomprime el ZIP entero. No sirve sacar solo el archivo .bat:
    echo  tiene que quedar junto a la carpeta php\ y a index.php.
    echo.
    pause
    exit /b 1
)

rem Si PHP no arranca, casi siempre falta el VC++ Redistributable.
"%PHP%" -v >nul 2>&1
if errorlevel 1 (
    echo.
    echo  PHP no pudo arrancar. Lo mas probable es que falte el
    echo  Microsoft Visual C++ Redistributable 2015-2022, version x64.
    echo.
    echo     https://aka.ms/vs/17/release/vc_redist.x64.exe
    echo.
    echo  Descargalo, instalalo y vuelve a ejecutar este archivo.
    echo.
    pause
    exit /b 1
)

rem Si esta aplicacion ya corre en este puerto, solo abrimos el navegador.
powershell -NoProfile -Command "try { $c = (Invoke-WebRequest -UseBasicParsing -Uri '%URL%' -TimeoutSec 3).Content; if ($c -like '*Publicador de plugins*') { exit 0 } else { exit 1 } } catch { exit 1 }" >nul 2>&1
if not errorlevel 1 (
    echo Ya estaba en marcha: %URL%
    start "" "%URL%"
    exit /b 0
)

echo Arrancando el servidor en %URL% ...
start "Publicador de plugins (servidor)" /min "%PHP%" -S 127.0.0.1:%PORT% -t "%DIR%."

rem Esperamos a que responda, como mucho 10 segundos.
set "_n=0"
:espera
ping -n 2 127.0.0.1 >nul
set /a _n+=1
powershell -NoProfile -Command "try { $c = (Invoke-WebRequest -UseBasicParsing -Uri '%URL%' -TimeoutSec 3).Content; if ($c -like '*Publicador de plugins*') { exit 0 } else { exit 1 } } catch { exit 1 }" >nul 2>&1
if not errorlevel 1 goto listo
if %_n% geq 5 goto fallo
goto espera

:listo
echo.
echo  Servidor en marcha: %URL%
echo  Configuracion y token: %APPDATA%\github-publisher\config.json
echo  Primera vez: pega el token en el navegador y marca "Guardar token".
echo  Para pararlo: cierra la ventana "Publicador de plugins (servidor)".
echo.
start "" "%URL%"
exit /b 0

:fallo
echo.
echo  El servidor no respondio en %URL%.
echo.
echo  Casi siempre es una de estas dos cosas:
echo    1. El puerto %PORT% lo ocupa otro programa. Prueba:  Publicador.bat 9000
echo    2. Falta algun archivo del paquete. Mira la ventana del servidor.
echo.
pause
exit /b 1
