"""Supervise Chromium without giving the browser a health-check or debug listener."""

import os
import signal
import subprocess
from pathlib import Path
from time import monotonic

from tds_kiosk_config import CONFIG, CONNECTING_PAGE, cmd


INTERVAL = 2
FAILURES = 2
SUCCESSES = 2
CONNECTING = "Showing the Service Desk connecting screen."
CONNECTED = "Opening Service Desk."


def healthy(service_desk_origin):
    try:
        status = cmd(
            "/usr/bin/curl", "--disable", "--silent", "--noproxy", "*",
            "--proto", "=https", "--cacert", str(CONFIG / "demo-root.crt"),
            # Replace curl's default system CA directory with the root-owned
            # directory containing only the connecting page.
            "--capath", str(CONNECTING_PAGE.parent), "--max-time", "2",
            "--output", "/dev/null", "--write-out", "%{http_code}",
            f"{service_desk_origin}/up", check=False, timeout=3,
        )
        return status.returncode == 0 and status.stdout == "200"
    except (OSError, subprocess.TimeoutExpired):
        return False


def launch(url):
    profile = Path.home() / "snap/chromium/common/tds-profile"
    return subprocess.Popen([
        "/snap/bin/chromium", "--kiosk", "--no-first-run", "--noerrdialogs",
        "--hide-crash-restore-bubble", "--password-store=basic",
        f"--user-data-dir={profile}", url,
    ], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def stop(browser):
    # SIGINT takes Chromium's normal exit path, which saves profile state.
    browser.send_signal(signal.SIGINT)
    try:
        browser.wait(timeout=6)
    except subprocess.TimeoutExpired:
        browser.kill()
        browser.wait()


def exit_on_terminate(_signal, _frame):
    raise SystemExit(0)


def supervise(kiosk_url):
    service_desk_origin = kiosk_url.removesuffix("/kiosk")
    next_probe = monotonic() + INTERVAL
    online = healthy(service_desk_origin)
    browser = launch(kiosk_url if online else CONNECTING_PAGE.as_uri())
    print(CONNECTED if online else CONNECTING, flush=True)
    streak = 0
    try:
        while browser.poll() is None:
            try:
                browser.wait(timeout=max(0, next_probe - monotonic()))
            except subprocess.TimeoutExpired:
                pass
            else:
                break

            # Measure from probe start so a timeout does not add another full wait.
            # Two 3-second fallback timeouts, a 2-second interval and a 6-second
            # clean exit leave about a second for killing Chromium and launching.
            next_probe = monotonic() + INTERVAL
            up = healthy(service_desk_origin)
            streak = streak + 1 if up != online else 0
            if streak >= (FAILURES if online else SUCCESSES):
                stop(browser)
                online = up
                streak = 0
                browser = launch(kiosk_url if online else CONNECTING_PAGE.as_uri())
                next_probe = monotonic() + INTERVAL
                print(CONNECTED if online else CONNECTING, flush=True)
    finally:
        if browser.poll() is None:
            stop(browser)


if __name__ == "__main__":
    signal.signal(signal.SIGTERM, exit_on_terminate)
    supervise(os.environ["KIOSK_URL"])
