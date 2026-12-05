# Decision Log

## D-001 — Monorepo with private GitHub origin (2026-12-01) — visibility superseded by D-012 (public)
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

## D-011 — Owner approval of MASTER_PLAN with changes (2026-12-01)
The owner approved the consolidated plan with these changes and answers:
- **Q1 ChMeetings:** the owner's public form link works anonymously and can be framed, but it is a **live temple form**. Its view only.
  - The kiosk embeds it with a banner `演示用途：请勿提交`; the employee procedure forbids submitting. A third-party iframe can't technically prevent a submit.
  - Completion is demonstrated on the local mock form.
  - Real URLs live only in `.env` (`TDS_CHMEETINGS_URL`) and the git-ignored `ENVIRONMENT.local.md`.
  - No official ChMeetings demo form exists, and other organizations' forms must not receive test submissions.
- **Q2 host operations:** all approved — local CA trust (user store), scoped firewall rules, kiosk VM + Veyon Master, WSL 7 GB integration profile while the VM runs.
- **Q3 CI:** yes. **The repo is made public** so Actions minutes are unlimited (see D-012).
- **Q4:** Chinese default with an English toggle.
- **Q5:** the personal Codex account keeps running Sol beyond 2026-12-02 until the owner says otherwise.
- **Frontend tooling — oxc stack:** oxlint (lint) and oxfmt (format) replace ESLint/Prettier, plus Vite+/Rolldown as shipped by the starter kit.
  - TypeScript stays at the starter kit's 5.9 line, with `vue-tsc` for SFC type checks. No TypeScript 6/7 migration.
  - M1 verifies that oxlint's Vue/TS coverage is adequate and records any gaps.
- **PHP tooling:** Composer for dependencies; **Mago** for formatting and linting (replacing Pint); **Larastan** (PHPStan) for Laravel-aware static analysis. Mago found no evidence of Laravel-aware analysis, so `mago analyze` is evaluated in M1 as an optional extra.
- **Security posture:** the legal-review gate is removed from production readiness (owner: probably not needed). Breach-notification considerations stay as an informational note only.
- **PDF rendering (owner question):** PDFs *are* HTML/CSS. Blade templates are printed to PDF by headless Chrome on the server: the user's installed Chrome on Windows, the Playwright headless shell in WSL/CI. Server-side generation stays because the requirements need stored, hash-bound artifacts (signed agreement evidence, batch report revisions, archive contents) that a browser's print dialog can't produce reliably. Every report also gets a print-friendly HTML view (Ctrl+P) for convenience.

## D-012 — Public repository with sanitized history (2026-12-01)
- **Owner-approved:** history rewritten once with git filter-repo before publication.
  - Host-specific values (IPs, host name, T3 environment/project IDs, T3 relay endpoint, ChMeetings org/form IDs, org name) were replaced with placeholders.
  - Commit emails were changed to the GitHub noreply address.
  - The rewrite took place while the repo was private and unshared; both clones were re-synced and the old remote branch deleted.
- Real values live in the git-ignored `docs/project/ENVIRONMENT.local.md` (Windows clone).
- **Publication rules from now on:** no host-specific values, credentials, real data or live form URLs in tracked files. Placeholders and `.env`/`*.local.md` only. Every milestone review includes a scan for these.

## D-013 — CONTRACTS v1 frozen (2026-12-01)
- `docs/project/CONTRACTS.md` v1 plus `docs/project/contracts/` (DDL, triggers, TS types, `verify.py`) is the frozen implementation contract for M2/M3. It resolves R1–R12 and CR-01…CR-13.
- **Root sign-off evidence:** reran `verify.py` independently on SQLite 3.45.1, with a file-backed database, `foreign_keys` ON and `recursive_triggers` ON. Results: 28 allowed + 76 denied probes, 34 trigger witnesses, 0 failures; lease fencing passed on two connections; the 3 canonical vectors and the signature/multipart fixtures matched. `contracts.ts` passes `tsc --strict` (TS 5.9).
- **The three former conflicts are ratified** as specified (CONTRACTS §11): drafts are excluded from duplicate matching; invalidated originals are hidden from secretaries; Inertia uses redirects with the error bag while JSON uses 422.
- **Changing a frozen contract** requires root approval, recorded here. Implementation slices treat `contracts/*.sql` as the source of migrations: the CC domain step and SD core step translate it into Laravel migrations, and a test asserts the migrated schema matches the contract SQL.

