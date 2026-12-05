import { mkdir, writeFile } from "node:fs/promises";
import { setTimeout as delay } from "node:timers/promises";
import { fileURLToPath } from "node:url";
import { expect, test, type Frame, type Page } from "@playwright/test";
import axe from "axe-core";
import type { ExternalLaunch, KioskActive } from "../../docs/project/contracts/contracts";
import { serviceDesk } from "./origins";

const base = Number(process.env.TDS_WINDOWS_SMOKE_PORT_BASE ?? process.env.TDS_DEV_PORT_BLOCK ?? 8300);
const mock = `https://127.0.0.1:${base + (process.env.TDS_WINDOWS_SMOKE_PORT_BASE ? 2 : 4)}`;
const evidence = fileURLToPath(new URL("../../artifacts/phase-b-fixes/service-desk/", import.meta.url));

test.use({ channel: "chromium", viewport: { width: 1280, height: 800 } });

async function login(page: Page) {
  await page.goto(`${serviceDesk}/login`);
  await page.locator("#email").fill("admin@sd.example.test");
  await page.locator("#password").fill(process.env.TDS_DEMO_PASSWORD ?? "");
  await page.locator('[data-test="login-button"]').click();
  await expect(page).toHaveURL(`${serviceDesk}/dashboard`);
  await expect(page.getByRole("heading", { name: "员工工作台" })).toBeVisible();
}

async function startSession(staff: Page, kiosk: Page, station: string) {
  await staff.locator("#desk-station-name").fill(station);
  await staff.getByRole("button", { name: "添加工作站" }).click();
  await expect(staff.locator("#desk-workstation")).toHaveText(station);
  await staff.getByRole("button", { name: "生成配对码" }).click();
  const code = staff.getByTestId("desk-pair-code");
  await expect(code).toHaveText(/^[A-Z2-9]{8}$/);
  const shell = await kiosk.goto(`${serviceDesk}/kiosk`);
  expect(shell?.headers()["content-security-policy"]).toContain(`frame-src ${mock} https://chmeetings.com https://*.chmeetings.com;`);
  expect(shell?.headers()["content-security-policy-report-only"]).toBeUndefined();
  await kiosk.locator("#pairing-code").fill(await code.innerText());
  const pair = async () => {
    const [response] = await Promise.all([
      kiosk.waitForResponse((candidate) => candidate.url() === `${serviceDesk}/kiosk/pair`),
      kiosk.getByRole("button", { name: "配对访客屏" }).click(),
    ]);
    return response;
  };
  let response = await pair();
  if (response.status() === 429) {
    // All kiosk contexts in the integration suite share the loopback rate limit.
    const retryAfter = Number(response.headers()["retry-after"]);
    expect(retryAfter).toBeGreaterThan(0);
    expect(retryAfter).toBeLessThanOrEqual(60);
    await delay(retryAfter * 1_000);
    response = await pair();
  }
  expect(response.status()).toBe(200);
  await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();
  await staff.getByRole("button", { name: "开始会话" }).click();
  await expect(staff.getByRole("button", { name: "显示画面" })).toBeVisible();
}

async function chooseScreen(staff: Page, option: string) {
  await staff.locator("#desk-screen-type").click();
  await staff.getByRole("option", { name: option, exact: true }).click();
}

async function scan(target: Page | Frame, label: string) {
  await target.evaluate(axe.source);
  const violations = await target.evaluate(async () => {
    const { violations } = await window.axe.run(document, { iframes: false });
    return violations
      .filter(({ impact }) => impact === "serious" || impact === "critical")
      .map(({ id, impact, nodes }) => ({ id, impact, targets: nodes.map(({ target }) => target) }));
  });
  expect(violations, label).toEqual([]);
}

async function shot(page: Page, name: string) {
  await mkdir(evidence, { recursive: true });
  await page.screenshot({
    path: `${evidence}${name}.png`,
    animations: "disabled",
    mask: [page.getByTestId("desk-pair-code")],
  });
}

async function requestKiosk(page: Page, action: string, state: KioskActive) {
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute("content");
  expect(csrf).toBeTruthy();
  return page.request.post(`${serviceDesk}/kiosk/screens/${state.screen.screen_id}/external-${action}`, {
    headers: { Accept: "application/json", "X-CSRF-TOKEN": csrf! },
    data: { expected_revision: state.revision },
  });
}

