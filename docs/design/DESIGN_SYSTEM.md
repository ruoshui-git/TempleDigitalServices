# Temple Digital Services — Design System (v0.1 draft)

_Owner: root agent. Every frontend worker MUST use these tokens and conventions. No app may invent its own palette, type scale or terminology. Implemented in the shared package `packages/design` (CSS tokens + Tailwind 4 `@theme` + shadcn-vue CSS-variable theme, D-005)._

## 1. Character

Quiet, legible, trustworthy, like a well-kept ledger in a calm room.

- Warm paper-and-ink neutrals with one restrained ochre accent (赭石, the colour of monastic robes).
- No lotus motifs, gradients, glassmorphism, decorative illustrations, dashboard "stat cards" for their own sake, or animation beyond quick state feedback (≤ 150 ms, honouring `prefers-reduced-motion`).
- Density follows the audience: members and visitors get spacious, single-task screens; staff get compact, keyboard-first tables.

## 2. Naming

| Product | 中文 | Short | Route base |
|---|---|---|---|
| Umbrella | 寺院数字化服务平台 | — | — |
| Service Desk | 双屏协同业务办理系统 | 服务台 | `service-desk` app |
| Check Collect | 支票自助登记与移交系统 | 支票登记 | `check-collect` app |

- The header shows the product's Chinese short name plus the English name in smaller text: `服务台 · Service Desk`.
- Interface names: Employee console 员工工作台, Visitor kiosk 访客屏, Member submission 信众登记, Collector workspace 收集员工作台, Secretary review 总秘书处.

## 3. Colour tokens

Semantic tokens are defined as CSS custom properties. Components never use raw hex values.

### Brand — ochre 赭
| 50 | 100 | 200 | 300 | 400 | 500 | 600 | 700 | 800 | 900 |
|---|---|---|---|---|---|---|---|---|---|
| #FBF6EF | #F4E7D4 | #E8CBA4 | #D9A86E | #C98A45 | #B06F2C | #935A22 | #77481C | #5C3817 | #432912 |

### Neutral — ink on paper 墨
| 50 | 100 | 200 | 300 | 400 | 500 | 600 | 700 | 800 | 900 |
|---|---|---|---|---|---|---|---|---|---|
| #FAF9F7 | #F2F0EC | #E4E0D9 | #CBC5BB | #A39C90 | #7A7368 | #5C564D | #45403A | #2E2A26 | #1C1A17 |

### Status (text/icon on light backgrounds; tinted 50-level backgrounds for badges)
| Role | Token | Hex | Use |
|---|---|---|---|
| success | `--tds-success` | #2F6B4F (jade 翠) | accepted, submitted to secretary, online |
| warning | `--tds-warning` | #8F5D00 | on hold, needs attention, prepared-but-not-submitted |
| error | `--tds-error` | #A3322A (cinnabar 朱) | correction/replacement required, validation errors, offline |
| info | `--tds-info` | #2F5A8A (indigo 靛) | informational, in-progress, external form active |

### Semantic mapping (light theme)
- `--tds-bg` = neutral-50 · `--tds-surface` = #FFFFFF · `--tds-surface-muted` = neutral-100 · `--tds-border` = neutral-200
- `--tds-text` = neutral-900 · `--tds-text-muted` = neutral-600 · `--tds-text-subtle` = **#6F685D** (≥ 4.8:1 on white, bg and surface-muted; used for metadata, never for instructions). The raw neutral-500 is for borders and icons only, because it measures 4.46:1 on bg and fails AA for text.
- `--tds-primary` = brand-700 (button fill, white text, 7.7:1) · `--tds-primary-hover` = brand-800 (10.3:1) · `--tds-focus` = brand-500 ring, 3 px, 2 px offset (4.1:1 vs white; non-text needs ≥ 3:1)
- Badge tints: success #EAF3EE, warning #FBF3E2, error #FBECEA, info #EAF0F7 (status text on tint measures 5.1–6.2:1).

_Contrast ratios computed 2026-12-01 with the WCAG relative-luminance formula._
- Dark theme: **not required** for the POC. Staff UIs may add it later; the kiosk and member flows stay light for print-like legibility.

