import { AxeBuilder } from "@axe-core/playwright";
import { devices, expect, test, type Page } from "@playwright/test";
import { createHash, randomUUID } from "node:crypto";
import { mkdir, readFile } from "node:fs/promises";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { getDocument } from "pdfjs-dist/legacy/build/pdf.mjs";
import { fixtureEnvironment, runFixture } from "./check-collect-fixtures";
import { checkCollect } from "./origins";
import type {
  BatchDetail,
  BatchPrepared,
  CheckDetail,
  ReportView,
} from "../../docs/project/contracts/contracts";

const root = fileURLToPath(new URL("../../", import.meta.url));
const evidence = join(root, "artifacts", "phase-b-fixes", "check-collect", "batches-secretary");
const count = 44;
const title = "演示 · 冬季支票移交";
const heading = "冬季敬仪专用收费表";
const batchList = "/collector/batches";
const secretaryList = "/secretary/batches";

test.use({ actionTimeout: 10_000, navigationTimeout: 15_000 });

type Fixture = {
  location: string;
  purpose: string;
  checks: Array<{ public_id: string; revision: number }>;
};

function fixture(size = count - 1, mode?: "membership"): Fixture {
  return JSON.parse(
    runFixture(["tests/Fixtures/batch-browser.php", String(size), ...(mode ? [mode] : [])], {
      ...fixtureEnvironment("local"),
      APP_DEMO: "true",
    }),
  ) as Fixture;
}

async function login(page: Page, role: string) {
  const password = process.env.TDS_CC_DEMO_PASSWORD ?? process.env.TDS_DEMO_PASSWORD;
  if (!password) throw new Error("The isolated Playwright demo password is missing.");
  const response = await page.goto(checkCollect + "/login");
  expect(response?.status()).toBe(200);
  await page.locator("#email").fill(role + "@cc.example.test");
  await page.locator("#password").fill(password);
  await page.locator('[data-test="login-button"]').click();
  await expect(page).toHaveURL(checkCollect + "/dashboard");
}

async function axe(page: Page, decorativeSelector?: string) {
  await expect(page.locator("[data-sonner-toast]")).toHaveCount(0, { timeout: 8_000 });
  await page.evaluate(async () => {
    const dialog = document.querySelectorAll('[data-slot="dialog-content"], [data-slot="dialog-overlay"]');
    await Promise.allSettled(
      Array.from(dialog).flatMap((element) => element.getAnimations().map((animation) => animation.finished)),
    );
  });
  const scan = new AxeBuilder({ page }).withTags(["wcag2a", "wcag2aa", "wcag21aa", "wcag22aa"]);
  if (decorativeSelector) scan.exclude(decorativeSelector);
  const result = await scan.analyze();
  expect(
    result.violations
      .filter((violation) => ["serious", "critical"].includes(violation.impact ?? ""))
      .map(({ id, nodes }) => ({ id, targets: nodes.map((node) => node.target) })),
  ).toEqual([]);
}

async function english(page: Page) {
  await page.getByTestId("locale-toggle").click();
  await expect(page.locator("html")).toHaveAttribute("lang", "en");
}

async function select(page: Page, id: string, name: string | RegExp) {
  await page.locator("#" + id).click();
  await page.getByRole("option", { name }).click();
}

async function action<T>(
  page: Page,
  path: string,
  trigger: () => Promise<void>,
  status = 200,
): Promise<T> {
  const [response] = await Promise.all([
    page.waitForResponse(
      (res) => res.url() === checkCollect + path && res.request().method() === "POST",
    ),
    trigger(),
  ]);
  expect(response.status()).toBe(status);
  expect(response.request().headers()["x-csrf-token"]).toBeTruthy();
  return (await response.json()) as T;
}

async function fetchJson<T>(page: Page, path: string, data: object, status = 200): Promise<T> {
  const token = await page.locator('meta[name="csrf-token"]').getAttribute("content");
  const response = await page.request.post(checkCollect + path, {
    headers: {
      Accept: "application/json",
      "X-CSRF-TOKEN": token ?? "",
      "Idempotency-Key": randomUUID(),
      Origin: checkCollect,
    },
    data,
  });
  expect(response.status()).toBe(status);
  return (await response.json()) as T;
}

