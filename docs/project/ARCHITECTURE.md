# Architecture — Temple Digital Services POC (v0.1, for independent review)

_Requirement IDs refer to `MASTER_REQUIREMENTS.md`; decision IDs refer to `DECISIONS.md`. Research and spike evidence is in `docs/research/`._

## 1. System overview

```
 Windows 11 host (demo runtime, D-006)                       LAN (Wi-Fi 192.168.0.0/24)
 ┌──────────────────────────────────────────────┐           ┌────────────────────────┐
 │ FrankenPHP #1 → apps/service-desk  :8110     │◄──────────┤ Employee browser (host) │
 │   SQLite + private storage (own dir)         │           └────────────────────────┘
 │ FrankenPHP #2 → apps/check-collect :8120     │◄──────────┐ Member phones (HTTP, D-007)
 │   SQLite + private storage (own dir)         │           │ Collector / secretary browsers
 │ Chrome (PDF rendering, both apps)            │
 │ Veyon Master                                 │
 └───────────────┬──────────────────────────────┘
                 │ Hyper-V "Default Switch" 172.25.16.0/20
        ┌────────▼─────────────────────────┐
        │ Xubuntu 24.04 kiosk VM (X11)     │
        │ Chromium --kiosk → :8110/kiosk   │
        │ Veyon Service (key-file auth)    │
        └──────────────────────────────────┘
 WSL2 Ubuntu: development, Pest/Playwright, agent worktrees (same code, same FrankenPHP major)
```

- The two apps share **no runtime, database, session, cookie or user table**. Each is a separate Laravel 13 app with its own `APP_KEY`, port, SQLite file and storage root. Either can be copied and deployed alone. Different ports mean different origins, so cookies are not shared.
- No Docker, Redis, queues, schedulers or WebSockets (G-5). Work that would normally be queued, such as PDF rendering, runs synchronously at well-defined moments (§5.6) and its output is stored.

## 2. Repository layout

```
apps/service-desk/        Laravel 13 + Inertia 3 + Vue 3 + TS (from `laravel new --vue --pest`)
apps/check-collect/       same baseline
packages/design/          @tds/design — shared frontend: tokens.css, Tailwind 4 theme, shadcn-vue
                          component overrides, shared Vue components (AppShell variants, DataTable,
                          StatusBadge, SignaturePad, MoneyInput, CheckNumberInput, ImageCapture,
                          PdfViewer, EmptyState, ErrorSummary), i18n base messages, fonts (Noto Sans
                          CJK SC Regular/Bold OTF + license) used by both apps' PDF templates
tests/e2e/                Playwright (projects: service-desk, check-collect; multi-context specs)
tools/windows/            Install-Runtime.ps1, Start-Demo.ps1, Stop-Demo.ps1, Reset-DemoData.ps1,
                          Run-AcceptanceTests.ps1, Start-KioskVM.ps1, New-KioskVM.ps1, lib/*.psm1
tools/dev/                setup-wsl.sh (php.new + FrankenPHP pinned), dev.sh (run both apps)
infra/kiosk/              provision.sh (idempotent), kiosk-browser.service, chromium policy JSON,
                          kiosk-return, xfce/lightdm configs, README
docs/                     project/, design/, research/, user/ (START_HERE etc.)
```

- **Shared frontend code** is consumed through a Vite alias plus a tsconfig path (`@tds/design` → `../../packages/design/src`) and bundled into each app's build. A deployed app needs no workspace at runtime.
- **No shared PHP package.** Coupling the apps' backends is not worth it for a few duplicated helpers (`AuditLogger`, `PdfRenderer`, `SafeSpreadsheet`, `DiagnosticsController`). They are duplicated deliberately, and a contract test in each app keeps them in sync.
- **Versions are pinned:**
  - FrankenPHP 1.13.x (PHP 8.5) in `tools/runtime.lock.json` (URL + SHA-256), used by both the Windows and WSL scripts;
  - `composer.lock` and `package-lock.json` per app.

## 3. Cross-cutting conventions

