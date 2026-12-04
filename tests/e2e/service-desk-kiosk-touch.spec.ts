import { mkdir } from "node:fs/promises";
import { join } from "node:path";
import { setTimeout as delay } from "node:timers/promises";
import { expect, test, type Locator, type Page } from "@playwright/test";
import { mockForm as mockFormUrl, serviceDesk } from "./origins";

const button = (page: Page, name: string) => page.getByRole("button", { name, exact: true });
test.use({ actionTimeout: 12_000 });

type WakeLockTest = {
  acquired: number;
  released: number;
  requests: number;
  error: "NotAllowedError" | "AbortError" | null;
  drop: () => void;
};

function fakeWakeLock(kiosk: Page) {
  return kiosk.addInitScript(() => {
    class Sentinel extends EventTarget {
      released = false;

      async release() {
        record.released++;
        this.drop();
      }

      drop() {
        this.released = true;
        this.dispatchEvent(new Event("release"));
      }
    }

    let sentinel: Sentinel | undefined;
    const record: WakeLockTest = {
      acquired: 0, released: 0, requests: 0, error: null,
      drop: () => sentinel?.drop(),
    };
    Object.assign(window, { wakeLockTest: record });
    Object.defineProperty(navigator, "wakeLock", {
      value: { request: async (kind: string) => {
        if (kind !== "screen") throw new Error("Expected a screen wake lock");
        record.requests++;
        if (record.error) throw new DOMException("Wake lock failed", record.error);
        record.acquired++;
        sentinel = new Sentinel();
        return sentinel;
      } },
    });
  });
}

function wakeLockControls(kiosk: Page) {
  const wakeLock = () => kiosk.evaluate(() => {
    const { acquired, released, requests } = (window as Window & { wakeLockTest: WakeLockTest }).wakeLockTest;
    return { acquired, released, requests };
  });
  const setWakeLockError = (error: WakeLockTest["error"]) => kiosk.evaluate((value) => {
    (window as Window & { wakeLockTest: WakeLockTest }).wakeLockTest.error = value;
  }, error);
  const dropWakeLock = () => kiosk.evaluate(() => {
    const lock = (window as Window & { wakeLockTest: WakeLockTest }).wakeLockTest;
    lock.drop();
  });
  return { wakeLock, setWakeLockError, dropWakeLock };
}

function setHidden(page: Page, hidden: boolean) {
  return page.evaluate((value) => {
    Object.defineProperty(document, "hidden", { configurable: true, get: () => value });
    document.dispatchEvent(new Event("visibilitychange"));
  }, hidden);
}

test("replenishes the wake-lock retry budget only after a stable hold", async ({ page: kiosk, browserName }) => {
  test.skip(browserName !== "chromium", "Uses the Chromium wake-lock fixture");
  await fakeWakeLock(kiosk);
  const { wakeLock, dropWakeLock } = wakeLockControls(kiosk);
  const workstation = "0".repeat(26);
  await kiosk.route(`${serviceDesk}/kiosk/state`, (route) => route.fulfill({
    headers: { ETag: `W/"${workstation}.1.0"` },
    json: {
      generation: 1,
      screen: {
        screen_id: workstation, type: "welcome", origin: "manual", payload: {}, presented_at: "2026-01-01T00:00:00Z",
      },
    },
  }));
  await kiosk.clock.install();
  await kiosk.goto(`${serviceDesk}/kiosk`);
  await expect.poll(wakeLock).toMatchObject({ acquired: 1, requests: 1 });
  await kiosk.clock.pauseAt(Date.now() + 1_000);

  for (let acquired = 1; acquired <= 6; acquired++) {
    await kiosk.clock.fastForward(30_000);
    await dropWakeLock();
    await kiosk.clock.fastForward(999);
    expect(await wakeLock()).toMatchObject({ acquired, requests: acquired });
    await kiosk.clock.fastForward(1);
    expect(await wakeLock()).toMatchObject({ acquired: acquired + 1, requests: acquired + 1 });
  }

  for (const [index, backoff] of [2_000, 5_000, 10_000].entries()) {
    // The last reacquisition already used the first retry. A hold just short of 30 s keeps the budget.
    await kiosk.clock.fastForward(29_999);
    await dropWakeLock();
    await kiosk.clock.fastForward(backoff - 1);
    expect(await wakeLock()).toMatchObject({ acquired: 7 + index, requests: 7 + index });
    await kiosk.clock.fastForward(1);
    expect(await wakeLock()).toMatchObject({ acquired: 8 + index, requests: 8 + index });
  }
  await kiosk.clock.fastForward(29_999);
  await dropWakeLock();
  await kiosk.clock.runFor(30_000);
  expect(await wakeLock()).toMatchObject({ acquired: 10, requests: 10 });
});

