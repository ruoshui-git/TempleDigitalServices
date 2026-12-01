import { randomBytes } from "node:crypto";
import { defineConfig } from "@playwright/test";
import { serviceDesk } from "./origins";

process.env.TDS_DEMO_PASSWORD ??= randomBytes(24).toString("base64url");

export default defineConfig({
  testDir: ".",
  fullyParallel: false,
  workers: 1,
  outputDir: "../../artifacts/smoke-c/playwright",
  use: {
    browserName: "chromium",
    ignoreHTTPSErrors: true,
  },
  webServer: {
    command: "../../tools/dev/dev.sh --smoke",
    url: `${serviceDesk}/up`,
    ignoreHTTPSErrors: true,
    timeout: 60_000,
    reuseExistingServer: false,
    gracefulShutdown: { signal: "SIGTERM", timeout: 10_000 },
    stdout: "pipe",
    stderr: "pipe",
  },
});
