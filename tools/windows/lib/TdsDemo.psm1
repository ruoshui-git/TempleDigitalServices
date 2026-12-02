Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Get-TdsPaths([string]$DataRoot) {
    $project = (Resolve-Path (Join-Path $PSScriptRoot '../../..')).Path
    $manifest = Join-Path $project 'standalone.json'
    $standalone = $null
    $apps = @('service-desk', 'check-collect')
    if (Test-Path -LiteralPath $manifest) {
        $standalone = Get-Content -LiteralPath $manifest -Raw | ConvertFrom-Json -AsHashtable
        if ($standalone.app -cnotin $apps -or $standalone.commit -cnotmatch '\A[0-9a-f]{40}\z') {
            throw 'Invalid standalone package manifest. Export a fresh package.'
        }
        if ($DataRoot) { throw 'Standalone packages keep their runtime under the package root. Omit -DataRoot.' }
        $DataRoot = Join-Path $project 'runtime-data'
        $apps = @($standalone.app)
    }
    if (!$DataRoot) { $DataRoot = Join-Path $env:LOCALAPPDATA 'TempleDigitalServices' }
    $homePath = [IO.Path]::GetFullPath($DataRoot)
    if ($DataRoot -cne $homePath -or $homePath -notmatch '^[A-Z]:\\[^\\]+(?:\\[^\\]+)*$' -or
        $homePath.Substring(2) -match '[:/]|[ .](\\|$)') {
        throw 'Use a canonical absolute local data root without a trailing separator.'
    }
    Assert-TdsNoReparsePoints $homePath
    for ($ancestor = $homePath; $ancestor; $ancestor = [IO.Path]::GetDirectoryName($ancestor)) {
        if (Get-TdsItem $ancestor) {
            if ((Get-TdsFinalPath $ancestor) -cne $ancestor) {
                throw 'Use the full data root path with its on-disk spelling.'
            }
            break
        }
    }
    $runtime = Join-Path $homePath 'runtime'
    $lock = Get-Content -Raw (Join-Path $project 'tools/runtime.lock.json') | ConvertFrom-Json -AsHashtable
    $binaryDir = Join-Path $runtime "frankenphp-$($lock.frankenphp.version)"
    @{
        Home = $homePath
        RootId = Get-TdsRootId $homePath
        Project = $project
        Runtime = $runtime
        Lock = $lock
        BinaryDir = $binaryDir
        Php = Join-Path $binaryDir 'php.exe'
        Ini = Join-Path $runtime 'demo-php.ini'
        FrankenPhp = Join-Path $binaryDir 'frankenphp.exe'
        Composer = Join-Path $runtime 'composer.phar'
        Data = Join-Path $homePath 'data'
        Run = Join-Path $homePath 'run'
        Logs = Join-Path $homePath 'logs'
        Caddy = Join-Path $homePath 'caddy'
        CA = Join-Path $homePath 'caddy/pki/authorities/local/root.crt'
        Apps = $apps
        Standalone = $standalone
    }
}

function Get-TdsRootId([string]$HomePath) {
    [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData(
        [Text.Encoding]::UTF8.GetBytes($HomePath.ToUpperInvariant())))
}

function Get-TdsAppPath($Paths, [string]$App) {
    Join-Path $Paths.Project "apps/$App"
}

function Enter-TdsLock($Paths) {
    Assert-TdsPrivateAcl $Paths.Home -Root
    Assert-TdsNoReparsePoints $Paths.Run
    New-Item -ItemType Directory -Force -Path $Paths.Run | Out-Null
    Assert-TdsPrivateAcl $Paths.Run
    $file = Join-Path $Paths.Run 'lifecycle.lock'
    Assert-TdsNoReparsePoints $file
    try {
        [IO.File]::Open($file, 'OpenOrCreate', 'ReadWrite', 'None')
    } catch [IO.IOException] {
        throw 'Another demo lifecycle command is running for this data root.'
    }
}

