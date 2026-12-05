#Requires -Version 7.4
[CmdletBinding(DefaultParameterSetName = 'Start', SupportsShouldProcess)]
param(
    [string]$DataRoot,
    [ValidateRange(1024, 65524)][int]$PortBase = 8110,
    [Parameter(ParameterSetName = 'Start')][switch]$LoopbackOnly,
    [Parameter(ParameterSetName = 'Start')][switch]$NoOpen,
    [Parameter(ParameterSetName = 'Start')][string]$LanAddress,
    [Parameter(ParameterSetName = 'Start')][ValidateSet('switch', 'lan', 'cable')][string]$KioskHostLink,
    [Parameter(ParameterSetName = 'Start')][string]$MemberOrigin = $env:TDS_MEMBER_ORIGIN,
    [Parameter(Mandatory, ParameterSetName = 'Configure')][switch]$ConfigureFirewall,
    [Parameter(Mandatory, ParameterSetName = 'Remove')][switch]$RemoveFirewall
)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -Force -DisableNameChecking
$paths = Get-TdsPaths $DataRoot
if ($paths.Standalone) {
    if ($ConfigureFirewall -or $RemoveFirewall -or $LanAddress -or $KioskHostLink) { throw 'Standalone packages bind to loopback only.' }
    if (!$PSBoundParameters.ContainsKey('PortBase')) { throw 'Specify -PortBase for the standalone package.' }
    $LoopbackOnly = $true
}
if ($RemoveFirewall) {
    if ($PSCmdlet.ShouldProcess((Get-TdsFirewallGroup $paths $PortBase), 'Remove scoped demo inbound rules')) {
        Set-TdsFirewallRules $paths @() $PortBase
    }
    return
}
$ports = Get-TdsPorts $PortBase $paths.Apps
$cable = if (!$LoopbackOnly) { Get-TdsCableState $paths }
$network = @(Get-TdsNetwork -LoopbackOnly:$LoopbackOnly -Cable $cable)
Write-TdsCableWarnings $cable $network $PortBase
$plan = @(Get-TdsFirewallPlan $paths $network $ports $PortBase $cable)
if ($PortBase -ne 8110) { $network = @($network | Where-Object Kind -ne 'KioskCable') }
$addresses = @(Get-TdsBindAddresses $network)
$secureAddresses = @(Get-TdsBindAddresses $network -Cable)
if ($LanAddress -and ($LanAddress -eq '127.0.0.1' -or $LanAddress -notin $addresses)) {
    throw '-LanAddress must match an eligible Wi-Fi or Hyper-V Default Switch IPv4 address.'
}
$hasCheckCollect = 'check-collect' -in $paths.Apps
$hasServiceDesk = 'service-desk' -in $paths.Apps
$kioskAddress = ''
$mockFormOrigin = ''
$hostName = ''
if (!$ConfigureFirewall -and $hasServiceDesk) {
    $hostName = if (!$LoopbackOnly) { Get-TdsHostName }
    $kioskAddress = Get-TdsKioskAddress $network $KioskHostLink $LanAddress $hostName
    $mockFormOrigin = "https://${kioskAddress}:$($ports['service-desk'].Mock)"
}
if (!$ConfigureFirewall -and $hasCheckCollect) {
    $memberEnvironment = Get-TdsMemberEnvironment $network $ports['check-collect'] $LanAddress $MemberOrigin
}

if ($WhatIfPreference) {
    Write-Host "Data root: $($paths.Home)"
    Write-Host "CA file: $($paths.CA)"
    Write-Host "Standard bind addresses: $($addresses -join ', ')"
    if ($hasServiceDesk) { Write-Host "Service Desk HTTPS and mock bind addresses: $($secureAddresses -join ', ')" }
    Write-Host "Firewall group: $(Get-TdsFirewallGroup $paths $PortBase)"
    foreach ($app in $paths.Apps) {
        Write-Host "$app HTTP $($ports[$app].Http), HTTPS $($ports[$app].Https)"
    }
    if ($mockFormOrigin) { Write-Host "Mock external form: $mockFormOrigin" }
    elseif ($hasServiceDesk) { Write-Host "Mock external form HTTPS $($ports['service-desk'].Mock)" }
    foreach ($entry in $plan) {
        Write-Host "Firewall: $($entry.InterfaceAlias) [$($entry.Profile)] $($entry.RemoteAddress) -> $($entry.LocalAddress) TCP $($entry.LocalPort -join ', ')"
    }
    if (!$ConfigureFirewall) {
        $links = Get-TdsLauncherLinks $network $ports $LanAddress -KioskAddress $kioskAddress
        foreach ($label in $links.Keys) { Write-Host "$label  $($links[$label])" }
        if ($hasCheckCollect) { Write-Host "Member origin: $($memberEnvironment.TDS_MEMBER_ORIGIN)" }
    }
    return
}

