# Spike 1.5 — Sudo-free WSL development toolchain

_Delegate: codex_ws2 / gpt-6.2-sol (high), WSL. Task `remote-delegate:5cc86980`. Received 2026-12-01. Evidence is in `/home/ruoshui/tds-spikes/wsl-toolchain/` (outside git), including `commands.md`, logs, a screenshot and a sample PDF._

## Verdict: GO
Laravel 13 development works in WSL without sudo.

## Toolchain
| Component | Version |
|---|---|
| PHP CLI (php.new / herd-lite, static musl NTS) | 8.5.13 |
| Composer / Laravel installer | 2.8.12 / 5.33.0 |
| FrankenPHP (Linux static) | 1.12.7, with embedded PHP 8.5.11 ZTS |
| Laravel / inertia-laravel / @inertiajs/vue3 | 13.44.1 / 3.8.0 / 3.11.0 |
| Vue / TypeScript / Tailwind / vue-tsc | 3.5.46 / 5.9.3 / 4.3.5 / 3.3.14 |
| Vite | Vite+ 1.8.0 (`@voidzero-dev/vite-plus-core` 8.3.8001) |
| Pest / PHPUnit | 5.3.7 / 13.4.7 |
| Boost / laravel/mcp | 2.10.4 / 1.3.0 |
| laravel-pdf / chrome-php | 2.14.0 / 1.16.3 |
| Node / npm / Playwright / Chromium | 26.13.0 / 11.20.0 / 1.65.1 / 158 |

- **Installs outside the spike folder:** `~/.config/herd-lite/` (php, composer, laravel, php.ini, cacert.pem, uninstaller). Shell rc files were untouched; PATH is set per process.
- **Extensions:** pdo_sqlite, sqlite3, intl, gd, zip, mbstring, dom, xml, fileinfo, openssl, curl, pcntl.

## Starter kit
- `composer create-project laravel/vue-starter-kit` resolved to **v1.0.2 (Laravel 12 / Inertia 2)**. Use the installer instead:
  ```bash
  laravel new app --vue --pest --database=sqlite --no-boost --no-node --no-interaction
  ```
  This produced Laravel 13 + Inertia 3.
- The kit ships:
  - Fortify auth (passkeys, 2FA), dashboard and settings pages;
  - Wayfinder (typed routes);
  - **shadcn-vue components on Reka UI** (button, input, dialog, dropdown, sheet, sidebar, Sonner toasts).
- Baseline: 42 Pest tests, 147 assertions, all passing. Build 5.3 s; typecheck 5.8 s.

## Nuxt UI integration finding
- Adding Nuxt UI 4.13.1 to the kit **conflicted**: the kit's `bg-primary` overrode Nuxt UI, and global body styles collided.
- It only worked with a separate `nui:`-prefixed Tailwind stylesheet plus override rules. Wrapping it in a CSS layer failed (`@source cannot be nested`).
- **Root disposition:** two component systems with prefix hacks violate the single-design-system requirement, so Nuxt UI is rejected in favour of the kit's own shadcn-vue (see D-005).

## Concurrency (20 × 500 ms requests, 3 batches, loopback)
- FrankenPHP (32 threads): 1.24–1.40 s.
- `PHP_CLI_SERVER_WORKERS=4 artisan serve --no-reload`: 2.50–2.56 s. Workers work on Linux, but the count is limited.

## Boost
- `boost:install --no-interaction` generates:
  - `AGENTS.md`, `.mcp.json`, `.codex/config.toml`, `boost.json`;
  - eight skills each under `.agents/skills/` and `.claude/skills/`.
- The generated MCP configs used `wsl.exe` with absolute paths, which is machine-specific, so keep those local and out of git.
- The `boost:mcp` server initializes and lists 9 tools.

## PDF in WSL
- The Chrome driver works with the cached Playwright `chromium_headless_shell-1254`. No missing shared libraries. Sandbox enabled.
- About 0.4 s per PDF (versus about 10 s on Windows with fresh Chrome).
- Noto Sans SC is embedded and the Chinese text extracts correctly.
- Chrome emits a Type 3 font for **synthetic bold**, so **bundle a real Bold weight**.
