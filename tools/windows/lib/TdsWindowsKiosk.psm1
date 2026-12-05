$script:AccountName = 'tdskiosk'
$script:AccountDescription = 'Temple Digital Services kiosk'
$script:Winlogon = 'SOFTWARE\Microsoft\Windows NT\CurrentVersion\Winlogon'
$script:ChromeKey = 'Software\Policies\Google\Chrome'
# Chromium marks these policies sensitive and filters them on unmanaged Windows.
$script:ManagedOnlyChromePolicies = @('NewTabPageLocation', 'DefaultSearchProviderEnabled', 'RestoreOnStartup')
$script:AccessKeys = @(
    @{ Key = 'Control Panel\Accessibility\StickyKeys'; Default = 510 }
    @{ Key = 'Control Panel\Accessibility\Keyboard Response'; Default = 126 }
    @{ Key = 'Control Panel\Accessibility\ToggleKeys'; Default = 62 }
)
$script:PowerSettings = [ordered]@{
    Sleep = @{ Group = '238c9fa8-0aad-41ed-83f4-97be242c8f20'; Setting = '29f6c1db-86da-48c5-9fdb-f2b67b1f44da' }
    Display = @{ Group = '7516b95f-f776-4464-8c53-06167f40cc99'; Setting = '3c0bc021-c8a8-4e07-a973-6b14cbcb2b7e' }
}

function Get-TdsManagedOnlyChromePolicies {
    $script:ManagedOnlyChromePolicies
}

function Resolve-TdsWindowsKioskEndpoint([string]$HostName, [string]$KioskUrl) {
    $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?'
    if ($HostName -and $HostName -cnotmatch "\A$label\z") {
        throw 'HostName must be a lowercase DNS label, without .local.'
    }
    if (!$KioskUrl) {
        if (!$HostName) { throw 'Supply HostName or KioskUrl.' }
        $KioskUrl = "https://${HostName}.local:8111/kiosk"
    }
    $url = $null
    if ($KioskUrl -notmatch '\Ahttps://[^/?#\\\s"]+(?<path>/[^?#\\\s"]*/kiosk|/kiosk)\z' -or
        ![uri]::TryCreate($KioskUrl, [UriKind]::Absolute, [ref]$url) -or
        $url.UserInfo -or $url.AbsolutePath -cne $Matches.path -or $url.HostNameType -notin 'Dns', 'IPv4', 'IPv6') {
        throw 'KioskUrl must be an HTTPS URL ending in /kiosk, without credentials, a query or a fragment.'
    }
    $port = $url.Port
    if ($port -lt 2 -or $port -gt 65534) { throw 'The kiosk port must leave room for the setup and mock ports.' }
    $hostNameText = $url.DnsSafeHost
    if ($url.HostNameType -eq 'IPv6') { $hostNameText = $url.Host }
    $policyHost = $hostNameText
    if ($url.HostNameType -eq 'Dns') { $policyHost = ".$($url.IdnHost)" }
    [pscustomobject]@{
        KioskUrl = $url.AbsoluteUri
        SetupUrl = "http://${hostNameText}:$($port - 1)/device-setup/site-ca.crt"
        ServiceFilter = "https://${policyHost}:$port"
        MockFilter = "https://${policyHost}:$($port + 1)"
    }
}

function ConvertTo-TdsKioskFingerprint([string]$Fingerprint) {
    $normalized = $Fingerprint -replace '[\s:-]', ''
    if ($normalized -notmatch '\A[0-9a-f]{64}\z') { throw 'Supply the 64-hex SHA-256 fingerprint from Add a device.' }
    $normalized.ToUpperInvariant()
}

function Get-TdsKioskSha256([byte[]]$Bytes) {
    $hash = [Security.Cryptography.SHA256]::Create()
    try { [BitConverter]::ToString($hash.ComputeHash($Bytes)).Replace('-', '') }
    finally { $hash.Dispose() }
}

function Test-TdsWindowsSiteCA($Certificate) {
    $names = $Certificate.Extensions['2.5.29.30']
    $basic = $Certificate.Extensions['2.5.29.19']
    if (!$basic -or !$basic.CertificateAuthority -or !$names -or $names.Critical -or
        $Certificate.Subject -cnotmatch '\ACN=TDS Site CA \d{4}-\d{2}-\d{2}, O=Temple Digital Services demo\z' -or
        $Certificate.Subject -cne $Certificate.Issuer) { return $false }

    # Exact DER subtrees from site-ca.ps1, in any order. All lengths are below 128.
    $expected = @(
        '300782056C6F63616C', '300B82096C6F63616C686F7374',
        '300A87080A000000FF000000', '300A8708AC100000FFF00000',
        '300A8708C0A80000FFFF0000', '300A87087F000000FF000000'
    )
    $raw = $names.RawData
    if ($raw.Length -ne 74 -or $raw[0] -ne 0x30 -or $raw[1] -ne 72 -or
        $raw[2] -ne 0xA0 -or $raw[3] -ne 70) { return $false }
    for ($offset = 4; $offset -lt $raw.Length; $offset += $length) {
        if ($offset + 2 -gt $raw.Length) { return $false }
        $length = 2 + [int]$raw[$offset + 1]
        if ($offset + $length -gt $raw.Length) { return $false }
        $encoded = [BitConverter]::ToString($raw, $offset, $length).Replace('-', '')
        if ($encoded -cnotin $expected) { return $false }
        $expected = @($expected | Where-Object { $_ -cne $encoded })
    }
    $expected.Count -eq 0
}

function Read-TdsWindowsSiteCA([byte[]]$Bytes, [string]$Fingerprint) {
    $content = [Text.Encoding]::ASCII.GetString($Bytes)
    if ($content -cmatch '\A\s*-----BEGIN CERTIFICATE-----\s+(?<body>[A-Za-z0-9+/=\s]+?)-----END CERTIFICATE-----\s*\z') {
        $Bytes = [Convert]::FromBase64String($Matches.body)
    }
    if ((Get-TdsKioskSha256 $Bytes) -cne $Fingerprint) { throw 'The site CA SHA-256 fingerprint does not match.' }
    if ([Security.Cryptography.X509Certificates.X509Certificate2]::GetCertContentType($Bytes) -ne 'Cert') {
        throw 'Supply a single public site CA certificate in DER or PEM format.'
    }
    $certificate = [Security.Cryptography.X509Certificates.X509Certificate2]::new($Bytes)
    try {
        if ((Get-TdsKioskSha256 $certificate.RawData) -cne $Fingerprint -or !(Test-TdsWindowsSiteCA $certificate)) {
            throw 'Expected a constrained TDS Site CA certificate.'
        }
        $now = [DateTime]::UtcNow
        if ($now -lt $certificate.NotBefore.ToUniversalTime() -or $now -ge $certificate.NotAfter.ToUniversalTime()) {
            throw 'The site CA is outside its validity period.'
        }
        ,$certificate
        $certificate = $null
    } finally {
        if ($certificate) { $certificate.Dispose() }
    }
}

function Get-TdsWindowsCertificateBytes([string]$Path, [string]$SetupUrl) {
    if ($Path) {
        $file = Get-Item -LiteralPath $Path
        if ($file -isnot [IO.FileInfo] -or $file.Length -gt 16384) { throw 'Choose a small public certificate file.' }
        return ,([IO.File]::ReadAllBytes($file.FullName))
    }
    # Use the designated setup endpoint and reject redirects. No credentials or proxy.
    $request = [Net.HttpWebRequest]::Create($SetupUrl)
    $request.Proxy = $null
    $request.AllowAutoRedirect = $false
    $request.Timeout = 10000
    $request.ReadWriteTimeout = 10000
    $response = $request.GetResponse()
    try {
        if ($response.StatusCode -ne [Net.HttpStatusCode]::OK) { throw 'The site CA download did not return HTTP 200.' }
        $stream = $response.GetResponseStream()
        try {
            $buffer = [byte[]]::new(16385)
            $length = 0
            do {
                $read = $stream.Read($buffer, $length, $buffer.Length - $length)
                $length += $read
            } while ($read -gt 0 -and $length -lt $buffer.Length)
            if ($length -eq 0 -or $length -eq $buffer.Length) { throw 'Unexpected site CA download size.' }
            $bytes = [byte[]]::new($length)
            [Array]::Copy($buffer, $bytes, $length)
            ,$bytes
        } finally { $stream.Dispose() }
    } finally { $response.Dispose() }
}

