from http.client import HTTPException, HTTPResponse
import ipaddress
import json
import re
import socket
import ssl
import subprocess

from tds_kiosk_config import (CABLE_GUEST, CABLE_HOST, ETC, RUN, KioskError,
                              CONFIG, atomic_write, cmd, endpoint, ipv4, succeeds)

CABLE_PROFILE = "tds-direct-cable"
CABLE_TABLE = "137"
MDNS_COMMENT = "TDS mDNS local"
VEYON_COMMENT = "TDS Veyon Master"


def devices():
    output = cmd("nmcli", "-t", "-e", "no", "-f", "DEVICE,TYPE,STATE", "device").stdout
    return [line.split(":", 2) for line in output.splitlines() if line.count(":") == 2]


def routes(*filters):
    return json.loads(cmd("ip", "-j", "-4", "route", "show", *filters).stdout)


def wired_lan():
    wired = {dev for dev, kind, state in devices() if kind == "ethernet" and state == "connected"}
    return any(route.get("dev") in wired and route.get("prefsrc") for route in routes("scope", "link"))


def cable_adapters():
    wired = [(dev, state) for dev, kind, state in devices()
             if kind == "ethernet" and state != "unmanaged" and re.fullmatch(r"[a-zA-Z0-9_.-]{1,15}", dev)]
    plugged = [dev for dev, state in wired if state != "unavailable"]
    return plugged or [dev for dev, _ in wired]


def saved_cable_iface():
    result = cmd("nmcli", "-g", "connection.interface-name", "connection", "show",
                 "id", CABLE_PROFILE, check=False)
    name = result.stdout.strip()
    if result.returncode == 0 and re.fullmatch(r"[a-zA-Z0-9_.-]{1,15}", name):
        return name
    return ""


def configure_link(link, dev=""):
    # Disable automatic Ethernet profiles while cable mode owns the wired NIC.
    # The kiosk can restore an ordinary DHCP profile when it returns to the LAN.
    path = ETC / "NetworkManager/conf.d/90-tds-no-auto-wired.conf"
    if link == "cable":
        dev = saved_cable_iface() or dev
        if not dev:
            raise KioskError("Connect the host cable to a wired adapter and try again.")
        other_wired = [name for name, kind, _ in devices() if kind == "ethernet" and name != dev
                       and re.fullmatch(r"[a-zA-Z0-9_.-]{1,15}", name)]
        content = "[main]\nno-auto-default=*\n"
        for index, name in enumerate(other_wired):
            content += f"\n[device-tds-wired-{index}]\nmatch-device=interface-name:={name}\nmanaged=0\n"
        atomic_write(path, content)
        cmd("nmcli", "general", "reload", "conf")
        profile = ("connection.interface-name", dev, "connection.autoconnect", "yes",
                   "connection.autoconnect-priority", "999", "ipv4.method", "manual",
                   "ipv4.addresses", f"{CABLE_GUEST}/24", "ipv4.gateway", "",
                   "ipv4.never-default", "yes",
                   "ipv4.dns", CABLE_HOST, "ipv4.route-metric", "100", "ipv6.method", "disabled")
        if saved_cable_iface():
            cmd("nmcli", "connection", "modify", "id", CABLE_PROFILE, *profile)
        else:
            cmd("nmcli", "connection", "add", "type", "ethernet", "ifname", dev, "con-name",
                CABLE_PROFILE, *profile)
        ensure_cable_routes(dev)
        # A missing carrier is allowed while the operator plugs in the host cable.
        cmd("nmcli", "-w", "10", "connection", "up", "id", CABLE_PROFILE, check=False)
        watchdog({"TDS_HOST_LINK": "cable"}, reconcile=True)
    elif link == "lan":
        old_dev = saved_cable_iface()
        if old_dev:
            cmd("nmcli", "connection", "delete", "id", CABLE_PROFILE)
        path.unlink(missing_ok=True)
        cmd("nmcli", "general", "reload", "conf")
        clear_cable_routes()
        (RUN / "watchdog").unlink(missing_ok=True)
        if old_dev:
            cmd("nmcli", "-w", "5", "device", "connect", old_dev, check=False)


def replace_rule(priority, *selector):
    current = cmd("ip", "-4", "rule", "show", "pref", priority).stdout.strip()
    expected = " ".join((*selector, "lookup", CABLE_TABLE))
    if len(current.splitlines()) == 1 and current.endswith(expected):
        return
    while succeeds("ip", "-4", "rule", "delete", "pref", priority):
        pass
    cmd("ip", "-4", "rule", "add", "pref", priority, *selector, "lookup", CABLE_TABLE)