async function pdfEvidence(bytes: Uint8Array, manifest: ReportView["manifest"], checksum: string) {
  const task = getDocument({ data: new Uint8Array(bytes), useSystemFonts: false });
  const document = await task.promise;
  try {
    expect(document.numPages).toBeGreaterThan(1);
    const normalize = (text: string) =>
      text.normalize("NFKC").replaceAll("⻚", "页").replace(/\s+/g, "");
    const chunks = [];
    const checkNumbers = new Set(manifest.rows.map((row) => row.check_number));
    for (let index = 1; index <= document.numPages; index++) {
      const page = await document.getPage(index);
      expect(Math.abs(page.view[2] - 595.28)).toBeLessThan(1.5);
      expect(Math.abs(page.view[3] - 841.89)).toBeLessThan(1.5);
      const content = await page.getTextContent();
      const lines = content.items.flatMap((item) => ("str" in item ? [item.str] : []));
      for (const line of lines) checkNumbers.delete(line.trim());
      const text = normalize(lines.join(""));
      expect(text).toContain("支票号码");
      expect(text).toContain("演示数据·SAMPLE");
      if (index === 1) expect(text.match(/演示数据/g)).toHaveLength(2);
      expect(text).toContain(`第${index}页/共${document.numPages}页`);
      expect(text).toContain("清单校验码" + checksum);
      chunks.push(text);
    }
    expect([...checkNumbers]).toEqual([]);
    const text = chunks.join("");
    expect(text).toContain(manifest.batch.report_heading);
    expect(text).toContain("批次编号" + manifest.batch.code);
    expect(text).toContain("(Batchcode)");
    for (const row of manifest.rows)
      expect(text).toContain(row.member_name + row.member_name + row.check_number);
    expect(text).toContain("合计:" + count + "张支票·$542.96");
    expect(text).toContain("收集员签名:");
    expect(Buffer.from(bytes).toString("latin1")).toMatch(/NotoSansCJKsc[-_]Bold/);
    expect(Buffer.from(bytes).toString("latin1")).toMatch(/NotoSansCJKsc[-_]Regular/);
  } finally {
    await task.destroy();
  }
}

