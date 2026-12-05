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
    Assert-Check (($plan.Winlogon.Keys -join ',') -ceq 'AutoLogonCount,DefaultUserName,DefaultDomainName,DefaultPassword,ForceAutoLogon,AutoAdminLogon' -and
        $plan.Winlogon.DefaultUserName -ceq 'tdskiosk' -and $plan.Winlogon.DefaultPassword -ceq '' -and
        $plan.Winlogon.DefaultDomainName -ceq 'fixture-kiosk' -and $plan.Winlogon.AutoAdminLogon -eq 1 -and
        $plan.Winlogon.ForceAutoLogon -eq 1 -and $null -eq $plan.Winlogon.AutoLogonCount) 'Plan sets the five machine sign-in values and deletes the count'
    $countPlan = New-TdsWindowsKioskPlan @inputs -HasAutoLogonCount $true
    Assert-Check (@($countPlan.Steps | Where-Object { $_ -like 'Found a Winlogon AutoLogonCount*' }).Count -eq 1) 'Plan reports a detected existing countdown'
    & $module {
        $registry = [pscustomobject]@{ Data = @{ AutoLogonCount = @{ Value = 3; Kind = 'DWord' }; AutoLogonSID = 'fixture-sid'; AutoLogonChecked = 1 } }
        $registry | Add-Member ScriptMethod DeleteValue { param($Name, $Unused) $this.Data.Remove($Name) }
        $registry | Add-Member ScriptMethod SetValue { param($Name, $Value, $Kind) $this.Data[$Name] = @{ Value = $Value; Kind = $Kind.ToString() } }
        $live = @{ AutoLogonCount = $registry.Data.AutoLogonCount; AutoAdminLogon = @{ Value = '1'; Kind = 'String' } }
        $state = @{ Winlogon = @{ AutoAdminLogon = @{ Value = '0'; Kind = 'String' } } }
        $names = @('AutoLogonCount', 'AutoAdminLogon')
        Save-TdsKioskOriginalWinlogon $state $names $live
        Save-TdsKioskOriginalWinlogon $state $names @{ AutoLogonCount = @{ Value = 1; Kind = 'DWord' } }
        Write-TdsKioskRegistryValues $registry ([ordered]@{ AutoLogonCount = $null; AutoAdminLogon = '1' })
        Assert-Check (!$registry.Data.ContainsKey('AutoLogonCount') -and $registry.Data.AutoLogonSID -eq 'fixture-sid' -and
            $registry.Data.AutoLogonChecked -eq 1) 'Setup deletes the count and preserves Windows sign-in metadata'
        Restore-TdsKioskRegistryValues $registry $state.WinlogonNames $state.Winlogon
        Assert-Check ($registry.Data.AutoLogonCount.Value -eq 3 -and $registry.Data.AutoLogonCount.Kind -eq 'DWord' -and
            $registry.Data.AutoAdminLogon.Value -eq '0') 'Legacy state upgrade captures the count once and restores its original value and type'
        Restore-TdsKioskRegistryValues $registry $names @{ AutoAdminLogon = @{ Value = '0'; Kind = 'String' } }
        Assert-Check (!$registry.Data.ContainsKey('AutoLogonCount')) 'Removal leaves an originally absent count absent'
    }

    & $module {
        $admin = [Security.Principal.SecurityIdentifier]::new('S-1-5-32-544')
        $users = [Security.Principal.SecurityIdentifier]::new('S-1-5-32-545')
        $directoryAcl = [Security.AccessControl.DirectorySecurity]::new()
        $directoryAcl.SetOwner($admin)
        $read = [Security.AccessControl.FileSystemAccessRule]::new($users, 'ReadAndExecute', 'ContainerInherit, ObjectInherit', 'None', 'Allow')
        $directoryAcl.AddAccessRule($read)
        Assert-TdsKioskAcl $directoryAcl $false $true
        Assert-Check $true 'Accept an administrators-owned read-only public directory ACL'
        foreach ($inheritance in 'ContainerInherit', 'ObjectInherit') {
            $rule = [Security.AccessControl.FileSystemAccessRule]::new($users, 'Modify', $inheritance, 'InheritOnly', 'Allow')
            $directoryAcl.AddAccessRule($rule)
            Assert-Rejected { Assert-TdsKioskAcl $directoryAcl $false $true } '*unsafe permissions*' "Reject InheritOnly Modify reaching $inheritance descendants"
            $directoryAcl.RemoveAccessRuleSpecific($rule)
        }
        $fileAcl = [Security.AccessControl.FileSecurity]::new()
        $fileAcl.SetOwner($admin)
        $fileAcl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($users, 'ReadAndExecute', 'Allow'))
        Assert-TdsKioskAcl $fileAcl $false $false
        Assert-Check $true 'Accept an administrators-owned file with Users read and execute'
        $fileAcl.SetOwner($users)
        Assert-Rejected { Assert-TdsKioskAcl $fileAcl $false $false } '*unexpected owner*' 'Reject a kiosk file owned by Users'
        $fileAcl.SetOwner($admin)
        $fileAcl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($users, 'TakeOwnership', 'Allow'))
        Assert-Rejected { Assert-TdsKioskAcl $fileAcl $false $false } '*unsafe permissions*' 'Reject an installed file granting Users ownership rights'
    }

    & $module {
        $live = @{ Enabled = $true; AutoAdminLogon = '1'; Profile = 'old'; Files = 'old'; Power = 1800 }
        $stageFailure = {
            Invoke-TdsKioskUpdate $live -Stage { throw 'compiler failed' } -Capture { throw 'capture must not run' } -Apply {
                throw 'apply must not run'
            } -Rollback { throw 'rollback must not run' }
        }
        Assert-Rejected $stageFailure 'compiler failed' 'Compilation failure stops before changing a live kiosk'
        Assert-Check ($live.Enabled -and $live.AutoAdminLogon -eq '1') 'Compiler failure leaves the working kiosk enabled'
        $capture = { param($data) $data.Before = $data.Clone() }
        $rollback = {
            param($data)
            foreach ($key in $data.Before.Keys) { $data[$key] = $data.Before[$key] }
        }
        foreach ($failure in 'certificate store', 'file ACL') {
            $exercise = {
                Invoke-TdsKioskUpdate $live -Stage {} -Capture $capture -Apply {
                    param($data)
                    $data.Enabled = $false
                    $data.AutoAdminLogon = '0'
                    $data.Profile = 'new'
                    $data.Files = 'new'
                    $data.Power = 0
                    throw $failure
                } -Rollback $rollback
            }
            Assert-Rejected $exercise $failure "Return $failure failure after rolling back"
            Assert-Check ($live.Enabled -and $live.AutoAdminLogon -eq '1' -and $live.Profile -eq 'old' -and
                $live.Files -eq 'old' -and $live.Power -eq 1800 -and $live.CanClear) "Restore the captured kiosk after $failure failure"
        }
        $failedRestore = {
            Invoke-TdsKioskUpdate $live -Stage {} -Capture $capture -Apply { throw 'apply failed' } -Rollback { throw 'restore failed' }
        }
        Assert-Rejected $failedRestore '*apply failed*restore failed*' 'Report both apply and rollback failures'
        Assert-Check (!$live.CanClear) 'Retain recovery records when rollback fails'
    }

    & $module {
        $before = @{
            AccountTouched = $true; AccountExisted = $true; AccountEnabled = $true
            Winlogon = @{ AutoAdminLogon = @{ Value = '1' }; DefaultUserName = @{ Value = 'tdskiosk' } }
        }
        foreach ($failure in 'AC timeouts', 'profile hive') {
            $signIn = @{ Enabled = $false; Autologon = $false }
            $steps = @(
                @{ Name = 'profile hive'; RequiredForSignin = $true; Action = {
                    if ($failure -eq 'profile hive') { throw 'The hive is still loaded' }
                }}
                @{ Name = 'AC timeouts'; Action = {
                    if ($failure -eq 'AC timeouts') { throw 'Power scheme could not be written' }
                }}
            )
            $rollback = {
                Invoke-TdsKioskRollbackSteps $steps -StagePath 'fixture recovery' -RestoreSignin {
                    param($ready)
                    Restore-TdsKioskSignin $before $ready -Enable { $signIn.Enabled = $true } -RestoreWinlogon {
                        if (!$signIn.Enabled) { throw 'Autologon was restored before enabling the account' }
                        $signIn.Autologon = $true
                    } -Pause { $signIn.Autologon = $false } -Disable { $signIn.Enabled = $false }
                }
            }
            Assert-Rejected $rollback "*could not restore $failure*" "Report failed rollback of $failure"
            if ($failure -eq 'AC timeouts') {
                Assert-Check ($signIn.Enabled -and $signIn.Autologon) 'Power restore failure keeps the prior working sign-in'
            } else {
                Assert-Check (!$signIn.Enabled -and !$signIn.Autologon) 'Loaded hive leaves the kiosk disabled and automatic sign-in off'
            }
        }
        $signIn = @{ Enabled = $false; Autologon = $false }
        $winlogonFailure = {
            Restore-TdsKioskSignin $before $true -Enable { $signIn.Enabled = $true } -RestoreWinlogon {
                $signIn.Autologon = $true
                throw 'Winlogon restore failed'
            } -Pause { $signIn.Autologon = $false } -Disable {
                if ($signIn.Autologon) { throw 'Disabled account with autologon still on' }
                $signIn.Enabled = $false
            }
        }
        Assert-Rejected $winlogonFailure 'Winlogon restore failed' 'Report a partially failed Winlogon restore'
        Assert-Check (!$signIn.Enabled -and !$signIn.Autologon) 'Turn autologon off before disabling after a failed Winlogon restore'

        $before.PasswordChangePending = $true
        $before.Winlogon.DefaultPassword = @{ Value = 'fictional old password'; Kind = 'String' }
        $signIn.Enabled = $true
        $signIn.Autologon = $true
        $notice = Restore-TdsKioskSignin $before $true -Enable { throw 'Must not re-enable the account' } -RestoreWinlogon {
            throw 'Must not restore stale credentials'
        } -Pause { $signIn.Autologon = $false } -Disable {
            if ($signIn.Autologon) { throw 'Autologon must be paused first' }
            $signIn.Enabled = $false
        } 3>&1
        Assert-Check (!$signIn.Enabled -and !$signIn.Autologon -and "$notice" -like '*Rerun setup*') 'Password change intent leaves a staff-usable state and explains how to retry'
    }

    & $module {
        $localAccount = @{ Name = 'tdskiosk'; PrincipalSource = 'Local'; SID = @{ Value = 'fixture-sid' } }
        $intent = @{ AccountTouched = $true; AccountExisted = $false }
        $member = @{ Elevated = $false }
        function Get-LocalGroup { @{ SID = @{ Value = 'fixture-administrators' } } }
        function Get-LocalGroupMember {
            param($SID)
            if ($member.Elevated) { @{ SID = $localAccount.SID } }
        }
        Assert-TdsKioskRecoveryAccount $localAccount $intent
        Assert-Check $true 'Accept a standard kiosk account left before New-LocalUser writes its description'
        Assert-Rejected { Assert-TdsWindowsKioskAccount $localAccount } '*not the dedicated local account*' 'Ordinary setup requires the dedicated account description'
        Assert-Rejected { Assert-TdsKioskRecoveryAccount $localAccount @{ AccountTouched = $true; AccountExisted = $true } } '*not the dedicated local account*' 'An existing account needs its description during recovery'
        $member.Elevated = $true
        Assert-Rejected { Assert-TdsKioskRecoveryAccount $localAccount $intent } '*belongs to a group*' 'Recovery refuses privileged accounts even with unfinished creation intent'
    }

    & $module {
        param($fixturePath)
        $stage = Join-Path $fixturePath 'update'
        $journal = Join-Path $stage 'journal.clixml'
        $previous = Join-Path $stage 'previous.exe'
        try {
            $null = [IO.Directory]::CreateDirectory($stage)
            $mount = 'TdsKioskSetup-' + ('a' * 32)
            $snapshot = @{
                Journal = $journal; Version = 2; HiveMount = $mount
                Winlogon = @{ DefaultPassword = @{ Value = 'fictional password'; Kind = 'String' } }
            }
            Save-TdsKioskPasswordBackup $snapshot $stage
            Set-TdsKioskUpdateIntent $snapshot @('AccountTouched', 'ProfileTouched')
            $saved = Import-Clixml -LiteralPath $journal
            Assert-Check ($saved.HiveMount -ceq $mount -and !$saved.Winlogon.ContainsKey('DefaultPassword')) 'Persist the mount before loading and keep passwords out of the journal'
            Assert-Check ((Read-TdsKioskPasswordBackup $stage).Value -ceq 'fictional password') 'Read the separate encrypted Winlogon backup when rollback needs it'
            $mounted = @{ Name = $mount; Unloads = 0 }
            $isLoaded = { param($name) $mounted.Name -ceq $name }
            $unload = { param($name) $mounted.Name = ''; $mounted.Unloads++ }
            Dismount-TdsKioskRecordedHive $saved.HiveMount @(1) $isLoaded $unload
            Assert-Check ($mounted.Unloads -eq 0) 'Keep the recorded hive mounted while a kiosk session exists'
            Resume-TdsKioskUpdate $stage {
                param($recovery)
                Dismount-TdsKioskRecordedHive $recovery.HiveMount @() $isLoaded $unload
                if ($mounted.Name) { throw 'Recovery reached profile work before unloading the stranded setup hive' }
            }
            Assert-Check ($mounted.Unloads -eq 1) 'Recovery unloads the recorded setup hive before profile work'
            Assert-Rejected { Dismount-TdsKioskRecordedHive 'S-1-5-21-fixture' @() $isLoaded $unload } '*mount is invalid*' 'Recovery cannot unload a normal user SID hive'

            foreach ($remove in $false, $true) {
                $null = [IO.Directory]::CreateDirectory($stage)
                [IO.File]::WriteAllText($previous, 'previous shell')
                $snapshot = @{ Journal = $journal; Version = 2; AccountEnabled = $true; FilesTouched = $true }
                Set-TdsKioskUpdateIntent $snapshot @('WinlogonTouched', 'AccountTouched')
                $result = [Collections.Generic.List[string]]::new()
                $recover = {
                    Resume-TdsKioskUpdate $stage {
                        param($saved)
                        if (!$saved.AccountTouched -or !$saved.WinlogonTouched -or !$saved.AccountEnabled -or !$saved.FilesTouched) {
                            throw 'The persisted update lacks the account, sign-in or program-file intent'
                        }
                        if ([IO.File]::ReadAllText($previous) -ne 'previous shell') { throw 'The saved shell is unavailable' }
                        $result.Add('rollback')
                    }
                }
                Invoke-TdsKioskOperation $remove -Repair $recover -Install { $result.Add('install') } -Uninstall { $result.Add('remove') }
                $expected = if ($remove) { 'rollback,remove' } else { 'rollback,install' }
                Assert-Check (($result -join ',') -ceq $expected -and ![IO.Directory]::Exists($stage)) "Recover interrupted publication before $($result[1])"
            }
            $null = [IO.Directory]::CreateDirectory($stage)
            $snapshot = @{ Journal = $journal; Version = 2 }
            Set-TdsKioskUpdateIntent $snapshot 'AccountTouched'
            Assert-Rejected { Resume-TdsKioskUpdate $stage { throw 'hive busy' } } 'hive busy' 'Interrupted rollback leaves its journal available after a failure'
            Assert-Check ([IO.File]::Exists($journal)) 'A failed recovery leaves the journal for the next invocation'
            Resume-TdsKioskUpdate $stage {}
            Assert-Check (![IO.Directory]::Exists($stage)) 'A subsequent invocation can finish the interrupted rollback'

            $null = [IO.Directory]::CreateDirectory($stage)
            Set-TdsKioskUpdateIntent $snapshot 'Complete'
            Resume-TdsKioskUpdate $stage { throw 'A committed update must not roll back' }
            Assert-Check (![IO.Directory]::Exists($stage)) 'Interrupted cleanup after commit discards backups without rolling back'

            $null = [IO.Directory]::CreateDirectory($stage)
            [IO.File]::WriteAllText((Join-Path $stage 'pending-config.json'), '{}')
            Resume-TdsKioskUpdate $stage { throw 'Staging alone must not roll back' }
            Assert-Check (![IO.Directory]::Exists($stage)) 'Interrupted staging before the journal removes incomplete staged files'

            $null = [IO.Directory]::CreateDirectory($stage)
            $pending = Join-Path $stage 'pending-shell.exe'
            $snapshot = @{ Journal = $journal; Version = 2 }
            Invoke-TdsKioskUpdate $snapshot -Stage { [IO.File]::WriteAllText($pending, 'fixture shell') } -Capture {
                param($data)
                Copy-TdsKioskBackup $pending $previous
                Save-TdsKioskUpdateJournal $data
            } -Apply {
                param($data)
                $onDisk = Import-Clixml -LiteralPath $journal
                Assert-Check (!$onDisk.Complete -and ([IO.File]::ReadAllText($previous) -eq 'fixture shell')) 'Flushed backup and recovery record precede apply'
                Sync-TdsKioskFile $pending
            } -Rollback { throw 'The fixture should commit' }
            Assert-Check ((Import-Clixml -LiteralPath $journal).Complete) 'Publish Complete after the apply flush returns'
        } finally {
            if ([IO.Directory]::Exists($stage)) { Clear-TdsKioskUpdateStage $stage }
        }
    } $fixture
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
$ownerType = $assembly.GetType('TempleDigitalServices.ChromeProfile')
$owns = $ownerType.GetMethod('OwnsProfile')
$profile = 'C:\Fictional Profile\kiosk'
foreach ($case in @(
    @{ Text = 'chrome.exe --user-data-dir="C:\Fictional Profile\kiosk" --kiosk'; Expected = $true; Detail = 'browser profile owner' },
    @{ Text = 'chrome.exe --user-data-dir="c:\fictional profile\KIOSK"'; Expected = $true; Detail = 'case-insensitive Windows path' },
    @{ Text = 'chrome.exe --user-data-dir="C:\Fictional Profile\.\temporary\..\kiosk\\"'; Expected = $true; Detail = 'canonicalize dot segments and trailing separator' },
    @{ Text = 'chrome.exe --user-data-dir="C:\Fictional Profile\kiosk" --type=renderer'; Expected = $false; Detail = 'renderer with the same profile' },
    @{ Text = 'chrome.exe --user-data-dir="C:\Fictional Profile\kiosk-other"'; Expected = $false; Detail = 'other similarly named profile' },
    @{ Text = 'chrome.exe -- --user-data-dir="C:\Fictional Profile\kiosk"'; Expected = $false; Detail = 'argument after switch terminator' }
)) {
    if ($owns.Invoke($null, @($case.Text, $profile)) -ne $case.Expected) { throw "Incorrect profile match: $($case.Detail)" }
    "Pass: Supervisor $($case.Detail)"
}
$script:opened = 0
$script:launches = 0
$open = [Func[int, Diagnostics.Process]]{ param($procId) $script:opened = $procId; return $null }
$launch = [Func[Diagnostics.Process]]{ $script:launches++; return $null }
$select = $ownerType.GetMethod('OpenOrLaunch')
$null = $select.Invoke($null, @(42, $open, $launch))
if ($script:opened -ne 42 -or $script:launches) { throw 'Existing owner should be adopted without launching Chrome' }
"Pass: Supervisor adopts an existing owner without launch"
$null = $select.Invoke($null, @($null, $open, $launch))
if ($script:launches -ne 1) { throw 'An absent owner should launch Chrome once' }
"Pass: Supervisor launches only when the owner is absent"
$restart = [Activator]::CreateInstance($assembly.GetType('TempleDigitalServices.ChromeRestartDelay'))
$delays = @(1..7 | ForEach-Object { $restart.AfterExit([TimeSpan]::Zero) }) -join ','
if ($delays -ne '1000,2000,4000,8000,16000,16000,16000' -or
    $restart.AfterExit([TimeSpan]::FromSeconds(30)) -ne 1000 -or $restart.AfterExit([TimeSpan]::Zero) -ne 1000) {
    throw 'Incorrect Chrome restart backoff'
}
"Pass: Supervisor bounds the backoff and resets it after a stable run"
$identity = $ownerType.GetMethod('IsObservedBrowser')
$observed = [DateTime]::UtcNow
foreach ($case in @(
    @{ Args = @('chrome', 7, 7, $observed.AddSeconds(-5), $observed); Result = $true; Detail = 'accept the browser observed before the WMI query' },
    @{ Args = @('chrome', 7, 7, $observed.AddSeconds(1), $observed); Result = $false; Detail = 'reject a reused PID started after the query' },
    @{ Args = @('chrome', 8, 7, $observed.AddSeconds(-5), $observed); Result = $false; Detail = 'reject a process in another session' },
    @{ Args = @('explorer', 7, 7, $observed.AddSeconds(-5), $observed); Result = $false; Detail = 'reject a process that is no longer Chrome' }
)) {
    if ($identity.Invoke($null, $case.Args) -ne $case.Result) { throw "Incorrect owner validation: $($case.Detail)" }
    "Pass: Supervisor $($case.Detail)"
}
$settingsReader = $assembly.GetType('TempleDigitalServices.KioskSettings').GetMethod('ReadMatching')
$settingsPath = Join-Path (Split-Path -Parent $path) 'fixture-kiosk.json'
$settingsArguments = [string[]]@($settingsPath, $path)
try {
    $settings = @{ KioskUrl = 'https://temple-host.local:8111/kiosk'; ChromePath = 'fixture-chrome.exe' }
    [IO.File]::WriteAllText($settingsPath, ($settings | ConvertTo-Json))
    if ($settingsReader.Invoke($null, $settingsArguments)) { throw 'Old config unexpectedly matched the new shell' }
    'Pass: Supervisor reject legacy config after publishing only the new shell'
    $settings.ShellSha256 = 'AB' * 32
    [IO.File]::WriteAllText($settingsPath, ($settings | ConvertTo-Json))
    if ($settingsReader.Invoke($null, $settingsArguments)) { throw 'Mismatched config unexpectedly matched the new shell' }
    'Pass: Supervisor reject a config for a different shell'
    $settings.ShellSha256 = (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash
    [IO.File]::WriteAllText($settingsPath, ($settings | ConvertTo-Json))
    if (!$settingsReader.Invoke($null, $settingsArguments)) { throw 'The compiled shell did not match its config' }
    'Pass: Supervisor accept config from the same update'
} finally { [IO.File]::Delete($settingsPath) }
'@
    $legacy = Join-Path $env:SystemRoot 'System32/WindowsPowerShell/v1.0/powershell.exe'
    $path64 = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($compiled))
    $command = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($legacyCheck.Replace('__FIXTURE__', $path64)))
    $keyOutput = & $legacy -NoProfile -NonInteractive -EncodedCommand $command
    if ($LASTEXITCODE -ne 0) { throw 'The Windows PowerShell shortcut tests failed.' }
    $keyResults = @($keyOutput | Where-Object { $_ -like 'Pass: Key *' })
    foreach ($result in $keyResults) { Assert-Check $true $result.Substring(6) }
    Assert-Check ($keyResults.Count -eq 80) 'All blocked and kept key combinations were checked without installing a hook'
    $supervisorResults = @($keyOutput | Where-Object { $_ -like 'Pass: Supervisor *' })
    foreach ($result in $supervisorResults) { Assert-Check $true $result.Substring(6) }
    Assert-Check ($supervisorResults.Count -eq 16) 'All supervisor cases ran without starting a browser or the shell'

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
