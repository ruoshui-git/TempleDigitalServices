# POC acceptance criteria

Each row tracks the full requirement in [Master Requirements](MASTER_REQUIREMENTS.md). **Verified** means the cited commit and source record evidence for that row. **Unverified** means only partial evidence exists, or a decision, inspection or physical run remains open. **Planned** means the remaining acceptance work has an assigned milestone. Evidence for domain rules and fixtures alone does not establish that a complete workflow works. Test filenames refer to the named app's `tests/` tree or the shared `tests/e2e/` directory.

Evidence references below use the [Task Ledger](TASK_LEDGER.md) and [Review Findings](REVIEW_FINDINGS.md). Milestones follow the [Master Plan](MASTER_PLAN.md). The [test results](../TEST_RESULTS.md) summarize the M4a runs and remaining release checks.

## Goals and scope

| ID | Short requirement | Evidence type | Planned evidence | Status |
|---|---|---|---|---|
| G-1 | Two independently runnable and deployable apps | manual-root | Install and start each app independently in M4 | Unverified (dual-app runtime smoke recorded) |
| G-2 | Demonstrate workflows and gather feedback within POC scope | owner-procedure | Owner walkthrough and feedback in M6 | Planned |
| G-3 | Fictional data only and visibly marked sample checks | manual-root | Review fixtures, sample images and repository publication in M4/M5 | Planned |
| G-4 | Run independently of coding agents | manual-root | Launch and use both apps with agent tools stopped in M4 | Planned |
| G-5 | Use approved stack and keep demo infrastructure minimal | document | Dependency and deployment review in M5 (D-004/005/006/011) | Unverified (stack decisions recorded) |

## Service Desk

