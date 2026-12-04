#Requires -Version 7.4
[CmdletBinding()]
param([switch]$WithWslSchema)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot '../lib/TdsKiosk.psm1') -DisableNameChecking

function Assert-Condition([bool]$Condition, [string]$Description) {
    if (!$Condition) { throw "Failed: $Description" }
    Write-Host "Pass: $Description"
}

$cache = Join-Path $env:LOCALAPPDATA 'TempleDigitalServices/vm-cache'
$fixture = Join-Path $cache "seed-test-$([guid]::NewGuid())"
$seed = Join-Path $fixture 'seed'
$null = New-Item -ItemType Directory -Path $seed
$caPath = Join-Path $fixture 'sample-root.crt'
$keyPath = Join-Path $fixture 'sample-public.pem'
$invalidKeyPath = Join-Path $fixture 'sample-private.key'
$ecc = [Security.Cryptography.ECDsa]::Create([Security.Cryptography.ECCurve+NamedCurves]::nistP256)
$rsa = [Security.Cryptography.RSA]::Create(2048)
try {
    $request = [Security.Cryptography.X509Certificates.CertificateRequest]::new(
        'CN=Caddy Local Authority - 2026 ECC Root', $ecc, [Security.Cryptography.HashAlgorithmName]::SHA256)
    $request.CertificateExtensions.Add(
        [Security.Cryptography.X509Certificates.X509BasicConstraintsExtension]::new($true, $false, 0, $true))
    $certificate = $request.CreateSelfSigned([DateTimeOffset]::UtcNow.AddDays(-1), [DateTimeOffset]::UtcNow.AddDays(1))
    try { [IO.File]::WriteAllText($caPath, $certificate.ExportCertificatePem()) }
    finally { $certificate.Dispose() }
    [IO.File]::WriteAllText($keyPath, $rsa.ExportRSAPublicKeyPem())
    [IO.File]::WriteAllText($invalidKeyPath, "-----BEGIN PRIVATE KEY-----`ninvalid`n-----END PRIVATE KEY-----")
} finally {
    $ecc.Dispose()
    $rsa.Dispose()
}

function Read-EmbeddedFile($Config, [string]$Path) {
    $embedded = $Config.write_files | Where-Object path -ceq $Path
    [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($embedded.content))
}

$inputs = @{
    HostAddress = '192.0.2.10'
    MaintenanceHash = '$6$fixture$' + ('a' * 86)
    CertificatePath = $caPath
    PublicKeyPath = $keyPath
}
$userData = New-TdsKioskUserData @inputs -ChMeetingsOrigin 'https://example-temple.chmeetings.com:443/' -PersistPairing
$config = ($userData -split "`n", 2)[1] | ConvertFrom-Json
$settings = Read-EmbeddedFile $config '/etc/tds-kiosk/kiosk.conf'
$expectedSettings = @'
TDS_PLATFORM=hyperv
TDS_HOST_LINK=switch
TDS_HOST_NAME=
TDS_HOST_ADDRESS=192.0.2.10
TDS_SD_PORT=8111
TDS_MOCK_PORT=8112
TDS_PERSIST_PAIRING=1
TDS_CHMEETINGS_ORIGIN=https://example-temple.chmeetings.com:443/
TDS_ALLOW_CONSOLE_SWITCH=0
TDS_KIOSK_HOSTNAME=tds-kiosk
'@
Assert-Condition ($settings -ceq (($expectedSettings -replace "`r`n", "`n") + "`n")) 'Hyper-V seed carries the exact switch settings with LF line endings'
$configFile = $config.write_files | Where-Object path -ceq '/etc/tds-kiosk/kiosk.conf'
Assert-Condition ($configFile.owner -ceq 'root:root' -and $configFile.permissions -ceq '0644') 'The guest settings are owned by root with mode 0644'
Assert-Condition (@($config.write_files.path | Where-Object { $_ -match '(browser\.env|chromium-policy\.json|host-ip)$' }).Count -eq 0) 'The seed leaves browser and host rendering to the guest'
$guestCli = $config.write_files | Where-Object path -ceq '/usr/local/sbin/tds-kiosk'
$renderer = $config.write_files | Where-Object path -ceq '/usr/local/libexec/tds_kiosk_config.py'
Assert-Condition ($guestCli.permissions -ceq '0755' -and $renderer.permissions -ceq '0644') 'The seed includes the executable guest command and its renderer module'
$conntrackModule = $config.write_files | Where-Object path -ceq '/etc/modules-load.d/90-tds-kiosk.conf'
$conntrackSysctl = $config.write_files | Where-Object path -ceq '/etc/sysctl.d/90-tds-kiosk.conf'
Assert-Condition ($conntrackModule.permissions -ceq '0644' -and $conntrackSysctl.permissions -ceq '0644' -and
    [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($conntrackModule.content)).Trim() -ceq 'nf_conntrack' -and
    [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($conntrackSysctl.content)).Trim() -ceq
        'net.netfilter.nf_conntrack_tcp_loose = 0') 'The Hyper-V seed loads nf_conntrack at boot and disables loose TCP pickup'
