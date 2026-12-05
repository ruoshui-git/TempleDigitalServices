# Set up a Windows visitor kiosk

Use a Windows 11 Home or Pro x64 PC on the approved local network. Keep a separate administrator account for staff maintenance. Choose a PC in a workgroup with its normal Windows shell. Setup refuses a domain-joined PC or one already configured with Assigned Access or Shell Launcher.

## Get the kiosk address and fingerprint

Ask the host operator to [import the site CA and start the demo with `-KioskHostLink lan`](../tools/windows/README.md#site-certificate-authority). On a trusted computer, sign in to Service Desk and open **添加设备 · Add a device**. Copy the site CA's SHA-256 fingerprint from the signed-in console and note the host's lowercase name. For a kiosk link of `https://<host>.local:8111/kiosk`, enter just `<host>` as the host name.

The kiosk PC can download the public certificate from the device setup page over plain HTTP. Use the fingerprint from the signed-in console so the installer can detect a substituted certificate. To install using a public certificate already downloaded to the kiosk PC, pass `-CertificatePath '<downloaded-certificate>'`. Keep the site CA private key and backup offline. Install the CA only for the dedicated kiosk account.

## Install and pair

Open 64-bit Windows PowerShell or PowerShell 7 as Administrator from your staff account. From the repository root, run this command with the host name and fingerprint you copied.

```powershell
.\tools\windows\Install-TdsWindowsKiosk.ps1 -HostName '<host>' -Fingerprint '<SHA-256 fingerprint>'
```

Add `-WhatIf` to validate the certificate and preview the changes. For a custom address, pass `-KioskUrl '<HTTPS kiosk URL>'`. The mock form uses the same host at the next port and the certificate download uses the preceding port. Add `-NoChMeetings` if this kiosk should block ChMeetings. Add `-NeverSleep` to keep the display on and disable sleep while plugged into AC. If Chrome is missing, setup uses winget to install it for the whole PC.

Setup creates the passwordless standard account **tdskiosk** and configures automatic sign-in. That account starts Chrome instead of the Windows desktop. Its browser policy, trusted site CA, accessibility shortcut settings, and notification settings apply to that account. Setup stores the kiosk program in `%ProgramData%\TempleDigitalServices\kiosk` and keeps the original automatic sign-in and optional power settings in an administrators-only folder.

Setup clears any existing `AutoLogonCount` so automatic sign-in does not expire. Removal restores the recorded value, including its original registry type. Windows manages other sign-in metadata such as `AutoLogonSID` and `AutoLogonChecked`.

Restart Windows. The kiosk shows **正在连接服务台… · Connecting to Service Desk…** until the host answers. Issue a fresh [pairing code](KIOSK_SETUP.md#pairing-and-acceptance) and enter it at the kiosk. Chrome keeps pairing in the kiosk account's browser profile. If you change the kiosk origin and the screen asks to pair again, issue a new code.

## Switch to a staff account

Press **Ctrl+Alt+Del**, choose **Switch user**, and sign in to your staff account. To return, use **Switch user** and select **tdskiosk**. Signing out of the kiosk normally signs it straight back in. Task Manager, Lock, and Change a password are disabled for the kiosk account.

To update the kiosk settings, rerun the install command from the administrator session. Setup stages the new files before it signs out the kiosk. If the update fails, setup restores the previous kiosk settings. If Windows also prevents restoration, setup reports the failure and keeps the recovery files in the administrators-only directory. Restart after setup finishes.

If an update was interrupted or the kiosk shows **设备维护中 · Kiosk maintenance**, switch to an administrator session and rerun the same command. Setup recovers the unfinished update before trying again. To retire the kiosk instead, run `-Remove` from that session. A profile or program recovery failure leaves automatic sign-in off so staff can still sign in. Follow the error message and keep the recovery files.

If recovery reports that kiosk credentials may have changed, rerun setup from the administrator account. Recovery keeps the kiosk account disabled and automatic sign-in off until setup finishes.

## Remove the kiosk

Switch to your staff account and open an elevated PowerShell window. From the repository root, run the following.

```powershell
.\tools\windows\Install-TdsWindowsKiosk.ps1 -Remove
```

Removal signs out **tdskiosk** and deletes its account, profile, pairing, and site CA trust. It restores the recorded sign-in and power settings and removes the kiosk program files. Chrome stays installed.

## Owner checklist

- Boot the PC and confirm that **tdskiosk** signs in automatically. With the host temporarily unavailable, check that the bilingual connecting window has no address or diagnostics. Restore the connection and check that Service Desk opens on its own.
- Pair the kiosk, reopen Chrome by closing the last tab, and restart Windows. Confirm that the console shows the same kiosk online after both restarts.
- Use fictional data to try a visitor session. Check an approved mock form. For ChMeetings, check viewing only.
- Test Windows keys, Alt+Tab, Ctrl+T, and Ctrl+Shift+I. They should have no effect. Test Ctrl+W, refresh, keyboard and wheel zoom, and normal typing. On a touch PC, check that the touch keyboard opens and works without Explorer.
- Press Ctrl+Alt+Del to check the available choices. Switch to the staff account, check its desktop and browser, then switch back. During acceptance on a test PC, run removal and confirm the previous sign-in and AC timeouts are restored and the kiosk account is gone.

The power button, Ctrl+Alt+Del with Switch user, and physical access remain available. Windows Update can restart the PC, after which the kiosk signs in again. Some Chrome settings apply only to managed PCs. The kiosk uses shortcut blocking and the URL allowlist to limit navigation on an unmanaged PC.
