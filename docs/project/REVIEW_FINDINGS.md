# Review Findings Register

_Every review finding is recorded with severity, disposition and the resolving change/evidence. "Accepted" means the root agent verified the reasoning, not merely that a reviewer said so._

## Review 2.1 — Independent architecture review of ARCHITECTURE v0.1 (`5c7da9b`)

Reviewer: codex_personal / gpt-6.2-sol (xhigh), task `delegate-task:89b38f65`, 2026-12-01. Verdict: **Rework**. Root assessment: 18 findings accepted, 1 accepted with modification (D-007). Resolved in ARCHITECTURE v0.2.

| ID | Sev | Finding (short) | Disposition | Resolution in v0.2 |
|---|---|---|---|---|
| AR-01 | Critical | "Partial unique index on `checks.batch_id`" would allow only one check per batch; open→open moves excluded | **Accepted.** The root's error: a single nullable FK already guarantees at most one batch | §5.5 membership rules; nullable indexed FK; atomic add/move/remove guards |
| AR-02 | High | Custody conflated with verification; override could create an unbatchable accepted check; replacement/hold semantics ambiguous | Accepted | §5.4: separate `custody` and `verification` fields; full transition table with actor, guard and side effect; hold detaches from open batch; one successor per original; override removed from acceptance |
| AR-03 | High | Submitted payload not bound to what the member reviewed; corrections supersede before replacement exists | Accepted | §5.3: server-issued **review digest** over canonical display values, purpose label and image hashes; staged `pending` versions promoted atomically with new evidence; staff attestation as a distinct evidence type |
| AR-04 | High | Snapshot underspecified; views/exports could diverge from paper; PDF cannot contain its own hash | Accepted | §5.6 canonical **batch manifest**; all secretary views and exports derive from the manifest revision; PDF prints the *manifest* hash; the collector confirms the printed revision on submit |
| AR-05 | High | UPDATE-only guards miss DELETE and child tables; amendment publishing undefined | Accepted | §5.5: triggers on UPDATE and DELETE for checks, images, acknowledgments, batches and reports of submitted batches; restrictive FKs; append-only amendments; amended report = manifest + deltas; trigger tests on file-backed SQLite after `migrate:fresh` |
| AR-06 | High | Revision check-then-write race; long render inside transaction; idempotency semantics vague | Accepted | §3: conditional `UPDATE … WHERE revision=?`; render → temp file → short commit → publish; idempotency key scoped (principal, action, resource) + request fingerprint; re-authorized on replay; unique constraints for sign/finalize |
| AR-07 | High | Member loses access at submit (no lost-response recovery); correction link redemption undefined; "parked staff mode" unsafe | Accepted | §5.3: receipt-only access for 24 h; one-time correction-link redemption into a scoped HttpOnly credential with the URL scrubbed and earlier grants revoked; **parked mode removed** (staff use quick entry with staff attestation, or the member uses their own phone via a correction QR) |
| AR-08 | High | Cookies are shared across ports on the same host (session and XSRF collisions); CSRF for custom requests undefined | **Accepted (real bug).** RFC 6265 cookies ignore port | §3: per-app session cookie names; per-app CSRF transport not using the shared `XSRF-TOKEN` cookie name; member routes use a session-less group with an SameSite=Strict token cookie + Origin check + JSON-only; an acceptance test runs both apps in one browser |
| AR-09 | High | ETag collisions across visitors; reset only on a successful poll; history restore; pairing code consumption | Accepted | §4.1 atomic throttled pairing and credential rotation; §4.3 ETag includes the workstation session generation; heartbeat-loss blanking; visitor data never in Inertia props or history; `pageshow` revalidation; asset grants |
| AR-10 | High | Draft ordering; response vs screen-change race; missing confirmation and review gates | Accepted | §4.3 draft `seq`; §4.4 explicit `awaiting_confirmation`, `document_review` and `awaiting_signature` gates; every guided action is atomic on (session, screen, state, revision) |
| AR-11 | High | FPDI limits; a re-render changes the reviewed document | Accepted | §4.4: the evidence is the exact reviewed bytes plus a certificate; the signed derivative composition tool is **qualified in M1** (FPDI → qpdf/pdfcpu) before any fallback |
| AR-12 | High | ChMeetings URL needs sign-in; top-level return path undefined | Accepted | §4.5: SD-17 marked **blocked on owner**; a mock external form for demo continuity; minimal iframe sandbox; the console shows the exact Veyon action; VM and Veyon return proven early (M2 window) |
| AR-13 | High | "Own location" undefined; nested file authorization; ZIP plain fallback silently weakens protection | Accepted | §5.1: location scoping dropped (single location in the POC, documented); nested files authorized via parent + manifest revision; §5.6 archive encryption is an explicit choice with no silent fallback, and AES is probed in M1 |
| AR-14 | High | Upload limits incomplete; decoded memory unbounded; HEIC assumed | Accepted | §5.3: byte, pixel, count and rate caps; `getimagesize` pre-check before decode; supersede only after normalization; explicit unsupported-format recovery; real-device procedure (T-4) |
| AR-15 | High | Exception messages (e.g. `QueryException` SQL bindings) and audit before/after could leak | Accepted | §3: allowlisted audit fields; exception reporter replaces messages for DB/IO exceptions; Caddy access log without query strings; redaction tests |
| AR-16 | Medium | CSP vs starter-kit inline code and PDF.js worker; Inertia history persistence | Accepted | §3: Vite nonce, external scripts only, explicit `worker-src`; CSP **enforced** in acceptance tests; kiosk data kept out of Inertia history |
| AR-17 | Medium | check_number padding/format; sort ties; float wording | Accepted | §3: digits only, 1–15; sort key (stripped length, value, original, id); amount bounds; decimal-string parsing; floats only at XLSX serialization |
| AR-18 | High | VM memory; reset safeguards; hard-coded CIDRs | Accepted | §7: memory preflight, integration WSL profile, interface-scoped binds, CIDRs derived from adapters, demo-marker plus resolved-path guard and stop-before-reset, paths-with-spaces tests |
| AR-19 | Medium | Missing gates for T-4/T-6/SEC-5/DOC-2/DOC-3; riskiest integration deferred | Accepted | §10: M1 includes risk smoke tests (Windows packaging, PDF composition, AES ZIP, CSP, cookie isolation); `ACCEPTANCE_CRITERIA.md` requirement-to-evidence matrix; contracts frozen before parallel slices |

**Decision challenges:** D-004, D-005, D-006 and D-008 agreed, with conditions adopted in v0.2. **D-007 disagreed**, and the root accepted it with modification: HTTPS (FrankenPHP internal CA, trusted on the kiosk VM and the host) for all staff and kiosk traffic; plain HTTP only for the member submission routes used from phones. See D-010.

