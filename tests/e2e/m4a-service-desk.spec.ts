import { mkdir, readFile } from "node:fs/promises";
import { join } from "node:path";
import { expect, test, type Page } from "@playwright/test";
import { getDocument } from "pdfjs-dist/legacy/build/pdf.mjs";
import type { SessionState } from "../../docs/project/contracts/contracts";
import { serviceDesk } from "./origins";

const base = Number(process.env.TDS_WINDOWS_SMOKE_PORT_BASE ?? process.env.TDS_DEV_PORT_BLOCK ?? 8300);
const mock = `https://127.0.0.1:${base + (process.env.TDS_WINDOWS_SMOKE_PORT_BASE ? 2 : 4)}`;
const fakeChMeetings = `${mock}/fictional/forms/sample`;
const stationName = "演示工作站";
const pdf = "01K00DE0000000000000000002";
const image = "01K00DE0000000000000000003";
const completed = "01K00DE0000000000000000004";
const cancelled = "01K00DE0000000000000000005";

test.use({ channel: "chromium", viewport: { width: 1280, height: 800 } });

const button = (page: Page, name: string) => page.getByRole("button", { name, exact: true });
const heading = (page: Page, name: string) => page.getByRole("heading", { name, exact: true });

async function signIn(page: Page, role: "admin" | "employee") {
  const password = process.env.TDS_DEMO_PASSWORD;
  if (!password) throw new Error("Missing demo password");
  await page.goto(`${serviceDesk}/login`);
  await page.locator("#email").fill(`${role}@sd.example.test`);
  await page.locator("#password").fill(password);
  await page.locator('[data-test="login-button"]').click();
  await expect(heading(page, "员工工作台")).toBeVisible();
  await expect(page.locator("#desk-workstation")).toHaveText(stationName);
}

async function choose(staff: Page, selector: string, label: string) {
  await staff.locator(selector).click();
  await staff.getByRole("option", { name: label, exact: true }).click();
}

async function assertSampleAgreement(staff: Page) {
  const link = staff.getByRole("link", { name: "已签 PDF", exact: true });
  await expect(link).toBeVisible();
  const href = await link.getAttribute("href");
  if (!href) throw new Error("Missing sample signed PDF");
  const response = await staff.request.get(`${serviceDesk}${href}`);
  expect(response.status()).toBe(200);
  expect(response.headers()["content-type"]).toContain("application/pdf");
  const load = getDocument({ data: new Uint8Array(await response.body()), useSystemFonts: true });
  try {
    const document = await load.promise;
    expect(document.numPages).toBe(2);
    for (const [number, label] of [[1, "Sample Visitor"], [2, "SAMPLE - Signature certificate"]] as const) {
      const content = await (await document.getPage(number)).getTextContent();
      expect(content.items.flatMap((item) => "str" in item ? [item.str] : []).join(" ")).toContain(label);
    }
  } finally {
    await load.destroy();
  }
}

