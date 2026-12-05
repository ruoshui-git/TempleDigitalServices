# Physical kiosk install contract v1.6 (frozen 2026-12-03; amended by D-024, D-025, D-026, D-027, D-028, D-029, D-030)

This contract fixes the interfaces shared by the M10 slices: the USB stick, the guest settings, the network modes, the first-boot screens, the maintenance tools and the Windows host side. Requirements are KI-1 to KI-10 in [MASTER_REQUIREMENTS](../MASTER_REQUIREMENTS.md). Decisions are D-022 and D-023. Changing anything here needs root approval and a decision entry.

The existing Hyper-V path ([KIOSK_SETUP](../../KIOSK_SETUP.md)) keeps working. It becomes host link `switch` on platform `hyperv`.

## 1. USB stick (KI-1)

Built on Windows by `tools/windows/New-KioskUsb.ps1`.

- **Target:** `-DiskNumber <n>` for a real stick, or `-VhdPath <file.vhdx>` for VM testing.
  - A real target must have bus type USB, must not be the boot or system disk, and must hold no mounted Windows volume the script did not create.
  - Show the model, size and number, then ask for confirmation. Support `-WhatIf`.
- **Layout:** GPT with two FAT32 partitions.
  - **P1, label `TDSINSTALL`:** the pinned Ubuntu 24.04 live-server amd64 ISO's files.
    - Only the GRUB configuration may change.
    - The ISO is pinned in `infra/kiosk/assets.lock.json` and verified against Canonical's signed checksums before copying.
  - **P2, label `CIDATA`:**
    - `user-data` and `meta-data` (Subiquity autoinstall).
    - A `tds/` payload: `kiosk.conf`, `demo-root.crt`, `servicedesk-public.pem`, `veyon.deb`, `manifest.sha256`.
    - Optional `tds/snaps/` with signed `.snap` and `.assert` pairs.
    - Optional `tds/debs/` with pinned, hash-verified packages that the offline install needs.
- **GRUB menu:**
  - **Entry 0, the default:** "Boot from this computer's disk" leaves the stick and boots the next device after a 10-second timeout. A stick left in after install never reinstalls.
  - **Entry 1:** "Install TDS kiosk – ERASES this computer's disk" passes `autoinstall`. Choosing it is the only confirmation.
  - The stock installer entries may follow.
- **Offline install:** the install writes the target disk without internet access. Everything needed before the first-boot network screen comes from the ISO or `tds/debs/`.
- **Settings only:** `-SettingsOnly` rewrites P2 and leaves P1 untouched.
- **What the stick may hold:** public material, the maintenance SHA-512 crypt hash and the `kiosk.conf` values.
  - Never a Wi-Fi password, the Veyon private key or a plaintext password.
  - The stick is still private.
- **Install disk:** the largest internal non-USB disk, wiped.
  - The install refuses if it finds no such disk.
  - The install refuses if it finds more than one candidate of the same size.

## 2. Guest settings: `/etc/tds-kiosk/kiosk.conf` (KI-2)

Shell `KEY=value`, `root:root` `0644`. This is the single source for guest rendering. The guest renders `browser.env`, the Chromium policy, the Veyon UFW rule and the managed `/etc/hosts` block from it with one renderer (`tds-kiosk render`). PowerShell writes `kiosk.conf` and no longer renders the policy.

| Key | Values | Notes |
| --- | --- | --- |
| `TDS_PLATFORM` | `hyperv`, `hardware` | Selects packages (§6). |
| `TDS_HOST_LINK` | `switch`, `lan`, `cable` | `switch` is the existing Default Switch path. |
| `TDS_HOST_NAME` | DNS label, lowercase | Required for `lan`. The host is `<name>.local`. |
| `TDS_HOST_ADDRESS` | canonical IPv4 | Required for `switch`. Fixed `192.168.137.1` for `cable`. For `lan`, the last resolved address (may be empty). |
| `TDS_SD_PORT`, `TDS_MOCK_PORT` | `8111`, `8112` | Defaults. |
| `TDS_PERSIST_PAIRING` | `0`, `1` | As `-PersistPairing` today. |
| `TDS_CHMEETINGS_ORIGIN` | exact HTTPS origin or empty | Same validation as today (D-021). |
| `TDS_ALLOW_CONSOLE_SWITCH` | `0` (default), `1` | §5. |
| `TDS_KIOSK_HOSTNAME` | DNS label, default `tds-kiosk` | Advertised as `<label>.local`. |

The Service Desk and mock origins depend on the host link:

| Host link | Service Desk origin | Mock origin |
| --- | --- | --- |
| `switch` | `https://<TDS_HOST_ADDRESS>:8111` | `https://<TDS_HOST_ADDRESS>:8112` |
| `cable` | `https://192.168.137.1:8111` | `https://192.168.137.1:8112` |
| `lan` | `https://<TDS_HOST_NAME>.local:8111` | `https://<TDS_HOST_NAME>.local:8112` |

