[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
$windows = Split-Path -Parent $PSScriptRoot
$module = Import-Module (Join-Path $windows 'lib/TdsWindowsKiosk.psm1') -Force -PassThru -DisableNameChecking
# Use the independent host CA encoder to generate the inputs for the 5.1-compatible reader.
. (Join-Path $windows 'lib/site-ca.ps1')
$script:checks = 0

function Assert-Check([bool]$Condition, [string]$Description) {
    if (!$Condition) { throw "Failed: $Description" }
    $script:checks++
    Write-Host "Pass: $Description"
}

function Assert-Rejected([scriptblock]$Action, [string]$Message, [string]$Description) {
    $caught = $false
    try { $null = & $Action }
    catch {
        if ($_.Exception.Message -notlike $Message) { throw }
        $caught = $true
    }
    Assert-Check $caught $Description
}

function New-TestCertificate([string]$Subject, [byte[]]$Subtrees, [bool]$IsCA) {
    $key = [Security.Cryptography.ECDsa]::Create([Security.Cryptography.ECCurve+NamedCurves]::nistP256)
    try {
        $request = [Security.Cryptography.X509Certificates.CertificateRequest]::new($Subject, $key, 'SHA256')
        $request.CertificateExtensions.Add(
            [Security.Cryptography.X509Certificates.X509BasicConstraintsExtension]::new($IsCA, $IsCA, [int]$IsCA, $true))
        if ($Subtrees) {
            $request.CertificateExtensions.Add(
                [Security.Cryptography.X509Certificates.X509Extension]::new('2.5.29.30', $Subtrees, $false))
        }
        $request.CreateSelfSigned([DateTimeOffset]::Now.AddHours(-1), [DateTimeOffset]::Now.AddDays(1))
    } finally { $key.Dispose() }
}

$endpoint = Resolve-TdsWindowsKioskEndpoint -HostName 'temple-host'
Assert-Check ($endpoint.KioskUrl -ceq 'https://temple-host.local:8111/kiosk') 'Host label constructs the Service Desk URL'
Assert-Check ($endpoint.SetupUrl -ceq 'http://temple-host.local:8110/device-setup/site-ca.crt') 'Setup uses the preceding port'
Assert-Check ($endpoint.MockFilter -ceq 'https://.temple-host.local:8112') 'Mock filter matches the exact host on the next port'
$override = Resolve-TdsWindowsKioskEndpoint -HostName 'temple-host' -KioskUrl 'https://other-host.local:9443/kiosk'
Assert-Check ($override.SetupUrl -ceq 'http://other-host.local:9442/device-setup/site-ca.crt' -and
    $override.ServiceFilter -ceq 'https://.other-host.local:9443' -and $override.MockFilter -ceq 'https://.other-host.local:9444') 'KioskUrl overrides both origins and the setup endpoint'
$implicitPort = Resolve-TdsWindowsKioskEndpoint -KioskUrl 'https://other-host.local/kiosk'
Assert-Check ($implicitPort.MockFilter -ceq 'https://.other-host.local:444') 'Absent HTTPS port defaults to 443'
$underSubdirectory = Resolve-TdsWindowsKioskEndpoint -KioskUrl 'https://other-host.local:9443/desk/kiosk'
Assert-Check ($underSubdirectory.KioskUrl -ceq 'https://other-host.local:9443/desk/kiosk' -and
    $underSubdirectory.ServiceFilter -ceq 'https://.other-host.local:9443') 'Override may name a kiosk path below the same origin'
foreach ($invalid in 'Temple-Host', 'temple-host.local', '-temple', 'temple-', 'temple_host', ('x' * 64)) {
    Assert-Rejected { Resolve-TdsWindowsKioskEndpoint -HostName $invalid } '*lowercase DNS label*' "Reject host label $invalid"
}
Assert-Rejected { Resolve-TdsWindowsKioskEndpoint } '*HostName or KioskUrl*' 'Reject a missing endpoint'
foreach ($invalid in @(
    'http://temple-host.local:8111/kiosk', 'https://temple-host.local:8111/other',
    'https://temple-host.local:8111/kiosk?foo=bar', 'https://temple-host.local:8111/kiosk#bar',
    'https://user@temple-host.local:8111/kiosk', 'https://temple-host.local:8111/../kiosk',
    'https://temple-host.local:1/kiosk', 'https://temple-host.local:65535/kiosk'
)) {
    Assert-Rejected { Resolve-TdsWindowsKioskEndpoint -KioskUrl $invalid } '*kiosk*' "Reject URL $invalid"
}
$fictionalFingerprint = 'AB' * 32
Assert-Check ((ConvertTo-TdsKioskFingerprint ((@('ab') * 32) -join ': ')) -ceq $fictionalFingerprint) 'Normalize separated hex'
Assert-Check ((ConvertTo-TdsKioskFingerprint $fictionalFingerprint) -ceq $fictionalFingerprint) 'Accept bare hex'
foreach ($invalid in 'ab', ('AG' * 32), ('AB' * 33)) {
    Assert-Rejected { ConvertTo-TdsKioskFingerprint $invalid } '*64-hex*' 'Reject malformed fingerprint'
}

$fixture = Join-Path ([IO.Path]::GetTempPath()) "tds-windows-kiosk-test-$([guid]::NewGuid())"
$null = [IO.Directory]::CreateDirectory($fixture)
$certPath = Join-Path $fixture 'site-ca.crt'
$compiled = Join-Path $fixture 'TdsKioskShell.exe'
try {
    $certificate = New-TdsSiteCertificate
    try {
        [IO.File]::WriteAllBytes($certPath, $certificate.RawData)
        $fingerprint = Get-TdsKioskSha256 $certificate.RawData
        $verified = Read-TdsWindowsSiteCA $certificate.RawData $fingerprint
        try { Assert-Check ($verified.Thumbprint -ceq $certificate.Thumbprint) 'Recognize the valid DER host site CA' }
        finally { $verified.Dispose() }
        $pem = [Text.Encoding]::ASCII.GetBytes($certificate.ExportCertificatePem())
        $verified = Read-TdsWindowsSiteCA $pem $fingerprint
        try { Assert-Check ($verified.Thumbprint -ceq $certificate.Thumbprint) 'Verify the same fingerprint for a PEM certificate' }
        finally { $verified.Dispose() }
        Assert-Rejected { Read-TdsWindowsSiteCA $certificate.RawData $fictionalFingerprint } '*does not match*' 'Reject a different fingerprint before trust'
        $notCertificate = [byte[]]@(1, 2, 3)
        Assert-Rejected { Read-TdsWindowsSiteCA $notCertificate (Get-TdsKioskSha256 $notCertificate) } '*' 'Reject non-certificate data with a matching hash'
        $names = (Get-TdsSiteNameConstraints).RawData
        $incorrectNames = [byte[]]$names.Clone()
        $incorrectNames[10] = 0x78
        foreach ($case in @(
            @{ Subject = 'CN=Other CA'; Names = $names; IsCA = $true; Detail = 'wrong subject' }
            @{ Subject = $certificate.Subject; Names = $incorrectNames; IsCA = $true; Detail = 'wrong constraints' }
            @{ Subject = $certificate.Subject; Names = $null; IsCA = $true; Detail = 'missing constraints' }
            @{ Subject = $certificate.Subject; Names = $names; IsCA = $false; Detail = 'leaf certificate' }
        )) {
            $other = New-TestCertificate $case.Subject $case.Names $case.IsCA
            try {
                $action = { Read-TdsWindowsSiteCA $other.RawData (Get-TdsKioskSha256 $other.RawData) }
                Assert-Rejected $action '*constrained TDS Site CA*' "Reject $($case.Detail) with a matching fingerprint"
            } finally { $other.Dispose() }
        }
    } finally { $certificate.Dispose() }

    $root = Join-Path $fixture 'program'
    $inputs = @{ Root = $root; Endpoint = $endpoint; Fingerprint = $fictionalFingerprint; ComputerName = 'fixture-kiosk' }
    $plan = New-TdsWindowsKioskPlan @inputs -NeverSleep
    Assert-Check ($plan.Shell -ceq (Join-Path $root 'TdsKioskShell.exe') -and
        $plan.Config -ceq (Join-Path $root 'kiosk.json')) 'Plan names the expected shell and config files'
    Assert-Check (($plan.Winlogon.Keys -join ',') -ceq 'DefaultUserName,DefaultDomainName,DefaultPassword,ForceAutoLogon,AutoAdminLogon' -and
        $plan.Winlogon.DefaultUserName -ceq 'tdskiosk' -and $plan.Winlogon.DefaultPassword -ceq '' -and
        $plan.Winlogon.DefaultDomainName -ceq 'fixture-kiosk' -and $plan.Winlogon.AutoAdminLogon -eq 1 -and
        $plan.Winlogon.ForceAutoLogon -eq 1) 'Plan sets exactly the five machine sign-in values'
    $policies = $plan.UserSettings['Software\Microsoft\Windows\CurrentVersion\Policies\System']
    Assert-Check ($policies.DisableTaskMgr -eq 1 -and $policies.DisableLockWorkstation -eq 1 -and
        $policies.DisableChangePassword -eq 1 -and $policies.Count -eq 3) 'Task Manager, locking and password change settings target the user hive'
    $shell = $plan.UserSettings['SOFTWARE\Microsoft\Windows NT\CurrentVersion\Winlogon'].Shell
    Assert-Check ($shell -ceq ('"{0}"' -f $plan.Shell)) 'Kiosk shell value is quoted and scoped to the user hive'
    Assert-Check ($plan.UserSettings['Software\Microsoft\Windows\CurrentVersion\PushNotifications'].ToastEnabled -eq 0) 'Suppress toast notifications in the user hive'
    Assert-Check (@($plan.Steps | Where-Object { $_ -like '*clear the hotkey-enabled bit*' }).Count -eq 3) 'Plan disables the three accessibility shortcuts'
    Assert-Check (@($plan.Steps | Where-Object { $_ -like '*SID*s Root store*' }).Count -eq 1) 'Plan targets a single SID Root store'
    Assert-Check ($plan.NeverSleep -and !(New-TdsWindowsKioskPlan @inputs).NeverSleep) 'AC power changes require NeverSleep'
    Assert-Check ($plan.Policy.IncognitoModeAvailability -eq 1 -and $plan.Policy.BrowserGuestModeEnabled -eq 0 -and
        $plan.Policy.BrowserAddPersonEnabled -eq 0) 'Chrome uses a persistent normal profile'
    Assert-Check ($plan.Policy.DefaultPopupsSetting -eq 2 -and $plan.Policy.DeveloperToolsAvailability -eq 2 -and
        $plan.Policy.DownloadRestrictions -eq 3 -and $plan.Policy.AllowFileSelectionDialogs -eq 0 -and
        $plan.Policy.PrintingEnabled -eq 0 -and $plan.Policy.AutofillAddressEnabled -eq 0 -and
        $plan.Policy.AutofillCreditCardEnabled -eq 0) 'Block pop-ups, tools, downloads, dialogs, printing and autofill'
    Assert-Check (($plan.Policy.URLBlocklist -join ',') -ceq '*' -and ($plan.Policy.ExtensionInstallBlocklist -join ',') -ceq '*' -and
        ($plan.Policy.URLAllowlist -join ',') -ceq 'https://.temple-host.local:8111,https://.temple-host.local:8112,https://chmeetings.com') 'Plan has exactly the approved default URL filters'
    Assert-Check (($plan.Policy.CookiesSessionOnlyForUrls -join ',') -ceq 'https://[*.]chmeetings.com') 'ChMeetings cookies are session-only'
    $withoutForms = New-TdsWindowsKioskPlan @inputs -NoChMeetings
    Assert-Check ($withoutForms.Policy.URLAllowlist.Count -eq 2 -and !$withoutForms.Policy.Contains('CookiesSessionOnlyForUrls')) 'NoChMeetings omits both ChMeetings settings'
    $omitted = @(Get-TdsManagedOnlyChromePolicies)
    Assert-Check (($omitted -join ',') -ceq 'NewTabPageLocation,DefaultSearchProviderEnabled,RestoreOnStartup') 'List the three audited managed-only policies'
    foreach ($policy in $omitted) {
        Assert-Check (!$plan.Policy.Contains($policy) -and !$withoutForms.Policy.Contains($policy)) "Never write $policy"
    }
    $removal = New-TdsWindowsKioskPlan -Root $root -Remove -ManagedInstall $true
    Assert-Check (($removal.Steps -join ' ') -match 'Sign out only the recorded tdskiosk SID.*restore.*Winlogon.*AC timeouts.*Keep machine-wide Google Chrome') 'Managed removal signs out only the kiosk and restores saved settings'
    $absent = New-TdsWindowsKioskPlan -Root $root -Remove
    Assert-Check ($absent.Steps[0] -like '*No recorded*' -and !(Test-Path -LiteralPath $root)) 'Planning removal of an absent kiosk changes nothing'
    $wrongAccount = { Assert-TdsWindowsKioskAccount @{ Description = 'Another account'; PrincipalSource = 'Local' } }
    Assert-Rejected $wrongAccount '*not the dedicated local account*' 'Reject an account without the dedicated description'
    $wrongSid = {
        Assert-TdsWindowsKioskAccount @{ Description = 'Temple Digital Services kiosk'; PrincipalSource = 'Local'; SID = @{ Value = 'fixture-other' } } 'fixture-recorded'
    }
    Assert-Rejected $wrongSid '*not the dedicated local account*' 'Reject a SID differing from the recorded installation'

    # Compile the native declarations without calling any Win32 method.
    & $module { Initialize-TdsWindowsKioskNative }
    Assert-Check ([bool]('TempleDigitalServices.KioskNative' -as [type])) 'Compile the native declarations without performing operations'
    Build-TdsWindowsKioskShell (Join-Path $windows 'kiosk/TdsKioskShell.cs') $compiled
    Assert-Check ([IO.File]::Exists($compiled)) 'Compile the Windows application with Windows PowerShell 5.1'

    $legacyCheck = @'
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
Add-Type -AssemblyName System.Windows.Forms
$path = [Text.Encoding]::Unicode.GetString([Convert]::FromBase64String('__FIXTURE__'))
$assembly = [Reflection.Assembly]::Load([IO.File]::ReadAllBytes($path))
$block = $assembly.GetType('TempleDigitalServices.KioskKeys').GetMethod('Block')
$denied = @(
    'Ctrl+T','Ctrl+N','Ctrl+Shift+N','Ctrl+Shift+T','Ctrl+H','Ctrl+J','Ctrl+D','Ctrl+Shift+D','Ctrl+U',
    'Ctrl+O','Ctrl+S','Ctrl+P','Ctrl+Shift+P','Ctrl+Shift+A','Ctrl+Shift+B','Ctrl+Shift+M','Ctrl+Shift+O',
    'Ctrl+Shift+Delete','Ctrl+Shift+I','Ctrl+Shift+J','Ctrl+Shift+C','F1','F10','F12','Shift+F10','Apps',
    'Alt+Left','Alt+Right','Alt+Home','Alt+F','Alt+E','LWin','RWin','Win+L','Win+R','Win+Tab','Alt+Tab',
    'Alt+Shift+Tab','Alt+Escape','Ctrl+Escape','Alt+F4','Alt+Space','Ctrl+Shift+Escape'
)
$allowed = @(
    'Ctrl+D1','Ctrl+D2','Ctrl+D3','Ctrl+D4','Ctrl+D5','Ctrl+D6','Ctrl+D7','Ctrl+D8','Ctrl+D9',
    'Ctrl+Tab','Ctrl+Shift+Tab','Ctrl+PageUp','Ctrl+PageDown','Ctrl+W','Ctrl+Shift+W','Ctrl+F4',
    'F5','Ctrl+R','Ctrl+Shift+R','Ctrl+Oemplus','Ctrl+Shift+Oemplus','Ctrl+Add','Ctrl+OemMinus',
    'Ctrl+Subtract','Ctrl+D0','Ctrl+F','Ctrl+G','Ctrl+A','Ctrl+C','Ctrl+V','Ctrl+X','Ctrl+Z','Ctrl+Y',
    'Ctrl+Shift+Z','Ctrl+Alt+Delete','T','Escape'
)
foreach ($shortcut in $denied + $allowed) {
    $parts = $shortcut.Split('+')
    $key = [Windows.Forms.Keys]$parts[-1]
    $argsForKey = @($key, ('Ctrl' -in $parts), ('Shift' -in $parts), ('Alt' -in $parts), ('Win' -in $parts))
    if ($block.Invoke($null, $argsForKey) -ne ($shortcut -in $denied)) { throw "Wrong key disposition: $shortcut" }
    "Pass: Key $shortcut"
}
'@
    $legacy = Join-Path $env:SystemRoot 'System32/WindowsPowerShell/v1.0/powershell.exe'
    $path64 = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($compiled))
    $command = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($legacyCheck.Replace('__FIXTURE__', $path64)))
    $keyOutput = & $legacy -NoProfile -NonInteractive -EncodedCommand $command
    if ($LASTEXITCODE -ne 0) { throw 'The Windows PowerShell shortcut tests failed.' }
    $keyResults = @($keyOutput | Where-Object { $_ -like 'Pass: Key *' })
    foreach ($result in $keyResults) { Assert-Check $true $result.Substring(6) }
    Assert-Check ($keyResults.Count -eq 80) 'All blocked and kept key combinations were checked without installing a hook'

    $installer = Join-Path $windows 'Install-TdsWindowsKiosk.ps1'
    $liveRoot = Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'TempleDigitalServices/kiosk'
    $rootExisted = [IO.Directory]::Exists($liveRoot)
    $accountBefore = @(Get-LocalUser | ForEach-Object { $_.SID.Value } | Sort-Object) -join ','
    $snapshot = { param($Names) Get-TdsKioskWinlogonSnapshot $Names }
    $winlogonBefore = [Management.Automation.PSSerializer]::Serialize((& $module $snapshot $plan.Winlogon.Keys))
    $whatIf = & $installer -HostName 'temple-host' -Fingerprint $fingerprint -CertificatePath $certPath -NeverSleep -WhatIf 6>&1
    Assert-Check (($whatIf -join ' ') -like '*HKU\<tdskiosk SID>*AC sleep and display timeouts*') 'WhatIf includes user policies and optional power settings'
    $legacyWhatIf = @'
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$values = [Text.Encoding]::Unicode.GetString([Convert]::FromBase64String('__VALUES__')) -split "\x00"
& $values[0] -HostName 'temple-host' -Fingerprint $values[1] -CertificatePath $values[2] -NeverSleep -WhatIf 6>&1 |
    ForEach-Object { $_.ToString() }
