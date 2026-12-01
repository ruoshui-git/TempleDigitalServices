import { expect, test, type Page } from "@playwright/test";
import type { KioskState } from "../../docs/project/contracts/contracts";
import { serviceDesk } from "./origins";

async function csrf(page: Page) {
  const token = await page.locator('meta[name="csrf-token"]').getAttribute("content");
  if (!token) throw new Error("Missing session CSRF token");
  return token;
}

async function logIn(page: Page, role: "admin" | "employee") {
  const password = process.env.TDS_DEMO_PASSWORD;
  if (!password) throw new Error("Missing smoke-test password");

  await page.goto(`${serviceDesk}/login`);
  await page.locator("#email").fill(`${role}@sd.example.test`);
  await page.locator("#password").fill(password);
  await page.locator('[data-test="login-button"]').click();
  await expect(page).toHaveURL(`${serviceDesk}/dashboard`);
  await page.getByRole("main").getByRole("link", { name: "员工工作台" }).click();
  await expect(page).toHaveURL(`${serviceDesk}/console`);
}

async function kioskState(page: Page): Promise<KioskState> {
  const response = await page.request.get(`${serviceDesk}/kiosk/state`);
  expect(response.status()).toBe(200);
  expect(response.headers()["cache-control"]).toContain("no-store");
  return response.json();
}