## D-014 — Firewall profile scoping for the demo (2026-12-01)
- **Observation:** the Hyper-V `vEthernet (Default Switch)` adapter has no connection profile, so Windows Firewall treats it as Public. The Wi-Fi adapter is Private.
- **Wi-Fi rule:** Private (and Domain only if the adapter is domain-joined).
- **Default Switch rule:** Public is allowed **only** when pinned to InterfaceAlias `vEthernet (Default Switch)` + its current local IPv4 + its subnet as remote address. Public is never applied to any other adapter.
- **Rule mechanics:** rules are reconciled on profile, interface, addresses, ports and program, are named per data root, and have a scoped removal path. This stays within the owner's Q2 approval (rules scoped to Wi-Fi and Default Switch subnets).

## D-015 — CONTRACTS v1.1 amendments from phase A (2026-12-01)
Both CONTRACT ISSUEs raised by phase A are accepted:
1. **Idempotency stores the digest only.** `idempotency_keys` persists `request_fingerprint`, the SHA-256 of the exact canonical request bytes, never the raw request bytes, which may contain visitor or member data. Evidence payloads and batch manifests still persist exact canonical bytes in their own tables. Phase 0 already implements this.
2. **`KioskActive.answered: boolean`** is added to the revisioned kiosk snapshot. When true, the kiosk renders a read-only waiting state for that screen after a reload instead of the input form. The server still rejects a second answer. It is implemented by the Service Desk guided-workflow slice.

## D-016 — CONTRACTS v1.2 amendments from review 4.2 (2026-12-01)
1. **Explicit nullable JSON checks** (M2AR-07): every nullable JSON column uses `CHECK (col IS NULL OR json_valid(col))`. These are `affected_fields` (CC) and `draft`, `response`, `last_response`, `paused_payload`, `certificate` (SD). `json_valid(NULL)` behaves differently across SQLite versions, and the reviewer saw a rejection on 3.39.4. Supported minimum: **SQLite ≥ 3.45**. The WSL toolchain and the Windows FrankenPHP bundle (3.54) satisfy it, and diagnostics check it.
2. **`batch.prepare` returns `BatchPrepared {batch, prepared_report}`** (M2AR-05). `prepared_report` is the revision allocated by that preparation. A replay after reopen and re-prepare returns the original revision, marked invalidated, never the newer one.

## D-017 — Implementation-private table `pairing_attempts` (2026-12-01)
- Approved as requested by fix task 4.3 (M2AR-03): `pairing_attempts(key TEXT PK CHECK(length(key)=64), hits INTEGER >0, expires_at INTEGER) WITHOUT ROWID`. It is an atomic, single-UPSERT counter for the 5/min kiosk pairing limit.
- It holds no domain data, so it stays **outside** the frozen domain contract. The Service Desk schema-equality test excludes exactly this table by name.
- Any further implementation-private table needs the same explicit approval.

## D-018 — CONTRACTS v1.3 additions from phase B (2026-12-01, approved; implemented by the phase-B fix task)
All five CONTRACT ISSUEs raised by phase B are approved as small, additive changes:
1. **Replacement resume:** `GET /s/fix` with a rotated draft grant whose check has a `replaces_check_id` renders a typed resume view for that live successor draft (same lineage). Invalid or other-kind grants still get 404.
2. **Protected reasons:**
   - New column `registrations.cancel_reason TEXT NULL CHECK(length ≤ 500)`.
   - Staff-intervention (end/reset/takeover) reasons go in an allowlisted `reason` field (≤ 500 chars) of the corresponding `session_events.data`, visible only to admins and the session's owning employee.
   - Audit rows keep fixed reason codes only.
3. **Partial emergency contact in drafts:** each emergency-contact field is individually nullable in `RegistrationDraft`. Final submission still requires both fields or neither.
4. **Staff mirror of manual assets:** `GET /console/sessions/{id}/assets/{slot}` is staff-authorized (session owner employee or admin) and limited to approved manual assets and exact slots of that session. It returns 404 otherwise.
5. **External-app auditing:** `external_apps.public_id` (ULID, unique), plus allowlisted audit actions `external_app.create` / `external_app.update`. The live ChMeetings entry still resolves its URL only from `TDS_CHMEETINGS_URL` (D-011).

