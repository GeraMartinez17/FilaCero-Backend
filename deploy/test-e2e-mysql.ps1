$ErrorActionPreference = 'Stop'

$repositoryRoot = Split-Path -Parent $PSScriptRoot
$webRoot = Join-Path (Split-Path -Parent $repositoryRoot) 'FilaCero-Web'
$runtimeDirectory = Join-Path $PSScriptRoot '.local-runtime'
$statePath = Join-Path $runtimeDirectory 'processes.json'
$apiBase = 'http://localhost:5173/api/v1'
$publicGateway = 'http://localhost:8000'
$internalGateway = 'http://127.0.0.1:8080'
$mysqlPath = 'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysql.exe'
$results = New-Object System.Collections.Generic.List[object]
$script:LastAuthRequestAt = $null
$script:StartedVite = $null
$script:StoppedNotificationWorker = $false
$script:NotificationWorkerRecord = $null

function Add-Result {
    param([string]$Name, [string]$Status, [string]$Details)

    $results.Add([pscustomobject]@{
        Test = $Name
        Status = $Status
        Details = $Details
    })
}

function Assert-True {
    param([bool]$Condition, [string]$Message)

    if (-not $Condition) {
        throw $Message
    }
}

function Get-ServiceEnv {
    param([string]$Service)

    $path = Join-Path $repositoryRoot "services\$Service\.env"
    if (-not (Test-Path -LiteralPath $path)) {
        throw "Missing services\$Service\.env."
    }

    $values = @{}
    Get-Content -LiteralPath $path | ForEach-Object {
        if ($_ -match '^([^#=]+)=(.*)$') {
            $values[$matches[1]] = $matches[2].Trim('"')
        }
    }

    return $values
}

function Invoke-MySql {
    param([string]$Service, [string]$Query)

    if (-not (Test-Path -LiteralPath $mysqlPath)) {
        throw "MySQL client not found at $mysqlPath."
    }

    $envValues = Get-ServiceEnv $Service
    $env:MYSQL_PWD = $envValues['DB_PASSWORD']
    try {
        $output = & $mysqlPath `
            --protocol=tcp `
            "--host=$($envValues['DB_HOST'])" `
            "--port=$($envValues['DB_PORT'])" `
            "--user=$($envValues['DB_USERNAME'])" `
            "--database=$($envValues['DB_DATABASE'])" `
            --batch --skip-column-names --execute=$Query

        if ($LASTEXITCODE -ne 0) {
            throw "MySQL query failed for schema $($envValues['DB_DATABASE'])."
        }

        return ($output -join "`n")
    } finally {
        Remove-Item Env:\MYSQL_PWD -ErrorAction SilentlyContinue
    }
}

function Invoke-FilaCeroRequest {
    param(
        [string]$Method,
        [string]$Uri,
        [hashtable]$Headers = @{},
        [object]$Body = $null
    )

    $request = @{
        Method = $Method
        Uri = $Uri
        Headers = $Headers
        TimeoutSec = 20
        UseBasicParsing = $true
    }

    if ($Headers.ContainsKey('Cookie')) {
        $webSession = New-Object Microsoft.PowerShell.Commands.WebRequestSession
        $cookieHeader = [string]$Headers['Cookie']
        $Headers.Remove('Cookie')
        foreach ($cookiePair in ($cookieHeader -split ';\s*')) {
            if ($cookiePair -match '^([^=]+)=(.*)$') {
                $cookieName = $matches[1]
                $cookieValue = $matches[2]
                $cookiePath = if ($cookieName -match 'refresh') { '/api/v1/auth/web' } else { '/' }
                $cookie = New-Object System.Net.Cookie($cookieName, $cookieValue, $cookiePath, ([uri]$Uri).Host)
                $webSession.Cookies.Add($cookie)
            }
        }
        $request.WebSession = $webSession
    }

    if ($null -ne $Body) {
        $request.ContentType = 'application/json'
        $request.Body = ConvertTo-Json -InputObject $Body -Depth 10 -Compress
    }

    try {
        $response = Invoke-WebRequest @request
        $statusCode = [int]$response.StatusCode
        $content = [string]$response.Content
        $responseHeaders = $response.Headers
    } catch {
        $errorResponse = $_.Exception.Response
        if ($null -eq $errorResponse) {
            throw
        }

        $statusCode = [int]$errorResponse.StatusCode
        $responseHeaders = $errorResponse.Headers
        $stream = $errorResponse.GetResponseStream()
        if ($null -ne $stream) {
            $reader = New-Object System.IO.StreamReader($stream)
            try {
                $content = $reader.ReadToEnd()
            } finally {
                $reader.Dispose()
            }
        } else {
            $content = ''
        }
    }

    $json = $null
    if (-not [string]::IsNullOrWhiteSpace($content)) {
        try {
            $json = ConvertFrom-Json -InputObject $content
        } catch {
            throw "Expected JSON from $Uri; received non-JSON content."
        }
    }

    return [pscustomobject]@{
        Status = $statusCode
        Json = $json
        Content = $content
        Headers = $responseHeaders
    }
}

function Invoke-AuthRequest {
    param(
        [string]$Method,
        [string]$Uri,
        [hashtable]$Headers = @{},
        [object]$Body = $null
    )

    if ($null -ne $script:LastAuthRequestAt) {
        $elapsed = ((Get-Date) - $script:LastAuthRequestAt).TotalSeconds
        if ($elapsed -lt 6.2) {
            Start-Sleep -Milliseconds ([int]((6.2 - $elapsed) * 1000))
        }
    }

    $response = Invoke-FilaCeroRequest -Method $Method -Uri $Uri -Headers $Headers -Body $Body
    $script:LastAuthRequestAt = Get-Date

    return $response
}