**Missing decisions:** answered in ARCHITECTURE v0.2 §11.

**Simplifications adopted:** blur scoring deferred (optional per CC-10); secretary receipt acknowledgment deferred (MAY); signature stroke storage dropped; warm Chrome pool dropped; shared widgets limited to tokens, fonts, locale, AppShell, SignaturePad and DataTable, with more extracted only once both apps have callers.

## Review 2.2 — Re-review of ARCHITECTURE v0.2 (`3a66620`)

Reviewer: codex_ws3 / gpt-6.2-sol (high), task `delegate-task:9414c66d`, 2026-12-01. Verdict: **Not ready**. It rated AR-17 and AR-19 resolved and the other 17 partial, and added RR-01…RR-12.

Root assessment: every RR is accepted. Several "partial" ratings ask for implementation-level detail, which the M1 contract freeze (§12.7, reviewed before parallel work) now covers instead of further architecture prose, to avoid an endless review loop. Root verified the most consequential claims:
- the SQLite deferred-to-write upgrade is not rescued by busy_timeout (RR-11);
- two FrankenPHP/Caddy instances collide on the default admin endpoint (RR-12);
- commit-before-move exposes missing artifacts (RR-01).

| ID | Sev | Finding (short) | Disposition | Resolution (ARCHITECTURE v0.3 §12) |
|---|---|---|---|---|
| RR-01 | Critical | Artifact commit/rename ordering; concurrent double render | Accepted | §12.1 publish order (final path first, single commit), orphan reaping, idempotency row first, crash-window tests |
| RR-02 | High | CSRF for session-less member routes; redemption method | Accepted | §12.2 dedicated member group (exact Origin, custom header, no CORS); inert GET + POST redeem |
| RR-03 | High | Cookie scope across ports and schemes; HTTP exposure | Accepted | §12.2 `__Host-` staff/kiosk cookies; HTTP member mode declared fictional-data only |
| RR-04 | High | Tokens in path logs; receipt replay | Accepted | §12.2 route-template logging, no-referrer, lineage-bound receipt replay |
| RR-05 | High | INSERT-side immutability; amended report default before handover | Accepted | §12.3 old/new-ownership triggers incl. INSERT; amended revision effective only after a `batch_handovers` row |
| RR-06 | High | File auth outside revision; manifest missing payload and metadata; mutable labels | Accepted | §12.3 frozen display data and evidence payload; `batch_handovers`; hash-in-manifest file authorization |
| RR-07 | High | Photo versioning; replacement grant and predecessor outcome; duplicate criteria | Accepted | §12.3 version-scoped images, replacement grant, predecessor terminal before successor acceptance, deterministic duplicate rule |
| RR-08 | High | Manual interruption, confirmation refusal, successor link | Accepted | §12.4 paused/resume with fresh screen_id, guided-origin signatures only, refusal → correction, `previous_registration_id` |
| RR-09 | High | Pairing schema; welcome ETag; draft seq recovery | Accepted | §12.4 `workstation_pairings`, generation ETag, no-store, draft_seq restore |
| RR-10 | High | Top-level relaunch after restart; mock sandbox same-origin; Veyon label | Accepted | §12.4 single-use launch, mock on a separate origin, Veyon "Start application" (verified in M2) |
| RR-11 | High | Deferred read → write; FK purge order; audit triggers vs reset | Accepted | §12.1 `BEGIN IMMEDIATE` + bounded retry + FK pragma; §12.3 purge order; reset recreates the DB file |
| RR-12 | High | Caddy admin collision; redirects escaping binds; Windows PDF only spiked on a throwaway app | Accepted | §12.5 admin off, disable_redirects, explicit binds, stable CA dir, classic mode; M1 Windows smoke with both apps |

**Cut list:**
- Archive AES/7-Zip deferred, leaving a single authorized and audited ZIP: **adopted**.
- Separate matching mode dropped: **adopted**.
- Demo Launcher UI dropped: **adopted in modified form**, as a static HTML file written by `Start-Demo.ps1`, not an app route.

**Further review:** none at the architecture level. The next independent review covers M1's `CONTRACTS.md` and code.

## Review 3.3 — Independent contract review of CONTRACTS.md draft + R1–R12 (`c023db6`)

Reviewer: codex_ws2 / gpt-6.2-sol (high), task `delegate-task:b3a8619e`, 2026-12-01. Verdict: **Not ready to freeze**. Verified: 3/3 canonical-JSON vectors recomputed; all 27 triggers compile (SQLite 3.39.4); 9/14 behavior probes as intended, with the remaining 5 covered by CR-04, CR-05 and CR-08.

Root disposition: **all 13 accepted as proposed.** Each "proposed fix" became a root decision and was handed to the CONTRACTS v1 task (3.5) for precise specification and executable verification.

| ID | Sev | Finding (short) | Disposition |
|---|---|---|---|
| CR-01 | High | `/s/receipt` and `/s/fix` missing; could fall through to `/s/{slug}` | Accepted → v1 |
| CR-02 | High | Grant/version binding; lost-response replay after credential rotation | Accepted → v1 |
| CR-03 | High | Idempotency lease lacks deadline and fencing; cached 409 snapshots | Accepted → v1 (amends the M1 idempotency table) |
| CR-04 | High | Image/evidence ownership via separate FKs can mismatch versions | Accepted → v1 (composite FKs) |
| CR-05 | High | Report moved or inserted after submit; handover insert unguarded | Accepted → v1 |
| CR-06 | High | Amendment ordering/base revision; mutable `report_revision` vs immutability | Accepted → v1 |
| CR-07 | High | Custody/status divergence on return; successor grant stranding; mutation rules | Accepted → v1 (single mutation matrix) |
| CR-08 | High | Schema ownership and constraints tentative; purge blocked by restrictive pointers | Accepted → v1 (full DDL) |
| CR-09 | High | Acknowledgment/manifest DTO and fingerprint bytes undefined | Accepted → v1 |
| CR-10 | High | SD payloads untyped; transitions to actions; pause/resume; reset effects | Accepted → v1 |
| CR-11 | High | Reset route/policy; kiosk stale-screen and file-grant rules; error-code table | Accepted → v1 |
| CR-12 | High | External return-request route; live ChMeetings URL must stay env-only | Accepted → v1 |
| CR-13 | Medium | Remove user-management writes; audit route; session detail DTO | Accepted → v1 |

## Review 3.2 — Independent code review of M1a (`c023db6`)

