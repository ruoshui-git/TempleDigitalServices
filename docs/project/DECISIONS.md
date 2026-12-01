# Decision Log

## D-001 — Monorepo with private GitHub origin (2026-12-01)
One repository for both apps, shared design resources and docs. Private GitHub repo `ruoshui-git/TempleDigitalServices` serves as the sync point between the Windows clone (root orchestration) and the WSL Linux-filesystem clone (development). Line endings are pinned to LF, except for PowerShell and cmd scripts.

## D-002 — Orchestration topology (2026-12-01)
T3 cannot create worktrees for cross-environment delegates. The root therefore delegates implementation to a WSL-resident Sol orchestrator working in the shared WSL checkout. That orchestrator spawns local `isolation: "worktree"` workers. The smoke test verified this path end to end (see `ENVIRONMENT.md`).
Rejected alternatives: (a) `t3_thread_launch` worktree threads per worker, which create top-level threads and are reserved for owner-requested threads; (b) Windows-local workers driving `wsl.exe`, which puts worktrees on the Windows filesystem and makes Linux tooling slower and more brittle.

## D-003 — No WSL resource change during Phase 0–1 (2026-12-01)
WSL hosts unrelated live workloads. Concurrency is limited instead (≤ 3 heavy workers). Proposed profiles are in `ENVIRONMENT.md` and will be applied only with owner approval.
