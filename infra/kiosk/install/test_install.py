import hashlib
import json
import os
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import patch

import yaml

import install

GIB = 1024**3

def disk(name, size, **extra):
    return dict({
        "name": f"/dev/{name}", "size": size, "type": "disk", "tran": "scsi", "rm": False,
        "hotplug": False, "ro": False, "label": None, "pkname": None, "fstype": None, "maj:min": "8:0",
    }, **extra)


class SelectDisks(unittest.TestCase):
    def setUp(self):
        self.media = [
            disk("sda", 100),
            disk("sda1", 6, type="part", label="TDSINSTALL", pkname="/dev/sda", fstype="vfat", **{"maj:min": "8:1"}),
            disk("sda2", 1, type="part", label="CIDATA", pkname="/dev/sda", fstype="vfat"),
        ]

    def test_one_hotpluggable_internal_disk_excludes_installer_vhdx(self):
        candidates = [disk("nvme0n1", 16 * GIB, tran="nvme", hotplug=True), disk("sdc", 200 * GIB, tran="usb")]
        self.assertEqual(install.select_disks(self.media + candidates, "8:1"), ("/dev/sda2", "/dev/nvme0n1"))

    def test_no_internal_disk_denied(self):
        with self.assertRaisesRegex(ValueError, "Candidates: none"):
            install.select_disks(self.media + [disk("sdb", 20 * GIB, rm=True), disk("sdc", 40 * GIB, ro=True),
                                                disk("sdd", 15 * GIB)], "8:1")

    def test_two_unequal_candidates_denied_and_listed(self):
        with self.assertRaisesRegex(ValueError, "/dev/sdb .* /dev/sdc"):
            install.select_disks(self.media + [disk("sdb", 20 * GIB), disk("sdc", 30 * GIB)], "8:1")

    def test_partition_guard_reprobes_models_sizes_serial_and_wwn(self):
        identity = {"model": "Fixture disk", "size": 16 * GIB, "serial": "fixture", "wwn": "fixture"}
        with TemporaryDirectory() as root, patch.object(install, "WORK", Path(root)):
            (Path(root) / "target.json").write_text(json.dumps(["/dev/sda2", "/dev/sdb", identity]))
            with patch.object(install, "probe_install_disks", return_value=("/dev/sda2", "/dev/sdb", identity)):
                install.verify_partition_disk("/dev/sdb")
                with self.assertRaisesRegex(ValueError, "changed before partitioning"):
                    install.verify_partition_disk("/dev/sdc")
            for field in identity:
                with (patch.object(install, "probe_install_disks",
                                   return_value=("/dev/sda2", "/dev/sdb", {**identity, field: "different"})),
                      self.assertRaisesRegex(ValueError, "changed before partitioning")):
                    install.verify_partition_disk("/dev/sdb")

    def test_storage_match_retains_literal_udev_identity(self):
        with patch.object(install, "capture", return_value="ID_MODEL=Fixture*\nID_SERIAL=demo[?]\n"):
            self.assertEqual(install.storage_match("/dev/sdb"),
                             {"path": "/dev/sdb", "model": "Fixture[*]", "serial": "demo[[][?]]"})

    def test_missing_seed_denied(self):
        with self.assertRaisesRegex(ValueError, "one CIDATA"):
            install.select_disks(self.media[:2] + [disk("sdb", 40)], "8:1")

    def test_duplicate_seed_denied(self):
        with self.assertRaisesRegex(ValueError, "one CIDATA"):
            install.select_disks(self.media + [disk("sdb2", 1, type="part", label="CIDATA")], "8:1")

    def test_different_seed_parent_denied(self):
        self.media[2]["pkname"] = "/dev/sdb"
        with self.assertRaisesRegex(ValueError, "share the same disk"):
            install.select_disks(self.media + [disk("sdb", 40)], "8:1")

    def test_unrelated_live_mount_denied(self):
        with self.assertRaisesRegex(ValueError, "share the same disk"):
            install.select_disks(self.media + [disk("sdb", 40)], "8:33")


