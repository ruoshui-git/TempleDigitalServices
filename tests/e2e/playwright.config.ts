import { randomBytes } from "node:crypto";
import { defineConfig } from "@playwright/test";
import { checkCollect } from "./origins";

process.env.TDS_DEMO_PASSWORD ??= randomBytes(24).toString("base64url");

export default defineConfig({
  testDir: ".",
  fullyParallel: false,
  workers: 1,
  projects: [
    { name: "demo", testMatch: "**/m4a-*.spec.ts" },
    { name: "regression", testIgnore: "**/m4a-*.spec.ts", dependencies: ["demo"] },
  ],
  outputDir: process.env.TDS_SMOKE_ARTIFACTS
    ? `${process.env.TDS_SMOKE_ARTIFACTS}/playwright`
    : "../../artifacts/smoke-c/playwright",
  use: {
    browserName: "chromium",
    ignoreHTTPSErrors: true,
  },
  webServer: process.env.TDS_WINDOWS_SMOKE_PORT_BASE
    ? undefined
    : {
        command: "../../tools/dev/dev.sh --smoke",
        url: `${checkCollect}/up`,
        ignoreHTTPSErrors: true,
        // The launcher seeds and health-checks both apps in sequence.
        timeout: 250_000,
        reuseExistingServer: false,
        gracefulShutdown: { signal: "SIGTERM", timeout: 10_000 },
        stdout: "pipe",
        stderr: "pipe",
      },
});
