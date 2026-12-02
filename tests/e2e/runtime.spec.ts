import { expect, test, type Page } from "@playwright/test";
import { mkdir } from "node:fs/promises";
import { request as httpRequest } from "node:http";
import { sep } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";
import { checkCollect, memberHttp, serviceDesk } from "./origins";

const smokeEvidence = process.env.TDS_SMOKE_ARTIFACTS
  ? pathToFileURL(process.env.TDS_SMOKE_ARTIFACTS + sep)
  : new URL("../../artifacts/smoke-c/", import.meta.url);

async function postWithInertia(
  page: Page,
  origin: string,
  path: string,
  submit: () => Promise<void>,
) {
  const [response] = await Promise.all([
    page.waitForResponse(
      (res) => res.url() === `${origin}${path}` && res.request().method() === "POST",
    ),
    submit(),
  ]);

  expect([302, 303]).toContain(response.status());
  const headers = await response.request().allHeaders();
  expect(headers["x-inertia"]).toBe("true");
  expect(Boolean(headers["x-csrf-token"])).toBe(true);
  expect(Boolean(headers["x-xsrf-token"])).toBe(false);

  return { response, token: headers["x-csrf-token"] };
}

async function logIn(page: Page, origin: string, email: string, password: string, appName: string) {
  const login = await page.goto(`${origin}/login`);
  expect(login?.ok()).toBe(true);
  await expect(page.locator("html")).toHaveAttribute("lang", "zh-CN");
  const csp = login?.headers()["content-security-policy"];
  const nonce = csp?.match(/'nonce-([^']+)'/)?.[1];
  expect(Boolean(nonce)).toBe(true);
  expect(csp).toContain("worker-src 'self' blob:");
  const scriptSrc = csp?.split(";").find((directive) => directive.trim().startsWith("script-src "));
  expect(scriptSrc).toContain("'nonce-");
  expect(scriptSrc).not.toContain("'unsafe-inline'");
  const script = page.locator('script[type="module"][src*="/build/"]').first();
  expect(await script.evaluate((element: HTMLScriptElement) => Boolean(element.nonce))).toBe(true);
  expect(
    await script.evaluate(
      (element: HTMLScriptElement, expected) => element.nonce === expected,
      nonce,
    ),
  ).toBe(true);

  await expect(page.locator("#email")).toBeVisible();
  await page.screenshot({ path: fileURLToPath(new URL(`${appName}-login.png`, smokeEvidence)) });
  await page.locator("#email").fill(email);
  await page.locator("#password").fill(password);
  const { token } = await postWithInertia(page, origin, "/login", () =>
    page.locator('[data-test="login-button"]').click(),
  );
  await expect(page).toHaveURL(`${origin}/dashboard`);

  return token;
}

async function confirmPassword(page: Page, origin: string, password: string) {
  // Another request with the same session can overlap the challenge, as the
  // console polls do when an employee leaves the dashboard for Settings.
  const [background, challenge] = await Promise.all([
    page.request.get(`${origin}/dashboard`),
    page.goto(`${origin}/settings/security`),
  ]);
  expect(background.ok()).toBe(true);
  expect(challenge?.ok()).toBe(true);
  await expect(page).toHaveURL(`${origin}/user/confirm-password`);
  await page.locator("#password").fill(password);
  const { response } = await postWithInertia(page, origin, "/user/confirm-password", () =>
    page.locator('[data-test="confirm-password-button"]').click(),
  );
  expect(await response.headerValue("location")).toBe(`${origin}/settings/security`);
  await expect(page).toHaveURL(`${origin}/settings/security`);
  const confirmed = await page.request.get(`${origin}/settings/security`, { maxRedirects: 0 });
  expect(confirmed.status()).toBe(200);
}

