#Requires -Version 7.4
<#
.SYNOPSIS
Build the private TDS kiosk installer on a USB disk or in a standalone VHDX.
.DESCRIPTION
Use an elevated Windows PowerShell 7 session. Full builds need 7-Zip and GnuPG
(Git for Windows includes gpg.exe and gpgv.exe). VHDX builds need Hyper-V tools.
Certificate, maintenance hash and GRUB hash inputs default to the
existing demo data root. SettingsOnly replaces CIDATA on an existing installer.
.EXAMPLE
./New-KioskUsb.ps1 -DiskNumber 3 -WhatIf
.EXAMPLE
./New-KioskUsb.ps1 -CreateGrubKey
.EXAMPLE
./New-KioskUsb.ps1 -CreateGrubKey -ReplaceGrubKey -WhatIf
.EXAMPLE
./New-KioskUsb.ps1 -VhdPath "$env:LOCALAPPDATA\TempleDigitalServices\m10\usb\installer.vhdx"
#>
[CmdletBinding(SupportsShouldProcess, DefaultParameterSetName = 'Usb')]
param(
    [Parameter(Mandatory, ParameterSetName = 'Usb')][uint32]$DiskNumber,
    [Parameter(Mandatory, ParameterSetName = 'Vhd')][string]$VhdPath,
    [Parameter(Mandatory, ParameterSetName = 'GrubKey')][switch]$CreateGrubKey,
    [Parameter(ParameterSetName = 'GrubKey')][switch]$ReplaceGrubKey,
    [string]$DataRoot,
    [string]$MaintenanceHashFile,
    [ValidateSet('lan', 'cable', IgnoreCase = $false)][string]$HostLink = 'lan',
    [string]$HostName,
    [string]$KioskHostname = 'tds-kiosk',
    [string]$ChMeetingsOrigin,
    [switch]$NoChMeetings,
    [switch]$PersistPairing,
    [switch]$AllowConsoleSwitch,
    [string]$SnapBundle,
    [switch]$SettingsOnly
)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -Force -DisableNameChecking
Import-Module (Join-Path $PSScriptRoot 'lib/TdsKiosk.psm1') -Force -DisableNameChecking
Import-Module (Join-Path $PSScriptRoot 'lib/TdsKioskUsb.psm1') -Force -DisableNameChecking

$paths = Get-TdsPaths $DataRoot
$kioskRoot = Join-Path $paths.Home 'kiosk'
$grubKey = Join-Path $kioskRoot 'grub.key'
if ($PSCmdlet.ParameterSetName -eq 'GrubKey') {
    $action = 'Create the private GRUB password hash'
    if ($ReplaceGrubKey) {
        $action = 'Replace the existing private GRUB password hash'
        if (!$PSBoundParameters.ContainsKey('Confirm')) { $ConfirmPreference = 'Low' }
    }
    if (!$PSCmdlet.ShouldProcess($grubKey, $action)) { return }
    Assert-TdsNoReparsePoints $grubKey
    Assert-TdsPrivateAcl $kioskRoot
    if ($ReplaceGrubKey) {
        if (!(Test-Path -LiteralPath $grubKey -PathType Leaf)) { throw 'There is no existing grub.key to replace.' }
        Assert-TdsPrivateAcl $grubKey
    } elseif (Test-Path -LiteralPath $grubKey) {
        throw 'grub.key already exists. Use -CreateGrubKey -ReplaceGrubKey to replace it.'
    }
    $password = Read-Host 'GRUB password (8 to 64 printable ASCII characters)' -AsSecureString
    try {
        $confirmation = Read-Host 'Confirm GRUB password' -AsSecureString
        try {
            $hash = New-TdsKioskGrubHash $password $confirmation
            $stagedKey = Join-Path $kioskRoot "grub-$([guid]::NewGuid()).tmp"
            $stream = [IO.File]::Open($stagedKey, 'CreateNew', 'Write', 'None')
            try {
                try { $stream.Write([Text.Encoding]::ASCII.GetBytes($hash + "`n")) } finally { $stream.Dispose() }
                Assert-TdsPrivateAcl $stagedKey
                if ($ReplaceGrubKey) { [IO.File]::Replace($stagedKey, $grubKey, [NullString]::Value) }
                else { [IO.File]::Move($stagedKey, $grubKey) }
            } finally { [IO.File]::Delete($stagedKey) }
        } finally { $confirmation.Dispose() }
    } finally { $password.Dispose() }
    return
}
$usbPaths = Get-TdsPaths (Join-Path $paths.Home 'm10/usb')
if (!$MaintenanceHashFile) { $MaintenanceHashFile = Join-Path $kioskRoot 'maintenance.key' }
if (!$PSBoundParameters.ContainsKey('HostName')) { $HostName = $env:COMPUTERNAME.ToLowerInvariant() }
if ($PSBoundParameters.ContainsKey('ChMeetingsOrigin')) { Write-TdsKioskChMeetingsNotice -NoChMeetings:$NoChMeetings }
$settings = New-TdsKioskSettings -Platform hardware -HostLink $HostLink -HostName $HostName `
    -KioskHostname $KioskHostname -NoChMeetings:$NoChMeetings -PersistPairing:$PersistPairing `
    -AllowConsoleSwitch:$AllowConsoleSwitch

