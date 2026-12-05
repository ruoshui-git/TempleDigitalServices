#Requires -Version 7.4
[CmdletBinding()]
param([switch]$WithWslSchema)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot '../lib/TdsDemo.psm1') -DisableNameChecking
Import-Module (Join-Path $PSScriptRoot '../lib/TdsKiosk.psm1') -DisableNameChecking
Import-Module (Join-Path $PSScriptRoot '../lib/TdsKioskUsb.psm1') -DisableNameChecking

$script:assertions = 0
function Assert-Condition([bool]$Condition, [string]$Description) {
    if (!$Condition) { throw "Failed: $Description" }
    $script:assertions++
    Write-Information "Pass: $Description" -InformationAction Continue
}
function Assert-Rejected([scriptblock]$Action, [string]$Message, [string]$Description) {
    $rejected = $false
    try { $null = & $Action }
    catch {
        if ($_.Exception.Message -notlike $Message) { throw }
        $rejected = $true
    }
    Assert-Condition $rejected $Description
}

$disk = @{
    BusType = 'USB'; Path = 'fixture-device-path'; UniqueId = 'fixture-id'; SerialNumber = 'fixture-serial'
    Number = 99; IsBoot = $false; IsSystem = $false; IsReadOnly = $false; IsOffline = $false
    Size = 8GB; PartitionStyle = 'GPT'
}
$volumeId = '\\?\Volume{00000000-0000-0000-0000-000000000001}\'
Assert-TdsKioskUsbDisk $disk @(@{ DriveLetter = [char]0; AccessPaths = @($volumeId) })
Assert-Condition $true 'An identifiable unmounted USB disk passes the target guard'
foreach ($property in 'IsBoot', 'IsSystem', 'IsReadOnly', 'IsOffline') {
    $unsafe = $disk.Clone()
    $unsafe[$property] = $true
    Assert-Rejected { Assert-TdsKioskUsbDisk $unsafe } '*outside the Windows boot and system disks*' "Reject $property disk"
}
$unsafe = $disk.Clone()
$unsafe.BusType = 'SATA'
Assert-Rejected { Assert-TdsKioskUsbDisk $unsafe } '*USB bus type*' 'Reject physical non-USB disk'
Assert-Rejected { Assert-TdsKioskUsbDisk $unsafe -FileBacked } '*file-backed disk*' 'Reject physical disks in VHDX mode'
$unsafe.BusType = 'File Backed Virtual'
Assert-TdsKioskUsbDisk $unsafe -FileBacked
Assert-Condition $true 'An identifiable detached-media VHDX mount passes the target guard'
$unsafe.UniqueId = ''
Assert-Rejected { Assert-TdsKioskUsbDisk $unsafe -FileBacked } '*identifiable*' 'Reject file-backed mode for a disk without identity'
Assert-Rejected { Assert-TdsKioskUsbDisk $disk @(@{ DriveLetter = 'Q'; AccessPaths = @($volumeId) }) } `
    '*mounted Windows volume*' 'Reject a mounted USB with a drive letter'
Assert-Rejected { Assert-TdsKioskUsbDisk $disk @(@{ DriveLetter = [char]0; AccessPaths = @($volumeId, 'Q:\fixture\') }) } `
    '*mounted Windows volume*' 'Reject a mounted USB with a directory access path'
$before = @{ Disk = $disk; Partitions = @() }
Assert-TdsKioskUsbSameDisk $before @{ Disk = $disk.Clone(); Partitions = @() }
Assert-Condition $true 'Unchanged disk identity passes the pre-write recheck'
$replacement = $disk.Clone()
$replacement.UniqueId = 'replacement-id'
Assert-Rejected { Assert-TdsKioskUsbSameDisk $before @{ Disk = $replacement; Partitions = @() } } `
    '*changed after confirmation*' 'Reject a replacement disk at the confirmed number'
Assert-Rejected { Get-TdsKioskUsbSettingsPartition $before 512MB } `
    '*two-partition TDS installer*' 'Reject SettingsOnly on a disk without the installer layout'

