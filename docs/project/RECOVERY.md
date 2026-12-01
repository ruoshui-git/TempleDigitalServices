# Recovery Procedure (replacement root agent)

1. Read `docs/project/PROJECT_STATE.md`, `TASK_LEDGER.md`, `DECISIONS.md` and `ENVIRONMENT.md`, plus `MASTER_REQUIREMENTS.md` and `MASTER_PLAN.md` once they exist.
2. Reconcile with reality:
   - `git fetch --all` in `C:\Users\Ruoshui\code\TempleDigitalServices`; compare `main` and the `t3/*` branches with the ledger.
   - In WSL: `cd ~/code/TempleDigitalServices && git status -sb && git worktree list`.
   - T3: `t3_environment_links` (WSL env `<T3_WSL_ENV_ID>` must be reachable; relink if expired), `orchestrator_capabilities`, and `task_status` for each "Running" ledger entry.
3. For an interrupted delegate: inspect its branch and worktree for committed work, then either re-delegate the remainder with a fresh brief or cancel it. Never assume uncommitted worktree changes are complete.
4. Update `PROJECT_STATE.md` and the ledger before resuming work.

Do not `wsl --shutdown` without checking for active delegates and the owner's other WSL workloads (ERPNext Docker stack).
