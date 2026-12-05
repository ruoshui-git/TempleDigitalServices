import contextlib
import io
import ipaddress
import json
import os
import signal
import stat
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock, call, patch
import xml.etree.ElementTree as ET

GUEST = Path(__file__).resolve().parents[1] / "guest"
sys.path.insert(0, str(GUEST / "usr/local/libexec"))

import tds_kiosk_browser as browser
import tds_kiosk_config as config
import tds_kiosk_main as main
import tds_kiosk_network as network
import tds_kiosk_shortcuts as shortcuts
import tds_kiosk_wifi as wifi


def settings(**overrides):
    return config.DEFAULTS | {
        "TDS_PLATFORM": "hyperv",
        "TDS_HOST_LINK": "switch",
        "TDS_HOST_ADDRESS": "192.0.2.10",
    } | overrides


def lan(**overrides):
    return settings(**({
        "TDS_PLATFORM": "hardware",
        "TDS_HOST_LINK": "lan",
        "TDS_HOST_NAME": "fixture",
        "TDS_HOST_ADDRESS": "",
    } | overrides))


def cable():
    return lan(TDS_HOST_LINK="cable", TDS_HOST_ADDRESS=config.CABLE_HOST)


def result(stdout="", code=0):
    return subprocess.CompletedProcess([], code, stdout, "")


@unittest.skipUnless(os.name == "posix", "virtual terminals use Linux console controls")
class QuietConsoleTests(unittest.TestCase):
    def setUp(self):
        root = Path(self.enterContext(tempfile.TemporaryDirectory()))
        self.printk = root / "printk"
        self.printk.write_text("7\n")
        self.console = root / "console"
        self.console.touch()
        self.process_stat = root / "stat"
        self.set_terminal(4, 1)
        self.enterContext(patch.multiple(main, PRINTK=self.printk, CONSOLE=self.console,
                                         PROCESS_STAT=self.process_stat))
        self.ioctl = self.enterContext(patch.object(main.fcntl, "ioctl", side_effect=self.redirect))
        self.redirected = False

    def set_terminal(self, major, minor):
        self.process_stat.write_text(f"5 (fixture) S 4 5 5 {os.makedev(major, minor)}\n")

    def redirect(self, target, operation):
        self.assertEqual(operation, main.termios.TIOCCONS)
        if isinstance(target, int):
            self.assertFalse(os.get_blocking(target))
            self.assertFalse(self.redirected)
            self.redirected = True
        else:
            self.assertEqual(Path(target.name), self.console)
            self.assertTrue(self.redirected)
            self.redirected = False

    def assert_restored(self):
        self.assertEqual(self.printk.read_text(), "7\n")
        self.assertFalse(self.redirected)
        self.assertEqual(self.ioctl.call_count, 2)

    def test_firstboot_menu_and_wifi_pause_console_and_restore_on_return(self):
        def screen(*_args, **_kwargs):
            self.assertEqual(self.printk.read_text(), "4\n")
            self.assertTrue(self.redirected)
            return 0

        with (patch.object(main, "CHOICE", self.console.parent / "network-chosen"),
              patch.object(main, "read_settings", return_value=lan()),
              patch.multiple(main, firstboot=screen, maintenance=screen, picker=screen)):
            for args in ([], ["firstboot"], ["wifi"]):
                with self.subTest(args=args):
                    self.ioctl.reset_mock()
                    self.assertEqual(main.run(args), 0)
                    self.assert_restored()

    def test_preserves_stricter_console_threshold(self):
        self.printk.write_text("3\n")

        def screen():
            self.assertEqual(self.printk.read_text(), "3\n")
            self.assertTrue(self.redirected)
            return "fixture result"

        self.assertEqual(main.quiet_console(screen), "fixture result")
        self.assertEqual(self.printk.read_text(), "3\n")
        self.assertFalse(self.redirected)

    def test_restores_on_failure_interrupt_and_sigterm(self):
        for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
            with self.subTest(sig=sig):
                self.ioctl.reset_mock()
                with self.assertRaises(KeyboardInterrupt):
                    main.quiet_console(signal.raise_signal, sig)
                self.assert_restored()
        self.ioctl.reset_mock()
        with self.assertRaises(OSError):
            main.quiet_console(Mock(side_effect=OSError("fixture screen failed")))
        self.assert_restored()

    def test_console_is_restored_before_a_retained_interrupt_reaches_the_caller(self):
        try:
            main.quiet_console(signal.raise_signal, signal.SIGTERM)
        except KeyboardInterrupt as error:
            retained = error
        self.assertIsNotNone(retained.__traceback__)
        self.assert_restored()

    def test_sigterm_after_ctrl_c_waits_for_the_console_restore(self):
        def interrupt_restore(target, operation):
            if not isinstance(target, int):
                signal.raise_signal(signal.SIGTERM)
            self.redirect(target, operation)

        self.ioctl.side_effect = interrupt_restore
        with self.assertRaises(KeyboardInterrupt):
            main.quiet_console(signal.raise_signal, signal.SIGINT)
        self.assert_restored()

    def test_signal_deferred_during_a_screen_failure_still_exits_130(self):
        def interrupt_restore(target, operation):
            if not isinstance(target, int):
                signal.raise_signal(signal.SIGTERM)
            self.redirect(target, operation)

        self.ioctl.side_effect = interrupt_restore
        with (patch.object(main, "maintenance", side_effect=OSError("fixture screen failed")),
              patch.object(main.os, "geteuid", return_value=0),
              patch.object(main.sys, "argv", ["tds-kiosk"]),
              contextlib.redirect_stderr(io.StringIO())):
            self.assertEqual(main.main(), 130)
        self.assert_restored()

    def test_only_the_first_signal_interrupts_before_cleanup(self):
        reached = []

        def screen():
            with self.assertRaises(KeyboardInterrupt):
                signal.raise_signal(signal.SIGINT)
            signal.raise_signal(signal.SIGTERM)
            reached.append(True)

        with self.assertRaises(KeyboardInterrupt):
            main.quiet_console(screen)
        self.assertEqual(reached, [True])
        self.assert_restored()

    def test_signal_during_printk_restore_is_raised_after_both_restores(self):
        printk = self.printk

        class SignalOnRestore:
            def read_text(self, **kwargs):
                return printk.read_text(**kwargs)

            def write_text(self, text, **kwargs):
                if text == "7\n":
                    signal.raise_signal(signal.SIGTERM)
                return printk.write_text(text, **kwargs)

        with patch.object(main, "PRINTK", SignalOnRestore()), self.assertRaises(KeyboardInterrupt):
            main.quiet_console(lambda: self.assertTrue(self.redirected))
        self.assert_restored()

    def test_denied_console_claim_preserves_previous_redirection_and_restores_printk(self):
        self.ioctl.side_effect = OSError("fixture console busy")
        with self.assertRaises(OSError):
            main.quiet_console(self.fail, "menu opened without a quiet console")
        self.assertEqual(self.printk.read_text(), "7\n")
        self.ioctl.assert_called_once()

    def test_sigterm_during_console_claim_restores_redirect_before_the_screen_opens(self):
        def interrupt_claim(target, operation):
            self.redirect(target, operation)
            if isinstance(target, int):
                signal.raise_signal(signal.SIGTERM)

        self.ioctl.side_effect = interrupt_claim
        with self.assertRaises(KeyboardInterrupt):
            main.quiet_console(self.fail, "menu opened after being interrupted")
        self.assert_restored()

    def test_sink_is_closed_when_closing_the_master_fails(self):
        opened = []
        real_openpty, real_close = main.pty.openpty, os.close

        def openpty():
            opened.extend(real_openpty())
            return tuple(opened)

        def close(fd):
            real_close(fd)
            if fd == opened[0]:
                raise OSError("fixture close failed")

        with (patch.object(main.pty, "openpty", openpty), patch.object(main.os, "close", close),
              self.assertRaises(OSError)):
            main.quiet_console(lambda: None)
        for fd in opened:
            with self.assertRaises(OSError):
                os.fstat(fd)
        self.assert_restored()

    def test_sigterm_while_restoring_handlers_exits_130(self):
        real_restore = main.restore_signal_handlers

        def restore(handlers):
            signal.raise_signal(signal.SIGTERM)
            real_restore(handlers)

        with (patch.object(main, "restore_signal_handlers", restore),
              patch.object(main, "maintenance", return_value=0),
              patch.object(main.os, "geteuid", return_value=0),
              patch.object(main.sys, "argv", ["tds-kiosk"])):
            self.assertEqual(main.main(), 130)
        self.assertNotIn(signal.SIGTERM, signal.sigpending())
        self.assert_restored()

    def test_signal_the_caller_blocked_stays_pending_for_the_caller(self):
        previous = signal.pthread_sigmask(signal.SIG_BLOCK, [signal.SIGTERM])
        try:
            signal.raise_signal(signal.SIGTERM)
            self.assertEqual(main.quiet_console(lambda: "fixture result"), "fixture result")
            self.assertIn(signal.SIGTERM, signal.sigpending())
            self.assert_restored()
        finally:
            signal.sigtimedwait([signal.SIGTERM], 0)
            signal.pthread_sigmask(signal.SIG_SETMASK, previous)

    def test_handlers_and_signal_mask_are_restored(self):
        before = {sig: signal.getsignal(sig) for sig in main.INTERRUPT_SIGNALS}
        mask = signal.pthread_sigmask(signal.SIG_BLOCK, [])
        main.quiet_console(lambda: None)
        with self.assertRaises(KeyboardInterrupt):
            main.quiet_console(signal.raise_signal, signal.SIGTERM)
        self.assertEqual({sig: signal.getsignal(sig) for sig in main.INTERRUPT_SIGNALS}, before)
        self.assertEqual(signal.pthread_sigmask(signal.SIG_BLOCK, []), mask)

    def test_noninteractive_and_remote_pty_skip_console_controls(self):
        screen = lambda: self.assertEqual(self.printk.read_text(), "7\n")
        self.set_terminal(0, 0)
        main.quiet_console(screen)
        self.set_terminal(136, 3)
        with patch.object(main, "cmd", return_value=result("TTY=pts/3\nType=tty\n")):
            main.quiet_console(screen)
        self.ioctl.assert_not_called()

    def test_sudo_pty_in_local_vt_session_uses_console_controls(self):
        self.set_terminal(136, 3)
        with patch.object(main, "cmd", return_value=result("TTY=tty1\nType=tty\n")):
            main.quiet_console(lambda: self.assertTrue(self.redirected))
        self.assert_restored()

