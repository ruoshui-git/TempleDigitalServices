# Task Ledger

| # | Task | Env | Provider / model | Task / thread id (prefix) | Branch / output | Status |
|---|---|---|---|---|---|---|
| 0.1 | Phase 0 smoke: WSL orchestrator + nested worktree | WSL | codex_ws1 / gpt-6.2-sol → codex_ws2 / gpt-6-luna | `remote-delegate:34c20a61`, WSL thread `mcp:launch:b8f6c8ab`; nested `delegate-task:d8cbb4f3` | `t3/nested-worker-smoke` → merged `2b40103` | Done, verified |
| 1.1 | Research: primary stack selection | Windows | codex_ws2 / gpt-6.2-sol (high) | `delegate-task:50e2f9d7` | `docs/research/01-stack-selection.md` | Done, spot-checked |
| 1.2 | Research: frontend, capture, signature libs | Windows | codex_ws3 / gpt-6.2-sol (high) | `delegate-task:cf50a1cd` | `docs/research/02-frontend-libraries.md` | Done |
| 1.3 | Research: Veyon, Linux kiosk, Hyper-V | Windows | codex_ws4 / gpt-6.2-sol (high) | `delegate-task:df3a0b89` | `docs/research/03-kiosk-veyon-hyperv.md` | Done |
| 1.4 | Spike: Windows-native runtime (FrankenPHP, PDF, XLSX) + ChMeetings iframe | Windows | codex_ws1 / gpt-6.2-sol (high) | `delegate-task:67360fb4` | `docs/research/05-spike-windows-runtime.md` (evidence: `C:\Users\Ruoshui\tds-spikes\windows-runtime`) | Done, evidence inspected |
| 1.5 | Spike: WSL sudo-free dev toolchain (php.new, starter kit, Nuxt UI, Boost, PDF) | WSL | codex_ws2 / gpt-6.2-sol (high) | `remote-delegate:5cc86980`, WSL thread `mcp:launch:3ac41695` | `docs/research/06-spike-wsl-toolchain.md` | Done |
| 1.6 | Research: production ownership & security model | Windows | codex_personal / gpt-6.2-sol (high) | `delegate-task:6bb1eaa8` | `docs/research/04-production-security.md` | Done |
| 1.7 | WSL restart + dev profile (root, owner-authorized) | Windows/WSL | root | — | `ENVIRONMENT.md` resilience section, D-009 | Done; T3 WSL backend restored by root via `tools/dev/t3-wsl-serve.sh` |
| 2.1 | Independent architecture review v0.1 | Windows | codex_personal / gpt-6.2-sol (xhigh) | `delegate-task:89b38f65` | `REVIEW_FINDINGS.md` (19 findings; resolved in v0.2 `3a66620`) | Done |
| 2.2 | Re-review architecture v0.2 (AR resolution) | Windows | codex_ws3 / gpt-6.2-sol (high) | `delegate-task:9414c66d` | `REVIEW_FINDINGS.md` RR-01..12 → v0.3 §12 | Done |
| 3.1 | M1a orchestrator: foundation + Linux risk smokes (A: CJK PDF, B: signed-derivative composition, C: both apps/HTTPS/cookies/CSP) + CONTRACTS.md draft + CI | WSL | codex_ws1 / gpt-6.2-sol (high) → workers ws2–ws4/personal | `remote-delegate:37dd1975`, WSL thread `mcp:launch:424b711a`; workers `delegate-task:1bd1e8b5` (security), `ecd3767e` (design), `7261bd77` (PDF) | `integration/m1a` @ `1919888` → merge `c023db6` (pushed as `review/m1a`) | Done. **Root re-verified** in a fresh worktree: check.sh all OK; Pest SD 72/372, CC 73/382; e2e 2/2; PDF smokes 0 px diff |
| 3.2 | Independent review: M1a code | Windows | codex_personal / gpt-6.2-sol (high) | `delegate-task:8dc70d2e` | REVIEW_FINDINGS M1R-01..09 | Done (merge with fixes) |
| 3.3 | Independent review: CONTRACTS.md + R1–R12 | Windows | codex_ws2 / gpt-6.2-sol (high) | `delegate-task:b3a8619e` | REVIEW_FINDINGS CR-01..13 (all accepted) | Done |
| 3.4 | M1b: Windows runtime scripts + Windows smokes W1–W5 | Windows (worktree) | codex_ws1 / gpt-6.2-sol (high) | `delegate-task:a2d139a0` | `t3/m1b-windows-runtime` @ `60d6ae7` | Done (see 3.4 result) |
| 3.5 | CONTRACTS v1: resolve CR-01..13, full DDL/triggers/TS types, executable probes | Windows (worktree) | codex_ws3 / gpt-6.2-sol (xhigh) | `delegate-task:473195fb` | `t3/contracts-v1` @ `5de419f` | Done; root reran verify.py (28+76 probes, 0 fail) and tsc --strict; FROZEN (D-013) |
| 3.6 | M1a review fixes M1R-01, 04–09 | WSL (own worktree) | codex (personal) / gpt-6.2-sol (high) | `remote-delegate:6a2b7dd1`, WSL thread `mcp:launch:a958d127` | `t3/m1a-review-fixes` | Done @ `b145ad9`, merged `616d988`. **Root re-verified:** Pest SD 79/427, CC 81/448 (only placeholder tests removed); e2e 3/3 |
| 3.4 (result) | M1b delivered @ `60d6ae7`: W1–W5 passed on Windows (PDF ~2.1 s); merged locally as `e0f7b8f` (conflicts resolved), pushed `review/m1b` | | | | | Verification + review pending |
| 3.7 | Independent review: M1b Windows scripts | Windows | codex_ws4 / gpt-6.2-sol (high) | `delegate-task:31d76308` | REVIEW_FINDINGS M1BR-01..11 | Done (do not merge as-is) |
| 3.8 | M1b review fixes M1BR-01..11 (+D-014) | Windows (worktree) | codex_ws1 / gpt-6.2-sol (high) | `delegate-task:f3c2480a` | `t3/m1b-review-fixes` @ `ff19d01` → merged `aed5b31` | Done. **Root re-verified:** WSL Pest 79/427 + 81/448, e2e 3/3; Windows Run-AcceptanceTests Pest 79/79 + 81/81, Smoke C 3/3, native Chrome PDF 0 px diff |
| 3.7b | Root Windows acceptance run on `review/m1b` (`f23bdc7`) | Windows | root | — | `Run-AcceptanceTests.ps1 -PortBase 8370` | Smoke C 3/3 on Windows over HTTPS (space+CJK path); Pest SD 78/79, CC 80/81: Windows handle-release teardown error in the new SqliteTransactionTest → added to task 3.8 |
| 3.9 | Host config (root): runtime install + seed, scoped firewall rules applied, LAN HTTPS verified; CA trust pending owner dialog | Windows | root | — | ENVIRONMENT.md host-configuration section | Done. CA trusted by the owner and verified via the system store (200 on all three addresses) |
| 4.1 | M2/M3 phase A orchestrator: Phase 0 idempotency v1 (both apps) → A1 CC domain ‖ A2 SD core (+ minimal console/kiosk, two-context e2e) | WSL | codex_ws2 / gpt-6.2-sol (high) → workers ws3/ws4/personal | `remote-delegate:ed07aeca`, WSL thread `mcp:launch:d4cb222b`; workers `06877c7a` (idempotency), `646c24c6` (CC domain), `b727b9ce` (SD core) | `integration/m2a` @ `7eb60fb` | Done; 2 CONTRACT ISSUEs → D-015 (v1.1). Root verification + review pending |
| 4.2 | Independent review: M2/M3 phase A | Windows | codex_personal / gpt-6.2-sol (high) | `delegate-task:cda6404a` | REVIEW_FINDINGS M2AR-01..08 | Done (do not merge) |
| 4.3 | Phase A review fixes M2AR-01..08 + v1.2 implementation | WSL (own worktree) | codex_ws3 / gpt-6.2-sol (high) | `remote-delegate:316c2f74`, WSL thread `mcp:launch:28c1ff4b` | `t3/m2a-review-fixes` @ `85c3606` | Done. **Root re-verified:** SD 117/1050, CC 137/1244, e2e 5/5, npm audit 0; merged to main |
| 5.1 | Phase B orchestrator: B1 CC member ‖ CC collector ‖ CC batches/exports/secretary; B2 SD guided+signing ‖ SD external/history/mirror (screenshots for root review) | WSL | codex_ws4 / gpt-6.2-sol (high) → workers ws1/ws2/ws3/personal | `remote-delegate:60313b0e`, WSL thread `mcp:launch:d18e3d98`; workers `ca0bd25c` (CC member), `2f6014c8` (CC collector), `74ec1f41` (CC batches/secretary), `2e11c03b` (SD guided+signing), `f06b7b79` (SD external/history/mirror) | `integration/phase-b` @ `5ef3de9` | Delivered; 5 CONTRACT ISSUEs → D-018 (v1.3). Root verification + reviews running. Phase B reported WSL SD Pest 125/1376, CC Pest 154/2131, Playwright 15/15, frozen schema and contract checks, and clean npm audits. Native Windows safety 46/46. |
| 5.2 | Docs draft 1: SECURITY, PRODUCTION_READINESS, REQUIREMENTS_DISCOVERY, ACCEPTANCE_CRITERIA matrix | Windows (worktree) | codex_personal / gpt-6.2-sol (medium) | `delegate-task:bd6770a2` | — | Failed: personal account usage limit; retried as 5.2b |
| 5.2b | Docs draft 1 (retry) | Windows (worktree) | codex_ws2 / gpt-6.2-sol (medium) | `delegate-task:b0ffd165` | `t3/docs-draft-1` @ `a4d29ba` | Done; root checked the 5 Verified rows against root-verified runs; merged |
| 5.3 | Independent security/correctness review: phase B | Windows | codex_ws1 / gpt-6.2-sol (high) | `delegate-task:a92651e3` | REVIEW_FINDINGS PBS-01..06 | Done (request changes) |
| 5.4 | Independent UX/accessibility review: phase B (drives running apps) | WSL | codex_ws2 / gpt-6.2-sol (high) | `remote-delegate:e5cca06b`, WSL thread `mcp:launch:2280fe7b` | REVIEW_FINDINGS UX-01..14; WSL `~/tds-evidence/ux-review-phase-b/` | Done (member/kiosk poor) |
| 5.5 | Phase B fix orchestrator: PBS-01..06 + UX-01..14 + D-018..D-020 (contracts v1.3) | WSL | codex_ws3 / gpt-6.2-sol (high) → workers ws1/ws2/ws4 | `remote-delegate:25fcadb2`, WSL thread `mcp:launch:f13146ad` | `integration/phase-b-fixes` | Ready for root review. WSL gate passed with SD Pest 134/1693, CC Pest 159/2245, Playwright 19/19 and HTTPS-origin runtime 4/4, schema equality, 112 contract probes, bilingual axe and clean npm audits. Native Windows safety 58/58. Full native acceptance and physical-device checks remain. |

