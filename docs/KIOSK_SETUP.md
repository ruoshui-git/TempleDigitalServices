# Service Desk visitor kiosk on Hyper-V

This runbook covers the Windows 11 demo host and its dedicated Ubuntu 24.04 LTS / Xubuntu minimal X11 guest (SD-24, SD-25 and T-3). The build and first boot are unattended. Pairing and acceptance require an operator.

## Build inputs

- Run elevated PowerShell 7.4+ as the eventual Veyon operator. Use the existing Hyper-V **Default Switch**, 7-Zip on PATH, and the existing Windows demo runtime. The kiosk expects Service Desk HTTPS on TCP 8111 and the mock external form HTTPS on TCP 8112.
- Use the **7 GiB WSL integration profile** while the VM runs. Back up `$env:USERPROFILE\.wslconfig`, set `memory=7GB` and `processors=8` in its `[wsl2]` section and keep the other settings. Coordinate with WSL users and stop their workloads before `wsl --shutdown`. Budget 5 GiB free Windows RAM before starting the demo and kiosk together. Allow about 8 GiB initially on disk for the cache, converter scratch, guest and checkpoints, with room to grow to 32 GiB per VM disk plus checkpoints.
- The guest needs outbound access to Ubuntu APT mirrors and the Snap Store. The lock pins the OS base, disk conversion tool and both Veyon artifacts. APT and Chromium use the signed Noble repositories and the Chromium `latest/stable` channel, so builds made on different days may contain newer packages. The Windows demo CA and Veyon key pair are generated locally.

