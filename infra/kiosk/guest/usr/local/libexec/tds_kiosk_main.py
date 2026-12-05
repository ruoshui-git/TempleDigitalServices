import fcntl
import hashlib
import ipaddress
import json
import os
import pty
import pwd
import re
import shlex
import shutil
import signal
import stat
import subprocess
import sys
import tempfile
import termios
import time
from contextlib import contextmanager
from pathlib import Path

from tds_kiosk_browser import CONNECTED, CONNECTING, healthy
from tds_kiosk_config import (CABLE_HOST, CONFIG, LABEL, PUBLIC_CONFIG, RUN, STATE, TRUST_ANCHOR,
                              KioskError, atomic_write, certificate_info, cmd, ipv4, origin,
                              payload_file, payload_hashes, physical_settings, read_payload_file,
                              read_settings, render_files, rendered_paths, save_settings,
                              succeeds, validate, verify_digest, verify_file)
from tds_kiosk_network import (cable_adapters, configure_link, devices, local_prefixes,
                               mdns_firewall, resolve, routes, saved_cable_iface, watchdog, wired_lan)
from tds_kiosk_wifi import accept, dialog, menu, message, picker

SETTINGS = CONFIG / "kiosk.conf"
PIN = STATE / "host-pinned"
CHOICE = STATE / "network-chosen"
PRINTK = Path("/proc/sys/kernel/printk")
CONSOLE = Path("/dev/console")
PROCESS_STAT = Path("/proc/self/stat")
PYTHON = ("/usr/bin/python3", "-B", "-E", "-s")
IMPORT_FIELDS = {"TDS_HOST_NAME": "Host name",
                 "TDS_PERSIST_PAIRING": "Persist pairing", "TDS_ALLOW_CONSOLE_SWITCH": "Allow console switching"}
IMPORT_LOG = "tds-kiosk-import"
INTERRUPT_SIGNALS = (signal.SIGINT, signal.SIGHUP, signal.SIGTERM)
IMPORT_EVENT = re.compile(
    r"Settings import (?:applied|cancelled|failed)"
    r"(?:\. (?:Current|Proposed) SHA-256 (?:[A-F0-9]{2}:){31}[A-F0-9]{2}){0,2}\."
)


@contextmanager
def lock():
    RUN.mkdir(mode=0o755, exist_ok=True)
    with (RUN / "settings.lock").open("w") as handle:
        fcntl.flock(handle, fcntl.LOCK_EX)
        yield


def on_virtual_terminal():
    # Linux stat field 7 is the controlling device, even with redirected stdin.
    terminal = int(PROCESS_STAT.read_bytes().rsplit(b")", 1)[1].split()[4])
    major = os.major(terminal)
    if major == 4 and 1 <= os.minor(terminal) <= 63:
        return True
    if not 136 <= major <= 143:
        return False
    # sudo normally wraps a VT in a PTY. A remote or graphical login is not a VT login.
    session = cmd("loginctl", "show-session", "self", "-p", "Type", "-p", "TTY", check=False)
    properties = set(session.stdout.splitlines())
    return (session.returncode == 0 and "Type=tty" in properties
            and any(re.fullmatch(r"TTY=tty[1-9][0-9]*", prop) for prop in properties))


def quiet_console(screen, *args):
    if not on_virtual_terminal():
        return screen(*args)
    # Signals stay blocked except while the screen runs, so setup and every
    # restore finish. Only the first signal interrupts the screen; later ones
    # are deferred and raised once the console, handlers and mask are back.
    # The screen runs in this frame, so no context-manager handoff intervenes.
    state = {"armed": True, "deferred": False}

    def interrupt(_signum, _frame):
        if state["armed"]:
            state["armed"] = False
            raise KeyboardInterrupt
        state["deferred"] = True

    previous = signal.pthread_sigmask(signal.SIG_BLOCK, [])
    handlers = {}
    try:
        try:
            signal.pthread_sigmask(signal.SIG_BLOCK, INTERRUPT_SIGNALS)
            for sig in INTERRUPT_SIGNALS:
                handlers[sig] = signal.getsignal(sig)
                signal.signal(sig, interrupt)
            fields = PRINTK.read_text(encoding="ascii").split()
            if not fields:
                raise KioskError("Could not read the kernel console level.")
            level = int(fields[0])
            # PID 1 writes status directly to /dev/console, including notices that
            # bypass its runtime ShowStatus override. Preserve its policy by diverting
            # those writes. A nonblocking sink avoids stalling PID 1 if its buffer fills.
            with CONSOLE.open("rb+", buffering=0) as console:
                master, sink = pty.openpty()
                try:
                    os.set_blocking(sink, False)
                    fcntl.ioctl(sink, termios.TIOCCONS)
                    try:
                        # printk prints priorities strictly below the threshold (error is 3).
                        if level > 4:
                            PRINTK.write_text("4\n", encoding="ascii")
                        try:
                            try:
                                signal.pthread_sigmask(signal.SIG_SETMASK, previous)
                                return screen(*args)
                            finally:
                                try:
                                    state["armed"] = False
                                finally:
                                    signal.pthread_sigmask(signal.SIG_BLOCK, INTERRUPT_SIGNALS)
                        finally:
                            if level > 4:
                                PRINTK.write_text(f"{level}\n", encoding="ascii")
                    finally:
                        fcntl.ioctl(console, termios.TIOCCONS)
                finally:
                    try:
                        os.close(master)
                    finally:
                        os.close(sink)
        finally:
            state["armed"] = False
            try:
                # Return the previous handlers while blocked, collect signals that
                # arrived meanwhile, then return the previous mask. Signals the
                # caller already blocked stay pending for the caller.
                try:
                    restore_signal_handlers(handlers)
                finally:
                    for sig in signal.sigpending() & set(INTERRUPT_SIGNALS) - previous:
                        if signal.sigtimedwait([sig], 0) is not None:
                            state["deferred"] = True
            finally:
                signal.pthread_sigmask(signal.SIG_SETMASK, previous)
    finally:
        if state["deferred"]:
            raise KeyboardInterrupt


