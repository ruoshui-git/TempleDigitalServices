Set-StrictMode -Version Latest

function Get-TdsPaths([string]$DataRoot) {
    if (!$DataRoot) { $DataRoot = Join-Path $env:LOCALAPPDATA 'TempleDigitalServices' }
    $homePath = [IO.Path]::GetFullPath($DataRoot)
    $project = (Resolve-Path (Join-Path $PSScriptRoot '../../..')).Path
    $runtime = Join-Path $homePath 'runtime'
    $lock = Get-Content -Raw (Join-Path $project 'tools/runtime.lock.json') | ConvertFrom-Json -AsHashtable
    $binaryDir = Join-Path $runtime "frankenphp-$($lock.frankenphp.version)"
    @{
        Home = $homePath
        Project = $project
        Runtime = $runtime
        Lock = $lock
        BinaryDir = $binaryDir
        Php = Join-Path $binaryDir 'php.exe'
        Ini = Join-Path $binaryDir 'php.ini'
        FrankenPhp = Join-Path $binaryDir 'frankenphp.exe'
        Composer = Join-Path $runtime 'composer.phar'
        Data = Join-Path $homePath 'data'
        Run = Join-Path $homePath 'run'
        Logs = Join-Path $homePath 'logs'
        Caddy = Join-Path $homePath 'caddy'
        CA = Join-Path $homePath 'caddy/pki/authorities/local/root.crt'
        Apps = @('service-desk', 'check-collect')
    }
}

function Get-TdsAppPath($Paths, [string]$App) {
    Join-Path $Paths.Project "apps/$App"
}

