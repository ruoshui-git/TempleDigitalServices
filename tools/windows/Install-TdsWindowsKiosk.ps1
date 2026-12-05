[CmdletBinding(SupportsShouldProcess, DefaultParameterSetName = 'Install')]
param(
    [Parameter(ParameterSetName = 'Install')][string]$HostName,
    [Parameter(ParameterSetName = 'Install')][string]$KioskUrl,
    [Parameter(Mandatory, ParameterSetName = 'Install')][string]$Fingerprint,
    [Parameter(ParameterSetName = 'Install')][string]$CertificatePath,
    [Parameter(ParameterSetName = 'Install')][switch]$NoChMeetings,
    [Parameter(ParameterSetName = 'Install')][switch]$NeverSleep,
    [Parameter(Mandatory, ParameterSetName = 'Remove')][switch]$Remove
)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'lib/TdsWindowsKiosk.psm1') -Force -DisableNameChecking
$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
try {
    $principal = [Security.Principal.WindowsPrincipal]::new($identity)
    if (!$WhatIfPreference -and !$principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'Run this script from an elevated, 64-bit PowerShell window.'
    }
} finally { $identity.Dispose() }
Assert-TdsWindowsKioskPlatform

$root = Join-Path ([Environment]::GetFolderPath('CommonApplicationData')) 'TempleDigitalServices/kiosk'
$paths = Get-TdsWindowsKioskPaths $root
$managed = [IO.File]::Exists($paths.State)
$pendingRecovery = Test-Path -LiteralPath $paths.Stage
$source = Join-Path $PSScriptRoot 'kiosk/TdsKioskShell.cs'
$action = 'Configure the Windows kiosk'
$certificate = $null
try {
    if ($Remove) {
        $plan = New-TdsWindowsKioskPlan -Root $root -Remove -ManagedInstall $managed -PendingRecovery $pendingRecovery
        $action = 'Remove the Windows kiosk'
    } else {
        if (!$pendingRecovery) { Assert-TdsWindowsKioskAccount (Get-TdsWindowsKioskAccount) }
        $endpoint = Resolve-TdsWindowsKioskEndpoint -HostName $HostName -KioskUrl $KioskUrl
        $verifiedFingerprint = ConvertTo-TdsKioskFingerprint $Fingerprint
        if (!$pendingRecovery -or $WhatIfPreference) {
            $bytes = Get-TdsWindowsCertificateBytes -Path $CertificatePath -SetupUrl $endpoint.SetupUrl
            $certificate = Read-TdsWindowsSiteCA $bytes $verifiedFingerprint
        }
        $planArgs = @{
            Endpoint = $endpoint; Fingerprint = $verifiedFingerprint; Root = $root
            ComputerName = [Environment]::MachineName; ChromePath = (Get-TdsWindowsChromePath)
            NoChMeetings = $NoChMeetings; NeverSleep = $NeverSleep
            HasAutoLogonCount = (Test-TdsKioskAutoLogonCount)
            PendingRecovery = $pendingRecovery
        }
        $plan = New-TdsWindowsKioskPlan @planArgs
    }
    foreach ($step in $plan.Steps) { Write-Host "- $step" }
    if ((!$Remove -or $managed -or $pendingRecovery) -and $PSCmdlet.ShouldProcess('tdskiosk on this PC', $action)) {
        Invoke-TdsWindowsKioskPlan $plan $certificate $source -Remove:$Remove -CertificatePath $CertificatePath
    }
} finally {
    if ($certificate) { $certificate.Dispose() }
}
