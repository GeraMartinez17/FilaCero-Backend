$ErrorActionPreference = 'Stop'

$runtimeDirectory = Join-Path $PSScriptRoot '.local-runtime'
$statePath = Join-Path $runtimeDirectory 'processes.json'

if (-not (Test-Path -LiteralPath $statePath)) {
    Write-Output 'No FilaCero local process state found; nothing to stop.'
    return
}

$processes = ConvertFrom-Json -InputObject (Get-Content -LiteralPath $statePath -Raw)
$phpPath = (Get-Command php -ErrorAction Stop).Source
$gatewayConfig = Join-Path (Split-Path -Parent $PSScriptRoot) 'gateway\nginx\filacero.conf'

function Get-TrackedProcess {
    param([object]$Record)

    $current = Get-Process -Id ([int]$Record.Id) -ErrorAction SilentlyContinue
    if ($null -eq $current) {
        return $null
    }

    if ($current.StartTime.Ticks -ne [long]$Record.StartTimeTicks -or $current.Path -ne $Record.ExecutablePath) {
        return $null
    }

    return $current
}

$workerDirectories = @($processes | Where-Object Role -eq 'worker' | Select-Object -ExpandProperty ServiceDirectory -Unique)
foreach ($serviceDirectory in $workerDirectories) {
    Push-Location $serviceDirectory
    try {
        & $phpPath artisan queue:restart
        if ($LASTEXITCODE -ne 0) {
            Write-Warning "Could not request graceful queue worker shutdown in $serviceDirectory."
        }
    } finally {
        Pop-Location
    }
}

$gatewayRecord = $processes | Where-Object Role -eq 'gateway' | Select-Object -First 1
if ($gatewayRecord) {
    & $gatewayRecord.ExecutablePath -p "$($gatewayRecord.ServiceDirectory)/" -c $gatewayConfig -s quit
    if ($LASTEXITCODE -ne 0) {
        Write-Warning 'Nginx graceful shutdown signal returned an error; tracked processes will be checked and stopped.'
    }

    $gatewayDeadline = (Get-Date).AddSeconds(15)
    while ((Get-Date) -lt $gatewayDeadline) {
        $gatewayListening = @(Get-NetTCPConnection -LocalPort 8000,8080 -State Listen -ErrorAction SilentlyContinue)
        if ($gatewayListening.Count -eq 0) {
            break
        }

        Start-Sleep -Milliseconds 250
    }

    foreach ($port in @(8000, 8080)) {
        foreach ($listener in Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue) {
            $candidate = Get-CimInstance Win32_Process -Filter "ProcessId = $($listener.OwningProcess)" -ErrorAction SilentlyContinue
            if ($candidate.ExecutablePath -eq $gatewayRecord.ExecutablePath) {
                Stop-Process -Id ([int]$candidate.ProcessId) -Force -ErrorAction SilentlyContinue
            }
        }
    }

    $gatewayProcess = Get-TrackedProcess $gatewayRecord
    if ($null -ne $gatewayProcess) {
        Stop-Process -Id ([int]$gatewayRecord.Id) -Force -ErrorAction SilentlyContinue
    }
}

$deadline = (Get-Date).AddSeconds(20)
while ((Get-Date) -lt $deadline) {
    $workersRunning = $false
    foreach ($record in $processes) {
        if ($record.Role -eq 'worker' -and $null -ne (Get-TrackedProcess -Record $record)) {
            $workersRunning = $true
            break
        }
    }

    if (-not $workersRunning) {
        break
    }

    Start-Sleep -Milliseconds 500
}

$serverParents = @($processes | Where-Object Role -eq 'server')
foreach ($record in $serverParents) {
    $current = Get-TrackedProcess $record
    if ($null -ne $current) {
        Stop-Process -Id ([int]$record.Id) -Force
    }
}

foreach ($record in $processes | Where-Object Role -eq 'server-child') {
    $current = Get-TrackedProcess $record
    if ($null -ne $current) {
        Stop-Process -Id ([int]$record.Id) -Force
    }
}

foreach ($record in $serverParents) {
    foreach ($child in Get-CimInstance Win32_Process -Filter "Name = 'php.exe'" -ErrorAction SilentlyContinue) {
        if ($child.ExecutablePath -eq $phpPath -and
            $child.CommandLine -like "*-S 127.0.0.1:$($record.Port)*" -and
            $child.CommandLine -like "*$($record.ServiceDirectory)*") {
            Stop-Process -Id ([int]$child.ProcessId) -Force -ErrorAction SilentlyContinue
        }
    }
}

$serverPorts = @($serverParents | Select-Object -ExpandProperty Port -Unique)
foreach ($port in $serverPorts) {
    $serverRecord = $serverParents | Where-Object { [int]$_.Port -eq [int]$port } | Select-Object -First 1
    foreach ($listener in Get-NetTCPConnection -LocalPort ([int]$port) -State Listen -ErrorAction SilentlyContinue) {
        $candidate = Get-CimInstance Win32_Process -Filter "ProcessId = $($listener.OwningProcess)" -ErrorAction SilentlyContinue
        if ($candidate.ExecutablePath -eq $phpPath -and
            $candidate.CommandLine -like "*-S 127.0.0.1:$port*" -and
            $candidate.CommandLine -like "*$($serverRecord.ServiceDirectory)*") {
            Stop-Process -Id ([int]$candidate.ProcessId) -Force -ErrorAction SilentlyContinue
        }
    }
}

foreach ($record in $processes | Where-Object Role -eq 'worker') {
    $current = Get-TrackedProcess $record
    if ($null -ne $current) {
        Stop-Process -Id ([int]$record.Id) -Force
    }
}

Start-Sleep -Milliseconds 500
$remaining = New-Object System.Collections.Generic.List[string]
foreach ($record in $processes) {
    if ($null -ne (Get-TrackedProcess -Record $record)) {
        $remaining.Add([string]$record.Name)
    }
}

if ($remaining.Count -gt 0) {
    throw "Some managed processes remain: $($remaining -join ', '). State retained at $statePath."
}

Remove-Item -LiteralPath $statePath -Force
Write-Output 'Stopped the managed Laravel servers and queue workers.'
