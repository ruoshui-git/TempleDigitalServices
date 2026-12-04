#!/usr/bin/python3
"""Preflight the USB install and hand off the installed system to first boot."""

from collections import Counter
from contextlib import contextmanager
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys

import yaml


WORK = Path("/run/tds-kiosk-install")
TARGET = Path("/target")
MEDIA = Path("/cdrom")
CONFIG = Path("/autoinstall.yaml")
BASE_PACKAGE_STATUS = "var/lib/dpkg/status"
SOURCE_IMAGES = (
    "ubuntu-server-minimal.ubuntu-server.squashfs",
    "ubuntu-server-minimal.squashfs",
)
MEDIA_PACKAGES = {
    "wpasupplicant": "pool/main/w/wpa/wpasupplicant_2%3a2.10-21ubuntu0.4_amd64.deb",
    "wireless-regdb": "pool/main/w/wireless-regdb/wireless-regdb_2026.02.04-0ubuntu1~24.04.1_all.deb",
}
REQUIRED_PAYLOAD = {"kiosk.conf", "demo-root.crt", "servicedesk-public.pem", "veyon.deb"}
PACKAGE_FILES = re.compile(r"debs/[a-z0-9][a-z0-9A-Z_.+~%-]*\.deb")
SNAP_FILES = re.compile(r"snaps/[a-z0-9][a-z0-9_.+-]*\.(snap|assert)")
NETWORK_PACKAGES = (
    "network-manager", "avahi-daemon", "avahi-utils", "libnss-mdns",
    "wpasupplicant", "wireless-regdb", "whiptail",
)
APT_OPTIONS = (
    "-o", "Dir::Etc::SourceList=/dev/null",
    "-o", "Dir::Etc::SourceParts=-",
    "-o", "Dir::State::Lists=/nonexistent",
    "-o", "Dir::Cache::pkgcache=",
    "-o", "Dir::Cache::srcpkgcache=",
    "--no-install-recommends",
)


def capture(*args):
    return subprocess.check_output(args, text=True).strip()


def run(*args):
    subprocess.run(args, check=True)


def select_disks(devices, live_media_id):
    """Resolve the boot and seed partition parents before considering any disk."""
    by_name = {device["name"]: device for device in devices}

    def partition(label):
        matches = [device for device in devices if device["label"] == label]
        if len(matches) != 1 or matches[0]["type"] != "part":
            raise ValueError(f"Expected one {label} partition.")
        return matches[0]

    live = partition("TDSINSTALL")
    seed = partition("CIDATA")
    parent = by_name.get(live["pkname"])
    if (not parent or parent["type"] != "disk" or seed["pkname"] != live["pkname"]
            or live["maj:min"] != live_media_id
            or live["fstype"] != "vfat" or seed["fstype"] != "vfat"):
        raise ValueError("The booted installer and CIDATA must share the same disk.")

    internal = [
        device for device in devices
        if device["type"] == "disk" and device["name"] != parent["name"]
        and device["tran"] != "usb" and not (device["rm"] or device["hotplug"] or device["ro"])
        and device["size"] > 0
    ]
    if not internal:
        raise ValueError("No writable internal install disk was found.")
    if any(count > 1 for count in Counter(device["size"] for device in internal).values()):
        raise ValueError("Internal disk sizes are tied. Disconnect the extra disks and retry.")
    target = max(internal, key=lambda device: device["size"])["name"]
    if not re.fullmatch(r"/dev/[a-zA-Z0-9_-]+", target):
        raise ValueError("Unexpected install disk device name.")
    return seed["name"], target


def payload_hashes(source, manifest_digest):
    manifest = source / "manifest.sha256"
    manifest_bytes = manifest.read_bytes()
    if hashlib.sha256(manifest_bytes).hexdigest() != manifest_digest:
        raise ValueError("CIDATA manifest checksum mismatch.")
    hashes = {}
    for line in manifest_bytes.decode("ascii").splitlines():
        match = re.fullmatch(r"([0-9a-f]{64})  (\S+)", line)
        if not match:
            raise ValueError("Invalid CIDATA manifest.")
        digest, name = match.groups()
        if name in hashes or (name not in REQUIRED_PAYLOAD and not PACKAGE_FILES.fullmatch(name)
                              and not SNAP_FILES.fullmatch(name)):
            raise ValueError("Unexpected or duplicate CIDATA payload entry.")
        hashes[name] = digest
    if not REQUIRED_PAYLOAD.issubset(hashes) or not any(PACKAGE_FILES.fullmatch(name) for name in hashes):
        raise ValueError("Missing required CIDATA files.")
    snaps = {Path(name).stem for name in hashes if name.endswith(".snap")}
    assertions = {Path(name).stem for name in hashes if name.endswith(".assert")}
    if snaps != assertions:
        raise ValueError("CIDATA snap pairs are incomplete.")
    return hashes


def verify_file(path, digest):
    with path.open("rb") as stream:
        if hashlib.file_digest(stream, "sha256").hexdigest() != digest:
            raise ValueError("CIDATA file checksum mismatch.")


