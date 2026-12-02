# Test results

## Scope

The combined M5 application source at `a9feac9` includes the independent reviews and the resulting fixes. On WSL, `tools/dev/check.sh all` passed Mago, Larastan, frontend formatting, lint and type checks. Service Desk passed **140 tests / 1,785 assertions**, Check Collect passed **167 tests / 6,074 assertions**, and all **112** frozen-contract probes passed.

The first combined browser run exposed a stale test expectation for a single-page agreement. The corrected test checks each nonfinal page and the final acknowledgment. A second run timed out while seeding on the shared host. With the seeded startup timeout adjusted at `0e13745`, the complete WSL Playwright suite passed **22/22** in 4.9 minutes, including both role-based demo walkthroughs and the PDF, XLSX and ZIP checks. A complete rerun with the print layout change at `bed0f37` also passed 22/22.

On native Windows, the initial M5 run passed all 307 Pest tests and the Chrome PDF comparison. Reset then rejected a directory symlink left by the purge regression. The test now cleans up both links while the reset guard stays in force. The focused Windows rerun passed six tests and 57 assertions and left no fixture links. Windows launcher safety passed all 58 checks. The split rerun passed both Pest suites and reset, then reproduced an OPcache ASLR failure and a Caddy certificate lock collision while the operator runtime was active. The Windows installer now disables OPcache. The launcher waits for the first app to serve HTTPS before starting the second. A cold retry generated a new leaf certificate and returned 30 of 30 successful parallel HTML responses. The final native browser phase passed **22/22** in 7.4 minutes and stopped both disposable servers. The Windows evidence combines the previously installed runtime and dependencies with the final source, separate Pest and reset phases, a fresh PDF output directory, and the corrected cold-start and browser phases. Service Desk passed 140 tests / 1,785 assertions. Check Collect passed 167 tests / 6,074 assertions. The six PDF page comparisons had identical extracted text and zero differing pixels.

