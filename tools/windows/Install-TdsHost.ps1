#Requires -Version 5.1
<#
.SYNOPSIS
Bootstraps a Temple Digital Services demo host on a fresh Windows 11 x64 PC.

.DESCRIPTION
Runs in the built-in Windows PowerShell 5.1 or in PowerShell 7. It:
  1. checks Windows 11 x64, a regular (not elevated) session, free disk space and winget;
  2. installs or upgrades PowerShell 7.4+, Git, Node.js LTS and Google Chrome through winget
     (each installer asks for administrator approval itself);
  3. clones the repository (shallow), or updates an existing clone with -Update;
  4. stops a running demo for the data root, runs Install-Runtime.ps1 (optionally importing
     the site CA), seeds fictional demo data on the first install only, optionally adds the
     firewall rules in an elevated window, and starts the demo.

Re-running is safe: installed tools are skipped, existing data is kept, and the checkout
is only changed with -Update. Do not run it on a PC whose demo runs from another checkout
with the same data root; pass a separate -DataRoot instead.

.EXAMPLE
powershell -ExecutionPolicy Bypass -File .\Install-TdsHost.ps1

.EXAMPLE
powershell -ExecutionPolicy Bypass -File .\Install-TdsHost.ps1 -SiteCA 'D:\private\site-ca.pfx' -ConfigureFirewall