$fileBacked = $PSCmdlet.ParameterSetName -eq 'Vhd'
if ($fileBacked) {
    $vhdParent = Split-Path -Parent $VhdPath
    if (![IO.Path]::IsPathFullyQualified($VhdPath) -or $VhdPath -cne [IO.Path]::GetFullPath($VhdPath) -or
        (Split-Path -Leaf $VhdPath) -notmatch '^[^:\\/:]+\.vhdx$' -or $vhdParent -notmatch '^[A-Z]:\\') {
        throw 'Supply an absolute, canonical local .vhdx path.'
    }
    Assert-TdsNoReparsePoints $VhdPath
    if ($vhdParent -ine $usbPaths.Home -or (Test-Path -LiteralPath $vhdParent)) {
        Assert-TdsPrivateAcl $vhdParent
    }
    if ($SettingsOnly) {
        if (!(Test-Path -LiteralPath $VhdPath -PathType Leaf)) { throw 'SettingsOnly requires an existing installer VHDX.' }
        Assert-TdsPrivateAcl $VhdPath
        $originalVhd = Get-VHD -Path $VhdPath
        if ($originalVhd.Attached -or $originalVhd.VhdType -eq 'Differencing') {
            throw 'Use a detached installer VHDX with no parent disk.'
        }
    } elseif (Get-TdsItem $VhdPath) { throw 'Choose a new VHDX path for a full installer build.' }
    $description = $VhdPath
} else {
    $target = Get-TdsKioskUsbDisk -Number $DiskNumber
    $disk = $target.Disk
    $description = "Disk $($disk.Number), $($disk.FriendlyName), $($disk.Size) bytes"
    if ($SettingsOnly) { $null = Get-TdsKioskUsbSettingsPartition $target 512MB }
}
$action = if ($SettingsOnly) { 'Replace the CIDATA settings partition' } else { 'Build the TDS kiosk installer' }
if (!$PSCmdlet.ShouldProcess($description, $action)) { return }
$ca = if (Test-Path -LiteralPath $paths.CA -PathType Leaf) { Get-TdsLocalCA $paths.CA }
try {
    if (!$ca -or !(Test-TdsSiteCA $ca)) {
        throw 'Kiosk USB media requires a site CA. Run New-SiteCA.ps1 -BackupPath <file.pfx> once, then Install-Runtime.ps1 -SiteCA <file.pfx>.'
    }
    # Stage the same public certificate that passed the site CA check.
    $siteCertificate = $ca.ExportCertificatePem()
} finally { if ($ca) { $ca.Dispose() } }
if (!$fileBacked) {
    $message = if ($SettingsOnly) { 'Erase and replace CIDATA on this USB disk?' } else { 'Erase this USB disk and build the kiosk installer?' }
    if (!$PSCmdlet.ShouldContinue($message, $description)) { return }
}

