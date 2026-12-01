import Compressor from 'compressorjs';
import type {
    Fix,
    ImageResult,
    MemberDraft,
    MemberLanding,
    MemberSubmit,
    Receipt,
    Side,
} from '../../../../../../docs/project/contracts/contracts';

export type {
    ImageResult,
    MemberDraft,
    MemberEdit,
    MemberFields,
    MemberSubmit,
    PhotoSlots,
    Receipt,
    Review,
    Side,
} from '../../../../../../docs/project/contracts/contracts';

export type CorrectionField =
    | 'member_name'
    | 'payer_name'
    | 'check_number'
    | 'check_date'
    | 'amount'
    | 'purpose'
    | Side;

type MemberFix =
    | (Extract<Fix, { kind: 'correction' }> & {
          affected_fields: CorrectionField[];
      })
    | Extract<Fix, { kind: 'replacement' }>
    | { kind: 'replacement_resume'; draft_url: string };

export type MemberPage =
    | ({ screen: 'landing' } & MemberLanding)
    | ({ screen: 'fix' } & MemberFix)
    | ({ screen: 'receipt' } & Receipt)
    | { screen: 'continue' }
    | { screen: 'unavailable'; code: string };

type WireError = {
    error?: { code: string; message: string; snapshot?: MemberDraft };
    errors?: Record<string, string[]>;
};

export class MemberError extends Error {
    constructor(
        readonly code: string,
        readonly fields: Record<string, string[]> = {},
        readonly snapshot?: MemberDraft,
        readonly retryAfter = 1,
    ) {
        super(code);
    }
}

const headers = () => ({
    Accept: 'application/json',
    'Accept-Language': document.documentElement.lang,
    'X-TDS-Client': '1',
});

function wireError(payload: WireError | null, retryAfter: string | null) {
    return new MemberError(
        payload?.error?.code ??
            (payload?.errors ? 'E-VALIDATION' : 'E-UNEXPECTED'),
        payload?.errors,
        payload?.error?.snapshot,
        Number(retryAfter) || 1,
    );
}

async function send(
    path: string,
    method: 'GET' | 'POST' | 'PATCH',
    body?: object,
    key?: string,
) {
    const requestHeaders = new Headers(headers());
    if (body) requestHeaders.set('Content-Type', 'application/json');
    if (key) requestHeaders.set('Idempotency-Key', key);
    const response = await fetch(path, {
        method,
        headers: requestHeaders,
        ...(body ? { body: JSON.stringify(body) } : {}),
    }).catch(() => {
        throw new MemberError('E-NETWORK');
    });
    if (!response.ok) {
        const payload = (await response
            .json()
            .catch(() => null)) as WireError | null;
        throw wireError(payload, response.headers.get('Retry-After'));
    }
    return response;
}

export async function memberJson<T>(
    path: string,
    method: 'GET' | 'POST' | 'PATCH',
    data?: object,
    key?: string,
): Promise<T> {
    const response = await send(path, method, data, key);
    return (await response.json()) as T;
}

export type OpenedDraft = { draft: MemberDraft; expiresAt: number | null };

export async function openMemberDraft(
    path: string,
    method: 'GET' | 'POST',
): Promise<OpenedDraft> {
    const response = await send(
        path,
        method,
        method === 'POST' ? {} : undefined,
    );
    const expiresAt = Date.parse(
        response.headers.get('X-TDS-Draft-Expires-At') ?? '',
    );
    return {
        draft: (await response.json()) as MemberDraft,
        expiresAt: Number.isFinite(expiresAt) ? expiresAt : null,
    };
}

export async function redeemLink() {
    const token = decodeURIComponent(location.pathname.split('/').at(-1) ?? '');
    const response = await send('/s/c/redeem', 'POST', { token });
    if (!response.redirected || new URL(response.url).pathname !== '/s/fix') {
        throw new MemberError('E-UNEXPECTED');
    }
    location.replace('/s/fix');
}

export function draftPath(id: string) {
    return `/s/drafts/${id}`;
}

export function photoPath(id: string, side: Side) {
    return `${draftPath(id)}/images/${side}`;
}

