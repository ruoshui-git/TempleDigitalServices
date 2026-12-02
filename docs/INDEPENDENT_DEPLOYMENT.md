# Independent Windows deployments

Export Temple Service Desk or Temple Check Collect from a committed revision and install it in a separate folder on a Windows 11 x64 host. Each export includes the selected Laravel app, shared design source, pinned dependency information and the Windows scripts. The Service Desk export includes its local mock form. Both apps use fictional demo data.

## Export and install

Use PowerShell 7.4 or later. The export machine needs Git. The installation machine needs Node.js and npm and an installed Google Chrome for PDF generation. Installation downloads the pinned FrankenPHP and PHP bundle, Composer and CJK fonts and verifies their hashes. It also downloads the dependencies from the Composer and npm lockfiles. Allow internet access to these sources during installation.

From the repository root, export the app you want. Use a new local directory for each export. `-Revision` defaults to the current commit.

```powershell
.\tools\windows\Export-Standalone.ps1 -App service-desk -Destination C:\Demos\ServiceDesk
.\tools\windows\Export-Standalone.ps1 -App check-collect -Destination C:\Demos\CheckCollect
```

Copy the exported folder to the installation machine if needed. Keep its `apps`, `docs`, `infra`, `packages`, `tools` and `standalone.json` together. Open a regular PowerShell window in the exported folder and run the installer and seeder.

```powershell
.\tools\windows\Install-Runtime.ps1
.\tools\windows\Reset-DemoData.ps1
```

The installer creates the app's private runtime, database, `.env`, storage and local CA under `runtime-data` in the package. The first install generates a separate application key and demo password. Keep a fresh source export for transfers and keep the installed folder at the same absolute path. The runtime includes absolute paths and local credentials.

## Start and use the app

Choose free ports. The examples use port bases `8490` for Service Desk and `8495` for Check Collect. Both deployments bind only to `127.0.0.1`. A regular PowerShell window can start them directly after installation. The running servers use their bundled FrankenPHP and PHP, and use installed Chrome for PDFs.

```powershell
.\tools\windows\Start-Demo.ps1 -PortBase 8490 -WhatIf  # ServiceDesk folder
.\tools\windows\Start-Demo.ps1 -PortBase 8490         # ServiceDesk folder
.\tools\windows\Start-Demo.ps1 -PortBase 8495         # CheckCollect folder
```

| App | Loopback listeners |
| --- | --- |
| Service Desk | Base for HTTP redirect, base + 1 for employee and kiosk HTTPS, base + 2 for mock form HTTPS |
| Check Collect | Base for member HTTP, base + 1 for staff and member HTTPS |

Add `-NoOpen` to start without opening the launcher. The private `runtime-data\demo-launcher.html` shows the selected app's links and demo accounts, including its password in an expandable section. Service Desk includes the kiosk pairing procedure. Check Collect includes the seeded member location link and QR code. A phone scanning a loopback QR reaches the phone itself. Use the [combined Windows demo](https://github.com/ruoshui-git/TempleDigitalServices/blob/main/tools/windows/README.md) for the LAN and Hyper-V kiosk procedure.

Startup verifies HTTPS using the CA file directly. To use HTTPS in the browser, authorize trust in the Windows account that will open the site. Trust applies to the selected package's CA.

```powershell
.\tools\windows\Install-Runtime.ps1 -TrustLocalCA
```

For a command-line health check without changing browser trust, use the selected package's CA file. For Check Collect in the example, use `8496` instead.

```powershell
curl.exe -q --fail --noproxy '*' --ssl-revoke-best-effort --cacert .\runtime-data\caddy\pki\authorities\local\root.crt https://127.0.0.1:8491/up
```

## Stop, reset or retire a package

Run the lifecycle commands from the package you intend to operate. `Stop-Demo.ps1` validates the process identity recorded in that package before stopping it. Reset stops that package and recreates its SQLite database and private app storage with the fictional seed data. Existing runtime credentials stay in place.

```powershell
.\tools\windows\Stop-Demo.ps1
.\tools\windows\Reset-DemoData.ps1  # Optional. Discards the selected package's demo records.
.\tools\windows\Install-Runtime.ps1 -Untrust  # If retiring a package whose CA was trusted.
```

For a fresh revision, export and install into a separate folder. To retire an old package, stop it and remove its recorded CA trust before deleting the folder. For startup errors, check the selected package's `runtime-data\logs` and confirm that the chosen ports are free. The installer stamps the `standalone.json` commit in the app's private configuration for diagnostics. Keep the package source as exported so the stamp continues to identify it.
