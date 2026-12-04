import { mkdir } from "node:fs/promises";
import { join } from "node:path";
import { setTimeout as delay } from "node:timers/promises";
import { expect, test, type Locator, type Page } from "@playwright/test";
import { serviceDesk } from "./origins";

const button = (page: Page, name: string) => page.getByRole("button", { name, exact: true });

async function fits(page: Page, action: Locator) {
  await expect(action).toBeVisible();
  const dimensions = await action.boundingBox();
  expect(dimensions?.height).toBeGreaterThanOrEqual(44);
  expect(dimensions?.width).toBeGreaterThanOrEqual(44);
  expect(await page.evaluate(() => document.documentElement.scrollWidth))
    .toBe(await page.evaluate(() => document.documentElement.clientWidth));
}

async function draw(kiosk: Page, browserName: string) {
  const canvas = kiosk.locator("canvas");
  await canvas.scrollIntoViewIfNeeded();
  const box = await canvas.boundingBox();
  if (!box) throw new Error("Signature canvas unavailable");
  expect(await canvas.evaluate((node) => getComputedStyle(node).touchAction)).toBe("none");
  const before = await kiosk.evaluate(() => scrollY);
  const points = [[0.2, 0.65], [0.28, 0.25], [0.4, 0.78], [0.55, 0.55], [0.67, 0.31]]
    .map(([x, y]) => ({ x: box.x + x * box.width, y: box.y + y * box.height }));

  if (browserName === "chromium") {
    const cdp = await kiosk.context().newCDPSession(kiosk);
    await cdp.send("Input.dispatchTouchEvent", { type: "touchStart", touchPoints: [points[0]] });
    for (const point of points.slice(1)) {
      await cdp.send("Input.dispatchTouchEvent", { type: "touchMove", touchPoints: [point] });
    }
    await cdp.send("Input.dispatchTouchEvent", { type: "touchEnd", touchPoints: [] });
    await cdp.detach();
  } else {
    // Playwright's WebKit touchscreen API provides taps, so drive the swipe through DOM events.
    await canvas.evaluate(async (target, stroke) => {
      const touchFallback = /Macintosh/.test(navigator.userAgent) && "ontouchstart" in document;
      for (const [index, { x, y }] of stroke.entries()) {
        const start = index === 0;
        const end = index === stroke.length - 1;
        if (touchFallback) {
          const touch = new Touch({ identifier: 1, target, clientX: x, clientY: y, force: 0.5 });
          target.dispatchEvent(new TouchEvent(start ? "touchstart" : end ? "touchend" : "touchmove", {
            bubbles: true, cancelable: true, touches: end ? [] : [touch], changedTouches: [touch],
          }));
        } else {
          target.dispatchEvent(new PointerEvent(start ? "pointerdown" : end ? "pointerup" : "pointermove", {
            bubbles: true, cancelable: true, pointerType: "touch", pointerId: 1, isPrimary: true,
            clientX: x, clientY: y, buttons: end ? 0 : 1, pressure: end ? 0 : 0.5,
          }));
        }
        await new Promise<void>((resolve) => requestAnimationFrame(() => resolve()));
      }
    }, points);
  }
  expect(await kiosk.evaluate(() => scrollY)).toBe(before);
}

