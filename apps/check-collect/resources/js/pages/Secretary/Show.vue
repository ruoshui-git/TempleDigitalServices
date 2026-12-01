<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { DataTable, StatusBadge } from '@tds/design';
import type { ColumnDef } from '@tanstack/vue-table';
import { computed, h, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import BatchSelect from '../Batches/BatchSelect.vue';
import BatchTotals from '../Batches/BatchTotals.vue';
import ReportActions from '../Batches/ReportActions.vue';
import { useBatchDisplay } from '../Batches/batch-ui';
import ManifestViewer from './ManifestViewer.vue';
import type {
    ManifestRow,
    ReportView,
} from '../../../../../../docs/project/contracts/contracts';

const props = defineProps<ReportView & { handoverName: string | null }>();
const { t, locale } = useI18n();
const { amount, time, revisionLabel } = useBatchDisplay();
const selected = ref(String(props.report.report_revision));
const loading = ref(false);
const row = ref<ManifestRow | null>(null);
let opener: HTMLElement | null = null;
const batch = computed(() => props.manifest.batch);
const choices = computed(() =>
    props.revisions.map((report) => ({
        value: String(report.report_revision),
        label: revisionLabel(report),
    })),
);

function recordLabel(record: ManifestRow) {
    return t('secretary.viewRecord', {
        number: record.check_number,
        member: record.member_name,
    });
}

function openRecord(record: ManifestRow, event: Event) {
    opener =
        event.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    row.value = record;
}
async function closeRecord() {
    row.value = null;
    await nextTick();
    opener?.focus();
    opener = null;
}

watch(
    () => props.report.report_revision,
    (revision) => {
        selected.value = String(revision);
        row.value = null;
    },
);
watch(selected, (value) => {
    if (Number(value) === props.report.report_revision) return;
    router.get(
        `/secretary/batches/${batch.value.public_id}?revision=${value}`,
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                loading.value = true;
            },
            onFinish: () => {
                loading.value = false;
            },
        },
    );
});

const columns = computed<ColumnDef<ManifestRow>[]>(() => [
    { accessorKey: 'seq', header: t('batches.seq') },
    {
        accessorKey: 'check_number',
        header: t('batches.number'),
        cell: ({ row: item }) =>
            h(
                Button,
                {
                    variant: 'link',
                    class: 'h-auto min-w-0 justify-start whitespace-normal p-0 text-left tabular-nums',
                    onClick: (event: Event) => openRecord(item.original, event),
                },
                () => recordLabel(item.original),
            ),
    },
    { accessorKey: 'member_name', header: t('batches.member') },
    {
        id: 'payer',
        accessorFn: (item) => item.payer_name ?? item.member_name,
        header: t('batches.payer'),
    },
    { accessorKey: 'check_date', header: t('batches.date') },
    {
        id: 'purpose',
        accessorFn: (item) =>
            locale.value === 'en'
                ? item.purpose_label_en
                : item.purpose_label_zh,
        header: t('batches.purpose'),
    },
    {
        accessorKey: 'amount_cents',
        header: () =>
            h(
                'span',
                { class: 'ml-auto w-full text-right' },
                t('batches.amount'),
            ),
        cell: ({ row: item }) =>
            h(
                'span',
                { class: 'block text-right tabular-nums' },
                amount(item.original.amount_cents),
            ),
    },
    {
        accessorKey: 'notes',
        header: t('batches.notes'),
        cell: ({ row: item }) =>
            h(
                'div',
                { class: 'max-w-xs space-y-1 whitespace-pre-wrap break-words' },
                [
                    item.original.notes ?? '—',
                    item.original.divergence.amount ||
                    item.original.divergence.purpose
                        ? h(
                              'p',
                              { class: 'font-semibold' },
                              t('batches.divergence'),
                          )
                        : null,
                ],
            ),
    },
]);
</script>

