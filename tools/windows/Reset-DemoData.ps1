#Requires -Version 7.4
[CmdletBinding(SupportsShouldProcess)]
param(
    [string]$DataRoot,
    [ValidateSet('service-desk', 'check-collect')][string]$App,
    [string]$AppDataPath
)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -Force -DisableNameChecking
$paths = Get-TdsPaths $DataRoot
if ($AppDataPath -and !$App) { throw '-AppDataPath requires -App.' }
if (!$PSCmdlet.ShouldProcess($paths.Data, 'Stop demo apps and recreate SQLite and storage')) { return }
$lifecycle = Enter-TdsLock $paths
try {
    Stop-TdsServers $paths
    $selected = if ($App) { @($App) } else { $paths.Apps }
    $directories = @{}
    $targets = 'demo.sqlite', 'demo.sqlite-journal', 'demo.sqlite-shm', 'demo.sqlite-wal', 'storage', 'config.php', '.demo-seeded'
    # Validate both applications before deleting either application's files.
    foreach ($name in $selected) {
        $candidate = if ($AppDataPath) { $AppDataPath } else { Join-Path $paths.Data $name }
        $data = Assert-TdsDataDirectory $paths $candidate
        $directories[$name] = $data
        foreach ($target in $targets) {
            $item = Join-Path $data $target
            Assert-TdsNoReparsePoints $item
            if (Test-Path -LiteralPath $item -PathType Container) {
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
        Invoke-TdsNative $paths.Php @('artisan', 'migrate', '--force', '--no-ansi') $environment $source
        if (Test-Path -LiteralPath (Join-Path $source 'database/seeders/DemoSeeder.php') -PathType Leaf) {
            Invoke-TdsNative $paths.Php @('artisan', 'db:seed', '--class=DemoSeeder', '--force', '--no-ansi') $environment $source
            Set-Content -LiteralPath (Join-Path $data '.demo-seeded') -Value 'DemoSeeder completed'
        }
    }
} finally {
    $lifecycle.Dispose()
}
