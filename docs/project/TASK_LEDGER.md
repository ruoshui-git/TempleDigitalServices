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
| 5.1 | Phase B integration of CC member, collector, batches and secretary plus SD guided signing, external apps, history and mirror | WSL | codex_ws4 / gpt-6.2-sol (high) → workers ws1/ws2/ws3 | `remote-delegate:60313b0e`, WSL thread `mcp:launch:d18e3d98` | `integration/phase-b` | Ready for root review. WSL gates passed with SD Pest 125/1376, CC Pest 154/2131, Playwright 15/15, frozen schema and contract checks, and clean npm audits. Native Windows safety 46/46. |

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
