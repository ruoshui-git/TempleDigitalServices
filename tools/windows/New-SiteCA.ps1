#Requires -Version 7.4
[CmdletBinding(SupportsShouldProcess)]
param([Parameter(Mandatory)][string]$BackupPath)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsDemo.psm1') -Force -DisableNameChecking
$parent = [IO.Path]::GetFullPath((Split-Path -Parent ([IO.Path]::GetFullPath($BackupPath, $PWD.ProviderPath))))
$name = Split-Path -Leaf $BackupPath
if ($name -notmatch '\A[^<>:"/\\|?*]+\.pfx\z') { throw 'Choose a new .pfx backup file.' }
Assert-TdsNoReparsePoints $parent
if (!(Test-Path -LiteralPath $parent -PathType Container)) { throw 'The backup directory must already exist.' }
$path = Join-Path (Get-TdsFinalPath $parent) $name
Assert-TdsOutsideCheckout $path
if (Get-TdsItem $path) { throw 'That backup path already exists. Choose a new .pfx file.' }
if (!$PSCmdlet.ShouldProcess($path, 'Create the password-protected site CA backup')) { return }

$password = Read-Host 'Backup password (at least 12 characters)' -AsSecureString
try {
    $confirmation = Read-Host 'Confirm backup password' -AsSecureString
    try {
        $certificate = New-TdsSiteCertificate
        try { Export-TdsSiteBackup $certificate $path $password $confirmation }
        finally { $certificate.Dispose() }
    } finally { $confirmation.Dispose() }
} finally { $password.Dispose() }
Write-Information "Site CA backup created at $path. Keep it offline." -InformationAction Continue