The implementing task updates `contracts/service-desk.sql`, `contracts.ts` and `CONTRACTS.md` (v1.3) together with migrations and schema-equality tests, and reruns `verify.py`.

## D-019 — Human-readable references (2026-12-01, from UX review 5.4)
1. **Member registration reference** (`登记编号` / Registration reference): a display-only value derived from the check's ULID `public_id`. It is the last 8 Crockford base32 characters, shown as `XXXX-XXXX`. No schema change; the frozen identifier is unchanged.
   - Collector search accepts it (case-insensitive, with or without the dash).
   - Several matches are listed normally. At POC volumes 40 random bits make a collision negligible.
   - Audit fields (ULIDs, versions, hashes) on the member review screen move under a collapsed `技术信息` / `Technical details`.
2. **Batch code:** the existing `batches.code` holds a human code `B-YYYYMMDD-NN` (local display date of creation, plus a per-day sequence under the write lock). It is labelled `批次编号` / `Batch code` on every screen, report and export from now on; published revisions are untouched. Screens show the handing-over staff member's display name as `移交人` / `Handed over by`, not a ULID.
3. **Signing accessibility (UX-02):** the canvas signature stays the primary method (owner preference). Both pads show assisted-route copy: the member pad `需要签名协助？请联系收集员。` / `Need help signing? Ask a collector.`; the kiosk pad `需要签名协助？请联系员工。` / `Need help signing? Ask an employee.` The assisted route for members is collector quick entry with staff attestation (CC-16). This is documented as an accessibility limitation.

## D-020 — Guided correction note after visitor refusal (2026-12-01, from PBS-04; CONTRACTS v1.3)
When a visitor's confirmation refusal moves a registration to `correction_requested` with an empty note, the owning employee or an intervening admin may add a non-blank note (≤ 500 chars) to the current refused submission. This uses action `add_correction_note`, under the expected-revision and pause guards. The kiosk correction screen is re-presented with the note via a fresh `screen_id`. Allowed and denied tests are required.

## D-021 — ChMeetings public tenant form (2026-12-03)

The owner reconfirmed the anonymous tenant URL for the D-011 view-only demo. Root approved CONTRACTS v1.4 for the tenant URL format alongside the existing member format. Service Desk derives the live origin from the private configuration and checks the exact frame allowlist. The guest seed also accepts the exact tenant HTTPS origin. The dedicated live entry remains iframe-only with the no-submit notice, and the local mock demonstrates completion.

## D-022 — Physical kiosk install (2026-12-03)

The owner approved installing the kiosk on physical PCs from a USB stick (M10, KI-1 to KI-10). Root froze [kiosk-install contract v1](contracts/kiosk-install.md). Owner choices:
- One stick with an installer partition and a `CIDATA` settings partition. Off-the-shelf kiosk distributions and a published golden image are rejected: they cannot carry Veyon, and a golden image would embed site material (D-012).
- The first test is a non-touch laptop on Wi-Fi. Touchscreen support is deferred.
- The production target is one host paired with one kiosk, preferably over a direct cable.
- On the local network, the kiosk finds the host by its `.local` name. `tds-kiosk set-host` is the fallback.
- If the name can't be resolved, the Veyon firewall rule allows only the resolved host address and shows a maintenance warning. It never widens to the subnet.
- On a direct cable, internet goes through the host first (Windows Internet Connection Sharing), with optional kiosk Wi-Fi as an automatic backup.
- Wi-Fi is chosen on the kiosk at first boot: pick a network, enter only the password, retry on failure. Wi-Fi passwords never go on the stick.
- Maintenance uses a boot-menu entry and the `tds-kiosk` command. Ctrl+Alt+F-key console switching is an install option, off by default. SSH stays off.

Agents verify everything in Hyper-V VMs. Wi-Fi scanning, laptop hardware and the temple network stay unverified until the owner tries the stick (see the agents-only acceptance rule).

## D-023 — Firewall scope for the kiosk cable (2026-12-03; extends D-014)

- **Cable rule:** the demo may add one inbound rule for TCP 8111/8112, pinned to the designated cable InterfaceAlias, local address `192.168.137.1` and remote address `192.168.137.2`. Profile Public is allowed only with that pinning, as for the Default Switch.
- **Cable configuration:** the cable adapter is designated explicitly by the operator. It is never guessed and never applied to the Wi-Fi or other adapters.
- **Who applies it:** agents apply it only to a dedicated test adapter during M10 (for example, an internal Hyper-V switch). Root applies it to real adapters.
- **Internet sharing** is enabled only by the owner or root on the owner's request.
- **Known limitation:** the fixed `192.168.137.0/24` subnet conflicts with a host LAN that uses the same range.