- **Chromium allowlist:** exactly those two origins, plus the ChMeetings filter when it is configured.
- **Changing the host link or origin** changes the browser cookie, so the kiosk must be paired again. `tds-kiosk set-host` says so.

## 3. Network modes (KI-3, KI-4)

The hardware platform uses NetworkManager (netplan renderer `NetworkManager`).

- **`lan`:**
  - The kiosk uses Wi-Fi or a wired LAN with DHCP.
  - `tds-kiosk-hostwatch` resolves `<TDS_HOST_NAME>.local` over mDNS (avahi) at boot, on every network change and every 60 s.
  - On a change it updates the managed `/etc/hosts` block (`# BEGIN TDS HOST` … `# END TDS HOST`), `TDS_HOST_ADDRESS` and the Veyon UFW rule.
  - Chromium resolves the name through `/etc/hosts`.
  - UFW allows the mDNS replies needed for resolution from the local subnet only.
- **`cable`:**
  - The wired NIC gets a fixed `192.168.137.2/24`, with gateway and DNS `192.168.137.1` and route metric 100. The host subnet is always on-link over the cable.
  - Wi-Fi is optional, uses DHCP and route metric 600.
  - **Internet watchdog:** checks internet reachability through the cable every 30 s.
    - After 3 consecutive failures, it removes the cable default route while Wi-Fi is connected.
    - After 3 consecutive successes, it restores the route. It probes through the cable while the route is removed.
    - It logs only state changes.
  - Service Desk and Veyon never use Wi-Fi in this mode.
- **Veyon firewall (all modes):** UFW allows TCP 11100 only from the current host address, commented `TDS Veyon Master`, and nothing else inbound.
  - If `lan` cannot resolve the host, there is no Veyon allowance.
  - In that case, `tds-kiosk status` and the console login banner show a warning.
- **Kiosk name:** the kiosk advertises `<TDS_KIOSK_HOSTNAME>.local` over avahi.
- **SSH** stays masked.

## 4. First-boot screens (KI-5)

These run once on tty1 of the installed system before provisioning. They use a keyboard-only text UI (whiptail or equivalent).

1. **Host link:** "Local network: find the host by name" or "Direct cable to the host". The default comes from `kiosk.conf`. The choice is written back to `kiosk.conf`.
2. **Network:**
   - `lan` requires a working connection: the Wi-Fi picker, or an already-connected wired LAN.
   - `cable` offers "Add Wi-Fi as an internet backup?", which can be skipped.
3. Provisioning then runs unattended and shows its progress on tty1.

The **Wi-Fi picker** is the same code as `tds-kiosk wifi`:
- It lists scanned networks with signal strength and security.
- The user picks one and types only the password, which is hidden. An open network asks for nothing.
- It connects and reports success or the failure reason.
- After a failure, the user can retry the password, choose another network or rescan.
- It also offers "Hidden network…" (type the name) and "Rescan".
- With no Wi-Fi adapter, it says so and offers retry, or "continue without Wi-Fi" where the mode allows it.
- Passwords are stored only in NetworkManager's root-only connection files. They are never logged or echoed.

## 5. Maintenance (KI-6, KI-7)

- **Boot menu:** GRUB keeps its visible menu (5 s). It gains the entry "TDS kiosk maintenance (text console)", which boots `multi-user.target` with no kiosk session. The normal entry stays the default.
- **`tds-kiosk` command:** `/usr/local/sbin/tds-kiosk`, root-only (via `sudo` from `tds-maint`). Without arguments it opens a menu. It has these subcommands:
  - `status`: network, Wi-Fi, host-name resolution, host reachability, Service Desk HTTPS health with a trusted certificate, Veyon service and key, UFW rule, browser unit and watchdog state. It prints OK, WARN or FAIL with a hint per line, and exits nonzero on any FAIL.
  - `wifi`: the picker from §4.
  - `set-host`, in three forms:
    - `--lan <name>` or `--cable` changes the host link.
    - `<ipv4>` is a manual fallback that pins `TDS_HOST_ADDRESS` and turns off name resolution until the next `--lan`.
    - It re-renders, restarts the browser and warns that the kiosk must be paired again.
  - `restart-browser`: same effect as `kiosk-return`.
  - `logs`: recent provisioning, browser, Veyon, hostwatch and watchdog journal entries.
  - `exit`: reboot into the kiosk.
- **Output safety:** `tds-kiosk` never prints secrets.
- **Console switching:** with `TDS_ALLOW_CONSOLE_SWITCH=1`, X allows Ctrl+Alt+F-key switching to a getty. With `0`, the default, `DontVTSwitch` stays on as today.