$installerParts = @(
    @{ GptType = '{c12a7328-f81f-11d2-ba4b-00a0c93ec93b}'; Size = 4GB },
    @{ GptType = '{ebd0a0a2-b9e5-4433-87c0-68b6b72699c7}'; Size = 512MB; NoDefaultDriveLetter = $false }
)
$usbInstaller = @{ Disk = $disk; Partitions = $installerParts }
$settingsCase = {
    param($target)
    function Get-Volume($Partition) {
        $label = if ($Partition.Size -eq 4GB) { 'TDSINSTALL' } else { 'CIDATA' }
        [pscustomobject]@{ FileSystem = 'FAT32'; FileSystemLabel = $label }
    }
    Get-TdsKioskUsbSettingsPartition $target 256MB
}
$settings = & (Get-Module TdsKioskUsb) $settingsCase $usbInstaller
Assert-Condition ($settings.Size -eq 512MB) 'SettingsOnly accepts a USB installer whose CIDATA allows a default drive letter'
$vhdInstaller = $disk.Clone()
$vhdInstaller.BusType = 'File Backed Virtual'
Assert-Rejected { Get-TdsKioskUsbSettingsPartition @{ Disk = $vhdInstaller; Partitions = $installerParts } 256MB } `
    '*two-partition TDS installer*' 'SettingsOnly still requires NoDefaultDriveLetter on a VHDX installer'

# GPT preparation after Clear-Disk, with the storage cmdlets mocked in module scope.
$gptCase = {
    param($expected, [string]$cleared, [int]$partitions, [string]$after)
    $script:gptCalls = [Collections.Generic.List[string]]::new()
    $script:gptState = @{ Style = $cleared; Partitions = $partitions; After = $after }
    function Get-Disk([string]$UniqueId) {
        if ($UniqueId -cne $expected.UniqueId) { throw 'Unexpected disk lookup.' }
        $current = $expected.Clone()
        $current.PartitionStyle = $script:gptState.Style
        $current.NumberOfPartitions = $script:gptState.Partitions
        [pscustomobject]$current
    }
    function Initialize-Disk($InputObject, $PartitionStyle, [switch]$PassThru) {
        $script:gptCalls.Add("Initialize-Disk:$PartitionStyle")
        if ($script:gptState.Style -cne 'RAW') { throw 'The disk has already been initialized.' }
        $script:gptState.Style = $script:gptState.After
    }
    function Set-Disk($InputObject, $PartitionStyle) {
        $script:gptCalls.Add("Set-Disk:$PartitionStyle")
        $script:gptState.Style = $script:gptState.After
    }
    $result = $null
    $failure = $null
    try { $result = Initialize-TdsKioskUsbGpt $expected } catch { $failure = $_.Exception.Message }
    @{ Calls = @($script:gptCalls); Style = $(if ($result) { $result.PartitionStyle }); Failure = $failure }
}
$usbModule = Get-Module TdsKioskUsb
$gpt = & $usbModule $gptCase $disk 'RAW' 0 'GPT'
Assert-Condition ($gpt.Style -ceq 'GPT' -and ($gpt.Calls -join ',') -ceq 'Initialize-Disk:GPT') 'A RAW disk is initialized as GPT'
$gpt = & $usbModule $gptCase $disk 'MBR' 0 'GPT'
Assert-Condition ($gpt.Style -ceq 'GPT' -and ($gpt.Calls -join ',') -ceq 'Set-Disk:GPT') `
    'A cleared removable disk left as MBR is converted to GPT without Initialize-Disk'