'@
    $values = $installer, $fingerprint, $certPath -join [char]0
    $values64 = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($values))
    $command = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($legacyWhatIf.Replace('__VALUES__', $values64)))
    $legacyOutput = & $legacy -NoProfile -NonInteractive -EncodedCommand $command
    Assert-Check ($LASTEXITCODE -eq 0 -and ($legacyOutput -join ' ') -like '*Configure the Windows kiosk*tdskiosk on this PC*') 'Windows PowerShell 5.1 WhatIf validates the certificate and calls ShouldProcess'
    $accountAfter = @(Get-LocalUser | ForEach-Object { $_.SID.Value } | Sort-Object) -join ','
    $module = Get-Module TdsWindowsKiosk
    $winlogonAfter = [Management.Automation.PSSerializer]::Serialize((& $module $snapshot $plan.Winlogon.Keys))
    Assert-Check ($rootExisted -eq [IO.Directory]::Exists($liveRoot) -and $accountBefore -ceq $accountAfter -and
        $winlogonBefore -ceq $winlogonAfter) 'WhatIf leaves the program directory, account list and Winlogon unchanged'
    Write-Host 'Windows PowerShell 5.1 install WhatIf output:'
    $legacyOutput | ForEach-Object { Write-Host $_ }
} finally {
    foreach ($file in $certPath, $compiled) { [IO.File]::Delete($file) }
    [IO.Directory]::Delete($fixture)
}

Write-Host "$script:checks Windows kiosk checks passed."
