import { expect, test, type Page } from "@playwright/test";
import { createHash } from "node:crypto";
import { mkdir, readFile } from "node:fs/promises";
import { join } from "node:path";
import { getDocument } from "pdfjs-dist/legacy/build/pdf.mjs";
import type {
  BatchDetail,
  BatchPrepared,
  Manifest,
  ReportView,
} from "../../docs/project/contracts/contracts";
import { fixtureEnvironment, runFixture } from "./check-collect-fixtures";
import { checkCollect } from "./origins";

const batches = "/collector/batches";
const secretaryBatches = "/secretary/batches";
const title = "演示现场移交";
const reportHeading = "现场演示支票移交表";
const sha256 = (bytes: Uint8Array) => createHash("sha256").update(bytes).digest("hex");
const dollars = (cents: number) => `$${Math.floor(cents / 100)}.${String(cents % 100).padStart(2, "0")}`;

type DemoCheck = {
  member_name: string;
  payer_name: string | null;
  check_number: string;
  check_date: string;
  amount_cents: number;
  entered_amount_cents?: number;
};
type DemoSeed = {
  samples: Record<"live_regular" | "live_same_number" | "amount_pending", DemoCheck>;
  batches: {
    baseline: { title: string; report_heading: string; code: string; count: number; total_cents: number };
    same_day_open: { title: string };
    multi_day_prepared: { title: string };
  };
};

async function login(page: Page, role: "collector" | "secretary") {
  const password = process.env.TDS_CC_DEMO_PASSWORD ?? process.env.TDS_DEMO_PASSWORD;
  if (!password) throw new Error("Missing disposable Check Collect credentials.");
  await page.goto(checkCollect + "/login");
  await page.locator("#email").fill(`${role}@cc.example.test`);
  await page.locator("#password").fill(password);
  await page.locator('[data-test="login-button"]').click();
  await expect(page).toHaveURL(checkCollect + "/dashboard");
}

async function screenshot(page: Page, name: string) {
  const directory = process.env.TDS_M4A_EVIDENCE;
  if (!directory) return;
  await mkdir(directory, { recursive: true });
  await page.screenshot({ path: join(directory, name + ".png"), animations: "disabled" });
}

async function action<T>(page: Page, path: string, label: string, status = 200): Promise<T> {
  const [response] = await Promise.all([
    page.waitForResponse(
      (response) => response.url() === checkCollect + path && response.request().method() === "POST",
    ),
    page.getByRole("button", { name: label, exact: true }).click(),
  ]);
  expect(response.status()).toBe(status);
  return response.json();
}

async function select(page: Page, id: string, label: string | RegExp) {
  await page.locator(`#${id}`).click();
  await page.getByRole("option", { name: label }).click();
}

async function openLiveCheck(page: Page, check: DemoCheck) {
  const search = page.getByRole("searchbox");
  await search.fill(check.member_name);
  await search.press("Enter");
  const rowButton = page.getByRole("button", {
    name: `查看支票 #${check.check_number}（${check.member_name}）`,
    exact: true,
  });
  const row = page.getByRole("row").filter({ has: rowButton });
  await expect(row).toContainText(check.check_date);
  await expect(row).toContainText(dollars(check.amount_cents));
  await expect(row).toContainText(check.payer_name!);
  await expect(row).toContainText("未收到");
  await rowButton.click();
  const drawer = page.getByRole("dialog");
  await expect(drawer.getByRole("heading", { name: `支票 #${check.check_number}` })).toBeVisible();
  return drawer;
}

async function download(page: Page, label: string) {
  const [file] = await Promise.all([
    page.waitForEvent("download"),
    page.getByText(label, { exact: true }).click(),
  ]);
  return file.path();
}

type ExportResults = {
  manifest: Manifest;
  hashes: Record<string, string>;
  workbook_rows: Array<{ number: string; date: string; amount_cents: number }>;
  workbook_count: number;
  workbook_total_cents: number;
};