$online = Read-EmbeddedFile $config '/etc/systemd/system/tds-kiosk-provision.service.d/10-hyperv-network.conf'
Assert-Condition ($online -cmatch '(?m)^Wants=network-online\.target$' -and
    $online -cmatch '(?m)^After=network-online\.target$') 'The Hyper-V seed waits for networking before provisioning'
Assert-Condition ($config.users[0].name -ceq 'kiosk' -and $config.users[0].lock_passwd -and
    !$config.users[0].PSObject.Properties['groups'] -and $config.users[1].name -ceq 'tds-maint' -and
    $config.users[1].hashed_passwd -ceq $inputs.MaintenanceHash -and !$config.ssh_pwauth) 'The seed locks the unprivileged kiosk and keeps the hashed maintenance login'
$lanSettings = New-TdsKioskSettings -Platform hardware -HostLink lan -HostName 'example-host' -AllowConsoleSwitch
Assert-Condition ($lanSettings -cmatch '(?m)^TDS_HOST_NAME=example-host$' -and
    $lanSettings -cmatch '(?m)^TDS_HOST_ADDRESS=$' -and
    $lanSettings -cmatch '(?m)^TDS_ALLOW_CONSOLE_SWITCH=1$') 'LAN starts with a hostname and no learned IPv4 and permits an explicit console opt-in'
$cableSettings = New-TdsKioskSettings -Platform hardware -HostLink cable -HostName 'example-host'
Assert-Condition ($cableSettings -cmatch '(?m)^TDS_HOST_LINK=cable$' -and
    $cableSettings -cmatch '(?m)^TDS_HOST_ADDRESS=192\.168\.137\.1$') 'Cable settings supply the fixed Windows host address'