def restore_signal_handlers(handlers):
    error = None
    for sig, handler in handlers.items():
        try:
            if handler is not None:
                signal.signal(sig, handler)
        except BaseException as caught:
            error = error or caught
    if error:
        raise error


def set_link(settings, link, name=None):
    settings["TDS_HOST_LINK"] = link
    settings["TDS_HOST_ADDRESS"] = CABLE_HOST if link == "cable" else ""
    if name is not None:
        settings["TDS_HOST_NAME"] = name
    validate(settings)


def select_cable():
    if dev := saved_cable_iface():
        return dev
    adapters = cable_adapters()
    if len(adapters) == 1:
        return adapters[0]
    if adapters:
        if not os.isatty(0):
            raise KioskError("Several wired adapters are available. Run set-host in a console to select one.")
        if dev := menu("Choose the wired adapter connected to the host.",
                       [(name, "Wired adapter") for name in adapters]):
            return dev
    raise KioskError("Connect the host cable to a wired adapter and try again.")


def pin_value(settings):
    return f'{settings["TDS_HOST_NAME"]} {settings["TDS_HOST_ADDRESS"]}\n'


def pinned(settings):
    if PIN.exists():
        fields = PIN.read_text().split()
        if len(fields) == 2 and fields[0] == settings["TDS_HOST_NAME"] and ipv4(fields[1]):
            return fields[1]
    return ""


def firstboot(settings):
    if settings["TDS_PLATFORM"] != "hardware" or CHOICE.exists():
        return
    options = [("lan", "Local network: find the host by name"),
               ("cable", "Direct cable to the host")]
    while True:
        choice = menu("Choose how the kiosk connects to the host.", options, settings["TDS_HOST_LINK"])
        if not choice:
            continue
        candidate = settings.copy()
        try:
            configure_link(choice, select_cable() if choice == "cable" else "")
        except KioskError as error:
            message(str(error))
            continue
        if choice == "cable":
            if accept("Add Wi-Fi as an internet backup?"):
                picker(allow_skip=True)
        else:
            connected = wired_lan()
            while not connected:
                action = menu("Connect to the local network.", [
                    ("Wi-Fi", "Choose a Wi-Fi network"), ("Wired", "Check for a wired LAN"),
                    ("Back", "Choose the host link again")])
                if action in {"", "Back"}:
                    break
                connected = (action == "Wi-Fi" and picker(allow_skip=True)) or wired_lan()
                if not connected:
                    message("A wired LAN with an IPv4 address was not detected.")
            if not connected:
                continue
        if choice == "lan":
            while True:
                code, name = dialog("--inputbox", "Confirm or enter the host's lowercase DNS label.",
                                    "10", "68", settings["TDS_HOST_NAME"])
                if code:
                    break
                if re.fullmatch(LABEL, name):
                    break
                message("Enter a lowercase host DNS label.")
            if code:
                continue
        else:
            name = None
        set_link(candidate, choice, name)
        save_settings(SETTINGS, candidate)
        PIN.unlink(missing_ok=True)
        CHOICE.touch()
        return


def refresh(settings):
    link = settings["TDS_HOST_LINK"]
    failure = None
    prefixes = []
    try:
        prefixes = local_prefixes() if link == "lan" else []
        mdns_firewall(prefixes)
    except (KioskError, OSError, subprocess.SubprocessError, ValueError) as error:
        failure = error
    if link == "lan":
        found = ""
        if failure is None:
            try:
                found, _ = resolve(settings, prefixes, pinned(settings))
            except (KioskError, OSError, subprocess.SubprocessError, ValueError) as error:
                failure = error
        if found != settings["TDS_HOST_ADDRESS"]:
            settings["TDS_HOST_ADDRESS"] = found
            save_settings(SETTINGS, settings)
            print("LAN host resolved." if found else "LAN host unresolved.")
    elif link == "cable":
        watchdog(settings, reconcile=True)
    render_files(settings)
    render_issue(settings)
    if failure:
        raise failure