| Concern | Convention |
|---|---|
| IDs | Auto-increment PK internally plus a **ULID `public_id`** in URLs. Never expose sequential IDs. |
| Money | `amount_cents` integer. Formatting/parsing in one PHP `Money` value object and one TS util. No floats anywhere in the pipeline. |
| Time | Stored in UTC; displayed in `America/New_York` (configurable `APP_DISPLAY_TZ`). Server timestamps are authoritative for signing and submission. |
| Locale | Default `zh_CN`, with an English toggle stored in session/cookie. Laravel lang `zh_CN` via laravel-lang. vue-i18n on the client. `<html lang>` follows the locale. |
| State machines | One PHP enum per lifecycle with an explicit `transitions()` map. All transitions go through a single service method (`transition($model, $to, $actor, $reason)`) that runs in a DB transaction, checks policy and preconditions, bumps `revision`, writes an `audit_events` row and rejects anything else. Models have no public status setters. |
| Concurrency | Optimistic: mutating requests carry `expected_revision`, and a mismatch returns 409 so the client refetches. SQLite runs in WAL mode with `busy_timeout=5000` (spike 05). |
| Idempotency | Critical POSTs (member submit, kiosk response, signature, batch prepare/submit) accept an `Idempotency-Key`. Keys are stored with the result for 24 h, and a replay returns the stored result. |
| Audit | Append-only `audit_events` (actor type/id, action, subject, before/after JSON for business fields, reason, IP hash, timestamp). SQLite `BEFORE UPDATE/DELETE` triggers raise errors on this table. |
| Files | Private disk only (`storage/app/private/...`), with random file names and SHA-256 recorded. Served by authorized controllers with `Cache-Control: private, no-store`. Nothing lives under `public/`. |
| Logging | A Monolog processor redacts known sensitive keys, and request bodies are never logged. Exceptions log class + message + opaque error ID (`E-xxxx`). The user sees the error ID. |
| Security headers | CSP `default-src 'self'`, `img-src 'self' blob: data:`, and `frame-src` limited to configured external-app origins (Service Desk kiosk only). Also `X-Content-Type-Options`, `Referrer-Policy: same-origin`, `Permissions-Policy` minimal. `frame-ancestors 'self'`. |
| Auth (staff) | Fortify from the starter kit with **registration disabled**. Users are created by seeder or by an admin. Roles are an enum column, enforced by Gates/Policies on every route and download. Staff session lifetime 120 min. |
| Diagnostics | `/admin/diagnostics` (admin only) shows app version (git describe baked at build), PHP/extension versions, migration status, config checks (debug off, key set, storage writable, Chrome found, fonts present), and recent error IDs with class names only. `/up` is the public health check. |

## 4. Service Desk (apps/service-desk)

### 4.1 Actors and authentication
- **Employee/admin:** staff login (Fortify).
- **Kiosk:** a *device* principal, not a user.
  - An admin creates a `Workstation`, then generates a one-time **pairing code** (8 characters, 10-minute TTL).
  - The kiosk opens `/kiosk/pair` and enters the code. The server issues a random 256-bit device token, stores its hash, and sets it as an HttpOnly, SameSite=Strict cookie (1 year).
  - Kiosk routes use a `kiosk` middleware that resolves the workstation from the cookie. Revoking the workstation invalidates it.
  - The kiosk device can only read and write the **current active session of its own workstation**.

### 4.2 Data model
- `workstations`(public_id, name, device_token_hash, paired_at, last_seen_at, active_session_id)
- `service_sessions`(public_id, workstation_id, employee_id, status[active|ended], revision, screen JSON, started_at, ended_at, end_reason)
  - `screen` = `{screen_id(ULID), type, payload, presented_at}`, plus `draft` (debounced kiosk input mirror) and `response` (last submission).