function Assert-Response {
    param($Response, [int]$ExpectedStatus, [string]$Description)

    if ($Response.Status -ne $ExpectedStatus) {
        $errorCode = if ($Response.Json -and $Response.Json.error) { $Response.Json.error.code } else { 'no JSON error code' }
        throw "$Description expected HTTP $ExpectedStatus, received $($Response.Status) ($errorCode)."
    }
}

function Get-CookieValue {
    param($Headers, [string]$Name)

    $setCookie = @($Headers['Set-Cookie']) -join "`n"
    $escapedName = [regex]::Escape($Name)
    $match = [regex]::Match($setCookie, "(?i)(?:^|[,`r`n]\s*)$escapedName=([^;,\r\n]+)")
    if (-not $match.Success) {
        throw "Set-Cookie did not contain $Name."
    }

    return $match.Groups[1].Value
}

function Wait-ForNotification {
    param([int]$TicketId, [string]$Type)

    $deadline = (Get-Date).AddSeconds(30)
    while ((Get-Date) -lt $deadline) {
        $count = Invoke-MySql 'notificaciones' "SELECT COUNT(*) FROM notifications WHERE ticket_id=$TicketId AND type='$Type';"
        if ([int]$count -eq 1) {
            return
        }

        Start-Sleep -Milliseconds 500
    }

    throw "Notification $Type was not persisted for ticket $TicketId within 30 seconds."
}

function New-ParallelApiJob {
    param(
        [string]$GatePath,
        [string]$Uri,
        [string]$Token,
        [int]$EstablishmentId = 0,
        [int]$ServiceId = 0,
        [switch]$CallNext
    )

    $scriptBlock = {
        param($Gate, $RequestUri, $BearerToken, $Establishment, $Service)

        while (-not (Test-Path -LiteralPath $Gate)) {
            Start-Sleep -Milliseconds 25
        }

        $headers = @{ Accept = 'application/json'; Authorization = "Bearer $BearerToken" }
        $body = $null
        if ($Establishment -gt 0) {
            $payload = @{ establishment_id = $Establishment }
            if ($Service -gt 0) {
                $payload.service_id = $Service
            }
            $body = ConvertTo-Json -InputObject $payload -Compress
        }

        try {
            $parameters = @{
                Method = 'Post'
                Uri = $RequestUri
                Headers = $headers
                TimeoutSec = 30
                UseBasicParsing = $true
            }
            if ($null -ne $body) {
                $parameters.ContentType = 'application/json'
                $parameters.Body = $body
            }

            $response = Invoke-WebRequest @parameters
            $json = ConvertFrom-Json -InputObject $response.Content
            [pscustomobject]@{
                Status = [int]$response.StatusCode
                TicketId = if ($json.data) { [int]$json.data.id } else { 0 }
                Number = if ($json.data) { [int]$json.data.number } else { 0 }
                Code = if ($json.data) { [string]$json.data.code } else { '' }
                StaffId = if ($json.data -and $json.data.attended_by_user_id) { [int]$json.data.attended_by_user_id } else { 0 }
                ErrorCode = ''
            }
        } catch {
            $errorResponse = $_.Exception.Response
            if ($null -eq $errorResponse) {
                [pscustomobject]@{ Status = 0; TicketId = 0; Number = 0; Code = ''; StaffId = 0; ErrorCode = $_.Exception.Message }
                return
            }

            $reader = New-Object System.IO.StreamReader($errorResponse.GetResponseStream())
            try {
                $content = $reader.ReadToEnd()
            } finally {
                $reader.Dispose()
            }

            $json = $null
            try { $json = ConvertFrom-Json -InputObject $content } catch {}
            [pscustomobject]@{
                Status = [int]$errorResponse.StatusCode
                TicketId = if ($json -and $json.data) { [int]$json.data.id } else { 0 }
                Number = if ($json -and $json.data) { [int]$json.data.number } else { 0 }
                Code = if ($json -and $json.data) { [string]$json.data.code } else { '' }
                StaffId = if ($json -and $json.data -and $json.data.attended_by_user_id) { [int]$json.data.attended_by_user_id } else { 0 }
                ErrorCode = if ($json -and $json.error) { [string]$json.error.code } else { '' }
            }
        }
    }

    return Start-Job -ScriptBlock $scriptBlock -ArgumentList $GatePath, $Uri, $Token, $EstablishmentId, $ServiceId
}

function Receive-ParallelResults {
    param([System.Collections.IEnumerable]$Jobs)

    $output = New-Object System.Collections.Generic.List[object]
    try {
        foreach ($job in $Jobs) {
            $jobOutput = @(Receive-Job -Job $job -Wait)
            foreach ($item in $jobOutput) {
                $output.Add($item)
            }
        }
    } finally {
        foreach ($job in $Jobs) {
            Remove-Job -Job $job -Force -ErrorAction SilentlyContinue
        }
    }

    return $output.ToArray()
}

function Save-ProcessState {
    param([object[]]$State)

    $json = ConvertTo-Json -InputObject $State -Depth 5
    [System.IO.File]::WriteAllText($statePath, $json, (New-Object System.Text.UTF8Encoding($false)))
}

