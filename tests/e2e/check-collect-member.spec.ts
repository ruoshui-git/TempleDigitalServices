import AxeBuilder from "@axe-core/playwright";
import { devices, expect, test, webkit, type Page, type Response } from "@playwright/test";
import { execFileSync } from "node:child_process";
import { existsSync, readdirSync, statSync } from "node:fs";
import { homedir } from "node:os";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { checkCollect, memberHttp } from "./origins";

const app = fileURLToPath(new URL("../../apps/check-collect/", import.meta.url));
const evidence = fileURLToPath(new URL("../../artifacts/phase-b/cc-member/", import.meta.url));
const write = { Origin: memberHttp, "X-TDS-Client": "1", Accept: "application/json" };
const cookieName = "tds_cc_member";
const localPhp = join(homedir(), ".config", "herd-lite", "bin", "php");
const php = process.env.TDS_MEMBER_E2E_PHP ?? (existsSync(localPhp) ? localPhp : "php");
let database: string;
let landing: string;

function browserFixture<T>(...arguments_: string[]): T {
  const env = {
    ...process.env,
    ...(process.env.TDS_MEMBER_E2E_ENV_PATH && { TDS_ENV_PATH: process.env.TDS_MEMBER_E2E_ENV_PATH }),
    APP_ENV: "testing",
    APP_DEBUG: "false",
    DB_CONNECTION: "sqlite",
    DB_DATABASE: database,
  };
  const output = execFileSync(php, ["tests/Fixtures/member-browser.php", ...arguments_], {
    cwd: app,
    env,
    encoding: "utf8",
    stdio: ["ignore", "pipe", "pipe"],
  });
  return JSON.parse(output) as T;
}

function newestSmokeDatabase() {
  const runs = fileURLToPath(new URL("../../runtime-data/dev/", import.meta.url));
  const newest = readdirSync(runs)
    .filter((name) => name.startsWith("smoke."))
    .sort((a, b) => statSync(join(runs, b)).mtimeMs - statSync(join(runs, a)).mtimeMs)[0];
  if (!newest) throw new Error("A disposable Check Collect smoke database is required.");
  return join(runs, newest, "check-collect.sqlite");
}

test.beforeAll(async ({ request }) => {
  await expect
    .poll(async () => (await request.get(`${checkCollect}/up`).catch(() => null))?.status())
    .toBe(200);
  database = process.env.TDS_MEMBER_E2E_DATABASE ?? newestSmokeDatabase();
  execFileSync(php, ["artisan", "tds:member-check-fixtures", "--no-ansi"], {
    cwd: app,
    stdio: ["ignore", "pipe", "pipe"],
  });
  const { slug } = browserFixture<{ slug: string }>("catalog");
  landing = `${memberHttp}/s/${slug}`;
});

async function axe(page: Page, screen: string) {
  const results = await new AxeBuilder({ page })
    .withTags(["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"])
    .analyze();
  expect(
    results.violations
      .filter((violation) => violation.impact === "serious" || violation.impact === "critical")
      .map(({ id }) => id),
    screen,
  ).toEqual([]);
}

function csp(response: Response | null) {
  const headers = response?.headers() ?? {};
  expect(headers["cache-control"]).toContain("no-store");
  expect(headers["referrer-policy"]).toBe("no-referrer");
  expect(headers["access-control-allow-origin"]).toBeUndefined();
  const nonce = headers["content-security-policy"]?.match(/script-src 'self' 'nonce-([^']+)'/);
  expect(Boolean(nonce?.[1])).toBe(true);
  expect(headers["content-security-policy"]).toContain("frame-ancestors 'none'");
  expect(headers["content-security-policy"]).not.toContain("unsafe-eval");
}

async function evidencePhoto(page: Page, name: string, fullPage = false) {
  await page.evaluate(() => {
    document.documentElement.dataset.tdsScreenshot = "true";
  });
  try {
    await page.screenshot({ path: join(evidence, `${name}.png`), fullPage, caret: "initial" });
  } finally {
    await page.evaluate(async () => {
      await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
      delete document.documentElement.dataset.tdsScreenshot;
    });
  }
}

