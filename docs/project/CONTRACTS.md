# M2 and M3 contracts (draft + root resolutions R1–R12; freeze pending independent review)

**Draft for root review.** Architecture v0.3 §12 governs conflicts with earlier sections. Freeze the route and storage interfaces after review. Rows marked *proposal* map required capabilities to candidate paths or methods. The architecture specifies those capabilities and leaves their wire format open (Q1). Numbered questions at the end identify the decisions that need review before slice work.

## Common conventions

URL IDs are ULIDs except location slugs, screen IDs explicitly named as such, immutable report revisions, and explicitly opaque grants. Staff pages use Inertia over HTTPS. Staff and kiosk writes use Laravel web CSRF and send the session token in X-CSRF-TOKEN. The device cookie is __Host-tds_sd_kiosk. Every domain write that changes a revision uses a conditional update and returns 409 with a fresh authorized snapshot on conflict. Validation failures return field errors or a documented domain error. See Q2 for a common JSON error envelope and status codes where the architecture gives no value.

| Group | Middleware and scope |
|---|---|
| Public health | Application status only. |
| Staff web | HTTPS, web session, authentication and route policy. Login uses the guest subset with throttling. |
| Kiosk web | HTTPS and web CSRF middleware. A paired device grants access to its workstation and current session. Pairing is pre-device and throttled at 5/minute/IP. |
| Member read | Check Collect /s/ namespace, no web session, location or exact grant authorization per route. |
| Member write | Same as member read plus exact configured Origin, X-TDS-Client: 1, JSON or multipart only, and route rate limits. No CORS headers. Cookie tds_cc_member is HttpOnly, SameSite=Strict, Path=/s/, non-Secure in the fictional HTTP demo. |
| Mock form | Separate origin and sandboxed iframe. Fictional input only. |

The role abbreviations below are E = employee, C = collector, S = secretary, A = admin. File policies authorize through the parent, including Range requests. Files use private storage, Cache-Control private, no-store, and attachment disposition for documents. Secretary access uses the selected manifest revision.

### M1 routes in both apps

| Method and path | Group / policy | Request → response |
|---|---|---|
| GET /up | Public health | → Status only. |
| GET / | Guest or staff web | → Entry page. |
| GET /login | Guest web | → Staff login. |
| POST /login | Guest web, Fortify throttle | Email, password → staff dashboard redirect and rotated application session. |
| POST /logout | Staff web | → Entry redirect and cleared authenticated state. |
| GET /dashboard | Staff web, verified user | → Starter dashboard. |
| POST /locale | Web, guest or staff | Locale zh-CN or en → cookie and return to current page. |
| GET /email/verify | Staff web | → Verification prompt. |
| GET /email/verify/{id}/{hash} | Staff web, signed/throttled | Staff public ULID and signed verification parameters → verified account redirect. |
| POST /email/verification-notification | Staff web, throttled | → Fortify verification response. |
| GET, POST /user/confirm-password | Staff web | GET confirmation page, POST password → intended route on success. |
| GET /user/confirmed-password-status | Staff web | → Confirmation freshness boolean. |
| GET /settings | Staff web | → /settings/profile redirect. |
| GET, PATCH /settings/profile | Staff web, own account | GET profile form, PATCH name/email → validation or redirect. |
| DELETE /settings/profile | Staff web, verified own account | Current password → account deletion and redirect. |
| GET /settings/security | Staff web, verified own account, password confirmed | → Password settings. |
| GET /settings/appearance | Staff web, verified own account | → Language settings. |
| PUT /settings/password | Staff web, verified own account, throttled | Current/new/confirmation passwords → redirect. |
| GET /admin/diagnostics | Staff web, A | → Sanitized version, runtime, migrations, recent error IDs/classes and config checks. |

## Check Collect (M2)

### Member and receipt routes

| Method and path | Group / policy | Request → response |
|---|---|---|
| GET /s/ | Member read, public | → Fictional-data placeholder for the M1 smoke. |
| GET /s/{slug} | Member read, active location | → Create-only landing, no existing records. |
| POST /s/{slug}/drafts | Member write, active location | → Draft ULID and 24-hour draft grant cookie. Throttle 10/IP/hour and 200/location/day. |
| GET /s/drafts/{id} *(proposal)* | Member read, same-check draft or applicable correction grant | → Token-free draft or pending-version form with purpose choices, configured required sides and owned upload metadata. |
| PATCH /s/drafts/{id} *(proposal)* | Member write, same-check draft or correction grant | Check fields and expected_revision → authorized draft/pending version snapshot. Fields include member/payer/contact, check date/number, amount decimal string, predefined purpose and notes. |
| POST /s/drafts/{id}/images/{side} | Member write, same-check draft/correction grant, max six per side | Multipart JPEG/PNG/WebP, ≤8 MB, ≤24 MP and shorter side ≥900 px → normalized JPEG slot, dimensions and SHA-256. Select pending version during correction. |
| GET /s/drafts/{id}/images/{side} *(proposal)* | Member read, same-check grant and version | → Own normalized photo with no-store and full authorization on Range. |
| POST /s/drafts/{id}/review | Member write, same-check draft/correction grant | → Server review display strings, both purpose labels, amount, image hashes and review_digest. |
| POST /s/drafts/{id}/submit | Member write, same-check grant or valid receipt-lineage replay | Idempotency-Key, review_digest, signature_png, intent=true → receipt and 24-hour grant. 409 if review digest changed. Correction promotes pending version, images and new evidence together. |
| GET /s/receipts/{id} *(proposal)* | Member read, receipt grant for this check | → Reference and drop-box instruction. No acceptance or cleared-payment language. |
| GET /s/c/{token} | Member read, inert | → Continue page, Referrer-Policy no-referrer. No redemption on GET. |
| POST /s/c/redeem | Member write, valid unredeemed grant | Token in body → atomic redemption, scoped cookie, old grants revoked, 303 to token-free URL. |
| POST /s/replacements/{id}/drafts *(proposal)* | Member write, matching replacement grant | → New draft/grant linked by replaces_check_id. Unique successor per predecessor. |