async function verifyExports(page: Page, submitted: ReportView, expected: DemoCheck[]) {
  const pdf = await download(page, "下载 PDF");
  const book = await download(page, "下载 XLSX");
  const archive = await download(page, "下载归档 ZIP");
  const output: ExportResults = JSON.parse(
    runFixture(["../../tests/e2e/verify-demo-exports.php", book, archive], fixtureEnvironment("local")),
  );
  const total = expected.reduce((sum, check) => sum + check.amount_cents, 0);
  expect(output.workbook_count).toBe(expected.length);
  expect(output.workbook_total_cents).toBe(total);
  expect(output.workbook_rows.sort((a, b) => a.amount_cents - b.amount_cents)).toEqual(
    expected.map(({ check_number, check_date, amount_cents }) => ({ number: check_number, date: check_date, amount_cents })),
  );
  expect(output.manifest).toEqual(submitted.manifest);
  expect(output.hashes["manifest.json"]).toBe(submitted.report.manifest_sha256);
  expect(output.hashes["report.pdf"]).toBe(submitted.report.pdf_sha256);
  expect(output.hashes["records.xlsx"]).toMatch(/^[a-f0-9]{64}$/);
  for (const row of submitted.manifest.rows) {
    expect(output.hashes[`images/${row.check_public_id}/front.jpg`]).toBe(row.images.front);
    expect(output.hashes[`images/${row.check_public_id}/back.jpg`]).toBe(row.images.back);
    expect(output.hashes[`signatures/${row.check_public_id}.png`]).toBe(row.evidence.signature_sha256);
    expect(output.hashes[`acknowledgments/${row.check_public_id}.json`]).toBe(row.acknowledgment_sha256);
  }
  const pdfBytes = await readFile(pdf);
  expect(sha256(pdfBytes)).toBe(submitted.report.pdf_sha256);
  const document = getDocument({ data: new Uint8Array(pdfBytes), useSystemFonts: false });
  try {
    const content = await (await (await document.promise).getPage(1)).getTextContent();
    const text = content.items.flatMap((item) => ("str" in item ? [item.str] : [])).join("").normalize("NFKC").replace(/\s+/g, "");
    expect(text).toContain(reportHeading);
    expect(text).toContain(`${expected.length}张支票·${dollars(total)}`);
    for (const row of expected) expect(text).toContain(row.check_number);
  } finally {
    await document.destroy();
  }
}

