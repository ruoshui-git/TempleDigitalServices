Set-StrictMode -Version Latest
Import-Module (Join-Path $PSScriptRoot 'TdsDemo.psm1') -DisableNameChecking

$script:Infra = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../../../infra/kiosk'))

function Get-TdsKioskAsset([string]$Name) {
    $lock = Get-Content -LiteralPath (Join-Path $script:Infra 'assets.lock.json') -Raw | ConvertFrom-Json -AsHashtable
    $asset = $lock[$Name]
    $cache = Join-Path $env:LOCALAPPDATA 'TempleDigitalServices/vm-cache'
    $file = Join-Path $cache (Split-Path -Leaf $asset.url)
    Assert-TdsNoReparsePoints $file
    function Test-PinnedAsset([string]$Path) {
        (Test-Path -LiteralPath $Path -PathType Leaf) -and
            (Get-FileHash -LiteralPath $Path).Hash -eq $asset.sha256 -and
            (!$asset.Contains('sha512') -or (Get-FileHash -LiteralPath $Path -Algorithm SHA512).Hash -eq $asset.sha512)
    }
    if (!(Test-PinnedAsset $file)) {
        $null = New-Item -ItemType Directory -Path $cache -Force
        $partial = "$file.$([guid]::NewGuid()).part"
        try {
            & curl.exe -fsSL --retry 2 -o $partial $asset.url
            if ($LASTEXITCODE -or !(Test-PinnedAsset $partial)) {
                throw "Download or checksum verification failed for $Name."
            }
            [IO.File]::Move($partial, $file, $true)
        } finally { [IO.File]::Delete($partial) }
    }
    $file
}

function Assert-TdsKioskMemory {
    $free = (Get-CimInstance -ClassName Win32_OperatingSystem).FreePhysicalMemory * 1KB
    if ($free -lt 5GB) {
        Write-Warning ('{0:N1} GiB RAM free. Allow 5 GiB free before running the kiosk and demo together. Use the 7 GiB WSL integration profile.' -f ($free / 1GB))
    }
}

function Get-TdsManagedKioskVM([string]$Name = 'TDS-Kiosk') {
    if ($Name -cne 'TDS-Kiosk' -and $Name -cnotmatch '\ATDS-M10-[A-Za-z0-9][A-Za-z0-9-]{0,39}\z') {
        throw 'Use TDS-Kiosk or a TDS-M10- test VM name.'
    }
    $vm = Get-VM -Name $Name -ErrorAction SilentlyContinue
    if ($vm -and ($vm.Notes -cnotmatch '^Temple Digital Services kiosk build [0-9a-f-]{36}$' -or $vm.Generation -ne 2)) {
        throw 'The existing VM is outside the scope of these scripts.'
    }
    $vm
}

function ConvertTo-TdsKioskIPv4([string]$Address) {
    $ip = $null
    if (![Net.IPAddress]::TryParse($Address, [ref]$ip) -or $ip.AddressFamily -ne 'InterNetwork' -or
        $ip.ToString() -cne $Address -or [Net.IPAddress]::IsLoopback($ip) -or
        $Address -match '^(0\.|169\.254\.|22[4-9]\.|23\d\.|24\d\.|25\d\.)') {
        throw 'Enter a canonical non-loopback IPv4 unicast address.'
    }
    $Address
}

function Get-TdsKioskHostAddress {
    $addresses = @(Get-TdsNetwork | Where-Object Kind -eq 'DefaultSwitch' | Select-Object -ExpandProperty Address -Unique)
    if ($addresses.Count -ne 1) { throw 'Expected one preferred IPv4 address on vEthernet (Default Switch).' }
    ConvertTo-TdsKioskIPv4 $addresses[0]
}

function Get-TdsChMeetingsFilter([string]$Origin) {
    if (!$Origin) { return }
    # The seed takes an origin. Service Desk validates the corresponding form path.
    $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?'
    if ($Origin -cnotmatch "\Ahttps://(?<hostname>(?!www\.)$label\.chmeetings\.com)(?::443)?/?\z") {
        throw 'Supply the exact ChMeetings HTTPS origin with the default port and no form path.'
    }
    "https://.$($Matches.hostname):443"
}

