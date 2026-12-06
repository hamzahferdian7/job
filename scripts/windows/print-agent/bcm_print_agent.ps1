param(
    [switch]$SyncToLocal,
    [switch]$Check,
    [string]$LocalInstallPath = "$env:LOCALAPPDATA\BCM Print Agent"
)

$ErrorActionPreference = "Stop"

# Caption instalasi: source pada drive Property selalu disalin ke disk lokal agar
# pencetakan tetap berjalan ketika share Fiber sedang lambat atau terputus singkat.
function Sync-BcmPrintAgent {
    param([string]$SourceRoot, [string]$TargetRoot)
    New-Item -ItemType Directory -Path $TargetRoot -Force | Out-Null
    $tokenPath = Join-Path $TargetRoot ".bcm-print-agent-token"
    $currentIdentity = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
    # Caption update aman: hanya proses Python yang command line-nya menunjuk agent lokal ini yang dihentikan sebelum file diganti.
    $agentScript = Join-Path $TargetRoot "bcm_print_agent.py"
    Get-CimInstance Win32_Process -ErrorAction SilentlyContinue | Where-Object {
        $_.CommandLine -and $_.CommandLine.Contains($agentScript)
    } | ForEach-Object {
        Invoke-CimMethod -InputObject $_ -MethodName Terminate -ErrorAction SilentlyContinue | Out-Null
    }
    if (Test-Path -LiteralPath $tokenPath -PathType Leaf) {
        # Caption pembaruan token: izin tulis diberikan sementara kepada pemilik
        # installer agar token versi lama dapat diganti, lalu dikunci kembali.
        & icacls.exe $tokenPath /grant:r "${currentIdentity}:(F)" | Out-Null
        if ($LASTEXITCODE -ne 0) {
            throw "Izin token BCM Print Agent lama tidak dapat dibuka untuk pembaruan."
        }
    }
    $required = @(
        "bcm_print_agent.py",
        "bcm_print_agent_watchdog.py",
        "bcm_print_agent.ps1",
        "bcm-print-agent.json",
        ".bcm-print-agent-token"
    )
    foreach ($name in $required) {
        $source = Join-Path $SourceRoot $name
        if (-not (Test-Path -LiteralPath $source -PathType Leaf)) {
            throw "File paket tidak lengkap: $name"
        }
        Copy-Item -LiteralPath $source -Destination (Join-Path $TargetRoot $name) -Force
    }

    # Caption secret Windows: token hanya dapat dibaca SYSTEM, Administrator,
    # dan user yang memasang aplikasi; hak warisan folder publik diputus.
    & icacls.exe $tokenPath /inheritance:r /grant:r "*S-1-5-18:(R)" "*S-1-5-32-544:(R)" "${currentIdentity}:(R)" | Out-Null
    if ($LASTEXITCODE -ne 0) {
        throw "Token BCM Print Agent tersalin tetapi gagal dikunci kembali."
    }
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

# Caption autostart: launcher dibuat di runtime lokal lalu disalin dan
# diverifikasi di Startup agar agent selalu hidup setelah pengguna login.
function Install-BcmStartup {
    param([string]$TargetRoot, [string[]]$PythonCommand)
    $startup = [Environment]::GetFolderPath([Environment+SpecialFolder]::Startup)
    if ([string]::IsNullOrWhiteSpace($startup)) {
        throw "Folder Startup Windows untuk pengguna ini tidak ditemukan."
    }
    if (-not (Test-Path -LiteralPath $startup -PathType Container)) {
        New-Item -ItemType Directory -Path $startup -Force | Out-Null
    }
    $localLauncher = Join-Path $TargetRoot "BCM Print Agent.vbs"
    $startupLauncher = Join-Path $startup "BCM Print Agent.vbs"
    $pythonExe = $PythonCommand[0]
    if ($pythonExe -match "(?i)python\.exe$") {
        $pythonw = Join-Path (Split-Path $pythonExe -Parent) "pythonw.exe"
        if (Test-Path -LiteralPath $pythonw) { $pythonExe = $pythonw }
    }
    $prefix = if ($PythonCommand.Count -gt 1) { $PythonCommand[1] + " " } else { "" }
    $script = Join-Path $TargetRoot "bcm_print_agent.py"
    $watchdog = Join-Path $TargetRoot "bcm_print_agent_watchdog.py"
    $config = Join-Path $TargetRoot "bcm-print-agent.json"
    $content = @"
Set shell = CreateObject("WScript.Shell")
' Caption startup: watchdog tetap tersembunyi, sedangkan agent dibuka diminimalkan setiap user kantor login.
watchdogCommand = Chr(34) & "$pythonExe" & Chr(34) & " $prefix" & Chr(34) & "$watchdog" & Chr(34) & " --config " & Chr(34) & "$config" & Chr(34)
agentCommand = Chr(34) & "$pythonExe" & Chr(34) & " $prefix" & Chr(34) & "$script" & Chr(34) & " --config " & Chr(34) & "$config" & Chr(34) & " --minimized"
shell.Run watchdogCommand, 0, False
shell.Run agentCommand, 0, False
"@
    [System.IO.File]::WriteAllText($localLauncher, $content, [System.Text.Encoding]::ASCII)
    if (-not (Test-Path -LiteralPath $localLauncher -PathType Leaf)) {
        throw "Launcher lokal BCM Print Agent gagal dibuat."
    }
    Copy-Item -LiteralPath $localLauncher -Destination $startupLauncher -Force
    if (-not (Test-Path -LiteralPath $startupLauncher -PathType Leaf)) {
        throw "BCM Print Agent.vbs gagal disalin ke folder Startup Windows."
    }
    $localHash = (Get-FileHash -Algorithm SHA256 -LiteralPath $localLauncher).Hash
    $startupHash = (Get-FileHash -Algorithm SHA256 -LiteralPath $startupLauncher).Hash
    if ($localHash -ne $startupHash) {
        throw "Verifikasi BCM Print Agent.vbs di folder Startup Windows gagal."
    }
    return $startupLauncher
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
    $startupLauncher = Install-BcmStartup -TargetRoot $runtimeRoot -PythonCommand $pythonCommand
    Write-Host "      Startup otomatis siap: $startupLauncher" -ForegroundColor Green

    Write-Host "[6/6] Menjalankan BCM Print Agent..."
    Start-Process -FilePath $pythonCommand[0] -ArgumentList (ConvertTo-BcmArgumentText -Arguments $watchdogArguments)
    Start-Process -FilePath $pythonCommand[0] -ArgumentList (ConvertTo-BcmArgumentText -Arguments $baseArguments)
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