const copy = {
  zh: {
    landing: "信众登记",
    start: "开始登记",
    details: "填写支票信息",
    purpose: "选择用途",
    photos: "拍摄支票照片",
    front: "支票正面",
    backSide: "支票背面",
    uploaded: "照片已上传",
    retry: "重新上传",
    review: "核对登记信息",
    approved: "确认无误",
    signature: "签名确认",
    confirm: "确认签名",
    submit: "提交登记",
    receipt: "登记已提交",
    box: "请将支票原件投入收集箱",
    next: "继续",
    back: "上一步",
    correction: "修改登记",
    link: "打开登记链接",
    missing: "此登记或链接不可用",
  },
  en: {
    landing: "Register a check",
    start: "Start registration",
    details: "Check details",
    purpose: "Choose a purpose",
    photos: "Photograph the check",
    front: "Front of check",
    backSide: "Back of check",
    uploaded: "Photo uploaded",
    retry: "Retry upload",
    review: "Review your registration",
    approved: "Confirm details",
    signature: "Sign and confirm",
    confirm: "Confirm signature",
    submit: "Submit registration",
    receipt: "Registration submitted",
    box: "place the original check in the collection box",
    next: "Continue",
    back: "Back",
    correction: "Update your registration",
    link: "Open your registration link",
    missing: "This registration or link is unavailable",
  },
} as const;

function step(page: Page, label: string) {
  return expect(page.getByRole("heading", { level: 1, name: label, exact: true })).toBeVisible();
}

function responseFor(page: Page, method: string, suffix: string) {
  return page.waitForResponse(
    (response) =>
      response.request().method() === method && new URL(response.url()).pathname.endsWith(suffix),
  );
}

async function draw(page: Page, confirm: string) {
  const pad = page.locator("canvas");
  await pad.scrollIntoViewIfNeeded();
  const box = await pad.boundingBox();
  if (!box) throw new Error("The signature pad was not visible.");
  await page.mouse.move(box.x + 25, box.y + box.height * 0.65);
  await page.mouse.down();
  await page.mouse.move(box.x + 56, box.y + box.height * 0.32, { steps: 5 });
  await page.mouse.move(box.x + 82, box.y + box.height * 0.62, { steps: 5 });
  await page.mouse.move(box.x + 121, box.y + box.height * 0.42, { steps: 6 });
  await page.mouse.up();
  await page.getByRole("button", { name: confirm, exact: true }).click();
}