The [generic Noble cloud image](https://cloud-images.ubuntu.com/releases/noble/release-20261017/) includes GPT, an EFI system partition and Ubuntu shim. A verified QEMU Windows archive supplies `qemu-img` and its DLLs through 7-Zip without running the installer. Hyper-V resizes the converted dynamic VHDX, then cloud-init grows the guest partition and filesystem. Windows IMAPI2 writes a plain ISO9660/Joliet `CIDATA` DVD for [NoCloud](https://docs.cloud-init.io/en/latest/reference/datasources/nocloud.html). It carries the first-boot configuration and the verified Veyon guest package. Canonical [limits its Azure VHD to Azure](https://ubuntu.com/docs/public-images/public-images-reference/artifacts/#virtual-hard-disk-vhd). A separate [Subiquity seed still needs the `autoinstall` kernel argument to skip confirmation](https://canonical-subiquity.readthedocs-hosted.com/en/latest/explanation/zero-touch-autoinstall.html). Remastering an installer ISO would also require preserving its UEFI boot metadata. IMAPI2 is used here only for the data DVD.

## Build and boot

1. Start the demo with the default ports and Default Switch selected. If the D-014 rules are missing or stale, reconcile them with the existing runtime command after reviewing its plan. See the [Windows demo setup](../tools/windows/README.md).

   ~~~powershell
   .\tools\windows\Start-Demo.ps1 -ConfigureFirewall -WhatIf
   # When the scoped rules need applying:
   .\tools\windows\Start-Demo.ps1 -ConfigureFirewall
   .\tools\windows\Start-Demo.ps1 -NoOpen
   ~~~

2. Prepare Veyon and create the maintenance password hash in the private kiosk directory. Use a unique strong password for `tds-maint` and remember it securely. The OpenSSL command prompts without echoing the password. The file contains one SHA-512 crypt hash. Keep it out of the repository and restrict access to the demo operator, SYSTEM and Administrators. The maintenance account has password-protected sudo. The kiosk account has a locked password and no sudo.

   ~~~powershell
   $dataRoot = Join-Path $env:LOCALAPPDATA 'TempleDigitalServices'
   $kioskRoot = Join-Path $dataRoot 'kiosk'
   .\tools\windows\Install-VeyonMaster.ps1 -DataRoot $dataRoot
   $maintenanceHash = wsl.exe -d Ubuntu -- openssl passwd -6
   if ($LASTEXITCODE -ne 0 -or !$maintenanceHash) { throw 'Password hashing failed.' }
   $maintenanceHash | Set-Content -LiteralPath (Join-Path $kioskRoot 'maintenance.key') -Encoding ascii
   Remove-Variable maintenanceHash
   ~~~

   Enter the password at OpenSSL's prompt inside WSL. A PowerShell text pipeline to Linux `openssl passwd -stdin` can include a carriage return in the password being hashed. This produces a valid-looking hash that rejects the password typed at the Ubuntu console.

   The helper extracts Veyon Master, Configurator, CLI and supporting files from the pinned 4.11.6 archive. The vendor's silent installer always registers a Windows service and enables a firewall exception, so this setup uses the operator executables directly. Run it on a dedicated demo host with no other Veyon configuration. Veyon's CLI writes its normal system configuration in the Windows registry. The private key is restricted to the operator and stays under `kiosk\veyon-keys\private`. Only `servicedesk-public.pem` goes into the ISO. [Veyon 4.11.6 installer source](https://github.com/veyon/veyon/blob/v4.11.6/nsis/veyon.nsi.in)

3. Create the VM and take its offline base checkpoint. The script detects the current Default Switch IPv4 address and uses it for both HTTPS origins and the guest's UFW rule. It refuses an existing VM. To rebuild an existing managed instance, shut it down and use `-Recreate`. That removes the VM registration and its checkpoints after staging succeeds and retains the previous build files. Export a VM you want to preserve before recreating.

   ~~~powershell
   .\tools\windows\New-KioskVM.ps1 -WhatIf -DataRoot $dataRoot -PersistPairing
   .\tools\windows\New-KioskVM.ps1 -DataRoot $dataRoot -PersistPairing
   .\tools\windows\Save-KioskCheckpoint.ps1 -Name base-OS
   .\tools\windows\Start-KioskVM.ps1
   ~~~

   `base-OS` contains the expanded base disk and attached seed before the first boot. Allow roughly 1–5 minutes for staging with cached downloads and 10–25 minutes for first boot, depending on network and disk speed. The provisioning service times out after 45 minutes. Use `vmconnect.exe localhost TDS-Kiosk` in basic session mode to watch the guest. The first visible browser page should be the Service Desk pairing screen with trusted HTTPS. The VM uses 2 vCPU and 2 GiB static RAM.

   `-PersistPairing` uses a dedicated persistent Chromium profile so Service Desk can retain its host-only device cookie through crashes, Veyon Return and reboot. Omit it to force Incognito as in the kiosk research. In Incognito, issue a new pairing code after the browser process exits. To enable the optional live view, pass `-ChMeetingsOrigin https://app.chmeetings.com` at build time and configure the Service Desk frame origin and local URL as described in the Windows demo runbook. Demonstrate completion with the mock form and keep the live form view-only.

4. Once Chromium appears, register the guest and launch Veyon Master as the same Windows operator. Close an open Master before refreshing its configuration.

   ~~~powershell
   .\tools\windows\Install-VeyonMaster.ps1 -DataRoot $dataRoot -RegisterKiosk
   Start-Process (Join-Path $kioskRoot 'veyon-master-4.11.6\veyon-master.exe')
   ~~~

   If Hyper-V has no IPv4 report, read the guest's `ip -4 addr` from the maintenance console and use `-KioskAddress <GUEST_IPV4>`. If the guest lease changes, repeat registration. If the host Default Switch IPv4 changes, refresh the D-014 runtime rule and listeners, then rebuild with the new host address. The old host origin has its own browser cookie.

## Pairing and acceptance

1. Sign into Service Desk as the demo administrator. In the **员工工作台 · Employee console**, select or create a workstation and issue a pairing code. Enter the eight-character code on the **访客屏 · Visitor kiosk** within ten minutes. Codes work once. Issuing a new code invalidates previous unused codes for that workstation. Verify the workstation comes online and presents the welcome screen. Check that an expired or consumed code is rejected. Sign in as the demo employee to run the paired workstation session.
2. In **Locations & computers**, select **Temple Digital Services → TDS-Kiosk**. Verify **Remote view**, **Remote control**, and **Lock screens**, including unlock. Present the mock external form from the Employee console. In Veyon Master, select **Start application → 返回服务台 · Return to service desk**. It runs the root-owned `/usr/local/bin/kiosk-return` in the current kiosk user session and restarts its systemd user unit. No sudo rule is needed. An unfinished external form can be lost. Service Desk displays the return-pending state for an interrupted top-level form. A Master without the private key should fail authentication. [Veyon desktop services documentation](https://docs.veyon.io/en/latest/admin/reference.html#desktop-services)
3. From the guest maintenance console, run `sudo ufw status verbose`, `sudo ss -ltnp` and `sudo veyon-cli authkeys list`. Expect only the host Default Switch IPv4 to reach TCP 11100, Veyon's internal listeners on loopback, and only `servicedesk/public` installed. Test TCP 11100 from a different local VM or source if available, and verify it cannot connect. Check the guest can load the exact two HTTPS origins without warnings. Inspect Chromium's `chrome://policy` from a trusted maintenance session and verify the policy connects with `snap connections chromium`. Test a forbidden destination, download, DevTools, desktop shortcuts and blanking in the kiosk session.
4. Kill Chromium as the kiosk user or via the maintenance console. It should return within a few seconds. Restart the VM and verify LightDM autologin, Chromium startup, the selected pairing persistence behavior, the valid mock-form flow and Veyon reconnection. End the test session and revoke the pairing before saving a reusable checkpoint.

   ~~~powershell
   .\tools\windows\Stop-KioskVM.ps1
   .\tools\windows\Save-KioskCheckpoint.ps1 -Name validated-kiosk
   .\tools\windows\Start-KioskVM.ps1
   ~~~

   The validated checkpoint ejects the seed. Keep the `cidata.iso` private for a return to the base checkpoint. If Hyper-V restores the disk without the DVD mounted, reattach the same build's ISO with `Set-VMDvdDrive -VMName TDS-Kiosk -Path <CIDATA_ISO>` before starting from `base-OS`. Use `Restore-VMSnapshot -VMName TDS-Kiosk -Name <CHECKPOINT> -Confirm` on the stopped VM.

## Recovery and limits

- For maintenance, in basic VMConnect edit the GRUB Linux entry for one boot and append `systemd.unit=multi-user.target` to the Linux line. Boot with Ctrl+X and log in as `tds-maint`. The configured GRUB menu is visible for five seconds. Before provisioning finishes, use the text console if LightDM has not started. Check `sudo cloud-init status --long` and `sudo journalctl -u tds-kiosk-provision.service -b`. Correct a transient issue and retry with `sudo systemctl restart tds-kiosk-provision.service`, keeping the seed attached. The service also retries on the next boot when the completion marker is absent. Once provisioned, reboot normally to return to the kiosk.
- For a graphical maintenance session, temporarily move `/etc/lightdm/lightdm.conf.d/99-tds-kiosk.conf` into `/root` from the maintenance console, then run `sudo systemctl start lightdm`. Sign into Xubuntu as `tds-maint` and open Chromium for inspection. Restore the file to its original location and reboot before handing back the kiosk.
- The X11 session starts Xfce's window manager with shortcut bindings disabled and omits the panel, desktop shell and screen locker. The browser is confined by Chromium policies and the normal snap sandbox. X11 trusts same-session processes. Browser/system dialogs, input accessibility functions, a trusted Veyon operator, VMConnect, boot access and host administrators can bypass parts of this kiosk configuration. URL policies govern browser navigation and do not filter all subresource requests. The kiosk is a supervised demo endpoint.

## Teardown

Revoke the workstation pairing in the Employee console and close Veyon Master. Export the stopped kiosk if you need it later.

~~~powershell
.\tools\windows\Stop-KioskVM.ps1
Import-Module .\tools\windows\lib\TdsKiosk.psm1 -DisableNameChecking
$vm = Get-TdsManagedKioskVM
if ($vm) { Remove-VM -VM $vm -Confirm }
& (Join-Path $kioskRoot 'veyon-master-4.11.6\veyon-cli.exe') config clear
.\tools\windows\Stop-Demo.ps1
~~~

After verifying backups and confirming the path, preview private kiosk storage removal with `Remove-Item -LiteralPath $kioskRoot -Recurse -WhatIf`. Run the same command with `-Confirm` in place of `-WhatIf` to delete it. This includes the seed, private key and VM disks. The optional `vm-cache` under the default data root can be removed separately. Restore the saved `.wslconfig` (or remove the temporary file if there was no original), then coordinate another `wsl --shutdown`. If retiring the Windows demo runtime as well, follow its separate scoped firewall removal and CA untrust instructions.

## Preparation checks

### Host rehearsal on 2026-12-01

The managed guest booted Ubuntu 24.04 under Secure Boot. The maintenance login worked, the kiosk password was locked, and the kiosk user belonged only to its own group. From the guest, Service Desk returned its healthy response and the mock form returned HTTP 200 over trusted HTTPS. UFW listed one incoming TCP 11100 allowance scoped to the Windows host. Veyon imported the public key, and Windows Master registered the guest in its directory.

A separate disposable diagnostic copy ran Veyon 4.11.6 with Ubuntu 24.04.5, LightDM and a synthetic X11 session at 1 GiB. Remote view ignored a click, remote control delivered it, lock blocked local input and unlock restored it. The Windows Veyon CLI invoked the configured return command, which restarted a substitute browser service as the unprivileged kiosk user. Missing and incorrect keys failed, and the guest firewall denied a synthetic source outside the allowed scope. The original diagnostic disk chain, checkpoints and 2 GiB configuration were restored. The Master preset menu and return inside Chromium on the managed guest still require a graphical acceptance run.

The first Chromium snap installation timed out resolving a prerequisite. The second reached the download of `core26`, retained zero bytes and failed. Direct Snap Store probes from Windows and WSL also timed out. The VM was shut down cleanly with its seed attached and its `base-OS` checkpoint preserved. To resume once signed snap downloads are reachable, start the VM normally. The pending provisioner retries at boot. Inspect `snap changes` and the provisioner journal from the maintenance console before following the pairing and acceptance procedure. Create `validated-kiosk` only after the actual kiosk passes the graphical tests.

`tools/windows/tests/Test-KioskPreparation.ps1 -WithWslSchema` generates a fictional seed, exercises allowed and rejected inputs, checks ISO filenames and the volume label, and validates user-data with an existing Ubuntu WSL cloud-init. Preparation also verified the locked SHA-256 values, the signed Canonical manifest, Bash and ShellCheck, PowerShell parsing, and the unattached dynamic VHDX with its EFI boot files. Guest Chromium policy, browser certificate trust, autostart and pairing persistence still require a completed snap installation on the managed guest.
