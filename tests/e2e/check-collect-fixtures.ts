import { spawnSync } from "node:child_process";
import { existsSync, readdirSync, statSync } from "node:fs";
import { homedir } from "node:os";
import { join } from "node:path";
import { fileURLToPath } from "node:url";

const app = fileURLToPath(new URL("../../apps/check-collect/", import.meta.url));
const localPhp = join(homedir(), ".config", "herd-lite", "bin", "php");
const php = process.env.TDS_MEMBER_E2E_PHP ?? (existsSync(localPhp) ? localPhp : "php");

function newestSmoke() {
  const runs = fileURLToPath(new URL("../../runtime-data/dev/", import.meta.url));
  const newest = readdirSync(runs, { withFileTypes: true })
    .filter((entry) => entry.isDirectory() && entry.name.startsWith("smoke."))
    .map(({ name }) => join(runs, name))
    .sort((a, b) => statSync(b).mtimeMs - statSync(a).mtimeMs)[0];
  if (!newest) throw new Error("A disposable Check Collect smoke database is required.");
  return newest;
}

export function fixtureEnvironment(mode: "local" | "testing"): NodeJS.ProcessEnv {
  const envPath = process.env.TDS_MEMBER_E2E_ENV_PATH;
  const database = process.env.TDS_MEMBER_E2E_DATABASE;
  const smoke = database ? null : newestSmoke();
  const storage = envPath ? join(envPath, "storage") : smoke && join(smoke, "check-collect");
  return {
    ...process.env,
    ...(envPath && { TDS_ENV_PATH: envPath }),
    ...(storage && { LARAVEL_STORAGE_PATH: storage }),
    APP_ENV: mode,
    APP_DEBUG: "false",
    DB_CONNECTION: "sqlite",
    DB_DATABASE: database ?? join(smoke!, "check-collect.sqlite"),
  };
}

export function runFixture(args: string[], env: NodeJS.ProcessEnv, reportStdout = false): string {
  const result = spawnSync(php, args, { cwd: app, env, encoding: "utf8" });
  if (result.status !== 0) {
    const command = args.slice(0, 2).join(" ");
    const details = [result.error?.message, result.stderr, reportStdout && result.stdout]
      .filter(Boolean)
      .join("\n");
    throw new Error(
      `${command} failed (exit ${result.status ?? result.signal ?? "unavailable"})\n${details}`,
    );
  }
  return result.stdout;
}