function New-TdsWindowsKioskPlan {
    param($Endpoint, [string]$Fingerprint, [string]$Root, [string]$ChromePath, [string]$ComputerName,
        [switch]$NoChMeetings, [switch]$NeverSleep, [switch]$Remove, [bool]$ManagedInstall = $false,
        [bool]$HasAutoLogonCount = $false, [bool]$PendingRecovery = $false)

    $shell = Join-Path $Root 'TdsKioskShell.exe'
    $config = Join-Path $Root 'kiosk.json'
    $winlogon = [ordered]@{
        AutoLogonCount = $null
        DefaultUserName = $script:AccountName
        DefaultDomainName = $ComputerName
        DefaultPassword = ''
        ForceAutoLogon = '1'
        AutoAdminLogon = '1'
    }
    $steps = [Collections.Generic.List[string]]::new()
    if ($PendingRecovery) { $steps.Add('Recover the interrupted kiosk update before continuing.') }
    if ($Remove) {
        if ($ManagedInstall) {
            $steps.Add('Pause automatic sign-in while removing the kiosk.')
            $steps.Add('Sign out only the recorded tdskiosk SID and delete its local account and profile.')
            $steps.Add('Restore the saved HKLM Winlogon values, including the previous AutoLogonCount if recorded, and saved AC timeouts.')
            $steps.Add('Remove the kiosk program files and saved state.')
        } elseif ($PendingRecovery) {
            $steps.Add('Remove any recorded kiosk installation left after recovery.')
        } else {
            $steps.Add('No recorded Windows kiosk installation. Leave local accounts and settings untouched.')
        }
        $steps.Add('Keep machine-wide Google Chrome.')
        return [pscustomobject]@{ Steps = $steps; Root = $Root; Winlogon = $winlogon }
    }

    $policy = [ordered]@{
        URLBlocklist = @('*')
        URLAllowlist = @($Endpoint.ServiceFilter, $Endpoint.MockFilter)
        DeveloperToolsAvailability = 2
        DownloadRestrictions = 3
        AllowFileSelectionDialogs = 0
        TranslateEnabled = 0
        IncognitoModeAvailability = 1
        BackgroundModeEnabled = 0
        BrowserSignin = 0
        PasswordManagerEnabled = 0
        PrintingEnabled = 0
        ExtensionInstallBlocklist = @('*')
        DefaultPopupsSetting = 2
        BrowserGuestModeEnabled = 0
        BrowserAddPersonEnabled = 0
        AutofillAddressEnabled = 0
        AutofillCreditCardEnabled = 0
    }
    if (!$NoChMeetings) {
        $policy.URLAllowlist += 'https://chmeetings.com'
        $policy.CookiesSessionOnlyForUrls = @('https://[*.]chmeetings.com')
    }
    $userSettings = [ordered]@{
        $script:Winlogon = [ordered]@{ Shell = ('"{0}"' -f $shell) }
        'Software\Microsoft\Windows\CurrentVersion\Policies\System' = [ordered]@{
            DisableTaskMgr = 1; DisableLockWorkstation = 1; DisableChangePassword = 1
        }
        'Software\Microsoft\Windows\CurrentVersion\PushNotifications' = [ordered]@{ ToastEnabled = 0 }
        $script:ChromeKey = $policy
    }
    $steps.Add("Prepare $Root (Administrators and SYSTEM full control; Users read and execute). Keep restoration data administrator-only.")
    if ($HasAutoLogonCount) { $steps.Add('Found a Winlogon AutoLogonCount. Save it for removal and clear it during setup.') }
    if ($ChromePath) { $steps.Add("Use machine-wide Google Chrome at $ChromePath.") }
    else { $steps.Add('Install machine-wide Google Chrome with winget (Google.Chrome).') }
    $steps.Add("Compile $shell with Windows PowerShell 5.1.")
    $steps.Add("Write $config with $($Endpoint.KioskUrl) and the machine-wide Chrome path.")
    $steps.Add('Stage both program files and capture live settings before pausing an existing kiosk.')
    $steps.Add('Create or verify the passwordless standard account tdskiosk (Service Desk Kiosk); sign out an existing managed kiosk session if needed.')
    $steps.Add('Create the profile offline if missing and load only the tdskiosk hive.')
    foreach ($key in $userSettings.Keys) {
        foreach ($name in $userSettings[$key].Keys) {
            $steps.Add(("HKU\<tdskiosk SID>\{0}\{1} = {2}" -f $key, $name, ($userSettings[$key][$name] -join ', ')))
        }
    }
    foreach ($item in $script:AccessKeys) {
        $steps.Add("HKU\<tdskiosk SID>\$($item.Key)\Flags: clear the hotkey-enabled bit.")
    }
    $steps.Add("Import verified site CA SHA-256 $Fingerprint into the tdskiosk SID's Root store and unload its hive.")
    if ($NeverSleep) { $steps.Add('Save the active power scheme AC sleep and display timeouts, then set both to never.') }
    $steps.Add('Save the original HKLM Winlogon values before enabling automatic sign-in.')
    foreach ($name in $winlogon.Keys) {
        $value = $winlogon[$name]
        if ($name -eq 'AutoLogonCount') { $value = '<delete if present>' }
        if ($name -eq 'DefaultDomainName') { $value = '<this PC>' }
        if ($name -eq 'DefaultPassword') { $value = '<empty string>' }
        $steps.Add("HKLM\$script:Winlogon\$name = $value")
    }
    [pscustomobject]@{
        Steps = $steps; Root = $Root; Shell = $shell; Config = $config; Policy = $policy; UserSettings = $userSettings
        Winlogon = $winlogon; ChromePath = $ChromePath; Endpoint = $Endpoint; NeverSleep = $NeverSleep
        AccessibilityKeys = $script:AccessKeys
        Fingerprint = $Fingerprint
    }
}

function Build-TdsWindowsKioskShell([string]$Source, [string]$Destination) {
    $compile = @'
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
try {
    $paths = [Text.Encoding]::Unicode.GetString([Convert]::FromBase64String('__PATHS__')) -split "\x00"
    Add-Type -Path $paths[0] -OutputAssembly $paths[1] -OutputType WindowsApplication -ReferencedAssemblies @(
        'System.dll', 'System.Core.dll', 'System.Drawing.dll', 'System.Windows.Forms.dll',
        'System.Net.Http.dll', 'System.Web.Extensions.dll', 'System.Management.dll'
    )
} catch { Write-Error $_; exit 1 }
'@
    $paths64 = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes("$Source`0$Destination"))
    $command = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($compile.Replace('__PATHS__', $paths64)))
    & (Join-Path $env:SystemRoot 'System32/WindowsPowerShell/v1.0/powershell.exe') -NoProfile -NonInteractive -EncodedCommand $command
    if ($LASTEXITCODE -ne 0 -or ![IO.File]::Exists($Destination)) { throw 'Windows PowerShell could not compile TdsKioskShell.' }
}

function Get-TdsWindowsChromePath {
    foreach ($directory in @($env:ProgramW6432, ${env:ProgramFiles(x86)}) | Select-Object -Unique) {
        if (!$directory) { continue }
        $path = Join-Path $directory 'Google/Chrome/Application/chrome.exe'
        if ([IO.File]::Exists($path)) { return $path }
    }
}

function Assert-TdsWindowsKioskPlatform {
    $os = Get-CimInstance Win32_OperatingSystem
    $machine = Get-CimInstance Win32_ComputerSystem
    $cpu = Get-CimInstance Win32_Processor | Select-Object -First 1
    if (![Environment]::Is64BitProcess -or $cpu.Architecture -ne 9 -or [int]$os.BuildNumber -lt 22000 -or
        $os.ProductType -ne 1 -or $os.OperatingSystemSKU -notin 48,49,98,99,100,101) {
        throw 'Use 64-bit Windows PowerShell or PowerShell 7 on Windows 11 Home or Pro x64.'
    }
    if ($machine.PartOfDomain) { throw 'A domain-joined PC cannot be configured as a TDS Windows kiosk.' }
    $paths = @(
        'SOFTWARE\Microsoft\Windows\AssignedAccessConfiguration',
        'SOFTWARE\Microsoft\Windows\AssignedAccessCsp'
    )
    foreach ($path in $paths) {
        $key = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey($path)
        if ($key) {
            try {
                if ($key.ValueCount) { throw 'Assigned Access is already configured on this PC.' }
                # Windows creates empty configuration containers by default.
                foreach ($name in $key.GetSubKeyNames()) {
                    $container = $key.OpenSubKey($name)
                    try {
                        if ($container.ValueCount -or $container.SubKeyCount) {
                            throw 'Assigned Access is already configured on this PC.'
                        }
                    } finally { $container.Dispose() }
                }
            } finally { $key.Dispose() }
        }
    }
    # Shell Launcher v1 or v2 sets the machine shell when enabled.
    $key = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey($script:Winlogon)
    try {
        if ($key.GetValue('Shell', 'explorer.exe') -notmatch '\Aexplorer\.exe\z') {
            throw 'This PC has a machine shell override, which can include Shell Launcher.'
        }
    } finally { $key.Dispose() }
}

