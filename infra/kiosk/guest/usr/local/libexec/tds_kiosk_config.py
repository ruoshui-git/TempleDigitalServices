import ipaddress
import json
import os
import re
import subprocess
import tempfile
from pathlib import Path

ETC = Path("/etc")
CONFIG = ETC / "tds-kiosk"
STATE = Path("/var/lib/tds-kiosk")
RUN = Path("/run/tds-kiosk")
CONNECTING_PAGE = Path("/var/snap/chromium/common/tds-recovery/connecting.html")
CABLE_HOST = "192.168.137.1"
CABLE_GUEST = "192.168.137.2"
LABEL = r"[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?"
CHMEETINGS = re.compile(rf"https://((?!www\.){LABEL}\.chmeetings\.com)(?::443)?/?")
DEFAULTS = {
    "TDS_PLATFORM": "",
    "TDS_HOST_LINK": "",
    "TDS_HOST_NAME": "",
    "TDS_HOST_ADDRESS": "",
    "TDS_SD_PORT": "8111",
    "TDS_MOCK_PORT": "8112",
    "TDS_PERSIST_PAIRING": "0",
    "TDS_CHMEETINGS_ORIGIN": "",
    "TDS_ALLOW_CONSOLE_SWITCH": "0",
    "TDS_KIOSK_HOSTNAME": "tds-kiosk",
}
BEGIN = "# BEGIN TDS HOST"
END = "# END TDS HOST"


class KioskError(Exception):
    pass


def cmd(*args, check=True, timeout=45):
    # Captured diagnostics can contain SSIDs, machine names and upstream URLs.
    return subprocess.run(args, text=True, encoding="utf-8", errors="replace",
                          stdin=subprocess.DEVNULL, capture_output=True,
                          check=check, timeout=timeout,
                          env={**os.environ, "LC_ALL": "C.UTF-8"})


def succeeds(*args, **kwargs):
    return cmd(*args, check=False, **kwargs).returncode == 0


def ipv4(value):
    try:
        address = ipaddress.IPv4Address(value)
    except ValueError:
        return False
    return (str(address) == value and value.split(".")[0] != "0"
            and not (address.is_loopback or address.is_link_local
                     or address.is_multicast or address.is_reserved))


def validate(settings):
    platform = settings["TDS_PLATFORM"]
    link = settings["TDS_HOST_LINK"]
    address = settings["TDS_HOST_ADDRESS"]
    if (platform, link) not in {("hardware", "lan"), ("hardware", "cable"), ("hyperv", "switch")}:
        raise KioskError("Invalid kiosk platform or host link.")
    name = settings["TDS_HOST_NAME"]
    if (name or link == "lan") and not re.fullmatch(LABEL, name):
        raise KioskError("Enter a lowercase host DNS label.")
    if not re.fullmatch(LABEL, settings["TDS_KIOSK_HOSTNAME"]):
        raise KioskError("Invalid kiosk DNS label.")
    if link == "cable" and address != CABLE_HOST:
        raise KioskError("The cable host address is fixed.")
    if (address or link == "switch") and not ipv4(address):
        raise KioskError("Enter a canonical non-loopback IPv4 unicast address.")
    for key in ("TDS_SD_PORT", "TDS_MOCK_PORT"):
        port = settings[key]
        if not re.fullmatch(r"[1-9][0-9]{0,4}", port) or int(port) > 65535:
            raise KioskError("Invalid kiosk port.")
    if settings["TDS_SD_PORT"] == settings["TDS_MOCK_PORT"]:
        raise KioskError("The Service Desk and mock ports must differ.")
    for key in ("TDS_PERSIST_PAIRING", "TDS_ALLOW_CONSOLE_SWITCH"):
        if settings[key] not in {"0", "1"}:
            raise KioskError("Kiosk switches must be 0 or 1.")
    if settings["TDS_CHMEETINGS_ORIGIN"] and not CHMEETINGS.fullmatch(settings["TDS_CHMEETINGS_ORIGIN"]):
        raise KioskError("Supply the exact ChMeetings HTTPS origin with the default port and no form path.")
    return settings


def read_settings(path):
    settings = DEFAULTS.copy()
    seen = set()
    for line in path.read_text(encoding="ascii").splitlines():
        if not line or line.startswith("#"):
            continue
        key, sep, value = line.partition("=")
        if not sep or key not in DEFAULTS or key in seen:
            raise KioskError("Invalid or duplicate kiosk configuration key.")
        settings[key] = value
        seen.add(key)
    return validate(settings)


def atomic_write(path, value, mode=0o644):
    if path.exists() and path.read_bytes() == value.encode("utf-8") and path.stat().st_mode & 0o777 == mode:
        return False
    with tempfile.NamedTemporaryFile(dir=path.parent, prefix=f".{path.name}.", delete=False) as temp:
        staging = Path(temp.name)
        try:
            os.fchmod(temp.fileno(), mode)
            temp.write(value.encode("utf-8"))
            temp.close()
            staging.replace(path)
        finally:
            staging.unlink(missing_ok=True)
    return True


