import fcntl
import ipaddress
import json
import os
import re
import subprocess
import sys
import time
from contextlib import contextmanager
from pathlib import Path

from tds_kiosk_config import (CABLE_HOST, CONFIG, RUN, STATE, KioskError, atomic_write,
                              cmd, ipv4, origin, read_settings, render_files,
                              save_settings, succeeds, validate)
from tds_kiosk_network import (VEYON_COMMENT, cable_adapters, configure_link, devices,
                               local_prefixes, mdns_firewall, reconcile_rules,
                               resolve, routes, saved_cable_iface, ufw_rules,
                               veyon_rules, watchdog, wired_lan)
from tds_kiosk_wifi import accept, dialog, menu, message, picker
from tds_kiosk_veyon import RECOVERY_MESSAGE, stage_veyon

SETTINGS = CONFIG / "kiosk.conf"
PIN = STATE / "host-pinned"
CHOICE = STATE / "network-chosen"


@contextmanager
def lock():
    RUN.mkdir(mode=0o755, exist_ok=True)
    with (RUN / "settings.lock").open("w") as handle:
        fcntl.flock(handle, fcntl.LOCK_EX)
        yield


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
        # A cable-preconfigured stick may still offer LAN with the same host label.
        candidate = settings.copy()
        name = None
        if choice == "lan" and not candidate["TDS_HOST_NAME"]:
            code, name = dialog("--inputbox", "Enter the host's lowercase DNS label.", "10", "68")
            if code:
                continue
        try:
            set_link(candidate, choice, name)
            configure_link(choice, select_cable() if choice == "cable" else "")
        except KioskError as error:
            message(str(error))
            continue
        if choice == "cable":
            if accept("Add Wi-Fi as an internet backup?"):
                picker(allow_skip=True)
        elif not wired_lan():
            while not wired_lan():
                action = menu("Connect to the local network.", [
                    ("Wi-Fi", "Choose a Wi-Fi network"), ("Wired", "Check for a wired LAN"),
                    ("Back", "Choose the host link again")])
                if action in {"", "Back"}:
                    break
                if action == "Wi-Fi" and picker(allow_skip=True):
                    action = "Connected"
                    break
                if not wired_lan():
                    message("A wired LAN with an IPv4 address was not detected.")
            if not wired_lan() and action != "Connected":
                continue
        save_settings(SETTINGS, candidate)
        PIN.unlink(missing_ok=True)
        CHOICE.touch()
        return


def clear_legacy_rules():
    # Before the first renderer run, remove a stale allowance from an old or
    # interrupted installation, including rules originally created by a seed.
    reconcile_rules(VEYON_COMMENT, {})


def refresh(settings):
    link = settings["TDS_HOST_LINK"]
    verified_iface = ""
    failure = None
    try:
        prefixes = local_prefixes()
        mdns_firewall(prefixes)
    except (KioskError, OSError, subprocess.SubprocessError, ValueError) as error:
        failure = error
    if link == "lan":
        found = ""
        if failure is None:
            try:
                found, verified_iface = resolve(settings, prefixes, pinned(settings))
            except (KioskError, OSError, subprocess.SubprocessError, ValueError) as error:
                failure = error
        updated = {**settings, "TDS_HOST_ADDRESS": found}
        reconcile_rules(VEYON_COMMENT, veyon_rules(updated, verified_iface))
        atomic_write(RUN / "veyon-interface", verified_iface)
        if found != settings["TDS_HOST_ADDRESS"]:
            settings["TDS_HOST_ADDRESS"] = found
            save_settings(SETTINGS, settings)
            print("LAN host resolved." if found else "LAN host unresolved.")
    else:
        if link == "cable":
            watchdog(settings, reconcile=True)
        reconcile_rules(VEYON_COMMENT, veyon_rules(settings))
    render_files(settings)
    issue_dir = RUN.parent / "issue.d"
    issue_dir.mkdir(parents=True, exist_ok=True)
    issue = issue_dir / "90-tds-kiosk.issue"
    if link == "lan" and not settings["TDS_HOST_ADDRESS"]:
        changed = atomic_write(issue, "WARN  LAN host unresolved. Run sudo tds-kiosk status or set-host.\n")
    else:
        changed = issue.exists()
        issue.unlink(missing_ok=True)
    if changed:
        succeeds("agetty", "--reload")
    if failure:
        raise failure


def restart_browser():
    if succeeds("systemctl", "is-active", "--quiet", "lightdm.service"):
        uid = cmd("id", "-u", "kiosk").stdout.strip()
        if not Path(f"/run/user/{uid}/bus").is_socket():
            raise KioskError("The kiosk user session is unavailable. Restart the kiosk from maintenance.")
        cmd("runuser", "-u", "kiosk", "--", "/usr/local/bin/kiosk-return")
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
    clear_legacy_rules()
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
    print("Pair the kiosk again after changing the host link or origin.")
    restart_browser()