class BatteryTests(unittest.TestCase):
    def test_multiple_batteries_and_missing_or_invalid_attributes(self):
        with tempfile.TemporaryDirectory() as root, contextlib.redirect_stdout(io.StringIO()) as output:
            root = Path(root)
            for name, kind, capacity, status in (
                ("AC", "Mains", "100", "Full"),
                ("BAT0", "Battery", "42", "Discharging"),
                ("BAT1", "Battery", "100", "Full"),
                ("BAT2", "Battery", "0", "Charging"),
                ("BAT3", "Battery", "73", "Not charging"),
                ("BAT4", "Battery", "101", None),
            ):
                supply = root / "class/power_supply" / name
                supply.mkdir(parents=True)
                (supply / "type").write_text(kind)
                (supply / "capacity").write_text(capacity)
                if status is not None:
                    (supply / "status").write_text(status)
            main.show_batteries(root)
        self.assertEqual(output.getvalue().splitlines(), [
            "INFO Battery BAT0: 42%, Discharging", "INFO Battery BAT1: 100%, Full",
            "INFO Battery BAT2: 0%, Charging", "INFO Battery BAT3: 73%, Not charging",
            "INFO Battery BAT4: Unknown capacity, Unknown status",
        ])

    def test_missing_power_supply_class_reports_no_battery(self):
        with tempfile.TemporaryDirectory() as root, contextlib.redirect_stdout(io.StringIO()) as output:
            main.show_batteries(Path(root))
        self.assertEqual(output.getvalue(), "INFO No battery\n")


class ConfigTests(unittest.TestCase):
    def test_defaults_and_round_trip(self):
        with tempfile.TemporaryDirectory() as root:
            path = Path(root) / "kiosk.conf"
            path.write_text("# fixture\nTDS_PLATFORM=hyperv\nTDS_HOST_LINK=switch\nTDS_HOST_ADDRESS=192.0.2.10\n")
            self.assertEqual(config.read_settings(path), settings())
            config.save_settings(path, lan(TDS_ALLOW_CHMEETINGS="0"))
            self.assertEqual(config.read_settings(path), lan(TDS_ALLOW_CHMEETINGS="0"))
            self.assertEqual(stat.S_IMODE(path.stat().st_mode), 0o644)

    def test_legacy_origin_is_ignored_and_dropped_on_save(self):
        with tempfile.TemporaryDirectory() as root:
            path = Path(root) / "kiosk.conf"
            path.write_text("TDS_PLATFORM=hyperv\nTDS_HOST_LINK=switch\nTDS_HOST_ADDRESS=192.0.2.10\n"
                            "TDS_CHMEETINGS_ORIGIN=https://example.invalid/form?ignored=1\n")
            self.assertEqual(config.read_settings(path), settings())
            with path.open("a") as stream:
                stream.write("TDS_ALLOW_CHMEETINGS=0\n")
            self.assertEqual(config.read_settings(path), settings(TDS_ALLOW_CHMEETINGS="0"))
            config.save_settings(path, config.read_settings(path))
            self.assertNotIn("TDS_CHMEETINGS_ORIGIN", path.read_text())

    def test_input_cannot_execute_and_unknown_or_duplicate_keys_fail(self):
        with tempfile.TemporaryDirectory() as root:
            path = Path(root) / "kiosk.conf"
            target = Path(root) / "substitution"
            config.save_settings(path, settings())
            valid = path.read_text()
            for line in ("TDS_WIFI_PASSWORD=sample", "TDS_SD_PORT=42", "export TDS_HOST_LINK=switch",
                         f"TDS_HOST_ADDRESS=$(touch {target})", "broken"):
                with self.subTest(line=line):
                    path.write_text(valid + line + "\n")
                    with self.assertRaises(config.KioskError):
                        config.read_settings(path)
            path.write_text(valid.replace("tds-kiosk", f"$(touch {target})"))
            with self.assertRaises(config.KioskError):
                config.read_settings(path)
            self.assertFalse(target.exists())

    def test_invalid_platform_link_names_addresses_ports_and_switches(self):
        cases = (
            {"TDS_PLATFORM": "hardware"}, {"TDS_HOST_LINK": "lan"}, {"TDS_HOST_NAME": "Upper"},
            {"TDS_HOST_ADDRESS": ""}, {"TDS_HOST_ADDRESS": "192.000.2.10"},
            {"TDS_HOST_ADDRESS": "127.0.0.1"}, {"TDS_HOST_ADDRESS": "224.0.0.1"},
            {"TDS_HOST_ADDRESS": "192.0.2.10/32"}, {"TDS_HOST_ADDRESS": "169.254.1.1"},
            {"TDS_HOST_ADDRESS": "256.0.0.1"}, {"TDS_KIOSK_HOSTNAME": "two.labels"},
            {"TDS_SD_PORT": "8112"}, {"TDS_SD_PORT": "65536"}, {"TDS_SD_PORT": "08111"},
            {"TDS_ALLOW_CONSOLE_SWITCH": "true"}, {"TDS_PERSIST_PAIRING": "2"},
            {"TDS_ALLOW_CHMEETINGS": ""}, {"TDS_ALLOW_CHMEETINGS": "yes"}, {"TDS_ALLOW_CHMEETINGS": "2"},
        )
        for case in cases:
            with self.subTest(case=case), self.assertRaises(config.KioskError):
                config.validate(settings(**case))
        with self.assertRaises(config.KioskError):
            config.validate(cable() | {"TDS_HOST_ADDRESS": "192.0.2.10"})

    def test_exact_switch_policy_with_chmeetings_enabled_and_disabled(self):
        expected = {
            "URLBlocklist": ["*"],
            "URLAllowlist": ["https://.192.0.2.10:8111", "https://.192.0.2.10:8112",
                             "https://chmeetings.com", config.CONNECTING_PAGE.as_uri()],
            "CookiesSessionOnlyForUrls": ["https://[*.]chmeetings.com"],
            "DefaultPopupsSetting": 2,
            "RestoreOnStartup": 5,
            "DeveloperToolsAvailability": 2,
            "DownloadRestrictions": 3,
            "AllowFileSelectionDialogs": False,
            "TranslateEnabled": False,
            "NewTabPageLocation": "https://192.0.2.10:8111/kiosk",
            "DefaultSearchProviderEnabled": False,
            "IncognitoModeAvailability": 2,
            "BackgroundModeEnabled": False,
            "BrowserSignin": 0,
            "PasswordManagerEnabled": False,
            "PrintingEnabled": False,
            "ExtensionInstallBlocklist": ["*"],
        }
        self.assertEqual(config.policy(settings()), expected)
        self.assertEqual(config.policy(settings(TDS_ALLOW_CHMEETINGS="0", TDS_PERSIST_PAIRING="1")),
                         expected | {"URLAllowlist": [url for url in expected["URLAllowlist"]
                                                      if url != "https://chmeetings.com"],
                                     "CookiesSessionOnlyForUrls": [],
                                     "IncognitoModeAvailability": 1})

    def test_lan_and_cable_use_exact_origins(self):
        self.assertEqual(config.policy(lan(TDS_HOST_ADDRESS="192.0.2.10"))["URLAllowlist"],
                         ["https://.fixture.local:8111", "https://.fixture.local:8112",
                          "https://chmeetings.com", config.CONNECTING_PAGE.as_uri()])
        self.assertEqual(config.policy(cable())["URLAllowlist"],
                         ["https://.192.168.137.1:8111", "https://.192.168.137.1:8112",
                          "https://chmeetings.com", config.CONNECTING_PAGE.as_uri()])

    def test_render_idempotent_and_tty_switch_opt_in(self):
        with tempfile.TemporaryDirectory() as root:
            etc = Path(root)
            conf = etc / "tds-kiosk"
            conf.mkdir()
            hosts = etc / "hosts"
            hosts.write_text("127.0.0.1 localhost\n")
            xorg = etc / "X11/xorg.conf.d/90-tds-kiosk.conf"
            page = etc / "tds-recovery/connecting.html"
            with patch.multiple(config, ETC=etc, CONFIG=conf, CONNECTING_PAGE=page):
                state = lan(TDS_HOST_ADDRESS="192.0.2.10")
                config.render_files(state)
                self.assertIn('Option "DontVTSwitch" "true"', xorg.read_text())
                self.assertEqual((conf / "browser.env").read_text(), "KIOSK_URL=https://fixture.local:8111/kiosk\n")
                policy_path = etc / "chromium-browser/policies/managed/tds-kiosk.json"
                self.assertEqual(json.loads(policy_path.read_text()), config.policy(state))
                self.assertEqual(list(page.parent.iterdir()), [page])
                self.assertEqual(stat.S_IMODE(page.stat().st_mode), 0o444)
                self.assertEqual(stat.S_IMODE(page.parent.stat().st_mode), 0o755)
                self.assertEqual(page.stat().st_uid, os.geteuid())
                contents = page.read_text(encoding="utf8")
                self.assertIn('lang="zh-CN"', contents)
                self.assertIn("正在连接服务台…", contents)
                self.assertIn('<p lang="en">Connecting to Service Desk…</p>', contents)
                self.assertNotIn("fixture.local", contents)
                allow = json.loads(policy_path.read_text())["URLAllowlist"]
                self.assertEqual([item for item in allow if item.startswith("file:")], [page.as_uri()])
                self.assertNotIn(page.parent.as_uri() + "/", allow)
                self.assertNotIn(page.with_name("other.html").as_uri(), allow)
                initial = hosts.read_bytes()
                config.render_files(state)
                self.assertEqual(hosts.read_bytes(), initial)
                config.render_files(lan(TDS_ALLOW_CONSOLE_SWITCH="1"))
                self.assertIn('Option "DontVTSwitch" "false"', xorg.read_text())
                self.assertEqual(hosts.read_text(), "127.0.0.1 localhost\n")
            with self.assertRaises(config.KioskError):
                config.hosts_entries(f"{config.BEGIN}\n", state)


