param(
    [ValidateSet('8.3', '8.5')]
    [string] $PhpVersion = '8.5'
)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
$runtime = Join-Path $root '.appointbridge-dev'
$secrets = Get-Content -LiteralPath (Join-Path $runtime 'secrets.dpapi.json') -Raw | ConvertFrom-Json
$php = Join-Path $runtime $(if ($PhpVersion -eq '8.3') { 'php83/php.exe' } else { 'php/php.exe' })
$environment = @{}
foreach ($name in 'AB_BOOKING_DB_HOST','AB_BOOKING_DB_CA','AB_BOOKING_DB_PASSWORD','AB_BOOKING_DB_USER','APPOINTBRIDGE_ALLOW_FIXTURES') {
    $environment[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
}
try {
    $env:AB_BOOKING_DB_CA = Join-Path $runtime 'tls/ca.pem'
    $env:AB_BOOKING_DB_USER = 'appointbridge_dev'
    $env:AB_BOOKING_DB_PASSWORD = ConvertFrom-SecureString (ConvertTo-SecureString $secrets.dbApp) -AsPlainText
    $env:APPOINTBRIDGE_ALLOW_FIXTURES = '1'
    foreach ($port in 18431,18435) {
        $env:AB_BOOKING_DB_HOST = "127.0.0.1:$port"
        Write-Output "Verifying booking on fixture port $port using PHP $PhpVersion."
        & $php (Join-Path $PSScriptRoot 'verify-booking.php')
        if ($LASTEXITCODE -ne 0) {
            throw "Booking verification failed on $port ($LASTEXITCODE)."
        }
    }
} finally {
    foreach ($name in $environment.Keys) {
        [Environment]::SetEnvironmentVariable($name, $environment[$name], 'Process')
    }
}
