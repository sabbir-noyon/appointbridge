param(
    [ValidateSet('All', 'Floor', 'Current', 'Latest')]
    [string] $Lane = 'All',
    [switch] $Browser,
    [switch] $Foundation,
    [switch] $Pagination,
    [switch] $TrafficCron,
    [string] $ReleaseZip,
    [ValidatePattern('^[a-fA-F0-9]{64}$')]
    [string] $ReleaseSha256,
    [ValidateSet('8.3', '8.4', '8.5')]
    [string] $PhpVersion
)

$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
$runtime = Join-Path $repo '.appointbridge-dev'
$fixtureTool = Join-Path $PSScriptRoot 'rest-fixture.php'
$verifier = Join-Path $PSScriptRoot 'verify-rest.php'
$composer = Join-Path $runtime 'downloads/composer.phar'
$tempRoot = (Resolve-Path -LiteralPath ([IO.Path]::GetTempPath())).Path.TrimEnd('\')
$lanes = @(
    @{ Name = 'Floor'; Php = 'php83/php.exe'; Archive = 'wp69.zip'; Sha1 = 'ac55c27c163f4bafb244ff6d4c08d5b8c98ec793'; DbPort = 18431 }
    @{ Name = 'Current'; Php = 'php/php.exe'; Archive = 'wordpress.zip'; Sha1 = 'd7d004a092a4e8f2b28dc8f4089a11fea9a38807'; DbPort = 18435 }
)
if ($ReleaseZip -or 'Latest' -eq $Lane) {
    $lanes += @{ Name = 'Latest'; Php = 'php/php.exe'; Archive = 'wordpress-7.2.zip'; Sha1 = '9f3496c6e1d8f6a7d7fe14fffaf9d67af2cb8e17'; DbPort = 18435 }
}

$classic = Join-Path $runtime 'downloads/twentytwentyone.2.9.zip'
if ([bool]$ReleaseZip -ne [bool]$ReleaseSha256) { throw 'Supply both the production ZIP and its expected SHA-256.' }
if ($TrafficCron -and !$ReleaseZip) { throw 'Traffic-triggered WP-Cron verification requires the production ZIP fixture.' }
if ($ReleaseZip) {
    $ReleaseZip = (Resolve-Path -LiteralPath $ReleaseZip).Path
    $ReleaseSha256 = $ReleaseSha256.ToLowerInvariant()
    if ((Get-FileHash -LiteralPath $ReleaseZip -Algorithm SHA256).Hash -ine $ReleaseSha256) { throw 'Production ZIP checksum mismatch.' }
    if ((Get-FileHash -LiteralPath $classic -Algorithm SHA256).Hash -ine '51d4ac1dcaef18b0e35a1a313bce8115d3aa4ff315bb1143f95c223c38817d8b') {
        throw 'The pinned Twenty Twenty-One 2.9 fixture theme archive is required.'
    }
    $smtp = Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort 18433 -State Listen | Select-Object -First 1
    $http = Get-NetTCPConnection -LocalAddress '127.0.0.1' -LocalPort 18434 -State Listen | Select-Object -First 1
    if (!$smtp -or !$http -or $smtp.OwningProcess -ne $http.OwningProcess) { throw 'Project-local Mailpit is required for B08.' }
    $mailpit = Join-Path $env:APPDATA 'Local/lightning-services/mailpit-1.24.1+0/bin/win64/mailpit.exe'
    $owner = Get-CimInstance Win32_Process -Filter "ProcessId = $($smtp.OwningProcess)"
    if (!$owner -or $owner.ExecutablePath -ne $mailpit -or $owner.CommandLine -match '(?i)relay|forward') { throw 'Could not verify the no-relay Mailpit process.' }
}

function Start-FixtureProcess {
    param([string] $Php, [string[]] $Arguments, [hashtable] $Environment, [string] $Directory)

    $start = [Diagnostics.ProcessStartInfo]::new()
    $start.FileName = $Php
    $start.WorkingDirectory = $Directory
    $start.UseShellExecute = $false
    $start.CreateNoWindow = $true
    $start.RedirectStandardOutput = $true
    $start.RedirectStandardError = $true
    foreach ($argument in $Arguments) {
        $start.ArgumentList.Add($argument)
    }
    foreach ($name in $Environment.Keys) {
        $start.Environment[$name] = $Environment[$name]
    }

    $process = [Diagnostics.Process]::Start($start)
    return @{
        Process = $process
        Output = $process.StandardOutput.ReadToEndAsync()
        Error = $process.StandardError.ReadToEndAsync()
    }
}

function Stop-FixtureProcess {
    param([hashtable] $Handle)

    if ($null -ne $Handle) {
        if (!$Handle.Process.HasExited) {
            $Handle.Process.Kill($true)
            $Handle.Process.WaitForExit()
        }
        $Handle.Process.Dispose()
    }
}

function Invoke-FixtureProcess {
    param([string] $Php, [string[]] $Arguments, [hashtable] $Environment, [int] $TimeoutSeconds = 120)

    $handle = Start-FixtureProcess $Php $Arguments $Environment $repo
    try {
        if (!$handle.Process.WaitForExit($TimeoutSeconds * 1000)) {
            throw 'Fixture command timed out.'
        }
        return @{
            Code = $handle.Process.ExitCode
            Output = $handle.Output.GetAwaiter().GetResult()
            Error = $handle.Error.GetAwaiter().GetResult()
        }
    } finally {
        Stop-FixtureProcess $handle
    }
}

function Get-FixturePort {
    $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0)
    try {
        $listener.Start()
        return $listener.LocalEndpoint.Port
    } finally {
        $listener.Stop()
    }
}

