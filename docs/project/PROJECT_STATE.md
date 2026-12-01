# Project State

_Authoritative snapshot for recovery. Update after every milestone and before risky operations._

**Last updated:** 2026-12-01 UTC — root agent (Claude Opus 5.5, Windows)

## Current milestone

Phase 0 (environment and delegation preflight) is **complete**. Phase 1 (research and architecture) is **in progress**.

## Completed

- Environment inspected and recorded in `ENVIRONMENT.md`.
- Git repo initialized; private GitHub `ruoshui-git/TempleDigitalServices`; WSL clone at `~/code/TempleDigitalServices`.
- T3 projects registered: Windows `<T3_WIN_PROJECT_ID>`, WSL `mcp:<T3_WSL_PROJECT_ID>`.
- Cross-environment and nested worktree delegation smoke test passed and was verified by the root agent.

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

1. Collect the three research reports and synthesize them into `ARCHITECTURE.md` and `DECISIONS.md`.
2. Independent architecture review (fresh Sol delegate).
3. Design language and consolidated plan, then owner approval.
