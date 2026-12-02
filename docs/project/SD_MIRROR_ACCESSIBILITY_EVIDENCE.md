# Service Desk mirror and accessibility verification

## SD-6 live preview

After a manual information or confirmation response, the kiosk and employee preview show the same localized “Response received” heading. The employee can read the latest recorded response below the preview. When guided registration advances, the preview shows the new guided screen, including “Please wait for the employee” while staff review is pending.

The browser regressions exercise independent draft polling during a state 304, manual information and confirmation responses, guided waiting, kiosk and console reloads, and a stale reply after a guided screen resumes. The stale reply receives a 409 and cannot replace the live preview or the recorded response. [External and manual flow](../../tests/e2e/service-desk-external.spec.ts), [guided flow](../../tests/e2e/service-desk-guided.spec.ts)

## Shared-browser password confirmation

At baseline `f5cdfd2`, the hosted smoke test reached the Service Desk password prompt and submitted it successfully. Fortify then redirected to the dashboard instead of the intended Security settings. The other two hosted runs at the same SHA passed. [Failed run](https://github.com/ruoshui-git/TempleDigitalServices/actions/runs/46731660777), [first passing run](https://github.com/ruoshui-git/TempleDigitalServices/actions/runs/46731673724), [second passing run](https://github.com/ruoshui-git/TempleDigitalServices/actions/runs/46731675493)

Laravel loads and saves the full session for each stateful web request. A request that loaded the session before the Security challenge could save its older copy after the challenge had recorded `url.intended`. Fortify would then find no intended destination. To isolate the ordering, a local-only probe paused an authenticated dashboard request immediately after the session load and released it after the challenged GET had returned its redirect. Both apps reproduced the dashboard redirect at baseline. With Laravel session blocking enabled, the challenged GET waited for the read to finish. Confirmation redirected to Security and a subsequent Security GET returned 200 in both apps. The probe used disposable servers and was removed before the normal suite.

Each app uses its own filesystem cache lock per web session. The 180-second lease covers slow requests such as same-session PDF rendering. The committed shared-browser regression overlaps a dashboard request with each challenge, checks the exact confirmation redirect and verifies retained access to Security in both apps. [Shared-browser regression](../../tests/e2e/runtime.spec.ts)

## Accessibility coverage

Chromium browser zoom was set to 200% with `chrome.tabs.setZoom`. The 1280 × 800 viewport became 640 × 400 CSS pixels. Automated checks covered agreement navigation and signing in zh-CN and en, along with the draft expiry notice after a simulated return from the background. The tests inspected focus, axe results, and browser accessibility output, including agreement page text and position, the signing controls, and the expiry notice’s status content.

D-019 retains the signature canvas. Drawing requires a mouse, touch, or pen. Agreement paging, acknowledgment, agreement reopening, consent, and activation of the signing controls were exercised with the keyboard. A mouse supplied the fictional strokes. Both languages exposed the instruction to ask an employee for assistance. Check Collect’s assisted route remains collector quick entry with staff attestation. [D-019](DECISIONS.md#d-019--human-readable-references-2026-12-01-from-ux-review-54)

Human screen-reader verification remains open in both languages, including PDF reading order and the live announcement of the draft warning. Physical phone backgrounding and touch/pen signing were outside this run. The automated expiry test advanced the browser clock without running timers and dispatched the lifecycle events that refresh the warning. It exercised QR recovery guidance and retained the current field value and focus. [Draft expiry regression](../../tests/e2e/check-collect-member.spec.ts), [guided keyboard and signing regression](../../tests/e2e/service-desk-guided.spec.ts)