def issue_path():
    return RUN.parent / "issue.d/90-tds-kiosk.issue"


def render_issue(settings):
    issue = issue_path()
    issue.parent.mkdir(parents=True, exist_ok=True)
    if settings["TDS_HOST_LINK"] == "lan" and not settings["TDS_HOST_ADDRESS"]:
        changed = atomic_write(issue, "WARN  Service Desk is unreachable. Run sudo tds-kiosk status or set-host.\n")
    else:
        changed = issue.exists()
        issue.unlink(missing_ok=True)
    if changed:
        succeeds("agetty", "--reload")


def kiosk_bus():
    uid = cmd("id", "-u", "kiosk").stdout.strip()
    runtime = Path(f"/run/user/{uid}")
    if not (runtime / "bus").is_socket():
        raise KioskError("The kiosk user session is unavailable. Restart the kiosk from maintenance.")
    return ("runuser", "-u", "kiosk", "--", "env", f"XDG_RUNTIME_DIR={runtime}",
            f"DBUS_SESSION_BUS_ADDRESS=unix:path={runtime / 'bus'}")


def restart_browser():
    if succeeds("systemctl", "is-active", "--quiet", "lightdm.service"):
        cmd(*kiosk_bus(), "/usr/local/bin/kiosk-return")
    else:
        print("The browser will use the saved settings on the next kiosk boot.")


def set_host(settings, args):
    candidate = settings.copy()
    pin = False
    link = settings["TDS_HOST_LINK"]
    if len(args) == 2 and args[0] == "--lan":
        set_link(candidate, "lan", args[1])
    elif args == ["--cable"]:
        set_link(candidate, "cable")
    elif len(args) == 1 and not args[0].startswith("-"):
        if link == "cable":
            raise KioskError("The cable host address is fixed. Use --lan <name> to select a LAN host.")
        candidate["TDS_HOST_ADDRESS"] = args[0]
        pin = link == "lan"
    else:
        raise KioskError("Usage: tds-kiosk set-host --lan <name> | --cable | <ipv4>")
    validate(candidate)
    if link != candidate["TDS_HOST_LINK"]:
        configure_link(candidate["TDS_HOST_LINK"], select_cable() if args == ["--cable"] else "")
    if pin:
        atomic_write(PIN, pin_value(candidate), mode=0o600)
        candidate["TDS_HOST_ADDRESS"] = ""
    else:
        PIN.unlink(missing_ok=True)
    save_settings(SETTINGS, candidate)
    refresh(candidate)
    if link != candidate["TDS_HOST_LINK"]:
        set_watchdog_timer(candidate)
    restart_browser()
    print("Pair the kiosk again after changing the host link or origin. "
          "Hosts using the same site CA need no certificate update.")


def cidata_partition():
    devices = json.loads(cmd("lsblk", "--json", "--list", "--paths",
                             "--output", "NAME,TYPE,FSTYPE,LABEL,MAJ:MIN").stdout)["blockdevices"]
    matches = [device for device in devices if device["label"] == "CIDATA"]
    if (len(matches) != 1 or matches[0]["type"] != "part" or matches[0]["fstype"] != "vfat"):
        raise KioskError("Connect exactly one FAT32 partition labeled CIDATA.")
    name, identity = matches[0]["name"], matches[0]["maj:min"]
    if not re.fullmatch(r"/dev/[A-Za-z0-9_-]+", name):
        raise KioskError("Unexpected CIDATA device name.")
    info = os.stat(name, follow_symlinks=False)
    if not stat.S_ISBLK(info.st_mode) or identity != f"{os.major(info.st_rdev)}:{os.minor(info.st_rdev)}":
        raise KioskError("The CIDATA partition changed. Reinsert the stick and retry.")
    return name, info.st_rdev


def seed_manifest_digest(mountpoint):
    # The builder emits a JSON cloud-config document. Read its installer
    # arguments as data and leave write_files and all commands untouched.
    raw = read_payload_file(mountpoint / "user-data", 4 * 1024 * 1024)
    header, _, document = raw.partition(b"\n")
    if header != b"#cloud-config":
        raise KioskError("CIDATA is missing the kiosk installer manifest checksum.")
    try:
        command, = json.loads(document)["autoinstall"]["early-commands"]
        if (isinstance(command, list) and len(command) == 5
                and command[:3] == ["/usr/bin/python3", "/run/tds-kiosk-install/install.py", "preflight"]
                and all(re.fullmatch(r"[a-f0-9]{64}", digest) for digest in command[3:])):
            return command[3]
    except (KeyError, TypeError, ValueError):
        pass
    raise KioskError("CIDATA is missing the kiosk installer manifest checksum.")


