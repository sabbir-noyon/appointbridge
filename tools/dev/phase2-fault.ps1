param([switch] $TransportOnly)

$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
$runtime = Join-Path $repo '.appointbridge-dev'
$secret = Get-Content -LiteralPath (Join-Path $runtime 'secrets.dpapi.json') -Raw | ConvertFrom-Json
$previousPassword = $env:APPOINTBRIDGE_FAULT_DB_PASSWORD
$previousFixtureFlag = $env:APPOINTBRIDGE_ALLOW_FIXTURES

Push-Location -LiteralPath $repo
try {
    $env:APPOINTBRIDGE_FAULT_DB_PASSWORD = ConvertFrom-SecureString (ConvertTo-SecureString $secret.dbApp) -AsPlainText
    $env:APPOINTBRIDGE_ALLOW_FIXTURES = '1'
    $php = Join-Path $runtime 'php/php.exe'
    $arguments = @('tests/integration/Fault/run.php')
    if ($TransportOnly) { $arguments += '--transport-only' }
    & $php @arguments
    if ($LASTEXITCODE -ne 0) { throw "Phase 2 fault fixtures failed ($LASTEXITCODE)." }
} finally {
    $env:APPOINTBRIDGE_FAULT_DB_PASSWORD = $previousPassword
    $env:APPOINTBRIDGE_ALLOW_FIXTURES = $previousFixtureFlag
    Pop-Location
}