test("pairs and completes kiosk screens by touch in portrait and landscape", async ({ browser, browserName, page: kiosk }, info) => {
  test.setTimeout(120_000);
  const staffContext = await browser.newContext({ ignoreHTTPSErrors: true });
  const staff = await staffContext.newPage();
  const size = kiosk.viewportSize()!;
  const evidence = process.env.TDS_KIOSK_EVIDENCE;
  async function capture(page: Page, suffix: string) {
    if (!evidence) return;
    await mkdir(evidence, { recursive: true });
    await page.screenshot({ path: join(evidence, `${info.project.name}-${suffix}.png`), scale: "css" });
  }

  try {
    if (browserName === "chromium") {
      await kiosk.addInitScript(() => {
        const record = { acquired: 0, released: 0 };
        Object.assign(window, { wakeLockTest: record });
        Object.defineProperty(navigator, "wakeLock", {
          value: { request: async (kind: string) => {
            if (kind !== "screen") throw new Error("Expected a screen wake lock");
            record.acquired++;
            return {
              released: false,
              async release() {
                this.released = true;
                record.released++;
              },
            };
          } },
        });
      });
    }
    const wakeLock = () => kiosk.evaluate(() => (window as Window & {
      wakeLockTest: { acquired: number; released: number };
    }).wakeLockTest);
    await staff.goto(`${serviceDesk}/login`);
    await staff.locator("#email").fill("admin@sd.example.test");
    await staff.locator("#password").fill(process.env.TDS_DEMO_PASSWORD ?? "");
    await staff.locator('[data-test="login-button"]').click();
    await expect(staff).toHaveURL(`${serviceDesk}/dashboard`);
    if (browserName === "chromium") {
      await staff.getByRole("link", { name: "添加设备" }).click();
      await expect(staff.getByRole("heading", { name: "添加设备" })).toBeVisible();
      await expect(staff.getByRole("link", { name: `${serviceDesk}/kiosk` })).toBeVisible();
      if (process.env.TDS_WINDOWS_SMOKE_PORT_BASE) {
        await expect(staff.getByText(/此主机尚未配置设备设置/).or(staff.getByRole("img", { name: "设备设置链接二维码" }))).toBeVisible();
      } else {
        await expect(staff.getByRole("img", { name: "设备设置链接二维码" })).toBeVisible();
        await expect(staff.getByText(Array(32).fill("AB").join(" "))).toBeVisible();
      }
      await expect(staff.getByRole("heading", { name: "iPhone 和 iPad" })).toBeVisible();
      await capture(staff, "console-devices-zh-CN");
      await staff.getByTestId("locale-toggle").click();
      await expect(staff.getByRole("heading", { name: "Add a device" })).toBeVisible();
      await capture(staff, "console-devices-en");
      await staff.getByTestId("locale-toggle").click();
      await expect(staff.getByRole("heading", { name: "添加设备" })).toBeVisible();
      await staff.getByRole("link", { name: "返回员工工作台", exact: true }).click();
    }

    const station = `演示工作站 ${info.project.name}`;
    await staff.locator("#desk-station-name").fill(station);
    await button(staff, "添加工作站").click();
    await expect(staff.locator("#desk-workstation")).toHaveText(station);
    await button(staff, "生成配对码").click();
    const code = staff.getByTestId("desk-pair-code");
    await expect(code).toHaveText(/^[23456789A-HJ-NP-Z]{8}$/);

    await kiosk.goto(`${serviceDesk}/kiosk`);
    const pair = button(kiosk, "配对访客屏");
    await fits(kiosk, pair);
    await fits(kiosk, kiosk.getByLabel("配对码"));
    if (browserName === "chromium") expect(await wakeLock()).toEqual({ acquired: 0, released: 0 });
    await capture(kiosk, `pair-${size.width}x${size.height}`);
    await kiosk.getByLabel("配对码").tap();
    await kiosk.getByLabel("配对码").fill(await code.innerText());
    const pairOnce = async () => {
      const [response] = await Promise.all([
        kiosk.waitForResponse((response) => response.url() === `${serviceDesk}/kiosk/pair`),
        pair.tap(),
      ]);
      return response;
    };
    let paired = await pairOnce();
    if (paired.status() === 429) {
      // The integration projects share the loopback pairing rate limit.
      const retryAfter = Number(paired.headers()["retry-after"]);
      expect(retryAfter).toBeGreaterThan(0);
      expect(retryAfter).toBeLessThanOrEqual(60);
      await delay(retryAfter * 1_000);
      paired = await pairOnce();
    }
    expect(paired.status()).toBe(200);
    await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();
    if (browserName === "chromium") {
      await expect.poll(wakeLock).toEqual({ acquired: 1, released: 0 });
      for (const hidden of [true, false]) {
        await kiosk.evaluate((value) => {
          Object.defineProperty(document, "hidden", { configurable: true, get: () => value });
          document.dispatchEvent(new Event("visibilitychange"));
        }, hidden);
        await expect.poll(wakeLock).toEqual({ acquired: hidden ? 1 : 2, released: 1 });
      }
      await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();
    }
    await button(staff, "开始会话").click();
    await button(staff, "开始登记").click();

    const submit = button(kiosk, "提交登记");
    await fits(kiosk, submit);
    await capture(kiosk, "info-portrait");
    await kiosk.locator("#guided-name").fill("演示访客");
    await kiosk.locator("#guided-phone").fill("202-555-0142");
    const language = kiosk.locator("#guided-language");
    await fits(kiosk, language);
    await language.tap();
    const chinese = kiosk.getByRole("option", { name: "简体中文" });
    await fits(kiosk, chinese);
    await chinese.tap();
    const consent = kiosk.locator("#guided-registration-consent");
    await fits(kiosk, consent);
    await consent.tap();
    await submit.tap();
    await button(staff, "审核通过并请访客确认").click();
    await button(kiosk, "确认无误").tap();
    await button(staff, "生成协议").click();
    await button(staff, "向访客展示协议").click();

    await kiosk.setViewportSize({ width: size.height, height: size.width });
    const confirm = button(kiosk, "我已阅读协议");
    await expect(kiosk.getByTestId("document-pdf-page")).toBeVisible({ timeout: 15_000 });
    await fits(kiosk, confirm);
    await capture(kiosk, "reader-landscape");
    const next = button(kiosk, "下一页");
    if (await next.isVisible()) await fits(kiosk, next);
    while (await confirm.isDisabled()) {
      await expect(next).toHaveAttribute("aria-disabled", "false");
      await next.tap();
      await expect(kiosk.getByTestId("document-pdf-page")).toBeVisible();
    }
    await confirm.tap();

    await kiosk.setViewportSize(size);
    await kiosk.getByRole("checkbox", { name: "我同意签署" }).tap();
    const sign = button(kiosk, "确认签名");
    await expect(sign).toBeDisabled();
    await fits(kiosk, sign);
    await draw(kiosk, browserName);
    expect(await sign.evaluate((node) => getComputedStyle(node).touchAction)).not.toBe("none");
    await expect(sign).toBeEnabled();
    await sign.scrollIntoViewIfNeeded();
    await capture(kiosk, "signature-portrait");
    const [signed] = await Promise.all([
      kiosk.waitForResponse((response) => response.request().method() === "POST" && response.url().endsWith("/response")),
      sign.tap(),
    ]);
    expect(signed.status()).toBe(200);
    await expect(kiosk.getByRole("heading", { name: "协议已签署" })).toBeVisible({ timeout: 20_000 });
    await button(staff, "完成登记").click();
    await expect(kiosk.getByRole("heading", { name: "登记已完成" })).toBeVisible();

    await staff.locator("#desk-screen-type").click();
    await staff.getByRole("option", { name: "外部表单", exact: true }).click();
    await expect(staff.locator("#desk-external")).toHaveText("外部表单演示");
    await button(staff, "在访客屏打开表单").click();
    const iframe = kiosk.getByTestId("external-frame");
    const mockForm = iframe.contentFrame();
    await expect(mockForm.getByRole("heading", { name: "外部表单演示" })).toBeVisible();
    await fits(kiosk, button(kiosk, "请求返回服务台"));
    const radio = mockForm.getByRole("radio", { name: "上午场" });
    const finishMock = mockForm.getByRole("button", { name: "完成演示" });
    await fits(kiosk, radio);
    await fits(kiosk, finishMock);
    await radio.tap();
    await finishMock.tap();
    await expect(mockForm.getByRole("status")).toHaveText("演示已完成。请返回服务台。");
    await capture(kiosk, "mock-iframe");
    await button(kiosk, "请求返回服务台").tap();
    await expect(kiosk.getByText("您已请求返回服务台，请稍候。")).toBeVisible();

    if (browserName === "chromium") {
      await kiosk.setViewportSize({ width: 1366, height: 1024 });
      await fits(kiosk, button(kiosk, "English"));
      await capture(kiosk, "kiosk-1366x1024");
      await button(staff, "撤销配对").click();
      await staff.getByRole("alertdialog").getByRole("button", { name: "确认", exact: true }).click();
      await expect(pair).toBeVisible();
      await expect.poll(wakeLock).toEqual({ acquired: 2, released: 2 });
    }
  } finally {
    await staffContext.close();
  }
});