def read_cidata(mountpoint):
    device, identity = cidata_partition()
    # This runs in a private mount namespace. The kernel drops the mount
    # when the reader exits even if the explicit unmount fails.
    cmd("mount", "-t", "vfat", "-o", "ro,nosuid,nodev,noexec,umask=077", device, str(mountpoint))
    try:
        if mountpoint.stat().st_dev != identity or cidata_partition() != (device, identity):
            raise KioskError("The CIDATA partition changed. Reinsert the stick and retry.")
        source = mountpoint / "tds"
        public = {}
        for name, digest in payload_hashes(source, seed_manifest_digest(mountpoint)).items():
            path = payload_file(source, name)
            if name in PUBLIC_CONFIG:
                data = read_payload_file(path, 65536)
                verify_digest(hashlib.sha256(data).hexdigest(), digest)
                public[name] = data.decode("ascii")
            else:
                verify_file(path, digest)
        return public
    finally:
        cmd("umount", str(mountpoint))


def read_import_payload():
    with tempfile.TemporaryDirectory(prefix="cidata-", dir=RUN) as directory:
        result = cmd("unshare", "--mount", "--propagation", "private", "--", *PYTHON, __file__,
                     "_read-cidata", directory, timeout=1800)
    reply = json.loads(result.stdout)
    if "error" in reply:
        raise KioskError(reply["error"])
    return reply["payload"]


def nss(action, backup):
    # Enter as root before runuser drops privileges. The kiosk user can access
    # its NSS files from this directory without access to the recovery parent.
    cmd("runuser", "-u", "kiosk", "--", *PYTHON, str(Path(__file__).with_name("tds_kiosk_config.py")),
        action, ".", cwd=backup)


def stop_browser():
    if succeeds("systemctl", "is-active", "--quiet", "lightdm.service"):
        cmd(*kiosk_bus(), "systemctl", "--user", "stop", "kiosk-browser.service")


def apply_import(previous, candidate, pem, host_changed):
    probe_ca = CONFIG / "demo-root.crt"
    paths = (TRUST_ANCHOR, probe_ca, SETTINGS, PIN, *rendered_paths(), issue_path())
    # Keep recovery material on disk so it is still available after a reboot.
    backup = Path(tempfile.mkdtemp(prefix="import-recovery-", dir=STATE))
    nss_backup = backup / "nss"
    saved = {}

    def restore_files():
        restored = True
        for path, state in saved.items():
            try:
                if state is None:
                    path.unlink(missing_ok=True)
                else:
                    atomic_write(path, state.read_bytes(), stat.S_IMODE(state.stat().st_mode))
            except OSError:
                restored = False
        return restored

    retain_recovery = False
    try:
        files = backup / "files"
        files.mkdir(mode=0o700)
        for i, path in enumerate(paths):
            saved[path] = None
            if path.exists():
                snapshot = files / str(i)
                atomic_write(snapshot, path.read_bytes(), stat.S_IMODE(path.stat().st_mode))
                saved[path] = snapshot
        atomic_write(backup / "files.json", json.dumps({
            str(path): str(snapshot.relative_to(backup)) if snapshot is not None else None
            for path, snapshot in saved.items()
        }), 0o600)
        nss_backup.mkdir(mode=0o700)
        kiosk = pwd.getpwnam("kiosk")
        os.chown(nss_backup, kiosk.pw_uid, kiosk.pw_gid)
        snapshotted = changed = browser_restarted = False
        try:
            stop_browser()
            nss("snapshot", nss_backup)
            snapshotted = True
            changed = True
            atomic_write(TRUST_ANCHOR, pem)
            cmd("update-ca-certificates", "--fresh", timeout=180)
            nss("trust", nss_backup)
            atomic_write(probe_ca, pem)
            if host_changed:
                PIN.unlink(missing_ok=True)
                if candidate["TDS_HOST_LINK"] == "lan":
                    # Reuse the current scoped LAN proof with the new CA.
                    candidate["TDS_HOST_ADDRESS"], _ = resolve(candidate, local_prefixes())
            save_settings(SETTINGS, candidate)
            render_files(candidate)
            render_issue(candidate)
            browser_restarted = True
            restart_browser()
            if previous["TDS_ALLOW_CONSOLE_SWITCH"] != candidate["TDS_ALLOW_CONSOLE_SWITCH"]:
                cmd("systemctl", "--no-block", "reboot")
        except (Exception, KeyboardInterrupt) as error:
            retain_recovery = True
            operations = []
            if browser_restarted:
                operations.append(stop_browser)
            if changed:
                operations.append(restore_files)
                operations.append(lambda: cmd("update-ca-certificates", "--fresh", timeout=180))
            if snapshotted:
                operations.append(lambda: nss("restore", nss_backup))
            if changed:
                operations.append(lambda: cmd("agetty", "--reload", check=False))
            operations.append(restart_browser)
            restored = True
            # A second interrupt must not abandon the kiosk halfway through recovery.
            with interrupt_signals(signal.SIG_IGN):
                for operation in operations:
                    try:
                        if operation() is False:
                            restored = False
                    except (Exception, KeyboardInterrupt):
                        restored = False
            if not restored:
                raise KioskError(f"Settings import failed and rollback needs attention. The recovery directory is {backup}.") from None
            retain_recovery = False
            if not isinstance(error, (OSError, ValueError, subprocess.SubprocessError, KeyboardInterrupt)):
                raise KioskError("Settings import failed. The previous settings were restored.") from None
            raise
    finally:
        if not retain_recovery:
            shutil.rmtree(backup)


