import contextlib
import hashlib
import io
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import Mock, call, patch

from test_guest import config, main, lan, settings, result


class ImportSettings(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        temporary = tempfile.TemporaryDirectory()
        cls.addClassCleanup(temporary.cleanup)
        root = Path(temporary.name)
        cls.old_ca = cls.make_cert(root, "Fixture Legacy Authority", "CA:TRUE")
        cls.new_ca = cls.make_cert(root, "TDS Site CA 2020-01-01", "CA:TRUE,pathlen:1",
                                   "permitted;DNS:local,permitted;DNS:localhost,"
                                   "permitted;IP:10.0.0.0/255.0.0.0,permitted;IP:172.16.0.0/255.240.0.0,"
                                   "permitted;IP:192.168.0.0/255.255.0.0,permitted;IP:127.0.0.0/255.0.0.0")
        cls.leaf = cls.make_cert(root, "Fixture HTTPS Server", "CA:FALSE")

    @staticmethod
    def make_cert(root, subject, constraints, permitted=""):
        cert = root / "cert.pem"
        extensions = ["-addext", f"nameConstraints={permitted}"] if permitted else []
        subprocess.run(["openssl", "req", "-x509", "-newkey", "ec", "-pkeyopt", "ec_paramgen_curve:P-256",
                        "-noenc", "-keyout", str(root / "key.pem"), "-out", str(cert),
                        "-subj", f"/CN={subject}/O=Fixture", "-addext", f"basicConstraints=critical,{constraints}",
                        *extensions], check=True, capture_output=True)
        return cert.read_text()

    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.run_dir = self.root / "run"
        self.run_dir.mkdir()
        self.state_dir = self.root / "state"
        self.state_dir.mkdir()
        self.mountpoint = self.run_dir / "cidata-fixture"
        self.mountpoint.mkdir()
        self.anchor = self.root / "tds-demo-root.crt"
        self.anchor.write_text(self.old_ca)
        self.guest_config = self.root / "etc/tds-kiosk"
        self.guest_config.mkdir(parents=True)
        self.probe = self.guest_config / "demo-root.crt"
        self.probe.write_text(self.old_ca)
        self.settings_file = self.guest_config / "kiosk.conf"
        self.pin = self.root / "host-pinned"
        self.pin.write_text("fixture 192.0.2.10\n")
        self.previous = lan(TDS_HOST_ADDRESS="192.0.2.10")
        config.save_settings(self.settings_file, self.previous)
        self.hosts = self.guest_config.parent / "hosts"
        self.hosts.write_text("127.0.0.1 localhost\n")
        self.page = self.root / "snap/common/tds-recovery/connecting.html"
        self.enterContext(patch.multiple(main, RUN=self.run_dir, STATE=self.state_dir, CONFIG=self.guest_config,
                                         SETTINGS=self.settings_file, PIN=self.pin, TRUST_ANCHOR=self.anchor))
        self.enterContext(patch.multiple(config, ETC=self.guest_config.parent, CONFIG=self.guest_config,
                                         CONNECTING_PAGE=self.page, TRUST_ANCHOR=self.anchor))
        config.render_files(self.previous)
        self.output = io.StringIO()
        self.enterContext(contextlib.redirect_stdout(self.output))
        self.public = {
            "demo-root.crt": self.new_ca,
            "kiosk.conf": self.serialized(lan(TDS_HOST_NAME="replacement",
                                            TDS_ALLOW_CHMEETINGS="0",
                                            TDS_PERSIST_PAIRING="1",
                                            TDS_KIOSK_HOSTNAME="stick-name")),
        }

    @staticmethod
    def serialized(values):
        return "".join(f"{key}={value}\n" for key, value in values.items())

    def make_seed(self):
        source = self.mountpoint / "tds"
        (source / "debs").mkdir(parents=True, exist_ok=True)
        files = self.public | {"grub.key": "private-grub-fixture", "debs/package.deb": "fixture"}
        for name, contents in files.items():
            (source / name).write_text(contents)
        manifest = "".join(f"{hashlib.sha256(text.encode()).hexdigest()}  {name}\n" for name, text in files.items())
        (source / "manifest.sha256").write_text(manifest)
        digest = hashlib.sha256(manifest.encode()).hexdigest()
        seed = {"autoinstall": {"early-commands": [
            ["/usr/bin/python3", "/run/tds-kiosk-install/install.py", "preflight", digest, "a" * 64]
        ]}, "write_files": [{"content": "private-maintenance-fixture"}]}
        (self.mountpoint / "user-data").write_text("#cloud-config\n" + json.dumps(seed))
        return source

    def mock_reader(self, runner):
        self.enterContext(patch.object(main, "cidata_partition",
                                     return_value=("/dev/sdz2", self.mountpoint.stat().st_dev)))

        def command(*args, **kwargs):
            if args[0] == "unshare":
                runner(*args, **kwargs)
                self.assertEqual(args[1:5], ("--mount", "--propagation", "private", "--"))
                # Execute the namespace child's handler with simulated mount commands.
                with contextlib.redirect_stdout(io.StringIO()) as response:
                    main.run(["_read-cidata", str(self.mountpoint)])
                return result(response.getvalue())
            return runner(*args, **kwargs)

        self.enterContext(patch.object(main, "cmd", side_effect=command))

    def assert_unmounted(self, runner):
        mount = call("mount", "-t", "vfat", "-o", "ro,nosuid,nodev,noexec,umask=077",
                     "/dev/sdz2", str(self.mountpoint))
        unmount = call("umount", str(self.mountpoint))
        runner.assert_has_calls([mount, unmount])
        self.assertEqual(runner.call_args_list.count(unmount), 1)
        self.assertEqual(list(self.run_dir.glob("cidata-*")), [self.mountpoint])

    def test_duplicate_cidata_partitions_are_refused_before_mount(self):
        devices = [{"name": f"/dev/sd{disk}2", "label": "CIDATA", "type": "part", "fstype": "vfat",
                    "maj:min": f"8:{minor}"} for disk, minor in [("x", 2), ("y", 18)]]
        with patch.object(main, "cmd", return_value=result(json.dumps({"blockdevices": devices}))) as command:
            with self.assertRaisesRegex(config.KioskError, "exactly one"):
                main.read_cidata(self.mountpoint)
        command.assert_called_once()
        self.assertEqual(command.call_args.args[0], "lsblk")

    def test_cidata_probe_checks_partition_type_and_block_device_identity(self):
        device = {"name": "/dev/sdz2", "label": "CIDATA", "type": "part", "fstype": "vfat", "maj:min": "8:2"}
        identity = os.makedev(8, 2)
        with (patch.object(main, "cmd", side_effect=lambda *args: result(json.dumps({"blockdevices": [device]}))),
              patch.object(main.os, "stat", return_value=SimpleNamespace(st_mode=stat.S_IFBLK,
                                                                        st_rdev=identity)) as probe):
            self.assertEqual(main.cidata_partition(), ("/dev/sdz2", identity))
            probe.assert_called_once_with("/dev/sdz2", follow_symlinks=False)
            device["type"] = "disk"
            with self.assertRaises(config.KioskError):
                main.cidata_partition()
            device.update(type="part", fstype="ext4")
            with self.assertRaises(config.KioskError):
                main.cidata_partition()
            device.update(fstype="vfat")
            probe.return_value.st_rdev = os.makedev(8, 18)
            with self.assertRaisesRegex(config.KioskError, "changed"):
                main.cidata_partition()

    def test_manifest_checksum_mismatch_unmounts(self):
        source = self.make_seed()
        with (source / "manifest.sha256").open("a") as manifest:
            manifest.write("\n")
        runner = Mock(return_value=result())
        self.mock_reader(runner)
        with self.assertRaisesRegex(config.KioskError, "manifest checksum mismatch"):
            main.import_settings()
        self.assert_unmounted(runner)
        self.assertEqual(runner.call_args.args[-1], "Settings import failed.")

    def test_changed_nonimported_file_unmounts_and_refuses_entire_stick(self):
        source = self.make_seed()
        (source / "grub.key").write_text("changed-private-fixture")
        runner = Mock(return_value=result())
        self.mock_reader(runner)
        with self.assertRaisesRegex(config.KioskError, "file checksum mismatch"):
            main.import_settings()
        self.assert_unmounted(runner)

    def test_invalid_seed_command_unmounts_without_reading_settings(self):
        self.make_seed()
        data = self.mountpoint / "user-data"
        header, document = data.read_text().split("\n", 1)
        seed = json.loads(document)
        command, = seed["autoinstall"]["early-commands"]
        seed["autoinstall"]["early-commands"] = [dict.fromkeys(command)]
        data.write_text(header + "\n" + json.dumps(seed))
        runner = Mock(return_value=result())
        self.mock_reader(runner)
        with (patch.object(main, "read_settings") as read,
              self.assertRaisesRegex(config.KioskError, "installer manifest checksum")):
            main.import_settings()
        self.assert_unmounted(runner)
        read.assert_not_called()

    def test_interrupted_verification_unmounts(self):
        self.make_seed()
        runner = Mock(return_value=result())
        with (patch.object(main, "cidata_partition", return_value=("/dev/sdz2", self.mountpoint.stat().st_dev)),
              patch.object(main, "cmd", runner), patch.object(main, "verify_file", side_effect=KeyboardInterrupt)):
            with self.assertRaises(KeyboardInterrupt):
                main.read_cidata(self.mountpoint)
        self.assert_unmounted(runner)

    def test_failed_unmount_refuses_apply(self):
        self.make_seed()

        def command(program, *_args, **_kwargs):
            if program == "umount":
                raise OSError("unmount failed")
            return result()

        runner = Mock(side_effect=command)
        self.mock_reader(runner)
        with (patch.object(main, "apply_import") as apply,
              self.assertRaisesRegex(config.KioskError, "kiosk operation failed")):
            main.import_settings()
        self.assert_unmounted(runner)
        apply.assert_not_called()

    def test_leaf_and_bundle_are_rejected_and_unmounted(self):
        runner = Mock(return_value=result())
        self.mock_reader(runner)
        for pem in [self.leaf, self.new_ca + self.old_ca]:
            with self.subTest(pem=pem[:24]):
                runner.reset_mock()
                self.public["demo-root.crt"] = pem
                self.make_seed()
                with self.assertRaisesRegex(config.KioskError, "one PEM CA"):
                    main.import_settings()
                self.assert_unmounted(runner)

    def test_invalid_chmeetings_switch_unmounts_before_refusal(self):
        self.public["kiosk.conf"] = self.serialized(lan(TDS_ALLOW_CHMEETINGS="2"))
        self.make_seed()
        runner = Mock(return_value=result())
        self.mock_reader(runner)
        with self.assertRaisesRegex(config.KioskError, "Kiosk switches must be 0 or 1"):
            main.import_settings()
        self.assert_unmounted(runner)

    def test_import_legacy_stick_defaults_to_allowed(self):
        config.save_settings(self.settings_file, self.previous | {"TDS_ALLOW_CHMEETINGS": "0"})
        legacy = {key: value for key, value in lan().items() if key != "TDS_ALLOW_CHMEETINGS"}
        self.public["kiosk.conf"] = self.serialized(legacy | {"TDS_CHMEETINGS_ORIGIN": "ignored-fixture"})
        self.make_seed()
        self.mock_reader(Mock(return_value=result()))
        with (patch.object(main.sys.stdin, "isatty", return_value=True),
              patch("builtins.input", return_value="y"),
              patch.object(main, "apply_import") as apply):
            main.import_settings()
        self.assertEqual(apply.call_args.args[1]["TDS_ALLOW_CHMEETINGS"], "1")
        self.assertNotIn("TDS_CHMEETINGS_ORIGIN", apply.call_args.args[1])
        self.assertIn("ChMeetings: allowed", self.output.getvalue())
        self.assertNotIn("ignored-fixture", self.output.getvalue())

    def test_declining_or_losing_console_unmounts_before_confirmation(self):
        self.make_seed()
        runner = Mock(return_value=result())
        self.mock_reader(runner)
        with (patch.object(main.sys.stdin, "isatty", return_value=True) as tty,
              patch("builtins.input", side_effect=["Y", EOFError()]) as confirm,
              patch.object(main, "apply_import") as apply):
            main.import_settings()
            self.assert_unmounted(runner)
            self.assertRegex(runner.call_args.args[-1], r"Settings import cancelled\.")
            runner.reset_mock()
            with self.assertRaisesRegex(config.KioskError, "interrupted"):
                main.import_settings()
            self.assert_unmounted(runner)
            runner.reset_mock()
            tty.return_value = False
            with self.assertRaisesRegex(config.KioskError, "from a console"):
                main.import_settings()
            self.assert_unmounted(runner)
            self.assertEqual(confirm.call_count, 2)
        apply.assert_not_called()
        self.assertEqual(self.anchor.read_text(), self.old_ca)

    def test_apply_replaces_trust_renders_pins_and_logs_only_fingerprints(self):
        self.make_seed()
        runner = Mock(return_value=result())
        self.mock_reader(runner)

        def confirm(_prompt):
            self.assert_unmounted(runner)
            self.assertEqual(self.anchor.read_text(), self.old_ca)
            return "y"

        with (patch.object(main.sys.stdin, "isatty", return_value=True),
              patch("builtins.input", side_effect=confirm),
              patch.object(main.os, "chown"),
              patch.object(main.pwd, "getpwnam", return_value=SimpleNamespace(pw_uid=1000, pw_gid=1000)),
              patch.object(main, "stop_browser"),
              patch.object(main, "restart_browser") as restart,
              patch.object(main, "nss") as nss,
              patch.object(main, "local_prefixes", return_value=[]),
              patch.object(main, "resolve", return_value=("192.0.2.25", "eno1"))):
            self.assertEqual(main.run(["import-settings"]), 0)
        restart.assert_called_once()
        self.assertEqual([c.args[0] for c in nss.call_args_list], ["snapshot", "trust"])
        self.assertFalse(list(self.state_dir.iterdir()))
        self.assertEqual(self.anchor.read_text(), self.new_ca)
        self.assertEqual(self.probe.read_text(), self.new_ca)
        self.assertFalse(self.pin.exists())
        imported = config.read_settings(self.settings_file)
        self.assertEqual(imported, self.previous | {"TDS_HOST_NAME": "replacement", "TDS_HOST_ADDRESS": "192.0.2.25",
                         "TDS_ALLOW_CHMEETINGS": "0", "TDS_PERSIST_PAIRING": "1"})
        self.assertIn("192.0.2.25\treplacement.local", self.hosts.read_text())
        self.assertIn("Pair the kiosk again", self.output.getvalue())
        self.assertIn("ChMeetings: blocked", self.output.getvalue())
        self.assertNotIn("https://chmeetings.com", config.policy(imported)["URLAllowlist"])
        event = runner.call_args.args[-1]
        self.assertRegex(event, main.IMPORT_EVENT)
        self.assertNotRegex(event, r"fixture|replacement|chmeetings")
        self.assertNotRegex(self.output.getvalue(), r"private-(grub|maintenance)-fixture")

    def test_mid_apply_failures_restore_files_nss_and_browser_and_leave_stick_unmounted(self):
        self.public["kiosk.conf"] = self.serialized(lan(TDS_HOST_NAME="replacement", TDS_ALLOW_CONSOLE_SWITCH="1"))
        self.make_seed()
        original_files = (self.anchor, self.probe, self.settings_file, self.pin, *config.rendered_paths())
        self.pin.chmod(0o600)
        before = {path: (path.read_bytes(), path.stat().st_mode) for path in original_files}
        for fail_at in ("system-trust", "nss-trust", "render", "interrupt", "restart", "reboot"):
            with self.subTest(fail_at=fail_at):
                nss_contents = [self.old_ca]
                system_trust = [self.old_ca]
                restarted = []

                def command(*args, **kwargs):
                    if args[0] == "update-ca-certificates":
                        system_trust[0] = self.anchor.read_text()
                        if fail_at == "system-trust" and system_trust[0] == self.new_ca:
                            raise OSError("trust refresh failed")
                    if args[0:3] == ("systemctl", "--no-block", "reboot") and fail_at == "reboot":
                        raise OSError("reboot failed")
                    return result()

                def nss(action, _backup):
                    if action == "trust":
                        nss_contents[0] = self.new_ca
                        if fail_at == "nss-trust":
                            raise OSError("trust failed")
                    if action == "restore":
                        nss_contents[0] = self.old_ca

                def restart():
                    restarted.append(self.probe.read_text())
                    if fail_at == "restart" and len(restarted) == 1:
                        raise OSError("restart failed")

                def render(candidate):
                    config.render_files(candidate)
                    if fail_at == "render":
                        raise RuntimeError("private fixture diagnostic")
                    if fail_at == "interrupt":
                        raise KeyboardInterrupt

                runner = Mock(side_effect=command)
                with contextlib.ExitStack() as scope:
                    # Keep the per-scenario command patch local.
                    scope.enter_context(patch.object(main, "cidata_partition",
                                        return_value=("/dev/sdz2", self.mountpoint.stat().st_dev)))
                    scope.enter_context(patch.object(main, "read_import_payload",
                                        side_effect=lambda: main.read_cidata(self.mountpoint)))
                    scope.enter_context(patch.object(main, "cmd", runner))
                    scope.enter_context(patch.object(main.sys.stdin, "isatty", return_value=True))
                    scope.enter_context(patch("builtins.input", return_value="y"))
                    scope.enter_context(patch.object(main.os, "chown"))
                    scope.enter_context(patch.object(main.pwd, "getpwnam",
                                        return_value=SimpleNamespace(pw_uid=1000, pw_gid=1000)))
                    scope.enter_context(patch.object(main, "stop_browser"))
                    scope.enter_context(patch.object(main, "nss", side_effect=nss))
                    scope.enter_context(patch.object(main, "restart_browser", side_effect=restart))
                    scope.enter_context(patch.object(main, "render_files", side_effect=render))
                    scope.enter_context(patch.object(main, "local_prefixes", return_value=[]))
                    scope.enter_context(patch.object(main, "resolve", return_value=("", "")))
                    failure = {"render": "previous settings were restored", "interrupt": "interrupted"}.get(fail_at)
                    assertion = (self.assertRaisesRegex(config.KioskError, failure) if failure
                                 else self.assertRaises(OSError))
                    with assertion:
                        main.import_settings()
                self.assert_unmounted(runner)
                self.assertEqual({path: (path.read_bytes(), path.stat().st_mode) for path in original_files}, before)
                self.assertEqual(restarted[-1], self.old_ca)
                self.assertEqual(nss_contents[0], self.old_ca)
                self.assertEqual(system_trust[0], self.old_ca)
                self.assertFalse(main.issue_path().exists())
                self.assertFalse(list(self.state_dir.iterdir()))
                self.assertIn("Settings import failed.", runner.call_args.args[-1])

    def test_failed_nss_rollback_keeps_all_recovery_files_and_reports_the_path(self):
        original_paths = (self.anchor, self.probe, self.settings_file, self.pin,
                          *config.rendered_paths(), main.issue_path())
        original = {str(path): (path.read_bytes(), stat.S_IMODE(path.stat().st_mode)) if path.exists() else None
                    for path in original_paths}
        diagnostic = "private fixture diagnostic"

        def nss(action, backup):
            self.assertEqual(stat.S_IMODE(backup.parent.stat().st_mode), 0o700)
            self.assertEqual(backup.parent.stat().st_uid, os.getuid())
            if action == "snapshot":
                (backup / "0").mkdir()
                (backup / "0/cert9.db").write_bytes(b"original NSS fixture")
            if action == "restore":
                raise OSError(diagnostic)

        stderr = io.StringIO()
        with (contextlib.redirect_stderr(stderr),
              patch.object(main.os, "geteuid", return_value=0),
              patch.object(main.sys, "argv", ["tds-kiosk", "import-settings"]),
              patch.object(main, "read_import_payload", return_value=self.public),
              patch.object(main.sys.stdin, "isatty", return_value=True),
              patch("builtins.input", return_value="y"),
              patch.object(main.os, "chown"),
              patch.object(main.pwd, "getpwnam", return_value=SimpleNamespace(pw_uid=1000, pw_gid=1000)),
              patch.object(main, "cmd") as runner, patch.object(main, "stop_browser"),
              patch.object(main, "restart_browser", side_effect=[OSError(diagnostic), None]) as restart,
              patch.object(main, "nss", side_effect=nss) as nss_mock,
              patch.object(main, "local_prefixes", return_value=[]),
              patch.object(main, "resolve", return_value=("", ""))):
            self.assertEqual(main.main(), 1)

        self.assertEqual(restart.call_count, 2)
        self.assertEqual([c.args[0] for c in nss_mock.call_args_list], ["snapshot", "trust", "restore"])
        backup, = self.state_dir.iterdir()
        self.assertIn(str(backup), stderr.getvalue())
        self.assertNotIn(diagnostic, stderr.getvalue())
        self.assertEqual((backup / "nss/0/cert9.db").read_bytes(), b"original NSS fixture")
        files = json.loads((backup / "files.json").read_text())
        self.assertEqual(files.keys(), original.keys())
        for path, snapshot in files.items():
            saved = backup / snapshot if snapshot is not None else None
            restored = (saved.read_bytes(), stat.S_IMODE(saved.stat().st_mode)) if saved is not None else None
            self.assertEqual(restored, original[path])
        self.assertRegex(runner.call_args.args[-1], main.IMPORT_EVENT)
        self.assertNotIn(str(backup), runner.call_args.args[-1])

    def test_import_can_replace_missing_or_invalid_current_root(self):
        for old_pem in (None, "invalid"):
            with self.subTest(old_pem=old_pem):
                if old_pem is None:
                    self.anchor.unlink()
                else:
                    self.anchor.write_text(old_pem)
                with (patch.object(main, "read_import_payload", return_value=self.public),
                      patch.object(main.sys.stdin, "isatty", return_value=True),
                      patch("builtins.input", return_value="y"),
                      patch.object(main, "cmd") as runner, patch.object(main, "apply_import") as apply):
                    main.import_settings()
                apply.assert_called_once()
                self.assertIn("Trusted root SHA-256\n  (unavailable)", self.output.getvalue())
                event = runner.call_args.args[-1]
                self.assertRegex(event, main.IMPORT_EVENT)
                self.assertNotIn("Current", event)

    def test_unchanged_name_preserves_pin_and_changed_console_flag_reboots(self):
        candidate = self.previous | {"TDS_ALLOW_CONSOLE_SWITCH": "1"}
        with (patch.object(main.os, "chown"),
              patch.object(main.pwd, "getpwnam", return_value=SimpleNamespace(pw_uid=1000, pw_gid=1000)),
              patch.object(main, "cmd") as runner,
              patch.object(main, "stop_browser"), patch.object(main, "restart_browser"),
              patch.object(main, "nss"), patch.object(main, "resolve") as resolve):
            main.apply_import(self.previous, candidate, self.new_ca, host_changed=False)
        self.assertEqual(config.read_settings(self.settings_file), candidate)
        self.assertEqual(self.pin.read_text(), "fixture 192.0.2.10\n")
        resolve.assert_not_called()
        runner.assert_any_call("systemctl", "--no-block", "reboot")

    def test_site_ca_recognition_and_exact_certificate_fingerprint(self):
        fingerprint, subject, site = config.certificate_info(self.new_ca)
        self.assertTrue(site)
        self.assertIn("CN=TDS Site CA 2020-01-01", subject)
        output = subprocess.check_output(["openssl", "x509", "-outform", "DER"], input=self.new_ca.encode())
        digest = hashlib.sha256(output).hexdigest()
        self.assertEqual(fingerprint, ":".join(re.findall("..", digest)).upper())
        self.assertFalse(config.certificate_info(self.old_ca)[2])
        self.assertFalse(config.certificate_info(self.make_cert(
            self.root, "TDS Site CA 2020-01-01", "CA:TRUE", "permitted;DNS:local"
        ))[2])

    def test_status_reports_site_root_and_handles_invalid_root(self):
        with (patch.object(main, "routes", return_value=[{"dev": "eno1"}]),
              patch.object(main, "cmd", return_value=result("[]")),
              patch.object(main, "succeeds", side_effect=lambda *args, **_: args[0] != "systemctl"),
              patch.object(main, "healthy", return_value=True)):
            self.anchor.write_text(self.new_ca)
            self.assertEqual(main.run(["status"]), 0)
            fingerprint, subject, _ = config.certificate_info(self.new_ca)
            self.assertIn(f"OK   Trusted root. SHA-256 {fingerprint}\n     Subject {subject}", self.output.getvalue())
            self.anchor.write_text(self.leaf)
            self.assertEqual(main.run(["status"]), 1)
            self.assertIn("FAIL Trusted root", self.output.getvalue())

    def test_maintenance_dispatches_import_and_set_host_explains_pairing(self):
        with (patch.object(main, "menu", side_effect=["import-settings", ""]) as menu,
              patch.object(main, "import_settings") as import_settings,
              patch("builtins.open", return_value=io.StringIO())):
            self.assertEqual(main.run([]), 0)
        self.assertIn("import-settings", dict(menu.call_args_list[0].args[1]))
        import_settings.assert_called_once()

        with patch.object(main, "refresh"), patch.object(main, "restart_browser") as restart:
            self.assertEqual(main.run(["set-host", "--lan", "replacement"]), 0)
            with self.assertRaisesRegex(config.KioskError, "lowercase host DNS label"):
                main.run(["set-host", "--lan", "Invalid.local"])
        restart.assert_called_once()
        self.assertEqual(config.read_settings(self.settings_file)["TDS_HOST_NAME"], "replacement")
        self.assertIn("Pair the kiosk again", self.output.getvalue())
        self.assertIn("Hosts using the same site CA need no certificate update.", self.output.getvalue())

    def test_nss_helper_restores_original_databases_and_refuses_wrong_certificate(self):
        home = self.root / "home"
        revision = self.root / "123"
        revision.mkdir()
        backup = self.root / "backup"
        backup.mkdir()
        dbs = config.nss_databases(home, revision.name)
        for db in dbs[:3]:
            db.mkdir(parents=True)
            (db / "cert9.db").write_bytes(b"original NSS fixture")

        def certutil(*args, **_kwargs):
            action = args[1]
            db = Path(args[args.index("-d") + 1].removeprefix("sql:"))
            verify = action == "-L"
            if action == "-A":
                (db / "cert9.db").write_bytes(b"changed NSS fixture")
            if verify:
                if "-a" not in args:
                    return result("TDS Demo Root                                C,,\n")
                changed = (db / "cert9.db").read_bytes() == b"changed NSS fixture"
                return result(self.new_ca if changed and db != dbs[3] else self.old_ca)
            return result()

        with (patch.object(config.pwd, "getpwuid",
                           return_value=SimpleNamespace(pw_name="kiosk", pw_dir=str(home))),
              patch.object(config, "Path", side_effect=lambda path: revision if path == "/snap/chromium/current"
                           else Path(path)), patch.object(config, "cmd", side_effect=certutil)):
            config.nss_action(["snapshot", str(backup)])
            self.anchor.write_text(self.new_ca)
            with self.assertRaisesRegex(config.KioskError, "did not load the new root"):
                config.nss_action(["trust", str(backup)])
            self.assertEqual((dbs[3] / "cert9.db").read_bytes(), b"changed NSS fixture")
            config.nss_action(["restore", str(backup)])
        self.assertEqual([(db / "cert9.db").read_bytes() for db in dbs[:3]], [b"original NSS fixture"] * 3)
        self.assertFalse(any(db.exists() for db in dbs[3:]))

    def test_nss_staging_failure_leaves_active_databases_and_snapshots_intact(self):
        backup = self.root / "nss"
        databases = [self.root / "home" / str(i) for i in range(2)]
        for i, db in enumerate(databases):
            saved = backup / str(i)
            saved.mkdir(parents=True)
            (saved / "cert9.db").write_bytes(b"original NSS fixture")
            db.mkdir(parents=True)
            (db / "cert9.db").write_bytes(b"active NSS fixture")

        copytree = config.shutil.copytree

        def stage(source, target, **kwargs):
            if source == backup / "1":
                raise OSError("fixture staging failure")
            return copytree(source, target, **kwargs)

        with (patch.object(config.shutil, "copytree", side_effect=stage),
              self.assertRaisesRegex(OSError, "fixture staging failure")):
            config.restore_nss_databases(databases, backup)

        self.assertEqual(list(sorted(databases[0].parent.iterdir())), databases)
        for i, db in enumerate(databases):
            self.assertEqual((db / "cert9.db").read_bytes(), b"active NSS fixture")
            self.assertEqual((backup / str(i) / "cert9.db").read_bytes(), b"original NSS fixture")

    def test_nss_startup_skips_matching_roots_with_correct_trust(self):
        home = self.root / "home"
        revision = self.root / "123"
        revision.mkdir()
        for db in config.nss_databases(home, revision.name):
            db.mkdir(parents=True)
            (db / "cert9.db").touch()

        def certutil(*args, **_kwargs):
            return result(self.old_ca if "-a" in args else "TDS Demo Root                                C,,\n")

        with (patch.object(config.pwd, "getpwuid",
                           return_value=SimpleNamespace(pw_name="kiosk", pw_dir=str(home))),
              patch.object(config, "Path", side_effect=lambda path: revision if path == "/snap/chromium/current"
                           else Path(path)), patch.object(config, "cmd", side_effect=certutil) as command):
            config.nss_action(["trust"])
        self.assertEqual(command.call_count, 12)
        self.assertTrue(all(args.args[1] == "-L" for args in command.call_args_list))

    def test_firstboot_confirms_after_network_and_retries_invalid_empty_seed_name(self):
        order = []
        answers = iter([(0, "Invalid.local"), (0, "replacement")])

        def confirm(*_args):
            order.append("confirm")
            return next(answers)

        with (patch.object(main, "CHOICE", self.root / "network-chosen"),
              patch.object(main, "menu", return_value="lan"),
              patch.object(main, "configure_link", side_effect=lambda *_: order.append("network")),
              patch.object(main, "wired_lan", return_value=True),
              patch.object(main, "message") as message,
              patch.object(main, "dialog", side_effect=confirm) as dialog):
            main.firstboot(lan(TDS_HOST_NAME=""))
        self.assertEqual(order, ["network", "confirm", "confirm"])
        self.assertEqual(dialog.call_args.args[-1], "")
        self.assertEqual(config.read_settings(self.settings_file)["TDS_HOST_NAME"], "replacement")
        message.assert_called_once()

    def test_hyperv_import_preserves_static_address_and_platform(self):
        previous = settings()
        config.save_settings(self.settings_file, previous)
        with (patch.object(main, "read_import_payload", return_value=self.public),
              patch.object(main.sys.stdin, "isatty", return_value=True),
              patch("builtins.input", return_value="y"), patch.object(main, "cmd"),
              patch.object(main, "apply_import") as apply):
            main.import_settings()
        candidate = apply.call_args.args[1]
        self.assertEqual(candidate["TDS_PLATFORM"], "hyperv")
        self.assertEqual(candidate["TDS_HOST_LINK"], "switch")
        self.assertEqual(candidate["TDS_HOST_ADDRESS"], previous["TDS_HOST_ADDRESS"])

    def test_logs_admit_only_import_outcomes_and_fingerprints(self):
        fingerprint = config.certificate_info(self.new_ca)[0]
        valid = f"Settings import applied. Proposed SHA-256 {fingerprint}."
        invalid = f"Settings import applied. Host name fixture\n{valid} private hash fixture"
        with patch.object(main, "cmd", return_value=result(f"{valid}\n{invalid}")) as journal:
            main.logs()
        self.assertEqual(self.output.getvalue(), valid + "\n")
        self.assertIn("_UID=0", journal.call_args.args)
