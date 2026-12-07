param(
    [ValidateSet('8.3', '8.5')]
    [string] $PhpVersion = '8.5'
)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
$runtime = Join-Path $root '.appointbridge-dev'
$smtp = Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort 18433 -State Listen | Select-Object -First 1
$http = Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort 18434 -State Listen | Select-Object -First 1
if (!$smtp -or !$http -or $smtp.OwningProcess -ne $http.OwningProcess) { throw 'Project-local Mailpit is required.' }
$mailpit = Join-Path $env:APPDATA 'Local/lightning-services/mailpit-1.24.1+0/bin/win64/mailpit.exe'
$process = Get-CimInstance Win32_Process -Filter "ProcessId = $($smtp.OwningProcess)"
if (!$process -or $process.ExecutablePath -ne $mailpit -or $process.CommandLine -match '(?i)relay|forward') { throw 'Could not verify the project Mailpit process and its no-relay arguments.' }

$configuration = Get-Content -LiteralPath (Join-Path $runtime 'secrets.dpapi.json') -Raw | ConvertFrom-Json
$password = ([pscredential]::new('fixture', (ConvertTo-SecureString $configuration.dbApp))).GetNetworkCredential().Password
$php = Join-Path $runtime $(if ($PhpVersion -eq '8.3') { 'php83/php.exe' } else { 'php/php.exe' })
$before = @{}
foreach ($name in 'APPOINTBRIDGE_ALLOW_FIXTURES','AB_PHASE4_MAIL_DB_HOST','AB_PHASE4_MAIL_DB_CA','AB_PHASE4_MAIL_DB_PASSWORD','AB_LOCAL_DB_PASSWORD','AB_LOCAL_MAIL_CATCHER') {
    $before[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
}
try {
    $env:APPOINTBRIDGE_ALLOW_FIXTURES = '1'
    $env:AB_PHASE4_MAIL_DB_CA = Join-Path $runtime 'tls/ca.pem'
    $env:AB_PHASE4_MAIL_DB_PASSWORD = $password
    $env:AB_LOCAL_DB_PASSWORD = $password
    $env:AB_LOCAL_MAIL_CATCHER = '1'
    foreach ($port in 18431,18435) {
        $env:AB_PHASE4_MAIL_DB_HOST = "127.0.0.1:$port"
        Write-Output "Verifying notification processing on fixture port $port using PHP $PhpVersion."
        & $php (Join-Path $PSScriptRoot 'verify-phase4-notifications.php')
        if ($LASTEXITCODE -ne 0) { throw "Notification verification failed on $port ($LASTEXITCODE)." }
    }
} finally {
    foreach ($name in $before.Keys) {
        [Environment]::SetEnvironmentVariable($name, $before[$name], 'Process')
    }
}
