Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'TdsDemo.psm1') -DisableNameChecking
Import-Module (Join-Path $PSScriptRoot 'TdsKiosk.psm1') -DisableNameChecking

$script:Infra = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../../../infra/kiosk'))
$script:Esp = '{c12a7328-f81f-11d2-ba4b-00a0c93ec93b}'
$script:BasicData = '{ebd0a0a2-b9e5-4433-87c0-68b6b72699c7}'
$script:Msr = '{e3c9e316-0b5c-4db8-817d-f92df00215ae}'
$script:InstallSize = 4096MB

function Get-TdsKioskUsbAssetLock {
    Get-Content -LiteralPath (Join-Path $script:Infra 'assets.lock.json') -Raw | ConvertFrom-Json -AsHashtable
}

function Assert-TdsKioskUsbDisk($Disk, [object[]]$Partitions = @(), [switch]$FileBacked) {
    if (!$FileBacked -and $Disk.BusType -ne 'USB') { throw 'The selected disk must have USB bus type.' }
    if ($FileBacked -and $Disk.BusType -ne 'File Backed Virtual') { throw 'The VHDX mount did not identify a file-backed disk.' }
    if ($Disk.IsBoot -or $Disk.IsSystem -or $Disk.IsReadOnly -or $Disk.IsOffline -or
        !$Disk.UniqueId -or !$Disk.Path) {
        throw 'The selected disk must be identifiable, online, writable, and outside the Windows boot and system disks.'
    }
    foreach ($partition in $Partitions) {
        $mounted = @($partition.AccessPaths | Where-Object { $_ -and $_ -notmatch '^\\\\\?\\Volume\{[0-9a-f-]+\}\\$' })
        if ("$($partition.DriveLetter)" -match '^[a-z]$' -or $mounted.Count) {
            throw 'The selected disk contains a mounted Windows volume.'
        }
    }
}

function Get-TdsKioskUsbDisk([uint32]$Number, [switch]$FileBacked) {
    $disk = Get-Disk -Number $Number
    Assert-TdsKioskUsbDisk $disk -FileBacked:$FileBacked
    # The Storage provider can return ObjectNotFound for a disk with no partitions.
    $partitions = @()
    if ($disk.NumberOfPartitions -gt 0) {
        $partitions = @(Get-Partition -Disk $disk | Sort-Object Offset)
        if ($partitions.Count -ne $disk.NumberOfPartitions) { throw 'The disk partition inventory changed.' }
    }
    Assert-TdsKioskUsbDisk $disk $partitions -FileBacked:$FileBacked
    [pscustomobject]@{ Disk = $disk; Partitions = $partitions }
}

function Assert-TdsKioskUsbSameDisk($Before, $After) {
    foreach ($field in 'Number', 'UniqueId', 'Path', 'SerialNumber', 'Size', 'PartitionStyle') {
        if ($Before.Disk.$field -cne $After.Disk.$field) { throw 'The selected disk changed after confirmation.' }
    }
    if ($Before.Partitions.Count -ne $After.Partitions.Count) { throw 'The selected disk layout changed after confirmation.' }
    for ($i = 0; $i -lt $Before.Partitions.Count; $i++) {
        foreach ($field in 'Offset', 'Size', 'Guid', 'GptType', 'MbrType') {
            if ($Before.Partitions[$i].$field -cne $After.Partitions[$i].$field) {
                throw 'The selected disk layout changed after confirmation.'
            }
        }
    }
}

function Get-TdsKioskUsbSettingsPartition($Target, [long]$MinimumSize) {
    $parts = $Target.Partitions
    if ($Target.Disk.PartitionStyle -ne 'GPT' -or $parts.Count -ne 2 -or
        $parts[0].GptType -ne $script:Esp -or $parts[1].GptType -ne $script:BasicData -or
        !$parts[1].NoDefaultDriveLetter -or $parts[1].Size -lt $MinimumSize) {
        throw 'Expected a two-partition TDS installer with sufficient space in CIDATA.'
    }
    foreach ($i in 0, 1) {
        $volume = Get-Volume -Partition $parts[$i]
        $label = @('TDSINSTALL', 'CIDATA')[$i]
        if ($volume.FileSystem -ne 'FAT32' -or $volume.FileSystemLabel -cne $label) {
            throw "Expected an existing FAT32 ${label} partition."
        }
    }
    $parts[1]
}

