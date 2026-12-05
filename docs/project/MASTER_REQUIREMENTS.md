# Master Requirements — Temple Digital Services POC

_Authoritative synthesis of the owner's mission brief (received 2026-11-30). IDs are referenced by plans, tests and reviews. "MUST" is mandatory for the POC; "SHOULD" is expected unless documented otherwise; "MAY" is optional._

## G — Goals and scope

- **G-1** Deliver two independently runnable and deployable POCs: **Temple Service Desk — 双屏协同业务办理系统** and **Temple Check Collect — 支票自助登记与移交系统**, under the umbrella **Temple Digital Services — 寺院数字化服务平台**.
- **G-2** The purpose is to demonstrate operational improvement and gather feedback. This is not an ERP, not a ChMeetings replacement, and not coupled to ERPNext.
- **G-3** Fictional data only. No real checks, account/routing numbers, signatures, member profiles, biometrics or production DB copies. Sample check images are visibly marked SAMPLE/VOID.
- **G-4** Apps run without Claude, Codex or T3 running.
- **G-5** Prefer mature frameworks and libraries. Avoid Docker as a mandatory dependency, Redis, microservices, separate auth servers, workflow engines, job infrastructure, AI services and native desktop apps unless a demonstrated need appears.

## SD — Service Desk

### Topology
- **SD-1** Employee console in a Windows browser; visitor kiosk is Chromium on Linux; separate input devices; LAN only.
- **SD-2** Unique workstation identifiers. One employee + one kiosk is enough for the demo. The design MUST NOT preclude multiple workstations.

### Employee console (MUST)
- **SD-3** Select a kiosk; see its connection status (last seen/online).
- **SD-4** Start/end a temporary service session. Ending returns the kiosk to a clean welcome screen.
- **SD-5** Present screens: welcome, waiting, instructions/text, image or PDF document, information request, confirmation request, handwritten signature request, approved external form, completion.
- **SD-6** Mirror the application-level kiosk state (what the visitor currently sees, and in-progress or submitted input).
- **SD-7** Receive visitor responses, request corrections, approve workflow steps.
- **SD-8** Open an approved external application (configured allowlist) on the kiosk and return from it.
- **SD-9** ~~Veyon remote assistance~~ Retired by D-026. Staff assist through the console mirror (SD-6) and in person.
- **SD-10** View session history (sessions, events, documents) for authorized staff.

### Kiosk (MUST)
- **SD-11** The visitor can scroll, enter information, confirm and sign only where the current screen permits. The kiosk never shows the employee desktop or unrelated records.
- **SD-12** Server-persisted authoritative session state. A reload or reconnect recovers the current screen without replaying messages.
- **SD-13** Session isolation: once a session ends, the kiosk (and any new visitor) cannot retrieve the previous visitor's data or documents.
- **SD-31** The kiosk shows smaller and larger text buttons on every screen. The size resets for each new session, and browser zoom stays available (M14, D-030).
- **SD-32** Native form validation messages in both apps appear in the page's current language (zh-CN or en), never the browser's (M14, D-030).

### Guided registration workflow (MUST)
- **SD-14** Fictional registration as a server-enforced state machine, with invalid transitions rejected:
  1. Employee starts.
  2. Visitor enters details.
  3. Employee reviews, then approves or requests correction.
  4. Visitor corrects/confirms.
  5. Employee prepares a personalized agreement.
  6. Visitor reviews the exact document.
  7. Visitor explicitly agrees and draws a signature.
  8. Signed PDF generated.
  9. Employee completes.
  10. Kiosk resets.
- **SD-15** If material information changes after signing, earlier signed versions are preserved and a new signature is required.
- **SD-16** No drag-and-drop workflow designer.

### ChMeetings (MUST)
- **SD-17** The employee launches the configured ChMeetings form and can supervise in person. The visitor can view the owner-approved public form and request return. The employee can restore the kiosk to Service Desk. D-011 governs view-only operation, and D-021 records the supported form URLs.
- **SD-18** Embedding: external apps open in the sandboxed iframe only. Top-level launch is retired by D-026.
- **SD-19** No inspection or modification of third-party content; no private APIs; no DOM automation; **no submissions to the real form without explicit owner authorization**. Manual "external form completed" indication is acceptable. ChMeetings API integration is out of scope (mock member data MAY be shown).
- **SD-30** An administrator pastes any ChMeetings link on the External forms page and it works on every kiosk without editing files or restarting. The page explains why an entry cannot be shown. A demo data reset keeps ChMeetings entries (M14, D-030).