## D-024 — Kiosk install contract v1.1 (2026-12-03, from review M10R)

Root approved [kiosk-install contract v1.1](contracts/kiosk-install.md#9-amendments-v11-d-024-from-review-m10r) after the independent M10 review:
- **Install disk:** the install refuses unless exactly one candidate internal disk exists, instead of taking the largest. It carries that disk's stable identity into the wipe.
- **Boot menu password:** GRUB editing, the GRUB console and recovery need a boot-menu password. Normal and maintenance boot stay password-free.
- **Verified host address:** an mDNS answer opens Veyon only after the host proves its demo certificate over HTTPS.
- **Defaults and cleanup:** the Hyper-V demo keeps its Default Switch default. The supporting packages are added on both platforms.

## D-025 — Kiosk install contract v1.2 (2026-12-03, from re-review M10R2)

Root approved [contract v1.2](contracts/kiosk-install.md#10-amendments-v12-d-025-from-re-review-m10r2):
- **Disk match:** the storage match carries the serial or WWN.
- **Boot menu hash:** it moves to a verified payload file, and boot-menu passwords are limited to what GRUB accepts.
- **Veyon revocation:** conntrack loose pickup is disabled.
- **Accepted residuals:** root accepted two timing windows as documented limitations instead of patching curtin's or Windows Storage's write paths:
  - the gap between the installer's disk identity check and curtin's write;
  - the USB builder's lock release on its own new partition before formatting.

The supervised single-disk install and the GUID-targeted format bound both.

## D-026 — Retire Veyon (2026-12-04)

The owner retired Veyon. With one host paired to one kiosk near the desk, remote control adds setup steps, a key and a listening port for little benefit. Staff supervise through the console mirror, which already shows what the visitor sees and types on Service Desk screens, and walk over for anything else.
- **Kiosk:** no Veyon package, key, service or firewall allowance. UFW allows nothing inbound except the `lan` mDNS replies. Conntrack revocation and `nf_conntrack_tcp_loose` go with it. Host discovery, the HTTPS proof and the managed `/etc/hosts` block stay, because the browser still needs the host.
- **Self-recovery (new, KI-11):** the kiosk never stays on a browser error page. While the host is unreachable it shows a local bilingual connecting screen and retries until Service Desk answers.
- **Windows host:** `Install-VeyonMaster.ps1`, Veyon key generation and Veyon registration are retired. Root uninstalls Veyon Master from the demo host only on the owner's request; the existing `TDS-Kiosk` VM keeps Veyon until it is rebuilt.
- **Service Desk (CONTRACTS v1.5):** the `top_level` external mode is retired, since its only return path was Veyon. The console's Veyon help panel goes. The signing banner reads `访客签名中` / `Visitor is signing.`.
- **Unchanged:** SD-22 still holds: the console has no signature path, so staff cannot sign for a visitor. The kiosk lockdown (SD-25) and D-012 are unchanged.
- **History:** earlier test results, reviews and research that mention Veyon stay as historical records.

## D-027 — Portable host trust and tablet kiosks (2026-12-04)

The owner wants to set up the laptop kiosk at home and later pair it with a different Windows host at the temple, and to add iPad, iPhone and Android tablet kiosks. Today each host creates its own certificate authority when its demo runtime is installed, and the kiosk trusts only the authority it was built with, so a kiosk cannot follow a different host. The owner chose a shared authority over per-host authorities and over a public domain certificate.
- **One site CA (KI-12):** a single Service Desk certificate authority is created once on a Windows host, exported as a password-protected backup that the owner keeps offline, and imported by every host's demo runtime in place of the per-host Caddy authority. It is name-constrained to `.local`, `localhost` and private IPv4 ranges, so a leaked key cannot vouch for public websites. Its key and backup never enter the repository (D-012).
- **Moving a kiosk:** because every host chains to the same authority, a kiosk moves to another host with `tds-kiosk set-host` and a fresh pairing code. A new maintenance command, `tds-kiosk import-settings` (KI-13), replaces the trusted authority and the browser settings from a settings-only stick without reinstalling, for a lost or replaced authority.
- **Host-independent stick:** the USB stick carries the site CA. On `lan`, first boot shows the stick's host name and lets staff confirm or change it. `New-KioskUsb.ps1` refuses to build from a runtime that still uses a per-host authority.
- **Browser kiosks (SD-27, SD-28):** iPad, iPhone and Android devices run the existing kiosk page as a home-screen web app. Service Desk adds a web app manifest, a service worker that shows a static bilingual connecting page when the host is unreachable and caches nothing else, and a screen wake lock while paired. The kiosk page works by touch from phone to laptop sizes. A console page, "Add a device", shows a QR code for a device setup page, the authority's SHA-256 fingerprint and setup steps. The Windows host serves the setup page and the authority's public certificate (`.crt` and an iOS profile) over HTTP and HTTPS, because a new device cannot yet trust HTTPS.
- **Locking:** iPhone and iPad use Guided Access with a passcode; staff restart it by hand after a reboot (accepted). Supervised single-app mode through Apple Configurator is deferred. Android uses Chrome with app pinning and a PIN; a custom APK is deferred until pinning proves insufficient.
- **Test devices:** the owner has an iPhone and a spare Lenovo laptop and no tablets yet. Agents cannot verify device trust, Guided Access, pinning or `.local` resolution on real devices; those stay owner checks. Android guidance stays unverified until a tablet is available.
- **Unchanged:** the Linux kiosk's native probe and connecting page (KI-11), its lockdown (SD-25), the pairing protocol and cookie, SD-13 isolation and D-012. The owner's existing `TDS-Kiosk` VM trusts the old per-host authority and stops connecting once this host imports the site CA; it is not touched by agents.

## D-028 — M12 review decisions (2026-12-04, from review M12R)

- **Name constraints are defense in depth (M12R-01).** Windows, OpenSSL and Chromium on Windows and Linux enforce the site CA's name constraints. Chrome on Android does not apply constraints embedded in user-installed roots, and iOS enforcement is unverified. A leaked site key could therefore impersonate public websites on such a device. Install the site CA only on dedicated kiosk devices, never on a personal phone or tablet, and remove it when a device is retired. The owner's iPhone may be used for a short test, after which its profile is removed. The Android steps stay unverified, and the guide carries this warning. Protecting the site key and its backup remains the primary control.
- **No iOS configuration profile (M12R-02).** An unsigned `.mobileconfig` fetched over plain HTTP could carry extra payloads that a certificate fingerprint check would not reveal. The host serves only the DER certificate. iOS builds its own single-certificate profile from it, so the fingerprint check covers everything installed (CONTRACTS v1.6.1).
- **Replacing the site CA retires the old one (M12R-05).** `Install-Runtime.ps1 -ReplaceSiteCA` also removes the previous site root from `CurrentUser\Root`, matched by thumbprint, so a compromised authority stops being trusted on the host (kiosk-install v1.4.1). Kiosks are moved to the new authority with `import-settings`.
- **Fixes within the contract:** `import-settings` keeps its recovery snapshot until rollback succeeds (M12R-03). The offline page tolerates slow `/up` replies (M12R-04). The wake lock recovers from a browser-initiated release (M12R-06).
- **Physical check (M12R-07):** emulated tests cannot prove that a finger on the signature pad never scrolls the page in Safari. That stays an owner check on a real device.

## D-029 — Quiet kiosk console and battery display (2026-12-04)

The owner's first hardware install of the Lenovo kiosk showed kernel and service messages printing over the first-boot Wi-Fi and host-name screens. Ubuntu Server boots without `quiet`, and the screens share tty1 with the system console. The VM rig used a quiet virtual adapter, so M10 to M12 never saw it. The owner also asked to see the battery level while the kiosk screen is showing, on every kiosk type.

- **Quiet console (KI-14):** while the first-boot screens and the interactive `tds-kiosk` menus run on a virtual terminal, the kiosk lowers the kernel console log level to errors and pauses systemd status messages, then restores both on exit, including after a failure or interrupt. The normal kiosk boot entry adds `quiet loglevel=3`. The maintenance entry keeps its status output (kiosk-install v1.5). Installed kiosks keep working; the fix reaches them on the next install from a rebuilt stick.
- **Battery (SD-29):** iPhone, iPad and Android already show the system status bar in a home-screen web app under Guided Access or app pinning. Where the browser's Battery Status API reports a real battery (Chromium on Linux and Android; Safari has no such API), the kiosk page shows a small bilingual indicator and reports the level and charging state on its state poll. The console shows it beside the workstation's presence, with a low-battery warning at 20% or less while not charging (CONTRACTS v1.7). `tds-kiosk status` prints the battery from the kernel's power-supply interface.
- **Privacy and logging:** battery data describes the device, not a person. It is still never logged, like other request headers. Unpairing clears it.
- **Verification:** agents cannot observe a real battery; the VM has none. The Linux and Android indicators, the console value and the quiet console on real hardware stay owner checks on the Lenovo.
- **Unchanged:** pairing, presence timing, KI-11 recovery, the kiosk lockdown (SD-25) and D-012.

## D-030 — Pasted ChMeetings links, Windows kiosks and kiosk keyboard and text size (2026-12-04)

The owner could not get the live ChMeetings form working from the documentation. It needed four settings to agree: the private `TDS_CHMEETINGS_URL`, the same origin in `TDS_KIOSK_FRAME_ORIGINS` in the launcher shell before every start, the entry's activation after every reset, and `-ChMeetingsOrigin` on the kiosk stick. None of them said which one was wrong. The owner also asked for a kiosk on an existing Windows 11 Home PC, which has no Assigned Access, and reported that Ctrl+T opens hidden tabs on the Linux kiosk and that the browser's own form validation messages stay in English on Chinese pages. The owner wants to keep browser zoom and asked for on-screen text size buttons.

- **ChMeetings links (SD-30, CONTRACTS v1.8):** supersedes D-021's exact-origin design. An administrator pastes any ChMeetings link on the External forms page and it works without editing files or restarting. Service Desk derives each entry's origin from its URL. `chmeetings.com` and all its subdomains are frameable by default on the server and in every kiosk browser allowlist, so tenant forms, member links and deeper pages all work. `TDS_CHMEETINGS_URL` and the special `chmeetings-test` entry are retired; a one-time migration carries an existing URL into a normal `chmeetings` entry. A demo data reset keeps ChMeetings entries. Entries on other sites still need `TDS_KIOSK_FRAME_ORIGINS`.
- **Unchanged for ChMeetings:** every ChMeetings entry is view-only with the `演示用途：请勿提交` banner and no completion action, the iframe sandbox still has no popups or top navigation, and agents never submit or automate the live form (D-011, SD-19). ChMeetings cookies on dedicated kiosks last only until the browser restarts. Accepted trade-offs: inside the frame a visitor can follow links to any ChMeetings page, and some ChMeetings pages may refuse to be framed.
- **Windows kiosk (KI-16, kiosk-install v1.6 §15):** one elevated script turns an existing Windows 11 Home or Pro PC into a kiosk without affecting its other accounts. A dedicated standard account without a password signs in automatically and gets a compiled kiosk shell instead of Explorer. The shell keeps Chrome in kiosk mode with a persistent profile, so pairing survives restarts, and swallows Windows and browser shortcuts. Task Manager, lock and password change are off for that account, and Chrome policies and the site CA trust apply to that account only (D-028). Ctrl+Alt+Del cannot be disabled; signing out signs the kiosk straight back in, and staff use Switch user. `-Remove` undoes everything except the Chrome installation.
- **Linux kiosk shortcuts (KI-15, kiosk-install v1.6 §14):** the kiosk session swallows browser shortcuts that open tabs, windows, browser pages or back and forward navigation. Ctrl+1 to 9, tab switching, Ctrl+W, reload, zoom and the typing shortcuts stay available. Script pop-ups are blocked by policy. A tab guard was considered and deferred: the iframe sandbox already blocks pop-ups from external forms.
- **Text size (SD-31) and validation language (SD-32):** the kiosk shell gets smaller and larger text buttons that reset for each new session; browser zoom stays available. Native form validation messages in both apps follow the page language, not the browser's.
- **Host bootstrap:** `tools/windows/Install-TdsHost.ps1`, written at the owner's request, installs the prerequisites and the combined demo on a new Windows 11 x64 PC. It joins M14 for review and testing.
- **Verification:** agents test in new VMs only, never `TDS-Kiosk` or `TDS-Kiosk-Diagnostic`, one at a time and only when the host has memory to spare, and never restart WSL. The Lenovo, a real Windows PC with touch, and the live ChMeetings view stay owner checks.
