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
| 3.8 | M1b review fixes M1BR-01..11 (+D-014) | Windows (worktree) | codex_ws1 / gpt-6.2-sol (high) | `delegate-task:f3c2480a` | `t3/m1b-review-fixes` | Running |
| 3.7b | Root Windows acceptance run on `review/m1b` (`f23bdc7`) | Windows | root | — | `Run-AcceptanceTests.ps1 -PortBase 8370` | Smoke C 3/3 on Windows over HTTPS (space+CJK path); Pest SD 78/79, CC 80/81: Windows handle-release teardown error in the new SqliteTransactionTest → added to task 3.8 |
