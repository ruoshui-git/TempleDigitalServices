# Production readiness

**Use fictional data until the temple approves production after meeting these gates (SEC-6/7).** This checklist is planned. POC test results do not establish production readiness. [Production security research](research/04-production-security.md) · [Decision log](project/DECISIONS.md)

## Ownership and release

- [ ] Assign two named temple custodians. The temple controls hosting, billing, DNS, administrative accounts, deployment, per-app credentials and keys, backup keys and recovery copies. Give the developer repository access and fictional staging only. Keep production shell, consoles, deploy credentials, logs, snapshots and backups under temple control (SEC-6).
- [ ] Obtain leadership acceptance that privileged temple and provider operators can reach plaintext on a running server. If the temple requires protection from those operators, complete a client-side encryption and trusted client distribution design before collecting data (SEC-6).
- [ ] Protect the temple-owned repository's release branch. Require independent review of authorization, exports, outbound calls, dependencies, migrations and workflow changes, including frontend changes. Record temple approval and sign release tags (SEC-6, D-012).
- [ ] Build from lockfiles with fictional fixtures and pin CI actions by commit SHA. Produce a Composer and npm SBOM and record the artifact digest. A temple admin verifies the signed tag and deploys the approved digest. Rehearse deployment, migration, health checks and rollback with an encrypted pre-migration backup and the previous artifact (SEC-6).
- [ ] Deny outbound network traffic from the app host by default and document necessary exceptions. Review third-party browser origins separately. Responses and exports remain disclosure paths (SEC-2/6, SD-17–19).

## Access and workflows

- [ ] Require publicly trusted HTTPS everywhere, including 信众登记, and disable the HTTP member mode. Verify on actual phones, staff browsers and kiosk devices (D-010, CC-5, T-3/4).
- [ ] Require named staff accounts with MFA. Implement and verify per-location grants, including cross-location denials for records, files, reports and exports. Assign and review collector and general secretary permissions (SEC-1/2, CC-22).
- [ ] Decide whether to rotate the QR slug on collection days, limit the submission window or require another member access mechanism. Verify that a public QR grants no record retrieval and retired entry points stop accepting drafts. Exercise grant expiry, correction and replacement, lost-response recovery, upload limits and abuse controls (CC-2/6/10/14, SEC-3).
- [ ] Verify both apps with fictional data against the [acceptance criteria](project/ACCEPTANCE_CRITERIA.md). Include device pairing and revocation, kiosk reset, denied file/export access, custody matching and report handover and amendments (SD-11–13, CC-13/21/22, SEC-1–4).
- [ ] Resolve the kiosk limits for the deployment. Assess physical access, X11 isolation, safe administration and one-way Veyon control. Approve a signing procedure that prevents remote input during signing or select a different control model. Confirm the required identity and signature assurance. Use a dedicated test form to establish the ChMeetings login, submission and return workflow before enabling an operational form (SD-17–25, D-011).
- [ ] Approve an accessible signing procedure. Both POC signature pads require pointer input. Members who need signing assistance can ask a collector to use quick entry with staff attestation. Visitors who need signing assistance can ask an employee (CC-16, SD-20–23, D-019).

## Data, recovery and operations

- [ ] Minimize retained banking fields. Encrypt volumes and separately encrypt backups with temple-held keys. Agree how exported copies are handled. Implement and test portable archive encryption and recipient key or password recovery for off-host use. AES for portable archives was deferred in the POC (CC-22/24, SEC-2/6).
- [ ] Approve retention and deletion rules for drafts, photos, signatures, audit history, exports, physical records and backup copies. Expire abandoned uploads and temporary exports. Approve the privacy notice and physical custody and banking workflow (CC-13/21, SEC-4/6).
- [ ] Back up SQLite and private files as a consistent pair, with writes paused during the snapshot. Schedule nightly backups and keep an offline or immutable copy. Rehearse an encrypted restore before launch and quarterly thereafter, checking that reports and their underlying files agree (SEC-2/4/6).
- [ ] Review staff access quarterly and review views, exports, role changes and deployments monthly. Assign a named incident lead and backup, with responsibilities for containment, recovery and communications (SEC-5/6).
- [ ] Keep debug off and review a diagnostics bundle for redaction before sharing it. Disable request capture, session replay and attachments in any error tracker, and verify scrubbing. Establish who handles possible breach notifications as part of incident response. Breach-notification considerations are informational under D-011 (SEC-5/6).