Reviewer: codex_personal / gpt-6.2-sol (high), task `delegate-task:8dc70d2e`, 2026-12-01. Verdict: **Merge with fixes**. The reviewer independently reproduced check.sh, Pest (SD 72 / CC 73), Playwright 2/2 and the PDF smokes (0 px difference).

| ID | Sev | Finding (short) | Disposition |
|---|---|---|---|
| M1R-01 | High | `Tx::write` retry wraps the transaction call including after-commit callbacks; a COMMIT failure can leave PDO in a transaction | Accepted → fix task 3.6 |
| M1R-02 | High | Pending reservation lock = 24 h replay TTL (no 120 s takeover) | Accepted → **deferred** to the CONTRACTS v1 lease redesign (CR-03), implemented as the first M2 step; idempotency is not used by any feature yet |
| M1R-03 | Medium | Stored idempotency response lacks status/shape/size cap; missing `E-IDEMP-PENDING` | Accepted → deferred with M1R-02 (same redesign) |
| M1R-04 | Medium | Integer range and Idempotency-Key syntax not enforced per R6 | Accepted → fix task 3.6 |
| M1R-05 | Medium | `recursive_triggers` not enabled | Accepted → fix task 3.6 |
| M1R-06 | Medium | Audit codes are regex-validated free text | Accepted → fix task 3.6 (enums/allowlists) |
| M1R-07 | Medium | CC HTTP listener relies on Caddy matching only; path-variant tests missing | Accepted → fix task 3.6 (Laravel-level HTTPS enforcement + path-variant tests) |
| M1R-08 | Low | Login test doesn't assert session ID rotation; placeholder tests | Accepted → fix task 3.6 |
| M1R-09 | Low | Locale toggle language names hard-coded | Accepted → fix task 3.6 |

## Review 3.7 — Independent review of M1b Windows scripts (`e0f7b8f`)

Reviewer: codex_ws4 / gpt-6.2-sol (high), task `delegate-task:31d76308`, 2026-12-01. Verdict: **Do not merge as-is**. The reviewer verified: all scripts parse (PS 7.6); reset deletion targets are fixed and literal; PID checks use the image path, start time and handle; firewall plans are tightly scoped apart from profiles; downloads are SHA-256-pinned over HTTPS; the launcher holds no passwords. All findings accepted → fix task 3.8.

| ID | Sev | Finding (short) | Disposition |
|---|---|---|---|
| M1BR-01 | High | Module `ErrorActionPreference=Continue`; a PID write failure can leave an untracked live listener | Accepted |
| M1BR-02 | High | Reset `-AppDataPath` could target the other app's or the data root's marked directory | Accepted (app-bound markers, strict descendant, bypass tests) |
| M1BR-03 | Medium | Ambiguous PID inspection treated as stale | Accepted |
| M1BR-04 | Medium | Firewall rules include Public, and the idempotence check ignores profiles | Accepted with D-014 (Public only for the Default Switch, tightly pinned) |
| M1BR-05 | Medium | CA trust/untrust by file path | Accepted (validated cert object, recorded thumbprint) |
| M1BR-06 | Medium | Reinstall reuses extracted runtime unverified; curl protocols unrestricted | Accepted |
| M1BR-07 | Medium | Inherited ACLs on secrets; non-atomic `.env` rewrite | Accepted |
| M1BR-08 | Medium | Acceptance rebuilds the operator's checkout | Accepted (disposable worktree) |
| M1BR-09 | Medium | No Windows PDF qualification smoke in the acceptance runner | Accepted |
| M1BR-10 | Low | Wayfinder PHP command via shell string | Accepted |
| M1BR-11 | Low | Quick start unseeded; launcher picks the first IP silently | Accepted |

## M2/M3-A implementation findings

Both items were resolved by D-015.

| Finding | Reported by | Proposed contract change |
|---|---|---|
| **CONTRACT ISSUE** — §8 calls for persisting exact canonical request bytes. The lease schema provides only `request_fingerprint`, and request bytes can contain visitor data. | Phase 0, `delegate-task:06877c7a` | Hash the exact canonical request bytes and store only the SHA-256 digest in `request_fingerprint`. Keep the separate canonical-byte requirements for evidence and manifests. |
| **CONTRACT ISSUE** — `KioskActive` omits whether the current screen has been answered. Reload can display an already-answered form, while the server continues to reject a second answer. | Phase A2, `delegate-task:b727b9ce` | Add `answered: boolean` to the revisioned snapshot so the kiosk can restore its accepted state on reload. |

## Review 4.2 — Independent review of M2/M3 phase A (`7eb60fb`)

Reviewer: codex_personal / gpt-6.2-sol (high), task `delegate-task:cda6404a`, 2026-12-01. Verdict: **Do not merge**. The reviewer independently ran Pest on Windows (CC 131/1144, SD 112/952), `verify.py` on SQLite 3.47.1 (104 probes pass), and an exact `sqlite_master` comparison (71 CC + 30 SD objects matched). All findings accepted → fix task 4.3. Contract changes → D-016 (v1.2).

| ID | Sev | Finding (short) | Disposition |
|---|---|---|---|
| M2AR-01 | High | Kiosk ignores workstation identity across re-pairing; former visitor data can persist through 304s | Accepted |
| M2AR-02 | High | Member draft/photo read authorizes the grant and reads data in separate snapshots; revocation race | Accepted |
| M2AR-03 | Medium | Pairing rate limiter not atomic with the DB cache | Accepted |
| M2AR-04 | Medium | Multi-statement SQL migrations not transactional | Accepted |
| M2AR-05 | Medium | `batch.prepare` replay returns live detail without the confirmed revision | Accepted → D-016 `BatchPrepared` |
| M2AR-06 | Medium | Admin audit page missing; successful pairing/rotation not audited | Accepted |
| M2AR-07 | Medium | `json_valid(NULL)` CHECK differs across SQLite versions | Accepted → D-016 explicit null checks, SQLite ≥ 3.45 |
| M2AR-08 | Low | Browser isolation test never uses real visitor input, storage or history | Accepted |

## Review 5.3 — Independent security/correctness review of phase B (`5ef3de9`)
Reviewer: codex_ws1 / gpt-6.2-sol (high), task `delegate-task:a92651e3`. Verdict: **Request changes**. The reviewer independently ran Pest on Windows (CC 154/2131, SD 125/1376), verify.py (104 probes), Windows safety (45), and the native Chrome PDF smoke (0 px). All findings accepted → fix phase 5.5.