Phase A worker integration details from `integration/m2a`

- M2/M3-A Phase 0: shared idempotency leases and replay   WSL   codex_ws3 / gpt-6.2-sol (high)   `delegate-task:06877c7a`   `t3/shared-idempotency-support` @ `fd1b791`   Integrated. File-backed SQLite fencing and schema checks passed.
- M2/M3-A Phase A1: Check Collect domain   WSL   codex_ws4 / gpt-6.2-sol (high)   `delegate-task:646c24c6`   `t3/check-collect-domain-phase-a1` @ `467c3a4`   Integrated. Migrated schema matched, with 28 allowed and 76 denied probes.
- M2/M3-A Phase A2: Service Desk core   WSL   codex (personal) / gpt-6.2-sol (high)   `delegate-task:b727b9ce`   `t3/service-desk-core-phase-a2` @ `17971e2`   Integrated. Migrated schema matched, with 5 allowed and 4 denied probes. Four Playwright tests passed.

Phase B worker integration details from `integration/phase-b`

| Slice | Worker | Delegate task | Branch / revision | Integration |
|---|---|---|---|---|
| CC member | codex_ws1 | `delegate-task:ca0bd25c-cdda-4245-84eb-bacbe2b760fa` | `t3/051c99a8` @ `2dce5b3` | Integrated. Worker verified 142 Pest and 6 Playwright tests. Replacement reload contract issue pending. |
| CC collector | codex_ws2 | `delegate-task:2f6014c8-1b76-4e4a-9bf0-2ed7019642bf` | `t3/f0ca05d1` @ `950c03e` | Integrated. Worker verified 145 Pest tests, 3 Playwright tests and 16 axe scans. |
| CC batches and secretary | codex_ws3 | `delegate-task:74ec1f41-0bc6-4b5c-bcd9-cb7acbb7b0b7` | `t3/6a1ba55f` @ `e617113` | Integrated. Worker verified 140 Pest tests, a Playwright handover, and multipage PDF totals. |
| SD guided registration and signing | codex_ws2 | `delegate-task:2e11c03b-0518-4d97-8c4d-7ce912cdba4f` | `t3/b065a190` @ `fb0dfb7` | Integrated. Worker verified 122 Pest tests, three browser tests, and exact page text and raster comparison in both languages. |
| SD external apps, history and mirror | codex_ws1 | `delegate-task:f06b7b79-a845-4046-ae12-593b6ec54958` | `t3/23848676` @ `83f7781` | Integrated. Worker verified 120 Pest tests, seven browser tests, and 46 Windows safety checks. |

