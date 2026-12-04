import type { ManualAssetRef } from '../../../../../docs/project/contracts/contracts';
import { csrfHeaders } from '@/lib/csrf';

export type {
    CompleteExternal,
    ConsolePage,
    DocumentSummary,
    ExternalApp,
    ExternalAppCreate,
    ExternalAppEdit,
    ExternalAppSetting,
    ExternalLaunch,
    ExternalScreen,
    ExternalWrite,
    Page,
    RegistrationDraft,
    RegistrationFields,
    SessionEvent,
    SessionPage,
    SessionHistoryPage,
    SessionSummary,
    ViewScreen,
    DraftSnapshot,
    DraftValue,
    KioskActive,
    KioskInput,
    KioskState,
    ManualAssetRef,
    Pairing,
    Present,
    Screen,
    SessionState,
    Text,
    Workstation,
    WorkstationResult,
} from '../../../../../docs/project/contracts/contracts';

export function kioskDocumentUrl(asset: ManualAssetRef, generation: number) {
    const slot = asset.mime === 'application/pdf' ? 'reviewed_pdf' : 'image';
    return `/kiosk/documents/${asset.document_public_id}/files/${slot}?generation=${generation}`;
}

export class DeskRequestError extends Error {
    constructor(
        readonly status: number,
        readonly detail?: {
            code?: string;
            message?: string;
            snapshot?: unknown;
        },
        readonly retryAfter = 1,
    ) {
        super(detail?.message);
    }
}

export async function deskRequest(
    path: string,
    options: {
        method?: 'POST' | 'DELETE' | 'PUT';
        data?: unknown;
        signal?: AbortSignal;
        etag?: string | null;
        batteryReport?: string;
        key?: string;
    } = {},
): Promise<Response> {
    const response = await fetch(path, {
        method: options.method,
        cache: 'no-store',
        credentials: 'same-origin',
        signal: options.signal,
        headers: {
            'X-Requested-With': 'XMLHttpRequest',
            Accept: 'application/json',
            ...(options.method ? csrfHeaders() : {}),
            ...(options.data === undefined
                ? {}
                : { 'Content-Type': 'application/json' }),
            ...(options.etag ? { 'If-None-Match': options.etag } : {}),
            ...(options.batteryReport
                ? { 'TDS-Kiosk-Battery': options.batteryReport }
                : {}),
            ...(options.key ? { 'Idempotency-Key': options.key } : {}),
        },
        body:
            options.data === undefined
                ? undefined
                : JSON.stringify(options.data),
    });
    const token = response.headers.get('X-CSRF-TOKEN');
    const csrf = document.querySelector<HTMLMetaElement>(
        'meta[name="csrf-token"]',
    );
    if (token && csrf) csrf.content = token;

    if (!response.ok && response.status !== 304) {
        const body = await response.json().catch(() => ({}));
        throw new DeskRequestError(
            response.status,
            body.error ?? { message: body.message },
            Number(response.headers.get('Retry-After')) || 1,
        );
    }

    return response;
}

export function createDeskPoll(poll: (signal: AbortSignal) => Promise<void>) {
    let enabled = false;
    let current: AbortController | null = null;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let failures = 0;

    function schedule(delay: number) {
        clearTimeout(timer);
        if (enabled) timer = setTimeout(() => void run(), delay);
    }

    async function run() {
        if (!enabled || current) return;
        const controller = new AbortController();
        current = controller;
        const timeout = setTimeout(() => controller.abort('timeout'), 5000);
        try {
            await poll(controller.signal);
            failures = 0;
        } catch {
            if (
                !controller.signal.aborted ||
                controller.signal.reason === 'timeout'
            ) {
                failures += 1;
            }
        } finally {
            clearTimeout(timeout);
            current = null;
            const revalidate =
                controller.signal.aborted &&
                controller.signal.reason !== 'timeout';
            schedule(
                revalidate
                    ? 0
                    : failures
                      ? Math.min(5000, 2 ** (failures - 1) * 1000)
                      : 750,
            );
        }
    }

    return {
        restart() {
            enabled = true;
            failures = 0;
            if (current) current.abort('revalidate');
            else schedule(0);
        },
        pause() {
            enabled = false;
            clearTimeout(timer);
            current?.abort('pause');
        },
    };
}

export function deskActionKey(): string {
    const alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    const entropy = crypto.getRandomValues(new Uint8Array(10));
    let bits = BigInt(Date.now());
    for (const byte of entropy) bits = (bits << 8n) | BigInt(byte);

    let key = '';
    for (let index = 0; index < 26; index++) {
        key = alphabet[Number(bits & 31n)] + key;
        bits >>= 5n;
    }

    return key;
}
