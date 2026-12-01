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
$operatorProject = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$checkout = Join-Path $testRoot 'source'
$runtimeRoot = Join-Path $testRoot 'demo'
if (!$ArtifactDirectory) { $ArtifactDirectory = Join-Path $operatorProject 'artifacts/windows/smoke-c' }
$ArtifactDirectory = [IO.Path]::GetFullPath($ArtifactDirectory)

function Get-SmokePassword($paths, [string]$App) {
    $file = Join-Path $paths.Data "$App/.env"
    $line = Get-Content -LiteralPath $file | Where-Object { $_ -cmatch '^TDS_DEMO_PASSWORD="[0-9A-F]{32}"$' }
    if (!$line -or $line.Count -ne 1) { throw "No generated demo password was found for $App." }
    $line.Split('"')[1]
}

New-Item -ItemType Directory -Path $testRoot | Out-Null
$checkedOut = $false
$stopped = $true
$passed = $false
try {
    Invoke-TdsNative 'git.exe' @('-C', $operatorProject, 'worktree', 'add', '--detach', $checkout, 'HEAD')
    $checkedOut = $true
    $scripts = Join-Path $checkout 'tools/windows'
    Import-Module (Join-Path $scripts 'lib/TdsDemo.psm1') -Force -DisableNameChecking
    $paths = Get-TdsPaths $runtimeRoot
    $failures = @()
    try {
        & (Join-Path $scripts 'Install-Runtime.ps1') -DataRoot $runtimeRoot -IncludeDev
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
        try {
            Invoke-TdsPdfSmoke $paths (Join-Path $testRoot 'pdf') (Join-Path $ArtifactDirectory 'pdf')
        } catch {
            $failures += 'Native Chrome PDF smoke'
            Write-Warning $_
        }

        $sdEnvironment = Join-Path $paths.Data 'service-desk/.env'
        $sdEnvironmentText = (Get-Content -LiteralPath $sdEnvironment | Where-Object { $_ -cnotmatch '^TDS_CHMEETINGS_URL=' }) -join "`n"
        $fakeForm = "https://127.0.0.1:$($PortBase + 2)/fictional/forms/sample"
        Write-TdsAtomicText $sdEnvironment ($sdEnvironmentText + "`nTDS_CHMEETINGS_URL=$fakeForm`n")
        & (Join-Path $scripts 'Reset-DemoData.ps1') -DataRoot $runtimeRoot
        $ports = Get-TdsPorts $PortBase
        $memberOrigin = "http://127.0.0.1:$($ports['check-collect'].Http)"
        $ccEnvironment = Get-TdsAppEnvironment $paths (Join-Path $paths.Data 'check-collect')
        $slug = Get-TdsDemoMemberSlug $paths $ccEnvironment
        $stopped = $false
        & (Join-Path $scripts 'Start-Demo.ps1') -DataRoot $runtimeRoot -PortBase $PortBase -LoopbackOnly -NoOpen -MemberOrigin $memberOrigin
        try {
            Invoke-TdsNative 'node.exe' @(
                (Join-Path $scripts 'tests/check-cold-requests.mjs'), $paths.CA,
                "https://127.0.0.1:$($ports['service-desk'].Https)",
                "https://127.0.0.1:$($ports['check-collect'].Https)", "$memberOrigin/s/$slug"
            )
        } catch {
            $failures += 'Concurrent startup pages'
            Write-Warning $_
        }
        $e2e = Join-Path $checkout 'tests/e2e'
        $browser = @{
            TDS_WINDOWS_SMOKE_PORT_BASE = [string]$PortBase
            TDS_SMOKE_ARTIFACTS = $ArtifactDirectory
            TDS_SMOKE_LAUNCHER = Join-Path $paths.Home 'demo-launcher.html'
            TDS_MEMBER_ORIGIN = $memberOrigin
            TDS_DEMO_PASSWORD = Get-SmokePassword $paths 'service-desk'
            TDS_CC_DEMO_PASSWORD = Get-SmokePassword $paths 'check-collect'
            TDS_MEMBER_E2E_PHP = $paths.Php
            TDS_MEMBER_E2E_ENV_PATH = Join-Path $paths.Data 'check-collect'
            TDS_MEMBER_E2E_DATABASE = Join-Path $paths.Data 'check-collect/demo.sqlite'
            PHPRC = $paths.Ini
            PHP_INI_SCAN_DIR = ''
        }
        Invoke-TdsNative 'npm.cmd' @('ci', '--include=dev') @{} $e2e
        Invoke-TdsNative 'npx.cmd' @('playwright', 'install', 'chromium', 'webkit') @{} $e2e
        try {
            Invoke-TdsNative 'npm.cmd' @('test', '--', '--reporter=list') $browser $e2e
        } catch {
            $failures += 'Playwright Smoke C'
            Write-Warning $_
        }
        if ($failures.Count) { throw "Acceptance checks failed: $($failures -join ', ')." }
        $passed = $true
    } finally {
        & (Join-Path $scripts 'Stop-Demo.ps1') -DataRoot $runtimeRoot
        $stopped = $true
    }
} finally {
    if ($stopped) {
        $confirmed = [IO.Path]::GetFullPath($testRoot)
        if ($confirmed -cne (Join-Path $temp $testName)) { throw 'Unexpected acceptance test directory.' }
        Assert-TdsNoReparsePoints $confirmed
        Assert-TdsNoReparsePoints $checkout
        if ($checkedOut) {
            Invoke-TdsNative 'git.exe' @('-C', $operatorProject, 'worktree', 'remove', '--force', $checkout)
        }
        if (!$passed -and (Test-Path -LiteralPath $runtimeRoot -PathType Container)) {
            Write-Warning "Preserving the private runtime at $runtimeRoot. App exception logs are under data/<app>/storage/logs/security.jsonl."
        } else {
            Remove-Item -LiteralPath $confirmed -Recurse -Force
        }
    } else {
        Write-Warning "Acceptance stop could not verify both processes. Preserving $testRoot for recovery."
    }
}
