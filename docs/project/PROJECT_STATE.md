# Project state

> The M10 and earlier records are historical. Veyon and top-level external forms were retired by D-026.

Updated 2026-12-04.

## M14 pasted ChMeetings links, Windows kiosk and kiosk keyboard (closed 2026-12-04)

Under D-030, CONTRACTS v1.8 and kiosk-install v1.6 (SD-30 to SD-32, KI-15, KI-16):
- **ChMeetings links:** administrators paste any ChMeetings link on **外部表单 · External forms**. `chmeetings.com` and its subdomains are frameable without `TDS_KIOSK_FRAME_ORIGINS`. A migration carries the old `.env` link into the `chmeetings` entry, and reset keeps the links.
- **Windows kiosk:** `Install-TdsWindowsKiosk.ps1` turns a Windows 11 Home or Pro PC into a Chrome kiosk for a passwordless `tdskiosk` account. It uses a supervising shell and a keyboard hook, and updates are journaled so an interrupted one can be recovered.
- **Kiosk screen and browser:** the Linux kiosk swallows the tab-opening shortcuts while zoom stays. The kiosk has text-size buttons. Native validation messages follow the page language.
- **Host bootstrap:** `Install-TdsHost.ps1` sets up a new host.

The independent review and three re-checks are closed (M14R to M14R4).

