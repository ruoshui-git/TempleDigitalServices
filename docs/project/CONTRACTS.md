# CONTRACTS v1.8 — FROZEN (root sign-off 2026-12-01; v1.1 D-015, v1.2 D-016, v1.3 D-018/D-020, v1.4 D-021, v1.5 D-026, v1.6 D-027, v1.6.1 D-028, v1.7 D-029, v1.8 D-030)

Implementation contract for M2 Check Collect (CC) and M3 Service Desk (SD). Architecture v0.3 §12 governs earlier architecture sections. The root resolutions and accepted CR decisions are incorporated below. Changes after sign-off require root approval.

## 1. Conventions

- Public record IDs are uppercase ULIDs. Validate the alphabet and overflow at the boundary; the SQL length checks are a storage backstop. Internal integer IDs and paths are private. Wire timestamps and SQL domain timestamps are UTC `YYYY-MM-DD HH:mm:ss`. Dates are Gregorian `YYYY-MM-DD`. IDs, hashes, timestamps, counts and stored integers are locale independent. UI dates use `APP_DISPLAY_TZ`, and user-facing labels and messages use i18n (`zh-CN` by default, `en`).
- Strict DTO parsing rejects unknown keys, duplicate JSON keys, invalid UTF-8 and incorrect discriminators. Output includes nullable keys as `null`. Optional PATCH keys mean unchanged. A new aggregate starts at revision 1; compare supplied revisions under the write lock, increment changed aggregates exactly once, and write history atomically. For excluded ownership or capability, resolve authorization before reporting staleness.
- Page queries use `page=1`, `per_page=25` (1–100), `sort=field|-field`, `filter[key]=value`. Reject unknown keys, append ascending public ID as a tie-break except where a sequence is unique, and return the typed page envelope. Boolean filters use `true` or `false`.
- Private files and artifacts authorize the parent and exact slot before opening the file, including for Range and conditional requests. Responses use `Cache-Control: private, no-store` and attachment for downloads; dedicated kiosk/member view endpoints may display inline. Reject unsatisfiable ranges with 416 after authorization. Logs use route templates and sanitized error IDs. Domain records may hold reasons; AuditLogger receives only allowlisted changes and a fixed reason code. Keep free-form reasons in their authorized domain data, never operational logs.
- All app databases use WAL, `busy_timeout=5000`, `foreign_keys=ON`, `recursive_triggers=ON` on every connection. `Tx::write` starts `BEGIN IMMEDIATE` with up to three bounded retry attempts after a busy failure. A write callback may rerun, so it contains database work plus after-commit hooks, with rendering and file IO outside the transaction.

| Group | Middleware |
|---|---|
| H | Health only, no diagnostics or data. |
| G | HTTPS, Laravel web and guest middleware where applicable; Fortify throttles login. |
| W | HTTPS verified staff web plus route policy. M1 account routes retain their existing auth/verification rules. |
| K | HTTPS Laravel web plus kiosk device policy where specified. Pairing is pre-device. Staff/kiosk writes use `X-CSRF-TOKEN` from the app meta/prop and no shared XSRF cookie. Staff session cookies are `__Host-tds_sd` and `__Host-tds_cc`; kiosk cookie is `__Host-tds_sd_kiosk`. |
| MR | Session-less CC member read. HTTPS or fictional demo HTTP on the member listener. No CORS, no-referrer, no-store. |
| MW | MR plus exact configured Origin, `X-TDS-Client: 1`, allowed content type (JSON or multipart as listed), rate limits. Uses only the `tds_cc_member` HttpOnly, host-only, SameSite=Strict, Path=/s/ cookie (non-Secure in HTTP demo). |
| X | Static fictional mock origin on demo port 8112; no shared session, no kiosk data. |

## 2. Errors and response modes

`J` is JSON (`Accept: application/json`), `P` is an Inertia GET (member and kiosk shells are Blade), `R` is 303 with Location, and `F` is a private file/HTML export. Default successes are 200, with 201 for creations and 204 for no-body success. JSON domain errors have `{"error":{"code":"E-…","message":"<localized>","fields":{…}?,"snapshot":{…}?}}`. Form validation uses Laravel `{message, errors}` at 422 for JSON requests. Inertia submissions use Laravel's validation error bag on redirect back and localized flash on success/domain rejection; a JSON client submitting the same form receives the standard 422 on validation. Page failures render the appropriate status. Domain API actions explicitly use J, even when triggered from an Inertia page. File error status is selected before any headers/body of the file. JSON writes use the standard validation envelope for missing or invalid Idempotency-Key.

All rows inherit authentication, capability, scope, rate, CSRF and operational errors as applicable. Route-specific entries omit the `E-` prefix in the tables.

| Code | HTTP | Meaning | Retry |
|---|---:|---|---|
| E-AUTH | 401 | Missing, expired or revoked staff/device credential. | After authentication or pairing |
| E-SCOPE | 404 | Missing/out-of-scope resource, wrong-kind/invalid member grant, or ungranted file. | No |
| E-CAPABILITY | 403 | Staff may know the resource but lacks the requested capability. | No |
| E-ORIGIN | 403 | Member origin or client header denied. | No |
| E-CSRF | 419 | Web CSRF check failed. | After refreshing the token |
| E-VALIDATION | 422 | Standard Laravel validation shape; code is used in diagnostics only for this shape. | After correcting fields |
| E-RATE | 429 | Rate limit. | After Retry-After |
| E-STALE-REVISION | 409 | A supplied revision or workstation generation differs. | Reconcile snapshot |
| E-STALE-SCREEN | 409 | Screen is different, idle, already answered or the action is no longer available on that screen. | Reconcile own kiosk state |
| E-DRAFT-SEQ | 409 | Draft sequence did not increase. | Continue above current draft_seq |
| E-TRANSITION | 409 | Workflow guard denies the action (including occupied workstation or terminal record). | Reconcile state before a new action |
| E-REVIEW-STALE | 409 | Check acknowledgment digest changed or reviewed document identity/hash differs. | Review again |
| E-IMG-SIZE | 413 | Upload exceeds 8 MiB/image or the route body limit. | Rescale |
| E-IMG-FORMAT | 415 | Unsupported/undecodable photo (including HEIC). | Use JPEG or take a new photo |
| E-IMG-RESOLUTION | 422 | Short side below 900 pixels or decoded pixel count exceeds 24 MP. | Replace file |
| E-IMG-LIMIT | 429 | Six successful uploads on this version/side. | No on this version |
| E-ATTACHMENT-REQUIRED | 422 | Required photo slot missing. | Upload slot |
| E-SIGNATURE | 422 | Invalid, empty or oversized decoded signature PNG within the request limit. | Redraw |
| E-MEDIA | 415 | Request content type not accepted. | Correct request |
| E-RANGE | 416 | Unsatisfiable range on authorized file. | Correct request |
| E-DUPLICATE | 409 | Acceptance needs duplicate resolution. | Resolve duplicate |
| E-SUCCESSOR | 409 | Live successor exists or predecessor is not closed for acceptance. | Reconcile state |
| E-BATCH-FROZEN | 409 | Prepared or submitted ownership forbids mutation. | Reopen if prepared and authorized |
| E-REPORT-REVISION | 409 | Selected paper revision invalid, amendment base/before stale, or handover would regress. | Select/review latest authorized revision |
| E-IDEMP-PENDING | 409 | Matching live lease, or this attempt lost its fence. | Retry-After: 1, at most 10 retries |
| E-IDEMP-MISMATCH | 422 | Key in the exact scope was used for different validated input. | Use original input or new key for a new operation |
| E-PAIR-CODE | 422 | Pairing code invalid, expired or consumed. | Obtain a new code |
| E-EXTERNAL-BLOCKED | 409 | External app inactive or origin/config not eligible. | After configuration is corrected |
| E-BUSY | 503 | DB write contention exhausted retries. | Retry-After: 1 |
| E-SQL, E-PDO, E-FILESYSTEM, E-ZIP, E-UNEXPECTED | 500 | M1 diagnostic codes for sanitized operational failures; wire generic E-UNEXPECTED with no internal details. | On transient failure with original key |

## 3. Routes

DTO names link semantically to [contracts.ts](contracts/contracts.ts). C/S/A/E denote collector/secretary/admin/employee. On a two-method row the request and response are ordered by method. A dash denotes no body, scope or additional error. Every J route returns its named DTO directly.

### Both apps