test("isolates staff sessions and CSRF on a shared browser under enforced CSP", async ({
  context,
  page: sd,
}) => {
  const cc = await context.newPage();
  const password = process.env.TDS_DEMO_PASSWORD;
  if (!password) throw new Error("Missing smoke-test password");

  const failures: string[] = [];
  for (const page of [sd, cc]) {
    page.on("response", (response) => {
      if (response.status() === 419) {
        failures.push(new URL(response.url()).pathname);
      }
    });
    page.on("console", (message) => {
      if (message.type() === "error" && /content security policy/i.test(message.text())) {
        failures.push("CSP violation");
      }
    });
  }

  await expect
    .poll(async () => (await context.request.get(`${checkCollect}/up`)).status())
    .toBe(200);
  await mkdir(smokeEvidence, { recursive: true });
  const sdToken = await logIn(
    sd,
    serviceDesk,
    "employee@sd.example.test",
    password,
    "service-desk",
  );
  const ccToken = await logIn(
    cc,
    checkCollect,
    "collector@cc.example.test",
    process.env.TDS_CC_DEMO_PASSWORD ?? password,
    "check-collect",
  );
  expect(sdToken !== ccToken).toBe(true);

  for (const [page, origin] of [
    [sd, serviceDesk],
    [cc, checkCollect],
  ] as const) {
    const toggle = page.getByTestId("locale-toggle");
    await expect(toggle.locator('[lang="en"]')).toHaveText("English");
    await postWithInertia(page, origin, "/locale", () => toggle.click());
    await expect(page.locator("html")).toHaveAttribute("lang", "en");
    await expect(toggle.locator('[lang="zh-CN"]')).toHaveText("简体中文");
    await expect(page).toHaveURL(`${origin}/dashboard`);
  }
  await Promise.all([
    confirmPassword(sd, serviceDesk, password),
    confirmPassword(cc, checkCollect, process.env.TDS_CC_DEMO_PASSWORD ?? password),
  ]);

  const cookies = await context.cookies([serviceDesk, checkCollect]);
  const names = cookies.map(({ name }) => name);
  expect(names).toContain("__Host-tds_sd");
  expect(names).toContain("__Host-tds_cc");
  expect(names).not.toContain("XSRF-TOKEN");
  for (const name of ["__Host-tds_sd", "__Host-tds_cc"]) {
    const cookie = cookies.find((entry) => entry.name === name);
    expect(cookie?.secure).toBe(true);
    expect(cookie?.httpOnly).toBe(true);
    expect(cookie?.sameSite).toBe("Lax");
    expect(cookie?.domain).toBe("127.0.0.1");
    expect(cookie?.path).toBe("/");
  }

  for (const [page, origin] of [
    [sd, serviceDesk],
    [cc, checkCollect],
  ] as const) {
    await page.goto(`${origin}/dashboard`);
    await expect(page.locator("html")).toHaveAttribute("lang", "en");
    const result = await page.evaluate(() => {
      const script = new Blob(['self.postMessage("worker ready")'], { type: "text/javascript" });
      const url = URL.createObjectURL(script);
      return new Promise((resolve) => {
        const worker = new Worker(url);
        const finish = (value: string) => {
          clearTimeout(timeout);
          worker.terminate();
          URL.revokeObjectURL(url);
          resolve(value);
        };
        const timeout = setTimeout(() => finish("timeout"), 2_000);
        worker.onmessage = (event) => finish(event.data);
        worker.onerror = () => finish("error");
      });
    });
    expect(result).toBe("worker ready");
  }
  expect(failures).toEqual([]);

  await sd.screenshot({ path: fileURLToPath(new URL("service-desk.png", smokeEvidence)) });
  await cc.screenshot({ path: fileURLToPath(new URL("check-collect.png", smokeEvidence)) });
});

test("limits the Check Collect HTTP listener to member pages and built assets", async ({
  request,
}) => {
  const member = await request.get(`${memberHttp}/s/`, { maxRedirects: 0 });
  expect(member.status()).toBe(200);
  expect(member.headers()["content-type"]).toContain("text/html");
  expect(Boolean(member.headers()["set-cookie"]?.includes("__Host-tds_cc"))).toBe(false);
  const stylesheet = (await member.text()).match(/href="([^"]+\.css)"/)?.[1];
  expect(Boolean(stylesheet)).toBe(true);
  const cssUrl = new URL(stylesheet ?? "", memberHttp);
  expect(cssUrl.origin).toBe(memberHttp);
  expect((await request.get(cssUrl.href, { maxRedirects: 0 })).status()).toBe(200);

  for (const path of ["/login", "/dashboard", "/up", "/admin/diagnostics"]) {
    const redirect = await request.get(`${memberHttp}${path}`, { maxRedirects: 0 });
    expect(redirect.status()).toBe(308);
    expect(redirect.headers()["location"]).toBe(`${checkCollect}${path}`);
    expect(Boolean(redirect.headers()["set-cookie"])).toBe(false);
  }
  const mutation = await request.post(`${memberHttp}/login`, { maxRedirects: 0 });
  expect(mutation.status()).toBe(404);
  expect(mutation.headers()["set-cookie"]).toBeUndefined();

  const login = await request.get(`${checkCollect}/login`);
  const assetSource = (await login.text()).match(/<script[^>]+src="([^"]+\.js)"/)?.[1];
  const assetPath = new URL(assetSource ?? "", checkCollect).pathname;
  expect(assetPath.startsWith("/build/")).toBe(true);
  const asset = await request.get(`${memberHttp}${assetPath}`, { maxRedirects: 0 });
  expect(asset.status()).toBe(200);
  expect(asset.headers()["content-type"]).toMatch(/javascript/);
});

test("never serves staff content for path variants on the Check Collect HTTP listener", async () => {
  for (const path of ["/s/../login", "/S/", "/s%2F..%2Flogin", "/%73/", "/s/./", "/s//", "//login"]) {
    await test.step(path, async () => {
      // Preserve the exact request target. A WHATWG URL normalizes dot segments.
      const response = await new Promise<{
        status: number | undefined;
        location: string | undefined;
        cookies: string[] | undefined;
        body: string;
      }>((resolve, reject) => {
        const request = httpRequest(memberHttp, { path }, async (message) => {
          try {
            message.setEncoding("utf8");
            let body = "";
            for await (const chunk of message) body += chunk;
            resolve({
              status: message.statusCode,
              location: message.headers.location,
              cookies: message.headers["set-cookie"],
              body,
            });
          } catch (error) {
            reject(error);
          }
        });
        request.on("error", reject);
        request.end();
      });

      expect(response.cookies).toBeUndefined();
      if (response.status === 200) {
        expect(response.body).toContain('data-tds-audience="member-mobile"');
      } else {
        expect([308, 404]).toContain(response.status);
        if (response.status === 308) {
          expect(new URL(response.location ?? "").origin).toBe(checkCollect);
        }
      }
      if (path.endsWith("login")) {
        expect([308, 404]).toContain(response.status);
      }
    });
  }
});