class NetworkTests(unittest.TestCase):
    def test_lan_resolves_only_current_local_prefixes(self):
        prefixes = [("eno1", ipaddress.IPv4Network("192.0.2.0/24"))]
        for answer, expected in [
            (result("fixture.local\t192.0.2.10\n"), "192.0.2.10"),
            (result("other.local\t192.0.2.10\n"), ""),
            (result("fixture.local\t198.51.100.10\n"), ""),
            (result("fixture.local\t169.254.1.1\n"), ""),
            (result(code=1), ""),
        ]:
            with (self.subTest(answer=answer), patch.object(network, "cmd", return_value=answer) as run,
                  patch.object(network, "verify_lan_host", return_value=True) as verify):
                self.assertEqual(network.resolve(lan(), prefixes), (expected, "eno1") if expected else ("", ""))
                run.assert_called_once_with("avahi-resolve-host-name", "-4", "fixture.local", check=False, timeout=6)
                if expected:
                    verify.assert_called_once_with("fixture.local", expected, "eno1", 8111)
                    verify.return_value = False
                    self.assertEqual(network.resolve(lan(), prefixes), ("", ""))
        with patch.object(network, "cmd", side_effect=subprocess.TimeoutExpired("avahi", 6)):
            self.assertEqual(network.resolve(lan(), prefixes), ("", ""))

    def test_lan_proof_uses_only_demo_ca_and_binds_verified_address(self):
        with (patch.object(network.socket, "socket") as socket,
              patch.object(network.ssl, "SSLContext") as context,
              patch.object(network, "HTTPResponse") as response):
            transport = socket.return_value.__enter__.return_value
            tls = context.return_value
            response.return_value.__enter__.return_value.status = 200
            self.assertTrue(network.verify_lan_host("fixture.local", "192.0.2.10", "eno1", 8310))
            context.assert_called_once_with(network.ssl.PROTOCOL_TLS_CLIENT)
            tls.load_verify_locations.assert_called_once_with(cafile=network.CONFIG / "demo-root.crt")
            tls.load_default_certs.assert_not_called()
            transport.connect.assert_called_once_with(("192.0.2.10", 8310))
            transport.setsockopt.assert_called_once_with(network.socket.SOL_SOCKET, network.socket.SO_BINDTODEVICE, b"eno1\0")
            tls.wrap_socket.assert_called_once_with(transport, server_hostname="fixture.local")
            tls.wrap_socket.return_value.__enter__.return_value.sendall.assert_called_once_with(
                b"GET /up HTTP/1.1\r\nHost: fixture.local:8310\r\nConnection: close\r\n\r\n")
            response.return_value.__enter__.return_value.status = 302
            self.assertFalse(network.verify_lan_host("fixture.local", "192.0.2.10", "eno1", 8310))
            tls.wrap_socket.side_effect = network.ssl.SSLCertVerificationError()
            self.assertFalse(network.verify_lan_host("fixture.local", "192.0.2.10", "eno1", 8310))

    def test_failed_discovery_clears_the_hosts_mapping(self):
        with tempfile.TemporaryDirectory() as root:
            root = Path(root)
            run = root / "run" / "tds-kiosk"
            run.mkdir(parents=True)
            state = lan(TDS_HOST_ADDRESS="192.0.2.10")
            with (patch.multiple(main, RUN=run, PIN=root / "pin", SETTINGS=root / "kiosk.conf"),
                  patch.object(main, "local_prefixes", return_value=[]),
                  patch.object(main, "mdns_firewall", side_effect=config.KioskError("mDNS failed")),
                  patch.object(main, "resolve") as resolve,
                  patch.object(main, "render_files") as render,
                  patch.object(main, "succeeds") as agetty,
                  contextlib.redirect_stdout(io.StringIO())):
                with self.assertRaisesRegex(config.KioskError, "mDNS failed"):
                    main.refresh(state)
                resolve.assert_not_called()
                self.assertEqual(config.read_settings(root / "kiosk.conf")["TDS_HOST_ADDRESS"], "")
                render.assert_called_once_with(lan())
                agetty.assert_called_once_with("agetty", "--reload")
                self.assertIn("WARN", (root / "run/issue.d/90-tds-kiosk.issue").read_text())

    def test_lan_pin_blocks_mdns_and_next_lan_clears_pin(self):
        with tempfile.TemporaryDirectory() as root:
            root = Path(root)
            (root / "run/kiosk").mkdir(parents=True)
            with (patch.multiple(main, PIN=root / "pin", SETTINGS=root / "kiosk.conf", RUN=root / "run/kiosk"),
                  patch.object(main, "local_prefixes", return_value=[]), patch.object(main, "mdns_firewall"),
                  patch.object(main, "resolve", side_effect=[("192.0.2.10", "eno1"), ("192.0.2.21", "eno1")]) as resolve,
                  patch.object(main, "render_files"),
                  patch.object(main, "restart_browser") as restart, contextlib.redirect_stdout(io.StringIO()) as output):
                main.set_host(lan(), ["192.0.2.10"])
                active = config.read_settings(main.SETTINGS)
                self.assertTrue(main.pinned(active))
                self.assertEqual(config.origin(active), "https://fixture.local:8111")
                resolve.assert_called_once()
                self.assertEqual(resolve.call_args.args[2], "192.0.2.10")
                resolve.reset_mock()
                main.set_host(active, ["--lan", "next"])
                resolve.assert_called_once()
                self.assertFalse(main.PIN.exists())
                self.assertEqual(config.read_settings(main.SETTINGS)["TDS_HOST_ADDRESS"], "192.0.2.21")
                self.assertEqual(restart.call_count, 2)
                self.assertEqual(output.getvalue().count("Pair the kiosk again"), 2)

    def test_denied_set_host_has_no_effect(self):
        with patch.object(main, "configure_link") as configure, patch.object(main, "save_settings") as save:
            for state, args in [(lan(), ["--lan", "UPPER"]), (cable(), ["192.0.2.10"]),
                                (settings(), ["--cable"]), (lan(), ["--anything"])]:
                with self.subTest(args=args), self.assertRaises(config.KioskError):
                    main.set_host(state, args)
            configure.assert_not_called()
            save.assert_not_called()

    def test_mdns_removes_stale_rules_before_adding_current_subnet(self):
        old = ("Status: active\n[ 1] 5353/udp on eno1 ALLOW IN 192.0.2.0/24 # TDS mDNS local\n"
               "[ 3] 5353/udp on eno1 ALLOW IN 198.51.100.0/24 # TDS mDNS local\n")
        desired = {"5353/udp on eno1 ALLOW IN 203.0.113.0/24":
                   ("in", "on", "eno1", "from", "203.0.113.0/24", "to", "any", "port", "5353", "proto", "udp")}
        with patch.object(network, "cmd", return_value=result(old)) as run:
            network.reconcile_rules(network.MDNS_COMMENT, desired)
        self.assertEqual(run.call_args_list, [
            call("ufw", "status", "numbered"), call("ufw", "--force", "delete", "3"),
            call("ufw", "--force", "delete", "1"),
            call("ufw", "allow", *next(iter(desired.values())), "comment", network.MDNS_COMMENT)])
        with patch.object(network, "cmd", return_value=result("Status: inactive\n")):
            with self.assertRaises(config.KioskError):
                network.reconcile_rules(network.MDNS_COMMENT, {})

    def test_switch_and_cable_never_allow_inbound_mdns(self):
        for state in (settings(), cable()):
            with (self.subTest(state=state), tempfile.TemporaryDirectory() as root,
                  patch.object(main, "RUN", Path(root) / "run/tds-kiosk"),
                  patch.object(main, "local_prefixes") as prefixes,
                  patch.object(main, "mdns_firewall") as firewall, patch.object(main, "watchdog"),
                  patch.object(main, "render_files"), patch.object(main, "resolve") as resolve):
                main.refresh(state)
                prefixes.assert_not_called()
                firewall.assert_called_once_with([])
                resolve.assert_not_called()

    def test_reconnect_reconciles_saved_fallback_without_probe_or_journal_output(self):
        with (tempfile.TemporaryDirectory() as root, patch.object(network, "RUN", Path(root)),
              patch.object(network, "routes", return_value=[{"dev": "eno1", "prefsrc": config.CABLE_GUEST}]),
              patch.object(network, "saved_cable_iface", return_value="eno1"),
              patch.object(network, "ensure_cable_routes"), patch.object(network, "probe_cable") as probe,
              patch.object(network, "cmd") as run, patch.object(network, "succeeds"),
              contextlib.redirect_stdout(io.StringIO()) as output):
            path = Path(root) / "watchdog"
            path.write_text("2 1\n")
            network.watchdog(cable(), reconcile=True)
            probe.assert_not_called()
            self.assertEqual(path.read_text(), "2 1\n")
            self.assertEqual(output.getvalue(), "")
            run.assert_called_once_with("ip", "-4", "route", "delete", "default", "via", config.CABLE_HOST,
                                        "dev", "eno1", "metric", "100", check=False)
        for name in ("hostwatch", "watchdog"):
            unit = (GUEST / f"etc/systemd/system/tds-kiosk-{name}.service").read_text()
            self.assertIn("LogLevelMax=notice\nSyslogLevel=notice", unit)

    def test_mdns_uses_interface_and_local_prefix_and_removes_broad_stock_rules(self):
        with tempfile.TemporaryDirectory() as root:
            etc = Path(root)
            (etc / "ufw").mkdir()
            for filename in ("before.rules", "before6.rules"):
                (etc / "ufw" / filename).write_text(
                    "-A ufw-before-input -p udp --dport 5353 -j ACCEPT\n"
                    "-A ufw-before-input -p udp --dport 1900 -j ACCEPT\nCOMMIT\n")
            with (patch.object(network, "ETC", etc), patch.object(network, "cmd") as run,
                  patch.object(network, "reconcile_rules") as rules):
                network.mdns_firewall([("eno1", ipaddress.IPv4Network("192.0.2.0/24"))])
                self.assertEqual((etc / "ufw/before.rules").read_text(), "COMMIT\n")
                self.assertEqual((etc / "ufw/before6.rules").read_text(), "COMMIT\n")
                run.assert_called_once_with("ufw", "reload")
                rules.assert_called_once_with(network.MDNS_COMMENT, {
                    "5353/udp on eno1 ALLOW IN 192.0.2.0/24":
                    ("in", "on", "eno1", "from", "192.0.2.0/24", "to", "any", "port", "5353", "proto", "udp")})

    def test_watchdog_requires_three_consecutive_results_and_wifi(self):
        state = (0, False)
        for ok, expected in [
            (False, (-1, False)), (False, (-2, False)), (True, (1, False)),
            (False, (-1, False)), (False, (-2, False)), (False, (-3, True)),
            (True, (1, True)), (False, (-1, True)), (True, (1, True)), (True, (2, True)), (True, (3, False)),
        ]:
            state = network.update_watchdog(*state, ok, True)
            self.assertEqual(state, expected)
        self.assertEqual(network.update_watchdog(-2, False, False, False), (-3, False))
        self.assertEqual(network.update_watchdog(-3, True, False, False), (-3, False))

    def test_watchdog_bound_probe_and_only_eligible_wifi_can_trigger_backup(self):
        with tempfile.TemporaryDirectory() as root:
            run_dir = Path(root)
            marker = run_dir / "watchdog"
            marker.write_text("-2 0\n")
            for kind, expect in [("ethernet", "0"), ("wifi", "1")]:
                with self.subTest(kind=kind):
                    with (patch.object(network, "RUN", run_dir),
                          patch.object(network, "routes", side_effect=[
                              [{"dev": "eno1", "prefsrc": config.CABLE_GUEST}], [{"dev": "backup0"}]]),
                          patch.object(network, "devices", return_value=[("backup0", kind, "connected")]),
                          patch.object(network, "saved_cable_iface", return_value="eno1"),
                          patch.object(network, "ensure_cable_routes"),
                          patch.object(network, "probe_cable", return_value=False) as probe,
                          patch.object(network, "set_default_route") as default,
                          contextlib.redirect_stdout(io.StringIO()) as output):
                        network.watchdog(cable())
                        self.assertEqual(marker.read_text(), f"-3 {expect}\n")
                        probe.assert_called_once_with("eno1")
                        default.assert_called_once_with("eno1", True, expect == "1")
                        self.assertEqual("Wi-Fi backup selected." in output.getvalue(), expect == "1")

    @unittest.skipUnless(hasattr(network.socket, "SO_BINDTODEVICE"), "Cable probes require Linux")
    def test_tls_probe_binds_socket_to_cable_and_requires_trusted_tls(self):
        address = ("192.0.2.20", 443)
        with (patch.object(network.socket, "getaddrinfo", return_value=[
                (network.socket.AF_INET, network.socket.SOCK_STREAM, 6, "", address)
              ]) as resolve,
              patch.object(network.socket, "socket") as socket,
              patch.object(network.ssl, "create_default_context") as context):
            transport = socket.return_value.__enter__.return_value
            self.assertTrue(network.probe_cable("eno1"))
            resolve.assert_called_once_with("archive.ubuntu.com", 443, network.socket.AF_INET,
                                            network.socket.SOCK_STREAM)
            transport.setsockopt.assert_called_once_with(network.socket.SOL_SOCKET,
                                                         network.socket.SO_BINDTODEVICE, b"eno1\0")
            transport.connect.assert_called_once_with(address)
            wrap = context.return_value.wrap_socket
            wrap.assert_called_once_with(transport, server_hostname="archive.ubuntu.com")
            wrap.side_effect = network.ssl.SSLCertVerificationError()
            self.assertFalse(network.probe_cable("eno1"))

    def test_cable_profile_sets_fixed_addresses_and_restores_lan_on_exit(self):
        with tempfile.TemporaryDirectory() as root:
            etc = Path(root)
            conf = etc / "NetworkManager/conf.d"
            conf.mkdir(parents=True)
            with (patch.object(network, "ETC", etc), patch.object(network, "RUN", etc),
                  patch.object(network, "saved_cable_iface", side_effect=["", "", "eno1"]),
                  patch.object(network, "devices", return_value=[("eno2", "ethernet", "connected")]),
                  patch.object(network, "cmd") as cmd, patch.object(network, "ensure_cable_routes"),
                  patch.object(network, "clear_cable_routes") as clear, patch.object(network, "watchdog") as watchdog):
                network.configure_link("cable", "eno1")
                args = next(c.args for c in cmd.call_args_list if c.args[:3] == ("nmcli", "connection", "add"))
                self.assertIn("192.168.137.2/24", args)
                self.assertIn("192.168.137.1", args)
                self.assertIn("100", args)
                self.assertEqual(args[args.index("ipv4.never-default") + 1], "yes")
                watchdog.assert_called_once_with({"TDS_HOST_LINK": "cable"}, reconcile=True)
                path = conf / "90-tds-no-auto-wired.conf"
                self.assertIn("match-device=interface-name:=eno2", path.read_text())
                network.configure_link("lan")
                cmd.assert_any_call("nmcli", "connection", "delete", "id", network.CABLE_PROFILE)
                cmd.assert_any_call("nmcli", "-w", "5", "device", "connect", "eno1", check=False)
                self.assertFalse(path.exists())
                clear.assert_called_once_with()

    def test_cable_policy_routes_are_fail_closed_when_interface_down(self):
        with (patch.object(network, "routes", return_value=[]),
              patch.object(network, "cmd") as run, patch.object(network, "replace_rule") as rule):
            network.ensure_cable_routes("eno1")
            rule.assert_called_once_with("9137", "to", config.CABLE_HOST)
            self.assertIn(call("ip", "-4", "route", "replace", "unreachable", "default", "metric", "32767",
                               "table", network.CABLE_TABLE), run.call_args_list)
            self.assertIn(call("ip", "-4", "route", "del", "default", "metric", "100",
                               "table", network.CABLE_TABLE, check=False), run.call_args_list)

    def test_cable_selection_prefers_carrier_and_requires_choice_if_ambiguous(self):
        with (patch.object(network, "devices", return_value=[
                ("none", "ethernet", "unavailable"), ("eno1", "ethernet", "connected"),
                ("wlan0", "wifi", "connected")]), patch.object(main, "saved_cable_iface", return_value="")):
            self.assertEqual(main.select_cable(), "eno1")
        with (patch.object(main, "saved_cable_iface", return_value=""),
              patch.object(main, "cable_adapters", return_value=["eno1", "eno2"]),
              patch.object(main.os, "isatty", return_value=False), patch.object(main, "menu") as menu):
            with self.assertRaises(config.KioskError):
                main.select_cable()
            menu.assert_not_called()
            with patch.object(main.os, "isatty", return_value=True):
                menu.return_value = "eno2"
                self.assertEqual(main.select_cable(), "eno2")


