@echo off
rem Copies the uninstaller to %TEMP% so it can delete the install folder it runs from.
set "SOURCE=%~dp0Uninstall-Dimensimatic.ps1"
set "RUNNER=%TEMP%\Uninstall-Dimensimatic-%RANDOM%.ps1"
copy /Y "%SOURCE%" "%RUNNER%" >NUL
powershell -NoProfile -ExecutionPolicy Bypass -STA -File "%RUNNER%" -InstallDir "%~dp0."
del /F /Q "%RUNNER%" >NUL 2>&1