### Signatures (MUST)
- **SD-20** Browser-canvas signature (mouse, touch, pen), with clear/redraw and explicit signing intent.
- **SD-21** Bound to the specific reviewed document version (ID + hash), with server timestamp, session/transaction association and integrity metadata.
- **SD-22** Never store a reusable signature in a profile. The employee app MUST NOT be able to sign on a visitor's behalf; there is no signature-submission path from the employee console.
- **SD-23** The console shows that the visitor is signing (D-026 retired the Veyon remote-control limitation). No claim of production e-signature compliance or identity verification.

### Kiosk OS (MUST where infrastructure permits)
- **SD-24** ~~Veyon Master → Veyon Service~~ Retired by D-026. The kiosk accepts no inbound connections except `lan` mDNS replies.
- **SD-25** Dedicated unprivileged kiosk user, browser autostart, navigation restrictions, desktop restrictions, recovery after restart, safe admin access. Document the lockdown limits.
- **SD-26** Real biometrics excluded. Simulated fingerprint is optional (MAY).

### Browser kiosks (M12, SHOULD; D-027)
- **SD-27** iPad, iPhone and Android devices can run the kiosk as a home-screen web app over trusted HTTPS. It is usable by touch from phone to laptop sizes, keeps the screen awake while paired, and shows a bilingual connecting page instead of a browser error while the host is unreachable. The device is locked with Guided Access (iOS, iPadOS) or app pinning (Android); the setup guide documents the limits.
- **SD-28** A console page, "Add a device", gives staff the device setup link as a QR code, the site certificate authority's SHA-256 fingerprint and the setup steps for each device type.
- **SD-29** Where the browser reports a battery, the kiosk shows its level and charging state on screen and reports them to the host. The console shows them beside the workstation's presence, with a low-battery warning (D-029).

### Physical kiosk install (M10, SHOULD; contract: [kiosk-install.md](contracts/kiosk-install.md))
- **KI-1** A single USB stick built on Windows installs the kiosk on a physical PC. The wipe-and-install boot entry is never the default.
- **KI-2** One guest settings file (`kiosk.conf`) and one guest renderer produce the browser URL, Chromium policy, firewall and host mapping for every platform.
- **KI-3** Host link `lan`: the kiosk finds the Windows host by its `.local` name, with a manual address fallback.
- **KI-4** Host link `cable`: a direct cable with fixed addresses. Internet goes through the host first, with optional Wi-Fi as an automatic backup.
- **KI-5** First boot asks only for the host link, the network and, on `lan`, confirmation of the host name (D-027). The Wi-Fi picker lists networks, asks only for the password and allows retry.
- **KI-6** Maintenance boot entry into a text console, and a root-only `tds-kiosk` command (status, wifi, set-host, import-settings, restart-browser, logs, exit).
- **KI-7** Ctrl+Alt+F-key console switching is an install option, off by default.
- **KI-8** Real-hardware kernel, firmware and drivers. A laptop never suspends on lid close or battery.
- **KI-9** The Windows demo supports the kiosk cable adapter, optional internet sharing, name-based certificates.
- **KI-10** The SD-25 lockdown and the D-012 publication rules are unchanged.
- **KI-11** The kiosk never stays on a browser error page. While Service Desk is unreachable it shows a local bilingual connecting screen and retries until the host answers (D-026).
- **KI-12** One site certificate authority, imported by every Windows host, so a kiosk built from any host trusts every host. Moving a kiosk to another host needs only `set-host` and a fresh pairing code (D-027).
- **KI-13** `tds-kiosk import-settings` replaces the trusted authority and the browser settings from a settings-only stick without reinstalling (D-027).
- **KI-14** System messages never print over the first-boot screens or the maintenance menus, and the normal kiosk boot is quiet. `tds-kiosk status` shows the battery (D-029).
- **KI-15** The Linux kiosk swallows browser shortcuts that open tabs, windows, browser pages or back and forward navigation, and blocks script pop-ups. Tab switching, Ctrl+W, reload, zoom and typing shortcuts keep working (M14, D-030).
- **KI-16** One elevated script turns an existing Windows 11 Home or Pro PC into a Chrome kiosk for a dedicated account, with persistent pairing, swallowed shortcuts, per-account browser policy and CA trust, and a full `-Remove` (M14, D-030).

## CC — Check Collect

