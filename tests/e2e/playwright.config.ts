import { randomBytes } from "node:crypto";
import { defineConfig, devices } from "@playwright/test";
import { checkCollect } from "./origins";

process.env.TDS_DEMO_PASSWORD ??= randomBytes(24).toString("base64url");
const touchSpecs = "**/service-desk-kiosk-touch.spec.ts";
const offlineSpecs = "**/service-desk-kiosk-offline.spec.ts";
const android = devices["Pixel 7"];
const androidTablet = { width: 800, height: 1024 };
const iPhone = { width: 360, height: 640 };
const iPad = { width: 768, height: 1024 };
const unconfigured = process.env.TDS_TEST_DEVICE_SETUP === "unconfigured";

export default defineConfig({
  testDir: ".",
  fullyParallel: false,
  workers: 1,
  projects: [
    { name: "demo", testMatch: "**/m4a-*.spec.ts" },
    { name: "regression", testIgnore: ["**/m4a-*.spec.ts", touchSpecs, offlineSpecs], dependencies: ["demo"] },
    {
      name: "iphone-webkit",
      testMatch: touchSpecs,
      use: { ...devices["iPhone 13"], browserName: "webkit", viewport: iPhone, screen: iPhone },
    },
    {
      name: "ipad-webkit",
      testMatch: touchSpecs,
      use: { ...devices["iPad (gen 7)"], browserName: "webkit", viewport: iPad, screen: iPad },
    },
    {
      name: "android-tablet-chromium",
      testMatch: touchSpecs,
      use: {
        ...android,
        browserName: "chromium",
        viewport: androidTablet,
        screen: androidTablet,
        userAgent: android.userAgent.replace(/; Pixel 7\b| Mobile(?= Safari)/g, ""),
      },
    },
    { name: "kiosk-offline-chromium", testMatch: offlineSpecs },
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
          TDS_DEVICE_SETUP_URL: unconfigured ? "" : "http://setup.example.test/device-setup/",
          TDS_SITE_CA_SHA256: unconfigured ? "" : "ab".repeat(32),
        },
        // The launcher seeds and health-checks both apps in sequence.
        timeout: 250_000,
        reuseExistingServer: false,
        gracefulShutdown: { signal: "SIGTERM", timeout: 10_000 },
        stdout: "pipe",
        stderr: "pipe",
      },
});
