param(
    [ValidateSet('8.3', '8.5')]
    [string] $PhpVersion = '8.5',
    [switch] $AdmissionOnly
)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
$runtime = Join-Path $root '.appointbridge-dev'
$php = Join-Path $runtime $(if ($PhpVersion -eq '8.3') { 'php83/php.exe' } else { 'php/php.exe' })
$names = 'AB_PERF_DB_HOST', 'AB_PERF_DB_CA', 'AB_PERF_DB_PASSWORD', 'APPOINTBRIDGE_ALLOW_FIXTURES'
$previous = @{}
$fixtureArgs = @()
if ($AdmissionOnly) {
    $fixtureArgs += '--admission'
}
foreach ($name in $names) {
    $previous[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
}
try {
    $secrets = Get-Content -LiteralPath (Join-Path $runtime 'secrets.dpapi.json') -Raw | ConvertFrom-Json
    $secure = ConvertTo-SecureString $secrets.dbApp
    $env:AB_PERF_DB_PASSWORD = [System.Net.NetworkCredential]::new('', $secure).Password
    $env:AB_PERF_DB_CA = Join-Path $runtime 'tls/ca.pem'
    $env:APPOINTBRIDGE_ALLOW_FIXTURES = '1'
    foreach ($port in 18431, 18435) {
        $env:AB_PERF_DB_HOST = "127.0.0.1:$port"
        & $php (Join-Path $PSScriptRoot 'verify-phase4-performance.php') @fixtureArgs
        if ($LASTEXITCODE -ne 0) {
            throw "Phase 4 performance verification failed on port $port (exit $LASTEXITCODE)."
        }
    }
} finally {
    foreach ($name in $names) {
        [Environment]::SetEnvironmentVariable($name, $previous[$name], 'Process')
    }
}