Hosted CI passed the Service Desk gate, Check Collect gate and FrankenPHP browser suite at `839a1ce`, `bed0f37` and `caf10ef` after switching server PDF rendering to the runner’s installed Chrome. The earlier hosted browser jobs stopped while seeding Check Collect. Playwright still uses its pinned visitor browsers. [CI run](https://github.com/ruoshui-git/TempleDigitalServices/actions/runs/46730107750)

## Published release CI

All three hosted runs below tested `f5cdfd266606e494fc539ad03b0e9871c741e802`, the commit tagged `v0.1.0-demo`. Both app jobs passed in each run, with 140 tests and 1,785 assertions for Service Desk and 167 tests and 6,074 assertions for Check Collect. The same-commit branch failure remains part of the release record.

| Ref | FrankenPHP and browser smoke | Run |
| --- | --- | --- |
| `v0.1.0-demo` | 22 passed | [Tag CI](https://github.com/ruoshui-git/TempleDigitalServices/actions/runs/46731673724) |
| `main` | 22 passed | [Main CI](https://github.com/ruoshui-git/TempleDigitalServices/actions/runs/46731675493) |
| `t3/root-kiosk-validation` | 21 passed, 1 failed. Service Desk password confirmation redirected to `/dashboard` while the smoke test expected `/settings/security`. | [Branch CI](https://github.com/ruoshui-git/TempleDigitalServices/actions/runs/46731660777) |

Runs on later commits are listed by their own SHA. The three runs above do not establish the cause of the branch failure.

## M5 output inspection

The root inspected the rendered agreement, certificate and all pages of a Chinese batch report. The initial paper layout wrapped check numbers, so `bed0f37` keeps the number on one line. The regression verifies each number in the PDF text, including all 15 digits of the longest sample, and the rendered page confirms readable adjacent columns.

The earlier documentation review passed 62 relative links and heading anchors, parsing for ten PowerShell entry points, and Git whitespace. The historical results below identify the builds and platforms they covered.

## Recorded automated and host results

| Build and environment | Completed checks | Result |
| --- | --- | --- |
| `802f9ab`, M4a on WSL | Both app Pest suites, Playwright including the seeded demos, frozen contracts, PDF smokes, npm audits and publication scan | Service Desk 134 tests / 1,716 assertions. Check Collect 161 tests / 6,022 assertions. Playwright 21/21. 112 contract probes passed and npm audits reported zero vulnerabilities at the time. |
| `1e8e904`, initial M4a Windows run | Safety checks, Pest and browser walkthroughs | Safety 58/58. Pest passed at the same counts as the WSL run. DEMO-1 passed. DEMO-2 failed on concurrent first access to the Check Collect login page. The other 19 browser tests did not run. |
| `9768b66`, M4a follow-up on WSL | App and browser rerun after precompiling Blade views and fixing the batch revision refresh race | Service Desk 134 tests / 1,716 assertions. Check Collect 161 tests / 6,022 assertions. Playwright 21/21. |
| `9768b66`, M4a follow-up on Windows | Native runtime acceptance, safety checks, cold start and operator setup | Service Desk Pest 134/134. Check Collect Pest 161/161. Playwright 21/21. Safety checks 58/58. Concurrent cold-start requests 30/30. The root operator recorded a successful install, reset and start. |
| `464f54d`, M4b Windows kiosk preparation | Synthetic seed generation, allowed and rejected inputs, ISO labels and files, WSL cloud-init schema, asset integrity, script parsing and inspection of the unattached boot disk | Preparation checks recorded as passing. The preparation record has no live boot or Veyon connection result. |

M4a results and the Windows failure and rerun are in ledger entries 6.1, 6.3 and 6.4. Kiosk preparation is in entry 6.2b and the kiosk runbook. [Task ledger](project/TASK_LEDGER.md#m4a-integration), [Kiosk preparation](KIOSK_SETUP.md#preparation-checks)

## M5 UX implementation verification

The M5 implementation was built and checked on a WSL Linux-filesystem copy of the branch source with PHP 8.5.13, Node.js 26.13.0 and FrankenPHP 1.13.6. `tools/dev/check.sh all` passed formatting, lint, static analysis and type checks. Pest passed 134 Service Desk tests with 1,716 assertions and 161 Check Collect tests with 6,036 assertions. The frozen contracts passed all 112 probes and the TypeScript contract check.

Playwright 1.65.0 passed all six targeted cases in `m4a-service-desk.spec.ts`, `service-desk-guided.spec.ts` and `check-collect-member.spec.ts` in Chromium and WebKit. The cases covered keyboard review and acknowledgment in both languages, agreement evidence, exact grant expiry after draft resume, the live warning and recovery, and the collector-issued correction flow. [M5 dispositions](project/REVIEW_FINDINGS.md#m5--uxaccessibility-and-operator-documentation)

## What the checks cover

Additional Windows root checks on 2026-12-01:

- Each Windows app started independently with the other app stopped. Both served trusted HTTPS health and login responses with the peer port closed. The normal two-app launcher restored both services afterward. The M5 operator installation was rebuilt and later restarted with the Windows startup fixes, preserving its existing demo data. Both loopback HTTPS health endpoints returned 200 against the Windows trust store.
- The revised canonical-origin guard passed thirteen preparation assertions. The earlier kiosk seed passed eleven preparation assertions including cloud-init schema validation. Bash syntax and ShellCheck passed on the revised provisioner. Hyper-V created the offline base checkpoint and booted the Gen2 guest with Secure Boot. A maintenance login succeeded on the replacement guest. A prior first boot failed at Veyon configuration while its service was masked. Commit `1733156` permits configuration with service startup gated on completed key setup.
- Chrome on the Windows host used the local administrator and a paired kiosk context. The canonical live form returned HTTP 200 on iframe navigation, and the Chinese no-submit banner appeared. The operator received the visitor's return request, replaced the external screen, and ended the session. The test made no third-party submission and did not inspect form contents. Guest Chromium and Veyon require separate acceptance.

- **Service Desk (SD-4, SD-6–8, SD-12–15, SD-20–22).** Multi-context tests exercise the employee console and visitor kiosk, pairing, synchronization, recovery and reset, an external mock, guided correction, agreement review and signing, authorized history downloads, and denied access to old kiosk files. The seeded walkthrough uses a deliberately blocked fictional ChMeetings URL and the local mock for completion. [Seeded walkthrough](../tests/e2e/m4a-service-desk.spec.ts), [Guided workflow](../tests/e2e/service-desk-guided.spec.ts), [Core browser checks](../tests/e2e/service-desk-core.spec.ts)
- **Check Collect.** Browser tests cover member submission and correction, replay, keyboard collector review, custody matching, and collector-to-secretary handover including report revisions and access denials. The iPhone-sized member test uses Playwright WebKit where installed. The Pixel-sized test uses Chromium. Tests supply fictional image files through the browser. The seed-integrity checks cover 100 fictional records. [Member tests](../tests/e2e/check-collect-member.spec.ts), [Collector tests](../tests/e2e/check-collect-collector.spec.ts), [Seeded handover](../tests/e2e/m4a-check-collect.spec.ts), [Seed integrity](../apps/check-collect/tests/Integration/DemoSeedIntegrityTest.php)
- **Documents (T-5).** The batch regression downloads the stored multi-page CJK report and checks page text, repeated headers, page counters, manifest checksum and report content. The seeded handover reconciles the downloaded XLSX rows, leading zeros, dates and totals against the check fixture, and verifies the ZIP manifest and file hashes for the report, photos, signatures and acknowledgments. Feature coverage checks typed XLSX values and formula safety. The acceptance suite checks Service Desk evidence against the reviewed PDF, with exact extracted text and an appended signing certificate. The guided 100 dpi comparison runs when its Python tooling is available. The separate native Chrome fixture comparison recorded zero differing pixels in Phase B (ledger §5.7). [Batch regression](../tests/e2e/check-collect-batches.spec.ts), [Export verifier](../tests/e2e/verify-demo-exports.php), [Export feature tests](../apps/check-collect/tests/Feature/BatchWorkflowTest.php), [Guided PDF verifier](../tests/e2e/verify-guided-pdf.py), [Linux PDF qualification](research/07-m1a-linux-pdf-smokes.md)
- **Accessibility (T-2, T-6).** Earlier independent Phase B review recorded 14 findings and 122 screenshots. The fixes added or expanded axe, keyboard, language and touch-target checks in the member, collector, secretary, console and kiosk journeys. Coverage varies by state and locale. The root inspected six screenshots from the combined M5 WSL run covering agreement review, kiosk document error, kiosk reconnection, mobile receipt, correction validation and the secretary report. Windows Chrome 158 at 200% zoom passed 12 entry-screen checks across the employee console, collector checks, secretary batches, unpaired kiosk, member landing and staff login in both languages. Each stayed within the 632 CSS-pixel viewport and loaded the expected role and locale. Agreement and signing at that zoom, and hands-on screen-reader use, remain open. [Phase B review](project/REVIEW_FINDINGS.md#review-54--independent-uxaccessibility-review-of-phase-b-5ef3de9), [M5 source review](project/REVIEW_FINDINGS.md#m5--uxaccessibility-and-operator-documentation)

## Independent Windows deployment audit

The native Windows deployment audit built fresh app-only exports from `60c862c2fa541e34a422f8f8c33aac26227d8ad0`. Each app had its own FrankenPHP runtime, SQLite database, storage, local credentials and CA. Service Desk included the local mock form. Both apps completed their seeded journeys with the peer stopped. Stopping either package while both were running kept the other healthy.

The worker used profile-free PowerShell shells with agent paths and variables removed. Each FrankenPHP process kept serving after its launcher exited and with `node_modules` set aside. All test listeners were released. The host-wide rehearsal with coding tools closed remains an owner check.

The deployment audit passed **43 standalone smoke checks**, **58 Windows launcher safety checks** and **5 Playwright tests** from `m4a-service-desk.spec.ts`, `m4a-check-collect.spec.ts` and `runtime.spec.ts`. Both apps passed the frontend checks and all six changed PowerShell files parsed. Full Pest coverage for this packaging audit comes from the separate application gates. [Deployment procedure](INDEPENDENT_DEPLOYMENT.md)

On WSL, the release application source with documentation changes at `4c4aeccbb0b7d8f2f6750ae5b9f2a4d1453cb177` passed all **22 Playwright tests** in 4.8 minutes. The run used an empty inherited environment except for its explicit tool and test settings. Its disposable network namespace had only loopback and no default route. Both apps booted and completed their automated journeys inside that namespace. The owner’s coding tools could keep running outside it. The hosted run at that SHA also passed all three jobs. [CI](https://github.com/ruoshui-git/TempleDigitalServices/actions/runs/46817186647)

## Outstanding acceptance

| Requirement | Owner or release check |
| --- | --- |
| T-3, SD-24/25 | The guest booted with Secure Boot. Maintenance login, the locked kiosk account, trusted HTTPS from the guest, the scoped Veyon firewall rule and key import were verified. The Chromium prerequisite stalled at the Snap Store. Verify Chromium policy and autostart, pairing persistence and recovery after reboot on the provisioned guest. On a separate disposable X11 guest, Veyon 4.11.6 passed remote view/control, lock/unlock, CLI return to a substitute user service, missing/wrong-key denial and firewall denial. The Master preset menu and real Chromium return are open. [Kiosk procedure](KIOSK_SETUP.md#pairing-and-acceptance) |
| SD-17–19, DEMO-1 | Windows Chrome verified the configured iframe, demo banner and return to the employee-controlled screen. The automated mock completion passed. Repeat the view-only check on the dedicated guest when Chromium is available. [ChMeetings procedure](DEMO_GUIDE.md#configured-chmeetings-view) |
| T-4, CC-5, DEMO-2/5 | Use physical iPhone Safari and Android Chrome to scan the correct LAN QR, capture both sides, test retry, sign and submit, then find the reference as collector. Exercise pen/touch and the staff-assisted route. Test reachability from the approved network and denial from outside it. [Physical device rehearsal](DEMO_GUIDE.md#physical-device-rehearsal) |
| T-4/5, CC-21/24 | Print a multi-page Chinese batch report and check legibility, clipping, repeated headers, revision, totals and space for the collector signature. Rehearse signing and handing over the printed revision with the fictional originals, then recording that revision digitally. [Handover procedure](DEMO_GUIDE.md#demo-2--check-collect) |
| G-4 | Operator acceptance with coding tools closed remains a separate rehearsal. [Owner procedure](DEMO_GUIDE.md#rehearsal-with-coding-tools-closed) |

Use fictional fixtures for all reruns. Record the SHA, runtime and device/browser versions, the command or operator steps, expected and actual results, pass/fail/skip counts, and where sanitized evidence is stored. Automated commands and the ignored artifact locations are in the development guide. [Reproduction commands](DEVELOPMENT.md#run-the-gates)
