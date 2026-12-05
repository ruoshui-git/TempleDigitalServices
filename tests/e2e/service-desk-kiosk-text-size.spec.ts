import { expect, test, type Page } from "@playwright/test";
import type { KioskActive, Screen } from "../../docs/project/contracts/contracts";
import { mockForm, serviceDesk } from "./origins";

const id = "0".repeat(26);
const presented_at = "2026-01-01T00:00:00Z";
const label = { zh: "演示表单", en: "Sample form" };

async function fits(page: Page) {
  expect(await page.evaluate(() => {
    const { scrollWidth, clientWidth, scrollHeight, clientHeight } = document.documentElement;
    const main = document.querySelector("main")!;
    return [scrollWidth - clientWidth, scrollHeight - clientHeight, main.scrollWidth - main.clientWidth];
  })).toEqual([0, 0, 0]);
  for (const name of ["Smaller text", "Larger text"]) {
    const box = await page.getByRole("button", { name }).boundingBox();
    const main = await page.locator("main").boundingBox();
    expect(box).not.toBeNull();
    expect(main).not.toBeNull();
    expect(box!.width).toBeGreaterThanOrEqual(44);
    expect(box!.height).toBeGreaterThanOrEqual(44);
    expect(box!.y + box!.height).toBeLessThanOrEqual(main!.y);
  }
}

async function menuAllowed(page: Page, selector: string) {
  return page.locator(selector).evaluate((target) =>
    target.dispatchEvent(new MouseEvent("contextmenu", { bubbles: true, cancelable: true })),
  );
}