def verify_payload(source, destination, manifest_digest):
    hashes = payload_hashes(source, manifest_digest)
    destination.mkdir(mode=0o700)
    for name, digest in hashes.items():
        if SNAP_FILES.fullmatch(name):
            # The live install runs from RAM. Stream snap bundles from CIDATA
            # now and copy them to the target disk during the late command.
            verify_file(source / name, digest)
            continue
        target = destination / name
        target.parent.mkdir(exist_ok=True)
        shutil.copyfile(source / name, target)
        verify_file(target, digest)
    return any(SNAP_FILES.fullmatch(name) for name in hashes)


@contextmanager
def mount_payload(seed):
    mountpoint = WORK / "cidata"
    mountpoint.mkdir(exist_ok=True)
    run("mount", "-t", "vfat", "-o", "ro,nosuid,nodev,noexec", seed, str(mountpoint))
    try:
        yield mountpoint / "tds"
    finally:
        run("umount", str(mountpoint))


def stage_snap_bundle(state):
    handoff = WORK / "snap-seed.json"
    if not handoff.is_file():
        return
    seed, manifest_digest = json.loads(handoff.read_text())
    stage = state / "snaps.part"
    stage.mkdir(mode=0o700)
    try:
        with mount_payload(seed) as source:
            for name, digest in payload_hashes(source, manifest_digest).items():
                if SNAP_FILES.fullmatch(name):
                    destination = stage / Path(name).name
                    shutil.copyfile(source / name, destination)
                    verify_file(destination, digest)
        stage.replace(state / "snaps")
    finally:
        if stage.exists():
            shutil.rmtree(stage)


def apt_arguments(debs):
    return ["apt-get", *APT_OPTIONS, "--assume-yes", "--no-remove", "install", *NETWORK_PACKAGES, *map(str, debs)]


def source_status():
    """Read the topmost dpkg status from the selected ubuntu-server source layers."""
    mountpoint = WORK / "source"
    mountpoint.mkdir()
    for image in SOURCE_IMAGES:
        run("mount", "-o", "loop,ro,nosuid,nodev,noexec", str(MEDIA / "casper" / image), str(mountpoint))
        try:
            status = mountpoint / BASE_PACKAGE_STATUS
            if status.is_file():
                saved = WORK / "source.status"
                shutil.copyfile(status, saved)
                return saved
        finally:
            run("umount", str(mountpoint))
    raise ValueError("The selected Ubuntu server image is missing its package status.")


def assert_ready():
    for name in ("etc/systemd/system/tds-kiosk-provision.service", "usr/local/sbin/tds-kiosk-provision"):
        if not (WORK / "guest" / name).is_file():
            raise ValueError("The kiosk guest provisioning files are missing.")
    password_hash = (WORK / "maintenance.hash").read_text().strip()
    if not re.fullmatch(r"\$6\$(?:rounds=[0-9]+\$)?[a-zA-Z0-9./]{1,16}\$[a-zA-Z0-9./]{86}", password_hash):
        raise ValueError("The kiosk maintenance password hash is invalid.")


def verify_media(manifest_digest):
    manifest = (MEDIA / "md5sum.txt").read_bytes()
    if hashlib.sha256(manifest).hexdigest() != manifest_digest:
        raise ValueError("Ubuntu installer media manifest checksum mismatch.")
    # GRUB is the one regular ISO file that the builder replaces.
    lines = manifest.splitlines(keepends=True)
    original_files = b"".join(line for line in lines if not line.rstrip().endswith(b"  ./boot/grub/grub.cfg"))
    if not original_files or len(original_files) == len(manifest):
        raise ValueError("Invalid Ubuntu installer media manifest.")
    subprocess.run(["md5sum", "--check", "--quiet", "--strict"], cwd=MEDIA, input=original_files, check=True)


def settings_hostname(settings):
    values = dict(line.split("=", 1) for line in settings.read_text().splitlines())
    name = values.get("TDS_KIOSK_HOSTNAME", "")
    if values.get("TDS_PLATFORM") != "hardware" or values.get("TDS_HOST_LINK") not in {"lan", "cable"}:
        raise ValueError("The CIDATA settings must select a physical kiosk host link.")
    if not re.fullmatch(r"[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?", name):
        raise ValueError("The CIDATA settings contain an invalid kiosk hostname.")
    return name


def probe_install_disks():
    run("udevadm", "settle", "--timeout=30")
    devices = json.loads(capture(
        "lsblk", "--json", "--bytes", "--paths", "--list", "--output",
        "NAME,TYPE,SIZE,TRAN,RM,HOTPLUG,RO,LABEL,FSTYPE,MAJ:MIN,PKNAME,SERIAL,WWN",
    ))["blockdevices"]
    live_media_id = capture("findmnt", "-n", "-o", "MAJ:MIN", "--mountpoint", str(MEDIA))
    seed, target = select_disks(devices, live_media_id)
    identity = next(device for device in devices if device["name"] == target)
    return seed, target, identity


