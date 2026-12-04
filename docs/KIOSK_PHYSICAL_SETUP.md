# Install the Service Desk kiosk on a physical PC

The installer supports an x64 UEFI PC with a keyboard. The first rehearsal uses a non-touch laptop. You need the Windows demo host, a blank or expendable USB drive, and permission to erase the kiosk PC’s internal disk. Keep a backup of anything on either drive that you want to retain.

## Prepare the Windows host

1. Prepare the demo runtime and trust its local CA. Use the default Service Desk and mock HTTPS ports, 8111 and 8112. Stage the Veyon public key and the maintenance SHA-512 crypt hash in the private kiosk directory using the same [build inputs](KIOSK_SETUP.md#build-inputs) as the Hyper-V kiosk. In PowerShell, run `./tools/windows/New-KioskUsb.ps1 -CreateGrubKey` and enter the GRUB password twice. You may reuse the maintenance password. The command saves the PBKDF2 hash as `grub.key` in the private kiosk directory.
2. Choose a host connection.
   - **Local network.** Connect the Windows host to the approved Private Wi-Fi network. The kiosk can join the same local link over Wi-Fi or Ethernet. Windows Firewall’s `MDNS-In-UDP-Private-Active` rule permits local-subnet mDNS queries to the Windows DNS Client. The kiosk uses `<computername>.local`; use the Windows host’s current demo IPv4 as the fallback if the network does not carry mDNS.
   - **Direct cable.** Stop the demo before changing the cable setup. Identify the dedicated Ethernet adapter by its Windows InterfaceAlias. Preview `Set-KioskCable.ps1 -Adapter '<cable alias>' -WhatIf`, then run it without `-WhatIf`. The host uses `192.168.137.1/24` and the kiosk uses `192.168.137.2/24`. The owner may add `-ShareInternetFrom '<internet adapter alias>'` to enable Windows Internet Connection Sharing. Without sharing, select a Wi-Fi backup on the kiosk so it can download its desktop and Veyon dependencies. If the host LAN already uses `192.168.137.0/24`, use Local network instead of Direct cable.
3. Preview `Start-Demo.ps1 -ConfigureFirewall -WhatIf` and confirm that the planned interfaces and addresses match the chosen connection. Apply the rules using the [Windows demo runbook](../tools/windows/README.md). The direct-cable rule allows only TCP 8111 and 8112 from the kiosk at `192.168.137.2` on the designated adapter.
4. Start the demo with `Start-Demo.ps1 -KioskHostLink lan -NoOpen` or `Start-Demo.ps1 -KioskHostLink cable -NoOpen` so the launcher link and fictional mock form use the kiosk’s selected host. A plain `Start-Demo.ps1` uses the Hyper-V Default Switch when available, even with a cable configured. The host issues a certificate valid for up to seven days at each start. Restart before that certificate expires if the demo has been left running.

## Build the USB stick

Run the following from the repository root in an elevated PowerShell 7.4 or later window. Put `7z.exe`, `gpg.exe` and `gpgv.exe` on its PATH. Git for Windows provides the two GnuPG tools. Match the disk number to the stick’s model and size in `Get-Disk`. Substitute `cable` for `lan` when using Direct cable.

```powershell
Get-Disk
.\tools\windows\New-KioskUsb.ps1 -DiskNumber <number> -HostLink lan -WhatIf
.\tools\windows\New-KioskUsb.ps1 -DiskNumber <number> -HostLink lan
```

Review the target and confirm the erase. If Windows mounted a volume on the expendable stick, close files on it and remove that volume’s drive letter or mount path in Disk Management before retrying. The builder verifies the Ubuntu installer and packages and creates `TDSINSTALL` plus `CIDATA`. Use `-SettingsOnly` to rewrite the settings partition on a stick built by this script. Use `-HostName` with a lowercase Windows DNS label if you need to override the default. `-PersistPairing`, `-ChMeetingsOrigin` and `-AllowConsoleSwitch` configure browser behavior and maintenance access. `-SnapBundle <dir>` stages the signed Chromium recovery packages and assertions described in [the snap recovery procedure](KIOSK_SETUP.md#recover-from-a-guest-snap-store-timeout).

Keep the stick private. It contains the demo CA certificate, Veyon public key, kiosk settings and the maintenance and GRUB password hashes. Enter Wi-Fi credentials only at the kiosk.

## Install and pair

1. Disconnect any extra internal drives you do not want the installer to consider. Plug in the stick and use the PC’s one-time UEFI boot menu. The firmware must trust the Microsoft third-party UEFI CA used by Ubuntu’s signed shim.
2. Select **Install TDS kiosk - ERASES this computer's disk**. The installer erases the disk only when exactly one candidate exists. A candidate is a writable, non-removable, non-USB disk of at least 16 GiB, excluding the installer stick. Hot-pluggable internal disks count. If the installer stops, check the listed candidates and disconnect extra disks. The default entry, **Boot from this computer's disk**, hands control back to the firmware after 10 seconds. If the firmware returns to its boot menu, select the internal disk there.
3. On the installed system’s first boot, pick **Local network** or **Direct cable**. Local network accepts a connected wired LAN or asks you to select a Wi-Fi network. Enter only its password if prompted. The picker can retry, rescan, or accept a hidden network name. Direct cable offers Wi-Fi as an optional backup.
4. Wait for provisioning on the console. The installed system needs a package source reachable from the network after the first-boot screens. With the demo running, the finished kiosk opens the Service Desk pairing screen with trusted HTTPS. Pair it using a fresh code from the [employee console procedure](KIOSK_SETUP.md#pairing-and-acceptance).
5. On Windows, register the kiosk in Veyon Master with `Install-VeyonMaster.ps1 -RegisterKiosk -KioskAddress tds-kiosk.local`. If Windows cannot resolve it, run `sudo tds-kiosk status` in maintenance and use the kiosk IPv4 on the interface connected to the Windows host. Test Remote view using fictional demo content.
6. Remove the installer stick. Set a firmware password and disable external boot in firmware.

## Maintain and recover

Choose **TDS kiosk maintenance (text console)** from the installed machine’s five-second GRUB menu and sign in as `tds-maint`. Run `sudo tds-kiosk` to open the menu. These commands also work directly.

The normal kiosk and maintenance entries boot without a GRUB password. GRUB entry editing, the GRUB console and all other entries require the `tds-grub` username and the password chosen when creating `grub.key`. GRUB recovery entries are disabled.

| Command | Action |
| --- | --- |
| `sudo tds-kiosk status` | Show the kiosk IPv4 per interface and check host resolution, trusted HTTPS, Veyon and browser state. The command exits nonzero if a check reports `FAIL`. |
| `sudo tds-kiosk wifi` | Change or retry the Wi-Fi connection. |
| `sudo tds-kiosk set-host --lan <name>` | Use a Windows host by its DNS label and resume mDNS discovery. |
| `sudo tds-kiosk set-host <ipv4>` | Pin the current host address when discovery fails. LAN keeps the named HTTPS origin for certificate validation. |
| `sudo tds-kiosk set-host --cable` | Select the fixed direct-cable connection. |
| `sudo tds-kiosk restart-browser` | Restart the kiosk browser. |
| `sudo tds-kiosk logs` | Inspect recent service logs. |
| `sudo tds-kiosk exit` | Reboot into normal kiosk mode. |

When changing the host link, start the Windows demo with the matching `-KioskHostLink` and pair again with a fresh code. If provisioning stalls, use `status` and `logs` and restore the network. If the Veyon package is unavailable, insert the original verified installer stick while the installed system is running. Retry with `sudo systemctl restart tds-kiosk-provision.service`. Rebuild the stick with a signed snap bundle or use the [snap recovery procedure](KIOSK_SETUP.md#recover-from-a-guest-snap-store-timeout) if the Snap Store repeatedly times out. To retire the host’s direct-cable configuration, stop the demo and preview `Set-KioskCable.ps1 -Adapter '<cable alias>' -Remove -WhatIf`, then apply it and reconcile the demo firewall through the normal runbook. Removal requires the original Windows interface GUID and exact alias. Reconnect the original adapter and restore its alias if either check fails.

## Physical acceptance

Verify UEFI boot and the non-installing timeout on the owner’s laptop. On that laptop, verify a secured Wi-Fi connection and retry, trusted HTTPS pairing and Veyon Remote view on the intended network, and continued operation after closing and opening the lid. Also verify the owner’s live ICS setup if used. The [acceptance matrix](project/ACCEPTANCE_CRITERIA.md#physical-kiosk-install) records available automated and Hyper-V evidence.
