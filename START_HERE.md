# Temple Digital Services · 寺院数字化服务平台

This demonstration includes **Service Desk · 双屏协同业务办理系统** for employee-guided visitor sessions and **Check Collect · 支票自助登记与移交系统** for member check registration and handover to the general secretary.

Use fictional data throughout. Use a **SAMPLE · VOID · 演示** check with a zeroed MICR line and draw a fictional mark for each signing demonstration.

## Start on Windows

Open PowerShell 7.4 or later at the repository root on Windows 11 x64. Have Git, Node.js, npm, and Google Chrome available. For a first run on a new demo data root, install the runtime, trust its local CA in the operator’s Windows user store, and seed the fictional data.

```powershell
.\tools\windows\Install-Runtime.ps1
.\tools\windows\Install-Runtime.ps1 -TrustLocalCA
.\tools\windows\Reset-DemoData.ps1
```

For a rehearsal on one computer, run `.\tools\windows\Start-Demo.ps1 -LoopbackOnly`. For phones or a kiosk VM, check the bindings with `.\tools\windows\Start-Demo.ps1 -WhatIf`. Apply the scoped firewall rules from an elevated PowerShell window, then start the demo from the operator’s regular window.

```powershell
.\tools\windows\Start-Demo.ps1 -ConfigureFirewall
```

```powershell
.\tools\windows\Start-Demo.ps1
```

For the configured live ChMeetings view on the prepared host, run `$env:TDS_KIOSK_FRAME_ORIGINS = 'https://app.chmeetings.com'` in the same PowerShell window before starting. Keep the tenant form URL in the private Service Desk configuration. The local mock works with the default launcher settings. [External form procedure](docs/DEMO_GUIDE.md#configured-chmeetings-view)

Start prints the interface links and opens the local `demo-launcher.html`. Use its member QR on the demo Wi-Fi. Use its kiosk link on a device that trusts the demo CA. Use the same `-DataRoot` throughout if you installed to a custom root. Port selection, LAN bindings, and CA and firewall removal are documented in the [Windows runtime guide](tools/windows/README.md).

To install either app by itself on a Windows host, follow the [independent deployment guide](docs/INDEPENDENT_DEPLOYMENT.md). Each package keeps its own runtime and data and serves on loopback.

## Open the interface for your role

Use the links printed by your launcher so the browser uses the right address and port. The routes below are relative to the corresponding app origin.

| Interface | App and destination | Demo account |
| --- | --- | --- |
| 员工工作台 · Employee console | Service Desk HTTPS, `/login` → `/console` | `employee@sd.example.test` |
| 访客屏 · Visitor kiosk | Service Desk HTTPS, `/kiosk` | Pair using a code issued in the employee console by `admin@sd.example.test` |
| 信众登记 · Member submission | Check Collect, location QR → `/s/demochecks` on seeded demo data | No account |
| 收集员工作台 · Collector workspace | Check Collect HTTPS, `/login` → `/collector/checks` or `/collector/batches` | `collector@cc.example.test` |
| 总秘书处 · General secretary | Check Collect HTTPS, `/login` → `/secretary/batches` | `secretary@cc.example.test` |
| Check Collect administration | Check Collect HTTPS, sign in and use the management links | `admin@cc.example.test` |

Each account uses the `TDS_DEMO_PASSWORD` from its app’s local `.env`. On Windows the files are under `%LOCALAPPDATA%\TempleDigitalServices\data\<app>\.env` by default. The Windows launcher has a **显示本机演示密码** (Show local demo password) disclosure. On WSL the files are at `apps/<app>/.env`. Keep the launcher and terminal private. Log in as collector and secretary in separate browser profiles for a handover rehearsal. Use a separate browser profile or device for the kiosk and keep its window visible.

## Run the demos

Follow the [User guide](docs/USER_GUIDE.md) for role-by-role operation, including first-time kiosk pairing. The [Demo guide](docs/DEMO_GUIDE.md) has timed scripts for the external form, guided registration, and check handover, plus a phone rehearsal and troubleshooting.

Stop the Windows demo with this command.

```powershell
.\tools\windows\Stop-Demo.ps1
```

To restore the starting state, reset and restart. Reset stops both apps, erases their demo databases and private storage, and reseeds the fictional data. Restart refreshes the launcher.

```powershell
.\tools\windows\Reset-DemoData.ps1
.\tools\windows\Start-Demo.ps1
```

For a loopback rehearsal under WSL, use `tools/dev/dev.sh --demo` after [setting up the development environment](docs/DEVELOPMENT.md#run-a-loopback-rehearsal). It prints the interface links and the path to the member QR SVG. Stop with Ctrl+C and run the same command again for fresh demo data. Use Windows for the LAN phone and kiosk VM setup.

For the verified desktop rehearsal, open the visitor kiosk in a separate browser profile on Windows and pair it from the administrator’s console. The dedicated Hyper-V guest booted and reached both trusted HTTPS services. Its Chromium installation stopped when the Snap Store download timed out. Veyon remote control and locking passed on a disposable Linux desktop. For guest recovery and the remaining Chromium and Veyon Master checks, see the [Hyper-V kiosk and Veyon guide](docs/KIOSK_SETUP.md).

Before a handoff, review the [Test results](docs/TEST_RESULTS.md), [Known limitations](docs/KNOWN_LIMITATIONS.md), [Security notes](docs/SECURITY.md), [Acceptance criteria](docs/project/ACCEPTANCE_CRITERIA.md), and [Delivery checklist](docs/project/DELIVERY_CHECKLIST.md). Use the [owner feedback walkthrough](docs/DEMO_GUIDE.md#owner-feedback-walkthrough) to record decisions and follow-up actions. Use [Production readiness](docs/PRODUCTION_READINESS.md) to track gates for any future deployment with real data.