class FrontDoorTests(unittest.TestCase):
    def test_wired_lan_skips_picker_and_persists_choice_once(self):
        with tempfile.TemporaryDirectory() as root:
            root = Path(root)
            with (patch.multiple(main, CHOICE=root / "chosen", PIN=root / "pin", SETTINGS=root / "kiosk.conf"),
                  patch.object(main, "menu", return_value="lan") as menu, patch.object(main, "configure_link"),
                  patch.object(main, "wired_lan", return_value=True), patch.object(main, "picker") as picker,
                  patch.object(main, "dialog", return_value=(0, "fixture")) as dialog):
                main.firstboot(lan())
                main.firstboot(lan())
                self.assertTrue(main.CHOICE.exists())
                self.assertEqual(config.read_settings(main.SETTINGS), lan())
                menu.assert_called_once()
                picker.assert_not_called()
                self.assertEqual(dialog.call_args.args[-1], "fixture")

    def test_cable_can_skip_backup_and_hyperv_bypasses_ui(self):
        with tempfile.TemporaryDirectory() as root:
            root = Path(root)
            with (patch.multiple(main, CHOICE=root / "chosen", PIN=root / "pin", SETTINGS=root / "kiosk.conf"),
                  patch.object(main, "menu", return_value="cable") as menu,
                  patch.object(main, "accept", return_value=False), patch.object(main, "picker") as picker,
                  patch.object(main, "select_cable", return_value="eno1"), patch.object(main, "configure_link") as link):
                main.firstboot(settings())
                menu.assert_not_called()
                main.firstboot(lan())
                link.assert_called_once_with("cable", "eno1")
                self.assertEqual(config.read_settings(main.SETTINGS), cable())
                picker.assert_not_called()

    def test_non_root_and_unknown_command_denied(self):
        with patch.object(main.os, "geteuid", return_value=1000), contextlib.redirect_stderr(io.StringIO()):
            self.assertEqual(main.main(), 1)
        with (patch.object(main, "read_settings", return_value=lan()),
              patch.object(main, "lock", return_value=contextlib.nullcontext())):
            with self.assertRaises(config.KioskError):
                main.run(["invalid"])

    def test_service_status_uses_trusted_https_and_returns_fail(self):
        with (patch.object(main, "routes", return_value=[{"dev": "eno1"}]),
              patch.object(main, "cmd", return_value=result(
                  '[{"ifname":"eno1","addr_info":[{"local":"192.0.2.15"}],"ssid":"fixture secret"}]')),
              patch.object(main, "succeeds", side_effect=lambda *args, **_: args[0] != "systemctl"),
              patch.object(main, "healthy", return_value=False) as health,
              contextlib.redirect_stdout(io.StringIO()) as output):
            self.assertEqual(main.status(settings()), 1)
        health.assert_called_once_with("https://192.0.2.10:8111")
        self.assertIn("FAIL Service Desk HTTPS", output.getvalue())
        self.assertIn("IPv4 eno1: 192.0.2.15", output.getvalue())
        self.assertNotIn("fixture secret", output.getvalue())

    def test_status_accepts_a_wired_hardware_guest_without_wifi(self):
        with (tempfile.TemporaryDirectory() as root,
              patch.object(main, "routes", return_value=[{"dev": "eno1"}]),
              patch.object(main, "TRUST_ANCHOR", Mock()),
              patch.object(main, "certificate_info", return_value=("AA:BB", "CN=Fixture root", False)),
              patch.object(main, "cmd", return_value=result("[]")),
              patch.object(main, "wired_lan", return_value=True),
              patch.object(main, "devices") as devices,
              patch.object(main, "succeeds", return_value=True),
              patch.object(main, "healthy", return_value=True),
              contextlib.redirect_stdout(io.StringIO()) as output):
            sysfs = Path(root)
            self.assertEqual(main.status(lan(), sysfs), 0)
            battery = sysfs / "class/power_supply/BAT0"
            battery.mkdir(parents=True)
            (battery / "type").write_text("Battery")
            (battery / "capacity").write_text("17")
            (battery / "status").write_text("Charging")
            self.assertEqual(main.status(lan(), sysfs), 0)
        devices.assert_not_called()
        self.assertIn("OK   Network link", output.getvalue())
        self.assertIn("WARN Trusted root", output.getvalue())
        self.assertIn("SHA-256 AA:BB", output.getvalue())
        self.assertIn("Subject CN=Fixture root", output.getvalue())
        self.assertIn("INFO No battery\n", output.getvalue())
        self.assertIn("INFO Battery BAT0: 17%, Charging\n", output.getvalue())

    def test_logs_include_current_state_changes_and_exclude_retired_service(self):
        with (patch.object(main, "cmd", return_value=result(
                f"Installing kiosk packages…\n{browser.CONNECTING}\n{browser.CONNECTED}\n"
                "veyon.service: Failed with result 'exit-code'.\n"
                "Wi-Fi SSID=fixture\nPrivate key data\n")) as run, contextlib.redirect_stdout(io.StringIO()) as output):
            main.logs()
        self.assertIn("Installing kiosk packages…", output.getvalue())
        self.assertIn(browser.CONNECTING, output.getvalue())
        self.assertIn(browser.CONNECTED, output.getvalue())
        self.assertNotIn("veyon", output.getvalue())
        self.assertNotIn("fixture", output.getvalue())
        self.assertNotIn("Private key", output.getvalue())
        self.assertFalse(any("veyon.service" in query.args for query in run.call_args_list))

    @unittest.skipUnless(os.name == "posix", "GRUB generator uses Bash")
    def test_grub_reuses_boot_device_kernel_initrd_and_text_flags(self):
        script = (GUEST / "etc/grub.d/41_tds_maintenance").read_text()
        # GRUB quoting: backslash escapes outside quotes and in double quotes, none in single quotes.
        quoted = r"""example="keep \" quiet  here" other='keep quiet \' bare=a\ quiet "\quiet" mid#hash"""
        with tempfile.TemporaryDirectory() as root:
            fixture = Path(root) / "grub-source"
            fixture.write_text("#!/bin/sh\ncat <<'EOF'\nmenuentry 'Ubuntu' {\n"
                               "    search --fs-uuid --set=root SAMPLE\n"
                               "    linux /vmlinuz-6.8 root=UUID=SAMPLE ro quiet loglevel=3 splash"
                               f" {quoted} systemd.show_status=no \"quiet\" sp\\lash 'loglevel=3' # don't print\n"
                               "    initrd /initrd.img-6.8\n}\nmenuentry 'Other' {\n}\nEOF\n")
            fixture.chmod(0o755)
            command = script.replace("/etc/grub.d/10_linux", str(fixture))
            rendered = subprocess.run(["bash", "-c", command], check=True, capture_output=True, text=True).stdout
            self.assertIn("TDS kiosk maintenance (text console)", rendered)
            self.assertIn("--unrestricted --id tds-kiosk-maintenance", rendered)
            self.assertIn("search --fs-uuid --set=root SAMPLE", rendered)
            self.assertIn(f"root=UUID=SAMPLE ro {quoted} systemd.unit=multi-user.target", rendered)
            self.assertIn("systemd.show_status=yes", rendered)
            self.assertNotIn("systemd.show_status=no", rendered)
            self.assertIn("systemd.show_status=yes console=tty1 # don't print\n", rendered)
            self.assertNotRegex(rendered.replace(quoted, ""), r"\b(?:quiet|splash|sp\\lash|loglevel)\b")
            self.assertIn("systemd.mask=lightdm.service", rendered)
            self.assertIn("initrd /initrd.img-6.8", rendered)
            self.assertNotIn("Other", rendered)
            for unbalanced in ('example="open quiet', "example='open quiet", "example=trailing\\"):
                with self.subTest(unbalanced=unbalanced):
                    fixture.write_text("#!/bin/sh\ncat <<'EOF'\nmenuentry 'Ubuntu' {\n"
                                       f"    linux /vmlinuz-6.8 root=UUID=SAMPLE ro {unbalanced}\n}}\nEOF\n")
                    self.assertNotEqual(subprocess.run(["bash", "-c", command], capture_output=True).returncode, 0)
            fixture.write_text("#!/bin/sh\nexit 0\n")
            self.assertNotEqual(subprocess.run(["bash", "-c", command], capture_output=True).returncode, 0)