### Collector, custody and amendments

These paths are proposals. Staff mutation request fields below supplement expected_revision on updates. Check-number and amount protections apply to every principal. The lifecycle, side effects and guard order follow §5.4 and §12.3.

| Method and path | Group / policy | Request → response |
|---|---|---|
| GET /collector/checks | Staff web, C/A | Query status/custody/verification/purpose/date/amount/batch/member/payer and pagination → workspace rows and counters. Natural check-number sort, then ULID. |
| GET /collector/checks/{id} | Staff web, C/A and authorized record | → Record and permitted actions, evidence, photo slots and history for the drawer. |
| GET /collector/checks/new | Staff web, C/A | → Quick-entry form and purpose choices. |
| POST /collector/checks | Staff web, C/A | Staff fields, receipt/verification, evidence and optional reasoned override or predecessor → audited quick-entry snapshot. |
| PATCH /collector/checks/{id}/purpose | Staff web, C/A, mutable check | Predefined category or custom label → validated update or correction staging if material. |
| PATCH /collector/checks/{id}/notes | Staff web, C/A, mutable check | Notes/staff notes → revised snapshot with audit. |
| POST /collector/checks/{id}/images/{side} | Staff web, C/A, mutable check | Multipart upload → normalized image slot for target version. |
| POST /collector/checks/{id}/custody | Staff web, C/A, custody guard | Next custody and reason when required → revised snapshot and audit. |
| POST /collector/checks/{id}/verification | Staff web, C/A, received check | Verification and discrepancy note if relevant → revised snapshot. Detach from any open batch atomically. |
| POST /collector/checks/{id}/transition | Staff web, C/A, transition guards | Target, reason and affected fields where required → revised snapshot for hold, correction, replacement, accept, return or cancel. |
| POST /collector/checks/{id}/versions | Staff web, C/A, mutable correction | Proposed version data and evidence for staff changes → pending or promoted version, as authorized by evidence rules. |
| POST /collector/checks/{id}/grants | Staff web, C/A | Correction/replacement purpose and reason → one grant link/QR. No token in logs. |
| POST /collector/checks/{id}/duplicate/dismiss | Staff web, C/A | Reason → resolved advisory duplicate flag and audit. |
| GET /collector/checks/{id}/files/{slot} | Staff web, C/A, parent and checked slot | → Check photo or acknowledgment/signature attachment. Collector direct check files apply before submitted-batch ownership. |
| POST /admin/batches/{id}/amendments | Staff web, A, submitted batch | Amendments (field and before/after), reason → insert-only changes and published amended report revision, pending handover. |
| GET, POST /admin/purposes | Staff web, A | GET categories; POST bilingual label/sort/active → category. |
| PATCH /admin/purposes/{id} | Staff web, A | Category edits → current category; prepared manifests retain frozen labels. |
| GET, POST /admin/locations | Staff web, A | GET locations; POST name/active/required sides → location and generated slug. |
| PATCH /admin/locations/{id} | Staff web, A | Names/flags → updated location; existing check side requirements stay snapshotted. |
| GET, POST /admin/users | Staff web, A | GET role and account list; POST fictional or provisioned staff fields and role → account. Credential provisioning protocol open (Q1). |
| PATCH /admin/users/{id} | Staff web, A | Role/account update → audit and updated account. Account lifecycle details open (Q1). |

### Batch, report revision and exports

These paths are proposals. C/A sees open, prepared and submitted batches. S sees submitted batches and manifest-derived records and evidence. Only C/A performs regular batch mutations. Changing membership checks both source/target revisions, and a move increments both batch revisions plus any required check revision.

| Method and path | Group / policy | Request → response |
|---|---|---|
| GET /collector/batches | Staff web, C/A | Filters → batch list and count/total/date ranges. |
| POST /collector/batches | Staff web, C/A | Title, printed heading, notes, location → new open batch. |
| GET /collector/batches/{id} | Staff web, C/A | → Batch, members, revisions and permitted actions. |
| PATCH /collector/batches/{id} | Staff web, C/A, open batch | Title/heading/notes, expected_revision → revised batch. |
| POST /collector/batches/{id}/checks | Staff web, C/A, open batch and eligible unbatched check | Check ULID and expected revisions → add and bump. |
| DELETE /collector/batches/{id}/checks/{checkId} | Staff web, C/A, open batch | Expected revisions → remove and bump. |
| POST /collector/batches/{id}/checks/{checkId}/move | Staff web, C/A, both batches open | Destination batch ULID and source/destination/check revisions → move and bump both batches. |
| POST /collector/batches/{id}/prepare | Staff web, C/A, nonempty open batch | Expected revision, Idempotency-Key (Q6) → frozen manifest and persisted PDF revision, prepared batch. |
| POST /collector/batches/{id}/reopen | Staff web, C/A, prepared batch | Reason and expected revision → open batch and invalidated PDF revision. |
| POST /collector/batches/{id}/submit | Staff web, C/A, prepared batch | Expected revision, selected signed-paper revision, confirmation and Idempotency-Key (Q6) → immutable handover row, submitted batch. Compare the stored hash/frozen report only. |
| POST /collector/batches/{id}/reports/{revision}/handover | Staff web, handover policy for an amended revision (Q4) | Selected revision and confirmation → append immutable handover row; new default for S. |
| GET /secretary/batches | Staff web, S/A | Search/filters → submitted batch list. |
| GET /secretary/batches/{id} | Staff web, S/A, submitted batch | Optional selected revision → manifest-derived details and revision list. Default latest explicitly handed-over revision. |
| GET /batches/{id}/reports/{revision}/print | Staff web, authorized batch revision | → Print HTML from the selected frozen manifest. |
| GET /batches/{id}/reports/{revision}/pdf | Staff web, authorized batch revision | → Persisted report PDF, SHA-256 presented separately. |
| GET /batches/{id}/reports/{revision}/xlsx | Staff web, authorized batch revision | → Typed XLSX from manifest, including totals and metadata. |
| POST /batches/{id}/reports/{revision}/archive | Staff web, authorized batch revision | → Audited, streamed ZIP from private temporary storage with report, records, manifest, evidence and checksum list. |
| GET /batches/{id}/reports/{revision}/rows/{checkId}/files/{slot}/{sha256} | Staff web, authorized batch revision and exact manifest row/slot/hash | → Authorized image, signature or evidence with no-store and Range authorization. |

