# Project State

_Authoritative snapshot for recovery. Update after every milestone and before risky operations._

**Last updated:** 2026-12-01 UTC — root agent (Claude Opus 5.5, Windows)

## Current milestone

Phases 0–2 (preflight, research, architecture, design, consolidated plan) are **complete**. **Waiting on the owner to approve `MASTER_PLAN.md`.** No application code exists yet.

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

1. On approval: record the answers to Q1–Q5 in `DECISIONS.md`, then start M1 (foundation + risk retirement) through a WSL Sol orchestrator.
2. M1 exit: risk smokes pass on Windows and WSL; `CONTRACTS.md` independently reviewed.
3. Then M2 (Check Collect + kiosk VM in parallel) and M3 (Service Desk).