test("isolates the iframe, keeps return state after reload, and mirrors draft and history", async ({ browser, page: staff }, testInfo) => {
  test.setTimeout(90_000);
  const visitor = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1280, height: 800 } });
  try {
    const kiosk = await visitor.newPage();
    await login(staff);
    await startSession(staff, kiosk, "虚构窗口 · Fixture A");

    const blocked = await kiosk.evaluate((target) => new Promise<string>((resolve) => {
      const frame = document.createElement("iframe");
      frame.title = "CSP probe";
      document.addEventListener("securitypolicyviolation", (event) => {
        frame.remove();
        resolve(event.violatedDirective);
      }, { once: true });
      frame.src = target;
      document.body.append(frame);
    }), `${serviceDesk}/up`);
    expect(blocked).toBe("frame-src");

    await chooseScreen(staff, "外部表单");
    await expect(staff.locator("#desk-external")).toHaveText("外部表单演示");
    const launch = kiosk.waitForResponse((response) => response.url().endsWith("/external-launch"));
    await staff.getByRole("button", { name: "在访客屏打开表单" }).click();
    const launched: ExternalLaunch = await (await launch).json();
    expect(launched).toMatchObject({ result: "launch", url: `${mock}/mock-form`, mode: "iframe" });

    const iframe = kiosk.getByTestId("external-frame");
    await expect(kiosk).toHaveURL(`${serviceDesk}/kiosk`);
    await expect(iframe).toHaveAttribute("sandbox", "allow-forms allow-scripts allow-same-origin");
    await expect(iframe).toHaveAttribute("credentialless", "");
    const form = iframe.contentFrame();
    await expect(form.getByRole("heading", { name: "外部表单演示" })).toBeVisible();
    const formFrame = kiosk.frames().find((frame) => frame.url() === `${mock}/mock-form`)!;
    const unrelated = await visitor.request.get(`${mock}/kiosk/state`);
    expect(unrelated.status()).toBe(404);
    expect(unrelated.headers()["set-cookie"]).toBeUndefined();
    const staticResponse = await visitor.request.get(`${mock}/mock-form`);
    expect(staticResponse.headers()["set-cookie"]).toBeUndefined();
    expect(staticResponse.headers()["content-security-policy"]).toContain("form-action 'none'");
    expect((await visitor.request.post(`${mock}/mock-form`)).status()).toBe(404);
    await expect(staff.locator("iframe")).toHaveCount(0);
    await expect(staff.getByText("表单已在访客屏打开。")).toBeVisible();
    await scan(staff, "Chinese console with external mirror");
    await scan(kiosk, "Chinese kiosk with sandboxed frame");
    await scan(formFrame, "Chinese mock form");
    const dimensions = await formFrame.locator("main p:visible, main label, main input, main button").evaluateAll((nodes) =>
      nodes.map((node) => ({
        name: node.textContent?.trim() || (node as HTMLInputElement).value,
        width: node.getBoundingClientRect().width,
        height: node.getBoundingClientRect().height,
        font: Number.parseFloat(getComputedStyle(node).fontSize),
        target: node.matches("button, input, label"),
      })),
    );
    for (const { name, width, height, font, target } of dimensions) {
      expect(font, name).toBeGreaterThanOrEqual(24);
      if (target) {
        expect(width, name).toBeGreaterThanOrEqual(64);
        expect(height, name).toBeGreaterThanOrEqual(64);
      }
    }
    await mkdir(evidence, { recursive: true });
    const measurements = `${evidence}mock-target-measurements.json`;
    await writeFile(measurements, JSON.stringify(dimensions, null, 2));
    await testInfo.attach("owned mock form target and text measurements", {
      path: measurements, contentType: "application/json",
    });
    await iframe.screenshot({ path: `${evidence}zh-CN-mock-form.png` });
    await expect(staff.getByText("Veyon 远程协助", { exact: true })).toHaveCount(0);
    await shot(staff, "zh-CN-console-external");
    await shot(kiosk, "zh-CN-kiosk-external");
    await staff.getByTestId("locale-toggle").click();
    await expect(staff.getByRole("heading", { name: "Employee console" })).toBeVisible();
    await expect(staff.getByText("Veyon assistance", { exact: true })).toHaveCount(0);
    await scan(staff, "English console with external mirror");
    await staff.getByTestId("locale-toggle").click();
    await expect(staff.getByRole("heading", { name: "员工工作台" })).toBeVisible();

    await form.getByRole("button", { name: "English" }).click();
    await expect(form.getByRole("heading", { name: "Mock external form" })).toBeVisible();
    await scan(formFrame, "English mock form");
    await kiosk.getByRole("button", { name: "English" }).click();
    await expect(kiosk.locator("html")).toHaveAttribute("lang", "en");
    await scan(kiosk, "English kiosk with sandboxed frame");
    await kiosk.getByRole("button", { name: "简体中文" }).click();
    await form.getByRole("button", { name: "简体中文" }).click();
    await form.getByRole("radio", { name: "上午场" }).check();
    await form.getByRole("button", { name: "完成演示" }).click();
    await expect(form.getByRole("status")).toHaveText("演示已完成。请返回服务台。");

    await staff.getByRole("button", { name: "标记演示表单已完成" }).click();
    await expect(staff.getByText("已记录演示表单完成。", { exact: true })).toBeVisible();
    await expect(form.getByRole("status")).toBeVisible();
    await staff.reload();
    await expect(staff.getByText("已记录演示表单完成。", { exact: true })).toBeVisible();

    await kiosk.reload();
    await expect(kiosk.getByText("表单已打开。请联系员工返回服务台。")).toBeVisible();
    await expect(iframe).toHaveCount(0);
    await expect(kiosk.getByRole("button", { name: "打开表单" })).toHaveCount(0);
    const current: KioskActive = await (await visitor.request.get(`${serviceDesk}/kiosk/state`)).json();
    const missingCsrf = await visitor.request.post(
      `${serviceDesk}/kiosk/screens/${current.screen.screen_id}/external-launch`,
      { headers: { Accept: "application/json" }, data: { expected_revision: current.revision } },
    );
    expect(missingCsrf.status()).toBe(419);
    const duplicate = await requestKiosk(kiosk, "launch", current);
    expect(duplicate.ok()).toBe(true);
    const duplicateBody = await duplicate.json();
    expect(duplicateBody.result).toBe("return_pending");
    expect(duplicateBody).not.toHaveProperty("url");
    await kiosk.getByRole("button", { name: "请求返回服务台" }).click();
    await expect(staff.getByText("访客已请求返回。")).toBeVisible();
    await expect(kiosk.getByText("您已请求返回服务台，请稍候。", { exact: true })).toBeVisible();
    await shot(kiosk, "zh-CN-kiosk-return-pending");
    await scan(kiosk, "Chinese return requested");
    await kiosk.getByRole("button", { name: "English" }).click();
    await expect(kiosk.getByText("You’ve requested to return to Service Desk. Please wait.", { exact: true })).toBeVisible();
    await scan(kiosk, "English return requested");
    await kiosk.getByRole("button", { name: "简体中文" }).click();

    await chooseScreen(staff, "信息填写");
    await staff.locator("#desk-heading-zh").fill("演示访客信息");
    await staff.locator("#desk-heading-en").fill("Sample visitor information");
    await staff.getByRole("button", { name: "显示画面" }).click();
    await kiosk.locator("#visitor-name").fill("示例访客");
    await kiosk.locator("#visitor-phone").fill("2025550100");
    const notModified = staff.waitForResponse((response) => response.url().endsWith("/state") && response.status() === 304);
    await expect(staff.getByRole("heading", { name: "访客草稿" })).toBeVisible();
    await expect(staff.getByText("示例访客", { exact: true })).toBeVisible();
    await notModified;
    await expect(staff.getByRole("textbox", { name: "姓名", exact: true })).toHaveCount(0);
    await shot(staff, "zh-CN-console-draft");
    const preview = staff.getByTestId("desk-screen-preview");
    await expect(preview.getByRole("heading", { name: "演示访客信息", exact: true })).toBeVisible();
    await kiosk.getByRole("button", { name: "提交信息" }).click();
    await expect(kiosk.getByRole("heading", { name: "已收到您的答复", exact: true })).toBeVisible();
    await expect(preview.getByRole("heading", { name: "已收到您的答复", exact: true })).toBeVisible();
    await expect(preview.getByRole("heading", { name: "演示访客信息", exact: true })).toHaveCount(0);
    await expect(preview.getByText("示例访客", { exact: true })).toHaveCount(0);
    await expect(staff.getByRole("heading", { name: "访客答复" })).toBeVisible();
    await expect(staff.getByText("已提交信息", { exact: true })).toBeVisible();
    await expect(staff.getByText("示例访客", { exact: true })).toBeVisible();

    await staff.getByTestId("locale-toggle").click();
    await expect(staff.getByRole("heading", { name: "Employee console" })).toBeVisible();
    await scan(staff, "English console with response");
    await staff.getByTestId("locale-toggle").click();
    await expect(staff.getByRole("link", { name: "会话历史" })).toBeVisible();

    await chooseScreen(staff, "信息确认");
    await staff.locator("#desk-heading-zh").fill("演示确认");
    await staff.locator("#desk-heading-en").fill("Sample confirmation");
    await staff.locator("#desk-body-zh").fill("请确认信息无误。");
    await staff.locator("#desk-body-en").fill("Please confirm the information.");
    await staff.getByRole("button", { name: "显示画面" }).click();
    await expect(preview.getByRole("heading", { name: "演示确认", exact: true })).toBeVisible();
    await kiosk.getByRole("button", { name: "确认", exact: true }).click();
    await expect(kiosk.getByRole("heading", { name: "已收到您的答复", exact: true })).toBeVisible();
    await expect(preview.getByRole("heading", { name: "已收到您的答复", exact: true })).toBeVisible();
    await expect(preview.getByText("请确认信息无误。", { exact: true })).toHaveCount(0);
    await expect(staff.getByText("已确认", { exact: true })).toBeVisible();
    await expect(staff.getByText("示例访客", { exact: true })).toHaveCount(0);

    await staff.getByRole("link", { name: "会话历史" }).click();
    await expect(staff.getByRole("heading", { name: "会话历史" })).toBeVisible();
    const filter = staff.getByRole("combobox", { name: "工作站", exact: true });
    await expect(filter.getByRole("option", { name: "虚构窗口 · Fixture A" })).toBeAttached();
    await filter.selectOption({ label: "虚构窗口 · Fixture A" });
    await staff.getByRole("button", { name: "应用筛选" }).click();
    await expect(staff).toHaveURL(/workstation_id/);
    await expect(staff.getByRole("cell", { name: "虚构窗口 · Fixture A", exact: true })).toHaveCount(1);
    await scan(staff, "Chinese history list");
    await shot(staff, "zh-CN-history-list");
    await staff.getByTestId("locale-toggle").click();
    await expect(staff.getByRole("heading", { name: "Session history" })).toBeVisible();
    await expect(staff.getByRole("combobox", { name: "Workstation", exact: true })).toBeVisible();
    await scan(staff, "English history list");
    await staff.getByTestId("locale-toggle").click();
    await expect(staff.getByRole("heading", { name: "会话历史" })).toBeVisible();
    const row = staff.locator("tbody th a").first();
    const detail = await row.getAttribute("href");
    const stateResponse = await staff.request.get(`${serviceDesk}${detail}/state`);
    const { session } = await stateResponse.json();
    const token = await staff.locator('meta[name="csrf-token"]').getAttribute("content");
    const end = await staff.request.post(`${serviceDesk}${detail}/end`, {
      headers: { "X-CSRF-TOKEN": token ?? "" },
      data: { expected_revision: session.revision, reason: "演示会话已结束。" },
    });
    expect(end.ok()).toBe(true);
    await row.click();
    await expect(staff.getByRole("heading", { name: "会话时间线" })).toBeVisible();
    await expect(staff.getByRole("heading", { name: "已打开外部表单" })).toBeVisible();
    await expect(staff.getByRole("heading", { name: "访客已请求返回" })).toBeVisible();
    await expect(staff.getByRole("heading", { name: "已记录演示表单完成" })).toBeVisible();
    await expect(staff.getByRole("heading", { name: "协议文件" })).toBeVisible();
    await expect(staff.getByText("原因 · 演示会话已结束。", { exact: true })).toBeVisible();
    await scan(staff, "Chinese history details");
    await shot(staff, "zh-CN-history-detail");
    await staff.getByTestId("locale-toggle").click();
    await expect(staff.getByRole("heading", { name: "Session timeline" })).toBeVisible();
    await scan(staff, "English history details");
  } finally {
    await visitor.close();
  }
});