Phase B fix worker integration details from `integration/phase-b-fixes`

| Slice | Worker | Delegate task ID | Branch / revision | Integrated findings |
|---|---|---|---|---|
| Check Collect | codex_ws1 | `node:delegated-task:command%3Amcp%3Abb4cb7b5-1061-43e9-9b25-594a4d3d8d3c%3Adelegate-task%3Aeb307692-d047-40dd-a222-8b6b227495ca` | `t3/check-collect-phase-b-fixes` @ `045c87d` | PBS-01–03 (application), PBS-06, UX-01–09 (member half of UX-02), D-018 #1, D-019. |
| Service Desk and contracts | codex_ws2 | `node:delegated-task:command%3Amcp%3Abb4cb7b5-1061-43e9-9b25-594a4d3d8d3c%3Adelegate-task%3A3f6426c8-f205-4436-b5f7-c1fac44ea199` | `t3/service-desk-phase-b-fixes` @ `948ec96` | PBS-04–05, UX-02 (kiosk), UX-10–14, D-018 contract updates and #2–5 implementation, D-020. |
| Windows launcher and Caddy | codex_ws4 | `node:delegated-task:command%3Amcp%3Abb4cb7b5-1061-43e9-9b25-594a4d3d8d3c%3Adelegate-task%3A6235cfe2-1066-4f9b-bba8-eb27ff2c3c0a` | `t3/phase-b-infra-launcher-fixes` @ `5e965bc` | PBS-01–03 (Caddy, Windows launcher and WSL development parity). |
| 5.6 | Root verification of phase B + fixes: WSL fresh run SD 134/1693, CC 159/2245, e2e 19/19, probes 112, audit 0; Windows Test-DemoSafety pass; **Windows Run-AcceptanceTests FAILED** (SD PairingAttemptsTest concurrent processes; CC MemberHttpTest 308 vs 200; member fixture command) | WSL + Windows | root | — | local merge `96d02e0` (not pushed) | Windows fixes → 5.7 |
| 5.7 | Fix Windows acceptance failures (phase B) | Windows (worktree) | codex_ws5 / gpt-6.2-sol (high) | `delegate-task:6702b9c7` | `t3/phase-b-windows-fixes` @ `b3314a9` → merged `f170796` | Done. **Root re-verified on both OSes:** WSL SD 134/1693, CC 160/2250, e2e 19/19, probes 112, audit 0; Windows Pest 134/134 + 160/160, Playwright 19/19, PDF 0 px, safety 58/58. Phase B merged to main |
| 6.1 | M4a orchestrator: demo seeders (DEMO-2 ~100 checks; SD demo), DEMO-1/DEMO-2 walkthrough tests, launcher/reset, operator docs (START_HERE, USER_GUIDE, DEMO_GUIDE, DEVELOPMENT, KNOWN_LIMITATIONS) | WSL | codex_ws5 / gpt-6.2-sol (high) → workers ws1–ws4 | `remote-delegate:fe79b845`, WSL thread `mcp:launch:8e86a8da` | `integration/m4a` @ `4c1ed6b` | Done. **Root re-verified (WSL):** SD 134/1716, CC 161/6022, e2e 21/21 (DEMO-1/DEMO-2 walkthroughs), probes 112, audit 0. Windows verification follows |
| 6.2 | M4b prep: unattended kiosk VM build + Veyon scripts + KIOSK_SETUP (no VM created; root executes later) | Windows (worktree) | codex_personal / gpt-6.2-sol (high) | `delegate-task:b8dc8037` | — | Failed: personal account still at usage limit; retried as 6.2b |
| 6.2b | M4b prep (retry) | Windows (worktree) | codex_ws3 / gpt-6.2-sol (high) | `delegate-task:09e2c2ed` | `t3/m4b-kiosk-prep` @ `464f54d` (unmerged until live validation) | Done: cloud image + NoCloud CIDATA + Xubuntu-minimal X11; qemu-img conversion; Veyon extracted (no service); all assets SHA-256 verified; root reviewed New-KioskVM (safe deletes, Gen2, SecureBoot UEFI CA, 2 vCPU, 2 GiB static) |

## M4a integration

| Slice | WSL worker | Delegate task prefix | Pushed branch and commit |
|---|---|---|---|
| Check Collect seed data and integrity | `codex_ws1` | `delegate-task:f4ee4044` | `t3/m4a-cc-seed` at `2a3966c` |
| Service Desk seed data and walkthrough | `codex_ws2` | `delegate-task:a9e9f267` | `t3/m4a-sd-demo-seeds-walkthrough` at `6ba4e3d` |
| Operator documentation | `codex_ws3` | `delegate-task:4066f455` | `t3/m4a-operator-docs` at `0805581` |

The three workers used `gpt-6.2-sol` with high reasoning effort. `integration/m4a` integrated them from `dfa2167` in a separate WSL worktree. The application and browser evidence is for `802f9ab`. Both Pest suites passed with Service Desk 134 tests and 1,716 assertions, and Check Collect 161 tests and 6,022 assertions. Playwright passed 21 of 21, including both seeded walkthroughs. Frozen-contract probes, PDF smokes, npm audits and the publication scan passed. Native Windows, the live ChMeetings view, the kiosk VM and physical devices remain unverified.
| 6.3 | Root Windows verification of M4a (`1e8e904`): safety 58/58; Pest SD 134/1716, CC 161/6022; DEMO-1 passed; **DEMO-2 failed**: concurrent first GET /login → sanitized 500 on Check Collect (19 specs did not run) | Windows | root | — | — | Fix → 6.4 |
| 6.4 | Fix Windows concurrent first-request 500 (likely Blade compile rename race) | Windows (worktree) | codex_ws5 / gpt-6.2-sol (high) | `delegate-task:f8bd98b2` | `t3/m4a-windows-fixes` @ `fb3b5ce` → merged `9768b66` | Done. Root cause: concurrent Blade compile rename → Windows access denied (26/30 failed); views precompiled at start; plus a batch revision UI race. **Root re-verified:** WSL 134/1716, 161/6022, e2e 21/21; Windows safety 58/58, Pest 134+161, Playwright 21/21, cold start 30/30; real install+reset+start OK; firewall reconciled to add mock port 8112 (D-014 scope) |