Contrast rule: all text and essential icons meet WCAG 2.2 AA (4.5:1 body, 3:1 ≥ 24px or bold 18.66px). Colour is never the only status signal — always pair it with text and/or an icon.

## 4. Typography

```css
--tds-font-sans: system-ui, -apple-system, "PingFang SC", "Hiragino Sans GB",
  "Microsoft YaHei UI", "Microsoft YaHei", "Noto Sans CJK SC", "Noto Sans SC",
  "Source Han Sans SC", sans-serif;
--tds-font-mono: ui-monospace, "Cascadia Mono", "SFMono-Regular", Menlo, monospace;
```

- `<html lang="zh-CN">` when Chinese is active (`lang="en"` for English) so CJK glyph selection is correct.
- **Numbers:** amounts, check numbers, dates and IDs use `font-variant-numeric: tabular-nums`. Amounts are right-aligned in tables.
- PDFs bundle **Noto Sans CJK SC** (Regular, Bold; OFL) and never rely on system fonts.

| Scale step | Staff (desktop) | Member (mobile) | Kiosk |
|---|---|---|---|
| body | 15 px / 1.6 | 18 px / 1.7 | 24 px / 1.6 |
| small/meta | 13 px | 15 px | 18 px |
| h3 | 17 px semibold | 20 px | 28 px |
| h2 | 20 px semibold | 24 px | 36 px |
| h1 | 24 px semibold | 28 px | 44 px |

Chinese text uses no italics and no letter-spacing tricks. Emphasis comes from weight and colour only.

## 5. Spacing, shape, elevation

- 4 px base grid: 4, 8, 12, 16, 24, 32, 48, 64.
- Radius: 6 px for controls, 10 px for panels, 9999 px for badges. No heavy shadows: one `--tds-shadow-1` (0 1px 2px rgb(28 26 23 / .08)) for popovers and dialogs. Panels are separated by borders, not shadows.
- Touch targets: member ≥ 48×48 px, kiosk ≥ 64×64 px, staff ≥ 32 px (44 px on touch devices via `@media (pointer: coarse)`).

## 6. Layout patterns

| Audience | Pattern |
|---|---|
| Member (mobile) | Single column, max-width 560 px, one task per screen. A step indicator shows `第 2 步，共 5 步`. The primary action sits at the bottom and stays reachable above the keyboard. "上一步" is always available before submit. |
| Visitor kiosk | Full-screen and chrome-less. A top band shows only the temple/product name and a status line. Content sits centred, max-width 960 px. Exactly one primary action, plus a secondary action where one is needed. Nothing is hidden behind hover. Idle and waiting states are calm, not blank. |
| Employee console | Two-pane layout: a live **kiosk mirror** (scaled preview of exactly what the visitor sees) on the right, and controls, session timeline and responses on the left. A persistent header shows kiosk selection and connection status. |
| Collector | Dense table workspace. The left filter rail collapses; the main table has a fixed header; selecting a row opens a **side drawer** with images, acknowledgment and actions, so a check can be reviewed without leaving the table. Keyboard: `J/K` next/prev, `A` accept, `H` hold, `/` search, `Esc` close drawer. |
| Secretary | Batch list → batch detail (summary header with count, total, date range, revision and downloads; records table; image viewer). Read-only by default. |

Responsive breakpoints are Tailwind defaults (`sm` 640, `md` 768, `lg` 1024, `xl` 1280). Staff UIs must remain usable on a phone (stacked cards replace table rows below `md`).

## 7. Component conventions (shadcn-vue on Reka UI, D-005)

- **Buttons:** one `default` (primary) per view region. Secondary actions use `outline`. Destructive actions use `destructive` and always confirm in an `AlertDialog` that names the object, e.g. `退回支票 #00123（张三）？`.
- **Status badges:** `StatusBadge` (shared, built on shadcn `Badge`) with a tinted background and an icon. One mapping table lives in code (`statusMeta`), shared by every view, export label and test.
- **Forms:**
  - The label always sits above the field; placeholders are never the only label.
  - Required fields are marked `*` with a legend. Optional fields say `（选填）`.
  - Validate on blur, then on change once a field has an error.
  - Server errors are mapped to fields. A summary at the top links to each error.
  - Money inputs show a `$` prefix, `inputmode="decimal"`, and are stored as cents.
  - Check numbers use `inputmode="numeric"` and keep leading zeros.