test("admin can edit mock settings and the kiosk stays on Service Desk during launch and return", async ({ browser, page: staff }) => {
  test.setTimeout(90_000);
  const visitor = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1280, height: 800 } });
  try {
    const kiosk = await visitor.newPage();
    await login(staff);
    await staff.getByRole("link", { name: "外部表单", exact: true }).click();
    await expect(staff.getByRole("heading", { name: "外部表单", exact: true })).toBeVisible();
    await staff.getByRole("button", { name: "编辑ChMeetings 表单" }).click();
    await expect(staff.locator("#external-url")).toBeEditable();
    await expect(staff.locator("#external-origin")).not.toBeEditable();
    await expect(staff.locator("#external-mode")).toHaveCount(0);
    await staff.getByRole("button", { name: "编辑外部表单演示" }).click();
    await expect(staff.locator("#external-mode")).toHaveCount(0);
    await staff.locator("#external-note").fill("演示备注");
    await staff.getByRole("button", { name: "保存设置" }).click();
    await expect(staff.getByText("演示备注", { exact: true })).toBeVisible();
    const notice = staff.locator("[data-sonner-toast]").filter({ hasText: "外部表单设置已保存。" });
    await expect(notice).toHaveCSS("opacity", "1");
    await scan(staff, "Chinese external settings");
    await shot(staff, "zh-CN-external-settings");
    const localeToggle = staff.getByTestId("locale-toggle");
    await localeToggle.click();
    await expect(staff.getByRole("heading", { name: "External forms", exact: true })).toBeVisible();
    await scan(staff, "English external settings");
    await localeToggle.click();
    // The locale toggle reloads the current Inertia page before navigation can continue.
    await expect(localeToggle).toBeEnabled();
    await expect(staff.getByRole("heading", { name: "外部表单", exact: true })).toBeVisible();
    await staff.getByRole("main").getByRole("link", { name: "员工工作台" }).click();
    await expect(staff).toHaveURL(`${serviceDesk}/console`);
    await startSession(staff, kiosk, "虚构窗口 · Fixture B");
    await chooseScreen(staff, "外部表单");
    await expect(staff.locator("#desk-external")).toHaveText("外部表单演示");
    await staff.getByRole("button", { name: "在访客屏打开表单" }).click();
    const form = kiosk.getByTestId("external-frame").contentFrame();
    await expect(form.getByRole("heading", { name: "外部表单演示" })).toBeVisible();
    await expect(kiosk).toHaveURL(`${serviceDesk}/kiosk`);
    await kiosk.getByRole("button", { name: "请求返回服务台" }).click();
    await expect(staff.getByText("访客已请求返回。")).toBeVisible();
    await chooseScreen(staff, "欢迎光临");
    await staff.getByRole("button", { name: "显示画面" }).click();
    await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();
    await expect(kiosk).toHaveURL(`${serviceDesk}/kiosk`);
    await expect(kiosk.getByTestId("external-frame")).toHaveCount(0);
    await expect(kiosk.getByRole("button", { name: "打开表单" })).toHaveCount(0);
    await staff.goto(`${serviceDesk}/admin/audit?filter%5Bsubject_type%5D=external_app`);
    await expect(staff.getByRole("cell", { name: "external_app.update", exact: true })).toBeVisible();
    await shot(staff, "zh-CN-external-app-audit");
  } finally {
    await visitor.close();
  }
});

