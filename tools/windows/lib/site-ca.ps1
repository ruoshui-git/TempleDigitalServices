function Get-TdsSiteIPv4Ranges {
    '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8'
}

function Get-TdsSiteNameConstraints {
    # DER NameConstraints with permittedSubtrees [0]. Each GeneralSubtree
    # contains a dNSName [2] or an iPAddress [7] (four address and four mask bytes).
    $subtrees = [byte[]]@(
        foreach ($name in 'local', 'localhost') {
            0x30; ($name.Length + 2); 0x82; $name.Length
            [Text.Encoding]::ASCII.GetBytes($name)
        }
        foreach ($range in (Get-TdsSiteIPv4Ranges)) {
            $address, $prefix = $range.Split('/')
            0x30; 10; 0x87; 8
            [ipaddress]::Parse($address).GetAddressBytes()
            for ($index = 0; $index -lt 4; $index++) {
                $bits = [Math]::Clamp([int]$prefix - 8 * $index, 0, 8)
                (0xff -shl (8 - $bits)) -band 0xff
            }
        }
    )
    $encoded = [byte[]](@(0x30, ($subtrees.Length + 2), 0xa0, $subtrees.Length) + $subtrees)
    [Security.Cryptography.X509Certificates.X509Extension]::new('2.5.29.30', $encoded, $false)
}

function Get-TdsNameConstraintSubtrees([byte[]]$RawData) {
    $encoded = [System.Formats.Asn1.AsnReader]::new($RawData, 'DER')
    $sequence = $encoded.ReadSequence()
    $permitted = $sequence.ReadSequence([System.Formats.Asn1.Asn1Tag]::new('ContextSpecific', 0, $true))
    while ($permitted.HasData) { [Convert]::ToHexString($permitted.ReadEncodedValue().ToArray()) }
    $sequence.ThrowIfNotEmpty()
    $encoded.ThrowIfNotEmpty()
}

function Test-TdsSiteCA($Certificate) {
    $names = $Certificate.Extensions['2.5.29.30']
    if ($Certificate.Subject -cnotmatch '\ACN=TDS Site CA \d{4}-\d{2}-\d{2}, O=Temple Digital Services demo\z' -or
        !$names -or $names.Critical) { return $false }
    try {
        $actual = (Get-TdsNameConstraintSubtrees $names.RawData | Sort-Object) -join ','
        $expected = (Get-TdsNameConstraintSubtrees (Get-TdsSiteNameConstraints).RawData | Sort-Object) -join ','
        $actual -ceq $expected
    } catch [System.Formats.Asn1.AsnContentException] { $false }
}

function Assert-TdsSiteCA($Certificate, [switch]$RequireCurrent) {
    $basic = $Certificate.Extensions['2.5.29.19']
    $usage = $Certificate.Extensions['2.5.29.15']
    $key = [Security.Cryptography.X509Certificates.ECDsaCertificateExtensions]::GetECDsaPublicKey($Certificate)
    try {
        if (!(Test-TdsSiteCA $Certificate) -or !$basic -or !$basic.Critical -or !$basic.CertificateAuthority -or
            !$basic.HasPathLengthConstraint -or $basic.PathLengthConstraint -ne 1 -or !$usage -or !$usage.Critical -or
            $usage.KeyUsages -ne 'KeyCertSign, CrlSign' -or !$key -or
            $key.ExportParameters($false).Curve.Oid.Value -ne '1.2.840.10045.3.1.7') {
            throw 'Expected a constrained TDS Site CA with a P-256 certificate signing key.'
        }
        Assert-TdsSelfSignedCA $Certificate
        $now = [DateTime]::UtcNow
        if ($RequireCurrent -and ($Certificate.NotBefore.ToUniversalTime() -gt $now -or
            $Certificate.NotAfter.ToUniversalTime() -le $now)) {
            throw 'The TDS Site CA is not currently valid.'
        }
    } finally { if ($key) { $key.Dispose() } }
}

