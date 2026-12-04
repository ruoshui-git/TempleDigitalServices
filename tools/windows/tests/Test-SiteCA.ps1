#Requires -Version 7.4
[CmdletBinding()]
param([switch]$WithWslOpenSsl, [string]$FrankenPhp, [ValidateRange(1024, 65524)][int]$RoutePortBase = 8340)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$scripts = Split-Path -Parent $PSScriptRoot
$module = Import-Module (Join-Path $scripts 'lib/TdsDemo.psm1') -Force -DisableNameChecking -PassThru
$routePorts = (Get-TdsPorts $RoutePortBase @('service-desk'))['service-desk']
$routeHttp = "http://127.0.0.1:$($routePorts.Http)"
$routeHttps = "https://127.0.0.1:$($routePorts.Https)"
$routeMock = "https://127.0.0.1:$($routePorts.Mock)"
$root = Join-Path ([IO.Path]::GetTempPath()) "tds-site-ca-$([guid]::NewGuid())"
$paths = Get-TdsPaths $root
$script:assertions = 0

function Assert-True([bool]$Condition, [string]$Description) {
    if (!$Condition) { throw "Failed: $Description" }
    $script:assertions++
    Write-Information "PASS $Description" -InformationAction Continue
}

function Assert-Denied([scriptblock]$Action, [string]$Pattern, [string]$Description) {
    try { $null = & $Action } catch {
        if ($_.Exception.Message -notmatch $Pattern) { throw }
        Assert-True $true $Description
        return
    }
    throw "Expected denial: $Description"
}