- `session_events`(session_id, seq, actor[employee|kiosk|system], type, data JSON(sanitized), created_at): the timeline for history (SD-10).
- `external_apps`(key, name_zh, name_en, url, mode[iframe|top_level], active): a config table seeded with the ChMeetings test form (SD-17).
- `registrations`(public_id, session_id, state, revision, current_submission_id)
- `registration_submissions`(registration_id, version, data JSON, submitted_at, review_status[pending|approved|correction_requested], review_note): every visitor submission is a new version and is never edited.
- `agreement_documents`(public_id, registration_id, version, submission_id, status[prepared|superseded|signed], unsigned_path, unsigned_sha256, signed_path, signed_sha256, signature_id)
- `signatures`(document_id, document_sha256, image_path, image_sha256, strokes JSON, intent_text, signed_at, workstation_id, session_id, ua)

### 4.3 Screen protocol (SD-5, SD-11, SD-12)
- **Screen types:** `welcome`, `waiting`, `text`, `document` (image or PDF by `document_id`/asset key), `info_request` (versioned form template key + prefill), `confirmation`, `signature` (`document_id`), `external_app` (`app_key`), `completion`. Each payload is validated server-side against a per-type schema.
- **Presenting a screen:** the employee calls `POST /console/sessions/{id}/screen` with `expected_revision`. A new `screen_id` is minted and the revision bumped.
- **Kiosk polling:** `GET /kiosk/state` every 750 ms with the `If-None-Match: rev-<n>` header, receiving `304` or `{revision, screen, session_public_id}`.
- **Console polling:** the session state (revision + draft + response), at the same cadence.
- **Kiosk input:**
  - `PUT /kiosk/screens/{screen_id}/draft` (debounced 400 ms; drives the live mirror, SD-6);
  - `POST /kiosk/screens/{screen_id}/response` (Idempotency-Key).
  - Both are rejected with 409 unless `screen_id` is the current screen of the active session of this workstation. This blocks stale tabs and replayed submissions.
- **Reconnect/reload:** the kiosk fetches the snapshot and renders it. No message replay is needed.
- **Session end (SD-4, SD-13):**
  - Status becomes `ended` and the workstation's `active_session_id` is cleared.
  - The kiosk's next poll gets `welcome`.
  - The kiosk client clears all in-memory stores. Nothing is written to localStorage/sessionStorage, and the PDF.js cache is dropped.
  - Kiosk asset endpoints only serve documents belonging to the active session, so a new visitor cannot retrieve earlier documents even with a URL.
- **Online status (SD-3):** `last_seen_at` updates on poll (throttled to 5 s). The console shows online if seen within 5 s, stale within 30 s, offline otherwise.

### 4.4 Guided registration (SD-14, SD-15)
```
collecting → under_review → (correction_requested → collecting)* → approved
  → agreement_prepared → awaiting_signature → signed → completed
any non-terminal → cancelled
```
- Each step drives the screen automatically: entering `collecting` presents `info_request`, `awaiting_signature` presents `document` then `signature`, and so on. The employee can still present manual screens in between. The guided flow resumes from the persisted state.
- **Agreement preparation:**
  - Render the Blade agreement template with submission v*n* via the Chrome driver, then store the unsigned PDF, its SHA-256 and status `prepared`.
  - The kiosk shows **exactly those bytes** in PDF.js (research 02).
- **Signing:**
  - The kiosk posts the signature with `document_public_id` and `document_sha256`, as the canvas PNG plus strokes, together with the intent checkbox text.
  - The server verifies:
    - the document is current and `prepared`;
    - the hash matches;
    - the registration is in `awaiting_signature`;
    - the caller is the kiosk device of that session.
  - It then stores the signature and produces the **signed PDF**: the agreement re-rendered with the signature image and a **signature certificate page** (document version, unsigned SHA-256, signed-at server time, workstation, session, intent text).
  - Both PDFs are kept.
  - Implementation must first try appending the certificate page to the exact unsigned bytes (e.g. setasign/FPDI, MIT). The re-render fallback is acceptable only if FPDI cannot parse Chrome's output, and the choice must be recorded.
- **Material change after signing:**
  - A new submission version produces a new document version. The old one becomes `superseded`, and its signed PDF is kept and listed.
  - The state returns to `under_review`.