function New-TdsKioskSettings {
    param(
        [Parameter(Mandatory)][ValidateSet('hyperv', 'hardware', IgnoreCase = $false)][string]$Platform,
        [Parameter(Mandatory)][ValidateSet('switch', 'lan', 'cable', IgnoreCase = $false)][string]$HostLink,
        [string]$HostName,
        [string]$HostAddress,
        [string]$KioskHostname = 'tds-kiosk',
        [string]$ChMeetingsOrigin,
        [switch]$PersistPairing,
        [switch]$AllowConsoleSwitch
    )

    if (($Platform -ceq 'hyperv') -ne ($HostLink -ceq 'switch')) {
        throw 'Hyper-V uses the switch host link. Hardware uses lan or cable.'
    }
    $label = '\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z'
    if (($HostName -or $HostLink -ceq 'lan') -and $HostName -cnotmatch $label) {
        throw 'Supply a lowercase Windows host DNS label without the .local suffix.'
    }
    if ($KioskHostname -cnotmatch $label) { throw 'Supply a lowercase kiosk DNS label.' }
    if ($HostLink -ceq 'cable') {
        if ($HostAddress -and $HostAddress -cne '192.168.137.1') {
            throw 'The cable host address is fixed at 192.168.137.1.'
        }
        $HostAddress = '192.168.137.1'
    }
    if ($HostAddress -or $HostLink -ceq 'switch') {
        $HostAddress = ConvertTo-TdsKioskIPv4 $HostAddress
    }
    $null = Get-TdsChMeetingsFilter $ChMeetingsOrigin
    $values = [ordered]@{
        TDS_PLATFORM = $Platform
        TDS_HOST_LINK = $HostLink
        TDS_HOST_NAME = $HostName
        TDS_HOST_ADDRESS = $HostAddress
        TDS_SD_PORT = 8111
        TDS_MOCK_PORT = 8112
        TDS_PERSIST_PAIRING = [int][bool]$PersistPairing
        TDS_CHMEETINGS_ORIGIN = $ChMeetingsOrigin
        TDS_ALLOW_CONSOLE_SWITCH = [int][bool]$AllowConsoleSwitch
        TDS_KIOSK_HOSTNAME = $KioskHostname
    }
    ($values.GetEnumerator() | ForEach-Object { "$($_.Key)=$($_.Value)`n" }) -join ''
}

function Get-TdsKioskPublicMaterial {
    param(
        [Parameter(Mandatory)][string]$MaintenanceHash,
        [Parameter(Mandatory)][string]$CertificatePath,
        [Parameter(Mandatory)][string]$PublicKeyPath
    )

    if ($MaintenanceHash -cnotmatch '^\$6\$(rounds=[0-9]+\$)?[a-zA-Z0-9./]{1,16}\$[a-zA-Z0-9./]{86}$') {
        throw 'The maintenance secret must be one SHA-512 crypt hash (openssl passwd -6).'
    }
    $validatedCA = Get-TdsLocalCA $CertificatePath
    try { $certificate = $validatedCA.ExportCertificatePem() } finally { $validatedCA.Dispose() }
    $publicKey = [IO.File]::ReadAllText($PublicKeyPath)
    if ($publicKey.Trim() -cnotmatch '(?s)\A-----BEGIN (RSA )?PUBLIC KEY-----\r?\n[A-Za-z0-9+/=\r\n]+-----END (RSA )?PUBLIC KEY-----\z') {
        throw 'Supply the exported Veyon public PEM key.'
    }
    $pem = [Security.Cryptography.RSA]::Create()
    try {
        $pem.ImportFromPem($publicKey)
        if ($pem.KeySize -lt 2048) { throw 'Expected a Veyon RSA public key of at least 2048 bits.' }
    } finally { $pem.Dispose() }
    [pscustomobject]@{ Certificate = $certificate; PublicKey = $publicKey; MaintenanceHash = $MaintenanceHash }
}

function Get-TdsKioskGuestFiles {
    $files = [ordered]@{
        '/usr/local/sbin/tds-kiosk-provision' = Get-Content -LiteralPath (Join-Path $script:Infra 'provision.sh') -Raw
        '/etc/systemd/system/tds-kiosk-provision.service' = Get-Content -LiteralPath (Join-Path $script:Infra 'tds-kiosk-provision.service') -Raw
    }
    $paths = @(
        '/etc/NetworkManager/dispatcher.d/90-tds-kiosk',
        '/etc/grub.d/41_tds_maintenance',
        '/etc/modules-load.d/90-tds-kiosk.conf',
        '/etc/sysctl.d/90-tds-kiosk.conf',
        '/etc/systemd/logind.conf.d/90-tds-kiosk.conf',
        '/etc/systemd/system/tds-kiosk-hostwatch.service',
        '/etc/systemd/system/tds-kiosk-hostwatch.timer',
        '/etc/systemd/system/tds-kiosk-watchdog.service',
        '/etc/systemd/system/tds-kiosk-watchdog.timer',
        '/usr/local/libexec/tds_kiosk_config.py',
        '/usr/local/libexec/tds_kiosk_main.py',
        '/usr/local/libexec/tds_kiosk_network.py',
        '/usr/local/libexec/tds_kiosk_veyon.py',
        '/usr/local/libexec/tds_kiosk_wifi.py',
        '/usr/local/sbin/tds-kiosk'
    )
    foreach ($path in $paths) {
        $source = Join-Path $script:Infra ('guest' + $path)
        $files.Add($path, (Get-Content -LiteralPath $source -Raw -ErrorAction Stop))
    }
    $files
}

function Get-TdsKioskGuestFileMode([string]$Path) {
    if ($Path -cnotlike '*.py' -and
        $Path -cmatch '\A(?:/usr/local/(?:bin|sbin|libexec)/|/etc/(?:NetworkManager/dispatcher\.d|grub\.d)/)') {
        '0755'
    } else {
        '0644'
    }
}

