#Requires -Version 7.4
[CmdletBinding()]
param([switch]$WithWslOpenSsl, [string]$FrankenPhp)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$scripts = Split-Path -Parent $PSScriptRoot
$module = Import-Module (Join-Path $scripts 'lib/TdsDemo.psm1') -Force -DisableNameChecking -PassThru
$root = Join-Path ([IO.Path]::GetTempPath()) "tds-site-ca-$([guid]::NewGuid())"
$paths = Get-TdsPaths $root
$script:assertions = 0

function Assert-True([bool]$Condition, [string]$Description) {
    if (!$Condition) { throw "Failed: $Description" }
    $script:assertions++
    Write-Host "PASS $Description"
}

function Assert-Denied([scriptblock]$Action, [string]$Pattern, [string]$Description) {
    try { $null = & $Action } catch {
        if ($_.Exception.Message -notmatch $Pattern) { throw }
        Assert-True $true $Description
        return
    }
    throw "Expected denial: $Description"
}

function New-ChainCertificate($Issuer, $Key, [string]$Name, [switch]$Intermediate) {
    $ip = $null
    $subject = if ([ipaddress]::TryParse($Name, [ref]$ip)) { 'localhost' } else { $Name }
    $request = [Security.Cryptography.X509Certificates.CertificateRequest]::new("CN=$subject", $Key, 'SHA256')
    $request.CertificateExtensions.Add([Security.Cryptography.X509Certificates.X509BasicConstraintsExtension]::new(
        $Intermediate, $Intermediate, 0, $true))
    if ($Intermediate) {
        $request.CertificateExtensions.Add([Security.Cryptography.X509Certificates.X509KeyUsageExtension]::new(
            'KeyCertSign, CrlSign', $true))
    } else {
        $san = [Security.Cryptography.X509Certificates.SubjectAlternativeNameBuilder]::new()
        if ($ip) { $san.AddIpAddress($ip) } else { $san.AddDnsName($Name) }
        $request.CertificateExtensions.Add($san.Build())
    }
    $now = [DateTimeOffset]::UtcNow
    $start = if ($Intermediate) { $now.AddMinutes(-3) } else { $now.AddMinutes(-2) }
    $expiry = if ($Intermediate) { $now.AddDays(2) } else { $now.AddDays(1) }
    $request.Create($Issuer, $start, $expiry, [Security.Cryptography.RandomNumberGenerator]::GetBytes(16))
}

function Test-Chain($Certificate, $Authority, $Intermediate, [bool]$Allowed, [string]$Description) {
    $chain = [Security.Cryptography.X509Certificates.X509Chain]::new()
    try {
        $chain.ChainPolicy.TrustMode = 'CustomRootTrust'
        $chain.ChainPolicy.RevocationMode = 'NoCheck'
        $chain.ChainPolicy.DisableCertificateDownloads = $true
        $null = $chain.ChainPolicy.CustomTrustStore.Add($Authority)
        if ($Intermediate) { $null = $chain.ChainPolicy.ExtraStore.Add($Intermediate) }
        $valid = $chain.Build($Certificate)
        $status = @($chain.ChainStatus | ForEach-Object Status) -join ','
        Assert-True ($valid -eq $Allowed -and ($Allowed -or $status -match 'NotPermittedNameConstraint')) "Windows X509Chain $Description ($status)"
    } finally { $chain.Dispose() }
}

function Test-OpenSsl([string]$Directory) {
    $wslRoot = (wsl.exe --exec wslpath -u $Directory).Trim()
    if ($LASTEXITCODE -ne 0) { throw 'Could not map the fixture directory into WSL.' }
    $runner = @'
set -eu
cd "$1"
mkdir nss-home
export HOME="$PWD/nss-home"
for chain in direct intermediate; do
    set -- -CAfile root.pem
    if [ "$chain" = intermediate ]; then
        set -- "$@" -untrusted intermediate.pem
    fi
    for leaf in "$chain"/*.pem; do
        if result=$(LC_ALL=C openssl verify "$@" "$leaf" 2>&1); then
            case "$leaf" in */allow-*) ;; *) echo "Unexpected trust: $leaf" >&2; exit 1;; esac
        else
            case "$leaf:$result" in */deny-*:'CN = '*permitted\ subtree\ violation*) ;;
                *) echo "$result" >&2; exit 1;; esac
        fi
        printf 'PASS WSL OpenSSL %s\n' "${leaf%.pem}"
    done