| ID | Sev | Finding (short) | Disposition |
|---|---|---|---|
| PBS-01 | High | Member body limits enforced only after PHP parses the body | Accepted (Caddy `request_body` caps per route + 413 tests) |
| PBS-02 | Medium | Correction/replacement QR uses the staff host (loopback) | Accepted (explicit configured member origin) |
| PBS-03 | Medium | Launcher QR opens the M1 `/s/` placeholder, not `/s/{slug}` | Accepted |
| PBS-04 | Medium | Employee cannot add a note after a visitor refusal | Accepted → D-020 |
| PBS-05 | Medium | Guided cancellation reason discarded | Accepted → D-018 #2 |
| PBS-06 | Low | JSON 419 lacks the `E-CSRF` envelope | Accepted |

## Review 5.4 — Independent UX/accessibility review of phase B (`5ef3de9`)
Reviewer: codex_ws2 / gpt-6.2-sol (high), WSL task `remote-delegate:e5cca06b`. Verdicts: member **poor**, kiosk **poor**, collector, batches, secretary and console **need fixes**. Evidence: 122 screenshots plus measurements in WSL `~/tds-evidence/ux-review-phase-b/`. All findings accepted → fix phase 5.5 (decisions D-019).

| ID | Sev | Finding (short) |
|---|---|---|
| UX-01 | High | Member signature controls covered by the sticky footer on iPhone |
| UX-02 | High | Signature pad pointer-only → assisted-route copy (D-019 #3) |
| UX-03 | Medium | Two-step confirm/submit; focus lost |
| UX-04 | Medium | ULIDs/hashes on review; unusable `登记编号` → D-019 #1 |
| UX-05 | Medium | Correction doesn't name the affected fields; generic validation copy |
| UX-06 | Medium | Collector purpose compound label |
| UX-07 | Medium | Batch code = ULID; unlabeled staff ULID → D-019 #2 |
| UX-08 | High | Secretary mobile accessible names; 16 px English "Close" |
| UX-09 | Medium | Print watermark contrast 1.52:1; XLSX totals unlabeled |
| UX-10 | High | Console mirror doesn't render manual PDFs → D-018 #4 |
| UX-11 | Medium | Focusable content inside aria-hidden regions; history needs a workstation ULID |
| UX-12 | High | Kiosk controls 44 px (need 64 px); mock form not on kiosk tokens |
| UX-13 | High | Kiosk manual PDF not accessible; failure lacks an error code |
| UX-14 | Medium | Blank reconnecting state; return-pending copy |

## M5 — UX/accessibility and operator documentation

Reviewed source at `cf82344` against the design system, D-019, the handover requirements and the operator guides. This was a worktree-only review. The Phase B browser findings and the M4a run records supplied prior evidence. [Test results](../TEST_RESULTS.md)

| ID | Severity | Finding | Disposition |
| --- | --- | --- | --- |
| M5-UX-01 | High | **Service Desk agreement acknowledgment depends on visual scroll.** The PDF reader puts extracted text in a separate screen-reader-only paragraph and hides the rendered canvas from assistive technology. Reading that paragraph does not establish that the visible scroll region reached its end. **I have read the agreement** stays disabled until the last rendered page reaches the visual scroll threshold. Page navigation also disables the focused button during rendering, including **Next page** on arrival at the last page, with no explicit focus destination. This may block or disorient a keyboard or screen-reader visitor before signing (SD-14/20, Design System §10). | Implemented. Keyboard paging moves focus to the rendered page, where the reader exposes page position and extracted text. Acknowledgment requires explicit activation after the verified PDF’s last page renders. The browser regression covers keyboard review in both languages and the exact PDF binding. Verify the workflow with the supported kiosk screen reader and at 200% zoom at the release build. [Guided regression](../../tests/e2e/service-desk-guided.spec.ts) |
| M5-UX-02 | Medium | **Check Collect gives an active member no advance notice of draft expiry.** The editing grant has a 24-hour lifetime and the server rejects edits when it expires. The draft response and wizard expose no deadline or advance warning. A member returning to a long-open form can lose access on the next save, upload or submit (CC-6/10, Design System §10). | Implemented. Authorized draft opening responses include the existing grant deadline in `X-TDS-Draft-Expires-At`. The member form announces it in the final 15 minutes and directs expired regular drafts to the public QR and collector-issued registrations to the collector. Browser tests cover a resumed draft, live warning, focus and recovery. HTTP tests cover exact deadlines and denied disclosure. Verify the warning after backgrounding the form on the supported phones. [Browser regression](../../tests/e2e/check-collect-member.spec.ts), [HTTP regression](../../apps/check-collect/tests/Feature/MemberHttpTest.php) |
| M5-UX-03 | Medium | **Both signature canvases require pointer input.** The UI provides the D-019 assistance wording and the guides describe the Check Collect quick-entry route with staff attestation. The kiosk gives the visitor a staff contact. An owner-approved accessible visitor signing procedure remains open (CC-16, SD-20–23). | Accepted POC limitation under D-019. Verify staff-assisted member entry with an operator and resolve visitor signing for production. [Known limitations](../KNOWN_LIMITATIONS.md#signing-and-external-forms), [Production gates](../PRODUCTION_READINESS.md#access-and-workflows) |
| M5-DOC-01 | Medium | **The Hyper-V runbook directed employees to actions limited to administrators.** The workstation controller and console restrict creating stations and issuing pairing codes to the Service Desk administrator. | Corrected the runbook to use the administrator for setup and the employee for the session. [Pairing procedure](../KIOSK_SETUP.md#pairing-and-acceptance), [Workstation controller](../../apps/service-desk/app/Http/Controllers/WorkstationController.php) |
| M5-DOC-02 | Low | **The visitor instructions omitted the control and scroll target for multi-page agreement review.** The viewer displays a single page at a time. | The User and Demo guides describe **Next page** and the final acknowledgment. [User guide](../USER_GUIDE.md#访客屏--visitor-kiosk), [Demo guide](../DEMO_GUIDE.md#demo-1--service-desk) |

The source and prior browser evidence support a fictional-data rehearsal of the documented employee, kiosk, member, collector and secretary workflows. Full accessibility acceptance remains open. At the release SHA, check 200% zoom, end-to-end keyboard and screen-reader use in both languages, and inspect screenshots of primary, error and recovery states. Review the paper handover on a physical printer and follow the device and VM drills. [Accessibility baseline](../design/DESIGN_SYSTEM.md#10-accessibility-baseline), [Outstanding acceptance](../TEST_RESULTS.md#outstanding-acceptance)

## M5 application security and correctness review

Independent static review of both apps at `cf82344`. The reviewer traced money handling, signing, report publication and export authorization. The Check Collect remediation at `0730116` passed 167 tests and 6,060 assertions on Windows PHP 8.5.13. Five regression cases reproduced the original failures. Larastan passed with zero errors, and Mago formatting and lint passed.

| ID | Finding | Disposition |
| --- | --- | --- |
| M5-CC-01 | Renaming a catalog purpose could show an administrator correction warning against the original signed evidence. | Compare category identity and custom purpose for divergence. Preserve the labels captured in the evidence. |
| M5-CC-02 | Initial and amended handover could commit with a missing or modified report PDF. | Verify the stored PDF checksum and manifest before recording either handover. |
| M5-CC-03 | Nearly transparent signature pixels on a white canvas could be indistinguishable from a blank image. | Check visible ink after alpha compositing and retain support for visible translucent strokes. |
| M5-SD-01 | An interrupted signing process could leave unreferenced signature material or intermediate PDFs on private storage. | Resolved at `b3308f3`. The on-demand purge checks age, database references, and active publication locks. Forced process termination left five recoverable files. Native Windows passed 17 focused tests. |

## M10 physical kiosk install review

Reviewer: `codex_ws5` / `gpt-6.2-sol`, task `delegate-task:e8fbb8c7-4442-401b-9d38-1f31c9bdbd12`, at `ecf594e`. Verdict: rework before physical deployment. Root accepted every finding. Contract changes are D-024 (v1.1).

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M10R-01 | High | The installer passes only a `/dev` path to the wipe, and the largest-disk rule can pick a data disk | Accepted. v1.1 §9.1: exactly one candidate, stable identity re-verified before partitioning |
| M10R-02 | High | The USB builder doesn't lock volumes before `Clear-Disk` or format | Accepted. v1.1 §9.2 |
| M10R-03 | High | GRUB editing and console bypass the maintenance login | Accepted. v1.1 §9.3: GRUB superuser password, recovery entries disabled |
| M10R-04 | High | An unauthenticated mDNS answer opens TCP 11100 | Accepted. v1.1 §9.4: HTTPS proof against the demo CA first, interface-bound rule |
| M10R-05 | Medium | Revoked Veyon rule leaves established flows; reconcile order | Accepted. v1.1 §9.4 |
| M10R-06 | High | A configured cable changes the Hyper-V demo's default and mock-form origin | Accepted. v1.1 §9.9 |
| M10R-07 | Medium | Cable setup and removal may act on a stale interface index | Accepted. v1.1 §9.9 |
| M10R-08 | Medium | A cable reconnect restores its default route during fallback | Accepted. v1.1 §9.5 |
| M10R-09 | Medium | Physical retry can't restage a deleted Veyon package | Accepted. v1.1 §9.6 |
| M10R-10 | Low | Runbook disk-tie and kiosk-address cues are inaccurate | Accepted. v1.1 §9.1, §9.7 and runbook |
| M10R-D1 | Low | `tds-kiosk logs` omits the provisioner's own messages and the reasons Veyon fails | Accepted. v1.1 §9.7 |
| M10R-D2 | Low | Hyper-V package-set deviation (avahi, curl, ping) | Accepted into the contract. v1.1 §9.8 |
| M10R-R1 | Low (root) | The en dash in the GRUB install entry renders blank | Accepted. v1.1 §9.10 |
| M10R-R2 | Low (root) | The watchdog timer writes three journal lines every 30 s | Accepted. v1.1 §9.5 |

## M10 re-review of fixes

Reviewer: `codex_ws5` / `gpt-6.2-sol`, task `delegate-task:625acdac-aa6f-4be6-b219-98c72e07f885`, at `c48b891`. Verdict: rework before the first physical install.
- **Fixed:** M10R-04, -06, -07, -08, -09, -10, D1, D2, R1 and R2.
- **Partially fixed:** M10R-01, -02, -03 and -05. Their remaining gaps are listed below.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M10R2-01 | High | Disk identity is checked before curtin's write; the match can be path-only | Partly accepted. Match by serial or WWN and refuse disks without either (v1.2 §10.1). Root accepted the remaining seconds-long swap window as a documented limitation (D-025). |
| M10R2-02 | High | The USB format handoff releases the target lock | Accepted as residual (v1.2 §10.2, D-025). The format targets the stick's own new partition by GUID, so it can't redirect to another disk. |
| M10R2-03 | Medium | The GRUB hash in `user-data` can reach installer diagnostics | Accepted. Verified CIDATA payload file (v1.2 §10.3). |
| M10R2-04 | Medium | Loose conntrack pickup can re-admit a revoked Veyon flow | Accepted. `nf_conntrack_tcp_loose=0` (v1.2 §10.4). |
| M10R2-05 | Medium | GRUB can't type arbitrary UTF-8; no replace path for the test `grub.key` | Accepted. Printable ASCII 8–64, explicit replace and runbook (v1.2 §10.3). |
| M10R2-06 | Medium | Runbook order and missing RAM baseline | Accepted. Verify maintenance, GRUB and the LAN fallback before hardening the firmware. IPv4 pin before pairing. 2 GiB tested baseline. |

## M10 final focused review

Reviewer: `codex_ws3` / `gpt-6.2-sol`, task `delegate-task:6e1fbd94-1c36-41d4-9eab-f6968d0b20f1`, at `8a4d181`. Verdict: approve with fixes. M10R2-01 to -05 are fixed (02 per D-025). M10R2-06 was partly fixed, pending M10R3-01. There were no new High or Critical findings, and the D-012 check passed.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M10R3-01 | Low | GRUB password rollback restores the script but not the generated menu | Fixed by root in the runbook: regenerate with `update-grub` and `chmod 0600`, then verify the previous password |

## M11 retire Veyon review

Reviewer: `codex_ws5` / `gpt-6.2-sol`, task `delegate-task:1af994d7-6776-4610-b382-de95de8d2ac9`, at `0beb524`. Verdict: merge with fixes. Root verified the reasoning for each finding. CONTRACTS v1.5 conformance, the migration and the publication scan were clean.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M11R-01 | Medium | Outage-to-connecting-page can reach 18–20 s, over the approved 15 s bound | Accepted. Fix task 11.4: monotonic deadlines and fake-clock tests. |
| M11R-02 | Medium | An interrupted `dpkg --purge` can leave Veyon enabled with its readiness marker | Accepted. Fix task 11.4: remove the marker and mask the unit before fallible steps. |
| M11R-03 | Medium | The v1→v2 upgrade resets unrelated UFW policy | Accepted. Fix task 11.4: reset only on fresh installs. |
| M11R-04 | Low | Loopback DNS stub contradicts "listens on no TCP port" | Accepted by root as a contract clarification: no network-reachable TCP listener; the loopback resolver stub is allowed (v1.3 §11.6). |
| M11R-05 | Low | A `top_level` screen presented before the upgrade offers a launch that always fails | Accepted as a residual, not fixed. It needs a screen already presented during the upgrade; the visitor can request return and staff can present a new screen. End sessions before upgrading. |
| M11R-06 | Low | A cleanup test could unlink a file in the checkout | Accepted. Fix task 11.4. |

## M12 portable host trust and browser kiosks review

Reviewer: `codex_ws2` / `gpt-6.2-sol`, task `delegate-task:e8bf6fcb-9d0f-40cd-8259-d44a8e174bd2`, at `c3d5b71`. An earlier attempt on `codex_ws5` (`delegate-task:a74610d4-14b3-40f0-88e2-181d80d5b388`) stopped on a credit limit before reviewing. Verdict: don't merge as written. Root accepted all seven findings, recorded D-028 and amended the contracts to CONTRACTS v1.6.1 and kiosk-install v1.4.1 at `942ee2d`.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M12R-01 | High | Chrome on Android does not enforce name constraints in user-installed roots, so a leaked site key could impersonate public sites there | Accepted as a documented limit (D-028): constraints are defense in depth. Site CA only on dedicated kiosk devices, removed at retirement. The owner's iPhone test profile is removed afterwards. Android stays unverified. Docs in task 12.4. |
| M12R-02 | High | The unsigned `.mobileconfig` over HTTP could carry extra payloads that the certificate fingerprint check misses | Accepted (D-028, CONTRACTS v1.6.1): the profile is dropped. iOS installs the DER certificate. Fix tasks 12.5 (host) and 12.6 (console page). |
| M12R-03 | Medium | A failed `import-settings` rollback deletes the only NSS snapshot | Accepted (kiosk-install v1.4.1). Fix task 12.5. |
| M12R-04 | Medium | The offline page aborts each `/up` probe after 2 s, so a slow but healthy host never recovers | Accepted (CONTRACTS v1.6.1). Fix task 12.6. |
| M12R-05 | Medium | `-ReplaceSiteCA` leaves the old site root trusted on Windows | Accepted (D-028, kiosk-install v1.4.1): replacement retires the previous site root by thumbprint. Fix task 12.5. |
| M12R-06 | Low | A browser-released wake lock is not reacquired while the page stays visible | Accepted (CONTRACTS v1.6.1): bounded retry. Fix task 12.6. |
| M12R-07 | Low | The emulated touch test cannot prove native scroll suppression | Accepted. The test claim is narrowed in task 12.6; real-Safari swipe behavior is an owner physical check (D-028). |

### M12R2 re-review of the review fixes

Reviewer: `codex_ws2` / `gpt-6.2-sol`, task `delegate-task:e3a139a8-a6b9-4e01-a6b1-85e3a1e87fd9`, range `3163bc6..f455345`. Verdict: don't merge yet. M12R-01, -03, -04, -05 and -07 are closed; M12R-02 and -06 stay open through M12R2-01 and -02. Root accepted all four findings.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M12R2-01 | High | The iOS guide installs the downloaded profile before checking it, and the Android copy compares the fingerprint before an unauthenticated HTTP download | Accepted (within D-028). iOS: check that the profile holds only one certificate and compare its fingerprint in **More Details** before tapping **Install** (owner confirms the screen during the iPhone test). Android: download on the trusted computer, check with `Get-FileHash`, then copy by USB. Fix task 12.7. |
| M12R2-02 | Medium | Four successful wake-lock reacquisitions exhaust the retry budget, and a `NotAllowedError` still schedules retries | Accepted (CONTRACTS v1.6.1 already says denied requests are ignored). Reset the budget after a lock held for 30 s; stop retrying on denial until visibility, page show or pairing changes. Fix task 12.7. |
| M12R2-03 | Low | No test proves a hanging `/up` probe is aborted at the deadline | Accepted. Add a clock-based regression test. Fix task 12.7. |
| M12R2-04 | Low | The Windows README lists route ports 8310–8312; the test uses 8340–8342 | Accepted. Add `-RoutePortBase` (default 8340) and fix the README. Fix task 12.7. |

### M12R3 review of the M12R2 fixes

Reviewer: `codex_ws2` / `gpt-6.2-sol`, task `delegate-task:84730c8d-5ffe-4987-a03e-ae7d64003db4`, range `f455345..eed51bb`. Verdict: don't merge yet. M12R2-01 is closed for the written instructions (the iPhone screen and Android hardware stay physical checks) and M12R2-04 is closed. M12R2-02 and -03 stayed open through the findings below. Root fixed all three at `e1ff68e`.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M12R3-01 | Medium | A retry pending across `pagehide`/`pageshow` resyncs as a fresh request, and a transient failure there schedules nothing, leaving a visible paired kiosk unlocked | Fixed by root: every non-denial failure uses the bounded retry; `NotAllowedError` still waits for a visibility, page show or pairing change. The touch spec covers a transient failure on a fresh request. |
| M12R3-02 | Low | The tests accept a reset threshold under 30 s and hide the page before revoking pairing | Fixed by root: 29,999 ms holds keep the budget, and pairing is revoked while visible with a retry pending. |
| M12R3-03 | Low | The offline test checks runner-side counters that can arrive late | Fixed by root: the page records probe starts and aborts on its controlled clock; the test asserts the exact 10 s and 2 s gaps and peak concurrency. |

### M12R4 check of the root wake-lock fix

Reviewer: `codex_ws2` / `gpt-6.2-sol`, task `delegate-task:6a2588e5-fdba-43c9-baee-dd6cf3803daa`, range `eed51bb..e1ff68e`. Verdict: merge if the integration gate passes. A Node probe with a deferred request across `pagehide` and `pageshow` failed on `eed51bb` and recovered after 1,000 ms on `e1ff68e`. M12R3-01 and -03 are closed; M12R3-02 is partly closed by the items below.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M12R4-01 | Low | The browser test retries a fresh request after `visibilitychange`, not a pending request across `pagehide`/`pageshow` | Deferred (test-only). The reviewer's probe covers the exact case. Add a deferred-request fixture in a later kiosk change. |
| M12R4-02 | Low | After `clock.resume()`, a retry may fire before the page sees revocation, so the browser test may not exercise cancellation | Deferred (test-only). A stale retry only calls `sync()`, which releases when unpaired; the probe confirmed the timer is cleared. Hold the `/kiosk/state` poll in a later kiosk change. |

## M13 quiet kiosk console and battery review

Reviewer: `codex_ws4` / `gpt-6.2-sol`, task `remote-delegate:1479f697-3b4f-4d4c-94d4-6cde58dd6b19`, at `799dc43`. Root fixed the two code findings at `eb19042` and documented the product limit.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M13R-01 | Important | A second signal as cleanup begins (Ctrl-C, then SIGTERM) can skip restoring printk or the console redirect | Fixed by root: only the first signal interrupts the screen; later ones are deferred and re-raised after both restores. The redirect restore blocks the signals instead of ignoring them. Three new guest tests. |
| M13R-02 | Important | Chromium reports a full battery on a charger with the same values the contract treats as no battery, so a fully charged Lenovo hides both indicators | Accepted as a documented limit within D-029: nothing needs attention at 100% on a charger, `tds-kiosk status` still reports it and the console clears the last reading within 60 s. A Linux presence signal would need a contract amendment; offered to the owner. |
| M13R-03 | Minor | The maintenance GRUB filter strips `quiet` inside quoted kernel arguments | Fixed by root: the filter drops only standalone tokens and keeps quoted values intact. The GRUB fixture covers a quoted value. |

### M13R2 re-check of the root fixes

Reviewer: `codex_ws4` / `gpt-6.2-sol`, task `remote-delegate:2b1fbf55-2f1c-4c6e-bc16-7be7ef774af2`, range `799dc43..eb19042`. Verdict: keep M13R-01 and -03 open. M13R-02 documentation has no findings. Root fixed the follow-ups at `9c82a09`.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M13R2-01 | Important | A first signal at the context manager's exit, before the generator resumes, leaves both settings changed until the interrupt's traceback is released | First accepted on CPython finalization at `9c82a09`. M13R3-01 showed a caller that keeps the traceback keeps the console muted, so it was fixed at `f7fc8d4` (see M13R3-01). |
| M13R2-02 | Minor | A signal deferred while a screen error propagates is lost, so `main()` returns 1 instead of 130 | Fixed by root: the deferred interrupt is raised from a `finally` and takes precedence. A close after an interrupt does not raise again. |
| M13R2-03 | Minor | The GRUB filter misreads escaped double quotes and single-quoted values, and an unbalanced quote silently drops the final argument | Fixed by root: the filter follows GRUB quoting and fails on an unbalanced quote or trailing backslash. Fixtures cover each case under `mawk` and `gawk`. |

### M13R3 re-check of `9c82a09`

Reviewer: `codex_ws4` / `gpt-6.2-sol`, task `remote-delegate:29496185-46ce-4d6f-bf51-a0d4a50e1892`, range `eb19042..9c82a09`. Verdict: hold for one more fix. M13R2-02 and -03 are closed. Root fixed both findings at `f7fc8d4`.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M13R3-01 | Medium | A signal at `contextlib.__exit__` entry leaves printk at 4 and the console redirected while a caller keeps the interrupt, even after `gc.collect()` | Fixed by root: `quiet_console(screen, *args)` calls the screen in its own frame. Signals stay blocked except around the screen call, so both restores, the handlers and the mask return before the interrupt reaches the caller. A test keeps the interrupt and checks the restores. |
| M13R3-02 | Low | A GRUB comment such as `quiet # don't print` fails generation, and quoted spellings of `quiet` are kept | Fixed by root: an unquoted `#` at a word start begins a comment kept after the maintenance arguments, and flags match by their unquoted spelling. |

### M13R4 re-check of `f7fc8d4`

Reviewer: `codex_ws4` / `gpt-6.2-sol`, task `remote-delegate:fa9abd0d-b498-48dc-b1eb-b453878d88ad`, range `9c82a09..f7fc8d4`. Verdict: not yet. M13R3-01 and -02 are closed. Root fixed all four findings at `7a3a97b`.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M13R4-01 | Medium | The mask is restored before the handlers, so a signal in between can leave kiosk handlers installed, terminate before exit 130 or be dropped | Fixed by root: handlers return while blocked, signals still pending are collected as deferred, and the previous mask returns last. |
| M13R4-02 | Medium | An interrupt raised by the first `pthread_sigmask` call loses the previous mask and leaves the signals blocked | Fixed by root: the mask is read before blocking, and the block runs inside the cleanup. |
| M13R4-03 | Low | A failure closing the PTY master leaves the sink open | Fixed by root, with a test. |
| M13R4-04 | Low | In double quotes, the filter drops the backslash GRUB keeps, so `"\quiet"` is removed | Fixed by root, with a fixture. |

### M13R5 final re-check of `7a3a97b`

Reviewer: `codex_ws4` / `gpt-6.2-sol`, task `remote-delegate:62013701-6a67-4491-ba95-176b51d3ca2f`, range `f7fc8d4..7a3a97b`. Verdict: hold for two ordering fixes. M13R4-01 to -04 are otherwise closed, and the GRUB filter matches the lexer for the covered cases. Root applied the reviewer's suggested ordering at `01dd535` with a test for each and merged without a further round.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M13R5-01 | Medium | A SIGTERM after the pending-signal check, while handlers are restored, reaches the default handler at unmask and kills the process instead of exiting 130 | Fixed by root: the handlers return first, then pending signals are collected, then the mask returns. A test sends SIGTERM during the handler restore and expects exit 130. |
| M13R5-02 | Low | Cleanup consumes a signal the caller had already blocked | Fixed by root: signals blocked on entry are excluded from collection. A test checks that the signal stays pending. |

Residual (accepted): a signal arriving in the few instructions between collecting pending signals and returning the previous mask reaches the caller's own handler. By then the console, the handlers and the mask match the caller's state.

## M14 pasted ChMeetings links, Windows kiosk and kiosk keyboard review

### M14R independent review of `7cf24ca`

Reviewer: `codex` (personal) / `gpt-6.2-sol`, task `remote-delegate:ac8ce8bd-5979-4195-bf36-83c74d4103e3`, range `2c087f5..7cf24ca`. Verdict: merge after fixes. The reviewer confirmed that `TDS_KIOSK_FRAME_ORIGINS` still reaches the app from the operator's shell or the private `.env`, that reset migrates and exports before deleting, that the typography-token text size meets SD-31's intent, and that the diff follows D-012.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M14R-01 | High | The host bootstrap resets both apps when only the Service Desk database is missing, erasing Check Collect data | Fixed by root at `aedee6a`: seeding is tracked and run per app with `Reset-DemoData.ps1 -App`. |
| M14R-02 | High | If `xfsettingsd` exits before the browser starts, `wait -n` can miss it and Chromium runs without the shortcut grabs | Fixed at `e461d7a`: the session checks both daemon PIDs before and after starting Chromium. |
| M14R-03 | Medium | The Windows shell relaunches Chrome about once a second when another browser process owns the kiosk profile, opening extra tabs | Fixed at `91f52bb` (adopts the profile owner, backs off); hardening in M14R-14. |
| M14R-04 | Medium | A failed Windows kiosk rerun leaves autologon and the account disabled | Fixed at `91f52bb` (staged update, rollback); rollback gaps in M14R-12 and -13. |
| M14R-05 | Medium | The program-directory ACL check skips inherit-only write rules, so the kiosk user could replace the shell or `kiosk.json` | Fixed at `91f52bb`. |
| M14R-06 | Medium | An existing `AutoLogonCount` can end automatic sign-in after setup | Fixed at `91f52bb`: cleared at setup, restored with its type on removal. |
| M14R-07 | Medium | A stale localized validation message blocks a valid console submission after constraints change without an input event | Fixed at `e461d7a` (attribute observer, reset and submit-click clearing). Residual (accepted): a script that changes a constraint and calls `requestSubmit()` in the same task; no app code does this. |
| M14R-08 | Medium | Labels and notes accept ChMeetings references spelled with IDN dots or percent-encoding | Fixed at `e461d7a`; userinfo hosts fixed by root in M14R-15. |
| M14R-09 | Medium | Bootstrap `-Update` changes the checkout before stopping the demo | Fixed by root at `aedee6a`: the demo stops after the fetch and before the checkout. |
| M14R-10 | Low | The links export can leave a partial file at the final path, and direct exports accept any directory | Fixed at `e461d7a` (temporary file, sync, publish). Direct exports to any path: accepted, see M14R-16. |
| M14R-11 | Low | The heartbeat blank state no longer covers the header and its controls | Fixed at `e461d7a`. |

### M14R2 re-check of the fixes, `8dd0ad7..6a43b67`

Reviewer: `codex` (personal) / `gpt-6.2-sol`, task `delegate-task:65464459-5bfd-445a-8c7f-74df878c4442`. It wrote neither fix branch. Verdict: merge after fixes. Resolved: M14R-02, -05, -06 and -11. Partially resolved: -03, -04, -07, -08 and -10. Those are tracked below.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M14R-12 | Major | A failed AC-timeout restore or a still-loaded hive makes rollback disable the kiosk account while restoring autologon to it | Fix delegated (14.B3). |
| M14R-13 | Major | An update interrupted by a restart or a killed process has no recovery: the next install refuses while staging remains, and the shell and config can be from different versions | Fix delegated (14.B3). |
| M14R-14 | Minor | Chrome adoption misses equivalent profile spellings and can follow a reused PID | Fix delegated (14.B3). |
| M14R-15 | Minor | The label and note check reads URL userinfo as the host: `https://user@<ChMeetings host>` passes | Fixed by root: userinfo and host are both checked; tests added. |
| M14R-16 | Major (reviewer) | The direct `tds:external-links export` accepts any destination, and Windows ignores `umask` | Accepted (root): an operator-only maintenance command. Anyone who can run it can already read the database holding the same links. The reset wrapper validates its private directory and ACL. |
| M14R-17 | Minor | Two exports can both pass the no-overwrite check, and Windows `rename` replaces the first backup | Fixed by root: published with a hard link, which fails if the destination exists (checked on NTFS); test asserts that the first backup survives. |
| M14R-18 | Minor | Linux startup waits a fixed second for the Xfce grabs, and `--no-block` start can leave the session polling | Accepted: `kiosk-browser.service` restarts without a start limit, and the physical shortcut check stays open. |
| M14R-19 | Minor | The validation helper clears an app-set message identical to its own | Accepted: no app sets custom validity independently. |

### M14R3 re-check of the Windows recovery fixes, `91f52bb..05a506f`

Reviewer: `codex_ws1` / `gpt-6.2-sol`, task `delegate-task:4412613b-068f-46ec-a400-f80aef525958`. Verdict: merge after fixes. It confirmed that the journal comes before every side effect, that rollback restores the old config before the old shell, and that the changed code stays compatible with Windows PowerShell 5.1 and C# 5. M14R-12 to -14 are fixed apart from the residual cases below.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M14R-20 | Major | A kill inside `New-LocalUser` leaves `tdskiosk` without its description, and install and `-Remove` then both refuse it | Fixed at `7de2b28`. |
| M14R-21 | Major | A kill while the offline hive is mounted blocks recovery until the hive is unloaded or the PC reboots | Fixed at `7de2b28`: a recorded setup mount is unloaded first. |
| M14R-22 | Major | Rollback can restore autologon credentials that setup has invalidated by blanking the password | Fixed at `7de2b28`: a recorded password change keeps autologon off and the account disabled. |
| M14R-23 | Major | The journal commit doesn't flush program files or registry keys, so a power cut can lose the final sign-in writes | Fixed at `7de2b28`: files, backups and registry keys are flushed before the commit. |
| M14R-24 | Minor | Chrome adoption depends on the wall clock and on lexical path equality, so junction paths don't match | Accepted: needs a backward clock change or a junctioned profile path, neither of which setup creates. |
| — | Contract | Recovery runs before certificate validation | Root ruling: kiosk-install §15 point 12 makes recovery the exception. |

### M14R4 check of the final Windows round, `05a506f..7de2b28`

Reviewer: `codex_ws2` / `gpt-6.2-sol`, task `delegate-task:dd1ba539-e8da-48f4-a043-90d1316c8dce`, limited to blockers and majors. Verdict: merge after fixes. It confirmed that Microsoft documents non-SID user-store prefixes and that the named mount loads the kiosk's own hive. Root accepted the three remaining items and closed the review loop. Live checks on a new Windows 11 Home VM stay open.

| ID | Sev | Finding (short) | Disposition |
| --- | --- | --- | --- |
| M14R-25 | Major (reviewer) | A journal from the `05a506f` installer has no `HiveMount`, so a hive it left mounted at `HKU\<SID>` still blocks recovery | Accepted: `05a506f` was never on main or run on any PC, so no such journal exists. |
| M14R-26 | Major (reviewer) | A journal from the `05a506f` installer has no `PasswordChangePending`, so its replay can restore stale credentials | Accepted for the same reason. |
| M14R-27 | Major (reviewer) | No durability barrier after the journal rename: a power cut can keep the password reset but lose the journal entry that recorded it | Accepted (residual): needs a pre-existing `tdskiosk` that used a password, which setup never creates, plus a power cut in that window. The outcome is a failed autologon at the sign-in screen. Staff accounts still sign in. |

Root note: the guest suite's import-settings rollback tests failed once again under host load (two failures and one error) and passed three reruns, as in M13. Treat as a known load-sensitive flake.
