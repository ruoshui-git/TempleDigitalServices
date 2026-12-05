import hashlib
import json
import os
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import patch

import yaml

import install
from tds_kiosk_config import REQUIRED_PAYLOAD

GIB = 1024**3
GRUB_FIXTURE = "grub.pbkdf2.sha512.10000." + "A" * 128 + "." + "B" * 128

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

    def test_storage_config_matches_serial_only_disk_by_path_and_literal_serial(self):
        action = self.storage_for_disk(serial="demo[?]")
        self.assertEqual(action["path"], "/dev/sdb")
        self.assertEqual(action["serial"], "model_demo[?]")
        self.assertNotIn("wwn", action)

    def test_storage_config_matches_wwn_only_disk_by_path_and_wwn(self):
        action = self.storage_for_disk(wwn="0x1234567890abcdef")
        self.assertEqual(action["path"], "/dev/sdb")
        self.assertEqual(action["wwn"], "0x1234567890abcdef")
        self.assertNotIn("serial", action)

    def test_sole_disk_without_serial_or_wwn_is_refused(self):
        with self.assertRaisesRegex(ValueError, "neither a serial number nor a WWN"):
            self.storage_for_disk()

    def test_partition_guard_requires_the_storage_action_to_carry_a_path_and_identity(self):
        source = """def resolve(vol, storage_config):
    if vol['type'] == 'disk':
        if getattr(storage_config, 'version', 1) > 1:
            volume_path = v2_get_path_to_disk(vol)
        else:
            volume_path = v1_get_path_to_disk(vol)
    return volume_path
"""
        with TemporaryDirectory() as temp:
            work = Path(temp)
            original = work / "original.py"
            original.write_text(source)
            with (patch.object(install, "WORK", work), patch.object(install, "CURTIN_BLOCK_META", original),
                  patch.object(install, "run") as run, patch("runpy.run_path") as run_path):
                install.arm_partition_guard()
                run.assert_called_once_with("mount", "--bind", str(work / "block_meta.py"), str(original))
                v2 = unittest.mock.Mock(return_value="/dev/sdb")
                namespace = {"v2_get_path_to_disk": v2}
                exec((work / "block_meta.py").read_text(), namespace)
                action = {"type": "disk", "id": "tds-disk", "path": "/dev/sdb"}
                resolve = namespace["resolve"]
                with self.assertRaisesRegex(ValueError, "lost its path or stable identity"):
                    resolve(action, {})
                for key in ("wwn", "serial"):
                    self.assertEqual(resolve({**action, key: "fixture"}, {}), "/dev/sdb")
                    v2.assert_called_with({"id": "tds-disk", "path": "/dev/sdb", key: "fixture"})
                    run_path.return_value["verify_partition_disk"].assert_called_with("/dev/sdb")

    def storage_for_disk(self, serial=None, wwn=None):
        devices = self.media + [disk("sdb", 20 * GIB, serial=serial, wwn=wwn, model="Fixture")]
        properties = f"ID_SERIAL=model_{serial}\n" if serial else ""
        with (patch.object(install, "run"), patch.object(
                install, "capture", side_effect=[json.dumps({"blockdevices": devices}), "8:1", properties])):
            _, target, identity = install.probe_install_disks()
            return yaml.safe_load(yaml.safe_dump(install.storage_config(target, identity)))["config"][0]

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
        self.data = {name: b"fixture" for name in REQUIRED_PAYLOAD | {"debs/network-manager.deb"}}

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
        (self.source / "demo-root.crt").write_bytes(b"updated fixture")
        with self.assertRaisesRegex(ValueError, "file checksum mismatch"):
            install.verify_payload(self.source, self.dest, digest)

    def test_retired_payload_entries_are_refused(self):
        for name in ("veyon.deb", "servicedesk-public.pem"):
            with self.subTest(name=name):
                self.data[name] = b"retired fixture"
                with self.assertRaisesRegex(ValueError, "Unexpected or duplicate"):
                    install.verify_payload(self.source, self.dest, self.write_payload())
                del self.data[name]

    def test_grub_payload_verified_and_private(self):
        self.data["grub.key"] = GRUB_FIXTURE.encode()
        install.verify_payload(self.source, self.dest, self.write_payload())
        key = self.dest / "grub.key"
        self.assertEqual(key.stat().st_mode & 0o777, 0o600)
        self.assertEqual(install.read_grub_hash(key), GRUB_FIXTURE)

    def test_changed_grub_payload_is_refused(self):
        self.data["grub.key"] = GRUB_FIXTURE.encode()
        digest = self.write_payload()
        (self.source / "grub.key").write_bytes(b"changed fixture")
        with self.assertRaisesRegex(ValueError, "file checksum mismatch"):
            install.verify_payload(self.source, self.dest, digest)

    def test_missing_grub_payload_is_refused(self):
        del self.data["grub.key"]
        with self.assertRaisesRegex(ValueError, "Missing required CIDATA files"):
            install.verify_payload(self.source, self.dest, self.write_payload())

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
        rendered["autoinstall"]["storage"] = install.storage_config("/dev/sdb", {"wwn": "0x1234567890abcdef"})
        jsonschema.validate(rendered["autoinstall"], schema)

    @unittest.skipUnless(os.environ.get("TDS_KIOSK_SEED"), "requires the rendered Windows fixture")
    def test_rendered_seed_contains_valid_public_material_for_shared_guest_checks(self):
        payload = Path(os.environ["TDS_KIOSK_SEED"]).parent / "tds"
        self.assertTrue(install.settings_hostname(payload / "kiosk.conf"))
        fingerprint, subject, _ = install.certificate_info((payload / "demo-root.crt").read_text(encoding="ascii"))
        self.assertRegex(fingerprint, r"^(?:[A-F0-9]{2}:){31}[A-F0-9]{2}$")
        self.assertTrue(subject)

    def test_apt_uses_only_local_debs_and_installed_status(self):
        command = install.apt_arguments([Path("/package.deb")])
        self.assertIn("Dir::Etc::SourceList=/dev/null", command)
        self.assertIn("Dir::Etc::SourceParts=-", command)
        self.assertIn("Dir::State::Lists=/nonexistent", command)
        self.assertIn("--assume-yes", command)
        self.assertIn("--no-remove", command)
        self.assertIn("upower", command)
        self.assertEqual(command[-1], "/package.deb")

    def test_offline_asset_lock_includes_the_upower_package_and_non_base_dependencies(self):
        assets = json.loads((Path(__file__).resolve().parents[1] / "assets.lock.json").read_text())
        locked = {asset["name"] for asset in assets["kioskOfflineDebs"]}
        self.assertLessEqual({"upower", "libupower-glib3", "libgudev-1.0-0", "libimobiledevice6",
                              "libplist-2.0-4", "libusbmuxd6"}, locked)

    def test_install_accepts_legacy_settings_and_validates_new_switch(self):
        with TemporaryDirectory() as temp:
            path = Path(temp) / "kiosk.conf"
            settings = "TDS_PLATFORM=hardware\nTDS_HOST_LINK=lan\nTDS_KIOSK_HOSTNAME=fixture\n"
            path.write_text(settings, encoding="ascii")
            self.assertEqual(install.settings_hostname(path), "fixture")
            path.write_text(settings + "TDS_CHMEETINGS_ORIGIN=https://example.invalid/form\n", encoding="ascii")
            self.assertEqual(install.settings_hostname(path), "fixture")
            path.write_text(settings + "TDS_ALLOW_CHMEETINGS=0\n", encoding="ascii")
            self.assertEqual(install.settings_hostname(path), "fixture")
            path.write_text(settings + "TDS_ALLOW_CHMEETINGS=2\n", encoding="ascii")
            with self.assertRaisesRegex(ValueError, "Kiosk switches must be 0 or 1"):
                install.settings_hostname(path)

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
                patch.object(install, "read_grub_hash"),
                patch.object(install, "settings_hostname"),
                patch.object(install, "read_payload_file", return_value=b"certificate"),
                patch.object(install, "certificate_info"),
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
            for filename in REQUIRED_PAYLOAD:
                (payload / filename).write_bytes(b"fixture")
            (payload / "kiosk.conf").write_text("TDS_PLATFORM=hardware\nTDS_HOST_LINK=lan\nTDS_KIOSK_HOSTNAME=fixture\n")
            hash_file = work / "maintenance.hash"
            hash_file.write_text("$6$fixture$" + "a" * 86)
            (payload / "grub.key").write_text(GRUB_FIXTURE)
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
            grub_cfg = target / "boot/grub/grub.cfg"
            grub_cfg.parent.mkdir(parents=True)
            grub_cfg.touch()
            with (
                patch.object(install, "WORK", work),
                patch.object(install, "TARGET", target),
                patch.object(install, "run") as run,
                patch.object(install.subprocess, "run", return_value=install.subprocess.CompletedProcess([], 0)) as child,
            ):
                install.finish()
            calls = [command.args for command in run.call_args_list]
            self.assertIn(("systemctl", "--root=/target", "mask", "ssh.service", "ssh.socket"), calls)
            self.assertIn(("systemctl", "--root=/target", "mask", "systemd-networkd-wait-online.service"), calls)
            self.assertIn(("systemctl", "--root=/target", "mask", "cloud-init-local.service", "cloud-init.service",
                           "cloud-config.service", "cloud-final.service", "cloud-init-hotplugd.socket",
                           "cloud-init-hotplugd.service"), calls)
            self.assertIn(("systemctl", "--root=/target", "enable", "NetworkManager.service",
                           "avahi-daemon.service", "tds-kiosk-provision.service"), calls)
            self.assertFalse(any("start" in command for command in calls))
            self.assertTrue(any(command[-3:] == ("passwd", "--lock", "kiosk") for command in calls))
            chpasswd, update_grub = child.call_args_list
            self.assertEqual(chpasswd.args[0][-2:], ["chpasswd", "--encrypted"])
            self.assertTrue(chpasswd.kwargs["input"].startswith("tds-maint:$6$"))
            self.assertEqual(update_grub.args[0], ["curtin", "in-target", "--target=/target", "--", "update-grub"])
            self.assertEqual(update_grub.kwargs, {"stdout": install.subprocess.DEVNULL, "stderr": install.subprocess.DEVNULL})
            self.assertNotIn(GRUB_FIXTURE, repr((calls, child.call_args_list)))
            self.assertFalse(hash_file.exists())
            self.assertFalse((payload / "grub.key").exists())
            self.assertFalse((target / "etc/tds-kiosk/grub.key").exists())
            auth = target / "etc/grub.d/09_tds_auth"
            self.assertIn(f"set superusers=tds-grub\nexport superusers\npassword_pbkdf2 tds-grub {GRUB_FIXTURE}", auth.read_text())
            self.assertEqual(auth.stat().st_mode & 0o777, 0o700)
            self.assertEqual(grub_cfg.stat().st_mode & 0o777, 0o600)
            self.assertEqual((target / "etc/default/grub.d/99-tds-security.cfg").read_text(),
                             "GRUB_DISABLE_RECOVERY=true\n")
            quiet = target / "etc/default/grub.d/99-tds-quiet.cfg"
            flags = install.subprocess.check_output(
                ["sh", "-c", 'GRUB_CMDLINE_LINUX_DEFAULT="fixture-option"; . "$1"; printf "%s" "$GRUB_CMDLINE_LINUX_DEFAULT"',
                 "sh", quiet], text=True)
            self.assertEqual(flags, "fixture-option quiet loglevel=3")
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
            self.assertEqual({file.name for file in (target / "etc/tds-kiosk").iterdir()},
                             {"kiosk.conf", "demo-root.crt"})
            self.assertTrue((target / "etc/cloud/cloud-init.disabled").exists())
            self.assertFalse((target / "var/lib/tds-kiosk/install-debs").exists())
            self.assertFalse((target / "var/lib/tds-kiosk/veyon.deb").exists())
            self.assertEqual((target / "usr/local/sbin/tds-kiosk-provision").stat().st_mode & 0o777, 0o755)
            self.assertEqual((target / "etc/hosts").read_text(), "127.0.0.1 localhost\n127.0.1.1\tfixture\n")
            self.assertEqual(list((target / "etc/netplan").iterdir()), [target / "etc/netplan/01-tds-kiosk.yaml"])


if __name__ == "__main__":
    unittest.main()