- **Employee cannot sign (SD-22):**
  - The signature endpoint exists only under the kiosk middleware, and the console bundle contains no signature canvas.
  - A Pest test asserts that the employee session gets 403 or 404.
  - Veyon remote control is a documented procedural limitation (SD-23). The console shows a banner during signature screens: `访客签名中——请勿使用远程控制`.

### 4.5 External apps (SD-8, SD-17–19)
- **`iframe` mode:** the kiosk renders the external URL in a sandboxed iframe (`allow-forms allow-scripts allow-same-origin allow-popups`) inside the kiosk shell, with a slim top band and a **返回服务台** button.
  - Kiosk polling continues in the parent page, so the employee can switch screens at any time. Control is never severed.
  - The visitor's 返回 button posts `kiosk.external_exit_requested`. The employee sees it and decides.
- **`top_level` mode** is the fallback if a form can't be framed.
  - The kiosk navigates away and polling stops.
  - Return paths: the Veyon "Run program → kiosk-return" action, which restarts the kiosk browser at home; an idle watchdog in `infra/kiosk`; and the employee "reset kiosk" instruction.
- "External form completed" is a **manual** mark by the employee or visitor (SD-19). No DOM access, no API, no auto-submit.
- **Current status:** the configured test URL shows the ChMeetings sign-in page (spike 05). The owner has been asked for the public link. The mechanism is URL-agnostic.

### 4.6 Console UI
- Kiosk selector plus status.
- Session controls: start, end, reset kiosk.
- A screen palette (manual mode) and a guided-workflow panel.
- A live **kiosk mirror**: the kiosk screen component rendered read-only at scale from the same state, so it always matches what the kiosk renders.
- Response and review panel; session timeline; history page.

## 5. Check Collect (apps/check-collect)

### 5.1 Roles and permissions
| Capability | collector | secretary | admin |
|---|---|---|---|
| Review checks, quick entry, physical receipt, purposes per record | ✔ | — | ✔ |
| Manage batches (open → prepared → submitted) | ✔ | — | ✔ |
| View batches | all statuses | **submitted only** | all |
| Exports (PDF/XLSX/ZIP) | prepared/submitted of own location | submitted | all |
| Acknowledge receipt of a submitted batch (optional feature) | — | ✔ | ✔ |
| Post-handover amendment | — | — | ✔ (reason required) |
| Manage users, categories, locations | — | — | ✔ |
| Diagnostics | — | — | ✔ |

Members are anonymous. They act only through a **submission token** (§5.3).

### 5.2 Data model
- `locations`(public_id, name, slug(random 10 chars, used in QR), active, front_required, back_required)
- `purpose_categories`(name_zh, name_en, active, sort)
- `checks`:
  - identity: public_id, location_id, source[member|staff], created_by_user_id, idempotency_key unique;
  - status: status, revision;
  - physical: physical_status[not_received|received|returned_to_member], physical_by, physical_at;
  - people: member_name, payer_name, contact;
  - check data: check_number (string), check_number_sort (digits left-padded to 20 + original), check_date, amount_cents;
  - purpose and notes: purpose_category_id, custom_purpose, notes, staff_notes;
  - links: batch_id, replaces_check_id, replaced_by_check_id;
  - flags: possible_duplicate_of_id;
  - member access: member_token_hash, member_token_expires_at;
  - timestamps: submitted_at, accepted_at, accepted_by.
- `check_images`(check_id, side, path, sha256, mime, width, height, bytes, blur_score, is_current, superseded_at, uploaded_by_type/id)
- `acknowledgments`(check_id, version, payload JSON, payload_sha256, signature_path, signature_sha256, intent_text, signed_at, superseded_at, superseded_reason)
- `batches`(public_id, code e.g. `B-20261201-01`, title, report_heading, notes, location_id, status[open|prepared|submitted], revision, prepared_at, submitted_at, submitted_by, secretary_received_at, secretary_received_by)
- `batch_reports`(batch_id, revision, snapshot JSON, snapshot_sha256, pdf_path, pdf_sha256, generated_at, invalidated_at, invalidation_reason)
- `batch_amendments`(batch_id, check_id, field, before, after, reason, by, at)
- `audit_events` (§3)

