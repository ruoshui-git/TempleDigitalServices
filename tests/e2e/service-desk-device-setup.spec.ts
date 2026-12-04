import { mkdir } from "node:fs/promises";
import { join } from "node:path";
import { expect, test } from "@playwright/test";
import { serviceDesk } from "./origins";

test("shows device setup details and instructions in both languages", async ({ page }) => {
  await page.goto(`${serviceDesk}/login`);
  await page.locator("#email").fill("employee@sd.example.test");
  await page.locator("#password").fill(process.env.TDS_DEMO_PASSWORD ?? "");
  await page.locator('[data-test="login-button"]').click();
  await expect(page).toHaveURL(`${serviceDesk}/dashboard`);
  await page.getByRole("link", { name: "添加设备", exact: true }).click();
  await expect(page).toHaveURL(`${serviceDesk}/console/devices`);
  await expect(page.getByRole("heading", { name: "添加设备" })).toBeVisible();
  await expect(page.getByRole("link", { name: `${serviceDesk}/kiosk` })).toBeVisible();
  for (const name of ["iPhone 和 iPad", "Android", "Linux 访客屏"]) {
    await expect(page.getByRole("heading", { name, exact: true })).toBeVisible();
  }

  const notice = page.getByText(/此主机尚未配置设备设置/);
  const qr = page.getByRole("img", { name: "设备设置链接二维码" });
  let unconfigured = process.env.TDS_TEST_DEVICE_SETUP === "unconfigured";
  if (process.env.TDS_WINDOWS_SMOKE_PORT_BASE && !process.env.TDS_TEST_DEVICE_SETUP) {
    // The external Windows acceptance runtime may or may not have a site CA.
    await expect(notice.or(qr).first()).toBeVisible();
    unconfigured = await notice.isVisible();
  }
  if (unconfigured) {
    await expect(notice).toBeVisible();
    if (process.env.TDS_TEST_DEVICE_SETUP === "unconfigured") await expect(qr).toHaveCount(0);
  } else {
    await expect(notice).toHaveCount(0);
    await expect(qr.locator("path").last()).toHaveAttribute("d", /\S+/);
    await expect(page.getByText(/^(?:[0-9A-F]{2} ){31}[0-9A-F]{2}$/)).toBeVisible();
    if (!process.env.TDS_WINDOWS_SMOKE_PORT_BASE) {
      const fixture = "http://setup.example.test/device-setup/";
      await expect(page.getByRole("link", { name: fixture })).toHaveAttribute("href", fixture);
      await expect(page.getByText(Array(32).fill("AB").join(" "))).toBeVisible();
    }
  }

  const evidence = process.env.TDS_KIOSK_EVIDENCE;
  async function capture(locale: string) {
    if (!evidence) return;
    await mkdir(evidence, { recursive: true });
    const state = unconfigured ? "unconfigured" : "configured";
    await page.screenshot({ path: join(evidence, `devices-${state}-${locale}.png`), fullPage: true });
  }
  await capture("zh-CN");
  const localeToggle = page.getByTestId("locale-toggle");
  await localeToggle.click();
  await expect(localeToggle).toBeEnabled();
  await expect(page.getByRole("heading", { name: "Add a device" })).toBeVisible();
  if (unconfigured) await expect(page.getByText(/Device setup is not configured on this host/)).toBeVisible();
  await capture("en");
  await page.getByRole("link", { name: "Back to employee console", exact: true }).click();
  await expect(page).toHaveURL(`${serviceDesk}/console`);
});
