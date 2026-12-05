import { mkdir } from "node:fs/promises";
import { fileURLToPath } from "node:url";
import { expect, test, type Page } from "@playwright/test";
import axe from "axe-core";
import type { KioskState, ManualAssetRef, Present, SessionState, Workstation } from "../../docs/project/contracts/contracts";
import { serviceDesk } from "./origins";

test.use({
  channel: "chromium",
  launchOptions: {
    ignoreDefaultArgs: ["--disable-back-forward-cache"],
  },
});

const evidence = fileURLToPath(new URL("../../artifacts/phase-b-fixes/service-desk/", import.meta.url));

async function screenshot(page: Page, name: string) {
  await mkdir(evidence, { recursive: true });
  await page.screenshot({
    path: `${evidence}${name}.png`,
    animations: "disabled",
    mask: [page.getByTestId("desk-pair-code")],
  });
}

async function audit(page: Page) {
  await page.locator('[data-slot="select-content"]').evaluateAll((menus) =>
    Promise.allSettled(menus.flatMap((menu) => menu.getAnimations().map((animation) => animation.finished))),
  );
  await page.evaluate(axe.source);
  const violations = await page.evaluate(async () =>
    (await window.axe.run()).violations
      .filter(({ impact }) => impact === "serious" || impact === "critical")
      .map(({ id, nodes }) => ({ id, targets: nodes.map(({ target }) => target) })),
  );
  expect(violations).toEqual([]);
}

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
  await expect(page.getByRole("heading", { name: "员工工作台" })).toBeVisible();
  await page.goto(`${serviceDesk}/console`);
  await expect(page).toHaveURL(`${serviceDesk}/console`);
}

async function kioskState(page: Page): Promise<KioskState> {
  const response = await page.request.get(`${serviceDesk}/kiosk/state`);
  expect(response.status()).toBe(200);
  expect(response.headers()["cache-control"]).toContain("no-store");
  return response.json();
}

test("submits an empty Waiting screen on the first try after invalid Text", async ({ page }) => {
  await logIn(page, "admin");
  const created = await page.request.post(`${serviceDesk}/console/workstations`, {
    headers: { Accept: "application/json", "X-CSRF-TOKEN": await csrf(page) },
    data: { name: "Sample validation kiosk" },
  });
  expect(created.status()).toBe(201);
  const { public_id } = await created.json() as Workstation;
  await page.goto(`${serviceDesk}/console?workstation=${public_id}`);
  await page.getByRole("button", { name: "开始会话" }).click();

  const type = page.getByLabel("画面类型");
  await type.click();
  await page.getByRole("option", { name: "文字说明" }).click();
  const present = page.getByRole("button", { name: "显示画面" });
  const body = page.locator("#desk-body-zh");
  await present.click();
  await expect(body).toHaveJSProperty("validationMessage", "请填写此字段。");

  await type.click();
  await page.getByRole("option", { name: "请稍候" }).click();
  await expect(body).toHaveJSProperty("validationMessage", "");
  const [response] = await Promise.all([
    page.waitForResponse((res) => res.request().method() === "POST" && res.url().endsWith("/screen")),
    present.click(),
  ]);
  expect(response.status()).toBe(200);
  expect(response.request().postDataJSON()).toMatchObject({ type: "waiting", payload: { message: null } });
});

