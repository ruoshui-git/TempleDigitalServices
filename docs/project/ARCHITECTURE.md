# Architecture — Temple Digital Services POC (v0.3)

_v0.3 adds §12 (binding contracts from re-review 2.2, RR-01…RR-12). **Where §12 conflicts with an earlier section, §12 wins.** v0.2 resolves review 2.1 (`REVIEW_FINDINGS.md`, AR-01…AR-19). Requirement IDs refer to `MASTER_REQUIREMENTS.md`; decision IDs refer to `DECISIONS.md`; evidence lives in `docs/research/`. This document is the implementation contract: if an implementer finds it ambiguous, they ask instead of guessing._

## 1. System overview

```
 Windows 11 host — demo runtime (D-006)                           LAN
 ┌──────────────────────────────────────────────────┐
 │ FrankenPHP SD  https :8111 (all)  http :8110→301 │◄── employee browser (host), kiosk VM
 │ FrankenPHP CC  https :8121 (all)                 │◄── collector / secretary browsers
 │                http  :8120 (member routes only)  │◄── member phones (Wi-Fi)
 │ each app: own SQLite (WAL) + own private storage │
 │ Chrome (PDF rendering)                          │
 └──────────────┬───────────────────────────────────┘
                │ Hyper-V Default Switch
       ┌────────▼──────────────────────────┐
       │ Xubuntu 24.04 kiosk VM (X11)      │  trusts the FrankenPHP local CA
       │ Chromium kiosk and connecting    │
       │ screen (KI-11)                    │
       └───────────────────────────────────┘
 WSL2 Ubuntu: development, agent worktrees, Pest + Playwright (same pinned FrankenPHP/PHP)
```

- The two apps share no runtime, database, session, user table, cookie name or key. Each can be copied and deployed alone (G-1).
- No Docker, Redis, queues, schedulers or WebSockets (G-5). Heavy work (PDF rendering) happens at explicit moments, outside DB write transactions (§3), and its output is stored.
- **Transport (D-010):**
  - HTTPS uses FrankenPHP's internal CA, trusted on the kiosk VM and, with owner approval, in the Windows user store.
  - All staff and kiosk traffic uses HTTPS, and staff session cookies are `Secure`.
  - Plain HTTP exists only on Check Collect `:8120`, and serves only the member routes (`/s/*`) and built assets. Every other path redirects to HTTPS.
  - Listeners bind to loopback plus explicitly selected interface IPs, never `0.0.0.0` (§7).

## 2. Repository layout

```
apps/service-desk/      Laravel 13 + Inertia 3 + Vue 3 + TS (laravel new --vue --pest)
apps/check-collect/     same baseline
packages/design/        @tds/design: tokens.css, Tailwind 4 theme, shadcn-vue theme overrides, fonts
                        (Noto Sans CJK SC Regular+Bold OTF + OFL), locale conventions, AppShell variants,
                        SignaturePad, DataTable (TanStack), StatusBadge
tests/e2e/              Playwright (projects per app; multi-context specs; CSP enforced)
tools/runtime.lock.json pinned FrankenPHP (1.13.x / PHP 8.5.x) + Composer: URLs + SHA-256 for win/linux
tools/windows/          Install-Runtime, Start-Demo, Stop-Demo, Reset-DemoData, Run-AcceptanceTests,
                        New-KioskVM, Start-KioskVM (.ps1) + lib/*.psm1
tools/dev/              setup-wsl.sh, dev.sh, t3-wsl-serve.sh
infra/kiosk/            provision.sh (idempotent), units, Chromium policies, kiosk-return, configs
docs/                   project/ design/ research/ user/
```

- `@tds/design` is consumed through a Vite alias plus a tsconfig path and bundled into each app. There is no runtime workspace dependency.
- Each app keeps its own copies of the small PHP helpers (`Money`, `CanonicalJson`, `AuditLogger`, `PdfRenderer`, `SafeSpreadsheet`, `SensitiveDataRedactor`). The duplication is deliberate.

## 3. Cross-cutting contracts

