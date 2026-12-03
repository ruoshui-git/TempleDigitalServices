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

function Get-TdsManagedKioskVM {
    $vm = Get-VM -Name 'TDS-Kiosk' -ErrorAction SilentlyContinue
    if ($vm -and ($vm.Notes -cnotmatch '^Temple Digital Services kiosk build [0-9a-f-]{36}$' -or $vm.Generation -ne 2)) {
        throw 'The existing TDS-Kiosk VM is outside the scope of these scripts.'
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

function New-TdsKioskUserData {
    param(
        [Parameter(Mandatory)][string]$HostAddress,
        [Parameter(Mandatory)][string]$MaintenanceHash,
        [Parameter(Mandatory)][string]$CertificatePath,
        [Parameter(Mandatory)][string]$PublicKeyPath,
        [string]$ChMeetingsOrigin,
        [switch]$PersistPairing
    )

    $address = ConvertTo-TdsKioskIPv4 $HostAddress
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

    $kioskUrl = "https://${address}:8111/kiosk"
    $allow = @("https://.${address}:8111", "https://.${address}:8112") + @(Get-TdsChMeetingsFilter $ChMeetingsOrigin)
    $policies = [ordered]@{
        URLBlocklist = @('*')
        URLAllowlist = $allow
        DeveloperToolsAvailability = 2
        DownloadRestrictions = 3
        AllowFileSelectionDialogs = $false
        TranslateEnabled = $false
        NewTabPageLocation = $kioskUrl
        DefaultSearchProviderEnabled = $false
        IncognitoModeAvailability = $(if ($PersistPairing) { 1 } else { 2 })
        BackgroundModeEnabled = $false
        BrowserSignin = 0
        PasswordManagerEnabled = $false
        PrintingEnabled = $false
        ExtensionInstallBlocklist = @('*')
    } | ConvertTo-Json -Depth 4
    $assets = Get-Content -LiteralPath (Join-Path $script:Infra 'assets.lock.json') -Raw | ConvertFrom-Json
    $files = [ordered]@{
        '/etc/tds-kiosk/host-ip' = $address
        '/etc/tds-kiosk/browser.env' = "KIOSK_URL=$kioskUrl"
        '/etc/tds-kiosk/chromium-policy.json' = $policies
        '/etc/tds-kiosk/demo-root.crt' = $certificate
        '/etc/tds-kiosk/servicedesk-public.pem' = $publicKey
        '/etc/tds-kiosk/veyon.sha256' = "$($assets.veyonGuest.sha256)  /var/lib/tds-kiosk/veyon.deb"
        '/usr/local/sbin/tds-kiosk-provision' = Get-Content -LiteralPath (Join-Path $script:Infra 'provision.sh') -Raw
        '/etc/systemd/system/tds-kiosk-provision.service' = Get-Content -LiteralPath (Join-Path $script:Infra 'tds-kiosk-provision.service') -Raw
    }
    $writeFiles = foreach ($entry in $files.GetEnumerator()) {
        $normalized = $entry.Value.TrimEnd() -replace "`r`n", "`n"
        @{
            path = $entry.Key
            permissions = $(if ($entry.Key -eq '/usr/local/sbin/tds-kiosk-provision') { '0755' } else { '0644' })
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
                hashed_passwd = $MaintenanceHash; lock_passwd = $false
            }
        )
        growpart = @{ mode = 'auto'; devices = @('/'); ignore_growroot_disabled = $false }
        resize_rootfs = $true
        write_files = @($writeFiles)
        runcmd = @(
            @('systemctl', 'daemon-reload'),
            @('systemctl', 'enable', 'tds-kiosk-provision.service'),
            @('systemctl', 'start', 'tds-kiosk-provision.service')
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
