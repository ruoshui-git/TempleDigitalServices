import { mkdir } from "node:fs/promises";
import { join } from "node:path";
import { setTimeout as delay } from "node:timers/promises";
import { expect, test } from "@playwright/test";
import { serviceDesk } from "./origins";

// Chromium verifies the worker script outside the context's TLS override.
// The isolated smoke runtime creates a disposable local CA for each run.
test.use({ launchOptions: { args: ["--ignore-certificate-errors"] } });

test("installs an isolated offline fallback and recovers after the host returns", async ({ context, page }) => {
  await page.goto(`${serviceDesk}/up`);
  await page.evaluate(async () => {
    await caches.open("tds-kiosk-offline-v0");
    await caches.open("unrelated-test-cache");
  });
  const response = await page.goto(`${serviceDesk}/kiosk`);
  expect(response?.headers()["content-security-policy"]).toContain("worker-src 'self'; manifest-src 'self';");
  const manifest = await context.request.get(`${serviceDesk}/manifest.webmanifest`);
  expect(manifest.headers()["content-type"]).toMatch(/^application\/manifest\+json\b/);
  expect(manifest.headers()["set-cookie"]).toBeUndefined();
  const metadata = await manifest.json();
  expect(metadata).toMatchObject({ name: "服务台", lang: "zh-CN", start_url: "/kiosk", scope: "/kiosk", display: "standalone" });
  expect(metadata.icons).toHaveLength(3);
  for (const icon of metadata.icons) {
    const image = await context.request.get(`${serviceDesk}${icon.src}`);
    expect(image.ok()).toBe(true);
    expect(image.headers()["set-cookie"]).toBeUndefined();
    expect(image.headers()["content-type"]).toContain("image/png");
  }
  for (const [path, type] of [["kiosk-sw.js", "javascript"], ["kiosk-offline.html", "text/html"]]) {
    const asset = await context.request.get(`${serviceDesk}/${path}`);
    expect(asset.ok()).toBe(true);
    expect(asset.headers()["set-cookie"]).toBeUndefined();
    expect(asset.headers()["content-type"]).toContain(type);
  }
  await expect.poll(() => page.evaluate(() => navigator.serviceWorker.controller?.scriptURL))
    .toBe(`${serviceDesk}/kiosk-sw.js`);
  expect(await page.evaluate(async () => (await navigator.serviceWorker.ready).scope)).toBe(`${serviceDesk}/kiosk`);

  const pairing = page.getByLabel("配对码");
  await expect(pairing).toBeVisible();
  await expect.poll(() => page.evaluate(async () => (await fetch("/kiosk/state")).status)).toBe(401);
  const cacheContents = () => page.evaluate(async () => {
    const names = await caches.keys();
    return Promise.all(names.sort().map(async (name) => ({
      name,
      urls: (await (await caches.open(name)).keys()).map((request) => new URL(request.url).pathname),
    })));
  });
  const cache = [
    { name: expect.stringMatching(/^tds-kiosk-offline-v[1-9]\d*$/), urls: ["/kiosk-offline.html"] },
    { name: "unrelated-test-cache", urls: [] },
  ];
  expect(await cacheContents()).toEqual(cache);

  let healthStatus = 204;
  let healthProbes = 0;
  let slowProbes = 0;
  let probesInFlight = 0;
  let peakProbesInFlight = 0;
  await context.route(`${serviceDesk}/up`, async (route) => {
    probesInFlight++;
    peakProbesInFlight = Math.max(peakProbesInFlight, probesInFlight);
    try {
      if (healthStatus === 200) {
        slowProbes++;
        await delay(4_000);
        await route.fulfill({ status: 200 });
        return;
      }
      await route.fulfill({ status: healthStatus });
      healthProbes++;
    } finally {
      probesInFlight--;
    }
  });
  await context.setOffline(true);
  try {
    const offline = await page.reload();
    expect(offline?.fromServiceWorker()).toBe(true);
    await expect(page.getByRole("heading", { name: "正在连接服务台…" })).toBeVisible();
    await expect(page.getByText("Connecting to Service Desk…")).toBeVisible();
    expect(await page.evaluate(() => fetch("/kiosk/state").then(() => "response", () => "network error")))
      .toBe("network error");
    const evidence = process.env.TDS_KIOSK_EVIDENCE;
    if (evidence) {
      await mkdir(evidence, { recursive: true });
      await page.screenshot({ path: join(evidence, "kiosk-offline.png") });
    }
  } finally {
    await context.setOffline(false);
  }

  await expect.poll(() => healthProbes).toBeGreaterThan(0);
  await expect(page.getByRole("heading", { name: "正在连接服务台…" })).toBeVisible();
  healthStatus = 200;
  await expect(pairing).toBeVisible({ timeout: 12_000 });
  await expect(page).toHaveURL(`${serviceDesk}/kiosk`);
  // A gateway error on the first /kiosk load may show the offline page again, so count overlap, not successes.
  expect(slowProbes).toBeGreaterThan(0);
  expect(peakProbesInFlight).toBe(1);
  expect(await cacheContents()).toEqual(cache);
});

