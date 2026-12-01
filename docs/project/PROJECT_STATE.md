# Project State

_Authoritative snapshot for recovery. Update after every milestone and before risky operations._

**Last updated:** 2026-12-01 UTC — root agent (Claude Opus 5.5, Windows)

## Current milestone

**M1 in progress.** M1a (Linux foundation) is merged to `main` after root verification, two independent reviews, and fixes (M1R-01, 04–09). Still open: M1b (Windows scripts, task 3.4), CONTRACTS v1 (task 3.5), and the idempotency lease redesign (M1R-02/03 + CR-03), which is the first M2 step.

## Completed

- Environment inspected and recorded in `ENVIRONMENT.md`.
- Git repo initialized; private GitHub `ruoshui-git/TempleDigitalServices`; WSL clone at `~/code/TempleDigitalServices`.
- T3 projects registered: Windows `<T3_WIN_PROJECT_ID>`, WSL `mcp:<T3_WSL_PROJECT_ID>`.
- Cross-environment and nested worktree delegation smoke test passed and was verified by the root agent.
- Research 01–04 and spikes 05–06 (`docs/research/`); `MASTER_REQUIREMENTS.md`; `DESIGN_SYSTEM.md` v0.1.
- `ARCHITECTURE.md` v0.3 after two independent reviews (`REVIEW_FINDINGS.md`: AR-01..19, RR-01..12); decisions D-001..D-010.
- WSL dev profile applied (10 GB / 12 CPU); T3 WSL backend recovery scripted (`tools/dev/t3-wsl-serve.sh`).

## Active delegated tasks

See `TASK_LEDGER.md`.

## Selected execution strategy

- The root orchestrates from Windows.
- Implementation runs through a WSL Sol orchestrator in the shared WSL checkout. It spawns local worktree workers that push `t3/*` branches to GitHub.
- The root reviews and merges into `main` (Windows clone), then pushes. The WSL clone pulls.
- Research runs as Windows-local delegates with no repo writes.

## Outstanding approvals / owner decisions

- Consolidated implementation plan (after Phase 1–2). **No application implementation before approval.**
- WSL restart: **authorized by the owner on 2026-12-01** (the ERPNext stack is idle). Planned after spike 1.5: apply the dev profile and run the controlled stop test.
- Hyper-V kiosk VM creation and Veyon installation (Phase 4).

## Next actions

1. When M1a reports: review the diff, rerun `tools/dev/check.sh all` + Playwright in WSL, inspect the smoke evidence and the login screens, then start an independent review. Resolve the CONTRACTS.md open questions, and freeze contracts after an independent review.
2. M1b: a Windows-local worker writes and tests Install-Runtime/Start-Demo/Stop-Demo (both apps, trusted HTTPS via local CA, firewall rules per D-011 Q2) and runs the Windows smokes.
3. Then M2 (Check Collect slices + kiosk VM in parallel) and M3.
