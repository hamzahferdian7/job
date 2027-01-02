param(
    [switch]$SyncToLocal,
    [switch]$Check,
    [string]$LocalInstallPath = "$env:LOCALAPPDATA\BCM Print Agent"
)

$ErrorActionPreference = "Stop"

# Token lama dipakai kembali agar pembaruan tidak meminta aktivasi ulang.
function Initialize-BcmToken {
    param([string]$SourceRoot, [string]$TargetRoot, [switch]$ReplaceRejected)
    $tokenPath = Join-Path $TargetRoot ".bcm-print-agent-token"
    if ((Test-Path -LiteralPath $tokenPath -PathType Leaf) -and -not $ReplaceRejected) { return }

    $sourceToken = Join-Path $SourceRoot ".bcm-print-agent-token"
    if (-not $ReplaceRejected -and (Test-Path -LiteralPath $sourceToken -PathType Leaf)) {
        $token = [System.IO.File]::ReadAllText($sourceToken).Trim()
    } else {
        Write-Host "Masukkan token aktivasi yang diberikan secara privat oleh admin Job."
        $secureToken = Read-Host "Token aktivasi" -AsSecureString
        $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secureToken)
        try {
            $token = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer).Trim()
        } finally {
            [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer)
            $secureToken.Dispose()
        }
    }
    if ($token -notmatch '^[0-9a-fA-F]{64}$') {
        throw "Token aktivasi tidak valid. Minta token Print Agent dari admin Job."
    }

    # Token pengganti harus lolos pemeriksaan baca-saja sebelum token sebelumnya ditimpa.
    $stagedPath = $tokenPath
    if ($ReplaceRejected) {
        $api = "https://job.barokahcncmadura.my.id/japi/print-agent.php"
        $settings = Get-Content -Raw -LiteralPath (Join-Path $TargetRoot "bcm-print-agent.json") | ConvertFrom-Json
        if ($settings.api_url -cne $api -or $settings.agent_key -cne "printer-kantor" -or
            $settings.token_file -cne ".bcm-print-agent-token") {
            throw "Konfigurasi lokal bukan konfigurasi standar Printer Kantor. Minta admin memeriksanya."
        }
        try {
            $health = Invoke-RestMethod -Uri "$api`?agent=1&action=health" -TimeoutSec 15 -MaximumRedirection 0 `
                -UserAgent "BCM Print Agent/1.3.2" -Headers @{
                    "Accept" = "application/json"
                    "X-Print-Agent-Key" = "printer-kantor"
                    "X-Print-Agent-Token" = $token
                }
        } catch {
            throw "Token baru gagal diverifikasi. Cek token dan koneksi Dashboard, lalu jalankan installer lagi."
        }
        if ($health.success -ne $true -or $health.agent.agent_key -cne "printer-kantor") {
            throw "Dashboard tidak mengonfirmasi token Printer Kantor."
        }
        $stagedPath = "$tokenPath.$([Guid]::NewGuid().ToString('N')).tmp"
    }

    # Izin dibatasi sebelum isi token ditulis ke disk lokal.
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    New-Item -ItemType File -Path $stagedPath | Out-Null
    try {
        & icacls.exe $stagedPath /inheritance:r /grant:r "*S-1-5-18:(R)" "*S-1-5-32-544:(R)" "*${identity}:(F)" | Out-Null
        if ($LASTEXITCODE -ne 0) { throw "Izin token BCM Print Agent gagal dikunci." }
        [System.IO.File]::WriteAllText($stagedPath, $token, [System.Text.Encoding]::ASCII)
        if ($ReplaceRejected) {
            & icacls.exe $tokenPath /grant:r "*${identity}:(F)" | Out-Null
            if ($LASTEXITCODE -ne 0) { throw "Izin token lama tidak dapat diperbarui." }
            [System.IO.File]::Replace($stagedPath, $tokenPath, [NullString]::Value)
        }
    } catch {
        if (Test-Path -LiteralPath $stagedPath -PathType Leaf) { Remove-Item -LiteralPath $stagedPath -Force }
        throw
    }
}

# File runtime disimpan di disk lokal agar startup tetap tersedia saat FiberData putus.
function Sync-BcmPrintAgent {
    param([string]$SourceRoot, [string]$TargetRoot)
    New-Item -ItemType Directory -Path $TargetRoot -Force | Out-Null
    $required = @("bcm_print_agent.py", "bcm_print_agent_watchdog.py", "bcm_print_agent.ps1")
    $localConfig = Join-Path $TargetRoot "bcm-print-agent.json"
    if (-not (Test-Path -LiteralPath $localConfig -PathType Leaf)) {
        $configSource = Join-Path $SourceRoot "bcm-print-agent.json"
        if (-not (Test-Path -LiteralPath $configSource -PathType Leaf)) {
            $configSource = Join-Path $SourceRoot "bcm-print-agent.example.json"
        }
        Copy-Item -LiteralPath $configSource -Destination $localConfig
    }
    foreach ($name in $required) {
        $source = Join-Path $SourceRoot $name
        Copy-Item -LiteralPath $source -Destination (Join-Path $TargetRoot $name) -Force
    }
    Initialize-BcmToken -SourceRoot $SourceRoot -TargetRoot $TargetRoot
}

# Caption validasi Python: alias Microsoft Store baru dianggap runtime bila
# benar-benar dapat menjalankan Python 3, bukan hanya mengarahkan ke Store.
function Test-BcmPythonConsole {
    param([string]$Executable, [string[]]$PrefixArguments = @())
    if (-not $Executable -or -not (Test-Path -LiteralPath $Executable -PathType Leaf)) { return $false }
    try {
        $versionText = (& $Executable @PrefixArguments --version 2>&1 | Out-String).Trim()
        return $LASTEXITCODE -eq 0 -and $versionText -match '^Python\s+3\.'
    } catch {
        return $false
    }
}

# Caption dependency: launcher dan executable Python divalidasi sebelum dipakai
# agar WindowsApps alias tidak mencegah instalasi Python 3.12 yang sebenarnya.
function Get-BcmPython {
    $py = Get-Command py.exe -ErrorAction SilentlyContinue
    $launcherCandidates = @(
        $(if ($py) { $py.Source }),
        "$env:LOCALAPPDATA\Programs\Python\Launcher\py.exe"
    ) | Where-Object { $_ }
    foreach ($candidate in $launcherCandidates) {
        if (Test-BcmPythonConsole -Executable $candidate -PrefixArguments @('-3')) {
            $pyw = Join-Path (Split-Path $candidate -Parent) "pyw.exe"
            return @($(if (Test-Path -LiteralPath $pyw -PathType Leaf) { $pyw } else { $candidate }), "-3")
        }
    }

    $python = Get-Command python.exe -ErrorAction SilentlyContinue
    $pythonCandidates = @(
        "$env:LOCALAPPDATA\Programs\Python\Python312\python.exe",
        "$env:ProgramFiles\Python312\python.exe",
        "${env:ProgramFiles(x86)}\Python312\python.exe",
        $(if ($python) { $python.Source })
    ) | Where-Object { $_ }
    foreach ($candidate in $pythonCandidates) {
        if (Test-BcmPythonConsole -Executable $candidate) {
            $pythonw = Join-Path (Split-Path $candidate -Parent) "pythonw.exe"
            return @($(if (Test-Path -LiteralPath $pythonw -PathType Leaf) { $pythonw } else { $candidate }))
        }
    }
    throw "Python 3 belum terpasang. Installer akan mencoba memasang Python 3.12 melalui winget."
}

# Caption dependency Python: installer satu klik memasang runtime per-user bila komputer kantor belum memilikinya.
function Install-BcmPythonIfMissing {
    try { return @(Get-BcmPython) } catch { }
    $winget = Get-Command winget.exe -ErrorAction SilentlyContinue
    if (-not $winget) {
        throw "Python 3 belum ada dan winget tidak tersedia. Install Python 3.12, lalu jalankan installer ini lagi."
    }
    # Caption output native: progres winget diarahkan ke layar, bukan ikut menjadi
    # nilai return fungsi yang keliru dibaca sebagai path executable Python.
    Write-Host "Memasang Python 3.12. Mohon tunggu..."
    & $winget.Source install --id Python.Python.3.12 --exact --scope user --silent --accept-package-agreements --accept-source-agreements | Out-Host
    $pythonInstallExitCode = $LASTEXITCODE
    if ($pythonInstallExitCode -ne 0) { throw "Instalasi Python melalui winget gagal (exit $pythonInstallExitCode)." }
    return @(Get-BcmPython)
}

# Caption dependency printer: SumatraPDF dipasang melalui winget hanya bila
# belum ada, karena tool ini menyediakan pengiriman PDF senyap ke printer pilihan.
function Install-BcmSumatraIfMissing {
    $locations = @(
        "$env:ProgramFiles\SumatraPDF\SumatraPDF.exe",
        "${env:ProgramFiles(x86)}\SumatraPDF\SumatraPDF.exe",
        "$env:LOCALAPPDATA\SumatraPDF\SumatraPDF.exe"
    )
    if ($locations | Where-Object { $_ -and (Test-Path -LiteralPath $_ -PathType Leaf) }) { return }
    $winget = Get-Command winget.exe -ErrorAction SilentlyContinue
    if (-not $winget) {
        throw "SumatraPDF belum ada dan winget tidak tersedia. Install SumatraPDF, lalu jalankan installer ini lagi."
    }
    & $winget.Source install --id SumatraPDF.SumatraPDF --exact --silent --accept-package-agreements --accept-source-agreements
    if ($LASTEXITCODE -ne 0) { throw "Instalasi SumatraPDF melalui winget gagal (exit $LASTEXITCODE)." }
}

# Dua pintasan Startup menyalakan agent dan watchdog dari akun pemilik printer.
function Install-BcmStartup {
    param([string]$TargetRoot, [string]$PythonExe, [string]$AgentArguments, [string]$WatchdogArguments)
    $startup = [Environment]::GetFolderPath([Environment+SpecialFolder]::Startup)
    if ([string]::IsNullOrWhiteSpace($startup)) {
        throw "Folder Startup Windows untuk pengguna ini tidak ditemukan."
    }
    New-Item -ItemType Directory -Path $startup -Force | Out-Null
    $shell = New-Object -ComObject WScript.Shell
    $entries = [ordered]@{
        "BCM Print Agent.lnk" = $AgentArguments
        "BCM Print Agent Watchdog.lnk" = $WatchdogArguments
    }
    foreach ($name in $entries.Keys) {
        $path = Join-Path $startup $name
        $shortcut = $shell.CreateShortcut($path)
        $shortcut.TargetPath = $PythonExe
        $shortcut.Arguments = $entries[$name]
        $shortcut.WorkingDirectory = $TargetRoot
        $shortcut.WindowStyle = 7
        $shortcut.Save()
        $saved = $shell.CreateShortcut($path)
        if (-not (Test-Path -LiteralPath $path -PathType Leaf) -or
            $saved.TargetPath -ne $PythonExe -or $saved.Arguments -cne $entries[$name] -or
            $saved.WorkingDirectory -ne $TargetRoot) {
            throw "Pintasan Startup gagal diverifikasi: $name"
        }
    }
    # Launcher lama dibersihkan setelah kedua pintasan baru berhasil diverifikasi.
    $legacyLauncher = Join-Path $startup "BCM Print Agent.vbs"
    if (Test-Path -LiteralPath $legacyLauncher -PathType Leaf) {
        Remove-Item -LiteralPath $legacyLauncher -Force
    }
    return $startup
}

# Instalasi ulang mengganti proses lama yang memakai file agent lokal ini.
function Stop-BcmLocalProcesses {
    param([string]$AgentPath, [string]$WatchdogPath)
    Get-CimInstance Win32_Process -Filter "Name = 'python.exe' OR Name = 'pythonw.exe'" | Where-Object {
        $_.SessionId -eq (Get-Process -Id $PID).SessionId -and $_.CommandLine -and (
            $_.CommandLine.Contains($AgentPath) -or $_.CommandLine.Contains($WatchdogPath)
        )
    } | ForEach-Object {
        $result = Invoke-CimMethod -InputObject $_ -MethodName Terminate
        if ($result.ReturnValue -ne 0 -and (Get-Process -Id $_.ProcessId -ErrorAction SilentlyContinue)) {
            throw "Proses BCM Print Agent lama tidak dapat dihentikan."
        }
    }
}

# Caption argumen proses: setiap path dikutip konsisten agar lokasi lokal dengan spasi tetap aman.
function ConvertTo-BcmArgumentText {
    param([string[]]$Arguments)
    return (($Arguments | ForEach-Object {
        $value = [string]$_
        if ($value -match '[\s"]') { '"' + $value.Replace('"', '\"') + '"' } else { $value }
    }) -join ' ')
}

try {
    Write-Host ""
    Write-Host "============================================================" -ForegroundColor Cyan
    Write-Host " BCM PRINT AGENT - INSTALASI / PEMBARUAN" -ForegroundColor Cyan
    Write-Host " Jangan tutup jendela ini sampai proses selesai." -ForegroundColor Yellow
    Write-Host "============================================================" -ForegroundColor Cyan
    Write-Host ""
    $sourceRoot = $PSScriptRoot
    Write-Host "[1/6] Menyiapkan file aplikasi..."
    if ($SyncToLocal) {
        Sync-BcmPrintAgent -SourceRoot $sourceRoot -TargetRoot $LocalInstallPath
    }
    $runtimeRoot = if ($SyncToLocal) { $LocalInstallPath } else { $sourceRoot }
    Write-Host "      File aplikasi siap." -ForegroundColor Green

    Write-Host "[2/6] Memeriksa SumatraPDF untuk cetak otomatis..."
    Install-BcmSumatraIfMissing
    Write-Host "      SumatraPDF siap." -ForegroundColor Green

    Write-Host "[3/6] Memeriksa Python 3..."
    $pythonCommand = @(Install-BcmPythonIfMissing)
    Write-Host "      Python 3 siap." -ForegroundColor Green

    $scriptPath = Join-Path $runtimeRoot "bcm_print_agent.py"
    $configPath = Join-Path $runtimeRoot "bcm-print-agent.json"
    $baseArguments = @()
    if ($pythonCommand.Count -gt 1) { $baseArguments += $pythonCommand[1] }
    $baseArguments += @($scriptPath, "--config", $configPath)
    $watchdogPath = Join-Path $runtimeRoot "bcm_print_agent_watchdog.py"
    $watchdogArguments = @()
    if ($pythonCommand.Count -gt 1) { $watchdogArguments += $pythonCommand[1] }
    $watchdogArguments += @($watchdogPath, "--config", $configPath)

    # Caption verifikasi installer: token, HTTPS, Edge, SumatraPDF, printer default,
    # dan API diperiksa sinkron; executable console dipakai agar penyebab gagal
    # dapat langsung ditampilkan walau worker harian memakai pythonw tanpa CMD.
    Write-Host "[4/6] Memeriksa token, printer default, Edge, dan koneksi Dashboard..."
    $checkArguments = @($baseArguments) + "--check"
    $checkPythonExe = $pythonCommand[0]
    if ($checkPythonExe -match "(?i)pyw\.exe$") {
        $consolePython = Join-Path (Split-Path $checkPythonExe -Parent) "py.exe"
        if (Test-Path -LiteralPath $consolePython -PathType Leaf) { $checkPythonExe = $consolePython }
    } elseif ($checkPythonExe -match "(?i)pythonw\.exe$") {
        $consolePython = Join-Path (Split-Path $checkPythonExe -Parent) "python.exe"
        if (Test-Path -LiteralPath $consolePython -PathType Leaf) { $checkPythonExe = $consolePython }
    }
    $checkOutput = (& $checkPythonExe @checkArguments 2>&1 | Out-String).Trim()
    $checkExitCode = $LASTEXITCODE
    if ($checkExitCode -ne 0 -and $SyncToLocal -and -not $Check -and
        $checkOutput -match 'HTTP 401: Token Print Agent tidak valid\.') {
        Write-Host "Token yang tersimpan ditolak. Perlu aktivasi ulang." -ForegroundColor Yellow
        Initialize-BcmToken -SourceRoot $sourceRoot -TargetRoot $runtimeRoot -ReplaceRejected
        $checkOutput = (& $checkPythonExe @checkArguments 2>&1 | Out-String).Trim()
        $checkExitCode = $LASTEXITCODE
    }
    if ($checkExitCode -ne 0) {
        $checkDetail = $checkOutput
        try {
            $checkJson = $checkOutput | ConvertFrom-Json -ErrorAction Stop
            if ($checkJson.error) { $checkDetail = [string]$checkJson.error }
        } catch { }
        if (-not $checkDetail) { $checkDetail = "Python berhenti dengan kode $checkExitCode tanpa rincian." }
        throw "Pemeriksaan BCM Print Agent gagal:`n`n$checkDetail"
    }
    $readyPrinter = "printer default Windows"
    try {
        $readyJson = $checkOutput | ConvertFrom-Json -ErrorAction Stop
        if ($readyJson.default_printer) { $readyPrinter = [string]$readyJson.default_printer }
    } catch { }
    Write-Host "      Pemeriksaan lulus. Printer: $readyPrinter" -ForegroundColor Green
    if ($Check) { exit 0 }

    Write-Host "[5/6] Memasang startup otomatis Windows..."
    if (-not $SyncToLocal) { throw "Jalankan INSTALL DAN JALANKAN.bat untuk memasang runtime lokal." }
    $startupAgentArguments = ConvertTo-BcmArgumentText -Arguments (@($baseArguments) + "--minimized")
    $startupWatchdogArguments = ConvertTo-BcmArgumentText -Arguments $watchdogArguments
    $startupFolder = Install-BcmStartup -TargetRoot $runtimeRoot -PythonExe $pythonCommand[0] `
        -AgentArguments $startupAgentArguments -WatchdogArguments $startupWatchdogArguments
    Write-Host "      Startup otomatis siap: $startupFolder" -ForegroundColor Green

    Write-Host "[6/6] Menjalankan BCM Print Agent..."
    Stop-BcmLocalProcesses -AgentPath $scriptPath -WatchdogPath $watchdogPath
    Start-Process -FilePath $pythonCommand[0] -ArgumentList $startupWatchdogArguments -WorkingDirectory $runtimeRoot -WindowStyle Hidden
    Start-Process -FilePath $pythonCommand[0] -ArgumentList (ConvertTo-BcmArgumentText -Arguments $baseArguments) -WorkingDirectory $runtimeRoot
    Write-Host ""
    Write-Host "BERHASIL - BCM Print Agent sedang dibuka." -ForegroundColor Green
    Write-Host "Jendela ini akan tertutup otomatis." -ForegroundColor Green
} catch {
    Write-Host ""
    Write-Host "GAGAL - $($_.Exception.Message)" -ForegroundColor Red
    Write-Host "Ikuti petunjuk pada kotak pesan. Jika belum jelas, kirim fotonya." -ForegroundColor Yellow
    Add-Type -AssemblyName PresentationFramework
    [System.Windows.MessageBox]::Show($_.Exception.Message, "BCM Print Agent", "OK", "Error") | Out-Null
    exit 1
}
