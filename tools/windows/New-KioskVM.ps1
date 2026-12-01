#Requires -Version 7.4
[CmdletBinding(SupportsShouldProcess)]
param(
    [string]$DataRoot,
    [string]$MaintenanceHashFile,
    [string]$PublicKeyPath,
    [string]$ChMeetingsOrigin,
    [switch]$PersistPairing,
    [switch]$Recreate
)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -DisableNameChecking
Import-Module (Join-Path $PSScriptRoot 'lib/TdsKiosk.psm1') -DisableNameChecking

$paths = Get-TdsPaths $DataRoot
$kioskPaths = Get-TdsPaths (Join-Path $paths.Home 'kiosk')
if (!$MaintenanceHashFile) { $MaintenanceHashFile = Join-Path $kioskPaths.Home 'maintenance.key' }
if (!$PublicKeyPath) { $PublicKeyPath = Join-Path $kioskPaths.Home 'servicedesk-public.pem' }
$null = Get-TdsChMeetingsFilter $ChMeetingsOrigin
Assert-TdsKioskMemory
$existing = Get-TdsManagedKioskVM
if ($existing -and !$Recreate) { throw 'TDS-Kiosk already exists. Use -Recreate to replace its VM registration.' }
if ($existing -and $existing.State -ne 'Off') { throw 'Stop TDS-Kiosk before recreating it.' }

$null = Get-VMSwitch -Name 'Default Switch'
$hostAddress = Get-TdsKioskHostAddress
$action = 'Create Gen2 VM with 2 vCPU, 2 GiB static RAM, 32 GiB dynamic VHDX, Default Switch, Secure Boot and a CIDATA DVD'
if ($existing) { $action = "Replace existing VM registration and checkpoints (retain old files). $action" }
if (!$PSCmdlet.ShouldProcess('TDS-Kiosk', $action)) { return }
Assert-TdsFirewallAdministrator
Assert-TdsNoReparsePoints $paths.CA
Assert-TdsNoReparsePoints $PublicKeyPath
Assert-TdsNoReparsePoints $MaintenanceHashFile
Assert-TdsPrivateAcl $MaintenanceHashFile

$userData = New-TdsKioskUserData -HostAddress $hostAddress `
    -MaintenanceHash ([IO.File]::ReadAllText((Resolve-Path -LiteralPath $MaintenanceHashFile).ProviderPath).Trim()) `
    -CertificatePath (Resolve-Path -LiteralPath $paths.CA).ProviderPath `
    -PublicKeyPath (Resolve-Path -LiteralPath $PublicKeyPath).ProviderPath `
    -ChMeetingsOrigin $ChMeetingsOrigin -PersistPairing:$PersistPairing
$sevenZip = (Get-Command 7z.exe -CommandType Application).Source
$image = Get-TdsKioskAsset ubuntu
$qemu = Get-TdsKioskAsset qemu
$veyon = Get-TdsKioskAsset veyonGuest
Initialize-TdsPrivateRoot $kioskPaths

$buildId = [guid]::NewGuid().ToString()
$build = Join-Path $kioskPaths.Home $buildId
$seed = Join-Path $build 'seed'
$disk = Join-Path $build 'kiosk.vhdx'
$iso = Join-Path $build 'cidata.iso'
$tools = Join-Path $build 'qemu'
$null = New-Item -ItemType Directory -Path $seed, $tools
try {
    [IO.File]::WriteAllText((Join-Path $seed 'user-data'), $userData)
    [IO.File]::WriteAllText((Join-Path $seed 'meta-data'), "instance-id: $buildId`nlocal-hostname: tds-kiosk`n")
    Copy-Item -LiteralPath $veyon -Destination (Join-Path $seed 'veyon.deb')
    New-TdsKioskSeedIso $seed $iso

    & $sevenZip x -y "-o$tools" $qemu 'qemu-img.exe' '*.dll' | Out-Null
    if ($LASTEXITCODE) { throw 'Failed to extract the verified QEMU converter.' }
    & (Join-Path $tools 'qemu-img.exe') convert -f qcow2 -O vhdx -o subformat=dynamic $image $disk
    if ($LASTEXITCODE) { throw 'QEMU image conversion failed.' }
    # QEMU marks the NTFS file sparse. Hyper-V requires a non-sparse backing file.
    if ((Get-Item -LiteralPath $disk).Attributes -band [IO.FileAttributes]::SparseFile) {
        & fsutil.exe sparse setflag $disk 0
        if ($LASTEXITCODE) { throw 'Could not clear NTFS sparse attributes on the VHDX.' }
    }
    Resize-VHD -Path $disk -SizeBytes 32GB
} finally {
    # Both directories were created under this build for this invocation.
    foreach ($directory in $seed, $tools) {
        if ((Resolve-Path -LiteralPath $directory).ProviderPath -ceq $directory -and
            (Split-Path -Parent $directory) -ceq $build) {
            Assert-TdsNoReparsePoints $directory
            Remove-Item -LiteralPath $directory -Recurse -Force
        }
    }
}

# Complete disk and seed staging before removing the previous registration.
if ((Get-TdsKioskHostAddress) -ne $hostAddress) { throw 'The Default Switch address changed during staging. Run the build again.' }
if ($existing) {
    $current = Get-TdsManagedKioskVM
    if (!$current -or $current.Id -ne $existing.Id -or $current.State -ne 'Off') {
        throw 'The existing VM changed during staging.'
    }
    Remove-VM -VM $current -Force
}
$vm = New-VM -Name 'TDS-Kiosk' -Generation 2 -Path $build -VHDPath $disk `
    -MemoryStartupBytes 2GB -SwitchName 'Default Switch'
try {
    Set-VM -VM $vm -ProcessorCount 2 -StaticMemory -AutomaticCheckpointsEnabled $false `
        -AutomaticStartAction Nothing -AutomaticStopAction ShutDown -CheckpointType Standard `
        -Notes "Temple Digital Services kiosk build $buildId"
    $null = Add-VMDvdDrive -VM $vm -Path $iso
    Set-VMFirmware -VM $vm -EnableSecureBoot On -SecureBootTemplate MicrosoftUEFICertificateAuthority `
        -BootOrder @(Get-VMHardDiskDrive -VM $vm)
} catch {
    Remove-VM -VM $vm -Force
    throw
}
Write-Host 'TDS-Kiosk is off. Create the base-OS checkpoint, then run Start-KioskVM.ps1.'