@contextmanager
def interrupt_signals(handler=None):
    def interrupt(_signum, _frame):
        raise KeyboardInterrupt

    handlers = {sig: signal.signal(sig, handler if handler is not None else interrupt) for sig in INTERRUPT_SIGNALS}
    try:
        yield
    finally:
        for sig, handler in handlers.items():
            signal.signal(sig, handler)


def import_settings():
    fingerprints = []
    outcome = "failed"
    try:
        with interrupt_signals():
            RUN.mkdir(mode=0o755, exist_ok=True)
            public = read_import_payload()
            pem = public["demo-root.crt"]
            proposed = certificate_info(pem)[0]
            fingerprints.append(f"Proposed SHA-256 {proposed}")
            imported = physical_settings(public["kiosk.conf"])
            with lock():
                previous = read_settings(SETTINGS)
                try:
                    current = certificate_info(TRUST_ANCHOR.read_text(encoding="ascii"))[0]
                except (FileNotFoundError, KioskError, UnicodeError):
                    current = "(unavailable)"
                else:
                    fingerprints.insert(0, f"Current SHA-256 {current}")
                candidate = {**previous, **{key: imported[key] for key in IMPORT_FIELDS},
                             "TDS_ALLOW_CHMEETINGS": imported["TDS_ALLOW_CHMEETINGS"]}
                host_changed = previous["TDS_HOST_NAME"] != candidate["TDS_HOST_NAME"]
                if host_changed and candidate["TDS_HOST_LINK"] == "lan":
                    candidate["TDS_HOST_ADDRESS"] = ""
                validate(candidate)
                print(f"Trusted root SHA-256\n  {current}\n  → {proposed}")
                for key, label in IMPORT_FIELDS.items():
                    print(f"{label}\n  {previous[key] or '(empty)'} → {candidate[key] or '(empty)'}")
                print("ChMeetings: allowed" if candidate["TDS_ALLOW_CHMEETINGS"] == "1" else "ChMeetings: blocked")
                if not sys.stdin.isatty():
                    raise KioskError("Run import-settings from a console to confirm the change.")
                if input("Apply these settings? Type y to confirm. [y/N] ") != "y":
                    outcome = "cancelled"
                    print("Settings import cancelled.")
                    return
                apply_import(previous, candidate, pem, host_changed)
                outcome = "applied"
                print("Settings imported.")
                if host_changed:
                    print("Pair the kiosk again with the new host name.")
    except (KeyboardInterrupt, EOFError):
        raise KioskError("Settings import interrupted.") from None
    finally:
        event = ". ".join([f"Settings import {outcome}", *fingerprints]) + "."
        try:
            cmd("logger", "-t", IMPORT_LOG, "--", event)
        except (OSError, subprocess.SubprocessError):
            print("Could not record the settings import outcome in the journal.", file=sys.stderr)


def show_batteries(sysfs_root):
    def read(path):
        try:
            return path.read_text(encoding="ascii").strip()
        except (OSError, UnicodeError):
            return ""

    try:
        supplies = sorted((sysfs_root / "class/power_supply").iterdir())
    except OSError:
        supplies = []
    found = False
    for supply in supplies:
        if read(supply / "type") != "Battery":
            continue
        found = True
        capacity = read(supply / "capacity")
        charge = read(supply / "status")
        percentage = f"{capacity}%" if re.fullmatch(r"100|[0-9]{1,2}", capacity) else "Unknown capacity"
        if charge not in {"Charging", "Discharging", "Full", "Not charging"}:
            charge = "Unknown status"
        print(f"INFO Battery {supply.name}: {percentage}, {charge}")
    if not found:
        print("INFO No battery")


