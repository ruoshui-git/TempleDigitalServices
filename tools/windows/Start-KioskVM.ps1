#Requires -Version 7.4
[CmdletBinding(SupportsShouldProcess)]
param()

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsKiosk.psm1') -Force -DisableNameChecking
$vm = Get-TdsManagedKioskVM
if (!$vm) { throw 'Run New-KioskVM.ps1 first.' }
if ($vm.State -eq 'Running') { return }
Assert-TdsKioskMemory
if ($PSCmdlet.ShouldProcess($vm.Name, 'Start kiosk VM')) {
    Start-VM -VM $vm
}