| Concern | Contract |
|---|---|
| **IDs** | Internal integer PK plus a ULID `public_id` in URLs. Sequential IDs are never exposed. |
| **Cookies (AR-08)** | `SESSION_COOKIE`: `tds_sd_session` / `tds_cc_session`; `Secure`, `HttpOnly`, `SameSite=Lax`. Cookies ignore ports, so names must never collide. The shared default `XSRF-TOKEN` cookie must not be used. Each app sends its CSRF token from a per-app source (Inertia shared prop or meta tag → `X-CSRF-TOKEN` header, or a per-app XSRF cookie name if Inertia 3 supports configuring it; the M1 worker verifies which). **Acceptance test:** both apps logged in, in one browser, with interleaved mutations → no 419. |
| **CSRF** | All cookie-authenticated mutations go through Laravel CSRF middleware, Inertia and custom `fetch` alike. Member routes are session-less (§5.3): they use a `SameSite=Strict` HttpOnly token cookie, require `Origin` to match the app's HTTP or HTTPS origin, and accept only JSON/multipart from our client (custom header `X-TDS-Client: 1`). |
| **Concurrency (AR-06)** | Mutations carry `expected_revision`. The write is `UPDATE … SET revision = revision + 1 … WHERE id = ? AND revision = ?`, and 0 rows affected → 409 plus a fresh snapshot. SQLite runs in WAL mode with `busy_timeout = 5000` and short transactions. |
| **Rendering (AR-06)** | 1. Validate preconditions (read). 2. Render to a temp file outside any transaction. 3. Short write transaction with a conditional revision update that records the artifact (hash, path). 4. Move the temp file to its final private path. 5. If step 3 fails, delete the temp file. No row ever references an unfinalized file. |
| **Idempotency (AR-06)** | `idempotency_keys`(scope = principal type/id + action + resource public_id, key, request_fingerprint = SHA-256 of canonical body, response, created_at), unique on (scope, key). A replay with the same fingerprint, re-authorized, returns the stored response. A different fingerprint → 422. TTL is 24 h. Signing and finalizing also carry their own **unique DB constraints** (one signature per document version; one submit per batch revision). |
| **Money (AR-17)** | `amount_cents` is an integer, range 1 … 100 000 000 (≤ $1,000,000). Input is parsed from a decimal string (`^\d{1,7}(\.\d{1,2})?$`), never through floats. Batch totals are integers. Floats appear only when writing XLSX numeric cells. USD only. |
| **Check number (AR-17)** | Digits only, 1–15 characters, stored as a string. `check_number_sort` = 2-digit length of the number without leading zeros, then the stripped digits left-padded to 15, then the original string. Ties are broken by `public_id`. Uniqueness is never assumed (CC-8). |
| **Time** | Stored in UTC. Displayed in `APP_DISPLAY_TZ`, which the installer sets from the host (currently `America/Halifax`). Signing, submission and handover use server timestamps only. |
| **Locale** | Default `zh_CN`, with an English toggle (cookie). laravel-lang `zh_CN` validation messages; vue-i18n; `<html lang>` follows the locale. |
| **State machines** | One enum per lifecycle with an explicit transition table (§4.4, §5.4, §5.5). There is a single `Transition` service per domain (actor, guard, side effects, audit). Models expose no public status setters. Each guard is unit-tested for both allowed and denied cases. |
| **Audit (AR-15)** | `audit_events`(actor_type, actor_id, action, subject_type, subject_public_id, changes JSON of **allowlisted business fields only**, reason, request_id, created_at). It is written in the same transaction as the mutation and is append-only: SQLite triggers abort UPDATE/DELETE. Visible to admins (and the relevant staff role for their records). Triggers protect against application writes, not against a DB-file administrator (SEC-6). |
| **Files** | Private disk only, random names, SHA-256 recorded. Served by controllers that authorize via the parent record, with `Cache-Control: private, no-store` and `Content-Disposition: attachment` for documents. Nothing under `public/` except built assets. |
| **Logging (AR-15)** | JSON logs. A redactor processor allowlists fields. The exception reporter logs class + opaque `error_id` + a sanitized message, and **replaces messages** for `QueryException`, `PDOException`, filesystem and ZipArchive errors with a code. No request bodies, query strings or headers with cookies. The Caddy access log is disabled or logs paths only (no query). Tests feed sensitive values through failing uploads, validation, SQL and ZIP errors and assert they're absent from the logs. |
| **CSP (AR-16)** | Strict CSP via middleware with a per-request nonce wired to Vite (`Vite::useCspNonce`). No inline scripts without the nonce. `worker-src 'self' blob:` for PDF.js. `frame-src` only on the kiosk page, listing configured external-app origins. `frame-ancestors 'none'` (or `'self'` on the kiosk). It is **enforced** (not report-only) in the Playwright acceptance runs. |
| **Auth** | Starter-kit Fortify with registration and passkeys disabled; 2FA optional and off in the demo. The role enum is enforced by Policies on every route and download (route-policy matrix test). Staff session lifetime is 120 min. |
| **Diagnostics (SEC-5)** | `/admin/diagnostics` (verified admin): app and health, release label and source provenance, PHP and extensions, FrankenPHP version, migration status, config checks (debug off, key set, storage writable, Chrome found, fonts present, CSP on, cookie names distinct, AES ZIP support), recent error IDs with exception classes, and matching aggregate Pest results if installed. The JSON body is the shareable report. `/up` is public and returns only status. See [diagnostics evidence](CONTRACTS.md#diagnostics-evidence-sec-5). |

## 4. Service Desk (`apps/service-desk`)

### 4.1 Principals
- **Staff:** `employee`, `admin`.
  - Any employee may start a session on an idle workstation and end their own session.
  - Only an admin may end or take over another employee's active session, which records the reason (§11).
- **Kiosk device (AR-09):**
  - **Creation:** an admin creates a `Workstation` and generates a pairing code (8 characters from an unambiguous alphabet, 10-min TTL, stored hashed).
  - **Pairing:** `POST /kiosk/pair` consumes the code atomically (`UPDATE … WHERE code_hash=? AND consumed_at IS NULL AND expires_at>now`), throttled to 5/min per IP. It issues a 256-bit device token (hash stored) in a `Secure; HttpOnly; SameSite=Strict` cookie, `tds_sd_kiosk`, valid for 1 year.
  - **Re-pairing** rotates the token and invalidates the old one. **Revoking** clears it.
  - **Scope:** kiosk routes resolve only `workstation.active_session` and can never address any other session.

### 4.2 Data model
- `workstations`(public_id, name, device_token_hash, pairing_code_hash, pairing_expires_at, paired_at, last_seen_at, **session_generation** int, active_session_id)
- `service_sessions`(public_id, workstation_id, generation, employee_id, status[active|ended], revision, screen JSON, draft JSON, draft_seq, response JSON, started_at, ended_at, end_reason)
- `session_events`(session_id, seq, actor, type, data JSON (allowlisted), created_at)
- `external_apps`(key, name_zh, name_en, url, origin, mode[iframe], status[active|blocked], note)
- `registrations`(public_id, session_id, state, revision)
- `registration_submissions`(registration_id, version, data JSON, submitted_at, review_status, review_note): immutable versions
- `agreement_documents`(public_id, registration_id, version, submission_version, status[prepared|superseded|signed|signed_superseded], reviewed_pdf_path, reviewed_sha256, signed_pdf_path, signed_sha256, certificate JSON)
- `signatures`(document_id UNIQUE, document_sha256, image_path, image_sha256, intent_text, signed_at, workstation_id, session_id, ua_hash)

### 4.3 Screen protocol (SD-5, SD-6, SD-11–13; AR-09, AR-10)
- **Screen object:** `{screen_id ULID, type, payload, presented_at}`.
  - Types: `welcome`, `waiting`, `text`, `document`, `info_request`, `confirmation`, `signature`, `external_app`, `completion`.
  - Payloads are validated per type. Documents are referenced by `public_id`, which grants the kiosk access to that document while it is on screen or listed in the screen's grants.
- **Employee present:** `POST /console/sessions/{id}/screen {expected_revision, type, payload}` uses a conditional update. It mints a new `screen_id`, clears `draft`, `draft_seq` and `response`, and appends a `session_event`.
- **Kiosk poll:** `GET /kiosk/state`, single request in flight, every 750 ms, with error backoff (1 s → 5 s).
  - The ETag is `W/"{workstation_id}.{session_generation}.{revision}"` and changes on every new session even when revisions restart. A match returns `304`.
  - With no active session, it returns `{generation, screen: welcome}`.
  - `last_seen_at` is persisted at most every 5 s.
- **Kiosk draft:** `PUT /kiosk/screens/{screen_id}/draft {seq, values}`. It is stored only if `screen_id` is current, there's no response yet, and `seq > draft_seq`. It does not bump the revision. The console polls drafts separately.
- **Kiosk response:** `POST /kiosk/screens/{screen_id}/response` (Idempotency-Key). It checks atomically that the session is active, the `screen_id` is current, there's no prior response, and the screen type matches the workflow state. Then it records the response and bumps the revision. Otherwise: 409.
- **Kiosk privacy (SD-13):**
  - Visitor data is fetched as JSON by the kiosk shell and kept **only in memory**. It is never in Inertia page props, history state, localStorage or sessionStorage.
  - When the generation changes or the session ends: clear stores, `URL.revokeObjectURL` all blobs, destroy PDF.js documents, and `history.replaceState` to the kiosk home.
  - If no poll has succeeded for **10 s**, the kiosk blanks visitor content behind a `正在重新连接…` overlay.
  - On `pageshow` (bfcache) and on visibility return, it revalidates before rendering.
  - Document and asset endpoints require: active session + current generation + document granted by the current screen. Range requests get the same check.
- **Online status (SD-3):** online if seen within 5 s, stale within 30 s, offline otherwise.

### 4.4 Guided registration (SD-14, SD-15; AR-10, AR-11)

| From | To | Actor | Guard | Side effects |
|---|---|---|---|---|
| — | collecting | employee | active session; no open registration in the session | present `info_request` |
| collecting | under_review | kiosk | response to the current `info_request` | submission vN stored |
| under_review | correction_requested | employee | note required | present `info_request` prefilled with vN plus the note |
| correction_requested | under_review | kiosk | response | submission vN+1 |
| under_review | awaiting_confirmation | employee | — | present `confirmation` showing the approved vN |
| awaiting_confirmation | confirmed | kiosk | explicit confirm | — |
| awaiting_confirmation | correction_requested | kiosk or employee | visitor says "需要修改", or employee | — |
| confirmed | agreement_prepared | employee | — | render the agreement from vN → `reviewed_pdf` + SHA-256 (§3 rendering) |
| agreement_prepared | document_review | employee | — | present `document` (granted) |
| document_review | awaiting_signature | kiosk | "我已阅读" after reaching the last page | present `signature` bound to `{document public_id, sha256}` |
| awaiting_signature | signed | kiosk | document current and `prepared`; posted SHA-256 = stored; intent checked; unique signature | store signature; compose the signed derivative (below); present `completion` |
| signed | completed | employee | — | — |
| signed | correction_requested | employee | material change (reason) | document → `signed_superseded`; the previous signed artifacts stay listed |
| any non-terminal | cancelled | employee/admin | reason | present `welcome` at session end |

- Manual screens may be presented at any time. They don't change `registration.state`. Returning to the guided step re-presents the screen implied by the state.
- **Signature evidence:** the exact `reviewed_pdf` bytes (unchanged) plus the signature record and image plus the certificate JSON (document version, reviewed SHA-256, signed_at, workstation, session, intent text).
- **Signed derivative** ("signed PDF", SD-14 step 9): the reviewed pages imported **unchanged** plus an appended certificate page showing the signature image and certificate fields.
  - The composition tool is qualified in M1, in order: setasign/FPDI (free parser) against Chrome's output; then pinned `qpdf` or `pdfcpu` binaries per OS.
  - A re-render fallback needs explicit root approval and documentation.
- **Employee cannot sign (SD-22):**
  - Signature routes exist only under the kiosk middleware, and the console bundle contains no signature component.
  - Test: an employee session gets 403 or 404 on every kiosk mutation.
  - During `awaiting_signature` the console banner reads `访客签名中` / `Visitor is signing.` (SD-23, D-026).

### 4.5 External apps (SD-8, SD-17–19; AR-12)
- **`iframe` mode:**
  - The kiosk renders `<iframe sandbox="allow-forms allow-scripts allow-same-origin">`, with no top-navigation and no popups, inside the kiosk shell with a `返回服务台` request button.
  - Polling continues in the parent page, so the employee can switch screens at any time.
  - `frame-src` lists only configured origins.
- Under CONTRACTS v1.5, legacy `top_level` rows are converted to blocked iframe entries with their notes preserved. An administrator verifies framing before reactivation.
- Completion is a manual mark by the employee (SD-19). No DOM access, API or auto-submit.
- **Seeds:**
  - **(a)** `chmeetings-test`, with the owner's URL and status `blocked` ("requires sign-in; awaiting public link"). The owner can activate it from the admin UI once a public link exists.
  - **(b)** `mock-form`, a fictional local "外部表单演示" page served from a separate path, so the demo still shows the mechanism.

### 4.6 Console
- Workstation picker with status; start/end session; reset kiosk.
- Manual screen palette and a guided-workflow panel driven by state.
- **Kiosk mirror:** the same kiosk screen components rendered read-only from the polled state plus the draft.
- Response/review panel, session timeline, history (employee: own sessions; admin: all).

## 5. Check Collect (`apps/check-collect`)

### 5.1 Roles (AR-13)
The POC has a single collection location. Per-location staff grants are out of scope and documented as a production requirement.

| Capability | collector | secretary | admin |
|---|---|---|---|
| Review, quick entry, custody, verification, per-record purpose | ✔ | — | ✔ |
| Batches: create / add / move / prepare / reopen / submit | ✔ | — | ✔ |
| See batches | open, prepared, submitted | **submitted only** | all |
| Files and exports | checks not yet in a submitted batch; prepared/submitted batch artifacts | submitted batch artifacts and their records' files | all |
| Post-handover amendment | — | — | ✔ (reason) |
| Users, categories, locations, diagnostics | — | — | ✔ |

Every file (image, signature, report, export) is authorized **through its parent**: a check image via the check; a report via the batch revision. A secretary request for a check image succeeds only if the check is in a submitted batch's manifest.

### 5.2 Data model
- `locations`(public_id, name, slug(10 random chars), active, front_required, back_required)
- `purpose_categories`(name_zh, name_en, active, sort)
- `checks`:
  - identity: public_id, location_id, source[member|staff], created_by_user_id;
  - **status** (§5.4), **custody**[not_received|received|returned_to_member], **verification**[unverified|verified|discrepancy] + verification_note;
  - check data: member_name, payer_name, contact, check_number, check_number_sort, check_date, amount_cents;
  - purpose and notes: purpose_category_id, custom_purpose, notes, staff_notes;
  - links: batch_id (nullable FK, indexed), replaces_check_id (**unique**, nullable), possible_duplicate_of_id, duplicate_dismissed_by;
  - current state: current_version, current_evidence_id;
  - timestamps: submitted_at, accepted_at/by; revision.
- `check_versions`(check_id, version, data JSON (material + non-material fields), status[pending|current|superseded], created_by_type/id, created_at): corrections are **staged** as `pending` and promoted atomically (AR-03).
- `check_images`(check_id, side, path, sha256, mime, width, height, bytes, status[current|superseded|pending], uploaded_by_type/id, created_at)
- `evidence`(check_id, version, type[member_ack|staff_attestation], review_digest, payload JSON, signature_path, signature_sha256, intent_text, signed_at, attested_by, superseded_at, superseded_reason)
- `member_grants`(check_id, kind[draft|receipt|correction], token_hash, expires_at, redeemed_at, revoked_at)
- `batches`(public_id, code, title, report_heading, notes, location_id, status[open|prepared|submitted], revision, report_revision, prepared_at, submitted_at, submitted_by, submitted_report_revision)
- `batch_reports`(batch_id, report_revision, kind[original|amended], manifest JSON, manifest_sha256, pdf_path, pdf_sha256, generated_at, invalidated_at, invalidation_reason)
- `batch_amendments`(batch_id, check_public_id, field, before, after, reason, by, at): append-only
- `idempotency_keys`, `audit_events` (§3)

### 5.3 Member flow (CC-3–6, CC-10, CC-14–15, CC-23; AR-03, AR-07, AR-14)
- `GET /s/{slug}`: a public, create-only landing page. It reveals no records.
- **Start:** `POST /s/{slug}/drafts` creates a check (`draft`) and a `draft` grant (token in an HttpOnly, SameSite=Strict cookie `tds_cc_member`, path `/s/`, 24 h).
  - Limits: 10 drafts per IP per hour; 200 per location per day.
- **Photos:** `POST /s/drafts/{id}/images/{side}`.
  - Client: Compressor.js produces a JPEG ≤ 2400 px long side.
  - Server limits: ≤ 8 MB; content-sniffed JPEG/PNG/WebP; `getimagesize()` before decode with ≤ 24 MP and a shorter side ≥ 900 px; ≤ 6 uploads per side per draft.
  - Processing: decoded with GD, auto-oriented, EXIF stripped, re-encoded as JPEG at q85. Stored as `pending`, then made `current` (superseding the previous one) only after successful normalization.
  - HEIC or anything undecodable → `E-IMG-FORMAT` with the instruction `请改用"拍照"或在相册中选择 JPG 照片`.
- **Review:** `POST /s/drafts/{id}/review` returns the server-rendered review (display strings including the purpose label in both languages, formatted amount, image hashes) and a **`review_digest`** = SHA-256 of that canonical JSON.
- **Submit:** `POST /s/drafts/{id}/submit` (Idempotency-Key) sends `{review_digest, signature_png, intent: true}`.
  - The server recomputes the digest from current data. A mismatch → 409 "内容已变化，请重新核对".
  - It writes the `member_ack` evidence (payload = canonical review, signature, signed_at) and status `submitted`, computes the duplicate flag, and converts the grant to `receipt` (24 h, read-only receipt).
- **Receipt page:** `已提交，请将支票原件投入收集箱。收集员核对后才算完成登记。` plus a reference code. No acceptance language (CC-4).
- **Correction or re-acknowledgment link:**
  - The collector creates a `correction` grant and shows a QR or link `…/s/c/{token}`.
  - Redemption is one-time and atomic. It sets the scoped cookie, then 303-redirects to a token-free URL, revoking earlier grants for that check.
  - The member edits a **pending** version, reviews (new digest) and signs. The pending version and new evidence are promoted together, and the old evidence is marked superseded.
- **Staff-assisted (CC-5):** quick entry (§5.7) with `staff_attestation` evidence, or the member uses their own phone via a correction/re-ack QR. There is no shared-device member mode.
- **Expiry:** drafts and unredeemed grants expire after 24 h. Expired drafts and their files are purged lazily on new draft creation and by `Reset-DemoData`.

### 5.4 Check lifecycle (CC-12–16; AR-02)
**Actor:** C = collector/admin, M = member via grant. **Material fields:** member_name, payer_name, check_number, check_date, amount_cents, purpose.

| From | To | Actor | Guard | Side effects |
|---|---|---|---|---|
| draft | submitted | M | §5.3 submit | evidence v1 |
| (new) | submitted | C quick entry | required fields; `staff_attestation` | source=staff |
| submitted | on_hold | C | reason | — |
| submitted, on_hold | correction_required | C | reason plus the fields at issue | optionally issue a correction grant |
| correction_required | submitted | M (grant) or C | pending version + new evidence (`member_ack` for member-signed material changes; `staff_attestation` otherwise) | promote version; supersede old evidence; material change → verification=unverified |
| submitted, on_hold, correction_required | replacement_required | C | reason | — |
| replacement_required | (successor) | C or M | at most one successor (`replaces_check_id` unique) | successor starts as `draft` or `submitted` with its own evidence |
| submitted, on_hold | accepted | C | custody=received ∧ verification=verified ∧ current evidence valid ∧ duplicate flag resolved | accepted_at/by |
| accepted | on_hold | C | batch null or batch open | **detach from the open batch atomically** |
| submitted, on_hold, correction_required, replacement_required | returned | C | custody must be received; the same action sets custody=returned_to_member | — |
| draft, submitted, on_hold, correction_required | cancelled (作废) | C | reason; custody ≠ received (never arrived, or a duplicate submission) | — |

- **Custody:** not_received → received → returned_to_member (C only).
- **Verification:** requires custody=received. unverified → verified or discrepancy(note); discrepancy → verified after correction. A material change resets it to unverified.
- **Quick entry** may combine create + received + verified + accepted in one audited action when every guard holds. A documented override applies only to non-critical warnings (blur, duplicate flag with reason). It never bypasses money, required-field or evidence rules (CC-16).
- **Members cannot change a check after verification** unless a collector issues a correction grant.
- `cancelled` is an added terminal status (allowed by CC-12: "names may be refined"). It covers duplicate or never-arrived digital records.

### 5.5 Batches and immutability (CC-19–21; AR-01, AR-04, AR-05)
- **Membership:** `checks.batch_id` is a single nullable FK, so a check is structurally in at most one batch.
  - **Add:** the check is accepted, custody=received, verification=verified, `batch_id IS NULL`, and the target batch is open.
  - **Move:** both source and target batches are open.
  - **Remove:** the batch is open.
  - All of these are conditional updates; changing membership bumps the batch revision.
- **Prepare** (open → prepared, C):
  - Requires a non-empty batch.
  - Builds the **manifest** (§5.6) and renders the PDF from it (§3 rendering).
  - The commit records `batch_reports(report_revision = n, kind = original)` and freezes membership and member-check edits.
- **Reopen** (prepared → open, C): requires a reason. Report n is invalidated, and the next prepare creates report n+1.
- **Submit** (prepared → submitted, C):
  - The confirmation checkbox reads `我已将支票原件及签名报表移交总秘书处`.
  - The collector **selects the revision number printed on the signed paper**, which must equal the current valid report revision.
  - The live recomputed manifest hash must equal the stored `manifest_sha256`.
  - It records `submitted_report_revision`.
- **Immutability after submit:**
  - Policy denial, plus model guards that throw on update/delete.
  - **SQLite triggers** abort UPDATE and DELETE on `checks`, `check_versions`, `check_images`, `evidence`, `batch_reports` and `batches`, for rows belonging to a submitted batch.
  - The only allowed changes are on `batches`: none in the POC, since secretary receipt is deferred.
  - FKs use `ON DELETE RESTRICT`.
  - Tests run against **file-backed SQLite after `migrate:fresh`**, using direct `DB::statement` UPDATE/DELETE attempts.
- **Amendment** (admin, reason, after submit):
  - Append `batch_amendments` rows; the original rows are never edited.
  - A new `batch_reports(kind = amended, report_revision = n+1)` is derived from the submitted manifest plus the amendment deltas. Its PDF is marked `更正版` and lists the amendments.
  - The secretary sees every revision and defaults to the latest.

### 5.6 Manifest and exports (CC-22, CC-24, T-5; AR-04, AR-13)
- **Manifest:** canonical JSON (keys sorted, UTF-8, no insignificant whitespace, integers only) containing:
  - batch {public_id, code, title, report_heading, notes, location, report_revision, kind};
  - rows, ordered by `check_number_sort` then public_id, each with {seq, check public_id, member_name, payer_name, check_number, check_date, amount_cents, purpose_label_zh, purpose_label_en, custom_purpose, evidence {type, id, review_digest, signature_sha256}, images [{side, sha256}]};
  - totals {count, amount_cents, date_from, date_to};
  - amendments (for the amended kind).
- `manifest_sha256` is printed on the PDF ("清单校验码"). The PDF's own hash is shown in the UI and the archive manifest.
- **Everything the secretary sees and downloads is derived from the selected report's manifest:** record lists, XLSX, archive. Images and signatures are served by hash from the manifest, so later changes can't make views diverge from the paper.
- **XLSX:** generated from the manifest. Columns are explicitly typed; every user string uses `setCellValueExplicit(TYPE_STRING)`. Totals row and metadata sheet; no images.
- **Archive ZIP:** `report.pdf`, `records.xlsx`, `manifest.json`, `images/…`, `signatures/…`, and `files.sha256`.
  - It is built in private temp storage and deleted after streaming or on failure.
  - **Encryption is explicit:** the download dialog offers `加密归档（AES-256，需 7-Zip 打开）` (default) or `未加密归档`. Both are authorized and audited. There is no silent fallback.
  - AES support is probed in M1 on both runtimes. If it's missing, the encrypted option is disabled and diagnostics flag it.
- **Tests** recompute totals and counts from the manifest and compare them with PDF text extraction, XLSX cells and archive contents.

### 5.7 Collector UI (CC-16–18)
- **Workspace:** a filter rail (status, custody, verification, purpose, date, amount, batch); the table defaults to sorting by `check_number_sort`; search covers member and payer.
- **Drawer:** images (zoom), evidence, history and actions. Keyboard shortcuts follow the design system.
- **Dashboard counters:** submitted but not received; received but not verified; discrepancies; possible duplicates; staff-registered "physical without digital".
- **Matching mode:** a stack-ordered list. `Space` marks received; `V` marks verified; `D` marks a discrepancy (note).
- **Quick entry:** a persistent dense form for repeated entry (§5.4).
- **Batches:** list and detail.

### 5.8 Secretary UI (CC-22)
- A list of submitted batches with search and filters.
- Batch detail driven by the selected report revision's manifest: summary, records, image viewer, evidence, revisions, downloads.

## 6. PDF rendering (both apps)
- spatie/laravel-pdf with the Chrome driver.
  - Windows: installed Chrome.
  - WSL/CI: Playwright `chromium_headless_shell`.
- Bundled fonts: Noto Sans CJK SC Regular **and** Bold. Print CSS: repeated `thead`, page X/Y, a `演示数据 · SAMPLE` watermark when `APP_DEMO=true`.
- Rendering follows the §3 rendering contract. The UI shows progress (the Windows spike measured about 10 s).
- **M1 qualification:**
  - Chinese text extraction, multi-page, Bold, and page imports for the signed derivative (§4.4) — on both OSes.
  - Concurrent writes during rendering → no `SQLITE_BUSY` surfaced to users.

## 7. Demo operations (DEMO-3–5; AR-18)
- `Install-Runtime.ps1` (no admin):
  - Downloads the pinned FrankenPHP and Composer and verifies SHA-256.
  - Builds both apps (`composer install --no-dev`, `npm ci && npm run build`).
  - Creates per-app data directories under `%LOCALAPPDATA%\TempleDigitalServices\data\<app>\`, each with a `.tds-demo-data` marker file.
  - Writes `.env` with distinct cookie names and keys.
  - With `-SiteCA`, imports the shared site root and private key from the owner's encrypted backup into the private Caddy authority directory and trusts the root in the demo operator's Windows account. `-ReplaceSiteCA` removes the previous site root from that account by thumbprint.
- `Start-Demo.ps1`:
  - **Preflight:** runtime present; ports free; ≥ 3 GB free RAM (warn) / ≥ 5 GB with the kiosk VM; Chrome present.
  - Detects the Wi-Fi and Default Switch adapters and their current IPv4/prefix, then binds listeners to loopback plus those IPs only.
  - Checks firewall rules scoped to the **detected** subnets (prints the elevated `-ConfigureFirewall` command if they're missing).
  - Starts both apps hidden with PID and log files, and polls `/up`.
  - Opens the localhost-only **Demo Launcher** (interface URLs, demo accounts, member QR, kiosk pairing code).
  - With a site CA, checks the leaf certificate names against the site constraints, issues a short-lived server certificate and prepares the bilingual `/device-setup/` page and public DER certificate at `/device-setup/site-ca.crt`. Caddy serves both with `no-store` over Service Desk HTTP and HTTPS. The console receives the setup URL and root fingerprint from the runtime environment.
- `Reset-DemoData.ps1`:
  - Stops the app processes first.
  - Resolves each data path and refuses unless it is under `%LOCALAPPDATA%\TempleDigitalServices\data\` **and** contains the marker.
  - Wipes and reseeds (`DemoSeeder`) and regenerates the fictional check images (`SAMPLE · VOID · 演示` overprint, fictional bank, zeroed MICR).
- `Stop-Demo.ps1` stops the processes it owns (PID-file verified).
- `Run-AcceptanceTests.ps1` runs Pest + Playwright against disposable data directories.
- **Integration WSL profile** (`memory=7GB`) is applied before kiosk-VM sessions (D-009 procedure). Browser-heavy suites run serially.
- **Tested edge cases:** paths with spaces and CJK characters, LF/CRLF handling of `.sh` and `.ps1`, Windows file-handle locks during reset.

## 8. Kiosk runtime (SD-25, SD-27, SD-28, KI-2, KI-10–KI-13, T-3)

- The Hyper-V reference guest uses Gen2 Secure Boot, 2 vCPU, 2 GiB RAM and Xubuntu 24.04. The same guest renderer supports the physical installer.
- `provision.sh` installs Chromium kiosk policy, the demo CA and a locked Xfce/Xorg session with LightDM autologin. Chromium can load the configured HTTPS destinations and one local connecting page.
- UFW denies incoming traffic. The `lan` profile allows local-subnet mDNS replies. Hostwatch proves the discovered Service Desk endpoint over trusted HTTPS before updating the managed host mapping. Provisioning disables the distribution and snap printing services to close their TCP listener.
- The guest checks the Service Desk `/up` endpoint and shows the bilingual connecting screen during a sustained outage. It returns to Service Desk automatically within 30 seconds of recovery. See [kiosk-install §11](contracts/kiosk-install.md#11-amendments-v13-d-026-veyon-retired).
- The Windows USB builder requires a site CA. The hardware LAN first-boot flow confirms the target DNS label after connecting to the network. Moving to a host that shares the site CA changes the kiosk origin and requires a fresh pairing code. `import-settings` verifies the `CIDATA` payload and applies trust and browser settings as one operation with rollback. It updates the system trust anchor, the native probe CA file and Chromium NSS databases. If rollback fails, it keeps the root-only recovery directory and reports its path. See [kiosk-install §12](contracts/kiosk-install.md#12-amendments-v14-d-027-portable-host-trust).
- The home-screen web app uses the same pairing and session protocol. Its service worker is scoped to `/kiosk`. It uses the network for navigation and serves the cached static bilingual connecting screen on a network error or HTTP 502, 503 or 504. The screen polls `/up` with one request in flight and a timeout of at least 10 seconds. It retries two seconds after the request settles and returns to the kiosk after HTTP 200. A visible, paired page requests a screen wake lock and retries within a bound after browser-initiated release. Staff set up devices using `/console/devices` and the public site certificate. See [device setup](../DEVICE_KIOSK_SETUP.md).
- Hyper-V checkpoints preserve the offline base and validated guest. See [VM acceptance](../KIOSK_SETUP.md#pairing-and-acceptance) and [physical setup](../KIOSK_PHYSICAL_SETUP.md).

## 9. Testing and evidence (T-1–T-6; AR-19)
- Static: Pint, Larastan level 6, ESLint, `vue-tsc`.
- **Pest:** transition tables (allowed and denied), the route × role policy matrix including every file route, money and check-number parsing/sorting, idempotency semantics, manifest canonicalization and hashing, report invalidation, immutability triggers (direct SQL), replacement uniqueness, signature binding, review digest mismatch, export typing and formula injection, archive hashes, log redaction, cookie and CSRF configuration.
- **Playwright** (enforced CSP; WSL in development, Windows in acceptance):
  - **Service Desk:** employee + kiosk contexts. Sync under 2 s; reload/bfcache recovery; stale screen 409; draft ordering; full guided flow with a correction loop; signing; derivative download; end session → the old document URL is denied and the kiosk is blank; heartbeat blanking.
  - **Check Collect:** member (iPhone/Pixel viewports, sample images), collector, secretary, unauthorized. The full flow to secretary downloads, with file contents verified; both apps logged in within one browser (AR-08).
  - axe scans; stored screenshots that the root inspects.
- **`ACCEPTANCE_CRITERIA.md`:** a requirement → evidence matrix (test name, document, or owner procedure, marked *unverified* until it has run) covering every MUST, including T-4 device procedures, T-6 dispositions, SEC-5, DOC-2 and DOC-3.
- **CI:** GitHub Actions on the private repo (free tier): lint, Pest and Playwright on pull requests.

## 10. Milestones
1. **M1 — Foundation and risk retirement** (one worker, then review):
   - scaffold both apps; `packages/design`; i18n; roles; registration off;
   - cookie and CSRF isolation; CSP with nonce; audit, redaction and idempotency infrastructure; PDF service; diagnostics; CI; Boost; dev scripts;
   - **risk smokes:** the Windows FrankenPHP packaging prototype (Install/Start for both apps); PDF CJK and Bold; the signed-derivative composition tool; AES ZIP on both runtimes; enforced CSP with PDF.js; both apps in one browser;
   - **contract freeze:** routes, DTO/TS types, migrations ownership per slice.
2. **M2 — Check Collect:** domain (models, transitions, triggers, manifest) → parallel slices: member flow · collector workspace · batches/exports/secretary. **In parallel (root + infra worker, owner-approved host ops):** original kiosk VM and external-form return path (since revised by D-026).
3. **M3 — Service Desk:** core (pairing, sessions, protocol, console and kiosk shells) → parallel slices: guided workflow + documents + signing · external apps + history + mirror.
4. **M4 — Integration:** demo seeders (about 100 checks covering DEMO-2), Windows scripts finalized, acceptance suite on Windows, kiosk VM end to end, document verification.
5. **M5 — Independent reviews** (security, correctness, UX/a11y, docs) and remediation.
6. **M6 — Release:** final acceptance, docs, tag `v0.1.0-demo`.

Concurrency: ≤ 3 heavy WSL workers; M2 and M3 slices are interleaved within that cap.

## 11. Answers to open design questions (review 2.1 "missing decisions")
- **Service Desk authority:** an employee ends their own session. Admins end or take over others' sessions (reason audited). Completed registrations are never reopened; a new registration is started instead (the history links them).
- **Member corrections after verification** go only through a collector-issued correction grant. Material changes reset verification and need new evidence.
- **Post-handover amendment:** an admin approves and records it. It becomes effective when the amended report revision is printed, signed and handed over again (paper process documented). The secretary always sees every revision.
- **Supported:** USD; amounts ≤ $1,000,000; display TZ from the host; iOS Safari 16.4+ (Tailwind 4 baseline), current Android Chrome, current desktop Chrome/Edge, kiosk Chromium snap. Archive extractor: 7-Zip (installed on the host) for AES archives.
- **Retention (POC):**
  - drafts and unredeemed grants: 24 h;
  - receipts: 24 h;
  - kiosk session history and invalidated report revisions: kept (audit) until a demo reset.
  - Production retention is decided by the temple (DOC-2).

## 12. Binding contracts from re-review 2.2 (v0.3; overrides earlier sections)

### 12.1 Transactions and artifacts (RR-01, RR-11, AR-06)
- Every mutating transaction starts with **`BEGIN IMMEDIATE`** (write lock first). A busy timeout can't rescue a deferred read upgraded to a write. This is wrapped in one helper per app (`Tx::write(fn)`) with ≤ 3 bounded retries on `SQLITE_BUSY`. Foreign keys are enabled per connection (`PRAGMA foreign_keys=ON`).
- **Artifact publication order:**
  1. Render to a private temp file.
  2. Hash it.
  3. Move it to its **unique final path** (`…/{public_id}/{sha256}.pdf`).
  4. Write transaction: conditional revision update, plus the artifact reference, the transition, the audit event and the idempotency result, **all in one commit**.
  5. If step 4 fails, delete the final file.
- Orphan files with no DB reference are reaped by the purge routine and by `Reset-DemoData`. Concurrent duplicate requests are serialized by the idempotency row, which is inserted first in its own `BEGIN IMMEDIATE`. The loser waits or replays and never renders.
- **Tests:** a simulated failure between steps 3 and 4 leaves no DB reference. A simulated failure after step 4 leaves a consistent state.

### 12.2 Cookies, CSRF and transport (RR-02, RR-03, RR-04, AR-08, D-010)
- **Staff session cookies** use the `__Host-` prefix (`__Host-tds_sd`, `__Host-tds_cc`): Secure, host-only, Path=/. HTTP pages can't set or overwrite them.
- **Kiosk:** `__Host-tds_sd_kiosk`.
- **Member:** `tds_cc_member` (HttpOnly, SameSite=Strict, Path=/s/, not Secure because it is served over HTTP in the demo).
- **Staff and kiosk CSRF:** the standard Laravel `web` group (session token). The token goes from the Inertia shared prop or meta tag to the `X-CSRF-TOKEN` header. The `XSRF-TOKEN` cookie is disabled. If Inertia 3 requires it, M1 renames it per app and documents how.
- **Member routes (`/s/*`)** use a dedicated `member` middleware group with no session:
  - `Origin` must exactly match a configured allowlist (the CC HTTP origin for the detected IPs plus the HTTPS origin);
  - header `X-TDS-Client: 1` is required;
  - JSON or multipart only;
  - no CORS headers are ever sent.
- **Correction link redemption:**
  - `GET /s/c/{token}` is inert. It renders a page with a "继续" button and has `Referrer-Policy: no-referrer`.
  - `POST /s/c/redeem` (body carries the token; member middleware) atomically redeems it, sets the cookie and returns a redirect to the token-free URL.
  - Access logs record **route templates**, not raw paths.
- **Receipt replay:** an idempotent replay of a successful submit is authorized by a `receipt` grant from the same lineage (same check, a grant derived from the submitting grant) and returns only the receipt view.
- HTTP member mode is declared a **fictional-data demo mode** in `KNOWN_LIMITATIONS`/`PRODUCTION_READINESS`.

### 12.3 Check Collect data rules (RR-05, RR-06, RR-07, AR-01–05)
- **Photos are version-scoped:** `check_images.check_version`.
  - Images uploaded during a correction attach to the pending version and become current **only when the version and its evidence are promoted together**.
  - Required sides come from `locations.front_required/back_required`, snapshotted on the check at creation.
- **Replacement:**
  - The collector sets `replacement_required`. The successor is created by quick entry (staff), or by the member through a `replacement` grant (QR), which starts a fresh draft linked through `replaces_check_id`.
  - The predecessor must end as `returned` (custody returned_to_member) or `cancelled` (never received) before the successor can be **accepted**.
- **Duplicate flag:** same location, check_number, amount_cents and check_date, among checks that are not `cancelled`. It is advisory, and dismissal records a reason.
- **Verification changes on a batched check:** allowed only while its batch is open, and they detach it from the batch (like hold).
- **Batch moves** bump the revision of **both** batches.
- **Prepare freezes display data into the manifest:**
  - purpose labels (zh/en), custom purpose, notes;
  - evidence id + type + review_digest + `payload` (the canonical acknowledgment text);
  - image and signature slot hashes.
  - Category renames after prepare don't affect the manifest. Submit compares the stored manifest hash only and **does not recompute from live labels**. Live-row integrity is guaranteed by the freeze and triggers.
- **Handover metadata** is appended at submit as an immutable `batch_handovers` row: report_revision, submitted_by, submitted_at, the confirmation text, the collector's selected revision.
- **File authorization for the secretary** is by (report revision, manifest row, slot, sha256). The file is served only if that hash appears in the requested revision's manifest.
- **Triggers use old and new ownership:**
  - BEFORE UPDATE/DELETE on `checks`, `check_versions`, `check_images`, `evidence`, `batches` and `batch_reports` aborts when the **old** row belongs to a submitted batch.
  - BEFORE INSERT/UPDATE on `checks.batch_id`, `check_images`, `check_versions` and `evidence` aborts when the **new** row would attach to a submitted batch.
  - `batch_amendments` and `batch_handovers` are insert-only.
- **Amendments are append-only.** An `amended` report revision is **published** but becomes the secretary's default only after an explicit `batch_handovers` row for that revision (paper re-signed and handed over). Before that it is listed as "待移交的更正版".
- **Purge order** for expired drafts: idempotency keys → member_grants → images (files) → evidence → versions → check (evidence references versions; corrected by CONTRACTS R11). Only `draft` checks are purged.
- **Demo reset** recreates the stopped app's SQLite file and storage directory. It never deletes rows, so the audit triggers are unaffected.

### 12.4 Service Desk protocol rules (RR-08, RR-09, RR-10)
- **Pairing:**
  - `workstation_pairings`(workstation_id, code_hash, expires_at, consumed_at). `POST /kiosk/pair` consumes the code in one `BEGIN IMMEDIATE` transaction (`UPDATE … WHERE consumed_at IS NULL AND expires_at > now`), generates the device token, stores its hash on the workstation (rotating any previous one) and sets the cookie.
  - Device-token resolution uses a constant-time compare of the SHA-256 hash.
- **Welcome ETag:** `W/"{workstation_id}.{generation}.0"`. A session end increments `session_generation`, so every client sees a new ETag. Kiosk state and asset responses send `Cache-Control: no-store`.
- **Drafts:** after a reload the kiosk fetches `draft_seq` with the snapshot and continues from `draft_seq + 1`. Responses and draft writes for any non-current `screen_id` get 409 and are discarded client-side.
- **Manual interruption of guided steps:**
  - Presenting a manual screen while the registration is in a kiosk-action state (`collecting`, `awaiting_confirmation`, `document_review`, `awaiting_signature`) sets `registration.paused = true`.
  - **Resume** re-presents the state's screen with a **fresh `screen_id`**.
  - Signatures are accepted only from a `signature` screen whose `origin = guided` and whose payload matches the current document. Manual signature screens are not part of the POC.
- **Confirmation refusal** ("需要修改") moves to `correction_requested` and presents `info_request` prefilled with vN.
- **Successor link:** `registrations.previous_registration_id` (nullable) when an admin starts a new registration for the same visitor after `completed`.
- **External apps:**
  - Launch is single-use per `screen_id`. After a kiosk browser restart the kiosk shows the screen's return-pending state.
  - The mock external form is served from a **separate origin** (its own FrankenPHP site block on a distinct port, e.g. `:8112`) so the iframe sandbox gives real isolation.
- **Signed derivative acceptance rule:** each imported page, rasterized at 100 dpi, must be pixel-identical (or under 0.1% differing pixels, to allow for anti-aliasing) to the same page of the reviewed PDF. Extracted text must be identical. The certificate page is appended last.

### 12.5 Runtime and operations (RR-12)
- **Each FrankenPHP instance:**
  - Caddy `admin off` (or a distinct loopback admin port).
  - `auto_https disable_redirects`.
  - Explicit `bind` per site to loopback plus detected IPs.
  - Each runtime shares its Caddy storage across its apps. On D-027 hosts the imported site CA is the root in that storage, with the default location at `%LOCALAPPDATA%\TempleDigitalServices\caddy`. Service Desk issues a leaf valid for up to seven days at each start.
  - **Classic (non-worker) mode** for the POC.
- **M1 Windows smoke:** both apps running together, health checks over trusted HTTPS, data paths with spaces and CJK characters, PDF rendering with a 60 s timeout, page-equivalence checks.
- **WSL integration profile (7 GB)** applies only if the owner approves Q2(v).

### 12.6 Scope cuts adopted (re-review cut list)
- **Archive:** one authorized, audited ZIP (private temp storage, streamed, deleted after). AES encryption is deferred (no format chooser, no 7-Zip dependency). The ZIP is protected by authorization and audit (CC-22/24). Portable encryption is listed in `PRODUCTION_READINESS`.
- **Matching:** stays in the collector table and drawer. The separate matching mode is dropped. Keyboard shortcuts stay as in the design system.
- **Demo Launcher:** `Start-Demo.ps1` prints the URLs and writes a static `demo-launcher.html` (URLs, accounts, member QR as SVG, pairing instructions) to `%LOCALAPPDATA%`, then opens it. It is not a route in either app.

### 12.7 Contract freeze (M1 deliverable, reviewed before parallel slices)
`docs/project/CONTRACTS.md` lists:
- every route (method, path, middleware group, policy, request/response DTO);
- every migration with its owning slice;
- trigger SQL;
- the canonical JSON algorithm with test vectors;
- the idempotency scopes;
- the TS types shared by console, kiosk and mirror.

Slices may not change frozen contracts without root approval.
