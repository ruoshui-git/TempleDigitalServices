# Consolidated Implementation Plan — for owner approval

> This is the original plan. Veyon and top-level external forms were retired by D-026. See [current kiosk setup](../KIOSK_SETUP.md).

_Status: **APPROVED by the owner with changes on 2026-12-01** (see D-011/D-012). Architecture v0.3 after two independent reviews. Nothing in §4–§6 is implemented before approval. Details: `ARCHITECTURE.md` (v0.3), `DECISIONS.md`, `DESIGN_SYSTEM.md`, `MASTER_REQUIREMENTS.md`, `REVIEW_FINDINGS.md`._

## 1. What gets built

Two independent web apps in one private repo, sharing one visual identity. Each has its own database, files, logins and port.

**Temple Service Desk — 双屏协同业务办理系统**
- The employee console runs in a Windows browser. The visitor kiosk is a locked-down Xubuntu VM running Chromium full-screen.
- The employee picks what the kiosk shows: welcome, instructions, a document, a form, a confirmation, a signature pad, an external form, or completion. The employee sees a live mirror of the kiosk.
- **Guided fictional registration:** the visitor enters details, the employee approves or requests corrections, the visitor confirms, the employee prepares a personalized agreement, the visitor reads it and signs by hand, and the system produces a signed PDF. The session then ends and the kiosk resets to a clean welcome screen.
- Veyon gives the employee remote view and control of the kiosk, plus a one-click "return kiosk to the app" action.
- **ChMeetings:** a configured external form opens inside the kiosk with a return button. Uses the owner-supplied public link **view-only** (a live temple form: never submitted); completion is shown on a local mock form (D-011).

**Temple Check Collect — 支票自助登记与移交系统**
- **Member** (phone, no account): scan the general QR code, enter check details and a purpose, photograph the front and back, review, sign, and submit. The member is then told to drop the check in the box. Nothing claims the check was accepted.
- **Collector** (desktop, keyboard-friendly):
  - one table workspace sorted by check number, with search and filters;
  - a side drawer with images and the member's signed acknowledgment;
  - physical receipt and verification tracked separately from the record's status;
  - corrections (via a QR the member scans), replacement checks, hold and return;
  - quick entry for walk-ups;
  - flexible batches with custom report headings such as `端午节敬仪专用收费表`;
  - prepare → print and sign the PDF → formal digital handover.
- **General secretary:** submitted batches only, showing exactly what was handed over, with images and signatures. Downloads: PDF report, real Excel workbook, and an archive ZIP (staff-only, audited).
- About **100 fictional checks** of demo data covering every edge case, with a one-command reset.

**Operations (Windows):** `Install-Runtime`, `Start-Demo`, `Stop-Demo`, `Reset-DemoData`, `Start-KioskVM` and `Run-AcceptanceTests` PowerShell scripts, plus a generated "Demo Launcher" HTML page (written by the start script) listing every interface, demo login, the member QR and pairing instructions. No Docker.

## 2. Key technical choices (each one was researched and spiked; the evidence is in `docs/research/`)

