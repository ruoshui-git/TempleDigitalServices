# AGENTS.md — rules for every agent working in this repository

This is a **public** repository. Two proof-of-concept apps for a Buddhist temple:
- `apps/service-desk`: 双屏协同业务办理系统
- `apps/check-collect`: 支票自助登记与移交系统

## Sources of truth (read before changing anything)
1. `docs/project/MASTER_REQUIREMENTS.md`: requirement IDs (SD-*, CC-*, SEC-*, T-*, DEMO-*, DOC-*).
2. `docs/project/ARCHITECTURE.md` (v0.3): **§12 overrides earlier sections.** Once it exists, `docs/project/CONTRACTS.md` is frozen; don't change it without root approval.
3. `docs/project/DECISIONS.md`: D-001…; don't contradict a decision. If one seems wrong, stop and report.
4. `docs/design/DESIGN_SYSTEM.md`: tokens, typography, terminology (zh-CN/en), component conventions. Never invent colors, type scales or terms.

If these are ambiguous for your task, **ask in your report instead of guessing**. Two agents guessing differently produce incompatible code.

## Publication rules (public repo — D-012)
- Never commit secrets, `.env` files, keys, tokens, real personal or financial data, real check images or signatures, or host-specific values (IPs, host names, T3 *environment and project* IDs, relay endpoints, live third-party form URLs). Delegate task and thread IDs are NOT sensitive: keep them in the ledger and review records for traceability. Use placeholders plus `.env.example` / `*.local.md` (git-ignored).
- All sample data is fictional. Generated check images carry a visible `SAMPLE · VOID · 演示` overprint and zeroed MICR lines.
- Tool-generated files with absolute local paths (e.g. Laravel Boost `.mcp.json`, `.codex/config.toml`) are git-ignored.

## Stack and tooling (D-004, D-005, D-011)
- Laravel 13, PHP 8.5, Inertia 3, Vue 3, TypeScript (the starter kit's 5.9 line; **no TS 6/7 migration**), Tailwind 4.
- **UI components:** shadcn-vue (Reka UI) only. No Nuxt UI, Filament, PrimeVue or other UI kits.
- **Frontend quality:** **oxlint** + **oxfmt** (no ESLint/Prettier) and `vue-tsc` for type checks.
- **PHP quality:** Composer for dependencies; **Mago** (`mago fmt`, `mago lint`); **Larastan** (PHPStan) for analysis; **Pest** for tests.
- Playwright for browser tests (`tests/e2e`).
- SQLite (WAL, `busy_timeout`, `BEGIN IMMEDIATE` writes via the `Tx::write` helper), private file storage, FrankenPHP 1.13.x as the server.
- **No** Docker, Redis, queues, schedulers or WebSockets.

## WSL development environment (no sudo available)
- PHP/Composer/Laravel installer are user-local in `~/.config/herd-lite/bin`. Prepend it to `PATH` in your own shell; don't edit shell rc files.
- Playwright browsers are already in `~/.cache/ms-playwright`. **Never** run `playwright install-deps` or anything needing sudo.
- **Ports:**
  - Don't use 3774, 8000, 8080, or 8110–8121 (reserved for the Windows demo runtime, which WSL localhost forwarding would collide with).
  - Each worker uses its own block: `8300 + 10 × n`. Bind to 127.0.0.1.
- **Resources:** RAM is limited (WSL 10 GB, shared). Run at most one Playwright suite at a time per worker, and stop every server you start.

## Git workflow
- Work on your own branch or worktree and commit coherent, tested changes with clear messages. Never commit directly to `main`.
- End every commit message with your agent attribution line if your harness provides one.
- No force pushes or history rewrites.
- **Before reporting done:** lint, typecheck and tests pass for what you touched; commit; push your branch.

## Quality bar
- Every state transition, policy and file route has allowed **and** denied tests.
- Money is integer cents, never floats (XLSX serialization excepted). Check numbers are strings.
- User-visible text goes through i18n (zh-CN default, en). Copy follows the design system's terminology table.
- Never log request bodies, tokens, names, amounts, check numbers, images or signatures (see ARCHITECTURE §3 logging).
- Report honestly: what you ran, the results (pass/fail counts), what you did not verify, and open questions.