test("reports real kiosk battery levels and shows the translated low-battery warning", async ({
  browser,
  page: consolePage,
}) => {
  const visitorContext = await browser.newContext({
    ignoreHTTPSErrors: true,
    viewport: { width: 360, height: 640 },
    hasTouch: true,
  });
  try {
    const kiosk = await visitorContext.newPage();
    await kiosk.addInitScript(() => {
      const manager = Object.assign(new EventTarget(), {
        level: 0.344,
        charging: true,
        chargingTime: 120,
        dischargingTime: Infinity,
      });
      Object.defineProperty(navigator, "getBattery", { value: async () => manager });
      Object.assign(window, {
        setFixtureBattery: (level: number, charging: boolean, chargingTime: number) => {
          Object.assign(manager, { level, charging, chargingTime });
          manager.dispatchEvent(new Event("levelchange"));
        },
      });
    });
    const setBattery = (level: number, charging: boolean, chargingTime: number) =>
      kiosk.evaluate(([nextLevel, nextCharging, nextChargingTime]) => {
        (window as Window & {
          setFixtureBattery: (level: number, charging: boolean, chargingTime: number) => void;
        }).setFixtureBattery(nextLevel, nextCharging, nextChargingTime);
      }, [level, charging, chargingTime] as const);
    const poll = () => kiosk.waitForRequest((request) => request.url() === `${serviceDesk}/kiosk/state`);
    const indicator = kiosk.getByTestId("battery-indicator");
    const consoleBattery = consolePage.getByTestId("battery-indicator");

    const initialPoll = poll();
    await kiosk.goto(`${serviceDesk}/kiosk`);
    expect((await initialPoll).headers()["tds-kiosk-battery"]).toBe("34;charging");
    await expect(kiosk.getByRole("button", { name: "配对访客屏" })).toBeVisible();
    await expect(indicator).toHaveAccessibleName("电池电量 34%，正在充电");
    await kiosk.getByRole("button", { name: "English" }).click();
    await expect(indicator).toHaveAccessibleName("Battery 34%, charging");
    await kiosk.getByRole("button", { name: "简体中文" }).click();
    await expect.poll(() => kiosk.evaluate(() => document.documentElement.scrollWidth)).toBe(360);

    await logIn(consolePage, "admin");
    const headers = { Accept: "application/json", "X-CSRF-TOKEN": await csrf(consolePage) };
    const created = await consolePage.request.post(`${serviceDesk}/console/workstations`, {
      headers,
      data: { name: "Sample battery kiosk" },
    });
    expect(created.status()).toBe(201);
    const { public_id } = await created.json() as Workstation;
    await consolePage.goto(`${serviceDesk}/console?workstation=${public_id}`);
    await expect(consoleBattery).toHaveCount(0);
    const issued = await consolePage.request.post(`${serviceDesk}/console/workstations/${public_id}/pairings`, { headers });
    expect(issued.ok()).toBe(true);
    const { code } = await issued.json() as { code: string };
    const paired = await kiosk.request.post(`${serviceDesk}/kiosk/pair`, {
      headers: { "X-CSRF-TOKEN": await csrf(kiosk) },
      data: { code },
    });
    expect(paired.status()).toBe(200);
    await kiosk.reload();
    await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();
    for (let index = 0; index < 2; index++) {
      expect((await poll()).headers()["tds-kiosk-battery"]).toBe("34;charging");
    }
    await expect(consoleBattery).toHaveText("电量 34%", { timeout: 10_000 });
    await expect(consoleBattery).toHaveAccessibleName("电池电量 34%，正在充电");

    await setBattery(0.2, false, Infinity);
    await expect(indicator).toContainText("电量低");
    await expect(consoleBattery).toHaveText("电量 20% 电量低", { timeout: 10_000 });
    await consolePage.getByTestId("locale-toggle").click();
    await expect(consoleBattery).toHaveText("Battery 20% Battery low");
    await kiosk.getByRole("button", { name: "English" }).click();
    await expect(indicator).toHaveAccessibleName("Battery 20%, battery low");
    await expect(indicator).toContainText("Battery low");

    await setBattery(1, true, 0);
    await expect(indicator).toHaveCount(0);
    expect((await poll()).headers()["tds-kiosk-battery"]).toBeUndefined();
  } finally {
    await visitorContext.close();
  }
});

