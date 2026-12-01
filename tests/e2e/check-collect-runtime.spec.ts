import { expect, test } from '@playwright/test';
import { mkdir, readFile, readdir, stat } from 'node:fs/promises';
import { request as httpRequest, type IncomingHttpHeaders } from 'node:http';
import { request as httpsRequest } from 'node:https';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { checkCollect, memberHttp } from './origins';

const smokeEvidence =
    process.env.TDS_SMOKE_ARTIFACTS ??
    fileURLToPath(new URL('../../artifacts/smoke-c/', import.meta.url));

async function smokeMemberUrl() {
    const root = new URL('../../runtime-data/dev/', import.meta.url);
    const runs = await Promise.all(
        (await readdir(root, { withFileTypes: true }))
            .filter(
                (entry) =>
                    entry.isDirectory() && entry.name.startsWith('smoke.'),
            )
            .map(async (entry) => {
                const url = new URL(`${entry.name}/`, root);
                return { url, started: (await stat(url)).mtimeMs };
            }),
    );
    const latest = runs.sort((left, right) => right.started - left.started)[0];
    if (!latest) throw new Error('No Check Collect smoke runtime was started.');
    return (
        await readFile(new URL('check-collect.member-url', latest.url), 'utf8')
    ).trim();
}

test('the demo launcher opens an active Check Collect collection location', async ({
    page,
}) => {
    await mkdir(smokeEvidence, { recursive: true });
    const launcher = process.env.TDS_SMOKE_LAUNCHER;
    let memberUrl: string;
    if (launcher) {
        await page.goto(pathToFileURL(launcher).href);
        await expect(page.locator('html')).toHaveAttribute('lang', 'zh-CN');
        await expect(
            page.getByRole('img', { name: /Member QR code/ }).locator('svg'),
        ).toBeVisible();
        await expect(page.getByRole('heading', { name: /Kiosk pairing/ })).toBeVisible();
        await expect(page.getByText('employee@sd.example.test', { exact: true })).toBeVisible();
        await expect(page.getByText('secretary@cc.example.test', { exact: true })).toBeVisible();
        await expect(page.locator('details > summary')).toHaveCount(2);
        await expect(page.locator('details[open]')).toHaveCount(0);
        const link = page.locator('main > ul a[href*="/s/"]');
        await expect(link).toHaveCount(1);
        memberUrl = (await link.getAttribute('href')) ?? '';
        await page.screenshot({
            path: join(smokeEvidence, 'demo-launcher-zh.png'),
        });
    } else {
        memberUrl = await smokeMemberUrl();
    }

    const url = new URL(memberUrl);
    expect(url.origin).toBe(process.env.TDS_MEMBER_ORIGIN || memberHttp);
    expect(url.pathname).toMatch(/^\/s\/[a-z2-7]{10}$/);
    const response = await page.goto(url.href);
    expect(response?.status()).toBe(200);
    await expect(page.locator('html')).toHaveAttribute('lang', 'zh-CN');
    await expect(page.getByRole('button', { name: '开始登记' })).toBeVisible();
    await page.screenshot({
        path: join(smokeEvidence, 'member-landing-zh.png'),
    });
});

const multipartBoundary = 'tds-runtime-body';
const multipartType = `multipart/form-data; boundary=${multipartBoundary}`;
const mib = 1024 * 1024;

function sizedBody(bytes: number, contentType: string) {
    if (contentType === 'application/json') {
        const body = Buffer.alloc(bytes, ' ');
        body.write('{}');
        return body;
    }
    const prefix = Buffer.from(
        `--${multipartBoundary}\r\nContent-Disposition: form-data; name="padding"\r\n\r\n`,
    );
    const suffix = Buffer.from(`\r\n--${multipartBoundary}--\r\n`);
    return Buffer.concat([
        prefix,
        Buffer.alloc(bytes - prefix.length - suffix.length, '0'),
        suffix,
    ]);
}

