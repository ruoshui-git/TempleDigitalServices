# Research 1.3 — Veyon, Linux kiosk, Hyper-V, networking

> Historical research. Veyon and top-level external forms were retired by D-026.

_Delegate: codex_ws4 / gpt-6.2-sol (high). Task `delegate-task:df3a0b89`. Received 2026-12-01. Condensed by root. Guest-side items are untested._

## Recommendations
- **Kiosk OS:** Xubuntu 24.04.5 Minimal on **X11** (Xfce 4.18). Xubuntu flavor support ends **April 2027**, so it suits a POC. For a longer deployment, Debian 13 + Xfce/X11 (native Chromium .deb) is the better base.
- **Veyon 4.11.6** (2026-11-27) on both ends:
  - Windows: `veyon-4.11.6.0-win64-setup.exe`, Master selected.
  - Guest: `apt install ./veyon_4.11.6.0-ubuntu.24.04_amd64.deb` with the published SHA-256 verified. The PPA lags at 4.11.0.
  - Wayland support is experimental (PipeWire portal), so stay on X11.
- **VM:** Hyper-V Gen 2, Secure Boot template "Microsoft UEFI Certificate Authority", **2 vCPU, 2 GiB fixed RAM**, 25–32 GiB dynamic VHDX. Use basic VMConnect, not Enhanced Session or xrdp.
  - Provisioning: interactive install from the pinned ISO, then an **idempotent post-install script**.
  - Checkpoints: after the base OS, and after kiosk validation. Export a known-good VM.
  - Subiquity autoinstall (NoCloud `CIDATA` ISO) is optional for repeat builds.

## Veyon configuration
- **Key-file authentication:**
  - Create a `servicedesk` key pair on the Master.
  - Restrict the private key to a Windows group of authorized operators.
  - Import only the public key on the guest: `veyon-cli authkeys import servicedesk/public ./servicedesk-public.pem`.
  - Add the guest IP under Locations & computers.
- **Features:** Remote view, Remote control, Lock screens. "Open website" may open another window.
- **Return to app:** a predefined **Run program → `/usr/local/bin/kiosk-return`**, a root-owned script that restarts `kiosk-browser.service` as the kiosk user. This is a reset that can discard an unfinished form.
- **Ports:**
  - Guest inbound TCP 11100 is allowed only from the Master/Default Switch IP.
  - 11200/11300 stay loopback-only.
  - 11400 (demo broadcast) stays closed.

## Kiosk lockdown (X11/Xfce)
- LightDM autologin `kiosk` (no sudo), with a separate maintenance account:
  ```ini
  [Seat:*]
  autologin-user=kiosk
  autologin-user-timeout=0
  autologin-session=xubuntu
  allow-guest=false
  ```
- `kiosk-browser.service` (systemd user unit, `Restart=always`, `RestartSec=2`) runs:
  `/snap/bin/chromium --kiosk --noerrdialogs --hide-crash-restore-bubble "$KIOSK_URL"`
  with a dedicated profile. Test incognito against the form's cookie behaviour.
- Chromium snap policies go in `/etc/chromium-browser/policies/managed/`. Check `snap connections chromium` for `etc-chromium-browser-policies`. If snap policy loading fails, fall back to the Google Chrome .deb with `/etc/opt/chrome/policies/managed/`. Verify at `chrome://policy`.
  ```json
  {"URLBlocklist":["*"],"URLAllowlist":["<app origin>","https://.app.chmeetings.com/"],
   "DeveloperToolsAvailability":2,"DownloadRestrictions":3,"IncognitoModeAvailability":2,"BackgroundModeEnabled":false}
  ```
- Session hardening:
  - Remove Xfce bindings: Ctrl+Alt+T, Alt+F2, Alt+Tab, Alt+F4, logout.
  - Hide panels and the desktop; disable the screen locker and DPMS (`xset s off; xset -dpms`).
  - Xorg `ServerFlags`: `DontVTSwitch`, `DontZap`.
- Honest limits remain: browser and OS dialogs, site pop-ups, accessibility shortcuts, physical reboot or boot media, and X11 trusting same-session processes. URL policies don't block JavaScript fetches.

## ChMeetings return flow
- Prefer the ChMeetings **embed** (Form options → Share → Embed) inside a Service Desk page with a persistent **Return** button.
- Discover the required hosts with DevTools Network (Preserve log) on a maintenance browser.
- If embedding fails, use top-level navigation plus the Veyon reset action and a local idle watchdog.

## Networking
- Host addresses: **Default Switch `<DEFAULT_SWITCH_GATEWAY>`**, **Wi-Fi `<HOST_WIFI_IP>`** (Private). Both can change.
- **App served natively on Windows** (simplest):
  - Bind to those interfaces.
  - The VM uses the Default Switch gateway IP; phones use the Wi-Fi IP.
  - Two inbound firewall rules, scoped by interface and source CIDR (`<DEFAULT_SWITCH_SUBNET>` and `<WIFI_SUBNET>`).
- **App served from WSL NAT:**
  - Needs `netsh interface portproxy` per Windows IP to the current WSL IP, refreshed whenever the WSL IP changes, with the same firewall scopes.
  - Mirrored mode is an alternative, but it changes WSL networking for every workload.
- **Sizing:** the host had about 2.5 GiB free. Close memory-heavy apps or lower the WSL cap before starting the VM.