function New-TdsSiteCertificate {
    $key = [Security.Cryptography.ECDsa]::Create([Security.Cryptography.ECCurve+NamedCurves]::nistP256)
    try {
        $date = [DateTimeOffset]::UtcNow
        $subjectDate = $date.ToString('yyyy-MM-dd', [Globalization.CultureInfo]::InvariantCulture)
        $request = [Security.Cryptography.X509Certificates.CertificateRequest]::new(
            "CN=TDS Site CA $subjectDate, O=Temple Digital Services demo", $key, 'SHA256')
        $request.CertificateExtensions.Add([Security.Cryptography.X509Certificates.X509BasicConstraintsExtension]::new(
            $true, $true, 1, $true))
        $request.CertificateExtensions.Add([Security.Cryptography.X509Certificates.X509KeyUsageExtension]::new(
            'KeyCertSign, CrlSign', $true))
        $request.CertificateExtensions.Add((Get-TdsSiteNameConstraints))
        $start = $date.AddMinutes(-5)
        $request.CreateSelfSigned($start, $start.AddYears(10))
    } finally { $key.Dispose() }
}

function Export-TdsSiteBackup($Certificate, [string]$Path, [securestring]$Password, [securestring]$Confirmation) {
    if ($Password.Length -lt 12) { throw 'Use a backup password of at least 12 characters.' }
    Add-Type -AssemblyName System.Security.Cryptography.Pkcs
    $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($Password)
    try {
        $confirmPointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($Confirmation)
        try {
            $plain = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
            if ($plain -cne [Runtime.InteropServices.Marshal]::PtrToStringBSTR($confirmPointer)) {
                throw 'Backup passwords do not match.'
            }
            $key = [Security.Cryptography.X509Certificates.ECDsaCertificateExtensions]::GetECDsaPrivateKey($Certificate)
            try {
                $rounds = 200000
                $parameters = [Security.Cryptography.PbeParameters]::new('Aes256Cbc', 'SHA256', $rounds)
                $identifier = [Security.Cryptography.Pkcs.Pkcs9LocalKeyId]::new($Certificate.GetCertHash())
                $keyContents = [Security.Cryptography.Pkcs.Pkcs12SafeContents]::new()
                $null = $keyContents.AddShroudedKey($key, $plain, $parameters).Attributes.Add($identifier)
                $certificateContents = [Security.Cryptography.Pkcs.Pkcs12SafeContents]::new()
                $null = $certificateContents.AddCertificate($Certificate).Attributes.Add($identifier)
                $builder = [Security.Cryptography.Pkcs.Pkcs12Builder]::new()
                $builder.AddSafeContentsUnencrypted($keyContents)
                $builder.AddSafeContentsEncrypted($certificateContents, $plain, $parameters)
                $builder.SealWithMac($plain, 'SHA256', $rounds)
                $bytes = $builder.Encode()
            } finally { $key.Dispose() }
        } finally {
            $plain = $null
            [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($confirmPointer)
        }
    } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer) }
    $file = [IO.File]::Open($Path, 'CreateNew', 'Write', 'None')
    try {
        $file.Write($bytes, 0, $bytes.Length)
        $file.Flush($true)
    } catch {
        $file.Dispose()
        [IO.File]::Delete($Path)
        throw
    } finally { $file.Dispose() }
}

function Assert-TdsOutsideCheckout([string]$Path) {
    Assert-TdsNoReparsePoints $Path
    for ($directory = $Path; $directory; $directory = [IO.Path]::GetDirectoryName($directory)) {
        if ((Test-Path -LiteralPath $directory -PathType Container) -and (Get-TdsItem (Join-Path $directory '.git'))) {
            throw 'The site CA key and backup must be kept outside the repository.'
        }
    }
}

function Read-TdsSiteBackup([string]$Path, [securestring]$Password) {
    try {
        $certificate = [Security.Cryptography.X509Certificates.X509Certificate2]::new(
            $Path, $Password, 'EphemeralKeySet, Exportable')
    } catch [Security.Cryptography.CryptographicException] {
        throw 'Could not open the site CA backup. Check the password and PKCS#12 file.'
    }
    try {
        Assert-TdsSiteCA $certificate -RequireCurrent
        if (!$certificate.HasPrivateKey) { throw 'The site CA backup must contain its private key.' }
        $certificate
    } catch {
        $certificate.Dispose()
        throw
    }
}

function Assert-TdsSiteSANs([string[]]$Addresses, [string]$HostName) {
    if ($HostName -and !(Test-TdsSiteDnsName $HostName)) {
        throw "The TDS Site CA cannot issue a Service Desk certificate for DNS name '$HostName'. Use localhost or a .local name."
    }
    foreach ($address in $Addresses) {
        $ip = [ipaddress]::Parse($address)
        if ($ip.AddressFamily -ne 'InterNetwork' -or !(Get-TdsSiteIPv4Ranges | Where-Object {
            (Get-TdsSubnet $address ([int]($_.Split('/')[1]))) -eq $_
        })) {
            throw "The TDS Site CA cannot issue a Service Desk certificate for IP address '$address'. Use private or loopback IPv4."
        }
    }
}

