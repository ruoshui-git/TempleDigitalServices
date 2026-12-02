import AxeBuilder from "@axe-core/playwright";
import { devices, expect, test, webkit, type Locator, type Page, type Response } from "@playwright/test";
import { existsSync } from "node:fs";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { fixtureEnvironment, runFixture } from "./check-collect-fixtures";
import { checkCollect, memberHttp } from "./origins";

const evidence = fileURLToPath(new URL("../../artifacts/phase-b-fixes/check-collect/member/", import.meta.url));
const fixtures = fileURLToPath(new URL("../../artifacts/phase-b/cc-member/fixtures/", import.meta.url));
const write = { Origin: memberHttp, "X-TDS-Client": "1", Accept: "application/json" };
const cookieName = "tds_cc_member";
const draftExpiryHeader = "x-tds-draft-expires-at";
let fixtureEnv: NodeJS.ProcessEnv;
let landing: string;

function browserFixture<T>(...arguments_: string[]): T {
  const output = runFixture(["tests/Fixtures/member-browser.php", ...arguments_], fixtureEnv);
  return JSON.parse(output) as T;
}

test.beforeAll(async ({ request }) => {
  await expect
    .poll(async () => (await request.get(`${checkCollect}/up`).catch(() => null))?.status())
    .toBe(200);
  fixtureEnv = fixtureEnvironment("testing");
  runFixture(["artisan", "tds:member-check-fixtures", "--no-ansi"], fixtureEnv, true);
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
    clear: "清除重写",
    submit: "提交登记",
    signingAssistance: "需要签名协助？请联系收集员。",
    signatureConfirmed: "签名已确认。请提交登记。",
    technical: "技术信息",
    correctionAmount: "收集员请您修改金额。",
    correctionPurpose: "收集员请您修改用途。",
    correctionFront: "收集员请您更换支票正面照片。",
    amountPositive: "请输入大于 $0.00 的金额。",
    nameRequired: "请输入信众姓名。",
    replacement: "登记替换支票",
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
    clear: "Clear and redraw",
    submit: "Submit registration",
    signingAssistance: "Need help signing? Ask a collector.",
    signatureConfirmed: "Signature confirmed. Please submit your registration.",
    technical: "Technical details",
    correctionAmount: "Your collector asked you to correct the amount.",
    correctionPurpose: "Your collector asked you to correct the purpose.",
    correctionFront: "Your collector asked you to replace the photo of the front.",
    amountPositive: "Enter an amount greater than $0.00.",
    nameRequired: "Enter the member name.",
    replacement: "Register a replacement check",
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

async function draw(page: Page) {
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
}

async function reachable(...controls: Locator[]) {
  for (const control of controls) {
    await expect(control).toBeInViewport({ ratio: 1 });
    const target = await control.evaluate((button) => {
      const rect = button.getBoundingClientRect();
      const hit = document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2);
      return { height: rect.height, width: rect.width, receivesPointer: button.contains(hit) };
    });
    expect(target.height).toBeGreaterThanOrEqual(48);
    expect(target.width).toBeGreaterThanOrEqual(48);
    expect(target.receivesPointer).toBe(true);
  }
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
    const context = await engine.newContext({ ...device, viewport: { width: 390, height: 664 } });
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
      // The Windows WebKit cookie API does not report the Set-Cookie SameSite attribute.
      const cookieHeaders = await created.headerValues("set-cookie");
      expect(cookieHeaders.length).toBe(1);
      expect(/(?:^|;\s*)samesite=strict(?:;|$)/i.test(cookieHeaders[0])).toBe(true);
      const draft = (await created.json()) as { public_id: string; revision: number };
      const path = `${memberHttp}/s/drafts/${draft.public_id}`;
      const cookies = await context.cookies(memberHttp + "/s/");
      expect(cookies.map(({ name }) => name)).toEqual([cookieName]);
      expect(cookies[0]).toMatchObject({
        httpOnly: true,
        secure: false,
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
      await (await picker).setFiles(join(fixtures, "front.jpg"));
      await expect(front.getByRole("alert")).toContainText("E-NETWORK");
      await front.getByRole("button", { name: labels.retry }).click();
      await expect(front.getByText(labels.uploaded)).toBeVisible();
      await back
        .locator("input[type=file]:not([capture])")
        .setInputFiles(join(fixtures, "back.jpg"));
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
      const reference = draft.public_id.slice(-8).replace(/(.{4})(.{4})/, "$1-$2");
      await expect(page.getByText(reference, { exact: true })).toBeVisible();
      const technical = page.locator("details").filter({ hasText: labels.technical });
      await expect(technical).not.toHaveAttribute("open", "");
      await expect(page.getByText(draft.public_id, { exact: true })).toBeHidden();
      for (const side of ["front", "back"]) {
        expect(review.payload.images[side]).toMatch(/^[a-f0-9]{64}$/);
        await expect(page.getByText(review.payload.images[side], { exact: true })).toBeHidden();
      }
      await axe(page, `${name} review`);
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-review", true);
      await technical.locator("summary").click();
      await expect(technical.getByText(draft.public_id)).toBeVisible();
      await expect(technical.getByText(review.payload.images.front)).toBeVisible();
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-technical-details", true);
      await page.getByRole("button", { name: labels.approved }).click();
      await step(page, labels.signature);
      await expect(page.getByRole("button", { name: labels.submit })).toBeDisabled();
      await page.getByRole("button", { name: labels.back }).click();
      await step(page, labels.review);
      await page.getByRole("button", { name: labels.approved }).click();
      await step(page, labels.signature);
      await expect(page.getByText(review.payload.intent[language], { exact: true })).toBeVisible();
      await expect(page.getByText(labels.signingAssistance)).toBeVisible();
      const clear = page.getByRole("button", { name: labels.clear, exact: true });
      const confirm = page.getByRole("button", { name: labels.confirm, exact: true });
      const submit = page.getByRole("button", { name: labels.submit, exact: true });
      await reachable(clear, confirm, submit);
      await axe(page, `${name} signature`);
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-signature");
      await draw(page);
      await reachable(clear, confirm, submit);
      await page.getByRole("heading", { level: 1 }).focus();
      await page.keyboard.press("Tab");
      await expect(clear).toBeFocused();
      await reachable(clear, confirm, submit);
      await page.keyboard.press("Tab");
      await expect(confirm).toBeFocused();
      await reachable(clear, confirm, submit);
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-signature-drawn");
      await page.keyboard.press("Enter");
      await expect(submit).toBeFocused();
      await expect(page.locator('[aria-live="polite"]').getByText(labels.signatureConfirmed)).toBeVisible();
      await reachable(submit);
      await axe(page, `${name} confirmed signature`);
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-signature-confirmed");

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
      await expect(page.getByText(reference, { exact: true })).toBeVisible();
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
      const correctionDraft = responseFor(page, "GET", `/drafts/${draft.public_id}`);
      await page.getByRole("button", { name: labels.next }).click();
      expect((await redemption).status()).toBe(303);
      await expect(page).toHaveURL(`${memberHttp}/s/fix`);
      await step(page, labels.details);
      await expect(page.getByText(labels.correction, { exact: true })).toBeVisible();
      const correctionExpiry = Date.parse((await (await correctionDraft).headerValue(draftExpiryHeader)) ?? "");
      await page.clock.setFixedTime(new Date(correctionExpiry - 10 * 60 * 1000));
      await page.evaluate(() => document.dispatchEvent(new Event("visibilitychange")));
      await expect(page.getByRole("status").filter({ hasText: language === "en" ? "ask your collector for a new link" : "请联系收集员获取新链接" })).toBeVisible();
      await page.clock.setFixedTime(new Date());
      await page.evaluate(() => document.dispatchEvent(new Event("visibilitychange")));
      await axe(page, `${name} correction`);
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-correction");
      await page.getByRole("link", { name: labels.correctionAmount }).click();
      await expect(page.locator("#amount")).toBeFocused();
      await page.locator("#member_name").fill("");
      await page.locator("#member_name").blur();
      await expect(page.getByText(labels.nameRequired)).toBeVisible();
      await page.locator("#member_name").fill("Sample Member");
      await page.locator("#amount").fill("0.00");
      await page.locator("#amount").blur();
      await expect(page.getByText(labels.amountPositive)).toBeVisible();
      if (language === "zh") await evidencePhoto(page, "iphone14-zh-correction-validation", true);
      await page.locator("#amount").fill("124.00");
      await page.getByRole("link", { name: labels.correctionPurpose }).click();
      await step(page, labels.purpose);
      await expect(page.locator("#member-purpose-options")).toBeFocused();
      await expect(page.getByRole("radio", { name: /Fictional winter offering/ })).toBeChecked();
      await expect(page.locator("#member-purpose input[type=text]")).toHaveCount(0);
      await page.getByRole("link", { name: labels.correctionFront }).click();
      await step(page, labels.photos);
      await expect(page.locator("#member-photo-front")).toBeFocused();
      await expect(front.getByText(labels.uploaded)).toBeVisible();
      await page.getByRole("button", { name: labels.next }).click();
      await step(page, labels.review);
      await expect(page.getByText("$124.00", { exact: true })).toBeVisible();
      await expect(page.getByText("Fictional winter offering", { exact: true })).toBeVisible();
      await page.getByRole("button", { name: labels.approved }).click();
      await draw(page);
      await page.getByRole("button", { name: labels.confirm, exact: true }).click();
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
      } else {
        const replacement = browserFixture<{ url: string }>("replacement", draft.public_id);
        await page.goto(memberHttp + replacement.url);
        await page.getByRole("button", { name: labels.next }).click();
        await step(page, labels.replacement);
        await evidencePhoto(page, "iphone14-zh-replacement-start");
        const startedReplacement = responseFor(page, "POST", "/drafts");
        await page.getByRole("button", { name: labels.next }).click();
        await step(page, labels.details);
        const successor = await (await startedReplacement).json();
        expect(successor.public_id).not.toBe(draft.public_id);
        const saved = await context.request.patch(`${memberHttp}/s/drafts/${successor.public_id}`, {
          headers: write,
          data: { expected_revision: successor.revision, member_name: "Sample replacement" },
        });
        expect(saved.status()).toBe(200);
        await page.reload();
        await expect(page).toHaveURL(`${memberHttp}/s/fix`);
        await step(page, labels.details);
        await expect(page.locator("#member_name")).toHaveValue("Sample replacement");
        await axe(page, `${name} replacement resume`);
        await evidencePhoto(page, "iphone14-zh-replacement-resume");
      }
      expect(cspFailures).toEqual([]);
    } finally {
      await context.close();
      if (name === "iPhone 14") await engine.close();
    }
  });
}