function Enter-TdsLock($Paths) {
    Assert-TdsNoReparsePoints $Paths.Run
    New-Item -ItemType Directory -Force -Path $Paths.Run | Out-Null
    try {
        [IO.File]::Open((Join-Path $Paths.Run 'lifecycle.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
    } catch [IO.IOException] {
        throw 'Another demo lifecycle command is running for this data root.'
    }
}

function Receive-TdsAsset($Entry, [string]$Destination) {
    if ((Test-Path -LiteralPath $Destination -PathType Leaf) -and
        (Get-FileHash -LiteralPath $Destination).Hash -eq $Entry.sha256) {
        Write-Host "Verified $Destination"
        return
    }
    New-Item -ItemType Directory -Force -Path (Split-Path -Parent $Destination) | Out-Null
    $temporary = "$Destination.$([guid]::NewGuid()).download"
    try {
        Invoke-TdsNative 'curl.exe' @('--fail', '--silent', '--show-error', '--location', '--retry', '3',
            '--output', $temporary, $Entry.url)
        if ((Get-FileHash -LiteralPath $temporary).Hash -ne $Entry.sha256) {
            throw "SHA-256 verification failed for $($Entry.url)."
        }
        Move-Item -LiteralPath $temporary -Destination $Destination -Force
        Write-Host "Downloaded and verified $Destination"
    } finally {
        Remove-Item -LiteralPath $temporary -Force -ErrorAction SilentlyContinue
    }
}

function Invoke-TdsNative([string]$File, [string[]]$Arguments, [hashtable]$Environment = @{},
    [string]$WorkingDirectory) {
    $old = @{}
    if ($WorkingDirectory) { Push-Location -LiteralPath $WorkingDirectory }
    try {
        foreach ($name in $Environment.Keys) {
            $old[$name] = Get-Item -LiteralPath "Env:$name" -ErrorAction SilentlyContinue
            Set-TdsEnvironmentVariable $name $Environment[$name]
        }
        $PSNativeCommandUseErrorActionPreference = $false
        & $File @Arguments
        if ($LASTEXITCODE -ne 0) { throw "$([IO.Path]::GetFileName($File)) exited with code $LASTEXITCODE." }
    } finally {
        foreach ($name in $old.Keys) {
            Set-TdsEnvironmentVariable $name $old[$name]?.Value
        }
        if ($WorkingDirectory) { Pop-Location }
    }
}

function Set-TdsEnvironmentVariable([string]$Name, $Value) {
    if ($null -eq $Value) {
        Remove-Item -LiteralPath "Env:$Name" -ErrorAction SilentlyContinue
    } else {
        Set-Item -LiteralPath "Env:$Name" -Value $Value
    }
}

function Get-TdsChrome {
    foreach ($base in @($env:ProgramFiles, [Environment]::GetEnvironmentVariable('ProgramFiles(x86)'), $env:LOCALAPPDATA)) {
        if (!$base) { continue }
        $candidate = Join-Path $base 'Google/Chrome/Application/chrome.exe'
        if (Test-Path -LiteralPath $candidate -PathType Leaf) { return $candidate }
    }
    throw 'Google Chrome was not found in the system or per-user installation directories.'
}

function Get-TdsPhpEnvironment($Paths) {
    @{
        PHPRC = $Paths.Ini
        PHP_INI_SCAN_DIR = ''
        COMPOSER_HOME = Join-Path $Paths.Runtime 'composer-home'
        COMPOSER_CACHE_DIR = Join-Path $Paths.Runtime 'composer-cache'
    }
}

function Get-TdsAppEnvironment($Paths, [string]$DataDirectory, [switch]$Testing) {
    $environment = Get-TdsPhpEnvironment $Paths
    foreach ($name in 'APP_KEY', 'APP_PREVIOUS_KEYS', 'APP_ENV', 'APP_DEMO', 'TDS_DEMO_PASSWORD') {
        # Use the isolated app's .env even when the operator has other Laravel apps open.
        $environment[$name] = $null
    }
    $environment.APP_DEBUG = 'false'
    $environment.TDS_ENV_PATH = $DataDirectory
    $environment.LARAVEL_STORAGE_PATH = (Join-Path $DataDirectory 'storage').Replace('\', '/')
    $environment.APP_CONFIG_CACHE = Join-Path $DataDirectory 'config.php'
    $environment.DB_CONNECTION = 'sqlite'
    $environment.DB_DATABASE = if ($Testing) { ':memory:' } else {
        (Join-Path $DataDirectory 'demo.sqlite').Replace('\', '/')
    }
    $environment.DB_URL = ''
    $environment
}

function Assert-TdsNoReparsePoints([string]$Path) {
    for ($parent = $Path; $parent; $parent = [IO.Path]::GetDirectoryName($parent)) {
        $item = Get-Item -LiteralPath $parent -Force -ErrorAction SilentlyContinue
        if ($item -and ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
            throw "Refusing to use a reparse point in demo data: $parent"
        }
    }
}

function Assert-TdsDataDirectory($Paths, [string]$Directory) {
    $full = [IO.Path]::GetFullPath($Directory)
    $prefix = $Paths.Data.TrimEnd('\', '/') + [IO.Path]::DirectorySeparatorChar
    if (!$full.StartsWith($prefix, [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Refusing to reset a path outside the demo data root.'
    }
    Assert-TdsNoReparsePoints $full
    $marker = Join-Path $full '.tds-demo-data'
    if (!(Test-Path -LiteralPath $marker -PathType Leaf)) {
        throw "Refusing to reset a directory without .tds-demo-data: $full"
    }
    Assert-TdsNoReparsePoints $marker
    $full
}

function Initialize-TdsAppData([string]$Directory) {
    foreach ($relative in 'storage/app/private', 'storage/framework/cache/data', 'storage/framework/sessions',
        'storage/framework/views', 'storage/logs') {
        $path = Join-Path $Directory $relative
        Assert-TdsNoReparsePoints $path
        New-Item -ItemType Directory -Force -Path $path | Out-Null
    }
    $database = Join-Path $Directory 'demo.sqlite'
    Assert-TdsNoReparsePoints $database
    if (!(Test-Path -LiteralPath $database)) { [IO.File]::WriteAllBytes($database, [byte[]]@()) }
}

function Get-TdsSubnet([string]$Address, [int]$PrefixLength) {
    $bytes = [ipaddress]::Parse($Address).GetAddressBytes()
    for ($index = 0; $index -lt $bytes.Length; $index++) {
        $bits = [Math]::Clamp($PrefixLength - 8 * $index, 0, 8)
        $mask = (0xff -shl (8 - $bits)) -band 0xff
        $bytes[$index] = $bytes[$index] -band $mask
    }
    "$($bytes -join '.')/$PrefixLength"
}

function Get-TdsNetwork([switch]$LoopbackOnly) {
    if ($LoopbackOnly) { return }
    foreach ($adapter in Get-NetAdapter) {
        if ($adapter.Status -ne 'Up') { continue }
        $kind = if ($adapter.Name -eq 'vEthernet (Default Switch)') { 'DefaultSwitch' }
            elseif ([int]$adapter.NdisPhysicalMedium -in 1, 9) { 'WiFi' }
            else { continue }
        foreach ($address in Get-NetIPAddress -InterfaceIndex $adapter.ifIndex -AddressFamily IPv4 -ErrorAction SilentlyContinue) {
            if ($address.AddressState -ne 'Preferred' -or $address.SkipAsSource -or
                $address.IPAddress -like '169.254.*' -or $address.PrefixLength -eq 0) { continue }
            [pscustomobject]@{
                Kind = $kind
                Index = $adapter.ifIndex
                Interface = $adapter.Name
                Address = $address.IPAddress
                Subnet = Get-TdsSubnet $address.IPAddress $address.PrefixLength
            }
        }
    }
}

function Get-TdsPorts([int]$PortBase) {
    @{
        'service-desk' = @{ Http = $PortBase; Https = $PortBase + 1 }
        'check-collect' = @{ Http = $PortBase + 10; Https = $PortBase + 11 }
    }
}

function Get-TdsOrigins([string[]]$Addresses, [string]$Scheme, [int]$Port) {
    foreach ($address in $Addresses) { '{0}://{1}:{2}' -f $Scheme, $address, $Port }
}

function New-TdsCaddyfile($Paths, [string]$App, $Ports, [string[]]$Addresses) {
    $template = Get-Content -Raw (Join-Path $Paths.Project "infra/caddy/$App.Caddyfile")
    # Keep the Windows listeners TCP-only and config beneath the selected root.
    $template = $template.Replace('admin off', @'
admin off
	persist_config off
	servers {
		protocols h1 h2
	}
'@)
    if ($App -eq 'service-desk') {
        $template += @'

{$TDS_HTTP_SITES} {
	bind {$TDS_BIND_ADDRESSES}
	redir {$TDS_HTTPS_ORIGIN}{uri} 301
}
'@
    }
    $values = @{
        TDS_HTTPS_SITES = (Get-TdsOrigins $Addresses 'https' $Ports.Https) -join ', '
        TDS_HTTP_SITES = (Get-TdsOrigins $Addresses 'http' $Ports.Http) -join ', '
        TDS_BIND_ADDRESSES = $Addresses -join ' '
        TDS_PUBLIC_ROOT = (Join-Path (Get-TdsAppPath $Paths $App) 'public').Replace('\', '/')
        TDS_CA_STORAGE = $Paths.Caddy.Replace('\', '/')
        TDS_HTTPS_ORIGIN = "https://{http.request.host}:$($Ports.Https)"
    }
    $config = [regex]::Replace($template, '\{\$(TDS_[A-Z_]+)\}', {
        param($match)
        $values[$match.Groups[1].Value]
    })
    $destination = Join-Path $Paths.Run "$App.Caddyfile"
    Set-Content -LiteralPath $destination -Value $config -Encoding utf8NoBOM
    $destination
}

function Get-TdsOwnedProcess($Paths, [string]$PidFile) {
    if (!(Test-Path -LiteralPath $PidFile -PathType Leaf)) { return }
    try {
        $record = Get-Content -LiteralPath $PidFile -Raw | ConvertFrom-Json -AsHashtable
        $process = Get-Process -Id ([int]$record['id']) -ErrorAction SilentlyContinue
        if ($process -and $process.Path -eq $record['image'] -and
            [IO.Path]::GetDirectoryName($process.Path) -match '^.+[\\/]frankenphp-[\d.]+$' -and
            [IO.Path]::GetDirectoryName([IO.Path]::GetDirectoryName($process.Path)) -eq $Paths.Runtime -and
            [IO.Path]::GetFileName($process.Path) -eq 'frankenphp.exe' -and
            !$process.SafeHandle.IsInvalid -and
            $process.StartTime.ToUniversalTime().Ticks -eq $record['started']) { $process }
    } catch {
        Write-Verbose "Ignoring an unreadable or stale PID file: $PidFile"
    }
}

function Assert-TdsStopped($Paths) {
    foreach ($app in $Paths.Apps) {
        if (Get-TdsOwnedProcess $Paths (Join-Path $Paths.Run "$app.pid.json")) {
            throw 'A demo is already running for this data root. Run Stop-Demo.ps1 first.'
        }
    }
}

function Start-TdsServer($Paths, [string]$App, [string]$Config, [hashtable]$Environment) {
    $options = @{
        FilePath = $Paths.FrankenPhp
        ArgumentList = 'run --config "{0}" --adapter caddyfile' -f $Config
        WorkingDirectory = Get-TdsAppPath $Paths $App
        Environment = $Environment
        WindowStyle = 'Hidden'
        PassThru = $true
        RedirectStandardOutput = Join-Path $Paths.Logs "$App.stdout.log"
        RedirectStandardError = Join-Path $Paths.Logs "$App.stderr.log"
    }
    $process = Start-Process @options
    try {
        @{ id = $process.Id; image = $Paths.FrankenPhp; started = $process.StartTime.ToUniversalTime().Ticks } |
            ConvertTo-Json -Compress | Set-Content -LiteralPath (Join-Path $Paths.Run "$App.pid.json")
    } catch {
        if (!$process.HasExited) { $process.Kill(); $process.WaitForExit() }
        throw
    }
}

function Stop-TdsServers($Paths) {
    foreach ($app in $Paths.Apps) {
        $file = Join-Path $Paths.Run "$app.pid.json"
        if (!(Test-Path -LiteralPath $file -PathType Leaf)) { continue }
        $process = Get-TdsOwnedProcess $Paths $file
        if ($process) {
            if (!$process.HasExited) { $process.Kill() }
            if (!$process.WaitForExit(10000)) { throw "Timed out stopping $app." }
            Write-Host "Stopped $app."
        }
        Remove-Item -LiteralPath $file -Force
    }
}

function Wait-TdsHealth($Paths, [string]$App, [string]$Origin) {
    $timer = [Diagnostics.Stopwatch]::StartNew()
    $PSNativeCommandUseErrorActionPreference = $false
    do {
        $process = Get-TdsOwnedProcess $Paths (Join-Path $Paths.Run "$App.pid.json")
        if (!$process) { break }
        # Caddy's local CA has no revocation endpoint. Schannel still checks
        # the hostname and chain against the explicitly supplied CA file.
        $body = & curl.exe --silent --fail --noproxy '*' --max-time 3 --ssl-revoke-best-effort --cacert $Paths.CA "$Origin/up"
        if ($LASTEXITCODE -eq 0 -and $body -eq '{"status":"ok"}') {
            Write-Host "$App /up OK ($Origin, local CA)."
            return
        }
        Start-Sleep -Milliseconds 350
    } while ($timer.Elapsed.TotalSeconds -lt 45)
    throw "$App failed its HTTPS health check. See $(Join-Path $Paths.Logs "$App.stderr.log")."
}

function Get-TdsFirewallPlan($Network, $Ports, [string]$Program, [int]$PortBase) {
    $localPorts = @($Ports.Values | ForEach-Object { $_.Http; $_.Https } | Sort-Object)
    foreach ($entry in $Network) {
        @{
            Name = "TDS-Demo-$PortBase-$($entry.Index)-$($entry.Address)"
            DisplayName = "Temple Digital Services demo ($($entry.Interface), $($entry.Address))"
            Group = "Temple Digital Services demo $PortBase"
            InterfaceAlias = $entry.Interface
            LocalAddress = $entry.Address
            RemoteAddress = $entry.Subnet
            LocalPort = $localPorts
            Protocol = 'TCP'
            Program = $Program
            Direction = 'Inbound'
            Action = 'Allow'
            Enabled = 'True'
            Profile = 'Private,Public,Domain'
        }
    }
}

function Test-TdsFirewallRule($Plan) {
    $rule = Get-NetFirewallRule -Name $Plan.Name -ErrorAction SilentlyContinue
    if (!$rule -or $rule.Direction -ne 'Inbound' -or $rule.Action -ne 'Allow' -or $rule.Enabled -ne 'True') {
        return $false
    }
    $address = $rule | Get-NetFirewallAddressFilter
    $port = $rule | Get-NetFirewallPortFilter
    $interface = $rule | Get-NetFirewallInterfaceFilter
    $program = $rule | Get-NetFirewallApplicationFilter
    ($address.LocalAddress -join ',') -eq $Plan.LocalAddress -and
        ($address.RemoteAddress -join ',') -eq $Plan.RemoteAddress -and
        $port.Protocol -eq 'TCP' -and
        (($port.LocalPort | Sort-Object) -join ',') -eq ($Plan.LocalPort -join ',') -and
        ($interface.InterfaceAlias -join ',') -eq $Plan.InterfaceAlias -and $program.Program -eq $Plan.Program
}

function Set-TdsFirewallRules($Plan, [int]$PortBase) {
    $principal = [Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
    if (!$principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'Run -ConfigureFirewall from an elevated PowerShell window.'
    }
    $existing = @(Get-NetFirewallRule -Group "Temple Digital Services demo $PortBase" -ErrorAction SilentlyContinue)
    foreach ($desired in $Plan) {
        if (Test-TdsFirewallRule $desired) { continue }
        if (@($existing | ForEach-Object { $_.Name }) -contains $desired.Name) {
            Remove-NetFirewallRule -Name $desired.Name
        }
        New-NetFirewallRule @desired | Out-Null
    }
    foreach ($rule in $existing) {
        if ($rule.Name -notin @($Plan | ForEach-Object { $_.Name })) { $rule | Remove-NetFirewallRule }
    }
}

function Set-TdsCATrust([string]$Certificate, [switch]$Untrust) {
    $cert = [Security.Cryptography.X509Certificates.X509Certificate2]::new($Certificate)
    try {
        $path = "Cert:\CurrentUser\Root\$($cert.Thumbprint)"
        if ($Untrust) {
            if (Test-Path -LiteralPath $path) { Remove-Item -LiteralPath $path }
        } elseif (!(Test-Path -LiteralPath $path)) {
            Import-Certificate -FilePath $Certificate -CertStoreLocation 'Cert:\CurrentUser\Root' | Out-Null
        }
    } finally {
        $cert.Dispose()
    }
}

function Get-TdsLauncherLinks($Network, $Ports) {
    $desktop = '127.0.0.1'
    $wifi = @($Network | Where-Object Kind -eq 'WiFi' | Select-Object -ExpandProperty Address)
    $switch = @($Network | Where-Object Kind -eq 'DefaultSwitch' | Select-Object -ExpandProperty Address)
    $memberAddress = if ($wifi.Count) { $wifi[0] } else { $desktop }
    $kioskAddress = if ($switch.Count) { $switch[0] } else { $desktop }
    $sd = $Ports['service-desk'].Https
    $cc = $Ports['check-collect']
    [ordered]@{
        '员工工作台 · Employee console' = "https://127.0.0.1:$sd/login"
        '访客屏 · Visitor kiosk' = 'https://{0}:{1}/kiosk' -f $kioskAddress, $sd
        '收集员工作台 · Collector workspace' = "https://127.0.0.1:$($cc.Https)/login"
        '总秘书处 · General secretary' = "https://127.0.0.1:$($cc.Https)/login"
        '信众登记 · Member submission' = 'http://{0}:{1}/s/' -f $memberAddress, $cc.Http
    }
}

function Write-TdsLauncher($Paths, $Links) {
    $memberUrl = @($Links.Values)[-1]
    $vendor = Join-Path (Get-TdsAppPath $Paths 'check-collect') 'vendor/autoload.php'
    $qr = (Invoke-TdsNative $Paths.Php @((Join-Path $PSScriptRoot 'member-qr.php'), $vendor, $memberUrl) (
        Get-TdsPhpEnvironment $Paths)) -join [Environment]::NewLine
    $qr = $qr -replace '<\?xml[^>]*\?>', ''
    $rows = foreach ($label in $Links.Keys) {
        $url = [Net.WebUtility]::HtmlEncode($Links[$label])
        "<li>$label <a href=""$url"">$url</a></li>"
    }
    $accounts = foreach ($app in $Paths.Apps) {
        if (Test-Path -LiteralPath (Join-Path $Paths.Data "$app/.demo-seeded") -PathType Leaf) {
            if ($app -eq 'service-desk') {
                '<li>服务台 · Service Desk <code>employee@sd.example.test</code>, <code>admin@sd.example.test</code></li>'
            } else {
                '<li>支票登记 · Check Collect <code>collector@cc.example.test</code>, <code>secretary@cc.example.test</code>, <code>admin@cc.example.test</code></li>'
            }
        }
    }
    $accountSection = if ($accounts) {
        "<h2>演示账户 · Demo accounts</h2><ul>$($accounts -join '')</ul>" +
        '<p>密码在各应用的本地 <code>.env</code> 中。 <span lang="en">Find the passwords in the local <code>.env</code> files.</span></p>'
    }
    $tokens = Get-Content -Raw (Join-Path $Paths.Project 'packages/design/tokens.css')
    $tokens = ($tokens -split '@theme inline', 2)[0]
    $document = @"
<!doctype html>
<html lang="zh-CN">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>寺院数字化服务平台 · Temple Digital Services</title>
<style>
$tokens
body { background: var(--tds-bg); color: var(--tds-text); font: 15px/1.6 var(--tds-font-sans); }
main { max-width: 68ch; margin: 2rem auto; padding: 0 1rem; }
a { color: var(--tds-primary); overflow-wrap: anywhere; }
a:focus-visible { outline: 3px solid var(--tds-focus); outline-offset: 2px; }
li { margin-bottom: 0.5rem; }
</style>
<main>
<h1>寺院数字化服务平台 · Temple Digital Services</h1>
<ul>$($rows -join '')</ul>
<h2>信众登记二维码 · Member QR code</h2>
<div role="img" aria-label="信众登记二维码 · Member QR code">$qr</div>
<p>访客屏配对将在服务台流程中提供。 <span lang="en">Kiosk pairing will be available in the Service Desk workflow.</span></p>
$accountSection
</main>
</html>
"@
    $launcher = Join-Path $Paths.Home 'demo-launcher.html'
    Set-Content -LiteralPath $launcher -Value $document -Encoding utf8NoBOM
    $launcher
}