$principal = [Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if (!$principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Build kiosk installer media from an elevated PowerShell window.'
}
foreach ($inputPath in $MaintenanceHashFile, $grubKey) {
    Assert-TdsNoReparsePoints ([IO.Path]::GetFullPath($inputPath))
}
Assert-TdsPrivateAcl $MaintenanceHashFile
if (!(Test-Path -LiteralPath $grubKey -PathType Leaf)) {
    throw 'Create grub.key with New-KioskUsb.ps1 -CreateGrubKey before building the installer.'
}
Assert-TdsPrivateAcl $grubKey
$grubHash = [IO.File]::ReadAllText($grubKey).Trim()
Assert-TdsKioskGrubHash $grubHash
$maintenanceHash = [IO.File]::ReadAllText((Resolve-Path -LiteralPath $MaintenanceHashFile).ProviderPath).Trim()
Assert-TdsKioskMaintenanceHash $maintenanceHash
$material = [pscustomobject]@{ Certificate = $siteCertificate; MaintenanceHash = $maintenanceHash }

Initialize-TdsPrivateRoot $usbPaths
$cache = Join-Path $usbPaths.Home 'cache'
Assert-TdsNoReparsePoints $cache
if (!(Test-Path -LiteralPath $cache)) { $null = New-Item -ItemType Directory -Path $cache }
Assert-TdsPrivateAcl $cache
$assets = Get-TdsKioskUsbAssetLock
$build = Join-Path $usbPaths.Home "build-$([guid]::NewGuid())"
$null = New-Item -ItemType Directory -Path $build
try {
    $seed = Join-Path $build 'seed'
    $installer = Join-Path $build 'installer'
    $debs = @($assets.kioskOfflineDebs | ForEach-Object { Get-TdsKioskUsbAssetFile $_ $cache })
    New-TdsKioskUsbSeed -Directory $seed -Settings $settings -Material $material -GuestFiles (Get-TdsKioskGuestFiles) `
        -Debs $debs -MediaManifestSha256 $assets.ubuntuInstaller.mediaManifestSha256 -SnapBundle $SnapBundle `
        -GrubHash $grubHash `
        -Confirm:$false
    if (!$SettingsOnly) {
        Assert-TdsKioskUbuntuChecksum $assets.ubuntuInstaller $build
        $iso = Get-TdsKioskUsbAssetFile $assets.ubuntuInstaller $cache
        Expand-TdsKioskUbuntuIso $iso $installer
    }
    if ($fileBacked) {
        $workingVhd = if ($SettingsOnly) { $VhdPath } else {
            Join-Path $vhdParent "tds-build-$([guid]::NewGuid()).vhdx"
        }
        $createdVhd = $false
        try {
            Assert-TdsNoReparsePoints $workingVhd
            Assert-TdsPrivateAcl $vhdParent
            if ($SettingsOnly) {
                Assert-TdsPrivateAcl $workingVhd
                $latest = Get-VHD -Path $workingVhd
                if ($latest.Attached -or $latest.DiskIdentifier -ne $originalVhd.DiskIdentifier -or
                    $latest.VhdType -ne $originalVhd.VhdType -or $latest.Size -ne $originalVhd.Size) {
                    throw 'The installer VHDX changed during staging.'
                }
            } else {
                $size = 4096MB + (Get-TdsKioskUsbSeedSize $seed) + 16MB
                $null = New-VHD -Path $workingVhd -SizeBytes $size -Dynamic
                $createdVhd = $true
            }
            $vhd = Mount-VHD -Path $workingVhd -NoDriveLetter -Passthru
            try {
                $fileTarget = Get-TdsKioskUsbDisk -Number $vhd.DiskNumber -FileBacked
                Write-TdsKioskUsbDisk -Target $fileTarget -Seed $seed -Installer $installer -SettingsOnly:$SettingsOnly
            } finally { Dismount-VHD -Path $workingVhd }
            if (!$SettingsOnly) {
                Assert-TdsNoReparsePoints $VhdPath
                [IO.File]::Move($workingVhd, $VhdPath)
                $createdVhd = $false
            }
        } finally {
            if ($createdVhd -and !(Get-VHD -Path $workingVhd).Attached) { [IO.File]::Delete($workingVhd) }
        }
    } else {
        $current = Get-TdsKioskUsbDisk -Number $DiskNumber
        Assert-TdsKioskUsbSameDisk $target $current
        Write-TdsKioskUsbDisk -Target $current -Seed $seed -Installer $installer -SettingsOnly:$SettingsOnly
    }
} finally {
    Assert-TdsNoReparsePoints $build
    if ((Split-Path -Parent $build) -cne $usbPaths.Home -or (Get-TdsFinalPath $build) -cne $build) {
        throw 'Refusing to clean up staging outside the private installer directory.'
    }
    Remove-Item -LiteralPath $build -Recurse -Force
}
Write-Information "Kiosk installer ready. $description" -InformationAction Continue