- **Loading:** skeleton rows in tables; button spinner plus disabled state for submissions; never a full-page spinner after first load.
- **Empty states:** one sentence on what is missing plus the next action, e.g. `还没有待审核的支票。信众提交后会出现在这里。`
- **Errors:** plain language plus a recovery action plus a short error code for staff support, e.g. `上传失败，请检查网络后重试。（E-UPLOAD-02）`. Never a stack trace.
- **Success:** a toast for routine actions; a full confirmation screen for member and visitor completions.
- **Signatures:** a canvas inside a bordered "paper" area with a baseline and the caption `请在框内签名`. Actions are `清除重写` and `确认签名`. The confirm button stays disabled until there are strokes. An intent statement sits directly above the canvas.

## 8. Terminology (zh-CN ↔ en)

| zh-CN | en | Notes |
|---|---|---|
| 支票 | check | |
| 支票号码 | check number | string, keep leading zeros |
| 支票日期 | check date | |
| 金额 | amount | |
| 信众 / 交款人 | member / payer | the payer may differ from the member |
| 用途 | purpose | |
| 自定义用途 | custom purpose | per-record only |
| 收集员 | collector | |
| 总秘书处 | general secretary (office) | |
| 收款点 | collection location | |
| 批次 | batch | |
| 收集中 / 待移交 / 已移交总秘书处 | open / prepared for handover / submitted | batch statuses |
| 草稿 / 待审核 / 暂缓处理 / 待修改 / 待更换支票 / 已审核通过 / 已退回 | draft / submitted / on hold / correction required / replacement required / accepted / returned | check statuses |
| 实物状态：未收到 / 已收到 / 已退还 | physical: not received / received / returned to member | tracked separately |
| 确认签名 | confirm signature | |
| 员工工作台 / 访客屏 | employee console / visitor kiosk | |
| 添加设备 | Add a device | Signed-in staff console navigation |
| 设备设置 | Device setup | Host page for the public certificate and kiosk link |
| 电量 {level}% | Battery {level}% | Console battery level |
| 电池电量 {level}% | Battery {level}% | Accessible battery level |
| 正在充电 | charging | Accessible charging state, shown with a charging mark |
| 电量低 | Battery low | Warning at 20% or less while discharging |
| 业务会话 | service session | |
| 外部表单 | external form | |
| 返回服务台 | return to service desk | |

Copy rules:
- Address members and visitors politely with `您`.
- Prefer verbs on buttons (`提交登记`, `确认无误`).
- Never imply acceptance on submission: use `已提交，请将支票投入收集箱`, not `已收款`.

## 9. Documents (PDF/XLSX)

- **PDF:**
  - A4 portrait, 18 mm margins, Noto Sans CJK SC.
  - Header: custom heading (e.g. `端午节敬仪专用收费表`), batch ID, revision, location, date range.
  - Table header repeats on every page; amounts right-aligned with tabular figures.
  - Footer: `第 X 页 / 共 Y 页`, generated timestamp, and the manifest checksum `清单校验码` (the SHA-256 of the batch manifest; a PDF cannot contain its own hash, AR-04).
  - The last page has totals and the collector signature area: `收集员签名：________ 日期：________`.
  - Fictional-data watermark `演示数据 · SAMPLE` in the POC.
- **XLSX:**
  - Row 1 is a frozen header and columns are auto-sized.
  - Dates are real dates (`yyyy-mm-dd`), amounts are numbers (`#,##0.00`), check numbers are text.
  - A totals row uses SUM over the range, and the app-computed total is written beside it for cross-checking.
  - A metadata sheet holds batch ID, revision and generated time.
  - No images.

## 10. Accessibility baseline

WCAG 2.2 AA:
- full keyboard operability for staff UIs;
- visible focus;
- labels for all controls;
- `aria-live="polite"` for kiosk screen changes and toasts;
- no time limits on members without warning;
- support zoom to 200 %;
- axe scans in Playwright for each primary screen in both languages.
