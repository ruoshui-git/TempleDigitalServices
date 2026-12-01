# Recovery Procedure (replacement root agent)

1. Read `docs/project/PROJECT_STATE.md`, `TASK_LEDGER.md`, `DECISIONS.md` and `ENVIRONMENT.md`, plus `MASTER_REQUIREMENTS.md` and `MASTER_PLAN.md` once they exist.
2. Reconcile with reality:
   - `git fetch --all` in `C:\Users\Ruoshui\code\TempleDigitalServices`; compare `main` and the `t3/*` branches with the ledger.
   - In WSL: `cd ~/code/TempleDigitalServices && git status -sb && git worktree list`.
   - T3: `t3_environment_links` (WSL env `<T3_WSL_ENV_ID>` must be reachable; relink if expired), `orchestrator_capabilities`, and `task_status` for each "Running" ledger entry.
3. For an interrupted delegate: inspect its branch and worktree for committed work, then either re-delegate the remainder with a fresh brief or cancel it. Never assume uncommitted worktree changes are complete.
4. Update `PROJECT_STATE.md` and the ledger before resuming work.

If the WSL link reports `unreachable` after a WSL restart, run `wsl.exe -d Ubuntu -e bash ~/code/TempleDigitalServices/tools/dev/t3-wsl-serve.sh start` (the path inside the WSL clone), then verify with `t3_environment_read`.

Do not `wsl --shutdown` without checking for active delegates and the owner's other WSL workloads (ERPNext Docker stack).
