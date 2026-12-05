#Requires -Version 7.4
[CmdletBinding()]
param([ValidateRange(1024, 65535)][int]$ProbePort = 8350)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$scripts = Split-Path -Parent $PSScriptRoot
$modulePath = Join-Path $scripts 'lib/TdsDemo.psm1'
$module = Import-Module $modulePath -Force -DisableNameChecking -PassThru
$temp = [IO.Path]::GetFullPath([IO.Path]::GetTempPath())
$name = "tds safety 演示 $([guid]::NewGuid())"
$root = Join-Path $temp $name

function Assert-True($Condition, [string]$Message) {
    if (!$Condition) { throw $Message }
    Write-Host "PASS $Message"
}

function Assert-Denied([scriptblock]$Action, [string]$Pattern, [string]$Message) {
    try { & $Action | Out-Null } catch {
        if ($_.Exception.Message -notmatch $Pattern) { throw }
        Write-Host "PASS $Message"
        return
    }
    throw "Expected denial: $Message"
}

& $module {
    param($allow, $deny)
    Set-Item function:script:Assert-True -Value $allow
    Set-Item function:script:Assert-Denied -Value $deny
} ${function:Assert-True} ${function:Assert-Denied}

try {
    $paths = Get-TdsPaths $root
    Initialize-TdsPrivateRoot $paths
    Assert-TdsPrivateAcl $root -Root
    New-Item -ItemType Directory -Path $paths.Data, $paths.Caddy, $paths.Run, $paths.Logs | Out-Null
    $sd = Assert-TdsDataDirectory $paths 'service-desk' -Initialize
    $cc = Assert-TdsDataDirectory $paths 'check-collect' -Initialize
    $pidFile = Join-Path $paths.Run 'service-desk.pid.json'
    $ccMarker = Join-Path $cc '.tds-demo-data'
    $sdMarker = Join-Path $sd '.tds-demo-data'
    $original = Get-Content -LiteralPath $ccMarker -Raw

    Assert-Denied { Get-TdsPaths "$root\" } 'canonical' 'trailing separator rejected'
    Assert-Denied { Get-TdsPaths ($root.ToUpperInvariant()) } 'on-disk' 'case variant rejected'
    Assert-Denied { Get-TdsPaths '\\localhost\c$\tds' } 'canonical' 'UNC rejected'
    Assert-Denied { & "$scripts/Reset-DemoData.ps1" -DataRoot $root -App service-desk -AppDataPath $cc } 'AppDataPath' 'other app override rejected'
    Assert-Denied { & "$scripts/Reset-DemoData.ps1" -DataRoot $root -App service-desk -AppDataPath $paths.Data } 'AppDataPath' 'parent data override rejected'

    Add-Type -Name TestNativePath -Namespace Tds -MemberDefinition @'
        [System.Runtime.InteropServices.DllImport("kernel32.dll",
            CharSet = System.Runtime.InteropServices.CharSet.Unicode)]
        public static extern uint GetShortPathName(string path, System.Text.StringBuilder result, uint capacity);
'@
    $shortPath = [Text.StringBuilder]::new(32768)
    $length = [Tds.TestNativePath]::GetShortPathName($root, $shortPath, $shortPath.Capacity)
    $alias = if ($length -gt 0) { $shortPath.ToString() }
    if ($alias -and $alias -ne $root) {
        Assert-Denied { Get-TdsPaths $alias } 'canonical|on-disk' '8.3 alias rejected'
    } else { Write-Host 'SKIP 8.3 aliases are unavailable on this volume.' }

    $junction = Join-Path $root 'junction'
    New-Item -ItemType Junction -Path $junction -Target $cc | Out-Null
    try {
        Assert-Denied { Get-TdsPaths $junction } 'reparse point' 'junction rejected as data root'
        Assert-Denied { Assert-TdsNoReparsePoints (Join-Path $junction 'child') } 'reparse point' 'junction ancestor rejected'
        Assert-Denied { Get-TdsLocalCA (Join-Path $junction 'root.crt') } 'reparse point' 'CA reparse ancestor rejected'
    } finally { [IO.Directory]::Delete($junction) }

    $storage = Join-Path $sd 'storage'
    New-Item -ItemType Directory -Path $storage | Out-Null
    $nested = Join-Path $storage 'nested'
    New-Item -ItemType Junction -Path $nested -Target $cc | Out-Null
    try {
        Assert-Denied { & "$scripts/Reset-DemoData.ps1" -DataRoot $root } 'containing a reparse point' 'reset rejects a junction inside storage'
    } finally { [IO.Directory]::Delete($nested) }
    $symlink = Join-Path $paths.Caddy 'linked-root.crt'
    try { New-Item -ItemType SymbolicLink -Path $symlink -Target $sdMarker | Out-Null }
    catch { Write-Host 'SKIP symbolic link creation is unavailable.' }
    if (Get-TdsItem $symlink) {
        Assert-Denied { Get-TdsLocalCA $symlink } 'reparse point' 'CA file symlink rejected'
        [IO.File]::Delete($symlink)
    }

    Write-TdsAtomicText $pidFile 'malformed'
    Write-TdsAtomicText $ccMarker (Get-Content -LiteralPath $sdMarker -Raw)
    Assert-Denied {
        & "$scripts/Reset-DemoData.ps1" -DataRoot $root -App service-desk
    } 'marker belongs to another app' 'reset checks both app markers before attempting stop'
    Write-TdsAtomicText $ccMarker (@{ app = 'check-collect'; root_id = 'different-root' } | ConvertTo-Json)
    Assert-Denied { Assert-TdsDataDirectory $paths 'check-collect' } 'marker belongs' 'copied runtime marker rejected'
    Write-TdsAtomicText $ccMarker $original
    $envFile = Join-Path $sd '.env'
    $externalLinks = Join-Path $sd 'external-links-reset.json'
    Write-TdsAtomicText $externalLinks '[]'
    Assert-Denied {
        & "$scripts/Reset-DemoData.ps1" -DataRoot $root -App service-desk
    } 'external links backup.*still present' 'reset refuses to overwrite a retained external-links backup'
    Assert-True ((Get-Content -LiteralPath $externalLinks -Raw).Trim() -ceq '[]') 'retained external-links backup is intact'
    Remove-Item -LiteralPath $externalLinks
    foreach ($case in @(
        @{ Text = 'TDS_DEMO_PASSWORD=fictional'; Present = $false },
        @{ Text = '# TDS_CHMEETINGS_URL=fictional'; Present = $false },
        @{ Text = 'TDS_CHMEETINGS_URL="" # empty'; Present = $false },
        @{ Text = 'TDS_CHMEETINGS_URL=fictional'; Present = $true },
        @{ Text = 'export TDS_CHMEETINGS_URL = "fictional"'; Present = $true }
    )) {
        Write-TdsAtomicText $envFile $case.Text
        Assert-True ((Test-TdsRetiredExternalLinkSetting $envFile) -eq $case.Present) 'retired-link detection returns only whether a setting is present'
    }
    Write-TdsAtomicText $envFile 'TDS_DEMO_PASSWORD="fictional"'
    Assert-TdsPrivateAcl $envFile
    $acl = Get-Acl -LiteralPath $envFile
    $world = [Security.Principal.SecurityIdentifier]::new('S-1-1-0')
    $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($world, 'Read', 'Allow'))
    Set-Acl -LiteralPath $envFile -AclObject $acl
    Assert-Denied { Assert-TdsPrivateAcl $envFile } 'unsafe ACL' 'broad secret-file ACL rejected'
    Remove-Item -LiteralPath $envFile

    $archiveSource = Join-Path $root 'archive-source'
    New-Item -ItemType Directory -Path $archiveSource | Out-Null
    $payload = Join-Path $archiveSource 'test.dll'
    Write-TdsAtomicText $payload 'original payload'
    $archive = Join-Path $root 'test-runtime.zip'
    [IO.Compression.ZipFile]::CreateFromDirectory($archiveSource, $archive)
    $runtime = $paths.Clone()
    $runtime.BinaryDir = Join-Path $root 'extracted'
    Install-TdsRuntimeArchive $runtime $archive
    Install-TdsRuntimeArchive $runtime $archive
    Assert-True (Test-Path -LiteralPath (Join-Path $runtime.BinaryDir 'test.dll')) 'pinned ZIP extraction and reuse verified'
    Write-TdsAtomicText (Join-Path $runtime.BinaryDir 'test.dll') 'modified payload'
    Assert-Denied { Install-TdsRuntimeArchive $runtime $archive } 'differs from the pinned ZIP' 'altered runtime file rejected on reinstall'
    Write-TdsAtomicText (Join-Path $runtime.BinaryDir 'test.dll') 'original payload'
    Write-TdsAtomicText (Join-Path $runtime.BinaryDir 'extra.dll') 'unexpected payload'
    Assert-Denied { Install-TdsRuntimeArchive $runtime $archive } 'Unexpected entry' 'extra runtime DLL rejected on reinstall'

    Assert-Denied { Stop-TdsServers $paths } 'Keeping' 'malformed PID record aborts stop'
    Assert-True (Test-Path -LiteralPath $pidFile) 'ambiguous PID record retained'
    $lock = [IO.File]::Open($pidFile, 'Open', 'ReadWrite', 'None')
    try { Assert-Denied { Stop-TdsServers $paths } 'Keeping' 'unreadable PID record aborts stop' }
    finally { $lock.Dispose() }
    Write-TdsAtomicText $pidFile (@{ id = [int]::MaxValue; started = 1; image = $paths.FrankenPhp } | ConvertTo-Json)
    Stop-TdsServers $paths
    Assert-True (!(Test-Path -LiteralPath $pidFile)) 'conclusively absent PID record removed'

    & $module {
        param($p, $file)
        function Get-TdsProcessById { throw [UnauthorizedAccessException]::new('mock access denied') }
        Write-TdsAtomicText $file (@{ id = 123; started = 1; image = $p.FrankenPhp } | ConvertTo-Json)
        Assert-Denied { Stop-TdsServers $p } 'mock access denied' 'process inspection denial aborts stop'
        Assert-True (Test-Path -LiteralPath $file) 'access-denied PID record retained'
        Remove-Item -LiteralPath $file
    } $paths $pidFile

    & $module {
        param($p, $file, $port)
        function Start-Process {
            # Launch a real loopback listener, then make atomic PID publication fail.
            $options = [Diagnostics.ProcessStartInfo]::new((Get-Command node.exe).Source)
            $options.ArgumentList.Add('-e')
            $options.ArgumentList.Add("require('node:net').createServer().listen($port, '127.0.0.1')")
            $child = [Diagnostics.Process]::Start($options)
            try {
                $watch = [Diagnostics.Stopwatch]::StartNew()
                do {
                    if ($child.HasExited) { throw 'Probe listener did not start.' }
                    try {
                        $socket = [Net.Sockets.TcpClient]::new('127.0.0.1', $port)
                        $socket.Dispose()
                        return $child
                    } catch [Net.Sockets.SocketException] { Start-Sleep -Milliseconds 50 }
                } while ($watch.Elapsed.TotalSeconds -lt 5)
                throw 'Probe listener timed out.'
            } catch {
                if (!$child.HasExited) { $child.Kill(); $child.WaitForExit() }
                $child.Dispose()
                throw
            }
        }
        Assert-True (!(Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue)) 'PID failure test port initially free'
        New-Item -ItemType Directory -Path $file | Out-Null
        Assert-Denied { Start-TdsServer $p 'service-desk' 'unused' @{} } 'Move' 'PID publication failure is terminating'
        Assert-True (!(Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue)) 'failed PID publication leaves no listener'
        [IO.Directory]::Delete($file)
    } $paths $pidFile $ProbePort

    & $module {
        param($p)
        # Every firewall operation below resolves to an in-memory replacement.
        $script:fixture = @{ Rules = @{}; Added = 0; Removed = 0 }
        function script:Assert-TdsFirewallAdministrator {}
        function script:Get-NetFirewallRule($Name, $Group) {
            $fixture.Rules.Values | Where-Object { $_.Name -eq $Name -or ($Group -and $_.Group -eq $Group) }
        }
        filter script:Get-NetFirewallAddressFilter { $_ }
        filter script:Get-NetFirewallPortFilter { $_ }
        filter script:Get-NetFirewallInterfaceFilter { $_ }
        filter script:Get-NetFirewallApplicationFilter { $_ }
        filter script:Remove-NetFirewallRule { $fixture.Rules.Remove($_.Name); $fixture.Removed++ }
        function script:New-NetFirewallRule($Name, $DisplayName, $Group, $InterfaceAlias, $LocalAddress, $RemoteAddress,
            $LocalPort, $Protocol, $Program, $Direction, $Action, $Enabled, $Profile) {
            $fixture.Rules[$Name] = $PSBoundParameters
            $fixture.Added++
        }
        $network = @(
            [pscustomobject]@{ Kind = 'WiFi'; Index = 1; Interface = 'Wi-Fi'; Address = '192.0.2.2'; PrefixLength = 24; Profile = 'Private' }
            [pscustomobject]@{ Kind = 'WiFi'; Index = 2; Interface = 'Wi-Fi 2'; Address = '198.51.100.3'; PrefixLength = 24; Profile = 'Private,Domain' }
            [pscustomobject]@{ Kind = 'DefaultSwitch'; Index = 3; Interface = 'vEthernet (Default Switch)'; Address = '203.0.113.4'; PrefixLength = 26 }
        )
        $ports = Get-TdsPorts 8350
        Assert-True ((Get-TdsPorts 8110)['service-desk'].Mock -eq 8112) 'default mock listener uses the reserved static port'
        Assert-True ($ports['service-desk'].Mock -eq 8352) 'mock listener follows alternate port base'
        $rendered = Get-Content -Raw (New-TdsCaddyfile $p 'service-desk' $ports['service-desk'] @('127.0.0.1', '203.0.113.4'))
        Assert-True ($rendered.Contains('https://127.0.0.1:8352, https://203.0.113.4:8352') -and
            $rendered.Contains("frame-ancestors https://127.0.0.1:8351 https://203.0.113.4:8351")) 'Windows Caddy renders the isolated mock and its exact kiosk ancestor origins'
        $rendered = Get-Content -Raw (New-TdsCaddyfile $p 'check-collect' $ports['check-collect'] @('127.0.0.1', '198.51.100.3'))
        Assert-True ($rendered.Contains('https://127.0.0.1:8361, https://198.51.100.3:8361') -and
            $rendered.Contains('http://127.0.0.1:8360, http://198.51.100.3:8360') -and
            [regex]::Matches($rendered, 'import member_body_limits').Count -eq 2 -and
            $rendered.Contains('import bounded_body 1MiB') -and $rendered.Contains('import bounded_body 9MiB')) 'Windows Caddy renders member body limits for both listeners'
        $rules = @(Get-TdsFirewallPlan $p $network $ports 8350)
        Assert-True (@($rules | Where-Object { 8352 -notin $_.LocalPort }).Count -eq 0) 'mock port follows existing scoped firewall rules'
        Assert-True (($rules.Profile -join ';') -eq 'Private;Private,Domain;Public') 'firewall profiles follow D-014'
        Assert-True ($rules[2].RemoteAddress -eq '203.0.113.0/26' -and $rules[2].LocalAddress -eq '203.0.113.4') 'Public rule has host and subnet scopes'
        $ccPorts = $ports['check-collect']
        $member = Get-TdsMemberEnvironment $network $ccPorts '198.51.100.3'
        Assert-True ($member.TDS_MEMBER_ORIGIN -ceq 'http://198.51.100.3:8360' -and
            $member.TDS_MEMBER_ORIGIN -cin ($member.TDS_MEMBER_ORIGINS -split ',') -and
            'https://127.0.0.1:8361' -cin ($member.TDS_MEMBER_ORIGINS -split ',')) 'selected LAN member origin and loopback HTTPS are allowed together'
        $links = Get-TdsLauncherLinks $network $ports '198.51.100.3' $member.TDS_MEMBER_ORIGIN 'demoabc234'
        Assert-True ($links['访客屏 · Visitor kiosk'] -ceq 'https://198.51.100.3:8351/kiosk' -and
            $links['信众登记 · Member submission'] -ceq 'http://198.51.100.3:8360/s/demoabc234' -and
            $links['收集员工作台 · Collector workspace'] -ceq 'https://127.0.0.1:8361/login') 'LAN member and kiosk links coexist with loopback staff links'
        $member = Get-TdsMemberEnvironment $network $ccPorts '' 'https://198.51.100.3:8361'
        Assert-True ($member.TDS_MEMBER_ORIGIN -ceq 'https://198.51.100.3:8361') 'explicit member origin can select a bound HTTPS listener'
        foreach ($invalid in 'http://198.51.100.3:8361', 'http://198.51.100.99:8360', 'http://198.51.100.3:8360/s/', 'http://user@198.51.100.3:8360') {
            Assert-Denied { Get-TdsMemberEnvironment $network $ccPorts '' $invalid } 'enabled Check Collect listener' 'invalid configured member origin rejected'
        }
        Assert-Denied { Get-TdsMemberEnvironment @() $ccPorts '' 'http://198.51.100.3:8360' } 'enabled Check Collect listener' 'loopback-only mode rejects a LAN member origin'
        Assert-True ((Get-TdsMemberEnvironment @() $ccPorts).TDS_MEMBER_ORIGIN -ceq 'http://127.0.0.1:8360') 'loopback-only mode selects the local member origin'
        $network[2].Interface = 'Unrelated adapter'
        Assert-Denied { Get-TdsFirewallPlan $p $network $ports 8350 } 'Unexpected' 'Public rule denied on another adapter'
        $network[2].Interface = 'vEthernet (Default Switch)'
        Set-TdsFirewallRules $p $rules 8350
        Set-TdsFirewallRules $p $rules 8350
        Assert-True ($fixture.Added -eq 3 -and $fixture.Removed -eq 0) 'firewall reconciliation is idempotent'
        foreach ($value in @{
            Profile = 'Public'; InterfaceAlias = 'other'; LocalAddress = 'Any'; RemoteAddress = 'Any'
            LocalPort = 'Any'; Program = 'other.exe'
        }.GetEnumerator()) {
            $fixture.Rules[$rules[0].Name][$value.Key] = $value.Value
            Assert-True (!(Test-TdsFirewallRule $rules[0])) "firewall mismatch detected for $($value.Key)"
            Set-TdsFirewallRules $p $rules 8350
        }
        $other = $p.Clone()
        $other.RootId = Get-TdsRootId "$($p.Home)\other"
        $other.Runtime = Join-Path $p.Home 'other\runtime'
        $other.FrankenPhp = Join-Path $other.Runtime 'frankenphp-1.13.6\frankenphp.exe'
        Set-TdsFirewallRules $other @(Get-TdsFirewallPlan $other $network $ports 8350) 8350
        $fixture.Rules['TDS-Demo-8350-1'] = @{ Name = 'TDS-Demo-8350-1'; Group = 'Temple Digital Services demo 8350'; Program = $p.FrankenPhp }
        $fixture.Rules['TDS-Demo-8350-2'] = @{ Name = 'TDS-Demo-8350-2'; Group = 'Temple Digital Services demo 8350'; Program = $other.FrankenPhp }
        Set-TdsFirewallRules $p @() 8350
        Assert-True ($fixture.Rules.Count -eq 4 -and
            @($fixture.Rules.Values | Where-Object Group -eq (Get-TdsFirewallGroup $other 8350)).Count -eq 3 -and
            $fixture.Rules.ContainsKey('TDS-Demo-8350-2')) 'firewall removal is root-scoped for current and legacy rules'
    } $paths

    & $module {
        param($p, $fixtureModule)
        $cableId = [guid]::NewGuid()
        $wifiId = [guid]::NewGuid()
        $otherId = [guid]::NewGuid()
        $script:net = @{
            Paths = $p
            Cable = [pscustomobject]@{ Name = 'Kiosk Ethernet'; ifIndex = 41; InterfaceType = 6; NdisPhysicalMedium = 14; InterfaceGuid = $cableId.ToString('B'); Status = 'Up' }
            WiFi = [pscustomobject]@{ Name = 'Test Wi-Fi'; ifIndex = 42; InterfaceType = 71; NdisPhysicalMedium = 9; InterfaceGuid = $wifiId; Status = 'Up' }
            Other = [pscustomobject]@{ Name = 'Unrelated Ethernet'; ifIndex = 43; InterfaceType = 6; NdisPhysicalMedium = 14; InterfaceGuid = $otherId; Status = 'Up' }
            Switch = [pscustomobject]@{ Name = 'vEthernet (Default Switch)'; ifIndex = 44; InterfaceType = 6; NdisPhysicalMedium = 0; InterfaceGuid = [guid]::NewGuid(); Status = 'Up' }
            IPs = @(
                [pscustomobject]@{ InterfaceIndex = 42; IPAddress = '192.0.2.5'; PrefixLength = 24; PrefixOrigin = 'Dhcp'; AddressFamily = 'IPv4'; AddressState = 'Preferred'; SkipAsSource = $false }
                [pscustomobject]@{ InterfaceIndex = 44; IPAddress = '203.0.113.1'; PrefixLength = 24; PrefixOrigin = 'Manual'; AddressFamily = 'IPv4'; AddressState = 'Preferred'; SkipAsSource = $false }
            )
            Dhcp = 'Enabled'; NetworkWrites = 0; IcsReads = 0; IcsWrites = 0; FailPrivate = $false
            ExerciseDad = $false; TentativeReads = 0; ChangeAt = ''; AdapterChange = ''
        }
        function script:Invoke-TestCableChange($Checkpoint) {
            if ($net.ChangeAt -cne $Checkpoint) { return }
            $net.ChangeAt = ''
            # Return a new snapshot, as Windows does when the adapter is re-enumerated.
            $net.Cable = $net.Cable | Select-Object -Property *
            switch ($net.AdapterChange) {
                'recycled index' { $net.Cable.InterfaceGuid = [guid]::NewGuid() }
                'renamed alias' { $net.Cable.Name = $net.Cable.Name.ToUpperInvariant() }
                'wrong type' { $net.Cable.InterfaceType = 71 }
            }
        }
        function script:Get-NetAdapter {
            if ($net.ChangeAt -ceq 'publish pending record') {
                $record = Get-TdsCableState $net.Paths
                if ($record -and $record.phase -ceq 'pending') { Invoke-TestCableChange 'publish pending record' }
            }
            $net.Cable; $net.WiFi; $net.Other; $net.Switch
        }
        function script:Get-NetIPAddress($InterfaceIndex, $AddressFamily, $PolicyStore) {
            if ($PolicyStore -ceq 'PersistentStore') {
                if ($InterfaceIndex) { Invoke-TestCableChange 'read recorded address' }
                else { Invoke-TestCableChange 'read all persistent addresses' }
            }
            if ($net.ExerciseDad -and $InterfaceIndex -eq $net.Cable.ifIndex -and !$net.TentativeReads) {
                $tentative = $net.IPs | Where-Object InterfaceIndex -eq $InterfaceIndex | Select-Object -Property *
                if ($tentative) {
                    $net.TentativeReads++
                    $tentative.AddressState = 'Tentative'
                    return $tentative
                }
            }
            $net.IPs | Where-Object { !$InterfaceIndex -or $_.InterfaceIndex -eq $InterfaceIndex }
        }
        function script:Get-NetConnectionProfile {}
        function script:Get-NetRoute {}
        function script:Get-NetIPInterface($InterfaceIndex, $AddressFamily) {
            if ($InterfaceIndex -ne $net.Cable.ifIndex) { throw 'Unexpected IPv4 interface lookup.' }
            Invoke-TestCableChange 'read DHCP'
            @{ Dhcp = $net.Dhcp }
        }
        function script:Set-NetIPInterface($InterfaceIndex, $AddressFamily, $Dhcp) {
            if ($InterfaceIndex -ne $net.Cable.ifIndex -or $AddressFamily -ne 'IPv4') { throw 'Unexpected DHCP mutation.' }
            $net.NetworkWrites++
            $net.Dhcp = $Dhcp
        }
        function script:New-NetIPAddress($InterfaceIndex, $IPAddress, $PrefixLength) {
            if ($InterfaceIndex -ne $net.Cable.ifIndex -or $IPAddress -ne '192.168.137.1' -or $PrefixLength -ne 24) {
                throw 'Unexpected static IP mutation.'
            }
            $net.NetworkWrites++
            $net.Dhcp = 'Disabled'
            $net.IPs += [pscustomobject]@{
                InterfaceIndex = $InterfaceIndex; IPAddress = $IPAddress; PrefixLength = $PrefixLength
                AddressFamily = 'IPv4'; PrefixOrigin = 'Manual'; AddressState = 'Preferred'; SkipAsSource = $false
            }
        }
        filter script:Remove-NetIPAddress {
            param([switch]$Confirm)
            if ($_.InterfaceIndex -ne $net.Cable.ifIndex -or !(Test-TdsCableAddress $_)) { throw 'Unexpected address removal.' }
            $net.NetworkWrites++
            $net.IPs = @($net.IPs | Where-Object InterfaceIndex -ne $net.Cable.ifIndex)
        }
        $script:connections = foreach ($adapter in $net.Cable, $net.WiFi, $net.Other) {
            $connection = [pscustomobject]@{ Id = [guid]$adapter.InterfaceGuid; Role = $null }
            $connection | Add-Member NoteProperty Configuration $connection
            $connection | Add-Member ScriptMethod EnableSharing {
                param($role)
                $net.IcsWrites++
                if ($role -eq 1) {
                    if ($net.FailPrivate) { throw 'Mock ICS private failure.' }
                    New-NetIPAddress $net.Cable.ifIndex '192.168.137.1' 24
                }
                $this.Role = $role
                if ($role -eq 0) { Invoke-TestCableChange 'enable upstream sharing' }
            }
            $connection | Add-Member ScriptMethod DisableSharing {
                $net.IcsWrites++
                $this.Role = $null
                Invoke-TestCableChange 'disable sharing'
            }
            $connection
        }
        function script:Get-TdsIcsConnections {
            $net.IcsReads++
            Invoke-TestCableChange 'read sharing'
            $connections
        }

        Invoke-TdsCableSetup $p $net.Cable.Name $net.WiFi.Name -WhatIf
        Invoke-TdsCableSetup $p $net.Cable.Name -Remove -WhatIf
        Assert-True (!$net.IcsReads -and !$net.IcsWrites -and !$net.NetworkWrites -and !(Get-TdsCableState $p)) 'ICS and Remove WhatIf skip COM and all writes'
        Assert-Denied { Invoke-TdsCableSetup $p $net.WiFi.Name -WhatIf } 'dedicated Ethernet' 'Wi-Fi cannot be the designated cable'
        Assert-Denied { Invoke-TdsCableSetup $p $net.Switch.Name -WhatIf } 'dedicated Ethernet' 'Default Switch cannot be the designated cable'
        Assert-Denied { Invoke-TdsCableSetup $p 'Unrelated*' -WhatIf } 'exact alias' 'wildcard cable selector is denied'
        Assert-Denied { Invoke-TdsCableSetup $p $net.Cable.Name.ToUpperInvariant() -WhatIf } 'exact alias' 'case-changed cable selector is denied'
        Assert-Denied { Invoke-TdsCableSetup $p $net.Cable.Name $net.Cable.Name -WhatIf } 'different, connected' 'cable cannot also be the upstream'
        Assert-Denied { Invoke-TdsCableSetup $p $net.Cable.Name $net.WiFi.Name -Remove -WhatIf } 'Omit -ShareInternetFrom' 'Remove rejects a supplied upstream'
        $net.IPs[0].IPAddress = '192.168.136.5'
        $net.IPs[0].PrefixLength = 23
        Assert-Denied { Invoke-TdsCableSetup $p $net.Cable.Name } 'subnet overlaps' 'a supernet on another adapter blocks cable setup'
        $net.IPs[0].IPAddress = '192.0.2.5'
        $net.IPs[0].PrefixLength = 24
        Assert-True (!(Get-TdsNetwork | Where-Object Kind -eq 'KioskCable')) 'Ethernet is never auto-designated'

        $originalCable = $net.Cable
        foreach ($change in 'recycled index', 'renamed alias', 'wrong type') {
            $net.AdapterChange = $change
            $net.ChangeAt = 'read DHCP'
            Assert-Denied { Invoke-TdsCableSetup $p $originalCable.Name } 'no longer matches' "static setup aborts after $change"
            Assert-True (!$net.NetworkWrites -and !(Get-TdsCableState $p)) "static setup makes no changes after $change"
            $net.Cable = $originalCable

            $net.ChangeAt = 'read sharing'
            Assert-Denied { Invoke-TdsCableSetup $p $originalCable.Name $net.WiFi.Name } 'no longer matches' "ICS setup aborts after $change"
            Assert-True (!$net.IcsWrites -and !$net.NetworkWrites -and !(Get-TdsCableState $p)) "ICS setup makes no changes after $change"
            $net.Cable = $originalCable
        }
        foreach ($setup in @(@{ Mode = 'static'; Upstream = '' }, @{ Mode = 'ICS'; Upstream = $net.WiFi.Name })) {
            $net.AdapterChange = 'recycled index'
            $net.ChangeAt = 'publish pending record'
            Assert-Denied { Invoke-TdsCableSetup $p $originalCable.Name $setup.Upstream } 'no longer matches' "$($setup.Mode) rechecks identity after recording ownership"
            Assert-True (!$net.IcsWrites -and !$net.NetworkWrites -and !(Get-TdsCableState $p)) "$($setup.Mode) aborts before the first network write and clears the pending record"
            $net.Cable = $originalCable
        }

        $net.ExerciseDad = $true
        Invoke-TdsCableSetup $p $net.Cable.Name
        $net.ExerciseDad = $false
        Assert-True ($net.TentativeReads -eq 1) 'static setup waits until duplicate address detection completes'
        $state = Get-TdsCableState $p
        Assert-True ($state.adapter -ceq $net.Cable.Name -and $state.adapter_id -ceq $cableId.ToString() -and
            $state.dhcp -ceq 'Enabled' -and $state.phase -ceq 'ready') 'cable GUID, exact alias and prior DHCP are recorded privately'
        $network = @(Get-TdsNetwork -Cable $state)
        $entry = $network | Where-Object Kind -eq 'KioskCable'
        Assert-True ($entry.Interface -ceq $net.Cable.Name -and $entry.Address -eq '192.168.137.1' -and $entry.PrefixLength -eq 24) 'only the designated adapter supplies the required cable address'
        Assert-True (!(Get-TdsNetwork -Cable $state -LoopbackOnly)) 'loopback-only mode omits every network adapter'
        $id = $net.Cable.InterfaceGuid
        $net.Cable.InterfaceGuid = [guid]::NewGuid()
        Assert-True (!(Get-TdsNetwork -Cable $state | Where-Object Kind -eq 'KioskCable')) 'a recycled interface alias is not a cable match'
        Assert-Denied { Invoke-TdsCableSetup $p $net.Cable.Name -Remove } 'different adapter' 'Remove refuses a recycled interface alias'
        $net.Cable.InterfaceGuid = $id
        $net.IPs[-1].PrefixLength = 25
        Assert-True (!(Get-TdsNetwork -Cable $state | Where-Object Kind -eq 'KioskCable')) 'a wrong prefix is excluded from cable listeners'
        Assert-Denied { Invoke-TdsCableSetup $p $net.Cable.Name -Remove } 'different static IPv4' 'Remove preserves a different manual prefix'
        $net.IPs[-1].PrefixLength = 24
        $net.IPs[0].IPAddress = '192.168.137.5'
        Assert-True (!(Get-TdsNetwork -Cable $state | Where-Object Kind -eq 'KioskCable')) 'a later subnet conflict disables cable binding'
        $net.IPs[0].IPAddress = '192.0.2.5'
        $ports = Get-TdsPorts 8110
        $rules = @(Get-TdsFirewallPlan $p $network $ports 8110 $state)
        $rule = $rules | Where-Object Name -like '*-KioskCable'
        Assert-True ($rule.InterfaceAlias -ceq $state.adapter -and $rule.LocalAddress -eq '192.168.137.1' -and
            $rule.RemoteAddress -eq '192.168.137.2/32' -and $rule.Protocol -eq 'TCP' -and
            $rule.Profile -eq 'Private,Public' -and ($rule.LocalPort -join ',') -eq '8111,8112' -and
            $rule.Program -eq $p.FrankenPhp) 'D-023 permits only the exact cable peer, interface, application and two TCP ports'
        Assert-True (!(Get-TdsFirewallPlan $p $network (Get-TdsPorts 8330) 8330 $state | Where-Object Name -like '*-KioskCable')) 'alternate port bases never open a cable rule'
        Assert-Denied { Get-TdsFirewallPlan $p @($entry) $ports 8110 } 'Unexpected kiosk cable' 'cable firewall rule requires a designation'
        foreach ($mutation in @{ Interface = 'other'; Profile = 'Domain'; Address = '192.168.137.2'; PrefixLength = 23; AdapterId = $otherId }.GetEnumerator()) {
            $original = $entry.($mutation.Key)
            $entry.($mutation.Key) = $mutation.Value
            Assert-Denied { Get-TdsFirewallPlan $p @($entry) $ports 8110 $state } 'Unexpected kiosk cable' "cable firewall denies unrelated $($mutation.Key)"
            $entry.($mutation.Key) = $original
        }
        Set-TdsFirewallRules $p $rules 8110
        Assert-True (Test-TdsFirewallRule $rule) 'cable firewall reconciliation accepts the single-peer rule'
        $fixture.Rules[$rule.Name].RemoteAddress = '192.168.137.0/24'
        Assert-True (!(Test-TdsFirewallRule $rule)) 'cable firewall reconciliation rejects a subnet-wide peer filter'

        $name = 'test-host.local'
        $normal = @(Get-TdsBindAddresses $network)
        $secure = @(Get-TdsBindAddresses $network -Cable)
        $member = Get-TdsMemberEnvironment $network $ports['check-collect']
        Assert-True ('192.168.137.1' -notin $normal -and '192.168.137.1' -in $secure -and
            $member.TDS_MEMBER_ORIGINS -notmatch '192\.168\.137\.1') 'cable joins only secure Service Desk binds and stays out of member topology'
        Assert-Denied { Get-TdsMemberEnvironment $network $ports['check-collect'] '' 'https://192.168.137.1:8121' } 'enabled Check Collect listener' 'member origin cannot point to the cable'
        Assert-True ((Get-TdsKioskAddress $network cable '' $name) -eq '192.168.137.1' -and
            (Get-TdsKioskAddress $network lan '' $name) -ceq $name -and
            (Get-TdsKioskAddress $network switch '' $name) -eq '203.0.113.1') 'kiosk selects the cable, name-based LAN or Default Switch origin independently'
        Assert-Denied { Get-TdsKioskAddress @() lan '' $name } 'eligible Wi-Fi' 'LAN link requires an eligible LAN listener'
        Assert-Denied { Get-TdsKioskAddress @() cable '' $name } 'listener is unavailable' 'cable link requires its active listener'
        Assert-True ((Get-TdsKioskAddress @($entry) '' '' $name) -ceq '127.0.0.1') 'a cable by itself does not replace the pre-M10 loopback fallback'
        & {
            # Run the launcher preview in the fixture module so it uses mocked adapters.
            function Import-Module {}
            function Get-TdsHostName { 'test-host.local' }
            $startPath = Join-Path $p.Project 'tools/windows/Start-Demo.ps1'
            $startAst = [System.Management.Automation.Language.Parser]::ParseFile($startPath, [ref]$null, [ref]$null)
            $start = $fixtureModule.NewBoundScriptBlock($startAst.GetScriptBlock())
            foreach ($mode in @(
                @{ Label = 'default'; Arguments = @{}; HostAddress = '203.0.113.1' },
                @{ Label = 'cable'; Arguments = @{ KioskHostLink = 'cable' }; HostAddress = '192.168.137.1' },
                @{ Label = 'lan'; Arguments = @{ KioskHostLink = 'lan' }; HostAddress = $name }
            )) {
                $selection = $mode.Arguments
                $preview = @(& $start -DataRoot $p.Home -MemberOrigin '' -WhatIf @selection 6>&1 |
                    ForEach-Object ToString)
                $hostAddress = $mode.HostAddress
                Assert-True ("访客屏 · Visitor kiosk  https://${hostAddress}:8111/kiosk" -cin $preview) "$($mode.Label) preview launches the selected kiosk"
                # Chromium allows only the selected host's exact kiosk and mock origins.
                $allowed = @("https://.${hostAddress}:8111", "https://.${hostAddress}:8112")
                $mock = $preview | Where-Object { $_ -clike 'Mock external form: https://*' }
                Assert-True ($mock -and ($mock -creplace '^Mock external form: https://', 'https://.') -cin $allowed -and
                    $mock.EndsWith(':8112')) "$($mode.Label) mock-form origin matches the selected kiosk allowlist"
            }
        }

        foreach ($change in 'recycled index', 'renamed alias', 'wrong type') {
            $net.AdapterChange = $change
            $net.ChangeAt = 'read all persistent addresses'
            Assert-Denied { Invoke-TdsCableSetup $p $originalCable.Name -Remove } 'no longer matches' "cable removal aborts after $change"
            Assert-True ($net.NetworkWrites -eq 1 -and !$net.IcsWrites -and $fixture.Rules.ContainsKey($rule.Name) -and
                (Get-TdsCableState $p).phase -ceq 'ready') "cable removal makes no changes after $change"
            $net.Cable = $originalCable
        }
        Invoke-TdsCableSetup $p $net.Other.Name -Remove -WhatIf
        Assert-True ($net.NetworkWrites -eq 1) 'static setup writes once and Remove WhatIf leaves it intact'
        Invoke-TdsCableSetup $p $net.Cable.Name
        Assert-True ($net.NetworkWrites -eq 1) 'same static setup is idempotent'

        $net.ChangeAt = 'read recorded address'
        Assert-Denied { Invoke-TdsCableSetup $p $originalCable.Name -Remove } 'no longer matches' 'removal rechecks identity after reading the address to delete'
        Assert-True ($net.NetworkWrites -eq 1 -and $fixture.Rules.ContainsKey($rule.Name) -and
            (Get-TdsCableState $p).phase -ceq 'removing') 'interrupted address removal preserves the network and can be retried'
        $net.Cable = $originalCable
        $net.ChangeAt = 'read DHCP'
        Assert-Denied { Invoke-TdsCableSetup $p $originalCable.Name -Remove } 'no longer matches' 'removal rechecks identity before restoring DHCP'
        Assert-True ($net.NetworkWrites -eq 2 -and $net.Dhcp -ceq 'Disabled' -and $fixture.Rules.ContainsKey($rule.Name) -and
            (Get-TdsCableState $p).phase -ceq 'removing') 'identity change stops DHCP and firewall writes after the address was removed'
        $net.Cable = $originalCable
        Invoke-TdsCableSetup $p $net.Cable.Name -Remove
        Assert-True (!(Get-TdsCableState $p) -and $net.Dhcp -eq 'Enabled' -and $net.IPs.Count -eq 2 -and
            !$fixture.Rules.ContainsKey($rule.Name) -and $fixture.Rules.ContainsKey($rules[1].Name)) 'static Remove restores DHCP, removes only its address and cable rule, and clears its record'

        $connections[2].Role = 0
        Assert-Denied { Invoke-TdsCableSetup $p $net.Cable.Name $net.WiFi.Name } 'already configured' 'ICS setup refuses to replace unrelated sharing'
        Assert-True (!$net.IcsWrites -and !(Get-TdsCableState $p)) 'ICS conflict does not change Windows sharing or persist ownership'
        $connections[2].Role = $null

        $net.ChangeAt = 'enable upstream sharing'
        $writes = $net.NetworkWrites
        Assert-Denied { Invoke-TdsCableSetup $p $originalCable.Name $net.WiFi.Name } 'retained.*no longer matches' 'ICS setup and rollback stop when the cable changes after the upstream enable'
        Assert-True ($net.IcsWrites -eq 1 -and $net.NetworkWrites -eq $writes -and $null -eq $connections[0].Role -and
            $connections[1].Role -eq 0 -and (Get-TdsCableState $p).phase -ceq 'pending') 'identity change prevents further ICS or address writes and preserves the rollback record'
        $net.Cable = $originalCable
        Invoke-TdsCableSetup $p $originalCable.Name -Remove
        Assert-True ($null -eq $connections[1].Role -and !(Get-TdsCableState $p)) 'removal recovers the interrupted ICS setup after reconnecting the original adapter'

        $net.FailPrivate = $true
        Assert-Denied { Invoke-TdsCableSetup $p $net.Cable.Name $net.WiFi.Name } 'Mock ICS private failure' 'ICS reports a failed private-side enable'
        Assert-True ($null -eq $connections[1].Role -and !(Get-TdsCableState $p)) 'ICS rollback disables the partially enabled upstream'
        $net.FailPrivate = $false
        Invoke-TdsCableSetup $p $net.Cable.Name $net.WiFi.Name
        $state = Get-TdsCableState $p
        Assert-True ($state.upstream_id -eq $net.WiFi.InterfaceGuid.ToString() -and
            $connections[0].Role -eq 1 -and $connections[1].Role -eq 0 -and $null -eq $connections[2].Role) 'ICS enables only the requested private and upstream roles'
        $connections[1].Role = $null
        $warnings = @(Write-TdsCableWarnings $state @() 8330 3>&1) -join ' '
        Assert-True ($warnings -match 'missing the active' -and $warnings -match '8111 and 8112' -and
            $warnings -match 'pair is not sharing') 'cable health warns for missing IP, alternate ports and missing sharing'
        $connections[1].Role = 0
        $connections[2].Role = 1
        Assert-Denied { Invoke-TdsCableSetup $p $net.Cable.Name -Remove } 'changed outside' 'Remove preserves unrelated ICS configuration'
        Assert-True ($connections[0].Role -eq 1 -and $connections[1].Role -eq 0 -and $connections[2].Role -eq 1) 'ambiguous ICS teardown makes no sharing changes'
        $connections[2].Role = $null
        $net.ChangeAt = 'disable sharing'
        $writes = $net.NetworkWrites
        $icsWrites = $net.IcsWrites
        Assert-Denied { Invoke-TdsCableSetup $p $originalCable.Name -Remove } 'no longer matches' 'ICS removal rechecks identity between the cable and upstream disables'
        Assert-True ($net.IcsWrites -eq ($icsWrites + 1) -and $net.NetworkWrites -eq $writes -and
            $null -eq $connections[0].Role -and $connections[1].Role -eq 0 -and
            (Get-TdsCableState $p).phase -ceq 'removing') 'identity change prevents further ICS or address removal and preserves the record for retry'
        $net.Cable = $originalCable
        Invoke-TdsCableSetup $p $net.Cable.Name -Remove
        Assert-True (!(Get-TdsCableState $p) -and $net.Dhcp -eq 'Enabled' -and $net.IPs.Count -eq 2 -and
            $null -eq $connections[0].Role -and $null -eq $connections[1].Role) 'ICS Remove disables only its pair and restores static network state'
    } $paths $module

    & $module {
        param($p)
        function Invoke-TdsNative($File, $Arguments, $Environment, $WorkingDirectory) {
            if (($Arguments -join ' ') -cne 'artisan tds:demo-member-slug --no-ansi' -or
                $WorkingDirectory -cne (Get-TdsAppPath $p 'check-collect') -or
                $Environment.TDS_MEMBER_ORIGIN -cne 'http://198.51.100.3:8360') {
                throw 'Unexpected slug command inputs.'
            }
            $Environment.TestSlug
        }
        $environment = @{ TDS_MEMBER_ORIGIN = 'http://198.51.100.3:8360'; TestSlug = 'demoabc234' }
        Assert-True ((Get-TdsDemoMemberSlug $p $environment) -ceq 'demoabc234') 'launcher consumes the app active location slug'
        $environment.TestSlug = @('demoabc234', 'extra stdout')
        Assert-Denied { Get-TdsDemoMemberSlug $p $environment } 'valid active collection location slug' 'extra slug-command output rejected'
        $environment.TestSlug = '../../login'
        Assert-Denied { Get-TdsDemoMemberSlug $p $environment } 'valid active collection location slug' 'unsafe slug rejected'
    } $paths

    & $module {
        param($p)
        $now = [DateTimeOffset]::UtcNow
        $key = [Security.Cryptography.ECDsa]::Create([Security.Cryptography.ECCurve+NamedCurves]::nistP256)
        $issuer = [Security.Cryptography.ECDsa]::Create([Security.Cryptography.ECCurve+NamedCurves]::nistP256)
        $script:store = [pscustomobject]@{
            Certificates = [Security.Cryptography.X509Certificates.X509Certificate2Collection]::new()
            Added = 0
            Removed = 0
        }
        $store | Add-Member ScriptMethod Add {
            param([Security.Cryptography.X509Certificates.X509Certificate2]$Cert)
            $null = $this.Certificates.Add([Security.Cryptography.X509Certificates.X509Certificate2]::CreateFromPem($Cert.ExportCertificatePem()))
            $this.Added++
        }
        $store | Add-Member ScriptMethod Remove { param($Cert) $this.Certificates.Remove($Cert); $this.Removed++ }
        $store | Add-Member ScriptMethod Dispose {}
        function script:Open-TdsCurrentUserRoot { return ,$store }
        try {
            New-Item -ItemType Directory -Force -Path (Split-Path -Parent $p.CA) | Out-Null
            $request = [Security.Cryptography.X509Certificates.CertificateRequest]::new(
                'CN=Caddy Local Authority - 2026 ECC Root', $key, [Security.Cryptography.HashAlgorithmName]::SHA256)
            $leaf = $request.CreateSelfSigned($now.AddDays(-1), $now.AddDays(1))
            Write-TdsAtomicText $p.CA $leaf.ExportCertificatePem()
            $leaf.Dispose()
            Assert-Denied { Set-TdsCATrust $p } 'Expected the self-signed' 'non-CA certificate rejected'
            $request.CertificateExtensions.Add([Security.Cryptography.X509Certificates.X509BasicConstraintsExtension]::new($true, $false, 0, $true))
            $signer = [Security.Cryptography.X509Certificates.X509SignatureGenerator]::CreateForECDsa($issuer)
            $forged = $request.Create($request.SubjectName, $signer, $now.AddDays(-1), $now.AddDays(1), [byte[]]@(1))
            Write-TdsAtomicText $p.CA $forged.ExportCertificatePem()
            $forged.Dispose()
            Assert-Denied { Set-TdsCATrust $p } 'signature does not verify' 'same-name CA signed by another key rejected'
            $ca = $request.CreateSelfSigned($now.AddDays(-1), $now.AddDays(1))
            Write-TdsAtomicText $p.CA $ca.ExportCertificatePem()
            $caKey = Join-Path (Split-Path -Parent $p.CA) 'root.key'
            Write-TdsAtomicText $caKey $key.ExportECPrivateKeyPem()
            $name = 'test-host.local'
            $local = @('127.0.0.1', '192.0.2.5')
            $secure = $local + '192.168.137.1'
            $pem = New-TdsServiceDeskCertificate $p $secure $name -IncludeCable
            $certificate = [Security.Cryptography.X509Certificates.X509Certificate2]::CreateFromPemFile($pem.Certificate, $pem.Key)
            $chain = [Security.Cryptography.X509Certificates.X509Chain]::new()
            try {
                $chain.ChainPolicy.TrustMode = 'CustomRootTrust'
                $chain.ChainPolicy.RevocationMode = 'NoCheck'
                $null = $chain.ChainPolicy.CustomTrustStore.Add($ca)
                Assert-True ($certificate.HasPrivateKey -and $chain.Build($certificate)) 'the loaded server key and certificate chain to the existing Caddy CA'
                $sans = [Security.Cryptography.X509Certificates.X509SubjectAlternativeNameExtension]::new(
                    $certificate.Extensions['2.5.29.17'].RawData, $false)
                Assert-True (($sans.EnumerateDnsNames() -join ',') -ceq $name -and
                    ($sans.EnumerateIPAddresses() -join ',') -eq '127.0.0.1,192.0.2.5,192.168.137.1') 'the same served certificate covers the exact lowercase LAN name and all bound IPs'
                Assert-True (!$certificate.MatchesHostname('other-host.local') -and !$certificate.MatchesHostname('192.168.137.2')) 'the certificate rejects unrelated DNS names and the cable peer IP'
                $config = New-TdsCaddyfile $p 'service-desk' (Get-TdsPorts 8110)['service-desk'] $local $secure $name $pem
                Assert-Denied { New-TdsCaddyfile $p 'service-desk' (Get-TdsPorts 8110)['service-desk'] $local $secure $name } 'requires an explicit certificate' 'a LAN name cannot fall back to Caddy single-name issuance'
                $rendered = Get-Content -LiteralPath $config -Raw
                Assert-True ([regex]::Matches($rendered, 'bind 127\.0\.0\.1 192\.0\.2\.5 192\.168\.137\.1').Count -eq 2 -and
                    $rendered -match 'http://127\.0\.0\.1:8110, http://192\.0\.2\.5:8110 \{\s+bind 127\.0\.0\.1 192\.0\.2\.5\s+redir') 'only the two HTTPS site blocks bind to the cable'
                Assert-True ($rendered -match 'auto_https off' -and $rendered -match 'default_sni 127\.0\.0\.1' -and
                    [regex]::Matches($rendered, 'tls "[^"]+/service-desk\.crt" "[^"]+/service-desk\.key"').Count -eq 2 -and
                    $rendered -notmatch 'tls internal') 'Caddy serves the same multi-SAN certificate on both HTTPS listeners including empty SNI'
                Assert-True ($rendered -match 'https://test-host\.local:8112' -and
                    $rendered -match 'frame-ancestors https://127\.0\.0\.1:8111 https://192\.0\.2\.5:8111 https://192\.168\.137\.1:8111 https://test-host\.local:8111"') 'mock site uses only exact Service Desk ancestor origins including cable and LAN'
            } finally { $chain.Dispose(); $certificate.Dispose() }
            $ca.Dispose()
            Set-TdsCATrust $p
            Assert-True ($store.Added -eq 1 -and (Test-Path -LiteralPath (Join-Path $p.Home 'trusted-ca.json'))) 'validated certificate object imported and thumbprint recorded'
            Remove-Item -LiteralPath $p.CA
            Set-TdsCATrust $p -Untrust
            Assert-True ($store.Removed -eq 1 -and $store.Certificates.Count -eq 0) 'recorded CA removed with source certificate absent'
        } finally { $key.Dispose(); $issuer.Dispose() }
    } $paths
} finally {
    if ([IO.Path]::GetFullPath($root) -cne (Join-Path $temp $name)) { throw 'Unexpected test directory.' }
    Assert-TdsNoReparsePoints $root
    if (Test-Path -LiteralPath $root) { Remove-Item -LiteralPath $root -Recurse -Force }
}
