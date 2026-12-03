$ErrorActionPreference = 'Stop'

$repositoryRoot = Split-Path -Parent $PSScriptRoot
$runtimeDirectory = Join-Path $PSScriptRoot '.local-runtime'
$statePath = Join-Path $runtimeDirectory 'processes.json'
$phpPath = (Get-Command php -ErrorAction Stop).Source
$processes = New-Object System.Collections.Generic.List[object]
$gatewayConfig = Join-Path $repositoryRoot 'gateway\nginx\filacero.conf'

function Resolve-NginxExecutable {
    if ($env:FILACERO_NGINX_EXE -and (Test-Path -LiteralPath $env:FILACERO_NGINX_EXE)) {
        return (Resolve-Path -LiteralPath $env:FILACERO_NGINX_EXE).Path
    }

    $runtimeNginx = Join-Path $runtimeDirectory 'nginx-runtime'
    if (Test-Path -LiteralPath $runtimeNginx) {
        $bundled = Get-ChildItem -LiteralPath $runtimeNginx -Filter 'nginx.exe' -File -Recurse | Select-Object -First 1
        if ($bundled) {
            return $bundled.FullName
        }
    }

    $command = Get-Command nginx -ErrorAction SilentlyContinue
    if ($command) {
        return $command.Source
    }

    throw 'Nginx for Windows is not installed. Run deploy\install-nginx.ps1 or set FILACERO_NGINX_EXE.'
}

$nginxExe = Resolve-NginxExecutable
$nginxHome = Split-Path -Parent $nginxExe

function Get-ProcessRecord {
    param(
        [System.Diagnostics.Process]$Process,
        [string]$Name,
        [string]$Role,
        [string]$ServiceDirectory,
        [string]$ExecutablePath,
        [int]$Port = 0
    )

    $current = Get-Process -Id $Process.Id -ErrorAction Stop
    [pscustomobject]@{
        Name = $Name
        Role = $Role
        Id = $current.Id
        StartTimeTicks = $current.StartTime.Ticks
        ExecutablePath = $ExecutablePath
        ServiceDirectory = $ServiceDirectory
        Port = $Port
    }
}

function Test-ProcessRecord {
    param([object]$Record)

    $current = Get-Process -Id ([int]$Record.Id) -ErrorAction SilentlyContinue

    return $null -ne $current -and
        $current.StartTime.Ticks -eq [long]$Record.StartTimeTicks -and
        $current.Path -eq $Record.ExecutablePath
}

function Stop-StartedProcesses {
    $gatewayRecord = $processes | Where-Object Role -eq 'gateway' | Select-Object -First 1
    if ($gatewayRecord) {
        & $gatewayRecord.ExecutablePath -p "$($gatewayRecord.ServiceDirectory)/" -c $gatewayConfig -s quit 2>$null
        foreach ($port in @(8000, 8080)) {
            foreach ($listener in Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue) {
                $candidate = Get-CimInstance Win32_Process -Filter "ProcessId = $($listener.OwningProcess)" -ErrorAction SilentlyContinue
                if ($candidate.ExecutablePath -eq $gatewayRecord.ExecutablePath) {
                    Stop-Process -Id ([int]$candidate.ProcessId) -Force -ErrorAction SilentlyContinue
                }
            }
        }
    }

    foreach ($record in @($processes | Where-Object Role -eq 'server')) {
        $children = Get-CimInstance Win32_Process -Filter "Name = 'php.exe'" -ErrorAction SilentlyContinue
        foreach ($child in $children) {
            if ($child.CommandLine -like "*-S 127.0.0.1:$($record.Port)*" -and $child.CommandLine -like "*$($record.ServiceDirectory)*") {
                Stop-Process -Id ([int]$child.ProcessId) -Force -ErrorAction SilentlyContinue
            }
        }
    }

    foreach ($record in $processes) {
        if (Test-ProcessRecord $record) {
            Stop-Process -Id ([int]$record.Id) -Force -ErrorAction SilentlyContinue
        }
    }
}

if (Test-Path -LiteralPath $statePath) {
    $existing = Get-Content -LiteralPath $statePath -Raw | ConvertFrom-Json
    if (@($existing | Where-Object { Test-ProcessRecord $_ }).Count -gt 0) {
        throw 'FilaCero local processes are already running. Use deploy\stop-local.ps1 first.'
    }

    Remove-Item -LiteralPath $statePath -Force
}

New-Item -ItemType Directory -Path $runtimeDirectory -Force | Out-Null

$services = @(
    [pscustomobject]@{ Name = 'usuarios'; Port = 8001 },
    [pscustomobject]@{ Name = 'turnos'; Port = 8002 },
    [pscustomobject]@{ Name = 'notificaciones'; Port = 8003 }
)

foreach ($port in @(8000, 8001, 8002, 8003, 8080)) {
    $listener = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, $port)
    try {
        $listener.Start()
    } catch {
        throw "Port $port is already in use; no processes were started."
    } finally {
        $listener.Stop()
    }
}