<template>
    <Head :title="batch.title" />
    <section class="mx-auto grid w-full max-w-7xl gap-6 px-4 py-6 md:px-8">
        <nav :aria-label="$t('batches.navigation')">
            <Link
                href="/secretary/batches"
                class="text-sm text-primary underline underline-offset-4"
                >{{ t('secretary.back') }}</Link
            >
        </nav>
        <header class="grid gap-2">
            <h1 class="break-words">{{ batch.title }}</h1>
            <p class="break-words text-muted-foreground">
                {{ batch.report_heading }}
            </p>
            <div class="flex flex-wrap items-center gap-3">
                <StatusBadge status="batch.submitted" />
                <p class="break-all text-sm tabular-nums text-muted-foreground">
                    {{ t('batches.sort_code') }} · {{ batch.code }}
                </p>
            </div>
        </header>
        <div class="grid gap-4 rounded-lg border bg-card p-4">
            <BatchTotals
                :totals="manifest.totals"
                :location="batch.location.name"
            />
            <p
                v-if="batch.notes"
                class="whitespace-pre-wrap break-words border-t pt-3"
            >
                {{ batch.notes }}
            </p>
        </div>

        <section
            class="grid gap-4 rounded-lg border bg-card p-4"
            aria-labelledby="secretary-report"
        >
            <h2 id="secretary-report">{{ t('secretary.report') }}</h2>
            <div class="grid gap-4 lg:grid-cols-[18rem_minmax(0,1fr)]">
                <BatchSelect
                    id="secretary-revision"
                    v-model="selected"
                    :label="t('batches.revision')"
                    :choices="choices"
                    :disabled="loading"
                />
                <div class="grid content-end gap-2">
                    <p v-if="loading" role="status">
                        {{ t('batches.working') }}
                    </p>
                    <ReportActions
                        v-else
                        :key="report.report_revision"
                        :batch="batch.public_id"
                        :revision="report.report_revision"
                    />
                </div>
            </div>
            <dl class="grid gap-3 border-t pt-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-muted-foreground">
                        {{ t('secretary.selectedRevision') }}
                    </dt>
                    <dd class="tabular-nums font-semibold">
                        {{ revisionLabel(report) }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ t('secretary.effectiveRevision') }}
                    </dt>
                    <dd class="tabular-nums">
                        {{
                            t('batches.revisionValue', {
                                revision: effective_revision,
                            })
                        }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">
                        {{ t('secretary.generated') }}
                    </dt>
                    <dd class="tabular-nums">
                        {{ time(report.generated_at) }}
                    </dd>
                </div>
                <div v-if="report.handover">
                    <dt class="text-muted-foreground">
                        {{ t('batches.submittedAt') }}
                    </dt>
                    <dd class="tabular-nums">
                        {{ time(report.handover.submitted_at) }}
                    </dd>
                </div>
                <div v-if="report.handover">
                    <dt class="text-muted-foreground">
                        {{ t('secretary.actor') }}
                    </dt>
                    <dd class="wrap-anywhere">{{ handoverName ?? '—' }}</dd>
                </div>
            </dl>
            <details class="border-t pt-3 text-sm">
                <summary class="cursor-pointer font-medium">
                    {{ t('secretary.checksums') }}
                </summary>
                <dl class="mt-2 grid gap-2">
                    <div>
                        <dt>{{ t('secretary.manifestHash') }}</dt>
                        <dd class="break-all font-mono">
                            {{ report.manifest_sha256 }}
                        </dd>
                    </div>
                    <div>
                        <dt>{{ t('secretary.pdfHash') }}</dt>
                        <dd class="break-all font-mono">
                            {{ report.pdf_sha256 }}
                        </dd>
                    </div>
                </dl>
            </details>
        </section>

        <section class="grid gap-3" aria-labelledby="secretary-records">
            <h2 id="secretary-records">{{ t('batches.records') }}</h2>
            <div class="hidden md:block">
                <DataTable
                    :rows="manifest.rows"
                    :columns="columns"
                    :caption="t('batches.records')"
                    :get-row-id="(item) => item.check_public_id"
                />
            </div>
            <ul class="grid gap-3 md:hidden">
                <li
                    v-for="item in manifest.rows"
                    :key="item.check_public_id"
                    class="grid gap-1 rounded-lg border bg-card p-4"
                >
                    <Button
                        type="button"
                        variant="link"
                        class="h-auto min-w-0 justify-self-start whitespace-normal p-0 text-left"
                        @click="openRecord(item, $event)"
                    >
                        {{ recordLabel(item) }}
                    </Button>
                    <p class="tabular-nums">
                        {{ item.check_date }} · {{ amount(item.amount_cents) }}
                    </p>
                    <p
                        v-if="item.divergence.amount || item.divergence.purpose"
                        class="font-semibold"
                    >
                        {{ t('batches.divergence') }}
                    </p>
                </li>
            </ul>
        </section>
        <ManifestViewer
            :key="report.report_revision"
            :batch="batch.public_id"
            :revision="report.report_revision"
            :row="row"
            @close="closeRecord"
        />
    </section>
</template>
