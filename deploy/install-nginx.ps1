$ErrorActionPreference = 'Stop'

$version = '1.31.10'
$expectedSha256 = 'f1ce5ab677b51bff3f40be1a696b7aa8c959897d8148ed824faee8f0a3a3a22a'
$runtimeDirectory = Join-Path $PSScriptRoot '.local-runtime\nginx-runtime'
$archivePath = Join-Path $env:TEMP "nginx-$version-windows.zip"
$downloadUri = "https://nginx.org/download/nginx-$version.zip"

if (Test-Path -LiteralPath $runtimeDirectory) {
    $existing = Get-ChildItem -LiteralPath $runtimeDirectory -Filter 'nginx.exe' -File -Recurse | Select-Object -First 1
    if ($existing) {
        Write-Output "Nginx already available at $($existing.FullName)"
        return
    }
}

New-Item -ItemType Directory -Path $runtimeDirectory -Force | Out-Null
Invoke-WebRequest -Uri $downloadUri -OutFile $archivePath -UseBasicParsing

$actualSha256 = (Get-FileHash -LiteralPath $archivePath -Algorithm SHA256).Hash.ToLowerInvariant()
if ($actualSha256 -ne $expectedSha256) {
    Remove-Item -LiteralPath $archivePath -Force
    throw 'The downloaded Nginx archive SHA-256 did not match the pinned official package checksum.'
}

Expand-Archive -LiteralPath $archivePath -DestinationPath $runtimeDirectory -Force
Remove-Item -LiteralPath $archivePath -Force

$nginx = Get-ChildItem -LiteralPath $runtimeDirectory -Filter 'nginx.exe' -File -Recurse | Select-Object -First 1
if (-not $nginx) {
    throw 'The verified Nginx archive did not contain nginx.exe.'
}

Write-Output "Installed verified Nginx $version at $($nginx.FullName)"
