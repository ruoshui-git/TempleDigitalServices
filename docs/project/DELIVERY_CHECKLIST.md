# Final Delivery Checklist (owner brief §21 / DOC-3)

The project is complete only when every item below is satisfied, or explicitly documented as an external blocker. The final message to the owner must answer items 1–11 of part B.

## A. Completion criteria

| Delivery item | Evidence and disposition |
| --- | --- |
| Functionality and independent operation | Each standalone Windows package completed its own seeded journey with the other package stopped. The isolated launcher checks verify runtime operation without an agent environment. The owner still needs to run the rehearsal with coding tools closed. [Independent deployment](../INDEPENDENT_DEPLOYMENT.md), [Owner rehearsal](../DEMO_GUIDE.md#rehearsal-with-coding-tools-closed) |
| Mandatory POC requirements | The [acceptance matrix](ACCEPTANCE_CRITERIA.md) tracks all 76 requirements with their verified scope and remaining checks. |
| Security, correctness and UX review | Independent reviewers assessed both apps. The three Check Collect evidence fixes, Service Desk interrupted-signing cleanup, accessible agreement acknowledgment and draft expiry warning are integrated. Pointer-only signing has a documented POC limitation. [Review register](REVIEW_FINDINGS.md) |
| Automated acceptance and downloaded files | [Test results](../TEST_RESULTS.md) record platform-specific results, rendered PDF text and pixels, spreadsheet row and total reconciliation, and ZIP manifest and file hashes. |
| General secretary handover | The browser rehearsal verifies digital matching, batch revisions and authorized secretary downloads. Physical printing, signature and transfer of paper originals still require an operator. |
| ChMeetings | The owner-approved anonymous form and the no-submit notice rendered in the managed kiosk and in Veyon Remote view. The visitor requested return and staff restored welcome. The live fields stayed untouched. The local mock covers completion. [Guest acceptance record](../KIOSK_SETUP.md#public-chmeetings-form-follow-up-on-2026-12-03) |
| Kiosk and Veyon | The managed guest passed graphical autologin, Chromium restrictions, pairing, isolation and recovery, and Veyon view/control, lock/unlock, Return, key denials and firewall scope. The public form follow-up passed. The VM is off with 2 GiB static RAM and contains both `base-OS` and `validated-kiosk`. [Guest acceptance record](../KIOSK_SETUP.md#public-chmeetings-form-follow-up-on-2026-12-03) |
| Reset, startup and shutdown | Windows install, reset, start and stop have operator and disposable acceptance coverage. The M5 operator refresh preserved the existing demo data. [Windows runtime](../../tools/windows/README.md) |
| Operator and development documentation | [Start Here](../../START_HERE.md) links the role guide, timed demo workflows, test results and deployment limitations. [Development](../DEVELOPMENT.md) covers the WSL gates and [Environment](ENVIRONMENT.md) records host changes and reversal. |
| Production and operator exceptions | Real phones and camera, physical touch/pen, paper printing and transfer, off-network reachability, end-to-end assistive technology and temple owner sign-off remain open. Use fictional data only. [Production readiness](../PRODUCTION_READINESS.md) |
| Git history and release | The fast-forward preserves milestone and review history. `v0.1.0-demo` marks the verified fictional-data desktop demo. [Project state](PROJECT_STATE.md), [Tagged source](https://github.com/ruoshui-git/TempleDigitalServices/tree/v0.1.0-demo) |

## B. Final message to the owner must state
1. Exactly how to start both applications.
2. Where to access each interface.
3. How to demonstrate each workflow.
4. How to reset the demonstration data.
5. How to operate the kiosk and Veyon.
6. Where the documentation resides.
7. Where the Git repository and tagged release reside.
8. Which tests were executed, and their results.
9. Which tests remain unverified.
10. Which issues remain before production deployment.
11. Whether any host or WSL configuration was changed, and how to restore it (see `ENVIRONMENT.md`: `.wslconfig` profile D-009, firewall rules D-014, CA trust).

Rules: never claim a test passed unless it ran and passed; never claim production readiness because the POC works.