export async function reviewedPhoto(id: string, side: Side, hash: string) {
    const response = await fetch(photoPath(id, side), {
        cache: 'no-store',
    }).catch(() => {
        throw new MemberError('E-NETWORK');
    });
    // FileAccess verifies the freshly authorized slot bytes before returning this ETag.
    if (!response.ok || response.headers.get('ETag') !== `"${hash}"`) {
        throw new MemberError('E-REVIEW-STALE');
    }
    return URL.createObjectURL(await response.blob());
}

async function compress(file: File): Promise<Blob> {
    if (/hei[cf]/i.test(file.type) || /\.hei[cf]$/i.test(file.name)) {
        throw new MemberError('E-IMG-FORMAT');
    }
    const url = URL.createObjectURL(file);
    const image = new Image();
    image.src = url;
    try {
        await image.decode();
    } catch {
        throw new MemberError('E-IMG-FORMAT');
    } finally {
        URL.revokeObjectURL(url);
    }
    const short = Math.min(image.naturalWidth, image.naturalHeight);
    if (short < 900) throw new MemberError('E-IMG-RESOLUTION');

    const long = Math.max(image.naturalWidth, image.naturalHeight);
    const max = Math.max(2400, Math.ceil((901 * long) / short));
    const typed = new File([file], file.name, {
        type: file.type || 'image/jpeg',
    });
    return new Promise((resolve, reject) => {
        new Compressor(typed, {
            maxWidth: max,
            maxHeight: max,
            mimeType: 'image/jpeg',
            quality: 0.85,
            strict: false,
            retainExif: false,
            success: resolve,
            error: () => reject(new MemberError('E-IMG-FORMAT')),
        });
    });
}

export async function uploadPhoto(
    draft: MemberDraft,
    side: Side,
    file: File,
    onProgress: (percent: number) => void,
): Promise<ImageResult> {
    const image = await compress(file);
    if (image.type !== 'image/jpeg') throw new MemberError('E-IMG-FORMAT');
    if (image.size > 8 * 1024 * 1024) throw new MemberError('E-IMG-SIZE');

    return new Promise((resolve, reject) => {
        const data = new FormData();
        data.append('expected_revision', String(draft.revision));
        data.append('image', image, `${side}.jpg`);
        const xhr = new XMLHttpRequest();
        xhr.open('POST', photoPath(draft.public_id, side));
        xhr.responseType = 'json';
        xhr.timeout = 60_000;
        for (const [key, value] of Object.entries(headers())) {
            xhr.setRequestHeader(key, value);
        }
        xhr.upload.onprogress = (event) => {
            if (event.lengthComputable)
                onProgress(Math.round((event.loaded * 100) / event.total));
        };
        xhr.onerror = xhr.ontimeout = () =>
            reject(new MemberError('E-NETWORK'));
        xhr.onload = () => {
            if (xhr.status === 201) {
                resolve(xhr.response as ImageResult);
            } else {
                reject(
                    wireError(
                        xhr.response as WireError | null,
                        xhr.getResponseHeader('Retry-After'),
                    ),
                );
            }
        };
        xhr.send(data);
    });
}

export async function signatureBase64(png: Blob): Promise<string> {
    if (png.size > 512 * 1024) throw new MemberError('E-SIGNATURE');
    const url = await new Promise<string>((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(String(reader.result));
        reader.onerror = () => reject(new MemberError('E-SIGNATURE'));
        reader.readAsDataURL(png);
    });
    return url.slice(url.indexOf(',') + 1);
}

export function submitKey() {
    return Array.from(crypto.getRandomValues(new Uint8Array(24)), (byte) =>
        byte.toString(16).padStart(2, '0'),
    ).join('');
}

export async function submitCheck(
    path: string,
    body: MemberSubmit,
    key: string,
) {
    for (let retry = 0; ; retry++) {
        try {
            return await memberJson<Receipt>(
                `${path}/submit`,
                'POST',
                body,
                key,
            );
        } catch (error) {
            if (
                !(error instanceof MemberError) ||
                error.code !== 'E-IDEMP-PENDING' ||
                retry === 10
            ) {
                throw error;
            }
            await new Promise((resolve) =>
                setTimeout(resolve, error.retryAfter * 1000),
            );
        }
    }
}
