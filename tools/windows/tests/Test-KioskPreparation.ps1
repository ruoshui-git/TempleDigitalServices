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

function Read-Policy([string]$UserData) {
    $config = ($UserData -split "`n", 2)[1] | ConvertFrom-Json
    $embedded = $config.write_files | Where-Object path -eq '/etc/tds-kiosk/chromium-policy.json'
    [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($embedded.content)) | ConvertFrom-Json
}

$inputs = @{
    HostAddress = '192.0.2.10'
    MaintenanceHash = '$6$fixture$' + ('a' * 86)
    CertificatePath = $caPath
    PublicKeyPath = $keyPath
}
$policy = Read-Policy (New-TdsKioskUserData @inputs)
Assert-Condition ($policy.URLAllowlist.Count -eq 2 -and $policy.URLBlocklist[0] -ceq '*' -and
    'https://.192.0.2.10:8111' -cin $policy.URLAllowlist -and 'https://.192.0.2.10:8112' -cin $policy.URLAllowlist -and
    $policy.DeveloperToolsAvailability -eq 2 -and $policy.DownloadRestrictions -eq 3 -and
    $policy.IncognitoModeAvailability -eq 2) 'Default policies allow only the two demo origins and force Incognito'
Assert-Condition ($policy.AllowFileSelectionDialogs -ceq $false -and
    $policy.TranslateEnabled -ceq $false) 'Kiosk policy denies file pickers and suppresses browser translation prompts'
Assert-Condition ($policy.NewTabPageLocation -ceq 'https://192.0.2.10:8111/kiosk' -and
    $policy.DefaultSearchProviderEnabled -ceq $false) 'Kiosk tabs open Service Desk with browser search disabled'
$memberUserData = New-TdsKioskUserData @inputs -ChMeetingsOrigin 'https://app.chmeetings.com' -PersistPairing
$policy = Read-Policy $memberUserData
Assert-Condition ($policy.URLAllowlist.Count -eq 3 -and 'https://.app.chmeetings.com:443' -cin $policy.URLAllowlist -and
    $policy.IncognitoModeAvailability -eq 1) 'Member origin is exact and persistent pairing is explicit'
$userData = New-TdsKioskUserData @inputs -ChMeetingsOrigin 'https://example-temple.chmeetings.com:443/' -PersistPairing
$policy = Read-Policy $userData
Assert-Condition ($policy.URLAllowlist.Count -eq 3 -and
    'https://.example-temple.chmeetings.com:443' -cin $policy.URLAllowlist -and
    $policy.URLBlocklist[0] -ceq '*') 'Public tenant origin is exact and the default deny remains active'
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
    $linuxPath = (& wsl.exe -d Ubuntu -- wslpath -a ($userDataPath.Replace('\', '/'))).Trim()
    & wsl.exe -d Ubuntu -- cloud-init schema -c $linuxPath
    Assert-Condition (!$LASTEXITCODE) 'Installed cloud-init schema accepts the rendered user-data'

    $config = ($userData -split "`n", 2)[1] | ConvertFrom-Json
    $embedded = $config.write_files | Where-Object path -eq '/usr/local/sbin/tds-kiosk-provision'
    $provisioner = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($embedded.content))
    $session = [regex]::Match($provisioner, "(?ms)^cat >/usr/local/libexec/tds-kiosk-session <<'EOF'\n(.*?)^EOF$").Groups[1].Value
    if (!$session) { throw 'Could not extract the kiosk session from the provisioner.' }
    $sessionPath = Join-Path $fixture 'kiosk-session.sh'
    [IO.File]::WriteAllText($sessionPath, $session)
    $linuxSession = (& wsl.exe -d Ubuntu -- wslpath -a ($sessionPath.Replace('\', '/'))).Trim()
    $linuxTest = (& wsl.exe -d Ubuntu -- wslpath -a ((Join-Path $PSScriptRoot 'check-kiosk-session.sh').Replace('\', '/'))).Trim()
    & wsl.exe -d Ubuntu -- bash $linuxTest $linuxSession
    if ($LASTEXITCODE) { throw 'Kiosk session startup regression check failed.' }
}
Write-Host "Fictional seed fixture: $fixture"