function New-TdsKioskUserData {
    param(
        [Parameter(Mandatory)][string]$HostAddress,
        [Parameter(Mandatory)][string]$MaintenanceHash,
        [Parameter(Mandatory)][string]$CertificatePath,
        [Parameter(Mandatory)][string]$PublicKeyPath,
        [string]$ChMeetingsOrigin,
        [switch]$PersistPairing,
        [switch]$AllowConsoleSwitch
    )

    $settings = New-TdsKioskSettings -Platform hyperv -HostLink switch -HostAddress $HostAddress `
        -ChMeetingsOrigin $ChMeetingsOrigin -PersistPairing:$PersistPairing -AllowConsoleSwitch:$AllowConsoleSwitch
    $material = Get-TdsKioskPublicMaterial -MaintenanceHash $MaintenanceHash -CertificatePath $CertificatePath `
        -PublicKeyPath $PublicKeyPath
    $assets = Get-Content -LiteralPath (Join-Path $script:Infra 'assets.lock.json') -Raw | ConvertFrom-Json
    $files = Get-TdsKioskGuestFiles
    $files['/etc/tds-kiosk/kiosk.conf'] = $settings
    $files['/etc/tds-kiosk/demo-root.crt'] = $material.Certificate
    $files['/etc/tds-kiosk/servicedesk-public.pem'] = $material.PublicKey
    $files['/etc/tds-kiosk/veyon.sha256'] = "$($assets.veyonGuest.sha256)  /var/lib/tds-kiosk/veyon.deb"
    $files['/etc/systemd/system/tds-kiosk-provision.service.d/10-hyperv-network.conf'] = @'
[Unit]
Wants=network-online.target
After=network-online.target
'@
    $writeFiles = foreach ($entry in $files.GetEnumerator()) {
        $normalized = $entry.Value.TrimEnd() -replace "`r`n", "`n"
        @{
            path = $entry.Key
            owner = 'root:root'
            permissions = Get-TdsKioskGuestFileMode $entry.Key
            encoding = 'b64'
            content = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes("$normalized`n"))
        }
    }
    # JSON is a YAML subset. Encode files explicitly to preserve their LF line endings.
    $config = [ordered]@{
        hostname = 'tds-kiosk'
        manage_etc_hosts = $true
        disable_root = $true
        ssh_pwauth = $false
        users = @(
            @{ name = 'kiosk'; shell = '/bin/bash'; lock_passwd = $true }
            @{
                name = 'tds-maint'; shell = '/bin/bash'; groups = @('sudo')
                hashed_passwd = $material.MaintenanceHash; lock_passwd = $false
            }
        )
        growpart = @{ mode = 'auto'; devices = @('/'); ignore_growroot_disabled = $false }
        resize_rootfs = $true
        write_files = @($writeFiles)
        runcmd = @(
            @('systemctl', 'daemon-reload'),
            @('systemctl', 'enable', 'tds-kiosk-provision.service'),
            @('systemctl', 'start', '--no-block', 'tds-kiosk-provision.service')
        )
    }
    "#cloud-config`n" + ($config | ConvertTo-Json -Depth 10) + "`n"
}

function New-TdsKioskSeedIso(
    [string]$Directory,
    [string]$OutputPath,
    [ValidateSet('CIDATA', 'TDS_SNAPS')][string]$VolumeName = 'CIDATA'
) {
    if (!('TdsKiosk.IsoWriter' -as [type])) {
        Add-Type -TypeDefinition @'
using System;
using System.IO;
using System.Runtime.InteropServices;
using System.Runtime.InteropServices.ComTypes;

namespace TdsKiosk {
    public static class IsoWriter {
        public static void Write(object source, string path, long remaining) {
            var stream = (IStream)source;
            var buffer = new byte[65536];
            IntPtr count = Marshal.AllocHGlobal(sizeof(int));
            try {
                using var file = new FileStream(path, FileMode.CreateNew, FileAccess.Write);
                while (remaining > 0) {
                    stream.Read(buffer, (int)Math.Min(remaining, buffer.Length), count);
                    int bytesRead = Marshal.ReadInt32(count);
                    if (bytesRead <= 0) throw new EndOfStreamException("IMAPI returned a truncated image.");
                    file.Write(buffer, 0, bytesRead);
                    remaining -= bytesRead;
                }
            } finally { Marshal.FreeHGlobal(count); }
        }
    }
}
'@
    }
    $iso = New-Object -ComObject IMAPI2FS.MsftFileSystemImage
    if ($VolumeName -eq 'TDS_SNAPS') {
        $iso.ChooseImageDefaultsForMediaType(6) # IMAPI_MEDIA_TYPE_DVDPLUSR
    }
    $iso.FileSystemsToCreate = 3 # ISO9660 + Joliet (preserves lowercase filenames)
    $iso.VolumeName = $VolumeName
    $iso.Root.AddTree($Directory, $false)
    $result = $iso.CreateResultImage()
    [TdsKiosk.IsoWriter]::Write($result.ImageStream, $OutputPath, ([long]$result.TotalBlocks * $result.BlockSize))
}