done
'@
    Write-TdsAtomicText (Join-Path $Directory 'verify.sh') ($runner -replace "\r\n", "`n")
    $result = @(wsl.exe --exec sh "$wslRoot/verify.sh" $wslRoot 2>&1)
    if ($LASTEXITCODE -ne 0 -or $result.Count -ne 20) { throw ($result -join "`n") }
    foreach ($line in $result) {
        Assert-True ($line -match '^PASS WSL OpenSSL ') ($line -replace '^PASS ', '')
    }
}

function Test-BackupEncryption([string]$Backup) {
    $bytes = [IO.File]::ReadAllBytes($Backup)
    $consumed = 0
    $info = [Security.Cryptography.Pkcs.Pkcs12Info]::Decode($bytes, [ref]$consumed, $false)
    $contents = $info.AuthenticatedSafe
    Assert-True ($consumed -eq $bytes.Length -and $info.IntegrityMode -eq 'Password' -and
        $contents.Count -eq 2 -and $contents[0].ConfidentialityMode -eq 'None' -and
        @($contents[0].GetBags())[0] -is [Security.Cryptography.Pkcs.Pkcs12ShroudedKeyBag] -and
        $contents[1].ConfidentialityMode -eq 'Password') 'The PKCS#12 has a password MAC, shrouded key and encrypted certificate safe'
    if ($WithWslOpenSsl) {
        $linuxPath = (wsl.exe --exec wslpath -u $Backup).Trim()
        if ($LASTEXITCODE) { throw 'Could not map the backup fixture into WSL.' }
        $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($password)
        try {
            # PowerShell feeds native stdin with CRLF. Strip the CR before OpenSSL reads the password.
            $details = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer) |
                wsl.exe --exec sh -c 'tr -d "\r" | openssl pkcs12 -in "$1" -noout -info -passin stdin' verify $linuxPath 2>&1
            $algorithm = 'PBES2, PBKDF2, AES-256-CBC, Iteration \d+, PRF hmacWithSHA256'
            if ($LASTEXITCODE -ne 0) { throw ($details -join "`n") }
            Assert-True ($LASTEXITCODE -eq 0 -and
                @($details -match "^Shrouded Keybag: $algorithm$").Count -eq 1 -and
                @($details -match "^PKCS7 Encrypted data: $algorithm$").Count -eq 1) `
                'WSL OpenSSL confirms AES-256 and PBKDF2-HMAC-SHA256 for the key and certificate'
        } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer) }
    }
}

function Test-WindowsInstall($Ca, [string]$Backup) {
    $installer = Join-Path $scripts 'Install-Runtime.ps1'
    $replaceBackup = Join-Path $root 'replacement.pfx'
    $replacement = New-TdsSiteCertificate
    try {
        Export-TdsSiteBackup $replacement $replaceBackup $password $password
        $authorityDir = Split-Path -Parent $paths.CA
        $null = New-Item -ItemType Directory -Force -Path $authorityDir, (Join-Path $paths.Caddy 'certificates/local')
        $key = [Security.Cryptography.ECDsa]::Create([Security.Cryptography.ECCurve+NamedCurves]::nistP256)
        try {
            $request = [Security.Cryptography.X509Certificates.CertificateRequest]::new(
                'CN=Caddy Local Authority - 2026 ECC Root', $key, 'SHA256')
            $request.CertificateExtensions.Add([Security.Cryptography.X509Certificates.X509BasicConstraintsExtension]::new(
                $true, $false, 0, $true))
            $old = $request.CreateSelfSigned([DateTimeOffset]::UtcNow.AddDays(-1), [DateTimeOffset]::UtcNow.AddDays(1))
            $unrelated = $request.CreateSelfSigned([DateTimeOffset]::UtcNow.AddDays(-1), [DateTimeOffset]::UtcNow.AddDays(1))
        } finally { $key.Dispose() }
        try {
            Write-TdsAtomicText $paths.CA $old.ExportCertificatePem()
            $usbBuilder = Join-Path $scripts 'New-KioskUsb.ps1'
            $vhd = Join-Path $root 'm10/usb/fixture.vhdx'
            $usb = { & $usbBuilder -DataRoot $root -VhdPath $vhd -HostName fixture-host -Confirm:$false }
            Assert-Denied $usb 'requires a site CA.*New-SiteCA.ps1.*Install-Runtime.ps1' 'USB creation rejects the per-host CA before staging media'
            $previewRoot = Join-Path $root 'preview'
            & $installer -DataRoot $previewRoot -SiteCA $Backup -WhatIf
            Assert-True (!(Get-TdsItem $previewRoot)) 'Install-Runtime WhatIf skips prompting, installing and trusting the site CA'
            Assert-Denied { & $installer -DataRoot $root -ReplaceSiteCA -WhatIf } 'requires -SiteCA' 'Install-Runtime rejects replacement without a site backup'
            $intermediate = Join-Path $authorityDir 'intermediate.crt'
            $cached = Join-Path $paths.Caddy 'certificates/local/old.crt'
            Write-TdsAtomicText $intermediate 'fixture old intermediate'
            Write-TdsAtomicText $cached 'fixture cached leaf'

            $store = [pscustomobject]@{
                Entries = [Security.Cryptography.X509Certificates.X509Certificate2Collection]::new()
                Added = 0
                Removed = 0
                FailAdd = $false
            }
            $null = $store.Entries.Add($old)
            $null = $store.Entries.Add($unrelated)
            $null = $store.Entries.Add($replacement)
            $store | Add-Member ScriptProperty Certificates {
                foreach ($entry in $this.Entries) { [Security.Cryptography.X509Certificates.X509Certificate2]::new($entry.RawData) }
            }
            $store | Add-Member ScriptMethod Add {
                param($Cert)
                if ($this.FailAdd) { throw 'Fixture trust store failure.' }
                if ($Cert.HasPrivateKey) { throw 'Only the public certificate may enter the trust store.' }
                $null = $this.Entries.Add([Security.Cryptography.X509Certificates.X509Certificate2]::new($Cert.RawData))
                $this.Added++
            }
            $store | Add-Member ScriptMethod Remove { param($Cert) $this.Entries.Remove($Cert); $this.Removed++ }
            $store | Add-Member ScriptMethod Dispose {}
            $stages = & $module {
                param($installer, $backup, $replaceBackup, $root, $secure, $store, $paths, $intermediate, $cached)
                function Import-Module {}
                function Open-TdsCurrentUserRoot { return ,$store }
                function Get-TdsChrome { 'fixture.exe' }
                function Receive-TdsAsset {}
                function Install-TdsRuntimeArchive {}
                function Invoke-TdsNative($File, $Arguments) {
                    switch ($Arguments[0]) {
                        '-v' { "PHP $($paths.Lock.frankenphp.php)"; 'fixture CLI' }
                        '-m' { 'curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_sqlite', 'sockets', 'sqlite3', 'zip', 'xml', 'dom' }
                        'version' { 'fixture' }
                        '-C' { 'fixture' }
                    }
                }
                function Read-Host { ConvertTo-SecureString ([guid]::NewGuid().ToString()) -AsPlainText -Force }
                try { & $installer -DataRoot $root -SiteCA $backup } catch { $_.Exception.Message }
                $store.Added
                function Read-Host { $secure.Copy() }
                $oldFingerprint = (Get-FileHash -LiteralPath $paths.CA).Hash
                $store.FailAdd = $true
                try { & $installer -DataRoot $root -SiteCA $backup } catch { $_.Exception.Message }
                finally { $store.FailAdd = $false }
                ((Get-FileHash -LiteralPath $paths.CA).Hash -ceq $oldFingerprint -and
                    (Get-TdsItem $intermediate) -and (Get-TdsItem $cached))
                $null = & $installer -DataRoot $root -SiteCA $backup
                $store.Added
                $store.Removed
                $installed = Get-TdsLocalCA $paths.CA
                try { $installed.Thumbprint } finally { $installed.Dispose() }
                $stamp = (Get-Item -LiteralPath $paths.CA).LastWriteTimeUtc
                $null = & $installer -DataRoot $root -SiteCA $backup
                $store.Added
                (Get-Item -LiteralPath $paths.CA).LastWriteTimeUtc -eq $stamp
                try { & $installer -DataRoot $root -SiteCA $replaceBackup } catch { $_.Exception.Message }
                $null = & $installer -DataRoot $root
                (Get-Item -LiteralPath $paths.CA).LastWriteTimeUtc -eq $stamp
                $null = & $installer -DataRoot $root -SiteCA $replaceBackup -ReplaceSiteCA
                $installed = Get-TdsLocalCA $paths.CA
                try { $installed.Thumbprint } finally { $installed.Dispose() }
            } $installer $Backup $replaceBackup $root $password $store $paths $intermediate $cached

            Assert-True ($stages[0] -match 'Check the password' -and $stages[1] -eq 0) 'Install-Runtime rejects the wrong backup password before trusting a key'
            Assert-True ($stages[2] -match 'Fixture trust store failure' -and $stages[3]) 'A failed Windows trust update restores the old root, intermediate and cached leaves'
            Assert-True ($stages[4] -eq 1 -and $stages[5] -eq 1 -and $stages[6] -ceq $Ca.Thumbprint) 'Install-Runtime imports and trusts a site CA and removes the exact old per-host CA'
            Assert-True ($stages[7] -eq 1 -and $stages[8]) 'Install-Runtime re-import of the same CA preserves files and does not call store Add again'
            Assert-True ($stages[9] -match 'different site CA.*-ReplaceSiteCA' -and $stages[10]) 'Install-Runtime guards a different site CA and preserves the root on an ordinary install'
            Assert-True ($stages[11] -ceq $replacement.Thumbprint -and $store.Removed -eq 1 -and
                $store.Entries.Contains($Ca) -and $store.Entries.Contains($replacement) -and
                $store.Entries.Contains($unrelated) -and !$store.Entries.Contains($old)) `
                'Explicit site replacement preserves site trust and unrelated per-host trust with the same subject'
            Assert-True (!(Get-TdsItem $intermediate) -and !(Get-TdsItem $cached)) 'Import invalidates the previous intermediate and its cached leaves'
        } finally { $old.Dispose(); $unrelated.Dispose() }
    } finally { $replacement.Dispose() }
}