def status(settings, sysfs_root=Path("/sys")):
    link = settings["TDS_HOST_LINK"]
    hardware = settings["TDS_PLATFORM"] == "hardware"
    address = settings["TDS_HOST_ADDRESS"]
    failed = False

    def line(level, summary, hint):
        nonlocal failed
        print(f"{level:<4} {summary}. {hint}")
        failed |= level == "FAIL"

    def check(test, summary, good, bad, severity="FAIL"):
        try:
            ok = test()
        except (KioskError, OSError, subprocess.SubprocessError, ValueError):
            ok = False
        line("OK" if ok else severity, summary, good if ok else bad)

    try:
        fingerprint, subject, site_ca = certificate_info(TRUST_ANCHOR.read_text(encoding="ascii"))
        line("OK" if site_ca else "WARN", "Trusted root",
             f"SHA-256 {fingerprint}\n     Subject {subject}" +
             ("" if site_ca else "\n     This root is not a TDS site CA."))
    except (OSError, subprocess.SubprocessError, ValueError):
        line("FAIL", "Trusted root", "The kiosk CA is missing or invalid. Run tds-kiosk import-settings")

    check(lambda: bool(routes("scope", "link")), "Network", "IPv4 network available",
          "Check the cable, Wi-Fi or Hyper-V switch")
    for item in json.loads(cmd("ip", "-j", "-4", "address", "show").stdout):
        iface = item.get("ifname", "")
        if re.fullmatch(r"[a-zA-Z0-9_.-]{1,15}", iface):
            addresses = [ip["local"] for ip in item.get("addr_info", [])
                         if re.fullmatch(r"[0-9.]+", ip.get("local", "")) and
                         str(ipaddress.IPv4Address(ip["local"])) == ip["local"]]
            print(f"IPv4 {iface}: {', '.join(addresses) if addresses else 'none'}")
    if hardware:
        check(lambda: wired_lan() or any(kind == "wifi" and state == "connected" for _, kind, state in devices()),
              "Network link", "Ethernet or Wi-Fi connected", "Check Ethernet or run tds-kiosk wifi", "WARN")
    else:
        line("OK", "Wi-Fi", "Hyper-V uses the Default Switch")
    if link == "lan":
        line("OK" if address else "WARN", "Host name",
             ("Manual address verified" if pinned(settings) else "Resolved via mDNS and verified") if address
             else "Service Desk is unreachable. Check the host or try tds-kiosk set-host <ipv4>")
    else:
        line("OK", "Host address", "Static host IPv4 configured")
    check(lambda: bool(address) and succeeds("ping", "-4", "-c", "1", "-W", "2", address, timeout=4),
          "Host reachability (ICMP)", "Host replied", "Check the link or host ICMP rules", "WARN")
    check(lambda: healthy(origin(settings)),
          "Service Desk HTTPS", "Health check and certificate verified", "Check the Service Desk host and demo CA")
    if succeeds("systemctl", "is-active", "--quiet", "lightdm.service"):
        uid = cmd("id", "-u", "kiosk").stdout.strip()
        check(lambda: succeeds("runuser", "-u", "kiosk", "--", "env", f"XDG_RUNTIME_DIR=/run/user/{uid}",
                               "systemctl", "--user", "is-active", "--quiet", "kiosk-browser.service"),
              "Browser unit", "Running", "Run tds-kiosk restart-browser")
    else:
        line("WARN", "Browser unit", "Display manager stopped. Reboot to return to the visitor kiosk")
    if link == "cable":
        check(lambda: succeeds("systemctl", "is-active", "--quiet", "tds-kiosk-watchdog.timer"),
              "Cable watchdog", "Wi-Fi backup selected" if (RUN / "watchdog").exists()
              and (RUN / "watchdog").read_text().split()[-1:] == ["1"] else "Cable preferred",
              "Check tds-kiosk-watchdog.timer")
    else:
        line("OK", "Cable watchdog", "Only used in cable mode")
    show_batteries(sysfs_root)
    return int(failed)


def install_snaps():
    bundle = STATE / "snaps"
    if not bundle.is_dir():
        if not succeeds("snap", "list", "chromium"):
            cmd("snap", "install", "chromium", "--channel=latest/stable", timeout=1800)
        return
    snaps = sorted(bundle.glob("*.snap"))
    assertions = sorted(bundle.glob("*.assert"))
    if (not snaps or not any(path.name.startswith("chromium_") for path in snaps)
            or {path.stem for path in snaps} != {path.stem for path in assertions}
            or any(path.is_symlink() or not path.is_file() for path in snaps + assertions)):
        raise KioskError("The offline bundle must contain signed Chromium and matching .snap and .assert pairs.")
    for assertion in assertions:
        cmd("snap", "ack", str(assertion))
    cmd("snap", "install", "--transaction=all-snaps", *(str(path) for path in snaps), timeout=1800)
    if not succeeds("snap", "list", "chromium"):
        raise KioskError("The signed bundle did not install Chromium.")


def remove_veyon_firewall_rules():
    status = cmd("ufw", "status", "numbered").stdout
    if status.strip() == "Status: inactive":
        # Numbered status omits saved rules when UFW is inactive. Remove them
        # before the upgrade enables the firewall.
        for line in cmd("ufw", "show", "added").stdout.splitlines():
            rule, _, comment = line.partition(" comment ")
            if rule.startswith("ufw allow ") and not rule.startswith("ufw allow out ") and (
                comment == "'TDS Veyon Master'"
                or re.fullmatch(r"ufw allow (?:(?:log-all|log) )?11100(?:/tcp)?", rule)
                or re.search(r"\bto \S+ port 11100(?: proto tcp)?$", rule)
            ):
                cmd("ufw", "--force", "delete", *shlex.split(rule)[1:])
        return

    for line in reversed(status.splitlines()):
        match = re.fullmatch(r"\[\s*(\d+)\]\s*(.*?)", line)
        if match and (match[2].endswith("# TDS Veyon Master")
                      or re.search(r"(?<!\S)11100(?:/tcp)?(?=\s|$).*\bALLOW IN\b", match[2])):
            cmd("ufw", "--force", "delete", match[1])