test("assigns from the review drawer and identifies duplicate checks and same-title batches", async ({ page }, testInfo) => {
  const sample = fixture(2, "membership");
  const [first, second] = sample.checks;
  const reference = (id: string) => id.slice(-8, -4) + "-" + id.slice(-4);
  await login(page, "collector");
  const create = (caption: string) => fetchJson<BatchDetail>(page, batchList, {
    location_public_id: sample.location,
    title: caption,
    report_heading: caption,
    notes: null,
  }, 201);
  const caption = "Fictional sorting batch for checks with identical numbers awaiting review at the collection desk";
  const source = await create(caption);
  const destination = await create(caption);
  const otherDestination = await create(caption);
  const base = batchList + "/" + source.public_id;
  const target = batchList + "/" + destination.public_id;
  const workspace = checkCollect + "/collector/checks?filter%5Bq%5D=Fictional%20payer%201";
  await page.goto(workspace);
  await page.getByRole("button", { name: /查看支票 #08747/ }).click();
  const drawer = page.getByRole("dialog");
  const zhBatch = (batch: BatchDetail) => `${batch.title} · 批次编号 ${batch.code}`;
  await select(page, "drawer-destination-batch", zhBatch(source));
  const assigned = await action<BatchDetail>(page, base + "/checks", () =>
    drawer.getByRole("button", { name: "加入批次", exact: true }).click(),
  );
  expect(assigned.checks.map((check) => check.public_id)).toEqual([first.public_id]);
  await expect(page).toHaveURL(workspace);
  const assignedBatch = drawer.getByRole("link", { name: zhBatch(source) });
  await expect(assignedBatch).toBeVisible();
  expect(await assignedBatch.evaluate((link) => link.scrollWidth <= link.clientWidth)).toBe(true);
  await expect(drawer.getByRole("button", { name: "加入批次", exact: true })).toHaveCount(0);
  await page.screenshot({ path: testInfo.outputPath("drawer-assigned-zh.png") });
  await assignedBatch.click();
  await english(page);
  const checkChoice = (payer: number, id: string) =>
    `Check 08747 · 虚构信众重复号码 · Payer Fictional payer ${payer} · Registration reference ${reference(id)}`;
  await select(page, "check-candidate", checkChoice(2, second.public_id));
  const added = await action<BatchDetail>(page, base + "/checks", () =>
    page.getByRole("button", { name: "Add check", exact: true }).click(),
  );
  expect(added.checks.map((check) => check.public_id)).toEqual(expect.arrayContaining([first.public_id, second.public_id]));
  await select(page, "selected-check", checkChoice(2, second.public_id));
  await page.locator("#destination-batch").click();
  await expect(page.getByRole("option", { name: `${otherDestination.title} · Batch code ${otherDestination.code}` })).toBeVisible();
  await page.getByRole("option", { name: `${destination.title} · Batch code ${destination.code}` }).click();
  await page.screenshot({ path: testInfo.outputPath("batch-move-en.png") });
  const moved = await action<{ source: BatchDetail; destination: BatchDetail }>(
    page,
    base + "/checks/" + second.public_id + "/move",
    () => page.getByRole("button", { name: "Move check", exact: true }).click(),
  );
  expect(moved.source.checks.map((check) => check.public_id)).toEqual([first.public_id]);
  expect(moved.destination.checks.map((check) => check.public_id)).toEqual([second.public_id]);
  await page.goto(checkCollect + target);
  await select(page, "selected-check", checkChoice(2, second.public_id));
  await page.getByRole("button", { name: "Remove check", exact: true }).click();
  const confirm = page.getByRole("alertdialog");
  await expect(confirm.getByText(checkChoice(2, second.public_id), { exact: true })).toBeVisible();
  const [removed] = await Promise.all([
    page.waitForResponse((res) => res.url() === checkCollect + target + "/checks/" + second.public_id && res.request().method() === "DELETE"),
    confirm.getByRole("button", { name: "Remove check", exact: true }).click(),
  ]);
  expect(removed.status()).toBe(200);
  expect((await removed.json()).checks).toEqual([]);
});

test("collector prepares paper handover and secretary reviews exact revisions and downloads", async ({
  browser,
  page,
}) => {
  test.setTimeout(150_000);
  await expect.poll(async () => (await page.request.get(checkCollect + "/up")).status()).toBe(200);
  await mkdir(evidence, { recursive: true });
  const sample = fixture();
  const secretaryContext = await browser.newContext({
    ignoreHTTPSErrors: true,
    viewport: { width: 1280, height: 800 },
  });
  const adminContext = await browser.newContext({ ignoreHTTPSErrors: true });
  const secretary = await secretaryContext.newPage();
  const admin = await adminContext.newPage();
  await page.setViewportSize({ width: 1280, height: 800 });
  const violations: string[] = [];
  for (const staff of [page, secretary, admin]) {
    staff.on("console", (message) => {
      if (message.type() === "error" && /Content Security Policy/i.test(message.text()))
        violations.push(message.text());
    });
  }

  await login(page, "collector");
  await login(secretary, "secretary");
  await expect(secretary.getByRole("heading", { name: "总秘书处", exact: true })).toBeVisible();
  await page.getByRole("link", { name: /^快速登记/ }).click();
  await page.locator("#quick-location").selectOption(sample.location);
  await page.locator("#quick-purpose").selectOption(sample.purpose);
  const number = String(count).padStart(6, "0");
  await page.locator("#quick-member_name").fill(`虚构信众${number}`);
  await page.locator("#quick-check_number").fill(number);
  await page.locator("#quick-check_date").fill("2026-12-01");
  await page.locator("#quick-amount").fill("12.34");
  await page.locator("#quick-verification").selectOption("verified");
  await page.getByRole("checkbox", { name: "登记后审核通过" }).check();
  await page.locator("#quick-intent").check();
  const entered = await action<CheckDetail>(
    page,
    "/collector/checks",
    () => page.getByRole("button", { name: "登记支票", exact: true }).click(),
    201,
  );
  expect(entered.status).toBe("accepted");
  await page.getByRole("link", { name: "收集员工作台", exact: true }).click();
  const [response] = await Promise.all([
    page.waitForResponse(checkCollect + batchList),
    page.getByRole("link", { name: /^批次/ }).click(),
  ]);
  await expect(page).toHaveURL(checkCollect + batchList);
  expect(response?.headers()["content-security-policy"]).toContain("frame-ancestors 'none'");
  await expect(page.getByRole("heading", { name: "批次管理" })).toBeVisible();
  await axe(page);
  await page.getByRole("button", { name: "新建批次", exact: true }).click();
  await select(page, "batch-location_public_id", "演示批次收款点");
  await page.getByLabel("批次名称 *", { exact: true }).fill(title);
  await page.getByLabel("印刷报表标题").fill(heading);
  await page.getByLabel("备注").fill("演示批次跨日移交");
  const created = await action<BatchDetail>(
    page,
    batchList,
    () => page.getByRole("button", { name: "新建批次", exact: true }).click(),
    201,
  );
  expect(created.code).toMatch(/^B-\d{8}-\d{2,}$/);
  expect(created.location_public_id).toBe(sample.location);
  const base = `${batchList}/${created.public_id}`;
  const summary = `${secretaryList}/${created.public_id}`;
  await expect(page).toHaveURL(checkCollect + base);
  await expect(page.getByRole("heading", { name: title })).toBeVisible();
  await select(page, "check-candidate", /^支票 000001 · 虚构信众000001 · 交款人/);
  let batch = await action<BatchDetail>(page, base + "/checks", () =>
    page.getByRole("button", { name: "添加支票", exact: true }).click(),
  );
  for (const check of [...sample.checks.slice(1), entered]) {
    batch = await fetchJson<BatchDetail>(page, base + "/checks", {
      expected_revision: batch.revision,
      check_public_id: check.public_id,
      expected_check_revision: check.revision,
    });
  }
  expect(batch.totals).toEqual({
    count,
    amount_cents: 54296,
    date_from: "2026-11-28",
    date_to: "2026-12-01",
  });
  await page.reload();
  const prepared = await action<BatchPrepared>(page, base + "/prepare", () =>
    page.getByRole("button", { name: "生成移交报表" }).click(),
  );
  expect(prepared.prepared_report.report_revision).toBe(1);
  const exportPath = `/batches/${created.public_id}/reports/1`;
  expect((await secretary.request.get(checkCollect + summary)).status()).toBe(404);
  expect(
    (
      await secretary.request.get(checkCollect + exportPath + "/pdf", {
        headers: { Range: "bytes=0-3" },
      })
    ).status(),
  ).toBe(404);
  await expect(page.getByRole("heading", { name: "记录实物移交" })).toBeVisible();
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.screenshot({ path: join(evidence, "collector-prepared.png") });
  await axe(page);
  await page.locator("#paper-confirmation").scrollIntoViewIfNeeded();
  await page.screenshot({ path: join(evidence, "collector-handover.png") });
  await english(page);
  await axe(page);
  await select(page, "paper-revision", "Revision 1");
  await expect(page.getByRole("button", { name: "Confirm handover" })).toBeDisabled();
  await page
    .getByRole("checkbox", {
      name: "I handed the original checks and signed report to the secretary.",
    })
    .check();
  const submitted = await action<ReportView>(page, base + "/submit", () =>
    page.getByRole("button", { name: "Confirm handover" }).click(),
  );
  expect(submitted.report.handover?.report_revision).toBe(1);
  expect(submitted.report.manifest_sha256).toBe(prepared.prepared_report.manifest_sha256);
  await page.goto(checkCollect + batchList);
  await expect(page.getByRole("heading", { name: "Batches", exact: true })).toBeVisible();
  await axe(page);
  await page.getByTestId("locale-toggle").click();
  await expect(page.locator("html")).toHaveAttribute("lang", "zh-CN");
  await page.goto(checkCollect + batchList);
  await expect(page.getByRole("columnheader", { name: "批次编号" })).toBeVisible();
  await expect(page.getByText(created.code, { exact: true })).toBeVisible();
  await page.screenshot({ path: join(evidence, "collector-batches.png") });
  await page.getByRole("link", { name: title, exact: true }).click();
  await expect(page.getByText("移交人", { exact: true })).toBeVisible();
  await expect(page.getByText("演示收集员", { exact: true })).toBeVisible();
  await page.screenshot({ path: join(evidence, "collector-submitted.png") });
  await english(page);

  await secretary.reload();
  await expect(secretary).toHaveURL(checkCollect + "/dashboard");
  await expect(secretary.getByRole("link", { name: title })).toBeVisible();
  await secretary.screenshot({ path: join(evidence, "secretary-batches.png") });
  await axe(secretary);
  await secretary.getByRole("link", { name: title }).click();
  await expect(secretary.getByRole("heading", { name: title })).toBeVisible();
  await expect(secretary.getByText(`批次编号 · ${created.code}`)).toBeVisible();
  await expect(secretary.getByText("移交人", { exact: true })).toBeVisible();
  await expect(secretary.getByText(submitted.report.handover?.submitted_by ?? "missing")).toBeHidden();
  await secretary.screenshot({ path: join(evidence, "secretary-report.png") });
  await axe(secretary);
  const [download] = await Promise.all([
    secretary.waitForEvent("download"),
    secretary.getByRole("link", { name: "下载 PDF" }).click(),
  ]);
  expect(download.suggestedFilename()).toBe(`batch-${created.public_id}-r1.pdf`);
  const storedPdf = await download.path();
  if (!storedPdf) throw new Error("The published PDF download is missing.");
  const storedBytes = await readFile(storedPdf);
  expect(createHash("sha256").update(storedBytes).digest("hex")).toBe(
    prepared.prepared_report.pdf_sha256,
  );
  await pdfEvidence(storedBytes, submitted.manifest, submitted.report.manifest_sha256);
  const noCsrf = await secretary.request.post(checkCollect + exportPath + "/archive", {
    data: {},
    headers: { Accept: "application/json", Origin: checkCollect },
  });
  expect(noCsrf.status()).toBe(419);
  expect(await noCsrf.json()).toMatchObject({ error: { code: "E-CSRF" } });
  for (const [name, extension] of [
    ["下载 XLSX", "xlsx"],
    ["下载归档 ZIP", "zip"],
  ] as const) {
    const [file] = await Promise.all([
      secretary.waitForEvent("download"),
      secretary.getByText(name, { exact: true }).click(),
    ]);
    expect(file.suggestedFilename()).toBe(`batch-${created.public_id}-r1.${extension}`);
    expect(await file.failure()).toBeNull();
  }
  const [print] = await Promise.all([
    secretary.waitForEvent("popup"),
    secretary.getByRole("link", { name: "打印视图" }).click(),
  ]);
  await expect(print).toHaveTitle(`batch-${created.public_id}-r1`);
  await expect(print.getByRole("heading", { name: heading })).toBeVisible();
  await expect(print.getByText("演示数据", { exact: true })).toBeVisible();
  await expect(print.getByText("Sample data", { exact: true })).toBeVisible();
  await expect(print.getByText("(Batch code)", { exact: true })).toBeVisible();
  await expect(print.getByText(`批次编号 ${created.code}`, { exact: false })).toBeVisible();
  await expect(print.locator(".watermark")).toHaveAttribute("aria-hidden", "true");
  const sampleContrast = await print.locator(".sample-data").evaluate((label) => {
    const { color, backgroundColor } = getComputedStyle(label);
    const luminance = (rgb: string) =>
      rgb.match(/\d+/g)!.map(Number).reduce((sum, value, index) => {
        const channel = value / 255;
        const linear = channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
        return sum + [0.2126, 0.7152, 0.0722][index] * linear;
      }, 0);
    return (luminance(backgroundColor) + 0.05) / (luminance(color) + 0.05);
  });
  expect(sampleContrast).toBeGreaterThanOrEqual(4.5);
  await print.screenshot({ path: join(evidence, "batch-print.png") });
  // The visible watermark duplicates the high-contrast label above the report.
  await axe(print, ".watermark");
  await print.close();

  const recordZh = "查看支票 000001 · 虚构信众000001";
  const recordEn = "View check 000001 · 虚构信众000001";
  await secretary.getByRole("button", { name: recordZh, exact: true }).click();
  await expect(secretary.getByRole("img", { name: "支票正面，支票号码 000001" })).toBeVisible();
  await secretary.screenshot({ path: join(evidence, "secretary-evidence.png"), animations: "disabled" });
  await axe(secretary);
  await secretary.keyboard.press("Escape");
  await expect(secretary.getByRole("button", { name: recordZh, exact: true })).toBeFocused();

  await english(secretary);
  await axe(secretary);
  await secretary.getByRole("button", { name: recordEn, exact: true }).click();
  await expect(
    secretary.getByRole("img", { name: "Check front, check number 000001" }),
  ).toBeVisible();
  await axe(secretary);
  await secretary.keyboard.press("Escape");
  await secretary.getByRole("link", { name: "Back to secretary batches" }).click();
  await expect(secretary.getByRole("heading", { name: "General secretary" })).toBeVisible();
  await axe(secretary);

  const mobile = await browser.newContext({ ...devices["iPhone 14"], ignoreHTTPSErrors: true });
  try {
    const mobileSecretary = await mobile.newPage();
    await login(mobileSecretary, "secretary");
    await mobileSecretary.goto(checkCollect + secretaryList + "/" + created.public_id);
    await expect(mobileSecretary.getByRole("heading", { name: title })).toBeVisible();
    await mobileSecretary.screenshot({ path: join(evidence, "secretary-report-mobile.png") });
    await axe(mobileSecretary);
    const mobileOpener = mobileSecretary.getByRole("button", { name: recordZh, exact: true });
    await expect(mobileOpener).toHaveText(recordZh);
    await mobileOpener.scrollIntoViewIfNeeded();
    await mobileSecretary.screenshot({ path: join(evidence, "secretary-records-mobile.png") });
    await mobileOpener.click();
    const close = mobileSecretary.getByRole("button", { name: "关闭支票详情", exact: true });
    const box = await close.boundingBox();
    expect(box?.height).toBeGreaterThanOrEqual(44);
    expect(box?.width).toBeGreaterThanOrEqual(44);
    await expect(mobileSecretary.getByRole("img", { name: "支票正面，支票号码 000001" })).toBeVisible();
    await mobileSecretary.screenshot({ path: join(evidence, "secretary-evidence-mobile.png"), animations: "disabled" });
    await axe(mobileSecretary);
    await close.click();
    await expect(mobileOpener).toBeFocused();
    await english(mobileSecretary);
    await mobileSecretary.getByRole("button", { name: recordEn, exact: true }).click();
    await expect(mobileSecretary.getByRole("button", { name: "Close check details", exact: true })).toBeVisible();
    await axe(mobileSecretary);
  } finally {
    await mobile.close();
  }

  await login(admin, "admin");
  await admin.goto(checkCollect + base);
  await select(admin, "amend-check", "000001 · 虚构信众000001");
  await select(admin, "amend-field", "金额");
  await admin.getByLabel("更正为").fill("20.00");
  await admin.getByRole("button", { name: "添加更正项" }).click();
  await admin.getByLabel("原因").fill("演示录入金额更正");
  const amended = await action<ReportView>(
    admin,
    `/admin/batches/${created.public_id}/amendments`,
    () => admin.getByRole("button", { name: "发布更正版" }).click(),
    201,
  );
  expect(amended.effective_revision).toBe(1);
  await secretary.goto(checkCollect + summary);
  await select(secretary, "secretary-revision", "Revision 2 · Amended report pending handover");
  await expect(secretary).toHaveURL(checkCollect + summary + "?revision=2");
  await expect(
    secretary
      .locator("tbody")
      .getByText("The corrected amount or purpose differs", { exact: false }),
  ).toBeVisible();
  expect(
    (
      await secretary.request.get(checkCollect + exportPath.replace(/\/1$/, "/2") + "/pdf")
    ).status(),
  ).toBe(200);

  await page.goto(checkCollect + base);
  await select(page, "paper-revision", "Revision 2 · Amended report pending handover");
  await page
    .getByRole("checkbox", {
      name: "I handed the original checks and signed report to the secretary.",
    })
    .check();
  await action<ReportView>(
    page,
    base + "/reports/2/handover",
    () => page.getByRole("button", { name: "Confirm handover" }).click(),
    201,
  );
  await secretary.goto(checkCollect + summary);
  await expect(secretary.locator("#secretary-revision")).toHaveText("Revision 2 · Amended");
  expect(violations).toEqual([]);
  await secretaryContext.close();
  await adminContext.close();
});
