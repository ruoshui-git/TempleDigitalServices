#Requires -Version 7.4
[CmdletBinding(SupportsShouldProcess)]
param([Parameter(Mandatory)][ValidateSet('base-OS', 'validated-kiosk')][string]$Name)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsKiosk.psm1') -Force -DisableNameChecking
$vm = Get-TdsManagedKioskVM
if (!$vm -or $vm.State -ne 'Off') { throw 'Shut down the managed TDS-Kiosk VM first.' }
$checkpoints = @(Get-VMSnapshot -VM $vm | Select-Object -ExpandProperty Name)
if ($Name -in $checkpoints) { return }
if ($Name -eq 'base-OS' -and $checkpoints.Count) { throw 'Take the base-OS checkpoint before first boot.' }
if ($Name -eq 'validated-kiosk' -and 'base-OS' -notin $checkpoints) { throw 'Missing base-OS checkpoint.' }
if ($PSCmdlet.ShouldProcess($vm.Name, "Create offline checkpoint $Name")) {
    if ($Name -eq 'validated-kiosk') {
        Get-VMDvdDrive -VM $vm | Set-VMDvdDrive -Path $null
    }
    Checkpoint-VM -VM $vm -SnapshotName $Name
}