def status(settings):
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
        check(lambda: any(kind == "wifi" and state == "connected" for _, kind, state in devices()),
              "Wi-Fi", "Connected", "Run tds-kiosk wifi if Wi-Fi is needed", "WARN")
    else:
        line("OK", "Wi-Fi", "Hyper-V uses the Default Switch")
    if link == "lan":
        line("OK" if address else "WARN", "Host name",
             ("Manual address verified" if pinned(settings) else "Resolved via mDNS and verified") if address
             else "Unverified. Check the host or try tds-kiosk set-host <ipv4>")
    else:
        line("OK", "Host address", "Static host IPv4 configured")
    check(lambda: bool(address) and succeeds("ping", "-4", "-c", "1", "-W", "2", address, timeout=4),
          "Host reachability (ICMP)", "Host replied", "Check the link or host ICMP rules", "WARN")
    check(lambda: succeeds("curl", "--fail", "--silent", "--noproxy", "*", "--max-time", "5",
                           f"{origin(settings)}/up", timeout=8),
          "Service Desk HTTPS", "Health check and certificate verified", "Check the Service Desk host and demo CA")
    check(lambda: succeeds("systemctl", "is-active", "--quiet", "veyon.service"), "Veyon service",
          "Running", "Check tds-kiosk logs")
    check(lambda: (CONFIG / "public/servicedesk/key").read_bytes() ==
          (CONFIG / "servicedesk-public.pem").read_bytes(), "Veyon public key",
          "Installed key matches the staged key", "Check the installed Veyon public key")
    interface = RUN / "veyon-interface"
    desired = veyon_rules(settings, interface.read_text() if interface.is_file() else "")
    check(lambda: Path("/proc/sys/net/netfilter/nf_conntrack_tcp_loose").read_text().strip() == "0",
          "Conntrack TCP loose pickup", "Off", "Check nf_conntrack and the kiosk sysctl drop-in")
    check(lambda: sorted(text for _, text in ufw_rules(VEYON_COMMENT)) == sorted(desired),
          "Veyon firewall", "Scoped to the configured host" if desired else "Closed while the host is unknown",
          "Run tds-kiosk render and check UFW")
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
            RECOVERY_MESSAGE,
        },
        "tds-kiosk-hostwatch.service": {"LAN host resolved.", "LAN host unresolved."},
        "tds-kiosk-watchdog.service": {"Wi-Fi backup selected.", "Cable default route restored."},
    }
    for unit in (*messages, "veyon.service", "kiosk-browser.service"):
        query = ("-u", unit) if unit != "kiosk-browser.service" else (
            "USER_UNIT=kiosk-browser.service", f'_UID={cmd("id", "-u", "kiosk").stdout.strip()}', "_COMM=systemd")
        for line in cmd("journalctl", "--no-pager", "-n", "100", "-o", "cat", *query).stdout.splitlines():
            if line in messages.get(unit, ()) or re.fullmatch(
                    rf"{re.escape(unit)}: (?:"
                    r"(?:Main|Control) process exited, code=(?:exited|killed|dumped), status=[0-9]{1,3}(?:/[A-Z0-9]+)?"
                    r"|Failed with result '(?:exit-code|signal|core-dump|timeout|dependency|start-limit-hit)'\."
                    r"|Start request repeated too quickly\.)", line):
                print(line)


def maintenance():
    while True:
        action = menu("TDS kiosk maintenance", [
            ("status", "Check kiosk status"), ("wifi", "Connect to Wi-Fi"),
            ("set-host", "Change the host link or pin an address"),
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
        return maintenance()
    action, *args = argv
    if action == "exit" and not args:
        cmd("systemctl", "--no-block", "reboot")
        return 0
    if action == "install-snaps" and not args:
        install_snaps()
        return 0
    if action == "stage-veyon" and not args and read_settings(SETTINGS)["TDS_PLATFORM"] == "hardware":
        stage_veyon()
        return 0
    if action == "logs" and not args:
        logs()
        return 0
    if action == "restart-browser" and not args:
        restart_browser()
        return 0
    if action == "firstboot" and not args:
        firstboot(read_settings(SETTINGS))
        return 0
    if action == "wifi" and not args:
        settings = read_settings(SETTINGS)
        if settings["TDS_PLATFORM"] != "hardware":
            raise KioskError("The Hyper-V Default Switch does not use the guest Wi-Fi picker.")
        picker(allow_skip=True)
        return 0
    if action == "status" and not args:
        return status(read_settings(SETTINGS))
    if action == "platform" and not args:
        print(read_settings(SETTINGS)["TDS_PLATFORM"])
        return 0
    if action == "hostname" and not args:
        print(read_settings(SETTINGS)["TDS_KIOSK_HOSTNAME"])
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
            raise KioskError("Usage: tds-kiosk [status|wifi|set-host|restart-browser|logs|exit|render]")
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
    except (KioskError, OSError, subprocess.SubprocessError, ValueError) as error:
        print(safe_error(error), file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