class BrowserRecoveryTests(unittest.TestCase):
    origin = "https://fixture.local:8310"
    kiosk_url = f"{origin}/kiosk"

    def test_transition_asks_chromium_to_exit_cleanly_before_killing(self):
        for needs_kill in (False, True):
            with self.subTest(needs_kill=needs_kill):
                process = Mock()
                process.wait.side_effect = [subprocess.TimeoutExpired("chromium", 6), 0] if needs_kill else [0]
                browser.stop(process)
                process.send_signal.assert_called_once_with(browser.signal.SIGINT)
                expected_waits = [call(timeout=6), call()] if needs_kill else [call(timeout=6)]
                self.assertEqual(process.wait.call_args_list, expected_waits)
                self.assertEqual(process.kill.call_count, int(needs_kill))

    def test_terminating_the_supervisor_also_closes_chromium(self):
        process = Mock()
        process.poll.return_value = None
        process.wait.side_effect = [subprocess.TimeoutExpired("chromium", 3), 0]
        with (patch.object(browser, "healthy", side_effect=[True, SystemExit(0)]),
              patch.object(browser, "launch", return_value=process),
              contextlib.redirect_stdout(io.StringIO()), self.assertRaises(SystemExit)):
            browser.supervise(self.kiosk_url)
        process.send_signal.assert_called_once_with(browser.signal.SIGINT)

    def test_health_checks_exact_origin_path_status_and_ca(self):
        for reply, expected in ((result("200"), True), (result("204"), False),
                                (result("302"), False), (result("503"), False),
                                (result("200", code=60), False), (result("000", code=28), False)):
            with (self.subTest(reply=reply), patch.object(browser, "cmd", return_value=reply) as curl):
                self.assertEqual(browser.healthy(self.origin), expected)
                curl.assert_called_once_with(
                    "/usr/bin/curl", "--disable", "--silent", "--noproxy", "*",
                    "--proto", "=https", "--cacert", str(config.CONFIG / "demo-root.crt"),
                    "--capath", str(config.CONNECTING_PAGE.parent), "--max-time", "2",
                    "--output", "/dev/null", "--write-out", "%{http_code}",
                    "https://fixture.local:8310/up", check=False, timeout=3)
        with patch.object(browser, "cmd", side_effect=subprocess.TimeoutExpired("curl", 3)):
            self.assertFalse(browser.healthy(self.origin))

    def simulate(self, checks, process_lifetimes):
        processes = []
        for intervals in process_lifetimes:
            process = Mock()
            process.poll.side_effect = [None] * (intervals + 1) + [0]
            process.wait.side_effect = [subprocess.TimeoutExpired("chromium", 3)] * intervals + [0]
            processes.append(process)
        with (patch.object(browser, "healthy", side_effect=checks) as health,
              patch.object(browser, "launch", side_effect=processes) as launch,
              contextlib.redirect_stdout(io.StringIO()) as output):
            browser.supervise(self.kiosk_url)
        self.assertTrue(all(probe == call(self.origin) for probe in health.call_args_list))
        return (launch.call_args_list, [process.send_signal.call_count for process in processes],
                output.getvalue().splitlines())

    def test_healthy_start_and_single_failure_do_not_restart(self):
        self.assertEqual(self.simulate([True, True, False, True], [3]),
                         ([call(self.kiosk_url)], [0], [browser.CONNECTED]))

    def test_offline_start_retries_until_two_consecutive_successes(self):
        self.assertEqual(self.simulate([False, True, False, True, True], [4, 0]),
                         ([call(config.CONNECTING_PAGE.as_uri()), call(self.kiosk_url)], [1, 0],
                          [browser.CONNECTING, browser.CONNECTED]))

    def test_post_load_outage_switches_back_and_forth_once(self):
        self.assertEqual(self.simulate([True, False, False, False, True, True, True], [2, 3, 1]),
                         ([call(self.kiosk_url), call(config.CONNECTING_PAGE.as_uri()), call(self.kiosk_url)],
                          [1, 1, 0], [browser.CONNECTED, browser.CONNECTING, browser.CONNECTED]))

    def test_timed_out_probes_and_forced_browser_kills_meet_both_deadlines(self):
        for use_fallback in (False, True):
            with self.subTest(use_fallback=use_fallback):
                now = 0.0
                launches = []
                processes = []
                recovered = None

                def probe(*args, timeout, **kwargs):
                    nonlocal now, recovered
                    if not launches or recovered is not None:
                        return result("200")
                    now += timeout if use_fallback else float(args[args.index("--max-time") + 1])
                    if len(launches) == 2:
                        # The host starts answering immediately after this failed probe.
                        recovered = now
                    if use_fallback:
                        raise subprocess.TimeoutExpired("curl", timeout)
                    return result("000", code=28)

                def launch(url):
                    launches.append((url, now))
                    process = Mock()
                    process.poll.return_value = None

                    def wait(timeout=None):
                        nonlocal now
                        if len(launches) == 3 or timeout is None:
                            now += 0.25  # Process exit and reaping after SIGKILL.
                            process.poll.return_value = 0
                            return 0
                        now += timeout
                        raise subprocess.TimeoutExpired("chromium", timeout)

                    process.wait.side_effect = wait
                    processes.append(process)
                    return process

                with (patch.object(browser, "monotonic", side_effect=lambda: now),
                      patch.object(browser, "cmd", side_effect=probe),
                      patch.object(browser, "launch", side_effect=launch),
                      contextlib.redirect_stdout(io.StringIO())):
                    browser.supervise(self.kiosk_url)

                self.assertEqual([url for url, _ in launches],
                                 [self.kiosk_url, config.CONNECTING_PAGE.as_uri(), self.kiosk_url])
                self.assertLessEqual(launches[1][1] - launches[0][1], 15)
                self.assertLessEqual(launches[2][1] - recovered, 30)
                for process in processes[:2]:
                    process.send_signal.assert_called_once_with(browser.signal.SIGINT)
                    process.kill.assert_called_once()