def ensure_cable_routes(dev):
    # Bound watchdog sockets retain their own route when the main default is down.
    # The destination rule keeps the demo host on the cable even if Wi-Fi overlaps.
    # The unreachable route prevents fallback to Wi-Fi with the Ethernet NIC absent.
    cmd("ip", "-4", "route", "replace", "unreachable", "default", "metric", "32767", "table", CABLE_TABLE)
    replace_rule("9137", "to", CABLE_HOST)
    if any(r.get("dev") == dev and r.get("prefsrc") == CABLE_GUEST for r in routes("scope", "link")):
        cmd("ip", "-4", "route", "replace", f"{CABLE_HOST}/32", "dev", dev,
            "scope", "link", "src", CABLE_GUEST, "table", CABLE_TABLE)
        cmd("ip", "-4", "route", "replace", "default", "via", CABLE_HOST, "dev", dev,
            "onlink", "metric", "100", "table", CABLE_TABLE)
        replace_rule("9138", "oif", dev)
    else:
        cmd("ip", "-4", "route", "del", f"{CABLE_HOST}/32", "table", CABLE_TABLE, check=False)
        cmd("ip", "-4", "route", "del", "default", "metric", "100", "table", CABLE_TABLE, check=False)


def clear_cable_routes():
    for priority in ("9137", "9138"):
        while succeeds("ip", "-4", "rule", "delete", "pref", priority):
            pass
    cmd("ip", "-4", "route", "flush", "table", CABLE_TABLE, check=False)


def local_prefixes():
    prefixes = set()
    for route in routes("scope", "link"):
        dev = route.get("dev", "")
        if not re.fullmatch(r"[a-zA-Z0-9_.-]{1,15}", dev) or dev == "lo" or not route.get("prefsrc"):
            continue
        network = ipaddress.IPv4Network(route["dst"])
        if network.prefixlen:
            prefixes.add((dev, network))
    return sorted(prefixes)


def verify_lan_host(name, address, dev):
    try:
        # An empty client context trusts only the explicitly loaded demo CA.
        trust = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
        trust.load_verify_locations(cafile=CONFIG / "demo-root.crt")
        with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as transport:
            transport.settimeout(3)
            transport.setsockopt(socket.SOL_SOCKET, socket.SO_BINDTODEVICE, dev.encode() + b"\0")
            transport.connect((address, 8111))
            with trust.wrap_socket(transport, server_hostname=name) as tls:
                tls.sendall(f"GET /up HTTP/1.1\r\nHost: {name}:8111\r\nConnection: close\r\n\r\n".encode("ascii"))
                with HTTPResponse(tls) as response:
                    response.begin()
                    return 200 <= response.status < 300
    except (OSError, HTTPException):
        return False


def resolve(settings, prefixes, address=""):
    name = endpoint(settings)
    if not address:
        try:
            answer = cmd("avahi-resolve-host-name", "-4", name, check=False, timeout=6)
        except subprocess.TimeoutExpired:
            return "", ""
        parts = answer.stdout.strip().split()
        if (answer.returncode or len(parts) != 2 or parts[0].casefold() != name.casefold()
                or not ipv4(parts[1])):
            return "", ""
        address = parts[1]
    for dev in dict.fromkeys(dev for dev, prefix in prefixes if ipaddress.IPv4Address(address) in prefix):
        if verify_lan_host(name, address, dev):
            return address, dev
    return "", ""


def ufw_rules(comment):
    output = cmd("ufw", "status", "numbered").stdout
    if not output.startswith("Status: active"):
        raise KioskError("UFW is inactive. Enable it before starting Veyon.")
    rules = []
    for line in output.splitlines():
        fields = re.fullmatch(r"\[\s*(\d+)\]\s*(.*?)\s+#\s*" + re.escape(comment), line)
        if fields:
            rules.append((fields[1], " ".join(fields[2].split())))
    return rules


def reconcile_rules(comment, desired):
    rules = ufw_rules(comment)
    pending = RUN / "veyon-revoke" if comment == VEYON_COMMENT else None
    addresses = set(pending.read_text().split()) if pending and pending.exists() else set()
    if not addresses and sorted(text for _, text in rules) == sorted(desired):
        return
    if pending:
        addresses.update(text.split()[-1] for _, text in rules if ipv4(text.split()[-1]))
        if addresses:
            atomic_write(pending, "\n".join(sorted(addresses)) + "\n", mode=0o600)
    for number, _ in reversed(rules):
        cmd("ufw", "--force", "delete", number)
    for address in sorted(addresses):
        result = cmd("conntrack", "-D", "-f", "ipv4", "-p", "tcp", "--orig-src", address,
                     "--dport", "11100", check=False)
        if result.returncode and not (result.returncode == 1 and re.search(
                r"(?m)^[^\n]*: 0 flow entries have been deleted\.$", result.stderr)):
            raise KioskError("Could not drop old Veyon connections.")
    if pending:
        pending.unlink(missing_ok=True)
    for args in desired.values():
        cmd("ufw", "allow", *args, "comment", comment)