## Service Desk (M3)

### Console, guided registration and documents

All paths except POST /console/sessions/{id}/screen are proposals. Employee state changes require the authorized active session. Admin intervention uses the recorded reason required by §11. The kiosk alone submits a visitor signature.

| Method and path | Group / policy | Request → response |
|---|---|---|
| GET /console | Staff web, E/A | → Console shell, workstation picker and authorized selection. |
| GET /console/workstations | Staff web, E/A | → Workstations with online/stale/offline and current session authority. |
| POST /console/workstations | Staff web, A | Name → workstation ULID. |
| POST /console/workstations/{id}/pairings | Staff web, A | → One 8-character pairing code, 10-minute expiry. |
| DELETE /console/workstations/{id}/pairing | Staff web, A | → Device token revoked and audited. |
| POST /console/workstations/{id}/sessions | Staff web, E/A, idle workstation | → New active session with incremented generation. |
| POST /console/workstations/{id}/takeover | Staff web, A | Reason and expected revision → end previous/start new session, or conflict. |
| GET /console/sessions | Staff web, E own; A all | Filters/pagination → session history. |
| GET /console/sessions/{id} | Staff web, E own; A all | → Authorized session/history page or snapshot (Q2). |
| GET /console/sessions/{id}/state | Staff web, E own; A all | If-None-Match/revision → revisioned snapshot or 304. |
| GET /console/sessions/{id}/draft | Staff web, E own; A all | → Screen ID, draft_seq and current draft snapshot. |
| POST /console/sessions/{id}/screen | Staff web, E own; A under intervention rules | expected_revision, type, payload → new screen ULID, empty draft/response and bumped revision. |
| POST /console/sessions/{id}/end | Staff web, E own; A others with reason | Expected revision and reason when required → session end, generation increment and welcome. |
| POST /console/sessions/{id}/reset | Staff web, E own; A under intervention rules | Expected revision → reset kiosk. Distinction from end/welcome open (Q1). |
| POST /console/sessions/{id}/registrations | Staff web, E own; A successor after a completed registration | Expected revision and optional previous completed registration ULID → collecting registration and guided screen. |
| POST /console/registrations/{id}/transition | Staff web, authorized session | Expected revision, action and note/reason as required → authorized state under §4.4. Includes request correction, approve, present document, complete and cancel. |
| POST /console/registrations/{id}/resume | Staff web, authorized active session | Expected revision → original guided state with fresh screen_id, clears paused. |
| POST /console/registrations/{id}/documents | Staff web, authorized session, confirmed registration | Expected revision, confirmed submission version, Idempotency-Key (Q6) → immutable reviewed PDF hash and version. |
| GET /console/registrations/{id}/documents | Staff web, E own; A all | → Document versions and evidence metadata including signed superseded artifacts. |
| GET /console/documents/{id}/files/{slot} | Staff web, E own; A all, parent registration | Slot reviewed PDF, signed derivative or evidence → authorized file. No signature mutation. |
| GET, POST /console/external-apps | Staff web, E/A read; A create | GET configured applications; POST key, labels, URL, origin, mode/status/note → application. |
| PATCH /console/external-apps/{key} | Staff web, A | Edits → configured app. Live secrets and hosts remain local config. |
| POST /console/sessions/{id}/external-completion | Staff web, E own; A under intervention rules | Screen ID, expected revision and manual completion → authorized audited snapshot. |

### Kiosk and external form

| Method and path | Group / policy | Request → response |
|---|---|---|
| GET /kiosk | Kiosk web, pairing or paired shell | → Shell without visitor data in Inertia props or storage. |
| POST /kiosk/pair | Kiosk web, valid unconsumed code | Pairing code → atomic one-time consume/token rotation, device cookie, session-free welcome. |
| GET /kiosk/state | Kiosk web, paired device | If-None-Match → 304 or active snapshot; idle returns generation/welcome, no-store. ETag includes workstation identity, generation and revision (0 when idle). |
| PUT /kiosk/screens/{screen_id}/draft | Kiosk web, current active screen with no response | seq, values → latest draft_seq, no revision bump. Non-current screen → 409. |
| POST /kiosk/screens/{screen_id}/response | Kiosk web, paired/current active screen and matching state | Idempotency-Key plus validated response → response/revision or 409. Sign response includes document ULID/hash, drawn PNG and explicit intent. |
| GET /kiosk/documents/{id}/files/{slot} *(proposal)* | Kiosk web, paired device, active generation and current screen grant | Generation and file slot → authorized private file including Range, no-store. |
| POST /kiosk/screens/{screen_id}/external-launch *(proposal)* | Kiosk web, paired/current external screen | → Single-use launch state/URL, or return-pending after restart. |
| GET /mock-form *(proposal)* | Separate mock origin | → Fictional local form for iframe isolation. |

## Migration ownership

Names below are logical migration units. Final timestamps and cross-slice prerequisites must be fixed at review (Q5). Each app owns an independent database. Every foreign key into a submitted Check Collect record is restrictive.

