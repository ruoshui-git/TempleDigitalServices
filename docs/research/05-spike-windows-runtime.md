# Spike 1.4 — Native Windows runtime and ChMeetings embedding

_Delegate: codex_ws1 / gpt-6.2-sol (high). Task `delegate-task:67360fb4`. Received 2026-12-01. Evidence is in `C:\Users\Ruoshui\tds-spikes\windows-runtime\` (outside git). The root independently inspected the ChMeetings screenshot and the PDF page images._

## Verdict
**GO, with caveats, for running the demo natively on Windows with FrankenPHP.** The spike used a throwaway app, not our apps.

## Toolchain (portable, no installer, no PATH changes)
- FrankenPHP **1.13.6** for Windows bundles official **PHP 8.5.13 x64 ZTS** and Caddy 2.11.9. FrankenPHP 1.14.0 bundles PHP 8.6.0, which Laravel 13 does not list, so **pin 1.13.x**.
- Composer 2.11.3; Laravel 13.44.1.
- Extensions present in CLI and HTTP: pdo_sqlite, sqlite3, intl, gd, zip, mbstring, xml, dom, fileinfo, openssl, curl. `sockets` had to be enabled for setup.
- Start: `frankenphp.exe run --config Caddyfile --adapter caddyfile`.
- Composer's optimized autoload generation stalled (~155 s); running without optimization worked.

## Concurrency (3 batches each)
| Test | FrankenPHP | `artisan serve` (Windows) |
|---|---|---|
| 20 concurrent 500 ms requests | **0.61–0.74 s** | **10.9 s** (serialized) |
| 50 WAL writes, `busy_timeout` 5 s | 1.3–1.7 s, 150/150 committed | 2.6–2.8 s, 150/150 |
| 50 WAL writes, `busy_timeout` 0 | 109/150 `SQLITE_BUSY` | 150/150 (serialized) |

⇒ `artisan serve` is not usable for the Windows demo, and FrankenPHP is required. **SQLite must use WAL plus a non-zero busy timeout** (Laravel `busy_timeout` config, e.g. 5000 ms).

## HTTPS
- The FrankenPHP internal CA works only for clients that trust it explicitly. Chrome reports `ERR_CERT_AUTHORITY_INVALID` without installing the CA.
- Root decision input: members' phones in a live demo can't reasonably install a CA. Native camera capture doesn't need a secure context, so **the LAN demo uses HTTP**. Production requires publicly trusted HTTPS.

## PDF (spatie/laravel-pdf 2.14.0 + chrome-php/chrome 1.16.3, installed Chrome 158)
- 120 rows across 5 A4 pages; the Chinese header repeats on each page. Root viewed page 5: correct.
- Fonts embedded as Type 3 with ToUnicode maps. PyMuPDF and Poppler extract the Chinese exactly; pypdf needs NFKC for 3 characters.
- About **10 s per PDF** with a fresh browser each run. That's acceptable for a POC but slow. Keep a warm browser or generate asynchronously after the request is acknowledged if it hurts UX.

## XLSX (PhpSpreadsheet 5.12.0)
- Date read back as numeric serial with a date format; 12345 cents read back as numeric 123.45 with a currency format; `000073` stayed a string; the `=HYPERLINK(...)` value stayed a string. **Zero formula elements** in the sheet XML. Took 2.1 s.

## ChMeetings test form — BLOCKER for anonymous kiosk use
- `https://app.chmeetings.com/<CHMEETINGS_ORG_ID>/forms/<CHMEETINGS_FORM_ID>` returns HTTP 200 with no CSP or `X-Frame-Options`, so **iframe embedding is not blocked**.
- The client-side app routes to `/Account/Login` and shows the **"<TEMPLE_CHMEETINGS_ORG>" ChMeetings sign-in page** (email/phone + password), both in the iframe and top-level. Root confirmed via screenshot. No form fields are reachable anonymously.
- Hosts seen during the sign-in flow:
  - `app.chmeetings.com`, `api.chmeetings.com`, `cdne-chmeetings.azureedge.net`
  - `fonts.gstatic.com`, `sentry.io`, `www.googletagmanager.com`
  - `*.clarity.ms`, `c.bing.com`
- The actual form's allowlist remains unverified.
- **Owner action needed:** provide the form's public share/embed link, or set the form to public access in ChMeetings. Otherwise the kiosk demo would need a member login, which is inappropriate on a shared kiosk.