## 6. Platform packages and power (KI-8)

- **`hardware`:**
  - Installs `linux-generic-hwe-24.04`, `linux-firmware`, NetworkManager, wpasupplicant, avahi with mDNS name resolution, and the TUI dependencies.
  - Installs no Hyper-V–only packages.
  - Uses the generic X video drivers.
- **`hyperv`:** keeps today's package set.
- **Power (both platforms):** logind ignores lid, suspend and hibernate keys on battery, on AC and when docked. `sleep`, `suspend`, `hibernate` and `hybrid-sleep` targets are masked. Screen blanking stays off.
- **Chromium:** installed from `tds/snaps/` when the bundle is present. `snap ack` runs on every assertion before install. Otherwise it comes from the Snap Store as today.

## 7. Windows host (KI-9)

- **Cable adapter:** the demo learns an adapter kind `KioskCable`.
  - An operator designates it once by InterfaceAlias. The alias is stored in the private data root, never in the repo.
  - Its expected address is `192.168.137.1/24`.
  - The firewall rule follows D-023.
- **Cable setup:** `tools/windows/Set-KioskCable.ps1 -Adapter <alias> [-ShareInternetFrom <alias>] [-Remove]`, with `-WhatIf`.
  - It sets a static `192.168.137.1/24` on the cable adapter, or enables Windows Internet Connection Sharing from the named adapter.
  - `-Remove` reverts its changes.
  - `Start-Demo.ps1` warns when a cable is configured but the address is missing, or when sharing was requested but is off.
- **Certificate:** the demo's server certificate also covers `<computername>.local` (lowercase) and, when a cable is configured, `192.168.137.1`.
- **Veyon registration:** `Install-VeyonMaster.ps1 -RegisterKiosk -KioskAddress` accepts a canonical IPv4 or `<label>.local`.
- **Stick settings:** `New-KioskUsb.ps1` derives the host name from the computer name. It accepts `-HostLink lan|cable`, `-HostName`, `-PersistPairing`, `-ChMeetingsOrigin`, `-AllowConsoleSwitch` and `-SnapBundle <dir>`, and takes its inputs from the same private data root as `New-KioskVM.ps1`.

## 8. Unchanged invariants (KI-10)

- The kiosk account is locked and unprivileged.
- Chromium policy denies DevTools, downloads, file dialogs, extensions and any origin outside the allowlist.
- Veyon uses key-file authentication only, with the private key on the Windows host.
- SSH is off.
- Logs never contain passwords, tokens or personal data.
- Nothing host-specific is committed (D-012).

## 9. Amendments v1.1 (D-024, from review M10R)

These override the earlier sections where they differ.

1. **Install disk (§1, M10R-01).**
   - **Candidates:** every disk that is not the stick's own disk, not USB, not removable, not read-only and at least 16 GiB. Hot-pluggable internal disks count.
   - **Exactly one candidate:** the install refuses unless there is exactly one, and lists what it found. It never chooses by size.
   - **Stable identity:** the target is recorded by a stable identifier (WWN or serial, with model and size). The storage step re-verifies that identity immediately before partitioning and aborts on any mismatch.
2. **Stick write (§1, M10R-02).** Before clearing the disk or formatting a partition, the builder holds exclusive access to the confirmed disk and every volume on it, including volumes reachable only by GUID path. It aborts if any volume can't be locked or dismounted.
3. **Boot menu password (§1, §5, M10R-03).**
   - **Restricted by default:** the installed GRUB has a superuser with a PBKDF2 password. Editing entries, the GRUB console and every entry not marked `--unrestricted` need that password.
   - **No password needed** for the normal kiosk entry and "TDS kiosk maintenance (text console)", which still requires the `tds-maint` login.
   - **Recovery entries are disabled.**
   - **The hash:** the stick carries only the PBKDF2 hash, from the private kiosk directory, never the password. The owner may reuse the maintenance password.
   - **Firmware:** the runbook tells the owner to set a firmware password and turn off external boot after installation.
4. **Verified host address (§3, M10R-04, M10R-05).**
   - **Verification:** in `lan`, a resolved candidate becomes `TDS_HOST_ADDRESS` only after an HTTPS request to `https://<TDS_HOST_NAME>.local:8111/up`, connected to that candidate address, succeeds against the demo CA alone.
   - **Interface binding:** the Veyon allowance is bound to the interface where the candidate was verified.
   - **On change or loss of the host address:** the old allowance is removed first. Then established TCP 11100 flows from the old address are dropped (conntrack). Then the new allowance is added.
   - **Failure order:** a failure in mDNS firewall reconciliation must not prevent revoking Veyon.