def cleanup_retired():
    # The original provisioner could leave either a masked unit or an enabled one.
    unit = "veyon.service"
    systemd = CONFIG.parent / "systemd/system"
    (STATE / "veyon-ready").unlink(missing_ok=True)
    service = cmd("systemctl", "show", "--property=LoadState", "--value", unit, check=False)
    if service.stdout.strip() in {"loaded", "masked", "error", "bad-setting"}:
        cmd("systemctl", "disable", unit)
        # A local unit file would prevent systemctl from creating the mask.
        if (systemd / unit).is_file():
            (systemd / unit).unlink()
        cmd("systemctl", "mask", "--now", unit)

    if shutil.which("ufw"):
        remove_veyon_firewall_rules()

    for package in ("veyon", "conntrack"):
        installed = cmd("dpkg-query", "-W", "-f=${db:Status-Status}", package, check=False)
        if installed.returncode == 0 and installed.stdout.strip() != "not-installed":
            cmd("dpkg", "--purge", package)

    for directory in (CONFIG / "public", systemd / f"{unit}.d", CONFIG.parent / "veyon"):
        if directory.is_symlink():
            directory.unlink()
        elif directory.is_dir():
            shutil.rmtree(directory)
    sysctl = CONFIG.parent / "sysctl.d/90-tds-kiosk.conf"
    if sysctl.exists() and Path("/proc/sys/net/netfilter/nf_conntrack_tcp_loose").exists():
        cmd("sysctl", "--quiet", "--write", "net.netfilter.nf_conntrack_tcp_loose=1")
    for path in (
        CONFIG / "servicedesk-public.pem", CONFIG / "veyon.sha256", CONFIG / "cidata.sha256",
        STATE / "veyon.deb", STATE / "veyon.deb.part",
        RUN / "veyon-revoke", RUN / "veyon-interface",
        CONFIG.parent / "modules-load.d/90-tds-kiosk.conf", sysctl,
        systemd / unit, systemd / f"multi-user.target.wants/{unit}",
        Path(__file__).with_name("tds_kiosk_veyon.py"),
    ):
        path.unlink(missing_ok=True)
    if service.stdout.strip() not in {"", "not-found"}:
        cmd("systemctl", "daemon-reload")


def wait_for_package_route(settings):
    if settings["TDS_HOST_LINK"] != "cable" or not any(
            kind == "wifi" and state == "connected" for _, kind, state in devices()):
        return
    path = RUN / "watchdog"
    print("Checking the cable and Wi-Fi internet routes.", flush=True)
    # Allow the running timer to switch after three failures before APT needs DNS.
    for _ in range(50):
        if path.exists():
            count, fallback = map(int, path.read_text().split())
            if count > 0 or fallback:
                return
        time.sleep(2)


def set_watchdog_timer(settings):
    if settings["TDS_PLATFORM"] == "hardware":
        action = "enable" if settings["TDS_HOST_LINK"] == "cable" else "disable"
        cmd("systemctl", action, "--now", "tds-kiosk-watchdog.timer")


def logs():
    # Child processes can include URLs and site data. Only emit known messages
    # and fixed systemd failure formats with a numeric status.
    messages = {
        "tds-kiosk-provision.service": {
            "Installing kiosk packages…", "Kiosk provisioning complete.",
        },
        "tds-kiosk-hostwatch.service": {"LAN host resolved.", "LAN host unresolved."},
        "tds-kiosk-watchdog.service": {"Wi-Fi backup selected.", "Cable default route restored."},
        "kiosk-browser.service": {CONNECTING, CONNECTED},
    }
    for unit in messages:
        query = ("-u", unit)
        if unit == "kiosk-browser.service":
            uid = f'_UID={cmd("id", "-u", "kiosk").stdout.strip()}'
            query = ("_SYSTEMD_USER_UNIT=kiosk-browser.service", uid, "+", "USER_UNIT=kiosk-browser.service", uid)
        for line in cmd("journalctl", "--no-pager", "-n", "100", "-o", "cat", *query).stdout.splitlines():
            if line in messages.get(unit, ()) or re.fullmatch(
                    rf"{re.escape(unit)}: (?:"
                    r"(?:Main|Control) process exited, code=(?:exited|killed|dumped), status=[0-9]{1,3}(?:/[A-Z0-9]+)?"
                    r"|Failed with result '(?:exit-code|signal|core-dump|timeout|dependency|start-limit-hit)'\."
                    r"|Start request repeated too quickly\.)", line):
                print(line)
    for event in cmd("journalctl", "--no-pager", "-n", "100", "-o", "cat", "-t", IMPORT_LOG, "_UID=0").stdout.splitlines():
        if IMPORT_EVENT.fullmatch(event):
            print(event)