test("pasted ChMeetings links are immediately available as sandboxed view-only forms", async ({ browser, page: staff }) => {
  test.setTimeout(90_000);
  const visitor = await browser.newContext({
    ignoreHTTPSErrors: true, serviceWorkers: "block", viewport: { width: 1280, height: 800 },
  });
  const fixtures = [
    { key: "chmeetings", name: "ChMeetings 表单", origin: "https://chmeetings.com" },
    { key: "fixture-tenant", name: "ChMeetings 示例", origin: "https://deep.example-temple.chmeetings.com" },
  ].map((entry) => ({ ...entry, url: `${entry.origin}/fixture/deep/link?fixture=1` }));

  // Fulfill only our exact fictional documents. Abort every other ChMeetings
  // request at the browser boundary, including navigations and subresources.
  const chMeetings = (url: URL) => /(?:^|\.)chmeetings\.com\.?$/.test(url.hostname);
  await staff.context().route(chMeetings, (route) => route.abort());
  await visitor.route(chMeetings, (route) => {
    if (!fixtures.some(({ url }) => url === route.request().url())) return route.abort();
    return route.fulfill({
      contentType: "text/html",
      body: '<!doctype html><html lang="en"><title>Intercepted fixture</title><h1>Intercepted fixture</h1></html>',
    });
  });
  const operator = await staff.context().newPage();
  try {
    const kiosk = await visitor.newPage();
    await login(staff);
    await operator.goto(`${serviceDesk}/console`);
    await startSession(operator, kiosk, "虚构窗口 · Fixture C");
    await chooseScreen(operator, "外部表单");
    await expect(operator.locator("#desk-external")).toHaveText("外部表单演示");

    await staff.getByRole("link", { name: "外部表单", exact: true }).click();
    const row = (name: string) => staff.getByRole("listitem").filter({
      has: staff.getByRole("heading", { name, exact: true }),
    });
    await expect(row(fixtures[0].name).getByText("缺少链接", { exact: true })).toBeVisible();
    await staff.getByRole("button", { name: `编辑${fixtures[0].name}`, exact: true }).click();
    for (const [index, entry] of fixtures.entries()) {
      if (index > 0) {
        await staff.getByRole("button", { name: "添加外部表单", exact: true }).click();
        await staff.locator("#external-key").fill(entry.key);
        await staff.locator("#external-zh").fill(entry.name);
        await staff.locator("#external-en").fill("ChMeetings fixture form");
        await staff.locator("#external-url").fill("https://form.example.test/fixture");
        await staff.getByRole("button", { name: "保存设置" }).click();
        await expect(row(entry.name).getByText("来源未获准")).toBeVisible();
        await expect(row(entry.name).getByText(/TDS_KIOSK_FRAME_ORIGINS/)).toBeVisible();
        await staff.getByRole("button", { name: `编辑${entry.name}`, exact: true }).click();
      }
      await staff.locator("#external-url").fill(entry.url);
      await expect(staff.locator("#external-origin")).toHaveValue(entry.origin);
      await expect(staff.locator("#external-origin")).not.toBeEditable();
      await staff.getByRole("button", { name: "保存设置" }).click();
      await expect(row(entry.name).getByText("已停用", { exact: true })).toBeVisible();
      await staff.locator("#external-status").selectOption("active");
      await staff.getByRole("button", { name: "保存设置" }).click();
      await expect(row(entry.name).getByText("可用", { exact: true })).toBeVisible();
      await expect(row(entry.name).getByText("仅查看", { exact: true })).toBeVisible();
    }

    for (const [index, entry] of fixtures.entries()) {
      if (index > 0) await chooseScreen(operator, "外部表单");
      await operator.locator("#desk-external").click();
      await operator.getByRole("option", { name: entry.name, exact: true }).click();
      await operator.getByRole("button", { name: "在访客屏打开表单" }).click();
      const frame = kiosk.getByTestId("external-frame");
      await expect(frame).toHaveAttribute("src", entry.url);
      await expect(frame).toHaveAttribute("sandbox", "allow-forms allow-scripts allow-same-origin");
      await expect(frame.contentFrame().getByRole("heading", { name: "Intercepted fixture" })).toBeVisible();
      await expect(kiosk.getByText("演示用途：请勿提交", { exact: true })).toBeVisible();
      await expect(operator.getByText("表单已在访客屏打开。")).toBeVisible();
      await expect(operator.getByRole("button", { name: "标记演示表单已完成" })).toHaveCount(0);
      await expect(operator.locator("iframe")).toHaveCount(0);
      await expect(kiosk).toHaveURL(`${serviceDesk}/kiosk`);
      await chooseScreen(operator, "欢迎光临");
      await operator.getByRole("button", { name: "显示画面" }).click();
      await expect(frame).toHaveCount(0);
    }

    await staff.goto(`${serviceDesk}/console/external-apps`);
    for (const entry of fixtures) {
      await staff.getByRole("button", { name: `编辑${entry.name}`, exact: true }).click();
      await staff.locator("#external-status").selectOption("blocked");
      await staff.locator("#external-url").fill("");
      await staff.getByRole("button", { name: "保存设置" }).click();
      await expect(row(entry.name).getByText("缺少链接", { exact: true })).toBeVisible();
    }
  } finally {
    await operator.close();
    await visitor.close();
  }
});