def save_settings(path, settings):
    validate(settings)
    atomic_write(path, "".join(f"{key}={settings[key]}\n" for key in DEFAULTS))


def endpoint(settings):
    if settings["TDS_HOST_LINK"] == "lan":
        return f'{settings["TDS_HOST_NAME"]}.local'
    return settings["TDS_HOST_ADDRESS"]


def origin(settings):
    return f'https://{endpoint(settings)}:{settings["TDS_SD_PORT"]}'


def policy(settings):
    host = endpoint(settings)
    allow = [f"https://.{host}:{settings[key]}" for key in ("TDS_SD_PORT", "TDS_MOCK_PORT")]
    chmeetings = CHMEETINGS.fullmatch(settings["TDS_CHMEETINGS_ORIGIN"])
    if chmeetings:
        allow.append(f"https://.{chmeetings[1]}:443")
    allow.append(CONNECTING_PAGE.as_uri())
    return {
        "URLBlocklist": ["*"],
        "URLAllowlist": allow,
        "DeveloperToolsAvailability": 2,
        "DownloadRestrictions": 3,
        "AllowFileSelectionDialogs": False,
        "TranslateEnabled": False,
        "NewTabPageLocation": f"{origin(settings)}/kiosk",
        "DefaultSearchProviderEnabled": False,
        "IncognitoModeAvailability": 1 if settings["TDS_PERSIST_PAIRING"] == "1" else 2,
        "BackgroundModeEnabled": False,
        "BrowserSignin": 0,
        "PasswordManagerEnabled": False,
        "PrintingEnabled": False,
        "ExtensionInstallBlocklist": ["*"],
    }


def hosts_entries(existing, settings):
    kept = []
    managed = False
    for line in existing.splitlines(keepends=True):
        if line.rstrip("\r\n") == BEGIN and not managed:
            managed = True
        elif line.rstrip("\r\n") == END and managed:
            managed = False
        elif not managed:
            kept.append(line)
    if managed:
        raise KioskError("Repair the incomplete TDS block in /etc/hosts and run render.")
    address = settings["TDS_HOST_ADDRESS"]
    contents = "".join(kept)
    if settings["TDS_HOST_LINK"] == "lan" and address:
        if contents and not contents.endswith("\n"):
            contents += "\n"
        contents += f"{BEGIN}\n{address}\t{endpoint(settings)}\n{END}\n"
    return contents


def render_files(settings):
    CONNECTING_PAGE.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
    atomic_write(CONNECTING_PAGE, """<!doctype html>
<html lang="zh-CN">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'">
<title>正在连接服务台…</title>
<style>
  :root {
    --tds-bg: #FAF9F7;
    --tds-text: #1C1A17;
    --tds-text-muted: #5C564D;
    --tds-font-sans: system-ui, -apple-system, "PingFang SC", "Hiragino Sans GB",
      "Microsoft YaHei UI", "Microsoft YaHei", "Noto Sans CJK SC", "Noto Sans SC",
      "Source Han Sans SC", sans-serif;
  }
  body {
    margin: 0;
    min-height: 100vh;
    display: grid;
    place-items: center;
    background: var(--tds-bg);
    color: var(--tds-text);
    font: 24px/1.6 var(--tds-font-sans);
  }
  main { max-width: 960px; padding: 32px; text-align: center; }
  h1 { margin: 0; font-size: 44px; font-weight: 600; }
  p { margin: 16px 0 0; color: var(--tds-text-muted); }
</style>
<main>
  <h1>正在连接服务台…</h1>
  <p lang="en">Connecting to Service Desk…</p>
</main>
</html>
""", mode=0o444)
    location = ETC / "chromium-browser/policies/managed"
    location.mkdir(parents=True, exist_ok=True)
    atomic_write(location / "tds-kiosk.json", json.dumps(policy(settings), indent=2) + "\n")
    atomic_write(CONFIG / "browser.env", f"KIOSK_URL={origin(settings)}/kiosk\n")
    hosts = ETC / "hosts"
    atomic_write(hosts, hosts_entries(hosts.read_text(), settings))
    xconf = ETC / "X11/xorg.conf.d"
    xconf.mkdir(parents=True, exist_ok=True)
    allow = settings["TDS_ALLOW_CONSOLE_SWITCH"] == "1"
    atomic_write(xconf / "90-tds-kiosk.conf", f'''Section "ServerFlags"
    Option "DontVTSwitch" "{str(not allow).lower()}"
    Option "DontZap" "true"
    Option "BlankTime" "0"
    Option "StandbyTime" "0"
    Option "SuspendTime" "0"
    Option "OffTime" "0"
EndSection
''')
