# Install the Service Desk kiosk on a physical PC

Use an x64 UEFI PC with one internal disk of at least 16 GiB, a keyboard, and at least 2 GiB RAM. The tested baseline is 2 GiB. For a physical kiosk, 4 GiB is recommended. You also need the Windows demo host, a blank or expendable USB drive, and permission to erase the kiosk PC’s internal disk. Back up anything on either drive that you want to retain.

## Prepare the Windows host

1. [Create the site CA once and import it](../tools/windows/README.md#site-certificate-authority) into the demo runtime on every Windows host that will serve the kiosk. The USB builder requires a site CA. Use the default Service Desk and mock HTTPS ports, 8111 and 8112. Stage the maintenance SHA-512 crypt hash in the private kiosk directory using the same [build inputs](KIOSK_SETUP.md#build-inputs) as the Hyper-V kiosk. Create `grub.key` before building the stick. Run `./tools/windows/New-KioskUsb.ps1 -CreateGrubKey` if the file is absent. If the host has a fixture key from a rehearsal, replace it before building physical media. Preview `./tools/windows/New-KioskUsb.ps1 -CreateGrubKey -ReplaceGrubKey -WhatIf`, then repeat without `-WhatIf` and accept the replacement prompt. Enter a GRUB password of 8–64 printable ASCII characters twice. You may reuse the maintenance password if it meets these rules. The command saves the PBKDF2 hash in the private kiosk directory.
2. Choose a host connection.
   - **Local network.** Connect the Windows host to the approved Private Wi-Fi network. The kiosk can join the same local link over Wi-Fi or Ethernet. Windows Firewall’s `MDNS-In-UDP-Private-Active` rule permits local-subnet mDNS queries to the Windows DNS Client. The kiosk uses `<computername>.local`; use the Windows host’s current demo IPv4 as the fallback if the network does not carry mDNS.
   - **Direct cable.** Stop the demo before changing the cable setup. Identify the dedicated Ethernet adapter by its Windows InterfaceAlias. Preview `Set-KioskCable.ps1 -Adapter '<cable alias>' -WhatIf`, then run it without `-WhatIf`. The host uses `192.168.137.1/24` and the kiosk uses `192.168.137.2/24`. The owner may add `-ShareInternetFrom '<internet adapter alias>'` to enable Windows Internet Connection Sharing. Without sharing, select a Wi-Fi backup on the kiosk so it can download its desktop and browser dependencies. If the host LAN already uses `192.168.137.0/24`, use Local network instead of Direct cable.
3. Preview `Start-Demo.ps1 -ConfigureFirewall -WhatIf` and confirm that the planned interfaces and addresses match the chosen connection. Apply the rules using the [Windows demo runbook](../tools/windows/README.md). The direct-cable rule allows only TCP 8111 and 8112 from the kiosk at `192.168.137.2` on the designated adapter.
4. Start the demo with `Start-Demo.ps1 -KioskHostLink lan -NoOpen` or `Start-Demo.ps1 -KioskHostLink cable -NoOpen` so the launcher link and fictional mock form use the kiosk’s selected host. A plain `Start-Demo.ps1` uses the Hyper-V Default Switch when available, even with a cable configured. The host issues a certificate valid for up to seven days at each start. Restart before that certificate expires if the demo has been left running.

## Build the USB stick

Run the following from the repository root in an elevated PowerShell 7.4 or later window. Put `7z.exe`, `gpg.exe` and `gpgv.exe` on its PATH. Git for Windows provides the two GnuPG tools. Match the disk number to the stick’s model and size in `Get-Disk`. Substitute `cable` for `lan` when using Direct cable.

```powershell
Get-Disk
.\tools\windows\New-KioskUsb.ps1 -DiskNumber <number> -HostLink lan -WhatIf
.\tools\windows\New-KioskUsb.ps1 -DiskNumber <number> -HostLink lan
```

Review the target and confirm the erase. If Windows mounted a volume on the expendable stick, close files on it and remove that volume’s drive letter or mount path in Disk Management before retrying. The builder verifies the Ubuntu installer and packages and creates `TDSINSTALL` plus `CIDATA`. Use `-SettingsOnly` to rewrite the settings partition on a stick built by this script. Use `-HostName` with a lowercase Windows DNS label if you need to override the default. `-PersistPairing` and `-AllowConsoleSwitch` configure browser behavior and maintenance access. The stick allows HTTPS ChMeetings pages by default. Use `-NoChMeetings` to block them. `-SnapBundle <dir>` stages the signed Chromium recovery packages and assertions described in [the snap recovery procedure](KIOSK_SETUP.md#recover-from-a-guest-snap-store-timeout).

Keep the stick private. It contains the public site CA certificate, kiosk settings and the maintenance and GRUB password hashes. Enter Wi-Fi credentials only at the kiosk.

## Install and pair

For a kiosk running software older than v1.6, rebuild the USB stick and reinstall to get the new ChMeetings policy and shortcut handling. On a kiosk running v1.6, a settings-only stick updates trust and browser settings.

1. Disconnect any extra internal drives you do not want the installer to consider. Plug in the stick and use the PC’s one-time UEFI boot menu. The firmware must trust the Microsoft third-party UEFI CA used by Ubuntu’s signed shim.
2. Select **Install TDS kiosk - ERASES this computer's disk**. The installer erases the disk only when exactly one candidate exists and it reports a serial number or WWN. A candidate is a writable, non-removable, non-USB disk of at least 16 GiB, excluding the installer stick. Hot-pluggable internal disks count. If the installer stops, check the listed candidates, disconnect extra disks, or use a disk with a stable identifier. The default entry, **Boot from this computer's disk**, hands control back to the firmware after 10 seconds. If the firmware returns to its boot menu, select the internal disk there.
3. On the installed system’s first boot, pick **Local network** or **Direct cable**. Local network accepts a connected wired LAN or asks you to select a Wi-Fi network. Enter only its password if prompted. The picker can retry, rescan, or accept a hidden network name. After the network step, confirm the prefilled Windows host name or enter a new lowercase DNS label. Use a lowercase DNS label of up to 63 characters. Letters, digits and interior hyphens are allowed. A label with uppercase letters, spaces or a `.local` suffix is refused and the input box opens again. Direct cable offers Wi-Fi as an optional backup and skips host-name confirmation.
4. The normal boot keeps startup messages quiet, and the host-link, Wi-Fi and host-name screens temporarily suppress routine system messages. Provisioning progress appears on the console after the screens close. The installed system needs a package source reachable from the network at that point. Remove the stick after installation and reboot from the internal disk. At the installed GRUB menu, highlight the normal entry and press `e`. Use the laptop keyboard to enter `tds-grub` and the new GRUB password. When the editor opens, press `Esc` to return to the menu.
5. Boot **TDS kiosk maintenance (text console)**. Sign in as `tds-maint` and run `sudo tds-kiosk status` to verify maintenance access, `sudo`, and the installed kiosk settings. If LAN host discovery fails, run `sudo tds-kiosk set-host <ipv4>` with the current Windows demo IPv4 before pairing. Run `sudo tds-kiosk status` again and confirm the Service Desk HTTPS certificate and health check pass. Compare the trusted root subject and SHA-256 fingerprint with the site CA on the Windows host. Run `sudo tds-kiosk exit` to reboot into the visitor kiosk.
6. Pair over trusted HTTPS using a fresh code from the [employee console procedure](KIOSK_SETUP.md#pairing-and-acceptance). Verify that the employee console shows the paired kiosk online and mirrors its welcome screen.
7. After maintenance login, GRUB editing, status and pairing all pass, set a firmware password and disable external boot in firmware.

## Maintain and recover

Choose **TDS kiosk maintenance (text console)** from the installed machine’s five-second GRUB menu and sign in as `tds-maint`. Run `sudo tds-kiosk` to open the menu. These commands also work directly.

The normal kiosk and maintenance entries boot without a GRUB password. GRUB entry editing, the GRUB console and all other entries require the `tds-grub` username and the password chosen when creating `grub.key`. GRUB recovery entries are disabled.

| Command | Action |
| --- | --- |
| `sudo tds-kiosk status` | Show the kiosk IPv4 per interface, the trusted root subject and SHA-256 fingerprint, and the host resolution, HTTPS and browser checks. An `INFO` line shows each battery's percentage and charging state, or `INFO No battery`. A non-site root shows `WARN`. The command exits nonzero if a check reports `FAIL`. |
| `sudo tds-kiosk wifi` | Change or retry the Wi-Fi connection. |
| `sudo tds-kiosk set-host --lan <name>` | Use a Windows host by its DNS label and resume mDNS discovery. Issue a fresh pairing code after moving. |
| `sudo tds-kiosk set-host <ipv4>` | Pin the current host address when discovery fails. LAN keeps the named HTTPS origin for certificate validation. |
| `sudo tds-kiosk set-host --cable` | Select the fixed direct-cable connection. |
| `sudo tds-kiosk import-settings` | Verify settings on a connected stick, show the proposed changes and replace trust and browser settings after you confirm. |
| `sudo tds-kiosk restart-browser` | Restart the kiosk browser. |
| `sudo tds-kiosk logs` | Inspect recent service logs. |
| `sudo tds-kiosk exit` | Reboot into normal kiosk mode. |

### Move to another Windows host

Start the destination Windows demo with `-KioskHostLink lan`. On the kiosk’s maintenance console run `sudo tds-kiosk set-host --lan <name>`, using the destination’s lowercase DNS label. If mDNS is unavailable, pin the host’s address with `sudo tds-kiosk set-host <ipv4>`. Use `status` to confirm trusted HTTPS, then return to the kiosk and pair with a fresh code. Both hosts share the same site CA, so this move requires only the host change and pairing.

### Import a replacement CA or browser settings

When replacing the authority, run `Install-Runtime.ps1 -SiteCA <file.pfx> -ReplaceSiteCA` with the demo stopped on each Windows host. The import removes the previous site root from the demo operator’s Windows user trust store. Refresh a previously built kiosk stick on a host using the new site CA, then import its settings on each installed kiosk. You can also refresh the stick to change browser settings with the current CA. Supply the intended host name and browser flags. ChMeetings is allowed by default. On older settings media, the v1.6 importer ignores the legacy `TDS_CHMEETINGS_ORIGIN` value. Pairing persistence and console switching are off unless you set their flags.

```powershell
.\tools\windows\New-KioskUsb.ps1 -DiskNumber <number> -SettingsOnly -HostName <label> -WhatIf
.\tools\windows\New-KioskUsb.ps1 -DiskNumber <number> -SettingsOnly -HostName <label>
```

Boot into maintenance, connect the stick as the only device with a `CIDATA` partition, and run `sudo tds-kiosk import-settings` from the console. The command verifies the media and shows the old and new root fingerprints, host name, ChMeetings access, pairing persistence and console-switching setting. Check the proposed fingerprint against the trusted host. Press Enter or type `n` to leave the kiosk unchanged. Type lowercase `y` to apply.

The import keeps the installed host link, Wi-Fi connections and maintenance credentials. A changed LAN host name clears its pinned address. Changing console switching reboots the kiosk. Afterward, run `sudo tds-kiosk status` to verify the new root and trusted HTTPS. If the host name changed, pair again with a fresh code. Remove the stick once the import has finished.

If the import fails and rollback also fails, the command exits nonzero and prints the path to the root-only recovery directory it retained. Leave that directory in place for maintenance to recover the previous trust and settings.

### Recover provisioning or retire a cable connection

When changing the host link, start the Windows demo with the matching `-KioskHostLink` and pair again with a fresh code. If provisioning stalls, use `status` and `logs` and restore the network. Retry with `sudo systemctl restart tds-kiosk-provision.service`. Rebuild the stick with a signed snap bundle or use the [snap recovery procedure](KIOSK_SETUP.md#recover-from-a-guest-snap-store-timeout) if the Snap Store repeatedly times out. To retire the host’s direct-cable configuration, stop the demo and preview `Set-KioskCable.ps1 -Adapter '<cable alias>' -Remove -WhatIf`, then apply it and reconcile the demo firewall through the normal runbook. Removal requires the original Windows interface GUID and exact alias. Reconnect the original adapter and restore its alias if either check fails.

To rotate the boot-menu password in place, boot into maintenance and sign in as `tds-maint`.

1. Back up the current authentication script with `sudo install -m 0700 /etc/grub.d/09_tds_auth /root/tds-grub-auth.bak`.
2. Run `sudo grub-mkpasswd-pbkdf2` on the private maintenance console. Enter the new 8–64 character printable ASCII password twice. Keep the displayed hash private and out of shell history.
3. Run `sudoedit /etc/grub.d/09_tds_auth`. Replace only the hash on the `password_pbkdf2 tds-grub` line. Then run `sudo update-grub && sudo chmod 0600 /boot/grub/grub.cfg`. If generation fails, restore the backup with `sudo install -m 0700 /root/tds-grub-auth.bak /etc/grub.d/09_tds_auth` and regenerate the menu.
4. Reboot and try `e` with the new password on the laptop keyboard. If authentication fails, boot the unrestricted maintenance entry and restore the backup with `sudo install -m 0700 /root/tds-grub-auth.bak /etc/grub.d/09_tds_auth`. Then regenerate the menu with `sudo update-grub && sudo chmod 0600 /boot/grub/grub.cfg`, because the generated menu still holds the replacement hash until then. Reboot and check that `e` accepts the previous password. Once a password works, remove the backup with `sudo rm /root/tds-grub-auth.bak`.

Replace `grub.key` and refresh the stick’s CIDATA separately if future installations should use the new password.

## Physical acceptance

Verify UEFI boot and the non-installing timeout on the owner’s Lenovo, then install from fresh media. Verify a secured Wi-Fi connection and retry, trusted HTTPS pairing, automatic recovery after a network interruption and continued operation after closing and opening the lid. Move the Lenovo to a second host using the same site CA, verify trusted HTTPS and pair with a fresh code. Also verify the owner’s live ICS setup if used. The [acceptance matrix](project/ACCEPTANCE_CRITERIA.md#physical-kiosk-install) records available automated and Hyper-V evidence.

During the fresh install, check that system messages stay off the first-boot screens and that provisioning progress appears afterward. Boot into maintenance and confirm startup messages are visible, then open and exit the maintenance menu and the Wi-Fi picker. Run `sudo tds-kiosk status` on battery power and again with the charger connected. Compare the reported charge state and percentage with the Chromium kiosk indicator and the reading beside presence in the paired workstation's console. At 100% on the charger, the kiosk and console indicators are hidden by design.