function Start-NotificationWorker {
    $serviceDirectory = Join-Path $repositoryRoot 'services\notificaciones'
    $phpPath = (Get-Command php -ErrorAction Stop).Source
    $process = Start-Process -FilePath $phpPath `
        -ArgumentList 'artisan queue:work database --queue=correos --sleep=3 --max-time=3600 --memory=96' `
        -WorkingDirectory $serviceDirectory `
        -WindowStyle Hidden -PassThru `
        -RedirectStandardOutput (Join-Path $runtimeDirectory 'notificaciones-correos.out.log') `
        -RedirectStandardError (Join-Path $runtimeDirectory 'notificaciones-correos.err.log')

    Start-Sleep -Seconds 2
    $current = Get-Process -Id $process.Id -ErrorAction SilentlyContinue
    if ($null -eq $current) {
        throw 'Notificaciones queue worker failed to restart.'
    }

    return [pscustomobject]@{
        Name = 'notificaciones-correos'
        Role = 'worker'
        Id = $current.Id
        StartTimeTicks = $current.StartTime.Ticks
        ExecutablePath = $current.Path
        ServiceDirectory = $serviceDirectory
        Port = 0
    }
}

$notificationWorkerNeedsRestart = $false
$viteProcess = $null

try {
    if (-not (Test-Path -LiteralPath $statePath)) {
        if (-not (Test-Path -LiteralPath (Join-Path $runtimeDirectory 'nginx-runtime'))) {
            & (Join-Path $PSScriptRoot 'install-nginx.ps1')
            if ($LASTEXITCODE -ne 0) {
                throw 'Nginx installation failed.'
            }
        }

        & (Join-Path $PSScriptRoot 'start-local.ps1')
        if ($LASTEXITCODE -ne 0) {
            throw 'Local services failed to start.'
        }
    }

    $serviceEnvs = @{}
    foreach ($service in @('usuarios', 'turnos', 'notificaciones')) {
        $envValues = Get-ServiceEnv $service
        Assert-True ($envValues['DB_CONNECTION'] -eq 'mysql') "$service is not configured for MySQL."
        Assert-True ($envValues['APP_KEY'] -match '^base64:') "$service APP_KEY is missing."
        $serviceEnvs[$service] = $envValues
    }

    Assert-True ($serviceEnvs['usuarios']['DB_DATABASE'] -eq 'filacero_usuarios') 'Usuarios DB_DATABASE does not match the FilaCero schema.'
    Assert-True ($serviceEnvs['turnos']['DB_DATABASE'] -eq 'filacero_turnos') 'Turnos DB_DATABASE does not match the FilaCero schema.'
    Assert-True ($serviceEnvs['notificaciones']['DB_DATABASE'] -eq 'filacero_notificaciones') 'Notificaciones DB_DATABASE does not match the FilaCero schema.'
    Assert-True ($serviceEnvs['turnos']['INTERNAL_KEY_TURNOS_USUARIOS'] -ceq $serviceEnvs['usuarios']['INTERNAL_KEY_TURNOS_USUARIOS']) 'Turnos/Usuarios internal keys do not match.'
    Assert-True ($serviceEnvs['turnos']['INTERNAL_KEY_TURNOS_NOTIFICACIONES'] -ceq $serviceEnvs['notificaciones']['INTERNAL_KEY_TURNOS_NOTIFICACIONES']) 'Turnos/Notificaciones internal keys do not match.'
    Assert-True ($serviceEnvs['notificaciones']['MAIL_MAILER'] -eq 'log') 'Notificaciones MAIL_MAILER must be log for this E2E run.'
    Assert-True ($serviceEnvs['usuarios']['COOKIE_SECURE'] -eq 'false') 'Local COOKIE_SECURE must be false for HTTP Vite development.'
    Assert-True ($serviceEnvs['usuarios']['WEB_ORIGIN'] -eq 'http://localhost:5173') 'WEB_ORIGIN must match the Vite development origin.'

    $mysqlVersion = Invoke-MySql 'usuarios' 'SELECT VERSION();'
    Assert-True ([version]$mysqlVersion.Split('-')[0] -ge [version]'8.0.16') "MySQL version $mysqlVersion does not meet 8.0.16."
    foreach ($service in @('usuarios', 'turnos', 'notificaciones')) {
        $schemaResult = Invoke-MySql $service 'SELECT DATABASE();'
        Assert-True ($schemaResult -eq $serviceEnvs[$service]['DB_DATABASE']) "$service database user cannot access its configured schema."
    }
    Add-Result 'MySQL 8 schemas and service credentials' 'PASS' "MySQL $mysqlVersion; all three service users connected to their own schemas."

    $ticketMetadata = Invoke-MySql 'turnos' "SELECT CONCAT('COLUMN|',COLUMN_NAME,'|',EXTRA) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='filacero_turnos' AND TABLE_NAME='tickets' AND COLUMN_NAME IN ('active_client_key','active_staff_key') ORDER BY COLUMN_NAME; SELECT CONCAT('INDEX|',INDEX_NAME,'|',1-NON_UNIQUE) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='filacero_turnos' AND TABLE_NAME='tickets' AND INDEX_NAME IN ('uq_active_client','uq_active_staff','uq_ticket_number') GROUP BY INDEX_NAME,NON_UNIQUE ORDER BY INDEX_NAME; SELECT CONCAT('CHECK|',CONSTRAINT_NAME) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA='filacero_turnos' AND TABLE_NAME='tickets' AND CONSTRAINT_NAME='chk_ticket_status' AND CONSTRAINT_TYPE='CHECK';"
    Assert-True ($ticketMetadata -match 'COLUMN\|active_client_key\|STORED GENERATED') 'active_client_key is not STORED GENERATED.'
    Assert-True ($ticketMetadata -match 'COLUMN\|active_staff_key\|STORED GENERATED') 'active_staff_key is not STORED GENERATED.'
    foreach ($index in @('uq_active_client', 'uq_active_staff', 'uq_ticket_number')) {
        Assert-True ($ticketMetadata -match "INDEX\|$index\|1") "$index is missing or not unique."
    }
    Assert-True ($ticketMetadata -match 'CHECK\|chk_ticket_status') 'chk_ticket_status CHECK constraint is missing.'
    Add-Result 'Generated columns, CHECK and unique indexes' 'PASS' 'Verified directly through MySQL information_schema.'

    $publicPaths = @(
        'services\usuarios\storage\keys\public.pem',
        'services\turnos\storage\keys\public.pem',
        'services\notificaciones\storage\keys\public.pem'
    )
    $publicHashes = @($publicPaths | ForEach-Object {
        (Get-FileHash -LiteralPath (Join-Path $repositoryRoot $_) -Algorithm SHA256).Hash
    })
    Assert-True (@($publicHashes | Select-Object -Unique).Count -eq 1) 'JWT public key copies differ.'
    $env:FILACERO_PRIVATE_KEY = Join-Path $repositoryRoot 'services\usuarios\storage\keys\private.pem'
    $env:FILACERO_PUBLIC_KEY = Join-Path $repositoryRoot $publicPaths[0]
    $phpVerify = '$private=openssl_pkey_get_private(file_get_contents(getenv(''FILACERO_PRIVATE_KEY'')));$details=openssl_pkey_get_details($private);$public=file_get_contents(getenv(''FILACERO_PUBLIC_KEY''));if($details===false||trim($details[''key''])!==trim($public)){exit(1);}echo ''ok'';'
    $keyResult = & php -r $phpVerify
    if ($LASTEXITCODE -ne 0 -or $keyResult -ne 'ok') {
        throw 'JWT RSA private/public key pair does not match.'
    }
    Remove-Item Env:\FILACERO_PRIVATE_KEY, Env:\FILACERO_PUBLIC_KEY -ErrorAction SilentlyContinue
    Add-Result 'Application and JWT keys' 'PASS' 'Three APP_KEY values exist; RSA pair matches and public keys are identical.'

    $node = Get-Command node -ErrorAction Stop
    $viteEntry = Join-Path $webRoot 'node_modules\vite\bin\vite.js'
    if (-not (Test-Path -LiteralPath $viteEntry)) {
        throw 'FilaCero-Web node_modules are missing; run npm ci in FilaCero-Web.'
    }

    $viteAvailable = $false
    try {
        $viteResponse = Invoke-WebRequest -Uri 'http://localhost:5173/' -TimeoutSec 5 -UseBasicParsing
        $viteAvailable = [int]$viteResponse.StatusCode -eq 200
    } catch {
        $viteAvailable = $false
    }

    if (-not $viteAvailable) {
        $vitePort = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, 5173)
        try {
            $vitePort.Start()
        } catch {
            throw 'Port 5173 is occupied by a process that did not respond as the Web dev server.'
        } finally {
            $vitePort.Stop()
        }

        $viteArguments = '"' + $viteEntry + '" --host localhost --port 5173 --strictPort'
        $viteProcess = Start-Process -FilePath $node.Source -ArgumentList $viteArguments -WorkingDirectory $webRoot -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $runtimeDirectory 'vite.out.log') -RedirectStandardError (Join-Path $runtimeDirectory 'vite.err.log')
        $script:StartedVite = [pscustomobject]@{
            Id = $viteProcess.Id
            StartTimeTicks = $viteProcess.StartTime.Ticks
            ExecutablePath = $node.Source
        }
        $viteDeadline = (Get-Date).AddSeconds(30)
        while ((Get-Date) -lt $viteDeadline) {
            try {
                $viteResponse = Invoke-WebRequest -Uri 'http://localhost:5173/' -TimeoutSec 5 -UseBasicParsing
                if ([int]$viteResponse.StatusCode -eq 200) {
                    $viteAvailable = $true
                    break
                }
            } catch {
                Start-Sleep -Milliseconds 500
            }
        }
    }
    Assert-True $viteAvailable 'Vite did not become available on http://localhost:5173.'

    $unauthenticated = Invoke-FilaCeroRequest -Method Get -Uri "$apiBase/auth/me" -Headers @{ Accept = 'application/json' }
    Assert-Response $unauthenticated 401 'Vite API proxy authentication probe'
    Add-Result 'Vite same-origin API proxy' 'PASS' 'http://localhost:5173/api/v1 reaches the backend gateway.'

    $internalPublic = Invoke-FilaCeroRequest -Method Get -Uri "$publicGateway/internal/users/1" -Headers @{ Accept = 'application/json' }
    $internalPublicWithKey = Invoke-FilaCeroRequest -Method Get -Uri "$publicGateway/internal/users/1" -Headers @{ Accept = 'application/json'; 'X-Internal-Key' = 'e2e-invalid-key' }
    $internalNoKey = Invoke-FilaCeroRequest -Method Get -Uri "$internalGateway/internal/users/1" -Headers @{ Accept = 'application/json' }
    Assert-Response $internalPublic 404 'Public internal route'
    Assert-Response $internalPublicWithKey 403 'Public request carrying X-Internal-Key'
    Assert-Response $internalNoKey 401 'Internal route without valid key'
    Add-Result 'Gateway internal-route security' 'PASS' 'Public /internal is 404; public key header is 403; internal missing key is 401.'

    $suffix = [guid]::NewGuid().ToString('N').Substring(0, 12)
    $adminEmail = "e2e-admin-$suffix@example.test"
    $adminRegistration = Invoke-AuthRequest -Method Post -Uri "$apiBase/auth/web/register" -Headers @{ Accept = 'application/json' } -Body @{
        name = 'E2E Administrador'
        email = $adminEmail
        password = 'AdminPass123'
        password_confirmation = 'AdminPass123'
    }
    Assert-Response $adminRegistration 201 'Web admin registration'
    $adminToken = [string]$adminRegistration.Json.data.access_token
    Assert-True (-not [string]::IsNullOrWhiteSpace($adminToken)) 'Admin registration did not return an access token.'
    $refreshCookieName = if ($serviceEnvs['usuarios']['COOKIE_SECURE'] -eq 'true') { '__Secure-fc_refresh' } else { 'fc_refresh' }
    $refreshCookieValue = Get-CookieValue $adminRegistration.Headers $refreshCookieName
    $csrfCookieValue = Get-CookieValue $adminRegistration.Headers 'fc_csrf'
    $refreshCookieHeader = (@($adminRegistration.Headers['Set-Cookie']) -join "`n") -split "(?i)(?=fc_csrf=)" | Select-Object -First 1
    Assert-True ($refreshCookieHeader -match '(?i)HttpOnly') 'Refresh cookie is not HttpOnly.'
    Assert-True ($refreshCookieHeader -match '(?i)SameSite=Strict') 'Refresh cookie is not SameSite=Strict.'
    Assert-True ($refreshCookieHeader -notmatch '(?i)(?:^|;\s*)Secure(?:;|$)') 'Refresh cookie must not have Secure when COOKIE_SECURE=false.'
    Assert-True ($refreshCookieHeader -match 'Path=/api/v1/auth/web') 'Refresh cookie path is incorrect.'
    $adminHeaders = @{ Accept = 'application/json'; Authorization = "Bearer $adminToken" }

    $webRefresh = Invoke-AuthRequest -Method Post -Uri "$apiBase/auth/web/refresh" -Headers @{
        Accept = 'application/json'
        Origin = 'http://localhost:5173'
        'X-CSRF-Token' = $csrfCookieValue
        Cookie = "$refreshCookieName=$refreshCookieValue; fc_csrf=$csrfCookieValue"
    }
    Assert-Response $webRefresh 200 'Same-origin web refresh'
    Add-Result 'Web cookie and CSRF through Vite' 'PASS' "Local $refreshCookieName is HttpOnly, SameSite=Strict, non-Secure, and refresh works with Origin/CSRF."

    $establishmentResponse = Invoke-FilaCeroRequest -Method Post -Uri "$apiBase/establishments" -Headers $adminHeaders -Body @{
        name = 'E2E MySQL'
        address = 'Av. Integracion 100'
        timezone = 'America/Mexico_City'
    }
    Assert-Response $establishmentResponse 201 'Create establishment'
    $establishmentId = [int]$establishmentResponse.Json.data.establishment.id
    $serviceResponse = Invoke-FilaCeroRequest -Method Post -Uri "$apiBase/establishments/$establishmentId/services" -Headers $adminHeaders -Body @{
        name = 'Servicio E2E'
        avg_duration_min = 20
    }
    Assert-Response $serviceResponse 201 'Create service'
    $serviceId = [int]$serviceResponse.Json.data.service.id

    $employeeTokens = New-Object System.Collections.Generic.List[string]
    for ($index = 1; $index -le 2; $index++) {
        $employeeResponse = Invoke-FilaCeroRequest -Method Post -Uri "$apiBase/users" -Headers $adminHeaders -Body @{
            name = "E2E Empleado $index"
            email = "e2e-employee-$index-$suffix@example.test"
            password = "EmployeePass$($index)123"
        }
        Assert-Response $employeeResponse 201 "Create employee $index"
        $employeeId = [int]$employeeResponse.Json.data.user.id
        $assignment = Invoke-FilaCeroRequest -Method Post -Uri "$apiBase/establishments/$establishmentId/staff" -Headers $adminHeaders -Body @{ user_id = $employeeId }
        Assert-Response $assignment 201 "Assign employee $index through internal Users API"

        $employeeLogin = Invoke-AuthRequest -Method Post -Uri "$apiBase/auth/web/login" -Headers @{ Accept = 'application/json' } -Body @{
            email = "e2e-employee-$index-$suffix@example.test"
            password = "EmployeePass$($index)123"
        }
        Assert-Response $employeeLogin 200 "Employee $index web login"
        $employeeTokens.Add([string]$employeeLogin.Json.data.access_token)
    }
    Add-Result 'Admin, establishment, service and staff assignment' 'PASS' 'Employee ownership was validated by the synchronous Turnos-to-Usuarios internal call.'

    $clientTokens = New-Object System.Collections.Generic.List[string]
    for ($index = 1; $index -le 3; $index++) {
        $client = Invoke-AuthRequest -Method Post -Uri "$apiBase/auth/register" -Headers @{ Accept = 'application/json' } -Body @{
            name = "E2E Cliente $index"
            email = "e2e-client-$index-$suffix@example.test"
            password = "ClientPass$($index)123"
            password_confirmation = "ClientPass$($index)123"
        }
        Assert-Response $client 201 "Register client $index"
        $clientTokens.Add([string]$client.Json.data.access_token)
    }

    $firstTickets = New-Object System.Collections.Generic.List[object]
    for ($index = 0; $index -lt 3; $index++) {
        $ticketResponse = Invoke-FilaCeroRequest -Method Post -Uri "$apiBase/tickets" -Headers @{
            Accept = 'application/json'
            Authorization = "Bearer $($clientTokens[$index])"
        } -Body @{ establishment_id = $establishmentId; service_id = $serviceId }
        Assert-Response $ticketResponse 201 "Create initial ticket $($index + 1)"
        $ticket = $ticketResponse.Json.data
        $expectedNumber = $index + 1
        Assert-True ([int]$ticket.number -eq $expectedNumber -and $ticket.code -eq ('{0:D3}' -f $expectedNumber)) "Expected initial ticket number $expectedNumber."
        $firstTickets.Add($ticket)
        Wait-ForNotification ([int]$ticket.id) 'ticket_created'
    }
    Add-Result 'First tickets and ticket_created notifications' 'PASS' 'Three distinct clients received 001, 002, 003 and each notification persisted in MySQL.'

    $callFirst = Invoke-FilaCeroRequest -Method Post -Uri "$apiBase/establishments/$establishmentId/queue/call-next" -Headers @{
        Accept = 'application/json'
        Authorization = "Bearer $($employeeTokens[0])"
    }
    Assert-Response $callFirst 200 'Call first ticket'
    Assert-True ($callFirst.Json.data.code -eq '001' -and $callFirst.Json.data.status -eq 'called') 'call-next did not call ticket 001.'
    Wait-ForNotification ([int]$firstTickets[0].id) 'ticket_called'
    $started = Invoke-FilaCeroRequest -Method Post -Uri "$apiBase/tickets/$($firstTickets[0].id)/start" -Headers @{
        Accept = 'application/json'
        Authorization = "Bearer $($employeeTokens[0])"
    }
    Assert-Response $started 200 'Start ticket 001'
    $completed = Invoke-FilaCeroRequest -Method Post -Uri "$apiBase/tickets/$($firstTickets[0].id)/complete" -Headers @{
        Accept = 'application/json'
        Authorization = "Bearer $($employeeTokens[0])"
    }
    Assert-Response $completed 200 'Complete ticket 001'
    Assert-True ($completed.Json.data.status -eq 'completed') 'Ticket 001 did not reach completed.'
    $queueDate = [string]$completed.Json.data.queue_date

    $stats = Invoke-FilaCeroRequest -Method Get -Uri "$apiBase/establishments/$establishmentId/stats?from=$queueDate&to=$queueDate" -Headers $adminHeaders
    Assert-Response $stats 200 'Establishment statistics'
    Assert-True ([int]$stats.Json.data.totals.completed -eq 1) 'Stats did not report one completed ticket.'
    Assert-True (@($stats.Json.data.by_service | Where-Object { $_.service_id -eq $serviceId -and $_.completed -eq 1 }).Count -eq 1) 'Stats by_service did not include the completed ticket.'
    Add-Result 'Call, start, complete and statistics' 'PASS' 'Ticket 001 completed; stats report completed=1 and the service aggregate.'

    $parallelTokens = New-Object System.Collections.Generic.List[string]
    for ($index = 4; $index -le 5; $index++) {
        $client = Invoke-AuthRequest -Method Post -Uri "$apiBase/auth/register" -Headers @{ Accept = 'application/json' } -Body @{
            name = "E2E Cliente paralelo $index"
            email = "e2e-parallel-$index-$suffix@example.test"
            password = "ParallelPass$($index)123"
            password_confirmation = "ParallelPass$($index)123"
        }
        Assert-Response $client 201 "Register concurrent client $index"
        $parallelTokens.Add([string]$client.Json.data.access_token)
    }
    $duplicateClient = Invoke-AuthRequest -Method Post -Uri "$apiBase/auth/register" -Headers @{ Accept = 'application/json' } -Body @{
        name = 'E2E Cliente doble'
        email = "e2e-duplicate-$suffix@example.test"
        password = 'DuplicatePass123'
        password_confirmation = 'DuplicatePass123'
    }
    Assert-Response $duplicateClient 201 'Register duplicate-request client'

    $ticketGate = Join-Path $runtimeDirectory ('ticket-gate-'+[guid]::NewGuid().ToString('N'))
    $ticketJobs = @(
        (New-ParallelApiJob -GatePath $ticketGate -Uri "$apiBase/tickets" -Token $parallelTokens[0] -EstablishmentId $establishmentId -ServiceId $serviceId),
        (New-ParallelApiJob -GatePath $ticketGate -Uri "$apiBase/tickets" -Token $parallelTokens[1] -EstablishmentId $establishmentId -ServiceId $serviceId),
        (New-ParallelApiJob -GatePath $ticketGate -Uri "$apiBase/tickets" -Token $duplicateClient.Json.data.access_token -EstablishmentId $establishmentId -ServiceId $serviceId),
        (New-ParallelApiJob -GatePath $ticketGate -Uri "$apiBase/tickets" -Token $duplicateClient.Json.data.access_token -EstablishmentId $establishmentId -ServiceId $serviceId)
    )
    [System.IO.File]::WriteAllText($ticketGate, 'go')
    $ticketResults = @(Receive-ParallelResults $ticketJobs)
    Remove-Item -LiteralPath $ticketGate -Force -ErrorAction SilentlyContinue
    $successfulTickets = @($ticketResults | Where-Object Status -eq 201)
    $duplicateConflicts = @($ticketResults | Where-Object { $_.Status -eq 409 -and $_.ErrorCode -eq 'ACTIVE_TICKET_EXISTS' })
    Assert-True ($successfulTickets.Count -eq 3) "Expected three concurrent ticket successes; received $($successfulTickets.Count)."
    Assert-True ($duplicateConflicts.Count -eq 1) "Expected one concurrent ACTIVE_TICKET_EXISTS; received $($duplicateConflicts.Count)."
    $concurrentNumbers = @($successfulTickets | ForEach-Object Number | Sort-Object)
    if ($concurrentNumbers.Count -ne 3 -or [int]$concurrentNumbers[0] -ne 4 -or [int]$concurrentNumbers[1] -ne 5 -or [int]$concurrentNumbers[2] -ne 6) {
        throw 'Concurrent ticket numbers were not consecutive 004,005,006.'
    }
    Add-Result 'MySQL ticket numbering and same-client race' 'PASS' 'Two clients got consecutive unique numbers; same-client race returned one 201 and one 409 ACTIVE_TICKET_EXISTS.'

    $callGate = Join-Path $runtimeDirectory ('call-gate-'+[guid]::NewGuid().ToString('N'))
    $callJobs = @(
        (New-ParallelApiJob -GatePath $callGate -Uri "$apiBase/establishments/$establishmentId/queue/call-next" -Token $employeeTokens[0] -EstablishmentId 0 -CallNext),
        (New-ParallelApiJob -GatePath $callGate -Uri "$apiBase/establishments/$establishmentId/queue/call-next" -Token $employeeTokens[1] -EstablishmentId 0 -CallNext)
    )
    [System.IO.File]::WriteAllText($callGate, 'go')
    $callResults = @(Receive-ParallelResults $callJobs)
    Remove-Item -LiteralPath $callGate -Force -ErrorAction SilentlyContinue
    $successfulCalls = @($callResults | Where-Object Status -eq 200)
    $calledIds = @($successfulCalls | ForEach-Object TicketId | Sort-Object -Unique)
    $attendingStaffIds = @($successfulCalls | ForEach-Object StaffId | Sort-Object -Unique)
    if ($successfulCalls.Count -ne 2 -or $calledIds.Count -ne 2 -or $attendingStaffIds.Count -ne 2) {
        throw 'Concurrent employees did not call distinct tickets with distinct staff IDs.'
    }

    $employeeProfile = Invoke-FilaCeroRequest -Method Get -Uri "$apiBase/auth/me" -Headers @{
        Accept = 'application/json'
        Authorization = "Bearer $($employeeTokens[0])"
    }
    Assert-Response $employeeProfile 200 'Read first employee profile'
    $firstEmployeeCall = $successfulCalls | Where-Object StaffId -eq ([int]$employeeProfile.Json.data.user.id) | Select-Object -First 1
    Assert-True ($null -ne $firstEmployeeCall) 'Could not identify the first employee concurrent call.'
    $finishParallelTicket = Invoke-FilaCeroRequest -Method Post -Uri "$apiBase/tickets/$($firstEmployeeCall.TicketId)/start" -Headers @{
        Accept = 'application/json'
        Authorization = "Bearer $($employeeTokens[0])"
    }
    Assert-Response $finishParallelTicket 200 'Start first employee concurrent ticket'
    $finishParallelTicket = Invoke-FilaCeroRequest -Method Post -Uri "$apiBase/tickets/$($firstEmployeeCall.TicketId)/complete" -Headers @{
        Accept = 'application/json'
        Authorization = "Bearer $($employeeTokens[0])"
    }
    Assert-Response $finishParallelTicket 200 'Complete first employee concurrent ticket'

    $sameEmployeeClient = Invoke-AuthRequest -Method Post -Uri "$apiBase/auth/register" -Headers @{ Accept = 'application/json' } -Body @{
        name = 'E2E Cliente same staff race'
        email = "e2e-same-staff-$suffix@example.test"
        password = 'SameStaffPass123'
        password_confirmation = 'SameStaffPass123'
    }
    Assert-Response $sameEmployeeClient 201 'Register same-employee race client'
    $sameEmployeeTicket = Invoke-FilaCeroRequest -Method Post -Uri "$apiBase/tickets" -Headers @{
        Accept = 'application/json'
        Authorization = "Bearer $($sameEmployeeClient.Json.data.access_token)"
    } -Body @{ establishment_id = $establishmentId; service_id = $serviceId }
    Assert-Response $sameEmployeeTicket 201 'Create second waiting ticket for same-employee race'
    Assert-True ($sameEmployeeTicket.Json.data.code -eq '007') 'Second waiting ticket for the same-employee race did not receive code 007.'
    Wait-ForNotification ([int]$sameEmployeeTicket.Json.data.id) 'ticket_created'

    $sameEmployeeGate = Join-Path $runtimeDirectory ('same-staff-gate-'+[guid]::NewGuid().ToString('N'))
    $sameEmployeeJobs = @(
        (New-ParallelApiJob -GatePath $sameEmployeeGate -Uri "$apiBase/establishments/$establishmentId/queue/call-next" -Token $employeeTokens[0] -EstablishmentId 0 -CallNext),
        (New-ParallelApiJob -GatePath $sameEmployeeGate -Uri "$apiBase/establishments/$establishmentId/queue/call-next" -Token $employeeTokens[0] -EstablishmentId 0 -CallNext)
    )
    [System.IO.File]::WriteAllText($sameEmployeeGate, 'go')
    $sameEmployeeResults = @(Receive-ParallelResults $sameEmployeeJobs)
    Remove-Item -LiteralPath $sameEmployeeGate -Force -ErrorAction SilentlyContinue
    $sameEmployeeSuccesses = @($sameEmployeeResults | Where-Object Status -eq 200)
    $staffConflicts = @($sameEmployeeResults | Where-Object { $_.Status -eq 409 -and $_.ErrorCode -eq 'STAFF_ALREADY_ATTENDING' })
    if ($sameEmployeeSuccesses.Count -ne 1 -or $staffConflicts.Count -ne 1) {
        $raceSummary = @($sameEmployeeResults | ForEach-Object { "HTTP $($_.Status): $($_.ErrorCode)" }) -join '; '
        throw "Race outcomes: $raceSummary"
    }
    Add-Result 'Concurrent SKIP LOCKED and uq_active_staff' 'PASS' 'Two employees got distinct tickets concurrently; same-employee concurrent call produced one STAFF_ALREADY_ATTENDING conflict.'

    $state = ConvertFrom-Json -InputObject (Get-Content -LiteralPath $statePath -Raw)
    $notificationWorker = $state | Where-Object Name -eq 'notificaciones-correos' | Select-Object -First 1
    Assert-True ($null -ne $notificationWorker) 'Could not find managed Notificaciones worker process.'
    $workerProcess = Get-Process -Id ([int]$notificationWorker.Id) -ErrorAction SilentlyContinue
    Assert-True ($null -ne $workerProcess -and $workerProcess.StartTime.Ticks -eq [long]$notificationWorker.StartTimeTicks) 'Managed Notificaciones worker identity did not match.'
    Stop-Process -Id ([int]$notificationWorker.Id) -Force
    $script:StoppedNotificationWorker = $true
    $script:NotificationWorkerRecord = $notificationWorker

    $resilienceClient = Invoke-AuthRequest -Method Post -Uri "$apiBase/auth/register" -Headers @{ Accept = 'application/json' } -Body @{
        name = 'E2E Resiliencia'
        email = "e2e-resilience-$suffix@example.test"
        password = 'ResiliencePass123'
        password_confirmation = 'ResiliencePass123'
    }
    Assert-Response $resilienceClient 201 'Register resilience client'
    $resilientTicket = Invoke-FilaCeroRequest -Method Post -Uri "$apiBase/tickets" -Headers @{
        Accept = 'application/json'
        Authorization = "Bearer $($resilienceClient.Json.data.access_token)"
    } -Body @{ establishment_id = $establishmentId; service_id = $serviceId }
    Assert-Response $resilientTicket 201 'Ticket creation while Notificaciones worker is stopped'
    Assert-True ($resilientTicket.Json.data.code -eq '008') 'Resilient ticket did not receive the next expected number 008.'
    $replacementWorker = Start-NotificationWorker
    $updatedState = New-Object System.Collections.Generic.List[object]
    foreach ($record in $state) {
        if ($record.Name -eq 'notificaciones-correos') {
            $updatedState.Add($replacementWorker)
        } else {
            $updatedState.Add($record)
        }
    }
    Save-ProcessState $updatedState.ToArray()
    $script:StoppedNotificationWorker = $false
    Wait-ForNotification ([int]$resilientTicket.Json.data.id) 'ticket_created'
    Add-Result 'Notification worker outage resilience' 'PASS' 'Turnos returned 201 while the email worker was stopped; worker restarted and notification persisted.'

    $persistedTickets = Invoke-MySql 'turnos' "SELECT CONCAT(number,CHAR(124),status) FROM tickets WHERE establishment_id=$establishmentId ORDER BY number;"
    $firstPersistedTicket = $persistedTickets.Split("`n")[0]
    Assert-True ($firstPersistedTicket -eq ('1' + [char]124 + 'completed')) 'MySQL does not show ticket 001 completed.'
    Add-Result 'Persisted MySQL ticket lifecycle' 'PASS' 'Ticket state and sequence were confirmed in MySQL 8.'
} catch {
    Add-Result 'E2E execution' 'FAIL' $_.Exception.Message
} finally {
    if ($script:StoppedNotificationWorker -and $script:NotificationWorkerRecord) {
        try {
            $replacementWorker = Start-NotificationWorker
            $state = ConvertFrom-Json -InputObject (Get-Content -LiteralPath $statePath -Raw)
            $updatedState = New-Object System.Collections.Generic.List[object]
            foreach ($record in $state) {
                if ($record.Name -eq 'notificaciones-correos') {
                    $updatedState.Add($replacementWorker)
                } else {
                    $updatedState.Add($record)
                }
            }
            Save-ProcessState $updatedState.ToArray()
        } catch {
            Add-Result 'Notificaciones worker recovery' 'FAIL' $_.Exception.Message
        }
    }

    if ($script:StartedVite) {
        $viteTracked = Get-Process -Id $script:StartedVite.Id -ErrorAction SilentlyContinue
        if ($viteTracked -and $viteTracked.StartTime.Ticks -eq $script:StartedVite.StartTimeTicks -and $viteTracked.Path -eq $script:StartedVite.ExecutablePath) {
            Stop-Process -Id ([int]$script:StartedVite.Id) -Force -ErrorAction SilentlyContinue
        }
    }

    Remove-Item Env:\FILACERO_PRIVATE_KEY, Env:\FILACERO_PUBLIC_KEY -ErrorAction SilentlyContinue
}

$results | Format-Table -AutoSize
if (@($results | Where-Object Status -eq 'FAIL').Count -gt 0) {
    exit 1
}

Write-Output "E2E MySQL run complete: $($results.Count) checks passed."
