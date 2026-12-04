import hashlib
import ipaddress
import json
import os
import pwd
import re
import shutil
import ssl
import subprocess
import sys
import tempfile
from contextlib import ExitStack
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
PUBLIC_CONFIG = {"kiosk.conf", "demo-root.crt"}
REQUIRED_PAYLOAD = PUBLIC_CONFIG | {"grub.key"}
PACKAGE_FILES = re.compile(r"debs/[a-z0-9][a-z0-9A-Z_.+~%-]*\.deb")
SNAP_FILES = re.compile(r"snaps/[a-z0-9][a-z0-9_.+-]*\.(snap|assert)")
TRUST_ANCHOR = Path("/usr/local/share/ca-certificates/tds-demo-root.crt")
SITE_CONSTRAINTS = {
    "DNS:local", "DNS:localhost", "IP:10.0.0.0/255.0.0.0", "IP:172.16.0.0/255.240.0.0",
    "IP:192.168.0.0/255.255.0.0", "IP:127.0.0.0/255.0.0.0",
}


class KioskError(ValueError):
    pass


def cmd(*args, check=True, timeout=45, input: str | None = None, cwd=None):
    # Captured diagnostics can contain SSIDs, machine names and upstream URLs.
    return subprocess.run(args, text=True, encoding="utf-8", errors="replace", capture_output=True,
                          stdin=subprocess.DEVNULL if input is None else None, input=input,
                          check=check, timeout=timeout, cwd=cwd, env={**os.environ, "LC_ALL": "C.UTF-8"})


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


def validate(settings, *, before_firstboot=False):
    platform = settings["TDS_PLATFORM"]
    link = settings["TDS_HOST_LINK"]
    address = settings["TDS_HOST_ADDRESS"]
    if (platform, link) not in {("hardware", "lan"), ("hardware", "cable"), ("hyperv", "switch")}:
        raise KioskError("Invalid kiosk platform or host link.")
    name = settings["TDS_HOST_NAME"]
    if (name or (link == "lan" and not before_firstboot)) and not re.fullmatch(LABEL, name):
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


def parse_settings(contents, *, before_firstboot=False):
    settings = DEFAULTS.copy()
    seen = set()
    for line in contents.splitlines():
        if not line or line.startswith("#"):
            continue
        key, sep, value = line.partition("=")
        if not sep or key not in DEFAULTS or key in seen:
            raise KioskError("Invalid or duplicate kiosk configuration key.")
        settings[key] = value
        seen.add(key)
    return validate(settings, before_firstboot=before_firstboot)


def read_settings(path, *, before_firstboot=False):
    return parse_settings(path.read_text(encoding="ascii"), before_firstboot=before_firstboot)


def read_payload_file(path, limit):
    if path.is_symlink() or not path.is_file():
        raise KioskError("CIDATA must contain regular payload files.")
    with path.open("rb") as stream:
        contents = stream.read(limit + 1)
    if len(contents) > limit:
        raise KioskError("A CIDATA metadata file is too large.")
    return contents


def payload_hashes(source, manifest_digest):
    if source.is_symlink() or not source.is_dir():
        raise KioskError("CIDATA is missing its payload directory.")
    manifest = read_payload_file(source / "manifest.sha256", 1024 * 1024)
    if hashlib.sha256(manifest).hexdigest() != manifest_digest:
        raise KioskError("CIDATA manifest checksum mismatch.")
    hashes = {}
    for line in manifest.decode("ascii", errors="replace").splitlines():
        match = re.fullmatch(r"([0-9a-f]{64})  (\S+)", line)
        if not match:
            raise KioskError("Invalid CIDATA manifest.")
        digest, name = match.groups()
        if name in hashes or (name not in REQUIRED_PAYLOAD and not PACKAGE_FILES.fullmatch(name)
                              and not SNAP_FILES.fullmatch(name)):
            raise KioskError("Unexpected or duplicate CIDATA payload entry.")
        hashes[name] = digest
    if not REQUIRED_PAYLOAD.issubset(hashes) or not any(PACKAGE_FILES.fullmatch(name) for name in hashes):
        raise KioskError("Missing required CIDATA files.")
    snaps = {Path(name).stem for name in hashes if name.endswith(".snap")}
    assertions = {Path(name).stem for name in hashes if name.endswith(".assert")}
    if snaps != assertions:
        raise KioskError("CIDATA snap pairs are incomplete.")
    return hashes


