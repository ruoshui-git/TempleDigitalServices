# Research 1.6 — Production ownership and security model

_Delegate: codex_personal / gpt-6.2-sol (high). Task `delegate-task:6bb1eaa8`. Received 2026-12-01. Condensed by root. Not legal advice. Feeds `SECURITY.md` and `PRODUCTION_READINESS.md`._

## Default recommendation
- **Temple-owned VPS** (about $17–35/month), with release installs manually approved by the temple.
- The developer gets the repo and a fictional-data staging environment, but no production account, shell, console, deploy token, secrets, logs, snapshots or backups.
- **Two named temple custodians** control production accounts, deployment, keys and recovery.
- Leadership must explicitly accept that infrastructure operators (temple IT, the provider) can technically reach plaintext on a running server. If even that is unacceptable, real data waits for a client-side encryption design.

## Threat model highlights
- **Staff accounts:** named, with MFA. Record-level authorization on every image, thumbnail, agreement and download. Separate OS identity, DB, storage and keys per app. The kiosk gets a submission-only role and is cleared between visitors.
- **Public member URL:** assume anyone can find it.
  - Rate-limit it; cap upload size and decoded image dimensions; validate and **re-encode** images; keep files outside the web root.
  - It grants no listing or retrieval rights.
  - The delegate suggested member auth or single-use invitations. **Root disposition:** the brief requires a general QR code without accounts, so the POC keeps the general QR code with the mitigations above. Production hardening options (per-Sunday rotating QR slug, short submission window) are documented.
- **Root, DB copies, snapshots and exports** bypass app authorization.
- **A malicious release** can read anything the app reads. Every release, including frontend and dependency changes, is reviewed, and no one deploys unilaterally.

## Hosting options
| Option | Ownership | Cost | Burden |
|---|---|---|---|
| On-prem mini PC/NAS | Temple root and physical custody; SQLite on local disk; encrypted backups off-site | $450–800 up front | Highest (power, ingress, patching, hardware) |
| **Temple VPS (default)** | Temple owns billing, DNS, console and guest root; provider runs the host | ~$17–35/mo | OS/PHP patching, monitoring, restores |
| Forge | Temple root, plus a privileged management integration; disable push-to-deploy | $12–39/mo + VPS | Lower |
| Laravel Cloud | Provider host; ephemeral FS means a storage redesign | $5–20/mo + usage | Lowest ops, largest redesign |

## Release chain
1. The repo is owned by the temple. The developer opens a PR; a second qualified reviewer covers authz, exports, outbound calls, dependencies, migrations and workflows. Protected branch, signed tags, temple approval recorded per release.
2. CI builds from lockfiles with fictional fixtures, actions pinned by SHA, an SBOM (CycloneDX for Composer, `npm sbom`), and the artifact digest. Byte-for-byte reproducibility is not claimed without testing it.
3. A temple admin deploys by digest: encrypted pre-migration backup, health check, previous artifact kept. GitHub environment required reviewers aren't available for private repos on Free/Pro/Team, so deployment is manual.
4. **Egress deny-by-default** on the app host. Responses remain a disclosure path, so this reduces rather than removes the risk.

## Encryption (phase 1)
- HTTPS, encrypted volumes, private storage, separately encrypted backups.
- Temple-held per-app secrets and backup keys, with a tested recovery copy. Minimize the bank fields stored.
- SQLCipher is deferred (build complexity; it doesn't cover files).
- Laravel encrypted casts and files protect copies without keys, but not against the running app or root.
- **E2E:** encrypt on the member device to recipient keys; thumbnails, search and exports then happen on authorized devices; enrollment, revocation and recovery are needed; the server can still swap the JavaScript, so it needs a trusted client distribution path. Documented, not implemented.

## Diagnostics and logging
- Public: uptime only.
- A protected operator page shows release ID, health, migration status, config pass/fail, dependency versions and opaque error IDs. `APP_DEBUG=false`.
- **Never log:** names, contacts, routing/account numbers, signatures, images, documents, original filenames, request bodies, query strings, SQL bindings, cookies, tokens, keys.
- Error tracking only with request capture, replay and attachments off and scrubbing on. An operator previews any bundle before sharing it.

## Operations
- **Retention:** agreed with finance and counsel. Abandoned uploads and temporary exports expire.
- **Backups:** nightly, with an offline/immutable copy and a paired SQLite+files snapshot (writes paused). Restore drill quarterly.
- **Access reviews:** quarterly, plus a monthly review of views, exports, role changes and deploys.
- **Incident response:** a named lead and a backup.
- **Privacy notice:** state breach laws can cover name + account number (e.g. Massachusetts 93H). The GLBA Safeguards Rule generally doesn't reach a nonprofit receiving donations. **Counsel to confirm.**

## Production readiness gates
- [ ] Temple owns accounts, keys and billing; the developer has no access; leadership accepts the operator boundary.
- [ ] Fictional-data tests verify upload limits, role isolation, kiosk reset, and authorization on every image and export.
- [ ] A temple admin has rehearsed deploy, migrate and rollback.
- [ ] A custodian has restored SQLite + files from an encrypted backup with temple-held keys.
- [ ] A diagnostic bundle has passed redaction review; retention, privacy notice, bank workflow and incident ownership are approved.
