# Research 1.1 — Primary stack selection

_Delegate: codex_ws2 / gpt-6.2-sol (high). Task `delegate-task:50e2f9d7`. Received 2026-12-01. Unverified delegate output. The root's verification notes are at the end._

## Recommendation (delegate)

Use **Laravel 13 on PHP 8.5** with the official **Inertia 3 + Vue 3 + TypeScript** starter kit:

- Vue serves both Service Desk screens and the Check Collect member flow.
- **Filament 5** is added only for Check Collect's staff panel.
- Laravel provides authentication (Fortify), policies, validation, storage and transactions.
- The monorepo holds two independently deployable Laravel apps, each with its own SQLite database and private storage.
- Tooling: Pest for tests, Laravel Boost for development. No Docker or Redis.

## Versions (as reported, 2026-11-30)

| Component | Stable | Support |
|---|---|---|
| Laravel | 13.44.1 | Bug fixes through Q3 2027, security through 2028-03-17 |
| PHP | 8.6.0 latest; **8.5.13 recommended** (Laravel 13 lists 8.3–8.5) | 8.5 security through Dec 2029 |
| Inertia | client 3.11.0, laravel adapter 3.8.0 | v2 security ends 2027-03-26 |
| Filament | 5.12.3 | Features until 6.x, then about 1 year of bug fixes and about 2 years of security fixes |
| Livewire | 4.4.10 | — |
| .NET | 10.0.15 LTS (SDK 10.0.404); 11.0.0 STS | 2028-11-14 |
| AdonisJS | 7.7.2 (Node ≥ 24) | — |

## Key answers

- **Filament + Vue:** Filament at `/staff` handles review tables, filters, record views, batch actions and the custom batch-prep page. It has its own layout and assets, and Livewire and Vue never load on the same page. Auth, models, policies and workflow services are shared. All-Inertia with shadcn-vue is viable but means more table and action wiring.
- **Boost:** package-aware AI guidelines and skills, plus a local MCP server (versions, schema, queries, logs, docs search).
- **Service Desk sync:** start with a **750 ms poll** of a small authenticated state endpoint (revision + current screen). The server persists each validated transition before responding, and a reload fetches the same snapshot. Laravel SSE needs no extra daemon but holds a PHP worker per stream. Reverb needs a supervised `reverb:start` process (no Redis for a single instance).
- **Chinese PDF:** **spatie/laravel-pdf 2.14.0 with the Chrome driver** (chrome-php/chrome) and Blade templates. Bundle Noto Sans CJK SC (OFL) via `@font-face`. Browsershot is the fallback (needs Node ≥ 22 and Puppeteer ≥ 23). mPDF is a PHP-only fallback. dompdf can't split table rows across pages. wkhtmltopdf has been archived since 2023.
- **XLSX/ZIP:** PhpSpreadsheet 5.12.0 used directly:
  - money stored as integer cents and written as numbers with a currency format;
  - dates written as Excel serials with a date format;
  - every untrusted string written with `setCellValueExplicit(..., TYPE_STRING)`;
  - `ZipArchive` for the archive.
- **PHP install:**
  - Windows: Laravel Herd (free) or `php.new`.
  - WSL: `php.new` or the ondrej PPA (php8.5); Ubuntu Noble ships 8.3.
  - Extensions: pdo_sqlite, sqlite3, intl, gd, zip, mbstring, xml.
- **LAN HTTPS:** Caddy (internal CA) or mkcert, with the root CA installed on test phones. For WSL, use mirrored networking or a proxy on Windows.

## Risks noted

- Public uploads carry financial data: keep them private, validate decoded image type and size, rate-limit submissions, and authorize every download.
- Write batch finalization, snapshots and audit entries in one transaction. Keep SQLite on a local disk with short transactions.

## Rejected (delegate)

- ASP.NET Core + Blazor + MudBlazor ranks second: more admin and export wiring, plus circuit reconnect behaviour.
- AdonisJS: more custom staff-panel work.
- Django admin: its docs recommend custom views for process-centric interfaces, which are central here.

## Root verification notes

Spot-checked 2026-12-01 against laravel.com, spatie.be and filamentphp.com search results:

- Laravel 13 (released 2026-03-17) requires PHP 8.3–8.5, with security fixes until Q1 2028. ✔
- The Spatie laravel-pdf v2 Chrome driver wraps chrome-php/chrome, needs no Node or Puppeteer, is configured with `LARAVEL_PDF_CHROME_BINARY`, and does not bundle a browser. ✔
- Filament 5 (Jan 2026) targets Livewire 4, and Livewire 4.2+ supports Laravel 13. ✔

The Filament/Vue split decision is evaluated during synthesis and architecture review.