function Set-TdsImportedSiteTrust($Paths, $Certificate, $Previous) {
    $state = Join-Path $Paths.Home 'trusted-ca.json'
    $thumbprints = @(Get-TdsRecordedCATrust $Paths)
    $store = Open-TdsCurrentUserRoot
    $added = $false
    $removed = $false
    try {
        $trustedThumbprints = @($store.Certificates | ForEach-Object {
            try { $_.Thumbprint } finally { $_.Dispose() }
        })
        if ($Certificate.Thumbprint -cnotin $trustedThumbprints) {
            $store.Add($Certificate)
            $added = $true
            $thumbprints += $Certificate.Thumbprint
        }
        if ($Previous -and !(Test-TdsSiteCA $Previous)) {
            if ($Previous.Thumbprint -cin $trustedThumbprints) {
                $store.Remove($Previous)
                $removed = $true
            }
            $thumbprints = @($thumbprints | Where-Object { $_ -cne $Previous.Thumbprint })
        }
        Write-TdsAtomicText $state (@{
            root_id = $Paths.RootId
            thumbprints = @($thumbprints | Sort-Object -Unique)
        } | ConvertTo-Json -Compress)
    } catch {
        if ($removed) { $store.Add($Previous) }
        if ($added) { $store.Remove($Certificate) }
        throw
    } finally { $store.Dispose() }
}

function Install-TdsSiteCA($Paths, $Certificate, [switch]$ReplaceSiteCA) {
    Assert-TdsOutsideCheckout $Paths.Caddy
    Assert-TdsPrivateTree $Paths.Caddy
    Assert-TdsSiteCA $Certificate -RequireCurrent
    $previous = if (Get-TdsItem $Paths.CA) { Get-TdsLocalCA $Paths.CA }
    try {
        if ($previous -and $previous.Thumbprint -ceq $Certificate.Thumbprint) {
            return
        }
        if ($previous -and (Test-TdsSiteCA $previous) -and !$ReplaceSiteCA) {
            throw 'This runtime already has a different site CA. Use -ReplaceSiteCA to replace it explicitly.'
        }
        $authority = Split-Path -Parent $Paths.CA
        $issued = Join-Path $Paths.Caddy 'certificates/local'
        $staging = Join-Path $Paths.Caddy "site-ca-$([guid]::NewGuid())"
        $newAuthority = Join-Path $staging 'new'
        $oldAuthority = Join-Path $staging 'old'
        $oldIssued = Join-Path $staging 'issued'
        $null = New-Item -ItemType Directory -Force -Path $newAuthority, (Split-Path -Parent $authority)
        $installed = $false
        $retainRecovery = $false
        try {
            $key = [Security.Cryptography.X509Certificates.ECDsaCertificateExtensions]::GetECDsaPrivateKey($Certificate)
            if (!$key) { throw 'The site CA backup must contain its private key.' }
            try {
                Write-TdsAtomicText (Join-Path $newAuthority 'root.crt') $Certificate.ExportCertificatePem()
                Write-TdsAtomicText (Join-Path $newAuthority 'root.key') $key.ExportPkcs8PrivateKeyPem()
                Assert-TdsPrivateTree $staging
            } finally { $key.Dispose() }
            if (Get-TdsItem $authority) { [IO.Directory]::Move($authority, $oldAuthority) }
            if (Get-TdsItem $issued) { [IO.Directory]::Move($issued, $oldIssued) }
            [IO.Directory]::Move($newAuthority, $authority)
            $installed = $true
            $publicCertificate = Get-TdsLocalCA $Paths.CA
            try { Set-TdsImportedSiteTrust $Paths $publicCertificate $previous }
            finally { $publicCertificate.Dispose() }
        } catch {
            $retainRecovery = $true
            if ($installed) { [IO.Directory]::Move($authority, $newAuthority) }
            if (Get-TdsItem $oldAuthority) { [IO.Directory]::Move($oldAuthority, $authority) }
            if (Get-TdsItem $oldIssued) { [IO.Directory]::Move($oldIssued, $issued) }
            $retainRecovery = $false
            throw
        } finally {
            if (!$retainRecovery) {
                Assert-TdsPrivateTree $staging
                if ((Get-TdsFinalPath $staging) -cne $staging) { throw 'Unexpected site CA staging path.' }
                Remove-Item -LiteralPath $staging -Recurse -Force
            }
        }
    } finally { if ($previous) { $previous.Dispose() } }
}