test("pairs a visitor kiosk and isolates each live service session", async ({
  browser,
  page: consolePage,
}, testInfo) => {
  test.setTimeout(55_000);
  const visitorContext = await browser.newContext({ ignoreHTTPSErrors: true });
  try {
    const kiosk = await visitorContext.newPage();
    const violations: string[] = [];
    kiosk.on("console", (message) => {
      if (message.type() === "error" && /content security policy/i.test(message.text())) {
        violations.push(message.text());
      }
    });

    await logIn(consolePage, "admin");
    await consolePage.getByRole("button", { name: "生成配对码" }).click();
    const pairingCode = consolePage.getByTestId("desk-pair-code");
    await expect(pairingCode).toHaveText(/^[23456789A-HJ-NP-Z]{8}$/);

    const shell = await kiosk.goto(`${serviceDesk}/kiosk`);
    expect(shell?.headers()["content-security-policy"]).toContain("object-src 'none'");
    expect(shell?.headers()["content-security-policy"]).toContain("'nonce-");
    expect(shell?.headers()["cache-control"]).toContain("no-store");
    expect(await shell?.text()).not.toContain(await pairingCode.innerText());

    await expect(kiosk.getByText("需要重新配对")).toBeVisible();
    await kiosk.getByLabel("配对码").fill(await pairingCode.innerText());
    await kiosk.getByRole("button", { name: "配对访客屏" }).click();
    await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();
    expect((await visitorContext.cookies()).find((cookie) => cookie.name === "__Host-tds_sd_kiosk"))
      .toMatchObject({ secure: true, httpOnly: true, sameSite: "Strict", path: "/" });
    expect(await kioskState(kiosk)).toMatchObject({ generation: 0, screen: { payload: {} } });
    await expect(consolePage.getByText("在线", { exact: true })).toBeVisible();

    const logout = await consolePage.request.post(`${serviceDesk}/logout`, {
      headers: { "X-CSRF-TOKEN": await csrf(consolePage) },
      maxRedirects: 0,
    });
    expect([302, 303]).toContain(logout.status());
    await logIn(consolePage, "employee");
    await consolePage.getByRole("button", { name: "开始会话" }).click();
    await expect(consolePage.getByRole("button", { name: "结束会话" })).toBeVisible();
    const first = await kioskState(kiosk);
    expect(first).toMatchObject({ generation: 1, revision: 1 });

    await consolePage.getByLabel("中文标题").fill("演示办理说明");
    await consolePage.getByLabel("英文标题").fill("Sample service instructions");
    await consolePage.getByLabel("中文内容").fill("请准备您的资料。");
    await consolePage.getByLabel("英文内容").fill("Please have your information ready.");
    const [presented] = await Promise.all([
      consolePage.waitForResponse((res) => res.request().method() === "POST" && res.url().endsWith("/screen")),
      consolePage.getByRole("button", { name: "显示画面" }).click(),
    ]);
    expect(presented.status()).toBe(200);
    await expect(kiosk.getByRole("heading", { name: "演示办理说明" })).toBeVisible({ timeout: 1_999 });
    await expect(consolePage.getByRole("heading", { name: "演示办理说明" })).toBeVisible();
    await kiosk.getByRole("button", { name: "English" }).click();
    await expect(kiosk.getByRole("heading", { name: "Sample service instructions" })).toBeVisible();
    await kiosk.reload();
    await expect(kiosk.getByRole("heading", { name: "演示办理说明" })).toBeVisible();
    let releaseState: () => void = () => {};
    const heldState = new Promise<void>((resolve) => { releaseState = resolve; });
    await kiosk.route("**/kiosk/state", async (route) => {
      await heldState;
      await route.continue();
    }, { times: 1 });
    try {
      await kiosk.evaluate(() => window.dispatchEvent(new PageTransitionEvent("pageshow", { persisted: true })));
      await expect(kiosk.getByRole("heading", { name: "演示办理说明" })).toHaveCount(0);
    } finally {
      releaseState();
    }
    await expect(kiosk.getByRole("heading", { name: "演示办理说明" })).toBeVisible();
    const text = await kioskState(kiosk);
    expect(text.screen.screen_id).not.toBe(first.screen.screen_id);

    const old = `${serviceDesk}/kiosk/screens/${first.screen.screen_id}/response`;
    const body = { expected_revision: 1, origin: "manual", type: "confirmation", action: "confirm" };
    const headers = { "X-CSRF-TOKEN": await csrf(kiosk), "Idempotency-Key": "01K00DE0000000000000000003" };
    const cross = await kiosk.request.post(old, {
      data: body,
      headers: { ...headers, "X-CSRF-TOKEN": await csrf(consolePage) },
    });
    expect(cross.status()).toBe(419);
    const stale = await kiosk.request.post(old, { data: body, headers });
    expect(stale.status()).toBe(409);
    expect(await stale.json()).toEqual({ error: { code: "E-STALE-SCREEN", message: expect.any(String), snapshot: text } });

    await consolePage.getByLabel("画面类型").click();
    await consolePage.getByRole("option", { name: "文件", exact: true }).click();
    await consolePage.getByLabel("已批准的文件").click();
    const option = consolePage.getByRole("option", { name: /application\/pdf/ });
    const documentId = (await option.innerText()).match(/[0-9A-HJKMNP-TV-Z]{26}/)?.[0];
    expect(documentId).toBeTruthy();
    await option.click();
    await consolePage.getByRole("button", { name: "显示画面" }).click();
    await expect(kiosk.getByLabel("文件第 1 页")).toBeVisible();
    const file = `${serviceDesk}/kiosk/documents/${documentId}/files/reviewed_pdf?generation=${text.generation}`;
    const granted = await kiosk.request.get(file, { headers: { Range: "bytes=0-3" } });
    expect(granted.status()).toBe(206);
    expect(await granted.text()).toBe("%PDF");
    await kiosk.screenshot({ path: testInfo.outputPath("kiosk-document.png") });

    await consolePage.getByRole("button", { name: "结束会话" }).click();
    await consolePage.getByRole("alertdialog").getByRole("button", { name: "确认" }).click();
    await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();
    await expect(kiosk.locator("canvas")).toHaveCount(0);
    expect((await kiosk.request.get(file)).status()).toBe(404);
    expect(await kioskState(kiosk)).toMatchObject({ generation: 2, screen: { type: "welcome", payload: {} } });

    await consolePage.getByRole("button", { name: "开始会话" }).click();
    await consolePage.getByLabel("画面类型").click();
    await consolePage.getByRole("option", { name: "文字说明" }).click();
    await consolePage.getByRole("button", { name: "显示画面" }).click();
    const heading = kiosk.getByRole("heading", { name: "演示办理说明" });
    await expect(heading).toBeVisible();
    const started = Date.now();
    await kiosk.route("**/kiosk/state", (route) => route.abort("internetdisconnected"));
    await expect(kiosk.getByTestId("heartbeat-blank")).toBeVisible({ timeout: 12_000 });
    expect(Date.now() - started).toBeGreaterThan(8_500);
    await expect(heading).toHaveCount(0);
    await kiosk.unroute("**/kiosk/state");
    await expect(heading).toBeVisible({ timeout: 6_000 });
    expect(violations).toEqual([]);
  } finally {
    await visitorContext.close();
  }
});
