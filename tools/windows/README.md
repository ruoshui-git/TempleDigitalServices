# Native Windows demo

Run these commands from the repository root in PowerShell 7.4 or later on Windows 11 x64. Have Git, Node.js and npm available in the shell, and install Google Chrome. The installer uses the pinned PHP bundled with FrankenPHP. It verifies the runtime ZIP, Composer PHAR and both PDF fonts against `tools/runtime.lock.json`, then installs the locked dependencies, builds both frontends and migrates both databases.

~~~powershell
.\tools\windows\Install-Runtime.ps1
.\tools\windows\Reset-DemoData.ps1
.\tools\windows\Start-Demo.ps1 -WhatIf
.\tools\windows\Start-Demo.ps1
.\tools\windows\Stop-Demo.ps1
~~~

The default root is `%LOCALAPPDATA%\TempleDigitalServices`. Pass `-DataRoot 'D:\path with spaces\演示'` to install, start, stop or reset an isolated instance. Use the same full local path, with its on-disk spelling and no trailing separator, for each command. The root contains `data\<app>\.env`, `demo.sqlite`, private Laravel storage and logs, the runtime, Caddy CA, process logs and PID files. The installer restricts the root to the operator, SYSTEM and Administrators. Reinstalling verifies the extracted runtime against the pinned ZIP and retains application keys, demo passwords and existing demo records. Run Install again before using the updated scripts on a root created by the original installer. The apps define separate `__Host-tds_sd` and `__Host-tds_cc` staff cookies. The installer records the Windows host’s IANA display time zone in each `.env`.

Service Desk listens on HTTPS `8111`. With a site CA, HTTP `8110` serves the device setup page and public certificate and redirects other paths to HTTPS. Check Collect listens on HTTPS `8121`. HTTP `8120` serves `/s/*` and built assets and redirects all other paths to HTTPS. The fictional `/mock-form` uses its own HTTPS origin at `8112`. Start binds to loopback and the IPv4 addresses of active Wi-Fi and Hyper-V Default Switch adapters. Use `-LoopbackOnly` to bind only to `127.0.0.1`, `-PortBase 8370` for the alternate port block `8370/8371/8372/8380/8381`, and `-NoOpen` to generate the launcher without opening a browser.

Start compiles the Blade templates for both apps in their private storage before opening listeners. Laravel reads each app's local `.env` and the selected listener and member origins at runtime.

The launcher is the private local file `demo-launcher.html`. It lists demo accounts, reveals each app's password from its local `.env` on demand, and explains how an admin issues a kiosk pairing code. The member QR and links open `/s/{slug}` for an active collection location. Check Collect selects the seeded fictional location when active and otherwise selects the first active location by slug. Run `Reset-DemoData.ps1` to provision both apps before starting. The launcher lists every eligible Wi-Fi and Default Switch IPv4 address with a kiosk link and a member HTTP link for each. Staff links open the apps’ sign-in pages over loopback HTTPS.

The member QR defaults to Wi-Fi HTTP, or loopback HTTP when no eligible Wi-Fi address is present. The primary kiosk link defaults to the Default Switch. Use `Start-Demo.ps1 -LanAddress <ip>` to select the same eligible address for both. To select the member origin independently, pass `-MemberOrigin <origin>` or set `TDS_MEMBER_ORIGIN` before starting. Supply the exact scheme, eligible address and Check Collect listener port. For example, with a fictional Wi-Fi address, `-MemberOrigin 'http://192.0.2.20:8120'` leaves staff on `https://127.0.0.1:8121`. Member HTTPS requires the phone to trust the demo CA. Check Collect uses the selected origin for correction and replacement links and permits member writes from all enabled Check Collect listener origins.

On both Check Collect listeners, Caddy caps member JSON at 1 MiB and single-photo multipart bodies at 9 MiB. The HTTPS staff quick-entry route allows 17 MiB for its two-photo multipart body. Oversized bodies receive HTTP 413 with `E-IMG-SIZE`.