test("text steps fit the kiosk, stay anchored and reset at pairing, generation change and reload", async ({ page }) => {
  test.setTimeout(60_000);
  let paired = false;
  let state: KioskActive = {
    generation: 1,
    revision: 1,
    screen: { screen_id: id, type: "welcome", origin: "manual", payload: {}, presented_at },
    draft_seq: 0,
    answered: false,
  };
  const headers = () => ({ ETag: `W/"${id}.${state.generation}.${state.revision}"` });
  function present(screen: Screen) {
    state = { ...state, revision: state.revision + 1, screen };
  }
  await page.route("**/kiosk/state", (route) => paired
    ? route.fulfill({ headers: headers(), json: state })
    : route.fulfill({ status: 401, json: {} }));
  await page.route("**/kiosk/pair", (route) => {
    paired = true;
    return route.fulfill({ headers: headers(), json: state });
  });
  await page.route("**/external-launch", (route) => {
    if (state.screen.type !== "external_app") throw new Error("Unexpected launch");
    present({ ...state.screen, payload: { ...state.screen.payload, phase: "return_pending" } });
    return route.fulfill({ json: { result: "launch", mode: "iframe", url: mockForm, state } });
  });

  await page.goto(`${serviceDesk}/kiosk`);
  await page.getByRole("button", { name: "English" }).click();
  const larger = page.getByRole("button", { name: "Larger text" });
  const smaller = page.getByRole("button", { name: "Smaller text" });
  const size = page.getByTestId("kiosk-text-size");
  const viewports = [
    { width: 360, height: 640 },
    { width: 640, height: 360 },
    { width: 768, height: 1024 },
    { width: 1366, height: 1024 },
  ];
  const pairing = page.getByRole("button", { name: "Pair kiosk" });
  await expect(pairing).toBeVisible();
  await expect(size).toHaveAttribute("aria-live", "polite");
  await expect(smaller).toBeDisabled();
  const initial = parseFloat(await page.locator("main h1").evaluate((el) => getComputedStyle(el).fontSize));
  for (const sizeValue of [100, 115, 130, 150]) {
    if (sizeValue > 100) await larger.click();
    await expect(size).toHaveText(`Text size ${sizeValue}%`);
    const fontSize = parseFloat(await page.locator("main h1").evaluate((el) => getComputedStyle(el).fontSize));
    expect(fontSize).toBeCloseTo(initial * sizeValue / 100);
    for (const viewport of viewports) {
      await page.setViewportSize(viewport);
      await fits(page);
    }
  }
  await expect(larger).toBeDisabled();
  for (const expected of [130, 115, 100]) {
    await smaller.click();
    await expect(size).toHaveText(`Text size ${expected}%`);
  }
  await expect(smaller).toBeDisabled();
  await larger.click();
  expect(await menuAllowed(page, "#pairing-code")).toBe(false);
  await page.locator("#pairing-code").fill("22222222");
  await pairing.click();
  await expect(size).toHaveText("Text size 100%");
  await larger.click();
  await larger.click();
  await larger.click();
  present({
    type: "info_request", origin: "guided", screen_id: "1".repeat(26), presented_at,
    payload: {
      registration_public_id: id, correction_note: null,
      prefill: {
        name: null, phone: null, email: null, address: null,
        emergency_contact: null, preferred_language: null,
        consent_registration: null, consent_contact: null,
      },
    },
  });
  await page.route("**/draft", (route) => route.fulfill({ json: { draft_seq: 1 } }));
  const submit = page.getByRole("button", { name: "Submit registration" });
  await expect(submit).toBeVisible();
  for (const viewport of viewports) {
    await page.setViewportSize(viewport);
    await submit.scrollIntoViewIfNeeded();
    await fits(page);
  }
  await expect(size).toHaveText("Text size 150%");
  const phone = page.locator("#guided-phone");
  await phone.fill("123");
  await submit.click();
  await expect(phone).toHaveJSProperty("validationMessage",
    "Enter a phone number with at least seven digits and no more than 25 characters.");

  const document = {
    document_public_id: id,
    sha256: "a".repeat(64),
    mime: "application/pdf",
    pages: 1,
  } as const;
  await page.route("**/reviewed_pdf?*", (route) => route.fulfill({ status: 404 }));
  present({
    type: "document", origin: "guided", screen_id: "3".repeat(26), presented_at,
    payload: { document, documents: [id] },
  });
  await expect(page.getByRole("heading", { name: "Review your registration agreement" })).toBeVisible();
  await page.setViewportSize(viewports[0]);
  await fits(page);

  present({
    type: "signature", origin: "guided", screen_id: "4".repeat(26), presented_at,
    payload: {
      document, documents: [id],
      intent: { key: "sd.registration.sign", zh: "演示签署意图", en: "Sample signing intent" },
    },
  });
  await page.locator("#guided-signing-intent").click();
  const canvas = page.locator("canvas");
  await expect(canvas).toBeVisible();
  for (const viewport of viewports) {
    await page.setViewportSize(viewport);
    await canvas.scrollIntoViewIfNeeded();
    await fits(page);
    expect(await canvas.evaluate((el) => getComputedStyle(el).touchAction)).toBe("none");
  }

  present({
    type: "external_app", origin: "manual", screen_id: "2".repeat(26), presented_at,
    payload: {
      app_key: "mock-form", names: label, mode: "iframe", phase: "ready",
      banner: { zh: "演示用途：请勿提交", en: "Demo only. Do not submit." }, return_requested: false,
    },
  });
  const frame = page.getByTestId("external-frame");
  await expect(frame).toHaveAttribute("src", mockForm);
  const form = frame.contentFrame().getByRole("heading", { name: "外部表单演示" });
  await expect(form).toBeVisible();
  const iframeFont = () => form.evaluate((el) => getComputedStyle(el).fontSize);
  const frameFont = await iframeFont();
  for (const viewport of viewports) {
    await page.setViewportSize(viewport);
    await fits(page);
    const frameBox = (await frame.boundingBox())!;
    const returnBox = (await page.getByRole("button", { name: "Request return to Service Desk" }).boundingBox())!;
    expect(frameBox.y + frameBox.height).toBeLessThanOrEqual(returnBox.y);
  }
  expect(await form.evaluate((el) => el.dispatchEvent(new MouseEvent("contextmenu", {
    bubbles: true, cancelable: true,
  })))).toBe(true);
  await smaller.click();
  await expect(size).toHaveText("Text size 130%");
  expect(await iframeFont()).toBe(frameFont);

  state = {
    ...state, generation: 2, revision: 1,
    screen: { screen_id: id, type: "welcome", origin: "manual", payload: {}, presented_at },
  };
  await expect(size).toHaveText("Text size 100%");
  await larger.click();
  await page.reload();
  await expect(size).toHaveText("文字大小 100%");
  await page.getByRole("button", { name: "放大文字" }).click();
  paired = false;
  await expect(page.getByRole("button", { name: "配对访客屏" })).toBeVisible();
  await expect(size).toHaveText("文字大小 100%");
});
