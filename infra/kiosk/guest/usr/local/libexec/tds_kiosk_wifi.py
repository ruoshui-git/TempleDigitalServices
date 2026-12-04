import re
import subprocess
import uuid

from tds_kiosk_config import ETC, atomic_write, cmd
from tds_kiosk_network import devices


def dialog(*args):
    with open("/dev/tty", "rb+", buffering=0) as tty:
        response = subprocess.run(("whiptail", "--title", "TDS Visitor Kiosk", *args),
                                  stdin=tty, stdout=tty, stderr=subprocess.PIPE, check=False,
                                  encoding="utf-8", errors="replace")
    return response.returncode, response.stderr


def message(text):
    dialog("--msgbox", text, "10", "68")


def accept(text):
    return dialog("--yesno", text, "10", "68")[0] == 0


def menu(text, entries, default=None):
    args = ("--default-item", default) if default else ()
    code, choice = dialog(*args, "--menu", text, "21", "76", "12",
                          *(field for entry in entries for field in entry))
    return choice if code == 0 else ""


def scan_rows(output):
    rows = {}
    for line in output.splitlines():
        parts = []
        field = ""
        escaped = False
        for char in line:
            if escaped:
                field += char
                escaped = False
            elif char == "\\":
                escaped = True
            elif char == ":":
                parts.append(field)
                field = ""
            else:
                field += char
        parts.append(field)
        if len(parts) != 3:
            continue
        ssid, signal, security = parts
        if ssid and ssid.isprintable() and len(ssid.encode()) <= 32 and signal.isdecimal():
            rows.setdefault(ssid, (signal, security if security.isprintable() else ""))
    return rows


def security_mode(security):
    if security in {"", "--"}:
        return "open"
    if "802.1X" in security or "EAP" in security:
        return None
    if "WPA2" in security or "WPA1" in security or re.search(r"\bWPA\b", security):
        return "wpa-psk"
    if "WPA3" in security:
        return "sae"
    return None


def valid_password(mode, password):
    if not all(32 <= ord(char) < 127 for char in password):
        return False
    if mode == "sae":
        return 1 <= len(password) <= 63
    return 8 <= len(password) <= 63 or bool(re.fullmatch(r"[0-9a-fA-F]{64}", password))


def connection_text(uid, ssid, mode, password, hidden):
    # The integer-list form handles even SSIDs containing keyfile delimiters.
    ssid_bytes = "".join(f"{byte};" for byte in ssid.encode())
    fields = [
        "[connection]", f"id=tds-wifi-{uid}", f"uuid={uid}", "type=wifi", "autoconnect=false",
        "[wifi]", "mode=infrastructure", f"ssid={ssid_bytes}", f"hidden={str(hidden).lower()}",
        "[ipv4]", "method=auto", "route-metric=600", "may-fail=false",
        # The kiosk uses IPv4 on both links so Wi-Fi cannot bypass the cable
        # preference through an IPv6 default route after a mode change.
        "[ipv6]", "method=disabled",
    ]
    if mode != "open":
        # Escape keyfile strings, including leading and trailing spaces.
        value = password.replace("\\", "\\\\").replace(" ", r"\s")
        fields += ["[wifi-security]", f"key-mgmt={mode}", f"psk={value}"]
    return "\n".join(fields) + "\n"


def connect(dev, ssid, mode, password, hidden):
    uid = str(uuid.uuid4())
    path = ETC / "NetworkManager/system-connections" / f"tds-wifi-{uid}.nmconnection"
    keep = False
    try:
        atomic_write(path, connection_text(uid, ssid, mode, password, hidden), mode=0o600)
        if cmd("nmcli", "connection", "load", str(path), check=False).returncode:
            return "NetworkManager could not load the Wi-Fi profile."
        result = cmd("nmcli", "-w", "35", "connection", "up", "uuid", uid, "ifname", dev, check=False)
        if result.returncode:
            reason = cmd("nmcli", "-g", "GENERAL.REASON", "device", "show", dev, check=False).stdout.split()
            hints = {
                "5": "Wi-Fi did not provide an IPv4 address.",
                "7": "Wi-Fi authentication rejected the password.",
                "8": "Wi-Fi authentication failed. Check the password.",
                "11": "Wi-Fi authentication timed out. Check the password.",
                "53": "The selected network could not be found.",
            }
            fallback = ("Wi-Fi activation timed out." if result.returncode == 3
                        else "Wi-Fi activation failed. Check the password and signal.")
            return hints.get(reason[0], fallback) if reason else fallback
        cmd("nmcli", "connection", "modify", "uuid", uid, "connection.autoconnect", "yes")
        keep = True
        return ""
    finally:
        if not keep:
            cmd("nmcli", "connection", "delete", "uuid", uid, check=False)
            path.unlink(missing_ok=True)


def picker(allow_skip):
    while True:
        adapters = [dev for dev, kind, state in devices() if kind == "wifi" and state != "unmanaged"]
        if not adapters:
            entries = [("Retry", "Look for a Wi-Fi adapter again")]
            if allow_skip:
                entries.append(("Continue", "Continue without Wi-Fi"))
            choice = menu("No Wi-Fi adapter found.", entries)
            if allow_skip and choice != "Retry":
                return False
            continue
        dev = adapters[0]
        cmd("nmcli", "radio", "wifi", "on", check=False)
        result = cmd("nmcli", "-t", "-e", "yes", "-f", "SSID,SIGNAL,SECURITY", "device", "wifi",
                     "list", "ifname", dev, "--rescan", "yes", check=False)
        rows = list(scan_rows(result.stdout).items())
        entries = [(str(i), f"{ssid}  {signal}%  {security or 'Open'}")
                   for i, (ssid, (signal, security)) in enumerate(rows)]
        entries.extend([("Hidden", "Hidden network…"), ("Rescan", "Scan again")])
        if allow_skip:
            entries.append(("Continue", "Continue without Wi-Fi"))
        choice = menu("Select a Wi-Fi network.", entries)
        if choice == "Continue" or (not choice and allow_skip):
            return False
        if not choice or choice == "Rescan":
            continue
        hidden = choice == "Hidden"
        if hidden:
            code, ssid = dialog("--inputbox", "Enter the hidden network name (SSID).", "10", "68")
            if code:
                continue
            if not ssid or not ssid.isprintable() or len(ssid.encode()) > 32:
                message("Enter a network name of up to 32 bytes.")
                continue
            mode = menu("Choose the hidden network security.", [
                ("wpa-psk", "WPA/WPA2 Personal"), ("sae", "WPA3 Personal"), ("open", "Open")])
            if not mode:
                continue
        else:
            ssid, (_, security) = rows[int(choice)]
            mode = security_mode(security)
            if mode is None:
                message("Use an open network or WPA/WPA2/WPA3 Personal.")
                continue
        while True:
            password = ""
            if mode != "open":
                code, password = dialog("--passwordbox", "Enter the Wi-Fi password.", "10", "68")
                if code:
                    break
            if mode != "open" and not valid_password(mode, password):
                error = "The password length or characters do not match the selected security."
            else:
                error = connect(dev, ssid, mode, password, hidden)
            del password
            if not error:
                message("Wi-Fi connected.")
                return True
            choice = menu(error, [("Retry", "Retry this network"), ("Other", "Choose another network"),
                                  ("Rescan", "Scan again")])
            if choice != "Retry":
                break