try {
    foreach ($service in $services) {
        $serviceDirectory = Join-Path $repositoryRoot "services\$($service.Name)"
        $stdoutPath = Join-Path $runtimeDirectory "$($service.Name)-server.out.log"
        $stderrPath = Join-Path $runtimeDirectory "$($service.Name)-server.err.log"
        $arguments = "artisan serve --host=127.0.0.1 --port=$($service.Port)"
        $process = Start-Process -FilePath $phpPath -ArgumentList $arguments -WorkingDirectory $serviceDirectory -WindowStyle Hidden -PassThru -RedirectStandardOutput $stdoutPath -RedirectStandardError $stderrPath
        $processes.Add((Get-ProcessRecord $process $service.Name 'server' $serviceDirectory $phpPath $service.Port))
    }

    foreach ($service in $services) {
        $parent = $processes | Where-Object { $_.Name -eq $service.Name -and $_.Role -eq 'server' } | Select-Object -First 1
        $deadline = (Get-Date).AddSeconds(30)
        $healthy = $false

        while ((Get-Date) -lt $deadline) {
            if (-not (Test-ProcessRecord $parent)) {
                throw "Laravel server '$($service.Name)' exited during startup. Check deploy\.local-runtime logs."
            }

            try {
                $response = Invoke-RestMethod -Uri "http://127.0.0.1:$($service.Port)/internal/health/$($service.Name)" -TimeoutSec 2
                if ($response.status -eq 'ok') {
                    $healthy = $true
                    break
                }
            } catch {
                Start-Sleep -Seconds 1
            }
        }

        if (-not $healthy) {
            throw "Laravel server '$($service.Name)' did not become healthy. Check deploy\.local-runtime logs."
        }

        $children = Get-CimInstance Win32_Process -Filter "Name = 'php.exe'" -ErrorAction SilentlyContinue
        foreach ($child in $children) {
            if ($child.CommandLine -like "*-S 127.0.0.1:$($service.Port)*" -and $child.CommandLine -like "*$($parent.ServiceDirectory)*") {
                $childProcess = Get-Process -Id ([int]$child.ProcessId) -ErrorAction SilentlyContinue
                if ($null -ne $childProcess) {
                    $processes.Add((Get-ProcessRecord $childProcess "$($service.Name)-http" 'server-child' $parent.ServiceDirectory $childProcess.Path $service.Port))
                }
            }
        }
    }

    foreach ($directory in @('logs', 'temp\client_body_temp', 'temp\proxy_temp')) {
        New-Item -ItemType Directory -Path (Join-Path $nginxHome $directory) -Force | Out-Null
    }

    & $nginxExe -p "$nginxHome/" -c $gatewayConfig -t
    if ($LASTEXITCODE -ne 0) {
        throw 'Nginx configuration validation failed.'
    }

    $nginxArguments = '-p "'+$nginxHome+'/" -c "'+$gatewayConfig+'"'
    $nginxProcess = Start-Process -FilePath $nginxExe -ArgumentList $nginxArguments -WorkingDirectory $nginxHome -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $runtimeDirectory 'nginx.out.log') -RedirectStandardError (Join-Path $runtimeDirectory 'nginx.err.log')
    $processes.Add((Get-ProcessRecord $nginxProcess 'gateway' 'gateway' $nginxHome $nginxExe))

    $gatewayDeadline = (Get-Date).AddSeconds(30)
    $gatewayHealthy = $false
    while ((Get-Date) -lt $gatewayDeadline) {
        try {
            $health = Invoke-WebRequest -Uri 'http://127.0.0.1:8080/internal/health/usuarios' -TimeoutSec 2 -UseBasicParsing
            if ([int]$health.StatusCode -eq 200 -and $health.Content -match '"status"\s*:\s*"ok"') {
                $gatewayHealthy = $true
                break
            }
        } catch {
            Start-Sleep -Seconds 1
        }
    }

    if (-not $gatewayHealthy) {
        throw 'Nginx gateway did not become healthy on 127.0.0.1:8000 and 127.0.0.1:8080.'
    }

    $workers = @(
        [pscustomobject]@{ Name = 'turnos-avisos'; Service = 'turnos'; Arguments = 'artisan queue:work database --queue=avisos --sleep=3 --max-time=3600 --memory=96' },
        [pscustomobject]@{ Name = 'notificaciones-correos'; Service = 'notificaciones'; Arguments = 'artisan queue:work database --queue=correos --sleep=3 --max-time=3600 --memory=96' }
    )

    foreach ($worker in $workers) {
        $serviceDirectory = Join-Path $repositoryRoot "services\$($worker.Service)"
        $stdoutPath = Join-Path $runtimeDirectory "$($worker.Name).out.log"
        $stderrPath = Join-Path $runtimeDirectory "$($worker.Name).err.log"
        $process = Start-Process -FilePath $phpPath -ArgumentList $worker.Arguments -WorkingDirectory $serviceDirectory -WindowStyle Hidden -PassThru -RedirectStandardOutput $stdoutPath -RedirectStandardError $stderrPath
        $processes.Add((Get-ProcessRecord $process $worker.Name 'worker' $serviceDirectory $phpPath))
    }

    Start-Sleep -Seconds 2
    $failed = @($processes | Where-Object { $_.Role -eq 'worker' -and -not (Test-ProcessRecord $_) })
    if ($failed.Count -gt 0) {
        throw "Queue worker startup failed: $($failed.Name -join ', '). Check deploy\.local-runtime logs."
    }

    $json = ConvertTo-Json -InputObject $processes.ToArray() -Depth 4
    [System.IO.File]::WriteAllText($statePath, $json, (New-Object System.Text.UTF8Encoding($false)))

    foreach ($service in $services) {
        Write-Output "Healthy: $($service.Name) on 127.0.0.1:$($service.Port)"
    }
    Write-Output 'Healthy: Nginx gateway on 127.0.0.1:8000 and 127.0.0.1:8080'
    Write-Output 'Queue workers started: turnos/avisos and notificaciones/correos.'
    Write-Output "Logs and process state: $runtimeDirectory"
} catch {
    Stop-StartedProcesses
    throw
}