function Get-FixturePassword {
    $value = [securestring]::new()
    foreach ($character in [guid]::NewGuid().ToString('N').ToCharArray()) { $value.AppendChar($character) }
    $value.MakeReadOnly()
    $value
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

function Test-WindowsStart($LegacyCA) {
    $starter = Join-Path $scripts 'Start-Demo.ps1'
    $fixture = $paths.Clone()
    $fixture.Apps = @('service-desk')
    $fixture.Project = Join-Path $root 'start-fixture'
    $infra = Join-Path $fixture.Project 'infra/caddy'
    $build = Join-Path $fixture.Project 'apps/service-desk/public/build'
    $null = New-Item -ItemType Directory -Force -Path $infra, $build, $fixture.BinaryDir
    Copy-Item -LiteralPath (Join-Path $paths.Project 'infra/caddy/service-desk.Caddyfile') -Destination $infra
    $data = Assert-TdsDataDirectory $fixture 'service-desk' -Initialize
    foreach ($file in $fixture.FrankenPhp, $fixture.Php, $fixture.Ini, (Join-Path $build 'manifest.json'),
        (Join-Path $data '.env'), (Join-Path $data 'demo.sqlite'), (Join-Path $data '.demo-seeded')) {
        Write-TdsAtomicText $file 'fixture'
    }
    $site = Get-TdsLocalCA $paths.CA
    try {
        $result = & $module {
            param($starter, $fixture, $site, $legacy, $fixtureModule, $portBase)
            function Import-Module {}
            function Get-TdsPaths([string]$DataRoot) {
                if ($DataRoot -cne $fixture.Home) { throw 'Unexpected startup root.' }
                $fixture
            }
            function Get-TdsNetwork($Cable, [switch]$LoopbackOnly) {
                if (!$LoopbackOnly) { $lan }
            }
            function Get-TdsHostName { 'example-host.local' }
            function Get-TdsFirewallPlan {}
            function Get-TdsChrome { 'fixture.exe' }
            function Get-CimInstance { @{ FreePhysicalMemory = 6MB } }
            function Get-NetTCPConnection {}
            function Invoke-TdsNative {}
            function Start-TdsServer($Paths, $App, $Config, $Environment) {
                @{ Environment = $Environment; Config = Get-Content -LiteralPath $Config -Raw }
            }
            function Wait-TdsHealth {}
            function Stop-TdsServers { throw 'The fixture never starts a real server.' }
            function Write-TdsLauncher { 'fixture' }

            $ast = [Management.Automation.Language.Parser]::ParseFile($starter, [ref]$null, [ref]$null)
            $start = $fixtureModule.NewBoundScriptBlock($ast.GetScriptBlock())
            $argsForStart = @{ DataRoot = $fixture.Home; PortBase = $portBase; NoOpen = $true }
            $lan = @([pscustomobject]@{ Kind = 'WiFi'; Address = '10.1.2.3' },
                [pscustomobject]@{ Kind = 'DefaultSwitch'; Address = '10.1.2.4' })
            & $start @argsForStart -LoopbackOnly -WhatIf
            $previewClean = !(Get-TdsItem (Join-Path $fixture.Run 'device-setup'))
            $named = & $start @argsForStart -KioskHostLink lan
            $leafPem = [IO.File]::ReadAllText((Join-Path $fixture.Run 'service-desk.crt'))
            $switch = & $start @argsForStart -KioskHostLink switch
            $lan[0].Address = '203.0.113.7'
            $rejection = try { $null = & $start @argsForStart -KioskHostLink lan } catch { $_.Exception.Message }
            Write-TdsAtomicText $fixture.CA $legacy.ExportCertificatePem()
            try { $perHost = & $start @argsForStart -LoopbackOnly }
            finally { Write-TdsAtomicText $fixture.CA $site.ExportCertificatePem() }
            @{ PreviewClean = $previewClean; Named = $named; LeafPem = $leafPem; Switch = $switch;
                Rejection = $rejection; PerHost = $perHost }
        } $starter $fixture $site $LegacyCA $module $RoutePortBase
        Assert-True $result.PreviewClean 'Start-Demo WhatIf writes no setup files'
        $fingerprint = $site.GetCertHashString('SHA256')
        Assert-True ($result.Named.Environment.TDS_DEVICE_SETUP_URL -ceq "http://example-host.local:$RoutePortBase/device-setup/" -and
            $result.Named.Environment.TDS_SITE_CA_SHA256 -ceq $fingerprint -and $result.Named.Config.Contains('import device_setup')) `
            'Start-Demo passes the LAN setup URL and fingerprint to Service Desk'
        $leaf = [Security.Cryptography.X509Certificates.X509Certificate2]::CreateFromPem($result.LeafPem)
        try {
            $hostname = $leaf.Extensions['2.5.29.17']
            $dns = @($hostname.EnumerateDnsNames())
            $ips = @($hostname.EnumerateIPAddresses() | ForEach-Object IPAddressToString)
            Assert-True ($dns.Count -eq 1 -and $dns[0] -ceq 'example-host.local' -and $ips.Count -eq 3 -and
                !(Compare-Object $ips @('127.0.0.1', '10.1.2.3', '10.1.2.4')) -and
                ($leaf.NotAfter.ToUniversalTime() - $leaf.NotBefore.ToUniversalTime()).TotalDays -eq 7) `
                'Start-Demo mints the seven-day Service Desk leaf with the exact bind addresses and LAN name'
            Test-Chain $leaf $site $null $true 'accepts the Service Desk startup leaf'
        } finally { $leaf.Dispose() }
        Assert-True ($result.Switch.Environment.TDS_DEVICE_SETUP_URL -ceq "http://10.1.2.4:$RoutePortBase/device-setup/") `
            'Start-Demo advertises the switch address when selected'
        Assert-True ($result.Rejection -match 'cannot issue.*IP address') `
            'Start-Demo rejects a listener outside the site CA name constraints'
        Assert-True ($null -eq $result.PerHost.Environment.TDS_DEVICE_SETUP_URL -and
            $null -eq $result.PerHost.Environment.TDS_SITE_CA_SHA256 -and !$result.PerHost.Config.Contains('import device_setup')) `
            'A per-host CA leaves both environment values unset and serves no setup assets'
    } finally { $site.Dispose() }
}

function Test-KioskVmPolicy($LegacyCA) {
    $builder = Join-Path $scripts 'New-KioskVM.ps1'
    $maintenance = Join-Path $root 'maintenance.key'
    Write-TdsAtomicText $maintenance 'fixture'
    $sitePem = [IO.File]::ReadAllText($paths.CA)
    $result = & $module {
        param($builder, $fixture, $maintenance, $legacy, $sitePem)
        function Import-Module {}
        function Get-TdsChMeetingsFilter {}
        function Assert-TdsKioskMemory {}
        function Get-TdsManagedKioskVM {}
        function Get-VMSwitch {}
        function Get-TdsKioskHostAddress { '10.1.2.4' }
        function Assert-TdsFirewallAdministrator {}
        function New-TdsKioskUserData { throw 'Reached VM seed staging.' }
        $buildArgs = @{ DataRoot = $fixture.Home; MaintenanceHashFile = $maintenance; Confirm = $false }
        $site = & {
            try { & $builder @buildArgs } catch { $_.Exception.Message }
        } 3>&1
        Write-TdsAtomicText $fixture.CA $legacy.ExportCertificatePem()
        try {
            $messages = @(& {
                try { & $builder @buildArgs } catch { $_.Exception.Message }
            } 3>&1)
        } finally { Write-TdsAtomicText $fixture.CA $sitePem }
        @{ Site = $site; Legacy = $messages }
    } $builder $paths $maintenance $LegacyCA $sitePem
    Assert-True ($result.Site -ceq 'Reached VM seed staging.') 'The VM builder accepts the site CA without a per-host warning'
    Assert-True ($result.Legacy.Count -eq 2 -and $result.Legacy[0].Message -match 'trust the per-host CA' -and
        $result.Legacy[1] -ceq 'Reached VM seed staging.') 'The VM builder warns about a per-host CA and continues to seed staging'
}

function Test-ExpiredSiteReplacement($Certificate, $Store) {
    $key = [Security.Cryptography.ECDsa]::Create([Security.Cryptography.ECCurve+NamedCurves]::nistP256)
    try {
        $request = [Security.Cryptography.X509Certificates.CertificateRequest]::new($Certificate.SubjectName, $key, 'SHA256')
        foreach ($extension in $Certificate.Extensions) { $request.CertificateExtensions.Add($extension) }
        $end = [DateTimeOffset]::UtcNow.AddDays(-1)
        $expired = $request.CreateSelfSigned($end.AddYears(-10), $end)
        try {
            $expiredBackup = Join-Path $root 'expired.pfx'
            Export-TdsSiteBackup $expired $expiredBackup $password $password
            Assert-Denied { Read-TdsSiteBackup $expiredBackup $password } 'not currently valid' 'Import refuses an expired backup'
            Write-TdsAtomicText $paths.CA $expired.ExportCertificatePem()
            Write-TdsAtomicText (Join-Path (Split-Path -Parent $paths.CA) 'root.key') $key.ExportPkcs8PrivateKeyPem()
            $rejected = & $module {
                param($fixture, $newRoot, $mockStore)
                function Open-TdsCurrentUserRoot { return ,$mockStore }
                try { Install-TdsSiteCA $fixture $newRoot } catch { $_.Exception.Message }
                Install-TdsSiteCA $fixture $newRoot -ReplaceSiteCA
            } $paths $Certificate $Store
            Assert-True ($rejected -match 'different site CA.*-ReplaceSiteCA') 'An expired installed site CA still requires explicit replacement'
            $installed = Get-TdsLocalCA $paths.CA
            try { Assert-True ($installed.Thumbprint -ceq $Certificate.Thumbprint) 'An expired installed site CA can be rotated explicitly' }
            finally { $installed.Dispose() }
        } finally { $expired.Dispose() }
    } finally { $key.Dispose() }
}

function Test-WindowsInstall($Ca, [string]$Backup) {
    $installer = Join-Path $scripts 'Install-Runtime.ps1'
    $replaceBackup = Join-Path $root 'replacement.pfx'
    $replacement = New-TdsSiteCertificate
    $sameSubject = New-TdsSiteCertificate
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
            $intermediate = Join-Path $authorityDir 'intermediate.crt'
            $cached = Join-Path $paths.Caddy 'certificates/local/old.crt'
            Write-TdsAtomicText $intermediate 'fixture old intermediate'
            Write-TdsAtomicText $cached 'fixture cached leaf'

            $store = [pscustomobject]@{
                Entries = [Security.Cryptography.X509Certificates.X509Certificate2Collection]::new()
                Added = 0
                Removed = @()
                FailAdd = $false
                FailRecord = $false
            }
            $null = $store.Entries.Add($old)
            $null = $store.Entries.Add($unrelated)
            $null = $store.Entries.Add($sameSubject)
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
            $store | Add-Member ScriptMethod Remove {
                param($Cert)
                $this.Entries.Remove($Cert)
                $this.Removed += $Cert.Thumbprint
            }
            $store | Add-Member ScriptMethod Dispose {}
            $stages = & $module {
                param($installer, $backup, $replaceBackup, $root, $secure, $incorrect, $store, $paths, $intermediate, $cached, $oldSite, $newSite)
                function Import-Module {}
                function Open-TdsCurrentUserRoot { return ,$store }
                function Get-TdsChrome { 'fixture.exe' }
                function Receive-TdsAsset {}
                function Install-TdsRuntimeArchive {}
                $trustRecord = Join-Path $root 'trusted-ca.json'
                $writeAtomicText = ${function:Write-TdsAtomicText}
                function Write-TdsAtomicText($Path, $Content) {
                    if ($store.FailRecord -and $Path -ceq $trustRecord) { throw 'Fixture trust record failure.' }
                    & $writeAtomicText $Path $Content
                }
                function Invoke-TdsNative($File, $Arguments) {
                    switch ($Arguments[0]) {
                        '-v' { "PHP $($paths.Lock.frankenphp.php)"; 'fixture CLI' }
                        '-m' { 'curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_sqlite', 'sockets', 'sqlite3', 'zip', 'xml', 'dom' }
                        'version' { 'fixture' }
                        '-C' { 'fixture' }
                    }
                }
                $previewRoot = Join-Path $root 'preview'
                function Read-Host { throw 'The installer preview must skip the password prompt.' }
                & $installer -DataRoot $previewRoot -SiteCA $backup -WhatIf
                (!(Get-TdsItem $previewRoot) -and $store.Added -eq 0)
                try { & $installer -DataRoot $root -ReplaceSiteCA -WhatIf } catch { $_.Exception.Message }
                function Read-Host($Prompt, [switch]$AsSecureString) {
                    if (!$Prompt -or !$AsSecureString) { throw 'The installer must hide the password prompt.' }
                    $incorrect.Copy()
                }
                try { & $installer -DataRoot $root -SiteCA $backup } catch { $_.Exception.Message }
                $store.Added
                function Read-Host($Prompt, [switch]$AsSecureString) {
                    if (!$Prompt -or !$AsSecureString) { throw 'The installer must hide the password prompt.' }
                    $secure.Copy()
                }
                $oldFingerprint = (Get-FileHash -LiteralPath $paths.CA).Hash
                $store.FailAdd = $true
                try { & $installer -DataRoot $root -SiteCA $backup } catch { $_.Exception.Message }
                finally { $store.FailAdd = $false }
                ((Get-FileHash -LiteralPath $paths.CA).Hash -ceq $oldFingerprint -and
                    (Get-TdsItem $intermediate) -and (Get-TdsItem $cached))
                $null = & $installer -DataRoot $root -SiteCA $backup
                $store.Added
                $store.Removed.Count
                $installed = Get-TdsLocalCA $paths.CA
                try { $installed.Thumbprint } finally { $installed.Dispose() }
                $stamp = (Get-Item -LiteralPath $paths.CA).LastWriteTimeUtc
                $null = & $installer -DataRoot $root -SiteCA $backup
                $store.Added
                (Get-Item -LiteralPath $paths.CA).LastWriteTimeUtc -eq $stamp
                try { & $installer -DataRoot $root -SiteCA $replaceBackup } catch { $_.Exception.Message }
                $null = & $installer -DataRoot $root
                (Get-Item -LiteralPath $paths.CA).LastWriteTimeUtc -eq $stamp
                $before = (Get-FileHash -LiteralPath $trustRecord).Hash
                $store.FailRecord = $true
                try { & $installer -DataRoot $root -SiteCA $replaceBackup -ReplaceSiteCA } catch { $_.Exception.Message }
                finally { $store.FailRecord = $false }
                $installed = Get-TdsLocalCA $paths.CA
                try {
                    ($installed.Thumbprint -ceq $oldSite.Thumbprint -and
                        (Get-FileHash -LiteralPath $trustRecord).Hash -ceq $before -and
                        $store.Entries.Contains($oldSite) -and !$store.Entries.Contains($newSite) -and
                        $store.Removed.Count -eq 3 -and $store.Removed[1] -ceq $oldSite.Thumbprint -and
                        $store.Removed[2] -ceq $newSite.Thumbprint)
                } finally { $installed.Dispose() }
                $store.Removed = @()
                $null = & $installer -DataRoot $root -SiteCA $replaceBackup -ReplaceSiteCA
                $installed = Get-TdsLocalCA $paths.CA
                try { $installed.Thumbprint } finally { $installed.Dispose() }
                $stamp = (Get-Item -LiteralPath $paths.CA).LastWriteTimeUtc
                $added = $store.Added
                $null = & $installer -DataRoot $root -SiteCA $replaceBackup -ReplaceSiteCA
                ($store.Added -eq $added -and $store.Removed.Count -eq 1 -and
                    (Get-Item -LiteralPath $paths.CA).LastWriteTimeUtc -eq $stamp)
            } $installer $Backup $replaceBackup $root $password $wrong $store $paths $intermediate $cached $Ca $replacement

            Assert-True $stages[0] 'Install-Runtime WhatIf skips prompting, installing and trusting the site CA'
            Assert-True ($stages[1] -match 'requires -SiteCA') 'Install-Runtime rejects replacement without a site backup'
            Assert-True ($stages[2] -match 'Check the password' -and $stages[3] -eq 0) 'Install-Runtime rejects the wrong backup password before trusting a key'
            Assert-True ($stages[4] -match 'Fixture trust store failure' -and $stages[5]) 'A failed Windows trust update restores the old root, intermediate and cached leaves'
            Assert-True ($stages[6] -eq 1 -and $stages[7] -eq 1 -and $stages[8] -ceq $Ca.Thumbprint) 'Install-Runtime imports and trusts a site CA and removes the exact old per-host CA'
            Assert-True ($stages[9] -eq 1 -and $stages[10]) 'Install-Runtime re-import of the same CA preserves files and does not call store Add again'
            Assert-True ($stages[11] -match 'different site CA.*-ReplaceSiteCA' -and $stages[12]) 'Install-Runtime guards a different site CA and preserves the root on an ordinary install'
            Assert-True ($stages[13] -match 'Fixture trust record failure' -and $stages[14]) `
                'Failure after retirement restores the previous site root, its trust and the prior trust record'
            Assert-True ($stages[15] -ceq $replacement.Thumbprint -and $store.Removed.Count -eq 1 -and
                $store.Removed[0] -ceq $Ca.Thumbprint -and !$store.Entries.Contains($Ca) -and
                $store.Entries.Contains($replacement) -and $store.Entries.Contains($unrelated) -and !$store.Entries.Contains($old)) `
                'Explicit site replacement removes exactly the previous site root thumbprint'
            Assert-True ($Ca.Subject -ceq $sameSubject.Subject -and $store.Entries.Contains($sameSubject)) `
                'An unrelated root with the same subject survives site replacement'
            Assert-True $stages[16] 'Re-import with explicit replacement leaves the current root and trust untouched'
            Assert-True (!(Get-TdsItem $intermediate) -and !(Get-TdsItem $cached)) 'Import invalidates the previous intermediate and its cached leaves'
            # Match the path, not the localized Windows message (M12 root gate ran on a Spanish locale).
            Assert-Denied $usb 'elevated PowerShell|maintenance\.key' `
                'USB creation accepts the installed site CA and reaches the next media preflight guard'
            Test-WindowsStart $old
            Test-KioskVmPolicy $old
            Test-ExpiredSiteReplacement $replacement $store
        } finally { $old.Dispose(); $unrelated.Dispose() }
    } finally { $replacement.Dispose(); $sameSubject.Dispose() }
}

function Test-SetupListener($Fixture, [string]$Config, [string]$Fingerprint, [string]$Executable, [switch]$Cable) {
    $namedHttp = "http://fixture-host.local:$($routePorts.Http)"
    $namedHttps = "https://fixture-host.local:$($routePorts.Https)"
    $start = @{
        FilePath = $Executable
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
            $null = curl.exe -q --silent --noproxy '*' --max-time 1 "$routeHttp/up"
            if ($LASTEXITCODE -eq 0) { $ready = $true; break }
            Start-Sleep -Milliseconds 250
        }
        if (!$ready) { throw (Get-Content -LiteralPath $start.RedirectStandardError -Raw) }
        $headers = Join-Path $root 'headers.txt'
        $body = Join-Path $root 'response.bin'
        $common = @('-q', '--silent', '--show-error', '--noproxy', '*', '--max-time', '5', '--ssl-revoke-best-effort', '--cacert', $Fixture.CA,
            '--resolve', "fixture-host.local:$($routePorts.Http):127.0.0.1", '--resolve', "fixture-host.local:$($routePorts.Https):127.0.0.1",
            '--dump-header', $headers, '--output', $body, '--write-out', '%{http_code}')
        if ($Cable) {
            $status = curl.exe @common "$routeHttps/device-setup/site-ca.crt"
            Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '404') 'HTTPS setup is denied at the cable local listener address'
            return
        }
        foreach ($origin in $routeHttp, $routeHttps) {
            foreach ($route in '/device-setup/', '/device-setup/site-ca.crt') {
                $expectedType = switch ($route) {
                    '/device-setup/' { 'text/html' }
                    '/device-setup/site-ca.crt' { 'application/x-x509-ca-cert' }
                }
                $status = curl.exe @common "$origin$route"
                $responseHeaders = Get-Content -LiteralPath $headers -Raw
                $valid = $LASTEXITCODE -eq 0 -and $status -eq '200' -and
                    $responseHeaders -match '(?im)^cache-control: no-store\s*$' -and
                    $responseHeaders -match "(?im)^content-type: $([regex]::Escape($expectedType))(?:;[^\r\n]*)?\s*$"
                if (!$valid) { throw "Unexpected response for GET $origin$route. $status $responseHeaders" }
                Assert-True $valid "GET $origin$route returns the exact asset type with no-store"
                if ($route -eq '/device-setup/site-ca.crt') {
                    Assert-True ((Get-FileHash -LiteralPath $body).Hash -ceq $Fingerprint) "DER response at $origin matches the site CA fingerprint"
                }
                $status = curl.exe @common --head "$origin$route"
                Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '200') "HEAD $origin$route is allowed"
            }
        }
        $status = curl.exe @common "$namedHttp/device-setup/"
        Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '200') 'The named LAN setup link serves the page over HTTP'
        $status = curl.exe @common "$namedHttps/device-setup/"
        Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '200') 'The named LAN setup link serves the page over trusted HTTPS'
        $status = curl.exe @common "$namedHttp/kiosk?probe=1"
        $redirectHeaders = Get-Content -LiteralPath $headers -Raw
        Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '301' -and
            $redirectHeaders -match "(?im)^location: $([regex]::Escape("$namedHttps/kiosk?probe=1"))\s*$") 'Named LAN redirects preserve the host, path and query'
        foreach ($denied in '/device-setup', '/device-setup/index.html', '/device-setup/extra', '/DEVICE-SETUP/', '/device-setup/%73ite-ca.crt', '/device-setup/site-ca.mobileconfig') {
            $status = curl.exe @common "$routeHttp$denied"
            Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '301') "HTTP still redirects $denied"
            $status = curl.exe @common "$routeHttps$denied"
            Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '404') "HTTPS app handles $denied without exposing setup files"
        }
        $status = curl.exe @common -X POST "$routeHttps/device-setup/site-ca.crt"
        Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '404') 'HTTPS denies a setup POST'
        $status = curl.exe @common -X POST "$routeHttp/device-setup/site-ca.crt"
        Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '301') 'HTTP redirects a setup POST without disclosing assets'
        $status = curl.exe @common "$routeMock/device-setup/site-ca.crt"
        Assert-True ($LASTEXITCODE -eq 0 -and $status -eq '404') 'The mock form listener never exposes setup'
    } finally {
        if (!$server.HasExited) { Stop-Process -InputObject $server; $server.WaitForExit() }
        $server.Dispose()
    }
}

function Test-DeviceSetup([string]$Executable) {
    $authority = Get-TdsLocalCA $paths.CA
    try {
        $fixtureFingerprint = $authority.GetCertHashString('SHA256')
        $kioskUrl = "$routeHttps/kiosk"
        $setup = Write-TdsDeviceSetup $paths $authority $kioskUrl
        $profilePath = Join-Path $setup 'site-ca.mobileconfig'
        Assert-True (!(Get-TdsItem $profilePath)) 'Device setup creates no Apple profile'
        Write-TdsAtomicText $profilePath 'fixture stale profile'
        $null = Write-TdsDeviceSetup $paths $authority $kioskUrl
        Assert-True (!(Get-TdsItem $profilePath)) 'Device setup removes a stale Apple profile from the run directory'
        $html = Get-Content -LiteralPath (Join-Path $setup 'index.html') -Raw
        Assert-True ($html -match '添加设备' -and $html -match 'Add a device' -and $html.Contains($kioskUrl) -and
            $html -match 'site-ca\.crt' -and $html -notmatch '\.mobileconfig' -and
            $html -match '安装」前.*只包含一张证书.*更多详细信息.*SHA-256 指纹' -and
            $html -match 'Before tapping Install.*only payload.*SHA-256 fingerprint under More Details') `
            'The bilingual setup page links the certificate and kiosk and describes the pre-install iOS checks'
        $fileNames = @(Get-ChildItem -LiteralPath $setup -Force -Name)
        $der = [Security.Cryptography.X509Certificates.X509Certificate2]::new((Join-Path $setup 'site-ca.crt'))
        try {
            Assert-True ($fileNames.Count -eq 2 -and !(Compare-Object $fileNames @('index.html', 'site-ca.crt')) -and
                !$der.HasPrivateKey -and $der.GetCertHashString('SHA256') -ceq $fixtureFingerprint -and
                $html.Contains(($fixtureFingerprint -creplace '(..)(?!$)', '$1 ')) -and $html -cnotmatch 'PRIVATE KEY') `
                'Device setup publishes exactly two public assets and the root fingerprint'
        } finally { $der.Dispose() }
        $net = @(@{ Kind = 'WiFi'; Address = '10.1.2.3' }, @{ Kind = 'DefaultSwitch'; Address = '10.1.2.4' })
        Assert-True ((Get-TdsDeviceSetupHost $net 'lan' 'sample.local') -ceq 'sample.local' -and
            (Get-TdsDeviceSetupHost $net 'switch' 'sample.local') -ceq '10.1.2.4' -and
            (Get-TdsDeviceSetupHost $net 'cable' 'sample.local') -ceq 'sample.local' -and
            (Get-TdsDeviceSetupHost @() '' '') -ceq '127.0.0.1') 'Setup link chooses the LAN name, switch address or loopback without advertising the cable'
    } finally { $authority.Dispose() }
    if (!$Executable) { return }
    if (Get-NetTCPConnection -State Listen -LocalPort @($routePorts.Http, $routePorts.Https, $routePorts.Mock) -ErrorAction SilentlyContinue) {
        throw "The site CA route test requires free loopback ports $RoutePortBase–$($routePorts.Mock)."
    }
    $fixture = $paths.Clone()
    $fixture.Project = Join-Path $root 'caddy-fixture'
    $infra = Join-Path $fixture.Project 'infra/caddy'
    $public = Join-Path $fixture.Project 'apps/service-desk/public'
    $null = New-Item -ItemType Directory -Force -Path $infra, $public
    Copy-Item -LiteralPath (Join-Path $paths.Project 'infra/caddy/service-desk.Caddyfile') -Destination $infra
    Write-TdsAtomicText (Join-Path $public 'index.php') '<?php http_response_code(404); echo "fixture";'
    $ports = $routePorts
    $internalConfig = New-TdsCaddyfile $fixture 'service-desk' $ports @('127.0.0.1')
    $null = Invoke-TdsNative $Executable @('validate', '--config', $internalConfig, '--adapter', 'caddyfile') 2>&1
    $rootCA = Get-TdsLocalCA $paths.CA
    $intermediateCA = [Security.Cryptography.X509Certificates.X509Certificate2]::CreateFromPem(
        [IO.File]::ReadAllText((Join-Path (Split-Path -Parent $paths.CA) 'intermediate.crt')))
    try {
        Assert-True ($rootCA.GetCertHashString('SHA256') -ceq $fixtureFingerprint) 'Caddy provisions its intermediate without rotating the imported root'
        Test-Chain $intermediateCA $rootCA $null $true 'accepts the Caddy-provisioned intermediate under the site CA'
    } finally { $intermediateCA.Dispose(); $rootCA.Dispose() }
    $name = 'fixture-host.local'
    $pem = New-TdsServiceDeskCertificate $paths @('127.0.0.1') $name
    Write-TdsAtomicText $profilePath 'fixture stale profile'
    $config = New-TdsCaddyfile $fixture 'service-desk' $ports @('127.0.0.1') -HostName $name -Certificate $pem -DeviceSetupRoot $setup
    Test-SetupListener $fixture $config $fixtureFingerprint $Executable
    # Exercise the same matcher on loopback without changing any adapter or binding to a LAN address.
    $rendered = (Get-Content -LiteralPath $config -Raw) -replace '(?m)(import device_setup "[^"]+" )[^\r\n]+', '${1}127.0.0.1'
    Write-TdsAtomicText $config $rendered
    Test-SetupListener $fixture $config $fixtureFingerprint $Executable -Cable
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
        $password = Get-FixturePassword
        $wrong = Get-FixturePassword
        try {
            Assert-Denied { & $newCA -BackupPath (Join-Path $paths.Project 'fixture.pfx') -WhatIf } 'outside the repository' 'New-SiteCA refuses a path in the repository'
            & $newCA -BackupPath $backup -WhatIf
            Assert-True (!(Get-TdsItem $backup)) 'New-SiteCA WhatIf writes nothing'
            $short = [securestring]::new()
            try {
                Assert-Denied { Export-TdsSiteBackup $ca $backup $short $short } 'at least 12 characters' 'Backup creation rejects a short password'
            } finally { $short.Dispose() }
            Assert-Denied { Export-TdsSiteBackup $ca $backup $password $wrong } 'do not match' 'Backup requires matching hidden passwords'
            $prompts = [pscustomobject]@{ Count = 0 }
            & {
                function Read-Host($Prompt, [switch]$AsSecureString) {
                    if (!$Prompt -or !$AsSecureString) { throw 'Backup creation must hide each password prompt.' }
                    $prompts.Count++
                    $password.Copy()
                }
                & $newCA -BackupPath $backup
            }
            Assert-True ($prompts.Count -eq 2) 'Backup creation prompts twice with hidden input'
            Assert-Denied { & $newCA -BackupPath $backup -WhatIf } 'already exists' 'New-SiteCA refuses an existing backup'
            Test-BackupEncryption $backup
            $installedCA = Read-TdsSiteBackup $backup $password
            try {
                Assert-True $installedCA.HasPrivateKey 'Protected backup contains the matching site key'
                Assert-True ($installedCA.NotAfter.ToUniversalTime() -eq $installedCA.NotBefore.ToUniversalTime().AddYears(10)) `
                    'The site CA validity is ten years'
                Test-WindowsInstall $installedCA $backup
                Assert-Denied { New-TdsServiceDeskCertificate $paths @('127.0.0.1') 'example.com' } 'cannot issue.*DNS' 'SAN preflight rejects a public DNS name'
                Assert-Denied { New-TdsServiceDeskCertificate $paths @('203.0.113.7') 'sample.local' } 'cannot issue.*IP' 'SAN preflight rejects a public address'
                Test-DeviceSetup $FrankenPhp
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
Write-Information "$script:assertions site CA assertions passed." -InformationAction Continue