function Test-SetupListeners($Fixture, [string]$Config, [switch]$Cable) {
    $start = @{
        FilePath = $FrankenPhp
        ArgumentList = @('run', '--config', ('"{0}"' -f $Config), '--adapter', 'caddyfile')
        WorkingDirectory = $root
        WindowStyle = 'Hidden'
        RedirectStandardError = Join-Path $root 'setup-stderr.log'
        RedirectStandardOutput = Join-Path $root 'setup-stdout.log'
    }
    $server = Start-Process @start -PassThru
    try {
        $ready = $false
        for ($attempt = 0; $attempt -lt 40 -and !$server.HasExited; $attempt++) {
            $null = curl.exe -q --silent --noproxy '*' --connect-timeout 1 'http://127.0.0.1:8310/up'
            if ($LASTEXITCODE -eq 0) { $ready = $true; break }
            Start-Sleep -Milliseconds 250
        }
        if (!$ready) { throw (Get-Content -LiteralPath $start.RedirectStandardError -Raw) }
        $headers = Join-Path $root 'headers.txt'
        $body = Join-Path $root 'response.bin'
        $common = @('-q', '--silent', '--show-error', '--noproxy', '*', '--ssl-revoke-best-effort', '--cacert', $Fixture.CA,
            '--resolve', 'fixture-host.local:8310:127.0.0.1', '--resolve', 'fixture-host.local:8311:127.0.0.1',
            '--dump-header', $headers, '--output', $body, '--write-out', '%{http_code}')
        if ($Cable) {
            $status = curl.exe @common 'https://127.0.0.1:8311/device-setup/site-ca.crt'
            Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '404') 'HTTPS setup is denied at the cable local listener address'
            return
        }
        foreach ($origin in 'http://127.0.0.1:8310', 'https://127.0.0.1:8311') {
            foreach ($route in '/device-setup/', '/device-setup/site-ca.crt', '/device-setup/site-ca.mobileconfig') {
                $expectedType = switch ($route) {
                    '/device-setup/' { 'text/html' }
                    '/device-setup/site-ca.crt' { 'application/x-x509-ca-cert' }
                    '/device-setup/site-ca.mobileconfig' { 'application/x-apple-aspen-config' }
                }
                $status = curl.exe @common "$origin$route"
                $responseHeaders = Get-Content -LiteralPath $headers -Raw
                $valid = $LASTEXITCODE -eq 0 -and $status -eq '200' -and
                    $responseHeaders -match '(?im)^cache-control: no-store\s*$' -and
                    $responseHeaders -match "(?im)^content-type: $expectedType"
                if (!$valid) { throw "Unexpected response for GET $origin$route. $status $responseHeaders" }
                Assert-True $valid "GET $origin$route returns the exact asset type with no-store"
                if ($route -eq '/device-setup/site-ca.crt') {
                    Assert-True ((Get-FileHash -LiteralPath $body).Hash -ceq $fixtureFingerprint) "DER response at $origin matches the site CA fingerprint"
                }
                $status = curl.exe @common --head "$origin$route"
                Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '200') "HEAD $origin$route is allowed"
            }
        }
        $status = curl.exe @common 'http://fixture-host.local:8310/device-setup/'
        Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '200') 'The named LAN setup link serves the page over HTTP'
        $status = curl.exe @common 'https://fixture-host.local:8311/device-setup/'
        Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '200') 'The named LAN setup link serves the page over trusted HTTPS'
        $status = curl.exe @common 'http://fixture-host.local:8310/kiosk?probe=1'
        $redirectHeaders = Get-Content -LiteralPath $headers -Raw
        Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '301' -and
            $redirectHeaders -match '(?im)^location: https://fixture-host\.local:8311/kiosk\?probe=1\s*$') 'Named LAN redirects preserve the host, path and query'
        foreach ($denied in '/device-setup', '/device-setup/index.html', '/device-setup/extra', '/DEVICE-SETUP/', '/device-setup/%73ite-ca.crt') {
            $status = curl.exe @common "http://127.0.0.1:8310$denied"
            Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '301') "HTTP still redirects $denied"
            $status = curl.exe @common "https://127.0.0.1:8311$denied"
            Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '404') "HTTPS app handles $denied without exposing setup files"
        }
        $status = curl.exe @common -X POST 'https://127.0.0.1:8311/device-setup/site-ca.crt'
        Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '404') 'HTTPS denies a setup POST'
        $status = curl.exe @common 'https://127.0.0.1:8312/device-setup/site-ca.crt'
        Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '404') 'The mock form listener never exposes setup'
    } finally {
        if (!$server.HasExited) { Stop-Process -InputObject $server; $server.WaitForExit() }
        $server.Dispose()
    }
}