def mdns_firewall(prefixes):
    # Remove Noble's broad mDNS and SSDP exceptions. Only the kiosk's scoped
    # IPv4 mDNS rules should accept this discovery traffic.
    changed = False
    for name in ("before.rules", "before6.rules"):
        path = ETC / "ufw" / name
        lines = path.read_text().splitlines(keepends=True)
        filtered = [line for line in lines if not (line.startswith("-A ")
                    and ("--dport 5353 " in line or "--dport 1900 " in line) and "-j ACCEPT" in line)]
        changed |= atomic_write(path, "".join(filtered))
    if changed:
        cmd("ufw", "reload")
    desired = {}
    for dev, prefix in prefixes:
        # mDNS answers can be multicast or unicast back to the same link.
        source = str(prefix.network_address) if prefix.prefixlen == 32 else str(prefix)
        desired[f"5353/udp on {dev} ALLOW IN {source}"] = (
            "in", "on", dev, "from", source, "to", "any", "port", "5353", "proto", "udp")
    reconcile_rules(MDNS_COMMENT, desired)


def veyon_rules(settings, verified_iface=""):
    address = settings["TDS_HOST_ADDRESS"]
    if not address:
        return {}
    if settings["TDS_HOST_LINK"] == "cable":
        dev = saved_cable_iface()
        if not dev:
            return {}
        return {f"{CABLE_GUEST} 11100/tcp on {dev} ALLOW IN {address}": (
            "in", "on", dev, "from", address, "to", CABLE_GUEST, "port", "11100", "proto", "tcp")}
    if settings["TDS_HOST_LINK"] == "lan":
        if not verified_iface:
            return {}
        return {f"11100/tcp on {verified_iface} ALLOW IN {address}": (
            "in", "on", verified_iface, "from", address, "to", "any", "port", "11100", "proto", "tcp")}
    return {f"11100/tcp ALLOW IN {address}": ("from", address, "to", "any", "port", "11100", "proto", "tcp")}


def update_watchdog(count, fallback, success, wifi):
    count = min(max(0, count) + 1, 3) if success else max(min(0, count) - 1, -3)
    if count == 3 or not wifi:
        return count, False
    if count == -3:
        return count, True
    return count, fallback


def probe_cable(dev):
    # DNS can use the working default route. The TLS connection itself must
    # cross the cable, including while the cable's main default is removed.
    host = "archive.ubuntu.com"
    try:
        address = socket.getaddrinfo(host, 443, socket.AF_INET, socket.SOCK_STREAM)[0][4]
        with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as transport:
            transport.settimeout(4)
            transport.setsockopt(socket.SOL_SOCKET, socket.SO_BINDTODEVICE, dev.encode() + b"\0")
            transport.connect(address)
            with ssl.create_default_context().wrap_socket(transport, server_hostname=host):
                return True
    except OSError:
        return False


def watchdog(settings, reconcile=False):
    if settings["TDS_HOST_LINK"] != "cable":
        return
    dev = saved_cable_iface()
    if not dev:
        return
    ensure_cable_routes(dev)
    path = RUN / "watchdog"
    count, fallback = (0, 0)
    if path.exists():
        count, fallback = map(int, path.read_text().split())
    cable_up = any(r.get("dev") == dev and r.get("prefsrc") == CABLE_GUEST
                   for r in routes("scope", "link"))
    if reconcile:
        set_default_route(dev, cable_up, bool(fallback))
        return
    success = cable_up and probe_cable(dev)
    wifi = {name for name, kind, state in devices() if kind == "wifi" and state == "connected"}
    wifi_ready = any(r.get("dev") in wifi for r in routes("default"))
    next_count, next_fallback = update_watchdog(count, bool(fallback), success, wifi_ready)
    set_default_route(dev, cable_up, next_fallback)
    atomic_write(path, f"{next_count} {int(next_fallback)}\n")
    if next_fallback != bool(fallback):
        print("Wi-Fi backup selected." if next_fallback else "Cable default route restored.")


def set_default_route(dev, cable_up, fallback):
    default = ("default", "via", CABLE_HOST, "dev", dev, "metric", "100")
    if fallback:
        cmd("ip", "-4", "route", "delete", *default, check=False)
    elif cable_up and not any(r.get("dev") == dev and r.get("gateway") == CABLE_HOST
                              and r.get("metric") == 100 for r in routes("default")):
        cmd("ip", "-4", "route", "replace", *default, "onlink")
    if cable_up:
        succeeds("resolvectl", "default-route", dev, "no" if fallback else "yes")
