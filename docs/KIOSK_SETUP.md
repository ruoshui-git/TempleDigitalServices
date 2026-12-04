# Service Desk visitor kiosk on Hyper-V

This runbook covers the Windows 11 demo host and its dedicated Ubuntu 24.04 LTS / Xubuntu minimal X11 guest (SD-24, SD-25 and T-3). The build and first boot are unattended. Pairing and acceptance require an operator.

For a laptop or other physical PC, follow the [USB installation and maintenance guide](KIOSK_PHYSICAL_SETUP.md).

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

   `-PersistPairing` uses a dedicated persistent Chromium profile so Service Desk can retain its host-only device cookie through crashes, Veyon Return and reboot. Omit it to force Incognito as in the kiosk research. In Incognito, issue a new pairing code after the browser process exits. To enable the optional live view, pass the exact HTTPS origin of the approved form to `-ChMeetingsOrigin`, for example `-ChMeetingsOrigin 'https://<tenant>.chmeetings.com'`. Use the same origin in the Service Desk frame configuration. Demonstrate completion with the mock form and keep the live form view-only. [Windows demo configuration](../tools/windows/README.md)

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
4. Complete a fictional mock-form session. Disconnect Veyon remote control before testing any signing. End the session, then check that the visitor cannot reopen its screens or retrieve a staff-only artifact. Start another fictional session and check that the visitor sees only the new session. For the configured ChMeetings view, check that the form loads with the demo banner and return to the desk without entering data or submitting.
5. Kill Chromium as the kiosk user or via the maintenance console. It should return within a few seconds. Restart the VM and verify LightDM autologin, Chromium startup, the selected pairing persistence behavior, the valid mock-form flow and Veyon reconnection. Confirm the ended session's screens and files stay inaccessible. End the test session and revoke the pairing before saving a reusable checkpoint.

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

### Refresh the form origin on an existing guest

On a guest built with `kiosk.conf`, sign in at the maintenance console and update `TDS_CHMEETINGS_ORIGIN` in `/etc/tds-kiosk/kiosk.conf` with the new exact HTTPS origin. Run `sudo tds-kiosk render`, then `sudo tds-kiosk restart-browser` or reboot into the kiosk from maintenance. For a legacy guest without `kiosk.conf`, edit `URLAllowlist` in `/etc/tds-kiosk/chromium-policy.json`, preserving the two demo origins. Use `https://.<tenant>.chmeetings.com:443` for the exact form host. Install the resulting policy at `/etc/chromium-browser/policies/managed/tds-kiosk.json` as `root:root` with mode `0644` and restart with `sudo -u kiosk /usr/local/bin/kiosk-return`.

Check that the configured form renders and that a forbidden destination still shows Chromium's administrative block page. End the test session and revoke test pairing before saving the offline checkpoint.

### Recover from a guest Snap Store timeout