| App / owning slice | Migration | Columns and invariants |
|---|---|---|
| Both / M1 | Users and sessions | Laravel accounts, password reset token storage and sessions. No public reset, registration, passkey or two-factor routes. |
| Both / M1 | User public IDs | Unique staff ULID for client props and signed verification links. Backfill existing staff. |
| Both / M1 | Staff roles | Constrained role column (SD employee/admin, CC collector/secretary/admin). |
| Both / M1 | Cache | Laravel cache/cache_locks, including staff throttles. |
| Both / M1 | Idempotency | The security-tables migration owns principal_type, principal_id, action, resource_public_id, key, request_fingerprint, nullable response and created_at/expires_at. A null response marks a pending reservation. Unique (scope, key). |
| Both / M1 | Audit | Actor type/id, action, subject type/public ID, allowlisted changes JSON, reason, request ID, timestamp. Abort update and delete. |
| CC / M2 domain | Locations | Public ULID, name, unique random 10-character slug, active/front_required/back_required. |
| CC / M2 domain | Purpose categories | Bilingual labels, active, sort. |
| CC / M2 domain | Batches | Public ULID, code, title, report_heading, notes, location FK, status, revision, report_revision, prepared_at, submitted_at/by, submitted_report_revision. |
| CC / M2 domain | Checks | Public ULID, location, source, creator, digital status, custody and verification/verification_note. Member/payer/contact, string check number and its sort key, check date, integer cents, purpose/custom purpose, notes/staff notes. Nullable indexed batch FK, unique nullable replaces_check_id, duplicate linkage and dismissed_by. Side requirements snapshot, current version/evidence, submitted and accepted timestamps/by, revision. |
| CC / M2 domain | Check versions | Check, version, material/non-material JSON, pending/current/superseded, creator type/id and timestamp. Candidate unique (check_id, version). |
| CC / M2 domain | Check images | Check and check_version, side, private path, SHA-256, MIME, width/height/bytes, pending/current/superseded, uploader type/id and timestamp. |
| CC / M2 domain | Evidence | Check and version, member_ack/staff_attestation, review_digest, canonical payload, signature path/SHA-256, intent, signed_at, attested_by, superseded_at/reason. Checks link to current evidence. |
| CC / M2 member | Member grants | Check, draft/receipt/correction/replacement kind, token hash, expiry, redemption/revocation timestamps and receipt lineage (Q7). |
| CC / M2 batches | Batch reports | Batch, report_revision, original/amended kind, frozen manifest and hash, private PDF and hash, generated_at, invalidated_at/reason. Unique (batch_id, report_revision). |
| CC / M2 batches | Batch amendments | Batch, check public ULID, field, before/after, reason, by/at. Insert-only. |
| CC / M2 batches | Batch handovers | Batch, report_revision, submitted_by/at, confirmation text, selected revision. Insert-only, unique (batch_id, report_revision). |
| CC / M2 batches | Submitted ownership triggers | Old and new ownership checks below. Install after creating all involved tables. |
| SD / M3 core | Workstations | Public ULID, name, device token hash, paired_at, last_seen_at, session_generation and active session FK. Pairing data resides in workstation_pairings. |
| SD / M3 core | Workstation pairings | Workstation FK, code hash, expires_at, consumed_at. Atomic one-use consume under a write transaction. |
| SD / M3 core | Service sessions | Public ULID, workstation, generation, employee, active/ended, revision, screen/draft/response JSON, draft_seq, started_at, ended_at and end_reason. |
| SD / M3 core | Session events | Session, seq, actor, type, allowlisted data JSON and timestamp. |
| SD / M3 guided | Registrations | Public ULID, session, state, revision, paused, nullable previous_registration_id. Single open registration per session. |
| SD / M3 guided | Registration submissions | Registration, version, immutable data JSON, submitted_at, review_status/note. Candidate unique (registration_id, version). |
| SD / M3 guided | Agreement documents | Public ULID, registration, version, submission_version, prepared/superseded/signed/signed_superseded, reviewed and signed private paths/hashes, certificate JSON. |
| SD / M3 guided | Signatures | Unique document reference, document SHA-256, private image path and SHA-256, intent, signed_at, workstation/session and UA hash. No reusable profile signature. |
| SD / M3 external | External apps | Key, zh/en names, URL/origin, iframe/top_level, active/blocked, note. External launch consumption needs durable screen-scoped state (Q10). |

Expired CC draft purge order is idempotency → grants → images and their files → versions → evidence → check. Finalized records retain historical evidence. Final-file artifact publication follows §12.1 (generate in private temp, hash, move into a unique final path, then commit conditional transitions, audit, references and idempotency together).

## SQLite trigger SQL

The release migration creates these triggers after their tables. An UPDATE of an existing row checks old ownership even when batch_id or check_id changes. An incoming association checks new ownership even if the previous association was empty or open. INSERT of a new amended report and handover remains possible under the respective application policy. Tests must exercise both permitted and rejected direct writes on file-backed SQLite.