| Area | Choice | Why |
|---|---|---|
| Framework | Laravel 13 + Inertia 3 + Vue 3 + TypeScript, PHP 8.5 | Mature, batteries included (auth, policies, validation, migrations), strong agent tooling (Boost) |
| UI | shadcn-vue only (ships with Laravel's starter kit), themed by our design tokens | One design system; Nuxt UI conflicted and Filament would add a second UI stack |
| Server | FrankenPHP (native on Windows for demos, the same version in WSL for development) | `php artisan serve` handles one request at a time on Windows (10.9 s vs 0.7 s in the spike) |
| Data | SQLite per app (WAL) + private file storage | Workload is ~100 checks per Sunday; no DB server to run |
| Sync | Kiosk/console poll a versioned state every 750 ms | No extra servers; reload recovers state; measured to be fast enough |
| Documents | Chrome-rendered PDFs with embedded Noto Sans CJK; PhpSpreadsheet XLSX | Spike-verified Chinese PDFs (multi-page, repeated headers) and typed, formula-safe Excel |
| Transport | HTTPS (local CA) for staff and kiosk; HTTP only for the member phone pages | Phones can't install a CA at a live demo; everything else stays encrypted |

## 3. Decisions I need from you

| # | Question | Options | My recommendation |
|---|---|---|---|
| Q1 | ChMeetings test form shows the **<TEMPLE_CHMEETINGS_ORG> sign-in page** to anonymous visitors | (a) send the public share/embed link · (b) make the form public · (c) allow a member login on the kiosk | (a) or (b). Until then the demo uses a mock external form and SD-17 is marked blocked |
| Q2 | Host changes needed for the demo (each done once, scripted, reversible, documented) | Approve all · approve individually later | **Approve all now**: (i) trust FrankenPHP's local CA in your Windows user certificate store; (ii) Windows Firewall inbound rules for ports 8110/8111/8120/8121, scoped to your Wi-Fi and Hyper-V Default Switch subnets only; (iii) create one Hyper-V VM "TDS-Kiosk" (2 vCPU, 2 GB, ~30 GB disk) with checkpoints; (iv) install Veyon 4.11.6 Master on Windows; (v) switch WSL to the 7 GB integration profile while the VM runs, then back to 10 GB |
| Q3 | GitHub Actions CI on the private repo (free-tier minutes) | Yes · No | **Yes**: lint and tests on every PR |
| Q4 | Default UI language | Chinese with an English toggle · English default | **Chinese default**, English toggle |
| Q5 | Personal Codex account using Sol beyond 2026-12-02 | Continue · revert to Luna-only | Your call. I'll revert after 12-02 unless you say otherwise |

## 4. How it gets built (multi-agent execution)

- **Topology (verified):**
  - I orchestrate from Windows and delegate each milestone to a Sol orchestrator in WSL.
  - That orchestrator runs up to 3 workers in isolated git worktrees (`t3/*` branches) and merges to an integration branch.
  - I review the diffs, rerun the full lint and test suites, check the UI in a browser, start a fresh independent reviewer, fix small issues, and merge to `main`.
- **Accounts:** Sol on `codex_ws1`–`ws4` (and personal while your reset lasts); Luna for bounded tasks. Fast tier on all.

| Milestone | Content | Exit gate |
|---|---|---|
| **M1 Foundation and risk retirement** | Scaffold both apps; shared design package; i18n; roles; cookie/CSRF isolation; enforced CSP; audit, redaction and idempotency infrastructure; PDF service; diagnostics; CI; Windows runtime prototype. **Risk smokes:** Chinese PDF + Bold, signed-PDF composition tool, both apps together on Windows FrankenPHP over trusted HTTPS, CSP with PDF.js, both apps in one browser. **Contract freeze** (`CONTRACTS.md`, independently reviewed) before parallel slices. | All smokes pass on Windows and WSL; independent review |
| **M2 Check Collect** | Domain (transitions, triggers, manifest) → member flow · collector workspace · batches/exports/secretary (parallel). **In parallel:** kiosk VM + Veyon + return path (host ops per Q2) | Pest + Playwright green; files verified; review |
| **M3 Service Desk** | Core (pairing, sessions, polling, console/kiosk) → guided workflow + signing · external apps + history + mirror | Two-context Playwright green; signed PDF verified; review |
| **M4 Integration** | Demo data (~100 checks), Windows scripts finalized, acceptance suite on Windows, kiosk VM end to end | `Run-AcceptanceTests.ps1` green on Windows; VM checklist |
| **M5 Independent reviews** | Security, correctness/data integrity, UX/accessibility, docs; remediation | Findings resolved or documented with rationale |
| **M6 Release** | Final acceptance, docs (START_HERE, guides, limitations, production readiness), tag `v0.1.0-demo` | Every item in brief §21 answered |

## 5. Security posture (POC)
- Fictional data only. Sample check images are generated with a `SAMPLE · VOID · 演示` overprint and zeroed bank lines.
- Server-side role checks on every page and file download; private storage; audit trail; append-only history; batches immutable after handover (enforced in the database too); log redaction; strict CSP; rate limits on public pages.
- **Not approved for real financial data.** `PRODUCTION_READINESS.md` will carry the gates from research 04. Headline: temple-owned hosting and keys, no developer production access, temple-approved releases, encrypted backups held by temple custodians, and a incident ownership (legal review dropped per owner, D-011).

## 6. What you'll be able to do at the end
1. Run `Start-Demo.ps1`.
2. Open the Demo Launcher.
3. Run both scripted demos (Service Desk and Check Collect, per brief §17) with phones on Wi-Fi and the kiosk VM.
4. Reset everything with `Reset-DemoData.ps1`.

Plus documentation of exactly what was and wasn't verified (physical iPhone/Android camera, printer and touch tests will be owner procedures unless you run them with me).

## 7. Known risks
| Risk | Mitigation |
|---|---|
| PDF rendering takes ~10 s on Windows | Rendering happens only at explicit moments, with a progress state and stored output |
| 16 GB RAM is tight with the VM + WSL + Chrome | WSL integration profile, preflight checks, serialized browser suites |
| T3 doesn't relaunch its WSL backend after a WSL restart | Scripted recovery (`tools/dev/t3-wsl-serve.sh`), verified |
| ChMeetings form requires sign-in | Q1; mock form fallback |
| iPhone camera/HEIC edge cases | Native capture + client JPEG conversion + clear recovery message; real-device procedure |