test("uses the offline page for gateway failures and preserves other HTTP responses", async ({ context, page }) => {
  await page.goto(`${serviceDesk}/kiosk`);
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true);
  let healthy = false;
  await context.route(`${serviceDesk}/up`, (route) => healthy ? route.continue() : route.fulfill({ status: 503 }));
  for (const status of [502, 503, 504, 500, 404]) {
    const url = `${serviceDesk}/kiosk?probe=${status}`;
    let workerFetched = false;
    await context.route(url, async (route) => {
      workerFetched = route.request().serviceWorker() !== null;
      await route.fulfill({ status, contentType: "text/plain", body: "Network response" });
    });
    const navigation = await page.goto(url);
    expect(workerFetched).toBe(true);
    if ([502, 503, 504].includes(status)) {
      await expect(page.getByText("Connecting to Service Desk…")).toBeVisible();
    } else {
      expect(navigation?.status()).toBe(status);
      await expect(page.getByText("Network response")).toBeVisible();
    }
  }
  await page.goto(`${serviceDesk}/kiosk?probe=504`);
  await expect(page.getByText("Connecting to Service Desk…")).toBeVisible();
  healthy = true;
  await expect(page).toHaveURL(`${serviceDesk}/kiosk`);
  await expect(page.getByLabel("配对码")).toBeVisible();
  expect(await page.evaluate(async () => {
    const names = await caches.keys();
    const cached = await Promise.all(names.map(async (name) => (await (await caches.open(name)).keys()).map((request) => request.url)));
    return cached.flat();
  })).toEqual([`${serviceDesk}/kiosk-offline.html`]);
});

test("aborts a hanging health probe and waits two seconds before starting another", async ({ page }) => {
  await page.route(`${serviceDesk}/up`, () => {
    // Leave the request pending until the page aborts it.
  });
  // Record probe starts and aborts in the page on its controlled clock.
  await page.addInitScript(() => {
    const record = { starts: [] as number[], aborts: [] as number[], inFlight: 0, peak: 0 };
    Object.assign(window, { probeTest: record });
    const original = window.fetch.bind(window);
    window.fetch = (input, init) => {
      const url = typeof input === "string" ? input : input instanceof URL ? input.href : input.url;
      if (!new URL(url, location.href).pathname.endsWith("/up")) return original(input, init);
      record.starts.push(Date.now());
      record.inFlight++;
      record.peak = Math.max(record.peak, record.inFlight);
      init?.signal?.addEventListener("abort", () => record.aborts.push(Date.now()), { once: true });
      return original(input, init).finally(() => { record.inFlight--; });
    };
  });
  const probes = () => page.evaluate(() => (window as Window & {
    probeTest: { starts: number[]; aborts: number[]; inFlight: number; peak: number };
  }).probeTest);

  const now = Date.now();
  await page.clock.install({ time: now });
  await page.clock.pauseAt(now + 1_000);
  await page.goto(`${serviceDesk}/kiosk-offline.html`);
  await expect.poll(async () => (await probes()).starts.length).toBe(1);

  // Let the aborted request settle before the clock reaches the next probe.
  await page.clock.runFor(10_000);
  await expect.poll(async () => (await probes()).inFlight).toBe(0);
  await page.clock.runFor(2_000);
  await expect.poll(async () => (await probes()).starts.length).toBe(2);
  const { starts, aborts, peak } = await probes();
  expect(aborts).toHaveLength(1);
  expect(aborts[0] - starts[0]).toBe(10_000);
  expect(starts[1] - aborts[0]).toBe(2_000);
  expect(peak).toBe(1);
});