test("a resumed draft warns before expiry and offers QR recovery without moving focus", async ({ page }) => {
  await page.clock.install();
  await page.goto(landing);
  const started = responseFor(page, "POST", "/drafts");
  await page.getByRole("button", { name: copy.zh.start }).click();
  const draft = await started;
  expect(draft.status()).toBe(201);
  const expiry = Date.parse((await draft.headerValue(draftExpiryHeader)) ?? "");
  expect(expiry).toBeGreaterThan(Date.now());
  const id = (await draft.json()).public_id;

  await page.clock.fastForward(expiry - Date.now() - 16 * 60 * 1000);
  const resumed = responseFor(page, "GET", `/drafts/${id}`);
  await page.reload();
  expect(Date.parse((await (await resumed).headerValue(draftExpiryHeader)) ?? "")).toBe(expiry);
  await step(page, copy.zh.details);
  const notice = page.getByRole("status").filter({ hasText: "重新扫描登记二维码" });
  await expect(notice).toHaveCount(0);
  const name = page.locator("#member_name");
  await name.fill("Fictional member");

  // The browser clock advances without running timers, as can happen while backgrounded.
  await page.clock.setSystemTime(expiry - 14 * 60 * 1000);
  await expect(notice).toHaveCount(0);
  await page.evaluate(() => document.dispatchEvent(new Event("visibilitychange")));
  await expect(notice).toContainText("您的草稿将于");
  expect(await notice.ariaSnapshot()).toContain("您的草稿将于");
  await expect(name).toBeFocused();
  await page.getByRole("button", { name: "Switch to English" }).press("Enter");
  const englishNotice = page.getByRole("status").filter({ hasText: "scan the registration QR code" });
  await expect(englishNotice).toContainText("Your draft will expire at");
  expect(await englishNotice.ariaSnapshot()).toContain("Your draft will expire at");
  await axe(page, "draft expiry warning");
  await name.press("End");
  await page.clock.setSystemTime(expiry + 60 * 1000);
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent("pageshow", { persisted: true })));
  await expect(englishNotice).toContainText("Your draft has expired.");
  await expect(name).toHaveValue("Fictional member");
  await expect(name).toBeFocused();
});

test("1280 × 800 desktop QR landing uses the Chinese member layout", async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  csp(await page.goto(landing));
  await step(page, copy.zh.landing);
  await axe(page, "desktop QR landing");
  await evidencePhoto(page, "desktop-1280x800-zh-landing");
});
