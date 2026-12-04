#Requires -Version 7.4
[CmdletBinding(SupportsShouldProcess)]
param()

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsKiosk.psm1') -Force -DisableNameChecking
$vm = Get-TdsManagedKioskVM
if (!$vm -or $vm.State -eq 'Off') { return }
if ($vm.State -ne 'Running') { throw "Resume the VM before requesting guest shutdown. State: $($vm.State)" }
if ($PSCmdlet.ShouldProcess($vm.Name, 'Shut down kiosk guest gracefully')) {
    Stop-VM -VM $vm
}
