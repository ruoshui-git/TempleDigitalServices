using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Management;
using System.Net;
using System.Net.Http;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using System.Windows.Forms;

namespace TempleDigitalServices
{
    public sealed class KioskSettings
    {
        public string KioskUrl { get; set; }
        public string ChromePath { get; set; }
        public string ShellSha256 { get; set; }

        public static KioskSettings ReadMatching(string settingsPath, string executablePath)
        {
            try
            {
                var settings = new JavaScriptSerializer().Deserialize<KioskSettings>(File.ReadAllText(settingsPath));
                if (settings == null || String.IsNullOrEmpty(settings.ShellSha256)) return null;
                using (var sha = SHA256.Create())
                using (var executable = File.OpenRead(executablePath))
                {
                    string hash = BitConverter.ToString(sha.ComputeHash(executable)).Replace("-", "");
                    return String.Equals(hash, settings.ShellSha256, StringComparison.OrdinalIgnoreCase) ? settings : null;
                }
            }
            catch (IOException) { return null; }
            catch (UnauthorizedAccessException) { return null; }
            catch (ArgumentException) { return null; }
            catch (InvalidOperationException) { return null; }
        }
    }

    public static class KioskKeys
    {
        public static bool Block(Keys key, bool control, bool shift, bool alt, bool windows)
        {
            if (windows || key == Keys.LWin || key == Keys.RWin)
                return true;
            if (alt && !control && key == Keys.Tab)
                return true;
            if (alt && !control && !shift)
            {
                switch (key)
                {
                    case Keys.Escape: case Keys.F4: case Keys.Space:
                    case Keys.Left: case Keys.Right: case Keys.Home: case Keys.F: case Keys.E:
                        return true;
                }
            }
            if (control && !alt && shift)
            {
                switch (key)
                {
                    case Keys.Escape: case Keys.N: case Keys.T: case Keys.D: case Keys.P:
                    case Keys.A: case Keys.B: case Keys.M: case Keys.O: case Keys.Delete:
                    case Keys.I: case Keys.J: case Keys.C:
                        return true;
                }
            }
            if (control && !alt && !shift)
            {
                switch (key)
                {
                    case Keys.Escape: case Keys.T: case Keys.N: case Keys.H: case Keys.J:
                    case Keys.D: case Keys.U: case Keys.O: case Keys.S: case Keys.P:
                        return true;
                }
            }
            return !control && !alt && (key == Keys.F10 ||
                (!shift && (key == Keys.F1 || key == Keys.F12 || key == Keys.Apps)));
        }
    }

    internal sealed class KeyboardHook : IDisposable
    {
        private const int LowLevelKeyboard = 13;
        private const int KeyDown = 0x0100;
        private const int SystemKeyDown = 0x0104;
        private const int AltDown = 0x20;
        private readonly HookCallback callback;
        private readonly bool[] swallowed = new bool[256];
        private readonly IntPtr handle;
        private bool leftWindows;
        private bool rightWindows;

        private delegate IntPtr HookCallback(int code, IntPtr message, IntPtr data);