Still open:
- the Windows kiosk on a new Windows 11 Home VM or a real PC;
- Linux shortcut grabs on a kiosk VM or the Lenovo;
- the owner checks in [TEST_RESULTS.md](../TEST_RESULTS.md#m14-pasted-chmeetings-links-windows-kiosk-and-kiosk-keyboard).

See [TASK_LEDGER.md](TASK_LEDGER.md#m14-pasted-chmeetings-links-windows-kiosk-and-kiosk-keyboard).

## M13 quiet kiosk console and battery display (closed 2026-12-04)

The owner's first Lenovo install showed system messages printing over the first-boot Wi-Fi and host-name screens. M13 quiets the console while those screens and the maintenance menus are open and boots the kiosk quietly (KI-14). It also shows the battery: on the kiosk screen where the browser reports one, in the console beside the workstation's presence, and in `tds-kiosk status` (SD-29). See D-029, CONTRACTS v1.7, kiosk-install v1.5 and [TASK_LEDGER.md](TASK_LEDGER.md#m13-quiet-kiosk-console-and-battery-display). The same day, root fixed USB stick build bugs found on the owner's PNY stick (`4e07a63`, `752e2aa`): removable media stay MBR after `Clear-Disk`, and they do not support `NoDefaultDriveLetter`. Later, a stick volume briefly held by another program failed the build on the first lock refusal; the volume locks now retry sharing errors for about ten seconds and report the Windows reason (`4247e4d`). The real stick was rebuilt and its settings-only update verified. M13 merged after an independent review; root fixed a console-restore signal race and GRUB quoting (`eb19042` to `01dd535`). Chromium hides a full battery on a charger (documented limit). Owner checks remain: reinstall the Lenovo from a rebuilt stick, watch the first-boot screens and maintenance output, and compare battery readings on battery and on the charger. [M13 test results](../TEST_RESULTS.md#m13-quiet-kiosk-console-and-battery-display)

## M12 portable host trust and browser kiosks (closed 2026-12-04)

One site certificate authority shared by every Windows host lets a Linux kiosk move between hosts with `tds-kiosk set-host` and a fresh pairing code. `tds-kiosk import-settings` replaces the trusted authority without reinstalling, and `-ReplaceSiteCA` retires the old root on Windows (D-027, D-028, CONTRACTS v1.6.1, kiosk-install v1.4.1). iPhone, iPad and Android devices run the kiosk as a home-screen web app with an offline connecting page and a screen wake lock. The console page **添加设备 · Add a device** and the host's `/device-setup/` page guide staff to verify the site CA before installing it. The fresh-media VM gate verified host-name confirmation, a same-authority host move, settings import and recovery. Owner checks remain: create the real site CA, build and install the Lenovo stick, and run the brief iPhone test (profile screen before install, Safari scroll, then remove the profile). Android is unverified. [M12 test results](../TEST_RESULTS.md#m12-portable-host-trust-and-browser-kiosks)

## M11 retire Veyon (closed 2026-12-04)

The kiosk is now a locked-down Chromium kiosk without Veyon (D-026, CONTRACTS v1.5, kiosk-install v1.3). Staff supervise through the console mirror and in person. The hardware-profile Gen2 guest verified offline installation, trusted LAN pairing, the local connecting page, recovery within 30 seconds and no TCP listener outside loopback. A fresh install from media rebuilt after the review fixes showed the connecting page 7.0 s after a disconnect and Service Desk 5.4 s after reconnecting. Service Desk uses iframe-only external forms. Owner acceptance on the laptop and the temple network remains open, as for M10. [M11 test results](../TEST_RESULTS.md#m11-kiosk-recovery-and-iframe-only-external-forms)

## M10 physical kiosk install (closed 2026-12-03)

A Windows-built USB stick installs the locked-down Chromium and Veyon kiosk on a physical x64 UEFI PC (D-022 to D-025, KI-1 to KI-10, [kiosk-install contract v1.2](contracts/kiosk-install.md)). Owner steps are in [KIOSK_PHYSICAL_SETUP.md](../KIOSK_PHYSICAL_SETUP.md).
- **Verified in Hyper-V Gen2 VMs:**
  - install and connection: offline install, first-boot screens, `.local` host discovery with HTTPS proof, cable mode with Wi-Fi backup failover;
  - maintenance: the password-gated boot menu, the maintenance boot entry and `tds-kiosk`;
  - Veyon view and key denial.
- **Reviews:** three independent review rounds (M10R, M10R2, M10R3) are closed. Two timing residuals are accepted in D-025.
- **Still open, owner acceptance:**
  - the physical USB stick, laptop firmware, Wi-Fi and lid behavior;
  - the temple network and live ICS;
  - boot-password rotation.
- **Before building a real stick:** the private `grub.key` is an agent test key; replace it.

See [TASK_LEDGER.md](TASK_LEDGER.md#m10-physical-kiosk-install).

## Application baseline

Both applications completed the M5 application and accessibility fixes and are published as the fictional-data desktop demo `v0.1.0-demo`. [Tagged source](https://github.com/ruoshui-git/TempleDigitalServices/tree/v0.1.0-demo) Windows and WSL results for the integrated application baseline and the remaining device checks are recorded in [TEST_RESULTS.md](../TEST_RESULTS.md). The repository is public. Use fictional data and keep machine settings in ignored local files.

## Live integration

- The Windows integration work was prepared on `t3/root-kiosk-validation` and fast-forwarded into `main`. The kiosk build scripts are integrated and Veyon Master setup completed on this host. The integration WSL profile is 7 GiB and 8 logical processors.
- The Gen2 kiosk VM booted Ubuntu from its expanded disk on the Default Switch with Secure Boot and a private NoCloud seed. The offline `base-OS` checkpoint exists. Thirteen Windows kiosk preparation assertions passed, including installed cloud-init schema validation. The guest journal confirmed Xubuntu package installation. An early diagnostic shutdown interrupted the first package installation. The root retained a diagnostic checkpoint and restarted provisioning from the offline base.
- A later first boot identified a Veyon autostart failure while the service was masked. The failed guest is retained offline under a diagnostic name. Commit `1733156` gates service startup on completed key setup. The replacement guest booted and accepted a maintenance login after correcting the local password hash input.
- In Windows Chrome, the configured iframe navigation returned HTTP 200, the local no-submit banner appeared, staff received the return request, the external frame closed, and the session ended. The mock remains the completion demonstration.
- On 2026-12-03 the managed guest installed signed Chromium directly from the Snap Store. It passed local HTTPS, pairing, record isolation, browser policy, restart recovery, and Veyon operations and denials. The first rehearsal reached the member sign-in page. The follow-up used the owner-approved anonymous tenant form under CONTRACTS v1.4. The live form and no-submit notice rendered in the iframe and in Veyon Remote view, and the visitor returned to welcome through the employee console. The test pairing was revoked and the offline `validated-kiosk` checkpoint was created. The guest is off at 2 GiB static RAM and the Windows demo is running. [Managed guest follow-up](../KIOSK_SETUP.md#public-chmeetings-form-follow-up-on-2026-12-03)

## Review and handover

The independent M5 source review at `cf82344` identified three Check Collect findings (purpose rename, PDF integrity at handover and blank signature) and one Service Desk interrupted-signature cleanup finding. The independent accessibility review found agreement reader keyboard/screen-reader navigation and draft expiry warning gaps. Worktree assignments are recorded in [TASK_LEDGER.md](TASK_LEDGER.md). The UX and handover documentation review is integrated at `aab86c8`. Check Collect fixes at `0730116` and Service Desk cleanup at `b3308f3` passed the combined WSL quality gate at `17e7f8e` with 140 Service Desk tests and 167 Check Collect tests. Acceptance matrix review is integrated at `79dfb6a`. The keyboard acknowledgment and member expiry warning were integrated at `a9feac9`. The final Windows and WSL runs each passed 307 application tests and 22 browser tests. WSL lint, formatting, types and 112 contract probes passed. Windows verified 58 safety checks, 30 parallel cold requests and exact native PDF text and pixels. All three hosted CI jobs passed. The operator runtime was restarted with the startup corrections and its demo data preserved.

The [published release CI record](../TEST_RESULTS.md#published-release-ci) lists the passing tag and `main` runs alongside the same-commit branch run that failed the password-confirmation redirect check.

Post-release repairs cover collector review and assignment, member re-signing, kiosk screen mirroring, overlapping staff requests, independent deployment and diagnostics. The corrected application revision `d27a277` passed 317 Pest tests and 23 Playwright tests on each of Windows and WSL. The managed kiosk follow-up passed 17 preparation and 58 Windows demo safety checks. Physical devices, paper handover, hands-on accessibility and the owner walkthrough remain open. [Combined results and outstanding acceptance](../TEST_RESULTS.md#combined-post-release-software-acceptance)

See [DECISIONS.md](DECISIONS.md) for approvals including D-011, [KIOSK_SETUP.md](../KIOSK_SETUP.md) for VM acceptance, and [DELIVERY_CHECKLIST.md](DELIVERY_CHECKLIST.md) for final handover.
