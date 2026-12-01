# Development and demo on WSL

From the repository root, run `tools/dev/setup-wsl.sh` with Node.js 26 and npm available. It installs PHP 8.5 through php.new only if needed, downloads and verifies pinned runtime assets, installs the Composer and npm locks, initializes missing app keys, migrates SQLite, and builds Vite assets. It uses a process-local PATH and preserves existing app keys and databases.

- `tools/dev/check.sh service-desk`, `tools/dev/check.sh check-collect`, or `tools/dev/check.sh all` runs the format, lint, type and Pest checks.
- `tools/dev/dev.sh` starts both FrankenPHP instances using the built frontend. Set `TDS_DEV_PORT_BLOCK` to your assigned block. The block starts at 8300 plus ten times the worker number. HTTPS uses offsets 1 and 2, Check Collect member HTTP uses offset 3, and the separate HTTPS `/mock-form` origin uses offset 4. Stop both with Ctrl+C.
- `cd tests/e2e && npm test` runs the seeded demo walkthroughs before the browser regressions, using Playwright 1.65.0 and the cached Chromium and WebKit builds. The guided signing test uses `uv` to compare the reviewed and signed PDF pages. The suite uses disposable application keys, a generated demo password, isolated SQLite and storage directories, and a fictional loopback URL for the ChMeetings denial check. The browsers and health probe accept the runtime's internal CA for this test. Normal staff access requires trusting the CA.
- `tools/dev/pdf-smokes/run.sh` produces the Linux PDF evidence under ignored `artifacts/`. The runner uses `uv` and the cached headless shell. `LARAVEL_PDF_CHROME_BINARY` overrides the Chrome path.

The Caddy templates in `infra/caddy` accept `TDS_HTTPS_SITES`, `TDS_BIND_ADDRESSES`, `TDS_PUBLIC_ROOT`, and `TDS_CA_STORAGE`. Check Collect also accepts `TDS_HTTP_SITES` and `TDS_HTTPS_ORIGIN`. Keep the CA storage stable across starts. The templates run in classic mode and keep Caddy's admin endpoint off. The Linux script restricts its listeners to loopback.

Check Collect prints the active member URL at `/s/{slug}`. Seed the local demo data or create an active collection location as an admin to get a URL in development mode. The selected member origin defaults to loopback HTTPS in development and loopback HTTP for browser smoke. Set `TDS_MEMBER_ORIGIN` to the exact loopback listener origin to override the printed URL and correction and replacement links. The HTTP listener requires `APP_DEMO=true` to serve member pages. If you override `TDS_MEMBER_ORIGINS`, include the selected origin in that comma-separated list.

Both Check Collect listeners apply the Caddy limits of 1 MiB for member JSON and 9 MiB for a single-photo multipart body. Staff quick entry over HTTPS allows a 17 MiB multipart body with two photos. Smoke C sends declared and chunked requests through FrankenPHP to verify the 413 `E-IMG-SIZE` envelope. The demo launchers load `apps/check-collect/config/member-uploads.ini` for the Check Collect PHP server. Use the same INI when starting Check Collect with a custom PHP server so the 8 MiB photo limit is available.

The Service Desk launcher adds the mock origin to `TDS_KIOSK_FRAME_ORIGINS`. To enable the live view-only form, configure `TDS_CHMEETINGS_URL` in the Service Desk `.env`, supply the exact form origin in `TDS_KIOSK_FRAME_ORIGINS` in the launcher shell, and activate the ChMeetings entry in External form settings.

## Local sample accounts

Choose a disposable `TDS_DEMO_PASSWORD` in each app's ignored `.env`, then run `tools/dev/dev.sh --demo`. The command creates and seeds fresh SQLite databases and private storage under ignored `runtime-data/dev/` for that run. Stop with Ctrl+C and restart with the same command to reset. The launcher prints the account names, passwords when run in a terminal, kiosk pairing steps, member link and local QR file path. A phone on a separate device needs the native Windows LAN demo, since WSL binds to loopback.

To seed a development database separately, set `APP_DEMO=true` in its local `.env` and run `php artisan db:seed --class=DemoSeeder` in the app directory. The browser smoke sets demo mode and generates its own disposable credentials and data.

## Quality tooling

Mago 1.62.0 formats and lints PHP. Larastan runs at level 6. On integrated Service Desk, `mago analyze` reported 277 diagnostics with vendor types included. The findings included unresolved Laravel request properties, Inertia route macros and Pest's test context. Larastan understood the Laravel application types and passed. The Mago analyzer is optional and outside the gate.

Oxfmt 0.81.0 formats the Vue and TypeScript sources. Oxlint 1.96.0 checks TypeScript and Vue script rules, including invalid exports in `<script setup>`. The gate also runs `vue-tsc` for TypeScript in templates and component props. The Vite+ build compiles the SFCs.
