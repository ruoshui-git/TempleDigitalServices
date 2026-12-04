#Requires -Version 7.4
[CmdletBinding()]
param(
    [Parameter(Mandatory)][ValidateSet('service-desk', 'check-collect')][string]$App,
    [Parameter(Mandatory)][string]$Destination,
    [string]$Revision = 'HEAD'
)

$ErrorActionPreference = 'Stop'
$App = $App.ToLowerInvariant()
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -Force -DisableNameChecking
$project = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$commit = Invoke-TdsNative 'git.exe' @('-C', $project, 'rev-parse', '--verify', '--end-of-options', "$Revision^{commit}")
$target = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($Destination)
Assert-TdsNoReparsePoints $target
if (Get-TdsItem $target) { throw 'Choose a new package destination.' }

$files = @(
    "apps/$App", "infra/caddy/$App.Caddyfile", 'packages/design',
    'tools/runtime.lock.json', 'tools/demo-password.php',
    'tools/windows/Install-Runtime.ps1', 'tools/windows/Reset-DemoData.ps1',
    'tools/windows/Start-Demo.ps1', 'tools/windows/Stop-Demo.ps1',
    'tools/windows/lib/TdsDemo.psm1', 'tools/windows/lib/site-ca.ps1', 'tools/windows/lib/cache-views.php',
    'docs/INDEPENDENT_DEPLOYMENT.md', 'docs/project/contracts/contracts.ts',
    "docs/project/contracts/$App.sql", 'docs/project/contracts/idempotency-v1.sql'
)
if ($App -eq 'service-desk') { $files += 'infra/mock-form' }
else { $files += 'tools/windows/lib/member-qr.php' }

$archive = Join-Path ([IO.Path]::GetTempPath()) "tds-$([guid]::NewGuid()).zip"
try {
    Invoke-TdsNative 'git.exe' (@('-C', $project, 'archive', '--format=zip', "--output=$archive", $commit, '--') + $files)
    New-Item -ItemType Directory -Path $target | Out-Null
    [IO.Compression.ZipFile]::ExtractToDirectory($archive, $target)
    Write-TdsAtomicText (Join-Path $target 'standalone.json') (@{ app = $App; commit = $commit } | ConvertTo-Json)
    Write-Host "Exported $App at $commit to $target."
} finally {
    if (Test-Path -LiteralPath $archive) { Remove-Item -LiteralPath $archive }
}