5. **Cable default route (§3, M10R-08).**
   - **One owner:** the watchdog owns the main-table cable default route. NetworkManager link events trigger a watchdog reconcile from its saved state, so a reconnect never restores the cable route during fallback.
   - **Quiet logging:** routine watchdog and hostwatch runs add no journal lines; only state changes are logged.
6. **Veyon package retry (M10R-09).** On `hardware`, a missing or corrupt staged Veyon package is restaged from the CIDATA payload when the stick is present and its manifest verifies. Otherwise provisioning stops with a message naming the remedy.
7. **Status and logs (§5, M10R-10).**
   - `tds-kiosk status` prints the kiosk's IPv4 address on each interface.
   - `tds-kiosk logs` includes the provisioner's own messages and Veyon service failure lines, filtered so they never show passwords, keys or Wi-Fi details.
8. **Packages (§6).** Both platforms also install `avahi-daemon`, `curl`, `iputils-ping` and `conntrack`. The `hyperv` path otherwise keeps today's package set.
9. **Windows demo default (§7, M10R-06, M10R-07).**
   - **Without `-KioskHostLink`:** the demo keeps the pre-M10 Default Switch precedence for the launcher and the mock-form origin, even when a cable is configured.
   - **Adapter checks:** cable setup and removal re-resolve the adapter by its recorded GUID and exact alias under the lifecycle lock, and revalidate it, immediately before each change.
10. **Boot menu text (§1).** Menu entries use plain ASCII, for example "Install TDS kiosk - ERASES this computer's disk".

## 10. Amendments v1.2 (D-025, from re-review M10R2)

1. **Disk identity (§9.1).**
   - **Storage match:** the storage configuration matches the target by its serial number or WWN in addition to its path. A candidate with neither is refused.
   - **Accepted residual:** the identity is re-checked in the installer's resolver step, not inside curtin's own write path. A disk swapped in the seconds between them remains a documented limitation.
2. **USB formatting (§9.2).**
   - **Accepted:** the builder may release its lock on the newly created target partition immediately before `Format-Volume`, provided that:
     - it formats that partition by volume GUID, without `-Force`;
     - it holds the locks on every other volume on the disk;
     - it holds the disk-level checks from §9.2 until `Clear-Disk` completes.
   - **Why:** the residual risk is limited to the stick's own new partition.
   - **`-SettingsOnly`:** the same handoff applies to the existing `CIDATA` partition of a confirmed USB stick. The builder formats that partition by volume GUID, holds every other volume's lock, and re-checks the stick's identity and layout before the handoff.
3. **Boot menu hash (§9.3).**
   - **Placement:** the GRUB PBKDF2 hash travels as a manifest-verified CIDATA payload file, never inside `user-data`.
   - **Password rules:** the builder accepts only printable ASCII boot-menu passwords of 8–64 characters.
   - **Replacing the key:** the builder offers an explicit replace option for `grub.key`.
4. **Veyon revocation (§9.4).** The kiosk disables conntrack loose TCP pickup (`net.netfilter.nf_conntrack_tcp_loose=0`), so a revoked established Veyon flow cannot be re-admitted after its conntrack entry is deleted.

## 11. Amendments v1.3 (D-026, Veyon retired)

These override every earlier section where they differ, including §9.4, §9.6 and §10.4.

1. **No Veyon anywhere.** Neither platform installs, stages, configures or checks Veyon. Gone: the `veyon.deb` and `servicedesk-public.pem` payload files, the asset lock entries, the key import, the service, the UFW TCP 11100 rule and its interface binding, the conntrack flush, `nf_conntrack_tcp_loose`, the `conntrack` package, the restage step, and the Veyon lines in `status` and `logs`.
2. **Firewall (§3).** UFW denies all inbound traffic on both platforms. The only exception is the existing `lan` mDNS reply allowance from the local subnet.
3. **Host discovery stays (§3, §9.4).** `lan` keeps hostwatch, the HTTPS `/up` proof against the demo CA and the managed `/etc/hosts` block; they now feed only the browser. A lost or changed host address updates `/etc/hosts` and `TDS_HOST_ADDRESS` as before. When `lan` cannot resolve the host, `status` and the login banner warn that Service Desk is unreachable.
4. **Connecting screen (KI-11).**
   - **Behavior:** the kiosk never stays on a Chromium network error page. When the browser starts, and whenever Service Desk becomes unreachable and then answers again, the visitor sees either Service Desk or a local connecting screen that retries on its own, within 30 s of the host answering.
   - **Screen:** a static local page, root-owned and read-only to the kiosk account, in zh-CN with English underneath (`正在连接服务台…` / `Connecting to Service Desk…`), using the design-system colors and the kiosk's large type. It shows no addresses, names or diagnostics.
   - **Policy:** the Chromium allowlist gains only that exact local page; no other `file:` URL, directory listing or scheme is allowed. The page reaches only the Service Desk origin's `/up`, then replaces itself with the kiosk URL.
   - **Mechanism:** the renderer produces it from `kiosk.conf` like the other browser files. Chromium's own error-page auto-reload may be relied on only if the VM test shows it recovers within the 30 s bound with the policy applied.
   - **Clarification (root, 2026-12-04, from the M11 contract issue):** a `file:` page can't read the status of a cross-origin `/up`, so the reachability check may instead be a native guest probe that switches Chromium between the connecting page and the kiosk URL. The probe runs unprivileged, requests only `<Service Desk origin>/up`, trusts the demo CA alone and treats only HTTP 200 as up. It adds no listener, DevTools or remote debugging, CORS or Service Desk change. It never restarts Chromium while the host is healthy. The connecting page launches within 15 s of the host going silent, including probe timeouts and browser shutdown, and Service Desk returns within 30 s of the host answering. The page sits alone in a dedicated root-owned, kiosk-read-only directory, because Chromium matches `file:` allowlist entries by prefix.
   - **Accepted limitation:** a pairing cookie issued seconds before an outage may be lost when the browser restarts; staff issue a new code.
