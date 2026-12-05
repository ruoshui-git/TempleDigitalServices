import { expect, test } from "@playwright/test";
import { checkCollect, serviceDesk } from "./origins";

const languages = [
  { browser: "en-US", ui: "zh-CN", missing: "请填写此字段。", format: "请输入符合要求格式的值。" },
  { browser: "zh-CN", ui: "en", missing: "Fill out this field.", format: "Enter a value in the requested format." },
] as const;

for (const { browser: locale, ui, missing, format } of languages) {
  test.describe(`${locale} browser, ${ui} UI`, () => {
    test.use({ locale });

    for (const [name, origin] of [["Service Desk", serviceDesk], ["Check Collect", checkCollect]]) {
      test(`${name} uses the login page language for native validation`, async ({ page }) => {
        await page.goto(`${origin}/login`);
        expect(await page.evaluate(() => navigator.language)).toBe(locale);
        if (ui === "en") {
          const [updated] = await Promise.all([
            page.waitForResponse((response) =>
              response.url().endsWith("/locale") && response.request().method() === "POST"),
            page.getByTestId("locale-toggle").click(),
          ]);
          expect(updated.status()).toBe(303);
          await page.goto(`${origin}/login`);
        }
        await expect(page.locator("html")).toHaveAttribute("lang", ui);
        const email = page.locator("#email");
        const validation = () => email.evaluate((el: HTMLInputElement) =>
          [el.validity.customError, el.validationMessage],
        );
        const login = page.locator('[data-test="login-button"]');
        await login.click();
        expect(await validation()).toEqual([true, missing]);
        await email.fill("invalid-email");
        expect((await validation())[0]).toBe(false);
        await login.click();
        expect(await validation()).toEqual([true, format]);
        await email.dispatchEvent("change");
        expect((await validation())[0]).toBe(false);
        await email.fill("sample@example.test");
        expect(await validation()).toEqual([false, ""]);
        expect(await email.evaluate((el) =>
          el.dispatchEvent(new MouseEvent("contextmenu", { bubbles: true, cancelable: true })),
        )).toBe(true);
      });
    }

    test("the kiosk pairing form follows the current UI language", async ({ page }) => {
      await page.route("**/kiosk/state", (route) => route.fulfill({ status: 401, json: {} }));
      await page.goto(`${serviceDesk}/kiosk`);
      expect(await page.evaluate(() => navigator.language)).toBe(locale);
      if (ui === "en") await page.getByRole("button", { name: "English" }).click();
      await expect(page.locator("html")).toHaveAttribute("lang", ui);
      const pair = page.getByRole("button", { name: ui === "en" ? "Pair kiosk" : "配对访客屏" });
      const code = page.locator("#pairing-code");
      await pair.click();
      await expect(code).toHaveJSProperty("validationMessage", missing);
      await page.getByRole("button", { name: ui === "en" ? "简体中文" : "English" }).click();
      await expect(code).toHaveJSProperty("validationMessage", ui === "en" ? languages[0].missing : languages[1].missing);
      await code.fill("22222222");
      await expect(code).toHaveJSProperty("validationMessage", "");
    });
  });
}

test("native validation includes bounds and step sizes and respects state-specific copy", async ({ page }) => {
  await page.goto(`${serviceDesk}/login`);
  const cases = [
    { attributes: { type: "number", min: "3" }, value: "2", state: "rangeUnderflow", message: "请输入大于或等于 3 的值。" },
    { attributes: { type: "number", max: "7" }, value: "8", state: "rangeOverflow", message: "请输入小于或等于 7 的值。" },
    { attributes: { type: "number", step: "4" }, value: "3", state: "stepMismatch", message: "请按 4 的步长输入有效值。" },
    { attributes: { minlength: "4" }, value: "ab", state: "tooShort", message: "请至少输入 4 个字符。" },
    { attributes: {}, value: "abc", state: "tooLong", message: "请输入不超过 2 个字符。" },
    { attributes: { type: "number" }, value: "-", state: "badInput", message: "请输入有效值。" },
    { attributes: { pattern: "[0-9]+" }, value: "a", state: "patternMismatch", message: "请按要求的格式填写。" },
    { attributes: { type: "email", pattern: "[0-9]+", "data-validation-typemismatch": "validation.phone" },
      value: "a", state: "typeMismatch", message: "请输入至少包含 7 位数字且不超过 25 个字符的电话号码。" },
  ] as const;

  for (const { attributes, value, state, message } of cases) {
    await page.evaluate((attrs) => {
      const input = document.createElement("input");
      input.id = "validation-fixture";
      for (const [name, value] of Object.entries(attrs)) input.setAttribute(name, value);
      document.querySelector("main")!.prepend(input);
    }, attributes);
    const control = page.locator("#validation-fixture");
    await control.pressSequentially(value);
    if (state === "tooLong") {
      await control.evaluate((el: HTMLInputElement) => { el.maxLength = 2; });
    }
    expect(await control.evaluate((el: HTMLInputElement, key) => {
      const failed = el.validity[key];
      return [failed, el.reportValidity(), el.validationMessage];
    }, state)).toEqual([true, false, message]);
    await control.evaluate((el) => el.remove());
  }
});

test("revalidates changing constraints and clears only its own messages", async ({ page }) => {
  await page.goto(`${serviceDesk}/login`);
  const email = page.locator("#email");
  const validation = () => email.evaluate((input: HTMLInputElement) =>
    [input.validity.customError, input.validationMessage],
  );
  const reportInvalid = () => email.evaluate((input: HTMLInputElement) => input.reportValidity());

  expect(await reportInvalid()).toBe(false);
  expect(await validation()).toEqual([true, "请填写此字段。"]);
  await email.evaluate((input: HTMLInputElement) => input.form!.reset());
  expect((await validation())[0]).toBe(false);

  expect(await reportInvalid()).toBe(false);
  await email.evaluate((input: HTMLInputElement) => {
    input.setCustomValidity("Fixture error");
    input.required = false;
    input.form!.reset();
    input.dispatchEvent(new Event("input", { bubbles: true }));
  });
  expect(await validation()).toEqual([true, "Fixture error"]);

  // Click in the same task as the constraint patch, before the observer can run.
  expect(await email.evaluate((input: HTMLInputElement) => {
    input.setCustomValidity("");
    input.required = true;
    input.reportValidity();
    const form = input.form!;
    const password = form.querySelector<HTMLInputElement>("#password")!;
    password.value = "Fixture password";
    let submits = 0;
    form.addEventListener("submit", (event) => {
      event.preventDefault();
      event.stopImmediatePropagation();
      submits++;
    }, { capture: true, once: true });
    input.required = false;
    form.querySelector<HTMLButtonElement>('[data-test="login-button"]')!.click();
    return submits;
  })).toBe(1);
});
