import { expect, test, type Page } from "@playwright/test";
import { readFile, mkdir } from "node:fs/promises";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";
import { checkCollect } from "./origins";

const evidence = new URL("../../artifacts/phase-b-fixes/check-collect/collector/", import.meta.url);
const collectorPath = "/collector/checks";
const english = { dashboard: "Collector workspace", search: "Search member, payer or registration reference" };
const chinese = { dashboard: "收集员工作台", search: "按信众、交款人或登记编号搜索" };

async function saveScreenshot(page: Page, name: string) {
  await mkdir(evidence, { recursive: true });
  await page.screenshot({ path: fileURLToPath(new URL(name, evidence)), animations: "disabled" });
}

function collectSecurityViolations(page: Page) {
  const violations: string[] = [];
  page.on("pageerror", (err) => violations.push(err.message));
  page.on("console", (message) => {
    if (message.type() === "error" && /content security policy/i.test(message.text())) {
      violations.push(message.text());
    }
  });
  return violations;
}

async function verifyCsp(page: Page, path: string) {
  const response = await page.goto(checkCollect + path);
  expect(response?.ok()).toBe(true);
  const headers = response?.headers();
  const csp = headers?.["content-security-policy"] ?? "";
  expect(csp).toContain("object-src 'none'");
  expect(csp.match(/script-src [^;]+/)?.[0]).toMatch(/'nonce-[^']+'/);
  expect(csp.match(/script-src [^;]+/)?.[0]).not.toContain("unsafe-inline");
  expect(headers?.["content-security-policy-report-only"]).toBeUndefined();
  const nonce = await page.locator('meta[name="csp-nonce"]').evaluate((el: HTMLElement) => el.nonce);
  expect(csp).toContain(`'nonce-${nonce}'`);
}

const axeSource = process.env.TDS_AXE_SOURCE ?? createRequire(import.meta.url).resolve("axe-core/axe.min.js");