test("DEMO-2 matches seeded checks and reconciles the secretary handover downloads", async ({ browser, page }) => {
  test.setTimeout(120_000);
  const seed: DemoSeed = JSON.parse(await readFile(
    new URL("../../apps/check-collect/app/CheckCollect/Fixtures/demo.json", import.meta.url), "utf8",
  ));
  const { live_regular: first, live_same_number: second } = seed.samples;
  const live = [first, second];
  await page.setViewportSize({ width: 1440, height: 1000 });
  const secretaryContext = await browser.newContext({
    ignoreHTTPSErrors: true,
    viewport: { width: 1440, height: 1000 },
  });
  try {
    const secretary = await secretaryContext.newPage();
    await Promise.all([login(page, "collector"), login(secretary, "secretary")]);
    const { baseline, same_day_open, multi_day_prepared } = seed.batches;
    await expect(secretary.getByRole("link", { name: same_day_open.title, exact: true })).toHaveCount(0);
    await expect(secretary.getByRole("link", { name: multi_day_prepared.title, exact: true })).toHaveCount(0);
    await screenshot(secretary, "secretary-submitted-batches");
    await secretary.getByRole("link", { name: baseline.title, exact: true }).click();
    await expect(secretary.getByText(baseline.report_heading, { exact: true })).toBeVisible();
    await expect(secretary.getByText(`批次编号 · ${baseline.code}`, { exact: true })).toBeVisible();
    const totals = secretary.getByRole("main").locator("dl").first();
    await expect(totals.getByText(String(baseline.count), { exact: true })).toBeVisible();
    const initialAmount = new Intl.NumberFormat("zh-CN", { minimumFractionDigits: 2 }).format(baseline.total_cents / 100);
    await expect(totals.getByText(`$${initialAmount}`, { exact: true })).toBeVisible();
    await secretary.goto(checkCollect + "/dashboard");

    await page.goto(checkCollect + "/collector/checks");
    await expect(page.getByRole("heading", { name: "收集员工作台", exact: true })).toBeVisible();
    await screenshot(page, "collector-workspace");
    const firstCheck = page.getByRole("button", { name: /^查看支票 #/ }).first();
    const firstAscending = await firstCheck.innerText();
    await page.locator("#collector-sort").selectOption("-check_number");
    await expect(page).toHaveURL(/sort=-check_number/);
    await expect(firstCheck).not.toHaveText(firstAscending);
    await page.getByRole("button", { name: "筛选条件", exact: true }).click();
    await page.locator("#filter-status").selectOption("correction_required");
    await page.getByRole("button", { name: "应用", exact: true }).click();
    await expect(page).toHaveURL(/correction_required/);
    const pending = seed.samples.amount_pending;
    const exceptionRow = page.getByRole("row").filter({ hasText: pending.member_name });
    await expect(exceptionRow).toContainText(dollars(pending.entered_amount_cents!));
    await exceptionRow.getByRole("button", { name: /^查看支票/ }).click();
    const exception = page.getByRole("dialog");
    await expect(exception.getByText("待修改", { exact: true })).toBeVisible();
    await expect(exception.getByRole("heading", { name: "处理记录", exact: true })).toBeVisible();
    await exception.getByRole("button", { name: "关闭支票详情", exact: true }).click();
    await page.getByRole("button", { name: "清除", exact: true }).click();

    for (const check of live) {
      const drawer = await openLiveCheck(page, check);
      await expect(drawer.getByRole("img", { name: "支票正面照片", exact: true })).toBeVisible();
      await expect(drawer.getByRole("button", { name: "审核通过", exact: true })).toBeDisabled();
      await drawer.getByRole("button", { name: "标记已收到", exact: true }).click();
      await drawer.getByRole("button", { name: "确认核对无误", exact: true }).click();
      await drawer.getByRole("button", { name: "审核通过", exact: true }).click();
      await expect(drawer.getByText("已审核通过", { exact: true })).toBeVisible();
      await drawer.getByRole("button", { name: "关闭支票详情", exact: true }).click();
    }

    await page.getByRole("link", { name: /^批次/ }).click();
    await expect(page.getByRole("heading", { name: "批次管理", exact: true })).toBeVisible();
    await expect(page.getByRole("link", { name: same_day_open.title, exact: true })).toBeVisible();
    await expect(page.getByRole("link", { name: multi_day_prepared.title, exact: true })).toBeVisible();
    await screenshot(page, "collector-batches");
    await page.getByRole("button", { name: "新建批次", exact: true }).click();
    await select(page, "batch-location_public_id", "演示收款点");
    await page.getByLabel("批次名称 *", { exact: true }).fill(title);
    await page.getByLabel("印刷报表标题").fill(reportHeading);
    const created = await action<BatchDetail>(page, batches, "新建批次", 201);
    const batch = `${batches}/${created.public_id}`;
    const secretaryBatch = `${secretaryBatches}/${created.public_id}`;
    const report = `/batches/${created.public_id}/reports/1`;
    await expect(page).toHaveURL(checkCollect + batch);
    await select(page, "check-candidate", `${first.check_number} · ${first.member_name}`);
    await action<BatchDetail>(page, batch + "/checks", "添加支票");
    await expect(page.getByRole("row").filter({ hasText: first.member_name })).toBeVisible();

    const refreshStarted = Promise.withResolvers<void>();
    const releaseRefresh = Promise.withResolvers<void>();
    await page.route(checkCollect + batch, async (route) => {
      refreshStarted.resolve();
      await releaseRefresh.promise;
      await route.continue();
    }, { times: 1 });
    await select(page, "check-candidate", `${second.check_number} · ${second.member_name}`);
    try {
      await action<BatchDetail>(page, batch + "/checks", "添加支票");
      await refreshStarted.promise;
      await expect(page.getByRole("button", { name: "生成移交报表", exact: true })).toBeDisabled();
    } finally {
      releaseRefresh.resolve();
    }
    await expect(page.getByRole("row").filter({ hasText: second.member_name })).toBeVisible();
    const prepared = await action<BatchPrepared>(page, batch + "/prepare", "生成移交报表");
    expect(prepared.prepared_report.report_revision).toBe(1);
    expect((await secretary.request.get(checkCollect + secretaryBatch)).status()).toBe(404);
    expect((await secretary.request.get(checkCollect + report + "/pdf")).status()).toBe(404);
    const [print] = await Promise.all([
      page.waitForEvent("popup"),
      page.getByRole("link", { name: "打印视图", exact: true }).click(),
    ]);
    await expect(print.getByRole("heading", { name: reportHeading, exact: true })).toBeVisible();
    await expect(print.getByText("收集员签名：", { exact: false })).toBeVisible();
    await print.close();

    // Simulate passing the original checks and signed paper report to the secretary.
    await select(page, "paper-revision", "版本 1");
    await expect(page.getByRole("button", { name: "确认移交", exact: true })).toBeDisabled();
    await page.locator("#paper-confirmation").check();
    const submitted = await action<ReportView>(page, batch + "/submit", "确认移交");
    expect(submitted.report.handover?.report_revision).toBe(1);
    expect(submitted.report.manifest_sha256).toBe(prepared.prepared_report.manifest_sha256);
    expect(submitted.manifest.rows).toHaveLength(live.length);
    for (const { member_name, payer_name, check_number, check_date, amount_cents } of live) {
      expect(submitted.manifest.rows).toContainEqual(expect.objectContaining({
        member_name, payer_name, check_number, check_date, amount_cents,
      }));
    }
    expect(submitted.manifest.totals).toMatchObject({
      count: live.length,
      amount_cents: live.reduce((total, check) => total + check.amount_cents, 0),
    });
    await secretary.reload();
    await secretary.getByRole("link", { name: title, exact: true }).click();
    await expect(secretary).toHaveURL(checkCollect + secretaryBatch);
    for (const check of live) {
      await secretary.getByRole("button", { name: `查看支票 ${check.check_number} · ${check.member_name}`, exact: true }).click();
      const record = secretary.getByRole("dialog");
      await expect(record.getByText(check.check_date, { exact: false })).toBeVisible();
      await expect(record.getByText(dollars(check.amount_cents), { exact: true })).toBeVisible();
      for (const side of ["支票正面", "支票背面", "信众签名"]) {
        await record.getByRole("button", { name: side, exact: true }).click();
        await expect(record.getByRole("img", { name: new RegExp(side) })).toBeVisible();
      }
      await secretary.keyboard.press("Escape");
    }
    await verifyExports(secretary, submitted, live);
  } finally {
    await secretaryContext.close();
  }
});