### 5.3 Member submission (CC-3–6, CC-10)
- `GET /s/{slug}` is a public landing page. It shows the location name and a start button, and no data.
- Start: `POST /s/{slug}/drafts` creates a draft and returns a random 256-bit **submission token**. The token is stored hashed and set in an HttpOnly cookie scoped to `/s/`, with a 24 h TTL. It is rate-limited per IP.
- Steps are client-side: details → purpose → photos → review → sign. Each photo uploads immediately:
  - **Client:** Compressor.js produces a JPEG ≤ 2400 px, quality ~0.85. iOS decodes HEIC on the canvas.
  - **Endpoint:** `POST /s/drafts/{public_id}/images/{side}`, authorized by the token.
  - **Server:** checks MIME by content, accepts JPEG/PNG/WebP only, enforces ≤ 8 MB and minimum dimensions (shorter side ≥ 900 px), **re-encodes** with GD (auto-orient, strip EXIF), and computes an advisory blur score.
  - Failed uploads retry with visible progress.
- Submit sends `POST /s/drafts/{public_id}/submit` with the Idempotency-Key, the full payload, and the signature PNG plus intent.
  - The server validates every rule (CC-10) and requires current images for the required sides.
  - It writes the acknowledgment (payload snapshot + SHA-256) and sets status `submitted`.
  - The duplicate heuristic flags rather than blocks: same location + check_number + amount + date within 14 days.
- Confirmation page: `已提交，请将支票原件投入收集箱。收集员核对后才算完成登记。` plus a short reference code. It never says received or accepted (CC-4).
- **Token scope:** the token can view and edit **only its own** submission, and only while it is `draft`, or `correction_required` via a fresh correction token.
  - The public URL never lists or reveals other records (CC-6, SEC).
  - The collector can generate a **correction QR/link** (new token, 24 h) for a specific check, shown on the collector's screen for the member to scan. The same mechanism covers re-acknowledgment after material corrections (CC-15).
- **Staff-assisted alternative (CC-5):** the collector's quick entry, or the collector hands their device to the member in "member mode", which is the same flow with the staff session parked.

### 5.4 Check lifecycle (CC-12–15)
```
draft → submitted → {accepted | on_hold | correction_required | replacement_required | returned}
on_hold → submitted | correction_required | replacement_required | returned | accepted
correction_required → submitted (member/staff correction; re-ack if material) | returned
replacement_required → returned (original handed back), with a NEW linked check created for the replacement
accepted → on_hold (only while not in a prepared/submitted batch)
```
- **Physical status is independent.** Accepting requires `physical_status = received`, unless an explicit, audited override is given for a non-critical reason (CC-16).
- **Material fields** are member_name, payer_name, check_number, check_date, amount_cents and purpose.
  - Editing one after acknowledgment supersedes the acknowledgment and sets `correction_required` until a new acknowledgment is captured.
  - Staff-created checks record `source=staff` and may carry a staff attestation instead of a member signature. That is flagged in exports.
- **Replacement** creates a new check with `replaces_check_id`. The original moves to `returned` once its physical check is handed back.
- **Collector dashboard counters (CC-13):** digital submitted but not physically received; physically received but not digital (staff-registered "unregistered physical" entries); on hold; needs correction; possible duplicates.

### 5.5 Batches (CC-19–21)
- **Open:** add or move accepted, received checks that are not in another batch. A partial unique index on `checks.batch_id` plus state checks prevent double inclusion.
- **Prepare:**
  - Locks membership and freezes the record fields of member checks.
  - Builds a **snapshot** (records, totals, count, date range, title, heading, notes, revision *n*) and its SHA-256.
  - Renders the PDF report from the snapshot (Chrome driver, Noto CJK) and stores it as `batch_reports` revision *n*.