function Wait-FixtureServer {
    param([hashtable] $Server, [string] $Url, [string] $Prefix)

    $handler = [Net.Http.HttpClientHandler]::new()
    $handler.UseProxy = $false
    $handler.AllowAutoRedirect = $false
    $client = [Net.Http.HttpClient]::new($handler)
    $client.Timeout = [TimeSpan]::FromSeconds(1)
    try {
        $deadline = [DateTime]::UtcNow.AddSeconds(15)
        do {
            if ($Server.Process.HasExited) {
                throw 'Fixture PHP web server exited before readiness.'
            }
            try {
                $body = $client.GetStringAsync("$Url/__appointbridge_fixture_$Prefix").GetAwaiter().GetResult()
                if ($body -ceq $Prefix) {
                    return
                }
            } catch {
                # Wait for the owned PHP server to begin accepting connections.
            }
            Start-Sleep -Milliseconds 100
        } while ([DateTime]::UtcNow -lt $deadline)
        throw 'Fixture PHP web server did not become ready.'
    } finally {
        $client.Dispose()
    }
}

function Protect-FixtureOutput {
    param([string] $Text, [object] $Sessions, [string] $Password)

    if ($Password) {
        $Text = $Text.Replace($Password, '[redacted]')
    }
    foreach ($session in $Sessions.PSObject.Properties.Value) {
        $value = $session.cookie.Split('=', 2)[1]
        $auth = $session.adminCookie.Split('=', 2)[1]
        foreach ($token in @($session.cookie, $value, [Uri]::UnescapeDataString($value), $session.adminCookie, $auth, [Uri]::UnescapeDataString($auth), $session.nonce)) {
            if ($token) {
                $Text = $Text.Replace($token, '[redacted]')
            }
        }
    }
    return $Text.Trim()
}

function Invoke-ReleaseBrowser {
    param([string] $Stage, [string] $Node, [hashtable] $Environment)
    $Environment.AB_RELEASE_STAGE = $Stage
    $result = Invoke-FixtureProcess $Node @((Join-Path $PSScriptRoot 'verify-release-browser.mjs')) $Environment 180
    foreach ($output in $result.Output, $result.Error) {
        $message = Protect-FixtureOutput $output $sessions $dbPassword
        if ($message) { Write-Output $message }
    }
    if ($result.Code -ne 0) { throw "Release browser check '$Stage' failed in lane $($laneConfig.Name) (exit $($result.Code))." }
}

if (!(Test-Path -LiteralPath $verifier -PathType Leaf)) {
    throw 'The REST verifier script is missing.'
}

$configuration = Get-Content -LiteralPath (Join-Path $runtime 'secrets.dpapi.json') -Raw | ConvertFrom-Json
$dbPassword = ConvertFrom-SecureString (ConvertTo-SecureString $configuration.dbApp) -AsPlainText

