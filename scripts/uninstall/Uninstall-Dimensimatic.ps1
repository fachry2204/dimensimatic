param([string]$InstallDir = 'C:\dimensimatic')
# Uninstaller for DimensiMatic. The launcher copies this file to %TEMP% first,
# so the install folder can be removed while the script itself is running.
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Windows.Forms

$InstallDir = [System.IO.Path]::GetFullPath($InstallDir).TrimEnd('\')
if (-not (Test-Path -LiteralPath (Join-Path $InstallDir 'artisan'))) {
    [System.Windows.Forms.MessageBox]::Show("Instalasi DimensiMatic tidak ditemukan di $InstallDir.", 'Uninstall DimensiMatic', 'OK', 'Error') | Out-Null
    exit 1
}

$confirm = [System.Windows.Forms.MessageBox]::Show("Hapus DimensiMatic dari $InstallDir?", 'Uninstall DimensiMatic', 'YesNo', 'Question')
if ($confirm -ne 'Yes') { exit 0 }

$keepData = [System.Windows.Forms.MessageBox]::Show("Simpan backup data (database, .env, storage) ke folder Documents sebelum dihapus?`n`nYes = simpan backup`nNo = hapus semua data", 'Uninstall DimensiMatic', 'YesNo', 'Question') -eq 'Yes'

# Stop the desktop app, PHP and Node processes that run from the install folder.
# Skip this script's own host shells, which contain the install path in their command line.
Get-CimInstance Win32_Process | Where-Object {
    $_.ProcessId -ne $PID -and
    $_.Name -notin @('cmd.exe', 'powershell.exe', 'pwsh.exe') -and
    (($_.ExecutablePath -and $_.ExecutablePath.StartsWith($InstallDir, [StringComparison]::OrdinalIgnoreCase)) -or
     ($_.CommandLine -and $_.CommandLine.IndexOf($InstallDir, [StringComparison]::OrdinalIgnoreCase) -ge 0))
} | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
Start-Sleep -Seconds 2

if ($keepData) {
    $backup = Join-Path ([Environment]::GetFolderPath('MyDocuments')) ('DimensiMatic-Backup-' + (Get-Date -Format 'yyyyMMdd-HHmmss'))
    New-Item -ItemType Directory -Path $backup -Force | Out-Null
    foreach ($item in @('.env', 'automation-worker\.env', 'database', 'storage')) {
        $source = Join-Path $InstallDir $item
        if (Test-Path -LiteralPath $source) {
            $destination = Join-Path $backup $item
            New-Item -ItemType Directory -Path (Split-Path -Parent $destination) -Force | Out-Null
            Copy-Item -LiteralPath $source -Destination $destination -Recurse -Force
        }
    }
}

# Remove shortcuts and the Add/Remove Programs entry created by the installer.
@(
    (Join-Path ([Environment]::GetFolderPath('Desktop')) 'Dimensimatic.lnk'),
    (Join-Path ([Environment]::GetFolderPath('Programs')) 'Dimensimatic.lnk'),
    (Join-Path ([Environment]::GetFolderPath('Programs')) 'Uninstall DimensiMatic.lnk')
) | ForEach-Object { Remove-Item -LiteralPath $_ -Force -ErrorAction SilentlyContinue }
Remove-Item -Path 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\Dimensimatic' -Recurse -Force -ErrorAction SilentlyContinue

# Windows can keep runtime files locked for a moment after the processes stop.
$removed = $false
for ($attempt = 1; $attempt -le 5 -and -not $removed; $attempt++) {
    try {
        Remove-Item -LiteralPath $InstallDir -Recurse -Force
        $removed = $true
    } catch {
        Start-Sleep -Seconds 2
    }
}

if ($removed) {
    $message = 'DimensiMatic berhasil dihapus.'
    if ($keepData) { $message += "`n`nBackup data: $backup" }
    [System.Windows.Forms.MessageBox]::Show($message, 'Uninstall DimensiMatic', 'OK', 'Information') | Out-Null
} else {
    [System.Windows.Forms.MessageBox]::Show("Sebagian file di $InstallDir masih terkunci. Tutup DimensiMatic dari Task Manager lalu hapus folder itu secara manual.", 'Uninstall DimensiMatic', 'OK', 'Warning') | Out-Null
    exit 1
}