5. **Windows host (§7).** `Install-VeyonMaster.ps1`, Veyon key generation and the `-RegisterKiosk` path are removed. `New-KioskUsb.ps1` and `New-KioskVM.ps1` need no Veyon key or package. The cable, certificate and ICS behavior is unchanged.
6. **Invariants (§8).** Drop the Veyon bullet. The kiosk listens on no TCP port reachable from the network. The systemd-resolved DNS stub on loopback (`127.0.0.53`, `127.0.0.54`) is allowed (M11R-04).
7. **Existing installs.** Re-running provisioning, or a fresh install, removes Veyon packages, keys, units and the 11100 rule left by an earlier version. The owner's `TDS-Kiosk` VM is not touched by agents.

## 12. Amendments v1.4 (D-027, portable host trust)

These override every earlier section where they differ. Requirements are KI-12 and KI-13; the Service Desk side is CONTRACTS v1.6.

1. **Site CA (Windows, KI-12).**
   - **Create once:** `tools/windows/New-SiteCA.ps1 -BackupPath <file.pfx>` creates the authority and writes only the backup. It refuses a path inside the repository or an existing file, and supports `-WhatIf`.
   - **Authority:** ECDSA P-256, self-signed, 10-year validity, subject `CN=TDS Site CA <yyyy-mm-dd>, O=Temple Digital Services demo`. Basic constraints: CA, path length 1 so Caddy can add its intermediate. Key usage: certificate signing and CRL signing, critical. Name constraints, non-critical for client compatibility: permitted DNS `local` and `localhost`; permitted IPv4 `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16` and `127.0.0.0/8`.
   - **Backup:** PKCS#12 holding the certificate and key, encrypted with AES-256 and PBKDF2-SHA256. The owner types the password, 12 or more characters, twice at a hidden prompt. It never appears on the command line, in logs, in history or in the private data root.
   - **Import:** `Install-Runtime.ps1 -SiteCA <file.pfx>` prompts for the password. It installs the certificate and key as the runtime's Caddy local authority root, removes the old intermediate so Caddy issues a new one under the site root, keeps the existing private ACL checks, and trusts the root in `CurrentUser\Root`. It removes from `CurrentUser\Root` only the root it replaced, matched by thumbprint: the per-host root on a first import, or the previous site root on `-ReplaceSiteCA` (v1.4.1, D-028, M12R-05). Re-importing the same authority is a no-op, and importing a different site authority over an existing one requires `-ReplaceSiteCA`. Without `-SiteCA`, an existing runtime keeps its current authority.
   - **Recognition:** a runtime uses a site CA when its root matches the subject prefix and name constraints above. `New-KioskUsb.ps1` refuses a runtime without one and names the two commands to run. `New-KioskVM.ps1` warns and continues, because Hyper-V tests may still use a per-host authority.
   - **Server certificate:** the Service Desk leaf is still minted at each start, valid up to 7 days, now under the site root. Its subject alternative names stay the same, and all of them must satisfy the name constraints. Start fails with a clear message otherwise.