| Method and path | Group / actor | Request → response |
|---|---|---|
| GET /up | H | — → status only |
| GET / | G, public | — → P entry |
| GET, POST /login | G | — / email, password, remember → P login / R dashboard with rotated session |
| POST /logout | Staff web | — → R entry, session invalidated |
| GET /dashboard | W | — → P dashboard |
| POST /locale | Web (guest/staff) | locale → R back and per-app cookie |
| GET /email/verify | Staff web | — → P verification prompt |
| GET /email/verify/{id}/{hash} | Staff web, signed/throttled | public staff ULID and signed parameters → R dashboard |
| POST /email/verification-notification | Staff web, throttled | — → R back |
| GET, POST /user/confirm-password | Staff web | — / password → P confirmation / R intended route |
| GET /user/confirmed-password-status | Staff web | — → J confirmed boolean in Fortify envelope |
| GET /settings | Staff web | — → redirect to profile |
| GET, PATCH /settings/profile | Staff web, own account | — / name, email → P / R |
| DELETE /settings/profile | W, own account | password → R entry on successful deletion under FK policies |
| GET /settings/security | W, password confirmed | — → P password settings |
| GET /settings/appearance | W | — → P appearance settings |
| PUT /settings/password | W, own account, 6/min | current_password, password, password_confirmation → R back |
| GET /admin/diagnostics | W, A | — → J sanitized diagnostics with [source and test evidence](#diagnostics-evidence-sec-5) |

M1 baseline routes inherit their existing controller payloads, policies and throttles. Account provisioning is through DemoSeeder for fictional fixtures and `php artisan tds:user:create {email} {role}` for staff provisioning, which prints a one-time password. There is no admin user-management route.

#### Diagnostics evidence (SEC-5)

The verified-admin response preserves the original fields and adds `app` (`service-desk` or `check-collect`), `health` (`ok` for a successful diagnostic response), `provenance`, and nullable `test_results`. The response uses `Cache-Control: private, no-store`. Share the JSON body only. `GET /up` remains status-only.

- `provenance` has `source`, `status`, and `commit_sha`. A live Git checkout whose HEAD contains the app entry point reports `git`, `clean` or `dirty`, and the full HEAD SHA. A dirty SHA identifies the base revision. A packaged app without Git metadata uses `TDS_BUILD_SHA` and reports `build_stamp` and `stamped` when its packager supplied a valid full SHA. Set the stamp during packaging and deploy the resulting artifact without source edits. Unavailable Git information or a missing or malformed stamp yields `unknown`, `unknown`, and null. The legacy `version` display label comes from `TDS_BUILD_VERSION` and accepts the project’s release tags and Git abbreviations. The FrankenPHP field exposes only its numeric version.
- `test_results` is either null or an object containing `source: "pest"`, `commit_sha`, `status: "passed" | "failed"`, and integer `tests`, `failures`, `errors`, and `skipped`. Evidence must match both the app and its full source SHA, with provenance status `clean` or `stamped`. The check binds an operator-supplied report to the source revision. The counts cover the PHP suite.

Use a disposable WSL or CI checkout of the target SHA with development dependencies, frontend builds and pinned fonts available. Run the evidence script for each app from the repository root.

```bash
mkdir -p runtime-data
bash tools/dev/diagnostics-evidence.sh service-desk > runtime-data/service-desk-tests.json
bash tools/dev/diagnostics-evidence.sh check-collect > runtime-data/check-collect-tests.json
```

The script checks for a clean source before and after the full Pest suite, uses disposable settings and SQLite, and emits only aggregate JSON. Raw JUnit and runner output stay in a temporary directory and are removed on exit. The JSON adds report-only fields `schema: 1`, `app`, and `exit_code` (0, 1 or 2). A generated report can describe a failed suite. Check the script exit status for report generation and the JSON `exit_code` for Pest. A runner failure without valid counts produces no report.

Copy each completed report to that app’s `storage/app/private/diagnostics-tests.json` (under `LARAVEL_STORAGE_PATH` if set). Install via an atomic rename from a temporary file in the same private directory. Retrieve each JSON response as a verified admin and confirm the app and both SHAs.

### CC member

Register `/s/receipt` and `/s/fix` before `/s/{slug}`; both literals are reserved from location slugs. All credential routes look up the cookie grant first, then compare URL targets. The receipt alias preserves the frozen draft path.

| Method and path | Group / actor or policy | Request → response | Idempotency action | Additional errors |
|---|---|---|---|---|
| GET /s/ | MR, public | — → P M1 demo placeholder | — | — |
| GET /s/receipt | MR, receipt cookie | — → P Receipt | — | SCOPE |
| GET /s/fix | MR, redeemed correction/replacement cookie or rotated successor draft cookie in the same lineage | — → P Fix | — | SCOPE |
| GET /s/{slug} | MR, active location | — → P MemberLanding | — | SCOPE |
| POST /s/{slug}/drafts | MW, active location | — → 201 J MemberDraft + cookie | — | RATE |
| GET /s/drafts/{id} | MR, draft/correction cookie | — → J MemberDraft | — | — |
| PATCH /s/drafts/{id} | MW, draft/correction cookie | MemberEdit → J MemberDraft | — | STALE-REVISION, TRANSITION |
| POST /s/drafts/{id}/images/{side} | MW multipart, draft/correction cookie | ImageUpload → 201 J ImageResult | — | STALE-REVISION, IMG-SIZE, IMG-FORMAT, IMG-RESOLUTION, IMG-LIMIT |
| GET /s/drafts/{id}/images/{side} | MR, draft/correction cookie | — → F image/jpeg | — | RANGE |
| POST /s/drafts/{id}/review | MW, draft/correction cookie | Expected → J Review | — | STALE-REVISION, ATTACHMENT-REQUIRED |
| POST /s/drafts/{id}/submit | MW, submit cookie or exact successful replay credential | MemberSubmit → J Receipt + receipt cookie | member.submit | STALE-REVISION, REVIEW-STALE, ATTACHMENT-REQUIRED, SIGNATURE, IDEMP-PENDING, IDEMP-MISMATCH |
| GET /s/receipts/{id} | MR, matching receipt cookie | — → R /s/receipt | — | SCOPE |
| GET /s/c/{token} | MR, inert | — → P continue button | — | — |
| POST /s/c/redeem | MW, unredeemed link | Redeem → R /s/fix + scoped cookie | — | SCOPE |
| POST /s/replacements/{id}/drafts | MW, redeemed replacement cookie for predecessor | — → 201 J MemberDraft + new check cookie | — | SUCCESSOR, SCOPE |

### CC collector and administration

Staff image multipart carries `image`, decimal `expected_revision` and optional plain-text `reason` (absent maps to null). Quick-entry multipart carries `data` (JSON QuickEntry) plus optional file parts `front` and `back`. Check drawer API is JSON; its parent list/new entry pages are Inertia.

| Method and path | Group / policy | Request → response | Idempotency action | Additional errors |
|---|---|---|---|---|
| GET /collector/checks | W, C/A | check filters → P CheckList | — | — |
| GET /collector/checks/new | W, C/A | — → P {purposes: Purpose[], locations: Location[]} | — | — |
| GET /collector/checks/{id} | W, C/A | history page query → J CheckDetail | — | — |
| POST /collector/checks | W, C/A | QuickEntry or QuickEntryForm → 201 J CheckDetail | — | ATTACHMENT-REQUIRED, IMG-SIZE, IMG-FORMAT, IMG-RESOLUTION, DUPLICATE, SUCCESSOR, TRANSITION |
| PATCH /collector/checks/{id}/purpose | W, C/A | EditCheckPurpose → J CheckDetail | — | STALE-REVISION, BATCH-FROZEN, TRANSITION |
| PATCH /collector/checks/{id}/notes | W, C/A | EditNotes → J CheckDetail | — | STALE-REVISION, BATCH-FROZEN, TRANSITION |
| POST /collector/checks/{id}/images/{side} | W, C/A | StaffImageUpload → J CheckDetail | — | STALE-REVISION, BATCH-FROZEN, TRANSITION, IMG-SIZE, IMG-FORMAT, IMG-RESOLUTION, IMG-LIMIT |
| POST /collector/checks/{id}/custody | W, C/A | CustodyInput → J CheckDetail | — | STALE-REVISION, TRANSITION, BATCH-FROZEN |
| POST /collector/checks/{id}/verification | W, C/A | Expected & VerificationInput → J CheckDetail | — | STALE-REVISION, TRANSITION, BATCH-FROZEN |
| POST /collector/checks/{id}/transition | W, C/A | Expected & StaffCheckAction → J CheckDetail | — | STALE-REVISION, TRANSITION, BATCH-FROZEN, DUPLICATE, SUCCESSOR |
| POST /collector/checks/{id}/versions | W, C/A | VersionWrite → J CheckDetail | — | STALE-REVISION, TRANSITION, BATCH-FROZEN, ATTACHMENT-REQUIRED |
| POST /collector/checks/{id}/grants | W, C/A | IssueGrant → 201 J GrantLink | — | STALE-REVISION, TRANSITION, BATCH-FROZEN |
| POST /collector/checks/{id}/duplicate/dismiss | W, C/A | Expected & Reason → J CheckDetail | — | STALE-REVISION, TRANSITION, BATCH-FROZEN |
| GET /collector/checks/{id}/files/{slot} | W, C/A, check outside submitted batch | query version (required), hash (optional) → F | — | RANGE |
| POST /admin/batches/{id}/amendments | W, A, submitted | AmendmentPublish → 201 J ReportView | batch.amend | REPORT-REVISION, TRANSITION, IDEMP-PENDING, IDEMP-MISMATCH |
| GET, POST /admin/purposes | W, A | page query / PurposeInput → P Page<Purpose> / R back | — | — |
| PATCH /admin/purposes/{id} | W, A | PurposeInput → R back | — | — |
| GET, POST /admin/locations | W, A | page query / LocationInput → P Page<Location> / R back | — | — |
| PATCH /admin/locations/{id} | W, A | LocationInput → R back | — | — |
| GET /admin/audit | W, A | audit filters → P AuditPage | — | — |

### CC batches and report access

| Method and path | Group / policy | Request → response | Idempotency action | Additional errors |
|---|---|---|---|---|
| GET /collector/batches | W, C/A | batch filters → P Page<BatchRow> | — | — |
| POST /collector/batches | W, C/A | BatchInput → 201 J BatchDetail | — | — |
| GET /collector/batches/{id} | W, C/A | — → P BatchDetail | — | — |
| PATCH /collector/batches/{id} | W, C/A | Expected & Omit<BatchInput, 'location_public_id'> → J BatchDetail | — | STALE-REVISION, BATCH-FROZEN |
| POST /collector/batches/{id}/checks | W, C/A | AddCheck → J BatchDetail | — | STALE-REVISION, BATCH-FROZEN, TRANSITION |
| DELETE /collector/batches/{id}/checks/{checkId} | W, C/A | RemoveCheck (JSON) → J BatchDetail | — | STALE-REVISION, BATCH-FROZEN, TRANSITION |
| POST /collector/batches/{id}/checks/{checkId}/move | W, C/A | MoveCheck → J {source: BatchDetail, destination: BatchDetail} | — | STALE-REVISION, BATCH-FROZEN, TRANSITION |
| POST /collector/batches/{id}/prepare | W, C/A | Expected → J BatchPrepared (v1.2) | batch.prepare | STALE-REVISION, TRANSITION, IDEMP-PENDING, IDEMP-MISMATCH |
| POST /collector/batches/{id}/reopen | W, C/A | Expected & Reason → J BatchDetail | — | STALE-REVISION, TRANSITION |
| POST /collector/batches/{id}/submit | W, C/A | InitialSubmit → J ReportView | batch.submit | STALE-REVISION, REPORT-REVISION, TRANSITION, IDEMP-PENDING, IDEMP-MISMATCH |
| POST /collector/batches/{id}/reports/{revision}/handover | W, C only | HandoverInput → 201 J ReportView | batch.handover | REPORT-REVISION, TRANSITION, IDEMP-PENDING, IDEMP-MISMATCH |
| GET /secretary/batches | W, S/A, submitted only | batch filters → P Page<BatchRow> | — | — |
| GET /secretary/batches/{id} | W, S/A, submitted only | optional revision query → P ReportView | — | — |
| GET /batches/{id}/reports/{revision}/print | W, report selection policy | — → F print HTML | — | — |
| GET /batches/{id}/reports/{revision}/pdf | W, report selection policy | — → F PDF | — | RANGE |
| GET /batches/{id}/reports/{revision}/xlsx | W, report selection policy | — → F XLSX | — | — |
| POST /batches/{id}/reports/{revision}/archive | W, report selection policy | empty JSON object → F ZIP | — | — |
| GET /batches/{id}/reports/{revision}/rows/{checkId}/files/{slot}/{sha256} | W, exact authorized manifest tuple | — → F slot file | — | RANGE |

### SD console and workflows

`Owner` means the session's employee. A may read all SD records. A acting in an active session owned by another staff member supplies a nonblank intervention reason, except takeover has its own mandatory reason. Kiosk and staff authentication are separate. Staff capability alone never authorizes K writes.

| Method and path | Group / policy | Request → response | Idempotency action | Additional errors |
|---|---|---|---|---|
| GET /console | W, E/A | optional workstation public_id query → P ConsolePage | — | — |
| GET /console/workstations | W, E/A | — → J Workstation[] | — | — |
| POST /console/workstations | W, A | WorkstationCreate → 201 J Workstation | — | — |
| POST /console/workstations/{id}/pairings | W, A | — → 201 J Pairing | — | — |
| DELETE /console/workstations/{id}/pairing | W, A | — → 204, revoke credential and unused codes | — | — |
| POST /console/workstations/{id}/sessions | W, E/A idle workstation | StartSession → 201 J SessionState | — | STALE-REVISION, TRANSITION |
| POST /console/workstations/{id}/takeover | W, A active workstation | Takeover → 201 J SessionState | — | STALE-REVISION, TRANSITION |
| POST /console/workstations/{id}/reset | W, workstation policy | ResetWorkstation → J WorkstationResult | — | STALE-REVISION |
| GET /console/sessions | W, E own/A all | session filters → P SessionHistoryPage | — | — |
| GET /console/sessions/{id} | W, E own/A all | timeline query → P SessionPage | — | — |
| GET /console/sessions/{id}/state | W, E own/A all | If-None-Match → J SessionState or 304 | — | — |
| GET /console/sessions/{id}/draft | W, E own/A all | — → J DraftSnapshot | — | — |
| GET /console/sessions/{id}/assets/{slot} | W, E own/A all, exact approved manual asset in session snapshot | — → inline F | — | SCOPE (404), RANGE |
| POST /console/sessions/{id}/screen | W, owner/A active | Present → J SessionState | — | STALE-REVISION, TRANSITION, EXTERNAL-BLOCKED |
| POST /console/sessions/{id}/end | W, owner/A active | EndSession → J WorkstationResult | — | STALE-REVISION, TRANSITION |
| POST /console/sessions/{id}/registrations | W, owner/A; A only with previous_registration_id | StartRegistration → 201 J SessionState | — | STALE-REVISION, TRANSITION |
| POST /console/registrations/{id}/transition | W, owner/A active | RegistrationAction → J SessionState | — | STALE-REVISION, TRANSITION |
| POST /console/registrations/{id}/resume | W, owner/A active | ResumeRegistration → J SessionState | — | STALE-REVISION, TRANSITION |
| POST /console/registrations/{id}/documents | W, owner/A active | PrepareDocument → 201 J SessionState | registration.prepare_document | STALE-REVISION, TRANSITION, IDEMP-PENDING, IDEMP-MISMATCH |
| GET /console/registrations/{id}/documents | W, E own/A all | — → J DocumentSummary[] | — | — |
| GET /console/documents/{id}/files/{slot} | W, E own/A all via registration/session | — → F | — | RANGE |
| GET, POST /console/external-apps | W, E/A read, A write | — / ExternalAppCreate → P {apps: ExternalApp[] or ExternalAppSetting[]} / R back | — | EXTERNAL-BLOCKED |
| PATCH /console/external-apps/{key} | W, A | ExternalAppEdit → R back | — | EXTERNAL-BLOCKED |
| POST /console/sessions/{id}/external-completion | W, owner/A active | CompleteExternal → J SessionState | — | STALE-REVISION, TRANSITION |
| GET /console/devices | W, E/A | — → P DeviceSetupPage (v1.6) | — | — |
| GET /admin/audit | W, A | audit filters → P AuditPage | — | — |

### SD kiosk and external mock

| Method and path | Group / policy | Request → response | Idempotency action | Additional errors |
|---|---|---|---|---|
| GET /kiosk | K, paired or pre-device shell | — → P shell only | — | — |
| POST /kiosk/pair | K, valid code | PairRequest → J KioskState + cookie | — | PAIR-CODE, RATE |
| GET /kiosk/state | K, paired | If-None-Match, optional `TDS-Kiosk-Battery` (v1.7) → J KioskState or 304 | — | — |
| PUT /kiosk/screens/{screen_id}/draft | K, paired, current unanswered info_request | DraftWrite → J DraftResult | — | STALE-SCREEN, DRAFT-SEQ |
| POST /kiosk/screens/{screen_id}/response | K, paired, current screen of own generation | KioskInput → J KioskActive | kiosk.response | STALE-SCREEN, STALE-REVISION, REVIEW-STALE, SIGNATURE, IDEMP-PENDING, IDEMP-MISMATCH |
| GET /kiosk/documents/{id}/files/{slot} | K, paired, active generation and exact screen grant | required generation query → F file | — | RANGE |
| POST /kiosk/screens/{screen_id}/external-launch | K, paired, current external screen | ExternalWrite → J ExternalLaunch | single-use by screen | STALE-SCREEN, STALE-REVISION, EXTERNAL-BLOCKED |
| POST /kiosk/screens/{screen_id}/external-return-request | K, paired, current external screen | ExternalWrite → J KioskActive | first event only per screen | STALE-SCREEN, STALE-REVISION |
| GET /mock-form | X, public static demo | — → fictional form with local completion UI | — | — |
| GET /manifest.webmanifest, /kiosk-sw.js, /kiosk-offline.html, /kiosk-icons/* | Public static files on the Service Desk origin (v1.6): no session, cookie or data | — → static file | — | — |

## 4. Storage, migrations and trigger boundaries

The normative SQL is [idempotency-v1.sql](contracts/idempotency-v1.sql), [check-collect.sql](contracts/check-collect.sql) and [service-desk.sql](contracts/service-desk.sql). Each app keeps its own DB. Apply the app's existing M1 migrations through `2026_12_01_000002_create_security_tables`, then `2026_12_02_000001_upgrade_idempotency_leases` from the shared SQL, then that app's `2026_12_02_000002_create_{check_collect|service_desk}_domain` in script order, including its triggers. SD then applies `2026_12_02_000003_create_pairing_attempts` and `2026_12_02_000004_add_phase_b_service_desk_contracts`. The latter adds the nullable protected cancellation reason (≤500 characters) and assigns unique uppercase ULIDs to existing external apps, preserving their keys and configuration. M1 accounts, session/cache and append-only audit tables stay compatible. M1 idempotency timestamps are Unix seconds and remain so for lease arithmetic. Other times are UTC text. SQL defaults and nullability are exhaustive in the linked DDL. FK updates use SQLite's default NO ACTION; FK deletes are RESTRICT. Restore the prior DB from backup for rollback across the lease/scope change.

CC check creation inserts the check with null pointers, then version 1, then installs both applicable pointers under one write lock. `checks` is the query projection of the selected current version. Only one current and at most one pending version are allowed. Photo slot occupancy is unique within a version, including a pending one. Evidence has one row per check/version. Version and evidence pointers are composite, and old and new ownership triggers cover the check and each child for INSERT/UPDATE/DELETE. Prepared freeze and all material/evidence state guards also run through the transition service; submitted ownership is barred independently in SQL. REPLACE has DELETE semantics with recursive triggers enabled. Submitted batches, their reports and their check trees cannot be edited or deleted. Report inserts are guarded by kind, latest base and ordinal. Amendment deltas and handovers are append-only. Deferred FKs require amendment deltas to have their new report by commit and an initial handover to have its matching submitted batch by commit. The conditional submitting UPDATE verifies that same handover and original report. A second handover for the same or a lower revision is barred.

Expired-draft purge runs lazily on draft creation. Under the write lock select `draft` checks only when all usable draft grants expired or were revoked (24 h maximum per issued draft grant), and clear `current_evidence_id` and `current_version`. Delete idempotency rows by public resource ID, grants, images, evidence, versions, then checks. Gather private paths in the transaction and unlink after commit only if no row still references them. Ignore terminal/finalized records, including cancelled records. Duplicate lookup excludes drafts, so no finalized check refers to an expired draft as a duplicate. Replacement predecessors are never drafts. Orphan reaping checks references across all relevant tables and the current lease before deleting aged attempt files, including files stranded before commit. Use the same write lock for the final orphan eligibility check and exclude live render directories; use an age floor of 24 hours. Reset stops the app, checks the resolved demo path and marker, recreates the SQLite file (including WAL sidecars) and private storage, migrates and reseeds.

SD creates an active session at the next workstation generation and updates the workstation pointer in the same transaction. The pointer FK binds workstation, session and generation; a partial index allows one active session and one nonterminal registration per owner. Clearing a session pointer accompanies ending the previous session. The application guards state, version and ownership including signature document/registration/session correspondence, in addition to the signature's FKs and uniqueness.

## 5. State and transition rules

### CC transitions and guards

Check custody and verification are independent of digital status. Start with `not_received` and `unverified` unless staff explicitly combines custody/verification in quick entry. The transition service checks authorization, revision, ownership freeze, lifecycle eligibility, then field/evidence/physical conditions in that order. Snapshot for a check mutation is CheckDetail for staff or MemberDraft for the eligible member. Use E-SCOPE if their credential no longer opens that form. Check moves and batch edits use BatchRevisionConflict where more than one aggregate is involved; omit unauthorized records by using the nullable members. Verification note is mandatory for discrepancy, null for verified. Any verification action while batched detaches it; if the check was accepted and becomes ineligible, move it to on_hold atomically. Hold and any other permitted edit that invalidates open membership detach and bump the batch revision.

| Action | Digital transition | Actor and additional guard |
|---|---|---|
| member.submit | draft → submitted | M with draft grant, complete review, required photos and member acknowledgment. |
| quick entry | new → submitted or accepted | C/A with staff attestation, optional physical receipt, verification and acceptance. Staff creation and all side effects commit together. |
| hold | submitted/accepted → on_hold | C/A, reason. Accepted detaches atomically from an open batch. |
| require_correction | submitted/on_hold → correction_required | C/A, reason and at least one MaterialField. Grant issuance is a separate route. |
| promote or member.submit | correction_required → submitted | C/A or redeemed correction grant, pending version with complete new evidence. Member-signed record needs renewed member_ack; staff-origin attestation can be renewed by staff. Reset verification only on signed material/photo changes and clear its note when resetting. |
| require_replacement | submitted/on_hold/correction_required → replacement_required | C/A, reason; preserve historical versions. |
| start successor | predecessor stays unchanged | Staff quick entry for a replacement_required predecessor, or after eligible closure if an earlier successor was cancelled. An already-issued replacement grant can start its successor while replacement_required or after eligible closure. In all cases one noncancelled successor per predecessor. |
| accept | submitted/on_hold → accepted | C/A. Received, verified, complete current evidence, duplicate cleared or dismissed, and predecessor if any is returned with custody returned_to_member or cancelled with custody not_received. Capture server accepted_at/by. |
| return | submitted/on_hold/correction_required/replacement_required → returned | C/A, reason, currently received. The same UPDATE sets custody=returned_to_member. |
| cancel | draft/submitted/on_hold/correction_required/replacement_required → cancelled | C/A, reason, never received (custody=not_received). |
| receive | unchanged | C/A, custody not_received → received once. |
| verify | unchanged or accepted → on_hold | C/A, custody received; unverified→verified/discrepancy, discrepancy→verified, or verified→discrepancy upon a physical discrepancy. Reset only through material change. |

A failed guard leaves revisions, evidence, batches, grants and referenced files unchanged. Duplicate flag is advisory, computed at submit/quick entry/promotion from same location, exact stored check number (leading zeros preserved), amount cents and date among non-draft, noncancelled records; choose the earliest created, then smallest public ID, excluding self. Recompute at accept, and retain a dismissal only for the same match and criteria. The only quick entry override is a reasoned duplicate dismissal. No override of evidence, funds, format or custody rules.

| Batch transition | Who | Guard / changes in one commit |
|---|---|---|
| new → open | C/A | Active location. Code is the generated batch public ID; title and heading are separate. |
| edit/add/remove/move in open | C/A | Match all expected revisions; target checks eligible and same location; move locks both batches and bumps both and the check. Add/remove also bump the check. |
| open → prepared | C/A | Nonempty, all members accepted/received/verified with valid evidence. Render the candidate manifest/PDF, then verify revision and allocate next report number. Freeze all membership and check edits while prepared. |
| prepared → open | C/A | Reason; invalidate the current original (timestamp and reason), clear prepared_at and bump revision. |
| prepared → submitted | C/A | Stored valid original matches paper revision and confirmation is true. Verify exact stored manifest bytes against its recorded SHA-256; use only this manifest, without reading mutable labels. Insert initial handover, then conditional prepared→submitted UPDATE with same actor/time and report revision. |
| submitted → submitted, publish | A | Typed deltas and reason, current base checked under lock. No writes to the submitted batch or its checks. |
| submitted → submitted, amended handover | C | Confirm exact path/selected revision and published amendment. A higher handed-over revision already in effect rejects the request. |

### SD workstation and kiosk protocol

- Pairing alphabet `23456789ABCDEFGHJKLMNPQRSTUVWXYZ`, eight random characters, ten-minute TTL and five attempts/minute/IP. Store SHA-256 of the normalized uppercase code. Issue invalidates previous unused codes on that workstation. Pair under the write lock, atomically consuming the code and rotating to a random 256-bit device token (base64url without padding, hashed at rest), one-year Secure/HttpOnly/SameSite=Strict cookie, host-only Path=/. Use constant-time comparison and recheck the credential after resolving state but before sending any state or file; a revoked or rotated token returns 401. A staff-only request to a K mutation has no device credential and receives 401. The kiosk displays `需要重新配对`.
- Start takes expected generation and an idle workstation. End/reset/takeover require the expected active revision when active; use null on idle reset. Reset and end cancel the unfinished registration, supersede any unsigned prepared agreement, and clear kiosk authority by ending the session, clearing the active pointer and bumping generation. Reset also bumps idle generation. Keep read-only staff history; visitor credentials grant no access to ended sessions. Active reset appends a workstation.reset event to that session, plus audit; idle reset writes audit only. Takeover ends the prior session with reason and starts a session owned by the acting admin in the next generation (one bump for the atomic operation). On a workstation owned by another E, ordinary E start is 409 occupied with no foreign session detail; E reset/takeover is 403. WorkstationConflict reveals the current session snapshot only when independently authorized. End, active reset and takeover put supplied reasons (≤500 characters) in the protected timeline events `session.ended`, `workstation.reset` and `session.takeover` respectively. Only the owning employee and admins may read these events. Session summary records a fixed closure code for new records, and audit receives fixed codes only.
- A new session presents a fresh manual welcome. Idle shape is exactly Idle, with stable welcome ID equal to the workstation ULID, `presented_at` equal to the persisted generation-change timestamp and payload `{}`. ETag is `W/"{workstation_public_id}.{generation}.{revision}"`; use revision 0 for idle. Staff state uses the session generation and revision. Check authorization even on 304. Update last_seen_at no more than once per 5 s; online age ≤5 s, stale >5 through 30 s, otherwise offline (null is offline).
- Kiosk and staff state poll singly about every 750 ms, back off from 1 to 5 s on failure, and use no-store. Kiosk clears visitor data, object URLs and PDF.js on generation change, blank overlay after 10 s without successful poll, and revalidates on visibility return and pageshow before painting. Recover by calling state without If-None-Match if there is no current in-memory representation. Replace browser history to /kiosk on ending. Kiosk data lives only in memory, with no visitor data in shell props, browser storage or history.
- Every K write compares the supplied screen ID to the caller's own current screen; never resolve another screen by global ID. Wrong or absent current screen returns 409 E-STALE-SCREEN with own KioskState. For responses check session revision, current screen kind, origin and action, then unanswered state and matching guided registration. An exact authorized completed replay for a still-current screen can precede the unanswered check. If the transition already replaced its screen, the fresh 409 state is the recovery path. Files require valid device, exact active generation, a current document grant and the matching slot and hash; mismatches are 404. The reviewed PDF may be viewed on document and signature screens; kiosk never accesses signed, certificate or signature slots.
- Draft writes require current unanswered info_request and strictly higher integer seq (safe range); return E-DRAFT-SEQ and own kiosk state otherwise. Members of a draft form can be null while typing. A fresh screen has draft=null, seq=0 and response=null; accepted draft writes update draft and seq only, without revision/event. Reload restores server draft_seq and continues at +1; kiosk render initializes from the original screen prefill and any still-local inputs. Staff reads the stored draft via /draft independently of state ETags and includes it in mirror rendering. Responses racing with drafts or screen changes are serialized by the write lock.

### SD guided transition matrix

All rows compare `expected_revision` to the active session. Staff registration mutations also compare `expected_registration_revision` after creation; kiosk compares the URL screen ID, its type/origin and the registration/document association under the same lock. A successful registration transition increments both revisions and appends its typed event. Screen-changing transitions clear per-screen state. Preserve a durable typed response for the staff panel even when a successful response replaces the screen; retain the source screen/action event separately. Guard ordinary guided actions against paused state, except cancellation. Rows marked A follow intervention rules.

| From → to | Actor / action | Guard and next screen |
|---|---|---|
| none → collecting | E/A, create registration | Active session with no open registration. Optional previous ID only for A, same session and completed. Guided info_request with all-null prefill. |
| collecting → under_review | K, submit_registration | Complete valid registration, new immutable submission v1; guided waiting. |
| under_review → correction_requested | E/A, request_correction | Nonblank note, current submission review status correction_requested. Guided info_request with prior submission prefill and note. |
| correction_requested → under_review | K, submit_registration | Valid corrected submission at max(version)+1; guided waiting. |
| under_review → awaiting_confirmation | E/A, approve | Mark submission approved; guided confirmation showing exact submitted values. |
| awaiting_confirmation → confirmed | K, confirm | Mark submission confirmed; guided waiting. |
| awaiting_confirmation → correction_requested | K, request_correction; E/A, request_correction | K refusal retains the submission with a null note. E/A supplies a nonblank note. Both present guided info_request with the submitted values. |
| correction_requested → correction_requested | E/A, add_correction_note | Current refused submission has no note, registration is unpaused and both expected revisions match. Save the nonblank note (≤500 characters) on that version, preserve any saved guided correction draft as prefill, and present guided info_request with a fresh screen_id. |
| confirmed → agreement_prepared | E/A, prepare document | Match confirmed submission version; publish reviewed PDF, record hash/pages; guided waiting. |
| agreement_prepared → document_review | E/A, present_document | Current prepared document; guided document exact one-item grant. |
| document_review → awaiting_signature | K, acknowledge_review | Match reviewed ID and hash and last_page equals PDF page count; guided signature, same PDF grant and fixed intent. |
| awaiting_signature → signed | K, sign | Exact current reviewed ID/hash and drawn PNG, intent=true, unique signature and derivative; guided completion. |
| signed → completed | E/A, complete | Preserve signed documents; guided completion with completed message, visitor data cleared when session ends. |
| signed → correction_requested | E/A, correct_signed | Nonblank reason/note, restore prior submitted data in guided info_request, prior signed document → signed_superseded; clear current document pointer. New submission and signature required. |
| any unfinished → cancelled | E/A, cancel or session close | Explicit cancel persists its nonblank reason (≤500 characters) in protected `registrations.cancel_reason`. Preserve signed files, supersede unsigned prepared document, clear pause and present welcome (on session close kiosk becomes idle). |
| kiosk-action → same, paused | E/A, present manual screen | Applies to collecting, correction_requested, awaiting_confirmation, document_review and awaiting_signature. Snapshot the original guided type/payload once; repeated interruptions retain it. |
| paused → same, unpaused | E/A, resume | Requires active session and paused registration. Present stored type/payload with original prefill, fresh screen_id, fresh presented_at and empty draft/response. |

Manual presentation outside those five states leaves the registration untouched. Manual info_request accepts name and phone only, manual confirmation accepts confirm/request_correction, and manual display-only screens receive no response. A successful manual response updates the current response and session revision without transitioning a guided registration. While awaiting a signature the console shows `访客签名中` (en `Visitor is signing.`; v1.5). No manual signature or staff signing operation exists.

## 6. CC mutation matrix

Columns combine check state, version state and batch state. N/O means no batch or open batch. D = draft/current/N/O, W = submitted or on_hold/current/N/O, C = correction_required/current plus optional pending/N/O, X = replacement_required/current/N/O, A = accepted/current/N/O, T = returned or cancelled/current/N/O, F = any status/version in prepared or submitted batch, H = superseded version in an otherwise mutable check. A superseded version is read-only in every case. Status-only operations apply to the check as a whole, including its pending version in C. A = allowed, S = staged only, — = forbidden. Transition guards in §5 are additional requirements.

| Field/action | D | W | C | X | A | T | F | H |
|---|:---:|:---:|:---:|:---:|:---:|:---:|:---:|:---:|
| Name, payer, number, date, amount | A (M) | — | S (M after redeem, C/A via stage) | — | — | — | — | — |
| Purpose | A (M predefined, C/A) | S (C/A starts correction, reason required) | S (M predefined, C/A) | — | — | — | — | — |
| Front/back slot | A (M or C/A) | S (C/A starts correction, reason required) | S (M after redeem, C/A) | — | — | — | — | — |
| Contact, notes, staff_notes | A | A | A | A | A | — | — | — |
| Submit current or promote pending | A (M) | — | A | — | — | — | — | — |
| Hold, require_correction, require_replacement | — | A | A (replacement only) | — | A (hold only) | — | — | — |
| Receive / verify / duplicate dismissal | — | A | A | A | A | — | — | — |
| Accept | — | A | — | — | — | — | — | — |
| Return / cancel | A (cancel only) | A | A | A | — | — | — | — |
| Issue correction/replacement grant | — | — | A (correction) | A (replacement) | — | — | — | — |
| Redeem/use issued replacement grant | — | — | — | A | — | A (eligible closure) | — | — |
| Add/remove/move membership | — | — | — | — | A (staff, §5) | — | — | — |

For contact/notes/staff_notes all staff are C/A; members can edit contact/notes only on their authorized draft or correction form, with correction-form edits on the pending record. Staff nonmaterial edits update both the current projection/version and those same keys of any pending version atomically, so promotion cannot restore stale notes. These fields are outside signed payloads. Acknowledged photo slots and signed values are always staged after acknowledgment; retain old photos, values and evidence. Staging copies current values and live photo metadata to the pending version (paths may be shared), then changes only the requested fields/slots. Collector sees pending slots immediately as `待确认`. When entering replacement, return or cancellation, supersede unpromoted pending data and revoke editing grants (preserve already-issued replacement lineage through valid closure). On correction promote, supersede old version, live photos and evidence metadata, make pending version/photos current, install both check pointers and recompute verification/duplicate state. Member acknowledgment requires signature and intent; staff never signs on behalf of a member.

## 7. DTOs, validation and rendering

[contracts.ts](contracts/contracts.ts) defines the exact wire and canonical key sets. Type aliases for IDs, hashes and integers still require runtime validation. Public keys ending in `_id` refer to ULIDs unless their value is explicitly a revision, sequence or code. Never expose a DB ID. Reject integer values outside the safe range; revisions and sequence numbers are positive except draft_seq = 0 and initial generation = 0. Hashes are 64 lowercase hex characters. Trim user-entered single-line fields before validation, map empty optional form text to null, and preserve internal whitespace. Bilingual generated text is a two-field Text object, and intent adds the fixed i18n key.

### CC input, evidence and workspace

- Check names ≤120 characters (member required), contact ≤200, notes/staff_notes ≤500 and reasons ≤500. Check number is a string of 1–15 ASCII digits, with natural sort key per Architecture §3; all-zero numbers sort as numeric zero with stripped representation `0`. Parse unsigned decimal amount text with 1–7 integer digits and optionally one or two decimal digits; enforce 1–100,000,000 USD cents. Purpose labels/custom purpose ≤120; location name, title and heading ≤120. Category sort is a nonnegative integer. Generate a random 10-character lowercase base32 location slug, retrying collisions; inactive locations cannot start drafts and changes do not alter current side requirements. Category choices list active categories sorted by sort then ID; a previously selected inactive category is viewable, and the member must reselect an active category to change it.
- Member fields are patchable independently while building a draft. Require complete values on review/submit. Include payer as null when unspecified; render a fallback from member_name only in UI/export where noted. Staff quick entry sends complete data and explicit attestation, optional multipart sides, and location snapshot. Reject custom purpose on member writes. `MemberDraft.staged_custom_purpose` is a nullable, read-only display value from the granted pending version. A member keeping it sends no purpose edit and reviews and signs the canonical payload containing that exact purpose. Selecting a predefined category replaces the staged custom purpose. A custom purpose's two frozen labels both equal the supplied label. Staff attestation requires all configured photos and is distinct from a member signature.
- The collector workspace includes `CheckList.batches` with public ID, title, code, status, revision and location public ID. An eligible accepted unbatched check includes `assign_batch` in `CheckDetail.actions`. The drawer offers open batches at that check's location and posts the selected batch revision and check revision to the existing AddCheck route. Batch add and move controls identify destinations by title and labelled batch code. Add, move and remove identify checks by number, member, payer and D-019 registration reference, adding the full public ID if short references collide in the selection.
- One upload is 8 MiB, multipart request with one image ≤9 MiB, two images plus QuickEntry ≤17 MiB. JSON mutations ≤1 MiB. Sniff JPEG/PNG/WebP, inspect dimensions before GD decode, require at most 24,000,000 pixels and shorter side ≥900 px. Client scales long side to ≤2400 px when possible. Apply orientation, strip metadata and emit JPEG at q85. Serialize the final per-version/side counter check and slot swap, so failed normalization or stale writes leave the previous image intact and do not count. Count retained rows representing actual uploads (copies into a different version do not count, recorded by the upload origin version). Apply 10 IP drafts/hour, 200 location drafts/day including successors, and 60 member mutations/minute/IP excluding those starts, with atomic per-side upload caps as in §2. Signature PNG is canonical plain base64 (no data URI), decoding to 1 byte through 512 KiB, PNG ≤2048 px on either axis, with visible nonblank ink and with no metadata used in rendering.
- Sign the exact MemberAck document. Display `amount_display` as USD amount with two decimals, `$` prefix, ASCII digits and decimal point, with no grouping (e.g. `$123.45`). Date stays ISO in this review. Member review shows both stored purpose labels (localized order in UI), payer where supplied, all signed values, slot hashes bound to visible photos, and the locale-specific intent. Contact and notes are handled as nonmaterial fields. Intent literals:

| Key | zh-CN | en |
|---|---|---|
| cc.member.acknowledge | 我已核对上述支票登记信息及照片，并确认提交。 | I reviewed the check registration details and photos above and confirm this submission. |
| cc.staff.attest | 我确认已按所示信息登记此支票。 | I attest that I recorded this check using the information shown. |
| sd.registration.sign | 我已阅读所示文件，同意其内容并在此签名。 | I have read the displayed document, agree to its contents and sign it here. |

- The review reads the exact grant version. It returns a MemberAck and digest. Submit checks the revision, rebuilds the same review with the exact current slots/labels, compares a constant-time digest, and rejects missing photos. Persist the validated canonical payload bytes, digest and separate image hashes. A staff attestation stores its own typed canonical payload and digest, server time and staff identity, with null signature. The `acknowledgment` download contains the exact UTF-8 evidence payload, so its SHA-256 equals review_digest for either evidence kind.
- Collector file slots are `front`, `back`, `signature`, `acknowledgment`. Authorized direct photo lookup selects the version's active slot; a hash query may select a superseded upload on that same version and side. Evidence selects only that version's corresponding evidence. Photo MIME is image/jpeg, signature image/png, acknowledgment application/json; charset=utf-8. No direct check file for a check in a submitted batch, including staff admins; use the authorized manifest tuple.
- Checks page filters: `status,custody,verification,purpose_id,date_from,date_to,amount_min,amount_max,batch_id,q,source,possible_duplicate`. Dates/amounts are inclusive, amounts in integer cents, q (≤120) is a literal case-insensitive substring of member or payer name. Sort keys are `check_number,check_date,amount_cents,submitted_at,status,member_name,payer_name`; default check_number natural sort, nulls last. Counters are independent of filters: submitted and not_received; nonterminal received and unverified; nonterminal discrepancy; nonterminal unresolved duplicate; staff-created non-draft. Collector drawer orders versions descending, front then back in rendering. CheckHistory sorts `-seq` (also accepts seq) and joins private reason/affected-fields data to its sanitized audit event, ordered within the check. Append to check_events for finalized check mutations, with audit subject `check`; draft-only changes remain in audit and create no purge-blocking check_events.
- Batch list filters: `status,location_id,date_from,date_to,q`. q searches code/title/heading; interval intersects check date range inclusively. Sort `title,code,status,amount_cents,submitted_at,created_at` default `-created_at` (ULID creation ordering). Secretary list is always submitted and calculates totals/date range from effective manifest. Admin purpose/location list sort defaults to sort/name respectively with `active` filter. Audit list filters `actor_type,action,subject_type,subject_public_id,from,to`, UTC inclusive. Sort `created_at` default descending, then descending internal event ID; never serialize that ID.

### CC manifest, amendment and downloads

- Manifest is the complete typed object with `schema_version: 1`; include all nullable keys, original `amendments: []` and null base revision. Rows sorted by natural check number then ULID, seq starts at 1, photo keys front/back always present; both evidence payload and current display fields are frozen. Totals sum integer cents and include count/date range. Pending versions do not appear. Report SHA-256 describes the persisted PDF; the manifest SHA-256 is the printable checksum. Keep manifest bytes and PDF path immutable once the original is submitted. Purpose/category renames never change any already-published report.
- An amendment carries 1–100 unique check/field deltas from the allowlist in AmendmentPublish. Deltas are sorted by row seq then field in code-point order before applying; repeated check/field pairs and no-op changes are rejected. `before` must match the selected latest published manifest's typed data (canonical equality) and `after` must validate for that field. Resolve a purpose choice to a frozen purpose snapshot with both labels. Allow amount or purpose corrections only for a recording error and document the reason. Original evidence stays byte-identical. Compute divergence against the evidence payload's amount and purpose tuple; show `更正后金额/用途与信众签名确认内容不同（管理员更正）` on divergent rows. Recompute totals; keep check number order and evidence/slot hashes. Store the new revision's deltas in the SQL ledger, and include the base manifest's cumulative deltas plus the new ordered deltas in the new manifest. New paper handover may proceed without renewed member evidence.
- Candidate rendering may read the expected base outside the lock. At commit, reread latest published revision (valid original or amended, whether handed over or pending), validate expected base and exact before values, allocate `MAX(report_revision)+1` including invalidated originals, and verify the rendered candidate still matches. Write deltas first, then amended report, audit and idempotency outcome. On mismatch, E-REPORT-REVISION with AmendmentConflict and no publication. For prepare/reopen/submit/handover report selection failures use authorized BatchRevisionConflict. Derive current valid original, latest publication and effective revision by query; no mutable batch report counter. Initial and amended confirmation both record the server-rendered zh/en text with selected paper revision, actor and timestamp. Chinese confirmation is `我已将支票原件及签名报表移交总秘书处`; English is `I handed the original checks and signed report to the secretary.`

| Access | C | A | S |
|---|---|---|---|
| Open batch and prepared batch pages; valid prepared report exports | Yes | Yes | 404 |
| Submitted original and all published amended revisions, view/exports and exact manifest files | Yes | Yes | Yes |
| Pending amendment label | 待移交的更正版 | 待移交的更正版 | 待移交的更正版 |
| Invalidated original report history metadata | Yes | Yes | See §11 |
| Invalidated original report exports (explicit historical selection) | Yes | Yes | See §11 |
| Publish amendment | 403 | Yes | 403 |
| File amended handover | Yes | 403 | 403 |

Secretary defaults to highest handed-over revision and may explicitly select any published pending amended revision and download it; display the pending marker in its UI and print HTML. A frozen amended PDF always displays `更正版`; handover doesn't regenerate it. A lower revision handover after a higher one was handed over is forbidden. When an authorized collector or admin selects an invalidated revision, label the UI and print HTML `已失效`; serve the original stored PDF bytes for audit. Direct report/file requests for invisible resources use 404. Use effective revision for secretary summary even when a newer pending revision exists.

| File | Attachment/template name | MIME |
|---|---|---|
| Print | browser page, title `batch-{public_id}-r{revision}` | text/html; charset=utf-8 |
| PDF | `batch-{public_id}-r{revision}.pdf` | application/pdf |
| XLSX | `batch-{public_id}-r{revision}.xlsx` | application/vnd.openxmlformats-officedocument.spreadsheetml.sheet |
| Archive | `batch-{public_id}-r{revision}.zip` | application/zip |
| Row file | `{check_public_id}-{slot}.{jpg|png|json}` | as defined by slot |

PDF/HTML follow Design System §9 and report in Chinese. ZIP is private, authorized, audited, built in temporary storage, streamed, and removed when closed or on failure. Include `report.pdf`, `records.xlsx`, exact `manifest.json`, `images/{check_public_id}/{front|back}.jpg`, `signatures/{check_public_id}.png`, `acknowledgments/{check_public_id}.json` when applicable, and `files.sha256`. Include existing slots only. Hash file uses lower hex, two spaces, relative path and LF, sorted by path and excluding itself. No filesystem paths or user input in entry names. All protected row-file retrieval matches `(batch, report_revision, check_public_id, slot, sha256)` and check_version from the manifest.

XLSX sheets `支票记录` and `元数据`. First sheet row 1 frozen; columns and types:

| Column | Heading | Cell type |
|---|---|---|
| A | 序号 | Integer number |
| B | 信众 | Explicit string |
| C | 交款人 | Explicit string or blank (same as member if omitted in the manifest UI; leave XLSX blank) |
| D | 支票号码 | Explicit string, preserve leading zeros |
| E | 支票日期 | Excel date serial, yyyy-mm-dd |
| F | 用途 | Explicit Chinese label string |
| G | 金额 | Numeric amount_cents / 100, #,##0.00 |
| H | 备注 | Explicit string or blank |
| I | 更正说明 | Explicit localized divergence text or blank |

Set every user text cell explicitly to string, including values beginning with formula characters. Auto-size columns. After the last row place `合计` in F, SUM over G's data rows in G and app total in H (numeric), and row count in A. Metadata consists of key/value rows in order `batch_public_id, report_revision, generated_at, manifest_sha256, pdf_sha256` (revision numeric; remaining values text). No images in XLSX.

### SD registration, documents and external apps

- Admin external app create/update writes `external_app.create` / `external_app.update` audit events with subject type `external_app` and the app's stable ULID. Audit excludes configuration values. The live ChMeetings URL resolves only from `TDS_CHMEETINGS_URL` (retired by v1.8: links are pasted on the admin page).

- Registration requires name (≤120), phone (7–25 characters from digits, spaces and `+()-.`, at least seven digits), preferred_language, and consent_registration=true. consent_contact is an explicit boolean. Optional email (valid syntax ≤254), address (≤240), and emergency_contact (both name and phone if supplied). Final submissions use RegistrationFields. RegistrationDraft has the same keys with nullable values, including separately nullable emergency contact name and phone. No automatic member lookup. Correction note/reason ≤500; manual heading ≤120 per language, body ≤2000, waiting message ≤240. Workstation name ≤120. Agreements use all AgreementVariables in that fixed form order, then registration ID, submission version and prepared time, with null rendered as an empty line marker. Escape values as text, select template locale by preferred_language, use the shared font and original PDF renderer. `manual_assets` is seeded with fictional approved images/PDFs selectable from ConsolePage; it has no upload route.
- Staff guided file slots: reviewed_pdf, signed_pdf (application/pdf), certificate (application/json), signature (image/png), using filenames `agreement-{document_public_id}-{slot}.{pdf|json|png}`. Kiosk grants contain `documents: [document_public_id]` and the typed reference; slot is reviewed_pdf for the reviewed or seeded PDF, image for a seeded image, never another slot. Manual selection can reference only an approved seeded asset. The staff mirror route resolves the authorized session first, then serves its manual document snapshot only when the approved asset ID, MIME, hash and exact slot match. A guided document or unrelated, stale or inaccessible grant returns 404. Sign response supplies the reviewed document ID/hash and decoded PNG, and binds to current registration, session, generation and reviewed version. Certificate snapshots the exact typed values, including signed_at server UTC, two intent texts, decoded signature hash and hash of the request User-Agent (empty string if absent). Store raw ink bytes privately after PNG validation. Use the reviewed artifact unchanged plus the certificate and append a certificate page containing the image to make the derivative; use the M1-qualified importer and Architecture §12.4 pixel/text equivalence test.
- Staff session list provides named workstation options and filters `workstation_id,status,started_from,started_to`, sort `started_at,ended_at,status`, default `-started_at`; E sees own. Session detail page has authorized state, timeline page with `sort=seq|-seq` default `-seq` and `filter[type]` using the SessionEvent discriminators, plus all document summaries, including superseded (most recent first). Assign event seq as previous max+1 under lock, per session. Event data is precisely the typed allowlist. A current or most recently completed registration is included in staff state, and timeline plus documents preserves prior registrations. Strip raw signature from responses before any DTO persistence. Mirror reads ViewScreen's mirror variant with draft/response; it reuses read-only renderers, intercepts links and does not start iframe or top-level navigation.
- External app keys match `[a-z][a-z0-9-]{0,39}`; labels ≤120, note ≤500. Editable URLs are absolute http(s) without userinfo, max 2048, with no fragments. Require HTTPS except the configured local mock origin. Compute the normalized origin (scheme, lower-case ASCII host and normalized port) from the URL and compare with the registered app origin and the exact `TDS_KIOSK_FRAME_ORIGINS` list. Apply both allowlists at create/edit, presentation and launch (iframe only since v1.5). Administrators update configurable app fields via the admin page, which rejects origin mismatches and omits the live URL. The live `chmeetings-test` URL resolves exclusively from `TDS_CHMEETINGS_URL`. Its DB URL/origin are null and the live app is iframe-only. Always display `演示用途：请勿提交` (en `Demo only. Do not submit.`). Show external completion on the mock on port 8112, using a separate origin. Never inspect iframe content or submit/automate a third-party form. Only `mock-form` supports the console completion action in the demo.
- **v1.4 amendment (2026-12-03, D-021).** The live URL accepts `https://app.chmeetings.com/<org>/forms/<form>` or `https://<tenant>.chmeetings.com/forms/<form>`. The tenant label matches `[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?`, excluding `app` and `www`. `<org>` and `<form>` each match `[A-Za-z0-9_-]{1,64}`, so dot segments, percent-encoding, slashes and backslashes are rejected. Both forms accept only the default HTTPS port and an optional trailing slash. Userinfo, queries and fragments are rejected. Derive the live origin from the configured URL and require an exact `TDS_KIOSK_FRAME_ORIGINS` match at activation, presentation and launch. Reserve `chmeetings.com` and all its subdomains for the live entry. Labels and notes reject live form references with or without a scheme and on any `chmeetings.com` subdomain.
- **v1.5 amendment (2026-12-04, D-026).** External apps have one mode, `iframe`. `ExternalApp.mode` is `"iframe"` and `ExternalLaunch.mode` is always `"iframe"`. Create and edit reject `top_level` with a 422 validation error on `mode`. The table's `mode` CHECK keeps both values so no table rebuild is needed; a forward migration sets every `top_level` row to `mode = 'iframe'` and `status = 'blocked'`, leaving its note unchanged, so an administrator confirms the site allows framing before reactivating it. The kiosk never navigates the top-level page to an external URL. The console's Veyon help panel and its copy are removed.
- **v1.8 amendment (2026-12-04, D-030): pasted external form links (SD-30).** This overrides the v1.4 amendment and the earlier external app rules in this section where they differ.
  - **ChMeetings host:** a URL whose scheme is `https`, whose host is `chmeetings.com` or any subdomain of it (lower-cased, no trailing dot), and whose port is the default. Its origin is `https://<host>`.
  - **Links:** every external app URL is absolute `http(s)`, printable ASCII without spaces, at most 2048 characters, without userinfo or fragment. A ChMeetings URL may have any path and query. Service Desk derives the normalized origin from the URL (existing `ExternalOrigins::origin` rules). `ExternalAppCreate.origin` and `ExternalAppEdit.origin` become optional; when sent, they must equal the derived origin, otherwise 422 on `origin`. Changing `url` re-derives `origin`. `url` and `origin` stay both null or both set.
  - **Frameable origins:** an origin is allowed when it is a ChMeetings host, the configured mock origin, or an HTTPS origin listed in `TDS_KIOSK_FRAME_ORIGINS`. The check applies at create and edit while the entry is or becomes active, at presentation and at launch. An active entry needs a URL. `TDS_KIOSK_FRAME_ORIGINS` no longer has to list ChMeetings.
  - **View-only rule:** every entry whose origin is a ChMeetings host has `view_only: true`, presents the `演示用途：请勿提交` / `Demo only. Do not submit.` banner and has no completion action. Only `mock-form` supports console completion. Labels and notes still reject ChMeetings form references. `chmeetings.com` is no longer reserved for one entry: an administrator may create several ChMeetings entries.
  - **Availability (admin only):** `ExternalAppSetting` gains `availability: "ready" | "off" | "no_link" | "not_allowed"`, evaluated in this order: no URL saved gives `no_link` (shown as a prompt to paste a link); a URL whose origin is not frameable gives `not_allowed` (shown with the variable to set); status `blocked` gives `off`; otherwise `ready`. The settings page shows a bilingual explanation for each value. The kiosk-facing `ExternalApp.status` is `blocked` for every value except `ready`.
  - **Retired live entry:** `TDS_CHMEETINGS_URL` is no longer read at runtime and `ExternalPresentation::LIVE_KEY` is retired. Migration `2026_12_05_000001_retire_live_chmeetings_entry`: sets the `chmeetings-test` row to `blocked` (kept for history; the DB CHECK is unchanged), and inserts key `chmeetings` (`ChMeetings 表单` / `ChMeetings form`, mode `iframe`, new ULID) when absent. Its URL comes from `TDS_CHMEETINGS_URL` when that is a valid ChMeetings URL, with status `active` only if `chmeetings-test` was active; otherwise URL and origin are null and status is `blocked`. The settings list, presentation and launch ignore `chmeetings-test`; presenting it returns `E-EXTERNAL-BLOCKED`. The migration never logs or audits the URL.
  - **Seed:** the demo seeder creates `chmeetings` blocked without a URL instead of the deliberately blocked fictional live URL. Tests use fictional ChMeetings subdomains (such as `example-temple.chmeetings.com`) and never fetch them.
  - **Reset keeps ChMeetings entries:** `Reset-DemoData.ps1` exports every Service Desk external app whose origin is a ChMeetings host (key, names, URL, origin, status, note) with `php artisan tds:external-links export <file>` before recreating the database, and restores them with `import <file>` after seeding, replacing seeded rows with the same key and minting new public IDs. The file lives in the app's private data directory, outside `storage`, and is deleted after a successful import. On failure it is kept and its path printed. The values are never printed or logged.
  - **Retired host setting:** when the Service Desk `.env` still has a non-empty `TDS_CHMEETINGS_URL`, `Start-Demo.ps1` prints one notice that it is no longer used and that links are managed on **外部表单** (External forms). It never prints the value.
  - **CSP:** the kiosk shell's `frame-src` is the configured frameable origins (mock and `TDS_KIOSK_FRAME_ORIGINS`) plus `https://chmeetings.com https://*.chmeetings.com`. The iframe sandbox stays `allow-forms allow-scripts allow-same-origin`, with no popups or top navigation.
  - **Admin form:** create and edit take a URL field; the derived origin is shown read-only. Helper copy says ChMeetings links work directly and other sites must be listed in `TDS_KIOSK_FRAME_ORIGINS`.
  - **Clarification (root ruling during M14):** availability, presentation, launch and the "active needs a URL" check use the entry's effective URL: the saved URL, or for `mock-form` only, when its saved URL is null and the app is in demo mode, the configured mock URL (`TDS_MOCK_FORM_ORIGIN` + `/mock-form`). That mock is `ready` when active with a configured mock origin and `no_link` otherwise. Every other entry, including `chmeetings`, needs a saved URL.
- **v1.8 amendment (2026-12-04, D-030): kiosk text size (SD-31).**
  - The kiosk shell shows two buttons on every kiosk screen, including pairing and the external iframe screen: smaller text (`缩小文字` / `Smaller text`) and larger text (`放大文字` / `Larger text`). They sit with the battery indicator, never cover controls, the document reader or the signature pad, and meet the 44×44 CSS px target rule. A button is disabled at its limit.
  - Steps are 100%, 115%, 130% and 150% of the kiosk's text size. Clarification (M14R): the implementation scales the kiosk typography tokens rather than the document root font size, so spacing and targets keep their size; this meets SD-31. The current size is announced politely (`文字大小 115%` / `Text size 115%`). Every kiosk screen meets the v1.6 touch and size rule at every step.
  - The size lives only in kiosk memory. It resets to 100% when pairing changes, when the session generation changes and on reload. Browser zoom and pinch zoom stay available. The iframe content and the offline page are not scaled.
  - The kiosk shell suppresses the browser context menu on its own pages, so "Open link in new tab" is not offered there. It cannot affect the external iframe, whose sandbox already blocks pop-ups.
- **v1.8 amendment (2026-12-04, D-030): validation language (SD-32).** In both apps, every control using native constraint validation shows its validation message in the page's current UI language (zh-CN or en), whatever the browser's language. A shared helper sets the message for the first failing validity state (`valueMissing`, `typeMismatch`, `patternMismatch`, `tooShort`, `tooLong`, `rangeUnderflow`, `rangeOverflow`, `stepMismatch`, `badInput`) from the app's i18n files, including the limit where one applies, and clears it on the next input or change so the browser re-validates. A control may name a more specific i18n message. Server validation errors are unchanged.
- **v1.7 amendment (2026-12-04, D-029): kiosk battery (SD-29).**
  - **Report:** a kiosk whose browser exposes `navigator.getBattery()` and reports a real battery sends `TDS-Kiosk-Battery: <level>;<state>` on every `GET /kiosk/state`, where `<level>` is the rounded percentage and `<state>` is `charging` or `discharging`. The value matches `^(100|[1-9]?[0-9]);(charging|discharging)$` exactly. The API's no-battery signature (level 1, charging, `chargingTime` 0, `dischargingTime` Infinity) counts as no battery, and such a kiosk sends no header. An absent header leaves the stored values unchanged. An invalid one is ignored without an error response and never logged. The header never affects authorization, the ETag or a 304.
  - **Storage:** migration `2026_12_04_000001_add_workstation_battery` adds `battery_level`, `battery_charging` and `battery_reported_at` to `workstations` (see service-desk.sql), all null or all set. A valid header is written together with `last_seen_at` under the same at-most-once-per-5-s throttle. Unpair, revoke and every new pairing clear all three.
  - **DTO:** `Workstation.battery` is `{ level, charging }` when the workstation is paired, its presence is `online` or `stale`, and `battery_reported_at` is at most 60 s old; otherwise `null`.
  - **Console:** beside the presence badge, `电量 34%` / `Battery 34%`, with a charging mark while charging. At 20% or less while not charging it uses the design system's warning treatment and adds `电量低` / `Battery low`. Nothing shows when `battery` is null.
  - **Kiosk indicator:** a small indicator in the kiosk shell's top corner on every kiosk screen, including pairing: a battery glyph and the percentage, with a charging mark and the same low treatment. It never covers controls, the document reader or the signature pad, meets the touch layout rules and has a bilingual accessible name (`电池电量 34%，正在充电` / `Battery 34%, charging`). It is hidden whenever no battery is reported. The offline page (`/kiosk-offline.html`) is unchanged.
  - **Linux kiosk:** Chromium reads the battery through UPower; the hardware platform installs and runs `upower` (kiosk-install v1.5).
- **v1.6 amendment (2026-12-04, D-027): browser kiosks (SD-27, SD-28).**
  - **Web app:** the kiosk shell links `/manifest.webmanifest` (`application/manifest+json`). Its name is `服务台` (short name the same; `lang` zh-CN) with `start_url` and `scope` `/kiosk`, `display` `standalone`, and theme and background colors from the design-system tokens. Icons live under `/kiosk-icons/`: 192 and 512 px PNG, including a maskable one, made from the existing app icon. The shell adds the iOS web app meta tags and `viewport-fit=cover`, honors safe-area insets and keeps pinch zoom available.
  - **Service worker:** the shell registers `/kiosk-sw.js` with scope `/kiosk`, in secure contexts only. At install it caches exactly `/kiosk-offline.html` in a versioned cache, and at activation it deletes every other cache it owns. It answers only `navigate` requests. It fetches each one from the network without storing the response, and serves the cached offline page only on a network error or a 502, 503 or 504 response. Other requests pass through untouched. Nothing else is ever cached, so the kiosk data rule in §5 and SD-13 still hold.
  - **Offline page:** `/kiosk-offline.html` is static and self-contained, with inline CSS and script and no external requests. It shows `正在连接服务台…` with `Connecting to Service Desk…` underneath, in the design-system colors and kiosk type, and no addresses, names or diagnostics. It keeps at most one same-origin `/up` request in flight, with `cache: "no-store"` and a timeout of its own of at least 10 s, and starts the next request 2 s after the previous one settles. On HTTP 200 it calls `location.replace("/kiosk")`. A slow but healthy host therefore still returns the visitor to Service Desk (v1.6.1, M12R-04). The Linux kiosk's native probe (KI-11) stays authoritative there, and the two may coexist.
  - **CSP:** the shell's policy allows the worker and manifest from `'self'` only.
  - **Wake lock:** while the kiosk is paired and the page is visible, it holds a `screen` wake lock. It reacquires the lock when the page becomes visible again, and also after the browser releases it while the page stays visible, with a bounded retry (v1.6.1, M12R-06). It releases the lock on unpair or reset to pairing, and ignores unsupported or denied requests silently.
  - **Touch and size:** every kiosk screen, including pairing, info request, document reader, signature and the external iframe, is usable by touch in portrait and landscape from 360×640 to 1366×1024 CSS pixels with no horizontal page scroll. Targets are at least 44×44 CSS px. The signature pad uses pointer events with `touch-action: none` on the pad only, so it never scrolls the page while drawing.
  - **Device setup page (SD-28):** `GET /console/devices` renders `DeviceSetupPage`. `kiosk_url` is the Service Desk origin of the current request plus `/kiosk`. `setup_url` comes from `TDS_DEVICE_SETUP_URL` and must be an absolute `http` or `https` URL whose path is `/device-setup/`; otherwise it is null. `ca_sha256` comes from `TDS_SITE_CA_SHA256`: 64 hex digits, normalized to uppercase, otherwise null. The page shows a client-rendered QR code of `setup_url`, the fingerprint in groups of two, the kiosk URL and bilingual steps for iPhone/iPad, Android and the Linux kiosk. When either value is null it explains that device setup is not configured on this host. The console navigation gains `添加设备` / `Add a device`. Every signed-in staff member may view the page; it shows no secrets and writes no audit event.
  - **Device setup files (Windows host, not Laravel):** Caddy serves exactly `/device-setup/` (`index.html`) and `/device-setup/site-ca.crt` (DER, `application/x-x509-ca-cert`). v1.6.1 (D-028, M12R-02): there is no `.mobileconfig`; iPhone and iPad install the plain certificate, from which iOS builds its own single-certificate profile. They are served on the Service Desk HTTP and HTTPS listeners, before the HTTP-to-HTTPS redirect and with `Cache-Control: no-store`; every other HTTP path still redirects. `Start-Demo.ps1` renders the files into its private run directory from the site CA's public certificate only.
    - `index.html` is static and bilingual. It holds the certificate download link, the fingerprint and the kiosk URL.
    - `Start-Demo.ps1` writes `TDS_DEVICE_SETUP_URL` (the `http` URL on the kiosk host name, or the address on `switch`) and `TDS_SITE_CA_SHA256` into the Service Desk runtime environment, and leaves both unset when the runtime has no site CA.
- On external presentation, derive payload names/mode/banner server-side, set `screen.launch_consumed_at=null` in persisted screen JSON, and also initialize `return_requested_at` and `external_completed_at` there to null. These timestamps stay server-side; serialize phase and return_requested for the kiosk. Authorize launch for the caller's current external screen only. In Tx::write set consumed time conditionally from null, bump session revision and add external.launched. Return URL only once. Subsequent launch for same screen with current revision returns explicit `result: return_pending` and no URL; after reload show return-pending even if the earlier launch response was lost. A running iframe is retained in kiosk memory for that same screen until staff switches it. Its sandbox is `allow-forms allow-scripts allow-same-origin`, with origin allowlisted by CSP, no top navigation or popups. Return request appends external.return_requested once and bumps revision; repeats at current revision return current state. Staff presents the next screen (the request itself leaves the screen unchanged). Completion is an independent idempotent event for the current launched mock screen at expected revision, recorded via external_completed_at. Kiosk reload recovers the stored return-pending state. A fresh staff presentation mints a new screen and launch allowance.


## 8. Canonical JSON and vectors

Strictly parse and validate the input tree. Reject invalid UTF-8, unpaired surrogates, duplicate keys, floats and integers outside ±9007199254740991. Preserve strings, explicit nulls, array order and the distinction between empty object and list. Recursively sort keys by Unicode code point (unsigned UTF-8 byte order for valid scalar values), including numeric-looking string keys. Emit integers in decimal without insignificant zeros (negative zero becomes 0), standard lowercase JSON literals and no insignificant whitespace or BOM. Emit Unicode and slash literally. Escape quotes, backslash and C0 controls only, with standard short escapes and lowercase hex otherwise. Do not normalize Unicode. Hash the exact validated UTF-8 bytes with SHA-256, lowercase hex. M1 CanonicalJson must enforce safe integer bounds; validate raw JSON before a parser can collapse duplicate keys.

For JSON fingerprints use the validated DTO with signature_png replaced by signature_sha256 of the **decoded signature bytes**. For multipart use `{fields,files}`, with typed non-file fields and one `{field,sha256,size}` object per raw file part. Sort by field (code point), then hash, then integer size, preserving duplicates. Reject malformed base64 before hashing. No credential bytes, filenames, multipart headers or boundaries enter the fingerprint. Hash the exact canonical request bytes and avoid DB JSON reserialization before hashing. **v1.1 (D-015):** idempotency rows persist only `request_fingerprint` (that SHA-256), never raw request bytes, which may contain visitor or member data. Evidence payloads and batch manifests still persist their exact canonical bytes in their own tables.

| Input JSON | Canonical UTF-8 JSON | SHA-256 |
|---|---|---|
| {"purpose":"捐款","amount_cents":12345,"check_number":"000073"} | {"amount_cents":12345,"check_number":"000073","purpose":"捐款"} | e75c4eb597332ffbfb154c053efeb0449240653f8e288b998738fda8c9036809 |
| {"z":[3,{"b":true,"a":null}],"a":{},"m":[]} | {"a":{},"m":[],"z":[3,{"a":null,"b":true}]} | 871f26405ca4f27f481e9a064019d69c5d82668d268144dcfb5c04168549d95f |
| {"中文":"演示\n签名/证据","A":-1,"a":0} | {"A":-1,"a":0,"中文":"演示\n签名/证据"} | 8456e9f2dbdc396571087088b74bcd7ad736967afd785d1dc1b794c1bcf0be23 |

## 9. Member grants, idempotency and leases

### Member credentials

Issue separate link and cookie credentials, using a 256-bit random base64url value without padding for each draft, correction/replacement link and redeemed cookie. Store only SHA-256. Cookie grants expire 24 h from issuance. A correction or replacement link is valid for 24 h and burns atomically at redemption. Require credential=link, redeemed_at null, not revoked, unexpired, applicable kind and bound version. The cookie row inherits that link's lineage and exact check/version. A draft, correction link or replacement link starts a fresh lineage. GET /s/c/{token} has no side effects. POST redemption takes the body token only, revokes other lineages of that check including replay access, and sets the scoped cookie and 303 /s/fix. All other member grant operations take credentials from the cookie only.

Issue a correction link to the single pending version (create a copy under lock if absent), only for correction_required. Issue a replacement link to the current predecessor version while it requires replacement. /s/fix resolves either the correction form /s/drafts/{id} or replacement start POST /s/replacements/{id}/drafts from the redeemed grant alone. Start revalidates exact version, lifecycle and partial uniqueness under lock. An already-issued unexpired replacement link/cookie may redeem/start after eligible predecessor closure. Successful start consumes the predecessor's replacement grant and rotates it to a draft cookie on the new version-1 successor in the same lineage. This draft uses the predecessor's location and the location's current side requirements. GET /s/fix with that valid draft cookie returns `Fix{kind: "replacement_resume", draft_url}`, pointing to the successor's existing MemberDraft page. Other draft cookies and invalid, expired or revoked grants return 404. A cancelled successor stops occupying the partial index. Starting another successor still needs an appropriate grant or applicable staff quick entry.

On successful submit/correction, change the submit credential to replay-only until 24 h after success (replay_until, even if the original edit TTL is earlier), and issue a receipt with the same lineage, immutable check/version and 24-hour expiry. The receipt returns only `{reference,instructions}` using the check ULID and localized equivalent of `已提交，请将支票原件投入收集箱。收集员核对后才算完成登记。`. Store only an outcome tag and receipt reference in the JSON outcome. A submitting or receipt cookie may replay only the original exact scope/key/fingerprint of a completed successful submit while its lineage is valid. Any other use of a replay-only submitting or receipt credential at the submit route returns 404. A later redemption revokes earlier lineage replay and receipts. A replay reissues receipt authority without extending the deadline. To reproduce the receipt cookie without storing it, derive a stable token using server-only per-app key material, HMAC-SHA-256 of domain prefix `tds-cc-receipt-v1:\n` followed by the canonical tuple [lineage_id, check_public_id, check_version], base64url without padding. Persist only token_hash. Key rotation invalidates old receipt credentials.

### Reservation and replay

Require `Idempotency-Key` with 16–64 characters in `[A-Za-z0-9_-]`; clients generate a ULID. Unique identity is principal_type, principal_id, action, resource_public_id, scope_version, key.

| Action | Principal type / ID | Resource | scope_version |
|---|---|---|---:|
| member.submit | member / lineage ULID | check_public_id | immutable check_version |
| batch.prepare, batch.submit, batch.amend | staff / staff ULID | batch public_id | 0 |
| batch.handover | staff / staff ULID | batch public_id (authorize exact report in URL, include selected_revision in fingerprint) | 0 |
| registration.prepare_document | staff / staff ULID | registration public_id | 0 |
| kiosk.response | kiosk / workstation ULID | own current screen_id | current session generation |

Validate input/fingerprint and authorize scope. Reserve in its own short Tx::write. Insert a pending row with a new random 256-bit attempt token (lowercase hex), locked_until=now+120 and expires_at=now+86400. A different fingerprint on an unexpired row returns E-IDEMP-MISMATCH (replay-only member credentials receive E-SCOPE). A matching live pending lease returns E-IDEMP-PENDING with Retry-After: 1. The client retries at most ten times with original key/body. Take over an expired lease on an unexpired pending row only with a conditional UPDATE matching row ID, previous owner token, fingerprint, response IS NULL and locked_until<=now. Rotate token and lock time. Remove expired rows under lock, taking care to allocate a new attempt token even if a row ID can be reused.

IdempotencyReservation carries an ID and token for the owner, or a typed outcome and null token for replay. Render outside the write transaction. Finalize the hashed file before publication in a private attempt-unique directory; M1 PdfPublisher already uses distinct attempt directories. In the mutation transaction, recheck ID/token, unexpired lease/TTL, pending row, exact principal and target before applying any domain writes. Conditionally complete at the end with the same predicates, clearing owner/lock and setting expires_at to completion+24 h. A zero-row completion throws, rolling back transition, audit, artifact references and result. On failure release by ID/token and pending condition in a separate Tx::write. Cleanup affects only the losing attempt's unreferenced files, and is commit-aware. Commit-before-response failures replay or recover from current state. Reuse Tx and PdfPublisher and amend Idempotency and IdempotencyReservation in both apps.

On replay re-authorize current principal, exact target and (for kiosk) the current generation and current screen before returning anything. A legitimate replay does not repeat the pre-transition guard already satisfied by the original success. Record 2xx, deterministic 422 and stale 409 outcomes (E-STALE-REVISION, E-STALE-SCREEN, E-REVIEW-STALE, E-REPORT-REVISION). Pre-reservation validation creates no row. 5xx and other transient/guard failures release. Store status plus typed result reference or error code/safe validation field identifiers, never cookies, headers, uploads or stale snapshots. Success references identify the immutable artifact or action result (report revision, document, screen response or receipt). Rebuild the authorized success DTO where needed from references. Rebuild the current action-specific snapshot for stale codes at replay time or deny under current policy. Encoded outcomes are limited to 65,536 bytes, using a reference if the wire result exceeds that limit.

## 10. Slice ownership and verification

| Owner | Surface |
|---|---|
| M1 foundation | Existing users, session/cache, audit, auth, timing, PDF and diagnostics. |
| M2 domain and M3 core | Identical lease migration and helper amendment in their respective apps. |
| M2 domain | All CC DDL, triggers, check/batch guards, purge, review/manifest helpers and demo fixture hooks. |
| M2 member | Member pages/writes, version-bound credentials, review/signature, receipt/fix/replacement. |
| M2 collector | Collector workspace, drawer, quick entry, photos, custody/verification and admin category/location/audit pages. |
| M2 batches/exports/secretary | Batch, report, amendment and handover endpoints, manifest views and private downloads. |
| M3 core | All SD DDL, station/pairing/session/poll/auth routes, state protocol, renderer interface and audit page. |
| M3 guided/signing | Registration transitions, guided screens, agreements and signature/derivative workflows. |
| M3 external/history/mirror | External app settings and launch/return, typed timeline and shared mirror. |

UI slices have no migration ownership. Run executable checks from repository root:

```text
uv run --no-project python docs/project/contracts/verify.py
npx -y -p typescript@5.9 tsc --noEmit --strict docs/project/contracts/contracts.ts
```

The harness uses independent file-backed SQLite databases, required M1 parent fixtures, the actual three SQL scripts, allowed and denied probes, and canonical vectors. Its additional fixture digests cover decoded signature bytes (`3e070a6234622ddc6b01f5346ac8fbb080a8c3be02c1bfde008756473077cf2b`) and sorted multipart with duplicate parts (`155809a7ed4a86154edf939268e6899a79967f3b24b808796e8c351a3527012b`). App slices still run their Pest/Larastan/Mago/oxlint/vue-tsc and Playwright policy, workflow, security and rendering tests.

## 11. Root decisions on former conflicts (ratified 2026-12-01)

1. **Draft duplicate matching:** exclusion is **ratified**. The duplicate advisory compares only non-draft, non-cancelled checks. Drafts are never candidates, so purging expired drafts never touches submitted records. (Architecture §12.3's "not cancelled" is read as "submitted or later and not cancelled".)
2. **Secretary access to invalidated originals:** exclusion is **ratified**. Secretaries see handed-over revisions and pending amendments (CR-06). Invalidated pre-handover originals are collector/admin material (CC-22). Architecture §11's "every revision" means every submitted or amended revision.
3. **Inertia validation transport:** **ratified** as specified. Native Inertia form posts use redirect + session error bag; JSON endpoints return 422 `{message, errors}`. R2 is satisfied.

## 12. Change log and traceability

| Review | Contract sections |
|---|---|
| CR-01 | §§3, 9 receipt/fix routing and grant authorization |
| CR-02 | §§4, 9 immutable grant version and lineage replay |
| CR-03 | §§4, 8–9 shared lease storage, fencing and authorized replay |
| CR-04 | §§4, 10 ownership FKs, triggers and probes |
| CR-05 | §4 reports and handover ownership |
| CR-06 | §§4–5, 7 atomic submit, amendments and revision selection |
| CR-07 | §§5–6 custody, replacement and mutation matrix |
| CR-08 | §§4, 10 DDL, migration ownership, purge and reset |
| CR-09 | §§7–8 acknowledgment, manifest, canonical fingerprints |
| CR-10 | §§3, 5, 7 typed kiosk protocol and guided transitions |
| CR-11 | §§2–3, 5 reset, stale isolation and file grants |
| CR-12 | §§3, 7 launch/return, allowlists and live/mock separation |
| CR-13 | §§3, 7 account CLI, audit pages and typed session detail |
| R1, R2 | §§2–3 routes, errors and listings |
| R3, R4 | §§4–5, 7 successor and pending amendment access |
| R5, R6 | §§1, 4, 8 encodings, uniqueness and canonical bytes |
| R7, R8 | §9 grants and reservations |
| R9, R10 | §§5, 7 typed screens, pause and external apps |
| R11, R12 | §§4, 6–7 purge, staged edits and signed evidence |