function Test-DeviceSetup {
    $authority = Get-TdsLocalCA $paths.CA
    try {
        $fixtureFingerprint = $authority.GetCertHashString('SHA256')
        $setup = Write-TdsDeviceSetup $paths $authority 'https://127.0.0.1:8311/kiosk'
        $profilePath = Join-Path $setup 'site-ca.mobileconfig'
        $profileHash = (Get-FileHash -LiteralPath $profilePath).Hash
        $null = Write-TdsDeviceSetup $paths $authority 'https://127.0.0.1:8311/kiosk'
        [xml]$profile = Get-Content -LiteralPath $profilePath -Raw
        $validProfile = $profileHash -ceq (Get-FileHash -LiteralPath $profilePath).Hash -and
            $profile.SelectNodes('//array/dict').Count -eq 1 -and
            $profile.SelectSingleNode('//array/dict/string[1]').InnerText -ceq 'com.apple.security.root' -and
            $profile.SelectSingleNode('//data').InnerText -ceq [Convert]::ToBase64String($authority.RawData)
        Assert-True $validProfile 'The unsigned Apple profile contains one stable root payload with the public DER'
        $html = Get-Content -LiteralPath (Join-Path $setup 'index.html') -Raw
        Assert-True ($html -match '添加设备' -and $html -match 'Add a device' -and $html -match 'https://127.0.0.1:8311/kiosk' -and
            $html -match 'site-ca\.crt' -and $html -match 'site-ca\.mobileconfig') 'The private setup page is bilingual and links both formats and the kiosk'
        $net = @(@{ Kind = 'WiFi'; Address = '10.1.2.3' }, @{ Kind = 'DefaultSwitch'; Address = '10.1.2.4' })
        Assert-True ((Get-TdsDeviceSetupHost $net 'lan' 'sample.local') -ceq 'sample.local' -and
            (Get-TdsDeviceSetupHost $net 'switch' 'sample.local') -ceq '10.1.2.4' -and
            (Get-TdsDeviceSetupHost $net 'cable' 'sample.local') -ceq 'sample.local' -and
            (Get-TdsDeviceSetupHost @() '' '') -ceq '127.0.0.1') 'Setup link chooses the LAN name, switch address or loopback without advertising the cable'
    } finally { $authority.Dispose() }
    if (!$FrankenPhp) { return }
    $fixture = $paths.Clone()
    $fixture.Project = Join-Path $root 'caddy-fixture'
    $infra = Join-Path $fixture.Project 'infra/caddy'
    $public = Join-Path $fixture.Project 'apps/service-desk/public'
    $null = New-Item -ItemType Directory -Force -Path $infra, $public
    Copy-Item -LiteralPath (Join-Path $paths.Project 'infra/caddy/service-desk.Caddyfile') -Destination $infra
    Write-TdsAtomicText (Join-Path $public 'index.php') '<?php http_response_code(404); echo "fixture";'
    $ports = (Get-TdsPorts 8310 @('service-desk'))['service-desk']
    $name = 'fixture-host.local'
    $pem = New-TdsServiceDeskCertificate $paths @('127.0.0.1') $name
    $config = New-TdsCaddyfile $fixture 'service-desk' $ports @('127.0.0.1') -HostName $name -Certificate $pem -DeviceSetupRoot $setup
    Test-SetupListeners $fixture $config
    # Exercise the same matcher on loopback without changing any adapter or binding to a LAN address.
    $rendered = (Get-Content -LiteralPath $config -Raw) -replace '(?m)(import device_setup "[^"]+" )[^\r\n]+', '${1}127.0.0.1'
    Write-TdsAtomicText $config $rendered
    Test-SetupListeners $fixture $config -Cable
}