class VerifyPayload(unittest.TestCase):
    def setUp(self):
        directory = TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.source = Path(directory.name) / "source"
        self.dest = self.source.with_name("verified")
        self.data = {name: b"fixture" for name in install.REQUIRED_PAYLOAD | {"debs/network-manager.deb"}}

    def write_payload(self):
        lines = []
        for name, contents in self.data.items():
            path = self.source / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(contents)
            lines.append(f"{hashlib.sha256(contents).hexdigest()}  {name}\n")
        manifest = "".join(lines).encode()
        (self.source / "manifest.sha256").write_bytes(manifest)
        return hashlib.sha256(manifest).hexdigest()

    def test_payload_and_snap_pair_verified(self):
        self.data.update({"snaps/chromium.snap": b"fixture", "snaps/chromium.assert": b"fixture"})
        self.assertTrue(install.verify_payload(self.source, self.dest, self.write_payload()))
        self.assertEqual({str(path.relative_to(self.dest)) for path in self.dest.rglob("*") if path.is_file()},
                         {name for name in self.data if not name.startswith("snaps/")})

    def test_snap_bundle_copies_to_target_after_preflight_and_rejects_media_changes(self):
        self.data.update({"snaps/chromium.snap": b"fixture", "snaps/chromium.assert": b"fixture"})
        digest = self.write_payload()
        work = self.dest.parent
        handoff = work / "snap-seed.json"
        handoff.write_text(json.dumps(["/dev/sda2", digest]))
        self.dest.mkdir()
        with patch.object(install, "WORK", work), patch.object(install, "mount_payload") as mount:
            mount.return_value.__enter__.return_value = self.source
            install.stage_snap_bundle(self.dest)
            self.assertEqual((self.dest / "snaps/chromium.snap").read_bytes(), b"fixture")
            (self.source / "snaps/chromium.snap").write_bytes(b"changed fixture")
            with self.assertRaisesRegex(ValueError, "file checksum mismatch"):
                install.stage_snap_bundle(self.dest)
            self.assertFalse((self.dest / "snaps.part").exists())

    def test_payload_change_denied(self):
        digest = self.write_payload()
        (self.source / "veyon.deb").write_bytes(b"updated fixture")
        with self.assertRaisesRegex(ValueError, "file checksum mismatch"):
            install.verify_payload(self.source, self.dest, digest)

    def test_manifest_change_denied(self):
        self.write_payload()
        with self.assertRaisesRegex(ValueError, "manifest checksum mismatch"):
            install.verify_payload(self.source, self.dest, "0" * 64)

    def test_unexpected_path_denied(self):
        self.data["../unexpected"] = b"fixture"
        with self.assertRaisesRegex(ValueError, "Unexpected or duplicate"):
            install.verify_payload(self.source, self.dest, self.write_payload())

    def test_missing_debs_denied(self):
        del self.data["debs/network-manager.deb"]
        with self.assertRaisesRegex(ValueError, "Missing required"):
            install.verify_payload(self.source, self.dest, self.write_payload())

    def test_orphan_snap_denied(self):
        self.data["snaps/chromium.snap"] = b"fixture"
        with self.assertRaisesRegex(ValueError, "pairs are incomplete"):
            install.verify_payload(self.source, self.dest, self.write_payload())


class RenderedSchema(unittest.TestCase):
    @unittest.skipUnless(os.environ.get("TDS_KIOSK_SEED"), "requires the rendered Windows fixture")
    def test_subiquity_24_04_5_accepts_rendered_config(self):
        import jsonschema

        rendered = yaml.safe_load(Path(os.environ["TDS_KIOSK_SEED"]).read_text())
        schema = json.loads(Path(os.environ["TDS_SUBIQUITY_SCHEMA"]).read_text())
        jsonschema.validate(rendered["autoinstall"], schema)

    def test_apt_uses_only_local_debs_and_installed_status(self):
        command = install.apt_arguments([Path("/package.deb")])
        self.assertIn("Dir::Etc::SourceList=/dev/null", command)
        self.assertIn("Dir::Etc::SourceParts=-", command)
        self.assertIn("Dir::State::Lists=/nonexistent", command)
        self.assertIn("--assume-yes", command)
        self.assertIn("--no-remove", command)
        self.assertEqual(command[-1], "/package.deb")

    def test_failed_package_simulation_keeps_storage_disarmed(self):
        with TemporaryDirectory() as temp:
            root = Path(temp)
            config = root / "autoinstall.yaml"
            original = "storage: {layout: {name: direct, match: {path: /dev/tds-preflight-required}}}\n"
            config.write_text(original)
            stage = root / "run"
            stage.mkdir()
            cmdline = root / "cmdline"
            cmdline.write_text("autoinstall tds-kiosk-install")
            def fixture_path(path):
                return {"/proc/cmdline": cmdline, "/sys/firmware/efi": root}.get(path, Path(path))

            def check_command(*args):
                if args[0] == "apt-get":
                    raise install.subprocess.CalledProcessError(100, args)

            with (
                patch.object(install, "Path", side_effect=fixture_path),
                patch.object(install, "WORK", stage),
                patch.object(install, "CONFIG", config),
                patch.object(install, "assert_ready"),
                patch.object(install, "probe_install_disks", return_value=("/dev/sda2", "/dev/sdb", {"serial": "fixture"})),
                patch.object(install, "verify_payload"),
                patch.object(install, "settings_hostname"),
                patch.object(install, "verify_media"),
                patch.object(install, "source_status", return_value="/fixture/status"),
                patch.object(install.shutil, "copyfile"),
                patch.object(install, "run", side_effect=check_command),
            ):
                with self.assertRaises(install.subprocess.CalledProcessError):
                    install.preflight("seed-digest", "media-digest")
            self.assertEqual(config.read_text(), original)