```sql
CREATE TRIGGER audit_events_no_update
BEFORE UPDATE ON audit_events
BEGIN
    SELECT RAISE(ABORT, 'audit events are append-only');
END;

CREATE TRIGGER audit_events_no_replace
BEFORE INSERT ON audit_events
WHEN EXISTS (SELECT 1 FROM audit_events WHERE id = NEW.id)
BEGIN
    SELECT RAISE(ABORT, 'audit events are append-only');
END;

CREATE TRIGGER audit_events_no_delete
BEFORE DELETE ON audit_events
BEGIN
    SELECT RAISE(ABORT, 'audit events are append-only');
END;

-- Check Collect only.
CREATE TRIGGER checks_submitted_no_update
BEFORE UPDATE ON checks
WHEN EXISTS (
    SELECT 1 FROM batches b WHERE b.id = OLD.batch_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER checks_submitted_no_delete
BEFORE DELETE ON checks
WHEN EXISTS (
    SELECT 1 FROM batches b WHERE b.id = OLD.batch_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER checks_submitted_no_attach_insert
BEFORE INSERT ON checks
WHEN EXISTS (
    SELECT 1 FROM batches b WHERE b.id = NEW.batch_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER checks_submitted_no_attach_update
BEFORE UPDATE OF batch_id ON checks
WHEN EXISTS (
    SELECT 1 FROM batches b WHERE b.id = NEW.batch_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER check_versions_submitted_no_update
BEFORE UPDATE ON check_versions
WHEN EXISTS (
    SELECT 1 FROM checks c JOIN batches b ON b.id = c.batch_id
    WHERE c.id = OLD.check_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER check_versions_submitted_no_delete
BEFORE DELETE ON check_versions
WHEN EXISTS (
    SELECT 1 FROM checks c JOIN batches b ON b.id = c.batch_id
    WHERE c.id = OLD.check_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER check_versions_submitted_no_attach_insert
BEFORE INSERT ON check_versions
WHEN EXISTS (
    SELECT 1 FROM checks c JOIN batches b ON b.id = c.batch_id
    WHERE c.id = NEW.check_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER check_versions_submitted_no_attach_update
BEFORE UPDATE ON check_versions
WHEN EXISTS (
    SELECT 1 FROM checks c JOIN batches b ON b.id = c.batch_id
    WHERE c.id = NEW.check_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER check_images_submitted_no_update
BEFORE UPDATE ON check_images
WHEN EXISTS (
    SELECT 1 FROM checks c JOIN batches b ON b.id = c.batch_id
    WHERE c.id = OLD.check_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER check_images_submitted_no_delete
BEFORE DELETE ON check_images
WHEN EXISTS (
    SELECT 1 FROM checks c JOIN batches b ON b.id = c.batch_id
    WHERE c.id = OLD.check_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER check_images_submitted_no_attach_insert
BEFORE INSERT ON check_images
WHEN EXISTS (
    SELECT 1 FROM checks c JOIN batches b ON b.id = c.batch_id
    WHERE c.id = NEW.check_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER check_images_submitted_no_attach_update
BEFORE UPDATE ON check_images
WHEN EXISTS (
    SELECT 1 FROM checks c JOIN batches b ON b.id = c.batch_id
    WHERE c.id = NEW.check_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER evidence_submitted_no_update
BEFORE UPDATE ON evidence
WHEN EXISTS (
    SELECT 1 FROM checks c JOIN batches b ON b.id = c.batch_id
    WHERE c.id = OLD.check_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER evidence_submitted_no_delete
BEFORE DELETE ON evidence
WHEN EXISTS (
    SELECT 1 FROM checks c JOIN batches b ON b.id = c.batch_id
    WHERE c.id = OLD.check_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER evidence_submitted_no_attach_insert
BEFORE INSERT ON evidence
WHEN EXISTS (
    SELECT 1 FROM checks c JOIN batches b ON b.id = c.batch_id
    WHERE c.id = NEW.check_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER evidence_submitted_no_attach_update
BEFORE UPDATE ON evidence
WHEN EXISTS (
    SELECT 1 FROM checks c JOIN batches b ON b.id = c.batch_id
    WHERE c.id = NEW.check_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER batches_submitted_no_update
BEFORE UPDATE ON batches
WHEN OLD.status = 'submitted'
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER batches_submitted_no_delete
BEFORE DELETE ON batches
WHEN OLD.status = 'submitted'
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER batch_reports_submitted_no_update
BEFORE UPDATE ON batch_reports
WHEN EXISTS (
    SELECT 1 FROM batches b WHERE b.id = OLD.batch_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER batch_reports_submitted_no_delete
BEFORE DELETE ON batch_reports
WHEN EXISTS (
    SELECT 1 FROM batches b WHERE b.id = OLD.batch_id AND b.status = 'submitted'
)
BEGIN
    SELECT RAISE(ABORT, 'submitted_batch_immutable');
END;

CREATE TRIGGER batch_amendments_no_update
BEFORE UPDATE ON batch_amendments
BEGIN
    SELECT RAISE(ABORT, 'batch_amendments_append_only');
END;

CREATE TRIGGER batch_amendments_no_delete
BEFORE DELETE ON batch_amendments
BEGIN
    SELECT RAISE(ABORT, 'batch_amendments_append_only');
END;

CREATE TRIGGER batch_handovers_no_update
BEFORE UPDATE ON batch_handovers
BEGIN
    SELECT RAISE(ABORT, 'batch_handovers_append_only');
END;

CREATE TRIGGER batch_handovers_no_delete
BEFORE DELETE ON batch_handovers
BEGIN
    SELECT RAISE(ABORT, 'batch_handovers_append_only');
END;

```

## Canonical JSON and digests

§5.6 requires UTF-8 JSON with sorted keys, integers only, and no insignificant whitespace. The details below are proposed for review under Q6.

1. Start with a typed JSON tree. Reject invalid UTF-8, duplicate object keys, floats, and integers outside the interoperable safe range (−9007199254740991 to 9007199254740991). Preserve strings as strings, including check numbers, and preserve the distinction between empty objects and empty arrays. Validate against the relevant DTO before encoding.
2. Keep array order. Sort each object's keys by unsigned UTF-8 byte order recursively. Do not case-fold or Unicode-normalize keys or values. Normalize an integer zero to 0 and emit all integers in base 10, with a leading minus only for negatives.
3. Serialize without spaces or a BOM. Emit true, false and null as JSON literals. Emit UTF-8 characters and slashes directly. Escape double quotes, backslashes and JSON control characters only, using the short escapes where defined and lowercase hexadecimal otherwise.
4. Hash the exact serialized bytes using SHA-256 and encode the digest as lowercase hex. Preserve manifest row order from check_number_sort and then public ULID. Use exact manifest bytes for the manifest hash and exact review display payload bytes for review_digest.

