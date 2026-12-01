# Project state

Updated 2026-12-01 by the Windows root agent.

## Application baseline

Both applications completed M4a. Windows and WSL results for the integrated application baseline and the remaining device checks are recorded in [TEST_RESULTS.md](../TEST_RESULTS.md). The repository is public. Use fictional data and keep machine settings in ignored local files.

## Live integration

- Windows root work continues on `t3/root-kiosk-validation`. The kiosk build scripts are integrated and Veyon Master setup completed on this host. The integration WSL profile is 7 GiB and 8 logical processors.
- The Gen2 kiosk VM booted Ubuntu from its expanded disk on the Default Switch with Secure Boot and a private NoCloud seed. The offline `base-OS` checkpoint exists. Ten Windows kiosk preparation assertions passed. The guest journal confirmed Xubuntu package installation. An early diagnostic shutdown interrupted the first package installation. The root retained a diagnostic checkpoint and restarted provisioning from the offline base.
- A later first boot identified a Veyon autostart failure while the service was masked. The failed guest is retained offline under a diagnostic name. Commit `1733156` gates service startup on completed key setup. The replacement guest booted and accepted a maintenance login after correcting the local password hash input.
- In Windows Chrome, the canonical form returned HTTP 200 on iframe navigation, the local no-submit banner appeared, staff received the return request, the external frame closed, and the session ended. The mock remains the completion demonstration.
- Guest maintenance login, trusted HTTPS for both guest demo origins, the host-only Veyon firewall rule, the locked kiosk account, and host Veyon directory registration passed. The signed Chromium snap download stalled on its core26 prerequisite after the Snap Store timed out. Live graphical acceptance and the validated checkpoint are pending. Keep the release tag pending until final application regression, review dispositions and delivery checks are recorded.

## Review and handover

The independent M5 source review at `cf82344` identified three Check Collect findings (purpose rename, PDF integrity at handover and blank signature) and one Service Desk interrupted-signature cleanup finding. The independent accessibility review found agreement reader keyboard/screen-reader navigation and draft expiry warning gaps. Worktree assignments are recorded in [TASK_LEDGER.md](TASK_LEDGER.md). The UX and handover documentation review is integrated at `aab86c8`. Check Collect fixes at `0730116` and Service Desk cleanup at `b3308f3` passed the combined WSL quality gate at `17e7f8e` with 140 Service Desk tests and 167 Check Collect tests. Acceptance matrix review is integrated at `79dfb6a`.

See [DECISIONS.md](DECISIONS.md) for approvals including D-011, [KIOSK_SETUP.md](../KIOSK_SETUP.md) for VM acceptance, and [DELIVERY_CHECKLIST.md](DELIVERY_CHECKLIST.md) for final handover.
