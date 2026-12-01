# Final Delivery Checklist (owner brief §21 / DOC-3)

The project is complete only when every item below is satisfied, or explicitly documented as an external blocker. The final message to the owner must answer items 1–11 of part B.

## A. Completion criteria
- [ ] Both applications are functional.
- [ ] Both applications are independently runnable.
- [ ] Mandatory POC features are implemented (see `ACCEPTANCE_CRITERIA.md`).
- [ ] Significant security and correctness findings are resolved or explicitly documented (`REVIEW_FINDINGS.md`).
- [ ] Automated acceptance tests have credible evidence (`TEST_RESULTS.md`).
- [ ] Generated Excel and PDF files have actually been verified.
- [ ] UI/UX consistency has been reviewed (independent UX review).
- [ ] Linux kiosk and Veyon integration are tested where the infrastructure permits.
- [ ] The general-secretary handover workflow works end to end.
- [ ] The ChMeetings external-form demonstration works as far as the actual service permits (D-011: view-only live form, plus mock completion).
- [ ] Fictional demonstration data can be restored (`Reset-DemoData.ps1`).
- [ ] Startup and shutdown procedures work.
- [ ] Git history is preserved.
- [ ] A stable demo-ready release is tagged (`v0.1.0-demo`).
- [ ] Usage and development documentation is complete.
- [ ] Remaining production requirements and limitations are documented (`PRODUCTION_READINESS.md`, `KNOWN_LIMITATIONS.md`).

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