function Get-TdsDeviceSetupHost($Network, [string]$Link, [string]$HostName) {
    if ($Link -ne 'switch' -and $HostName -and ($Network | Where-Object Kind -eq 'WiFi')) { return $HostName }
    Get-TdsKioskAddress $Network '' '' $HostName
}

function Write-TdsDeviceSetup($Paths, $Certificate, [string]$KioskUrl) {
    Assert-TdsSiteCA $Certificate -RequireCurrent
    Assert-TdsPrivateAcl $Paths.Run
    $root = Join-Path $Paths.Run 'device-setup'
    Assert-TdsNoReparsePoints $root
    $null = New-Item -ItemType Directory -Force -Path $root
    Assert-TdsPrivateTree $root
    $fingerprint = $Certificate.GetCertHashString('SHA256')
    $displayFingerprint = [regex]::Replace($fingerprint, '(..)(?!$)', '$1 ')
    $url = [Net.WebUtility]::HtmlEncode($KioskUrl)
    Write-TdsAtomicText (Join-Path $root 'index.html') @"
<!doctype html>
<html lang="zh-CN">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>添加设备 · Add a device</title>
<main>
  <h1>添加设备 <span lang="en">· Add a device</span></h1>
  <p>安装证书前，请与工作人员核对 SHA-256 指纹。<br>
    <span lang="en">Confirm the SHA-256 fingerprint with staff before installing the certificate.</span></p>
  <p><code>$displayFingerprint</code></p>
  <ul>
    <li><a href="site-ca.mobileconfig">下载 iPhone 和 iPad 配置描述文件 <span lang="en">· Download iPhone and iPad profile</span></a></li>
    <li><a href="site-ca.crt">下载站点 CA 证书 <span lang="en">· Download site CA certificate</span></a></li>
  </ul>
  <p><a href="$url">打开服务台 <span lang="en">· Open Service Desk</span></a><br><code>$url</code></p>
</main>
</html>
"@
    # Format each half of the fingerprint as a UUID with version 8 and the RFC variant.
    $profileUuid, $payloadUuid = foreach ($offset in 0, 32) {
        $half = $fingerprint.Substring($offset, 32)
        $variant = ([Convert]::ToInt32($half.Substring(16, 1), 16) -band 3) -bor 8
        $uuid = $half.Substring(0, 12) + '8' + $half.Substring(13, 3) + $variant.ToString('X') + $half.Substring(17)
        [guid]::ParseExact($uuid, 'N').ToString().ToUpperInvariant()
    }
    $der = $Certificate.RawData
    $encoded = [Convert]::ToBase64String($der)
    $derPath = Join-Path $root 'site-ca.crt'
    $temporary = "$derPath.$([guid]::NewGuid()).tmp"
    try {
        [IO.File]::WriteAllBytes($temporary, $der)
        [IO.File]::Move($temporary, $derPath, $true)
    } finally { [IO.File]::Delete($temporary) }
    Write-TdsAtomicText (Join-Path $root 'site-ca.mobileconfig') @"
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>PayloadType</key><string>Configuration</string>
  <key>PayloadVersion</key><integer>1</integer>
  <key>PayloadIdentifier</key><string>org.tds.demo.site-ca.$profileUuid</string>
  <key>PayloadUUID</key><string>$profileUuid</string>
  <key>PayloadDisplayName</key><string>Temple Digital Services demo</string>
  <key>PayloadContent</key>
  <array><dict>
    <key>PayloadType</key><string>com.apple.security.root</string>
    <key>PayloadVersion</key><integer>1</integer>
    <key>PayloadIdentifier</key><string>org.tds.demo.site-ca.$payloadUuid</string>
    <key>PayloadUUID</key><string>$payloadUuid</string>
    <key>PayloadDisplayName</key><string>TDS Site CA</string>
    <key>PayloadCertificateFileName</key><string>site-ca.crt</string>
    <key>PayloadContent</key><data>$encoded</data>
  </dict></array>
</dict>
</plist>
"@
    Assert-TdsPrivateTree $root
    $root
}