### Interfaces
- **CC-1** Three interfaces in ordinary browsers:
  - member self-service (mobile, no account or password);
  - collector review and batch preparation;
  - general secretary (submitted batches).
- **CC-2** The general location QR code opens the mobile submission page. No disposable envelopes or per-check QR codes. Reusable pouches are documented only.

### Member flow (MUST)
- **CC-3** Member flow:
  1. Scan QR.
  2. Enter check info.
  3. Choose a predefined purpose.
  4. Capture front and back photos.
  5. Review.
  6. Draw a signature and explicitly confirm.
  7. Submit.
  8. Be told to place the check in the box.
- **CC-4** The acknowledgment MUST NOT claim the check was verified, accepted, deposited or cleared.
- **CC-5** iPhone Safari and Android Chrome. Staff-assisted alternative for members without a usable phone.
- **CC-6** Temporary access for the member's own submission and corrections, without exposing any other submission. The public QR URL never exposes existing records.

### Data (MUST)
- **CC-7** Fields:
  - internal unique ID and location;
  - member name; payer name if different; optional contact;
  - check number **stored as a string** (natural sort key kept separately);
  - check date; amount in **integer cents**;
  - purpose category or per-record custom purpose; notes;
  - front/back images; signature; signing and submission timestamps;
  - history.
- **CC-8** The check number is not unique. Duplicate numbers across payers MUST be supported.

### Purposes (MUST)
- **CC-9** Members choose predefined purposes. Collectors can set a predefined or custom purpose per record. A custom purpose never creates a category. Authorized admins maintain categories.

### Validation (MUST)
- **CC-10** Validation covers:
  - required fields; positive amounts; check-number format;
  - upload type and size; both required images; basic resolution/quality check;
  - duplicate-submission protection; interrupted/failed upload handling.
  - Blur detection MAY be included (advisory).
- **CC-11** No OCR, AI inspection, fraud or authenticity checks. Front/back requirements are configurable. Collectors can capture or replace photos with audit history.

### Lifecycle (MUST)
- **CC-12** Statuses (names may be refined; distinctions must remain):
  - Draft 草稿
  - Submitted 待审核
  - On hold 暂缓处理
  - Correction required 待修改
  - Replacement required 待更换支票
  - Accepted 已审核通过
  - Returned 已退回
- **CC-13** Physical receipt/verification is tracked **independently** of digital status. The UI surfaces digital-without-physical and physical-without-digital cases. Staff can register unregistered physical checks.
- **CC-14** Correction of digital info is distinct from replacement of the physical check. A replacement creates a new record linked to the original.
- **CC-15** Signed material information is never silently overwritten. Originals and change history are preserved, and material changes require renewed acknowledgment where applicable.

### Collector (MUST)
- **CC-16** Quick-entry mode for staff registration: minimal steps, repeated entry, custom purposes, photos, physical receipt. Documented override of non-critical validation only. Records whether each entry was member-submitted or staff-created.
- **CC-17** Batch-oriented review:
  - sort by check number; search member/payer;
  - filter purpose/date/amount/status/batch;
  - view images and acknowledgment;
  - verify physical check; flag discrepancies;
  - request correction/replacement; hold/return; accept; assign to batch.
  - Ordinary checks need no multi-screen navigation.
- **CC-18** Physical matching aids: sort and match by check number, name, amount, date and images.

### Batches (MUST)
- **CC-19** Manually managed groups of accepted checks:
  - not tied to a calendar day; can span days; several can be open at once or on the same day;
  - checks can be added or moved between open batches;
  - custom title, notes and **custom printed report heading** (e.g. `端午节敬仪专用收费表`);
  - automatic count, total and date range.
- **CC-20** A check cannot be in more than one finalized batch.
- **CC-21** Lifecycle:
  - **Open 收集中** → **Prepared for handover 待移交**: a report is generated with batch ID + revision; the collector prints and signs it on paper.
  - Prepared → **Submitted to central administration 已移交总秘书处**: an explicit formal digital submission after physical handover.
  - Reopening or changing a prepared batch invalidates its report and requires a new revision.
  - After submission, the batch and its records are protected against silent modification; later corrections are controlled and audited.
  - Secretary receipt acknowledgment MAY be included.
  - No bank/deposit statuses.

### Secretary (MUST)
- **CC-22** Sees submitted batches by default, not collector drafts. For each batch:
  - title, notes, submission info, count and total;
  - records, images, signatures and acknowledgments;
  - the finalized report;
  - **XLSX** and **PDF** downloads;
  - a **protected archive export** (report + structured records + signatures + images).
  - Historical search and filtering.

