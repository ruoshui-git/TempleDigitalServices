import { execFileSync, spawnSync } from "node:child_process";
import { createHash } from "node:crypto";
import { mkdir, readFile, writeFile } from "node:fs/promises";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { expect, test, type Locator, type Page } from "@playwright/test";
import axe from "axe-core";
import { getDocument } from "pdfjs-dist/legacy/build/pdf.mjs";
import type { DocumentSummary, KioskActive, SessionState } from "../../docs/project/contracts/contracts";
import { serviceDesk } from "./origins";

const screenshots = fileURLToPath(new URL("../../artifacts/phase-b-fixes/service-desk/", import.meta.url));
const artifacts = fileURLToPath(new URL("../../artifacts/phase-b/sd-guided-signing/", import.meta.url));
test.use({ actionTimeout: 12_000 });

const viewport = { width: 1280, height: 800 };
const visitorName = "示例访客林安";

async function csrf(page: Page) {
  const token = await page.locator('meta[name="csrf-token"]').getAttribute("content");
  if (!token) throw new Error("Missing CSRF token");
  return token;
}

async function audit(page: Page) {
  await page.evaluate(axe.source);
  const violations = await page.evaluate(async () => {
    const engine = (window as Window & { axe: typeof axe }).axe;
    const result = await engine.run({
      runOnly: { type: "tag", values: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"] },
    });
    return result.violations
      .filter(({ impact }) => impact === "serious" || impact === "critical")
      .map(({ id, impact, nodes }) => ({ id, impact, targets: nodes.map(({ target }) => target) }));
  });
  expect(violations).toEqual([]);
}

async function draw(kiosk: Page) {
  const canvas = kiosk.locator("canvas").last();
  await expect(canvas).toBeVisible();
  await canvas.scrollIntoViewIfNeeded();
  expect(await canvas.evaluate(({ width, height }: HTMLCanvasElement) => Math.max(width, height)))
    .toBeLessThanOrEqual(2048);
  const box = await canvas.boundingBox();
  if (!box) throw new Error("Missing signature canvas");
  await kiosk.mouse.move(box.x + box.width * 0.18, box.y + box.height * 0.65);
  await kiosk.mouse.down();
  for (const [x, y] of [[0.27, 0.3], [0.33, 0.62], [0.40, 0.41], [0.49, 0.65], [0.63, 0.48]]) {
    await kiosk.mouse.move(box.x + box.width * x, box.y + box.height * y, { steps: 8 });
  }
  await kiosk.mouse.up();
}

async function extractedPages(path: string) {
  const task = getDocument({ data: new Uint8Array(await readFile(path)), useSystemFonts: false });
  try {
    const document = await task.promise;
    const pages = [];
    for (let number = 1; number <= document.numPages; number++) {
      const page = await document.getPage(number);
      const text = await page.getTextContent();
      pages.push(text.items.flatMap((item) => "str" in item ? [item.str] : []).join(""));
    }
    return pages;
  } finally {
    await task.destroy();
  }
}

test("guides registration, review, signing and historical downloads in separate browser contexts", async ({
  browser,
  page: staff,
}, testInfo) => {
  test.setTimeout(180_000);
  await mkdir(artifacts, { recursive: true });
  await mkdir(screenshots, { recursive: true });
  await staff.setViewportSize(viewport);
  const visitor = await browser.newContext({ ignoreHTTPSErrors: true, viewport, deviceScaleFactor: 3 });
  const kiosk = await visitor.newPage();
  const csp: string[] = [];
  for (const page of [staff, kiosk]) {
    const audience = page === staff ? "staff" : "kiosk";
    await page.exposeFunction("recordCsp", (detail: string) => csp.push(`${audience} ${detail}`));
    await page.addInitScript(() => {
      window.addEventListener("securitypolicyviolation", (event) => {
        const bridge = window as Window & { recordCsp: (directive: string) => void };
        bridge.recordCsp(`${event.effectiveDirective} ${event.sourceFile}:${event.lineNumber}`);
      });
    });
  }

  const button = (page: Page | Locator, name: string) => page.getByRole("button", { name, exact: true });
  const heading = (page: Page | Locator, name: string) => page.getByRole("heading", { name, exact: true });
  const shoot = (page: Page, path: string) => page.screenshot({
    path: join(screenshots, `${path}.png`),
    scale: "css",
    fullPage: true,
    mask: [page.getByTestId("desk-pair-code")],
  });
  const auditKioskInBothLanguages = async () => {
    await audit(kiosk);
    await button(kiosk, "English").click();
    await expect(kiosk.locator("html")).toHaveAttribute("lang", "en");
    await audit(kiosk);
    await button(kiosk, "简体中文").click();
    await expect(kiosk.locator("html")).toHaveAttribute("lang", "zh-CN");
  };
  const staffMutation = async (suffix: string, trigger: () => Promise<void>): Promise<SessionState> => {
    const [response] = await Promise.all([
      staff.waitForResponse((candidate) => candidate.request().method() === "POST" && candidate.url().endsWith(suffix)),
      trigger(),
    ]);
    expect(response.ok(), `${suffix} returned ${response.status()}`).toBe(true);
    return response.json();
  };
  const kioskState = async (): Promise<KioskActive> => {
    const response = await kiosk.request.get(`${serviceDesk}/kiosk/state`);
    expect(response.ok()).toBe(true);
    return response.json();
  };
  const targets: Record<string, { height: number; font: number }> = {};
  const measure = async (name: string, locator: Locator) => {
    const dimensions = await locator.evaluate((node) => ({
      height: node.getBoundingClientRect().height,
      font: Number.parseFloat(getComputedStyle(node).fontSize),
    }));
    targets[name] = dimensions;
    expect(dimensions.height, name).toBeGreaterThanOrEqual(64);
    expect(dimensions.font, name).toBeGreaterThanOrEqual(24);
  };
  const acknowledge = async (pages: number, english = false) => {
    const confirm = button(kiosk, english ? "I have read the agreement" : "我已阅读协议");
    const reader = kiosk.getByRole("region", { name: english ? "Registration agreement document" : "登记协议文件" });
    const next = button(kiosk, english ? "Next page" : "下一页");
    const previous = button(kiosk, english ? "Previous page" : "上一页");
    await expect(kiosk.getByTestId("document-pdf-page")).toBeVisible();
    await heading(kiosk, english ? "Review your registration agreement" : "请阅读您的登记协议").focus();
    await kiosk.keyboard.press("Tab");
    await expect(reader).toBeFocused();
    await measure("agreement acknowledgement", confirm);
    for (let page = 1; page < pages; page++) {
      await expect(confirm).toBeDisabled();
      await kiosk.keyboard.press("Tab");
      if (page > 1) {
        await expect(previous).toBeFocused();
        await kiosk.keyboard.press("Tab");
      }
      await expect(next).toBeFocused();
      await kiosk.keyboard.press("Enter");
      await expect(reader).toBeFocused();
      await expect(reader).toHaveAccessibleDescription(english ? `Page ${page + 1} of ${pages}` : `第 ${page + 1} 页 / 共 ${pages} 页`);
    }
    expect(await reader.ariaSnapshot()).toMatch(/paragraph: .+/);
    expect(await reader.evaluate((node) => node.scrollTop)).toBe(0);
    await expect(confirm).toBeEnabled();
    await kiosk.keyboard.press("Tab");
    if (pages > 1) {
      await expect(previous).toBeFocused();
      await kiosk.keyboard.press("Tab");
    }
    await expect(confirm).toBeFocused();
    await kiosk.keyboard.press("Enter");
  };
  const enableSignature = async (english = false) => {
    const title = heading(kiosk, english ? "Sign your registration agreement" : "请签署您的登记协议");
    const showAgreement = button(kiosk, english ? "Show reviewed agreement" : "查看已阅协议");
    const hideAgreement = button(kiosk, english ? "Hide reviewed agreement" : "收起已阅协议");
    const intent = kiosk.getByRole("checkbox", { name: english ? "I agree to sign" : "我同意签署" });
    const help = english ? "Need help signing? Ask an employee." : "需要签名协助？请联系员工。";
    await title.focus();
    await kiosk.keyboard.press("Tab");
    await expect(showAgreement).toBeFocused();
    await kiosk.keyboard.press("Enter");
    await expect(hideAgreement).toHaveAttribute("aria-expanded", "true");
    await expect(kiosk.getByTestId("document-pdf-page")).toBeVisible();
    await kiosk.keyboard.press("Enter");
    await expect(showAgreement).toHaveAttribute("aria-expanded", "false");
    await kiosk.keyboard.press("Tab");
    await expect(intent).toBeFocused();
    expect(await kiosk.getByText(help, { exact: true }).ariaSnapshot()).toContain(help);
    await kiosk.keyboard.press("Space");
    await expect(intent).toBeChecked();
    await expect(button(kiosk, english ? "Confirm signature" : "确认签名")).toBeDisabled();
  };
  const download = async (label: string, prefix: string) => {
    const [item] = await Promise.all([
      staff.waitForEvent("download"),
      staff.getByRole("link", { name: label, exact: true }).click(),
    ]);
    const filename = item.suggestedFilename();
    expect(filename).toMatch(/^agreement-[0-7][0-9A-HJKMNP-TV-Z]{25}-(reviewed_pdf\.pdf|signed_pdf\.pdf|certificate\.json|signature\.png)$/);
    await item.saveAs(join(artifacts, `${prefix}-${filename.slice(filename.lastIndexOf("-") + 1)}`));
  };

  try {
    await staff.goto(`${serviceDesk}/login`);
    const password = process.env.TDS_DEMO_PASSWORD;
    if (!password) throw new Error("Missing demo password");
    await staff.locator("#email").fill("admin@sd.example.test");
    await staff.locator("#password").fill(password);
    await staff.locator('[data-test="login-button"]').click();
    await expect(staff).toHaveURL(`${serviceDesk}/dashboard`);
    const station = await staff.request.post(`${serviceDesk}/console/workstations`, {
      headers: { "X-CSRF-TOKEN": await csrf(staff) },
      data: { name: "演示引导登记工作站" },
    });
    expect(station.status()).toBe(201);
    const consoleUrl = `${serviceDesk}/console?workstation=${(await station.json()).public_id}`;
    const shell = await staff.goto(consoleUrl);
    expect(shell?.headers()["content-security-policy"]).toContain("object-src 'none'");
    await button(staff, "生成配对码").click();
    const code = staff.getByTestId("desk-pair-code");
    await expect(code).toHaveText(/^[23456789A-HJ-NP-Z]{8}$/);

    const kioskShell = await kiosk.goto(`${serviceDesk}/kiosk`);
    expect(kioskShell?.headers()["content-security-policy"]).toContain("script-src 'self' 'nonce-");
    await kiosk.getByLabel("配对码").fill(await code.innerText());
    await button(kiosk, "配对访客屏").click();
    await expect(heading(kiosk, "欢迎光临")).toBeVisible();
    await button(staff, "开始会话").click();
    const started = await staffMutation("/registrations", () => button(staff, "开始登记").click());
    const registration = started.registration;
    if (!registration) throw new Error("Missing registration");
    expect(registration.revision).toBe(1);
    await expect(heading(kiosk, "填写登记信息")).toBeVisible();
    await expect(kiosk.locator("html")).toHaveAttribute("lang", "zh-CN");
    await audit(kiosk);
    await button(kiosk, "English").click();
    await expect(heading(kiosk, "Registration details")).toBeVisible();
    await audit(kiosk);
    await button(kiosk, "简体中文").click();

    for (const field of ["name", "phone", "email", "address", "emergency_name", "emergency_phone", "language"]) {
      await measure(field, kiosk.locator(`#guided-${field}`));
    }
    await measure("submit registration", button(kiosk, "提交登记"));
    await kiosk.locator("#guided-name").fill(visitorName);
    await kiosk.locator("#guided-phone").fill("202-555-0142");
    await kiosk.locator("#guided-email").fill("visitor@example.test");
    await kiosk.locator("#guided-address").fill("演示市示例路一号");
    const mirror = staff.locator("section").filter({ has: heading(staff, "访客屏预览") });
    const preview = staff.getByTestId("desk-screen-preview");
    await expect(heading(preview, "填写登记信息")).toBeVisible();
    await expect(mirror.getByText("visitor@example.test", { exact: true })).toBeVisible();
    await expect(mirror.getByRole("textbox")).toHaveCount(0);
    await kiosk.locator("#guided-language").click();
    await kiosk.getByRole("option", { name: "简体中文" }).click();
    await kiosk.locator("#guided-registration-consent").click();
    await shoot(kiosk, "01-kiosk-registration-zh-CN");
    await button(kiosk, "提交登记").click();
    await expect(heading(kiosk, "请等待员工处理")).toBeVisible();
    await expect(heading(preview, "请等待员工处理")).toBeVisible();
    await expect(heading(preview, "已收到您的答复")).toHaveCount(0);
    await expect(preview.getByText("visitor@example.test", { exact: true })).toHaveCount(0);
    await expect(mirror.getByText("visitor@example.test", { exact: true })).toBeVisible();
    await expect(button(staff, "审核通过并请访客确认")).toBeVisible();
    await shoot(staff, "02-employee-review-zh-CN");
    await audit(staff);
    const [localeResponse] = await Promise.all([
      staff.waitForResponse((candidate) => candidate.url().endsWith("/locale") && candidate.request().method() === "POST"),
      staff.getByTestId("locale-toggle").click(),
    ]);
    expect(localeResponse.status()).toBe(303);
    await expect(button(staff, "Approve for visitor confirmation")).toBeVisible();
    await expect(staff).toHaveURL(consoleUrl);
    await audit(staff);
    await staff.getByTestId("locale-toggle").click();

    await staff.locator("#guided-staff-note").fill("请核对您的联系电话。");
    await button(staff, "请访客修改").click();
    await expect(heading(kiosk, "修改登记信息")).toBeVisible();
    await expect(kiosk.getByText("请核对您的联系电话。")).toBeVisible();
    await kiosk.locator("#guided-phone").fill("202-555-0143");
    await button(kiosk, "提交登记").click();
    await button(staff, "审核通过并请访客确认").click();
    await expect(heading(kiosk, "请确认您的登记信息")).toBeVisible();
    await measure("confirm registration", button(kiosk, "确认无误"));
    await shoot(kiosk, "03-kiosk-confirmation-zh-CN");
    await auditKioskInBothLanguages();
    await button(kiosk, "需要修改").click();
    await expect(kiosk.locator("#guided-phone")).toHaveValue("202-555-0143");
    const refused = await kioskState();
    await expect(button(staff, "添加修改说明")).toBeVisible();
    const note = staff.locator("#guided-staff-note");
    const statePoll = "**/console/sessions/*/state";
    await staff.route(statePoll, (route) => {
      const headers = route.request().headers();
      delete headers["if-none-match"];
      return route.continue({ headers });
    });
    await note.fill("请检查登记信息。");
    await staff.waitForResponse((response) => response.url().endsWith("/state") && response.status() === 200);
    await expect(note).toHaveValue("请检查登记信息。");
    await staff.unroute(statePoll);
    await shoot(staff, "zh-CN-console-add-correction-note");
    await button(staff, "添加修改说明").click();
    await expect(kiosk.getByText("请检查登记信息。", { exact: true })).toBeVisible();
    expect((await kioskState()).screen.screen_id).not.toBe(refused.screen.screen_id);
    await shoot(kiosk, "zh-CN-kiosk-correction-note");
    await auditKioskInBothLanguages();
    await button(kiosk, "提交登记").click();
    await button(staff, "审核通过并请访客确认").click();
    await button(kiosk, "确认无误").click();

    const [prepared] = await Promise.all([
      staff.waitForResponse((candidate) => candidate.status() === 201 && candidate.url().endsWith("/documents")),
      button(staff, "生成协议").click(),
    ]);
    const preparedState: SessionState = await prepared.json();
    const first = preparedState.registration?.document;
    if (!first) throw new Error("Missing reviewed agreement");
    const request = prepared.request();
    const prepareReplay = await staff.request.post(request.url(), {
      headers: { "X-CSRF-TOKEN": await csrf(staff), "Idempotency-Key": request.headers()["idempotency-key"] },
      data: request.postDataJSON(),
    });
    expect(prepareReplay.status()).toBe(201);
    expect((await prepareReplay.json()).registration.document).toEqual(first);
    const staffFile = `${serviceDesk}/console/documents/${first.document_public_id}/files`;
    expect((await staff.request.get(`${staffFile}/signed_pdf`)).status()).toBe(404);

    await button(staff, "向访客展示协议").click();
    await expect(heading(kiosk, "请阅读您的登记协议")).toBeVisible();
    await expect(kiosk.getByTestId("document-pdf-page")).toBeVisible();
    await shoot(kiosk, "04-kiosk-agreement-review-zh-CN");
    await auditKioskInBothLanguages();
    const documentScreen = await kioskState();
    const kioskFile = `${serviceDesk}/kiosk/documents/${first.document_public_id}/files`;
    const query = `?generation=${started.kiosk.generation}`;
    const original = await kiosk.request.get(`${kioskFile}/reviewed_pdf${query}`);
    expect(original.status()).toBe(200);
    expect(createHash("sha256").update(await original.body()).digest("hex")).toBe(first.sha256);
    const rejectedPageCount = await kiosk.request.post(
      `${serviceDesk}/kiosk/screens/${documentScreen.screen.screen_id}/response`,
      {
        headers: { "X-CSRF-TOKEN": await csrf(kiosk), "Idempotency-Key": "01K00DE0000000000000000810" },
        data: { origin: "guided", type: "document", action: "acknowledge_review",
          expected_revision: documentScreen.revision, document_public_id: first.document_public_id,
          sha256: first.sha256, last_page: first.pages + 1 },
      },
    );
    expect(await rejectedPageCount.json()).toMatchObject({ error: { code: "E-REVIEW-STALE" } });

    await staff.getByLabel("画面类型").click();
    await staff.getByRole("option", { name: "信息填写", exact: true }).click();
    await staff.locator("#desk-heading-zh").fill("演示临时信息");
    await staff.locator("#desk-heading-en").fill("Fictional temporary information");
    await button(staff, "显示画面").click();
    await expect(heading(kiosk, "演示临时信息")).toBeVisible();
    await expect(kiosk.locator("canvas")).toHaveCount(0);
    expect((await kiosk.request.get(`${kioskFile}/reviewed_pdf${query}`)).status()).toBe(404);
    await kiosk.locator("#visitor-name").fill("演示访客");
    await kiosk.locator("#visitor-phone").fill("202-555-0144");
    await button(kiosk, "提交信息").click();
    await expect(heading(kiosk, "已收到您的答复")).toBeVisible();
    await kiosk.reload();
    await expect(heading(kiosk, "已收到您的答复")).toBeVisible();
    await expect(kiosk.locator("#visitor-name")).toHaveCount(0);
    const answered = await kioskState();
    expect(answered.answered).toBe(true);
    const response = mirror.locator("section").filter({ has: heading(staff, "访客答复") });
    await expect(heading(preview, "已收到您的答复")).toBeVisible();
    await expect(heading(preview, "演示临时信息")).toHaveCount(0);
    await expect(response.getByText("演示访客", { exact: true })).toBeVisible();
    await staff.reload();
    await expect(heading(preview, "已收到您的答复")).toBeVisible();
    await expect(response.getByText("演示访客", { exact: true })).toBeVisible();
    await staffMutation("/resume", () => button(staff, "继续引导登记").click());
    await expect(kiosk.getByTestId("document-pdf-page")).toBeVisible();
    expect((await kioskState()).screen.screen_id).not.toBe(documentScreen.screen.screen_id);
    await expect(heading(preview, "请阅读您的登记协议")).toBeVisible();
    await expect(heading(preview, "已收到您的答复")).toHaveCount(0);
    await expect(response.getByText("演示访客", { exact: true })).toBeVisible();
    const staleReply = await kiosk.request.post(
      `${serviceDesk}/kiosk/screens/${answered.screen.screen_id}/response`, {
        headers: { "X-CSRF-TOKEN": await csrf(kiosk), "Idempotency-Key": "01K00DE0000000000000000813" },
        data: { origin: "manual", type: "info_request", action: "submit_info",
          expected_revision: answered.revision, values: { name: "Stale visitor", phone: "202-555-0103" } },
      },
    );
    expect(staleReply.status()).toBe(409);
    expect(await staleReply.json()).toMatchObject({ error: { code: "E-STALE-SCREEN" } });
    await expect(heading(preview, "请阅读您的登记协议")).toBeVisible();
    await expect(mirror.getByText("Stale visitor", { exact: true })).toHaveCount(0);

    await acknowledge(first.pages);
    await expect(heading(kiosk, "请签署您的登记协议")).toBeVisible();
    await expect(staff.getByText("访客签名中", { exact: true })).toBeVisible();
    await staff.getByTestId("locale-toggle").click();
    await expect(staff.getByText("Visitor is signing.", { exact: true })).toBeVisible();
    await staff.getByTestId("locale-toggle").click();
    await expect(staff.getByTestId("document-pdf-page")).toBeVisible();
    await expect(button(staff, "确认签名")).toHaveCount(0);
    const signature = await kioskState();
    const signEndpoint = `${serviceDesk}/kiosk/screens/${signature.screen.screen_id}/response`;
    const signBody = { origin: "guided", type: "signature", action: "sign", expected_revision: signature.revision,
      document_public_id: first.document_public_id, sha256: first.sha256, intent: true, signature_png: "aW5r" };
    expect((await staff.request.post(signEndpoint, {
      data: signBody, headers: { "X-CSRF-TOKEN": await csrf(staff), "Idempotency-Key": "01K00DE0000000000000000811" },
    })).status()).toBe(401);
    const rejectInk = await kiosk.request.post(signEndpoint, {
      data: signBody, headers: { "X-CSRF-TOKEN": await csrf(kiosk), "Idempotency-Key": "01K00DE0000000000000000812" },
    });
    expect(rejectInk.status()).toBe(422);
    expect(await rejectInk.json()).toMatchObject({ error: { code: "E-SIGNATURE" } });
    await expect(kiosk.locator("canvas")).toHaveCount(0);
    await expect(kiosk.getByText("需要签名协助？请联系员工。", { exact: true })).toBeVisible();
    await enableSignature();
    await draw(kiosk);
    await button(kiosk, "清除重写").press("Enter");
    await expect(button(kiosk, "确认签名")).toBeDisabled();
    await draw(kiosk);
    await shoot(kiosk, "05-kiosk-signature-zh-CN");
    await audit(kiosk);
    await button(kiosk, "English").click();
    await expect(heading(kiosk, "Sign your registration agreement")).toBeVisible();
    await expect(kiosk.getByText("Need help signing? Ask an employee.", { exact: true })).toBeVisible();
    await audit(kiosk);
    await button(kiosk, "简体中文").click();
    await button(kiosk, "确认签名").press("Enter");
    await expect(heading(kiosk, "协议已签署")).toBeVisible({ timeout: 20_000 });

    for (const label of ["已阅 PDF", "已签 PDF", "签名证书 JSON", "签名 PNG"]) {
      await download(label, "v1");
    }
    expect(await readFile(join(artifacts, "v1-reviewed_pdf.pdf"))).toEqual(await original.body());
    const cert = JSON.parse(await readFile(join(artifacts, "v1-certificate.json"), "utf-8"));
    expect(cert).toMatchObject({
      document_public_id: first.document_public_id, document_version: 1, submission_version: 3,
      sha256: first.sha256, registration_public_id: registration.public_id,
      session_public_id: started.session.public_id, generation: started.kiosk.generation,
      intent: { key: "sd.registration.sign", zh: expect.any(String), en: expect.any(String) },
    });
    const partial = await staff.request.get(`${staffFile}/signed_pdf`, { headers: { Range: "bytes=0-3" } });
    expect(partial.status()).toBe(206);
    expect(await partial.text()).toBe("%PDF");
    expect((await staff.request.get(`${staffFile}/signed_pdf`, { headers: { Range: "bytes=999999999-" } })).status()).toBe(416);
    expect((await kiosk.request.get(`${kioskFile}/signed_pdf${query}`, { headers: { Range: "bytes=0-3" } })).status()).toBe(404);
    expect((await kiosk.request.get(`${staffFile}/signed_pdf`, { headers: { Range: "bytes=0-3" } })).status()).toBe(401);

    await staff.locator("#guided-staff-note").fill("请将首选语言改为英语。");
    await button(staff, "请访客修改并重新签署").click();
    await expect(kiosk.locator("#guided-name")).toHaveValue(visitorName);
    await kiosk.locator("#guided-language").click();
    await kiosk.getByRole("option", { name: "英语", exact: true }).click();
    await button(kiosk, "提交登记").click();
    await button(staff, "审核通过并请访客确认").click();
    await button(kiosk, "确认无误").click();
    const second = await staffMutation("/documents", () => button(staff, "生成协议").click());
    await button(staff, "向访客展示协议").click();
    await button(kiosk, "English").click();
    await acknowledge(second.registration?.document?.pages ?? 0, true);
    await expect(heading(kiosk, "Sign your registration agreement")).toBeFocused();
    await enableSignature(true);
    await draw(kiosk);
    await button(kiosk, "Confirm signature").press("Enter");
    await expect(heading(kiosk, "Agreement signed")).toBeVisible({ timeout: 20_000 });
    await button(kiosk, "简体中文").click();
    await expect(heading(kiosk, "协议已签署")).toBeVisible({ timeout: 20_000 });
    for (const label of ["已阅 PDF", "已签 PDF", "签名证书 JSON", "签名 PNG"]) {
      await download(label, "v2");
    }

    await button(staff, "完成登记").click();
    await expect(heading(kiosk, "登记已完成")).toBeVisible();
    await shoot(kiosk, "06-kiosk-completion-zh-CN");
    await auditKioskInBothLanguages();
    await button(staff, "结束会话").click();
    await staff.getByRole("alertdialog").getByRole("button", { name: "确认", exact: true }).click();
    await expect(heading(kiosk, "欢迎光临")).toBeVisible();
    await expect(kiosk.locator("canvas")).toHaveCount(0);
    expect((await kiosk.request.get(`${kioskFile}/reviewed_pdf${query}`)).status()).toBe(404);
    expect(await kiosk.evaluate(() => [localStorage.length, sessionStorage.length, history.state])).toEqual([0, 0, null]);

    const list = await staff.request.get(`${serviceDesk}/console/registrations/${registration.public_id}/documents`);
    expect(list.status()).toBe(200);
    const documents: DocumentSummary[] = await list.json();
    expect(documents.map(({ version, status, submission_version }) => [version, status, submission_version]))
      .toEqual([[2, "signed", 4], [1, "signed_superseded", 3]]);
    expect(await (await staff.request.get(`${staffFile}/signed_pdf`)).body()).toEqual(
      await readFile(join(artifacts, "v1-signed_pdf.pdf")),
    );
    await staff.goto(`${serviceDesk}/console/sessions/${started.session.public_id}`);
    await expect(heading(staff, "协议文件")).toBeVisible();
    await expect(staff.getByRole("link", { name: "已签 PDF", exact: true })).toHaveCount(2);

    await staff.goto(consoleUrl);
    await button(staff, "开始会话").click();
    await button(staff, "开始登记").click();
    await expect(heading(kiosk, "填写登记信息")).toBeVisible();
    await button(staff, "取消登记").click();
    const cancel = staff.getByRole("alertdialog");
    await cancel.getByLabel("取消原因", { exact: false }).fill("演示访客结束办理。");
    await shoot(staff, "zh-CN-console-cancel-registration");
    await cancel.getByRole("button", { name: "取消登记", exact: true }).click();
    await expect(heading(kiosk, "欢迎光临")).toBeVisible();
    await expect(kiosk.getByText("演示访客结束办理。")).toHaveCount(0);

    const uvUnavailableOnWindows = process.platform === "win32" &&
      (spawnSync("uv", ["--version"], { stdio: "ignore" }).error as NodeJS.ErrnoException | undefined)?.code === "ENOENT";
    if (uvUnavailableOnWindows) {
      testInfo.annotations.push({ type: "verification", description: "Compared extracted pages. Install uv for the 100 dpi raster comparison." });
    }
    for (const [prefix, language] of [["v1", "zh-CN"], ["v2", "en"]]) {
      if (uvUnavailableOnWindows) {
        const reviewed = await extractedPages(join(artifacts, `${prefix}-reviewed_pdf.pdf`));
        const signed = await extractedPages(join(artifacts, `${prefix}-signed_pdf.pdf`));
        expect(signed).toHaveLength(reviewed.length + 1);
        expect(signed.slice(0, -1)).toEqual(reviewed);
        expect(signed.at(-1)?.normalize("NFKC")).toContain(language === "zh-CN" ? "签名证书" : "Signature certificate");
        continue;
      }
      execFileSync("uv", [
        "run", "--no-project", "--with", "pymupdf==2.2", "python",
        fileURLToPath(new URL("./verify-guided-pdf.py", import.meta.url)), artifacts, prefix, language,
      ], { stdio: "pipe" });
      await testInfo.attach(`${prefix} reviewed-page comparison`, {
        path: join(artifacts, `${prefix}-pdf-metrics.json`), contentType: "application/json",
      });
    }
    const measurements = join(screenshots, "guided-target-measurements.json");
    await writeFile(measurements, JSON.stringify(targets, null, 2));
    await testInfo.attach("kiosk guided target and text measurements", {
      path: measurements, contentType: "application/json",
    });
    expect(csp).toEqual([]);
  } finally {
    await visitor.close();
  }
});