def preflight(payload_digest, media_digest):
    flags = Path("/proc/cmdline").read_text().split()
    if not {"autoinstall", "tds-kiosk-install"}.issubset(flags) or not Path("/sys/firmware/efi").is_dir():
        raise ValueError("Choose the explicit kiosk install entry from the UEFI boot menu.")
    assert_ready()
    seed, target, identity = probe_install_disks()
    payload = WORK / "tds"
    with mount_payload(seed) as source:
        if verify_payload(source, payload, payload_digest):
            (WORK / "snap-seed.json").write_text(json.dumps([seed, payload_digest]))

    settings_hostname(payload / "kiosk.conf")
    verify_media(media_digest)
    for name, path in MEDIA_PACKAGES.items():
        shutil.copyfile(MEDIA / path, payload / "debs" / f"{name}.deb")
    packages = apt_arguments(sorted((payload / "debs").glob("*.deb")))
    run(packages[0], "-s", "-o", f"Dir::State::status={source_status()}", *packages[1:])
    if probe_install_disks() != (seed, target, identity):
        raise ValueError("The installer or install target changed during preflight.")
    config = yaml.safe_load(CONFIG.read_text())
    # Subiquity re-reads this file after early-commands. Its original match has no valid path.
    config["storage"]["layout"]["match"] = {"path": target}
    temporary_config = CONFIG.with_suffix(".new")
    temporary_config.write_text(yaml.safe_dump(config, sort_keys=False))
    temporary_config.replace(CONFIG)


def finish():
    payload = WORK / "tds"
    local = Path("/var/lib/tds-kiosk")
    state = TARGET / local.relative_to("/")
    config = TARGET / "etc/tds-kiosk"
    state.mkdir(mode=0o700, parents=True, exist_ok=True)
    config.mkdir(mode=0o755, parents=True, exist_ok=True)
    debs = state / "install-debs"
    shutil.copytree(payload / "debs", debs)
    try:
        run(
            "curtin", "in-target", "--target=/target", "--", "env", "DEBIAN_FRONTEND=noninteractive",
            *apt_arguments(sorted(local / "install-debs" / file.name for file in debs.glob("*.deb"))),
        )
    finally:
        shutil.rmtree(debs)
    for name in REQUIRED_PAYLOAD - {"veyon.deb"}:
        shutil.copyfile(payload / name, config / name)
        (config / name).chmod(0o644)
    shutil.copyfile(payload / "veyon.deb", state / "veyon.deb")
    with (state / "veyon.deb").open("rb") as stream:
        digest = hashlib.file_digest(stream, "sha256").hexdigest()
    (config / "veyon.sha256").write_text(f"{digest}  {local}/veyon.deb\n")
    stage_snap_bundle(state)
    guest = WORK / "guest"
    shutil.copytree(guest, TARGET, copy_function=shutil.copy, dirs_exist_ok=True)

    in_target = ["curtin", "in-target", "--target=/target", "--"]
    run(*in_target, "useradd", "--create-home", "--user-group", "--shell", "/bin/bash", "kiosk")
    run(*in_target, "passwd", "--lock", "kiosk")
    run(*in_target, "useradd", "--create-home", "--user-group", "--groups", "sudo", "--shell", "/bin/bash", "tds-maint")
    hash_file = WORK / "maintenance.hash"
    subprocess.run(
        [*in_target, "chpasswd", "--encrypted"], input=f"tds-maint:{hash_file.read_text().strip()}\n",
        text=True, check=True,
    )
    hash_file.unlink()
    hostname = settings_hostname(config / "kiosk.conf")
    (TARGET / "etc/hostname").write_text(f"{hostname}\n")
    hosts = TARGET / "etc/hosts"
    local_hosts = [line for line in hosts.read_text().splitlines() if not re.match(r"^127\.0\.1\.1\s", line)]
    hosts.write_text("\n".join([*local_hosts, f"127.0.1.1\t{hostname}", ""]))

    # Cloud-init must never read the installer seed on a subsequent boot from the internal disk.
    (TARGET / "etc/cloud/cloud-init.disabled").touch()
    netplan = TARGET / "etc/netplan"
    for file in netplan.glob("*.yaml"):
        file.unlink()
    network = netplan / "01-tds-kiosk.yaml"
    network.write_text("network:\n  version: 2\n  renderer: NetworkManager\n")
    network.chmod(0o600)
    run("systemctl", "--root=/target", "mask", "ssh.service", "ssh.socket")
    run("systemctl", "--root=/target", "mask", "systemd-networkd-wait-online.service")
    run("systemctl", "--root=/target", "enable", "NetworkManager.service", "avahi-daemon.service",
        "tds-kiosk-provision.service")


def main():
    # Use conventional file permissions even when the installer uses a stricter umask.
    os.umask(0o022)
    try:
        if len(sys.argv) == 4 and sys.argv[1] == "preflight":
            preflight(*sys.argv[2:])
        elif sys.argv[1:] == ["finish"]:
            finish()
        else:
            raise ValueError("Invalid kiosk installer stage.")
    except ValueError as error:
        sys.exit(f"TDS kiosk installer: {error}")
    except (OSError, subprocess.CalledProcessError):
        sys.exit("TDS kiosk installer: A required file or installation command failed.")


if __name__ == "__main__":
    main()
