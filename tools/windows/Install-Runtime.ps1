#Requires -Version 7.4
[CmdletBinding(DefaultParameterSetName = 'Install', SupportsShouldProcess)]
param(
    [string]$DataRoot,
    [Parameter(Mandatory, ParameterSetName = 'Trust')][switch]$TrustLocalCA,
    [Parameter(Mandatory, ParameterSetName = 'Untrust')][switch]$Untrust,
    [Parameter(ParameterSetName = 'Install')][switch]$IncludeDev,
    [Parameter(ParameterSetName = 'Install')][string]$SiteCA,
    [Parameter(ParameterSetName = 'Install')][switch]$ReplaceSiteCA
)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -Force -DisableNameChecking
$paths = Get-TdsPaths $DataRoot
if ($ReplaceSiteCA -and !$SiteCA) { throw '-ReplaceSiteCA requires -SiteCA.' }
if ($SiteCA) {
    Assert-TdsOutsideCheckout $paths.Caddy
    $SiteCA = [IO.Path]::GetFullPath($SiteCA, $PWD.ProviderPath)
    Assert-TdsOutsideCheckout $SiteCA
    if (!(Test-Path -LiteralPath $SiteCA -PathType Leaf)) { throw 'Choose an existing site CA backup file.' }
}

if ($TrustLocalCA -or $Untrust) {
    $action = if ($Untrust) { 'Remove recorded CA thumbprints from CurrentUser\Root' }
        else { 'Validate and trust the Caddy local CA in CurrentUser\Root' }
    $target = if ($Untrust) { Join-Path $paths.Home 'trusted-ca.json' } else { $paths.CA }
    if ($PSCmdlet.ShouldProcess($target, $action)) {
        $lifecycle = Enter-TdsLock $paths
        try { Set-TdsCATrust $paths -Untrust:$Untrust } finally { $lifecycle.Dispose() }
    }
    return
}
if (!$PSCmdlet.ShouldProcess($paths.Home, 'Install and build the demo runtime')) { return }
(Get-Command npm.cmd -ErrorAction Stop) | Out-Null
$chrome = (Get-TdsChrome).Replace('\', '/')
$timezone = ''
if (![TimeZoneInfo]::TryConvertWindowsIdToIanaId([TimeZoneInfo]::Local.Id, [ref]$timezone)) {
    throw "No IANA mapping for the Windows time zone $([TimeZoneInfo]::Local.Id)."
}

Initialize-TdsPrivateRoot $paths
$lifecycle = Enter-TdsLock $paths
try {
    Assert-TdsStopped $paths
    foreach ($directory in $paths.Runtime, $paths.Caddy, $paths.Logs, $paths.Data) {
        Assert-TdsNoReparsePoints $directory
        New-Item -ItemType Directory -Force -Path $directory | Out-Null
        Assert-TdsPrivateAcl $directory
    }
    Assert-TdsPrivateTree $paths.Caddy
    if ($SiteCA) {
        $password = Read-Host 'Site CA backup password' -AsSecureString
        try {
            $authority = Read-TdsSiteBackup $SiteCA $password
            try { Install-TdsSiteCA $paths $authority -ReplaceSiteCA:$ReplaceSiteCA }
            finally { $authority.Dispose() }
        } finally { $password.Dispose() }
    }
    $archive = Join-Path $paths.Runtime 'frankenphp-windows-x86_64.zip'
    Receive-TdsAsset $paths.Lock.frankenphp['windows-x64'] $archive
    Receive-TdsAsset $paths.Lock.composer $paths.Composer
    foreach ($weight in 'Regular', 'Bold') {
        Receive-TdsAsset $paths.Lock.fonts[$weight.ToLowerInvariant()] (
            Join-Path $paths.Project "packages/design/fonts/NotoSansCJKsc-$weight.otf")
    }
    Install-TdsRuntimeArchive $paths $archive

    $extensions = 'curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_sqlite', 'sockets', 'sqlite3', 'zip'
    $ini = @(
        # Windows loads these DLLs relative to the executable. An absolute CJK
        # extension_dir fails in the PHP DLL loader even though PHP opens Unicode data paths.
        'extension_dir=ext'
        'variables_order=EGPCS'
        'date.timezone=UTC'
        'memory_limit=512M'
        # Native Windows OPcache can fail when independent runtimes map its
        # shared opcode handlers at different addresses under ASLR.
        'opcache.enable=0'
        $extensions | ForEach-Object { "extension=$_" }
    )
    Write-TdsAtomicText $paths.Ini ($ini -join "`n")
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
    $buildVersion = if ($paths.Standalone) { $paths.Standalone.commit } else {
        Invoke-TdsNative 'git.exe' @('-C', $paths.Project, 'describe', '--always', '--dirty')
    }

    foreach ($app in $paths.Apps) {
        $source = Get-TdsAppPath $paths $app
        $data = Assert-TdsDataDirectory $paths $app -Initialize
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
        if ($paths.Standalone) { $overrides.TDS_BUILD_SHA = $paths.Standalone.commit }
        if (!(Test-Path -LiteralPath $envFile -PathType Leaf)) {
            $overrides.APP_KEY = 'base64:' + [Convert]::ToBase64String([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
            $overrides.TDS_DEMO_PASSWORD = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(16))
            $envLines = Get-Content -LiteralPath (Join-Path $source '.env.example')
        } else {
            Assert-TdsPrivateAcl $envFile
            $envLines = Get-Content -LiteralPath $envFile
        }
        $envLines = @($envLines | Where-Object { ($_ -split '=', 2)[0] -cnotin $overrides.Keys })
        foreach ($key in $overrides.Keys) {
            $envLines += '{0}="{1}"' -f $key, ([string]$overrides[$key]).Replace('"', '\"')
        }
        Write-TdsAtomicText $envFile (($envLines -join "`n") + "`n")
        Assert-TdsPrivateAcl $envFile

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
        $app = $paths.Apps[0]
        $bootstrap = New-TdsCaddyfile $paths $app (Get-TdsPorts 8110 $paths.Apps)[$app] @('127.0.0.1')
        Invoke-TdsNative $paths.FrankenPhp @('validate', '--config', $bootstrap, '--adapter', 'caddyfile') $phpEnvironment
        if (!(Test-Path -LiteralPath $paths.CA -PathType Leaf)) { throw 'Caddy did not provision the local CA.' }
    }
    Write-Host "Runtime installed. Local CA: $($paths.CA)"
} finally {
    $lifecycle.Dispose()
}