async function fits(page: Page, action: Locator) {
  await expect(action).toBeVisible();
  const dimensions = await action.boundingBox();
  expect(dimensions?.height).toBeGreaterThanOrEqual(44);
  expect(dimensions?.width).toBeGreaterThanOrEqual(44);
  const { scrollWidth, clientWidth } = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    clientWidth: document.documentElement.clientWidth,
  }));
  expect(scrollWidth).toBe(clientWidth);
}

async function draw(kiosk: Page, browserName: string) {
  const canvas = kiosk.locator("canvas");
  await canvas.scrollIntoViewIfNeeded();
  const box = await canvas.boundingBox();
  if (!box) throw new Error("Signature canvas unavailable");
  expect(await canvas.evaluate((node) => getComputedStyle(node).touchAction)).toBe("none");

  // Native Safari swipe behavior is an owner check on a physical device (D-028).
  if (browserName === "chromium") {
    const cdp = await kiosk.context().newCDPSession(kiosk);
    try {
      // Draw on the pad with a synthesized touch gesture.
      await cdp.send("Input.synthesizeScrollGesture", {
        x: box.x + box.width * 0.25,
        y: box.y + box.height * 0.7,
        xDistance: box.width * 0.45,
        yDistance: -box.height * 0.4,
        gestureSourceType: "touch",
        preventFling: true,
        speed: 420,
      });
    } finally {
      await cdp.detach();
    }
  } else {
    // Playwright's WebKit touchscreen API provides taps, so drive the swipe through DOM events.
    const points = [[0.2, 0.65], [0.28, 0.25], [0.4, 0.78], [0.55, 0.55], [0.67, 0.31]]
      .map(([x, y]) => ({ x: box.x + x * box.width, y: box.y + y * box.height }));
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
}

test("shows a low battery on the Chromium tablet pairing screen", async ({ page: kiosk, browserName }) => {
  test.skip(browserName !== "chromium", "The tablet battery fixture uses Chromium.");
  await kiosk.addInitScript(() => {
    const battery = Object.assign(new EventTarget(), {
      level: 0.18,
      charging: false,
      chargingTime: Infinity,
      dischargingTime: 1_800,
    });
    Object.defineProperty(navigator, "getBattery", { value: async () => battery });
  });

  const initialPoll = kiosk.waitForRequest((request) => request.url() === `${serviceDesk}/kiosk/state`);
  await kiosk.goto(`${serviceDesk}/kiosk`);
  expect((await initialPoll).headers()["tds-kiosk-battery"]).toBe("18;discharging");

  const { width, height } = kiosk.viewportSize()!;
  for (const size of [{ width, height }, { width: height, height: width }]) {
    await kiosk.setViewportSize(size);
    await expect(kiosk.getByTestId("battery-indicator")).toHaveAccessibleName("电池电量 18%，电量低");
    await fits(kiosk, button(kiosk, "配对访客屏"));
    await fits(kiosk, kiosk.getByLabel("配对码"));
  }
});

for (const orientation of ["portrait", "landscape"]) {
  test(`pairs and completes kiosk screens by touch in ${orientation}`, async ({ browser, browserName, page: kiosk }, info) => {
    test.setTimeout(150_000);
    const staffContext = await browser.newContext({ ignoreHTTPSErrors: true });
    const staff = await staffContext.newPage();
    if (orientation === "landscape") {
      const { width, height } = kiosk.viewportSize()!;
      await kiosk.setViewportSize({ width: height, height: width });
    }
    const size = kiosk.viewportSize()!;
    const evidence = process.env.TDS_KIOSK_EVIDENCE;
    async function capture(page: Page, suffix: string) {
      if (!evidence) return;
      await mkdir(evidence, { recursive: true });
      await page.screenshot({ path: join(evidence, `${info.project.name}-${orientation}-${suffix}.png`), scale: "css" });
    }

    try {
      if (browserName === "chromium") {
        if (orientation === "portrait") await kiosk.clock.install();
        await fakeWakeLock(kiosk);
      }
      const { wakeLock, setWakeLockError, dropWakeLock } = wakeLockControls(kiosk);
      await staff.goto(`${serviceDesk}/login`);
      await staff.locator("#email").fill("admin@sd.example.test");
      await staff.locator("#password").fill(process.env.TDS_DEMO_PASSWORD ?? "");
      await staff.locator('[data-test="login-button"]').click();
      await expect(staff).toHaveURL(`${serviceDesk}/dashboard`);
      const station = `演示 ${info.project.name} ${orientation}`;
      const csrf = await staff.locator('meta[name="csrf-token"]').getAttribute("content");
      expect(csrf).toBeTruthy();
      const created = await staff.request.post(`${serviceDesk}/console/workstations`, {
        headers: { Accept: "application/json", "X-CSRF-TOKEN": csrf! },
        data: { name: station },
      });
      expect(created.status()).toBe(201);
      const { public_id } = await created.json();
      await staff.goto(`${serviceDesk}/console?workstation=${public_id}`);
      await expect(staff.locator("#desk-workstation")).toHaveText(station);
      await button(staff, "生成配对码").click();
      const code = staff.getByTestId("desk-pair-code");
      await expect(code).toHaveText(/^[23456789A-HJ-NP-Z]{8}$/);

      const initialPoll = kiosk.waitForRequest((request) => request.url() === `${serviceDesk}/kiosk/state`);
      await kiosk.goto(`${serviceDesk}/kiosk`);
      const request = await initialPoll;
      if (browserName === "webkit") {
        expect(await kiosk.evaluate(() => "getBattery" in navigator)).toBe(false);
        expect(request.headers()["tds-kiosk-battery"]).toBeUndefined();
        await expect(kiosk.getByTestId("battery-indicator")).toHaveCount(0);
      }
      const pair = button(kiosk, "配对访客屏");
      await fits(kiosk, pair);
      await fits(kiosk, kiosk.getByLabel("配对码"));
      await button(kiosk, "English").tap();
      await fits(kiosk, button(kiosk, "Pair kiosk"));
      await button(kiosk, "简体中文").tap();
      if (browserName === "chromium") expect(await wakeLock()).toMatchObject({ acquired: 0, requests: 0 });
      await capture(kiosk, `pair-${size.width}x${size.height}`);
      await kiosk.getByLabel("配对码").tap();
      await kiosk.getByLabel("配对码").fill(await code.innerText());
      const pairOnce = async () => {
        const [response] = await Promise.all([
        kiosk.waitForResponse((response) => response.url() === `${serviceDesk}/kiosk/pair`, { timeout: 12_000 }),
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
        await expect.poll(wakeLock).toMatchObject({ acquired: 1, released: 0 });
        for (const hidden of [true, false]) {
          await setHidden(kiosk, hidden);
          await expect.poll(wakeLock).toMatchObject({ acquired: hidden ? 1 : 2, released: 1 });
        }
        await expect(kiosk.getByRole("heading", { name: "欢迎光临" })).toBeVisible();
      }
      await button(staff, "开始会话").click();
      await button(staff, "开始登记").click();

      const submit = button(kiosk, "提交登记");
      await fits(kiosk, submit);
      await capture(kiosk, "info");
      await fits(kiosk, kiosk.locator("#guided-name"));
      await fits(kiosk, kiosk.locator("#guided-phone"));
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

      const confirm = button(kiosk, "我已阅读协议");
      await expect(kiosk.getByTestId("document-pdf-page")).toBeVisible({ timeout: 15_000 });
      await fits(kiosk, confirm);
      await capture(kiosk, "reader");
      const next = button(kiosk, "下一页");
      if (await next.isVisible()) await fits(kiosk, next);
      while (await confirm.isDisabled()) {
        await expect(next).toHaveAttribute("aria-disabled", "false");
        await next.tap();
        await expect(kiosk.getByTestId("document-pdf-page")).toBeVisible();
      }
      await confirm.tap();

      const intent = kiosk.getByRole("checkbox", { name: "我同意签署" });
      await fits(kiosk, intent);
      await intent.tap();
      const sign = button(kiosk, "确认签名");
      await expect(sign).toBeDisabled();
      await fits(kiosk, sign);
      await draw(kiosk, browserName);
      expect(await sign.evaluate((node) => getComputedStyle(node).touchAction)).not.toBe("none");
      await expect(sign).toBeEnabled();
      await sign.scrollIntoViewIfNeeded();
      await capture(kiosk, "signature");
      const [signed] = await Promise.all([
        kiosk.waitForResponse(
          (response) => response.request().method() === "POST" && response.url().endsWith("/response"),
          { timeout: 20_000 },
        ),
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
      await expect(iframe).toHaveAttribute("src", mockFormUrl);
      const mockForm = iframe.contentFrame();
      await expect(mockForm.getByRole("heading", { name: "外部表单演示" })).toBeVisible();
      await fits(kiosk, button(kiosk, "请求返回服务台"));
      const radio = mockForm.getByRole("radio", { name: "上午场" });
      const finishMock = mockForm.getByRole("button", { name: "完成演示" });
      await fits(kiosk, radio);
      await fits(kiosk, finishMock);
      expect(await radio.evaluate(({ ownerDocument: { documentElement } }) => (
        documentElement.scrollWidth === documentElement.clientWidth
      ))).toBe(true);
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
        const errors: Error[] = [];
        kiosk.on("pageerror", (error) => errors.push(error));
        if (orientation === "portrait") {
          await kiosk.clock.pauseAt(Date.now() + 1_000);
          await dropWakeLock();
          await kiosk.clock.fastForward(999);
          expect(await wakeLock()).toMatchObject({ acquired: 2, requests: 2 });
          await kiosk.clock.fastForward(1);
          expect(await wakeLock()).toMatchObject({ acquired: 3, requests: 3 });

          await setHidden(kiosk, true);
          await setHidden(kiosk, false);
          await setWakeLockError("AbortError");
          await dropWakeLock();
          for (const [index, backoff] of [1_000, 2_000, 5_000, 10_000].entries()) {
            await kiosk.clock.fastForward(backoff - 1);
            expect(await wakeLock()).toMatchObject({ acquired: 4, requests: 4 + index });
            await kiosk.clock.fastForward(1);
            expect(await wakeLock()).toMatchObject({ acquired: 4, requests: 5 + index });
          }
          await kiosk.clock.fastForward(30_000);
          expect(await wakeLock()).toMatchObject({ acquired: 4, requests: 8 });

          await setWakeLockError(null);
          await setHidden(kiosk, true);
          await setHidden(kiosk, false);
          expect(await wakeLock()).toMatchObject({ acquired: 5, requests: 9 });
          await setWakeLockError("NotAllowedError");
          await dropWakeLock();
          await kiosk.clock.fastForward(1_000);
          expect(await wakeLock()).toMatchObject({ acquired: 5, requests: 10 });
          await setWakeLockError(null);
          await kiosk.clock.runFor(30_000);
          expect(await wakeLock()).toMatchObject({ acquired: 5, requests: 10 });

          await setHidden(kiosk, true);
          await setHidden(kiosk, false);
          expect(await wakeLock()).toMatchObject({ acquired: 6, requests: 11 });

          // A transient failure on the fresh request after a visibility change still retries.
          await setWakeLockError("AbortError");
          await setHidden(kiosk, true);
          await setHidden(kiosk, false);
          expect(await wakeLock()).toMatchObject({ acquired: 6, requests: 12 });
          await setWakeLockError(null);
          await kiosk.clock.fastForward(999);
          expect(await wakeLock()).toMatchObject({ acquired: 6, requests: 12 });
          await kiosk.clock.fastForward(1);
          expect(await wakeLock()).toMatchObject({ acquired: 7, requests: 13 });

          // Revoke while visible with a retry pending; the unpaired kiosk must not request again.
          await setWakeLockError("AbortError");
          await dropWakeLock();
        }
        await button(staff, "撤销配对").click();
        await staff.getByRole("alertdialog").getByRole("button", { name: "确认", exact: true }).click();
        if (orientation === "portrait") await kiosk.clock.resume();
        await expect(pair).toBeVisible();
        if (orientation === "portrait") {
          const { requests } = await wakeLock();
          await setWakeLockError(null);
          await kiosk.clock.fastForward(30_000);
          await setHidden(kiosk, true);
          await setHidden(kiosk, false);
          await kiosk.clock.fastForward(30_000);
          expect(await wakeLock()).toMatchObject({ acquired: 7, requests });
        } else {
          await expect.poll(wakeLock).toMatchObject({ acquired: 2, released: 2, requests: 2 });
        }
        expect(errors).toEqual([]);
      }
    } finally {
      await staffContext.close();
    }
  });
}