2. **Stick (§1, §7).** The stick's `demo-root.crt` is the site CA certificate. `-HostName` still defaults to this computer's lowercase name.
3. **First boot (§4, KI-5).** On `hardware` with `lan`, after the network step, an input box shows the stick's host name, prefilled. Staff confirm it or type another lowercase DNS label, validated as in §2. With no name on the stick, the box starts empty. `cable` does not ask.
4. **Moving to another host.** `tds-kiosk set-host --lan <name>` is the supported move, followed by a fresh pairing code. No certificate step is needed when both hosts use the same site CA. The final message of `set-host` and the setup guide say so.
5. **`tds-kiosk import-settings` (KI-13, §5).**
   - **Source:** a stick whose `CIDATA` partition was written by `New-KioskUsb.ps1`, either a full build or `-SettingsOnly`. The command finds the partition by label, mounts it read-only with `nosuid,nodev,noexec`, verifies its payload manifest the way the installer does, and unmounts it on every exit path. Two or more `CIDATA` partitions are refused.
   - **Imported:** `demo-root.crt`, plus the `TDS_HOST_NAME`, `TDS_CHMEETINGS_ORIGIN`, `TDS_PERSIST_PAIRING` and `TDS_ALLOW_CONSOLE_SWITCH` values from the stick's `kiosk.conf`. Both are validated exactly as at install, and the certificate must be a CA certificate.
   - **Kept:** the platform, host link, kiosk host name, Wi-Fi connections, maintenance and GRUB hashes, and any pinned address unless the host name changes.
   - **Confirmation:** before changing anything it prints a before-and-after summary: the root SHA-256 fingerprints, host name, form origin and the two flags. It applies only after an explicit `y`.
   - **Apply:** all or nothing. Every snapshot needed to roll back, including the kiosk NSS databases, stays in a private root-only recovery directory until rollback has fully succeeded; if rollback itself fails, the command keeps that directory, names it and exits nonzero (v1.4.1, D-028, M12R-03). It replaces the system trust anchor, the kiosk NSS databases and the probe's CA file, then saves the settings, re-renders, restarts the browser, and reboots when console switching changed. On any failure it restores the previous files and settings.
   - **Output:** it says to pair again when the host name changed. It never prints the stick's password hashes.
   - **Menu and logs:** the maintenance menu lists it. `logs` and the journal record only the outcome and the fingerprints.
6. **Status (§5).** `status` prints the trusted root's SHA-256 fingerprint and subject. It shows `WARN` when the root is not a site CA.
7. **Unchanged.** KI-11 recovery, the lockdown, the firewall, the Hyper-V `switch` path and the cable and ICS behavior stay the same. The direct-cable firewall rule stays limited to 8111 and 8112, so cable kiosks do not get the device setup page.

## 13. Amendments v1.5 (D-029, quiet console and battery)

1. **Quiet console (KI-14):** `tds-kiosk firstboot`, the interactive `tds-kiosk` menu and `tds-kiosk wifi`, when attached to a virtual terminal, lower the kernel console log level to errors and pause systemd status messages for as long as they run. They restore the previous kernel level and status setting on every exit path, including failure and interrupt. Anything that prints to the console during first boot, such as cloud-init output, is kept off tty1 while the screens are open. Provisioning progress after the screens stays visible on tty1 as before.
2. **Quiet boot:** the normal kiosk GRUB entry adds `quiet loglevel=3`. The maintenance entry keeps its status output; its menus quiet the console while open (point 1).
3. **Battery in status:** `tds-kiosk status` prints one `INFO` line per kernel power supply of type `Battery` under `/sys/class/power_supply`, with its capacity percentage and status (Charging, Discharging, Full or Not charging), or `INFO No battery`. Battery lines never change the exit code.
4. **UPower:** the hardware platform installs `upower` and keeps it running so Chromium's battery API works (CONTRACTS v1.7). The `vm` platform needs nothing new.
5. **Unchanged:** the first-boot screens, Wi-Fi picker behavior, settings, recovery (KI-11), lockdown and the Windows host side.

## 14. Amendments v1.6 (D-030, ChMeetings allowlist and Linux kiosk shortcuts)

These override every earlier section where they differ. Requirements are SD-30 and KI-15; the Service Desk side is CONTRACTS v1.8.