class FinishInstall(unittest.TestCase):
    def test_offline_handoff_enables_provisioning_and_locks_ssh(self):
        with TemporaryDirectory() as temp:
            root = Path(temp)
            work = root / "run"
            payload = work / "tds"
            debs = payload / "debs"
            debs.mkdir(parents=True)
            (debs / "fixture.deb").write_bytes(b"fixture")
            for filename in install.REQUIRED_PAYLOAD:
                (payload / filename).write_bytes(b"fixture")
            (payload / "kiosk.conf").write_text("TDS_PLATFORM=hardware\nTDS_HOST_LINK=lan\nTDS_KIOSK_HOSTNAME=fixture\n")
            hash_file = work / "maintenance.hash"
            hash_file.write_text("$6$fixture$" + "a" * 86)
            grub_hash = "grub.pbkdf2.sha512.10000." + "A" * 128 + "." + "B" * 128
            (work / "grub.key").write_text(grub_hash)
            (work / "cidata.sha256").write_text("fixture")
            provision = work / "guest/usr/local/sbin/tds-kiosk-provision"
            provision.parent.mkdir(parents=True)
            provision.write_text("#!/bin/sh\n")
            provision.chmod(0o755)

            target = root / "target"
            (target / "etc/cloud").mkdir(parents=True)
            (target / "etc/grub.d").mkdir()
            (target / "etc/netplan").mkdir()
            (target / "etc/netplan/00-installer-config.yaml").write_text("fixture")
            (target / "etc/hosts").write_text("127.0.0.1 localhost\n127.0.1.1 old-host\n")
            with (
                patch.object(install, "WORK", work),
                patch.object(install, "TARGET", target),
                patch.object(install, "run") as run,
                patch.object(install.subprocess, "run") as child,
            ):
                install.finish()
            calls = [command.args for command in run.call_args_list]
            self.assertIn(("systemctl", "--root=/target", "mask", "ssh.service", "ssh.socket"), calls)
            self.assertIn(("systemctl", "--root=/target", "mask", "systemd-networkd-wait-online.service"), calls)
            self.assertIn(("systemctl", "--root=/target", "enable", "NetworkManager.service",
                           "avahi-daemon.service", "tds-kiosk-provision.service"), calls)
            self.assertFalse(any("start" in command for command in calls))
            self.assertTrue(any(command[-3:] == ("passwd", "--lock", "kiosk") for command in calls))
            self.assertEqual(child.call_args.args[0][-2:], ["chpasswd", "--encrypted"])
            self.assertTrue(child.call_args.kwargs["input"].startswith("tds-maint:$6$"))
            self.assertFalse(hash_file.exists())
            self.assertFalse((work / "grub.key").exists())
            auth = target / "etc/grub.d/09_tds_auth"
            self.assertIn(f"set superusers=tds-grub\nexport superusers\npassword_pbkdf2 tds-grub {grub_hash}", auth.read_text())
            self.assertEqual(auth.stat().st_mode & 0o777, 0o700)
            self.assertEqual((target / "etc/default/grub.d/99-tds-security.cfg").read_text(),
                             "GRUB_DISABLE_RECOVERY=true\n")
            self.assertIn(("curtin", "in-target", "--target=/target", "--", "update-grub"), calls)
            normal = (target / "etc/grub.d/10_linux").read_text()
            distro = root / "fixture-grub"
            distro.write_text("#!/bin/sh\ncat <<'EOF'\nmenuentry 'Ubuntu' {\n}\n"
                              "submenu 'Advanced' {\n  menuentry 'Other kernel' {\n  }\n}\nEOF\n")
            distro.chmod(0o755)
            menu = install.subprocess.check_output(
                ["sh", "-c", normal.replace("/usr/lib/tds-kiosk/10_linux", str(distro))], text=True)
            self.assertIn("menuentry 'Ubuntu' --unrestricted {", menu)
            self.assertIn("menuentry 'Other kernel' {", menu)
            self.assertEqual(menu.count("--unrestricted"), 1)
            self.assertEqual((target / "etc/tds-kiosk/cidata.sha256").read_text(), "fixture")
            self.assertTrue((target / "etc/cloud/cloud-init.disabled").exists())
            self.assertFalse((target / "var/lib/tds-kiosk/install-debs").exists())
            self.assertTrue((target / "var/lib/tds-kiosk/veyon.deb").is_file())
            self.assertEqual((target / "usr/local/sbin/tds-kiosk-provision").stat().st_mode & 0o777, 0o755)
            self.assertEqual((target / "etc/hosts").read_text(), "127.0.0.1 localhost\n127.0.1.1\tfixture\n")
            self.assertEqual(list((target / "etc/netplan").iterdir()), [target / "etc/netplan/01-tds-kiosk.yaml"])


if __name__ == "__main__":
    unittest.main()