test("pairs a visitor kiosk and isolates each live service session", async ({
  browser,
  page: consolePage,
}, testInfo) => {
  test.setTimeout(90_000);
  const visitorContext = await browser.newContext({ ignoreHTTPSErrors: true });
  try {
    const kiosk = await visitorContext.newPage();
    await kiosk.addInitScript(() => {
      const manager = Object.assign(new EventTarget(), { level: 0.5, charging: false });
      Object.defineProperty(navigator, "getBattery", { value: async () => manager });
    });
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
    const idle = await kioskState(kiosk);
    expect(idle.screen).toMatchObject({ type: "welcome", payload: {} });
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
    expect(first).toMatchObject({ generation: idle.generation + 1, revision: 1 });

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

    const palette = consolePage.getByLabel("画面类型");
    await palette.press("Enter");
    await expect(consolePage.locator("#app")).toHaveAttribute("inert", "");
    await expect(consolePage.getByRole("option", { name: "文件", exact: true })).toBeVisible();
    await expect(consolePage.getByRole("link", { name: "会话历史" })).toHaveCount(0);
    await audit(consolePage);
    await screenshot(consolePage, "zh-CN-console-screen-palette");
    await consolePage.keyboard.press("Escape");
    await expect(palette).toBeFocused();
    await expect(consolePage.locator("#app")).not.toHaveAttribute("inert", "");
    await palette.click();
    await consolePage.getByRole("option", { name: "文件", exact: true }).click();
    await consolePage.getByLabel("已批准的文件").click();
    const option = consolePage.getByRole("option", { name: /application\/pdf/ });
    const documentId = (await option.innerText()).match(/[0-9A-HJKMNP-TV-Z]{26}/)?.[0];
    expect(documentId).toBeTruthy();
    await option.click();
    await consolePage.getByRole("button", { name: "显示画面" }).click();
    await expect(kiosk.getByTestId("document-pdf-page")).toBeVisible();
    const file = `${serviceDesk}/kiosk/documents/${documentId}/files/reviewed_pdf?generation=${text.generation}`;
    const granted = await kiosk.request.get(file, { headers: { Range: "bytes=0-3" } });
    expect(granted.status()).toBe(206);
    expect(await granted.text()).toBe("%PDF");
    await kiosk.screenshot({ path: testInfo.outputPath("kiosk-document.png") });
    const manualViewer = kiosk.getByRole("region", { name: "文件阅读区" });
    await expect(manualViewer.getByText("SAMPLE - Visitor information", { exact: false })).toBeAttached();
    await screenshot(kiosk, "zh-CN-kiosk-manual-pdf");
    await manualViewer.press("End");
    await expect(manualViewer).toBeFocused();
    await expect.poll(() => manualViewer.evaluate((node) => node.scrollTop)).toBeGreaterThan(0);
    const mirror = consolePage.getByRole("region", { name: "文件阅读区" });
    await expect(mirror.getByTestId("document-pdf-page")).toBeVisible();
    await expect(mirror.getByText("SAMPLE - Visitor information", { exact: false })).toBeAttached();
    await expect(consolePage.locator("iframe, embed, object")).toHaveCount(0);
    await screenshot(consolePage, "zh-CN-console-manual-pdf");
    await audit(kiosk);
    await audit(consolePage);
    await kiosk.getByRole("button", { name: "English" }).click();
    await expect(kiosk.getByRole("region", { name: "Document viewer" })).toBeVisible();
    await audit(kiosk);
    await consolePage.getByTestId("locale-toggle").click();
    const englishPalette = consolePage.getByLabel("Screen type");
    await englishPalette.press("Enter");
    await expect(consolePage.getByRole("option", { name: "Document", exact: true })).toBeVisible();
    await audit(consolePage);
    await consolePage.keyboard.press("Escape");
    await expect(englishPalette).toBeFocused();
    await expect(consolePage.getByRole("region", { name: "Document viewer" })).toBeVisible();
    await audit(consolePage);
    await consolePage.getByTestId("locale-toggle").click();
    await kiosk.getByRole("button", { name: "简体中文" }).click();

    await kiosk.route("**/kiosk/documents/*/files/reviewed_pdf?*", (route) => route.fulfill({ status: 404 }));
    await consolePage.getByLabel("画面类型").click();
    await consolePage.getByRole("option", { name: "文件", exact: true }).click();
    await consolePage.getByLabel("已批准的文件").click();
    await consolePage.getByRole("option", { name: /application\/pdf/ }).click();
    await consolePage.locator("#desk-heading-zh").fill("演示文件");
    await consolePage.locator("#desk-heading-en").fill("Sample document");
    await consolePage.getByRole("button", { name: "显示画面" }).click();
    await expect(kiosk.getByRole("alert")).toHaveText("无法显示文件，请员工重新展示。（E-DOC-LOAD）");
    await audit(kiosk);
    await screenshot(kiosk, "zh-CN-kiosk-manual-pdf-error");
    await kiosk.getByRole("button", { name: "English" }).click();
    await expect(kiosk.getByRole("alert")).toHaveText("The document could not be displayed. Ask the employee to show it again. (E-DOC-LOAD)");
    await audit(kiosk);
    await kiosk.getByRole("button", { name: "简体中文" }).click();
    await kiosk.unroute("**/kiosk/documents/*/files/reviewed_pdf?*");
    await consolePage.getByRole("button", { name: "显示画面" }).click();
    await expect(kiosk.getByTestId("document-pdf-page")).toBeVisible();

    await consolePage.getByRole("button", { name: "结束会话" }).click();
    await consolePage.getByRole("alertdialog").getByRole("button", { name: "确认" }).click();
    await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();
    await expect(kiosk.locator("canvas")).toHaveCount(0);
    expect((await kiosk.request.get(file)).status()).toBe(404);
    expect(await kioskState(kiosk)).toMatchObject({
      generation: first.generation + 1, screen: { type: "welcome", payload: {} },
    });

    await consolePage.getByRole("button", { name: "开始会话" }).click();
    await consolePage.getByLabel("画面类型").click();
    await consolePage.getByRole("option", { name: "文字说明" }).click();
    await consolePage.locator("#desk-heading-zh").fill("演示办理说明");
    await consolePage.locator("#desk-heading-en").fill("Sample service instructions");
    await consolePage.locator("#desk-body-zh").fill("请听从员工指引。");
    await consolePage.locator("#desk-body-en").fill("Please follow the employee's directions.");
    await consolePage.getByRole("button", { name: "显示画面" }).click();
    const heading = kiosk.getByRole("heading", { name: "演示办理说明" });
    await expect(heading).toBeVisible();
    const started = Date.now();
    await kiosk.route("**/kiosk/state", (route) => route.abort("internetdisconnected"));
    const reconnecting = kiosk.getByTestId("heartbeat-blank");
    await expect(reconnecting.getByText("正在重新连接，请稍候。")).toBeVisible({ timeout: 12_000 });
    const viewport = kiosk.viewportSize()!;
    expect(await reconnecting.boundingBox()).toEqual({ x: 0, y: 0, ...viewport });
    await expect(reconnecting.getByTestId("battery-indicator")).toHaveAccessibleName("电池电量 50%");
    await expect(kiosk.getByRole("button", { name: "English" })).toHaveCount(0);
    await expect(kiosk.getByRole("button", { name: "缩小文字" })).toHaveCount(0);
    await expect(kiosk.getByRole("button", { name: "放大文字" })).toHaveCount(0);
    expect(Date.now() - started).toBeGreaterThan(8_500);
    await expect(heading).toHaveCount(0);
    await audit(kiosk);
    await screenshot(kiosk, "zh-CN-kiosk-reconnecting");
    await kiosk.unroute("**/kiosk/state");
    await expect(heading).toBeVisible({ timeout: 6_000 });
    await kiosk.getByRole("button", { name: "English" }).click();
    await kiosk.route("**/kiosk/state", (route) => route.abort("internetdisconnected"));
    await expect(reconnecting.getByText("Reconnecting. Please wait.")).toBeVisible({ timeout: 12_000 });
    await audit(kiosk);
    await kiosk.unroute("**/kiosk/state");
    expect(violations).toEqual([]);
  } finally {
    await visitorContext.close();
  }
});