function Get-TdsWindowsKioskAccount {
    Get-LocalUser -ErrorAction Stop | Where-Object Name -eq $script:AccountName
}

function Assert-TdsWindowsKioskAccount($Account, [string]$RecordedSid, [switch]$RecoveringCreation) {
    if (!$Account) { return }
    $unfinished = $RecoveringCreation -and $Account.Name -eq $script:AccountName -and !$Account.Description
    if ((!$unfinished -and $Account.Description -cne $script:AccountDescription) -or $Account.PrincipalSource -ne 'Local' -or
        ($RecordedSid -and $Account.SID.Value -ne $RecordedSid)) {
        throw 'The existing tdskiosk is not the dedicated local account for this installation.'
    }
    foreach ($group in Get-LocalGroup) {
        if ($group.SID.Value -ne 'S-1-5-32-545' -and
            (Get-LocalGroupMember -SID $group.SID | Where-Object SID -eq $Account.SID)) {
            throw 'The existing tdskiosk belongs to a group other than the local Users group.'
        }
    }
}

function Assert-TdsKioskRecoveryAccount($Account, $Live) {
    Assert-TdsWindowsKioskAccount $Account $Live.Sid -RecoveringCreation:($Live.AccountTouched -and !$Live.AccountExisted)
}

function Initialize-TdsWindowsKioskNative {
    if ('TempleDigitalServices.KioskNative' -as [type]) { return }
    Add-Type -TypeDefinition @'
using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Text;
using Microsoft.Win32.SafeHandles;

namespace TempleDigitalServices
{
    public static class KioskNative
    {
        [StructLayout(LayoutKind.Sequential)]
        private struct SecurityAttributes
        {
            public int Length;
            public IntPtr Descriptor;
            public int Inherit;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct Session
        {
            public int Id;
            public IntPtr Station;
            public int State;
        }

        [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool ConvertStringSecurityDescriptorToSecurityDescriptor(
            string sddl, uint revision, out IntPtr descriptor, IntPtr size);
        [DllImport("advapi32.dll")]
        private static extern int RegFlushKey(SafeRegistryHandle key);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CreateDirectory(string path, ref SecurityAttributes attributes);
        [DllImport("kernel32.dll")]
        private static extern IntPtr LocalFree(IntPtr memory);
        [DllImport("userenv.dll", CharSet = CharSet.Unicode)]
        public static extern int CreateProfile(string sid, string username, StringBuilder profilePath, int size);
        [DllImport("userenv.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool DeleteProfile(string sid, string path, string computer);
        [DllImport("netapi32.dll", CharSet = CharSet.Unicode)]
        private static extern int NetUserSetInfo(string server, string user, int level, ref IntPtr data, IntPtr error);
        [DllImport("wtsapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool WTSEnumerateSessions(IntPtr server, int reserved, int version, out IntPtr sessions, out int count);
        [DllImport("wtsapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool WTSQuerySessionInformation(IntPtr server, int session, int field, out IntPtr buffer, out int size);
        [DllImport("wtsapi32.dll", SetLastError = true)]
        private static extern bool WTSLogoffSession(IntPtr server, int session, bool wait);
        [DllImport("wtsapi32.dll")]
        private static extern void WTSFreeMemory(IntPtr memory);
        [DllImport("crypt32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern IntPtr CertOpenStore(IntPtr provider, uint encoding, IntPtr crypt, uint flags, string parameters);
        [DllImport("crypt32.dll")]
        public static extern bool CertCloseStore(IntPtr store, uint flags);
        [DllImport("powrprof.dll")]
        private static extern uint PowerGetActiveScheme(IntPtr root, out IntPtr scheme);
        [DllImport("powrprof.dll")]
        private static extern uint PowerReadACValueIndex(IntPtr root, ref Guid scheme, ref Guid group, ref Guid setting, out uint value);
        [DllImport("powrprof.dll")]
        private static extern uint PowerWriteACValueIndex(IntPtr root, ref Guid scheme, ref Guid group, ref Guid setting, uint value);
        [DllImport("powrprof.dll")]
        private static extern uint PowerSetActiveScheme(IntPtr root, ref Guid scheme);

        public static bool CreateKioskDirectory(string path, bool readable)
        {
            string sddl = "O:BAG:BAD:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)";
            if (readable) sddl += "(A;OICI;0x1200a9;;;BU)";
            IntPtr descriptor;
            if (!ConvertStringSecurityDescriptorToSecurityDescriptor(sddl, 1, out descriptor, IntPtr.Zero))
                throw new Win32Exception();
            try
            {
                var attributes = new SecurityAttributes
                {
                    Length = Marshal.SizeOf(typeof(SecurityAttributes)),
                    Descriptor = descriptor
                };
                if (CreateDirectory(path, ref attributes)) return true;
                int error = Marshal.GetLastWin32Error();
                if (error == 183) return false; // Existing path; caller validates the ACL.
                throw new Win32Exception(error);
            }
            finally { LocalFree(descriptor); }
        }

        public static void SetBlankPassword(string user)
        {
            IntPtr password = Marshal.StringToHGlobalUni("");
            try
            {
                int result = NetUserSetInfo(null, user, 1003, ref password, IntPtr.Zero);
                if (result != 0) throw new Win32Exception(result);
            }
            finally { Marshal.FreeHGlobal(password); }
        }

        public static void DeleteLocalProfile(string sid)
        {
            if (!DeleteProfile(sid, null, null)) throw new Win32Exception();
        }

        private static string SessionText(int session, int field)
        {
            IntPtr buffer;
            int size;
            if (!WTSQuerySessionInformation(IntPtr.Zero, session, field, out buffer, out size))
                throw new Win32Exception();
            try { return size > 2 ? Marshal.PtrToStringUni(buffer) : ""; }
            finally { WTSFreeMemory(buffer); }
        }

        public static int[] KioskSessions(string machine, string user)
        {
            IntPtr sessions;
            int count;
            if (!WTSEnumerateSessions(IntPtr.Zero, 0, 1, out sessions, out count))
                throw new Win32Exception();
            try
            {
                var ids = new List<int>();
                int width = Marshal.SizeOf(typeof(Session));
                for (int index = 0; index < count; index++)
                {
                    var session = (Session)Marshal.PtrToStructure(IntPtr.Add(sessions, width * index), typeof(Session));
                    if (session.Id == 0 || session.State >= 6) continue; // Session zero and non-user stations.
                    if (String.Equals(SessionText(session.Id, 5), user, StringComparison.OrdinalIgnoreCase) &&
                        String.Equals(SessionText(session.Id, 7), machine, StringComparison.OrdinalIgnoreCase))
                        ids.Add(session.Id);
                }
                return ids.ToArray();
            }
            finally { WTSFreeMemory(sessions); }
        }

        public static void Logoff(int id)
        {
            if (!WTSLogoffSession(IntPtr.Zero, id, true)) throw new Win32Exception();
        }

        public static void FlushRegistry(SafeRegistryHandle key)
        {
            int error = RegFlushKey(key);
            if (error != 0) throw new Win32Exception(error);
        }

        public static IntPtr OpenUserRoot(string mount)
        {
            // CERT_STORE_PROV_SYSTEM_REGISTRY_W and CERT_SYSTEM_STORE_USERS
            // select the physical Root store under the kiosk SID's mounted profile in HKU.
            const uint users = 0x00060000;
            IntPtr store = CertOpenStore(new IntPtr(13), 0, IntPtr.Zero, users, mount + @"\Root");
            if (store == IntPtr.Zero) throw new Win32Exception();
            return store;
        }

        private static void CheckPower(uint result)
        {
            if (result != 0) throw new Win32Exception((int)result);
        }

        public static Guid ActiveScheme()
        {
            IntPtr address;
            CheckPower(PowerGetActiveScheme(IntPtr.Zero, out address));
            try { return (Guid)Marshal.PtrToStructure(address, typeof(Guid)); }
            finally { LocalFree(address); }
        }

        public static uint ReadPower(Guid scheme, Guid group, Guid setting)
        {
            uint value;
            CheckPower(PowerReadACValueIndex(IntPtr.Zero, ref scheme, ref group, ref setting, out value));
            return value;
        }

        public static void WritePower(Guid scheme, Guid group, Guid setting, uint value)
        {
            CheckPower(PowerWriteACValueIndex(IntPtr.Zero, ref scheme, ref group, ref setting, value));
        }

        public static void RefreshPower(Guid scheme)
        {
            if (ActiveScheme() == scheme) CheckPower(PowerSetActiveScheme(IntPtr.Zero, ref scheme));
        }
    }
}
'@
}

function Assert-TdsKioskNoReparse([string]$Path) {
    $item = Get-Item -LiteralPath $Path -Force
    while ($item) {
        if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) {
            throw 'The kiosk does not use redirected files or directories.'
        }
        if ($item -is [IO.FileInfo]) { $item = $item.Directory }
        else { $item = $item.Parent }
    }
}

function Assert-TdsKioskAcl($Acl, [bool]$Private, [bool]$Directory) {
    $trusted = @('S-1-5-18', 'S-1-5-32-544')
    if ($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $trusted -or
        ($Private -and !$acl.AreAccessRulesProtected)) {
        throw 'The kiosk directory has an unexpected owner or inherited permissions.'
    }
    $mask = [Security.AccessControl.FileSystemRights]::Write -bor
        [Security.AccessControl.FileSystemRights]::Delete -bor
        [Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor
        [Security.AccessControl.FileSystemRights]::ChangePermissions -bor
        [Security.AccessControl.FileSystemRights]::TakeOwnership -bor 0x50000000 # GENERIC_ALL and GENERIC_WRITE
    $userCanReadAndExecute = $false
    $readAndExecute = [Security.AccessControl.FileSystemRights]::ReadAndExecute
    foreach ($rule in $acl.GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier])) {
        $inheritOnly = ($rule.PropagationFlags -band [Security.AccessControl.PropagationFlags]::InheritOnly) -ne 0
        $sid = $rule.IdentityReference.Value
        if ($rule.AccessControlType -eq 'Deny') {
            if (!$Private -and !$Directory -and !$inheritOnly -and
                $sid -in 'S-1-5-32-545', 'S-1-5-11', 'S-1-5-4', 'S-1-1-0' -and
                ($rule.FileSystemRights -band $readAndExecute)) {
                throw 'The kiosk file denies access needed by the local kiosk account.'
            }
            continue
        }
        if ($sid -in $trusted) { continue }
        $reachesChildren = $Directory -and $rule.InheritanceFlags -ne 'None'
        if ((!$inheritOnly -or $reachesChildren) -and ($Private -or ($rule.FileSystemRights -band $mask))) {
            throw 'The kiosk path grants unsafe permissions.'
        }
        if (!$inheritOnly -and $sid -eq 'S-1-5-32-545' -and
            ($rule.FileSystemRights -band $readAndExecute) -eq $readAndExecute) {
            $userCanReadAndExecute = $true
        }
    }
    if (!$Private -and !$Directory -and !$userCanReadAndExecute) {
        throw 'The kiosk file does not grant the local Users group read and execute access.'
    }
}

function Assert-TdsKioskPathAcl([string]$Path, [bool]$Private, [bool]$Directory) {
    Assert-TdsKioskNoReparse $Path
    Assert-TdsKioskAcl (Get-Acl -LiteralPath $Path) $Private $Directory
}

function Sync-TdsKioskFile([string]$Path) {
    $stream = [IO.File]::Open($Path, 'Open', 'ReadWrite', 'None')
    try { $stream.Flush($true) }
    finally { $stream.Dispose() }
}

function Copy-TdsKioskBackup([string]$Source, [string]$Destination) {
    [IO.File]::Copy($Source, $Destination)
    Sync-TdsKioskFile $Destination
}

function Save-TdsKioskState([string]$Path, $State) {
    $pending = "$Path.pending"
    if ([IO.File]::Exists($pending)) { Assert-TdsKioskNoReparse $pending }
    Export-Clixml -LiteralPath $pending -InputObject $State -Depth 8 -Force
    Sync-TdsKioskFile $pending
    # Flush file contents before publishing the name. This does not explicitly
    # flush the NTFS parent directory entry, which can lag on sudden power loss.
    if ([IO.File]::Exists($Path)) { [IO.File]::Replace($pending, $Path, [NullString]::Value) }
    else { [IO.File]::Move($pending, $Path) }
}

function Get-TdsKioskWinlogonSnapshot($Names) {
    $key = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey($script:Winlogon)
    $snapshot = @{}
    try {
        $present = $key.GetValueNames()
        foreach ($name in $Names) {
            if ($name -in $present) {
                $snapshot[$name] = @{
                    Value = $key.GetValue($name, $null, [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames)
                    Kind = $key.GetValueKind($name).ToString()
                }
            }
        }
    } finally { $key.Dispose() }
    $snapshot
}

function Test-TdsKioskAutoLogonCount {
    $key = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey($script:Winlogon)
    try { 'AutoLogonCount' -in $key.GetValueNames() }
    finally { $key.Dispose() }
}

function Save-TdsKioskOriginalWinlogon($State, $Names, $LiveWinlogon) {
    if (!$State.WinlogonNames) {
        # The first installer recorded the five existing values, even when some were absent.
        $State.WinlogonNames = @($Names | Where-Object { $_ -ne 'AutoLogonCount' })
    }
    foreach ($name in $Names) {
        if ($name -notin $State.WinlogonNames) {
            if ($LiveWinlogon.ContainsKey($name)) { $State.Winlogon[$name] = $LiveWinlogon[$name] }
            $State.WinlogonNames += $name
        }
    }
}

function Restore-TdsKioskWinlogon($Names, $Snapshot) {
    $key = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey($script:Winlogon, $true)
    try {
        Restore-TdsKioskRegistryValues $key $Names $Snapshot
        [TempleDigitalServices.KioskNative]::FlushRegistry($key.Handle)
    }
    finally { $key.Dispose() }
}

function Restore-TdsKioskRegistryValues($Key, $Names, $Snapshot) {
    foreach ($name in $Names) {
        $original = $Snapshot[$name]
        if (!$original) { $Key.DeleteValue($name, $false) }
        else {
            $value = $original.Value
            switch ($original.Kind) {
                'MultiString' { $value = [string[]]$value }
                'Binary' { $value = [byte[]]$value }
            }
            $Key.SetValue($name, $value, [Microsoft.Win32.RegistryValueKind]$original.Kind)
        }
    }
}

function Set-TdsKioskWinlogon($Values) {
    $key = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey($script:Winlogon, $true)
    try {
        Write-TdsKioskRegistryValues $key $Values
        [TempleDigitalServices.KioskNative]::FlushRegistry($key.Handle)
    } finally { $key.Dispose() }
}

function Write-TdsKioskRegistryValues($Key, $Values) {
    foreach ($name in $Values.Keys) {
        if ($null -eq $Values[$name]) { $Key.DeleteValue($name, $false) }
        else { $Key.SetValue($name, $Values[$name], [Microsoft.Win32.RegistryValueKind]::String) }
    }
}

function Get-TdsKioskProfilePath([string]$Sid) {
    $key = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey(
        "SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList\$Sid")
    if ($key) {
        try { $key.GetValue('ProfileImagePath') }
        finally { $key.Dispose() }
    }
}

function Test-TdsKioskHiveLoaded([string]$Sid) {
    $key = [Microsoft.Win32.Registry]::Users.OpenSubKey($Sid)
    if (!$key) { return $false }
    $key.Dispose()
    $true
}

function Stop-TdsKioskSessions([string]$Sid, [int[]]$Sessions) {
    foreach ($id in $Sessions) { [TempleDigitalServices.KioskNative]::Logoff($id) }
    for ($attempt = 0; $attempt -lt 20; $attempt++) {
        if (!(Test-TdsKioskHiveLoaded $Sid)) { return }
        Start-Sleep -Milliseconds 500
    }
    throw 'The kiosk profile is still loaded. Sign out the kiosk session and retry from the administrator account.'
}

function Dismount-TdsKioskHive([string]$Mount) {
    $reg = Join-Path $env:SystemRoot 'System32/reg.exe'
    $PSNativeCommandUseErrorActionPreference = $false
    for ($attempt = 0; $attempt -lt 10; $attempt++) {
        & $reg unload "HKU\$Mount" 2>$null | Out-Null
        if ($LASTEXITCODE -eq 0) { return }
        Start-Sleep -Milliseconds 250
    }
    throw 'Windows could not unload the tdskiosk setup hive. Restart Windows before retrying setup.'
}

function Dismount-TdsKioskRecordedHive([string]$Mount, [int[]]$Sessions,
    [scriptblock]$IsLoaded = ${function:Test-TdsKioskHiveLoaded}, [scriptblock]$Unload = ${function:Dismount-TdsKioskHive}) {
    if (!$Mount -or $Sessions.Count) { return }
    if ($Mount -cnotmatch '\ATdsKioskSetup-[0-9a-f]{32}\z') { throw 'The recorded kiosk hive mount is invalid.' }
    if (& $IsLoaded $Mount) { & $Unload $Mount }
}

function Set-TdsKioskUserRoot([string]$Mount, $Certificate, [string[]]$ManagedThumbprints) {
    try {
        $handle = [TempleDigitalServices.KioskNative]::OpenUserRoot($Mount)
        try {
            $store = [Security.Cryptography.X509Certificates.X509Store]::new($handle)
            try {
                # The X509Store handle is a duplicate, so both handles must be closed.
                $store.Add($Certificate)
                $found = $false
                foreach ($existing in $store.Certificates) {
                    try {
                        if ($existing.Thumbprint -eq $Certificate.Thumbprint -and
                            (Get-TdsKioskSha256 $existing.RawData) -ceq (Get-TdsKioskSha256 $Certificate.RawData)) {
                            $found = $true
                        } elseif ($existing.Thumbprint -in $ManagedThumbprints) {
                            $store.Remove($existing)
                        }
                    } finally { $existing.Dispose() }
                }
                if (!$found) { throw 'The imported certificate could not be read back.' }
            } finally { $store.Dispose() }
        } finally { [void][TempleDigitalServices.KioskNative]::CertCloseStore($handle, 0) }
    } catch {
        throw "CONTRACT ISSUE: Windows refused the tdskiosk SID Root store. $($_.Exception.Message)"
    }
}

function Set-TdsKioskUserSettings($Plan, [string]$Sid, $Certificate, [string[]]$ManagedThumbprints, $Live, [switch]$Restore) {
    if (Test-TdsKioskHiveLoaded $Sid) { throw 'The kiosk profile must be unloaded before setup.' }
    $profile = Get-TdsKioskProfilePath $Sid
    if (!$profile) {
        $profileBuffer = [Text.StringBuilder]::new(260)
        $status = [TempleDigitalServices.KioskNative]::CreateProfile($Sid, $script:AccountName, $profileBuffer, 260)
        if ($status -ne 0) { [Runtime.InteropServices.Marshal]::ThrowExceptionForHR($status) }
        $profile = $profileBuffer.ToString()
    }
    $hivePath = Join-Path $profile 'NTUSER.DAT'
    Assert-TdsKioskNoReparse $hivePath
    $reg = Join-Path $env:SystemRoot 'System32/reg.exe'
    # Redirect native text without allowing PowerShell's native-error settings to skip the exit-code check.
    $PSNativeCommandUseErrorActionPreference = $false
    $mount = "TdsKioskSetup-$([guid]::NewGuid().ToString('N'))"
    $Live.HiveMount = $mount
    Save-TdsKioskUpdateJournal $Live
    & $reg load "HKU\$mount" $hivePath 2>$null | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'Could not load the offline tdskiosk registry hive.' }
    try {
        if ($Restore) {
            & $reg restore "HKU\$mount" $Live.HiveBackup 2>$null | Out-Null
            if ($LASTEXITCODE -ne 0) { throw 'Could not restore the tdskiosk profile hive.' }
            $hive = [Microsoft.Win32.Registry]::Users.OpenSubKey($mount, $true)
            try { [TempleDigitalServices.KioskNative]::FlushRegistry($hive.Handle) }
            finally { $hive.Dispose() }
            return
        }
        if ($Live.ProfileExisted) {
            & $reg save "HKU\$mount" $Live.HiveBackup /y 2>$null | Out-Null
            if ($LASTEXITCODE -ne 0) { throw 'Could not save the tdskiosk profile hive before updating it.' }
            Sync-TdsKioskFile $Live.HiveBackup
            Set-TdsKioskUpdateIntent $Live 'HiveSaved'
        }
        $hive = [Microsoft.Win32.Registry]::Users.OpenSubKey($mount, $true)
        try {
            foreach ($path in $Plan.UserSettings.Keys) {
                $key = $hive.CreateSubKey($path)
                try {
                    $values = $Plan.UserSettings[$path]
                    if ($path -ceq $script:ChromeKey) {
                        # The dedicated account's managed list keys are rebuilt so reruns cannot leave obsolete entries.
                        foreach ($list in 'URLAllowlist', 'URLBlocklist', 'ExtensionInstallBlocklist', 'CookiesSessionOnlyForUrls') {
                            $key.DeleteSubKeyTree($list, $false)
                        }
                    }
                    foreach ($name in $values.Keys) {
                        $value = $values[$name]
                        if ($value -is [array]) {
                            $listKey = $key.CreateSubKey($name)
                            try {
                                for ($index = 0; $index -lt $value.Count; $index++) {
                                    $listKey.SetValue([string]($index + 1), $value[$index], 'String')
                                }
                            } finally { $listKey.Dispose() }
                        } elseif ($value -is [int]) { $key.SetValue($name, $value, 'DWord') }
                        else { $key.SetValue($name, $value, 'String') }
                    }
                } finally { $key.Dispose() }
            }
            foreach ($item in $Plan.AccessibilityKeys) {
                $key = $hive.CreateSubKey($item.Key)
                try {
                    $flags = $item.Default
                    if (![int]::TryParse($key.GetValue('Flags', ''), [ref]$flags)) { $flags = $item.Default }
                    $key.SetValue('Flags', [string]($flags -band (-bnot 4)), 'String')
                } finally { $key.Dispose() }
            }
            Set-TdsKioskUserRoot $mount $Certificate $ManagedThumbprints
            [TempleDigitalServices.KioskNative]::FlushRegistry($hive.Handle)
        } finally { if ($hive) { $hive.Dispose() } }
    } finally {
        Dismount-TdsKioskHive $mount
    }
}

function Set-TdsKioskAcPower($Values, [guid]$Scheme) {
    foreach ($name in $script:PowerSettings.Keys) {
        $setting = $script:PowerSettings[$name]
        [TempleDigitalServices.KioskNative]::WritePower($Scheme, $setting.Group, $setting.Setting, $Values[$name])
    }
    [TempleDigitalServices.KioskNative]::RefreshPower($Scheme)
}

function Get-TdsKioskAcPower {
    $scheme = [TempleDigitalServices.KioskNative]::ActiveScheme()
    $values = @{}
    foreach ($name in $script:PowerSettings.Keys) {
        $setting = $script:PowerSettings[$name]
        $values[$name] = [TempleDigitalServices.KioskNative]::ReadPower($scheme, $setting.Group, $setting.Setting)
    }
    @{ Scheme = $scheme; Values = $values }
}

function Stage-TdsKioskProgramFiles($Plan, [string]$Source, [string]$StagePath) {
    $chrome = Get-TdsWindowsChromePath
    if (!$chrome) {
        $winget = Get-Command winget.exe -CommandType Application -ErrorAction SilentlyContinue
        if (!$winget) { throw 'Install or update Microsoft App Installer (winget) and rerun kiosk setup.' }
        $arguments = @(
            'install', '--id', 'Google.Chrome', '--exact', '--source', 'winget', '--scope', 'machine', '--silent',
            '--accept-package-agreements', '--accept-source-agreements', '--disable-interactivity'
        )
        & $winget.Source @arguments
        $chrome = Get-TdsWindowsChromePath
        if (!$chrome) { throw 'winget did not install machine-wide Google Chrome.' }
    }
    $shell = Join-Path $StagePath 'pending-shell.exe'
    Build-TdsWindowsKioskShell $Source $shell
    [IO.File]::WriteAllText((Join-Path $StagePath 'pending-config.json'), (@{
        KioskUrl = $Plan.Endpoint.KioskUrl
        ChromePath = $chrome
        ShellSha256 = (Get-FileHash -LiteralPath $shell -Algorithm SHA256).Hash
    } | ConvertTo-Json), [Text.UTF8Encoding]::new($false))
}

function Copy-TdsKioskProgramFile([string]$Source, [string]$Destination, [string]$RestoreAcl) {
    $pending = "$Destination.pending"
    if ([IO.File]::Exists($pending)) { Assert-TdsKioskNoReparse $pending; [IO.File]::Delete($pending) }
    [IO.File]::Copy($Source, $pending)
    try {
        Assert-TdsKioskPathAcl $pending $false $false
        Sync-TdsKioskFile $pending
        if ([IO.File]::Exists($Destination)) {
            Assert-TdsKioskNoReparse $Destination
            [IO.File]::Replace($pending, $Destination, [NullString]::Value)
        } else { [IO.File]::Move($pending, $Destination) }
        if ($RestoreAcl) {
            $security = [Security.AccessControl.FileSecurity]::new()
            $security.SetSecurityDescriptorSddlForm($RestoreAcl)
            Set-Acl -LiteralPath $Destination -AclObject $security
        }
        Assert-TdsKioskPathAcl $Destination $false $false
        Sync-TdsKioskFile $Destination
    } finally {
        [IO.File]::Delete($pending)
    }
}

function Get-TdsWindowsKioskPaths([string]$Root) {
    $private = Join-Path $Root 'admin'
    [pscustomobject]@{
        Private = $private; State = (Join-Path $private 'restore.clixml'); Stage = (Join-Path $private 'update')
    }
}

function Save-TdsKioskUpdateJournal($Live) {
    if (!$Live.Journal) { return }
    $record = $Live.Clone()
    if ($Live.Winlogon) {
        $record.Winlogon = $Live.Winlogon.Clone()
        $record.Winlogon.Remove('DefaultPassword')
    }
    Save-TdsKioskState $Live.Journal $record
}

function Save-TdsKioskPasswordBackup($Live, [string]$StagePath) {
    if (!$Live.Winlogon.ContainsKey('DefaultPassword')) { return }
    if ($PSVersionTable.PSEdition -eq 'Desktop') { Add-Type -AssemblyName System.Security }
    $bytes = [Text.Encoding]::UTF8.GetBytes([Management.Automation.PSSerializer]::Serialize($Live.Winlogon.DefaultPassword))
    try {
        $protected = [Security.Cryptography.ProtectedData]::Protect($bytes, $null, 'LocalMachine')
        $path = Join-Path $StagePath 'winlogon-password.bin'
        if ([IO.File]::Exists($path)) { Assert-TdsKioskNoReparse $path }
        [IO.File]::WriteAllBytes($path, $protected)
        Sync-TdsKioskFile $path
        $Live.PasswordBackedUp = $true
    } finally { [Array]::Clear($bytes, 0, $bytes.Length) }
}

function Read-TdsKioskPasswordBackup([string]$StagePath) {
    if ($PSVersionTable.PSEdition -eq 'Desktop') { Add-Type -AssemblyName System.Security }
    $path = Join-Path $StagePath 'winlogon-password.bin'
    Assert-TdsKioskNoReparse $path
    $bytes = [Security.Cryptography.ProtectedData]::Unprotect([IO.File]::ReadAllBytes($path), $null, 'LocalMachine')
    try { [Management.Automation.PSSerializer]::Deserialize([Text.Encoding]::UTF8.GetString($bytes)) }
    finally { [Array]::Clear($bytes, 0, $bytes.Length) }
}

function Set-TdsKioskUpdateIntent($Live, [string[]]$Names) {
    foreach ($name in $Names) { $Live[$name] = $true }
    Save-TdsKioskUpdateJournal $Live
}

function Clear-TdsKioskUpdateStage([string]$StagePath) {
    $files = @(Get-ChildItem -LiteralPath $StagePath -Force)
    $known = @('pending-shell.exe', 'pending-config.json', 'previous.clixml', 'previous.exe', 'previous.json',
        'profile.hiv', 'winlogon-password.bin', 'journal.clixml.pending', 'journal.clixml')
    foreach ($file in $files) {
        if ($file -isnot [IO.FileInfo] -or $file.Name -notin $known) {
            throw 'The kiosk update directory contains unexpected recovery files.'
        }
        Assert-TdsKioskNoReparse $file.FullName
    }
    # If cleanup is interrupted, keep the completion record until the backups are gone.
    foreach ($file in $files | Where-Object Name -ne 'journal.clixml') { [IO.File]::Delete($file.FullName) }
    [IO.File]::Delete((Join-Path $StagePath 'journal.clixml'))
    [IO.Directory]::Delete($StagePath)
}

function Resume-TdsKioskUpdate([string]$StagePath, [scriptblock]$Rollback) {
    $journal = Join-Path $StagePath 'journal.clixml'
    if ([IO.File]::Exists($journal)) {
        Assert-TdsKioskNoReparse $journal
        $live = Import-Clixml -LiteralPath $journal
        if ($live.Version -ne 2 -or $live.Journal -ne $journal) {
            throw 'The kiosk update recovery record is invalid.'
        }
        if (!$live.Complete) {
            if ($live.Winlogon -and $live.Winlogon.ContainsKey('DefaultPassword')) {
                # Migrate a pending journal from an earlier installer before any replay writes it.
                Save-TdsKioskPasswordBackup $live $StagePath
                Save-TdsKioskUpdateJournal $live
            } elseif ($live.PasswordBackedUp -and !$live.PasswordChangePending) {
                $live.Winlogon.DefaultPassword = Read-TdsKioskPasswordBackup $StagePath
            }
            Write-Host 'Recovering the interrupted kiosk update before continuing.'
            & $Rollback $live
            Set-TdsKioskUpdateIntent $live 'Complete'
        }
    }
    Clear-TdsKioskUpdateStage $StagePath
}

function Invoke-TdsKioskUpdate($Live, [scriptblock]$Stage, [scriptblock]$Capture, [scriptblock]$Apply, [scriptblock]$Rollback) {
    $Live.CanClear = $false
    & $Stage $Live
    & $Capture $Live
    try {
        & $Apply $Live
        Set-TdsKioskUpdateIntent $Live 'Complete'
        $Live.CanClear = $true
    }
    catch {
        $applyError = $_
        try {
            & $Rollback $Live
            Set-TdsKioskUpdateIntent $Live 'Complete'
            $Live.CanClear = $true
        }
        catch {
            $next = if ($Live.PasswordChangePending) { ' Kiosk credentials may have changed. Rerun setup from the administrator account after resolving the recovery error.' }
            throw "$($applyError.Exception.Message) $($_.Exception.Message)$next"
        }
        if ($Live.PasswordChangePending) {
            throw "$($applyError.Exception.Message) Kiosk credentials may have changed. Automatic sign-in is off and the kiosk account is disabled. Rerun setup from the administrator account."
        }
        throw $applyError
    }
}

function Invoke-TdsKioskRollbackSteps($Steps, [scriptblock]$RestoreSignin, [string]$StagePath) {
    $failures = [Collections.Generic.List[string]]::new()
    $ready = $true
    foreach ($step in $Steps) {
        try { & $step.Action }
        catch {
            $failures.Add($step.Name)
            if ($step.RequiredForSignin) { $ready = $false }
        }
    }
    try { & $RestoreSignin $ready }
    catch { $failures.Add('sign-in state') }
    if ($failures.Count) {
        throw "Kiosk rollback could not restore $($failures -join ', '). Recovery files remain in $StagePath."
    }
}

function Restore-TdsKioskSignin($Live, [bool]$Ready, [scriptblock]$Enable, [scriptblock]$RestoreWinlogon,
    [scriptblock]$Pause, [scriptblock]$Disable) {
    $priorUser = ([string]$Live.Winlogon.DefaultUserName.Value -split '\\')[-1]
    $priorKioskAutologon = ($Live.Winlogon.AutoAdminLogon.Value -eq '1' -or $Live.Winlogon.ForceAutoLogon.Value -eq '1') -and
        $priorUser -eq $script:AccountName
    if ($Live.PasswordChangePending -or !$Ready -or ($priorKioskAutologon -and (!$Live.AccountExisted -or !$Live.AccountEnabled))) {
        & $Pause
        & $Disable
        if ($Live.PasswordChangePending) {
            Write-Warning 'Kiosk credentials may have changed. Automatic sign-in is off and the kiosk account is disabled. Rerun setup from the administrator account.'
        }
        return
    }
    try {
        if ($Live.AccountTouched -and $Live.AccountExisted -and $Live.AccountEnabled) { & $Enable }
        & $RestoreWinlogon
    } catch {
        # Only disable the account after Windows confirms that autologon is off.
        & $Pause
        & $Disable
        throw
    }
}

function Restore-TdsKioskUpdate($Plan, $Live, $Paths, [string]$StagePath) {
    if (!$Live.AccountTouched -and !$Live.WinlogonTouched) { return }
    $account = Get-TdsWindowsKioskAccount
    Assert-TdsKioskRecoveryAccount $account $Live
    $sessions = @()
    if ($account) {
        $sessions = [TempleDigitalServices.KioskNative]::KioskSessions([Environment]::MachineName, $script:AccountName)
        if ([Diagnostics.Process]::GetCurrentProcess().SessionId -in $sessions) {
            throw 'Switch to the administrator account before recovering the Windows kiosk.'
        }
    }
    $pause = { Set-TdsKioskWinlogon ([ordered]@{ AutoAdminLogon = '0'; ForceAutoLogon = '0' }) }
    $disable = { if ($account) { Disable-LocalUser -SID $account.SID -Confirm:$false } }
    try {
        & $pause
        & $disable
    } catch {
        throw "Could not pause kiosk sign-in. Recovery files remain in $StagePath. $($_.Exception.Message)"
    }

    $steps = @(
        @{ Name = 'profile hive'; RequiredForSignin = $true; Action = {
            Dismount-TdsKioskRecordedHive $Live.HiveMount $sessions
            if ($account) { Stop-TdsKioskSessions $account.SID.Value $sessions }
            elseif ($Live.AccountExisted) { throw 'The original kiosk account is missing.' }
            elseif ($Live.Sid -and (Test-TdsKioskHiveLoaded $Live.Sid)) { throw 'The kiosk profile is still loaded.' }
            if ($sessions.Count) {
                $remaining = [TempleDigitalServices.KioskNative]::KioskSessions([Environment]::MachineName, $script:AccountName)
                Dismount-TdsKioskRecordedHive $Live.HiveMount $remaining
            }
            if ($Live.ProfileTouched) {
                if ($Live.HiveSaved) { Set-TdsKioskUserSettings $Plan $Live.Sid $null @() $Live -Restore }
                elseif (!$Live.ProfileExisted -and (Get-TdsKioskProfilePath $Live.Sid)) {
                    [TempleDigitalServices.KioskNative]::DeleteLocalProfile($Live.Sid)
                }
            }
        }}
        @{ Name = 'program files'; RequiredForSignin = $true; Action = {
            if ($Live.FilesTouched) {
                # Put the old config back before the old shell, which may predate the hash check.
                for ($index = $Live.ProgramFiles.Count - 1; $index -ge 0; $index--) {
                    $file = $Live.ProgramFiles[$index]
                    [IO.File]::Delete("$($file.Target).pending")
                    if ($file.Existed) { Copy-TdsKioskProgramFile $file.Backup $file.Target $file.Sddl }
                    else { [IO.File]::Delete($file.Target) }
                }
            }
        }}
        @{ Name = 'AC timeouts'; Action = {
            if ($Live.PowerTouched) { Set-TdsKioskAcPower $Live.Power['Values'] $Live.Power.Scheme }
        }}
        @{ Name = 'restoration record'; Action = {
            if ($Live.StateTouched) {
                if ($Live.StateExisted) {
                    $original = Import-Clixml -LiteralPath (Join-Path $StagePath 'previous.clixml')
                    Save-TdsKioskState $Paths.State $original
                } else {
                    [IO.File]::Delete($Paths.State)
                    [IO.File]::Delete("$($Paths.State).pending")
                }
            }
        }}
    )
    Invoke-TdsKioskRollbackSteps $steps -StagePath $StagePath -RestoreSignin {
        param($ready)
        # A new account is removed only after its profile was cleaned up. Its
        # state still has a journal if an interrupted account creation lacked a SID.
        if ($ready -and !$Live.AccountExisted -and $account) {
            Remove-LocalUser -SID $account.SID -Confirm:$false
            $account = $null
        }
        Restore-TdsKioskSignin $Live $ready -Enable {
            Enable-LocalUser -SID $account.SID -Confirm:$false
        } -RestoreWinlogon {
            Restore-TdsKioskWinlogon $Plan.Winlogon.Keys $Live.Winlogon
        } -Pause $pause -Disable $disable
    }
}

function Repair-TdsKioskUpdate($Plan, $Paths) {
    if (!(Test-Path -LiteralPath $Paths.Stage)) { return }
    Assert-TdsKioskPathAcl $Plan.Root $false $true
    Assert-TdsKioskPathAcl $Paths.Private $true $true
    Assert-TdsKioskPathAcl $Paths.Stage $true $true
    if ([IO.File]::Exists((Join-Path $Paths.Stage 'live.clixml'))) {
        throw 'The kiosk recovery folder contains an older snapshot without an update journal. Retain it for administrator recovery.'
    }
    Resume-TdsKioskUpdate $Paths.Stage {
        param($live)
        Restore-TdsKioskUpdate $Plan $live $Paths $Paths.Stage
    }
}

function Invoke-TdsWindowsKioskInstall($Plan, $Certificate, [string]$Source) {
    $paths = Get-TdsWindowsKioskPaths $Plan.Root
    $parent = Split-Path -Parent $Plan.Root
    Assert-TdsKioskNoReparse (Split-Path -Parent $parent)
    $createdParent = [TempleDigitalServices.KioskNative]::CreateKioskDirectory($parent, $true)
    Assert-TdsKioskPathAcl $parent $false $true
    [void][TempleDigitalServices.KioskNative]::CreateKioskDirectory($Plan.Root, $true)
    Assert-TdsKioskPathAcl $Plan.Root $false $true
    [void][TempleDigitalServices.KioskNative]::CreateKioskDirectory($paths.Private, $false)
    Assert-TdsKioskPathAcl $paths.Private $true $true
    $stagePath = $paths.Stage
    if (![TempleDigitalServices.KioskNative]::CreateKioskDirectory($stagePath, $false)) {
        throw 'A previous setup left recovery files in the kiosk administrator directory.'
    }
    Assert-TdsKioskPathAcl $stagePath $true $true
    $live = @{
        Version = 2
        Journal = (Join-Path $stagePath 'journal.clixml')
        HiveBackup = (Join-Path $stagePath 'profile.hiv')
        ProgramFiles = @(
            @{ Target = $Plan.Shell; Backup = (Join-Path $stagePath 'previous.exe'); Pending = (Join-Path $stagePath 'pending-shell.exe') }
            @{ Target = $Plan.Config; Backup = (Join-Path $stagePath 'previous.json'); Pending = (Join-Path $stagePath 'pending-config.json') }
        )
    }
    try {
        Invoke-TdsKioskUpdate $live -Stage {
            Stage-TdsKioskProgramFiles $Plan $Source $stagePath
        } -Capture {
            param($snapshot)
            $snapshot.Winlogon = Get-TdsKioskWinlogonSnapshot $Plan.Winlogon.Keys
            $snapshot.StateExisted = [IO.File]::Exists($paths.State)
            if ($snapshot.StateExisted) {
                Assert-TdsKioskNoReparse $paths.State
                Copy-TdsKioskBackup $paths.State (Join-Path $stagePath 'previous.clixml')
            }
            foreach ($file in $snapshot.ProgramFiles) {
                $file.Existed = [IO.File]::Exists($file.Target)
                if ($file.Existed) {
                    Assert-TdsKioskNoReparse $file.Target
                    $acl = Get-Acl -LiteralPath $file.Target
                    Assert-TdsKioskAcl $acl $false $false
                    $file.Sddl = $acl.Sddl
                    Copy-TdsKioskBackup $file.Target $file.Backup
                }
            }
            if ($Plan.NeverSleep) { $snapshot.Power = Get-TdsKioskAcPower }
            $account = Get-TdsWindowsKioskAccount
            $snapshot.AccountExisted = [bool]$account
            if ($snapshot.AccountExisted) {
                $snapshot.AccountEnabled = $account.Enabled
                $snapshot.Sid = $account.SID.Value
                $snapshot.ProfileExisted = [bool](Get-TdsKioskProfilePath $snapshot.Sid)
            }
            Save-TdsKioskPasswordBackup $snapshot $stagePath
            Save-TdsKioskUpdateJournal $snapshot
        } -Apply {
            param($snapshot)
            $state = @{
                Version = 1; Sid = ''; Power = @{}; Thumbprints = @(); CreatedParent = $createdParent
                Winlogon = $snapshot.Winlogon.Clone(); WinlogonNames = @($Plan.Winlogon.Keys)
            }
            if ($snapshot.StateExisted) {
                $state = Import-Clixml -LiteralPath (Join-Path $stagePath 'previous.clixml')
                if ($state.Version -ne 1) { throw 'The kiosk restoration record has an unsupported version.' }
                Save-TdsKioskOriginalWinlogon $state $Plan.Winlogon.Keys $snapshot.Winlogon
            }
            $account = Get-TdsWindowsKioskAccount
            $recordedSid = $state.Sid
            Assert-TdsWindowsKioskAccount $account $recordedSid
            if ([bool]$account -ne $snapshot.AccountExisted -or ($account -and $account.SID.Value -ne $snapshot.Sid)) {
                throw 'The kiosk account changed after its state was captured.'
            }
            if ($account) {
                $sessions = [TempleDigitalServices.KioskNative]::KioskSessions([Environment]::MachineName, $script:AccountName)
                if (($sessions.Count -and !$recordedSid) -or [Diagnostics.Process]::GetCurrentProcess().SessionId -in $sessions) {
                    throw 'Run setup from the administrator session after signing out the existing tdskiosk.'
                }
                Set-TdsKioskUpdateIntent $snapshot @('WinlogonTouched', 'AccountTouched')
                Set-TdsKioskWinlogon ([ordered]@{ AutoAdminLogon = '0'; ForceAutoLogon = '0' })
                Disable-LocalUser -SID $account.SID -Confirm:$false
                Stop-TdsKioskSessions $snapshot.Sid $sessions
            } else {
                if ($recordedSid -and (Get-TdsKioskProfilePath $recordedSid)) {
                    throw 'The recorded kiosk account is missing. Run -Remove to retire its old profile, then run setup.'
                }
                $newAccount = @{
                    Name = $script:AccountName; FullName = 'Service Desk Kiosk'; Description = $script:AccountDescription
                    Disabled = $true; NoPassword = $true; UserMayNotChangePassword = $true; Confirm = $false
                }
                Set-TdsKioskUpdateIntent $snapshot @('WinlogonTouched', 'AccountTouched')
                Set-TdsKioskWinlogon ([ordered]@{ AutoAdminLogon = '0'; ForceAutoLogon = '0' })
                $account = New-LocalUser @newAccount
                $snapshot.Sid = $account.SID.Value
            }
            Set-TdsKioskUpdateIntent $snapshot 'ProfileTouched'
            Set-TdsKioskUserSettings $Plan $snapshot.Sid $Certificate $state.Thumbprints $snapshot
            Set-TdsKioskUpdateIntent $snapshot 'FilesTouched'
            foreach ($file in $snapshot.ProgramFiles) { Copy-TdsKioskProgramFile $file.Pending $file.Target }
            $state.Sid = $snapshot.Sid
            $state.Thumbprints = @($Certificate.Thumbprint)
            if ($snapshot.Power) {
                $scheme = $snapshot.Power.Scheme.ToString()
                if (!$state.Power.ContainsKey($scheme)) { $state.Power[$scheme] = $snapshot.Power['Values'] }
                Set-TdsKioskUpdateIntent $snapshot 'PowerTouched'
                Set-TdsKioskAcPower @{ Sleep = 0; Display = 0 } $snapshot.Power.Scheme
            }
            Set-TdsKioskUpdateIntent $snapshot 'StateTouched'
            Save-TdsKioskState $paths.State $state
            if (!$recordedSid -or !$snapshot.AccountExisted) {
                $settings = @{
                    SID = $account.SID; FullName = 'Service Desk Kiosk'; AccountNeverExpires = $true
                    PasswordNeverExpires = $true; UserMayChangePassword = $false; Confirm = $false
                }
                Set-LocalUser @settings
                $users = [Security.Principal.SecurityIdentifier]::new('S-1-5-32-545')
                if (!(Get-LocalGroupMember -SID $users | Where-Object SID -eq $account.SID)) {
                    Add-LocalGroupMember -SID $users -Member $account -Confirm:$false
                }
                if ($snapshot.AccountExisted) {
                    Set-TdsKioskUpdateIntent $snapshot 'PasswordChangePending'
                    [TempleDigitalServices.KioskNative]::SetBlankPassword($script:AccountName)
                }
            }
            Enable-LocalUser -SID $account.SID -Confirm:$false
            Set-TdsKioskWinlogon $Plan.Winlogon
        } -Rollback {
            param($snapshot)
            Restore-TdsKioskUpdate $Plan $snapshot $paths $stagePath
        }
    } finally {
        # Cancellation can run finally without reaching the rollback handler.
        if ($live.CanClear -or ![IO.File]::Exists($live.Journal)) { Clear-TdsKioskUpdateStage $stagePath }
    }
    Write-Host 'Windows kiosk configured. Restart Windows when ready to sign in as tdskiosk.'
}

function Remove-TdsWindowsKiosk($Plan) {
    $paths = Get-TdsWindowsKioskPaths $Plan.Root
    if (![IO.File]::Exists($paths.State)) { return }
    $parent = Split-Path -Parent $Plan.Root
    Assert-TdsKioskPathAcl $parent $false $true
    Assert-TdsKioskPathAcl $Plan.Root $false $true
    Assert-TdsKioskPathAcl $paths.Private $true $true
    Assert-TdsKioskNoReparse $paths.State
    $publicNames = @('TdsKioskShell.exe', 'kiosk.json', 'admin')
    $privateNames = @('pending-shell.exe', 'pending-config.json', 'restore.clixml.pending', 'restore.clixml')
    foreach ($item in Get-ChildItem -LiteralPath $Plan.Root -Force) {
        if ($item.Name -notin $publicNames) { throw 'Unexpected files in the kiosk program directory. Removal has not started.' }
    }
    foreach ($item in Get-ChildItem -LiteralPath $paths.Private -Force) {
        if ($item.Name -notin $privateNames -or $item -isnot [IO.FileInfo]) {
            throw 'Unexpected files in the kiosk restoration directory. Removal has not started.'
        }
    }
    $state = Import-Clixml -LiteralPath $paths.State
    if ($state.Version -ne 1) { throw 'The kiosk restoration record has an unsupported version.' }

    $account = Get-TdsWindowsKioskAccount
    $sid = $state.Sid
    if ($account -and $sid) {
        Assert-TdsWindowsKioskAccount $account $sid
        $sessions = [TempleDigitalServices.KioskNative]::KioskSessions([Environment]::MachineName, $script:AccountName)
        if ([Diagnostics.Process]::GetCurrentProcess().SessionId -in $sessions) {
            throw 'Switch to the administrator account before removing the Windows kiosk.'
        }
        Set-TdsKioskWinlogon ([ordered]@{ AutoAdminLogon = '0'; ForceAutoLogon = '0' })
        Disable-LocalUser -SID $account.SID -Confirm:$false
        Stop-TdsKioskSessions $sid $sessions
    }
    if ($sid) {
        $profile = Get-TdsKioskProfilePath $sid
        if ($profile) {
            Assert-TdsKioskNoReparse $profile
            if (Test-TdsKioskHiveLoaded $sid) { throw 'The kiosk profile is still loaded.' }
            [TempleDigitalServices.KioskNative]::DeleteLocalProfile($sid)
        }
        if ($account) { Remove-LocalUser -SID $account.SID -Confirm:$false }
    }
    foreach ($scheme in $state.Power.Keys) {
        Set-TdsKioskAcPower $state.Power[$scheme] ([guid]$scheme)
    }
    $recordedNames = $state.WinlogonNames
    if (!$recordedNames) { $recordedNames = @($Plan.Winlogon.Keys | Where-Object { $_ -ne 'AutoLogonCount' }) }
    Restore-TdsKioskWinlogon $recordedNames $state.Winlogon

    foreach ($file in 'TdsKioskShell.exe', 'kiosk.json') {
        [IO.File]::Delete((Join-Path $Plan.Root $file))
    }
    foreach ($file in 'pending-shell.exe', 'pending-config.json', 'restore.clixml.pending') {
        [IO.File]::Delete((Join-Path $paths.Private $file))
    }
    [IO.File]::Delete($paths.State)
    [IO.Directory]::Delete($paths.Private)
    [IO.Directory]::Delete($Plan.Root)
    if ($state.CreatedParent -and ![IO.Directory]::GetFileSystemEntries($parent).Length) {
        [IO.Directory]::Delete($parent)
    }
    Write-Host 'Windows kiosk removed. Google Chrome remains installed.'
}

function Invoke-TdsKioskOperation([bool]$Remove, [scriptblock]$Repair, [scriptblock]$Install, [scriptblock]$Uninstall) {
    & $Repair
    if ($Remove) { & $Uninstall }
    else { & $Install }
}

function Invoke-TdsWindowsKioskPlan($Plan, $Certificate, [string]$Source, [switch]$Remove, [string]$CertificatePath) {
    $mutex = [Threading.Mutex]::new($false, 'Global\TempleDigitalServices.WindowsKioskSetup')
    try {
        try { $locked = $mutex.WaitOne(0) }
        catch [Threading.AbandonedMutexException] { $locked = $true }
        if (!$locked) { throw 'Another kiosk setup or removal is in progress.' }
        try {
            Initialize-TdsWindowsKioskNative
            $paths = Get-TdsWindowsKioskPaths $Plan.Root
            Invoke-TdsKioskOperation $Remove -Repair {
                Repair-TdsKioskUpdate $Plan $paths
            } -Install {
                Assert-TdsWindowsKioskAccount (Get-TdsWindowsKioskAccount)
                $checked = $Certificate
                try {
                    if (!$checked) {
                        $bytes = Get-TdsWindowsCertificateBytes -Path $CertificatePath -SetupUrl $Plan.Endpoint.SetupUrl
                        $checked = Read-TdsWindowsSiteCA $bytes $Plan.Fingerprint
                    }
                    Invoke-TdsWindowsKioskInstall $Plan $checked $Source
                } finally {
                    if ($checked -and !$Certificate) { $checked.Dispose() }
                }
            } -Uninstall {
                Remove-TdsWindowsKiosk $Plan
            }
        } finally { $mutex.ReleaseMutex() }
    } finally { $mutex.Dispose() }
}

Export-ModuleMember -Function @(
    'Assert-TdsWindowsKioskAccount', 'Assert-TdsWindowsKioskPlatform', 'Build-TdsWindowsKioskShell',
    'ConvertTo-TdsKioskFingerprint', 'Get-TdsKioskSha256', 'Get-TdsManagedOnlyChromePolicies',
    'Get-TdsWindowsCertificateBytes', 'Get-TdsWindowsChromePath', 'Get-TdsWindowsKioskAccount',
    'Get-TdsWindowsKioskPaths', 'Invoke-TdsWindowsKioskPlan', 'New-TdsWindowsKioskPlan',
    'Read-TdsWindowsSiteCA', 'Resolve-TdsWindowsKioskEndpoint', 'Test-TdsKioskAutoLogonCount', 'Test-TdsWindowsSiteCA'
)
