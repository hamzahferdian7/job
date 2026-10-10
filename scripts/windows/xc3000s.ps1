param(
    [string]$ConfigPath = (Join-Path $PSScriptRoot "xc3000s.config.json"),
    [switch]$SelfTest,
    [switch]$CheckConfig,
    [switch]$InstallUi,
    [switch]$DebugUi,
    [switch]$LegacyMonitor,
    [switch]$SyncToLocal,
    [string]$LocalInstallPath = "C:\RaytoolSoftware\XC3000S Monitor"
)

<#
.SYNOPSIS
    Bridge event XC3000S ke Galeri Sisa Bahan Dashboard BCM.

.DESCRIPTION
    Caption bisnis: script membaca AheadLog asli atau log terstruktur buatan
    WinPy, mengirim status belum/sedang/sudah cutting, dan melampirkan screenshot
    jendela mesin. Event gagal tersimpan lokal lalu dicoba lagi secara idempoten.
#>

Set-StrictMode -Version 2.0
$ErrorActionPreference = "Stop"
$script:LauncherLogPath = $null

# Caption update satu klik: runtime tetap lokal, sedangkan Fiber hanya menjadi
# master source. Semua file diverifikasi sebelum source lokal mulai diganti.
function Sync-Xc3000LocalPackage {
    $target = [System.IO.Path]::GetFullPath($LocalInstallPath)
    $targetRoot = [System.IO.Path]::GetPathRoot($target)
    if ($target.StartsWith("\\") -or [string]::IsNullOrWhiteSpace($targetRoot) -or $target.TrimEnd('\') -eq $targetRoot.TrimEnd('\')) {
        throw "Target instalasi lokal tidak aman: $target"
    }

    $programFiles = @(
        "xc3000s.ps1",
        "xc3000s_operator.py",
        "UPDATE OTOMATIS DAN JALANKAN.vbs",
        ".xc3000s-webhook-token"
    )
    foreach ($name in $programFiles) {
        if (-not (Test-Path -LiteralPath (Join-Path $PSScriptRoot $name) -PathType Leaf)) {
            throw "Paket Fiber tidak lengkap: $name"
        }
    }

    if (-not (Test-Path -LiteralPath $target -PathType Container)) {
        New-Item -ItemType Directory -Path $target -Force | Out-Null
    }
    $debugDirectory = Join-Path $target "debug"
    if (-not (Test-Path -LiteralPath $debugDirectory -PathType Container)) {
        New-Item -ItemType Directory -Path $debugDirectory -Force | Out-Null
    }
    $updateLog = Join-Path $debugDirectory "xc3000s-update.log"
    $sourceRoot = [System.IO.Path]::GetFullPath($PSScriptRoot).TrimEnd('\')
    $targetComparable = $target.TrimEnd('\')
    $sourceIsLocal = [string]::Equals($sourceRoot, $targetComparable, [StringComparison]::OrdinalIgnoreCase)
    $changedFiles = New-Object System.Collections.Generic.List[string]
    if (-not $sourceIsLocal) {
        foreach ($name in $programFiles) {
            $source = Join-Path $PSScriptRoot $name
            $destination = Join-Path $target $name
            if (-not (Test-Path -LiteralPath $destination -PathType Leaf) -or
                (Get-FileHash -Algorithm SHA256 -LiteralPath $source).Hash -ne (Get-FileHash -Algorithm SHA256 -LiteralPath $destination).Hash) {
                $changedFiles.Add($name)
            }
        }
    }

    $staging = $null
    try {
        if ($changedFiles.Count -gt 0) {
            $staging = Join-Path $target (".update-" + [Guid]::NewGuid().ToString("N"))
            New-Item -ItemType Directory -Path $staging -Force | Out-Null
            foreach ($name in $changedFiles) {
                $source = Join-Path $PSScriptRoot $name
                $temporary = Join-Path $staging $name
                Copy-Item -LiteralPath $source -Destination $temporary -Force
                if ((Get-FileHash -Algorithm SHA256 -LiteralPath $source).Hash -ne (Get-FileHash -Algorithm SHA256 -LiteralPath $temporary).Hash) {
                    throw "Verifikasi salinan gagal: $name"
                }
            }
            foreach ($name in $changedFiles) {
                Move-Item -LiteralPath (Join-Path $staging $name) -Destination (Join-Path $target $name) -Force
            }
            Add-Content -LiteralPath $updateLog -Encoding UTF8 -Value ("[{0}] [OK] {1} file berubah; source Fiber tersalin dan terverifikasi." -f (Get-Date -Format "yyyy-MM-dd HH:mm:ss"), $changedFiles.Count)
        }
        else {
            Add-Content -LiteralPath $updateLog -Encoding UTF8 -Value ("[{0}] [OK] Tidak ada update; langsung memastikan agent aktif." -f (Get-Date -Format "yyyy-MM-dd HH:mm:ss"))
        }

        # Caption penyederhanaan: dua launcher lama dihapus hanya dari target
        # XC3000S yang eksplisit karena seluruh fungsinya sudah digabung di updater.
        foreach ($obsoleteName in @("JALANKAN MONITOR.bat", "JALANKAN MONITOR TANPA JENDELA.vbs")) {
            $obsoletePath = Join-Path $target $obsoleteName
            if (Test-Path -LiteralPath $obsoletePath -PathType Leaf) {
                Remove-Item -LiteralPath $obsoletePath -Force
            }
        }

        # Caption handoff: PS1 lokal dijalankan tersembunyi dan ditunggu sampai
        # pemeriksaan agent selesai agar dua klik tidak saling berlomba.
        $localScript = Join-Path $target "xc3000s.ps1"
        $shell = New-Object -ComObject WScript.Shell
        try {
            $command = "powershell.exe -NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$localScript`""
            $launcherExitCode = $shell.Run($command, 0, $true)
            if ($launcherExitCode -ne 0) {
                throw "Launcher lokal berhenti dengan exit code $launcherExitCode."
            }
        }
        finally {
            [void][Runtime.InteropServices.Marshal]::ReleaseComObject($shell)
        }
    }
    catch {
        Add-Content -LiteralPath $updateLog -Encoding UTF8 -Value ("[{0}] [ERROR] {1}" -f (Get-Date -Format "yyyy-MM-dd HH:mm:ss"), $_.Exception.Message)
        throw
    }
    finally {
        if ($null -ne $staging -and (Test-Path -LiteralPath $staging -PathType Container)) {
            Remove-Item -LiteralPath $staging -Recurse -Force
        }
    }
}

if ($SyncToLocal) {
    $updateMutex = [System.Threading.Mutex]::new($false, "Local\BCM-XC3000S-Update")
    $hasMutex = $false
    $syncExitCode = 0
    try {
        $hasMutex = $updateMutex.WaitOne(0)
        if ($hasMutex) {
            Sync-Xc3000LocalPackage
        }
    }
    catch {
        $syncExitCode = 2
    }
    finally {
        if ($hasMutex) { $updateMutex.ReleaseMutex() }
        $updateMutex.Dispose()
    }
    exit $syncExitCode
}

# Caption runtime lokal: venv, state, antrean, dan agent tidak boleh dibuat pada
# folder Fiber karena drive jaringan dapat hilang saat proses dijalankan elevated.
function Assert-Xc3000LocalFolder {
    $root = [System.IO.Path]::GetPathRoot($PSScriptRoot)
    $isNetwork = $PSScriptRoot.StartsWith("\\")
    if (-not $isNetwork -and -not [string]::IsNullOrWhiteSpace($root)) {
        try {
            $drive = [System.IO.DriveInfo]::GetDrives() | Where-Object { $_.Name -eq $root } | Select-Object -First 1
            $isNetwork = $null -ne $drive -and $drive.DriveType -eq [System.IO.DriveType]::Network
        }
        catch {
            $isNetwork = $false
        }
    }
    if ($isNetwork) {
        throw "Runtime tidak boleh memakai drive jaringan/Fiber. Jalankan UPDATE OTOMATIS DAN JALANKAN.vbs dari Fiber agar source dipasang ke C:\RaytoolSoftware\XC3000S Monitor."
    }
}

# Caption diagnosis: semua tahapan launcher disimpan lokal agar pesan gagal
# tetap tersedia walau VBS tersembunyi selesai; nilai token tidak pernah ditulis.
function Initialize-LauncherLog {
    $debugDirectory = Join-Path $PSScriptRoot "debug"
    if (-not (Test-Path -LiteralPath $debugDirectory -PathType Container)) {
        New-Item -ItemType Directory -Path $debugDirectory -Force | Out-Null
    }
    $script:LauncherLogPath = Join-Path $debugDirectory "xc3000s-launcher.log"
}

# Caption hak akses: admin tidak diperlukan dan dapat membuat konteks drive
# jaringan berbeda dari login operator; peringatan tidak menghentikan recovery.
function Test-MonitorIsElevated {
    try {
        $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
        $principal = New-Object Security.Principal.WindowsPrincipal($identity)
        return $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
    }
    catch {
        return $false
    }
}

<# Caption kompatibilitas: tipe Win32 kecil dipakai hanya untuk mengambil area
jendela XC3000S; script tidak menekan tombol atau mengubah program mesin. #>
if (-not ([System.Management.Automation.PSTypeName]'BcmWindowCapture').Type) {
Add-Type -TypeDefinition @"
using System;
using System.Runtime.InteropServices;
public static class BcmWindowCapture {
    [StructLayout(LayoutKind.Sequential)]
    public struct RECT { public int Left; public int Top; public int Right; public int Bottom; }
    [DllImport("user32.dll")]
    public static extern bool GetWindowRect(IntPtr hWnd, out RECT rect);
}
"@
}
Add-Type -AssemblyName System.Drawing

# Caption log: warna konsisten membedakan sinkron sukses, antre, dan error fatal.
function Write-MonitorLog {
    param([string]$Message, [string]$Level = "INFO")
    $color = switch ($Level) {
        "OK" { "Green" }
        "WARN" { "Yellow" }
        "ERROR" { "Red" }
        default { "Gray" }
    }
    $line = "[{0}] [{1}] {2}" -f (Get-Date -Format "yyyy-MM-dd HH:mm:ss"), $Level, $Message
    Write-Host $line -ForegroundColor $color
    if (-not [string]::IsNullOrWhiteSpace([string]$script:LauncherLogPath)) {
        try { Add-Content -LiteralPath $script:LauncherLogPath -Value $line -Encoding UTF8 -ErrorAction Stop }
        catch { <# Tampilan console tetap berfungsi bila media lokal mendadak read-only. #> }
    }
}

# Caption output native: hasil pip/Python tetap terlihat operator tetapi tidak
# bocor ke success pipeline PowerShell yang dipakai sebagai objek runtime.
function Write-NativeMonitorOutput {
    param([object[]]$Lines)
    foreach ($nativeLine in @($Lines)) {
        if (-not [string]::IsNullOrWhiteSpace([string]$nativeLine)) {
            Write-Host ([string]$nativeLine) -ForegroundColor DarkGray
        }
    }
}

# Caption proses tersembunyi: CreateNoWindow diterapkan langsung pada setiap
# executable console agar Python/pip tidak dapat memunculkan kotak hitam.
function ConvertTo-NativeArgument {
    param([string]$Value)
    if ($null -eq $Value) { return '""' }
    return '"' + $Value.Replace('"', '\"') + '"'
}

function Invoke-HiddenNativeProcess {
    param([string]$FilePath, [string[]]$ArgumentList = @())
    $startInfo = New-Object System.Diagnostics.ProcessStartInfo
    $startInfo.FileName = $FilePath
    $startInfo.Arguments = (($ArgumentList | ForEach-Object { ConvertTo-NativeArgument ([string]$_) }) -join ' ')
    $startInfo.UseShellExecute = $false
    $startInfo.CreateNoWindow = $true
    $startInfo.WindowStyle = [System.Diagnostics.ProcessWindowStyle]::Hidden
    $startInfo.RedirectStandardOutput = $true
    $startInfo.RedirectStandardError = $true
    $process = New-Object System.Diagnostics.Process
    $process.StartInfo = $startInfo
    try {
        [void]$process.Start()
        $stdoutTask = $process.StandardOutput.ReadToEndAsync()
        $stderrTask = $process.StandardError.ReadToEndAsync()
        $process.WaitForExit()
        return [PSCustomObject]@{
            ExitCode = $process.ExitCode
            StandardOutput = $stdoutTask.Result
            StandardError = $stderrTask.Result
        }
    }
    finally {
        $process.Dispose()
    }
}

# Caption hash: event ID stabil mencegah retry offline membuat kartu atau histori ganda.
function Get-Sha256 {
    param([string]$Value)
    $sha = [System.Security.Cryptography.SHA256]::Create()
    try {
        $bytes = [System.Text.Encoding]::UTF8.GetBytes($Value)
        return ([BitConverter]::ToString($sha.ComputeHash($bytes))).Replace("-", "").ToLowerInvariant()
    }
    finally {
        $sha.Dispose()
    }
}

# Caption config ringkas: UI memakai default internal dan membuat config lokal sendiri; file JSON terpisah tidak dibutuhkan di Fiber.
function Read-MonitorConfig {
    if (-not (Test-Path -LiteralPath $ConfigPath -PathType Leaf)) {
        $operatorConfigPath = Join-Path $PSScriptRoot "xc3000s.operator.json"
        if (Test-Path -LiteralPath $operatorConfigPath -PathType Leaf) {
            $config = Get-Content -LiteralPath $operatorConfigPath -Raw -Encoding UTF8 | ConvertFrom-Json
            if (-not $config.PSObject.Properties["capture_window_title"] -and $config.PSObject.Properties["window_title_regex"]) {
                $config | Add-Member -NotePropertyName capture_window_title -NotePropertyValue ([string]$config.window_title_regex) -Force
            }
        }
        else {
            $config = [PSCustomObject]@{
                webhook_url = "https://job.barokahcncmadura.my.id/japi/material-remnants.php?webhook=1"
                webhook_token_env = "BCM_GALERI_WEBHOOK_TOKEN"
                webhook_token_file = ".xc3000s-webhook-token"
                machine_name = if ([string]::IsNullOrWhiteSpace([string]$env:COMPUTERNAME)) { "FIBER-XC3000S" } else { $env:COMPUTERNAME }
                log_path = "C:\RaytoolSoftware\2DCutAhead2.0\Logs\AheadLog.txt"
                poll_interval_ms = 800
                start_at_end = $true
                capture_window_title = "XC3000|2DCutAhead|2[./\\_-]4[./\\_-]24720|Normal\s+cutting"
                capture_on_events = @("FILE_LOADED", "ESTIMATE", "FINISH")
                job_order_pattern = "(?i)(?:JO|JOB)[-_ ]?[A-Z0-9-]+"
            }
        }
    }
    else {
        $config = Get-Content -LiteralPath $ConfigPath -Raw -Encoding UTF8 | ConvertFrom-Json
    }
    $legacyWindowTitles = @(
        "XC3000|2DCutAhead|2\.4\.24720",
        "XC3000|2DCutAhead|2\.4\.24720|Normal\s+cutting"
    )
    if ($config.PSObject.Properties["capture_window_title"] -and $legacyWindowTitles -contains [string]$config.capture_window_title) {
        $config.capture_window_title = "XC3000|2DCutAhead|2[./\\_-]4[./\\_-]24720|Normal\s+cutting"
    }
    # Caption migrasi jaringan: endpoint HTTPS menggantikan port LAN 3003 yang
    # dapat diblokir firewall komputer mesin tanpa mengubah token webhook.
    if ($config.PSObject.Properties["webhook_url"] -and
        [string]$config.webhook_url -eq "http://192.168.1.254:3003/japi/material-remnants.php?webhook=1") {
        $config.webhook_url = "https://job.barokahcncmadura.my.id/japi/material-remnants.php?webhook=1"
    }
    if (-not $config.PSObject.Properties["webhook_url"] -or [string]::IsNullOrWhiteSpace([string]$config.webhook_url)) { throw "webhook_url wajib diisi." }
    if (-not $config.PSObject.Properties["log_path"] -or [string]::IsNullOrWhiteSpace([string]$config.log_path)) { throw "log_path wajib diisi." }
    if (-not $config.PSObject.Properties["webhook_token_env"] -or [string]::IsNullOrWhiteSpace([string]$config.webhook_token_env)) {
        $config | Add-Member -NotePropertyName webhook_token_env -NotePropertyValue "BCM_GALERI_WEBHOOK_TOKEN" -Force
    }
    if (-not $config.PSObject.Properties["webhook_token_file"]) {
        $config | Add-Member -NotePropertyName webhook_token_file -NotePropertyValue ".xc3000s-webhook-token" -Force
    }
    if (-not $config.PSObject.Properties["machine_name"] -or [string]::IsNullOrWhiteSpace([string]$config.machine_name)) {
        $config | Add-Member -NotePropertyName machine_name -NotePropertyValue $env:COMPUTERNAME -Force
    }
    if (-not $config.PSObject.Properties["poll_interval_ms"]) {
        $config | Add-Member -NotePropertyName poll_interval_ms -NotePropertyValue 800 -Force
    }
    if (-not $config.PSObject.Properties["start_at_end"]) {
        $config | Add-Member -NotePropertyName start_at_end -NotePropertyValue $true -Force
    }
    if (-not $config.PSObject.Properties["capture_on_events"]) {
        $config | Add-Member -NotePropertyName capture_on_events -NotePropertyValue @("FILE_LOADED", "ESTIMATE", "FINISH") -Force
    }
    if (-not $config.PSObject.Properties["capture_window_title"]) {
        $config | Add-Member -NotePropertyName capture_window_title -NotePropertyValue "" -Force
    }
    if (-not $config.PSObject.Properties["job_order_pattern"]) {
        $config | Add-Member -NotePropertyName job_order_pattern -NotePropertyValue "(?i)(?:JO|JOB)[-_ ]?[A-Z0-9-]+" -Force
    }
    return $config
}

# Caption pemasangan sederhana: satu PS1 menyiapkan virtual environment dan dependency UI tanpa file BAT/requirements tambahan.
function Initialize-Xc3000CaptureAgent {
    $uiScript = Join-Path $PSScriptRoot "xc3000s_operator.py"
    if (-not (Test-Path -LiteralPath $uiScript -PathType Leaf)) {
        throw "xc3000s_operator.py tidak ditemukan di folder yang sama."
    }
    $venvDirectory = Join-Path $PSScriptRoot ".venv"
    $python = Join-Path $venvDirectory "Scripts\python.exe"
    $pythonw = Join-Path $venvDirectory "Scripts\pythonw.exe"
    if (-not (Test-Path -LiteralPath $python -PathType Leaf)) {
        $launcher = Get-Command "py.exe" -ErrorAction SilentlyContinue
        if ($launcher) {
            $venvResult = Invoke-HiddenNativeProcess $launcher.Source @("-3", "-m", "venv", $venvDirectory)
        }
        else {
            $launcher = Get-Command "python.exe" -ErrorAction SilentlyContinue
            if (-not $launcher) { throw "Python Windows belum terpasang. Install Python 3.11 atau lebih baru." }
            $venvResult = Invoke-HiddenNativeProcess $launcher.Source @("-m", "venv", $venvDirectory)
        }
        Write-NativeMonitorOutput @($venvResult.StandardOutput, $venvResult.StandardError)
        if ($venvResult.ExitCode -ne 0 -or -not (Test-Path -LiteralPath $python -PathType Leaf)) {
            throw "Virtual environment Python gagal dibuat."
        }
    }

    $dependencyMarker = Join-Path $venvDirectory ".bcm-xc-dependencies-v1"
    if (-not (Test-Path -LiteralPath $dependencyMarker -PathType Leaf)) {
        Write-MonitorLog "Memasang pywinauto dan Pillow; proses pertama membutuhkan internet." "INFO"
        $pipResult = Invoke-HiddenNativeProcess $python @("-m", "pip", "install", "--disable-pip-version-check", "pywinauto==0.6.9", "Pillow==12.3.0")
        Write-NativeMonitorOutput @($pipResult.StandardOutput, $pipResult.StandardError)
        if ($pipResult.ExitCode -ne 0) { throw "Dependency UI gagal dipasang." }
        $selfTestResult = Invoke-HiddenNativeProcess $python @($uiScript, "--self-test")
        Write-NativeMonitorOutput @($selfTestResult.StandardOutput, $selfTestResult.StandardError)
        if ($selfTestResult.ExitCode -ne 0) { throw "Self-test aplikasi Python gagal." }
        [System.IO.File]::WriteAllText($dependencyMarker, "pywinauto=0.6.9`nPillow=12.3.0`n", (New-Object System.Text.UTF8Encoding($false)))
    }

    # Caption auto-start: VBS memakai pythonw tanpa console; launcher CMD lama
    # dibuang agar kotak hitam tidak kembali muncul saat operator login Windows.
    $startupDirectory = [Environment]::GetFolderPath([Environment+SpecialFolder]::Startup)
    if (-not [string]::IsNullOrWhiteSpace($startupDirectory)) {
        $startupPath = Join-Path $startupDirectory "BCM-XC3000S-Agent.vbs"
        $escapedPythonw = $pythonw.Replace('"', '""')
        $escapedUiScript = $uiScript.Replace('"', '""')
        $startupContent = (@'
Option Explicit
Dim shell
Set shell = CreateObject("WScript.Shell")
shell.Run Chr(34) & "{0}" & Chr(34) & " " & Chr(34) & "{1}" & Chr(34) & " --agent", 0, False
'@ -f $escapedPythonw, $escapedUiScript)
        [System.IO.File]::WriteAllText($startupPath, $startupContent, (New-Object System.Text.UTF8Encoding($false)))
        $legacyStartupPath = Join-Path $startupDirectory "BCM-XC3000S-Agent.cmd"
        if (Test-Path -LiteralPath $legacyStartupPath -PathType Leaf) {
            Remove-Item -LiteralPath $legacyStartupPath -Force
        }
    }
    return [PSCustomObject]@{ script = $uiScript; python = $python; pythonw = $pythonw }
}

# Caption launcher headless: default hanya menyalakan agent; UI desktop lama
# tersedia khusus -DebugUi agar troubleshooting tidak mengganggu layar mesin.
function Start-Xc3000CaptureAgent {
    Assert-Xc3000LocalFolder
    Initialize-LauncherLog
    Write-MonitorLog "Launcher BCM Monitor XC3000S dimulai dari $PSScriptRoot."
    if (Test-MonitorIsElevated) {
        Write-MonitorLog "Launcher berjalan sebagai Administrator. Untuk pemakaian berikutnya cukup double-click biasa." "WARN"
    }
    $runtime = Initialize-Xc3000CaptureAgent
    if ($InstallUi) {
        Write-MonitorLog "Dependency, self-test, dan auto-start agent siap." "OK"
        return
    }
    if (-not (Test-Path -LiteralPath $runtime.pythonw -PathType Leaf)) { throw "pythonw.exe tidak ditemukan di virtual environment." }

    # Caption upgrade tanpa console: pythonw menghentikan versi lama, menunggu
    # lock lepas, lalu menulis hasil terstruktur untuk log launcher PowerShell.
    $ensureStateDirectory = Join-Path $PSScriptRoot ".state"
    if (-not (Test-Path -LiteralPath $ensureStateDirectory -PathType Container)) {
        New-Item -ItemType Directory -Path $ensureStateDirectory -Force | Out-Null
    }
    $ensureResultPath = Join-Path $ensureStateDirectory "xc3000s-ensure-result.json"
    if (Test-Path -LiteralPath $ensureResultPath -PathType Leaf) {
        Remove-Item -LiteralPath $ensureResultPath -Force
    }
    $agentResult = Invoke-HiddenNativeProcess $runtime.pythonw @($runtime.script, "--ensure-agent", "--result-file", $ensureResultPath)
    $agentMessage = "Pemeriksaan agent selesai."
    if (Test-Path -LiteralPath $ensureResultPath -PathType Leaf) {
        try {
            $ensureResult = Get-Content -LiteralPath $ensureResultPath -Raw -Encoding UTF8 | ConvertFrom-Json
            if (-not [string]::IsNullOrWhiteSpace([string]$ensureResult.message)) { $agentMessage = [string]$ensureResult.message }
        }
        catch {
            $agentMessage = "Hasil pemeriksaan agent tidak dapat dibaca."
        }
    }
    Write-MonitorLog $agentMessage $(if ($agentResult.ExitCode -eq 0) { "OK" } else { "ERROR" })
    if ($agentResult.ExitCode -ne 0) {
        throw "Agent lama gagal dihentikan atau agent baru gagal aktif; lihat debug\xc3000s-launcher.log dan debug\xc3000s-agent.log."
    }
    if ($DebugUi) {
        & $runtime.python $runtime.script
        if ($LASTEXITCODE -ne 0) { throw "Aplikasi UI berhenti dengan exit code $LASTEXITCODE." }
        return
    }
    Write-MonitorLog "Agent tangkap layar aktif tanpa jendela. Pantau dari Dashboard web Galeri Sisa Bahan." "OK"
}

# Caption secret: satu resolver dipakai mode monitor dan pemeriksaan config tanpa pernah mencetak nilai token.
function Get-WebhookToken {
    param([object]$Config)
    $tokenName = [string]$Config.webhook_token_env
    $webhookToken = [Environment]::GetEnvironmentVariable($tokenName, "Process")
    if ([string]::IsNullOrWhiteSpace($webhookToken)) { $webhookToken = [Environment]::GetEnvironmentVariable($tokenName, "User") }
    if ([string]::IsNullOrWhiteSpace($webhookToken)) { $webhookToken = [Environment]::GetEnvironmentVariable($tokenName, "Machine") }
    if ([string]::IsNullOrWhiteSpace($webhookToken) -and -not [string]::IsNullOrWhiteSpace([string]$Config.webhook_token_file)) {
        $tokenPath = [string]$Config.webhook_token_file
        if (-not [System.IO.Path]::IsPathRooted($tokenPath)) { $tokenPath = Join-Path $PSScriptRoot $tokenPath }
        if (Test-Path -LiteralPath $tokenPath -PathType Leaf) {
            $webhookToken = (Get-Content -LiteralPath $tokenPath -Raw -Encoding UTF8).Trim()
        }
    }
    if ([string]::IsNullOrWhiteSpace($webhookToken)) {
        throw "Token webhook tidak ditemukan di environment $tokenName maupun webhook_token_file. Sinkronisasi dihentikan."
    }
    return $webhookToken
}

# Caption state: posisi file dan sesi cutting bertahan setelah restart tanpa membaca ulang histori lama.
function New-MonitorState {
    return [PSCustomObject]@{
        offset = 0L
        initialized = $false
        current_file = ""
        cut_session_id = ""
        cutting_active = $false
        has_estimate = $false
        last_event_type = ""
        profile_text = ""
    }
}

function Read-MonitorState {
    param([string]$StatePath)
    if (-not (Test-Path -LiteralPath $StatePath -PathType Leaf)) { return New-MonitorState }
    try {
        $loaded = Get-Content -LiteralPath $StatePath -Raw -Encoding UTF8 | ConvertFrom-Json
        $defaults = New-MonitorState
        foreach ($property in $defaults.PSObject.Properties.Name) {
            if (-not $loaded.PSObject.Properties[$property]) {
                $loaded | Add-Member -NotePropertyName $property -NotePropertyValue $defaults.$property -Force
            }
        }
        return $loaded
    }
    catch {
        Write-MonitorLog "State rusak, mulai dengan state baru: $($_.Exception.Message)" "WARN"
        return New-MonitorState
    }
}

# Caption atomik: state ditulis ke file sementara lalu diganti agar mati listrik tidak menghasilkan JSON setengah.
function Save-MonitorState {
    param([object]$State, [string]$StatePath)
    $directory = Split-Path -Parent $StatePath
    if (-not (Test-Path -LiteralPath $directory -PathType Container)) {
        New-Item -ItemType Directory -Path $directory -Force | Out-Null
    }
    $temporary = "$StatePath.tmp"
    [System.IO.File]::WriteAllText($temporary, ($State | ConvertTo-Json -Depth 5), (New-Object System.Text.UTF8Encoding($false)))
    Move-Item -LiteralPath $temporary -Destination $StatePath -Force
}

# Caption sesi: FILE_LOADED/ESTIMATE berikutnya mendapat identitas baru tetapi semua event dalam satu cutting tetap menyatu.
function Start-CutSession {
    param([object]$State, [string]$MachineName)
    $seed = "{0}|{1}|{2}|{3}" -f $MachineName, $State.current_file, (Get-Date).ToUniversalTime().ToString("o"), ([Guid]::NewGuid().ToString("N"))
    $State.cut_session_id = "xc:" + (Get-Sha256 $seed).Substring(0, 56)
    $State.cutting_active = $false
    $State.has_estimate = $false
}

# Caption parser: event mengikuti referensi rev6 WinPy; ESTIMATE bukan FINISH dan START dapat berarti resume.
function Convert-LogLineToEvent {
    param([string]$Line, [object]$State, [string]$MachineName)
    $clean = $Line.Trim()
    if ($clean.Length -lt 3) { return $null }

    if ($clean -match '^\d{4}-\d{2}-\d{2}\|\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?\|([A-Z_]+)\|(.*)$') {
        $event = $Matches[1].ToUpperInvariant()
        $value = $Matches[2].Trim()
        if ($event -eq "FILE_LOADED") {
            $State.current_file = $value
            Start-CutSession $State $MachineName
        }
        elseif ($event -eq "ESTIMATE") {
            if ([string]::IsNullOrWhiteSpace([string]$State.cut_session_id) -or $State.last_event_type -eq "FINISH") {
                Start-CutSession $State $MachineName
            }
            $State.has_estimate = $true
        }
        elseif ($event -eq "START") { $State.cutting_active = $true }
        elseif ($event -eq "FINISH") { $State.cutting_active = $false }
        $State.last_event_type = $event
        return [PSCustomObject]@{ event = $event; value = $value; raw_log = $clean }
    }

    if ($clean -match '(?i)Identify\s+graphics\s*[:\s]*(.+)$') {
        $State.current_file = $Matches[1].Trim()
        Start-CutSession $State $MachineName
        $State.last_event_type = "FILE_LOADED"
        return [PSCustomObject]@{ event = "FILE_LOADED"; value = $State.current_file; raw_log = $clean }
    }
    if ($clean -match '(?i)Have select\s+(\d+)\s+object.*?Size[:\s]*([0-9.,，x\s]+)') {
        $value = "{0} objects, Size: {1}" -f $Matches[1], (($Matches[2] -replace '[，,x\s]+', 'x').Trim('x'))
        return [PSCustomObject]@{ event = "SELECTION"; value = $value; raw_log = $clean }
    }
    if ($clean -match '(?i)Estimate Processing Time[:\s]*([0-9minsh.]+).*?Estimated Cut Time[^0-9]*([0-9minsh.]+)') {
        if ([string]::IsNullOrWhiteSpace([string]$State.cut_session_id) -or $State.last_event_type -eq "FINISH") {
            Start-CutSession $State $MachineName
        }
        $State.has_estimate = $true
        $State.last_event_type = "ESTIMATE"
        return [PSCustomObject]@{ event = "ESTIMATE"; value = ("Total: {0}, Cut: {1}" -f $Matches[1], $Matches[2]); raw_log = $clean }
    }
    if ($clean -match '(?i)Pierce Number[:\s]*(\d+).*?Cutting length[:\s]*([0-9.]+).*?Total Length[:\s]*([0-9.]+)') {
        return [PSCustomObject]@{ event = "CUTTING_INFO"; value = ("Pierce: {0}, Cut: {1}mm, Total: {2}mm" -f $Matches[1], $Matches[2], $Matches[3]); raw_log = $clean }
    }
    if ($clean -match '(?i)(Start|Pause|Stop|Back|Forward|Continue|Reusme|Resume|Blow)->Pressed') {
        $button = $Matches[1].ToUpperInvariant()
        if ($button -eq "START" -or $button -eq "REUSME" -or $button -eq "RESUME") {
            $State.cutting_active = $true
            $State.last_event_type = "START"
            return [PSCustomObject]@{ event = "START"; value = "RESUME"; raw_log = $clean }
        }
        if ($button -eq "PAUSE") {
            $State.last_event_type = "PAUSE"
            return [PSCustomObject]@{ event = "PAUSE"; value = "PRESSED"; raw_log = $clean }
        }
        if ($button -eq "STOP") {
            $State.cutting_active = $false
            $State.last_event_type = "STOP"
            return [PSCustomObject]@{ event = "STOP"; value = "PRESSED"; raw_log = $clean }
        }
        return [PSCustomObject]@{ event = "CONTROL"; value = "${button}_PRESSED"; raw_log = $clean }
    }
    if ($clean -match '(?i)Cleared alarms') {
        return [PSCustomObject]@{ event = "ALARM_CLEARED"; value = "Alarms cleared"; raw_log = $clean }
    }
    if ($clean -match '(?i)(ALARM|Active:|alarm)') {
        $State.last_event_type = "ALARM"
        return [PSCustomObject]@{ event = "ALARM"; value = $clean.Substring(0, [Math]::Min(500, $clean.Length)); raw_log = $clean }
    }
    if ($clean -match '(?i)Save process parameters succeeded.*MID=(\d+).*TID=([0-9.]+)') {
        $State.profile_text = "MID=$($Matches[1]), TID=$($Matches[2])"
        return [PSCustomObject]@{ event = "PARAMS_SAVED"; value = "$($Matches[1]),$($Matches[2])"; raw_log = $clean }
    }
    if ($clean -match '(?i)Save process parameters') {
        $State.profile_text = $clean.Substring(0, [Math]::Min(4000, $clean.Length))
        return [PSCustomObject]@{ event = "PARAMS_SAVED"; value = $State.profile_text; raw_log = $clean }
    }
    if ($clean -notmatch '(?i)Estimate' -and $clean -match '(?i)Cut(?:ting)?\s*Time[:\s]*([0-9:minsh.]+)' -and ($State.cutting_active -or $State.has_estimate)) {
        $State.cutting_active = $false
        $State.last_event_type = "FINISH"
        return [PSCustomObject]@{ event = "FINISH"; value = "Completed in $($Matches[1])"; raw_log = $clean }
    }
    if ($clean -match '(?i)(Auto|Manual|LookBack|Forward),(Running|Pause|Idle)') {
        return [PSCustomObject]@{ event = "MACHINE_STATE"; value = ("{0}_{1}" -f $Matches[1], $Matches[2]).ToUpperInvariant(); raw_log = $clean }
    }
    return $null
}

# Caption screenshot: hanya membaca piksel jendela XC3000S dan tidak berinteraksi dengan kontrol mesin.
function Save-XcWindowCapture {
    param([object]$Config, [string]$EventName)
    $captureEvents = @($Config.capture_on_events | ForEach-Object { ([string]$_).ToUpperInvariant() })
    if ($captureEvents -notcontains $EventName) { return $null }
    $titlePattern = [string]$Config.capture_window_title
    if ([string]::IsNullOrWhiteSpace($titlePattern)) { return $null }
    try {
        $process = Get-Process | Where-Object { $_.MainWindowHandle -ne 0 -and $_.MainWindowTitle -match $titlePattern } | Select-Object -First 1
        if (-not $process) { return $null }
        $rect = New-Object 'BcmWindowCapture+RECT'
        if (-not [BcmWindowCapture]::GetWindowRect($process.MainWindowHandle, [ref]$rect)) { return $null }
        $width = $rect.Right - $rect.Left
        $height = $rect.Bottom - $rect.Top
        if ($width -lt 100 -or $height -lt 100) { return $null }
        $directory = Join-Path $PSScriptRoot "captures"
        if (-not (Test-Path -LiteralPath $directory -PathType Container)) { New-Item -ItemType Directory -Path $directory -Force | Out-Null }
        $path = Join-Path $directory ((Get-Date -Format "yyyyMMdd-HHmmss") + "-$EventName.png")
        $bitmap = New-Object System.Drawing.Bitmap($width, $height)
        $graphics = [System.Drawing.Graphics]::FromImage($bitmap)
        try {
            $graphics.CopyFromScreen($rect.Left, $rect.Top, 0, 0, $bitmap.Size)
            $bitmap.Save($path, [System.Drawing.Imaging.ImageFormat]::Png)
        }
        finally {
            $graphics.Dispose()
            $bitmap.Dispose()
        }
        return $path
    }
    catch {
        Write-MonitorLog "Screenshot dilewati: $($_.Exception.Message)" "WARN"
        return $null
    }
}

# Caption payload: filename dapat memasok No. JO; field lain tetap dapat dilengkapi dari dashboard.
function New-WebhookPayload {
    param([object]$Event, [object]$State, [object]$Config)
    if ([string]::IsNullOrWhiteSpace([string]$State.cut_session_id)) { Start-CutSession $State ([string]$Config.machine_name) }
    $timestamp = (Get-Date).ToUniversalTime().ToString("o")
    $eventId = Get-Sha256 ("{0}|{1}|{2}|{3}" -f $State.cut_session_id, $Event.event, $Event.raw_log, $timestamp)
    $payload = [ordered]@{
        event_id = $eventId
        event = $Event.event
        value = $Event.value
        raw_log = $Event.raw_log
        timestamp = $timestamp
        machine_name = [string]$Config.machine_name
        cut_session_id = [string]$State.cut_session_id
        external_key = [string]$State.cut_session_id
        source_file = [string]$State.current_file
        profile_text = [string]$State.profile_text
        sheet_width_cm = 120
        sheet_height_cm = 240
    }
    $pattern = [string]$Config.job_order_pattern
    if (-not [string]::IsNullOrWhiteSpace($pattern)) {
        $match = [regex]::Match([string]$State.current_file, $pattern)
        if ($match.Success) { $payload.job_order_number = $match.Value }
    }
    $capturePath = Save-XcWindowCapture $Config ([string]$Event.event)
    if ($capturePath -and (Test-Path -LiteralPath $capturePath -PathType Leaf)) {
        $capture = Get-Item -LiteralPath $capturePath
        if ($capture.Length -le 8MB) {
            $payload.preview_base64 = [Convert]::ToBase64String([System.IO.File]::ReadAllBytes($capture.FullName))
            $payload.preview_mime = "image/png"
            $payload.preview_name = $capture.Name
        }
        else {
            Write-MonitorLog "Screenshot lebih dari 8 MB; event dikirim tanpa gambar." "WARN"
        }
    }
    return $payload
}

# Caption transport: token hanya berada di header dan tidak pernah dicetak ke console atau file antrean.
function Send-WebhookPayload {
    param([object]$Payload, [object]$Config, [string]$Token)
    try {
        $json = $Payload | ConvertTo-Json -Depth 12 -Compress
        $response = Invoke-RestMethod -Uri ([string]$Config.webhook_url) -Method Post -Headers @{ "X-Webhook-Token" = $Token } -ContentType "application/json" -Body $json -TimeoutSec 12 -UseBasicParsing
        return ($response.success -eq $true)
    }
    catch {
        Write-MonitorLog "Webhook gagal untuk $($Payload.event): $($_.Exception.Message)" "WARN"
        return $false
    }
}

# Caption offline: satu JSON per event aman dipindah/dicoba ulang dan nama file hanya memakai hash.
function Queue-WebhookPayload {
    param([object]$Payload, [string]$QueueDirectory)
    if (-not (Test-Path -LiteralPath $QueueDirectory -PathType Container)) {
        New-Item -ItemType Directory -Path $QueueDirectory -Force | Out-Null
    }
    $path = Join-Path $QueueDirectory ("$($Payload.event_id).json")
    [System.IO.File]::WriteAllText($path, ($Payload | ConvertTo-Json -Depth 12), (New-Object System.Text.UTF8Encoding($false)))
    Write-MonitorLog "Event $($Payload.event) disimpan di antrean offline." "WARN"
}

# Caption retry: event tertua dikirim dulu dan hanya dihapus setelah server mengonfirmasi sukses.
function Flush-WebhookQueue {
    param([object]$Config, [string]$Token, [string]$QueueDirectory)
    if (-not (Test-Path -LiteralPath $QueueDirectory -PathType Container)) { return }
    $files = Get-ChildItem -LiteralPath $QueueDirectory -Filter "*.json" -File | Sort-Object LastWriteTime | Select-Object -First 10
    foreach ($file in $files) {
        try {
            $payload = Get-Content -LiteralPath $file.FullName -Raw -Encoding UTF8 | ConvertFrom-Json
            if (Send-WebhookPayload $payload $Config $Token) {
                Remove-Item -LiteralPath $file.FullName -Force
                Write-MonitorLog "Retry $($payload.event) berhasil." "OK"
            }
            else { break }
        }
        catch {
            Write-MonitorLog "Antrean $($file.Name) tidak dapat diproses: $($_.Exception.Message)" "ERROR"
            break
        }
    }
}

# Caption pembacaan: file dibuka read-share agar tidak mengunci AheadLog atau log WinPy.
function Read-NewLogLines {
    param([string]$LogPath, [object]$State, [bool]$StartAtEnd)
    if (-not (Test-Path -LiteralPath $LogPath -PathType Leaf)) { return @() }
    $info = Get-Item -LiteralPath $LogPath
    if (-not $State.initialized) {
        $State.offset = if ($StartAtEnd) { $info.Length } else { 0L }
        $State.initialized = $true
        return @()
    }
    if ([long]$State.offset -gt $info.Length) { $State.offset = 0L }
    $stream = New-Object System.IO.FileStream($LogPath, [System.IO.FileMode]::Open, [System.IO.FileAccess]::Read, [System.IO.FileShare]::ReadWrite)
    try {
        [void]$stream.Seek([long]$State.offset, [System.IO.SeekOrigin]::Begin)
        $reader = New-Object System.IO.StreamReader($stream, [System.Text.Encoding]::UTF8, $true, 4096, $true)
        try {
            $lines = New-Object System.Collections.Generic.List[string]
            while (-not $reader.EndOfStream) { $lines.Add($reader.ReadLine()) }
            $State.offset = $stream.Position
            return $lines.ToArray()
        }
        finally { $reader.Dispose() }
    }
    finally { $stream.Dispose() }
}

# Caption utama: monitor tetap hidup saat XC3000S/log belum ada dan selalu mencoba antrean lama lebih dulu.
function Start-Xc3000Monitor {
    $config = Read-MonitorConfig
    $webhookToken = Get-WebhookToken $config

    $stateDirectory = Join-Path $PSScriptRoot ".state"
    $statePath = Join-Path $stateDirectory "xc3000s-state.json"
    $queueDirectory = Join-Path $stateDirectory "pending"
    $state = Read-MonitorState $statePath
    $pollMs = [Math]::Max(250, [Math]::Min(10000, [int]$config.poll_interval_ms))
    Write-MonitorLog "Monitor aktif: $($config.log_path) -> $($config.webhook_url)" "OK"
    Write-MonitorLog "Makna event: ESTIMATE=belum cutting, START=sedang, FINISH=sudah cutting."

    $missingLogNotice = $false
    while ($true) {
        try {
            Flush-WebhookQueue $config $webhookToken $queueDirectory
            if (-not (Test-Path -LiteralPath ([string]$config.log_path) -PathType Leaf)) {
                if (-not $missingLogNotice) {
                    Write-MonitorLog "Menunggu file log: $($config.log_path)" "WARN"
                    $missingLogNotice = $true
                }
                Start-Sleep -Milliseconds $pollMs
                continue
            }
            $missingLogNotice = $false
            $lines = Read-NewLogLines ([string]$config.log_path) $state ([bool]$config.start_at_end)
            foreach ($line in $lines) {
                $event = Convert-LogLineToEvent $line $state ([string]$config.machine_name)
                if (-not $event) { continue }
                $payload = New-WebhookPayload $event $state $config
                if (Send-WebhookPayload $payload $config $webhookToken) {
                    Write-MonitorLog ("{0} terkirim ({1})" -f $event.event, $event.value) "OK"
                }
                else {
                    Queue-WebhookPayload $payload $queueDirectory
                }
            }
            Save-MonitorState $state $statePath
        }
        catch {
            Write-MonitorLog "Loop monitor bermasalah: $($_.Exception.Message)" "ERROR"
        }
        Start-Sleep -Milliseconds $pollMs
    }
}

# Caption self-test: contoh log rev6 memastikan parser dapat diuji tanpa config, jaringan, atau mesin laser.
function Invoke-Xc3000ParserSelfTest {
    # Caption launcher: proses anak wajib selesai dan mengembalikan output tanpa
    # membutuhkan console, sama seperti pip dan pythonw pada komputer mesin.
    $currentPowerShell = (Get-Process -Id $PID).Path
    $hiddenProcessTest = Invoke-HiddenNativeProcess $currentPowerShell @("-NoProfile", "-Command", "Write-Output 'hidden-ok'")
    if ($hiddenProcessTest.ExitCode -ne 0 -or $hiddenProcessTest.StandardOutput.Trim() -ne "hidden-ok") {
        throw "Self-test proses tersembunyi gagal."
    }

    $state = New-MonitorState
    $machine = "SELF-TEST"
    $cases = @(
        @{ line = "2026-09-12|10:00:00.000|FILE_LOADED|C:\Jobs\JO-001.dxf"; event = "FILE_LOADED" },
        @{ line = "Estimate Processing Time: 10min Estimated Cut Time: 8min"; event = "ESTIMATE" },
        @{ line = "Start->Pressed"; event = "START" },
        @{ line = "Cutting Time: 8min"; event = "FINISH" }
    )
    foreach ($case in $cases) {
        $parsed = Convert-LogLineToEvent ([string]$case.line) $state $machine
        if (-not $parsed -or $parsed.event -ne [string]$case.event) {
            throw "Self-test parser gagal untuk event $($case.event)."
        }
    }
    if ($state.last_event_type -ne "FINISH" -or $state.cutting_active) {
        throw "Self-test lifecycle tidak berakhir pada FINISH."
    }
    Write-MonitorLog "PowerShell parser self-test: OK" "OK"
}

# Caption config-check: operator dapat membuktikan URL dan token terbaca tanpa menunggu AheadLog atau mengirim webhook.
function Invoke-Xc3000ConfigCheck {
    $config = Read-MonitorConfig
    $token = Get-WebhookToken $config
    $uri = $null
    if (-not [Uri]::TryCreate([string]$config.webhook_url, [UriKind]::Absolute, [ref]$uri) -or $uri.Scheme -notin @("http", "https")) {
        throw "webhook_url bukan URL HTTP/HTTPS yang valid."
    }
    if ($token.Length -lt 32) { throw "Token webhook terlalu pendek." }
    Write-MonitorLog "Config, URL webhook, dan token lokal terbaca: OK" "OK"
}

if ($CheckConfig) {
    try {
        Invoke-Xc3000ConfigCheck
        exit 0
    }
    catch {
        Write-MonitorLog $_.Exception.Message "ERROR"
        exit 1
    }
}

if ($SelfTest) {
    try {
        Invoke-Xc3000ParserSelfTest
        exit 0
    }
    catch {
        Write-MonitorLog $_.Exception.Message "ERROR"
        exit 1
    }
}

try {
    if ($LegacyMonitor) {
        Start-Xc3000Monitor
    }
    else {
        Start-Xc3000CaptureAgent
    }
}
catch {
    Write-MonitorLog $_.Exception.Message "ERROR"
    exit 2
}
