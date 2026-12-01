# Research 1.2 — Frontend, capture, signature and support libraries

_Delegate: codex_ws3 / gpt-6.2-sol (high). Task `delegate-task:cf50a1cd`. Received 2026-12-01. Condensed by root. Versions and dates are as reported for 2026-11-30._

| Need | Choice | Version | License | Rationale and pitfalls |
|---|---|---|---|---|
| Vue components | **Nuxt UI** (usable without Nuxt via Vite plugin `router: 'inertia'`) | 4.13.1 (2026-11-23) | MIT | Official Laravel/Inertia setup, Tailwind 4 semantic tokens, `zh_cn` locale, UTable (TanStack sort/filter/pagination/selection), UForm with Zod, UModal, `llms.txt` for agents. Tailwind 4 needs Safari ≥ 16.4, so check the oldest member phones. |
| Signature | **signature_pad** used directly in a small Vue component | 5.1.8 (2026-11-27) | MIT | Pointer events (Touch Events on iOS), velocity-based width. Scale the canvas by DPR and keep stroke data across resize/rotation. Limit `touch-action:none` to the canvas. `vue-signature-pad` has been stale since 2022. |
| Check photos | Native `<input type=file accept=image/* capture=environment>` ("Take photo") plus a second input without `capture` ("Choose photo"); **Compressor.js** | 1.4.0 | MIT | Native capture does **not** need a secure context (getUserMedia does). Safari may return HEIC, so normalize server-side and handle EXIF orientation. Uploads use progress, visible retry and an idempotency key; tus only if resumable uploads prove necessary. Blur detection is an advisory canvas Laplacian-variance check, no OpenCV.js. |
| QR | **chillerlan/php-qrcode**, server-side SVG | 6.0.1 | MIT/Apache-2.0 | Show a readable URL next to the code. endroid 6.2 requires PHP 8.5. |
| Kiosk forms | Hand-written Vue forms + Nuxt UI `UForm` + **Zod** | Zod 4.6.7 | MIT | For 1–3 forms. Staff send a versioned template ID; Laravel validates. Rejected: SurveyJS (Creator/PDF are commercial), FormKit (Pro is paid), JSON Forms. Revisit if staff ever author forms. |
| PDF review | **pdfjs-dist** | 6.5.438 | Apache-2.0 | Serves the exact immutable stored bytes. The signature binds server-side to document ID + SHA-256. Chromium's built-in viewer is browser-managed; server-side images lose text. |
| i18n | **vue-i18n** + **laravel-lang/lang** | 11.4.24 / 15.39.2 | MIT | Map `zh-CN` ↔ Laravel `zh_CN`. Alternative: `laravel-vue-i18n` 2.9.0 for shared catalogs. |
| a11y testing | **@axe-core/playwright** | 4.14.1 | MPL-2.0 | Also manual keyboard, zoom, VoiceOver/TalkBack. |
| CJK fonts | System stack (PingFang SC / Microsoft YaHei / Android CJK) + `fonts-noto-cjk` on the kiosk | Noto CJK 2.004 | OFL 1.1 | Self-host Noto Sans SC WOFF2 subsets only if consistency demands it. PDFs embed Noto explicitly. |

Alternatives considered for components:
- PrimeVue 5 moved to the proprietary PrimeUI license, and 4.5.5 is the last MIT release.
- shadcn-vue 2.9 + Reka 2.12 means more table assembly.
- Element Plus 2.14.9 and Naive UI 2.45.3 are capable, but their theming is less token-centric.