.EXAMPLE
powershell -ExecutionPolicy Bypass -File .\Install-TdsHost.ps1 -Update
#>
[CmdletBinding()]
param(
    # Folder for the repository checkout.
    [string]$InstallPath = 'C:\TempleDigitalServices',
    # Branch or tag to install.
    [string]$Ref = 'main',
    [string]$RepoUrl = 'https://github.com/ruoshui-git/TempleDigitalServices.git',
    # Demo data root. Defaults to %LOCALAPPDATA%\TempleDigitalServices (the scripts' default).
    [string]$DataRoot,
    # Encrypted site CA backup (.pfx) to import. Install-Runtime prompts for its password.
    [string]$SiteCA,
    # Fetch the latest $Ref into an existing clean checkout before installing.
    [switch]$Update,
    # Add the scoped inbound firewall rules (opens one elevated window).
    [switch]$ConfigureFirewall,
    # How kiosks reach this host: lan, switch, cable, or none to use the Start-Demo default.
    [ValidateSet('lan', 'switch', 'cable', 'none')][string]$KioskHostLink = 'lan',
    # Comma-separated HTTPS origins of custom forms on sites other than ChMeetings (ChMeetings needs nothing).
    [string]$KioskFrameOrigins,
    # Install everything but do not start the demo.
    [switch]$NoStart,
    # Start without opening the launcher page.
    [switch]$NoOpen
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2.0

$MinPwsh = [version]'7.4.0'
$MinGit = [version]'2.30.0'
$MinNode = [version]'22.12.0'
$MinFreeBytes = 4GB

function Write-Step([string]$Message) { Write-Host "`n==> $Message" -ForegroundColor Cyan }
function Write-Note([string]$Message) { Write-Host "    $Message" }

function Invoke-Checked {
    param([string]$FilePath, [string[]]$Arguments, [string]$What)
    & $FilePath @Arguments
    if ($LASTEXITCODE -ne 0) { throw "$What failed (exit code $LASTEXITCODE)." }
}

function Update-SessionPath {
    $machine = [Environment]::GetEnvironmentVariable('Path', 'Machine')
    $user = [Environment]::GetEnvironmentVariable('Path', 'User')
    $extra = @(
        (Join-Path $env:ProgramFiles 'PowerShell\7'),
        (Join-Path $env:ProgramFiles 'Git\cmd'),
        (Join-Path $env:ProgramFiles 'nodejs')
    ) | Where-Object { Test-Path -LiteralPath $_ -PathType Container }
    $env:Path = (@($machine, $user) + $extra | Where-Object { $_ }) -join ';'
}

function Get-VersionFromText([string]$Text) {
    if ($Text -match '(\d+)\.(\d+)\.(\d+)') { return [version]"$($Matches[1]).$($Matches[2]).$($Matches[3])" }
    return $null
}

function Find-Command([string]$Name) {
    $command = Get-Command $Name -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($command) { return $command.Source }
    return $null
}

function Get-PwshVersion {
    $pwsh = Find-Command 'pwsh.exe'
    if (!$pwsh) { return $null }
    Get-VersionFromText (& $pwsh -NoLogo -NoProfile -NonInteractive -Command '$PSVersionTable.PSVersion.ToString()')
}

function Get-GitVersion {
    $git = Find-Command 'git.exe'
    if (!$git) { return $null }
    Get-VersionFromText (& $git --version)
}

function Get-NodeVersion {
    $node = Find-Command 'node.exe'
    if (!$node -or !(Find-Command 'npm.cmd')) { return $null }
    Get-VersionFromText (& $node --version)
}

function Get-ChromePath {
    foreach ($base in @($env:ProgramFiles, [Environment]::GetEnvironmentVariable('ProgramFiles(x86)'), $env:LOCALAPPDATA)) {
        if (!$base) { continue }
        $candidate = Join-Path $base 'Google\Chrome\Application\chrome.exe'
        if (Test-Path -LiteralPath $candidate -PathType Leaf) { return $candidate }
    }
    return $null
}

function Get-ChromeVersion {
    $chrome = Get-ChromePath
    if (!$chrome) { return $null }
    Get-VersionFromText (Get-Item -LiteralPath $chrome).VersionInfo.ProductVersion
}

function Install-Prerequisite {
    param([string]$Name, [string]$WingetId, [scriptblock]$GetVersion, [version]$Minimum, [string]$ManualHint)
    $version = & $GetVersion
    if ($version -and $version -ge $Minimum) {
        Write-Note "$Name $version found."
        return
    }
    $verb = if ($version) { 'upgrade' } else { 'install' }
    if ($version) { Write-Note "$Name $version is older than $Minimum; upgrading." }
    else { Write-Note "$Name not found; installing." }
    & winget $verb --id $WingetId --exact --source winget --accept-package-agreements --accept-source-agreements --disable-interactivity
    $code = $LASTEXITCODE
    Update-SessionPath
    $version = & $GetVersion
    if (!$version -or $version -lt $Minimum) {
        throw ("$Name $Minimum or later is still missing (winget exit code $code). $ManualHint " +
            'Then open a new PowerShell window and run this script again.')
    }
    Write-Note "$Name $version ready."
}

function Assert-Host {
    if ([Environment]::OSVersion.Platform -ne 'Win32NT') { throw 'This script runs on Windows only.' }
    if ([Environment]::OSVersion.Version.Build -lt 22000) { throw 'Windows 11 is required.' }
    $arch = $env:PROCESSOR_ARCHITEW6432
    if (!$arch) { $arch = $env:PROCESSOR_ARCHITECTURE }
    if ($arch -ne 'AMD64') { throw "An x64 PC is required (this PC reports $arch)." }
    $principal = [Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()
    if ($principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw ('Run this from a regular (not "Run as administrator") PowerShell window. ' +
            'The demo runtime belongs to the signed-in user; installers and the firewall step ask for approval when needed.')
    }
    foreach ($path in @($InstallPath, $script:ResolvedDataRoot)) {
        $drive = [IO.Path]::GetPathRoot($path)
        $info = [IO.DriveInfo]::new($drive)
        if ($info.AvailableFreeSpace -lt $MinFreeBytes) {
            throw ("Drive $drive has {0:N1} GB free; at least {1:N0} GB is needed." -f ($info.AvailableFreeSpace / 1GB), ($MinFreeBytes / 1GB))
        }
    }
    if (!(Find-Command 'winget.exe')) {
        throw ('winget was not found. Install or update "App Installer" from the Microsoft Store ' +
            '(ms-windows-store://pdp/?productid=9NBLGGH4NNS1), then run this script again.')
    }
}

function Get-NormalizedRepoUrl([string]$Url) {
    $Url.Trim().TrimEnd('/') -replace '\.git$', '' -replace '^git@github\.com:', 'https://github.com/'
}

function Sync-Repository {
    $git = Find-Command 'git.exe'
    if (!(Test-Path -LiteralPath $InstallPath)) {
        Write-Note "Cloning $Ref into $InstallPath."
        Invoke-Checked $git @('clone', '--depth', '1', '--branch', $Ref, '--single-branch', $RepoUrl, $InstallPath) 'git clone'
        return
    }
    if (!(Test-Path -LiteralPath (Join-Path $InstallPath '.git'))) {
        if (Get-ChildItem -LiteralPath $InstallPath -Force | Select-Object -First 1) {
            throw "$InstallPath exists and is not a Git checkout. Choose an empty or new -InstallPath."
        }
        Write-Note "Cloning $Ref into the empty folder $InstallPath."
        Invoke-Checked $git @('clone', '--depth', '1', '--branch', $Ref, '--single-branch', $RepoUrl, $InstallPath) 'git clone'
        return
    }
    $origin = (& $git -C $InstallPath remote get-url origin)
    if ($LASTEXITCODE -ne 0 -or (Get-NormalizedRepoUrl $origin) -ne (Get-NormalizedRepoUrl $RepoUrl)) {
        throw "$InstallPath is a checkout of a different repository ($origin)."
    }
    if (!$Update) {
        $head = (& $git -C $InstallPath rev-parse --short HEAD)
        Write-Note "Using the existing checkout at $head. Pass -Update to fetch the latest $Ref."
        return
    }
    $dirty = (& $git -C $InstallPath status --porcelain)
    if ($LASTEXITCODE -ne 0) { throw 'git status failed.' }
    if ($dirty) { throw "$InstallPath has local changes. Commit, move or discard them before -Update." }
    Write-Note "Fetching the latest $Ref."
    Invoke-Checked $git @('-C', $InstallPath, 'fetch', '--depth', '1', 'origin', $Ref) 'git fetch'
    # Stop the demo with the current scripts before its source changes underneath it.
    Write-Note 'Stopping a running demo for this data root (if any) before updating the source.'
    Invoke-ToolScript 'Stop-Demo.ps1' $script:DataArgs 'Stop-Demo.ps1'
    Invoke-Checked $git @('-C', $InstallPath, 'checkout', '--quiet', '--detach', 'FETCH_HEAD') 'git checkout'
    Write-Note "Checked out $((& $git -C $InstallPath rev-parse --short HEAD))."
}

function Invoke-ToolScript {
    param([string]$Script, [string[]]$Arguments, [string]$What)
    $path = Join-Path $InstallPath "tools\windows\$Script"
    if (!(Test-Path -LiteralPath $path -PathType Leaf)) { throw "$path is missing from the checkout." }
    $all = @('-NoLogo', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $path) + $Arguments
    Invoke-Checked $script:Pwsh $all $What
}

try {
    $script:ResolvedDataRoot = if ($DataRoot) { $DataRoot } else { Join-Path $env:LOCALAPPDATA 'TempleDigitalServices' }
    $resolve = { param($Path) $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($Path) }
    $InstallPath = & $resolve $InstallPath
    if ($SiteCA) {
        $SiteCA = & $resolve $SiteCA
        if (!(Test-Path -LiteralPath $SiteCA -PathType Leaf)) { throw "Site CA backup not found: $SiteCA" }
    }

    Write-Step 'Checking this PC'
    Assert-Host
    Update-SessionPath
    Write-Note 'Windows 11 x64, regular session, disk space and winget OK.'

    Write-Step 'Checking prerequisites'
    Install-Prerequisite 'PowerShell' 'Microsoft.PowerShell' ${function:Get-PwshVersion} $MinPwsh 'Install PowerShell 7 from https://aka.ms/powershell.'
    Install-Prerequisite 'Git' 'Git.Git' ${function:Get-GitVersion} $MinGit 'Install Git from https://git-scm.com/download/win.'
    Install-Prerequisite 'Node.js' 'OpenJS.NodeJS.LTS' ${function:Get-NodeVersion} $MinNode 'Install the Node.js LTS from https://nodejs.org.'
    Install-Prerequisite 'Google Chrome' 'Google.Chrome' ${function:Get-ChromeVersion} ([version]'1.0.0') 'Install Chrome from https://www.google.com/chrome.'
    $script:Pwsh = Find-Command 'pwsh.exe'

    $dataArgs = @()
    if ($DataRoot) { $dataArgs = @('-DataRoot', $DataRoot) }
    $script:DataArgs = $dataArgs

    Write-Step 'Getting the source'
    Sync-Repository

    # Seed fictional data per app, only for an app whose database does not exist yet, or when an
    # earlier run of this script stopped between installing and seeding that app. Existing data of
    # the other app is never reset.
    $seedApps = @()
    foreach ($app in @('service-desk', 'check-collect')) {
        $database = Join-Path $script:ResolvedDataRoot "data\$app\demo.sqlite"
        $pending = Join-Path $InstallPath ".git\tds-bootstrap-seed-pending-$app"
        $seedPending = (Test-Path -LiteralPath $pending -PathType Leaf) -and
            ("$(Get-Content -LiteralPath $pending -Raw)".Trim() -eq $script:ResolvedDataRoot)
        if ($seedPending -or !(Test-Path -LiteralPath $database -PathType Leaf)) {
            Set-Content -LiteralPath $pending -Value $script:ResolvedDataRoot -Encoding ASCII
            $seedApps += $app
        }
    }

    Write-Step 'Stopping a running demo for this data root (if any)'
    Invoke-ToolScript 'Stop-Demo.ps1' $dataArgs 'Stop-Demo.ps1'

    Write-Step 'Installing the runtime (downloads PHP, FrankenPHP, Composer, fonts; builds both apps)'
    $installArgs = @() + $dataArgs
    if ($SiteCA) { $installArgs += @('-SiteCA', $SiteCA); Write-Note 'You will be asked for the site CA backup password.' }
    Invoke-ToolScript 'Install-Runtime.ps1' $installArgs 'Install-Runtime.ps1'

    foreach ($app in @('service-desk', 'check-collect')) {
        if ($app -notin $seedApps) {
            Write-Step "Keeping the existing $app demo data"
            continue
        }
        Write-Step "Seeding fictional $app demo data (first install)"
        Invoke-ToolScript 'Reset-DemoData.ps1' ($dataArgs + @('-App', $app)) "Reset-DemoData.ps1 -App $app"
        Remove-Item -LiteralPath (Join-Path $InstallPath ".git\tds-bootstrap-seed-pending-$app") -Force
    }

    if ($ConfigureFirewall) {
        Write-Step 'Adding firewall rules (approve the administrator prompt)'
        $firewallArgs = @('-NoLogo', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File',
            "`"$(Join-Path $InstallPath 'tools\windows\Start-Demo.ps1')`"", '-ConfigureFirewall',
            '-DataRoot', "`"$($script:ResolvedDataRoot)`"")
        $process = Start-Process -FilePath $script:Pwsh -ArgumentList $firewallArgs -Verb RunAs -Wait -PassThru
        if ($process.ExitCode -ne 0) { throw "Firewall configuration failed (exit code $($process.ExitCode))." }
        Write-Note 'Firewall rules added. Run this step again if the network adapters change.'
    }

    if ($NoStart) {
        Write-Step 'Done. Start later with:'
        Write-Note "cd `"$InstallPath`"; .\tools\windows\Start-Demo.ps1 -KioskHostLink lan   (in PowerShell 7)"
        exit 0
    }

    Write-Step 'Starting the demo'
    if ($KioskFrameOrigins) { $env:TDS_KIOSK_FRAME_ORIGINS = $KioskFrameOrigins }
    $startArgs = @() + $dataArgs
    if ($KioskHostLink -ne 'none') { $startArgs += @('-KioskHostLink', $KioskHostLink) }
    if ($NoOpen) { $startArgs += '-NoOpen' }
    Invoke-ToolScript 'Start-Demo.ps1' $startArgs 'Start-Demo.ps1'

    Write-Step 'Done'
    Write-Note 'The launcher page lists the links, demo accounts and the generated demo password.'
    Write-Note "Stop:   cd `"$InstallPath`"; .\tools\windows\Stop-Demo.ps1   (in PowerShell 7)"
    Write-Note 'Update: run this script again with -Update.'
} catch {
    Write-Host "`nSetup stopped: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}