1. **ChMeetings setting (§2).** `TDS_ALLOW_CHMEETINGS` (`1` default, `0`) replaces `TDS_CHMEETINGS_ORIGIN`. With `1`, the Chromium allowlist adds the filter `https://chmeetings.com`, which admits `chmeetings.com` and every subdomain over HTTPS, and the policy sets `CookiesSessionOnlyForUrls` to `["https://[*.]chmeetings.com"]`. A legacy `TDS_CHMEETINGS_ORIGIN` line is accepted when reading `kiosk.conf`, ignored, and dropped on the next save. A missing `TDS_ALLOW_CHMEETINGS` means `1`, so sticks and guests built before v1.6 allow ChMeetings after `import-settings` or a reinstall.
2. **Windows builders.** `New-KioskUsb.ps1` and `New-KioskVM.ps1` gain `-NoChMeetings`, which writes `0`. `-ChMeetingsOrigin` stays accepted for old command lines; it prints one notice that every ChMeetings page is now allowed and is otherwise ignored.
3. **Import (§12 point 5).** `import-settings` imports `TDS_ALLOW_CHMEETINGS` (missing means `1`) instead of the form origin. The summary shows `ChMeetings: allowed` or `ChMeetings: blocked`.
4. **Browser policy.** The policy adds `DefaultPopupsSetting: 2` and turns session restore off so session-only cookies end when Chromium exits. `NewTabPageLocation`, printing, file dialogs and the other existing settings stay.
5. **Swallowed shortcuts (KI-15).** The kiosk session grabs these key combinations at the window-manager level and binds them to nothing, so Chromium never receives them: Ctrl+T, Ctrl+N, Ctrl+Shift+N, Ctrl+Shift+T, Ctrl+H, Ctrl+J, Ctrl+D, Ctrl+Shift+D, Ctrl+U, Ctrl+O, Ctrl+S, Ctrl+P, Ctrl+Shift+P, Ctrl+Shift+A, Ctrl+Shift+B, Ctrl+Shift+M, Ctrl+Shift+O, Ctrl+Shift+Delete, Ctrl+Shift+I, Ctrl+Shift+J, Ctrl+Shift+C, F1, F10, F12, Shift+F10, the Menu key, Alt+Left, Alt+Right, Alt+Home, Alt+F and Alt+E.
6. **Kept shortcuts.** Ctrl+1 to Ctrl+9, Ctrl+Tab, Ctrl+Shift+Tab, Ctrl+Page Up and Page Down, Ctrl+W, Ctrl+Shift+W, Ctrl+F4, F5, Ctrl+R, Ctrl+Shift+R, browser zoom (Ctrl with plus, equals, minus or 0, and Ctrl with the wheel), Ctrl+F, Ctrl+G and the editing shortcuts (Ctrl with A, C, V, X, Z or Y, and Ctrl+Shift+Z) keep working. Closing the last tab still restarts the browser through the existing supervisor.
7. **Verification.** Tests check the generated shortcut configuration and policy. A new kiosk VM, never `TDS-Kiosk` or `TDS-Kiosk-Diagnostic`, confirms with synthetic key presses that the blocked combinations leave one tab open and the kept ones still act.
8. **Unchanged.** KI-11 recovery, pairing persistence, the firewall, first boot, maintenance and the quiet console.
9. **Clarification (root ruling during M14): upgrades.** Guests running v1.6 software import older settings media; a missing `TDS_ALLOW_CHMEETINGS` means `1` and a legacy `TDS_CHMEETINGS_ORIGIN` line is ignored. Kiosks installed with pre-v1.6 software cannot parse the new setting or apply the shortcut grabs, so they need one reinstall from current media. No in-place software upgrade is added.

## 15. Windows browser kiosk (v1.6, D-030, KI-16)

1. **Script.** `tools/windows/Install-TdsWindowsKiosk.ps1` runs in Windows PowerShell 5.1 or PowerShell 7, elevated, on the kiosk PC: Windows 11 Home or Pro, x64. It supports `-WhatIf` and is idempotent. It refuses a domain-joined PC and a PC where Assigned Access or Shell Launcher already manages kiosk accounts.
2. **Parameters.**
   - `-HostName <label>`: the host's lowercase DNS label; the kiosk URL is `https://<label>.local:8111/kiosk` and the mock origin `https://<label>.local:8112`. `-KioskUrl <https URL ending in /kiosk>` overrides both; the mock origin then uses the same host on port + 1.
   - `-Fingerprint <64 hex>`: required. The site CA's SHA-256 fingerprint as shown on **添加设备 · Add a device**, with or without separators.
   - `-CertificatePath <file>`: optional. Otherwise the script downloads `http://<host>:<port − 1>/device-setup/site-ca.crt`. Either way the certificate must match the fingerprint and be a site CA (subject prefix and name constraints of §12 point 1), or the script stops before changing anything.
   - `-NoChMeetings`, `-NeverSleep` and `-Remove`.
3. **Account.** A local standard account `tdskiosk` (full name `Service Desk Kiosk`, description `Temple Digital Services kiosk`), with no password, the password never expiring and no password change. An existing `tdskiosk` is reused only when it is a standard account with that description; otherwise the script stops. Its profile is created without signing it in, and its registry hive is loaded only while the script writes to it and is always unloaded.
4. **Per-account settings (that account only).**
   - Shell: `HKCU\Software\Microsoft\Windows NT\CurrentVersion\Winlogon\Shell` is the kiosk shell, so Explorer, the taskbar and Start never run for it.
   - `HKCU\Software\Microsoft\Windows\CurrentVersion\Policies\System`: `DisableTaskMgr`, `DisableLockWorkstation` and `DisableChangePassword` set to 1.
   - Sticky, filter and toggle keys shortcuts off; toast notifications off.
   - Chrome policy under `HKCU\Software\Policies\Google\Chrome`: the Linux kiosk policy (§2, §14) with the kiosk and mock origins and, unless `-NoChMeetings`, the ChMeetings filter and session-only cookies. `IncognitoModeAvailability` is 1 (persistent pairing). Add `BrowserGuestModeEnabled` false, `BrowserAddPersonEnabled` false and autofill off.
   - Trust: the site CA certificate goes into that account's `Root` store through the users system-store location for its SID, with no prompt. It is never added to `LocalMachine` or to any other account. If Windows refuses or Chrome does not honor it, stop and report a contract issue; the fallback needs owner approval.