def connect_wifi():
    settings = read_settings(SETTINGS)
    if settings["TDS_PLATFORM"] != "hardware":
        raise KioskError("The Hyper-V Default Switch does not use the guest Wi-Fi picker.")
    picker(allow_skip=True)


def maintenance():
    while True:
        action = menu("TDS kiosk maintenance", [
            ("status", "Check kiosk status"), ("wifi", "Connect to Wi-Fi"),
            ("set-host", "Change the host link or pin an address"),
            ("import-settings", "Import trust and settings from a kiosk USB stick"),
            ("restart-browser", "Restart the kiosk browser"), ("logs", "Show recent service events"),
            ("exit", "Reboot into the kiosk")])
        if not action:
            return 0
        try:
            if action == "set-host":
                mode = menu("Choose the host link or fallback.", [
                    ("--lan", "Local network by name"), ("--cable", "Direct cable"), ("pin", "Manual IPv4")])
                if mode == "--cable":
                    run([action, mode])
                elif mode:
                    code, value = dialog("--inputbox", "Enter the host DNS label or IPv4 address.", "10", "68")
                    if code == 0:
                        run([action, mode, value] if mode == "--lan" else [action, value])
            elif action == "wifi":
                connect_wifi()
            elif action != "exit" or accept("Reboot into the kiosk?"):
                run([action])
        except (KioskError, OSError, subprocess.SubprocessError, ValueError) as error:
            print(safe_error(error), file=sys.stderr)
        if action not in {"wifi", "exit"}:
            with open("/dev/tty", "r+") as tty:
                tty.write("Press Enter to return to maintenance.\n")
                tty.flush()
                tty.readline()


def run(argv):
    if not argv:
        return quiet_console(maintenance)
    action, *args = argv
    if action == "_read-cidata" and len(args) == 1:
        try:
            mountpoint = Path(args[0])
            if mountpoint.parent != RUN or not mountpoint.name.startswith("cidata-"):
                raise KioskError("Invalid CIDATA mount directory.")
            reply = {"payload": read_cidata(mountpoint)}
        except (OSError, subprocess.SubprocessError, ValueError) as error:
            reply = {"error": safe_error(error)}
        print(json.dumps(reply))
        return 0
    if action == "import-settings" and not args:
        import_settings()
        return 0
    if action == "exit" and not args:
        with lock():
            cmd("systemctl", "--no-block", "reboot")
        return 0
    if action == "install-snaps" and not args:
        install_snaps()
        return 0
    if action == "cleanup-retired" and not args:
        with lock():
            cleanup_retired()
        return 0
    if action == "logs" and not args:
        logs()
        return 0
    if action == "restart-browser" and not args:
        with lock():
            restart_browser()
        return 0
    if action == "firstboot" and not args:
        settings = read_settings(SETTINGS, before_firstboot=not CHOICE.exists())
        if settings["TDS_PLATFORM"] == "hardware" and not CHOICE.exists():
            quiet_console(firstboot, settings)
        return 0
    if action == "wifi" and not args:
        quiet_console(connect_wifi)
        return 0
    if action == "status" and not args:
        return status(read_settings(SETTINGS))
    if action == "platform" and not args:
        print(read_settings(SETTINGS, before_firstboot=not CHOICE.exists())["TDS_PLATFORM"])
        return 0
    if action == "hostname" and not args:
        print(read_settings(SETTINGS, before_firstboot=not CHOICE.exists())["TDS_KIOSK_HOSTNAME"])
        return 0
    if action == "wait-for-package-route" and not args:
        wait_for_package_route(read_settings(SETTINGS))
        return 0
    if action == "configure-watchdog" and not args:
        set_watchdog_timer(read_settings(SETTINGS))
        return 0
    with lock():
        settings = read_settings(SETTINGS)
        if action in {"render", "hostwatch"} and not args:
            refresh(settings)
        elif action == "watchdog" and not args:
            watchdog(settings)
        elif action == "set-host":
            set_host(settings, args)
        else:
            raise KioskError("Usage: tds-kiosk [status|wifi|set-host|import-settings|restart-browser|logs|exit|render]")
    return 0


def safe_error(error):
    if isinstance(error, KioskError):
        return str(error)
    return "A kiosk operation failed. Check the staged files, network and service status."


def main():
    if os.geteuid() != 0:
        print("Run tds-kiosk as root.", file=sys.stderr)
        return 1
    try:
        return run(sys.argv[1:])
    except KeyboardInterrupt:
        return 130
    except (OSError, subprocess.SubprocessError, ValueError) as error:
        print(safe_error(error), file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