foreach ($invalidSettings in @(
    @{ Platform = 'Hardware'; HostLink = 'lan'; HostName = 'example-host' },
    @{ Platform = 'hardware'; HostLink = 'LAN'; HostName = 'example-host' },
    @{ Platform = 'hardware'; HostLink = 'lan' },
    @{ Platform = 'hardware'; HostLink = 'lan'; HostName = 'example-host.local' },
    @{ Platform = 'hardware'; HostLink = 'lan'; HostName = 'example-host'; HostAddress = '192.000.2.10' },
    @{ Platform = 'hardware'; HostLink = 'lan'; HostName = 'example-host'; KioskHostname = "kiosk`nTDS_HOST_LINK=cable" },
    @{ Platform = 'hardware'; HostLink = 'cable'; HostAddress = '192.0.2.10' },
    @{ Platform = 'hyperv'; HostLink = 'lan'; HostName = 'example-host' },
    @{ Platform = 'hardware'; HostLink = 'switch'; HostAddress = '192.0.2.10' },
    @{ Platform = 'hyperv'; HostLink = 'switch' }
)) {
    $rejected = $false
    try { $null = New-TdsKioskSettings @invalidSettings } catch { $rejected = $true }
    Assert-Condition $rejected ('Reject invalid settings for ' + (($invalidSettings.Keys | Sort-Object) -join ', '))
}
foreach ($case in @(
    @{ Key = 'HostAddress'; Value = '127.0.0.1'; Message = '*IPv4 unicast address*' },
    @{ Key = 'MaintenanceHash'; Value = 'sample-plaintext'; Message = '*SHA-512 crypt hash*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'https://app.chmeetings.com/example-form'; Message = '*HTTPS origin*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'https://chmeetings.com.example.test'; Message = '*HTTPS origin*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'http://example-temple.chmeetings.com'; Message = '*HTTPS origin*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'https://user@example-temple.chmeetings.com'; Message = '*HTTPS origin*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'https://a.b.chmeetings.com'; Message = '*HTTPS origin*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'https://www.chmeetings.com'; Message = '*HTTPS origin*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'https://chmeetings.com'; Message = '*HTTPS origin*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'https://Example-temple.chmeetings.com'; Message = '*HTTPS origin*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'https://-temple.chmeetings.com'; Message = '*HTTPS origin*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'https://example-temple.chmeetings.com?test=1'; Message = '*HTTPS origin*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'https://example-temple.chmeetings.com#test'; Message = '*HTTPS origin*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'https://example-temple.chmeetings.com/forms/fixture'; Message = '*HTTPS origin*' },
    @{ Key = 'ChMeetingsOrigin'; Value = 'https://app.chmeetings.com:8443'; Message = '*HTTPS origin*' },
    @{ Key = 'PublicKeyPath'; Value = $invalidKeyPath; Message = '*public PEM key*' },
    @{ Key = 'CertificatePath'; Value = $keyPath; Message = '*' }
)) {
    $invalidInputs = $inputs.Clone()
    $invalidInputs[$case.Key] = $case.Value
    $rejected = $false
    try { $null = New-TdsKioskUserData @invalidInputs }
    catch {
        if ($_.Exception.Message -notlike $case.Message) { throw }
        $rejected = $true
    }
    Assert-Condition $rejected "Reject invalid $($case.Key)"
}

$userDataPath = Join-Path $seed 'user-data'
[IO.File]::WriteAllText($userDataPath, $userData)
[IO.File]::WriteAllText((Join-Path $seed 'meta-data'), "instance-id: fixture`n")
Copy-Item -LiteralPath (Get-TdsKioskAsset veyonGuest) -Destination (Join-Path $seed 'veyon.deb')
$iso = Join-Path $fixture 'cidata.iso'
New-TdsKioskSeedIso $seed $iso
$entries = @(& tar.exe -tf $iso)
$listed = !$LASTEXITCODE -and @('user-data', 'meta-data', 'veyon.deb' | Where-Object { $_ -cnotin $entries }).Count -eq 0
Assert-Condition $listed 'CIDATA ISO contains all three files with the expected names'
# Read the ISO9660 primary volume descriptor without mounting it.
$stream = [IO.File]::OpenRead($iso)
try {
    $stream.Position = 16 * 2048 + 40
    $identifier = [byte[]]::new(32)
    $stream.ReadExactly($identifier)
    Assert-Condition ([Text.Encoding]::ASCII.GetString($identifier).Trim() -ceq 'CIDATA') 'ISO volume label is CIDATA'
} finally { $stream.Dispose() }

if ($WithWslSchema) {
    $linuxRunner = Join-Path $fixture 'linux-check.sh'
    [IO.File]::WriteAllText($linuxRunner, (@'
set -eu
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
case "$1" in
    schema) cloud-init schema -c "$(wslpath -a "$2")" ;;
    session) bash "$(wslpath -a "$2")" "$(wslpath -a "$3")" ;;
    guest) python3 -B -m unittest discover -s "$(wslpath -a "$2")" ;;
esac
'@ -replace "\r\n", "`n"))
    $runner = (& wsl.exe -d Ubuntu -- wslpath -a ($linuxRunner.Replace('\', '/'))).Trim()
    & wsl.exe -d Ubuntu -- /bin/bash $runner schema $userDataPath.Replace('\', '/')
    Assert-Condition (!$LASTEXITCODE) 'Installed cloud-init schema accepts the rendered user-data'

    $sessionFile = '/usr/local/libexec/tds-kiosk-session'
    $session = if ($sessionFile -cin $config.write_files.path) {
        Read-EmbeddedFile $config $sessionFile
    } else {
        $provisioner = Read-EmbeddedFile $config '/usr/local/sbin/tds-kiosk-provision'
        [regex]::Match($provisioner, "(?ms)^cat >/usr/local/libexec/tds-kiosk-session <<'EOF'\n(.*?)^EOF$").Groups[1].Value
    }
    if (!$session) { throw 'Could not extract the kiosk session from the provisioner.' }
    $sessionPath = Join-Path $fixture 'kiosk-session.sh'
    [IO.File]::WriteAllText($sessionPath, $session)
    $sessionTest = Join-Path $PSScriptRoot 'check-kiosk-session.sh'
    & wsl.exe -d Ubuntu -- /bin/bash $runner session $sessionTest.Replace('\', '/') $sessionPath.Replace('\', '/')
    if ($LASTEXITCODE) { throw 'Kiosk session startup regression check failed.' }

    $guestTests = Join-Path $PSScriptRoot '../../../infra/kiosk/tests'
    & wsl.exe -d Ubuntu -- /bin/bash $runner guest ([IO.Path]::GetFullPath($guestTests).Replace('\', '/'))
    if ($LASTEXITCODE) { throw 'Kiosk guest unit tests failed.' }
}
& (Join-Path $PSScriptRoot 'Test-KioskUsb.ps1') -WithWslSchema:$WithWslSchema
Write-Host "Fictional seed fixture: $fixture"
