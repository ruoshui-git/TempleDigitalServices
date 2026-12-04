from contextlib import contextmanager
import hashlib
import re
import shutil
import subprocess
import tempfile
from pathlib import Path

from tds_kiosk_config import CONFIG, STATE, KioskError, cmd


RECOVERY_MESSAGE = "Veyon package unavailable. Insert the original verified kiosk installer stick and retry provisioning."


def matches(path, expected):
    if not path.is_file():
        return False
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest() == expected


@contextmanager
def mount_seed():
    devices = cmd("blkid", "-c", "/dev/null", "-t", "LABEL=CIDATA", "-o", "device").stdout.splitlines()
    if len(devices) != 1:
        raise ValueError("Expected one installer seed.")
    with tempfile.TemporaryDirectory(dir=STATE) as directory:
        cmd("mount", "-t", "vfat", "-o", "ro,nosuid,nodev,noexec", devices[0], directory)
        try:
            yield Path(directory) / "tds"
        finally:
            cmd("umount", directory)


def stage_veyon():
    package = STATE / "veyon.deb"
    try:
        digest, *_ = (CONFIG / "veyon.sha256").read_text().split()
        if not re.fullmatch(r"[0-9a-f]{64}", digest):
            raise ValueError("Invalid staged digest.")
        if matches(package, digest):
            return
        expected_manifest = (CONFIG / "cidata.sha256").read_text().strip()
        with mount_seed() as payload:
            manifest = (payload / "manifest.sha256").read_bytes()
            if (hashlib.sha256(manifest).hexdigest() != expected_manifest
                    or f"{digest}  veyon.deb".encode("ascii") not in manifest.splitlines()):
                raise ValueError("The installer manifest did not match.")
            with tempfile.NamedTemporaryFile(dir=STATE, delete=False) as stream:
                temporary = Path(stream.name)
                try:
                    with (payload / "veyon.deb").open("rb") as source:
                        shutil.copyfileobj(source, stream)
                    stream.flush()
                    if not matches(temporary, digest):
                        raise ValueError("The installer package did not match.")
                    temporary.replace(package)
                finally:
                    temporary.unlink(missing_ok=True)
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        raise KioskError(RECOVERY_MESSAGE) from error