| Input JSON | Canonical UTF-8 JSON | SHA-256 |
|---|---|---|
| {"purpose":"捐款","amount_cents":12345,"check_number":"000073"} | {"amount_cents":12345,"check_number":"000073","purpose":"捐款"} | e75c4eb597332ffbfb154c053efeb0449240653f8e288b998738fda8c9036809 |
| {"z":[3,{"b":true,"a":null}],"a":{},"m":[]} | {"a":{},"m":[],"z":[3,{"a":null,"b":true}]} | 871f26405ca4f27f481e9a064019d69c5d82668d268144dcfb5c04168549d95f |
| {"中文":"演示\n签名/证据","A":-1,"a":0} | {"A":-1,"a":0,"中文":"演示\n签名/证据"} | 8456e9f2dbdc396571087088b74bcd7ad736967afd785d1dc1b794c1bcf0be23 |

The batch manifest has batch, rows, totals and amendments (for amended reports). Batch display fields are public_id, code, title, report_heading, notes, location, report_revision and kind. Rows have seq, check public_id, member_name, payer_name, string check_number, check_date, amount_cents, purpose_label_zh, purpose_label_en, custom_purpose and notes. Freeze evidence ID/type, review_digest and canonical acknowledgment payload, both photo slots with their hashes and the signature slot/hash. Totals carry count, amount_cents, date_from and date_to. The secretary selects a revision. Read and download from that revision's manifest. At formal submit, compare the stored manifest hash and keep the selected revision in an immutable handover row.

### Idempotency scopes

Scope is (principal type, stable principal ID, action, resource public ULID). Its key is unique for 24 hours. Reserve in a short BEGIN IMMEDIATE transaction before rendering. Reauthorize completed replays, return the same stored response for the same fingerprint, and reject the same key in the same scope with a different fingerprint with 422. Transition, audit and completed result commit together. M1 pending matches return 409 with Retry-After: 1. Review the action labels and reservation recovery in Q6–Q8.

| Operation | Principal type and ID | Action and resource |
|---|---|---|
| CC member submit / correction submit | Member grant lineage, including the matching receipt replay grant | member.submit, check ULID. Check/version distinction for a new correction grant is open (Q7). |
| SD kiosk response including guided signature | Workstation device principal | kiosk.response, current screen ULID. Signature additionally unique by document version. |
| CC batch prepare *(proposal)* | Staff account | batch.prepare, batch ULID. |
| CC batch submit or amended handover *(proposal)* | Staff account | batch.submit or batch.handover, batch ULID. One handover per report revision regardless of key. |
| CC amendment publication *(proposal)* | Admin account | batch.amend, batch ULID. |
| SD reviewed document prepare *(proposal)* | Staff account | registration.prepare_document, registration ULID. |

## Shared TypeScript shapes for console, kiosk and mirror

These types describe the common envelope. Unknown screen-specific DTO fields remain open (Q9). A wire decimal string and an integer number of cents are distinct types. Runtime validation still enforces ULIDs, bounds, versions and discriminator-dependent structure.

```ts
type PublicId = string;
type UtcTimestamp = string;
type Sha256Hex = string;
type Revision = number;
type Sequence = number;
type JsonValue = null | boolean | number | string | JsonValue[] | { [key: string]: JsonValue };
type JsonObject = { [key: string]: JsonValue };

type ScreenType =
    | 'welcome'
    | 'waiting'
    | 'text'
    | 'document'
    | 'info_request'
    | 'confirmation'
    | 'signature'
    | 'external_app'
    | 'completion';

type ScreenOrigin = 'manual' | 'guided';
type DocumentVersionRef = { document_public_id: PublicId; sha256: Sha256Hex };
type SignaturePayload = DocumentVersionRef & { intent_text?: string };

// Document-grant casing, other per-screen fields and location of origin are Q9.
type ScreenPayloads = {
    [Kind in Exclude<ScreenType, 'signature'>]: JsonObject;
} & { signature: SignaturePayload };

type Screen<Kind extends ScreenType = ScreenType> = {
    [K in Kind]: {
        screen_id: PublicId;
        type: K;
        payload: ScreenPayloads[K];
        presented_at: UtcTimestamp;
        origin?: ScreenOrigin;
    };
}[Kind];

type WelcomeState = { generation: number; screen: Screen<'welcome'> };

type ActiveState = {
    generation: number;
    revision: Revision;
    screen: Screen;
    draft_seq: Sequence;
    draft?: JsonObject | null;
    response?: JsonObject | null;
};

type KioskState = WelcomeState | ActiveState;
type DraftWrite = { seq: Sequence; values: JsonObject };
type DraftSnapshot = { screen_id: PublicId; draft_seq: Sequence; draft: JsonObject | null };

type PresentScreen = {
    [K in Exclude<ScreenType, 'signature'>]: {
        expected_revision: Revision;
        type: K;
        payload: ScreenPayloads[K];
    };
}[Exclude<ScreenType, 'signature'>];

type SignedResponse = DocumentVersionRef & { signature_png: string; intent: true };
type WorkstationPresence = 'online' | 'stale' | 'offline';

type RegistrationState =
    | 'collecting'
    | 'under_review'
    | 'correction_requested'
    | 'awaiting_confirmation'
    | 'confirmed'
    | 'agreement_prepared'
    | 'document_review'
    | 'awaiting_signature'
    | 'signed'
    | 'completed'
    | 'cancelled';

type MirrorState = { state: KioskState; draft?: DraftSnapshot };
```

