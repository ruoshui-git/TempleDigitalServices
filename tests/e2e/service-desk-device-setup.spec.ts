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
  await expect(page.getByText(/仅在专用访客屏设备上安装站点证书.*退役时移除证书.*测试结束后立即移除描述文件/)).toBeVisible();
  await expect(page.getByText("以下步骤尚未在 Android 实体设备上验证。")).toBeVisible();
  const iosSteps = page.locator("section").filter({ has: page.getByRole("heading", { name: /iPhone/ }) }).getByRole("listitem");
  await expect(iosSteps).toHaveText([
    /打开设备设置链接.*下载站点证书/,
    /「安装」前.*只包含一张证书.*更多详细信息.*SHA-256 指纹.*取消.*删除已下载的描述文件/,
    /两项检查均通过后.*「安装」.*通用 → 关于本机 → 证书信任设置.*完全信任/,
    /添加到主屏幕/,
    /引导式访问/,
  ]);
  const androidSteps = page.locator("section").filter({ has: page.getByRole("heading", { name: "Android", exact: true }) }).getByRole("listitem");
  await expect(androidSteps).toHaveText([
    /受信任的电脑.*下载 site-ca\.crt.*Get-FileHash -Algorithm SHA256.*USB/,
    /安装为 CA 证书.*受信任的凭据 → 用户.*SHA-256 指纹.*移除证书/,
    /应用固定/,
  ]);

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
  await expect(page.getByText(/only on dedicated visitor kiosks.*retired.*Remove the profile immediately after that test/)).toBeVisible();
  await expect(page.getByText("These steps have yet to be verified on an Android device.")).toBeVisible();
  await expect(iosSteps).toHaveText([
    /Open the setup link.*download the site certificate/,
    /Before tapping Install.*a single certificate is the only payload.*More Details.*SHA-256 fingerprint.*Cancel.*delete the downloaded profile/,
    /Only after both checks pass, tap Install.*General → About → Certificate Trust Settings.*full trust/,
    /Add to Home Screen/,
    /Guided Access/,
  ]);
  await expect(androidSteps).toHaveText([
    /trusted computer.*download site-ca\.crt.*Get-FileHash -Algorithm SHA256.*USB/,
    /install the verified file as a CA certificate.*Trusted credentials → User.*SHA-256 fingerprint.*remove the certificate/,
    /app pinning/,
  ]);
  if (unconfigured) await expect(page.getByText(/Device setup is not configured on this host/)).toBeVisible();
  await capture("en");
  await page.getByRole("link", { name: "Back to employee console", exact: true }).click();
  await expect(page).toHaveURL(`${serviceDesk}/console`);
});