async function bodyProbe(
    origin: string,
    path: string,
    contentType: string,
    bytes: number,
    framing: 'declared' | 'headers-only' | 'chunked',
) {
    const request = origin.startsWith('https:') ? httpsRequest : httpRequest;
    const headers = {
        'Content-Type': contentType,
        'Accept-Language': framing === 'chunked' ? 'zh-CN' : 'en',
        Accept: 'application/json',
        ...(framing === 'chunked'
            ? { 'Transfer-Encoding': 'chunked' }
            : { 'Content-Length': bytes }),
        ...(framing === 'headers-only' && { Expect: '100-continue' }),
    };
    return new Promise<{
        status?: number;
        headers: IncomingHttpHeaders;
        body: string;
    }>((resolve, reject) => {
        const probe = request(
            `${origin}${path}`,
            {
                method: 'POST',
                headers,
                agent: false,
                timeout: 10_000,
                rejectUnauthorized: false,
            },
            async (message) => {
                try {
                    message.setEncoding('utf8');
                    let body = '';
                    for await (const chunk of message) body += chunk;
                    resolve({
                        status: message.statusCode,
                        headers: message.headers,
                        body,
                    });
                } catch (error) {
                    reject(error);
                } finally {
                    probe.destroy();
                }
            },
        );
        probe.on('error', reject);
        probe.on('timeout', () =>
            probe.destroy(new Error('Body-limit probe timed out')),
        );
        probe.on('continue', () =>
            probe.destroy(new Error('Server accepted an oversized body')),
        );
        if (framing === 'headers-only') {
            probe.flushHeaders();
        } else {
            probe.end(sizedBody(bytes, contentType));
        }
    });
}

for (const [listener, origin] of [
    ['HTTP', memberHttp],
    ['HTTPS', checkCollect],
] as const) {
    test(`Check Collect ${listener} enforces member body limits in Caddy`, async () => {
        const routes = [
            {
                path: '/s/abcdefghij/drafts',
                type: 'application/json',
                limit: mib,
            },
            {
                path: '/s/drafts/fixture/images/front',
                type: multipartType,
                limit: 9 * mib,
            },
        ];
        for (const { path, type, limit } of routes) {
            await test.step(`${type} at the limit reaches Laravel`, async () => {
                const response = await bodyProbe(
                    origin,
                    path,
                    type,
                    limit,
                    'declared',
                );
                // No Origin or client header is sent, so Laravel must deny it even at the allowed size.
                expect(response.status).toBe(403);
                expect(JSON.parse(response.body).error.code).toBe('E-ORIGIN');
            });
            if (type === 'application/json') {
                await test.step('chunked JSON at the limit reaches Laravel', async () => {
                    const response = await bodyProbe(
                        origin,
                        path,
                        type,
                        limit,
                        'chunked',
                    );
                    expect(response.status).toBe(403);
                    expect(JSON.parse(response.body).error.code).toBe(
                        'E-ORIGIN',
                    );
                });
            }
            for (const framing of ['headers-only', 'chunked'] as const) {
                await test.step(`${type} one byte over the limit (${framing})`, async () => {
                    const response = await bodyProbe(
                        origin,
                        path,
                        type,
                        limit + 1,
                        framing,
                    );
                    expect(response.status).toBe(413);
                    expect(response.headers['content-type']).toContain(
                        'application/json',
                    );
                    expect(response.headers['cache-control']).toContain(
                        'no-store',
                    );
                    expect(response.headers['referrer-policy']).toBe(
                        'no-referrer',
                    );
                    expect(response.headers['set-cookie']).toBeUndefined();
                    expect(
                        response.headers['access-control-allow-origin'],
                    ).toBeUndefined();
                    expect(JSON.parse(response.body)).toEqual({
                        error: {
                            code: 'E-IMG-SIZE',
                            message:
                                framing === 'chunked'
                                    ? '照片超过上传大小限制。'
                                    : 'The photo exceeds the upload size limit.',
                        },
                    });
                });
            }
        }
    });
}

test('Check Collect HTTPS allows the larger staff quick-entry multipart body', async () => {
    const path = '/collector/checks';
    const allowed = await bodyProbe(
        checkCollect,
        path,
        multipartType,
        9 * mib + 1,
        'declared',
    );
    // A request above the member limit still reaches staff CSRF protection.
    expect(allowed.status).toBe(419);
    const denied = await bodyProbe(
        checkCollect,
        path,
        multipartType,
        17 * mib + 1,
        'headers-only',
    );
    expect(denied.status).toBe(413);
    expect(JSON.parse(denied.body).error.code).toBe('E-IMG-SIZE');
});
