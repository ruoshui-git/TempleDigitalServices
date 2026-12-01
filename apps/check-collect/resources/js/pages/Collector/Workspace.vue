<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { Layers, Plus, Search } from '@lucide/vue';
import { DataTable, StatusBadge } from '@tds/design';
import { statusMeta } from '@tds/design/status';
import { computed, h, onMounted, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import CheckDrawer from '@/components/collector/CheckDrawer.vue';
import Field from '@/components/collector/Field.vue';
import Pagination from '@/components/collector/Pagination.vue';
import {
    batchesUrl,
    checksUrl,
    decimal,
    isTyping,
    money,
    purposeLabel,
    type BatchOption,
    type CheckList,
    type CheckRow,
    type Purpose,
} from '@/components/collector/collector';

const props = defineProps<
    CheckList & {
        sort: string;
        filters: Record<string, string>;
        purposes: Purpose[];
        batches: BatchOption[];
        displayTimezone: string;
    }
>();
const { t, locale } = useI18n();
const selected = ref('');
const pending = ref(false);
const shortcuts = ref(true);
const failure = ref(false);
const filtersOpen = ref(Object.keys(props.filters).some((key) => key !== 'q'));
const draft = ref<Record<string, string>>({});
const sort = ref(props.sort);

const statuses = Object.keys(statusMeta)
    .filter((key) => key.startsWith('check.'))
    .map((key) => key.slice(6));
const custodies = ['not_received', 'received', 'returned_to_member'] as const;
const verifications = ['unverified', 'verified', 'discrepancy'];
const sorts = [
    'check_number',
    'check_date',
    'amount_cents',
    'submitted_at',
    'status',
    'member_name',
    'payer_name',
];
const selects = computed(() => [
    {
        id: 'status',
        options: statuses.map((value) => ({
            value,
            label: statusMeta[`check.${value as CheckRow['status']}`].label[
                locale.value === 'en' ? 'en' : 'zh-CN'
            ],
        })),
    },
    {
        id: 'custody',
        options: custodies.map((value) => ({
            value,
            label: statusMeta[`physical.${value}`].label[
                locale.value === 'en' ? 'en' : 'zh-CN'
            ],
        })),
    },
    {
        id: 'verification',
        options: verifications.map((value) => ({
            value,
            label: t('collector.verification.' + value),
        })),
    },
    {
        id: 'purpose_id',
        options: props.purposes.map((purpose) => ({
            value: purpose.public_id,
            label: purposeLabel(purpose, locale.value),
        })),
    },
    {
        id: 'batch_id',
        options: props.batches.map((batch) => ({
            value: batch.public_id,
            label: batch.title,
        })),
    },
    {
        id: 'source',
        options: ['member', 'staff'].map((value) => ({
            value,
            label: t('collector.source.' + value),
        })),
    },
    {
        id: 'possible_duplicate',
        options: ['true', 'false'].map((value) => ({
            value,
            label: t('collector.' + value),
        })),
    },
]);

watch(
    () => [props.filters, props.sort] as const,
    ([values, order]) => {
        draft.value = {
            q: '',
            ...Object.fromEntries(selects.value.map((item) => [item.id, ''])),
            ...values,
        };
        for (const key of ['amount_min', 'amount_max']) {
            if (values[key] !== undefined)
                draft.value[key] = decimal(Number(values[key]));
        }
        sort.value = order;
    },
    { immediate: true },
);

function visit(page = 1, clear = false) {
    const filter: Record<string, string> = {};
    for (const [key, value] of Object.entries(clear ? {} : draft.value)) {
        const text = value?.trim();
        if (!text) continue;
        if (key === 'amount_min' || key === 'amount_max') {
            const [dollars, cents = ''] = text.split('.');
            filter[key] = String(
                Number(dollars) * 100 + Number(cents.padEnd(2, '0')),
            );
        } else {
            filter[key] = text;
        }
    }
    router.get(
        checksUrl,
        {
            page,
            per_page: props.per_page,
            sort: clear ? 'check_number' : sort.value,
            filter,
        },
        {
            only: [
                'items',
                'page',
                'per_page',
                'total',
                'counters',
                'sort',
                'filters',
                'batches',
                'purposes',
            ],
            preserveState: true,
            preserveScroll: true,
            onStart: () => {
                pending.value = true;
                failure.value = false;
            },
            onError: () => {
                failure.value = true;
            },
            onNetworkError: () => {
                failure.value = true;
                return false;
            },
            onHttpException: () => {
                failure.value = true;
                return false;
            },
            onFinish: () => {
                pending.value = false;
            },
        },
    );
}

function refresh() {
    router.reload({
        only: ['items', 'total', 'counters', 'batches', 'purposes'],
    });
}

let closedId = '';
let searchOnClose = false;

function close() {
    closedId = selected.value;
    selected.value = '';
}

function restoreFocus() {
    if (selected.value) return;
    if (searchOnClose) {
        searchOnClose = false;
        document.getElementById('collector-search')?.focus();
        return;
    }
    const buttons = document.querySelectorAll<HTMLButtonElement>(
        `button[data-check-id="${closedId}"]`,
    );
    const row = Array.from(buttons).find((button) => button.offsetWidth > 0);
    (row ?? document.getElementById('collector-search'))?.focus();
}

function move(direction: number) {
    const current = props.items.findIndex(
        (item) => item.public_id === selected.value,
    );
    const next =
        current < 0
            ? direction > 0
                ? 0
                : props.items.length - 1
            : current + direction;
    const row = props.items[next];
    if (row && !pending.value) selected.value = row.public_id;
}

function keyboard(event: KeyboardEvent) {
    if (
        !shortcuts.value ||
        event.defaultPrevented ||
        event.altKey ||
        event.ctrlKey ||
        event.metaKey ||
        event.shiftKey ||
        isTyping(event)
    )
        return;
    if (event.key === '/') {
        event.preventDefault();
        if (selected.value) {
            searchOnClose = true;
            close();
        } else {
            document.getElementById('collector-search')?.focus();
        }
    } else if (
        event.key.toLowerCase() === 'j' ||
        event.key.toLowerCase() === 'k'
    ) {
        event.preventDefault();
        move(event.key.toLowerCase() === 'j' ? 1 : -1);
    }
}
onMounted(() => window.addEventListener('keydown', keyboard));
onUnmounted(() => window.removeEventListener('keydown', keyboard));

const badge = (row: CheckRow, kind: 'check' | 'physical') =>
    h(StatusBadge, {
        status:
            kind === 'check'
                ? `check.${row.status}`
                : `physical.${row.custody}`,
    });
const columns = computed<ColumnDef<CheckRow>[]>(() => [
    {
        id: 'check_number',
        header: t('collector.fields.check_number'),
        enableSorting: false,
        cell: ({ row }) =>
            h(
                Button,
                {
                    type: 'button',
                    variant: 'outline',
                    size: 'sm',
                    class: 'tabular-nums font-semibold',
                    'data-check-id': row.original.public_id,
                    'aria-label': t('collector.view_check', {
                        number: row.original.check_number ?? '—',
                        name: row.original.member_name ?? '—',
                    }),
                    onClick: () => {
                        selected.value = row.original.public_id;
                    },
                },
                () => row.original.check_number ?? '—',
            ),
    },
    {
        id: 'names',
        header: t('collector.member_payer'),
        enableSorting: false,
        cell: ({ row }) =>
            h('div', { class: 'max-w-40 whitespace-normal break-words' }, [
                h(
                    'p',
                    { class: 'font-medium' },
                    row.original.member_name ?? '—',
                ),
                row.original.payer_name
                    ? h(
                          'p',
                          { class: 'text-muted-foreground' },
                          row.original.payer_name,
                      )
                    : null,
            ]),
    },
    {
        id: 'amount',
        enableSorting: false,
        header: () =>
            h('div', { class: 'text-right' }, t('collector.fields.amount')),
        cell: ({ row }) =>
            h(
                'div',
                { class: 'text-right tabular-nums' },
                money(row.original.amount_cents),
            ),
    },
    {
        id: 'date',
        header: t('collector.fields.check_date'),
        enableSorting: false,
        cell: ({ row }) =>
            h(
                'span',
                { class: 'tabular-nums' },
                row.original.check_date ?? '—',
            ),
    },
    {
        id: 'status',
        header: t('collector.fields.status'),
        enableSorting: false,
        cell: ({ row }) => badge(row.original, 'check'),
    },
    {
        id: 'physical',
        header: t('collector.fields.custody'),
        enableSorting: false,
        cell: ({ row }) =>
            h('div', { class: 'grid justify-items-start gap-1' }, [
                badge(row.original, 'physical'),
                h(
                    'span',
                    { class: 'text-muted-foreground' },
                    t('collector.verification.' + row.original.verification),
                ),
            ]),
    },
    {
        id: 'purpose',
        header: t('collector.fields.purpose'),
        enableSorting: false,
        cell: ({ row }) =>
            h(
                'div',
                { class: 'max-w-32 whitespace-normal break-words' },
                row.original.purpose?.[locale.value === 'en' ? 'en' : 'zh'] ??
                    '—',
            ),
    },
    {
        id: 'source',
        header: t('collector.fields.source'),
        enableSorting: false,
        cell: ({ row }) =>
            h('div', { class: 'space-y-1' }, [
                h('p', t('collector.source.' + row.original.source)),
                row.original.possible_duplicate_of_id &&
                !row.original.duplicate_dismissed
                    ? h(
                          'p',
                          { class: 'text-tds-warning' },
                          t('collector.duplicate'),
                      )
                    : null,
            ]),
    },
]);
</script>

<template>
    <Head :title="t('collector.title')" />
    <div class="space-y-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-[length:var(--tds-h1-size)] font-semibold">
                    {{ t('collector.title') }}
                </h1>
                <p class="mt-1 text-muted-foreground">
                    {{ t('collector.workspace_summary') }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button as-child variant="outline"
                    ><Link :href="batchesUrl"
                        ><Layers aria-hidden="true" />{{
                            t('collector.batches')
                        }}</Link
                    ></Button
                >
                <Button as-child
                    ><Link :href="checksUrl + '/new'"
                        ><Plus aria-hidden="true" />{{
                            t('collector.quick')
                        }}</Link
                    ></Button
                >
            </div>
        </div>

        <dl
            class="grid grid-cols-2 divide-x divide-border rounded-lg border bg-card sm:grid-cols-5"
            :aria-label="t('collector.summary')"
        >
            <div
                v-for="(count, key) in counters"
                :key="key"
                class="px-3 py-2.5 sm:px-4"
            >
                <dt class="text-sm text-muted-foreground">
                    {{ t('collector.counters.' + key) }}
                </dt>
                <dd
                    class="text-[length:var(--tds-h2-size)] font-semibold tabular-nums"
                >
                    {{ count }}
                </dd>
            </div>
        </dl>

        <div class="grid items-start gap-4 lg:grid-cols-[14rem_minmax(0,1fr)]">
            <form
                class="grid gap-3 rounded-lg border bg-card p-3"
                @submit.prevent="visit()"
            >
                <Field id="collector-search" :label="t('collector.search')">
                    <Input
                        id="collector-search"
                        v-model="draft.q"
                        type="search"
                        maxlength="120"
                        class="bg-background"
                        aria-keyshortcuts="/"
                    />
                </Field>
                <Button
                    type="button"
                    variant="outline"
                    :aria-expanded="filtersOpen"
                    aria-controls="collector-filters"
                    @click="filtersOpen = !filtersOpen"
                    >{{ t('collector.filters') }}</Button
                >
                <div
                    v-show="filtersOpen"
                    id="collector-filters"
                    class="grid gap-3 sm:grid-cols-2 lg:grid-cols-1"
                >
                    <Field
                        v-for="field in selects"
                        :id="'filter-' + field.id"
                        :key="field.id"
                        :label="t('collector.fields.' + field.id)"
                    >
                        <select
                            :id="'filter-' + field.id"
                            v-model="draft[field.id]"
                            class="h-9 w-full rounded-md border bg-background px-2"
                        >
                            <option value="">{{ t('collector.any') }}</option>
                            <option
                                v-for="item in field.options"
                                :key="item.value"
                                :value="item.value"
                            >
                                {{ item.label }}
                            </option>
                        </select>
                    </Field>
                    <Field
                        v-for="field in [
                            'date_from',
                            'date_to',
                            'amount_min',
                            'amount_max',
                        ]"
                        :id="'filter-' + field"
                        :key="field"
                        :label="t('collector.fields.' + field)"
                    >
                        <Input
                            :id="'filter-' + field"
                            v-model="draft[field]"
                            :type="field.startsWith('date') ? 'date' : 'text'"
                            :inputmode="
                                field.startsWith('amount')
                                    ? 'decimal'
                                    : undefined
                            "
                            :pattern="
                                field.startsWith('amount')
                                    ? '[0-9]{1,7}(\\.[0-9]{1,2})?'
                                    : undefined
                            "
                        />
                    </Field>
                </div>
                <Field id="collector-sort" :label="t('collector.sort')">
                    <select
                        id="collector-sort"
                        v-model="sort"
                        class="h-9 w-full rounded-md border bg-background px-2"
                        @change="visit()"
                    >
                        <template v-for="field in sorts" :key="field">
                            <option :value="field">
                                {{ t('collector.fields.' + field) }}
                                {{ t('collector.ascending') }}
                            </option>
                            <option :value="'-' + field">
                                {{ t('collector.fields.' + field) }}
                                {{ t('collector.descending') }}
                            </option>
                        </template>
                    </select>
                </Field>
                <div class="flex flex-wrap gap-2">
                    <Button type="submit" :disabled="pending"
                        ><Search aria-hidden="true" />{{
                            t('collector.apply')
                        }}</Button
                    >
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="pending"
                        @click="visit(1, true)"
                        >{{ t('collector.clear') }}</Button
                    >
                </div>
            </form>

            <section class="min-w-0 space-y-3" :aria-busy="pending">
                <h2 class="sr-only">{{ t('collector.workspace') }}</h2>
                <div
                    class="flex flex-wrap items-center justify-between gap-2 text-sm text-muted-foreground"
                >
                    <p aria-live="polite">
                        {{ t('collector.result_count', { count: total }) }}
                    </p>
                    <div class="flex flex-wrap items-center gap-2">
                        <p v-if="shortcuts" class="hidden md:block">
                            {{ t('collector.shortcuts') }}
                        </p>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            :aria-pressed="shortcuts"
                            @click="shortcuts = !shortcuts"
                            >{{ t('collector.keyboard') }}</Button
                        >
                    </div>
                </div>
                <p
                    v-if="failure"
                    role="alert"
                    class="rounded-md border border-destructive p-3 text-destructive"
                >
                    {{ t('collector.request_error') }}（E-REQUEST）
                </p>
                <div v-if="pending" role="status" class="grid gap-2">
                    <span class="sr-only">{{ t('collector.loading') }}</span>
                    <Skeleton
                        v-for="index in 4"
                        :key="index"
                        class="h-12 w-full"
                    />
                </div>
                <p
                    v-else-if="!items.length"
                    class="rounded-lg border bg-card p-5 text-muted-foreground"
                >
                    {{ t('collector.empty') }}
                </p>
                <template v-else>
                    <div
                        class="hidden md:block [&>section>div:first-child]:hidden [&_[data-slot=table-container]]:max-h-[60dvh] [&_thead]:sticky [&_thead]:top-0 [&_thead]:z-10 [&_thead]:bg-card"
                    >
                        <DataTable
                            :rows="items"
                            :columns="columns"
                            :caption="t('collector.workspace')"
                            :get-row-id="(row) => row.public_id"
                        />
                    </div>
                    <ul class="grid gap-2 md:hidden">
                        <li
                            v-for="row in items"
                            :key="row.public_id"
                            class="space-y-2 rounded-lg border bg-card p-3"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <Button
                                    type="button"
                                    variant="outline"
                                    class="tabular-nums"
                                    :data-check-id="row.public_id"
                                    :aria-label="
                                        t('collector.view_check', {
                                            number: row.check_number ?? '—',
                                            name: row.member_name ?? '—',
                                        })
                                    "
                                    @click="selected = row.public_id"
                                    >{{ row.check_number ?? '—' }}</Button
                                >
                                <strong class="tabular-nums">{{
                                    money(row.amount_cents)
                                }}</strong>
                            </div>
                            <p class="break-words font-medium">
                                {{ row.member_name ?? '—' }}
                            </p>
                            <p
                                class="break-words text-sm text-muted-foreground"
                            >
                                {{
                                    [
                                        row.payer_name,
                                        row.check_date,
                                        row.purpose?.[
                                            locale === 'en' ? 'en' : 'zh'
                                        ],
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')
                                }}
                            </p>
                            <div class="flex flex-wrap gap-2">
                                <StatusBadge
                                    :status="`check.${row.status}`"
                                /><StatusBadge
                                    :status="`physical.${row.custody}`"
                                />
                            </div>
                            <p class="text-sm text-muted-foreground">
                                {{
                                    t(
                                        'collector.verification.' +
                                            row.verification,
                                    )
                                }}
                                · {{ t('collector.source.' + row.source)
                                }}<template
                                    v-if="
                                        row.possible_duplicate_of_id &&
                                        !row.duplicate_dismissed
                                    "
                                >
                                    · {{ t('collector.duplicate') }}</template
                                >
                            </p>
                        </li>
                    </ul>
                </template>
                <Pagination
                    :page="page"
                    :per-page="per_page"
                    :total="total"
                    :busy="pending"
                    @change="visit"
                />
            </section>
        </div>
    </div>
    <CheckDrawer
        :id="selected"
        :purposes="purposes"
        :batches="batches"
        :time-zone="displayTimezone"
        :shortcuts="shortcuts"
        @close="close"
        @restore-focus="restoreFocus"
        @changed="refresh"
        @select="selected = $event"
    />
</template>