Retry the normal provisioner first. If the guest still cannot download from the store, use an amd64 Linux system with Snap Store access to download the stable Chromium snap and its signed assertions. Inspect its `meta/snap.yaml` with `unsquashfs -cat chromium_*.snap meta/snap.yaml`. Follow each `base` and `default-provider` dependency recursively. The 2026-12-02 Chromium revision used `core26`, `cups`, `gnome-core26`, `gtk-common-themes` (which uses `bare`) and `mesa-2604`. Use a fresh directory, with one revision of each package. Include the signed `snapd` snap for a guest that needs it. [Snap offline installation](https://forum.snapcraft.io/t/download-snaps-and-install-offline/15713)

~~~bash
for name in snapd bare core26 cups gnome-core26 gtk-common-themes mesa-2604 chromium; do
    snap download "$name" --channel=latest/stable || break
done
~~~

Copy the paired `.snap` and `.assert` files into a new `signed-snap-recovery` directory under the private Windows kiosk directory. From the repository root in elevated PowerShell, attach the package-only ISO as a second DVD on the managed VM. The existing `CIDATA` DVD stays in place.

~~~powershell
Import-Module .\tools\windows\lib\TdsKiosk.psm1 -DisableNameChecking
$vm = Get-TdsManagedKioskVM
if (!$vm) { throw 'The managed kiosk VM is missing.' }
$bundle = Join-Path $kioskRoot 'signed-snap-recovery'
$iso = Join-Path $kioskRoot 'signed-snap-recovery.iso'
# Skip the image creation line if this verified recovery ISO is already staged.
New-TdsKioskSeedIso $bundle $iso -VolumeName TDS_SNAPS
Add-VMDvdDrive -VM $vm -Path $iso | Out-Null
~~~

From the guest maintenance console, first confirm the provisioner reached the snap install step. APT and the original seed are still required. Stop the provisioner, check `snap changes`, and let any in-progress install finish or explicitly abort the stalled Chromium change before retrying. Mount the recovery media read-only and have snapd validate the assertions and payloads. This example uses the dependency order for the 2026-12-02 bundle. Adjust it if the package metadata changes. Snapd will need its signed package if the guest has only the APT daemon.

~~~bash
sudo systemctl stop tds-kiosk-provision.service
snap changes
sudo install -d /mnt/tds-snaps
sudo mount -o ro,nosuid,nodev,noexec /dev/disk/by-label/TDS_SNAPS /mnt/tds-snaps
sudo bash -eu <<'EOF'
cd /mnt/tds-snaps
for name in snapd bare core26 cups mesa-2604 gnome-core26 gtk-common-themes chromium; do
    snap ack "${name}"_*.assert
    if ! snap list "$name" >/dev/null 2>&1; then
        snap install "${name}"_*.snap
    fi
done
EOF
sudo umount /mnt/tds-snaps
sudo systemctl start --no-block tds-kiosk-provision.service
~~~

Verify the provisioner succeeds and run the full graphical acceptance. Remove the recovery DVD after unmounting it and before taking `validated-kiosk`.

~~~powershell
Get-VMDvdDrive -VM $vm | Where-Object Path -eq $iso | Remove-VMDvdDrive
~~~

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

The first Chromium snap installation timed out resolving a prerequisite. The second reached the download of `core26`, retained zero bytes and failed. Direct Snap Store probes from Windows and WSL also timed out. The VM was shut down cleanly with its seed attached and its `base-OS` checkpoint preserved. On 2026-12-02 the host downloaded the signed stable packages and staged the [recovery DVD](#recover-from-a-guest-snap-store-timeout). Start the VM normally at the next coordinated window so the pending provisioner can retry on the guest's network. Inspect `snap changes` and the provisioner journal from the maintenance console. Create `validated-kiosk` only after the actual kiosk passes the graphical tests. [Latest host checks](TEST_RESULTS.md#managed-kiosk-follow-up-on-2026-12-02)

`tools/windows/tests/Test-KioskPreparation.ps1 -WithWslSchema` generates a fictional seed, exercises allowed and rejected inputs, checks ISO filenames and the volume label, and validates user-data with an existing Ubuntu WSL cloud-init. Preparation also verified the locked SHA-256 values, the signed Canonical manifest, Bash and ShellCheck, PowerShell parsing, and the unattached dynamic VHDX with its EFI boot files. Guest Chromium policy, browser certificate trust, autostart and pairing persistence still require a completed snap installation on the managed guest.

### Managed guest rehearsal on 2026-12-03

The authorized memory profile used 1,536 MiB startup, 1,024 MiB minimum and 2,048 MiB maximum with a 20% buffer. The VM started without closing any host processes for memory. The live WSL workloads and Windows demo runtime continued running. The direct Snap Store retry installed the signed Chromium 158.0.8127.88 snap, revision 3610. The staged recovery ISO was attached for the retry window and was unused.

LightDM logged into the locked `kiosk` account but initially showed a black screen. The guest process tree showed the session waiting on foreground `xfsettingsd` before reaching the browser startup. The corrected session starts it alongside the window manager and stops the browser and session processes when the window manager exits. Chromium's original policy allowed a native file picker with Ctrl+O and exposed the browser's search page with Ctrl+T. The corrected policy disables file selection and browser search, points new tabs at Service Desk in the persistent `-PersistPairing` profile and suppresses the translation prompt that covered the app's language control. The fixes were applied to the running guest. The original `base-OS` and its seed predate them. Rebuild from the corrected scripts if starting over from the base image.

| Check | Managed guest result |
| --- | --- |
| Secure Boot, maintenance access and autologin | Passed. Hyper-V firmware reported Secure Boot enabled. A temporary Hyper-V serial console accepted the maintenance login. LightDM autologged into the locked, unprivileged X11 account and Chromium presented pairing without a certificate warning. |
| Managed browser policy | Passed. A maintenance-launched Chromium profile showed the machine policies in `chrome://policy` and the snap's policy interface was connected. F12 showed a DevTools policy denial. Ctrl+L, F11 and Alt+F2 exposed no address bar or desktop launcher. Ctrl+O and Ctrl+S opened no file picker. Clicking download on an inline fictional PDF saved no file. A forbidden destination displayed Chromium's administrative block page. Ctrl+T reopened Service Desk in the persistent profile used for this rehearsal. Chromium ignores the new-tab override in the default Incognito profile, so that profile's new-tab behavior remains unverified. X11 reported a zero blanking timeout and disabled DPMS. |
| Pairing, isolation and recovery | Passed. The guest rejected a wrong code and a superseded code and came online with the current code. It rendered the first session's sample PDF, denied the staff-only URL and returned `E-SCOPE` for the old PDF in the next session and after reboot. Chromium restarted after a process kill. The pairing persisted across the kill and a full guest reboot, and the employee recorded a fresh mock-form completion after reboot. Revocation returned Chromium to pairing and it rejected a replay of the previously used code. |
| Veyon | Passed on Veyon 4.11.6. Remote view ignored a mock-form click and Remote control delivered it. Lock blocked a local click and Unlock restored input. The configured Master preset returned from the full-page mock to the real Chromium kiosk and its return-pending screen. The client failed with a missing key and the guest logged authentication failure with the wrong key. The restored key connected. UFW listed only the host-source allowance for TCP 11100, the internal listeners were loopback, the host connected, and a separate guest network namespace's source was denied. Master reconnected after updating the guest address following reboot. |
| ChMeetings | Partial in this rehearsal. The configured member link displayed the no-submit notice and the vendor sign-in screen. The return request reached staff and the welcome screen replaced the iframe. The live fields were untouched. |

Both fictional sessions ended and the test pairing was revoked. The managed VM was shut down, 2,048 MiB static memory was restored, and the temporary serial console and recovery DVD were detached. This rehearsal retained only `base-OS`.

### Public ChMeetings form follow-up on 2026-12-03

The Windows demo restarted with the owner-approved anonymous form in the private Service Desk `.env` and its exact HTTPS origin in the launcher shell's `TDS_KIOSK_FRAME_ORIGINS`. Both HTTPS health endpoints returned 200 before and after the guest test. The Service Desk administrator saw **ChMeetings 表单** marked **已启用** (Active).

The seed generator rendered a policy using the guest's existing host address and persistent pairing setting. The temporary Hyper-V serial console transferred only the generated policy. Maintenance installed it at both policy paths and restarted Chromium with `kiosk-return`. A temporary Chromium profile under the same managed policy showed the administrative block page for a forbidden origin. The temporary browser and profile were removed before normal kiosk pairing. [Policy refresh procedure](#refresh-the-form-origin-on-an-existing-guest)

The paired managed guest showed welcome and the employee console reported it online. The employee opened the configured ChMeetings entry. The real form's contents and the Service Desk no-submit notice appeared in VMConnect and in the host's Veyon Remote view. The live fields stayed untouched. The visitor selected **请求返回服务台** (Request return to Service Desk), the employee console displayed the request, and the employee restored the welcome screen. The employee ended the session, the administrator revoked pairing, and the guest returned to the pairing screen.

The VM used 1,536 MiB startup, 1,024 MiB minimum and 2,048 MiB maximum with a 20% buffer. No host application was closed to reclaim memory. After graceful shutdown, the temporary serial connection was detached and 2,048 MiB static RAM was restored. `Save-KioskCheckpoint.ps1 -Name validated-kiosk` ejected the seed and created the offline checkpoint as a child of `base-OS`. Both checkpoints are present. The guest is off and the Windows demo is running.
