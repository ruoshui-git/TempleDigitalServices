#Requires -Version 7.4
[CmdletBinding(DefaultParameterSetName = 'Install', SupportsShouldProcess)]
param(
    [string]$DataRoot,
    [Parameter(Mandatory, ParameterSetName = 'Trust')][switch]$TrustLocalCA,
    [Parameter(Mandatory, ParameterSetName = 'Untrust')][switch]$Untrust,
    [Parameter(ParameterSetName = 'Install')][switch]$IncludeDev
)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -Force -DisableNameChecking
$paths = Get-TdsPaths $DataRoot

if ($TrustLocalCA -or $Untrust) {
    if (!(Test-Path -LiteralPath $paths.CA -PathType Leaf)) {
        throw 'Local CA is missing. Run Install-Runtime.ps1 first.'
    }
    $action = if ($Untrust) { 'Remove certificate from CurrentUser\Root' } else { 'Trust certificate in CurrentUser\Root' }
    if ($PSCmdlet.ShouldProcess($paths.CA, $action)) { Set-TdsCATrust $paths.CA -Untrust:$Untrust }
    return
}
if (!$PSCmdlet.ShouldProcess($paths.Home, 'Install and build the demo runtime')) { return }
(Get-Command npm.cmd -ErrorAction Stop) | Out-Null
$chrome = (Get-TdsChrome).Replace('\', '/')
$timezone = ''
if (![TimeZoneInfo]::TryConvertWindowsIdToIanaId([TimeZoneInfo]::Local.Id, [ref]$timezone)) {
    throw "No IANA mapping for the Windows time zone $([TimeZoneInfo]::Local.Id)."
}

$lifecycle = Enter-TdsLock $paths
try {
    Assert-TdsStopped $paths
    foreach ($directory in $paths.Runtime, $paths.Caddy, $paths.Logs, $paths.Data) {
        Assert-TdsNoReparsePoints $directory
        New-Item -ItemType Directory -Force -Path $directory | Out-Null
    }
    $archive = Join-Path $paths.Runtime 'frankenphp-windows-x86_64.zip'
    Receive-TdsAsset $paths.Lock.frankenphp['windows-x64'] $archive
    Receive-TdsAsset $paths.Lock.composer $paths.Composer
    foreach ($weight in 'Regular', 'Bold') {
        Receive-TdsAsset $paths.Lock.fonts[$weight.ToLowerInvariant()] (
            Join-Path $paths.Project "packages/design/fonts/NotoSansCJKsc-$weight.otf")
    }
    $extracted = Join-Path $paths.BinaryDir '.archive-sha256'
    if (!(Test-Path -LiteralPath $paths.Php -PathType Leaf) -or
        !(Test-Path -LiteralPath $paths.FrankenPhp -PathType Leaf) -or
        !(Test-Path -LiteralPath $extracted -PathType Leaf) -or
        (Get-Content -LiteralPath $extracted -Raw).Trim() -ne $paths.Lock.frankenphp['windows-x64'].sha256) {
        Assert-TdsNoReparsePoints $paths.BinaryDir
        Expand-Archive -LiteralPath $archive -DestinationPath $paths.BinaryDir -Force
        Set-Content -LiteralPath $extracted -Value $paths.Lock.frankenphp['windows-x64'].sha256
    }

    $extensions = 'curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_sqlite', 'sockets', 'sqlite3', 'zip'
    @(
        # Windows loads these DLLs relative to the executable. An absolute CJK
        # extension_dir fails in the PHP DLL loader even though PHP opens Unicode data paths.
        'extension_dir=ext'
        'variables_order=EGPCS'
        'date.timezone=UTC'
        'memory_limit=512M'
        $extensions | ForEach-Object { "extension=$_" }
    ) | Set-Content -LiteralPath $paths.Ini -Encoding utf8NoBOM
    $phpEnvironment = Get-TdsPhpEnvironment $paths
    $version = Invoke-TdsNative $paths.Php @('-v') $phpEnvironment
    $version | Write-Host
    if ($version[0] -notmatch ('^PHP ' + [regex]::Escape($paths.Lock.frankenphp.php) + '\b')) {
        throw 'The bundled PHP version differs from tools/runtime.lock.json.'
    }
    $modules = Invoke-TdsNative $paths.Php @('-m') $phpEnvironment
    $missing = @($extensions + @('xml', 'dom') | Where-Object { $_ -notin $modules })
    if ($missing.Count) { throw "Missing PHP extensions: $($missing -join ', ')." }
    Write-Host "Verified bundled PHP extensions: $(($extensions + @('xml', 'dom')) -join ', ')."
    $serverVersion = @(Invoke-TdsNative $paths.FrankenPhp @('version') $phpEnvironment)[0]
    $buildVersion = Invoke-TdsNative 'git.exe' @('-C', $paths.Project, 'describe', '--always', '--dirty')

    foreach ($app in $paths.Apps) {
        $source = Get-TdsAppPath $paths $app
        $data = Join-Path $paths.Data $app
        Assert-TdsNoReparsePoints $data
        $marker = Join-Path $data '.tds-demo-data'
        Assert-TdsNoReparsePoints $marker
        if ((Test-Path -LiteralPath $data) -and !(Test-Path -LiteralPath $marker -PathType Leaf) -and
            (Get-ChildItem -LiteralPath $data -Force | Select-Object -First 1)) {
            throw "Refusing to initialize an existing directory without a .tds-demo-data marker: $data"
        }
        New-Item -ItemType Directory -Force -Path $data | Out-Null
        Set-Content -LiteralPath $marker -Value 'Temple Digital Services demo data'
        Initialize-TdsAppData $data
        $environment = Get-TdsAppEnvironment $paths $data
        $envFile = Join-Path $data '.env'
        Assert-TdsNoReparsePoints $envFile
        $overrides = [ordered]@{
            APP_ENV = 'demo'
            APP_DEMO = 'true'
            APP_DISPLAY_TZ = $timezone
            DB_DATABASE = $environment.DB_DATABASE
            LARAVEL_PDF_CHROME_BINARY = $chrome
            TDS_BUILD_VERSION = $buildVersion
            TDS_FRANKENPHP_VERSION = $serverVersion
        }
        if (!(Test-Path -LiteralPath $envFile -PathType Leaf)) {
            $overrides.APP_KEY = 'base64:' + [Convert]::ToBase64String([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
            $overrides.TDS_DEMO_PASSWORD = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(16))
            $envLines = Get-Content -LiteralPath (Join-Path $source '.env.example')
        } else {
            $envLines = Get-Content -LiteralPath $envFile
        }
        $envLines = @($envLines | Where-Object { ($_ -split '=', 2)[0] -cnotin $overrides.Keys })
        foreach ($key in $overrides.Keys) {
            $envLines += '{0}="{1}"' -f $key, ([string]$overrides[$key]).Replace('"', '\"')
        }
        Set-Content -LiteralPath $envFile -Value $envLines -Encoding utf8NoBOM

        $composer = @($paths.Composer, 'install', '--no-interaction', '--prefer-dist', '--optimize-autoloader')
        if (!$IncludeDev) { $composer += '--no-dev' }
        $watch = [Diagnostics.Stopwatch]::StartNew()
        Invoke-TdsNative $paths.Php $composer $environment $source
        Write-Host ('{0} Composer install took {1:N1} s.' -f $app, $watch.Elapsed.TotalSeconds)
        Invoke-TdsNative $paths.Php @('artisan', 'migrate', '--force', '--no-ansi') $environment $source
        $environment.TDS_WAYFINDER_PHP = $paths.Php
        Invoke-TdsNative 'npm.cmd' @('ci', '--include=dev') $environment $source
        Invoke-TdsNative 'npm.cmd' @('run', 'build') $environment $source
    }

    if (!(Test-Path -LiteralPath $paths.CA -PathType Leaf)) {
        # Validation provisions the internal CA without opening any listeners or trusting it.
        $bootstrap = New-TdsCaddyfile $paths 'service-desk' (Get-TdsPorts 8110)['service-desk'] @('127.0.0.1')
        Invoke-TdsNative $paths.FrankenPhp @('validate', '--config', $bootstrap, '--adapter', 'caddyfile') $phpEnvironment
        if (!(Test-Path -LiteralPath $paths.CA -PathType Leaf)) { throw 'Caddy did not provision the local CA.' }
    }
    Write-Host "Runtime installed. Local CA: $($paths.CA)"
} finally {
    $lifecycle.Dispose()
}