Assert-TdsNoReparsePoints $paths.FrankenPhp
if (!(Test-Path -LiteralPath $paths.FrankenPhp -PathType Leaf)) {
    throw 'FrankenPHP is missing. Run Install-Runtime.ps1 first.'
}
if ($ConfigureFirewall) {
    if (!$plan.Count) { throw 'No eligible Wi-Fi, Hyper-V Default Switch or kiosk cable IPv4 addresses were detected.' }
    if ($PSCmdlet.ShouldProcess('Windows Firewall', 'Apply scoped demo inbound rules')) {
        Set-TdsFirewallRules $paths $plan $PortBase
        Write-Host 'Applied the scoped demo firewall rules. Start the demo from your normal PowerShell window.'
    }
    return
}
if (!$PSCmdlet.ShouldProcess($paths.Home, "Start $($paths.Apps -join ', ')")) { return }

$lifecycle = Enter-TdsLock $paths
try {
    Assert-TdsStopped $paths
    foreach ($path in $paths.Php, $paths.Ini, $paths.CA) {
        Assert-TdsNoReparsePoints $path
        if (!(Test-Path -LiteralPath $path -PathType Leaf)) {
            throw "Missing $path. Run Install-Runtime.ps1 first."
        }
    }
    $chrome = Get-TdsChrome
    $memory = (Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory * 1KB
    if ($memory -lt 3GB) { Write-Warning 'Less than 3 GB of RAM is free.' }
    elseif ($memory -lt 5GB) { Write-Warning 'Less than 5 GB of RAM is free. Allow 5 GB when also using the kiosk VM.' }
    $wanted = @(Get-TdsListenerPorts $ports)
    $occupied = @(Get-NetTCPConnection -State Listen | Where-Object LocalPort -In $wanted)
    if ($occupied.Count) { throw "Demo ports already in use: $(($occupied.LocalPort | Sort-Object -Unique) -join ', ')." }

    if ($plan | Where-Object { !(Test-TdsFirewallRule $_) }) {
        Write-Warning 'Scoped firewall rules are missing or differ from the current network. Run Start-Demo.ps1 -ConfigureFirewall from an elevated PowerShell window with the same -DataRoot and -PortBase.'
    }
    foreach ($app in $paths.Apps) {
        $source = Get-TdsAppPath $paths $app
        if (!(Test-Path -LiteralPath (Join-Path $source 'public/build/manifest.json') -PathType Leaf) -or
            (Test-Path -LiteralPath (Join-Path $source 'public/hot'))) {
            throw "Build $app with Install-Runtime.ps1 and stop its Vite hot server first."
        }
        $data = Assert-TdsDataDirectory $paths $app
        foreach ($file in '.env', 'demo.sqlite') {
            $required = Join-Path $data $file
            Assert-TdsNoReparsePoints $required
            if (!(Test-Path -LiteralPath $required -PathType Leaf)) {
                throw "$app has no $file. Run Install-Runtime.ps1 first."
            }
        }
        Assert-TdsPrivateAcl (Join-Path $data '.env')
        if ($app -eq 'service-desk' -and (Test-TdsRetiredExternalLinkSetting (Join-Path $data '.env'))) {
            Write-Host 'TDS_CHMEETINGS_URL is no longer used. Manage links on 外部表单 (External forms).'
        }
        $seeded = Join-Path $data '.demo-seeded'
        Assert-TdsNoReparsePoints $seeded
        if (!(Test-Path -LiteralPath $seeded -PathType Leaf)) {
            throw "Provision $app by running Reset-DemoData.ps1 before starting the demo."
        }
    }
    Assert-TdsPrivateTree $paths.Caddy

    $deviceSetupRoot = ''
    $deviceSetupUrl = $null
    $siteFingerprint = $null
    $certificate = $null
    if ($hasServiceDesk) {
        $authority = Get-TdsLocalCA $paths.CA
        try {
            $siteCA = Test-TdsSiteCA $authority
            if ($hostName -or $siteCA) {
                $certificate = New-TdsServiceDeskCertificate $paths $secureAddresses $hostName -IncludeCable:([bool]$cable)
            }
            if ($siteCA) {
                $setupHost = Get-TdsDeviceSetupHost $network $KioskHostLink $hostName
                $sdPorts = $ports['service-desk']
                $deviceSetupRoot = Write-TdsDeviceSetup $paths $authority "https://${setupHost}:$($sdPorts.Https)/kiosk"
                $deviceSetupUrl = "http://${setupHost}:$($sdPorts.Http)/device-setup/"
                $siteFingerprint = $authority.GetCertHashString('SHA256')
            }
        } finally { $authority.Dispose() }
    }

    $links = if ($hasCheckCollect) {
        $ccEnvironment = Get-TdsAppEnvironment $paths (Join-Path $paths.Data 'check-collect')
        $ccEnvironment += $memberEnvironment
        $ccEnvironment.APP_URL = "https://127.0.0.1:$($ports['check-collect'].Https)"
        $slug = Get-TdsDemoMemberSlug $paths $ccEnvironment
        Get-TdsLauncherLinks $network $ports $LanAddress $ccEnvironment.TDS_MEMBER_ORIGIN $slug $kioskAddress
    } else {
        Get-TdsLauncherLinks $network $ports $LanAddress -KioskAddress $kioskAddress
    }

    Assert-TdsNoReparsePoints $paths.Logs
    New-Item -ItemType Directory -Force -Path $paths.Logs | Out-Null
    $servers = @()
    try {
        foreach ($app in $paths.Apps) {
            $appPorts = $ports[$app]
            if ($app -eq 'check-collect') {
                $config = New-TdsCaddyfile $paths $app $appPorts $addresses
                $environment = $ccEnvironment
                $environment.PHP_INI_SCAN_DIR = Join-Path (Get-TdsAppPath $paths $app) 'config'
            } else {
                $config = New-TdsCaddyfile $paths $app $appPorts $addresses $secureAddresses $hostName $certificate $deviceSetupRoot
                $environment = Get-TdsAppEnvironment $paths (Join-Path $paths.Data $app)
                $environment.APP_URL = "https://127.0.0.1:$($appPorts.Https)"
                $environment.TDS_DEVICE_SETUP_URL = $deviceSetupUrl
                $environment.TDS_SITE_CA_SHA256 = $siteFingerprint
                $httpsHosts = $secureAddresses
                if ($hostName) { $httpsHosts += $hostName }
                $environment.TDS_MOCK_FORM_ORIGIN = $mockFormOrigin
                $environment.TDS_KIOSK_ORIGINS = (Get-TdsOrigins $httpsHosts 'https' $appPorts.Https) -join ','
                Invoke-TdsNative $paths.Php @('artisan', 'migrate', '--force', '--quiet', '--no-ansi') $environment (
                    Get-TdsAppPath $paths $app)
            }
            $environment.LARAVEL_PDF_CHROME_BINARY = $chrome.Replace('\', '/')
            # Compile before starting any app. Concurrent Blade cache replacement
            # can fail on Windows when another request has the destination open.
            Invoke-TdsNative $paths.Php @((Join-Path $PSScriptRoot 'lib/cache-views.php'), $app) $environment (
                Get-TdsAppPath $paths $app)
            $servers += @{ App = $app; Config = $config; Environment = $environment }
        }
        foreach ($server in $servers) {
            Start-TdsServer $paths $server.App $server.Config $server.Environment
            # The apps share local TLS storage. Let the first site finish
            # certificate issuance before the second tries to lock the same file.
            Wait-TdsHealth $paths $server.App "https://127.0.0.1:$($ports[$server.App].Https)"
            if ($server.App -eq 'service-desk' -and $hostName) {
                $httpsPort = $ports['service-desk'].Https
                Wait-TdsHealth $paths $server.App "https://${hostName}:$httpsPort" "${hostName}:${httpsPort}:127.0.0.1"
                foreach ($entry in ($network | Where-Object Kind -eq 'KioskCable')) {
                    Wait-TdsHealth $paths $server.App "https://$($entry.Address):$httpsPort"
                }
            }
        }
        $launcher = Write-TdsLauncher $paths $links $network $ports
    } catch {
        Stop-TdsServers $paths
        throw
    }
    foreach ($label in $links.Keys) { Write-Host "$label  $($links[$label])" }
    Write-Host "Demo launcher: $launcher"
    if (!$NoOpen) { Invoke-Item -LiteralPath $launcher }
} finally {
    $lifecycle.Dispose()
}