test("DEMO-1 rehearses the seeded Service Desk from external form to registration, PDF and reset", async ({
  browser, page: staff,
}, testInfo) => {
  test.setTimeout(120_000);
  const kioskContext = await browser.newContext({
    ignoreHTTPSErrors: true,
    viewport: { width: 1280, height: 800 },
    serviceWorkers: "block",
  });
  const adminContext = await browser.newContext({ ignoreHTTPSErrors: true, serviceWorkers: "block" });
  const blockedRequests: string[] = [];
  // Test pages can reach only the isolated Service Desk and its owned mock form.
  const denyUnexpectedOrigin = (url: URL) => ["http:", "https:"].includes(url.protocol) &&
    url.origin !== serviceDesk && url.origin !== mock;
  for (const context of [kioskContext, adminContext, staff.context()]) {
    await context.route(denyUnexpectedOrigin, async (route) => {
      blockedRequests.push(new URL(route.request().url()).origin);
      await route.abort();
    });
    await context.route(fakeChMeetings, async (route) => {
      blockedRequests.push("fake ChMeetings fixture");
      await route.abort();
    });
  }

  try {
    const kiosk = await kioskContext.newPage();
    await test.step("Pair the seeded workstation as admin, then sign in as employee", async () => {
      const admin = await adminContext.newPage();
      await signIn(admin, "admin");
      await button(admin, "生成配对码").click();
      const code = admin.getByTestId("desk-pair-code");
      await expect(code).toHaveText(/^[23456789A-HJ-NP-Z]{8}$/);
      await kiosk.goto(`${serviceDesk}/kiosk`);
      await kiosk.getByLabel("配对码").fill(await code.innerText());
      await button(kiosk, "配对访客屏").click();
      await expect(heading(kiosk, "欢迎光临")).toBeVisible();
      await admin.close();
      await signIn(staff, "employee");
      await expect(staff.getByText("在线", { exact: true })).toBeVisible();
    });

    await test.step("Find the completed and cancelled examples in history", async () => {
      await staff.getByRole("link", { name: "会话历史", exact: true }).click();
      await expect(heading(staff, "会话历史")).toBeVisible();
      const evidence = process.env.TDS_M4A_EVIDENCE;
      if (evidence) {
        await mkdir(evidence, { recursive: true });
        await staff.screenshot({ path: join(evidence, "console-history.png"), animations: "disabled" });
      }

      await staff.getByRole("link", { name: completed, exact: true }).click();
      await expect(staff.getByText("已完成", { exact: true })).toBeVisible();
      await assertSampleAgreement(staff);
      await staff.getByRole("main").getByRole("link", { name: "会话历史", exact: true }).click();
      await staff.getByRole("link", { name: cancelled, exact: true }).click();
      await expect(staff.getByText("已取消", { exact: true })).toBeVisible();
      await expect(staff.getByText("原因 · 演示访客要求停止登记。", { exact: true })).toBeVisible();
      await expect(staff.getByText("此会话没有协议文件。", { exact: true })).toBeVisible();
    });

    await staff.goto(`${serviceDesk}/console`);
    await button(staff, "开始会话").click();

    await test.step("Present the approved instruction PDF and image", async () => {
      await choose(staff, "#desk-screen-type", "文件");
      for (const asset of [
        { option: `application/pdf · ${pdf}`, zh: "演示访客须知", en: "Sample visitor information" },
        { option: `image/png · ${image}`, zh: "演示服务台提示", en: "Sample service desk notice" },
      ]) {
        await staff.locator("#desk-heading-zh").fill(asset.zh);
        await staff.locator("#desk-heading-en").fill(asset.en);
        await choose(staff, "#desk-asset", asset.option);
        await button(staff, "显示画面").click();
        await expect(heading(kiosk, asset.zh)).toBeVisible();
        await expect(asset.option.startsWith("image")
          ? kiosk.getByRole("img", { name: "文件", exact: true })
          : kiosk.getByTestId("document-pdf-page")).toBeVisible();
      }
    });

    await test.step("Keep ChMeetings view-only settings visible and the unconfigured or loopback URL unavailable", async () => {
      const settings = await staff.context().newPage();
      await settings.goto(`${serviceDesk}/console/external-apps`);
      const entry = settings.getByRole("listitem").filter({ has: heading(settings, "ChMeetings 表单") });
      await expect(entry.getByText("仅查看")).toBeVisible();
      await expect(entry.getByText("已停用", { exact: true })).toBeVisible();
      await settings.close();

      await choose(staff, "#desk-screen-type", "外部表单");
      await staff.locator("#desk-external").click();
      await expect(staff.getByRole("option", { name: "ChMeetings 表单", exact: true })).toHaveCount(0);
      await staff.getByRole("option", { name: "外部表单演示", exact: true }).click();
    });

    await test.step("Complete the owned mock form and request to return to the service desk", async () => {
      await button(staff, "在访客屏打开表单").click();
      const iframe = kiosk.getByTestId("external-frame");
      await expect(iframe).toHaveAttribute("src", `${mock}/mock-form`);
      const form = iframe.contentFrame();
      await form.getByRole("radio", { name: "上午场", exact: true }).check();
      await form.getByRole("button", { name: "完成演示", exact: true }).click();
      await expect(form.getByRole("status")).toHaveText("演示已完成。请返回服务台。");
      await button(staff, "标记演示表单已完成").click();
      await expect(staff.getByText("已记录演示表单完成。", { exact: true })).toBeVisible();
      await kiosk.reload();
      await expect(kiosk.getByText("表单已打开。请联系员工返回服务台。", { exact: true })).toBeVisible();
      // The workstation list can be read before the visitor advances the session.
      const workstations = `${serviceDesk}/console/workstations`;
      const beforeReturn = await staff.request.get(workstations);
      expect(beforeReturn.ok()).toBe(true);
      const staleWorkstations = await beforeReturn.json();
      await staff.route(workstations, (route) => route.fulfill({ json: staleWorkstations }));
      try {
        await staff.waitForResponse(workstations);
        await button(kiosk, "请求返回服务台").click();
        await expect(staff.getByText("访客已请求返回。", { exact: true })).toBeVisible();
        await choose(staff, "#desk-screen-type", "欢迎光临");
        const presentation = staff.waitForResponse((response) =>
          response.url().endsWith("/screen") && response.request().method() === "POST"
        );
        await button(staff, "显示画面").click();
        expect((await presentation).status()).toBe(200);
        await expect(heading(kiosk, "欢迎光临")).toBeVisible();
        await expect(iframe).toHaveCount(0);
      } finally {
        await staff.unroute(workstations);
      }
    });

    await test.step("Collect the registration, request a correction, and confirm the revised information", async () => {
      await button(staff, "开始登记").click();
      await expect(heading(kiosk, "填写登记信息")).toBeVisible();
      await kiosk.locator("#guided-name").fill("演示访客林安");
      await kiosk.locator("#guided-phone").fill("202-555-0142");
      await choose(kiosk, "#guided-language", "简体中文");
      await kiosk.locator("#guided-registration-consent").click();
      await button(kiosk, "提交登记").click();
      await expect(button(staff, "审核通过并请访客确认")).toBeVisible();
      await staff.locator("#guided-staff-note").fill("请核对您的联系电话。");
      await button(staff, "请访客修改").click();
      await expect(heading(kiosk, "修改登记信息")).toBeVisible();
      await expect(kiosk.getByText("请核对您的联系电话。", { exact: true })).toBeVisible();
      await expect(kiosk.locator("#guided-phone")).toHaveValue("202-555-0142");
      await kiosk.locator("#guided-phone").fill("202-555-0143");
      await button(kiosk, "提交登记").click();
      await button(staff, "审核通过并请访客确认").click();
      await expect(heading(kiosk, "请确认您的登记信息")).toBeVisible();
      await expect(kiosk.getByText("202-555-0143", { exact: true })).toBeVisible();
      await button(kiosk, "确认无误").click();
    });

    const prepared = await test.step("Review the exact agreement and sign on the visitor screen", async () => {
      const [response] = await Promise.all([
        staff.waitForResponse((res) => res.request().method() === "POST" && res.url().endsWith("/documents")),
        button(staff, "生成协议").click(),
      ]);
      expect(response.status()).toBe(201);
      const state: SessionState = await response.json();
      const document = state.registration?.document;
      if (!document) throw new Error("Missing prepared agreement");
      await button(staff, "向访客展示协议").click();

      await expect(heading(kiosk, "请阅读您的登记协议")).toBeVisible();
      const confirm = button(kiosk, "我已阅读协议");
      for (let page = 1; page < document.pages; page += 1) {
        await expect(confirm).toBeDisabled();
        await button(kiosk, "下一页").click();
      }
      await expect(kiosk.getByTestId("document-pdf-page")).toBeVisible();
      await expect(kiosk.getByRole("region", { name: "登记协议文件" }))
        .toHaveAccessibleDescription(`第 ${document.pages} 页 / 共 ${document.pages} 页`);
      await expect(confirm).toBeEnabled();
      if (document.pages > 1) {
        await button(kiosk, "上一页").click();
        await expect(confirm).toBeDisabled();
        await button(kiosk, "下一页").click();
        await expect(confirm).toBeEnabled();
      }
      await confirm.click();

      await expect(heading(kiosk, "请签署您的登记协议")).toBeVisible();
      await expect(staff.getByText("访客签名中——请勿使用 Veyon 远程控制", { exact: true })).toBeVisible();
      await kiosk.locator("#guided-signing-intent").click();
      await expect(button(kiosk, "确认签名")).toBeDisabled();
      const signature = kiosk.locator("canvas").last();
      await signature.scrollIntoViewIfNeeded();
      const box = await signature.boundingBox();
      if (!box) throw new Error("Missing signature canvas");
      await kiosk.mouse.move(box.x + box.width * 0.2, box.y + box.height * 0.7);
      await kiosk.mouse.down();
      for (const [x, y] of [[0.3, 0.3], [0.4, 0.7], [0.5, 0.45], [0.7, 0.65]]) {
        await kiosk.mouse.move(box.x + box.width * x, box.y + box.height * y, { steps: 8 });
      }
      await kiosk.mouse.up();
      await button(kiosk, "确认签名").click();
      await expect(heading(kiosk, "协议已签署")).toBeVisible({ timeout: 20_000 });
      return { documentId: document.document_public_id, generation: state.kiosk.generation };
    });

    await test.step("Download the signed PDF, close the session and verify the clean welcome screen", async () => {
      const [download] = await Promise.all([
        staff.waitForEvent("download"),
        staff.getByRole("link", { name: "已签 PDF", exact: true }).click(),
      ]);
      expect(download.suggestedFilename()).toBe(`agreement-${prepared.documentId}-signed_pdf.pdf`);
      const output = testInfo.outputPath("signed-agreement.pdf");
      await download.saveAs(output);
      expect((await readFile(output)).subarray(0, 5).toString()).toBe("%PDF-");
      await button(staff, "完成登记").click();
      await expect(heading(kiosk, "登记已完成")).toBeVisible();
      await button(staff, "结束会话").click();
      await staff.getByRole("alertdialog").getByRole("button", { name: "确认", exact: true }).click();
      await expect(heading(kiosk, "欢迎光临")).toBeVisible();
      await expect(kiosk.getByText("演示访客林安", { exact: true })).toHaveCount(0);
      const reviewed = await kiosk.request.get(
        `${serviceDesk}/kiosk/documents/${prepared.documentId}/files/reviewed_pdf?generation=${prepared.generation}`,
      );
      expect(reviewed.status()).toBe(404);
      expect(blockedRequests).toEqual([]);
    });
  } finally {
    await adminContext.close();
    await kioskContext.close();
  }
});
