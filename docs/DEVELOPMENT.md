# Development guide

Use the Windows runtime for LAN demonstrations and a Linux-filesystem checkout under WSL for development. Each app has its own Laravel configuration, SQLite database, private storage, session cookie, and frontend build. See the [Windows runtime guide](../tools/windows/README.md) and [WSL tooling guide](../tools/dev/README.md).

## Set up WSL

Have Git, Node.js 26, npm, and `uv` available. Use the cached Playwright Chromium and WebKit browsers. The repository setup uses user-local PHP 8.5 and the pinned Composer and FrankenPHP assets. Run from the repository root.

```bash
export PATH="$HOME/.config/herd-lite/bin:$PATH"
tools/dev/setup-wsl.sh
```

Setup installs locked dependencies, creates missing app keys, migrates SQLite, and builds both frontends.

## Run a loopback rehearsal

Choose a local `TDS_DEMO_PASSWORD` in each ignored app `.env`. Set `TDS_DEV_PORT_BLOCK` to your assigned block, calculated as `8300 + 10 × worker number`. The launcher allocates Service Desk HTTPS at offset 1, Check Collect HTTPS at offset 2, member HTTP at offset 3, and the separate mock form HTTPS origin at offset 4. Reserve ports 3774, 8000, 8080, and 8110–8121 for their existing uses.

```bash
tools/dev/dev.sh --demo
```

The script sets demo mode for the isolated run, creates fresh SQLite and private storage, and seeds both apps. After health checks it prints the interface links, the active member URL ending in `/s/demochecks` for the seeded location, and the local path to the member QR SVG. It shows the local demo passwords only on an interactive terminal. Pair the kiosk at Service Desk `/kiosk` using an admin-issued code. Stop with Ctrl+C and rerun `--demo` to reset the demo data. See the [role routes and accounts](../START_HERE.md#open-the-interface-for-your-role).

Member access defaults to loopback HTTPS in demo mode. To rehearse fictional HTTP member mode, set `TDS_MEMBER_ORIGIN` to the exact Check Collect HTTP listener origin and keep it in the origin allowlist. Trust the demo CA in a browser you control for manual HTTPS use. Its root file is at `runtime-data/caddy/pki/authorities/local/root.crt`. The QR is for loopback use on the host. Use the Windows launcher for a phone on the LAN.

### Persistent development data

Run `tools/dev/dev.sh` for the databases and storage configured in the local app `.env` files. To seed them with fictional data, set `APP_DEMO=true` in each app before running the seeder commands below.

```bash
(cd apps/service-desk && php artisan db:seed --class=DemoSeeder)
(cd apps/check-collect && php artisan db:seed --class=DemoSeeder)
```

To pick up UI edits in either mode, run `npm run build` in the changed app from its directory and stop any Vite hot server before launching. The [WSL tooling guide](../tools/dev/README.md) has the listener, origins, upload limits, and Chrome path settings.

## Run the gates

From the repository root, run the app checks, then the browser suite using your assigned port block. Stop the manual dev server first so Playwright can start its own isolated instance. Run one browser suite per worker and use the existing browser cache. WSL setup and testing use user-local tools without sudo.

```bash
tools/dev/check.sh all
(cd tests/e2e && npm test)
```

Use `tools/dev/check.sh service-desk` or `tools/dev/check.sh check-collect` to select an app. The app gate runs Mago format and lint, Larastan level 6, Oxfmt and Oxlint for the app and shared design, `vue-tsc`, and Pest. Playwright exercises the real FrankenPHP listeners with disposable credentials, databases, and storage.

For Linux PDF fixtures run `tools/dev/pdf-smokes/run.sh`. For native Windows acceptance run `.\tools\windows\Run-AcceptanceTests.ps1` from PowerShell. The Windows runner builds the committed HEAD and keeps evidence in `artifacts/windows/smoke-c` by default. Consult the [CI workflow](../.github/workflows/ci.yml) and the [acceptance evidence checklist](project/ACCEPTANCE_CRITERIA.md).

## Follow the frozen contracts

Read [AGENTS.md](../AGENTS.md), the [requirements and IDs](project/MASTER_REQUIREMENTS.md), [Architecture §12](project/ARCHITECTURE.md#12-binding-contracts-from-re-review-22-v03-overrides-earlier-sections), [decisions](project/DECISIONS.md), and the [design system](design/DESIGN_SYSTEM.md). Architecture §12 governs earlier sections. The [frozen contracts](project/CONTRACTS.md) specify routes, policies, transitions, SQLite schema, DTOs, and idempotency. Record any ambiguity with the affected requirement and contract section and obtain root approval before changing a frozen interface.

Run these contract checks from the repository root when working on contract-sensitive behavior.

```bash
uv run --no-project python docs/project/contracts/verify.py
npx -y -p typescript@5.9 tsc --noEmit --strict docs/project/contracts/contracts.ts
```

Use `Tx::write` for SQLite mutations. Keep amounts in integer cents and check numbers as strings. Cover allowed and denied transitions, policies, and file routes. Use private storage for files and authorize the parent record and exact slot. Use the shared design tokens, shadcn-vue, and localized UI strings. Keep TypeScript on 5.9.

## Work in an isolated branch

Start from the base recorded for the task in the [Task ledger](project/TASK_LEDGER.md). Work in your assigned worktree and `t3/*` branch. Keep changes within the assigned files, run the relevant gates, review the diff for public-repository data, and commit with your harness attribution if provided. Push the branch and report its head SHA, verification counts, anything unverified, and contract questions. The root records independent review and integrates the branch into `main`.

Keep credentials, local configuration, host-specific details, test exports, and runtime artifacts out of Git. Use ignored `.env` and `*.local.md` for local settings. Report sanitized error codes or request IDs. See [Security](SECURITY.md) and the [project recovery procedure](project/RECOVERY.md).
