#Requires -Version 7.4
[CmdletBinding(SupportsShouldProcess)]
param(
    [string]$DataRoot,
    [Parameter(Mandatory)][string]$Adapter,
    [ValidateNotNullOrEmpty()][string]$ShareInternetFrom,
    [switch]$Remove
)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -Force -DisableNameChecking
$paths = Get-TdsPaths $DataRoot
$common = @{ WhatIf = $WhatIfPreference }
if ($PSBoundParameters.ContainsKey('Confirm')) { $common.Confirm = $PSBoundParameters['Confirm'] }
Invoke-TdsCableSetup $paths $Adapter $ShareInternetFrom -Remove:$Remove @common
