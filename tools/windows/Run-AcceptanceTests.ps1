#Requires -Version 7.4
[CmdletBinding()]
param(
    [ValidateRange(1024, 65524)][int]$PortBase = 8370,
    [string]$ArtifactDirectory
)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -Force -DisableNameChecking
$temp = [IO.Path]::GetFullPath([IO.Path]::GetTempPath())
$testName = "tds acceptance 测试 $([guid]::NewGuid())"
$testRoot = Join-Path $temp $testName
$paths = Get-TdsPaths $testRoot
if (!$ArtifactDirectory) { $ArtifactDirectory = Join-Path $paths.Project 'artifacts/windows/smoke-c' }
$ArtifactDirectory = [IO.Path]::GetFullPath($ArtifactDirectory)

function Get-SmokePassword([string]$App) {
    $file = Join-Path $paths.Data "$App/.env"
    $line = Get-Content -LiteralPath $file | Where-Object { $_ -cmatch '^TDS_DEMO_PASSWORD="[0-9A-F]{32}"$' }
    if (!$line -or $line.Count -ne 1) { throw "No generated demo password was found for $App." }
    $line.Split('"')[1]
}

New-Item -ItemType Directory -Path $testRoot | Out-Null
$failures = @()
try {
    & (Join-Path $PSScriptRoot 'Install-Runtime.ps1') -DataRoot $testRoot -IncludeDev
    foreach ($app in $paths.Apps) {
        Write-Host "== $app Pest =="
        $environment = Get-TdsAppEnvironment $paths (Join-Path $paths.Data $app) -Testing
        try {
            Invoke-TdsNative $paths.Php @('vendor/bin/pest', '--compact', '--colors=never') $environment (
                Get-TdsAppPath $paths $app)
        } catch {
            $failures += "$app Pest"
            Write-Warning $_
        }
    }

    & (Join-Path $PSScriptRoot 'Reset-DemoData.ps1') -DataRoot $testRoot
    & (Join-Path $PSScriptRoot 'Start-Demo.ps1') -DataRoot $testRoot -PortBase $PortBase -LoopbackOnly -NoOpen
    $e2e = Join-Path $paths.Project 'tests/e2e'
    $browser = @{
        TDS_WINDOWS_SMOKE_PORT_BASE = [string]$PortBase
        TDS_SMOKE_ARTIFACTS = $ArtifactDirectory
        TDS_DEMO_PASSWORD = Get-SmokePassword 'service-desk'
        TDS_CC_DEMO_PASSWORD = Get-SmokePassword 'check-collect'
    }
    Invoke-TdsNative 'npm.cmd' @('ci', '--include=dev') @{} $e2e
    Invoke-TdsNative 'npx.cmd' @('playwright', 'install', 'chromium') @{} $e2e
    try {
        Invoke-TdsNative 'npm.cmd' @('test', '--', '--reporter=list') $browser $e2e
    } catch {
        $failures += 'Playwright Smoke C'
        Write-Warning $_
    }
    if ($failures.Count) { throw "Acceptance checks failed: $($failures -join ', ')." }
} finally {
    & (Join-Path $PSScriptRoot 'Stop-Demo.ps1') -DataRoot $testRoot
    $confirmed = [IO.Path]::GetFullPath($testRoot)
    if ($confirmed -ne (Join-Path $temp $testName)) { throw 'Unexpected acceptance test directory.' }
    Assert-TdsNoReparsePoints $confirmed
    Remove-Item -LiteralPath $confirmed -Recurse -Force
}