- **Reopen:** sets the status back to open, invalidates report *n* (reason recorded), and the next prepare produces revision *n+1*. The PDF shows its revision prominently.
- **Submit:**
  - Allowed only from `prepared` when the current report is valid and the live contents re-hash equal to `snapshot_sha256`.
  - Requires an explicit confirmation checkbox: `我已将支票原件及签名报表移交总秘书处`.
  - Afterwards the batch and its checks are **immutable**, enforced at three layers: policy, model guard (`updating` throws), and SQLite triggers rejecting UPDATE on checks or batches that belong to a submitted batch. The only exceptions are the explicit secretary-receipt columns.
- **Post-handover amendment:** admin only, with a reason. It writes a `batch_amendments` row plus an audit event and produces a new report revision flagged `更正版` (amended). Originals are kept.

### 5.6 Exports (CC-24, T-5)
- **PDF:** generated at prepare and amendment time and stored. Downloads serve the stored bytes, and the SHA-256 is shown in the UI and footer.
- **XLSX:** generated on demand from the stored snapshot, not from live rows, so it always matches the report revision.
  - Columns use explicit types; every user string goes through `setCellValueExplicit(TYPE_STRING)`.
  - A totals row and a metadata sheet are included; no images.
- **Archive ZIP:** built on demand from the snapshot. It contains:
  - `report.pdf`, `records.xlsx`, `records.json`;
  - `images/{seq}-{public_id}-{front|back}.jpg`, `signatures/{seq}-{public_id}.png`;
  - `manifest.json` with every file's SHA-256.
- **Protection:** the archive is **AES-256 encrypted** (ZipArchive `EM_AES_256`) with a random per-download password shown once to the requester. If the runtime's libzip lacks encryption support, fall back to an authorized-only plain ZIP and record that in `KNOWN_LIMITATIONS`. Generated archives are streamed and not retained.
- Totals are recomputed from rows in tests and compared with the PDF text, the XLSX cells and the snapshot.

### 5.7 Collector UI (CC-16–18)
- **One workspace:**
  - The filter rail covers status, physical, purpose, date, amount and batch.
  - The table defaults to sorting by `check_number_sort`.
  - Search covers member and payer.
  - The selected row opens a drawer with front/back images (zoom), acknowledgment, history and actions.
  - Keyboard shortcuts follow the design system (§6).
- **Physical matching mode:** a focused list sorted like the physical stack. `Space` marks received; mismatches go to on hold.
- **Quick entry:** a dense single form that stays open for the next entry, with optional camera/photo upload and inline purpose/custom purpose.
- **Batches:** a list plus a detail view (add/move, prepare, download, submit).

### 5.8 Secretary UI (CC-22)
- A list of **submitted** batches with search and filters (date range, location, title text).
- Batch detail: summary, records, image viewer, acknowledgments, report revisions, downloads, optional receipt acknowledgment.

## 6. PDF rendering service (both apps)
- spatie/laravel-pdf with the Chrome driver.
- Binary from `LARAVEL_PDF_CHROME_BINARY`:
  - Windows: installed Chrome.
  - WSL/CI: the Playwright `chromium_headless_shell`.