function Receive-TdsAsset($Entry, [string]$Destination) {
    Assert-TdsNoReparsePoints $Destination
    if ([uri]::new($Entry.url).Scheme -ne 'https') { throw 'Runtime downloads require HTTPS.' }
    if ((Test-Path -LiteralPath $Destination -PathType Leaf) -and
        (Get-FileHash -LiteralPath $Destination).Hash -eq $Entry.sha256) {
        Write-Host "Verified $Destination"
        return
    }
    New-Item -ItemType Directory -Force -Path (Split-Path -Parent $Destination) | Out-Null
    $temporary = "$Destination.$([guid]::NewGuid()).download"
    try {
        Invoke-TdsNative 'curl.exe' @('-q', '--proto', '=https', '--proto-redir', '=https',
            '--fail', '--silent', '--show-error', '--location', '--retry', '3',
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

function Install-TdsRuntimeArchive($Paths, [string]$Archive) {
    Assert-TdsNoReparsePoints $Paths.BinaryDir
    if (!(Get-TdsItem $Paths.BinaryDir)) {
        # Extract to a sibling so an interrupted unzip never publishes a runtime.
        $stage = "$($Paths.BinaryDir).$([guid]::NewGuid()).extract"
        try {
            Expand-Archive -LiteralPath $Archive -DestinationPath $stage
            [IO.Directory]::Move($stage, $Paths.BinaryDir)
        } finally {
            if ([IO.Directory]::Exists($stage)) {
                Remove-Item -LiteralPath $stage -Recurse -Force
            }
        }
    }

    # Compare every extracted payload to the verified ZIP and reject extra DLLs.
    $expected = [Collections.Generic.HashSet[string]]::new([StringComparer]::OrdinalIgnoreCase)
    $zip = [IO.Compression.ZipFile]::OpenRead($Archive)
    try {
        foreach ($entry in $zip.Entries) {
            if (!$entry.Name) { continue }
            $relative = $entry.FullName.Replace('/', '\')
            $null = $expected.Add($relative)
            $file = Join-Path $Paths.BinaryDir $relative
            Assert-TdsNoReparsePoints $file
            $stream = $entry.Open()
            try {
                $hash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData($stream))
                if ((Get-FileHash -LiteralPath $file).Hash -ne $hash) {
                    throw "Extracted runtime file differs from the pinned ZIP: $file"
                }
            } finally { $stream.Dispose() }
        }
    } finally { $zip.Dispose() }
    foreach ($item in Get-ChildItem -LiteralPath $Paths.BinaryDir -Force -Recurse) {
        $relative = [IO.Path]::GetRelativePath($Paths.BinaryDir, $item.FullName)
        if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -or
            (!$item.PSIsContainer -and !$expected.Contains($relative) -and $relative -notin 'php.ini', '.archive-sha256')) {
            throw "Unexpected entry in the extracted runtime: $($item.FullName)"
        }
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

function Invoke-TdsPdfSmoke($Paths, [string]$Output, [string]$Artifacts) {
    Write-Host '== Native Chrome PDF smoke (60 seconds per app) =='
    $smokes = Join-Path $Paths.Project 'tools/dev/pdf-smokes'
    New-Item -ItemType Directory -Path $Output | Out-Null
    foreach ($app in $Paths.Apps) {
        $environment = Get-TdsAppEnvironment $Paths (Join-Path $Paths.Data $app)
        $environment.APP_DEMO = 'true'
        $environment.LARAVEL_PDF_CHROME_BINARY = Get-TdsChrome
        $start = [Diagnostics.ProcessStartInfo]::new($Paths.Php)
        $start.WorkingDirectory = Get-TdsAppPath $Paths $app
        foreach ($argument in (Join-Path $smokes 'render.php'), $app, $Output) {
            $start.ArgumentList.Add($argument)
        }
        foreach ($name in $environment.Keys) {
            if ($null -eq $environment[$name]) { $null = $start.Environment.Remove($name) }
            else { $start.Environment[$name] = $environment[$name] }
        }
        $process = [Diagnostics.Process]::Start($start)
        try {
            if (!$process.WaitForExit(60000)) {
                $process.Kill($true)
                $process.WaitForExit()
                throw "$app PDF rendering exceeded 60 seconds."
            }
            if ($process.ExitCode -ne 0) { throw "$app PDF rendering exited with code $($process.ExitCode)." }
        } finally { $process.Dispose() }
    }
    if (Get-Command uv.exe -ErrorAction SilentlyContinue) {
        $venv = Join-Path (Split-Path -Parent $Output) 'pdf-venv'
        Invoke-TdsNative 'uv.exe' @('venv', $venv)
        $python = Join-Path $venv 'Scripts/python.exe'
        Invoke-TdsNative 'uv.exe' @('pip', 'install', '--python', $python, 'pymupdf==2.2', 'fonttools==4.69.1')
        Invoke-TdsNative $python @((Join-Path $smokes 'verify.py'), $Output)
    } else {
        Write-Warning 'uv unavailable. Checking PDF page counts and extracted text. Raster and glyph comparisons require uv.'
        Invoke-TdsNative $Paths.Php @((Join-Path $smokes 'verify-text.php'), $Output) (Get-TdsPhpEnvironment $Paths)
    }
    New-Item -ItemType Directory -Force -Path $Artifacts | Out-Null
    Get-ChildItem -LiteralPath $Output -File | Copy-Item -Destination $Artifacts -Force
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
    foreach ($name in 'APP_KEY', 'APP_PREVIOUS_KEYS', 'APP_ENV', 'APP_DEMO', 'TDS_DEMO_PASSWORD', 'TDS_CHMEETINGS_URL') {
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

function Get-TdsItem([string]$Path) {
    try { Get-Item -LiteralPath $Path -Force }
    catch [Management.Automation.ItemNotFoundException] { return }
}

function Assert-TdsNoReparsePoints([string]$Path) {
    $parent = [IO.Path]::GetDirectoryName($Path)
    if ($parent) { Assert-TdsNoReparsePoints $parent }
    $item = Get-TdsItem $Path
    if ($item -and ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        throw "Refusing to use a reparse point: $Path"
    }
}

function Get-TdsFinalPath([string]$Path) {
    if (!('Tds.NativePath' -as [type])) {
        Add-Type -TypeDefinition @'
using System;
using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Text;
using Microsoft.Win32.SafeHandles;

namespace Tds {
    public static class NativePath {
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern SafeFileHandle CreateFile(string path, uint access, uint sharing,
            IntPtr security, uint disposition, uint flags, IntPtr template);

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern uint GetFinalPathNameByHandle(SafeFileHandle handle, StringBuilder path,
            uint capacity, uint flags);

        public static string Resolve(string path) {
            // Open a file or directory without requesting read/write access to its contents.
            using (var handle = CreateFile(path, 0, 7, IntPtr.Zero, 3, 0x02000000, IntPtr.Zero)) {
                if (handle.IsInvalid) throw new Win32Exception();
                var buffer = new StringBuilder(32768);
                uint length = GetFinalPathNameByHandle(handle, buffer, (uint)buffer.Capacity, 0);
                if (length == 0 || length >= buffer.Capacity) throw new Win32Exception();
                return buffer.ToString();
            }
        }
    }
}
'@
    }
    $resolved = [Tds.NativePath]::Resolve($Path)
    if (!$resolved.StartsWith('\\?\') -or $resolved.StartsWith('\\?\UNC\')) {
        throw "Expected a local DOS path: $Path"
    }
    $resolved.Substring(4)
}

function Get-TdsPrivateSids {
    [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    'S-1-5-18' # SYSTEM
    'S-1-5-32-544' # Administrators
}

function Assert-TdsPrivateAcl([string]$Path, [switch]$Root) {
    $acl = Get-Acl -LiteralPath $Path
    $sids = @(Get-TdsPrivateSids)
    $allowed = $acl.GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier])
    if ($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $sids -or
        ($Root -and !$acl.AreAccessRulesProtected)) {
        throw "Demo data must be owned by the operator, SYSTEM or Administrators and have a private ACL: $Path"
    }
    foreach ($rule in $allowed) {
        if ($rule.IdentityReference.Value -notin $sids -or $rule.AccessControlType -ne 'Allow') {
            throw "Demo data has an unsafe ACL: $Path"
        }
    }
    foreach ($sid in $sids) {
        if (!($allowed | Where-Object {
            $_.IdentityReference.Value -eq $sid -and $_.FileSystemRights -eq 'FullControl' -and
                !($_.PropagationFlags -band [Security.AccessControl.PropagationFlags]::InheritOnly)
        })) { throw "Demo data is missing a required full-control grant: $Path" }
    }
}

function Initialize-TdsPrivateRoot($Paths) {
    Assert-TdsNoReparsePoints $Paths.Home
    $item = Get-TdsItem $Paths.Home
    if ($item -and !$item.PSIsContainer) { throw 'The data root must be a directory.' }
    if ($item) {
        if ((Get-Acl -LiteralPath $Paths.Home).GetOwner([Security.Principal.SecurityIdentifier]).Value -notin
            @(Get-TdsPrivateSids)) { throw 'The demo data root is owned by another user.' }
        try {
            Assert-TdsPrivateAcl $Paths.Home -Root
            return
        } catch {
            # Migrate an original installer root that still uses inherited access rules.
            $legacy = @($Paths.Apps | ForEach-Object {
                $marker = Join-Path $Paths.Data "$_/.tds-demo-data"
                Assert-TdsNoReparsePoints $marker
                if ((Get-TdsItem $marker) -and
                    (Get-Content -LiteralPath $marker -Raw).Trim() -ceq 'Temple Digital Services demo data') { $marker }
            })
            if (!$legacy.Count -and (Get-ChildItem -LiteralPath $Paths.Home -Force | Select-Object -First 1)) {
                throw 'Use an empty directory or an existing demo runtime as the data root.'
            }
        }
    }
    $acl = [Security.AccessControl.DirectorySecurity]::new()
    $acl.SetAccessRuleProtection($true, $false)
    foreach ($sid in Get-TdsPrivateSids) {
        $identity = [Security.Principal.SecurityIdentifier]::new($sid)
        $rule = [Security.AccessControl.FileSystemAccessRule]::new(
            $identity, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow')
        $acl.AddAccessRule($rule)
    }
    if ($item) {
        Set-Acl -LiteralPath $Paths.Home -AclObject $acl
    } else {
        $null = [IO.FileSystemAclExtensions]::CreateDirectory($acl, $Paths.Home)
    }
    Assert-TdsPrivateAcl $Paths.Home -Root
}

function Write-TdsAtomicText([string]$Path, [string]$Content) {
    Assert-TdsNoReparsePoints $Path
    $temporary = "$Path.$([guid]::NewGuid()).tmp"
    try {
        [IO.File]::WriteAllText($temporary, $Content, [Text.UTF8Encoding]::new($false))
        [IO.File]::Move($temporary, $Path, $true)
    } finally { [IO.File]::Delete($temporary) }
}

function Assert-TdsPrivateTree([string]$Path) {
    Assert-TdsNoReparsePoints $Path
    Assert-TdsPrivateAcl $Path
    foreach ($item in Get-ChildItem -LiteralPath $Path -Force -Recurse) {
        if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) {
            throw "Refusing to use a reparse point: $($item.FullName)"
        }
        Assert-TdsPrivateAcl $item.FullName
    }
}

function Assert-TdsDataDirectory($Paths, [string]$App, [switch]$Initialize) {
    if ($App -cnotin $Paths.Apps) { throw "Unknown demo app: $App" }
    $directory = Join-Path $Paths.Data $App
    Assert-TdsNoReparsePoints $directory
    $item = Get-TdsItem $directory
    if ($item -and (!$item.PSIsContainer -or (Get-TdsFinalPath $directory) -cne $directory)) {
        throw "Use the canonical data directory for $App."
    }
    $marker = Join-Path $directory '.tds-demo-data'
    Assert-TdsNoReparsePoints $marker
    $content = if (Get-TdsItem $marker) { Get-Content -LiteralPath $marker -Raw }
    if ($Initialize -and (($null -eq $content -and
            (!$item -or !(Get-ChildItem -LiteralPath $directory -Force | Select-Object -First 1))) -or
            ($content -and $content.Trim() -ceq 'Temple Digital Services demo data'))) {
        New-Item -ItemType Directory -Force -Path $directory | Out-Null
        Assert-TdsPrivateAcl $directory
        Write-TdsAtomicText $marker (@{ app = $App; root_id = $Paths.RootId } | ConvertTo-Json -Compress)
    } else {
        if (!$content) { throw "Missing demo data marker for $App. Run Install-Runtime.ps1 first." }
        $record = $content | ConvertFrom-Json -AsHashtable
        if ($record['app'] -cne $App -or $record['root_id'] -cne $Paths.RootId) {
            throw "Demo data marker belongs to another app or runtime root: $marker"
        }
        Assert-TdsPrivateAcl $directory
    }
    $directory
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
        $profile = if ($kind -eq 'WiFi' -and
            (Get-NetConnectionProfile -InterfaceIndex $adapter.ifIndex -ErrorAction SilentlyContinue |
                Where-Object NetworkCategory -eq 'DomainAuthenticated')) { 'Private,Domain' } else { 'Private' }
        foreach ($address in Get-NetIPAddress -InterfaceIndex $adapter.ifIndex -AddressFamily IPv4 -ErrorAction SilentlyContinue) {
            if ($address.AddressState -ne 'Preferred' -or $address.SkipAsSource -or
                $address.IPAddress -like '169.254.*' -or $address.PrefixLength -eq 0) { continue }
            [pscustomobject]@{
                Kind = $kind
                Index = $adapter.ifIndex
                Interface = $adapter.Name
                Address = $address.IPAddress
                PrefixLength = $address.PrefixLength
                Subnet = Get-TdsSubnet $address.IPAddress $address.PrefixLength
                Profile = $profile
            }
        }
    }
}

function Get-TdsPorts([int]$PortBase, [string[]]$Apps = @('service-desk', 'check-collect')) {
    $ports = @{}
    if ('service-desk' -in $Apps) {
        $ports['service-desk'] = @{ Http = $PortBase; Https = $PortBase + 1; Mock = $PortBase + 2 }
    }
    if ('check-collect' -in $Apps) {
        $http = if ($Apps.Count -eq 1) { $PortBase } else { $PortBase + 10 }
        $ports['check-collect'] = @{ Http = $http; Https = $http + 1 }
    }
    $ports
}

function Get-TdsListenerPorts($Ports) {
    $Ports.Values | ForEach-Object { $_.Values } | Sort-Object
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
    if ($App -eq 'service-desk') {
        $values.TDS_MOCK_SITES = (Get-TdsOrigins $Addresses 'https' $Ports.Mock) -join ', '
        $values.TDS_KIOSK_ANCESTORS = (Get-TdsOrigins $Addresses 'https' $Ports.Https) -join ' '
        $values.TDS_MOCK_ROOT = (Join-Path $Paths.Project 'infra/mock-form').Replace('\', '/')
        $values.TDS_DESIGN_ROOT = (Join-Path $Paths.Project 'packages/design').Replace('\', '/')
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
    Assert-TdsNoReparsePoints $PidFile
    if (!(Get-TdsItem $PidFile)) { return }
    $process = $null
    try {
        $record = Get-Content -LiteralPath $PidFile -Raw | ConvertFrom-Json -AsHashtable
        if ($record['id'] -isnot [long] -or $record['id'] -le 0 -or $record['id'] -gt [int]::MaxValue -or
            $record['started'] -isnot [long] -or $record['started'] -le 0 -or $record['image'] -isnot [string]) {
            throw 'Malformed process record.'
        }
        try { $process = Get-TdsProcessById ([int]$record['id']) }
        catch [ArgumentException] { return } # The PID does not exist.
        if ($process.HasExited -or $process.StartTime.ToUniversalTime().Ticks -ne $record['started']) { return }
        # MainModule is intentionally read without the PowerShell Path adapter, which can
        # hide access errors. Keep the handle open through the stop to avoid PID reuse.
        if ($process.SafeHandle.IsInvalid) { throw 'Could not open the process handle.' }
        $image = Get-TdsFinalPath $process.MainModule.FileName
        $binary = [IO.Path]::GetDirectoryName($image)
        if ([IO.Path]::GetFileName($binary) -notmatch '^frankenphp-[\d.]+$' -or
            [IO.Path]::GetDirectoryName($binary) -ne (Get-TdsFinalPath $Paths.Runtime) -or
            [IO.Path]::GetFileName($image) -ne 'frankenphp.exe') { return }
        if ($record['image'] -notmatch ('^' + [regex]::Escape($Paths.Runtime) + '\\frankenphp-[\d.]+\\frankenphp\.exe$')) {
            throw 'Process record names an image outside this runtime.'
        }
        Assert-TdsNoReparsePoints $record['image']
        if ($image -ne (Get-TdsFinalPath $record['image'])) { return }
        $owned = $process
        $process = $null
        $owned
    } catch {
        if ($process) {
            try { if ($process.HasExited) { return } } catch { }
        }
        throw "Cannot verify demo process ownership. Keeping '$PidFile'. $($_.Exception.Message)"
    } finally {
        if ($process) { $process.Dispose() }
    }
}

function Get-TdsProcessById([int]$Id) {
    [Diagnostics.Process]::GetProcessById($Id)
}

function Assert-TdsStopped($Paths) {
    foreach ($app in $Paths.Apps) {
        $process = Get-TdsOwnedProcess $Paths (Join-Path $Paths.Run "$app.pid.json")
        if ($process) {
            $process.Dispose()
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
        $record = @{ id = $process.Id; image = $Paths.FrankenPhp; started = $process.StartTime.ToUniversalTime().Ticks }
        Write-TdsAtomicText (Join-Path $Paths.Run "$App.pid.json") ($record | ConvertTo-Json -Compress)
    } catch {
        if (!$process.HasExited) { $process.Kill($true); $process.WaitForExit() }
        throw
    } finally { $process.Dispose() }
}

function Stop-TdsServers($Paths) {
    $records = @{}
    try {
        # Resolve every record before stopping either app. Ambiguity aborts the operation.
        foreach ($app in $Paths.Apps) {
            $file = Join-Path $Paths.Run "$app.pid.json"
            if (Get-TdsItem $file) { $records[$app] = Get-TdsOwnedProcess $Paths $file }
        }
        foreach ($app in $records.Keys) {
            $process = $records[$app]
            if ($process) {
                if (!$process.HasExited) { $process.Kill($true) }
                if (!$process.WaitForExit(10000)) { throw "Timed out stopping $app." }
                Write-Host "Stopped $app."
            }
            Remove-Item -LiteralPath (Join-Path $Paths.Run "$app.pid.json") -Force
        }
    } finally {
        foreach ($process in $records.Values) { if ($process) { $process.Dispose() } }
    }
}

function Wait-TdsHealth($Paths, [string]$App, [string]$Origin) {
    $timer = [Diagnostics.Stopwatch]::StartNew()
    $PSNativeCommandUseErrorActionPreference = $false
    do {
        $process = Get-TdsOwnedProcess $Paths (Join-Path $Paths.Run "$App.pid.json")
        if (!$process) { break }
        $process.Dispose()
        # Caddy's local CA has no revocation endpoint. Schannel still checks
        # the hostname and chain against the explicitly supplied CA file.
        $body = & curl.exe -q --proto '=https' --silent --fail --noproxy '*' --max-time 3 --ssl-revoke-best-effort --cacert $Paths.CA "$Origin/up"
        if ($LASTEXITCODE -eq 0 -and $body -eq '{"status":"ok"}') {
            Write-Host "$App /up OK ($Origin, local CA)."
            return
        }
        Start-Sleep -Milliseconds 350
    } while ($timer.Elapsed.TotalSeconds -lt 45)
    throw "$App failed its HTTPS health check. See $(Join-Path $Paths.Logs "$App.stderr.log")."
}

function Get-TdsFirewallGroup($Paths, [int]$PortBase) {
    "TDS-Demo-$($Paths.RootId)-$PortBase"
}

function Get-TdsFirewallPlan($Paths, $Network, $Ports, [int]$PortBase) {
    $localPorts = @(Get-TdsListenerPorts $Ports)
    $group = Get-TdsFirewallGroup $Paths $PortBase
    foreach ($entry in $Network) {
        $ip = [ipaddress]::Parse($entry.Address)
        if ($ip.AddressFamily -ne 'InterNetwork' -or $ip.ToString() -ne $entry.Address -or
            $entry.PrefixLength -notin (1..32)) { throw 'Invalid firewall IPv4 address or prefix.' }
        $profile = if ($entry.Kind -eq 'DefaultSwitch' -and $entry.Interface -ceq 'vEthernet (Default Switch)') {
            'Public'
        } elseif ($entry.Kind -eq 'WiFi' -and $entry.Profile -in 'Private', 'Private,Domain') {
            $entry.Profile
        } else { throw 'Unexpected firewall adapter or profile.' }
        @{
            Name = "$group-$($entry.Index)-$($entry.Address)"
            DisplayName = "Temple Digital Services demo ($($entry.Interface), $($entry.Address))"
            Group = $group
            InterfaceAlias = $entry.Interface
            LocalAddress = $entry.Address
            RemoteAddress = Get-TdsSubnet $entry.Address $entry.PrefixLength
            LocalPort = $localPorts
            Protocol = 'TCP'
            Program = $Paths.FrankenPhp
            Direction = 'Inbound'
            Action = 'Allow'
            Enabled = 'True'
            Profile = $profile
        }
    }
}

function Test-TdsFirewallRule($Plan) {
    $rule = Get-NetFirewallRule -Name $Plan.Name -ErrorAction SilentlyContinue
    if (!$rule -or $rule.Group -ne $Plan.Group -or $rule.Direction -ne 'Inbound' -or
        $rule.Action -ne 'Allow' -or $rule.Enabled -ne 'True' -or
        (([string]$rule.Profile -split ',\s*' | Sort-Object) -join ',') -ne
        (($Plan.Profile -split ',' | Sort-Object) -join ',')) {
        return $false
    }
    $address = $rule | Get-NetFirewallAddressFilter
    $port = $rule | Get-NetFirewallPortFilter
    $interface = $rule | Get-NetFirewallInterfaceFilter
    $program = $rule | Get-NetFirewallApplicationFilter
    ($address.LocalAddress -join ',') -in @($Plan.LocalAddress, "$($Plan.LocalAddress)/32") -and
        (ConvertTo-TdsFirewallSubnet ($address.RemoteAddress -join ',')) -eq $Plan.RemoteAddress -and
        $port.Protocol -eq 'TCP' -and
        (($port.LocalPort | Sort-Object) -join ',') -eq (($Plan.LocalPort | Sort-Object) -join ',') -and
        ($interface.InterfaceAlias -join ',') -eq $Plan.InterfaceAlias -and $program.Program -eq $Plan.Program
}

function ConvertTo-TdsFirewallSubnet([string]$Address) {
    # NetSecurity can return IPv4 subnets using a dotted mask.
    if ($Address -match '^(?<ip>[\d.]+)/(?<mask>\d+\.\d+\.\d+\.\d+)$') {
        $ip = $Matches.ip
        $bits = -join ([ipaddress]::Parse($Matches.mask).GetAddressBytes() | ForEach-Object {
            [Convert]::ToString($_, 2).PadLeft(8, '0')
        })
        if ($bits -match '^1+0*$') { return "$ip/$($bits.TrimEnd('0').Length)" }
    }
    if ($Address -match '^\d+\.\d+\.\d+\.\d+$') { return "$Address/32" }
    $Address
}

function Assert-TdsFirewallAdministrator {
    $principal = [Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
    if (!$principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'Run firewall configuration from an elevated PowerShell window.'
    }
}

function Set-TdsFirewallRules($Paths, $Plan, [int]$PortBase) {
    Assert-TdsFirewallAdministrator
    $group = Get-TdsFirewallGroup $Paths $PortBase
    $existing = @(Get-NetFirewallRule -Group $Group -ErrorAction SilentlyContinue)
    foreach ($desired in $Plan) {
        if (Test-TdsFirewallRule $desired) { continue }
        if (@($existing | ForEach-Object { $_.Name }) -contains $desired.Name) {
            $existing | Where-Object Name -eq $desired.Name | Remove-NetFirewallRule
        }
        New-NetFirewallRule @desired | Out-Null
    }
    foreach ($rule in $existing) {
        if ($rule.Name -notin @($Plan | ForEach-Object { $_.Name })) { $rule | Remove-NetFirewallRule }
    }
    # Older rules shared a group across roots. Match their program as well before removing them.
    $legacyProgram = '^' + [regex]::Escape($Paths.Runtime) + '\\frankenphp-[\d.]+\\frankenphp\.exe$'
    foreach ($rule in Get-NetFirewallRule -Group "Temple Digital Services demo $PortBase" -ErrorAction SilentlyContinue) {
        if ($rule.Name -like "TDS-Demo-$PortBase-*" -and
            ($rule | Get-NetFirewallApplicationFilter).Program -match $legacyProgram) {
            $rule | Remove-NetFirewallRule
        }
    }
}

function Get-TdsLocalCA([string]$Certificate) {
    Assert-TdsNoReparsePoints $Certificate
    $cert = [Security.Cryptography.X509Certificates.X509Certificate2]::CreateFromPem(
        [IO.File]::ReadAllText($Certificate))
    try {
        $constraints = $cert.Extensions['2.5.29.19']
        if ($cert.Subject -cnotmatch '^CN=Caddy Local Authority - \d{4} ECC Root$' -or
            $constraints -isnot [Security.Cryptography.X509Certificates.X509BasicConstraintsExtension] -or
            !$constraints.CertificateAuthority -or
            [Convert]::ToHexString($cert.SubjectName.RawData) -ne [Convert]::ToHexString($cert.IssuerName.RawData) -or
            $cert.SignatureAlgorithm.Value -ne '1.2.840.10045.4.3.2') {
            throw 'Expected the self-signed Caddy ECC local CA.'
        }
        # Verify the certificate's actual signature with its own key.
        $encoded = [System.Formats.Asn1.AsnReader]::new($cert.RawData, 'DER')
        $sequence = $encoded.ReadSequence()
        $tbs = $sequence.ReadEncodedValue().ToArray()
        $null = $sequence.ReadSequence()
        $unusedBits = 0
        $signature = $sequence.ReadBitString([ref]$unusedBits)
        $sequence.ThrowIfNotEmpty()
        $encoded.ThrowIfNotEmpty()
        $key = [Security.Cryptography.X509Certificates.ECDsaCertificateExtensions]::GetECDsaPublicKey($cert)
        try {
            if (!$key -or $unusedBits -ne 0 -or !$key.VerifyData($tbs, $signature,
                [Security.Cryptography.HashAlgorithmName]::SHA256, 'Rfc3279DerSequence')) {
                throw 'The Caddy local CA signature does not verify.'
            }
        } finally { if ($key) { $key.Dispose() } }
        $cert
    } catch {
        $cert.Dispose()
        throw
    }
}

function Open-TdsCurrentUserRoot {
    $store = [Security.Cryptography.X509Certificates.X509Store]::new('Root', 'CurrentUser')
    try {
        $store.Open('ReadWrite,OpenExistingOnly')
        $store
    } catch { $store.Dispose(); throw }
}

function Set-TdsCATrust($Paths, [switch]$Untrust) {
    $state = Join-Path $Paths.Home 'trusted-ca.json'
    Assert-TdsNoReparsePoints $state
    $thumbprints = @()
    if (Get-TdsItem $state) {
        Assert-TdsPrivateAcl $state
        $record = Get-Content -LiteralPath $state -Raw | ConvertFrom-Json -AsHashtable
        $thumbprints = @($record['thumbprints'])
        if ($record['root_id'] -cne $Paths.RootId -or ($thumbprints | Where-Object { $_ -cnotmatch '^[A-F0-9]{40}$' })) {
            throw 'Invalid local CA trust record.'
        }
    }
    if ($Untrust -and !$thumbprints.Count) { return }
    $cert = if (!$Untrust) {
        Assert-TdsPrivateTree $Paths.Caddy
        Get-TdsLocalCA $Paths.CA
    }
    try {
        $store = Open-TdsCurrentUserRoot
        try {
            if ($Untrust) {
                foreach ($trusted in @($store.Certificates)) {
                    try {
                        if ($trusted.Thumbprint -cin $thumbprints) { $store.Remove($trusted) }
                    } finally { $trusted.Dispose() }
                }
                Remove-Item -LiteralPath $state -Force
            } else {
                if ($store.Certificates.Contains($cert) -and $cert.Thumbprint -cnotin $thumbprints) {
                    Write-Host 'This CA is already trusted outside this runtime trust record.'
                    return
                }
                $thumbprints = @($thumbprints + $cert.Thumbprint | Sort-Object -Unique)
                Write-TdsAtomicText $state (@{ root_id = $Paths.RootId; thumbprints = $thumbprints } | ConvertTo-Json -Compress)
                $store.Add($cert)
            }
        } finally { $store.Dispose() }
    } finally { if ($cert) { $cert.Dispose() } }
}

function Get-TdsMemberEnvironment($Network, $Ports, [string]$LanAddress, [string]$MemberOrigin) {
    $wifi = @($Network | Where-Object Kind -eq 'WiFi' | Select-Object -ExpandProperty Address)
    if (!$MemberOrigin) {
        $address = if ($LanAddress) { $LanAddress } elseif ($wifi.Count) { $wifi[0] } else { '127.0.0.1' }
        $MemberOrigin = 'http://{0}:{1}' -f $address, $Ports.Http
    }
    $addresses = @('127.0.0.1') + @($Network | Select-Object -ExpandProperty Address -Unique)
    $allowed = @(Get-TdsOrigins $addresses 'http' $Ports.Http) + @(Get-TdsOrigins $addresses 'https' $Ports.Https)
    if ($MemberOrigin -cnotin $allowed) {
        throw '-MemberOrigin (or TDS_MEMBER_ORIGIN) must exactly match an enabled Check Collect listener origin.'
    }
    @{
        TDS_MEMBER_ORIGIN = $MemberOrigin
        TDS_MEMBER_ORIGINS = $allowed -join ','
    }
}

function Get-TdsDemoMemberSlug($Paths, [hashtable]$Environment) {
    $source = Get-TdsAppPath $Paths 'check-collect'
    try {
        $result = @(Invoke-TdsNative $Paths.Php @('artisan', 'tds:demo-member-slug', '--no-ansi') $Environment $source)
    } catch {
        throw 'Could not read the active Check Collect collection location. Provision the fictional demo data with Reset-DemoData.ps1 -App check-collect before starting.'
    }
    if ($result.Count -ne 1 -or $result[0] -cnotmatch '\A[a-z2-7]{10}\z') {
        throw 'Check Collect did not return a valid active collection location slug.'
    }
    $result[0]
}

function Get-TdsLauncherLinks($Network, $Ports, [string]$LanAddress, [string]$MemberOrigin, [string]$MemberSlug) {
    $switch = @($Network | Where-Object Kind -eq 'DefaultSwitch' | Select-Object -ExpandProperty Address)
    $kioskAddress = if ($LanAddress) { $LanAddress } elseif ($switch.Count) { $switch[0] } else { '127.0.0.1' }
    $links = [ordered]@{}
    if ($Ports.ContainsKey('service-desk')) {
        $sd = $Ports['service-desk'].Https
        $links['员工工作台 · Employee console'] = "https://127.0.0.1:$sd/login"
        $links['访客屏 · Visitor kiosk'] = 'https://{0}:{1}/kiosk' -f $kioskAddress, $sd
    }
    if ($Ports.ContainsKey('check-collect')) {
        $cc = $Ports['check-collect']
        $links['收集员工作台 · Collector workspace'] = "https://127.0.0.1:$($cc.Https)/login"
        $links['总秘书处 · General secretary'] = "https://127.0.0.1:$($cc.Https)/login"
        if ($MemberSlug) { $links['信众登记 · Member submission'] = "$MemberOrigin/s/$MemberSlug" }
    }
    $links
}

function Write-TdsLauncher($Paths, $Links, $Network, $Ports) {
    $memberUrl = $Links['信众登记 · Member submission']
    $memberSection = if ($memberUrl) {
        $vendor = Join-Path (Get-TdsAppPath $Paths 'check-collect') 'vendor/autoload.php'
        $qr = (Invoke-TdsNative $Paths.Php @((Join-Path $PSScriptRoot 'member-qr.php'), $vendor, $memberUrl) (
            Get-TdsPhpEnvironment $Paths)) -join [Environment]::NewLine
        $qr = $qr -replace '<\?xml[^>]*\?>', ''
        @"
<h2>信众登记二维码 · Member QR code</h2>
<div role="img" aria-label="信众登记二维码 · Member QR code">$qr</div>
"@
    }
    $kioskSection = if ('service-desk' -in $Paths.Apps) {
        @'
<h2>访客屏配对 · Kiosk pairing</h2>
<p>使用管理员账户登录员工工作台，选择演示工作站并点击「生成配对码」。打开访客屏，在 10 分钟内输入配对码并点击「配对访客屏」。</p>
<p lang="en">Sign in to the Employee console as admin, select the demo workstation and click Issue pairing code. Open the Visitor kiosk, enter the code within 10 minutes and click Pair kiosk.</p>
'@
    }
    $rows = foreach ($label in $Links.Keys) {
        $url = [Net.WebUtility]::HtmlEncode($Links[$label])
        "<li>$label <a href=""$url"">$url</a></li>"
    }
    $lanRows = foreach ($entry in $Network) {
        $label = [Net.WebUtility]::HtmlEncode($entry.Interface)
        $kiosk = 'https://{0}:{1}/kiosk' -f $entry.Address, $Ports['service-desk'].Https
        $member = 'http://{0}:{1}{2}' -f $entry.Address, $Ports['check-collect'].Http, ([uri]$memberUrl).AbsolutePath
        "<li>$label ($($entry.Address)) · <a href=""$kiosk"">访客屏 · Visitor kiosk</a> · <a href=""$member"">信众登记 · Member submission</a></li>"
    }
    $lanSection = if ($lanRows) { "<h2>局域网地址 · LAN addresses</h2><ul>$($lanRows -join '')</ul>" }
    $accounts = foreach ($app in $Paths.Apps) {
        $envFile = Join-Path $Paths.Data "$app/.env"
        $autoload = Join-Path (Get-TdsAppPath $Paths $app) 'vendor/autoload.php'
        Assert-TdsNoReparsePoints $envFile
        Assert-TdsPrivateAcl $envFile
        $password = Invoke-TdsNative $Paths.Php @((Join-Path $Paths.Project 'tools/demo-password.php'), $autoload, $envFile) (
            Get-TdsPhpEnvironment $Paths)
        $password = [Net.WebUtility]::HtmlEncode($password)
        $users = if ($app -eq 'service-desk') {
            '服务台 · Service Desk <code>employee@sd.example.test</code>, <code>admin@sd.example.test</code>'
        } else {
            '支票登记 · Check Collect <code>collector@cc.example.test</code>, <code>secretary@cc.example.test</code>, <code>admin@cc.example.test</code>'
        }
        "<li>$users<details><summary>显示本机演示密码 · Show local demo password</summary><code>$password</code></details></li>"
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
$lanSection
$memberSection
$kioskSection
<h2>演示账户 · Demo accounts</h2>
<ul>$($accounts -join '')</ul>
</main>
</html>
"@
    $launcher = Join-Path $Paths.Home 'demo-launcher.html'
    Write-TdsAtomicText $launcher $document
    Assert-TdsPrivateAcl $launcher
    $launcher
}
