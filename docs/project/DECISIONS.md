# Decision Log

## D-001 — Monorepo with private GitHub origin (2026-12-01)
One repository for both apps, shared design resources and docs. Private GitHub repo `ruoshui-git/TempleDigitalServices` serves as the sync point between the Windows clone (root orchestration) and the WSL Linux-filesystem clone (development). Line endings are pinned to LF, except for PowerShell and cmd scripts.

## D-002 — Orchestration topology (2026-12-01)
T3 cannot create worktrees for cross-environment delegates. The root therefore delegates implementation to a WSL-resident Sol orchestrator working in the shared WSL checkout. That orchestrator spawns local `isolation: "worktree"` workers. The smoke test verified this path end to end (see `ENVIRONMENT.md`).
Rejected alternatives: (a) `t3_thread_launch` worktree threads per worker, which create top-level threads and are reserved for owner-requested threads; (b) Windows-local workers driving `wsl.exe`, which puts worktrees on the Windows filesystem and makes Linux tooling slower and more brittle.

## D-003 — No WSL resource change during Phase 0–1 (2026-12-01)
WSL hosts unrelated live workloads. Concurrency is limited instead (≤ 3 heavy workers). Proposed profiles are in `ENVIRONMENT.md` and will be applied only with owner approval.

## D-004 — Primary stack: Laravel 13 + Inertia 3 + Vue 3 + TypeScript (2026-12-01)
- **Framework:** PHP 8.5 (Laravel 13 supports 8.3–8.5; not 8.6 yet), from the official Laravel Vue starter kit via `laravel new --vue --pest`. Pest for tests, Playwright for browser tests, Laravel Boost for agent assistance.
- **Data:** SQLite in WAL mode with a non-zero `busy_timeout`.
- **Documents:** PDFs via spatie/laravel-pdf with the Chrome driver and bundled Noto Sans CJK SC (Regular + Bold). XLSX via PhpSpreadsheet with explicit cell types.
- **Evidence:** research 01, spikes 05 and 06.
- **Rejected:** ASP.NET Core/Blazor (more admin and export wiring, circuit reconnect behaviour); AdonisJS (more custom staff UI work); Django (admin poorly suited to process-centric UIs).

## D-005 — One component system: shadcn-vue (Reka UI), as shipped by the starter kit (2026-12-01)
- No Filament and no Nuxt UI.
- **Filament** would add a second UI stack (Livewire/Blade) with its own look, testing conventions and asset pipeline. Its biggest win, CRUD tables, is a small part of this scope, while the collector review flow needs custom fast interactions anyway.
- **Nuxt UI** conflicted with the kit's components and needed a prefixed second stylesheet (spike 06).
- **shadcn-vue** components are owned source code themed by CSS variables, which map directly onto our design tokens.
- **Cost:** we build one shared data-table component (TanStack Table recipe), once.

## D-006 — Demo runtime: FrankenPHP 1.13.x, natively on Windows; development in WSL (2026-12-01)
- **Why Windows:** `artisan serve` serializes requests on Windows (20 × 500 ms took 10.9 s, against 0.7 s on FrankenPHP).
- **Why not WSL for the demo:** serving from WSL NAT would need portproxy rules that break whenever the WSL IP changes. Native Windows serving reaches the Hyper-V VM (Default Switch) and phones (Wi-Fi) directly.
- **Versions:** both OSes use FrankenPHP 1.13.x with PHP 8.5.x (1.14 bundles PHP 8.6, which Laravel 13 doesn't support).
- **Consequence:** code must stay OS-portable, and the acceptance suite runs on both Windows and WSL.

## D-007 — LAN demo over HTTP; production requires trusted HTTPS (2026-12-01)
- Members' phones can't reasonably install a local CA during a live demo.
- Native `<input capture>` camera capture doesn't need a secure context, and getUserMedia is not used.
- Optional HTTPS with the FrankenPHP internal CA is documented for devices the owner controls.
- **Risk:** the POC carries fictional data only; production must use a publicly trusted certificate.

## D-008 — Service Desk synchronization: short polling of a revisioned state snapshot (2026-12-01)
- Kiosk and console poll a small authenticated endpoint about every 750 ms, sending `If-None-Match`/revision so unchanged state returns 304.
- Every transition is validated, persisted and revision-bumped server-side before the response. A reload gets the same snapshot.
- **No extra processes:** no Reverb or Redis. SSE or Mercure (built into FrankenPHP) remain upgrade paths if latency matters.

## D-009 — WSL development profile applied (2026-12-01)
- **Change:** owner-authorized. `.wslconfig` memory 14 GB → **10 GB**, `processors=12` added. Other settings preserved. Backup: `%USERPROFILE%\.wslconfig.bak-2026-12-01-before-tds`.
- **Verified:** the guest shows 12 CPUs and 9.7 GiB. The ERPNext containers restarted automatically.
- **Incidents:** the first restart attempt failed with `Wsl/Service/E_UNEXPECTED`; a second shutdown/start succeeded. T3 does not restart its WSL backend by itself, so the owner restarts it manually. See `ENVIRONMENT.md`.

## D-010 — Transport: HTTPS for staff and kiosk, HTTP only for member routes (2026-12-01; supersedes D-007)
- **Why D-007 changed:** review 2.1 (AR, D-007 challenge) noted that plain HTTP on the LAN exposes staff credentials, kiosk pairing, correction grants and signatures to observers.
- **HTTPS:** each app serves HTTPS through FrankenPHP's internal CA.
  - The kiosk VM trusts the CA (installed by `provision.sh`).
  - The Windows host trusts it after a one-time, owner-approved `frankenphp trust`-equivalent install into the user store.
  - Staff cookies are `Secure`.
- **HTTP:** only Check Collect `:8120`, serving member routes `/s/*` and built assets, so members' phones need no CA. Every other path redirects to HTTPS. The member token cookie is HttpOnly, SameSite=Strict, path `/s/`.
- **Binding:** listeners bind to loopback plus detected LAN/Default Switch IPs only.
- **Production:** publicly trusted HTTPS everywhere.
