import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { csrfHeaders } from '@/lib/csrf';
import { registrationReference } from '@/lib/registration-reference';
import type {
    CheckRow,
    ReportSummary,
    Totals,
} from '../../../../../../docs/project/contracts/contracts';

export type LocationChoice = {
    public_id: string;
    name: string;
    active: boolean;
};
export type Choice = { value: string; label: string };
export type MembershipCheck = Pick<
    CheckRow,
    'public_id' | 'revision' | 'member_name' | 'payer_name' | 'check_number'
>;

export function reportUrl(id: string, revision: number) {
    return `/batches/${id}/reports/${revision}`;
}

export function useBatchDisplay() {
    const { locale, t } = useI18n();
    const wholeDollars = computed(() => new Intl.NumberFormat(locale.value));
    const timestamp = computed(
        () =>
            new Intl.DateTimeFormat(locale.value, {
                dateStyle: 'medium',
                timeStyle: 'short',
                timeZone:
                    typeof document === 'undefined'
                        ? 'UTC'
                        : document.querySelector<HTMLMetaElement>(
                              'meta[name="display-timezone"]',
                          )?.content || 'UTC',
            }),
    );
    return {
        amount: (cents: number) =>
            `$${wholeDollars.value.format(Math.floor(cents / 100))}.${String(cents % 100).padStart(2, '0')}`,
        time: (value: string | null) =>
            value === null
                ? '—'
                : timestamp.value.format(
                      new Date(value.replace(' ', 'T') + 'Z'),
                  ),
        range: ({ date_from, date_to }: Totals) =>
            !date_from || !date_to
                ? '—'
                : date_from === date_to
                  ? date_from
                  : t('batches.dateRange', { from: date_from, to: date_to }),
        membershipChoices: (
            checks: MembershipCheck[],
        ): (Choice & { reference: string })[] => {
            const counts = new Map<string, number>();
            for (const { public_id } of checks) {
                const reference = registrationReference(public_id);
                counts.set(reference, (counts.get(reference) ?? 0) + 1);
            }
            return checks.map((check) => {
                const short = registrationReference(check.public_id);
                const reference =
                    counts.get(short) === 1
                        ? short
                        : `${short} (${check.public_id})`;
                return {
                    value: check.public_id,
                    reference,
                    label: t('batches.checkChoice', {
                        number: check.check_number,
                        member: check.member_name,
                        payer: check.payer_name ?? check.member_name,
                        reference,
                    }),
                };
            });
        },
        revisionLabel: (report: ReportSummary) => {
            const revision = t('batches.revisionValue', {
                revision: report.report_revision,
            });
            if (report.invalidated_at)
                return `${revision} · ${t('batches.invalidated')}`;
            if (report.kind === 'amended')
                return `${revision} · ${t(report.handover ? 'batches.amended' : 'batches.pending')}`;
            return revision;
        },
    };
}

type ErrorBody = {
    error?: { code: string; message: string };
    errors?: Record<string, string[]>;
};

async function errorBody(response: Response): Promise<ErrorBody> {
    return response.headers.get('Content-Type')?.includes('application/json')
        ? ((await response.json()) as ErrorBody)
        : {};
}

export function useBatchAction() {
    const { t } = useI18n();
    const busy = ref(false);
    const error = ref('');
    const fields = ref<Record<string, string[]>>({});
    const retry = ref(false);
    let saved: { fingerprint: string; key: string } | undefined;

    async function run<T>(
        url: string,
        options: {
            method?: string;
            data: object;
            idempotent?: boolean;
            filename?: string;
        },
        complete?: (result: T) => void | Promise<void>,
    ) {
        if (busy.value) return;
        busy.value = true;
        error.value = '';
        fields.value = {};
        retry.value = false;
        const method = options.method ?? 'POST';
        const body = JSON.stringify(options.data);
        const fingerprint = JSON.stringify([method, url, body]);
        if (options.idempotent && saved?.fingerprint !== fingerprint) {
            saved = { fingerprint, key: crypto.randomUUID() };
        }
        try {
            const headers = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                ...csrfHeaders(),
            };
            if (options.idempotent && saved) {
                Object.assign(headers, { 'Idempotency-Key': saved.key });
            }

            for (let attempt = 0; attempt <= 10; attempt++) {
                const response = await fetch(url, {
                    method,
                    headers,
                    body,
                    cache: 'no-store',
                });
                if (response.ok) {
                    if (options.filename) {
                        saveFile(await response.blob(), options.filename);
                    } else if (complete) {
                        await complete((await response.json()) as T);
                    }
                    saved = undefined;
                    toast.success(
                        t(
                            options.filename
                                ? 'batches.downloadStarted'
                                : 'batches.saved',
                        ),
                    );
                    return;
                }
                const data = await errorBody(response);
                if (data.error?.code === 'E-IDEMP-PENDING' && attempt < 10) {
                    await new Promise((resolve) => setTimeout(resolve, 1000));
                    continue;
                }
                fields.value = data.errors ?? {};
                retry.value =
                    response.status === 409 &&
                    data.error?.code !== 'E-IDEMP-PENDING';
                error.value = data.error
                    ? `${data.error.message} (${data.error.code})`
                    : Object.keys(fields.value).length > 0
                      ? t('batches.invalid')
                      : t('batches.requestFailed');
                if (
                    response.status < 500 &&
                    data.error?.code !== 'E-IDEMP-PENDING'
                )
                    saved = undefined;
                return;
            }
        } catch {
            error.value = t('batches.requestFailed');
        } finally {
            busy.value = false;
        }
    }

    return { run, busy, error, fields, retry };
}

export function refreshBatch() {
    return new Promise<void>((resolve) => {
        router.reload({ preserveErrors: true, onFinish: () => resolve() });
    });
}

function saveFile(file: Blob, filename: string) {
    const href = URL.createObjectURL(file);
    const link = document.createElement('a');
    link.href = href;
    link.download = filename;
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(href), 1000);
}