### Signatures and exports (MUST)
- **CC-23** The member canvas signature is bound to the exact acknowledged information (amount, purpose and the rest), with explicit intent and timestamps. It is preserved on material corrections. It does not replace the payer's signature on the check.
- **CC-24** Real downloadable files, no fake buttons:
  - **Chinese PDF report**: batch ID + revision, custom title, location, date range, records (names, check numbers, purposes, amounts), count/total, collector signature area, notes; correct multi-page rendering and CJK fonts.
  - **XLSX**: real date and number types, formula-injection safe, no check images.
  - **Archive ZIP**: authorized access only.
  - Totals verified against batch contents.

## SEC — Security and data isolation

- **SEC-1** Staff authentication. Server-side role authorization (collector / secretary / admin; employee / admin for Service Desk). Record-level authorization where applicable.
- **SEC-2** Private storage for images, signatures and documents (never in the public web root); authorized downloads only.
- **SEC-3** CSRF, input and upload validation, session expiry, rate limiting on public endpoints, idempotent critical actions, duplicate protection.
- **SEC-4** Audit history for material changes. Protected batch submission. Safe export generation.
- **SEC-5** Logs and diagnostics exclude financial data, images, signatures, secrets and banking identifiers. A sanitized diagnostics path is provided (version, health, dependency versions, error codes, config validation, test results).
- **SEC-6** Document the production ownership model: the temple controls hosting, credentials, keys, backups and release approval, and the developer has no unrestricted production access. Encryption at rest is not claimed to stop privileged admins. The E2E-encryption implications are documented, not implemented. Release-chain risk is documented.
- **SEC-7** The POC is **not approved for real financial data**.

## T — Testing

- **T-1** Unit/feature tests: validation, authorization, transitions, money, totals, duplicates, report preparation and revision invalidation, immutability, correction/replacement links, signature binding, safe exports. Disposable DBs and factories.
- **T-2** Playwright multi-context tests: employee, kiosk, member, collector, secretary and unauthorized roles. Real synchronization; reload, reconnect, reset, invalid transitions and authorization failures; mobile viewports; keyboard; screenshots inspected.
- **T-3** Hyper-V kiosk VM tests: install/config, kiosk account, browser startup, external app, networking, reboot recovery, restrictions. Browser automation ≠ OS lockdown.
- **T-4** Physical devices where available (iPhone, Android, touch/pen, printer, LAN). Otherwise an exact owner procedure, marked **unverified**.
- **T-5** Documents: CJK rendering, no clipping, pagination, totals, counts, revisions, safe spreadsheet values, contents match records, archive authorization.
- **T-6** Independent reviews: architecture, security, correctness, data integrity, workflows, UX/a11y, tests, deployment, docs. Findings are recorded with disposition.

## DEMO — Demonstration and operations

- **DEMO-1** Service Desk demo script: ChMeetings → return → guided registration → correction → sign → PDF → close and reset.
- **DEMO-2** Check Collect seed data of about 100 fictional checks, covering every listed edge case (duplicate numbers, wrong amounts, missing or unclear images, missing physical, physical without digital, correction, replacement, returned, custom purposes, multiple same-day batches, multi-day batches, special titles, prepared and submitted batches). Plus a short live demo with a few phones.
- **DEMO-3** One-command safe reset of demo data.
- **DEMO-4** Windows entry points (names adjustable): `Start-Demo.ps1`, `Stop-Demo.ps1`, `Reset-DemoData.ps1`, `Start-KioskVM.ps1`, `Run-AcceptanceTests.ps1`. They check prerequisites, verify health, print the URLs for every interface and fail with useful errors.
- **DEMO-5** LAN access for phones and the kiosk VM; no public internet exposure. Network and firewall requirements documented.

## DOC — Documentation

- **DOC-1** `START_HERE.md`, user guide, demo guide, development, kiosk setup, security, testing and results, review findings, recovery, known limitations, production readiness, design system, decisions, and device setup for iPhone, iPad and Android browser kiosks (D-027).
- **DOC-2** Requirements-discovery checklist for the temple:
  - forms; Excel/PDF formats; purpose categories;
  - signature and photo requirements; custody procedures; permissions;
  - hosting ownership; retention;
  - the purpose of fingerprint procedures;
  - other counter workflows; ChMeetings integration.
- **DOC-3** Final delivery message covering the 11 items in brief §21.
