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
- **Accessibility (T-2, T-6).** Earlier independent Phase B review recorded 14 findings and 122 screenshots. The fixes added or expanded axe, keyboard, language and touch-target checks in the member, collector, secretary, console and kiosk journeys. Coverage varies by state and locale. The root inspected six screenshots from the combined M5 WSL run covering agreement review, kiosk document error, kiosk reconnection, mobile receipt, correction validation and the secretary report. Windows Chrome 158 at 200% zoom passed 12 entry-screen checks across the employee console, collector checks, secretary batches, unpaired kiosk, member landing and staff login in both languages. Each stayed within the 632 CSS-pixel viewport and loaded the expected role and locale. Follow-up at `423ee1b` exercised the two-page agreement and signing controls at 200% zoom. Hands-on screen-reader use remains open. [Follow-up evidence](project/SD_MIRROR_ACCESSIBILITY_EVIDENCE.md) [Phase B review](project/REVIEW_FINDINGS.md#review-54--independent-uxaccessibility-review-of-phase-b-5ef3de9), [M5 source review](project/REVIEW_FINDINGS.md#m5--uxaccessibility-and-operator-documentation)

## Managed kiosk follow-up on 2026-12-02

- **Signed Chromium recovery.** Windows reached Canonical's Snap Store metadata and CDN. WSL `snap download` fetched Chromium stable revision 3610 and seven dependency or daemon packages with their assertions. All eight payload sizes and SHA3-384 digests matched their assertions after reading the files back from the staged ISO. Snapd's assertion trust and installation checks on the guest remained pending at this point. The original `CIDATA` seed matched the Default Switch and included persistent pairing and the ChMeetings member origin used by the Service Desk runtime at that time. The preparation suite passed 13 checks, including cloud-init schema validation. [Recovery procedure](KIOSK_SETUP.md#recover-from-a-guest-snap-store-timeout)
- **Windows network configuration.** Both active inbound rules matched the current D-014 plan. All five demo ports were bound on loopback and the two expected interfaces, with no wildcard listener. Four local probes on each interface passed. Service Desk health, the mock form and Check Collect's member route returned HTTP 200, and the Check Collect login on the member HTTP port redirected with HTTP 308. All 58 synthetic Windows launcher safety checks passed. A physical phone connection and a connection from outside the allowed network remain open.
- **Hardware inventory.** Windows reported two Image-class entries and nine print queues, three of them using WSD. No USB printer queue or named HID touchscreen appeared. The inventory does not establish that a printer is reachable or confirm access to a physical phone, touchscreen or pen. Camera capture, printing, and the physical owner walkthrough remain open.
- **VM and host handoff.** The operator directed that the managed VM remain off while shared workloads are active. The host had about 1 GiB available. The VM retains 2 GiB of startup RAM, two vCPUs, Secure Boot, its attached `CIDATA` seed and its `base-OS` checkpoint. The recovery ISO is staged separately. The existing demo and WSL sessions stayed up. Keep the 7 GiB WSL integration profile for the VM rehearsal and budget 5 GiB of available Windows RAM before starting it alongside the demo. Restore the 10 GiB development profile after the VM rehearsal and a coordinated WSL restart window. [Host profile and restoration](project/ENVIRONMENT.md#host-configuration-applied-for-the-demo-2026-12-01-owner-approved-q2-d-014)

### Managed kiosk recheck after combined software acceptance

- On integration revision `df979ac`, all 13 Windows kiosk preparation checks passed, including WSL cloud-init schema validation. The staged `TDS_SNAPS` DVD listed all eight package and assertion pairs. The managed VM's differencing disk chain passed `Test-VHD`. Hyper-V reported Secure Boot enabled and the `base-OS` checkpoint present. The attached `CIDATA` policy matched the current Default Switch origins, the approved live origin, and the persistent pairing configuration.
- The existing Windows demo returned HTTP 200 for Service Desk health, the mock form, and Check Collect health on both loopback and the host's Default Switch address. Both scoped Windows firewall rules matched the current plan. Windows Veyon Master 4.11.6 had key-file authentication and the Return preset configured. The private key ACL was restricted to the operator. These checks exercised the Windows host.
- WSL's existing `autoMemoryReclaim=gradual` setting stayed in effect during six minutes of host sampling. No listeners remained on the reserved test ports in Windows or WSL. The Windows demo and unrelated sessions stayed up. Windows free RAM ranged from 2,243 to 2,760 MiB. Hyper-V's `Available Memory For Balancing` counter ranged from 1,612 to 2,118 MiB. The single sample above the guest's 2,048 MiB static allocation dropped back below it at the next check. The final readings were 2,283 MiB free on Windows and 1,646 MiB available for Hyper-V balancing. The managed guest stayed off, with `CIDATA` attached and the recovery DVD staged separately.
- **Operator handoff.** Free host memory in a coordinated window and verify that Hyper-V can consistently spare the guest's 2,048 MiB startup allocation. Start the guest for provisioning first, retry the normal install, and use the signed recovery procedure if the Snap Store stalls again. Verify Chromium, autologin and restrictions in the provisioned guest. Budget 5 GiB free on Windows before the joint rehearsal for pairing, Veyon controls and Return, browser and reboot recovery, session isolation, and the view-only live form. End the fictional session and revoke its pairing before saving `validated-kiosk`. [Kiosk procedure](KIOSK_SETUP.md#pairing-and-acceptance)

## Independent Windows deployment audit

The native Windows deployment audit built fresh app-only exports from `60c862c2fa541e34a422f8f8c33aac26227d8ad0`. Each app had its own FrankenPHP runtime, SQLite database, storage, local credentials and CA. Service Desk included the local mock form. Both apps completed their seeded journeys with the peer stopped. Stopping either package while both were running kept the other healthy.

The worker used profile-free PowerShell shells with agent paths and variables removed. Each FrankenPHP process kept serving after its launcher exited and with `node_modules` set aside. All test listeners were released. The host-wide rehearsal with coding tools closed remains an owner check.

The deployment audit passed **43 standalone smoke checks**, **58 Windows launcher safety checks** and **5 Playwright tests** from `m4a-service-desk.spec.ts`, `m4a-check-collect.spec.ts` and `runtime.spec.ts`. Both apps passed the frontend checks and all six changed PowerShell files parsed. Full Pest coverage for this packaging audit comes from the separate application gates. [Deployment procedure](INDEPENDENT_DEPLOYMENT.md)

On WSL, the release application source with documentation changes at `4c4aeccbb0b7d8f2f6750ae5b9f2a4d1453cb177` passed all **22 Playwright tests** in 4.8 minutes. The run used an empty inherited environment except for its explicit tool and test settings. Its disposable network namespace had only loopback and no default route. Both apps booted and completed their automated journeys inside that namespace. The owner’s coding tools could keep running outside it. The hosted run at that SHA also passed all three jobs. [CI](https://github.com/ruoshui-git/TempleDigitalServices/actions/runs/46817186647)

## Combined post-release software acceptance

The Windows Service Desk walkthrough at `4f4317a` exposed a stale workstation revision when an employee returned the kiosk to the welcome screen. A controlled regression reproduced HTTP 409. The console now uses the latest polled revision. Windows and WSL both passed on the corrected application revision `d27a277c42560952923f7abbeba94f2cc9d12843`.

| Environment | Recorded results |
| --- | --- |
| Windows | 317 Pest tests, 23 Playwright tests, 58 launcher safety checks and 30 concurrent cold-start requests passed. |
| WSL | Service Desk passed 145 Pest tests with 1,825 assertions. Check Collect passed 172 with 6,139 assertions. Both quality gates, all 23 Playwright tests, 112 contract probes and the contract type check passed. |
| PDF comparison | Windows and WSL each recorded zero differing pixels across the five reviewed pages and the appended certificate. |
| Hosted CI | All three jobs passed on the corrected revision. [Workflow run](https://github.com/ruoshui-git/TempleDigitalServices/actions/runs/46823805207) |

## Managed guest rehearsal on 2026-12-03

- Windows kiosk preparation passed 17 checks, including the generated seed, cloud-init schema validation, the expanded Chromium policy, browser startup with a foreground settings daemon and rejection of a non-kiosk session user. Windows demo safety passed 58 checks. Bash syntax, ShellCheck and PowerShell parsing passed.
- The managed VM installed signed Chromium 158.0.8127.88 directly and completed the local kiosk and Veyon checks after the startup and policy fixes. The configured ChMeetings iframe showed sign-in. The signed offline bundle installation was skipped after the direct install succeeded. [Per-check observations and host restoration](KIOSK_SETUP.md#managed-guest-rehearsal-on-2026-12-03)
- The independent review (`delegate-task:251d3da2-2cc5-42a0-9fd1-8161993a787f`) found that a failed browser stop could skip session cleanup, that the regression did not check teardown order, and that Chromium ignores the new-tab override in Incognito. The session teardown now tolerates a failed stop. The regression asserts startup and teardown order and a failed-stop case. It fails against both earlier session scripts. Root reran 18 preparation checks and 58 Windows demo safety checks, all passing. The new-tab claim is now limited to the persistent profile.

### Public ChMeetings form follow-up on 2026-12-03

- Service Desk passed the WSL quality gate, including Mago format and lint, Larastan, frontend lint and types, and 161 Pest tests with 1,902 assertions. The post-release baseline had 145 Service Desk and 172 Check Collect Pest tests. Both external-form Playwright tests passed on WSL. These were the two targeted tests from the 23-test browser baseline. Check Collect Pest and the other browser tests were outside this rerun.
- Windows kiosk preparation passed 28 checks with `-WithWslSchema`, and Windows demo safety passed 58 checks. The Windows demo returned HTTP 200 from both HTTPS health endpoints after restart and teardown.
- **SD-17–19, DEMO-1.** The public ChMeetings form and demo notice rendered in the managed guest and host Veyon Remote view. Staff received the return request and restored welcome. The live form was viewed without input or submission. The seeded mock walkthrough remains the evidence for completion, correction, signing and PDF. [Managed guest follow-up](KIOSK_SETUP.md#public-chmeetings-form-follow-up-on-2026-12-03)
- **T-3, SD-24/25.** After the managed guest checks above, the regenerated Chromium policy admitted the exact public origin and showed the administrative block page for a forbidden destination. Staff ended the session and revoked pairing. The offline `validated-kiosk` checkpoint was created and verified alongside `base-OS`. [Managed guest follow-up](KIOSK_SETUP.md#public-chmeetings-form-follow-up-on-2026-12-03)

## M10 physical kiosk install

Rehearsed on Windows Hyper-V with WSL for the guest and installer checks. The final installer image was built after `feab2d3`, the last source change to the media. `c56cf6b` and the subsequent M10 evidence commits changed documentation.

| Gate | Result |
| --- | --- |
| Windows `Test-KioskPreparation.ps1 -WithWslSchema` | 41 preparation checks and 30 USB assertions passed. The schema path also ran all 31 guest and all 18 installer tests. |
| Windows `Test-DemoSafety.ps1` | 123 checks passed. |
| Windows `Test-KioskUsb.ps1` | 28 standalone assertions passed. The schema-enabled preparation run adds two assertions. |
| WSL with a Linux-only `PATH` | Bash syntax and ShellCheck passed for four guest scripts. `python3 -B -m unittest discover -s infra/kiosk/tests -v` passed 31 tests. The same command for `infra/kiosk/install` passed 17 tests and skipped the Subiquity schema test, which passed when the Windows script supplied its rendered fixture. |
| Source checks | PowerShell parsed all 11 changed scripts and modules. `git diff --check main...HEAD` and the publication scan passed. The asset lock contains public verification hashes and signing references. |

The slice ledger records 30 guest tests, 30 schema-enabled USB assertions with 17 installer tests, and 122 demo safety checks. The integrated branch adds one guest test, one installer test and one demo safety check. [Slice and handoff records](project/TASK_LEDGER.md#m10-physical-kiosk-install)

- The final Gen2 hardware-profile guest used Secure Boot with the Microsoft UEFI CA and a blank target disk. The explicit entry installed with the NIC disconnected. The host-link and network screens appeared on tty1. After wired DHCP connected through the Default Switch, provisioning finished unattended and Chromium reached Service Desk pairing over trusted HTTPS using the Windows `.local` name. With the media still first in the boot order, the default entry timed out and returned to pairing from the installed disk. The installed GRUB maintenance entry opened a text console and `sudo tds-kiosk status` exited zero.
- The rebuilt switch-profile guest reached Chromium pairing under Secure Boot. The maintenance status returned a failure after a temporary host change and recovered when the address was restored. The default X11 configuration blocked console switching. The opt-in LAN guest opened tty3, and the switch guest refused suspend.
- In the cable rehearsal, Windows allowed only the scoped HTTPS rule on the test adapter. The guest kept Service Desk and Veyon on the cable and moved internet traffic to the backup Ethernet NIC after three failed cable probes. Veyon Remote View showed the pairing screen. The attempt from a client with an empty key directory exited without opening a view.

Physical Wi-Fi scan and connection, laptop UEFI and lid behavior, the temple network, and live Windows Internet Connection Sharing remain unverified. The VM used wired DHCP for LAN and an Ethernet NIC to simulate the cable backup. The Windows safety suite used mocked ICS. Screenshots and logs are stored in the private M10 evidence directory. [Physical kiosk acceptance matrix](project/ACCEPTANCE_CRITERIA.md#physical-kiosk-install)

### M10 review fixes (contract v1.1)

| Gate | Result |
| --- | --- |
| Windows `Test-KioskPreparation.ps1 -WithWslSchema` | 41 preparation checks, 37 USB assertions, 36 guest tests and 20 installer tests passed. Both rendered cloud-init seeds and the Subiquity schema passed. |
| Windows `Test-KioskUsb.ps1` | 35 standalone assertions passed. |
| Disposable Windows VHDX | Full write, CIDATA rewrite and clear-and-rebuild passed. An open file on a GUID-only FAT32 volume caused the native lock to fail before the destructive callback. Windows Storage requires a handoff of the dismounted target volume to the formatter. Other volume locks stay held through the call. |
| Source checks | Windows PowerShell parsed all five changed scripts and modules. Bash syntax passed for four scripts, and `git diff --check` passed. ShellCheck was unavailable on the Linux-only WSL PATH. |

- A fresh `-VhdPath` build booted under Gen2 Secure Boot and installed to a blank disk with the virtual NIC disconnected. Both first-boot screens appeared. Dynamic memory ran out during desktop package setup. After a restart with 2 GiB static RAM, provisioning completed and Chromium paired a fictional workstation over trusted `.local` HTTPS. The fixture pairing was revoked.
- The installed GRUB prompted for credentials when editing the kiosk entry and accepted the private test GRUB password. Normal boot and maintenance boot reached the kiosk and text login without GRUB authentication. The installed configuration had two unrestricted entries and zero recovery entries. The saved maintenance password fixture did not match the installed hash. An authorized one-boot console ran `sudo tds-kiosk status` and `tds-kiosk logs`. Status printed the kiosk IPv4 and exited zero after hostwatch reconciliation, and logs showed the provisioning and hostwatch messages. Hyper-V switch-profile media still uses its existing GRUB configuration.
- A temporary internal switch and scoped D-023 rule supported the cable rehearsal. The guest reached the Ubuntu archive over a backup Ethernet NIC standing in for Wi-Fi after three failed cable probes. Disconnecting and reconnecting the cable vNIC left the main cable default absent throughout fallback. The watchdog restored the route after the third simulated positive probe, with the probe result substituted because no live internet sharing was configured. The timer and a hostwatch reconcile produced zero routine journal lines.

### M10 re-review fixes (contract v1.2)

| Gate | Result |
| --- | --- |
| Windows `Test-KioskPreparation.ps1 -WithWslSchema` | 42 preparation checks, 52 USB assertions, 37 guest tests and 26 installer tests passed. Both rendered cloud-init seeds and Subiquity’s schema passed. |
| Windows `Test-KioskUsb.ps1` | 50 standalone assertions passed, including printable ASCII bounds, explicit replacement, preservation on denial and preview, and GRUB hash isolation from cloud-init data. |
| Source checks | Five PowerShell files parsed. PSScriptAnalyzer reported zero errors, 13 warnings and 39 informational diagnostics. `bash -n infra/kiosk/provision.sh` passed in WSL, and the round-two diff passed `git diff --check`. |

- Installer tests cover serial-only and WWN-only disk configurations, a sole disk without either identifier, path and identity enforcement in the curtin resolver, and verified GRUB payload handling. The boot-time conntrack drop-ins are covered for both seed paths. Guest tests check that status reports loose TCP pickup as off, on, or unavailable.
- A fresh Windows `-VhdPath` LAN stick installed to a blank disk under Gen2 Secure Boot with 2 GiB static RAM. The virtual NIC stayed disconnected through both first-boot pickers. After the virtual NIC was connected, provisioning used the signed Chromium bundle and the kiosk paired a fictional workstation over trusted `.local` HTTPS. The workstation came online and its pairing was revoked.
- Pressing `e` on the installed normal GRUB entry prompted for and accepted the replacement private test boot-menu password. The authentication script and generated GRUB configuration were root-only after provisioning. A scan of 23 installed installer files, including two cloud-init logs, found no raw, Base64 or hexadecimal GRUB hash patterns.
- The staged maintenance hash did not match the saved test password. An authorized one-boot GRUB console applied the matching existing private maintenance fixture to the rehearsal VM. The `tds-maint` login and `sudo tds-kiosk status` then passed. Status exited zero, verified mDNS, HTTPS and Veyon, and reported conntrack TCP loose pickup off. The v1.2 switch path was checked through its rendered seed and guest tests. Physical Wi-Fi, laptop keyboard and firmware behavior, direct cable and an in-place GRUB rotation were outside this rerun.

## M11 kiosk recovery and iframe-only external forms

D-026 retired Veyon and full-page external forms. The earlier exercises remain above as historical evidence. The M11 application suites use fictional forms and never submit the live ChMeetings form.

| Gate | Result |
| --- | --- |
| WSL Service Desk | Build, Mago format and lint, Larastan, frontend format and lint, and Vue type checks passed. Pest passed 180 tests with 2,012 assertions. |
| WSL Check Collect | The same quality gate passed. Pest passed 172 tests with 6,139 assertions. |
| Playwright | The integrated WSL suite passed all 23 tests on loopback. A focused Check Collect run also passed 14 tests. |
| WSL contracts | 31 allowed and 81 denied SQL probes passed with 34 trigger witnesses. Lease fencing, canonical JSON and the contract TypeScript check passed. |
| Windows preparation with WSL schema checks | 43 preparation assertions and 52 USB assertions passed. Both rendered seeds passed cloud-init schema validation. WSL passed 43 guest tests and 27 installer tests, including Subiquity schema validation. |
| Windows standalone tests | 148 demo safety and 50 USB assertions passed. |
| Package audits | All three npm audits and both Composer audits reported zero vulnerabilities. |
| Source and publication checks | Bash syntax and ShellCheck passed for four guest scripts. Five Windows scripts and modules parsed. The diff passed whitespace and publication scans. |

The M10 baseline was 42 preparation, 52 schema-enabled USB, 37 guest, 26 installer, 162 demo safety and 50 standalone USB checks. The 14 retired demo assertions covered registration and key inputs. The seed suites replaced legacy payload and conntrack assertions with omission checks and now verify the recovery module is included in both media paths. Guest and installer counts include startup and outage recovery, legacy cleanup and payload denials.

In the initial M11 build, the kiosk account checked the exact Service Desk health endpoint against the demo CA with a three-second timeout and a three-second interval after each check. Two failures switched Chromium to the local connecting page. Two successes returned it to Service Desk.

- A Gen2 hardware-profile VM booted from the Windows-built VHDX at `62a0fcf` with Secure Boot and its network adapter disconnected. It reached both first-boot menus offline. Wired LAN on the Default Switch then completed desktop and Chromium provisioning and paired against the existing demo over trusted `.local` HTTPS. Host memory prevented the 2 GiB static start. The isolated guest used dynamic memory, and a provisioning retry used temporary guest swap after an out-of-memory failure.
- The VM exposed a TCP listener from the Chromium bundle’s CUPS snap. The follow-up at `9cb1598` disables snap and system printing services and was applied to the installed guest. After cold boot, `sudo tds-kiosk status` reported all checks OK and exited zero, `ss -ltn` showed only loopback DNS, and UFW showed deny-incoming with one local-subnet UDP mDNS allowance. Both printing snap services remained disabled.
- Chromium retained the same process during the healthy interval. With a persisted pairing cookie, disconnecting the adapter showed the bilingual connecting screen by the 15.1-second capture. The paired welcome screen returned by the 19-second capture after reconnecting, without input. An earlier run immediately after pairing returned to the pairing screen at 17.9 seconds. [Pairing limitation](KNOWN_LIMITATIONS.md#kiosk-and-device-verification)
- After powering off, the guest booted from its installed disk with the adapter still disconnected and displayed the connecting page. Reconnecting brought back the paired welcome screen without input by the 23.2-second capture. The fixture pairing was revoked and the VM was shut down.
- The managed browser allowed the connecting page and denied a test sibling file and the containing directory. Re-running provisioning on the isolated guest removed a synthetic retired package, masked service, key artifacts and TCP firewall rule. The test used a fixture package and did not run vendor installation scripts.

### M11 review fixes

| Gate | Result |
| --- | --- |
| `Test-KioskPreparation.ps1 -WithWslSchema` | 43 preparation and 52 USB assertions passed. Both cloud-init seeds and the Subiquity schema passed. WSL passed 47 guest and 27 installer tests. |
| `Test-KioskUsb.ps1` and `Test-DemoSafety.ps1` | 50 standalone USB and 148 demo safety assertions passed. |
| WSL source checks | `bash -n` and ShellCheck passed for `infra/kiosk/provision.sh`. The direct `python3 -B infra/kiosk/tests/test_guest.py` run passed all 47 tests. |

Four guest tests were added. They cover both probe timeouts with forced Chromium shutdown, a purge failure followed by a successful retry, saved Veyon rules when UFW is inactive, and firewall commands on fresh install and upgrade. All other counts match the M11 baseline. The fake clock measured at most 14.25 seconds from the last successful check to the connecting-page launch, including the Python timeout and forced process exit. Service Desk relaunched 8.25 seconds after the host began answering.

- `New-KioskUsb.ps1 -VhdPath` built fresh `hardware` / `lan` media from `6009066` with the signed Chromium bundle. A blank Gen2 VM with Secure Boot enabled installed and reached both first-boot prompts with its adapter disconnected. Wired LAN on the Default Switch completed provisioning against the existing demo. The isolated guest used dynamic memory and temporary swap during provisioning. The maintenance fixture hash included a trailing carriage return from the test harness. The fixture account authenticated, and its password was corrected with `passwd` before the sudo checks.
- After a cold boot into maintenance, `sudo tds-kiosk status` exited zero and verified mDNS and the demo certificate. `ss -ltnu` showed only loopback DNS for TCP. UFW was active with deny incoming and one LAN-subnet mDNS allowance. The system CUPS units were inactive, and both CUPS snap services were disabled and inactive. The installed browser supervisor matched the source SHA-256. The maintenance status warned that the display manager was stopped, as expected for that boot entry.
- A normal boot reached the Service Desk pairing screen and paired a fictional workstation. The bilingual connecting page was visible by **7.040 s** after starting the Hyper-V adapter disconnect (**15 s** limit). The paired Service Desk welcome page returned without input by **5.396 s** after starting the reconnect (**30 s** limit). Both measurements include screenshot capture time. The pairing was revoked and the VM powered off. `review-link-timing.log`, `review-unplug-04.png`, `review-replug-03.png` and `review-status-firewall-cups.png` are in the private M11 evidence directory.

## M12 portable host trust and browser kiosks

M12 adds the shared site CA, the hardware LAN host-name prompt and guest settings import (KI-12, KI-13), and the home-screen kiosk and staff device setup page (SD-27, SD-28). The VM gate used integrated source `ca19d96`, disposable site CAs, fictional Service Desk fixtures and the Hyper-V Default Switch.

| Gate | Result |
| --- | --- |
| WSL app, contract and source checks | Root gate at `e1ff68e`: `tools/dev/check.sh all` passed lint, formatting, type checks, Mago and Larastan. Service Desk passed 202 Pest tests (2,216 assertions) and Check Collect 172 (6,139). |
| Playwright | Root gate at `bdb3731`: 34 passed and 2 skipped (the Chromium-only wake-lock fixture on both WebKit projects), with one retry allowed and none used. Three earlier full runs on `e1ff68e` each failed one or two different tests while another workload loaded the host: the Check Collect approval label, a 90-second external-form timeout, a guided-download wait and the offline slow-probe count. Each passed on rerun. The offline assertion now checks that probes never overlap (`bdb3731`). |
| Windows and WSL kiosk preparation and unit tests | Root gate at `aa21bcf`: 43 preparation and 53 USB assertions, both cloud-init seeds and the Subiquity schema passed. WSL passed 71 guest and 29 installer tests. `Test-DemoSafety.ps1` passed 148 assertions and `Test-KioskUsb.ps1` 51. `Test-SiteCA.ps1 -WithWslOpenSsl -FrankenPhp` passed 114 assertions at `b98b591` with `-RoutePortBase 8380`, because another project held ports 8340–8341. |
| Windows isolated setup routes | Four HTTP and trusted-HTTPS requests passed across the setup page and DER certificate. All returned `Cache-Control: no-store`. Both certificate downloads had the expected media type and matched the rig root's SHA-256 fingerprint. The VM rig used `ca19d96`. The root site CA gate at `b98b591` covered the D-028 routes: the setup page and DER certificate only, no profile path, and nothing on the cable listener. |

### Fresh-media hardware-profile VM

- `New-KioskUsb.ps1 -VhdPath` built fresh `hardware` / `lan` media with the first test site CA in **108.53 s**. A blank Gen2 VM with Secure Boot enabled reached the host-link prompt by **320 s** after selecting the offline install. The wired-network menu appeared with the adapter still disconnected. Attaching it to the Default Switch let wired DHCP reach the host-name prompt with the media's label prefilled. A console-input error entered an extra letter on the first pass. Replaying the stock picker rejected a label with a period and saved the corrected label. The guest initially ran out of memory while unpacking packages. The retry used a 1.5 GiB dynamic memory floor, 4 GiB of temporary swap in addition to the installer swap, and repaired the interrupted package transaction with `dpkg --configure -a` and `apt-get --fix-broken install` before restarting provisioning.
- Provisioning completed. The first paired Chromium welcome screen was captured **222.56 s** after the provisioning retry marker. In maintenance, `sudo tds-kiosk status` reported `OK Trusted root` with the SHA-256 fingerprint and subject, reported `OK Service Desk HTTPS` and exited **0**. The guest used a manual IPv4 pin on the Default Switch and paired with a fresh code over trusted HTTPS.
- The rig switched to a second host name under the same authority. In maintenance, `set-host --lan <name>` followed by `set-host <ipv4>` selected the new name and pinned the Default Switch address. Status verified the manual address and Service Desk HTTPS with the original root and exited **0**. After reboot, the kiosk requested a fresh code. The fixture workstation reported `paired: true` and `presence: online` by **12.41 s** from the start of code issuance, with the existing kiosk trust.
- The second site's `-SettingsOnly` rewrite took **8.29 s** with the verified package cache. On the guest, `import-settings` displayed the old and proposed root fingerprints by the **5.36 s** capture. Typing `n` cancelled the import. Before and after digests matched for the kiosk settings, the native probe CA and the system trust anchor. Typing `y` on the next attempt produced `Settings imported.` by the **7.41 s** capture. While the rig still served the old chain, status reported `FAIL Service Desk HTTPS`. An OpenSSL test using the new probe CA returned `certificate signature failure`.
- With the replacement authority serving the same origin, the guest probe CA matched the replacement fingerprint, the system trust store verified that CA, and `sudo tds-kiosk status` verified HTTPS and exited **0** by the **4.41 s** capture. After a normal reboot, Chromium showed the paired welcome screen and the fixture workstation reported online. The replacement rig needed an ACL repair on its isolated authority directory before it could start. The retry reached health in **23.88 s**. The test roots had zero matching entries in the Windows user and machine root stores.
- The stale-manifest copy returned `CIDATA file checksum mismatch.` by the **3.41 s** capture and exited **1**. The installed settings and both trust-file digests still matched the post-import baseline.
- KI-11 passed on the original pairing. The local bilingual connecting page appeared by **7.394 s** from the start of the Default Switch adapter disconnect. The paired Service Desk welcome screen returned without input by **13.532 s** from the start of reconnect. Both times include capture time. The limits were 15 s and 30 s respectively.
- In maintenance, `ss -ltn` showed two TCP listeners, both loopback DNS on port 53. The provisioning completion marker was present.
- Cleanup took **9.01 s**. Both disposable VMs were off, the temporary firewall rule and rig processes were gone, and `Get-NetTCPConnection` found zero listeners on ports 8110–8112. The stopped VMs, media and private evidence were retained for root.

Guest status output is recorded with the subject, fingerprints, host names and IP addresses omitted. The VM used media from `ca19d96`. The root site CA gate covered D-028 rollback recovery and Windows root retirement, including failure after retirement restoring the previous site root and its trust record.

See [physical kiosk setup](KIOSK_PHYSICAL_SETUP.md) and [browser device setup](DEVICE_KIOSK_SETUP.md) for owner procedures.

## M13 quiet kiosk console and battery display

M13 covers quiet startup and interactive consoles, battery reporting in Linux maintenance, and the Service Desk kiosk and console battery indicators (KI-14 and SD-29). The automated checks use simulated battery readings. Physical console output and live battery behavior remain owner acceptance checks.

| Gate | Result |
| --- | --- |
| WSL app checks | `tools/dev/check.sh all` passed at `799dc43`: Service Desk 204 Pest tests (2,316 assertions), Check Collect 172 (6,139). The baseline was 202 and 172. |
| Playwright | Full suite at `799dc43` with `--retries=1`: 34 passed, 4 skipped, 1 flaky and 1 failed. Both misses were Check Collect specs that M13 does not touch: a download timed out under host load, and its retry hit the first attempt's data. Rerun alone, both specs passed 7 of 7. The new battery cases passed in the Chromium phone and tablet projects. WebKit reported no Battery Status API and sent no header. |
| Guest and installer | At `01dd535`: 90 guest tests (the console cases rewritten for the function form, plus signal-during-cleanup, retained-interrupt, descriptor-close, handler-restore and caller-mask cases; the GRUB quoting case also under `mawk`), 30 rendered installer tests and Bash syntax. One guest run during a transient WSL service outage failed in settings-import rollback. Six later runs passed. |
| Windows | At `01dd535`: Test-KioskPreparation `-WithWslSchema` 43 checks, and Test-KioskUsb 60. At `799dc43`: Test-DemoSafety 148 and Test-SiteCA 114. |
| Review | Independent review M13R found one important console-restore race, an important product limit (full battery on a charger looks like no battery) and a minor GRUB quoting issue. Root fixed the race and the quoting at `eb19042` and the re-check follow-ups through `01dd535`, and documented the limit. [Findings](project/REVIEW_FINDINGS.md#m13-quiet-kiosk-console-and-battery-review) |

See the [physical kiosk procedure](KIOSK_PHYSICAL_SETUP.md#physical-acceptance) and [device setup procedure](DEVICE_KIOSK_SETUP.md#check-the-kiosk) for owner checks.

## M14 pasted ChMeetings links, Windows kiosk and kiosk keyboard

M14 covers SD-30 to SD-32, KI-15 and KI-16:
- pasted ChMeetings links on the External forms page;
- the Windows browser kiosk for Windows 11 Home or Pro;
- swallowed Linux kiosk shortcuts;
- kiosk text-size buttons;
- localized native validation messages.

The host bootstrap `Install-TdsHost.ps1` joined the batch. No test fetched a ChMeetings URL or submitted a live form. No live kiosk changes were made on the Windows host.

| Gate | Result |
| --- | --- |
| WSL app checks | `tools/dev/check.sh all` passed at `31a5445`: Service Desk 217 Pest tests (2,413 assertions), Check Collect 172 (6,139). The M13 baseline was 204 and 172. |
| Playwright | Full suite at `6a43b67` with `--retries=1`: 47 passed and 4 skipped, with none flaky or failed. An earlier run at `7cf24ca` missed three specs under host load. Rerun alone, the external-forms spec passed 5 of 5. Later commits change only Service Desk PHP (covered by Pest) and Windows kiosk files. |
| Guest and installer | At `31a5445`: 93 guest tests (twice) and 30 rendered installer tests, 2 of them skipped. The guest import-settings rollback tests need `/usr/sbin` on `PATH`. With a `PATH` lacking it they fail, on `main` too, and that earlier root-gate failure is recorded as a test-environment dependency rather than a regression. |
| Windows | At `bd582f4` or later: Test-WindowsKiosk 201 checks, including compiling the shell and running the installer `-WhatIf` under Windows PowerShell 5.1. At `31a5445`: Test-SiteCA 114 and Test-KioskPreparation `-WithWslSchema` with 66 USB assertions and the Subiquity schema. At `6a43b67`: Test-DemoSafety 155. The first site CA and preparation runs failed during a WSL service outage and passed on rerun. |
| Review | Independent review M14R plus re-checks M14R2, M14R3 and M14R4. Findings M14R-01 to -23 are fixed or accepted with reasons. Root accepted M14R-24 to -27 and closed the loop. [Findings](project/REVIEW_FINDINGS.md#m14-pasted-chmeetings-links-windows-kiosk-and-kiosk-keyboard-review) |

Not verified by agents:
- the Windows kiosk on a new Windows 11 Home VM or a real PC: install, sign-in, shortcuts, Ctrl+Alt+Del, update recovery and `-Remove`;
- the Linux shortcut grabs on a kiosk VM or the Lenovo;
- the touch keyboard;
- the live ChMeetings pages.

## Outstanding acceptance

| Requirement | Owner or release check |
| --- | --- |
| T-4, CC-5, DEMO-2/5 | Use physical iPhone Safari and Android Chrome to scan the correct LAN QR, capture both sides, test retry, sign and submit, then find the reference as collector. Exercise pen/touch and the staff-assisted route. Test reachability from the approved network and denial from outside it. [Physical device rehearsal](DEMO_GUIDE.md#physical-device-rehearsal) |
| T-4/5, CC-21/24 | Print a multi-page Chinese batch report and check legibility, clipping, repeated headers, revision, totals and space for the collector signature. Rehearse signing and handing over the printed revision with the fictional originals, then recording that revision digitally. [Handover procedure](DEMO_GUIDE.md#demo-2--check-collect) |
| G-4 | Operator acceptance with coding tools closed remains a separate rehearsal. [Owner procedure](DEMO_GUIDE.md#rehearsal-with-coding-tools-closed) |
| SD-27, SD-28, KI-12 | Verify iPhone certificate trust, the Home Screen app, Guided Access, finger signing without page scroll in real Safari and profile removal after the test. Install on the Lenovo and repeat the trusted host move. Verify Android when a tablet is available. [Owner procedures](project/ACCEPTANCE_CRITERIA.md#owner-procedures-for-t-4) |
| KI-14, SD-29 | Reinstall the Lenovo kiosk from rebuilt media and check first-boot prompts, provisioning progress and maintenance output. Compare battery percentage and charging state across maintenance, the kiosk and the console. Check Android battery display when a device is available. [Owner procedures](project/ACCEPTANCE_CRITERIA.md#owner-procedures-for-t-4) |
| SD-30, KI-15, KI-16 | Paste the temple's ChMeetings link once on **外部表单 · External forms** (the demo restart also carries the `.env` link forward) and open it on the kiosk. Reinstall the Lenovo from current media and check that Ctrl+T, Ctrl+N and the other blocked shortcuts do nothing while zoom and Ctrl+W still work. Run `Install-TdsWindowsKiosk.ps1` on a spare Windows PC: sign-in, Switch user, the touch keyboard and `-Remove`. [Windows kiosk setup](WINDOWS_KIOSK_SETUP.md) |

Use fictional fixtures for all reruns. Record the SHA, runtime and device/browser versions, the command or operator steps, expected and actual results, pass/fail/skip counts, and where sanitized evidence is stored. Automated commands and the ignored artifact locations are in the development guide. [Reproduction commands](DEVELOPMENT.md#run-the-gates)