- Fonts are bundled from `packages/design/fonts` (Regular **and Bold**, to avoid Chrome's Type 3 synthetic bold).
- Templates are Blade with print CSS: repeated `thead`, page counters, and a `SAMPLE` watermark in demo mode.
- Generation happens only at explicit moments (prepare agreement, sign, prepare batch, amend) and is stored. A request that triggers generation shows a progress state. The Windows cost is about 10 s per spike 05, so the service reuses one Chrome instance per request lifecycle where the driver allows it.

## 7. Demo operations (DEMO-3–5)
- `Install-Runtime.ps1`:
  - Downloads the pinned FrankenPHP and Composer into `%LOCALAPPDATA%\TempleDigitalServices\runtime` and verifies the SHA-256.
  - Runs `composer install --no-dev` and `npm ci && npm run build` per app.
  - Creates `.env` from `.env.demo.example` with generated keys.
  - Needs no admin rights.
- `Start-Demo.ps1`:
  - Checks prerequisites.
  - Detects LAN and Default Switch IPv4s.
  - Verifies firewall rules (prints the one-time elevated command, or `-ConfigureFirewall`, if they're missing).
  - Starts both FrankenPHP instances hidden, with PID and log files under `%LOCALAPPDATA%`.
  - Polls `/up`.
  - Opens a **Demo Launcher** page (localhost-only, `APP_DEMO=true`) listing every interface URL, demo logins, the member QR code and the kiosk pairing code.
- `Reset-DemoData.ps1` runs `migrate:fresh --seed --seeder=DemoSeeder` for each app and wipes its private storage. Seed images are generated programmatically: fictional checks with a large `SAMPLE · VOID · 演示` overprint, fictional bank names and zeroed MICR lines.
- `Stop-Demo.ps1` stops the PIDs.
- `Run-AcceptanceTests.ps1` runs Pest and then Playwright against a fresh disposable copy of each app's data.
- Ports: Service Desk 8110, Check Collect 8120 (avoids 8000, 8080 and 3774). Firewall rules are scoped to `192.168.0.0/24` and `172.25.16.0/20`.

## 8. Kiosk VM and Veyon (SD-24, SD-25, T-3)
- Implemented as described in research 03:
  - Gen2 VM, 2 vCPU / 2 GiB, Xubuntu 24.04.5 Minimal;
  - `infra/kiosk/provision.sh` (idempotent);
  - kiosk user plus autologin;
  - `kiosk-browser.service`;
  - Chromium managed policies allowlisting the Service Desk origin plus the configured external-app origins;
  - Xfce/Xorg lockdown;
  - Veyon 4.11.6 with key-file auth, the private key only on the host, and guest port 11100 firewalled to the host IP;
  - the `kiosk-return` script.
- Checkpoints: base-OS and validated-kiosk.
- `New-KioskVM.ps1`/`Start-KioskVM.ps1` need elevation and the owner's approval at execution time.

## 9. Testing (T-1–T-6)
- **Static checks per app:** Pint, Larastan (level 6), ESLint, `vue-tsc`.
- **Pest:**
  - every transition table (allowed and denied);
  - every policy × role × endpoint, including file downloads;
  - money parsing;
  - duplicates and idempotency;
  - batch snapshot and hash, report invalidation, immutability triggers;
  - replacement links;
  - signature binding (wrong hash → rejected);
  - export cell types and formula injection;
  - ZIP manifest hashes;
  - log redaction.
- **Playwright (tests/e2e):** run on WSL in development and on Windows via `Run-AcceptanceTests.ps1`.
  - Service Desk with two contexts (employee plus kiosk): sync latency under 2 s; reload recovery; stale screen 409; correction loop; signing; signed PDF download; end session, then confirm the kiosk can't fetch old documents.
  - Check Collect with member (iPhone 14 and Pixel 7 viewports, file chooser with sample images), collector, secretary and unauthorized contexts: the full flow to secretary downloads; open the files and verify totals.
  - axe scans; screenshots stored as artifacts.
- **CI:** GitHub Actions on the private repo (Ubuntu): lint, Pest and Playwright on pull requests. This fits the free tier.

## 10. Implementation milestones (for the consolidated plan)
1. **M1 Foundation** (single worker):
   - scaffold both apps from the installer;
   - `packages/design` with tokens, fonts, Tailwind theme and base components;
   - i18n; roles; registration off; security headers; audit and redaction infrastructure; PDF service;
   - dev scripts; CI; Boost.
2. **M2 Check Collect** (domain first, then up to 3 parallel UI workers):
   - CC-domain (models, state machines, policies, triggers, tests) →
   - in parallel: member flow · collector workspace · batches/exports/secretary.
3. **M3 Service Desk:**
   - SD-core (pairing, sessions, screen protocol, polling, console + kiosk shells) →
   - in parallel: guided workflow + documents + signatures · external apps + history.
4. **M4 Integration:** demo seeders (about 100 checks covering DEMO-2), Windows scripts, the Playwright acceptance suite, document verification.
5. **M5 Kiosk VM + Veyon** (host operations with owner approval).
6. **M6 Reviews and remediation:** security, correctness, UX/a11y, docs. Then the release tag `v0.1.0-demo`.

M2 and M3 can overlap once M1 lands, within the ≤ 3 heavy WSL workers limit.