Console and kiosk share renderer components with the mirror. The mirror is read-only. Kiosk snapshots stay in memory and carry no staff-only data. The kiosk uses a single in-flight poll, 750 ms cadence, 1–5 s error backoff and a blank overlay after 10 s without a successful poll. A fresh snapshot is required on generation change, BFCache restore and visibility return. The kiosk clears state, revokes blobs and destroys PDF.js documents when the visitor session changes.

## Questions for root review

- **OPEN QUESTION Q1**. Which proposed route paths, methods and split between page and JSON routes should freeze? Confirm admin account provisioning, how kiosk reset differs from session end, draft URL shape and whether any admin capability needs a separate history/audit route.
- **OPEN QUESTION Q2**. Specify error envelopes for validation, auth/resource denial, stale revisions/screen IDs and retryable reservation conflicts. Specify redirect, Inertia and JSON status contracts, pagination/filter keys and the grant-bound image/download error codes beyond those named in the architecture.
- **OPEN QUESTION Q3**. §12.3 requires cancellation of a replacement-required predecessor when it was never received. §5.4 omits replacement_required from the cancellation transition. Confirm this transition and whether the flag may start a second successor if an earlier successor was cancelled.
- **OPEN QUESTION Q4**. Confirm who files the amended handover, whether C can retrieve a submitted check file via a manifest slot, and which roles can see the contents of an amended report pending handover. §12.3 and §11 require explicit handover before S defaults to it.
- **OPEN QUESTION Q5**. Confirm migration order and ownership for tables spanning multiple CC slices, and DB encodings for ULIDs, UTC, JSON, nullable snapshots and role data. Decide public identifiers for evidence and categories and whether ETags can use the workstation ULID to satisfy §3 while preserving the §12.4 shape. Confirm schema uniqueness for pending/current versions, reports, open registrations and active sessions. Include a direct INSERT OR REPLACE test for submitted rows and confirm whether every connection needs recursive_triggers for the chosen indexes.
- **OPEN QUESTION Q6**. Freeze canonical encoding choices, inclusion/omission of null fields, numeric bound, decoded-payload handling and exact review DTO fields. Confirm proposed critical routes using Idempotency-Key, exact key syntax/length and fingerprint treatment for binary uploads (hash and slot versus canonical encoded bytes).
- **OPEN QUESTION Q7**. Define grant lineage and principal identity after rotation and re-acknowledgment, correction and replacement expiry, and token-free receipt/correction URLs. Confirm whether redemption and successor creation share the same grant type and how to scope a second acknowledgment on the same check.
- **OPEN QUESTION Q8**. Define the pending reservation response and bounded wait behavior, retry ownership after process failure or final-file cleanup, and which failure responses are stored. Confirm cookie/auth header precedence on a replay and response/body size limits.
- **OPEN QUESTION Q9**. Freeze the per-screen payload and response schemas, intent text and document-grant encoding, staff versus kiosk state fields, conflict snapshot schema and where origin is serialized. Confirm whether manual interruption pauses correction_requested too, since its screen is another info_request.
- **OPEN QUESTION Q10**. Specify durable storage for external-launch consumption and resume state, the origin and sandbox allowlist, external-app config editability versus local env, and the staff-triggered return event or support procedure. Confirm the kiosk binding for a token rotated mid-poll.
- **OPEN QUESTION Q11**. Define when staged correction photos become visible to C, what nonmaterial edits are allowed before a version is promoted, and precise fields included in each display string, review digest and manifest. Confirm the order for purging versions versus evidence if a restrictive FK is chosen.
- **OPEN QUESTION Q12**. Confirm how an amendment delta that affects the displayed amount/purpose interacts with immutable signed evidence and whether a revised physical handover can proceed without a new acknowledgment in each case.


## Root resolutions (2026-12-01) — binding; these answer Q1–Q12 and override the draft where they differ

- **R1 (Q1) Routes**
  - The proposed paths and methods are frozen as drafted. Rows marked *proposal* become binding.
  - **Admin accounts:** provisioned by `DemoSeeder` and an artisan command `tds:user:create {email} {role}` that prints a one-time password. The POC has no user-management UI. Categories and locations (CC) and external apps (SD) do get admin pages.
  - **Kiosk reset vs session end:**
    - *End session* sets the session to `ended`, increments `session_generation`, and returns the kiosk to welcome.
    - *Reset kiosk* also works with no active session: it increments `session_generation` (forcing every kiosk client to blank and refetch) and records a `session_event`/audit entry.
  - The draft URL shape is frozen as drafted.
  - Each app gets an admin-only, read-only `GET /admin/audit` (filterable list). No other history routes.
- **R2 (Q2) Errors and listings**
  - **JSON error envelope:** `{"error":{"code":"E-…","message":"<localized>","fields":{…}?,"snapshot":{…}?}}`.
  - **Validation:** Laravel's standard 422 `{message, errors}` on both Inertia and JSON routes.
  - **Status codes:**
    - 401 unauthenticated;
    - **404 for any resource outside the caller's scope** (kiosk, member grant, secretary, file routes), so the API never reveals whether something exists;
    - 403 only for an authenticated staff role lacking a capability on a resource it may know about;
    - 409 stale revision or `screen_id`, with `snapshot` set to the caller's current state;
    - 409 + `Retry-After: 1` with `E-IDEMP-PENDING` for a pending reservation;
    - 413 too large; 415 unsupported type; 429 rate limited.
  - **Inertia page actions:** redirect back with flash messages.
  - **Listings:** `page` and `per_page` (≤ 100), `sort=<field>|-<field>`, `filter[<key>]=<value>`.
- **R3 (Q3) Replacement**
  - `replacement_required → cancelled` is **allowed** when `custody ≠ received`. This adds a row to the §5.4 table.
  - The uniqueness of `replaces_check_id` becomes a **partial unique index `WHERE status <> 'cancelled'`**. A new successor may be created only when the earlier one was cancelled.