## M4b live integration and M5 final review

| Task | Windows assignment | Delegate task identifier | State |
| --- | --- | --- | --- |
| 6.5 | Root, kiosk and Veyon | Root | Verified VM creation, offline base checkpoint and Ubuntu boot. Managed guest HTTPS, locked account, scoped firewall, and Windows live form view/return verified. Signed Chromium snap download blocked. See 7.7 for the separate diagnostic guest. |
| 7.1 | Independent security and correctness review, ws3 | delegate-task:d9890ecf-6bba-4123-a6d4-ede9d478a739 | Completed at cf82344. Four findings assigned below. |
| 7.2 | Independent UX and handover review, ws4 | delegate-task:ae5d3d4e-a657-4ea7-b14c-02364d51b2ac | Integrated aab86c8. Two UX findings assigned below. |
| 7.3 | Check Collect evidence integrity, ws3 | delegate-task:d42f003c-aefb-4afd-900a-85ed31e57dce | Integrated 0730116. Windows Check Collect 167 tests / 6,060 assertions. |
| 7.4 | Service Desk signing cleanup, ws1 | delegate-task:aeb7103b-7a4b-40fc-a99c-d1698c3aa294 | Integrated b3308f3. Windows 17 focused tests. Root WSL Service Desk 140 tests / 1,785 assertions. |
| 7.5 | Agreement acknowledgment and draft expiry warning, ws4 | delegate-task:b4863a91-1c57-4bca-8597-7991d9322670 | Integrated 2a80a3f at a9feac9. Both language paths and the expiry warning passed the browser regressions. |
| 7.6 | Acceptance matrix evidence review, ws3 | delegate-task:5f6f3c9b-c62b-49ef-bd2d-223ccd07624b | Integrated 79dfb6a. Verified 76 requirement rows, 36 links and anchors, and 27 test references. |
| 7.7 | Diagnostic Veyon acceptance | delegate-task:c2ff3bce-516d-4f84-ba6c-1703d6f4395f | Veyon 4.11.6 view/control, lock/unlock, CLI application launch, key denial and network scope verified on disposable X11. Original diagnostic VM restored and stopped. Managed-guest Chromium and the Master preset menu remain open. |
| 7.8 | Root, release integration and validation | Root | WSL and native Windows each passed 307 Pest tests and 22 Playwright tests. Hosted CI passed all three jobs at caf10ef. PDF/XLSX/ZIP checked, 112 contract probes, 58 Windows safety checks and 30/30 parallel cold requests. Published fictional-data desktop tag; Chromium guest and physical checks recorded in the handoff. |

## Post-release acceptance repairs

The four assignments start at the published demo revision `f5cdfd2`. Root owns integration, validation of the combined changes, and reconciliation of the acceptance matrix. Physical-device and owner acceptance require evidence from the relevant device or person.

| Task | Account | Delegate task identifier | Scope |
| --- | --- | --- | --- |
| 8.1 | ws1 | delegate-task:08053981-5726-44a1-980e-e4c0b5ee09d0 | Preserve custom purposes through member re-signing, enable batch assignment from review, and distinguish batches and checks in selectors. |
| 8.2 | ws2 | delegate-task:e7c07477-b000-43dd-8bb7-2dee5cfb8593 | Match the visitor's answered state in the employee mirror, resolve the password-confirmation test failure, and verify accessible agreement use. |
| 8.3 | ws5 | delegate-task:083e4ded-7e21-461b-9be8-743b0856a257 | Rehearse managed-guest Chromium startup and recovery, Veyon operations, and network isolation on available infrastructure. |
| 8.4 | ws3 | delegate-task:3cd9beae-e517-4ae4-8fbb-1e11cf934dc3 | Exercise separate app deployment and the operator runbook, produce shareable diagnostics evidence, and correct handoff instructions and acceptance claims. |

## Post-release operations audit

| Work | Assignment | Delegate task identifier | Evidence |
| --- | --- | --- | --- |
| Shareable diagnostics in both apps | `codex_ws1` / `gpt-6.2-sol` | `delegate-task:3b2f30f2-b83c-4192-921a-ae3e51ffda04` | `a385b43` passed 145 Service Desk and 172 Check Collect Pest tests in the evidence generator. Both apps loaded exact-source aggregate reports. Mago and Larastan passed. |
| Standalone Windows packages | `codex_ws2` / `gpt-6.2-sol` | `delegate-task:3e86dd19-5139-417c-b3fd-a2496bf97bce` | `60c862c` passed 43 standalone smoke checks, 58 launcher safety checks and five Windows Playwright tests. Both packages served independently after their isolated launchers exited. |

The operations branch integrates both changes and carries the exact release CI record and the owner follow-up procedures. See [Test results](../TEST_RESULTS.md) and the [acceptance matrix](ACCEPTANCE_CRITERIA.md).

## Managed kiosk acceptance

