import { randomBytes } from "node:crypto";
import { defineConfig, devices } from "@playwright/test";
import { checkCollect } from "./origins";

process.env.TDS_DEMO_PASSWORD ??= randomBytes(24).toString("base64url");
const touchSpecs = "**/service-desk-kiosk-touch.spec.ts";

export default defineConfig({
  testDir: ".",
  fullyParallel: false,
  workers: 1,
  projects: [
    { name: "demo", testMatch: "**/m4a-*.spec.ts" },
    { name: "regression", testIgnore: ["**/m4a-*.spec.ts", touchSpecs], dependencies: ["demo"] },
    { name: "iphone-webkit", testMatch: touchSpecs, use: { ...devices["iPhone 13"], browserName: "webkit", viewport: { width: 360, height: 640 } } },
    { name: "ipad-webkit", testMatch: touchSpecs, use: { ...devices["iPad (gen 7)"], browserName: "webkit" } },
    { name: "android-chromium", testMatch: touchSpecs, use: { ...devices["Pixel 7"] } },
  ],
  outputDir: process.env.TDS_SMOKE_ARTIFACTS
    ? `${process.env.TDS_SMOKE_ARTIFACTS}/playwright`
    : "../../artifacts/smoke-c/playwright",
  use: {
    browserName: "chromium",
    ignoreHTTPSErrors: true,
  },
  webServer: process.env.TDS_WINDOWS_SMOKE_PORT_BASE || process.env.TDS_TEST_SERVICE_DESK_ORIGIN
    ? undefined
    : {
        command: "../../tools/dev/dev.sh --smoke",
        url: `${checkCollect}/up`,
        ignoreHTTPSErrors: true,
        env: {
          TDS_DEVICE_SETUP_URL: "http://setup.example.test/device-setup/",
          TDS_SITE_CA_SHA256: "ab".repeat(32),
        },
        // The launcher seeds and health-checks both apps in sequence.
        timeout: 250_000,
        reuseExistingServer: false,
        gracefulShutdown: { signal: "SIGTERM", timeout: 10_000 },
        stdout: "pipe",
        stderr: "pipe",
      },
});