| ID | Short requirement | Evidence type | Planned evidence | Status |
|---|---|---|---|---|
| SD-1 | Windows employee browser and Linux kiosk, separate input, LAN only | manual-root | M4 Windows-to-VM topology and scoped LAN checks | Unverified |
| SD-2 | Unique workstation IDs and support for multiple workstations | Pest / Playwright | `ServiceDeskSchemaTest.php`, `ServiceDeskCoreTest.php`, `service-desk-core.spec.ts` re-pairing across workstations | Verified (`85c3606`, Task Ledger §4.3) |
| SD-3 | Select kiosk and see last seen/online | Playwright | M3 console selection and heartbeat status across disconnect/reconnect | Unverified (heartbeat covered in `ServiceDeskCoreTest.php`) |
| SD-4 | Start/end session and return kiosk to clean welcome | Pest / Playwright | `ServiceDeskCoreTest.php`, `service-desk-core.spec.ts` session open/end and reset | Verified (`85c3606`, Task Ledger §4.3) |
| SD-5 | Present all required manual, guided and external screens | Playwright | M3 screen catalogue walkthrough including PDF and external form | Planned |
| SD-6 | Mirror screen, in-progress inputs and responses | Playwright | M3 two-context mirror and response walkthrough | Planned |
| SD-7 | Review responses, request correction and approve | Pest / Playwright | M3 response, correction and approval workflow with denied actions | Planned |
| SD-8 | Launch allowed external app and return | Pest / Playwright | M3 allowlist, one-shot mock launch and return. M4 VM return drill | Planned |
| SD-9 | Console gives access to Veyon assistance | manual-root | M4 open the console instructions and connect through Veyon Master | Unverified |
| SD-10 | Authorized history, events and documents | Pest / Playwright | M3 own-session/admin access, denial for other staff and item-level document reads | Planned |
| SD-11 | Input allowed only on the current screen, with no unrelated data | Pest / Playwright | `ServiceDeskCoreTest.php` and `service-desk-core.spec.ts`, plus M3 guided screen coverage | Unverified (core screen and file scopes covered) |
| SD-12 | Authoritative stored snapshot recovers without replay | Pest / Playwright | `ServiceDeskCoreTest.php` and `service-desk-core.spec.ts`, plus M3 guided answered-state reload and reconnect | Unverified (core snapshot coverage) |
| SD-13 | Ended visitor sessions and files are inaccessible to the kiosk | Pest / Playwright | `ServiceDeskCoreTest.php`, `service-desk-core.spec.ts` visitor input and PDF isolation after reset, re-pair and history restore | Verified (`85c3606`, Task Ledger §4.3) |
| SD-14 | Registration transitions from start through correction, review, sign, PDF and reset | Pest / Playwright | `ServiceDeskGuidedProtocolTest.php` plus full M3 two-context registration walkthrough and invalid-transition probes | Unverified (Phase A protocol coverage) |
| SD-15 | Preserve previous signed versions and require new signature after material change | Pest / Playwright | M3 signed registration successor and retained evidence | Planned |
| SD-16 | Fixed workflow without a drag-and-drop designer | manual-root | Inspect release console and registered workflow in M5 | Planned |
| SD-17 | Approved ChMeetings launch, supervision and return | owner-procedure / manual-root | M4 mock completion and VM return, owner-authorized ChMeetings view-only check | Unverified |
| SD-18 | Reliable iframe or documented top-level launch and return | Playwright / manual-root | M3 mock iframe/top-level return cases and M4 real-browser embedding check for live form | Unverified |
| SD-19 | No third-party inspection, automation or unauthorized live submission | manual-root / owner-procedure | M5 integration review and D-011 view-only procedure | Unverified |
| SD-20 | Signature canvas supports mouse, touch, pen, clear and explicit intent | Playwright / owner-procedure | M3 canvas walkthrough and T-4 touchscreen/pen procedure | Planned |
| SD-21 | Bind signature to exact reviewed version, hash, time and session | Pest | M3 stale document denial and signed artifact/certificate integrity | Planned |
| SD-22 | No reusable signature or employee signature path | Pest / manual-root | M3 staff-only and wrong-screen signing denials, M5 storage and route review | Unverified (core device/staff separation covered) |
| SD-23 | Document Veyon limits and signing procedure | document / owner-procedure | [Security signing procedure](../SECURITY.md#threat-model-and-operating-limits), M4 walkthrough | Unverified |
| SD-24 | LAN-only one-way Veyon with restricted key-file authentication | owner-procedure / manual-root | M2/M4 Veyon pairing, unauthorized connection denial and private-key access check | Unverified |
| SD-25 | Unprivileged kiosk, autostart, lockdown, recovery and safe admin access | owner-procedure / manual-root | M2/M4 kiosk setup, reboot and restriction checklist | Unverified |
| SD-26 | Exclude real biometrics | manual-root | M5 route, dependency and fixture review. Optional simulation is outside acceptance | Planned |

## Check Collect

| ID | Short requirement | Evidence type | Planned evidence | Status |
|---|---|---|---|---|
| CC-1 | Account-free member, collector and secretary browser interfaces | Playwright | M2 three-interface journey and role denials | Planned |
| CC-2 | Location QR opens member page, without per-check QR/envelopes | Playwright / document | M2 scan-to-landing and M6 reusable pouch guidance | Planned |
| CC-3 | Scan, enter, choose purpose, capture both sides, review, sign, submit and box instruction | Playwright / owner-procedure | M2 end-to-end member journey with fictional photos, plus T-4 | Planned |
| CC-4 | Acknowledgment avoids implying verification, acceptance, deposit or clearance | Playwright | M2 receipt copy check in both locales | Planned |
| CC-5 | iPhone Safari, Android Chrome and staff-assisted alternative | owner-procedure / Playwright | T-4 phone checks and M2 collector quick-entry alternative | Unverified |
| CC-6 | Temporary own-record access and no public QR retrieval | Pest / Playwright | `CheckCollectDomainTest.php` for grant scope and revocation, M2 browser tests for wrong record, expiry and public landing | Unverified (domain behavior covered) |
| CC-7 | Required fields, string check number, integer cents, media and history | Pest / Playwright | `CheckCollectSchemaTest.php`, `CheckCollectDomainTest.php` and M2 field-to-history round trip | Unverified (domain schema covered) |
| CC-8 | Duplicate check numbers supported across payers | Pest | `CheckCollectSchemaTest.php` and `CheckCollectDomainTest.php` for non-unique numbers and separate duplicate advisory | Verified (`85c3606`, Task Ledger §4.3) |
| CC-9 | Predefined member purposes, per-record custom purpose and admin catalog | Pest / Playwright | `CheckCollectDomainTest.php` plus M2 member, collector and admin role journeys | Unverified (domain policies covered) |
| CC-10 | Validate fields, amounts, numbers, image limits, duplicate and upload recovery | Pest / Playwright | `CheckCollectPhotoTest.php`, `CheckCollectDomainTest.php`, M2 interrupted upload and lost-response tests | Unverified (domain validation covered) |
| CC-11 | Configurable photo sides and audited photo replacement, without automated authenticity checks | Pest / manual-root | `CheckCollectDomainTest.php`, plus M2 photo route and M5 dependency review | Unverified (domain coverage) |
| CC-12 | Distinguish all seven required lifecycle states | Pest / Playwright | `CheckCollectDomainTest.php` and M2 transitions and status display | Unverified (domain transitions covered) |
| CC-13 | Track custody separately, surface mismatches and register physical-only checks | Pest / Playwright | `CheckCollectDomainTest.php` and M2 collector discrepancy and quick-entry journey | Unverified (domain behavior covered) |
| CC-14 | Separate digital corrections and linked physical replacements | Pest / Playwright | `CheckCollectDomainTest.php` and M2 correction/replacement browser routes | Unverified (domain behavior covered) |
| CC-15 | Preserve signed information and require applicable renewed acknowledgment | Pest / Playwright | `CheckCollectDomainTest.php` and M2 corrected record from review to new acknowledgment | Unverified (domain versioning covered) |
| CC-16 | Repeat staff quick entry, source tracking and limited override | Pest / Playwright | `CheckCollectDomainTest.php` plus M2 repeated quick entry and override reason/denial checks | Unverified (domain behavior covered) |
| CC-17 | Single-workspace review, sorting, filters, files and decisions | Playwright | M2 collector workspace and keyboard review walkthrough | Planned |
| CC-18 | Match physical checks by number, name, amount, date and images | Playwright / owner-procedure | M2 matching in collector workspace, M4 mock physical reconciliation | Planned |
| CC-19 | Flexible accepted-check batches, report headings and computed summaries | Pest / Playwright | `CheckCollectDomainTest.php` plus M2 same-day, multi-day, move and report-summary cases | Unverified (domain behavior covered) |
| CC-20 | A check belongs to at most one finalized batch | Pest | `CheckCollectSchemaTest.php` and `CheckCollectDomainTest.php` for single ownership and submitted mutation denials | Verified (`85c3606`, Task Ledger §4.3) |
| CC-21 | Prepare/print/sign, formal handover, revision invalidation and audited amendments | Pest / Playwright / owner-procedure | `CheckCollectDomainTest.php`, M2 revision selection and M4 handover drill | Unverified (domain invariants covered) |
| CC-22 | Secretary submitted-batch review, history and authorized exports | Pest / Playwright | M2 secretary filters, manifest views, revision selection and export/slot denials | Planned |
| CC-23 | Intent and timestamp bind member signature to exact data and preserve originals | Pest / Playwright | `CheckCollectDomainTest.php` and M2 review digest and signature intent journey | Unverified (exact review bytes and retained evidence covered) |
| CC-24 | Real Chinese PDF, safe typed XLSX, authorized ZIP and accurate totals | Pest / manual-root | M2 file contents and authorization tests, M4 report pagination and reconciliation | Unverified (M1 PDF fixture qualification only) |

## Security, testing, demo and delivery

| ID | Short requirement | Evidence type | Planned evidence | Status |
|---|---|---|---|---|
| SEC-1 | Authenticate staff and enforce roles and record scope | Pest / Playwright | `SecurityInfrastructureTest.php`, `ServiceDeskCoreTest.php`, `CheckCollectDomainTest.php`, and M2/M3 role matrix at workflow entry points | Unverified (foundation and core policies covered) |
| SEC-2 | Private storage and authorized file downloads | Pest / Playwright | Phase A exact-file tests in `ServiceDeskCoreTest.php` and `CheckCollectDomainTest.php`, plus M2/M3 every download route | Unverified (Phase A file policies covered) |
| SEC-3 | CSRF, validation, expiry, rate limits, idempotency and duplicate protection | Pest / Playwright | `runtime.spec.ts`, `IdempotencyLeaseTest.php`, `PairingAttemptsTest.php`, plus M2/M3 public and critical workflow routes | Unverified (foundation and core primitives covered) |
| SEC-4 | Material audit history, protected handover and safe exports | Pest | `AuditTest.php`, `SqliteSecurityTest.php`, `CheckCollectDomainTest.php`, plus M2 XLSX/ZIP and amendment tests | Unverified (audit and domain guards covered) |
| SEC-5 | Redacted logs and sanitized diagnostics including test results | Pest / manual-root | `LogSafetyTest.php`, `SecurityInfrastructureTest.php`, and M5 shareable diagnostics/redaction review | Unverified (foundation logging and diagnostics covered) |
| SEC-6 | Document temple control, privileged access, E2E implications and release risk | document | [Security](../SECURITY.md) and [Production Readiness](../PRODUCTION_READINESS.md), owner review in M5/M6 | Unverified |
| SEC-7 | Fictional only, no real financial data approval | document / manual-root | [Security](../SECURITY.md) warning and M6 review of entry points and demo artifacts | Unverified (warning drafted) |
| T-1 | Disposable unit/feature tests for domain, integrity and exports | Pest | Both app suites and complete M2/M3 workflow and export tests | Unverified (Phase A suites recorded in Task Ledger §4.3) |
| T-2 | Multi-context browser roles, synchronization, resilience, mobile, keyboard and screenshots | Playwright / manual-root | `runtime.spec.ts`, `service-desk-core.spec.ts`, M2 member/collector/secretary and M3 guided, M4 screenshot review | Unverified (core browser evidence only) |
| T-3 | Hyper-V kiosk install, Veyon, networking, recovery, external forms and restrictions | owner-procedure / manual-root | M2/M4 VM provisioning and recovery drill | Unverified |
| T-4 | Physical devices or exact owner procedures | owner-procedure | M4/M6 procedures listed below | Unverified |
| T-5 | Verify document rendering and contents, spreadsheet safety and archive authorization | manual-root / Pest | `tools/dev/pdf-smokes/run.sh`, `Run-AcceptanceTests.ps1`, plus M2/M3 actual signed PDF and batch artifact checks | Unverified (fixture qualification recorded in Task Ledger §3.8) |
| T-6 | Independent reviews and recorded dispositions across all disciplines | document | Review Findings and planned M5 security, integrity, workflow, UX/a11y, test, deployment and docs review | Unverified (early reviews recorded through §4.2) |
| DEMO-1 | Service Desk demo from external form through correction, sign, PDF and reset | owner-procedure | M4/M6 Service Desk demo script and rehearsal | Unverified. `m4a-service-desk.spec.ts` passed the seeded mock walkthrough and rejected the configured loopback ChMeetings URL (`6e35e24`). The live view and VM return need owner verification. |
| DEMO-2 | About 100 fictional checks with specified edge cases and a live phone demo | owner-procedure / Pest | M4 `DemoSeeder` fixture coverage and short phone submission and handover rehearsal | Unverified. `DemoSeedIntegrityTest.php` covered 100 seed records, and `m4a-check-collect.spec.ts` passed simulated matching, handover and PDF/XLSX/ZIP reconciliation (`802f9ab`). The physical-phone demo is pending. |
| DEMO-3 | One-command safe fictional-data reset | manual-root | `Reset-DemoData.ps1`, `Test-DemoSafety.ps1` and M4 reset with final seeded apps | Unverified. `tools/dev/dev.sh --demo` was restarted with fresh WSL databases, and `DemoSeedIntegrityTest.php` covered repeat seeding and interrupted-seed refusal (`802f9ab`). The native Windows reset needs owner verification. |
| DEMO-4 | Windows start, stop, reset, kiosk start and acceptance entry points | manual-root | Windows scripts and M4 `Start-KioskVM.ps1` or agreed equivalent, with full prerequisite and health checks | Unverified (M1 runtime and acceptance recorded in Task Ledger §3.8) |
| DEMO-5 | Phone and VM LAN access with scoped firewall and no public exposure | manual-root / owner-procedure | [Windows demo README](../../tools/windows/README.md), M4 LAN access and denied off-network probe | Unverified (host-only checks recorded in Task Ledger §3.9) |
| DOC-1 | Start here, user/demo/dev/kiosk/Veyon/security/test/review/recovery/limits/readiness/design/decision guides | document | M6 release documentation inventory and link check | Unverified. M4a operator guides were checked at `802f9ab`. The [kiosk runbook](../KIOSK_SETUP.md) and [test results](../TEST_RESULTS.md) are available. Final release documentation review remains pending. |
| DOC-2 | Temple requirements-discovery checklist | document | [Requirements discovery](../REQUIREMENTS_DISCOVERY.md), review with administration in M6 | Unverified (drafted here) |
| DOC-3 | Final delivery covers all 11 items in brief §21 | document | M6 delivery checklist against the owner's brief §21. Obtain the original section from the owner for item-by-item verification. | Planned |

## Owner procedures to write and run (T-4)

All six are **unverified**. Record the build SHA, device/OS/browser versions, steps, expected result, actual result and any recovery or denial observed. Use fictional fixtures and remove identifying information from evidence.

- **iPhone Safari.** Scan the location QR, capture front and back with the native picker, review, sign, submit and confirm the box instruction. Exercise unsupported image recovery where applicable.
- **Android Chrome camera.** Capture and retake both sides, interrupt an upload, retry safely and confirm that the stored images match the selected sides.
- **Touchscreen and pen.** Sign, clear and redraw on the kiosk, confirm intent and review identity, then verify reset removes the previous visitor's input.
- **Printer.** Print the Chinese handover report across pages. Check repeated headers, legibility, totals, revision and paper signature area. Confirm that an invalidated revision cannot be handed over.
- **LAN phone access.** From a separate phone on the approved network, scan the QR and complete a fictional submission. Check that staff routes require HTTPS and that the demo is unreachable from outside the allowed network.
- **Kiosk VM via Veyon.** Establish a one-way key-authenticated connection from Windows, check browser autostart and reboot recovery, exercise the mock return, and disconnect remote control for visitor signing. Check an unauthorized connection is denied.