function Get-TdsKioskUsbAssetFile($Asset, [string]$Cache) {
    $name = Split-Path -Leaf $Asset.url
    $file = Join-Path $Cache $name
    Assert-TdsNoReparsePoints $file
    if ((Test-Path -LiteralPath $file -PathType Leaf) -and
        (Get-FileHash -LiteralPath $file).Hash -eq $Asset.sha256) { return $file }

    $partial = "$file.$([guid]::NewGuid()).part"
    try {
        & curl.exe -fsSL --retry 2 -o $partial $Asset.url
        if ($LASTEXITCODE -or (Get-FileHash -LiteralPath $partial).Hash -ne $Asset.sha256) {
            throw "Download or checksum verification failed for $name."
        }
        [IO.File]::Move($partial, $file, $true)
    } finally { [IO.File]::Delete($partial) }
    $file
}

function Assert-TdsKioskUbuntuChecksum($Asset, [string]$Work) {
    $gpg = (Get-Command gpg.exe -CommandType Application | Select-Object -First 1).Source
    $gpgv = (Get-Command gpgv.exe -CommandType Application | Select-Object -First 1).Source
    $gpgHome = Join-Path $Work 'gnupg'
    $null = New-Item -ItemType Directory -Path $gpgHome
    $sums = Join-Path $Work 'SHA256SUMS'
    $signature = Join-Path $Work 'SHA256SUMS.gpg'
    $key = Join-Path $Work 'ubuntu-signing.asc'
    $keyring = Join-Path $gpgHome 'ubuntu-signing.gpg'
    $source = $Asset.url.Substring(0, $Asset.url.LastIndexOf('/') + 1)
    foreach ($download in @(
        @{ url = "${source}SHA256SUMS"; path = $sums },
        @{ url = "${source}SHA256SUMS.gpg"; path = $signature },
        @{ url = $Asset.signerUrl; path = $key }
    )) {
        & curl.exe -fsSL --retry 2 -o $download.path $download.url
        if ($LASTEXITCODE) { throw 'Could not obtain Canonical checksum verification material.' }
    }
    & $gpg --no-options --homedir $gpgHome --batch --no-tty --no-autostart --output $keyring --dearmor $key 2>$null
    if ($LASTEXITCODE) { throw 'Could not read the Ubuntu ISO signing key.' }
    $status = @(& $gpgv --homedir $gpgHome --keyring 'ubuntu-signing.gpg' --status-fd 1 $signature $sums 2>$null)
    $validSigner = '^\[GNUPG:\] VALIDSIG ' + [regex]::Escape($Asset.signerFingerprint) + ' '
    if ($LASTEXITCODE -or !($status -cmatch $validSigner)) {
        throw 'Canonical checksums did not verify with the pinned Ubuntu ISO signer.'
    }
    $isoName = [regex]::Escape((Split-Path -Leaf $Asset.url))
    $hashes = @(Get-Content -LiteralPath $sums | Where-Object { $_ -cmatch "^[a-f0-9]{64} [ *]$isoName$" })
    if ($hashes.Count -ne 1 -or $hashes[0].Substring(0, 64) -cne $Asset.sha256) {
        throw 'The ISO hash in the signed checksums differs from the asset lock.'
    }
}