def payload_file(source, name):
    path = source / name
    if path.parent.is_symlink() or path.is_symlink() or not path.is_file():
        raise KioskError("CIDATA must contain regular payload files.")
    return path


def verify_digest(actual, expected):
    if actual != expected:
        raise KioskError("CIDATA file checksum mismatch.")


def verify_file(path, digest):
    with path.open("rb") as stream:
        verify_digest(hashlib.file_digest(stream, "sha256").hexdigest(), digest)


def certificate_info(pem):
    # OpenSSL accepts the first certificate in a bundle. The kiosk must trust
    # exactly the certificate shown in the confirmation.
    if not re.fullmatch(r"\s*-----BEGIN CERTIFICATE-----\r?\n(?:[A-Za-z0-9+/=]+\r?\n)+"
                        r"-----END CERTIFICATE-----\s*", pem, flags=re.ASCII):
        raise KioskError("Expected exactly one PEM CA certificate.")
    result = cmd("openssl", "x509", "-noout", "-sha256", "-fingerprint", "-subject",
                 "-nameopt", "RFC2253", "-ext", "basicConstraints,nameConstraints",
                 input=pem, check=False)
    lines = result.stdout.splitlines()
    fingerprint = re.search(r"(?im)^sha256 fingerprint=((?:[0-9A-F]{2}:){31}[0-9A-F]{2})$", result.stdout)
    subject = next((line.removeprefix("subject=") for line in lines if line.startswith("subject=")), "")
    constraints = next((lines[i + 1].strip() for i, line in enumerate(lines[:-1])
                        if line.startswith("X509v3 Basic Constraints:")), "")
    if result.returncode or not fingerprint or not subject or constraints.split(",")[0] != "CA:TRUE":
        raise KioskError("Expected exactly one PEM CA certificate.")
    match = re.search(r"(?m)^X509v3 Name Constraints:[ \t]*\n[ \t]*Permitted:[ \t]*\n"
                      r"((?:[ \t]*(?:DNS|IP):[^\n]+\n)+)(?=X509v3|\s*\Z)", result.stdout)
    permitted = {entry.strip() for entry in match[1].splitlines()} if match else set()
    # RFC2253 prints components in reverse RDN order. Do not mistake an
    # escaped comma inside a different attribute for the common name.
    site_ca = bool(re.search(r"(?:^|(?<!\\),)CN=TDS Site CA ", subject)) and permitted == SITE_CONSTRAINTS
    return fingerprint[1].upper(), subject, site_ca


def physical_settings(contents):
    settings = parse_settings(contents, before_firstboot=True)
    if settings["TDS_PLATFORM"] != "hardware":
        raise KioskError("The CIDATA settings must select a physical kiosk host link.")
    return settings


def atomic_write(path, value, mode=0o644):
    data = value.encode("utf-8") if isinstance(value, str) else value
    if path.exists() and path.read_bytes() == data and path.stat().st_mode & 0o777 == mode:
        return False
    with tempfile.NamedTemporaryFile(dir=path.parent, prefix=f".{path.name}.", delete=False) as temp:
        staging = Path(temp.name)
        try:
            os.fchmod(temp.fileno(), mode)
            temp.write(data)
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
    chromium, browser, hosts, xorg, _ = rendered_paths()
    location = chromium.parent
    location.mkdir(parents=True, exist_ok=True)
    atomic_write(chromium, json.dumps(policy(settings), indent=2) + "\n")
    atomic_write(browser, f"KIOSK_URL={origin(settings)}/kiosk\n")
    atomic_write(hosts, hosts_entries(hosts.read_text(), settings))
    xorg.parent.mkdir(parents=True, exist_ok=True)
    allow = settings["TDS_ALLOW_CONSOLE_SWITCH"] == "1"
    atomic_write(xorg, f'''Section "ServerFlags"
    Option "DontVTSwitch" "{str(not allow).lower()}"
    Option "DontZap" "true"
    Option "BlankTime" "0"
    Option "StandbyTime" "0"
    Option "SuspendTime" "0"
    Option "OffTime" "0"
EndSection
''')