async function expectVisitorCleared(kiosk: Page, value: string) {
  await expect.poll(() => kiosk.evaluate((sample) => ({
    dom: document.body.textContent.includes(sample) ||
      Array.from(document.querySelectorAll("input")).some((input) => input.value.includes(sample)),
    local: JSON.stringify(localStorage).includes(sample),
    session: JSON.stringify(sessionStorage).includes(sample),
    history: history.state,
  }), value)).toEqual({ dom: false, local: false, session: false, history: null });
}

test("clears visitor inputs and the PDF after reset, lower-generation re-pairing and bfcache restore", async ({
  browser,
  page: consolePage,
}) => {
  test.setTimeout(55_000);
  const visitor = await browser.newContext({ ignoreHTTPSErrors: true });
  try {
    await visitor.addInitScript(() => {
      window.addEventListener("pageshow", (event) => {
        document.documentElement.dataset.restoredFromCache = String(event.persisted);
        if (event.persisted) {
          document.documentElement.dataset.restoredWithoutDocument = String(!document.querySelector("canvas"));
        }
      });
    });
    const kiosk = await visitor.newPage();
    const devtools = await visitor.newCDPSession(kiosk);
    const cacheMisses: unknown[] = [];
    await devtools.send("Page.enable");
    devtools.on("Page.backForwardCacheNotUsed", (event) => cacheMisses.push(event.notRestoredExplanations));
    await logIn(consolePage, "admin");
    const headers = { "X-CSRF-TOKEN": await csrf(consolePage), Accept: "application/json" };
    const post = async <T>(path: string, data?: object): Promise<T> => {
      const result = await consolePage.request.post(`${serviceDesk}/console/${path}`, { headers, data });
      expect(result.ok(), path).toBe(true);
      return result.json();
    };
    const first = await post<Workstation>("workstations", { name: "Fictional visitor station" });
    const second = await post<Workstation>("workstations", { name: "Fictional alternate station" });
    await consolePage.reload();
    const shellData = await consolePage.locator('script[data-page="app"]').textContent();
    if (!shellData) throw new Error("Missing workstation console props");
    const assets: ManualAssetRef[] = JSON.parse(shellData).props.manual_assets;
    const pdf = assets.find((asset) => asset.mime === "application/pdf");
    if (!pdf) throw new Error("Missing seeded demonstration PDF");

    await kiosk.goto(`${serviceDesk}/kiosk`);
    const kioskHeaders = { "X-CSRF-TOKEN": await csrf(kiosk) };
    const pair = async (station: Workstation) => {
      const { code } = await post<{ code: string }>(`workstations/${station.public_id}/pairings`);
      const response = await kiosk.request.post(`${serviceDesk}/kiosk/pair`, {
        data: { code },
        headers: kioskHeaders,
      });
      expect(response.ok()).toBe(true);
      return response.json() as Promise<KioskState>;
    };
    await pair(first);
    // The unpaired kiosk polls only when it becomes visible again.
    await kiosk.reload();
    await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();

    const start = (station: Workstation, generation: number) =>
      post<SessionState>(`workstations/${station.public_id}/sessions`, { expected_generation: generation });
    const present = (current: SessionState, screen: Omit<Present, "expected_revision" | "reason">) =>
      post<SessionState>(`sessions/${current.session.public_id}/screen`, {
        expected_revision: current.kiosk.revision,
        reason: null,
        ...screen,
      });
    const reset = (station: Workstation, current: SessionState) =>
      post(`workstations/${station.public_id}/reset`, {
        expected_generation: current.kiosk.generation,
        expected_revision: current.kiosk.revision,
        reason: "Fictional visitor isolation test",
      });

    const enterVisitor = async (current: SessionState, value: string) => {
      const info = await present(current, {
        type: "info_request",
        payload: { heading: { zh: "演示资料登记", en: "Sample intake" }, prefill: { name: null, phone: null } },
      });
      const name = kiosk.locator("#visitor-name");
      await expect(name).toBeVisible();
      await name.fill(value);
      const draft = kiosk.waitForResponse((response) =>
        response.request().method() === "PUT" && response.url().endsWith("/draft") && response.ok());
      await kiosk.locator("#visitor-phone").fill("555-0100");
      await draft;
      await expect(name).toHaveValue(value);
      await kiosk.locator("form").getByRole("button", { name: "提交信息" }).click();
      await expect(kiosk.getByRole("heading", { name: "已收到您的答复" })).toBeVisible();
      const answered = await kioskState(kiosk);
      if (!("revision" in answered)) throw new Error("The visitor session ended before the answer was confirmed.");
      expect(answered).toMatchObject({ answered: true, revision: info.kiosk.revision + 1 });
      return { ...info, kiosk: answered };
    };
    const showDocument = async (current: SessionState, value: string) => {
      const state = await present(current, {
        type: "document",
        payload: { document_public_id: pdf.document_public_id, title: { zh: value, en: value } },
      });
      await expect(kiosk.getByRole("heading", { name: value })).toBeVisible();
      await expect(kiosk.getByTestId("document-pdf-page")).toBeVisible();
      await kiosk.evaluate((input) => history.replaceState({ visitor: input }, ""), value);
      return state;
    };

    const beforeReset = "Fictional Visitor Reset 2401";
    const firstSession = await start(first, 0);
    const answered = await enterVisitor(firstSession, beforeReset);
    await kiosk.reload();
    await expect(kiosk.getByRole("heading", { name: "已收到您的答复" })).toBeVisible();
    const firstDocument = await showDocument(answered, beforeReset);
    await reset(first, firstDocument);
    await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();
    await expect(kiosk.locator("canvas")).toHaveCount(0);
    await expectVisitorCleared(kiosk, beforeReset);

    const beforePair = "Fictional Visitor Re-pair 2402";
    const old = await showDocument(await enterVisitor(await start(first, 2), beforePair), beforePair);
    const alternate = await present(await start(second, 0), {
      type: "text",
      payload: { heading: { zh: "备用服务台", en: "Alternate service desk" }, body: { zh: "新的会话", en: "New session" } },
    });
    const newPoll = kiosk.waitForResponse((response) =>
      response.url().endsWith("/kiosk/state") && response.status() === 200 &&
      response.headers().etag?.startsWith(`W/"${second.public_id}.`));
    const paired = await pair(second);
    expect(paired.generation).toBeLessThan(old.kiosk.generation);
    await newPoll;
    await expect(kiosk.getByRole("heading", { name: "备用服务台" })).toBeVisible({ timeout: 700 });
    await expect(kiosk.locator("canvas")).toHaveCount(0);
    await expectVisitorCleared(kiosk, beforePair);
    await kiosk.waitForResponse((response) =>
      response.url().endsWith("/kiosk/state") && response.status() === 304 &&
      response.headers().etag?.startsWith(`W/"${second.public_id}.`));
    await expectVisitorCleared(kiosk, beforePair);
    const oldFile = `${serviceDesk}/kiosk/documents/${pdf.document_public_id}/files/reviewed_pdf?generation=${old.kiosk.generation}`;
    expect((await kiosk.request.get(oldFile)).status()).toBe(404);

    // Give only the fictional test shell an eligible main response. Chromium can otherwise
    // evict a no-store document when Laravel refreshes the HttpOnly session cookie.
    await kiosk.route(`${serviceDesk}/kiosk`, async (route) => {
      const response = await route.fetch();
      await route.fulfill({
        response,
        headers: { ...response.headers(), "cache-control": "private, max-age=0" },
      });
    }, { times: 1 });
    await kiosk.reload();
    await expect(kiosk.getByRole("heading", { name: "备用服务台" })).toBeVisible();
    const beforeNavigation = "Fictional Visitor History 2403";
    const cached = await showDocument(await enterVisitor(alternate, beforeNavigation), beforeNavigation);
    await kiosk.goto(`${serviceDesk}/up`);
    await reset(second, cached);
    await kiosk.goBack({ waitUntil: "commit" });
    await expect(kiosk.locator("html"), JSON.stringify(cacheMisses)).toHaveAttribute("data-restored-from-cache", "true");
    await expect(kiosk.locator("html")).toHaveAttribute("data-restored-without-document", "true");
    await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();
    await expectVisitorCleared(kiosk, beforeNavigation);
    await expect(kiosk.locator("canvas")).toHaveCount(0);
    await kiosk.goForward({ waitUntil: "commit" });
    await expect(kiosk).toHaveURL(`${serviceDesk}/up`);
    await kiosk.goBack({ waitUntil: "commit" });
    await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();
    await expectVisitorCleared(kiosk, beforeNavigation);
  } finally {
    await visitor.close();
  }
});
