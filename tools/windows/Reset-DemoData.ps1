#Requires -Version 7.4
[CmdletBinding(SupportsShouldProcess)]
param(
    [string]$DataRoot,
    [ValidateSet('service-desk', 'check-collect')][string]$App
)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -Force -DisableNameChecking
$paths = Get-TdsPaths $DataRoot
if ($App -and $App -notin $paths.Apps) { throw "$App is absent from this package." }
if (!$PSCmdlet.ShouldProcess($paths.Data, 'Stop demo apps and recreate SQLite and storage')) { return }
$externalLinks = $null
$lifecycle = Enter-TdsLock $paths
try {
    $selected = if ($App) { @($App) } else { $paths.Apps }
    $directories = @{}
    $targets = 'demo.sqlite', 'demo.sqlite-journal', 'demo.sqlite-shm', 'demo.sqlite-wal', 'storage', 'config.php', '.demo-seeded'
    # Validate all included applications before deleting any files.
    foreach ($name in $paths.Apps) {
        $directories[$name] = Assert-TdsDataDirectory $paths $name
    }
    if ('service-desk' -in $selected) {
        $sdData = $directories['service-desk']
        $path = Join-Path $sdData 'external-links-reset.json'
        Assert-TdsNoReparsePoints $path
        if (Get-TdsItem $path) {
            throw "An external links backup from an earlier reset is still present: $path"
        }
    }
    foreach ($name in $paths.Apps) {
        $data = $directories[$name]
        foreach ($target in $targets) {
            $item = Join-Path $data $target
            Assert-TdsNoReparsePoints $item
            $existing = Get-TdsItem $item
            if (!$existing) { continue }
            if ((Get-TdsFinalPath $item) -cne $item -or $existing.PSIsContainer -ne ($target -eq 'storage')) {
                throw "Unexpected path or item type for reset: $item"
            }
            if ($existing.PSIsContainer) {
                $links = Get-ChildItem -LiteralPath $item -Force -Recurse -Attributes ReparsePoint
                if ($links) { throw "Refusing to remove a directory containing a reparse point: $item" }
            }
        }
        $envFile = Join-Path $data '.env'
        Assert-TdsNoReparsePoints $envFile
        if (!(Test-Path -LiteralPath $paths.Php -PathType Leaf) -or
            !(Test-Path -LiteralPath $envFile -PathType Leaf) -or
            !(Test-Path -LiteralPath (Join-Path (Get-TdsAppPath $paths $name) 'vendor/autoload.php') -PathType Leaf)) {
            throw "Run Install-Runtime.ps1 before resetting $name."
        }
        Assert-TdsPrivateAcl $envFile
    }
    Stop-TdsServers $paths
    if ('service-desk' -in $selected -and (Test-Path -LiteralPath (Join-Path $sdData 'demo.sqlite') -PathType Leaf)) {
        $source = Get-TdsAppPath $paths 'service-desk'
        $environment = Get-TdsAppEnvironment $paths $sdData
        # Carry the retired entry forward before exporting, including its activation state.
        Invoke-TdsNative $paths.Php @('artisan', 'migrate', '--force', '--no-ansi') $environment $source
        # Export only into the canonical, private app directory validated above.
        Invoke-TdsNative $paths.Php @('artisan', 'tds:external-links', 'export', $path, '--no-ansi') $environment $source
        $externalLinks = $path
        Assert-TdsNoReparsePoints $externalLinks
        Assert-TdsPrivateAcl $externalLinks
    }
    foreach ($name in $selected) {
        $data = $directories[$name]
        foreach ($target in $targets) {
            $item = Join-Path $data $target
            if (Test-Path -LiteralPath $item) { Remove-Item -LiteralPath $item -Force -Recurse }
        }
        Initialize-TdsAppData $data
        $source = Get-TdsAppPath $paths $name
        $environment = Get-TdsAppEnvironment $paths $data
        if ($name -eq 'service-desk' -and $externalLinks) {
            # The old database already ran the retirement migration. Restore only its saved links.
            $environment.TDS_CHMEETINGS_URL = 'null'
        }
        Invoke-TdsNative $paths.Php @('artisan', 'migrate', '--force', '--no-ansi') $environment $source
        $hasSeeder = Test-Path -LiteralPath (Join-Path $source 'database/seeders/DemoSeeder.php') -PathType Leaf
        if ($hasSeeder) {
            Invoke-TdsNative $paths.Php @('artisan', 'db:seed', '--class=DemoSeeder', '--force', '--no-ansi') $environment $source
        }
        if ($name -eq 'service-desk' -and $externalLinks) {
            Invoke-TdsNative $paths.Php @('artisan', 'tds:external-links', 'import', $externalLinks, '--no-ansi') $environment $source
            Remove-Item -LiteralPath $externalLinks -Force
            $externalLinks = $null
        }
        if ($hasSeeder) {
            Set-Content -LiteralPath (Join-Path $data '.demo-seeded') -Value 'DemoSeeder completed'
        }
    }
} catch {
    if ($externalLinks -and (Test-Path -LiteralPath $externalLinks -PathType Leaf)) {
        Write-Warning "External links backup kept at $externalLinks"
    }
    throw
} finally {
    $lifecycle.Dispose()
}