The mock form follows the primary kiosk address. For ChMeetings, sign in as the Service Desk administrator, open **外部表单** (External forms), paste the approved HTTPS link into an entry and activate it. Use `TDS_KIOSK_FRAME_ORIGINS` for additional origins outside ChMeetings. [Demo procedure](../../docs/DEMO_GUIDE.md#paste-a-chmeetings-link)

## Quick install on a new PC

On Windows 11 x64, save [Install-TdsHost.ps1](Install-TdsHost.ps1) and run it from a regular PowerShell window. It installs the prerequisites, clones the repository, sets up the demo, seeds fictional data on first install and starts the apps. Pass `-SiteCA '<private backup path>.pfx'` if the host will serve kiosks that use the shared site CA. Pass `-ConfigureFirewall` to set up LAN access.

~~~powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\Install-TdsHost.ps1
~~~

## Host setup

For physical or browser kiosks, configure the [site certificate authority](#site-certificate-authority) before building media or starting device setup.

For a runtime using a per-host CA, install the runtime first. To trust the generated CA in the **demo operator’s** Windows user account, run this from that user’s regular PowerShell window. The root certificate is at `caddy\pki\authorities\local\root.crt` beneath the data root.

~~~powershell
.\tools\windows\Install-Runtime.ps1 -TrustLocalCA
.\tools\windows\Install-Runtime.ps1 -Untrust  # Remove this CA before deleting its runtime root.
~~~

Untrust uses the thumbprints recorded under the runtime root, so it also works after the CA file has been removed. If the CA was trusted before these scripts recorded thumbprints, remove that earlier trust through the Windows certificate manager.

### Site certificate authority

Create the site CA once for all the Windows hosts that serve visitor kiosks. Run `New-SiteCA.ps1` with a new path outside the repository, and keep the encrypted `.pfx` backup offline. The hidden prompt asks for a password of at least 12 characters twice. Keep the password separate from the backup.

```powershell
.\tools\windows\New-SiteCA.ps1 -BackupPath '<private backup path>.pfx'
```

Stop the demo on each host before importing. Run the import as the Windows user who runs the demo. `-SiteCA` installs the certificate and key into that host's private runtime and trusts the site CA in the operator's Windows account. Use the same `-DataRoot` as usual if you installed into a custom root.

```powershell
.\tools\windows\Install-Runtime.ps1 -SiteCA '<private backup path>.pfx'
```

Re-importing the same site CA preserves the installed authority. Both full USB builds and `-SettingsOnly` require a site CA. `New-KioskVM.ps1` warns and continues with a per-host CA for Hyper-V tests. Use `-ReplaceSiteCA` with `-SiteCA` when intentionally moving a runtime to a different site authority. The import removes the previous site root from the operator’s `CurrentUser\Root` store by thumbprint. Build settings media with the new CA and run `sudo tds-kiosk import-settings` on each Linux kiosk. On dedicated browser kiosks, remove the retired authority and verify the new certificate before enabling trust. Restart the demo when the import finishes. It issues a new short-lived leaf for its host names and IPs. The authority permits `.local`, `localhost` and the agreed private IPv4 ranges. If start rejects an address, use a supported network address before restarting.

If a Linux kiosk reports that its settings import rollback failed, keep the root-only recovery directory named by the command. It holds the snapshot of the previous trust and settings. [Kiosk maintenance](../../docs/KIOSK_PHYSICAL_SETUP.md#import-a-replacement-ca-or-browser-settings)

For browser kiosks on the LAN, start with `Start-Demo.ps1 -KioskHostLink lan`. Use **添加设备 · Add a device** in the signed-in console for the setup QR and the fingerprint. The QR opens the HTTP setup page on the LAN host name when Wi-Fi is available. With `-KioskHostLink switch`, the launcher uses the Default Switch address when available. Caddy serves the setup page and the public DER certificate with `Cache-Control: no-store` on the normal Service Desk HTTP and HTTPS listeners. Staff verify the downloaded certificate fingerprint before enabling trust. The direct-cable link provides kiosk and mock HTTPS access without device setup. [Device setup guide](../../docs/DEVICE_KIOSK_SETUP.md)

Apply the scoped inbound firewall rules from an **elevated** PowerShell window. With a custom root or port block, supply the same `-DataRoot` and `-PortBase` used to start the demo. Run the rule command again if the adapter addresses change. Normal start and stop run from the operator’s regular shell.

~~~powershell
.\tools\windows\Start-Demo.ps1 -ConfigureFirewall -WhatIf
.\tools\windows\Start-Demo.ps1 -ConfigureFirewall
.\tools\windows\Start-Demo.ps1 -RemoveFirewall -WhatIf
.\tools\windows\Start-Demo.ps1 -RemoveFirewall
~~~

Wi-Fi rules use Private plus Domain when Windows reports a domain-authenticated adapter. The Default Switch rule uses Public and is restricted to that interface, its current IPv4 address and its subnet. Both commands scope rule changes to the given data root and port block.

## Linux kiosk settings media

A stick built with `New-KioskUsb.ps1` allows ChMeetings by default. Pass `-NoChMeetings` to block it. For an installed kiosk running v1.6, refresh the stick using `-SettingsOnly`, then run `sudo tds-kiosk import-settings` at the kiosk's maintenance console. The v1.6 importer accepts older settings media, ignores the legacy `TDS_CHMEETINGS_ORIGIN` value and defaults to allowing ChMeetings. Reinstall a kiosk running pre-v1.6 software from current media to get the new browser policy and shortcut handling. [Physical kiosk settings import](../../docs/KIOSK_PHYSICAL_SETUP.md#import-a-replacement-ca-or-browser-settings)

## Fictional data reset and tests

`Reset-DemoData.ps1` validates both configured app directories and their app- and root-bound `.tds-demo-data` markers before stopping either app. It recreates SQLite and storage, migrates and runs each available `DemoSeeder`. A Service Desk reset exports and restores saved ChMeetings entries. Use `-App service-desk` or `-App check-collect` to reset one app. The seeder uses the generated `TDS_DEMO_PASSWORD` in each app’s local `.env`. Restart to refresh the launcher after reset.

~~~powershell
.\tools\windows\Reset-DemoData.ps1
.\tools\windows\Start-Demo.ps1
.\tools\windows\Stop-Demo.ps1
.\tools\windows\Run-AcceptanceTests.ps1
~~~

Acceptance builds the committed HEAD in a temporary detached worktree with disposable demo data. It runs both Pest suites, renders the 120-row Chinese PDF fixture in native Chrome (60 seconds per app), checks the FPDI derivative, and runs the seeded demo walkthroughs and browser regressions in Playwright. The suite uses fictional URLs and intercepts ChMeetings requests in the browser. It also checks the member URL in the generated launcher, captures the zh-CN launcher and landing page, and exercises declared and chunked body limits on both Check Collect listeners. With `uv`, the PDF verifier checks raster and glyph equivalence. With bundled PHP alone, it checks page counts and extracted text, with raster and glyph checks omitted. The runner writes PDF and browser evidence to `artifacts\windows\smoke-c` by default and installs the pinned browsers in the current user’s Playwright cache. Use `-PortBase` for a free loopback port block and `-ArtifactDirectory` to choose the evidence folder. Start checks HTTPS with the local CA file, and Playwright uses its per-context certificate setting. Run `.\tools\windows\tests\Test-DemoSafety.ps1` for the fictional LAN-origin validation checks.

Before Playwright, acceptance sends 10 concurrent requests each to both staff sign-in pages and the active member page. Failed startup requests report the HTTP status and any available `error_id`. On failure, the runner stops the servers and preserves the private runtime at the path printed in the warning. Look up the ID in `data\<app>\storage\logs\security.jsonl` for the exception class and safe error code. Delete the retained runtime after diagnosis.

Use `Install-Runtime.ps1 -IncludeDev` to install the locked Pest and PHP analysis dependencies for a manual test run.

Run `Test-SiteCA.ps1` for the CA, backup and mocked Windows trust checks. Add `-WithWslOpenSsl` for independent OpenSSL checks and `-FrankenPhp <path-to-frankenphp.exe>` for loopback HTTP and HTTPS route checks. The default route ports are 8340–8342. Use `-RoutePortBase` to select another free block of three consecutive ports.
