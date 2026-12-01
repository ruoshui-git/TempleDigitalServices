# Task Ledger

| # | Task | Env | Provider / model | Task / thread id (prefix) | Branch / output | Status |
|---|---|---|---|---|---|---|
| 0.1 | Phase 0 smoke: WSL orchestrator + nested worktree | WSL | codex_ws1 / gpt-6.2-sol → codex_ws2 / gpt-6-luna | `remote-delegate:34c20a61`, WSL thread `mcp:launch:b8f6c8ab`; nested `delegate-task:d8cbb4f3` | `t3/nested-worker-smoke` → merged `8cb8ed8` | Done, verified |
| 1.1 | Research: primary stack selection | Windows | codex_ws2 / gpt-6.2-sol (high) | `delegate-task:50e2f9d7` | `docs/research/01-stack-selection.md` | Done, spot-checked |
| 1.2 | Research: frontend, capture, signature libs | Windows | codex_ws3 / gpt-6.2-sol (high) | `delegate-task:cf50a1cd` | `docs/research/02-frontend-libraries.md` | Done |
| 1.3 | Research: Veyon, Linux kiosk, Hyper-V | Windows | codex_ws4 / gpt-6.2-sol (high) | `delegate-task:df3a0b89` | `docs/research/03-kiosk-veyon-hyperv.md` | Done |
| 1.4 | Spike: Windows-native runtime (FrankenPHP, PDF, XLSX) + ChMeetings iframe | Windows | codex_ws1 / gpt-6.2-sol (high) | `delegate-task:67360fb4` | `docs/research/05-spike-windows-runtime.md` (evidence: `C:\Users\Ruoshui\tds-spikes\windows-runtime`) | Done, evidence inspected |
| 1.5 | Spike: WSL sudo-free dev toolchain (php.new, starter kit, Nuxt UI, Boost, PDF) | WSL | codex_ws2 / gpt-6.2-sol (high) | `remote-delegate:5cc86980`, WSL thread `mcp:launch:3ac41695` | `/home/ruoshui/tds-spikes/wsl-toolchain` (outside git) | Running |
| 1.6 | Research: production ownership & security model | Windows | codex_personal / gpt-6.2-sol (high) | `delegate-task:6bb1eaa8` | `docs/research/04-production-security.md` | Done |