for (const { name, language } of [
  { name: "iPhone 14", language: "zh" },
  { name: "Pixel 7", language: "en" },
] as const) {
  test(`${name} completes submission, exact replay and one-time correction under CSP with axe`, async ({
    browser,
  }) => {
    test.skip(
      name === "iPhone 14" && !existsSync(webkit.executablePath()),
      "The iPhone 14 checks require Playwright WebKit.",
    );
    test.setTimeout(110_000);
    const engine = name === "iPhone 14" ? await webkit.launch() : browser;
    const { defaultBrowserType: _, ...device } = devices[name];
    const context = await engine.newContext(device);
    const page = await context.newPage();
    const labels = copy[language];
    const cspFailures: string[] = [];
    await page.exposeFunction("reportTdsCspViolation", (directive: string) => {
      cspFailures.push(directive);
    });
    await page.addInitScript(() => {
      document.addEventListener("securitypolicyviolation", (event) => {
        // Playwright's WebKit screenshot prep briefly appends an empty inline stylesheet.
        const screenshotStyle =
          document.documentElement.dataset.tdsScreenshot &&
          event.effectiveDirective === "style-src-elem" &&
          event.blockedURI === "inline";
        if (!screenshotStyle) {
          void (
            window as unknown as { reportTdsCspViolation(directive: string): Promise<void> }
          ).reportTdsCspViolation(event.effectiveDirective);
        }
      });
    });

    try {
      csp(await page.goto(landing));
      await expect(page.locator("html")).toHaveAttribute("lang", "zh-CN");
      if (language === "en") await page.getByRole("button", { name: "Switch to English" }).click();
      await expect(page.locator("html")).toHaveAttribute(
        "lang",
        language === "en" ? "en" : "zh-CN",
      );
      await step(page, labels.landing);
      await axe(page, `${name} landing`);
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-landing");

      const started = responseFor(page, "POST", "/drafts");
      await page.getByRole("button", { name: labels.start }).click();
      const created = await started;
      expect(created.status()).toBe(201);
      const draft = (await created.json()) as { public_id: string; revision: number };
      const path = `${memberHttp}/s/drafts/${draft.public_id}`;
      const cookies = await context.cookies(memberHttp + "/s/");
      expect(cookies.map(({ name }) => name)).toEqual([cookieName]);
      expect(cookies[0]).toMatchObject({
        httpOnly: true,
        secure: false,
        sameSite: "Strict",
        path: "/s/",
      });

      await step(page, labels.details);
      await axe(page, `${name} details`);
      const bodySize = await page
        .locator("main")
        .evaluate((element) => getComputedStyle(element).fontSize);
      expect(bodySize).toBe("18px");
      expect(
        (await page.getByRole("button", { name: labels.next }).boundingBox())?.height,
      ).toBeGreaterThanOrEqual(48);
      await page.locator("#member_name").fill("Sample Member");
      await page.locator("#payer_name").fill("Sample Payer");
      await page.locator("#check_number").fill("00042");
      await page.locator("#check_date").fill("2026-01-15");
      await page.locator("#amount").fill("123.45");
      await page.getByRole("button", { name: labels.next }).click();
      await step(page, labels.purpose);
      await axe(page, `${name} purpose`);
      await page
        .getByRole("radio", { name: language === "en" ? "Lamp offering" : "香灯供养" })
        .check();
      await page.getByRole("button", { name: labels.next }).click();
      await step(page, labels.photos);
      const front = page.getByRole("region", { name: labels.front });
      const back = page.getByRole("region", { name: labels.backSide });
      await expect(front.locator("input[capture]")).toHaveAttribute("capture", "environment");

      const current = (await (await context.request.get(path)).json()) as { revision: number };
      const invalid = await context.request.post(`${path}/images/front`, {
        headers: write,
        multipart: {
          expected_revision: String(current.revision),
          image: {
            name: "invalid.heic",
            mimeType: "image/heic",
            buffer: Buffer.from("fictional invalid image"),
          },
        },
      });
      expect(invalid.status()).toBe(415);
      expect(await invalid.json()).toMatchObject({ error: { code: "E-IMG-FORMAT" } });

      await page.route("**/images/front", (route) => route.abort("failed"), { times: 1 });
      const picker = page.waitForEvent("filechooser");
      await front.getByRole("button", { name: language === "en" ? "Take photo" : "拍照" }).click();
      await (await picker).setFiles(join(evidence, "fixtures", "front.jpg"));
      await expect(front.getByRole("alert")).toContainText("E-NETWORK");
      await front.getByRole("button", { name: labels.retry }).click();
      await expect(front.getByText(labels.uploaded)).toBeVisible();
      await back
        .locator("input[type=file]:not([capture])")
        .setInputFiles(join(evidence, "fixtures", "back.jpg"));
      await expect(back.getByText(labels.uploaded)).toBeVisible();
      await axe(page, `${name} photos`);
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-photos", true);

      const reviewed = responseFor(page, "POST", "/review");
      await page.getByRole("button", { name: labels.next }).click();
      const review = await (await reviewed).json();
      await step(page, labels.review);
      await expect(page.getByText("$123.45", { exact: true })).toBeVisible();
      await expect(page.getByText("00042", { exact: true })).toBeVisible();
      await expect(page.getByText("香灯供养", { exact: true })).toBeVisible();
      await expect(page.getByText("Lamp offering", { exact: true })).toBeVisible();
      await expect(page.getByText(review.payload.intent[language], { exact: true })).toBeVisible();
      for (const side of ["front", "back"]) {
        expect(review.payload.images[side]).toMatch(/^[a-f0-9]{64}$/);
        await expect(page.getByText(review.payload.images[side], { exact: true })).toBeVisible();
      }
      await axe(page, `${name} review`);
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-review", true);
      await page.getByRole("button", { name: labels.approved }).click();
      await step(page, labels.signature);
      await expect(page.getByRole("button", { name: labels.submit })).toBeDisabled();
      await page.getByRole("button", { name: labels.back }).click();
      await step(page, labels.review);
      await page.getByRole("button", { name: labels.approved }).click();
      await step(page, labels.signature);
      await expect(page.getByText(review.payload.intent[language], { exact: true })).toBeVisible();
      await axe(page, `${name} signature`);
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-signature");
      await draw(page, labels.confirm);

      const submitted = responseFor(page, "POST", "/submit");
      await page.getByRole("button", { name: labels.submit }).click();
      const submission = await submitted;
      expect(submission.status()).toBe(200);
      const post = submission.request();
      const body = post.postDataJSON();
      expect(body.review_digest).toBe(review.review_digest);
      expect(body.intent).toBe(true);
      await expect(page).toHaveURL(`${memberHttp}/s/receipt`);
      await step(page, labels.receipt);
      await expect(page.getByText(labels.box, { exact: false })).toBeVisible();
      await axe(page, `${name} receipt`);
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-receipt");

      const replayHeaders = {
        ...write,
        "Idempotency-Key": (await post.allHeaders())["idempotency-key"],
      };
      const replay = await context.request.post(`${path}/submit`, {
        headers: replayHeaders,
        data: body,
      });
      expect(replay.status()).toBe(200);
      expect(await replay.json()).toMatchObject({ reference: draft.public_id });
      const mismatch = await context.request.post(`${path}/submit`, {
        headers: replayHeaders,
        data: { ...body, review_digest: "a".repeat(64) },
      });
      expect(mismatch.status()).toBe(404);

      const { url } = browserFixture<{ url: string }>("correction", draft.public_id);
      const inert = await page.goto(memberHttp + url);
      csp(inert);
      expect((await inert?.text())?.includes(url.split("/").at(-1) ?? "unset")).toBe(false);
      await step(page, labels.link);
      await axe(page, `${name} inert link`);
      await page.reload();
      await step(page, labels.link);
      const redemption = responseFor(page, "POST", "/c/redeem");
      await page.getByRole("button", { name: labels.next }).click();
      expect((await redemption).status()).toBe(303);
      await expect(page).toHaveURL(`${memberHttp}/s/fix`);
      await step(page, labels.details);
      await expect(page.getByText(labels.correction, { exact: true })).toBeVisible();
      await axe(page, `${name} correction`);
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-correction");
      await page.locator("#amount").fill("124.00");
      await page.getByRole("button", { name: labels.next }).click();
      await step(page, labels.purpose);
      await page.getByRole("button", { name: labels.next }).click();
      await step(page, labels.photos);
      await expect(front.getByText(labels.uploaded)).toBeVisible();
      await page.getByRole("button", { name: labels.next }).click();
      await step(page, labels.review);
      await expect(page.getByText("$124.00", { exact: true })).toBeVisible();
      await page.getByRole("button", { name: labels.approved }).click();
      await draw(page, labels.confirm);
      await page.getByRole("button", { name: labels.submit }).click();
      await step(page, labels.receipt);
      await page.goto(memberHttp + url);
      await page.getByRole("button", { name: labels.next }).click();
      await expect(page.getByRole("alert")).toContainText(labels.missing);
      if (language === "en") {
        await page.getByRole("button", { name: "切换到中文" }).click();
        await page.goto(`${memberHttp}/s/receipt`);
        await step(page, copy.zh.receipt);
        await evidencePhoto(page, "pixel7-zh-receipt");
      }
      expect(cspFailures).toEqual([]);
    } finally {
      await context.close();
      if (name === "iPhone 14") await engine.close();
    }
  });
}

test("1280 × 800 desktop QR landing uses the Chinese member layout", async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  csp(await page.goto(landing));
  await step(page, copy.zh.landing);
  await axe(page, "desktop QR landing");
  await evidencePhoto(page, "desktop-1280x800-zh-landing");
});