try {
    Initialize-TdsPrivateRoot $paths
    $null = New-Item -ItemType Directory -Path $paths.Caddy, $paths.Run
    $ca = New-TdsSiteCertificate
    $intermediateKey = [Security.Cryptography.ECDsa]::Create([Security.Cryptography.ECCurve+NamedCurves]::nistP256)
    $leafKey = [Security.Cryptography.ECDsa]::Create([Security.Cryptography.ECCurve+NamedCurves]::nistP256)
    try {
        Assert-TdsSiteCA $ca
        $backup = Join-Path $root 'site.pfx'
        $newCA = Join-Path $scripts 'New-SiteCA.ps1'
        $password = ConvertTo-SecureString ([guid]::NewGuid().ToString()) -AsPlainText -Force
        $wrong = ConvertTo-SecureString ([guid]::NewGuid().ToString()) -AsPlainText -Force
        try {
            Assert-Denied { & $newCA -BackupPath (Join-Path $paths.Project 'fixture.pfx') -WhatIf } 'outside the repository' 'New-SiteCA refuses a path in the repository'
            & $newCA -BackupPath $backup -WhatIf
            Assert-True (!(Get-TdsItem $backup)) 'New-SiteCA WhatIf writes nothing'
            Assert-Denied { Export-TdsSiteBackup $ca $backup $password $wrong } 'do not match' 'Backup requires matching hidden passwords'
            & {
                function Read-Host { $password.Copy() }
                & $newCA -BackupPath $backup
            }
            Assert-Denied { & $newCA -BackupPath $backup -WhatIf } 'already exists' 'New-SiteCA refuses an existing backup'
            Test-BackupEncryption $backup
            $installedCA = Read-TdsSiteBackup $backup $password
            try {
                Assert-True $installedCA.HasPrivateKey 'Protected backup contains the matching site key'
                Test-WindowsInstall $installedCA $backup
                Assert-Denied { New-TdsServiceDeskCertificate $paths @('127.0.0.1') 'example.com' } 'cannot issue.*DNS' 'SAN preflight rejects a public DNS name'
                Assert-Denied { New-TdsServiceDeskCertificate $paths @('203.0.113.7') 'sample.local' } 'cannot issue.*IP' 'SAN preflight rejects a public address'
                Test-DeviceSetup
            } finally { $installedCA.Dispose() }
        } finally { $wrong.Dispose(); $password.Dispose() }
        $intermediatePublic = New-ChainCertificate $ca $intermediateKey 'TDS Test Intermediate' -Intermediate
        try {
            $intermediate = [Security.Cryptography.X509Certificates.ECDsaCertificateExtensions]::CopyWithPrivateKey(
                $intermediatePublic, $intermediateKey)
        } finally { $intermediatePublic.Dispose() }
        if ($WithWslOpenSsl) {
            $openssl = Join-Path $root 'openssl'
            $null = New-Item -ItemType Directory -Force -Path (Join-Path $openssl 'direct'), (Join-Path $openssl 'intermediate')
            Write-TdsAtomicText (Join-Path $openssl 'root.pem') $ca.ExportCertificatePem()
            Write-TdsAtomicText (Join-Path $openssl 'intermediate.pem') $intermediate.ExportCertificatePem()
        }
        try {
            foreach ($issuer in $ca, $intermediate) {
                $extra = if ($issuer -eq $intermediate) { $intermediate }
                $via = if ($extra) { 'intermediate' } else { 'direct' }
                foreach ($name in 'sample.local', 'localhost', '10.1.2.3', '172.31.2.3', '192.168.1.2',
                    '127.0.0.1', 'example.com', '203.0.113.7', '172.32.0.1', '2001:db8::1') {
                    $allowed = $name -notin 'example.com', '203.0.113.7', '172.32.0.1', '2001:db8::1'
                    $description = "$(if ($allowed) { 'accepts' } else { 'rejects' }) $name ($via)"
                    $leaf = New-ChainCertificate $issuer $leafKey $name
                    try {
                        Test-Chain $leaf $ca $extra $allowed $description
                        if ($WithWslOpenSsl) {
                            $expect = if ($allowed) { 'allow' } else { 'deny' }
                            $fileName = $name.Replace(':', '_')
                            Write-TdsAtomicText (Join-Path $openssl "$via/$expect-$fileName.pem") $leaf.ExportCertificatePem()
                        }
                    } finally { $leaf.Dispose() }
                }
            }
            if ($WithWslOpenSsl) { Test-OpenSsl $openssl }
        } finally { $intermediate.Dispose() }
    } finally {
        $leafKey.Dispose()
        $intermediateKey.Dispose()
        $ca.Dispose()
    }
} finally {
    if ((Get-TdsItem $root) -and (Get-TdsFinalPath $root) -ceq $root) {
        Remove-Item -LiteralPath $root -Force -Recurse
    }
}
Write-Host "$script:assertions site CA assertions passed."