        [DllImport("user32.dll", SetLastError = true)]
        private static extern IntPtr SetWindowsHookEx(int id, HookCallback callback, IntPtr module, uint thread);
        [DllImport("user32.dll")]
        private static extern IntPtr CallNextHookEx(IntPtr hook, int code, IntPtr message, IntPtr data);
        [DllImport("user32.dll")]
        private static extern bool UnhookWindowsHookEx(IntPtr hook);
        [DllImport("user32.dll")]
        private static extern short GetAsyncKeyState(Keys key);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode)]
        private static extern IntPtr GetModuleHandle(string module);

        public KeyboardHook()
        {
            leftWindows = IsDown(Keys.LWin);
            rightWindows = IsDown(Keys.RWin);
            callback = OnKey;
            handle = SetWindowsHookEx(LowLevelKeyboard, callback, GetModuleHandle(null), 0);
            if (handle == IntPtr.Zero)
                throw new System.ComponentModel.Win32Exception();
        }

        private static bool IsDown(Keys key)
        {
            return (GetAsyncKeyState(key) & 0x8000) != 0;
        }

        private IntPtr OnKey(int code, IntPtr message, IntPtr data)
        {
            if (code == 0)
            {
                int vk = Marshal.ReadInt32(data);
                int flags = Marshal.ReadInt32(data, 8);
                bool down = message.ToInt32() == KeyDown || message.ToInt32() == SystemKeyDown;
                Keys key = (Keys)vk;
                if (key == Keys.LWin || key == Keys.RWin)
                {
                    if (key == Keys.LWin) leftWindows = down;
                    else rightWindows = down;
                    return new IntPtr(1);
                }
                if (vk >= 0 && vk < swallowed.Length)
                {
                    if (swallowed[vk])
                    {
                        swallowed[vk] = down;
                        return new IntPtr(1);
                    }
                    if (down && KioskKeys.Block(key, IsDown(Keys.ControlKey), IsDown(Keys.ShiftKey),
                            (flags & AltDown) != 0 || IsDown(Keys.Menu), leftWindows || rightWindows))
                    {
                        swallowed[vk] = true;
                        return new IntPtr(1);
                    }
                }
            }
            return CallNextHookEx(handle, code, message, data);
        }

        public void Dispose()
        {
            UnhookWindowsHookEx(handle);
        }
    }

    internal sealed class ConnectingWindow : Form
    {
        public ConnectingWindow(bool maintenance)
        {
            Text = "Service Desk";
            BackColor = ColorTranslator.FromHtml("#FAF9F7");
            FormBorderStyle = FormBorderStyle.None;
            ShowInTaskbar = false;
            StartPosition = FormStartPosition.Manual;
            Bounds = Screen.PrimaryScreen.Bounds;
            TopMost = true;
            AutoScaleMode = AutoScaleMode.Dpi;

            var layout = new TableLayoutPanel { Dock = DockStyle.Fill, ColumnCount = 1, RowCount = 4 };
            layout.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
            layout.RowStyles.Add(new RowStyle(SizeType.Percent, 50));
            layout.RowStyles.Add(new RowStyle(SizeType.AutoSize));
            layout.RowStyles.Add(new RowStyle(SizeType.AutoSize));
            layout.RowStyles.Add(new RowStyle(SizeType.Percent, 50));
            layout.Controls.Add(Line(maintenance ? "\u8bbe\u5907\u7ef4\u62a4\u4e2d" : "\u6b63\u5728\u8fde\u63a5\u670d\u52a1\u53f0\u2026",
                33, FontStyle.Bold, "#1C1A17"), 0, 1);
            layout.Controls.Add(Line(maintenance ? "Kiosk maintenance" : "Connecting to Service Desk\u2026",
                18, FontStyle.Regular, "#5C564D"), 0, 2);
            Controls.Add(layout);
        }

        private static Label Line(string text, float points, FontStyle style, string color)
        {
            return new Label
            {
                Text = text,
                AutoSize = true,
                Anchor = AnchorStyles.None,
                Font = new Font("Microsoft YaHei UI", points, style),
                ForeColor = ColorTranslator.FromHtml(color),
                Margin = new Padding(16, 4, 16, 4)
            };
        }
    }

    internal static class KioskShell
    {
        [STAThread]
        public static void Main()
        {
            bool first;
            // The Local namespace is scoped to the interactive session.
            using (var instance = new Mutex(true, @"Local\TempleDigitalServices.KioskShell", out first))
            {
                if (!first) return;
                var settingsPath = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "kiosk.json");
                var settings = KioskSettings.ReadMatching(settingsPath, System.Reflection.Assembly.GetExecutingAssembly().Location);
                Uri kiosk = null;
                bool ready = settings != null && Uri.TryCreate(settings.KioskUrl, UriKind.Absolute, out kiosk) &&
                    kiosk.Scheme == Uri.UriSchemeHttps && File.Exists(settings.ChromePath);

                Application.EnableVisualStyles();
                Application.SetCompatibleTextRenderingDefault(false);
                ServicePointManager.SecurityProtocol = (SecurityProtocolType)0; // Use Windows TLS defaults.
                using (var window = new ConnectingWindow(!ready))
                using (var keyboard = new KeyboardHook())
                {
                    if (ready)
                        window.Shown += async (sender, args) => await Supervise(window, settings.ChromePath, kiosk);
                    Application.Run(window);
                }
            }
        }

        private static async Task Supervise(Form window, string chromePath, Uri kiosk)
        {
            var probe = new Uri(kiosk, "/up");
            using (var client = new HttpClient(new HttpClientHandler
            {
                AllowAutoRedirect = false,
                UseCookies = false,
                UseProxy = false
            }))
            {
                client.Timeout = TimeSpan.FromSeconds(10);
                while (!await IsUp(client, probe))
                    await Task.Delay(2000);
            }

            var profile = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
                "TempleDigitalServices", "kiosk-profile");
            var start = new ProcessStartInfo(chromePath)
            {
                Arguments = "--kiosk --no-first-run --noerrdialogs --hide-crash-restore-bubble " +
                    "--user-data-dir=\"" + profile + "\" \"" + kiosk.AbsoluteUri + "\"",
                UseShellExecute = false
            };
            window.Hide();
            var failures = new ChromeRestartDelay();
            int session;
            using (var current = Process.GetCurrentProcess()) session = current.SessionId;
            while (true)
            {
                try
                {
                    // WMI discovery runs away from the UI thread that services the keyboard hook.
                    DateTime observedAfter = DateTime.UtcNow;
                    int? owner = await Task.Run(() => ChromeProfile.FindOwner(session, profile));
                    var lifetime = Stopwatch.StartNew();
                    using (var browser = ChromeProfile.OpenOrLaunch(owner,
                        id => GetRunningProcess(id, session, observedAfter), () => Process.Start(start)))
                    {
                        if (browser != null)
                        {
                            window.Hide();
                            while (!browser.HasExited)
                                await Task.Delay(250);
                        }
                    }
                    await Task.Delay(failures.AfterExit(lifetime.Elapsed));
                }
                catch (System.ComponentModel.Win32Exception) { window.Show(); }
                catch (ManagementException) { window.Show(); }
                catch (UnauthorizedAccessException) { window.Show(); }
                catch (System.Runtime.InteropServices.COMException) { window.Show(); }
                if (window.Visible)
                {
                    await Task.Delay(failures.AfterExit(TimeSpan.Zero));
                }
            }
        }

        private static Process GetRunningProcess(int id, int session, DateTime observedAfter)
        {
            Process process = null;
            try
            {
                process = Process.GetProcessById(id);
                // Hold a handle while validating and supervising so it cannot refer to a new PID owner.
                if (process.Handle != IntPtr.Zero && !process.HasExited &&
                    ChromeProfile.IsObservedBrowser(process.ProcessName, process.SessionId, session,
                        process.StartTime.ToUniversalTime(), observedAfter))
                {
                    Process browser = process;
                    process = null;
                    return browser;
                }
                return null;
            }
            catch (ArgumentException) { return null; } // The discovered process exited.
            catch (InvalidOperationException) { return null; }
            finally { if (process != null) process.Dispose(); }
        }

        private static async Task<bool> IsUp(HttpClient client, Uri probe)
        {
            try
            {
                using (var response = await client.GetAsync(probe, HttpCompletionOption.ResponseHeadersRead))
                    return response.StatusCode == HttpStatusCode.OK;
            }
            catch (HttpRequestException) { return false; }
            catch (TaskCanceledException) { return false; }
        }
    }

    public sealed class ChromeRestartDelay
    {
        private int seconds = 1;

        public int AfterExit(TimeSpan lifetime)
        {
            if (lifetime >= TimeSpan.FromSeconds(5))
            {
                seconds = 1;
                return 1000;
            }
            int delay = seconds * 1000;
            seconds = Math.Min(seconds * 2, 16);
            return delay;
        }
    }

    public static class ChromeProfile
    {
        [DllImport("shell32.dll", CharSet = CharSet.Unicode, ExactSpelling = true, SetLastError = true)]
        private static extern IntPtr CommandLineToArgvW(string commandLine, out int count);
        [DllImport("kernel32.dll")]
        private static extern IntPtr LocalFree(IntPtr address);

        public static Process OpenOrLaunch(int? owner, Func<int, Process> open, Func<Process> launch)
        {
            return owner.HasValue ? open(owner.Value) : launch();
        }

        public static bool IsObservedBrowser(string name, int session, int expectedSession, DateTime started, DateTime observedAfter)
        {
            return String.Equals(name, "chrome", StringComparison.OrdinalIgnoreCase) &&
                session == expectedSession && started <= observedAfter;
        }

        public static bool OwnsProfile(string commandLine, string profile)
        {
            if (String.IsNullOrWhiteSpace(commandLine)) return false;
            int count;
            IntPtr arguments = CommandLineToArgvW(commandLine, out count);
            if (arguments == IntPtr.Zero) throw new System.ComponentModel.Win32Exception();
            try
            {
                const string profileSwitch = "--user-data-dir=";
                string suppliedProfile = null;
                for (int index = 1; index < count; index++)
                {
                    string argument = Marshal.PtrToStringUni(Marshal.ReadIntPtr(arguments, index * IntPtr.Size));
                    if (argument == "--") break;
                    if (argument.StartsWith("--type=", StringComparison.Ordinal)) return false;
                    if (argument.StartsWith(profileSwitch, StringComparison.Ordinal))
                        suppliedProfile = argument.Substring(profileSwitch.Length);
                }
                string supplied = NormalizeProfile(suppliedProfile);
                return supplied != null && String.Equals(supplied, NormalizeProfile(profile), StringComparison.OrdinalIgnoreCase);
            }
            finally { LocalFree(arguments); }
        }

        private static string NormalizeProfile(string path)
        {
            if (String.IsNullOrEmpty(path)) return null;
            try
            {
                string root = Path.GetPathRoot(path);
                if (String.IsNullOrEmpty(root) || root.Length < 3) return null;
                return Path.GetFullPath(path).TrimEnd('\\', '/');
            }
            catch (ArgumentException) { return null; }
            catch (NotSupportedException) { return null; }
            catch (PathTooLongException) { return null; }
        }

        internal static int? FindOwner(int session, string profile)
        {
            string query = "SELECT ProcessId, CommandLine FROM Win32_Process WHERE Name='chrome.exe' AND SessionId=" +
                session.ToString(System.Globalization.CultureInfo.InvariantCulture);
            using (var search = new ManagementObjectSearcher(query))
            using (var processes = search.Get())
            {
                foreach (ManagementObject process in processes)
                {
                    using (process)
                    {
                        if (OwnsProfile((string)process["CommandLine"], profile))
                            return Convert.ToInt32(process["ProcessId"]);
                    }
                }
            }
            return null;
        }
    }
}