function Get-TdsKioskGrubConfiguration {
    @"
set default=0
set timeout_style=menu
set timeout=10
loadfont unicode

menuentry "Boot from this computer's disk" {
    exit 1
}
menuentry "Install TDS kiosk `u{2013} ERASES this computer's disk" {
    search --no-floppy --label --set=root TDSINSTALL
    linux /casper/hwe-vmlinuz live-media=/dev/disk/by-label/TDSINSTALL ds=nocloud autoinstall tds-kiosk-install noprompt fsck.mode=skip ---
    initrd /casper/hwe-initrd
}
"@ -replace "\r\n", "`n"
}

function ConvertTo-TdsKioskUsbWriteFile([string]$Path, [string]$Content, [string]$Mode) {
    [ordered]@{
        path = $Path
        owner = 'root:root'
        permissions = $Mode
        encoding = 'b64'
        content = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes(($Content.TrimEnd() -replace "\r\n", "`n") + "`n"))
    }
}

function New-TdsKioskUsbSeed {
    [CmdletBinding(SupportsShouldProcess)]
    param(
        [string]$Directory,
        [string]$Settings,
        $Material,
        [System.Collections.IDictionary]$GuestFiles,
        [string]$Veyon,
        [string[]]$Debs = @(),
        [string]$MediaManifestSha256,
        [string]$SnapBundle
    )
    if (!$PSCmdlet.ShouldProcess($Directory, 'Stage the private CIDATA files')) { return }
    $payload = Join-Path $Directory 'tds'
    $null = New-Item -ItemType Directory -Path $payload
    [IO.File]::WriteAllText((Join-Path $payload 'kiosk.conf'), $Settings)
    [IO.File]::WriteAllText((Join-Path $payload 'demo-root.crt'), ($Material.Certificate.TrimEnd() + "`n"))
    [IO.File]::WriteAllText((Join-Path $payload 'servicedesk-public.pem'), ($Material.PublicKey.TrimEnd() + "`n"))
    Copy-Item -LiteralPath $Veyon -Destination (Join-Path $payload 'veyon.deb')
    if ($Debs.Count) {
        $packageDir = Join-Path $payload 'debs'
        $null = New-Item -ItemType Directory -Path $packageDir
        Copy-Item -LiteralPath $Debs -Destination $packageDir
    }
    if ($SnapBundle) {
        Assert-TdsNoReparsePoints $SnapBundle
        $files = @(Get-ChildItem -LiteralPath $SnapBundle -Force)
        if (!$files.Count) { throw 'The snap bundle must contain .snap and .assert pairs.' }
        foreach ($file in $files) {
            if ($file.PSIsContainer -or ($file.Attributes -band [IO.FileAttributes]::ReparsePoint) -or
                $file.Name -cnotmatch '^[a-z0-9][a-z0-9_.+-]*\.(snap|assert)$') {
                throw 'The snap bundle may contain only regular .snap and .assert files.'
            }
            $peer = if ($file.Extension -ceq '.snap') { 'assert' } else { 'snap' }
            if ("$($file.BaseName).$peer" -cnotin $files.Name) { throw 'Each snap needs a matching assertion and vice versa.' }
            if (!$file.Length -or $file.Length -ge 4GB) { throw 'A snap bundle member is empty or exceeds the FAT32 file limit.' }
        }
        $snaps = Join-Path $payload 'snaps'
        $null = New-Item -ItemType Directory -Path $snaps
        Copy-Item -LiteralPath $files.FullName -Destination $snaps
    }
    $manifest = foreach ($file in (Get-ChildItem -LiteralPath $payload -File -Recurse | Sort-Object FullName)) {
        $relative = [IO.Path]::GetRelativePath($payload, $file.FullName).Replace('\', '/')
        "$((Get-FileHash -LiteralPath $file.FullName).Hash.ToLowerInvariant())  $relative"
    }
    $manifestPath = Join-Path $payload 'manifest.sha256'
    [IO.File]::WriteAllText($manifestPath, ($manifest -join "`n") + "`n")

    $installRoot = '/run/tds-kiosk-install'
    $installer = Get-Content -LiteralPath (Join-Path $script:Infra 'install/install.py') -Raw
    $files = @(
        (ConvertTo-TdsKioskUsbWriteFile "$installRoot/install.py" $installer '0700')
        (ConvertTo-TdsKioskUsbWriteFile "$installRoot/maintenance.hash" $Material.MaintenanceHash '0600')
    )
    foreach ($entry in $GuestFiles.GetEnumerator()) {
        if ($entry.Key -cnotmatch '^/(?:etc|usr/local)(?:/[A-Za-z0-9_-][A-Za-z0-9_.-]*)+$') {
            throw 'Unexpected installed path in the kiosk guest file set.'
        }
        $files += ConvertTo-TdsKioskUsbWriteFile "${installRoot}/guest$($entry.Key)" $entry.Value (Get-TdsKioskGuestFileMode $entry.Key)
    }
    $config = Get-Content -LiteralPath (Join-Path $script:Infra 'install/autoinstall.json') -Raw | ConvertFrom-Json -AsHashtable
    $manifestHash = (Get-FileHash -LiteralPath $manifestPath).Hash.ToLowerInvariant()
    $config.autoinstall['early-commands'] = ,@(
        '/usr/bin/python3', "$installRoot/install.py", 'preflight', $manifestHash, $MediaManifestSha256
    )
    $config.autoinstall['late-commands'] = ,@('/usr/bin/python3', "$installRoot/install.py", 'finish')
    $config.write_files = $files
    $configJson = $config | ConvertTo-Json -Depth 16
    [IO.File]::WriteAllText((Join-Path $Directory 'user-data'), "#cloud-config`n$configJson`n")
    [IO.File]::WriteAllText((Join-Path $Directory 'meta-data'), "instance-id: tds-kiosk-$([guid]::NewGuid())`n")
}

function Get-TdsKioskUsbSeedSize([string]$Directory) {
    # Account for per-file allocation and leave room for FAT metadata.
    $contentBytes = (Get-ChildItem -LiteralPath $Directory -File -Recurse | ForEach-Object {
        [Math]::Ceiling($_.Length / 32768) * 32768
    } | Measure-Object -Sum).Sum
    $size = [long]([Math]::Ceiling(($contentBytes + 128MB) / 1MB) * 1MB)
    if ($size -gt 30GB) { throw 'CIDATA exceeds the supported Windows FAT32 partition size.' }
    [Math]::Max($size, 512MB)
}

function Copy-TdsKioskUsbPartition($Partition, [string]$Label, [string]$Source, [switch]$SettingsOnly) {
    Add-PartitionAccessPath -InputObject $Partition -AssignDriveLetter -Confirm:$false
    $mounted = Get-Partition -UniqueId $Partition.UniqueId
    $root = "$($mounted.DriveLetter):\"
    try {
        if ($mounted.DriveLetter -notmatch '^[A-Z]$') { throw 'Cannot obtain a temporary installer drive letter.' }
        if ($SettingsOnly) {
            $metadata = Join-Path $root 'meta-data'
            if (!(Test-Path -LiteralPath $metadata -PathType Leaf) -or (Get-Item -LiteralPath $metadata).Length -gt 128 -or
                [IO.File]::ReadAllText($metadata) -cnotmatch '\Ainstance-id: tds-kiosk-[0-9a-f-]{36}\r?\n\z') {
                throw 'CIDATA does not contain a TDS installer instance ID.'
            }
        }
        $null = Format-Volume -Partition $mounted -FileSystem FAT32 -NewFileSystemLabel $Label -Force -Confirm:$false
        if ($Label -ceq 'CIDATA') {
            Copy-Item -LiteralPath (Join-Path $Source 'tds'), (Join-Path $Source 'meta-data') -Destination $root -Recurse -Force
            # Publish user-data last: incomplete media must never offer an autoinstall.
            Copy-Item -LiteralPath (Join-Path $Source 'user-data') -Destination $root
        } else {
            foreach ($item in (Get-ChildItem -LiteralPath $Source -Force)) {
                Copy-Item -LiteralPath $item.FullName -Destination $root -Recurse -Force
            }
        }
    } finally {
        if ($mounted.DriveLetter -match '^[A-Z]$') {
            Remove-PartitionAccessPath -InputObject $mounted -AccessPath $root -Confirm:$false
        }
    }
}

function Write-TdsKioskUsbDisk($Target, [string]$Seed, [string]$Installer, [switch]$SettingsOnly) {
    $seedSize = Get-TdsKioskUsbSeedSize $Seed
    if ($SettingsOnly) {
        $seedPartition = Get-TdsKioskUsbSettingsPartition $Target $seedSize
        Copy-TdsKioskUsbPartition $seedPartition CIDATA $Seed -SettingsOnly
        return
    }
    if ($Target.Disk.Size -lt ($script:InstallSize + $seedSize + 4MB)) {
        throw 'The target is too small for both installer partitions.'
    }
    if ($Target.Disk.PartitionStyle -ne 'RAW') {
        $disk = Clear-Disk -InputObject $Target.Disk -RemoveData -RemoveOEM -PassThru -Confirm:$false
    } else { $disk = $Target.Disk }
    $disk = Initialize-Disk -InputObject $disk -PartitionStyle GPT -PassThru
    # Windows can create an MSR on GPT initialization for fixed-type media.
    # The installer has exactly two partitions, including on the VHDX path.
    $disk = Get-Disk -UniqueId $Target.Disk.UniqueId
    if ($disk.Number -ne $Target.Disk.Number -or $disk.Path -cne $Target.Disk.Path -or
        $disk.Size -ne $Target.Disk.Size -or $disk.PartitionStyle -ne 'GPT') {
        throw 'The selected disk changed during initialization.'
    }
    if ($disk.NumberOfPartitions) {
        $reserved = @(Get-Partition -Disk $disk)
        if ($reserved.Count -ne 1 -or $reserved[0].GptType -ne $script:Msr) {
            throw 'Unexpected partition layout after initializing the installer disk.'
        }
        Remove-Partition -InputObject $reserved[0] -Confirm:$false
    }
    $install = New-Partition -InputObject $disk -Size $script:InstallSize -Offset 1MB -GptType $script:BasicData
    $seedPartition = New-Partition -InputObject $disk -Size $seedSize -GptType $script:BasicData
    Set-Partition -InputObject $seedPartition -NoDefaultDriveLetter $true -Confirm:$false
    Copy-TdsKioskUsbPartition $install TDSINSTALL $Installer
    Set-Partition -InputObject $install -GptType $script:Esp -Confirm:$false
    Copy-TdsKioskUsbPartition $seedPartition CIDATA $Seed
}

function Expand-TdsKioskUbuntuIso([string]$Iso, [string]$Directory) {
    $sevenZip = (Get-Command 7z.exe -CommandType Application | Select-Object -First 1).Source
    # 7-Zip extracts the ISO's regular files. Its synthetic [BOOT] is not
    # an ISO file. The Rock Ridge alias symlinks cannot be stored on FAT32.
    & $sevenZip x -tiso '-x![BOOT]' -y "-o$Directory" $Iso | Out-Null
    if ($LASTEXITCODE) { throw 'Could not extract the verified Ubuntu ISO.' }
    $config = Join-Path $Directory 'boot/grub/grub.cfg'
    foreach ($path in 'boot/grub/grub.cfg', 'EFI/boot/bootx64.efi', 'casper/hwe-vmlinuz', 'casper/hwe-initrd') {
        if (!(Test-Path -LiteralPath (Join-Path $Directory $path) -PathType Leaf)) {
            throw "The verified ISO did not extract the expected file $path."
        }
    }
    [IO.File]::WriteAllText($config, (Get-TdsKioskGrubConfiguration) + "`n")
}

Export-ModuleMember -Function Get-TdsKioskUsbAssetLock, Assert-TdsKioskUsbDisk, Get-TdsKioskUsbDisk,
    Assert-TdsKioskUsbSameDisk, Get-TdsKioskUsbSettingsPartition, Get-TdsKioskUsbAssetFile,
    Assert-TdsKioskUbuntuChecksum, Get-TdsKioskGrubConfiguration, New-TdsKioskUsbSeed, Get-TdsKioskUsbSeedSize,
    Write-TdsKioskUsbDisk, Expand-TdsKioskUbuntuIso
