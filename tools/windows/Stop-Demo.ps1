#Requires -Version 7.4
[CmdletBinding()]
param([string]$DataRoot)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -Force -DisableNameChecking
$paths = Get-TdsPaths $DataRoot
if (!(Test-Path -LiteralPath $paths.Run -PathType Container)) { return }
$lifecycle = Enter-TdsLock $paths
try { Stop-TdsServers $paths } finally { $lifecycle.Dispose() }