async function scan(page: Page, name: string) {
  const hasAxe = await page.evaluate(() => "axe" in window);
  if (!hasAxe) {
    const source = await readFile(axeSource, "utf8");
    await page.evaluate((code) => {
      const script = document.createElement("script");
      script.nonce = document.querySelector<HTMLMetaElement>('meta[name="csp-nonce"]')!.nonce;
      script.textContent = code;
      document.head.appendChild(script);
      script.remove();
    }, source);
  }
  await page.evaluate(async () => {
    const toasts = document.querySelectorAll("[data-sonner-toast]");
    await Promise.allSettled(Array.from(toasts).flatMap(toast =>
      toast.getAnimations().map(animation => animation.finished)
    ));
  });
  const failures = await page.evaluate(async () => {
    type Violation = { id: string; impact: string; nodes: Array<{ target: string[] }> };
    const { axe } = window as unknown as {
      axe: { run(config: { runOnly: string[] }): Promise<{ violations: Violation[] }> };
    };
    const results = await axe.run({ runOnly: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"] });
    return results.violations
      .filter(({ impact }) => impact === "serious" || impact === "critical")
      .map(({ id, nodes }) => ({ id, targets: nodes.map(({ target }) => target) }));
  });
  expect(failures, name).toEqual([]);
}

async function login(page: Page, role: "admin" | "collector") {
  const password = process.env.TDS_CC_DEMO_PASSWORD ?? process.env.TDS_DEMO_PASSWORD;
  if (!password) throw new Error("Missing disposable test credentials.");
  await verifyCsp(page, "/login");
  await page.locator("#email").fill(`${role}@cc.example.test`);
  await page.locator("#password").fill(password);
  await page.locator('[data-test="login-button"]').press("Enter");
  await expect(page).toHaveURL(checkCollect + "/dashboard");
  await expect(page.getByRole("heading", { name: chinese.dashboard })).toBeVisible();
}

async function post(page: Page, path: string, data: object) {
  const token = await page.locator('meta[name="csrf-token"]').getAttribute("content");
  if (!token) throw new Error("Missing CSRF token.");
  return page.request.post(checkCollect + path, {
    data,
    headers: { Accept: "application/json", "X-CSRF-TOKEN": token, Referer: page.url() },
    maxRedirects: 0,
  });
}

async function provision(admin: Page, label: string, front = false) {
  const location = await post(admin, "/admin/locations", {
    name: label, active: true, required: { front, back: false },
  });
  expect(location.status()).toBe(303);
  const purpose = await post(admin, "/admin/purposes", {
    name_zh: `演示 · ${label}`, name_en: `Sample · ${label}`, active: true, sort: 0,
  });
  expect(purpose.status()).toBe(303);
}

async function options(page: Page, label: string) {
  await page.goto(checkCollect + collectorPath + "/new");
  const location = await page.locator("#quick-location option").filter({ hasText: label }).getAttribute("value");
  const purpose = await page.locator("#quick-purpose option").filter({ hasText: label }).getAttribute("value");
  if (!location || !purpose) throw new Error("Fictional catalog fixtures are missing.");
  return { location, purpose };
}

async function toggleLocale(page: Page, locale: "en" | "zh-CN") {
  await page.getByTestId("locale-toggle").press("Enter");
  await expect(page.locator("html")).toHaveAttribute("lang", locale);
}

async function fixture(page: Page, ids: { location: string; purpose: string }, number: string, name: string, payer: string | null, received: boolean, verified: boolean) {
  const response = await post(page, collectorPath, {
    location_public_id: ids.location,
    values: {
      member_name: name, payer_name: payer, contact: null, check_number: number, check_date: "2026-01-16",
      amount: "120.50", purpose: { kind: "category", purpose_category_id: ids.purpose },
      notes: null, staff_notes: null,
    },
    custody: received ? "received" : "not_received",
    verification: { verification: verified ? "verified" : "unverified", note: null },
    accept: false, replaces_check_id: null, override: null, attestation: { intent: true },
  });
  expect(response.status()).toBe(201);
}

test.describe("collector desktop", () => {
  test.use({ viewport: { width: 1280, height: 800 } });

  test("reviews checks from the keyboard under CSP in both languages", async ({ page, browser }) => {
    const violations = collectSecurityViolations(page);
    const adminContext = await browser.newContext({ ignoreHTTPSErrors: true });
    try {
      const admin = await adminContext.newPage();
      await login(admin, "admin");
      await provision(admin, "示例收款点 A");
    } finally {
      await adminContext.close();
    }
    await login(page, "collector");
    await scan(page, "collector home zh-CN");
    await saveScreenshot(page, "desktop-home-zh-CN.png");
    const ids = await options(page, "示例收款点 A");
    await fixture(page, ids, "10", "示例成员乙", "Example Walter", true, true);
    await fixture(page, ids, "0002", "示例成员甲", "Example Émilie", false, false);
    await fixture(page, ids, "120", "示例成员丙", null, true, false);
    await fixture(page, ids, "145", "示例成员丁", null, false, false);
    await verifyCsp(page, collectorPath);
    await expect(page.getByRole("button", { name: "查看支票 #0002（示例成员甲）" })).toBeVisible();
    await scan(page, "collector workspace zh-CN");
    await saveScreenshot(page, "desktop-workspace-zh-CN.png");

    await page.keyboard.press("/");
    const search = page.getByRole("searchbox", { name: chinese.search });
    await expect(search).toBeFocused();
    await page.keyboard.type("Example");
    await page.keyboard.press("Enter");
    await expect(page.getByText("共 2 笔支票")).toBeVisible();
    await page.keyboard.press("Tab");
    await page.keyboard.press("j");
    const drawer = page.getByRole("dialog");
    await expect(drawer.getByRole("heading", { name: "支票 #0002" })).toBeVisible();
    await page.keyboard.press("j");
    await expect(drawer.getByRole("heading", { name: "支票 #10" })).toBeVisible();
    await page.keyboard.press("k");
    await expect(drawer.getByRole("heading", { name: "支票 #0002" })).toBeVisible();
    await drawer.getByRole("button", { name: "标记已收到" }).press("Enter");
    await expect(drawer.getByText("已收到", { exact: true })).toBeVisible();
    await drawer.getByRole("button", { name: "确认核对无误" }).press("Enter");
    await expect(drawer.getByText("已核对", { exact: true })).toBeVisible();
    await page.keyboard.press("a");
    await expect(drawer.getByText("已审核通过", { exact: true })).toBeVisible();
    await page.keyboard.press("h");
    await expect(drawer.getByRole("heading", { name: "暂缓处理" })).toBeFocused();
    await drawer.getByLabel("原因").pressSequentially("Sample physical review");
    await drawer.getByRole("button", { name: "确认", exact: true }).press("Enter");
    await expect(drawer.getByText("暂缓处理", { exact: true }).first()).toBeVisible();
    const evidenceZh = drawer.getByRole("region", { name: "版本 1" });
    await expect(evidenceZh.locator("dl").first().getByText("演示 · 示例收款点 A", { exact: true })).toBeVisible();
    await expect(evidenceZh.locator("dl").first().getByText("Sample · 示例收款点 A", { exact: true })).toHaveCount(0);
    await expect(evidenceZh.locator('span[lang="en"]')).toHaveText("Sample · 示例收款点 A");
    await expect(page.locator("[data-sonner-toast]")).toHaveCount(0, { timeout: 8_000 });
    await scan(page, "collector drawer zh-CN");
    await saveScreenshot(page, "desktop-drawer-zh-CN.png");
    await evidenceZh.getByRole("heading", { name: "确认凭证" }).scrollIntoViewIfNeeded();
    await saveScreenshot(page, "desktop-acknowledgment-zh-CN.png");
    await page.keyboard.press("Escape");
    await expect(drawer).toBeHidden();
    await expect(page.getByRole("button", { name: "查看支票 #0002（示例成员甲）" })).toBeFocused();

    await toggleLocale(page, "en");
    await expect(page.getByRole("searchbox", { name: english.search })).toBeVisible();
    await scan(page, "collector workspace en");
    await page.keyboard.press("j");
    await expect(drawer.getByRole("heading", { name: "Check #0002" })).toBeVisible();
    const evidenceEn = drawer.getByRole("region", { name: "Version 1" });
    await expect(evidenceEn.locator("dl").first().getByText("Sample · 示例收款点 A", { exact: true })).toBeVisible();
    await expect(evidenceEn.locator('span[lang="zh-CN"]')).toHaveText("演示 · 示例收款点 A");
    await scan(page, "collector drawer en");
    await page.keyboard.press("Escape");
    await page.goto(checkCollect + "/dashboard");
    await expect(page.getByRole("heading", { name: english.dashboard })).toBeVisible();
    await scan(page, "collector home en");
    expect(violations).toEqual([]);
  });

  test("edits catalog settings and scans the administration pages", async ({ page }) => {
    const violations = collectSecurityViolations(page);
    await login(page, "admin");
    await page.getByRole("link", { name: "用途管理" }).click();
    await expect(page.getByRole("heading", { name: "用途管理", exact: true })).toBeVisible();
    await page.getByRole("button", { name: "新增" }).click();
    await page.getByLabel("中文名称").fill("演示茶会");
    await page.getByLabel("英文名称").fill("Fictional tea event");
    await page.getByRole("button", { name: "保存", exact: true }).click();
    await expect(page.getByText("演示茶会", { exact: true })).toBeVisible();
    await scan(page, "admin purposes zh-CN");
    await page.getByRole("link", { name: "收款点管理" }).click();
    await expect(page.getByRole("heading", { name: "收款点管理", exact: true })).toBeVisible();
    await page.getByRole("button", { name: "新增" }).click();
    await page.getByLabel("收款点名称").fill("演示收款点 · 示例");
    await page.getByLabel("支票背面照片").uncheck();
    await page.getByRole("button", { name: "保存", exact: true }).click();
    await expect(page.getByText("演示收款点 · 示例", { exact: true })).toBeVisible();
    await scan(page, "admin locations zh-CN");
    await toggleLocale(page, "en");
    await scan(page, "admin locations en");
    await page.getByRole("link", { name: "Purpose categories" }).click();
    await page.getByRole("button", { name: "Edit Fictional tea event" }).click();
    await page.getByLabel("Active", { exact: true }).last().uncheck();
    await page.getByRole("button", { name: "Save", exact: true }).click();
    await expect(page.getByText("Inactive", { exact: false }).last()).toBeVisible();
    await scan(page, "admin purposes en");
    expect(violations).toEqual([]);
  });
});

test.describe("collector mobile", () => {
  test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

  test("registers a check with a photo and shows the current evidence and grant QR", async ({ page, browser }) => {
    const violations = collectSecurityViolations(page);
    const adminContext = await browser.newContext({ ignoreHTTPSErrors: true });
    try {
      const admin = await adminContext.newPage();
      await login(admin, "admin");
      await provision(admin, "示例收款点 M", true);
    } finally {
      await adminContext.close();
    }

    await login(page, "collector");
    const ids = await options(page, "示例收款点 M");
    await page.locator("#quick-location").selectOption(ids.location);
    await page.locator("#quick-purpose").selectOption("custom");
    await page.getByLabel("自定义用途").fill("演示用途 · 样例");
    await page.getByLabel("信众", { exact: false }).fill("示例移动成员");
    await page.getByLabel("支票号码").fill("00999");
    await page.getByLabel("支票日期").fill("2026-01-11");
    await page.getByLabel("金额").fill("18.25");
    const jpeg = await page.evaluate(() => {
      const canvas = document.createElement("canvas");
      canvas.width = 1500;
      canvas.height = 950;
      const ctx = canvas.getContext("2d")!;
      ctx.fillStyle = "white";
      ctx.fillRect(0, 0, 1500, 950);
      ctx.fillStyle = "black";
      ctx.font = "bold 85px sans-serif";
      ctx.fillText("SAMPLE · VOID · 演示", 120, 410);
      ctx.font = "48px monospace";
      ctx.fillText("000000000 000000000000 0000", 120, 830);
      return canvas.toDataURL("image/jpeg").split(",")[1];
    });
    await page.getByLabel("支票正面照片").setInputFiles({
      name: "fictional-check.jpg", mimeType: "image/jpeg", buffer: Buffer.from(jpeg, "base64"),
    });
    await page.getByLabel("我确认已按所示信息登记此支票。").check();
    await scan(page, "quick entry zh-CN");
    await saveScreenshot(page, "mobile-quick-entry-zh-CN.png");
    const [creation] = await Promise.all([
      page.waitForResponse(res => res.url() === checkCollect + collectorPath && res.request().method() === "POST"),
      page.getByRole("button", { name: "登记支票", exact: true }).click(),
    ]);
    expect(creation.status()).toBe(201);
    await expect(page.getByRole("status").getByText("已登记支票 #00999。")).toBeVisible();
    await expect(page.locator("#quick-member_name")).toBeFocused();
    await toggleLocale(page, "en");
    await scan(page, "quick entry en");
    await toggleLocale(page, "zh-CN");
    await verifyCsp(page, collectorPath + "?filter[q]=示例移动成员");
    await expect(page.getByRole("table")).toBeHidden();
    await expect(page.getByRole("button", { name: "查看支票 #00999（示例移动成员）" })).toBeVisible();
    await scan(page, "mobile workspace zh-CN");
    await saveScreenshot(page, "mobile-workspace-zh-CN.png");
    await page.getByRole("button", { name: "查看支票 #00999（示例移动成员）" }).click();
    const drawer = page.getByRole("dialog");
    await expect(drawer.getByRole("heading", { name: "支票 #00999" })).toBeVisible();
    const photo = drawer.getByRole("img", { name: "支票正面照片" });
    await expect(photo).toBeVisible();
    await expect.poll(() => photo.evaluate((el: HTMLImageElement) => el.naturalWidth)).toBe(1500);
    await drawer.getByRole("button", { name: "放大支票正面照片" }).click();
    await expect(drawer.getByRole("button", { name: "缩小支票正面照片" })).toHaveAttribute("aria-pressed", "true");
    await drawer.getByRole("button", { name: "缩小支票正面照片" }).click();
    const close = drawer.getByRole("button", { name: "关闭支票详情" });
    expect((await close.boundingBox())?.height).toBeGreaterThanOrEqual(44);
    await scan(page, "mobile drawer zh-CN");
    await saveScreenshot(page, "mobile-drawer-zh-CN.png");
    await photo.scrollIntoViewIfNeeded();
    await saveScreenshot(page, "mobile-photo-zh-CN.png");
    await drawer.getByRole("button", { name: "要求修改", exact: true }).click();
    await drawer.getByLabel("金额", { exact: true }).check();
    await drawer.getByLabel("原因").fill("演示用途");
    await drawer.getByRole("button", { name: "确认", exact: true }).click();
    await drawer.getByRole("button", { name: "生成限时链接" }).click();
    await drawer.getByLabel("原因").fill("演示更正");
    await drawer.getByRole("button", { name: "确认", exact: true }).click();
    const qr = drawer.getByRole("img", { name: "限时登记链接二维码" });
    await expect(qr).toBeVisible();
    await expect.poll(() => qr.evaluate((el: HTMLImageElement) => el.naturalWidth)).toBe(180);
    await expect(drawer.getByRole("link", { name: /\/s\/c\// })).toHaveAttribute("rel", "noreferrer");
    await drawer.getByRole("button", { name: "隐藏链接" }).click();
    await expect(qr).toBeHidden();
    await drawer.getByRole("button", { name: "关闭支票详情" }).click();
    await toggleLocale(page, "en");
    await scan(page, "mobile workspace en");
    await page.getByRole("button", { name: "Review check #00999 (示例移动成员)" }).click();
    await scan(page, "mobile drawer en");
    expect(violations).toEqual([]);
  });
});