$gpt = & $usbModule $gptCase $disk 'GPT' 0 'GPT'
Assert-Condition ($gpt.Style -ceq 'GPT' -and $gpt.Calls.Count -eq 0) 'A cleared disk already GPT is used as is'
$gpt = & $usbModule $gptCase $disk 'MBR' 1 'GPT'
Assert-Condition ($gpt.Failure -like '*Unexpected partitions remain*' -and $gpt.Calls.Count -eq 0) `
    'Reject conversion when partitions remain after clearing'
$gpt = & $usbModule $gptCase $disk 'MBR' 0 'MBR'
Assert-Condition ($gpt.Failure -like '*changed during initialization*') 'Reject a disk that is still not GPT after conversion'

$lockResult = & (Get-Module TdsKioskUsb) {
    param($fixtureDisk, $fixtureVolume)
    $fixtureDisk.NumberOfPartitions = 1
    function Get-Disk { $fixtureDisk }
    function Get-Partition { @{ AccessPaths = @($fixtureVolume) } }
    function Open-TdsKioskVolumeLock([string]$VolumePath) {
        if ($VolumePath -cne $fixtureVolume) { throw 'Unexpected fixture path.' }
        throw 'A process holds the volume open.'
    }
    try {
        Invoke-TdsKioskUsbWithVolumeLocks $fixtureDisk { throw 'Reached disk mutation.' }
    } catch { $_.Exception.Message }
} $disk.Clone() $volumeId
Assert-Condition ($lockResult -like 'Cannot lock and dismount every volume*A process holds the volume open.*') `
    'A GUID-only volume lock failure aborts before the shared clear and format callback'

$retryCase = {
    param($fixtureDisk, $fixtureVolume, [int]$BusyFailures, [int]$Code)
    $fixtureDisk.NumberOfPartitions = 1
    $script:lockAttempts = 0
    $script:sleeps = 0
    function Get-Disk { $fixtureDisk }
    function Get-Partition { @{ AccessPaths = @($fixtureVolume) } }
    function Start-Sleep { $script:sleeps++ }
    function Open-TdsKioskVolumeLock([string]$VolumePath) {
        $script:lockAttempts++
        if ($script:lockAttempts -le $BusyFailures) { throw [ComponentModel.Win32Exception]::new($Code) }
        [IO.MemoryStream]::new()
    }
    $outcome = try {
        Invoke-TdsKioskUsbWithVolumeLocks $fixtureDisk { param($locks) "locked $($locks.Count)" }
    } catch { $_.Exception.Message }
    @{ Outcome = $outcome; Attempts = $script:lockAttempts; Sleeps = $script:sleeps }
}
$retry = & (Get-Module TdsKioskUsb) $retryCase $disk.Clone() $volumeId 3 32
Assert-Condition ($retry.Outcome -ceq 'locked 1' -and $retry.Attempts -eq 4 -and $retry.Sleeps -eq 3) `
    'A volume briefly held by another process is locked after retries'
$retry = & (Get-Module TdsKioskUsb) $retryCase $disk.Clone() $volumeId 100 5
Assert-Condition ($retry.Outcome -like 'Cannot lock and dismount every volume*' -and $retry.Attempts -eq 20) `
    'A volume that stays in use fails after about ten seconds of retries'