def rendered_paths():
    return (ETC / "chromium-browser/policies/managed/tds-kiosk.json",
            CONFIG / "browser.env", ETC / "hosts",
            ETC / "X11/xorg.conf.d/90-tds-kiosk.conf", CONNECTING_PAGE)


def nss_databases(home, revision):
    return [directory / suffix
            for directory in (home, home / "snap/chromium/common", home / "snap/chromium" / revision)
            for suffix in (".pki/nssdb", ".local/share/pki/nssdb")]


def nss_has_root(database, expected):
    certificate = cmd("certutil", "-L", "-a", "-d", database, "-n", "TDS Demo Root", check=False)
    if certificate.returncode or ssl.PEM_cert_to_DER_cert(certificate.stdout.strip()) != expected:
        return False
    listing = cmd("certutil", "-L", "-d", database).stdout
    return bool(re.search(r"(?m)^TDS Demo Root[ \t]+C,,[ \t]*$", listing))


def restore_nss_databases(databases, backup):
    with ExitStack() as staged:
        replacements = []
        for i, db in enumerate(databases):
            saved = backup / str(i)
            if not (saved.exists() or db.exists() or db.is_symlink()):
                continue
            db.parent.mkdir(parents=True, exist_ok=True)
            work = Path(staged.enter_context(tempfile.TemporaryDirectory(prefix=".nss-restore-", dir=db.parent)))
            restored = work / "restored"
            if saved.exists():
                shutil.copytree(saved, restored, symlinks=True)
            replacements.append((db, restored, work / "active"))

        # Every saved database is copied before changing any active directory.
        for db, restored, active in replacements:
            had_active = db.exists() or db.is_symlink()
            if had_active:
                db.rename(active)
            try:
                if restored.exists():
                    restored.rename(db)
            except OSError:
                if had_active:
                    active.rename(db)
                raise


def nss_action(args):
    account = pwd.getpwuid(os.geteuid())
    if account.pw_name != "kiosk":
        raise KioskError("Run the NSS helper as the kiosk user.")
    home = Path(account.pw_dir)
    action, *directories = args
    if action not in {"trust", "snapshot", "restore"} or not (
            len(directories) == 1 or (action == "trust" and not directories)):
        raise KioskError("Invalid kiosk NSS action.")
    backup = Path(directories[0]) if directories else None
    if action == "snapshot" or backup is None:
        revision = Path("/snap/chromium/current").resolve(strict=True).name
    else:
        revision = (backup / "revision").read_text(encoding="ascii")
    if not re.fullmatch(r"[A-Za-z0-9_-]+", revision):
        raise KioskError("Invalid kiosk Chromium revision.")
    if action == "trust":
        expected = ssl.PEM_cert_to_DER_cert(TRUST_ANCHOR.read_text(encoding="ascii").strip())
        for db in nss_databases(home, revision):
            db.mkdir(mode=0o700, parents=True, exist_ok=True)
            sql = f"sql:{db}"
            if not (db / "cert9.db").is_file():
                cmd("certutil", "-N", "--empty-password", "-d", sql)
            elif nss_has_root(sql, expected):
                # Browser startup also runs this helper after rollback.
                continue
            cmd("certutil", "-D", "-d", sql, "-n", "TDS Demo Root", check=False)
            cmd("certutil", "-A", "-d", sql, "-n", "TDS Demo Root", "-t", "C,,", "-i", str(TRUST_ANCHOR))
            if not nss_has_root(sql, expected):
                raise KioskError("The kiosk NSS database did not load the new root.")
        return
    assert backup is not None
    if action == "snapshot":
        (backup / "revision").write_text(revision, encoding="ascii")
        for i, db in enumerate(nss_databases(home, revision)):
            if db.is_symlink():
                raise KioskError("A kiosk NSS database directory is a symbolic link.")
            if db.exists():
                shutil.copytree(db, backup / str(i), symlinks=True)
    else:
        restore_nss_databases(nss_databases(home, revision), backup)


if __name__ == "__main__":
    try:
        nss_action(sys.argv[1:])
    except (OSError, subprocess.SubprocessError, ValueError):
        sys.exit("Could not update the kiosk NSS databases.")
