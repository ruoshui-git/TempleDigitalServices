# Known limitations

These two applications are proofs of concept for fictional data. Production use with real member or financial data requires the controls and ownership decisions in [Production readiness](PRODUCTION_READINESS.md).

## Transport and custody

- **Member HTTP (D-010).** Windows LAN demo links use HTTP by default for Check Collect member pages and their assets. Phone traffic, including photos, signing data, and correction credentials, is visible to anyone able to observe the connection. Use only the approved demo network and fictional data. Staff and kiosk access use HTTPS with the demo CA. Production requires trusted HTTPS across all interfaces.
- **Photos and matching (CC-10/11/18).** Validation checks file format, size, and dimensions. The collector examines legibility, authenticity, and discrepancies by comparing the paper with the registration in the workspace. The POC has no OCR, AI inspection, or fraud checks. HEIC is unsupported. Use a new photo or a JPEG when a phone’s photo picker produces an unsupported file.
- **Exports (CC-22/24).** The archive ZIP is protected by role authorization and export audit on the server. The downloaded ZIP is unencrypted. Store and share it using approved private handling.

## Signing and external forms

- **Signature accessibility (D-019).** The signature canvas requires a pointer, touch, or pen for drawing. Members who cannot draw can use collector quick entry with staff attestation. The kiosk asks the visitor to contact an employee for help. An accessible non-canvas visitor signing route remains open for owner review.
- **Signing assurance (SD-20–24).** The application binds the signature to the reviewed content. Identity verification, biometrics, and production e-signature assurance are outside this POC. Veyon control can inject pointer input at the OS level. End remote control before visitor signing, and resume it only when signing has finished. If remote input was needed mid-step, restart signing with the visitor. See the [signing procedure](SECURITY.md#threat-model-and-operating-limits).
- **ChMeetings (D-011, SD-17–19).** The configured live form is iframe-only and view-only by procedure. The banner **演示用途：请勿提交** (Demo only. Do not submit.) reminds operators that the iframe can still send a submission. The separate fictional mock demonstrates completion. Live embedding and return require verification with the owner’s configuration. Third-party form fields and submissions stay outside the Service Desk workflow.

## Kiosk and device verification

- **Kiosk OS and Veyon (T-3).** Browser pairing and session reset cover application behavior. The Hyper-V Linux VM still needs to be checked for an unprivileged kiosk account, Chromium autostart, navigation and desktop restrictions, safe admin recovery, reboot, and one-way, key-authenticated Veyon. X11 processes, OS/browser dialogs and shortcuts, and physical boot access remain lockdown considerations. See the [kiosk and Veyon research](research/03-kiosk-veyon-hyperv.md) and [acceptance criteria](project/ACCEPTANCE_CRITERIA.md).
- **Physical devices (T-4).** iPhone Safari camera and submission, Android Chrome capture and retry, touchscreen or pen signing, paper report printing, LAN access and off-network denial, and the Windows-to-kiosk Veyon setup are unverified. Use the [device rehearsal instructions](DEMO_GUIDE.md#physical-device-rehearsal) and record actual results with the build SHA, device, OS and browser versions. Browser emulation and downloaded PDFs cover different checks from camera behavior, network reachability, and paper output.