foreach ($laneConfig in $lanes) {
    if ('All' -ne $Lane -and $Lane -ne $laneConfig.Name) {
        continue
    }

    $archive = Join-Path $runtime ('downloads/' + $laneConfig.Archive)
    if ($laneConfig.Sha1 -ne (Get-FileHash -LiteralPath $archive -Algorithm SHA1).Hash) {
        throw 'The WordPress fixture archive checksum did not match.'
    }
    $phpPath = if ($PhpVersion) {
        @{ '8.3' = 'php83/php.exe'; '8.4' = 'php84/php.exe'; '8.5' = 'php/php.exe' }[$PhpVersion]
    } else { $laneConfig.Php }
    $php = Join-Path $runtime $phpPath
    $prefix = 'abrest_' + [Guid]::NewGuid().ToString('N').Substring(0, 12) + '_'
    $fixturePath = Join-Path $tempRoot $prefix
    $fixture = New-Item -ItemType Directory -Path $fixturePath
    $site = Join-Path $fixture.FullName 'wordpress'
    $port = Get-FixturePort
    $url = "http://127.0.0.1:$port"
    $fixtureEnvironment = @{
        APPOINTBRIDGE_ALLOW_FIXTURES = '1'
        AB_REST_URL = $url
        AB_REST_PREFIX = $prefix
        AB_REST_SITE_PATH = $site
        AB_REST_ROUTER = $fixtureTool
        AB_REST_DB_HOST = "127.0.0.1:$($laneConfig.DbPort)"
        AB_REST_DB_CA = Join-Path $runtime 'tls/ca.pem'
        AB_REST_DB_PASSWORD = $dbPassword
        AB_REST_PLUGIN_DB_HOST = ''
        AB_REST_OWNER = [Guid]::NewGuid().ToString('N')
        AB_REST_TRAFFIC_CRON = '0'
    }
    $server = $null
    $cleanupSucceeded = $false

    try {
        Expand-Archive -LiteralPath $archive -DestinationPath $fixture.FullName
        if ($ReleaseZip) {
            Copy-Item -LiteralPath $ReleaseZip -Destination (Join-Path $fixture.FullName 'release.zip')
            Copy-Item -LiteralPath $classic -Destination (Join-Path $fixture.FullName 'classic-theme.zip')
            $fixtureEnvironment.AB_REST_RELEASE_SHA256 = $ReleaseSha256
        } else {
            $plugin = New-Item -ItemType Directory -Path (Join-Path $site 'wp-content/plugins/appointbridge')
            foreach ($file in 'appointbridge.php', 'uninstall.php', 'readme.txt', 'composer.json', 'composer.lock') {
                Copy-Item -LiteralPath (Join-Path $repo $file) -Destination $plugin.FullName
            }
            Copy-Item -LiteralPath (Join-Path $repo 'src') -Destination $plugin.FullName -Recurse
            Copy-Item -LiteralPath (Join-Path $repo 'blocks') -Destination $plugin.FullName -Recurse
            if ($Browser -or $Pagination) {
                Copy-Item -LiteralPath (Join-Path $repo 'build') -Destination $plugin.FullName -Recurse
            }
            $composerEnvironment = @{
                COMPOSER_DISABLE_NETWORK = '1'
                COMPOSER_HOME = Join-Path $fixture.FullName 'composer-home'
                COMPOSER_ROOT_VERSION = '0.1.0'
            }
            $installArgs = @($composer, "--working-dir=$($plugin.FullName)", 'install', '--no-dev', '--no-interaction', '--classmap-authoritative')
            $install = Invoke-FixtureProcess $php $installArgs $composerEnvironment
            if ($install.Code -ne 0) { throw 'Could not install the fixture plugin production autoloader.' }
        }

        Write-Output "Preparing disposable WordPress in lane $($laneConfig.Name)."
        $setup = Invoke-FixtureProcess $php @('-d', 'zend.exception_ignore_args=1', $fixtureTool, 'setup') $fixtureEnvironment 240
        if ($setup.Code -ne 0) {
            throw "WordPress fixture setup failed in lane $($laneConfig.Name) (exit $($setup.Code)). $($setup.Error.Trim())"
        }
        try {
            $sessions = ConvertFrom-Json -InputObject $setup.Output -ErrorAction Stop
        } catch {
            throw 'The fixture did not return valid session JSON.'
        }
        foreach ($role in 'admin', 'bookings', 'customers', 'none') {
            if ($sessions.$role.cookie -notmatch '^wordpress_logged_in_[a-f0-9]+=.+' -or $sessions.$role.nonce -notmatch '^[a-f0-9]{10}$') {
                throw 'The fixture did not return the expected session pairs.'
            }
        }

        $listen = "127.0.0.1:$port"
        $serverArgs = @('-d', 'zend.exception_ignore_args=1', '-S', $listen, '-t', $site, $fixtureTool)
        $server = Start-FixtureProcess $php $serverArgs $fixtureEnvironment $site
        Wait-FixtureServer $server $url $prefix

        $testEnvironment = $fixtureEnvironment.Clone()
        $testEnvironment.AB_REST_SESSION = $setup.Output.Trim()
        if ($Browser) { $testEnvironment.AB_PHASE4_BROWSER = '1' }
        if ($Browser -or $Pagination -or $ReleaseZip) {
            $node = Join-Path $runtime 'node/node-v24.23.0-win-x64/node.exe'
            $browserEnvironment = @{
                APPOINTBRIDGE_ALLOW_FIXTURES = '1'
                AB_REST_URL = $url
                AB_REST_SESSION = $testEnvironment.AB_REST_SESSION
                AB_REVIEW_EDGE = Join-Path ${env:ProgramFiles(x86)} 'Microsoft/Edge/Application/msedge.exe'
                AB_REVIEW_LANE = $laneConfig.Name
            }
            if ($env:AB_REVIEW_SCREENSHOTS) { $browserEnvironment.AB_REVIEW_SCREENSHOTS = $env:AB_REVIEW_SCREENSHOTS }
        }
        if ($ReleaseZip) {
            $browserEnvironment.AB_RELEASE_SHA256 = $ReleaseSha256
            $browserEnvironment.AB_RELEASE_FIXTURE_PREFIX = $prefix
            Write-Output "Installed production ZIP through WordPress in lane $($laneConfig.Name), verified archive SHA-256 $ReleaseSha256 and installed file bytes."
            Invoke-ReleaseBrowser 'fresh' $node $browserEnvironment
        }
        Write-Output "Verifying REST in lane $($laneConfig.Name)."
        $result = Invoke-FixtureProcess $php @('-d', 'zend.exception_ignore_args=1', $verifier) $testEnvironment 360
        foreach ($output in $result.Output, $result.Error) {
            $message = Protect-FixtureOutput $output $sessions $dbPassword
            if ($message) {
                Write-Output $message
            }
        }
        if ($result.Code -ne 0) {
            throw "REST verification failed in lane $($laneConfig.Name) (exit $($result.Code))."
        }
        if ($Browser -or $Pagination -or $ReleaseZip) {
            if ($Browser) {
                $result = Invoke-FixtureProcess $node @((Join-Path $PSScriptRoot 'verify-phase4-browser.mjs')) $browserEnvironment 150
                foreach ($output in $result.Output, $result.Error) {
                    $message = Protect-FixtureOutput $output $sessions $dbPassword
                    if ($message) { Write-Output $message }
                }
                if ($result.Code -ne 0) { throw "Phase 4 browser verification failed in lane $($laneConfig.Name) (exit $($result.Code))." }
                Write-Output "Phase 4 Playwright result in $($laneConfig.Name): exit 0."
            }
            if ($ReleaseZip) {
                Invoke-ReleaseBrowser 'block' $node $browserEnvironment
                $mailEnvironment = $fixtureEnvironment.Clone()
                $mailEnvironment.AB_REST_RELEASE_MAIL = '1'
                if ($TrafficCron) {
                    $trigger = "$url/release-unrelated/"
                    $null = Invoke-WebRequest -Uri $trigger -NoProxy -TimeoutSec 10
                    $prepare = Invoke-FixtureProcess $php @('-d', 'zend.exception_ignore_args=1', $fixtureTool, 'release-cron-prepare') $mailEnvironment
                    if ($prepare.Code -ne 0) { throw "Could not prepare delayed traffic-Cron case in lane $($laneConfig.Name). $($prepare.Error.Trim())" }
                    Write-Output $prepare.Output.Trim()

                    Stop-FixtureProcess $server
                    $server = $null
                    $trafficEnvironment = $fixtureEnvironment.Clone()
                    $trafficEnvironment.AB_REST_TRAFFIC_CRON = '1'
                    $server = Start-FixtureProcess $php $serverArgs $trafficEnvironment $site
                    Wait-FixtureServer $server $url $prefix
                    $null = Invoke-WebRequest -Uri $trigger -NoProxy -TimeoutSec 15
                    $cron = Invoke-FixtureProcess $php @('-d', 'zend.exception_ignore_args=1', $fixtureTool, 'release-cron-check') $mailEnvironment 30
                    if ($cron.Code -ne 0) { throw "Native traffic-Cron check failed in lane $($laneConfig.Name). $($cron.Error.Trim())" }
                    $null = Invoke-WebRequest -Uri $trigger -NoProxy -TimeoutSec 10
                    Stop-FixtureProcess $server
                    $trace = $server.Error.GetAwaiter().GetResult()
                    $server = $null
                    if ($trace -notmatch 'POST /wp-cron\.php\?doing_wp_cron=') {
                        throw 'The PHP worker did not observe WordPress spawning its own Cron HTTP request.'
                    }
                    Write-Output $cron.Output.Trim()
                    Write-Output 'PASS ordinary site traffic spawned a real loopback POST to core wp-cron.php.'
                    $server = Start-FixtureProcess $php $serverArgs $fixtureEnvironment $site
                    Wait-FixtureServer $server $url $prefix
                } else {
                    $cron = Invoke-FixtureProcess $php @('-d', 'zend.exception_ignore_args=1', $fixtureTool, 'release-cron') $mailEnvironment
                    if ($cron.Code -ne 0) { throw "Packaged notification callback failed in lane $($laneConfig.Name). $($cron.Error.Trim())" }
                    Write-Output $cron.Output.Trim()
                }
                $theme = Invoke-FixtureProcess $php @('-d', 'zend.exception_ignore_args=1', $fixtureTool, 'release-classic') $fixtureEnvironment
                if ($theme.Code -ne 0) { throw "Classic theme activation failed in lane $($laneConfig.Name). $($theme.Error.Trim())" }
                Write-Output $theme.Output.Trim()
                Invoke-ReleaseBrowser 'classic' $node $browserEnvironment
            }
            if ($Pagination) {
                $seedPath = Join-Path $PSScriptRoot 'seed-phase4-pagination.php'
                $seed = Invoke-FixtureProcess $php @('-d', 'zend.exception_ignore_args=1', $seedPath) $fixtureEnvironment 180
                if ($seed.Code -ne 0) { throw "Pagination seed failed in lane $($laneConfig.Name) (exit $($seed.Code))." }
                $browserEnvironment.AB_PHASE4_PAGINATION = '1'
                $browserEnvironment.AB_PAGINATION_SEED = $seed.Output.Trim()
                $result = Invoke-FixtureProcess $node @((Join-Path $PSScriptRoot 'verify-phase4-pagination.mjs')) $browserEnvironment 240
                foreach ($output in $result.Output, $result.Error) {
                    $message = Protect-FixtureOutput $output $sessions $dbPassword
                    if ($message) { Write-Output $message }
                }
                if ($result.Code -ne 0) { throw "Pagination browser verification failed in lane $($laneConfig.Name) (exit $($result.Code))." }
                Write-Output "Pagination Playwright result in $($laneConfig.Name): exit 0."
            }
        }
        Stop-FixtureProcess $server
        $server = $null
        if ($Foundation) {
            $cli = Join-Path $env:LOCALAPPDATA 'Programs/Local/resources/extraResources/bin/wp-cli/wp-cli.phar'
            $foundationScript = Join-Path $PSScriptRoot 'verify-foundation.php'
            $foundationRun = Invoke-FixtureProcess $php @('-d', 'zend.exception_ignore_args=1', $cli, "--path=$site", 'eval-file', $foundationScript) $fixtureEnvironment 150
            if ($foundationRun.Code -ne 0) { throw "Foundation verification failed in lane $($laneConfig.Name) (exit $($foundationRun.Code))." }
            Write-Output (Protect-FixtureOutput $foundationRun.Output $sessions $dbPassword)
            Write-Output "Foundation result in $($laneConfig.Name): exit 0."
        }
        foreach ($uninstallMode in 'retain', 'purge') {
            $verification = Invoke-FixtureProcess $php @('-d', 'zend.exception_ignore_args=1', $fixtureTool, $uninstallMode) $fixtureEnvironment
            $success = "PASS WordPress uninstall $uninstallMode."
            if ($verification.Code -ne 0 -or $verification.Output.Trim() -cne $success) {
                throw "WordPress uninstall verification failed for $uninstallMode in lane $($laneConfig.Name). $($verification.Error.Trim())"
            }
            Write-Output $success
        }
    } finally {
        Stop-FixtureProcess $server
        if (Test-Path -LiteralPath (Join-Path $fixture.FullName 'fixture-owner') -PathType Leaf) {
            $cleanup = Invoke-FixtureProcess $php @('-d', 'zend.exception_ignore_args=1', $fixtureTool, 'cleanup') $fixtureEnvironment 240
            $cleanupSucceeded = $cleanup.Code -eq 0
        } else {
            $cleanupSucceeded = $true
        }
        $resolved = (Resolve-Path -LiteralPath $fixture.FullName).Path
        if (!$cleanupSucceeded) {
            throw "Fixture cleanup failed for prefix $prefix. The fixture directory remains available for recovery."
        }
        if ($resolved.StartsWith($tempRoot + '\', [StringComparison]::OrdinalIgnoreCase) -and (Split-Path $resolved -Leaf) -ceq $prefix) {
            Remove-Item -LiteralPath $resolved -Recurse -Force
        }
    }
}