5. **Machine-wide settings (the only ones).** Automatic sign-in of `tdskiosk` (`AutoAdminLogon`, `DefaultUserName`, `DefaultDomainName`, an empty `DefaultPassword`, `ForceAutoLogon`), with the previous values saved for `-Remove`. Program files in `%ProgramData%\TempleDigitalServices\kiosk` (Administrators and SYSTEM full control, Users read and execute). Chrome installed machine-wide with winget when missing. With `-NeverSleep`, AC sleep and display timeouts set to never, with the previous values saved.
6. **Kiosk shell.** C# source `tools/windows/kiosk/TdsKioskShell.cs`, compiled on the kiosk PC by the script with the .NET Framework compiler into `TdsKioskShell.exe`. No binaries are committed. It reads `kiosk.json` next to it (kiosk URL and Chrome path). It runs one instance per session.
   - **Connecting:** until `<origin>/up` returns 200 (TLS checked against the account's trust, 2-second interval, timeout at least 10 s), it shows a full-screen bilingual window `正在连接服务台…` / `Connecting to Service Desk…` in the design-system colors, without addresses or diagnostics. Then it starts Chrome. After the first successful load the kiosk page's service worker covers later outages (CONTRACTS v1.6).
   - **Chrome:** `--kiosk --no-first-run --noerrdialogs --hide-crash-restore-bubble --user-data-dir=<account LocalAppData>\TempleDigitalServices\kiosk-profile <kiosk URL>`. When Chrome exits, the shell starts it again within 3 seconds.
   - **Keys:** a low-level keyboard hook swallows the Windows keys alone and in combination, Alt+Tab, Alt+Shift+Tab, Alt+Esc, Ctrl+Esc, Alt+F4, Alt+Space, Ctrl+Shift+Esc and the §14 point 5 list, and passes the §14 point 6 list. The callback does no blocking work.
7. **Ctrl+Alt+Del.** It cannot be disabled. Task Manager, lock and password change are off for the account. Sign out signs the kiosk straight back in. Staff use Switch user and sign in to their own account; selecting `tdskiosk` on the sign-in screen returns to the kiosk.
8. **`-Remove`.** Signs out `tdskiosk` if signed in, deletes the account and its profile, restores the saved sign-in and power values and deletes the program files. Chrome stays installed.
9. **Tests.** `tools/windows/tests/Test-WindowsKiosk.ps1` runs on the Windows host without creating accounts or changing settings: parameter and fingerprint validation, site CA recognition, the planned registry, policy and file changes, `-Remove` planning, the key table, and compiling the shell under Windows PowerShell 5.1. Installation, sign-in, shortcuts, Ctrl+Alt+Del and `-Remove` are verified in a new Windows 11 Home VM.
10. **Limits (documented).** The power button, Ctrl+Alt+Del with Switch user, and physical access remain. Windows Update can restart the PC; the kiosk signs back in. The touch keyboard without Explorer is an owner check on a touch PC.
11. **Clarification (root ruling during M14): unmanaged Windows.** Chromium ignores policies it marks sensitive on Windows PCs that are not domain-joined or enrolled in Chrome Enterprise. The Windows kiosk therefore omits `NewTabPageLocation`, `DefaultSearchProviderEnabled` and `RestoreOnStartup`, keeps them as a named list that tests assert is never written, and relies on the keyboard hook, the URL allowlist and launching Chrome with the kiosk URL instead.
12. **Clarification (root ruling during M14): updates and recovery.** A rerun stages the new files, records an administrators-only update journal before each change, and rolls back on failure. If an earlier update was interrupted, the next install or `-Remove` first recovers it from the journal. That recovery may run before the certificate is downloaded and validated, the only exception to point 2's rule to stop before changing anything. Recovery never leaves automatic sign-in pointing at a disabled, missing or changed account: if the previous kiosk cannot be fully restored, automatic sign-in stays off. The shell checks that `kiosk.json` names its own SHA-256 hash; on a mismatch it shows a bilingual maintenance screen (`设备维护中` / `Kiosk maintenance`) and does not start Chrome.
