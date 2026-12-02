# Project state

Updated 2026-12-01 by the Windows root agent.

## Application baseline

Both applications completed the M5 application and accessibility fixes and are published as the fictional-data desktop demo `v0.1.0-demo`. [Tagged source](https://github.com/ruoshui-git/TempleDigitalServices/tree/v0.1.0-demo) Windows and WSL results for the integrated application baseline and the remaining device checks are recorded in [TEST_RESULTS.md](../TEST_RESULTS.md). The repository is public. Use fictional data and keep machine settings in ignored local files.

## Live integration

- The Windows integration work was prepared on `t3/root-kiosk-validation` and fast-forwarded into `main`. The kiosk build scripts are integrated and Veyon Master setup completed on this host. The integration WSL profile is 7 GiB and 8 logical processors.
- The Gen2 kiosk VM booted Ubuntu from its expanded disk on the Default Switch with Secure Boot and a private NoCloud seed. The offline `base-OS` checkpoint exists. Thirteen Windows kiosk preparation assertions passed, including installed cloud-init schema validation. The guest journal confirmed Xubuntu package installation. An early diagnostic shutdown interrupted the first package installation. The root retained a diagnostic checkpoint and restarted provisioning from the offline base.
- A later first boot identified a Veyon autostart failure while the service was masked. The failed guest is retained offline under a diagnostic name. Commit `1733156` gates service startup on completed key setup. The replacement guest booted and accepted a maintenance login after correcting the local password hash input.
- In Windows Chrome, the canonical form returned HTTP 200 on iframe navigation, the local no-submit banner appeared, staff received the return request, the external frame closed, and the session ended. The mock remains the completion demonstration.
- Guest maintenance login, trusted HTTPS for both guest demo origins, the host-only Veyon firewall rule, the locked kiosk account, and host Veyon directory registration passed. The signed Chromium snap download stalled on its core26 prerequisite after the Snap Store timed out. A disposable Linux desktop passed Veyon view/control, lock/unlock, CLI application launch and denial checks. A graphical rehearsal on the managed Chromium guest and its validated checkpoint are pending. The managed guest is stopped with the private seed attached for a later provisioning retry.

## Review and handover

The independent M5 source review at `cf82344` identified three Check Collect findings (purpose rename, PDF integrity at handover and blank signature) and one Service Desk interrupted-signature cleanup finding. The independent accessibility review found agreement reader keyboard/screen-reader navigation and draft expiry warning gaps. Worktree assignments are recorded in [TASK_LEDGER.md](TASK_LEDGER.md). The UX and handover documentation review is integrated at `aab86c8`. Check Collect fixes at `0730116` and Service Desk cleanup at `b3308f3` passed the combined WSL quality gate at `17e7f8e` with 140 Service Desk tests and 167 Check Collect tests. Acceptance matrix review is integrated at `79dfb6a`. The keyboard acknowledgment and member expiry warning were integrated at `a9feac9`. The final Windows and WSL runs each passed 307 application tests and 22 browser tests. WSL lint, formatting, types and 112 contract probes passed. Windows verified 58 safety checks, 30 parallel cold requests and exact native PDF text and pixels. All three hosted CI jobs passed. The operator runtime was restarted with the startup corrections and its demo data preserved.

The [published release CI record](../TEST_RESULTS.md#published-release-ci) lists the passing tag and `main` runs alongside the same-commit branch run that failed the password-confirmation redirect check.

Post-release repairs cover collector review and assignment, member re-signing, kiosk screen mirroring, overlapping staff requests, independent deployment and diagnostics. The corrected application revision `d27a277` passed 317 Pest tests and 23 Playwright tests on each of Windows and WSL. The managed guest is off with its signed recovery media staged. Hyper-V reported 1,646 MiB available for its 2,048 MiB startup allocation after software acceptance. Guest validation requires a coordinated host window. Physical devices, paper handover, hands-on accessibility and the owner walkthrough remain open. [Combined results and outstanding acceptance](../TEST_RESULTS.md#combined-post-release-software-acceptance)

See [DECISIONS.md](DECISIONS.md) for approvals including D-011, [KIOSK_SETUP.md](../KIOSK_SETUP.md) for VM acceptance, and [DELIVERY_CHECKLIST.md](DELIVERY_CHECKLIST.md) for final handover.