class RetiredCleanupTests(unittest.TestCase):
    def test_reprovision_removes_legacy_artifacts_and_inbound_rules(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            config_dir = root / "etc/tds-kiosk"
            state = root / "state"
            runtime = root / "run"
            old_helper = root / "libexec/tds_kiosk_veyon.py"
            retired = [
                config_dir / "public/servicedesk/key", config_dir / "servicedesk-public.pem",
                config_dir / "veyon.sha256", config_dir / "cidata.sha256",
                state / "veyon.deb", state / "veyon-ready", state / "veyon.deb.part",
                runtime / "veyon-revoke", runtime / "veyon-interface", old_helper,
                root / "etc/veyon/config", root / "etc/systemd/system/veyon.service",
                root / "etc/systemd/system/veyon.service.d/tds-ready.conf",
                root / "etc/systemd/system/multi-user.target.wants/veyon.service",
                root / "etc/modules-load.d/90-tds-kiosk.conf", root / "etc/sysctl.d/90-tds-kiosk.conf",
            ]
            ca = config_dir / "demo-root.crt"
            for path in [*retired, ca]:
                path.parent.mkdir(parents=True, exist_ok=True)
                path.touch()
            status = ("Status: active\n"
                      "[ 1] 11100/tcp on eno1 ALLOW IN 192.0.2.15 # TDS Veyon Master\n"
                      "[ 2] 5353/udp on eno1 ALLOW IN 192.0.2.0/24 # TDS mDNS local\n"
                      "[ 3] 11100 (v6) ALLOW IN Anywhere (v6)\n"
                      "[ 4] 11100/tcp ALLOW OUT Anywhere (out)\n")
            with (patch.multiple(main, CONFIG=config_dir, STATE=state, RUN=runtime,
                                 __file__=str(old_helper.with_name("tds_kiosk_main.py"))),
                  patch.object(main.shutil, "which", return_value="/usr/sbin/ufw"),
                  patch.object(Path, "exists", autospec=True) as exists,
                  patch.object(main, "cmd", side_effect=[
                      result("masked"), result(), result(), result(status), result(), result(),
                      result("installed"), result(), result("config-files"), result(), result(), result(),
                  ]) as run):
                real_exists = os.path.exists
                exists.side_effect = lambda path: (
                    str(path) == "/proc/sys/net/netfilter/nf_conntrack_tcp_loose" or real_exists(path))
                main.cleanup_retired()
            self.assertTrue(all(not path.exists() for path in retired))
            self.assertTrue(ca.exists())
            invoked = [item.args for item in run.call_args_list]
            self.assertEqual([args for args in invoked if args[:3] == ("ufw", "--force", "delete")],
                             [("ufw", "--force", "delete", "3"), ("ufw", "--force", "delete", "1")])
            self.assertIn(("systemctl", "disable", "veyon.service"), invoked)
            self.assertIn(("systemctl", "mask", "--now", "veyon.service"), invoked)
            self.assertIn(("dpkg", "--purge", "veyon"), invoked)
            self.assertIn(("dpkg", "--purge", "conntrack"), invoked)
            self.assertIn(("sysctl", "--quiet", "--write", "net.netfilter.nf_conntrack_tcp_loose=1"), invoked)
            self.assertEqual(invoked[-1], ("systemctl", "daemon-reload"))

    def test_fresh_guest_has_no_retired_package_or_service_actions(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            with (patch.multiple(main, CONFIG=root / "config", STATE=root / "state", RUN=root / "run",
                                 __file__=str(root / "tds_kiosk_main.py")),
                  patch.object(main.shutil, "which", return_value=None),
                  patch.object(main, "cmd", side_effect=[result("not-found", code=1),
                                                         result(code=1), result("not-installed")]) as run):
                main.cleanup_retired()
            self.assertEqual([item.args[:2] for item in run.call_args_list],
                             [("systemctl", "show"), ("dpkg-query", "-W"), ("dpkg-query", "-W")])

    def test_purge_failure_leaves_veyon_disabled_and_masked_until_retry(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            config_dir = root / "etc/tds-kiosk"
            unit = root / "etc/systemd/system/veyon.service"
            enabled = unit.parent / "multi-user.target.wants" / unit.name
            ready = root / "state/veyon-ready"
            for path in (unit, enabled, ready):
                path.parent.mkdir(parents=True, exist_ok=True)
                path.touch()

            def run(*args, **kwargs):
                self.assertFalse(ready.exists())
                if args[:2] == ("systemctl", "show"):
                    return result("masked" if unit.is_symlink() else "loaded")
                if args[:2] == ("systemctl", "disable"):
                    enabled.unlink(missing_ok=True)
                if args[:2] == ("systemctl", "mask") and not unit.is_symlink():
                    unit.symlink_to("/dev/null")
                if args[:2] == ("dpkg-query", "-W") and args[-1] == "veyon":
                    return result("installed")
                if args == ("dpkg", "--purge", "veyon") and purge_fails:
                    raise subprocess.CalledProcessError(2, args)
                return result("not-installed")

            purge_fails = True
            with (patch.multiple(main, CONFIG=config_dir, STATE=ready.parent, RUN=root / "run",
                                 __file__=str(root / "tds_kiosk_main.py")),
                  patch.object(main.shutil, "which", return_value=None),
                  patch.object(main, "cmd", side_effect=run) as commands):
                with self.assertRaises(subprocess.CalledProcessError):
                    main.cleanup_retired()
                self.assertFalse(ready.exists())
                self.assertFalse(enabled.exists())
                self.assertEqual(os.readlink(unit), "/dev/null")
                purge_fails = False
                main.cleanup_retired()

            self.assertFalse(unit.is_symlink())
            self.assertFalse(unit.exists())
            self.assertEqual(commands.call_args_list.count(call("dpkg", "--purge", "veyon")), 2)

    def test_cleanup_removes_saved_rules_while_firewall_is_inactive(self):
        added = ("Added user rules (see 'ufw status' for running firewall):\n"
                 "ufw allow in on eno1 from 192.0.2.15 to any port 11100 proto tcp comment 'TDS Veyon Master'\n"
                 "ufw allow 11100/tcp\n"
                 "ufw deny out 25/tcp\n"
                 "ufw allow out 11100/tcp\n"
                 "ufw allow in on eno1 from 192.0.2.0/24 to any port 5353 proto udp comment 'TDS mDNS local'\n")
        with patch.object(main, "cmd", side_effect=[result("Status: inactive"), result(added),
                                                     result(), result()]) as run:
            main.remove_veyon_firewall_rules()
        self.assertEqual(run.call_args_list, [
            call("ufw", "status", "numbered"), call("ufw", "show", "added"),
            call("ufw", "--force", "delete", "allow", "in", "on", "eno1", "from", "192.0.2.15",
                 "to", "any", "port", "11100", "proto", "tcp"),
            call("ufw", "--force", "delete", "allow", "11100/tcp"),
        ])


class ProvisionFirewallTests(unittest.TestCase):
    @unittest.skipUnless(os.name == "posix", "The provisioner uses Bash")
    def test_fresh_provision_resets_and_upgrade_preserves_existing_rules_and_defaults(self):
        provision = (GUEST.parent / "provision.sh").read_text(encoding="utf-8")
        start = provision.index('if [[ ! -e $state/provisioned ]]; then\n    apt-get')
        end = provision.index("systemctl enable --now avahi-daemon.service", start)
        script = ('set -Eeuo pipefail\nstate=$1\npackages=(fixture-package)\n'
                  'apt-get() { :; }\nufw() { printf "%s\\n" "$*"; }\n' + provision[start:end])
        with tempfile.TemporaryDirectory() as directory:
            for previously_provisioned in (False, True):
                with self.subTest(previously_provisioned=previously_provisioned):
                    if previously_provisioned:
                        (Path(directory) / "provisioned").touch()
                    run = subprocess.run(["bash", "-c", script, "provision", directory],
                                         check=True, capture_output=True, text=True)
                    fresh_only = ["--force reset", "default allow outgoing", "default deny routed"]
                    self.assertEqual(run.stdout.splitlines(), (fresh_only if not previously_provisioned else [])
                                     + ["default deny incoming", "--force enable"])


@unittest.skipUnless(os.name == "posix", "The provisioner uses Bash")
class ProvisionPowerTests(unittest.TestCase):
    def test_upower_is_enabled_only_on_hardware_and_installed_on_legacy_retry(self):
        provision = (GUEST.parent / "provision.sh").read_text(encoding="utf-8")
        start = provision.index('if [[ $platform == hardware ]]; then\n    # The offline installer')
        end = provision.index('touch "$state/network-ready"', start)
        script = ('set -Eeuo pipefail\nplatform=$1\ninstalled=$2\n'
                  'dpkg-query() { [[ $installed == yes ]] && printf installed; }\n'
                  'apt-get() { printf "apt-get %s\n" "${*:3}"; }\n'
                  'systemctl() { printf "systemctl %s\n" "$*"; }\n' + provision[start:end])
        for platform, installed, expected in (
            ("hardware", "no", ["apt-get update", "apt-get -y --no-install-recommends install upower",
                                "systemctl enable --now upower.service"]),
            ("hardware", "yes", ["systemctl enable --now upower.service"]),
            ("hyperv", "no", []),
        ):
            with self.subTest(platform=platform, installed=installed):
                run = subprocess.run(["bash", "-c", script, "provision", platform, installed],
                                     check=True, capture_output=True, text=True)
                self.assertEqual(run.stdout.splitlines(), expected)


class WifiAndSnapTests(unittest.TestCase):
    @unittest.skipUnless(hasattr(os, "openpty"), "The picker needs a Unix terminal")
    def test_dialog_uses_a_nonseekable_controlling_terminal(self):
        master, slave = os.openpty()
        self.addCleanup(os.close, master)
        self.addCleanup(os.close, slave)

        def use_fixture_terminal(_path, *args, **kwargs):
            return open(os.ttyname(slave), *args, **kwargs)

        with (patch.object(wifi, "open", side_effect=use_fixture_terminal, create=True),
              patch.object(wifi.subprocess, "run", return_value=subprocess.CompletedProcess(
                  args=[], returncode=0, stderr="lan")) as run):
            self.assertEqual(wifi.dialog("--menu"), (0, "lan"))
            self.assertIs(run.call_args.kwargs["stdin"], run.call_args.kwargs["stdout"])

    def test_wifi_scan_handles_escape_characters_and_security(self):
        rows = wifi.scan_rows("A\\:B:80:WPA2 WPA3\nBack\\\\slash:50:--\n:10:WPA2\nignored\n")
        self.assertEqual(rows, {"A:B": ("80", "WPA2 WPA3"), "Back\\slash": ("50", "--")})
        self.assertEqual(wifi.security_mode("WPA2 WPA3"), "wpa-psk")
        self.assertEqual(wifi.security_mode("WPA3"), "sae")
        self.assertEqual(wifi.security_mode("--"), "open")
        self.assertIsNone(wifi.security_mode("WPA2 802.1X"))
        self.assertFalse(wifi.valid_password("wpa-psk", "short"))
        self.assertTrue(wifi.valid_password("wpa-psk", "A" * 64))
        self.assertFalse(wifi.valid_password("wpa-psk", "Z" * 64))
        self.assertFalse(wifi.valid_password("sae", "invalid\nnewline"))

    def test_no_adapter_offers_continue_and_retry(self):
        with patch.object(wifi, "devices", return_value=[]), patch.object(wifi, "menu", return_value="Continue") as menu:
            self.assertFalse(wifi.picker(allow_skip=True))
            self.assertIn(("Continue", "Continue without Wi-Fi"), menu.call_args.args[1])

    def test_open_network_does_not_ask_for_password(self):
        with (patch.object(wifi, "devices", return_value=[("wlan0", "wifi", "disconnected")]),
              patch.object(wifi, "cmd", return_value=result("Sample:50:--\n")),
              patch.object(wifi, "menu", return_value="0"),
              patch.object(wifi, "dialog") as dialog, patch.object(wifi, "message") as message,
              patch.object(wifi, "connect", return_value="") as connect):
            self.assertTrue(wifi.picker(allow_skip=True))
            dialog.assert_not_called()
            connect.assert_called_once_with("wlan0", "Sample", "open", "", False)
            message.assert_called_once_with("Wi-Fi connected.")

    def test_password_is_only_in_0600_profile_and_failed_attempt_is_removed(self):
        with tempfile.TemporaryDirectory() as root:
            etc = Path(root)
            directory = etc / "NetworkManager/system-connections"
            directory.mkdir(parents=True)
            password = "fictional\\ test password"
            for success in (False, True):
                def nmcli(*args, **_):
                    self.assertNotIn(password, " ".join(args))
                    if args[1:3] == ("connection", "load"):
                        profile = Path(args[-1])
                        self.assertEqual(stat.S_IMODE(profile.stat().st_mode), 0o600)
                        self.assertIn(r"psk=fictional\\\stest\spassword", profile.read_text())
                        self.assertIn("ssid=65;58;66;", profile.read_text())
                    if args[1:3] == ("-w", "35") and not success:
                        return result(code=3)
                    if "GENERAL.REASON" in args:
                        return result("7 (Secrets were required)\n")
                    return result()

                with self.subTest(success=success), patch.multiple(wifi, ETC=etc, cmd=nmcli):
                    message = wifi.connect("wlan0", "A:B", "wpa-psk", password, True)
                    self.assertNotIn(password, message)
                    self.assertEqual(bool(message), not success)
                    self.assertEqual(len(list(directory.iterdir())), int(success))

    def test_bundled_snaps_are_acknowledged_before_install(self):
        with tempfile.TemporaryDirectory() as root, patch.object(main, "STATE", Path(root)):
            bundle = Path(root) / "snaps"
            bundle.mkdir()
            for name in ("chromium_1", "core22_2"):
                (bundle / f"{name}.snap").touch()
                (bundle / f"{name}.assert").touch()
            with patch.object(main, "cmd") as cmd, patch.object(main, "succeeds", return_value=True):
                main.install_snaps()
                self.assertEqual(cmd.call_args_list, [
                    call("snap", "ack", str(bundle / "chromium_1.assert")),
                    call("snap", "ack", str(bundle / "core22_2.assert")),
                    call("snap", "install", "--transaction=all-snaps", str(bundle / "chromium_1.snap"),
                         str(bundle / "core22_2.snap"), timeout=1800)])
            with patch.object(main, "cmd", side_effect=subprocess.CalledProcessError(1, "snap ack")) as cmd:
                with self.assertRaises(subprocess.CalledProcessError):
                    main.install_snaps()
                cmd.assert_called_once_with("snap", "ack", str(bundle / "chromium_1.assert"))
            (bundle / "core22_2.assert").unlink()
            with patch.object(main, "cmd") as cmd, self.assertRaises(config.KioskError):
                main.install_snaps()
                cmd.assert_not_called()

    def test_snap_store_used_only_without_bundle(self):
        with tempfile.TemporaryDirectory() as root, patch.object(main, "STATE", Path(root)):
            with patch.object(main, "succeeds", return_value=False), patch.object(main, "cmd") as cmd:
                main.install_snaps()
                cmd.assert_called_once_with("snap", "install", "chromium", "--channel=latest/stable", timeout=1800)



class ShortcutTests(unittest.TestCase):
    def test_provisioned_xfce_grabs_only_the_swallowed_shortcuts(self):
        blocked = """
            Ctrl+t Ctrl+n Ctrl+Shift+n Ctrl+Shift+t Ctrl+h Ctrl+j Ctrl+d Ctrl+Shift+d
            Ctrl+u Ctrl+o Ctrl+s Ctrl+p Ctrl+Shift+p Ctrl+Shift+a Ctrl+Shift+b
            Ctrl+Shift+m Ctrl+Shift+o Ctrl+Shift+Delete Ctrl+Shift+i Ctrl+Shift+j
            Ctrl+Shift+c F1 F10 F12 Shift+F10 Menu Alt+Left Alt+Right Alt+Home Alt+f Alt+e
        """.split()
        kept = [f"Ctrl+{i}" for i in range(1, 10)] + """
            Ctrl+Tab Ctrl+Shift+Tab Ctrl+Page_Up Ctrl+Page_Down Ctrl+w Ctrl+Shift+w
            Ctrl+F4 F5 Ctrl+r Ctrl+Shift+r Ctrl+plus Ctrl+equal Ctrl+minus Ctrl+0
            Ctrl+Wheel_Up Ctrl+Wheel_Down Ctrl+f Ctrl+g Ctrl+a Ctrl+c Ctrl+v Ctrl+x Ctrl+z Ctrl+y Ctrl+Shift+z
        """.split()

        def accelerator(combo):
            *modifiers, key = combo.split("+")
            return "".join(f"<{'Primary' if mod == 'Ctrl' else mod}>" for mod in modifiers) + key

        with tempfile.TemporaryDirectory() as root:
            session = (GUEST.parent / "provision.sh").read_text().split(
                "cat >/usr/local/libexec/tds-kiosk-session <<'EOF'\n", 1)[1].split("\nEOF", 1)[0]
            render = "/usr/bin/python3 -B -E -s /usr/local/libexec/tds_kiosk_shortcuts.py"
            self.assertLess(session.index(render), session.index("xfsettingsd --replace"))
            self.assertLess(session.index(render), session.index("xfwm4 --compositor"))
            script = GUEST / "usr/local/libexec/tds_kiosk_shortcuts.py"
            subprocess.run([sys.executable, "-B", str(script)], env={**os.environ, "HOME": root}, check=True)
            channel = ET.parse(Path(root) / ".config" / shortcuts.CHANNEL).getroot()
            self.assertEqual(channel.attrib, {"name": "xfce4-keyboard-shortcuts", "version": "1.0"})
            providers = {}
            for provider in channel:
                self.assertEqual([child.get("name") for child in provider], ["custom"])
                custom = provider.find("./property[@name='custom']")
                override = custom.find("./property[@name='override']")
                self.assertEqual(override.attrib, {"name": "override", "type": "bool", "value": "true"})
                bindings = [child for child in custom if child is not override]
                self.assertTrue(all(binding.get("type") == "string" for binding in bindings))
                providers[provider.get("name")] = [(binding.get("name"), binding.get("value")) for binding in bindings]
            self.assertCountEqual(providers.pop("commands"),
                                  [(accelerator(combo), "/usr/bin/true") for combo in blocked])
            self.assertEqual(providers, {"xfwm4": []})
            grabbed = {binding.get("name") for binding in channel.findall("./property/property/property")}
            self.assertTrue(grabbed.isdisjoint(map(accelerator, kept)))

if __name__ == "__main__":
    unittest.main()