$retry = & (Get-Module TdsKioskUsb) $retryCase $disk.Clone() $volumeId 100 2
Assert-Condition ($retry.Outcome -like 'Cannot lock and dismount every volume*' -and $retry.Attempts -eq 1) `
    'A lock error other than a sharing conflict fails without retrying'

$grub = Get-TdsKioskGrubConfiguration
$entries = [regex]::Matches($grub, '(?ms)^menuentry "(?<name>[^"]+)" \{\n(?<body>.*?)^\}')
Assert-Condition ($grub -match '(?m)^set default=0$' -and $grub -match '(?m)^set timeout=10$' -and
    $entries.Count -eq 2) 'GRUB times out to the first of two entries after ten seconds'
Assert-Condition ($entries[0].Groups['name'].Value -ceq "Boot from this computer's disk" -and
    $entries[0].Groups['body'].Value.Trim() -ceq 'exit 1') 'Default GRUB entry only returns to firmware for the next device'
Assert-Condition ($entries[1].Groups['name'].Value -ceq "Install TDS kiosk - ERASES this computer's disk" -and
    $grub -cmatch '\A[\x00-\x7f]*\z' -and
    $entries[1].Groups['body'].Value -match 'hwe-vmlinuz .*autoinstall tds-kiosk-install' -and
    $entries[1].Groups['body'].Value -match '/casper/hwe-initrd') 'Only the explicit erase entry loads the unattended HWE installer'

$fixture = Join-Path ([IO.Path]::GetTempPath()) "usb-test-$([guid]::NewGuid())"
$fixturePaths = Get-TdsPaths $fixture
Initialize-TdsPrivateRoot $fixturePaths

function New-FixturePassword([string]$Value) {
    $secure = [Security.SecureString]::new()
    foreach ($character in $Value.ToCharArray()) { $secure.AppendChar($character) }
    $secure.MakeReadOnly()
    $secure
}

try {
    $hash = '$6$fixture$' + ('a' * 86)
    $password = New-FixturePassword 'fixture-plaintext'
    $different = New-FixturePassword 'fixture-wrongword'
    try {
        $grubHash = New-TdsKioskGrubHash $password $password
        $parts = $grubHash.Split('.')
        $derived = [Security.Cryptography.Rfc2898DeriveBytes]::Pbkdf2('fixture-plaintext',
            [Convert]::FromHexString($parts[4]), [int]$parts[3], [Security.Cryptography.HashAlgorithmName]::SHA512, 64)
        Assert-Condition ([int]$parts[3] -ge 10000 -and $parts[4].Length -eq 128 -and
            [Convert]::ToHexString($derived) -ceq $parts[5]) 'Windows produces a compatible salted PBKDF2-SHA512 hash'
        Assert-Rejected { New-TdsKioskGrubHash $password $different } '*same GRUB password*' 'Reject mismatched secure prompts'
        foreach ($valid in (' ~' * 4), ('A' * 64)) {
            $candidate = New-FixturePassword $valid
            try {
                Assert-TdsKioskGrubHash (New-TdsKioskGrubHash $candidate $candidate)
                Assert-Condition $true "Accept $($valid.Length) printable ASCII characters"
            } finally { $candidate.Dispose() }
        }
        foreach ($invalid in ('A' * 7), ('A' * 65), "fixture$([char]0xe9)", "fixture`t", "fixture$([char]0x7f)") {
            $candidate = New-FixturePassword $invalid
            try {
                Assert-Rejected { New-TdsKioskGrubHash $candidate $candidate } '*printable ASCII characters*' `
                    'Reject password outside the printable ASCII range or length limits'
            } finally { $candidate.Dispose() }
        }
        Assert-Rejected { Assert-TdsKioskGrubHash 'fixture-plaintext' } '*GRUB PBKDF2-SHA512 hash*' 'Reject plaintext GRUB input'
        Assert-Rejected { Assert-TdsKioskGrubHash ($grubHash -replace '\.100000\.', '.9999.') } `
            '*GRUB PBKDF2-SHA512 hash*' 'Reject a low-cost GRUB hash'
    } finally {
        $password.Dispose()
        $different.Dispose()
    }
    $settings = New-TdsKioskSettings -Platform hardware -HostLink lan -HostName 'fixture-host'
    Assert-Condition ($settings -cmatch '(?m)^TDS_ALLOW_CHMEETINGS=1$' -and
        $settings -cnotmatch '(?m)^TDS_CHMEETINGS_ORIGIN=') 'The stick settings default to allowing ChMeetings'
    $disabled = New-TdsKioskSettings -Platform hardware -HostLink lan -HostName 'fixture-host' -NoChMeetings
    Assert-Condition ($disabled -ceq ($settings.Replace('TDS_ALLOW_CHMEETINGS=1', 'TDS_ALLOW_CHMEETINGS=0'))) `
        'The stick opt-out changes only the ChMeetings switch'
    $caPath = Join-Path $fixture 'fixture-root.crt'
    $privatePath = Join-Path $fixture 'fixture-private.pem'
    $certificate = New-TdsSiteCertificate
    try {
        [IO.File]::WriteAllText($caPath, $certificate.ExportCertificatePem())
        $fingerprint = $certificate.GetCertHashString('SHA256')
        $key = [Security.Cryptography.X509Certificates.ECDsaCertificateExtensions]::GetECDsaPrivateKey($certificate)
        try { [IO.File]::WriteAllText($privatePath, $key.ExportECPrivateKeyPem()) }
        finally { $key.Dispose() }
    } finally { $certificate.Dispose() }
    $material = Get-TdsKioskPublicMaterial -CertificatePath $caPath -MaintenanceHash $hash
    Assert-Rejected { Get-TdsKioskPublicMaterial -CertificatePath $caPath -MaintenanceHash 'fixture-plaintext' } `
        '*SHA-512 crypt hash*' 'Reject a plaintext maintenance password as stick input'

    $whatIfTarget = Join-Path $fixture 'm10/usb/fixture.vhdx'
    $messages = @(& (Join-Path $PSScriptRoot '../New-KioskUsb.ps1') -VhdPath $whatIfTarget -DataRoot $fixture `
        -HostName fixture-host -NoChMeetings -ChMeetingsOrigin 'ignored-fixture' -WhatIf 3>&1)
    $warnings = @($messages | Where-Object { $_ -is [System.Management.Automation.WarningRecord] })
    Assert-Condition ($warnings.Count -eq 1 -and $warnings[0].Message -clike '*allows every ChMeetings page*' -and
        $warnings[0].Message -clike '*-NoChMeetings blocks ChMeetings*') `
        'The stick builder accepts the deprecated origin with the opt-out and emits one notice'
    Assert-Condition (!(Test-Path -LiteralPath (Split-Path -Parent $whatIfTarget))) 'WhatIf creates neither a VHDX nor staging'
    & (Join-Path $PSScriptRoot '../New-KioskUsb.ps1') -CreateGrubKey -DataRoot $fixture -WhatIf
    Assert-Condition (!(Test-Path -LiteralPath (Join-Path $fixture 'kiosk'))) 'GRUB key WhatIf creates no private files or directories'
    $builder = Join-Path $PSScriptRoot '../New-KioskUsb.ps1'
    $keyDirectory = Join-Path $fixture 'kiosk'
    $null = New-Item -ItemType Directory -Path $keyDirectory
    $keyFile = Join-Path $keyDirectory 'grub.key'
    Assert-Rejected { & $builder -CreateGrubKey -ReplaceGrubKey -DataRoot $fixture -Confirm:$false } `
        '*no existing grub.key*' 'Reject replace when the key is absent'
    [IO.File]::WriteAllText($keyFile, $grubHash)
    Assert-Rejected { & $builder -CreateGrubKey -DataRoot $fixture } '*already exists*' `
        'Reject implicit replacement of an existing key'
    & $builder -CreateGrubKey -ReplaceGrubKey -DataRoot $fixture -WhatIf
    Assert-Condition ([IO.File]::ReadAllText($keyFile) -ceq $grubHash) 'Replace with WhatIf preserves the existing key'
    & {
        function Read-Host { New-FixturePassword 'short' }
        Assert-Rejected { & $builder -CreateGrubKey -ReplaceGrubKey -DataRoot $fixture -Confirm:$false } `
            '*printable ASCII characters*' 'Reject an invalid replacement password before writing'
    }
    Assert-Condition ([IO.File]::ReadAllText($keyFile) -ceq $grubHash) 'A rejected replacement preserves the existing key'
    & {
        function Read-Host { New-FixturePassword 'fixture-replacement' }
        & $builder -CreateGrubKey -ReplaceGrubKey -DataRoot $fixture -Confirm:$false
    }
    $replacementHash = [IO.File]::ReadAllText($keyFile).Trim()
    Assert-TdsKioskGrubHash $replacementHash
    Assert-Condition ($replacementHash -cne $grubHash -and @(Get-ChildItem -LiteralPath $keyDirectory -Force).Count -eq 1) `
        'Explicit replacement saves a new compatible private key and removes staging'

    $deb = Join-Path $fixture 'fixture-network.deb'
    [IO.File]::WriteAllText($deb, 'Fixture dependency package')
    $snaps = Join-Path $fixture 'snap-bundle'
    $null = New-Item -ItemType Directory -Path $snaps
    [IO.File]::WriteAllText((Join-Path $snaps 'chromium.snap'), 'Fixture snap')
    $assets = Get-TdsKioskUsbAssetLock
    $inputs = @{
        Settings = $settings; Material = $material; GuestFiles = Get-TdsKioskGuestFiles
        Debs = @($deb); SnapBundle = $snaps
        GrubHash = $grubHash
        MediaManifestSha256 = $assets.ubuntuInstaller.mediaManifestSha256
    }
    Assert-Rejected { New-TdsKioskUsbSeed -Directory (Join-Path $fixture 'orphan') @inputs } `
        '*matching assertion*' 'Reject an orphan snap'
    [IO.File]::WriteAllText((Join-Path $snaps 'chromium.assert'), 'Fixture assertion')
    $unexpected = Join-Path $snaps 'private.key'
    Copy-Item -LiteralPath $privatePath -Destination $unexpected
    Assert-Rejected { New-TdsKioskUsbSeed -Directory (Join-Path $fixture 'extra') @inputs } `
        '*only regular .snap and .assert files*' 'Reject unrelated files in the snap bundle'
    Remove-Item -LiteralPath $unexpected
    $seed = Join-Path $fixture 'seed'
    New-TdsKioskUsbSeed -Directory $seed @inputs

    $seedEntries = @(Get-ChildItem -LiteralPath $seed -Recurse -File | ForEach-Object {
        [IO.Path]::GetRelativePath($seed, $_.FullName).Replace('\', '/')
    })
    $expected = @('meta-data', 'user-data', 'tds/kiosk.conf', 'tds/demo-root.crt',
        'tds/grub.key', 'tds/manifest.sha256', 'tds/debs/fixture-network.deb',
        'tds/snaps/chromium.snap', 'tds/snaps/chromium.assert')
    Assert-Condition ($seedEntries.Count -eq $expected.Count -and !(Compare-Object $expected $seedEntries -CaseSensitive)) `
        'CIDATA stages exactly the contract paths and selected packages'
    $stagedCA = Get-TdsLocalCA (Join-Path $seed 'tds/demo-root.crt')
    try {
        Assert-Condition ((Test-TdsSiteCA $stagedCA) -and !$stagedCA.HasPrivateKey -and
            $stagedCA.GetCertHashString('SHA256') -ceq $fingerprint) 'CIDATA carries the original public site CA'
    } finally { $stagedCA.Dispose() }
    $userData = Join-Path $seed 'user-data'
    $yaml = [IO.File]::ReadAllText($userData)
    $cloud = ($yaml -split "`n", 2)[1] | ConvertFrom-Json -AsHashtable
    $install = $cloud.autoinstall
    Assert-Condition ($install.version -eq 1 -and $install.kernel.package -ceq 'linux-generic-hwe-24.04' -and
        !$install['refresh-installer'].update -and !$install.ssh['install-server'] -and !$install.drivers.install -and
        $install.apt.fallback -ceq 'offline-install') 'Autoinstall selects HWE with offline fallback, refresh, drivers and SSH disabled'
    $seedHash = (Get-FileHash -LiteralPath (Join-Path $seed 'tds/manifest.sha256')).Hash.ToLowerInvariant()
    Assert-Condition ($install['early-commands'][0][2] -ceq 'preflight' -and
        $install['early-commands'][0][3] -ceq $seedHash -and
        $install.storage.layout.match.path -ceq '/dev/tds-preflight-required') 'The seed pins the payload and disarms storage until preflight'
    $maintenance = @($cloud.write_files | Where-Object path -eq '/run/tds-kiosk-install/maintenance.hash')
    Assert-Condition ($maintenance.Count -eq 1 -and $maintenance[0].permissions -ceq '0600' -and
        [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($maintenance[0].content)).Trim() -ceq $hash) `
        'Only the SHA-512 crypt maintenance hash is staged, with root-only permissions in the live system'
    $text = @($seedEntries | ForEach-Object { [IO.File]::ReadAllText((Join-Path $seed $_)) }) +
        @($cloud.write_files | ForEach-Object { [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($_.content)) })
    Assert-Condition (($text -join "`n") -cnotmatch 'BEGIN (?:RSA |EC )?PRIVATE KEY|fixture-plaintext' -and
        !$install['user-data'].users.Count) 'CIDATA and its decoded files omit the private key and plaintext credentials'
    $grubKey = Join-Path $seed 'tds/grub.key'
    $fileHash = (Get-FileHash -LiteralPath $grubKey).Hash.ToLowerInvariant()
    Assert-Condition ([IO.File]::ReadAllText($grubKey).Trim() -ceq $grubHash -and
        "$fileHash  grub.key" -cin [IO.File]::ReadAllLines((Join-Path $seed 'tds/manifest.sha256'))) `
        'CIDATA carries the GRUB hash in a verified payload file'
    $metadata = [IO.File]::ReadAllText((Join-Path $seed 'meta-data'))
    $encodedHash = [Convert]::ToBase64String([Text.Encoding]::ASCII.GetBytes($grubHash + "`n"))
    $cloudText = $yaml + $metadata + ($cloud.write_files | ForEach-Object {
        [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($_.content))
    } | Join-String)
    Assert-Condition (!$cloudText.Contains($grubHash) -and !$cloudText.Contains($encodedHash)) `
        'The seed configuration and decoded write files omit the raw and encoded GRUB hash'
    $guestProvision = $cloud.write_files | Where-Object path -eq '/run/tds-kiosk-install/guest/usr/local/sbin/tds-kiosk-provision'
    $guestUnit = $cloud.write_files | Where-Object path -eq '/run/tds-kiosk-install/guest/etc/systemd/system/tds-kiosk-provision.service'
    Assert-Condition ($guestProvision.permissions -ceq '0755' -and $guestUnit.permissions -ceq '0644') `
        'Trusted guest executables and units have their installed modes'
    $guestBrowser = $cloud.write_files | Where-Object path -ceq '/run/tds-kiosk-install/guest/usr/local/libexec/tds_kiosk_browser.py'
    Assert-Condition ($guestBrowser.owner -ceq 'root:root' -and $guestBrowser.permissions -ceq '0644') `
        'The installer stages the root-owned Chromium recovery module'
    Assert-Condition (!($cloud.write_files.path -match 'veyon|servicedesk-public\.pem|/guest/etc/(modules-load|sysctl)\.d/')) `
        'The hardware seed omits the retired helper and conntrack overrides'

    if ($WithWslSchema) {
        $schema = Get-TdsKioskUsbAssetFile $assets.subiquitySchema $fixture
        $installDir = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../../../infra/kiosk/install'))
        $linuxRunner = Join-Path $fixture 'linux-check.sh'
        [IO.File]::WriteAllText($linuxRunner, (@'
set -eu
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
export TDS_KIOSK_SEED=$(wslpath -a "$2")
if [[ $1 == schema ]]; then
    cloud-init schema -c "$TDS_KIOSK_SEED"
else
    export TDS_SUBIQUITY_SCHEMA=$(wslpath -a "$3")
    python3 -B -m unittest discover -s "$(wslpath -a "$4")" -p test_install.py -v
fi
'@ -replace "\r\n", "`n"))
        $runner = (& wsl.exe -d Ubuntu -- wslpath -a $linuxRunner.Replace('\', '/')).Trim()
        & wsl.exe -d Ubuntu -- /bin/bash $runner schema $userData.Replace('\', '/')
        Assert-Condition (!$LASTEXITCODE) 'Ubuntu cloud-init schema accepts the rendered seed'
        & wsl.exe -d Ubuntu -- /bin/bash $runner installer $userData.Replace('\', '/') $schema.Replace('\', '/') $installDir.Replace('\', '/')
        Assert-Condition (!$LASTEXITCODE) 'Python installer selection, payload, offline and Subiquity schema suite passes'
    }
} finally {
    Assert-TdsNoReparsePoints $fixture
    if ((Get-TdsFinalPath $fixture) -cne $fixture -or (Split-Path -Leaf $fixture) -notmatch '^usb-test-[0-9a-f-]{36}$') {
        throw 'Refusing to clean up outside the private USB test fixture.'
    }
    Remove-Item -LiteralPath $fixture -Recurse -Force
}
Write-Information "$script:assertions Windows USB assertions passed." -InformationAction Continue
