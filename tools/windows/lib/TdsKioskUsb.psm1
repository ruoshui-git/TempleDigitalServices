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
        (!$parts[1].NoDefaultDriveLetter -and $Target.Disk.BusType -ne 'USB') -or $parts[1].Size -lt $MinimumSize) {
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
menuentry "Install TDS kiosk - ERASES this computer's disk" {
    search --no-floppy --label --set=root TDSINSTALL
    linux /casper/hwe-vmlinuz live-media=/dev/disk/by-label/TDSINSTALL ds=nocloud autoinstall tds-kiosk-install noprompt fsck.mode=skip ---
    initrd /casper/hwe-initrd
}
"@ -replace "\r\n", "`n"
}

function Assert-TdsKioskGrubHash([string]$Hash) {
    if ($Hash -cnotmatch '\Agrub\.pbkdf2\.sha512\.([1-9][0-9]{0,8})\.[0-9A-Fa-f]{128}\.[0-9A-Fa-f]{128}\z' -or
        [int]$Matches[1] -lt 10000) {
        throw 'Supply a GRUB PBKDF2-SHA512 hash with at least 10,000 iterations and a 64-byte salt.'
    }
}

function ConvertFrom-TdsSecurePassword([Security.SecureString]$Password) {
    $message = 'Use 8 to 64 printable ASCII characters for the GRUB password (space through ~).'
    if ($Password.Length -lt 8 -or $Password.Length -gt 64) { throw $message }
    $pointer = [Runtime.InteropServices.Marshal]::SecureStringToGlobalAllocUnicode($Password)
    $characters = [char[]]::new($Password.Length)
    try {
        [Runtime.InteropServices.Marshal]::Copy($pointer, $characters, 0, $characters.Length)
        foreach ($character in $characters) {
            if ([int]$character -lt 0x20 -or [int]$character -gt 0x7e) { throw $message }
        }
        ,([Text.Encoding]::ASCII.GetBytes($characters))
    } finally {
        [Array]::Clear($characters)
        [Runtime.InteropServices.Marshal]::ZeroFreeGlobalAllocUnicode($pointer)
    }
}

function New-TdsKioskGrubHash([Security.SecureString]$Password, [Security.SecureString]$Confirmation) {
    $first = ConvertFrom-TdsSecurePassword $Password
    $second = $null
    try {
        $second = ConvertFrom-TdsSecurePassword $Confirmation
        $difference = $first.Length -bxor $second.Length
        for ($i = 0; $i -lt [Math]::Min($first.Length, $second.Length); $i++) {
            $difference = $difference -bor ($first[$i] -bxor $second[$i])
        }
        if ($difference) { throw 'Enter the same GRUB password twice.' }
        $salt = [Security.Cryptography.RandomNumberGenerator]::GetBytes(64)
        $iterations = 100000
        $derived = [Security.Cryptography.Rfc2898DeriveBytes]::Pbkdf2(
            $first, $salt, $iterations, [Security.Cryptography.HashAlgorithmName]::SHA512, 64)
        "grub.pbkdf2.sha512.$iterations.$([Convert]::ToHexString($salt)).$([Convert]::ToHexString($derived))"
    } finally {
        [Array]::Clear($first)
        if ($null -ne $second) { [Array]::Clear($second) }
    }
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
        [string[]]$Debs = @(),
        [string]$MediaManifestSha256,
        [string]$GrubHash,
        [string]$SnapBundle
    )
    if (!$PSCmdlet.ShouldProcess($Directory, 'Stage the private CIDATA files')) { return }
    Assert-TdsKioskGrubHash $GrubHash
    $payload = Join-Path $Directory 'tds'
    $null = New-Item -ItemType Directory -Path $payload
    [IO.File]::WriteAllText((Join-Path $payload 'kiosk.conf'), $Settings)
    [IO.File]::WriteAllText((Join-Path $payload 'demo-root.crt'), ($Material.Certificate.TrimEnd() + "`n"))
    [IO.File]::WriteAllText((Join-Path $payload 'grub.key'), ($GrubHash + "`n"))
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

function Open-TdsKioskVolumeLock([string]$VolumePath) {
    if ($null -eq ('TdsKioskVolume' -as [type])) {
        Add-Type -TypeDefinition @'
using System;
using System.ComponentModel;
using System.Runtime.InteropServices;
using Microsoft.Win32.SafeHandles;

public static class TdsKioskVolume {
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern SafeFileHandle CreateFile(
        string path, uint access, uint share, IntPtr security,
        uint disposition, uint flags, IntPtr template);

    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool DeviceIoControl(
        SafeFileHandle handle, uint code, IntPtr input, uint inputSize,
        IntPtr output, uint outputSize, out uint returned, IntPtr overlapped);

    public static SafeFileHandle Lock(string path) {
        const uint ReadWrite = 0xC0000000;
        const uint ShareReadWrite = 3;
        const uint OpenExisting = 3;
        const uint LockVolume = 0x00090018;
        const uint DismountVolume = 0x00090020;
        SafeFileHandle handle = CreateFile(path, ReadWrite, ShareReadWrite, IntPtr.Zero,
                                           OpenExisting, 0, IntPtr.Zero);
        try {
            if (handle.IsInvalid) {
                throw new Win32Exception(Marshal.GetLastWin32Error());
            }
            foreach (uint code in new[] { LockVolume, DismountVolume }) {
                if (!DeviceIoControl(handle, code, IntPtr.Zero, 0,
                                     IntPtr.Zero, 0, out _, IntPtr.Zero)) {
                    throw new Win32Exception(Marshal.GetLastWin32Error());
                }
            }
            return handle;
        } catch {
            handle.Dispose();
            throw;
        }
    }
}
'@
    }
    [TdsKioskVolume]::Lock($VolumePath.TrimEnd('\'))
}

function Lock-TdsKioskUsbVolume([string]$VolumePath) {
    # Explorer, Defender, the search indexer or Disk Management can hold a
    # volume briefly, for example right after drive letters change. Retry
    # those sharing errors for about ten seconds before giving up.
    for ($attempt = 1; ; $attempt++) {
        try { return Open-TdsKioskVolumeLock $VolumePath }
        catch {
            $win32 = $_.Exception
            while ($win32 -and $win32 -isnot [ComponentModel.Win32Exception]) { $win32 = $win32.InnerException }
            # 5 access denied, 32 sharing violation, 33 lock violation.
            if (!$win32 -or $win32.NativeErrorCode -notin 5, 32, 33 -or $attempt -ge 20) {
                $reason = if ($win32) { $win32.Message } else { $_.Exception.Message }
                throw ("Cannot lock and dismount every volume on the selected disk ($VolumePath): $reason " +
                    'Close File Explorer windows, Disk Management and other programs using the USB disk, then retry.')
            }
            Start-Sleep -Milliseconds 500
        }
    }
}

function Invoke-TdsKioskUsbWithVolumeLocks($Disk, [scriptblock]$Action) {
    $current = Get-Disk -Number $Disk.Number
    foreach ($field in 'UniqueId', 'Path', 'SerialNumber', 'Size') {
        if ($current.$field -cne $Disk.$field) { throw 'The selected disk changed before writing.' }
    }
    Assert-TdsKioskUsbDisk $current -FileBacked:($Disk.BusType -eq 'File Backed Virtual')
    $partitions = if ($current.NumberOfPartitions) { @(Get-Partition -Disk $current) }
    if (@($partitions | Where-Object { $null -ne $_ }).Count -ne $current.NumberOfPartitions) {
        throw 'The disk partition inventory changed before writing.'
    }
    $handles = @{}
    try {
        foreach ($partition in $partitions) {
            $volumePaths = @($partition.AccessPaths | Where-Object { $_ -match '^\\\\\?\\Volume\{[0-9a-f-]+\}\\$' })
            if (!$volumePaths.Count) {
                try {
                    $volumePaths = @(Get-Volume -Partition $partition -ErrorAction Stop |
                        Select-Object -ExpandProperty Path)
                } catch [Microsoft.PowerShell.Cmdletization.Cim.CimJobException] {
                    if ($_.CategoryInfo.Category -ne 'ObjectNotFound') { throw }
                }
            }
            foreach ($path in ($volumePaths | Sort-Object -Unique)) {
                if ($path -notmatch '^\\\\\?\\Volume\{[0-9a-f-]+\}\\$') {
                    throw 'Cannot identify a volume on the selected disk by its volume GUID.'
                }
                if ($handles.ContainsKey($path)) { continue }
                $handles.Add($path, (Lock-TdsKioskUsbVolume $path))
            }
        }
        & $Action $handles
    } finally {
        foreach ($handle in $handles.Values) { $handle.Dispose() }
    }
}

function Copy-TdsKioskUsbPartition($Disk, $Partition, [string]$Label, [string]$Source, [switch]$SettingsOnly) {
    $volumePath = (Get-Volume -Partition $Partition).Path
    if ($volumePath -notmatch '^\\\\\?\\Volume\{[0-9a-f-]+\}\\$') {
        throw 'Cannot format the selected partition without its volume GUID.'
    }
    if ($SettingsOnly) {
        $metadata = [IO.FileInfo]::new($volumePath + 'meta-data')
        if (!$metadata.Exists -or $metadata.Length -gt 128 -or
            [IO.File]::ReadAllText($metadata.FullName) -cnotmatch '\Ainstance-id: tds-kiosk-[0-9a-f-]{36}\r?\n\z') {
            throw 'CIDATA does not contain a TDS installer instance ID.'
        }
    }
    Invoke-TdsKioskUsbWithVolumeLocks $Disk {
        param($locks)
        if (!$locks.ContainsKey($volumePath)) { throw 'The format target was not locked.' }
        # D-025 permits this handoff. Storage needs exclusive access. Hand off
        # only the dismounted target, by GUID, without forcing the format.
        # Keep every other volume locked until the formatter returns.
        $locks[$volumePath].Dispose()
        $result = Format-Volume -Path $volumePath -FileSystem FAT32 -NewFileSystemLabel $Label -Confirm:$false
        if (!$result) { throw 'Windows did not format the locked installer partition.' }
    }
    $formatted = Get-Partition -UniqueId $Partition.UniqueId
    $volume = Get-Volume -Partition $formatted
    if ($volume.Path -cne $volumePath -or $volume.FileSystemLabel -cne $Label) {
        throw 'The formatted installer volume could not be re-identified.'
    }
    foreach ($item in (Get-ChildItem -LiteralPath $Source -Force -Recurse)) {
        $relative = [IO.Path]::GetRelativePath($Source, $item.FullName)
        if ($Label -ceq 'CIDATA' -and $relative -ceq 'user-data') { continue }
        $destination = $volumePath + $relative
        if ($item.PSIsContainer) {
            $null = [IO.Directory]::CreateDirectory($destination)
        } else {
            $null = [IO.Directory]::CreateDirectory([IO.Path]::GetDirectoryName($destination))
            [IO.File]::Copy($item.FullName, $destination, $true)
        }
    }
    # Publish user-data last: incomplete media must never offer an autoinstall.
    if ($Label -ceq 'CIDATA') {
        [IO.File]::Copy((Join-Path $Source 'user-data'), ($volumePath + 'user-data'))
    }
}

function Initialize-TdsKioskUsbGpt($Expected) {
    # A cleared VHDX is RAW. Removable USB media stay initialized as MBR (or GPT) after Clear-Disk,
    # so Initialize-Disk refuses them; convert the empty disk instead.
    $disk = Get-Disk -UniqueId $Expected.UniqueId
    if ($disk.PartitionStyle -eq 'RAW') {
        $null = Initialize-Disk -InputObject $disk -PartitionStyle GPT -PassThru
    } elseif ($disk.PartitionStyle -ne 'GPT') {
        if ($disk.NumberOfPartitions) { throw 'Unexpected partitions remain after clearing the installer disk.' }
        Set-Disk -InputObject $disk -PartitionStyle GPT
    }
    # Windows can create an MSR on GPT initialization for fixed-type media.
    # The installer has exactly two partitions, including on the VHDX path.
    $disk = Get-Disk -UniqueId $Expected.UniqueId
    if ($disk.Number -ne $Expected.Number -or $disk.Path -cne $Expected.Path -or
        $disk.Size -ne $Expected.Size -or $disk.PartitionStyle -ne 'GPT') {
        throw 'The selected disk changed during initialization.'
    }
    $disk
}

function Write-TdsKioskUsbDisk($Target, [string]$Seed, [string]$Installer, [switch]$SettingsOnly) {
    $seedSize = Get-TdsKioskUsbSeedSize $Seed
    if ($SettingsOnly) {
        $seedPartition = Get-TdsKioskUsbSettingsPartition $Target $seedSize
        Copy-TdsKioskUsbPartition $Target.Disk $seedPartition CIDATA $Seed -SettingsOnly
        return
    }
    if ($Target.Disk.Size -lt ($script:InstallSize + $seedSize + 4MB)) {
        throw 'The target is too small for both installer partitions.'
    }
    if ($Target.Disk.PartitionStyle -ne 'RAW') {
        $disk = Invoke-TdsKioskUsbWithVolumeLocks $Target.Disk {
            Clear-Disk -InputObject $Target.Disk -RemoveData -RemoveOEM -PassThru -Confirm:$false
        }
    } else { $disk = $Target.Disk }
    $disk = Initialize-TdsKioskUsbGpt $Target.Disk
    if ($disk.NumberOfPartitions) {
        $reserved = @(Get-Partition -Disk $disk)
        if ($reserved.Count -ne 1 -or $reserved[0].GptType -ne $script:Msr) {
            throw 'Unexpected partition layout after initializing the installer disk.'
        }
        Remove-Partition -InputObject $reserved[0] -Confirm:$false
    }
    $install = New-Partition -InputObject $disk -Size $script:InstallSize -Offset 1MB -GptType $script:BasicData
    $seedPartition = New-Partition -InputObject $disk -Size $seedSize -GptType $script:BasicData
    # Removable USB media do not support NoDefaultDriveLetter; the installer verifies CIDATA by manifest.
    if ($disk.BusType -ne 'USB') {
        Set-Partition -InputObject $seedPartition -NoDefaultDriveLetter $true -Confirm:$false
    }
    Copy-TdsKioskUsbPartition $disk $install TDSINSTALL $Installer
    Set-Partition -InputObject $install -GptType $script:Esp -Confirm:$false
    Copy-TdsKioskUsbPartition $disk $seedPartition CIDATA $Seed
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
    Write-TdsKioskUsbDisk, Expand-TdsKioskUbuntuIso, Assert-TdsKioskGrubHash, New-TdsKioskGrubHash
