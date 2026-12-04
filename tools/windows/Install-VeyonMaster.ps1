#Requires -Version 7.4
[CmdletBinding(SupportsShouldProcess)]
param(
    [string]$DataRoot,
    [switch]$RegisterKiosk,
    [ValidateNotNullOrEmpty()][string]$KioskAddress
)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -DisableNameChecking
Import-Module (Join-Path $PSScriptRoot 'lib/TdsKiosk.psm1') -DisableNameChecking

$paths = Get-TdsPaths $DataRoot
$kioskPaths = Get-TdsPaths (Join-Path $paths.Home 'kiosk')
$homePath = $kioskPaths.Home
$binaryPath = Join-Path $homePath 'veyon-master-4.11.6'
$cli = Join-Path $binaryPath 'veyon-cli.exe'
$record = Join-Path $homePath 'veyon-master.json'
$target = @()

if ($RegisterKiosk -or $KioskAddress) {
    if ($KioskAddress) {
        $KioskAddress = ConvertTo-TdsVeyonAddress $KioskAddress
    } else {
        $vm = Get-TdsManagedKioskVM
        if (!$vm -or $vm.State -ne 'Running') { throw 'Start the managed TDS-Kiosk VM or pass -KioskAddress for a physical kiosk.' }
        $adapter = @(Get-VMNetworkAdapter -VM $vm | Where-Object SwitchName -eq 'Default Switch')
        if ($adapter.Count -ne 1) { throw 'Expected one kiosk adapter on the Default Switch.' }
        $ipv4 = @($adapter[0].IPAddresses | Where-Object { $_ -match '^\d+\.\d+\.\d+\.\d+$' -and $_ -notlike '169.254.*' })
        if ($ipv4.Count -ne 1) { throw 'No single guest IPv4 reported. Read ip -4 addr in VMConnect and pass -KioskAddress.' }
        $KioskAddress = ConvertTo-TdsKioskIPv4 $ipv4[0]
        $hostAddress = Get-TdsKioskHostAddress
        $hostNetwork = Get-TdsNetwork | Where-Object { $_.Kind -eq 'DefaultSwitch' -and $_.Address -eq $hostAddress }
        if ($KioskAddress -eq $hostAddress -or (Get-TdsSubnet $KioskAddress $hostNetwork.PrefixLength) -ne $hostNetwork.Subnet) {
            throw 'The kiosk must have its own IPv4 address on the Default Switch subnet.'
        }
    }
    $locationUid = '{c2f322ce-ca5c-497f-8c6d-6a6b88d34a3c}'
    $target = @(
        @{ Type = 2; Name = 'Temple Digital Services'; Uid = $locationUid },
        @{ Type = 3; Name = 'TDS-Kiosk'; Uid = '{3c1ae605-ecda-4908-8ac9-a83bc4f7a5c1}';
            ParentUid = $locationUid; HostAddress = $KioskAddress }
    )
}

$operation = 'Prepare portable Veyon Master and Configurator, configure key-file auth and export the public key'
if ($target.Count) { $operation += " and register kiosk $KioskAddress" }
if (!$PSCmdlet.ShouldProcess($homePath, $operation)) { return }
Assert-TdsFirewallAdministrator
Initialize-TdsPrivateRoot $kioskPaths
Assert-TdsNoReparsePoints $record
Assert-TdsNoReparsePoints $binaryPath

# The upstream installer always registers the service and creates a firewall
# exception. Extract the operator tools and their DLLs without executing it.
if ((Get-Service -Name 'VeyonService' -ErrorAction SilentlyContinue) -or
    (Test-Path 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\App Paths\veyon-master.exe') -or
    (!(Test-Path -LiteralPath $record) -and (Test-Path 'HKLM:\SOFTWARE\Veyon Solutions\Veyon'))) {
    throw 'Existing Windows Veyon installation or configuration detected. Use a dedicated demo host.'
}
$operator = [Security.Principal.WindowsIdentity]::GetCurrent().User
if (Test-Path -LiteralPath $record) {
    Assert-TdsPrivateAcl $record
    $owner = Get-Content -LiteralPath $record -Raw | ConvertFrom-Json
    if ($owner.Operator -ne $operator.Value) { throw 'Run as the original Veyon operator.' }
}
$archive = Get-TdsKioskAsset veyonMaster
if (!(Test-Path -LiteralPath $binaryPath)) { $null = New-Item -ItemType Directory -Path $binaryPath }
Assert-TdsPrivateTree $binaryPath
$sevenZip = (Get-Command 7z.exe -CommandType Application).Source
& $sevenZip x -y -r "-o$binaryPath" '-x!$PLUGINSDIR/*' '-x!interception/*' $archive `
    veyon-master.exe veyon-configurator.exe veyon-cli.exe '*.dll' '*.qm' | Out-Null
if ($LASTEXITCODE -or !(Test-Path -LiteralPath $cli -PathType Leaf) -or
    !(Test-Path -LiteralPath (Join-Path $binaryPath 'platforms/qwindows.dll') -PathType Leaf)) {
    throw 'Failed to extract the verified Veyon operator programs and dependencies.'
}

function ConvertTo-TdsSortedJson([string]$Json) {
    function Sort-TdsNode($Node) {
        if ($Node -is [System.Collections.IDictionary]) {
            $sorted = [ordered]@{}
            foreach ($key in ($Node.Keys | Sort-Object { [string]$_ } -CaseSensitive)) { $sorted[$key] = Sort-TdsNode $Node[$key] }
            return $sorted
        }
        if ($Node -is [System.Collections.IList]) { return , @($Node | ForEach-Object { Sort-TdsNode $_ }) }
        return $Node
    }
    return ConvertTo-Json -InputObject (Sort-TdsNode (ConvertFrom-Json $Json -AsHashtable -NoEnumerate)) -Compress -Depth 20
}

function Invoke-VeyonCli {
    $output = @(& $cli @args 2>&1)
    $code = $LASTEXITCODE
    if (!$code) { return $output }
    # This setup deliberately runs Veyon without registering its Windows service (see KIOSK_SETUP).
    # `config set` stores the value and then fails only while applying the service autostart flag.
    # Accept exactly that case, and only when reading the key back proves the value was stored.
    if ($args.Count -ge 4 -and $args[0] -eq 'config' -and $args[1] -eq 'set' -and
        ($output -join "`n") -match 'Could not modify the autostart property for the Veyon Service') {
        $stored = (@(& $cli config get $args[2] 2>&1) -join "`n").Trim()
        $expected = [string]$args[3]
        if (!$LASTEXITCODE -and ($stored -ceq $expected -or
                ($args.Count -ge 5 -and $args[4] -eq 'json' -and
                (ConvertTo-TdsSortedJson $stored) -ceq (ConvertTo-TdsSortedJson $expected)))) {
            return $output
        }
    }
    throw "Veyon CLI $($args[0]) $($args[1]) failed (exit $code): $(($output | Select-Object -Last 2) -join ' ')"
}

