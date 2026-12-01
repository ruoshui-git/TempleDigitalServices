# Task Ledger

| # | Task | Env | Provider / model | Task / thread id (prefix) | Branch / output | Status |
|---|---|---|---|---|---|---|
| 0.1 | Phase 0 smoke: WSL orchestrator + nested worktree | WSL | codex_ws1 / gpt-6.2-sol → codex_ws2 / gpt-6-luna | `<T3_TASK_01>`, WSL thread `mcp:launch:b8f6c8ab`; nested `<T3_TASK_04>` | `t3/nested-worker-smoke` → merged `2b40103` | Done, verified |
| 1.1 | Research: primary stack selection | Windows | codex_ws2 / gpt-6.2-sol (high) | `<T3_TASK_05>` | `docs/research/01-stack-selection.md` | Done, spot-checked |
| 1.2 | Research: frontend, capture, signature libs | Windows | codex_ws3 / gpt-6.2-sol (high) | `<T3_TASK_06>` | `docs/research/02-frontend-libraries.md` | Done |
| 1.3 | Research: Veyon, Linux kiosk, Hyper-V | Windows | codex_ws4 / gpt-6.2-sol (high) | `<T3_TASK_07>` | `docs/research/03-kiosk-veyon-hyperv.md` | Done |
| 1.4 | Spike: Windows-native runtime (FrankenPHP, PDF, XLSX) + ChMeetings iframe | Windows | codex_ws1 / gpt-6.2-sol (high) | `<T3_TASK_08>` | `docs/research/05-spike-windows-runtime.md` (evidence: `C:\Users\Ruoshui\tds-spikes\windows-runtime`) | Done, evidence inspected |
| 1.5 | Spike: WSL sudo-free dev toolchain (php.new, starter kit, Nuxt UI, Boost, PDF) | WSL | codex_ws2 / gpt-6.2-sol (high) | `<T3_TASK_09>`, WSL thread `mcp:launch:3ac41695` | `docs/research/06-spike-wsl-toolchain.md` | Done |
| 1.6 | Research: production ownership & security model | Windows | codex_personal / gpt-6.2-sol (high) | `<T3_TASK_10>` | `docs/research/04-production-security.md` | Done |
| 1.7 | WSL restart + dev profile (root, owner-authorized) | Windows/WSL | root | — | `ENVIRONMENT.md` resilience section, D-009 | Done; T3 WSL backend restored by root via `tools/dev/t3-wsl-serve.sh` |
| 2.1 | Independent architecture review v0.1 | Windows | codex_personal / gpt-6.2-sol (xhigh) | `<T3_TASK_02>` | `REVIEW_FINDINGS.md` (19 findings; resolved in v0.2 `3a66620`) | Done |
| 2.2 | Re-review architecture v0.2 (AR resolution) | Windows | codex_ws3 / gpt-6.2-sol (high) | `<T3_TASK_03>` | `REVIEW_FINDINGS.md` RR-01..12 → v0.3 §12 | Done |