| Task | Assignment | Delegate task identifier | Evidence |
| --- | --- | --- | --- |
| 9.1 | Windows managed Hyper-V guest | `delegate-task:18c8dcf7-8200-4336-af0d-2f72ed88e85b` | Signed Chromium installed directly. Corrected graphical startup and browser policy. The managed guest passed kiosk and Veyon checks, with 17 preparation and 58 demo safety checks. ChMeetings showed sign-in in the configured view, so only `base-OS` was retained. [Managed guest rehearsal](../KIOSK_SETUP.md#managed-guest-rehearsal-on-2026-12-03) |
| 9.1 review | `codex_ws1` / `gpt-6.2-sol` | `delegate-task:251d3da2-2cc5-42a0-9fd1-8161993a787f` | Read-only review. One finding about the new-tab policy's documented scope and two small teardown/test gaps. Root fixed all three. 18 preparation checks and 58 Windows demo safety checks passed. |
| 9.2 | Windows managed Hyper-V guest | `delegate-task:89aa7f40-ad34-4f54-91b5-ac2fe67f9644` | Implemented CONTRACTS v1.4. The public ChMeetings form rendered with the demo notice in the guest and Veyon Remote view. Return, welcome and policy denial passed. Ended the session, revoked pairing and saved `validated-kiosk`. Windows passed 28 preparation and 58 safety checks. WSL passed 161 Service Desk Pest tests and both targeted Playwright tests. [Managed guest follow-up](../KIOSK_SETUP.md#public-chmeetings-form-follow-up-on-2026-12-03) |
| 9.2 review | `codex_ws2` / `gpt-6.2-sol` | `delegate-task:2e9a1fe9-c4b7-4a51-8c94-a7b099bf49c1` | Read-only security review. Root fixed form identifiers to plain tokens, rejecting dot segments, percent-encoding and slashes. It also widened the label/note guard to scheme-less and nested-host references, with tests. The shared kiosk `frame-src` redirect case predates this change and is recorded in Known limitations. Seeding stays on `liveConfigured()`, because effective availability already requires the frame allowlist. |

## M10 physical kiosk install

Planned under D-022 and D-023 against [kiosk-install contract v1](contracts/kiosk-install.md), starting from `main@a404e15`. The orchestrator integrates on `integration/m10-physical-kiosk`. Root verifies in Hyper-V VMs. Real Wi-Fi hardware, the owner's laptop and the temple network stay unverified.

| Task | Assignment | Delegate task identifier | State |
| --- | --- | --- | --- |
| 10.0 | Orchestrator, `codex_ws1` / `gpt-6.2-sol` (high) | `delegate-task:721804e5-b316-4e8e-923c-742b91c71e40` | Stopped during the final clean-install rehearsal after the account ran out of credits. The three slices and integration fixes were pushed. |
| 10.0b | M10 completion, `codex_ws3` / `gpt-6.2-sol` | `delegate-task:da33b4d5-a201-4d44-a0fe-e7aff922db69` | Completed the final clean-install rehearsal and integration gate. [M10 results](../TEST_RESULTS.md#m10-physical-kiosk-install) |
| 10.1 | Guest provisioning, `codex_ws2` / `gpt-6.2-sol` | `delegate-task:ad590cdd-868c-4a30-992c-ff8a3eff4a65` | Integrated `95a4f18`. Guest behavior and 30 mock tests. Six switch policy comparisons matched the legacy generator. |
| 10.2 | Installer media, `codex_ws3` / `gpt-6.2-sol` | `delegate-task:7409a0c7-992a-40d6-93bc-ff9f8f5e32fe` | Integrated `1f9e45c`. The schema-enabled USB gate passed 30 Windows assertions and 17 WSL installer tests. Signed media and the P2-only rewrite passed on a private VHDX. |
| 10.3 | Windows demo host, `codex_ws4` / `gpt-6.2-sol` | `delegate-task:e68a582a-ec37-46d2-b056-6f99bc05307e` | Integrated `980f203`. Windows safety passed 122 checks for cable, TLS, firewall and Veyon registration, including mocked ICS. |
| 10.R | Independent review, `codex_ws5` / `gpt-6.2-sol` | `delegate-task:e8fbb8c7-4442-401b-9d38-1f31c9bdbd12` | Rework at `ecf594e`. Ten findings plus two contract deviations, all accepted (REVIEW_FINDINGS M10R, D-024). Root reran the gate at `ecf594e`: 41 prep + 30 USB, 31 guest, 18 installer, 123 safety and 28 USB checks passed. |
| 10.4 | Windows demo host fixes, `codex_ws4` / `gpt-6.2-sol` | `delegate-task:26454cb5-e35a-466f-b22d-a121ec492ee1` | Integrated `5cf077a` at `4496c28`. M10R-06 and M10R-07 fixed. Root reran Windows demo safety: 162 passed, 0 failed (was 123). |
| 10.5 | Installer, guest and USB fixes, `codex_ws2` / `gpt-6.2-sol` | `delegate-task:ce127b17-9d3e-4da1-b7ab-9d56eb4e42e4` | Integrated `8de515e` at `2961126`. Root reran the gate on the merged head: 41 prep + 37 USB, 36 guest, 20 installer, 162 safety and 35 USB checks passed, 0 failed. Root reviewed the VM evidence: password-gated GRUB editing, unrestricted normal and maintenance boot, cable route held through a reconnect, pairing over trusted `.local` HTTPS. The `grub.key` in the private kiosk directory is a test key; the owner must replace it. |
| 10.R2 | Re-review, `codex_ws5` / `gpt-6.2-sol` | `delegate-task:625acdac-aa6f-4be6-b219-98c72e07f885` | Rework at `c48b891`. Ten prior findings fixed, four partial. Six new findings (M10R2). D-025 (contract v1.2) fixes four and accepts two timing residuals. |
| 10.6 | Re-review fixes, `codex_ws2` / `gpt-6.2-sol` | `delegate-task:f5e85c58-b0a0-44e5-a2d5-3ba291115738` | Integrated `30a7fdf` at `8c63256`, with the root clarification at `6ef4972`. Root gate: 42 prep + 52 USB, 37 guest, 26 installer, 162 safety and 50 USB checks passed, 0 failed. `git diff --check` is clean. |
| 10.R3 | Final focused review, `codex_ws3` / `gpt-6.2-sol` | `delegate-task:6e1fbd94-1c36-41d4-9eab-f6968d0b20f1` | Approve with fixes at `8a4d181`. M10R3-01 (runbook rollback) fixed by root at `c1924de`. |

**M10 closed 2026-12-03.** Root fast-forwarded `main` to the integration head. Root gate at `8a4d181`: 42 prep + 52 USB, 37 guest, 26 installer, 162 safety and 50 USB checks passed, 0 failed. Owner acceptance remains open: physical USB and UEFI boot, Wi-Fi scan and connect, lid behavior, the temple network, live ICS, and boot-password rotation on an installed kiosk. The private `grub.key` is an agent test key; the owner must replace it before building a real stick.

**Demo runtime after M10.** During testing the orchestrator had restarted the Windows demo from its integration worktree. Removing that worktree after the merge emptied Check Collect's source and briefly broke it. Root rebuilt both apps in the main checkout with `Install-Runtime.ps1` and restarted the demo there with default ports and the Default Switch kiosk link. The ChMeetings frame origin was derived from the private `.env`. Both trusted `/up` checks returned 200. The demo data in the private data root was untouched. Future delegates must not run the shared demo from a worktree.

## M11 retire Veyon

Planned under D-026 against CONTRACTS v1.5 and [kiosk-install contract v1.3](contracts/kiosk-install.md#11-amendments-v13-d-026-veyon-retired), starting from `integration/m11-retire-veyon@b757529`. The orchestrator integrates on that branch. Root removed the M10 test VM `TDS-M10-LAN` and its private test files on the owner's request.

| Task | Assignment | Delegate task identifier | State |
| --- | --- | --- | --- |
| 11.0 | Orchestrator, `codex_ws2` / `gpt-6.2-sol` (high) | `delegate-task:06d2e8af-d6b5-48b1-ab41-5b4b1653c93e` | Integrated and verified for root review. [M11 results](../TEST_RESULTS.md#m11-kiosk-recovery-and-iframe-only-external-forms) |
| 11.1 | Guest and offline installer, `codex_ws3` / `gpt-6.2-sol` | `delegate-task:5dc26f27-5aa4-4e83-8068-5a3ee1bd53b3` | Integrated `22948ba`. |
| 11.2 | Windows tooling, `codex_ws4` / `gpt-6.2-sol` | `delegate-task:ad222b69-2069-4493-b4c1-5967b4215693` | Integrated `a614771`. |
| 11.3 | Service Desk, `codex_ws2` / `gpt-6.2-sol` | `delegate-task:833dac9f-d5e2-4a8a-a02a-eb5babc906fe` | Integrated `954953d`. |
| 11.R | Independent review, `codex_ws5` / `gpt-6.2-sol` | `delegate-task:1af994d7-6776-4610-b382-de95de8d2ac9` | Merge with fixes at `0beb524`. Three Medium and three Low findings (REVIEW_FINDINGS M11R). Root gate at `0beb524`: WSL check of both apps passed (180 Service Desk, 172 Check Collect); Windows 43 prep + 52 USB, 43 guest, 27 installer, 148 safety and 50 USB, 0 failed. |
| 11.4 | Review fixes M11R-01, -02, -03, -06 and a fresh-media VM install, `codex_ws3` / `gpt-6.2-sol` | `delegate-task:29f10ff4-a808-47ca-b54c-2e9059e4b03e` | Integrated `9d6f472` at `c8d5e9b`. Fresh install from rebuilt media: connecting page 7.0 s after disconnect, Service Desk 5.4 s after reconnect. |

**M11 closed 2026-12-04.** Root fast-forwarded `main` to the integration head. Root gate: WSL check of both apps (180 Service Desk, 172 Check Collect, lint, formatting, types) and 23 Playwright tests at `0beb524`; Windows 43 prep + 52 USB, 47 guest, 27 installer, 148 safety and 50 USB at `c8d5e9b`, 0 failed. The later commits change only the kiosk guest and records. Owner acceptance on physical hardware and the temple network remains open.

**Host cleanup after M11.** On the owner's request, root removed the portable Veyon Master, its key pair, the exported public key, the ownership record and its `HKLM\SOFTWARE\Veyon Solutions` settings from the Windows demo host. The owner's `TDS-Kiosk` VM still contains Veyon but can no longer be controlled. Root rebuilt both apps with `Install-Runtime.ps1` and restarted the demo from the main checkout; the `retire_top_level_external_apps` migration ran and both `/up` checks returned 200.

## M12 portable host trust and browser kiosks

Planned under D-027 against CONTRACTS v1.6 and [kiosk-install contract v1.4](contracts/kiosk-install.md#12-amendments-v14-d-027-portable-host-trust). Requirements: KI-12, KI-13, SD-27, SD-28 and the DOC-1 device setup guide. The orchestrator integrates on `integration/m12-portable-hosts-tablets`. On the owner's request, root removed the M11 test VMs `TDS-M11-LAN` and `TDS-M11-REVIEW` and their private test files (38.5 GB) before M12. Baseline: 180 Service Desk and 172 Check Collect tests, 23 Playwright tests; Windows 43 prep + 52 USB, 47 guest, 27 installer, 148 safety and 50 USB.

| Task | Assignment | Delegate task identifier | State |
| --- | --- | --- | --- |
| 12.0 | Orchestrator, `codex_ws2` / `gpt-6.2-sol` (high) | `delegate-task:1841fa14-4bd2-4a31-8507-da074186c54a` | Failed before any commit after reaching the workspace usage limit. |
| 12.0b | Orchestrator, `codex_ws3` / `gpt-6.2-sol` (high) | `delegate-task:8b6506cd-80fe-4970-8bc1-c66ceb7ed096` | Stopped after the workspace reached its usage limit. Root preserved and pushed the slice work. |
| 12.0c | Orchestrator, `codex` / `gpt-6.2-sol` (high) | `delegate-task:dc13b42b-7e93-4e31-bfe9-a15cab9041f7` | Stopped on the account usage limit after integrating the Linux kiosk slice (`9970697`). Root then directed the remaining workers itself to save credits. |
| 12.1 | Windows host tools, `codex_ws4` / `gpt-6.2-sol` | `delegate-task:52c51bd0-402e-43ee-87b7-b9813c6aec48` | Stopped without a final report. Preserved at `t3/windows-site-ca-setup@c2a8d53`. |
| 12.2 | Linux kiosk guest and installer, `codex_ws3` / `gpt-6.2-sol` | `delegate-task:87b3a2ad-307f-4000-a577-806979826f7e` | Stopped. Root committed the untested work at `t3/kiosk-import-settings@a0826c9`. |
| 12.3 | Service Desk browser kiosks, `codex_ws4` / `gpt-6.2-sol` | `delegate-task:090cad82-da02-428b-8922-bdeb08c9a941` | Stopped. Root committed the untested work at `t3/service-desk-kiosk-device-setup@89c89b2`. |
| 12.1b | Windows recovery review, `codex_ws4` / `gpt-6.2-sol` (priority) | `node:delegated-task:command%3Amcp%3A03338d69-4250-41b9-a214-49e22a904ad1%3Adelegate-task%3A8f5fccf5-512c-4c7b-88a8-2224ed0b2f7d` | Failed at startup after reaching the workspace usage limit. Base `t3/windows-site-ca-setup@c2a8d53`. |
| 12.1c | Windows recovery, `codex` / `gpt-6.2-sol` (priority) | `node:delegated-task:command%3Amcp%3A03338d69-4250-41b9-a214-49e22a904ad1%3Adelegate-task%3Ab1f5a940-8a91-41c9-88b8-7e5af18ea60b` | Stopped on the `codex` usage limit. Root committed its WIP at `t3/windows-site-ca-m12-slice@dd7865f`. |
| 12.2b | Linux kiosk recovery, `codex` / `gpt-6.2-sol` (priority) | `node:delegated-task:command%3Amcp%3A03338d69-4250-41b9-a214-49e22a904ad1%3Adelegate-task%3Acfc4ebc7-6eb7-4d02-9719-f91e8a7d2879` | Done. Finished rollback (`4ff4ae3`), integrated by 12.0c at `9970697`. |
| 12.3b | Service Desk recovery, `codex` / `gpt-6.2-sol` (priority) | `node:delegated-task:command%3Amcp%3A03338d69-4250-41b9-a214-49e22a904ad1%3Adelegate-task%3A46f7ef4d-fec8-474b-a53d-31ada5c9ce70` | Stopped on the `codex` usage limit. Root committed its WIP at `t3/service-desk-kiosk-setup@c9c0459`. |
| 12.1d | Windows site CA and device setup (root-directed; titled 12.1c), `codex_ws1` / `gpt-6.2-sol` | `delegate-task:db5caa34-0467-4ecc-b8cb-cf96f0ae6fc0` | Done at `eedb96b`. Integrated at `865e966`. |
| 12.3d | Service Desk browser kiosks (root-directed; titled 12.3c), `codex_ws1` / `gpt-6.2-sol` | `delegate-task:cb1e0e43-781a-49fc-ab92-3ec230234322` | Done at `232bf2f`. Integrated at `ca19d96`. |
| 12.4 | Fresh-media VM gate and docs, `codex` / `gpt-6.2-sol` | `delegate-task:b0931b44-96db-488d-9704-bf41d94ae777` | Stopped on the `codex` usage limit after building media, the first-boot host-name checks and provisioning recovery. Root committed its docs WIP at `t3/m12-vm-gate@6f8bc42`. |
| 12.4b | VM gate and docs, resumed, `codex_ws3` / `gpt-6.2-sol` | `delegate-task:9beb1785-c096-47a6-a1fe-0ff038a6b0b2` | Done at `21abbfa`. All VM gate checks passed on media from `ca19d96`; integrated at `f455345`. |
| 12.R | Independent review, `codex_ws2` / `gpt-6.2-sol` | `delegate-task:e8bf6fcb-9d0f-40cd-8259-d44a8e174bd2` | Don't merge as written: two High, three Medium, two Low (REVIEW_FINDINGS M12R). The first attempt on `codex_ws5` (`delegate-task:a74610d4-14b3-40f0-88e2-181d80d5b388`) stopped on credits. Root gate at `ca19d96` + `c3d5b71`: WSL 202 Service Desk / 172 Check Collect; Playwright 32 (two failed during host network changes and passed on rerun); Windows site CA 113, prep 43 + USB 53, guest 69, installer 29, safety 148, USB 51. Root fixed a locale-dependent test at `c3d5b71`. |
| 12.5 | Review fixes M12R-02, -03, -05 (host and kiosk), `codex_ws1` / `gpt-6.2-sol` | `delegate-task:427838d8-9dea-45fd-8fdf-6d03a2678d0a` | Done at `2033357`. Integrated at `4b72c40`. |
| 12.6 | Review fixes M12R-02, -04, -06, -07 (Service Desk), `codex_ws1` / `gpt-6.2-sol` | `delegate-task:1616b91c-776b-4357-ad42-25bcb127acf4` | Stopped on the `codex_ws1` credit limit after finishing the code. Root committed the WIP at `f98376f`, verified it and integrated it at `4c95571`. |
| 12.R2 | Re-review of the review fixes, `codex_ws2` / `gpt-6.2-sol` | `delegate-task:e3a139a8-a6b9-4e01-a6b1-85e3a1e87fd9` | Don't merge yet: one High, one Medium, two Low (REVIEW_FINDINGS M12R2). M12R-01, -03, -04, -05 and -07 closed. Root gate at `f455345`: Windows site CA 114 (route ports moved to 8380–8382 because another project held 8340–8341), preparation, safety and USB suites passed. |
| 12.7 | Review fixes M12R2-01 to -04, `codex_ws4` / `gpt-6.2-sol` | `delegate-task:9a70cba7-8448-443e-a3d2-c3bada9bb4c4` | Done at `eed51bb` (worker: Service Desk 202 Pest, touched specs and site CA 114 passed). Integrated at `b98b591`. Root gate at `b98b591`: Windows site CA 114 with `-RoutePortBase 8380`. |
| 12.R3 | Review of the M12R2 fixes, `codex_ws2` / `gpt-6.2-sol` | `delegate-task:84730c8d-5ffe-4987-a03e-ae7d64003db4` | Don't merge yet: one Medium, two Low (REVIEW_FINDINGS M12R3). M12R2-01 and -04 closed. Root fixed all three at `e1ff68e` (`root/m12r3-fixes`). |
| 12.R4 | Narrow check of the root wake-lock fix, `codex_ws2` / `gpt-6.2-sol` | `delegate-task:6a2588e5-fdba-43c9-baee-dd6cf3803daa` | Merge if the gate passes. Its Node probe reproduced M12R3-01 on `eed51bb` and verified recovery on `e1ff68e`. Two Low test gaps deferred (REVIEW_FINDINGS M12R4). |

**M12 closed 2026-12-04.** Root merged `main`'s two earlier M12 delegation records into the integration branch, keeping these rows, and fast-forwarded `main` to the integration head. Root gate: `tools/dev/check.sh all` at `e1ff68e` (202 Service Desk, 172 Check Collect, lint, formatting, types); Playwright 34 passed and 2 skipped at `bdb3731`, with one retry allowed and none used; Windows site CA 114 at `b98b591`; 43 prep + 53 USB, 71 guest, 29 installer, 148 safety and 51 USB at `aa21bcf`, 0 failed. Three earlier Playwright runs on `e1ff68e` each failed different tests while another workload loaded the host; root changed the offline slow-probe assertion to check for overlapping probes (`bdb3731`). Owner acceptance remains: real site CA, Lenovo stick install, the iPhone test and its profile removal. Android is unverified.

## M13 quiet kiosk console and battery display

Planned under D-029 against CONTRACTS v1.7 and [kiosk-install contract v1.5](contracts/kiosk-install.md#13-amendments-v15-d-029-quiet-console-and-battery). Requirements: KI-14 and SD-29. The orchestrator integrates on `integration/m13-quiet-console-battery`. Baseline at `752e2aa`: 202 Service Desk and 172 Check Collect tests; Playwright 34 passed and 2 skipped; Windows 43 prep + 60 USB (58 standalone), 71 guest, 29 installer, 148 safety and 114 site CA.

| Task | Assignment | Delegate task identifier | State |
| --- | --- | --- | --- |
| 13.0 | Orchestrator, `codex_ws2` / `gpt-6.2-sol` (priority); workers on `codex_ws1`, `ws3`, `ws4`, `ws5` or `codex` after a test delegate | `delegate-task:05d57c3c-8a51-4f6d-9867-ab9419c6d601` | Done: integrated `799dc43` |
| 13.1 | Kiosk guest quiet console, GRUB, upower and battery status | `delegate-task:a97adfda-7eef-4850-ad57-cf6278273b31` | Done: `6bb3d38` |
| 13.2 | Service Desk battery header, columns, DTO and indicators | `delegate-task:bb597ef2-d33c-4ebb-9855-818d1d923e04` | Done: `f31f98f` |
| 13.3 | Setup, limitation and acceptance docs (orchestrator, direct) | — | Done: `669503c`, `799dc43` |
| 13.R | Independent review, `codex_ws4` / `gpt-6.2-sol` | `remote-delegate:1479f697-3b4f-4d4c-94d4-6cde58dd6b19` | Done: M13R-01 to -03 |
| 13.4 | Root fixes for M13R-01 and -03, M13R-02 documented | root | Done: `eb19042` |
| 13.R2 | Re-check of `799dc43..eb19042`, `codex_ws4` / `gpt-6.2-sol` | `remote-delegate:2b1fbf55-2f1c-4c6e-bc16-7be7ef774af2` | Done: M13R2-01 to -03 |
| 13.5 | Root fixes for M13R2-01 to -03 | root | Done: `9c82a09` |
| 13.R3 | Re-check of `eb19042..9c82a09`, `codex_ws4` / `gpt-6.2-sol` | `remote-delegate:29496185-46ce-4d6f-bf51-a0d4a50e1892` | Done: M13R3-01, -02 |
| 13.6 | Root fixes for M13R3-01 and -02 | root | Done: `f7fc8d4` |
| 13.R4 | Re-check of `9c82a09..f7fc8d4`, `codex_ws4` / `gpt-6.2-sol` | `remote-delegate:fa9abd0d-b498-48dc-b1eb-b453878d88ad` | Done: M13R4-01 to -04 |
| 13.7 | Root fixes for M13R4-01 to -04 | root | Done: `7a3a97b` |
| 13.R5 | Final re-check of `f7fc8d4..7a3a97b`, `codex_ws4` / `gpt-6.2-sol` | `remote-delegate:62013701-6a67-4491-ba95-176b51d3ca2f` | Done: M13R5-01, -02 |
| 13.8 | Root fixes for M13R5-01 and -02 (the reviewer's exact ordering), then merge | root | Done: `01dd535` |

## M14 pasted ChMeetings links, Windows kiosk and kiosk keyboard

Planned under D-030 against CONTRACTS v1.8 and [kiosk-install contract v1.6](contracts/kiosk-install.md#14-amendments-v16-d-030-chmeetings-allowlist-and-linux-kiosk-shortcuts). Requirements: SD-30 to SD-32, KI-15 and KI-16. The orchestrator integrates on `integration/m14-kiosk-forms`, which starts with the root plan commit and the owner-requested host bootstrap `tools/windows/Install-TdsHost.ps1`. Baseline at `99a7d28`: 204 Service Desk and 172 Check Collect tests; Playwright 34 passed and 4 skipped; Windows 43 prep + 63 USB, 90 guest, 30 installer, 148 safety and 114 site CA.

| Task | Assignment | Delegate task identifier | State |
| --- | --- | --- | --- |
| 14.0 | Orchestrator for SD-30, SD-31, SD-32 and KI-15, `codex_ws2` / `gpt-6.2-sol` (priority, high); workers S1 `codex_ws1` (`delegate-task:6ba97471-489c-4953-9ad2-ae7dedb335ff`), S2 `codex_ws3` (`delegate-task:a0021e17-5ff5-42c8-bc1e-8b2dc9ea7404`), S3 `codex_ws5` (`delegate-task:ba0d5fa0-2b36-4372-93ea-8676e986db59`) | `remote-delegate:ec335ce6-890f-41a8-88ea-f2c0d03b1ea7` | Done: integrated `b38b032` (Service Desk 201 Pest, Check Collect 172, guest 93, installer 30) |
| 14.B | Windows browser kiosk (KI-16), Windows worker, `codex_ws4` / `gpt-6.2-sol` (priority, high) | `delegate-task:e9bc9ee6-3aa2-4bfc-8136-2cb7c63257a6` | Done: `de0443c` (141 checks), merged by root at `7cf24ca` |
| 14.R | Independent review, `codex` (personal) / `gpt-6.2-sol` | `remote-delegate:ac8ce8bd-5979-4195-bf36-83c74d4103e3` | Done: merge after fixes, M14R-01 to -11 (REVIEW_FINDINGS M14R). |
| 14.1 | Root fixes for M14R-01 and -09 (host bootstrap) | root | Done: `aedee6a` |
| 14.B2 | Fixes for M14R-03 to -06 (Windows kiosk), `codex_ws4` / `gpt-6.2-sol` | `thread-send:321c8919-ebed-4b9d-a135-b33e2345d084` | Done: `91f52bb` (168 checks), merged by root at `9e0506c` |
| 14.2 | Fixes for M14R-02, -07, -08, -10, -11, `codex_ws5` / `gpt-6.2-sol` | `remote-delegate:2da179e6-727c-4bf9-827a-f700235f3036` | Done: `e461d7a` (SD 213 Pest, guest 93), merged by root at `6a43b67` |
| 14.R2 | Focused re-check of the M14R fixes, `codex` (personal) / `gpt-6.2-sol` | `delegate-task:65464459-5bfd-445a-8c7f-74df878c4442` | Done: merge after fixes, M14R-12 to -19 |
| 14.3 | Root fixes for M14R-15 and -17 | root | Done: `76a8708`, lint fix follows |
| 14.B3 | Fixes for M14R-12 to -14 (Windows rollback and recovery), `codex_ws4` / `gpt-6.2-sol` | `thread-send:e484745c-6f54-4ab8-b897-77e0c5e4f9b7` | Done: `05a506f` (189 checks), merged by root at `c29f0ac` |
| 14.R3 | Re-check of the Windows recovery fixes, `codex_ws1` / `gpt-6.2-sol` | `delegate-task:4412613b-068f-46ec-a400-f80aef525958` | Done: merge after fixes, M14R-20 to -24 |
| 14.B4 | Fixes for M14R-20 to -23 (last planned Windows round), `codex_ws4` / `gpt-6.2-sol` | `thread-send:95580151-ee3d-4632-9789-8b9631290cfa` | Done: `7de2b28` (201 checks), merged by root at `bd582f4` |
| 14.R4 | Final-round check, `codex_ws2` / `gpt-6.2-sol` | `delegate-task:dd1ba539-e8da-48f4-a043-90d1316c8dce` | Done: M14R-25 to -27 accepted by root |
| 14.V | Root verification, merge to main and demo restart | root | Done: gates at `31a5445` (TEST_RESULTS M14), fast-forwarded to main |