- **R4 (Q4) Amended reports**
  - An **admin** creates the amendment.
  - The **collector** files the `batch_handovers` row for the amended revision (they print, sign and hand it over).
  - Collectors may retrieve files of submitted checks through manifest slots (read-only).
  - A pending amended revision is visible to admin, collector **and** secretary. The secretary sees it labelled `待移交的更正版`, while the default view stays on the last effective revision until its handover row exists.
- **R5 (Q5) Schema**
  - **Migration ownership:** the CC *domain* step owns every CC domain table; the SD *core* step owns every SD table. UI slices add **no** migrations without root approval.
  - **Encodings:**
    - ULIDs as 26-char TEXT;
    - timestamps as UTC TEXT `Y-m-d H:i:s` (Laravel default);
    - JSON columns as TEXT with `CHECK (json_valid(col))`;
    - roles and statuses as TEXT with CHECK constraints over the enum values.
  - Evidence and purpose categories get ULID `public_id`. ETags use the workstation `public_id`, in the shape `W/"{ws_public_id}.{generation}.{revision}"`.
  - **Uniqueness (partial unique indexes):**
    - one `current` and at most one `pending` `check_version` per check;
    - `batch_reports(batch_id, report_revision)`;
    - one non-terminal registration per session;
    - one `active` session per workstation.
  - **Every connection sets `PRAGMA recursive_triggers = ON`,** so REPLACE-induced deletes fire the delete triggers. Add a direct `INSERT OR REPLACE` test proving submitted rows can't be replaced.
- **R6 (Q6) Canonical JSON and idempotency keys**
  - UTF-8; object keys sorted by Unicode code point; no insignificant whitespace; non-ASCII emitted literally; `/` not escaped; **integers only**, within ±2^53−1, with floats rejected.
  - **Null fields are included** explicitly, never omitted, so the shape is stable.
  - Binary data never appears inside canonical JSON. Files are referenced by `sha256`.
  - The review DTO fields are frozen as drafted.
  - `Idempotency-Key`: 16–64 characters of `[A-Za-z0-9_-]`. Clients send a ULID.
  - **Multipart fingerprint:** canonical JSON of the non-file fields plus a sorted list `{field, sha256, size}` for each file.
- **R7 (Q7) Member grants**
  - Every grant has a `lineage_id` (ULID).
    - A `draft` grant starts a lineage.
    - A `receipt` grant inherits its submitting grant's lineage.
    - `correction` and `replacement` grants start a new lineage that references the check.
  - **Principal identity** for idempotency and authorization is the `lineage_id`, which stays stable across cookie rotation.
  - All grants expire after 24 h.
  - **Token-free URLs** after redemption: `/s/receipt` and `/s/fix`. The cookie identifies the grant.
  - `correction` and `replacement` grants share the redemption endpoint, and `kind` selects the flow.
  - A second acknowledgment on the same check is scoped by `(check_id, version)`. The idempotency scope includes the check version.
- **R8 (Q8) Idempotency reservations**
  - A pending reservation returns 409 + `Retry-After: 1`. The client retries at most 10 times.
  - A reservation is **stale after 120 s** (`locked_until`). After that the next request with the same scope and key takes over.
  - **Stored outcomes** are only 2xx responses and deterministic 4xx (409 stale, 422). 5xx and exceptions release the reservation without storing.
  - A replay re-authenticates the caller. The stored response is returned only within the same scope.
  - The stored body is ≤ 64 KB; larger responses store a redirect or reference.
  - Final-file cleanup on failure belongs to the request that rendered the file. Orphans are reaped by purge or reset (§12.1).
- **R9 (Q9) Screens**
  - Per-screen payload and response schemas are frozen as the TS shapes in this document.
  - The screen object carries `origin: 'guided' | 'manual'`.
  - **Intent text:** a fixed i18n key, plus the rendered zh and en text snapshotted into the signature or response record.
  - **Document grant:** the screen payload has `documents: [public_id]`.
  - The kiosk state contains only `{generation, revision, screen, draft_seq}`: no employee notes, history or other sessions. Staff state is the superset.
  - The conflict snapshot is the caller's own state shape.
  - The **pause rule also applies to `correction_requested`**, since its screen is a kiosk-action `info_request`.
- **R10 (Q10) External apps and kiosk binding**
  - Launch consumption is stored as `screen.launch_consumed_at` in the session JSON. The resume state is derived from it.
  - **A frame origin must appear in both** `external_apps.origin` and `TDS_KIOSK_FRAME_ORIGINS`.
  - Admins may edit an external app's name, mode and status, and its URL only if the URL's origin is in the env allowlist.
  - **Return paths:**
    - The staff "返回服务台" action presents a new screen; in iframe mode the kiosk regains control at its next poll.
    - `top_level` mode uses the documented Veyon procedure.
  - A device token that rotates or is revoked mid-poll → 401 → the kiosk shows the `需要重新配对` screen.
- **R11 (Q11) Corrections**
  - Staged (pending) correction photos are visible to collectors immediately, labelled `待确认`. They never enter a manifest until promoted.
  - **Non-material fields** (contact, notes, staff_notes) may be edited by collectors directly on the current version, audited, with no new version.
  - Display strings and digest fields are frozen as drafted.
  - **Purge order (corrects ARCHITECTURE §12.3):** idempotency keys → grants → image files and rows → **evidence → versions** → check. Evidence references versions.
- **R12 (Q12) Amendments to signed values**
  - Signed evidence is never altered.
  - An amendment may correct amount or purpose only to fix a recording error. It needs an admin reason.
  - The amended report flags each such row: `更正后金额/用途与信众签名确认内容不同（管理员更正）`.
  - A revised physical handover may proceed **without** a new member acknowledgment. Obtaining a fresh acknowledgment for amount changes is recommended in the user guide but not enforced in the POC.
