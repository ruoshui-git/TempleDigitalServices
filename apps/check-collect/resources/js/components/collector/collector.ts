import { csrfHeaders } from '@/lib/csrf';

export type {
    CheckDetail,
    CheckList,
    CheckRow,
    CheckSlot,
    CheckStatus,
    CheckVersion,
    Custody,
    GrantLink,
    Location,
    MaterialField,
    Page,
    Purpose,
    PurposeChoice,
    QuickEntry,
    Side,
    StaffCheckValues,
    Verification,
} from '../../../../../../docs/project/contracts/contracts';

import type {
    CheckDetail,
    CheckSlot,
    Purpose,
    PurposeChoice,
} from '../../../../../../docs/project/contracts/contracts';

export const checksUrl = '/collector/checks';
export const batchesUrl = '/collector/batches';

export const sides = ['front', 'back'] as const;
export const materialKeys = [
    'member_name',
    'payer_name',
    'check_number',
    'check_date',
    'amount',
] as const;
export const noteKeys = ['contact', 'notes', 'staff_notes'] as const;
export type FieldValues = Record<
    (typeof materialKeys | typeof noteKeys)[number],
    string
>;
export const limits = {
    member_name: 120,
    payer_name: 120,
    check_number: 15,
    check_date: 10,
    amount: 10,
    contact: 200,
    notes: 500,
    staff_notes: 500,
};
export type Action = CheckDetail['actions'][number];
export type Errors = Record<string, string[]>;
export type BatchOption = {
    public_id: string;
    title: string;
    status: 'open' | 'prepared' | 'submitted';
};

export function money(cents: number | null) {
    return cents === null ? '—' : `$${decimal(cents)}`;
}

export function decimal(cents: number | null) {
    if (cents === null) return '';
    return `${Math.floor(cents / 100)}.${String(cents % 100).padStart(2, '0')}`;
}

export function timestamp(value: string, locale: string, timeZone: string) {
    return new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone,
    }).format(new Date(value.replace(' ', 'T') + 'Z'));
}

export function purposeChoice(id: string, custom: string): PurposeChoice {
    return id === 'custom'
        ? { kind: 'custom', label: custom }
        : { kind: 'category', purpose_category_id: id };
}

export function purposeLabel(item: Purpose, locale: string) {
    return locale === 'en' ? item.name_en : item.name_zh;
}

export function fileUrl(
    id: string,
    slot: CheckSlot,
    version: number,
    sha256: string,
) {
    return `${checksUrl}/${id}/files/${slot}?version=${version}&hash=${sha256}`;
}

export function isTyping(event: KeyboardEvent) {
    return (
        event.target instanceof Element &&
        Boolean(
            event.target.closest(
                'input, textarea, select, [contenteditable], [role="combobox"], [role="textbox"]',
            ),
        )
    );
}

export class CollectorError extends Error {
    constructor(
        message: string,
        readonly code: string,
        readonly fields: Errors = {},
        readonly snapshot?: CheckDetail,
    ) {
        super(message);
    }
}

export async function request<T>(
    url: string,
    options: {
        method?: 'POST' | 'PATCH';
        body?: object | FormData;
        signal?: AbortSignal;
    } = {},
): Promise<{ data: T; response: Response }> {
    const headers = new Headers({ Accept: 'application/json' });
    const { method, body, signal } = options;
    if (method) {
        for (const [key, value] of Object.entries(csrfHeaders()))
            headers.set(key, value);
        if (!(body instanceof FormData))
            headers.set('Content-Type', 'application/json');
    }
    const response = await fetch(url, {
        method,
        signal,
        headers,
        cache: 'no-store',
        body:
            body instanceof FormData
                ? body
                : body === undefined
                  ? undefined
                  : JSON.stringify(body),
    });
    const payload = await response.json().catch(() => null);
    if (!response.ok || payload === null) {
        throw new CollectorError(
            payload?.error?.message ?? payload?.message ?? '',
            payload?.error?.code ??
                (response.status === 419
                    ? 'E-CSRF'
                    : response.status === 422
                      ? 'E-VALIDATION'
                      : 'E-REQUEST'),
            payload?.errors,
            payload?.error?.snapshot,
        );
    }
    return { data: payload as T, response };
}

export function fieldError(errors: Errors, ...fields: string[]) {
    return fields.flatMap((field) => errors[field] ?? [])[0];
}