$keyHome = Join-Path $homePath 'veyon-keys'
$privateBase = Join-Path $keyHome 'private'
$publicBase = Join-Path $keyHome 'public'
$privateKey = Join-Path $privateBase 'servicedesk/key'
$publicKey = Join-Path $publicBase 'servicedesk/key'
$export = Join-Path $homePath 'servicedesk-public.pem'
foreach ($path in $privateKey, $publicKey, $export) { Assert-TdsNoReparsePoints $path }
foreach ($directory in $privateBase, $publicBase) {
    $null = New-Item -ItemType Directory -Path $directory -Force
    Assert-TdsPrivateAcl $directory
}

# Save ownership before the first registry write so an interrupted run can resume.
if (!(Test-Path -LiteralPath $record)) {
    $recordBody = @{ Operator = $operator.Value } | ConvertTo-Json
    Write-TdsAtomicText $record $recordBody
}
Invoke-VeyonCli config set Authentication/Method 1 | Out-Null
Invoke-VeyonCli config set Authentication/PrivateKeyBaseDir $privateBase | Out-Null
Invoke-VeyonCli config set Authentication/PublicKeyBaseDir $publicBase | Out-Null
if (!(Test-Path -LiteralPath $privateKey -PathType Leaf)) {
    if (Test-Path -LiteralPath $publicKey) { throw 'Public key exists without a private key. Recover the original key before continuing.' }
    Invoke-VeyonCli authkeys create servicedesk | Out-Null
}
$acl = [Security.AccessControl.FileSecurity]::new()
$acl.SetOwner($operator)
$acl.SetAccessRuleProtection($true, $false)
$acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($operator, 'FullControl', 'Allow'))
Set-Acl -LiteralPath $privateKey -AclObject $acl
$keyAcl = Get-Acl -LiteralPath $privateKey
$keyRules = @($keyAcl.GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier]))
if (!$keyAcl.AreAccessRulesProtected -or $keyRules.Count -ne 1 -or $keyRules[0].IdentityReference.Value -ne $operator.Value) {
    throw 'The private key ACL was not restricted to the operator.'
}
if (!(Test-Path -LiteralPath $publicKey -PathType Leaf)) {
    Invoke-VeyonCli authkeys extract servicedesk | Out-Null
}
$temporary = "$export.$([guid]::NewGuid()).pem"
try {
    Invoke-VeyonCli authkeys export servicedesk/public $temporary | Out-Null
    # Veyon marks exported key files ReadOnly; clear it so the atomic replace and cleanup succeed.
    foreach ($file in $temporary, $export) {
        if ([IO.File]::Exists($file)) { [IO.File]::SetAttributes($file, [IO.File]::GetAttributes($file) -band -bnot [IO.FileAttributes]::ReadOnly) }
    }
    [IO.File]::Move($temporary, $export, $true)
} finally {
    if ([IO.File]::Exists($temporary)) {
        [IO.File]::SetAttributes($temporary, [IO.FileAttributes]::Normal)
        [IO.File]::Delete($temporary)
    }
}

$application = @{
    Type = 1; Name = '返回服务台 · Return to service desk'; Path = '/usr/local/bin/kiosk-return'
    Uid = '{f8eec578-1d15-4f62-a157-3f92eeb45f03}'
}
Invoke-VeyonCli config set DesktopServices/PredefinedApplications (ConvertTo-Json -InputObject @($application) -Compress) json | Out-Null
if ($target.Count) {
    Invoke-VeyonCli config set BuiltinDirectory/NetworkObjects (ConvertTo-Json -InputObject $target -Compress) json | Out-Null
}
Write-Host "Public key: $export"
Write-Host "Veyon Master: $(Join-Path $binaryPath 'veyon-master.exe')"
