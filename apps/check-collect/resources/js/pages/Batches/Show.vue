<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { DataTable, StatusBadge } from '@tds/design';
import type { ColumnDef } from '@tanstack/vue-table';
import { computed, h, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import BatchAmendment from './BatchAmendment.vue';
import BatchFeedback from './BatchFeedback.vue';
import BatchFields from './BatchFields.vue';
import BatchHandover from './BatchHandover.vue';
import BatchSelect from './BatchSelect.vue';
import BatchTotals from './BatchTotals.vue';
import ReportActions from './ReportActions.vue';
import {
    refreshBatch,
    useBatchAction,
    useBatchDisplay,
    type MembershipCheck,
} from './batch-ui';
import type {
    AmendmentPublish,
    BatchDetail,
    BatchInput,
    BatchPrepared,
    CheckRow,
    Purpose,
    ReportView,
} from '../../../../../../docs/project/contracts/contracts';

type BatchControls = {
    location: string;
    candidates: MembershipCheck[];
    destinations: Pick<
        BatchDetail,
        'public_id' | 'title' | 'code' | 'revision'
    >[];
    purposes: Purpose[];
};
const props = defineProps<BatchDetail>();
const page = usePage<{
    batchControls: BatchControls;
    batchHandoverNames: Record<number, string>;
    batchPublication?: ReportView;
}>();
const { t } = useI18n();
const { amount, time, revisionLabel, membershipChoices } = useBatchDisplay();
const { run, busy, error, fields, retry } = useBatchAction();
const controls = computed(() => page.props.batchControls);
const publication = computed(() => page.props.batchPublication);
const base = computed(() => `/collector/batches/${props.public_id}`);
const can = (action: BatchDetail['actions'][number]) =>
    props.actions.includes(action);
const candidate = ref('');
const selectedNumber = ref('');
const selectedCheck = ref('');
const target = ref('');
const reason = ref('');
const editing = ref(false);
const reopening = ref(false);
const removing = ref(false);
const activeReport = computed(() =>
    props.reports.find(
        (report) => String(report.report_revision) === selectedNumber.value,
    ),
);
const handovers = computed(() =>
    props.reports.filter(
        (report) =>
            !report.invalidated_at &&
            (can('submit')
                ? report.kind === 'original'
                : report.kind === 'amended' &&
                  report.report_revision > (props.effective_revision ?? 0)),
    ),
);
const check = computed(() =>
    props.checks.find((row) => row.public_id === selectedCheck.value),
);
const reportChoices = computed(() =>
    props.reports.map((report) => ({
        value: String(report.report_revision),
        label: revisionLabel(report),
    })),
);
const destinationChoices = computed(() =>
    controls.value.destinations.map((batch) => ({
        value: batch.public_id,
        label: t('batches.batchChoice', batch),
    })),
);
const candidateChoices = computed(() =>
    membershipChoices(controls.value.candidates),
);
const checkChoices = computed(() => membershipChoices(props.checks));
const references = computed(
    () =>
        new Map(
            checkChoices.value.map(({ value, reference }) => [
                value,
                reference,
            ]),
        ),
);
const selectedCheckLabel = computed(
    () =>
        checkChoices.value.find(({ value }) => value === selectedCheck.value)
            ?.label,
);
const columns = computed<ColumnDef<CheckRow>[]>(() => [
    { accessorKey: 'check_number', header: t('batches.number') },
    { accessorKey: 'member_name', header: t('batches.member') },
    {
        id: 'payer',
        accessorFn: (row) => row.payer_name ?? row.member_name,
        header: t('batches.payer'),
    },
    {
        id: 'reference',
        accessorFn: (row) => references.value.get(row.public_id),
        header: t('batches.registrationReference'),
    },
    { accessorKey: 'check_date', header: t('batches.date') },
    {
        id: 'amount',
        accessorKey: 'amount_cents',
        header: t('batches.amount'),
        cell: ({ row }) =>
            h(
                'span',
                { class: 'block text-right tabular-nums' },
                row.original.amount_cents === null
                    ? '—'
                    : amount(row.original.amount_cents),
            ),
    },
]);

watch(
    () => props.reports,
    (reports) => {
        if (
            !reports.some(
                (report) =>
                    String(report.report_revision) === selectedNumber.value &&
                    !report.invalidated_at,
            )
        ) {
            selectedNumber.value = String(
                props.effective_revision ?? reports[0]?.report_revision ?? '',
            );
        }
    },
    { immediate: true },
);
watch(destinationChoices, (choices) => {
    if (!choices.some(({ value }) => value === target.value)) target.value = '';
});
watch(
    () => props.revision,
    () => {
        if (
            !controls.value.candidates.some(
                (row) => row.public_id === candidate.value,
            )
        )
            candidate.value = '';
        if (!check.value) {
            selectedCheck.value = '';
            target.value = '';
        }
    },
);

function edit(input: BatchInput) {
    const { title, report_heading, notes } = input;
    return run(
        base.value,
        {
            method: 'PATCH',
            data: {
                expected_revision: props.revision,
                title,
                report_heading,
                notes,
            },
        },
        () => {
            editing.value = false;
            return refreshBatch();
        },
    );
}
function add() {
    const row = controls.value.candidates.find(
        (item) => item.public_id === candidate.value,
    );
    if (!row) return;
    return run(
        base.value + '/checks',
        {
            data: {
                expected_revision: props.revision,
                expected_check_revision: row.revision,
                check_public_id: row.public_id,
            },
        },
        () => {
            candidate.value = '';
            return refreshBatch();
        },
    );
}
function membership(action: 'move' | 'remove') {
    const row = check.value;
    if (!row) return;
    const body = {
        expected_revision: props.revision,
        expected_check_revision: row.revision,
    };
    const url = base.value + '/checks/' + row.public_id;
    if (action === 'remove') {
        return run(url, { method: 'DELETE', data: body }, () => {
            removing.value = false;
            return refreshBatch();
        });
    }
    const destination = controls.value.destinations.find(
        (item) => item.public_id === target.value,
    );
    if (!destination) return;
    return run(
        url + '/move',
        {
            data: {
                ...body,
                destination_public_id: destination.public_id,
                expected_destination_revision: destination.revision,
            },
        },
        refreshBatch,
    );
}
function prepare() {
    return run<BatchPrepared>(
        base.value + '/prepare',
        { data: { expected_revision: props.revision }, idempotent: true },
        (result) => {
            selectedNumber.value = String(
                result.prepared_report.report_revision,
            );
            return refreshBatch();
        },
    );
}
function reopen() {
    return run(
        base.value + '/reopen',
        { data: { expected_revision: props.revision, reason: reason.value } },
        () => {
            reason.value = '';
            reopening.value = false;
            return refreshBatch();
        },
    );
}
function handover(revision: number) {
    const initial = can('submit');
    return run<ReportView>(
        base.value + (initial ? '/submit' : `/reports/${revision}/handover`),
        {
            data: {
                selected_revision: revision,
                confirmation: true,
                ...(initial ? { expected_revision: props.revision } : {}),
            },
            idempotent: true,
        },
        (result) => {
            selectedNumber.value = String(result.report.report_revision);
            return refreshBatch();
        },
    );
}
function amend(data: AmendmentPublish) {
    return run<ReportView>(
        `/admin/batches/${props.public_id}/amendments`,
        { data, idempotent: true },
        (result) => {
            selectedNumber.value = String(result.report.report_revision);
            return refreshBatch();
        },
    );
}
</script>

<template>
    <Head :title="title" />
    <section class="mx-auto grid w-full max-w-7xl gap-6 px-4 py-6 md:px-8">
        <nav :aria-label="$t('batches.navigation')">
            <Link
                href="/collector/batches"
                class="text-sm text-primary underline underline-offset-4"
                >{{ $t('batches.back') }}</Link
            >
        </nav>
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div class="grid min-w-0 gap-2">
                <h1 class="break-words">{{ title }}</h1>
                <p class="break-words text-muted-foreground">
                    {{ report_heading }}
                </p>
                <div class="flex flex-wrap items-center gap-3">
                    <StatusBadge :status="`batch.${status}`" />
                    <p
                        class="break-all text-sm tabular-nums text-muted-foreground"
                    >
                        {{ t('batches.sort_code') }} · {{ code }}
                    </p>
                </div>
            </div>
            <Button
                v-if="can('edit')"
                variant="outline"
                :disabled="busy"
                :aria-expanded="editing"
                @click="editing = !editing"
            >
                {{ $t(editing ? 'batches.close' : 'batches.edit') }}
            </Button>
        </header>

        <BatchFeedback
            :busy="busy"
            :error="error"
            :fields="fields"
            :refresh="retry"
        />
        <div class="grid gap-4 rounded-lg border bg-card p-4">
            <BatchTotals :totals="totals" :location="controls.location" />
            <p
                v-if="notes"
                class="whitespace-pre-wrap break-words border-t pt-3"
            >
                {{ notes }}
            </p>
        </div>
        <section
            v-if="editing && can('edit')"
            class="grid max-w-2xl gap-4 rounded-lg border bg-card p-4"
            aria-labelledby="edit-batch"
        >
            <h2 id="edit-batch">{{ $t('batches.edit') }}</h2>
            <BatchFields
                :key="revision"
                :existing="$props"
                :fields="fields"
                :busy="busy"
                @save="edit"
            />
        </section>

        <div
            v-if="can('add')"
            class="grid gap-4 rounded-lg border bg-card p-4 lg:grid-cols-2"
        >
            <section
                class="grid content-start gap-3"
                aria-labelledby="add-check"
            >
                <h2 id="add-check">{{ $t('batches.add') }}</h2>
                <form
                    v-if="candidateChoices.length"
                    class="grid gap-3"
                    @submit.prevent="add"
                >
                    <BatchSelect
                        id="check-candidate"
                        v-model="candidate"
                        :label="$t('batches.eligible')"
                        :choices="candidateChoices"
                        :disabled="busy"
                    />
                    <div>
                        <Button
                            type="submit"
                            variant="outline"
                            :disabled="busy || !candidate"
                            >{{ $t('batches.add') }}</Button
                        >
                    </div>
                </form>
                <p v-else class="text-sm text-muted-foreground">
                    {{ $t('batches.noCandidates') }}
                </p>
            </section>
            <section
                v-if="checks.length"
                class="grid gap-3"
                aria-labelledby="manage-check"
            >
                <h2 id="manage-check">{{ $t('batches.manage') }}</h2>
                <BatchSelect
                    id="selected-check"
                    v-model="selectedCheck"
                    :label="$t('batches.check')"
                    :choices="checkChoices"
                    :disabled="busy"
                />
                <form
                    v-if="destinationChoices.length"
                    class="grid gap-3"
                    @submit.prevent="membership('move')"
                >
                    <BatchSelect
                        id="destination-batch"
                        v-model="target"
                        :label="$t('batches.destination')"
                        :choices="destinationChoices"
                        :disabled="busy || !check"
                    />
                    <div>
                        <Button
                            type="submit"
                            variant="outline"
                            :disabled="busy || !check || !target"
                            >{{ $t('batches.move') }}</Button
                        >
                    </div>
                </form>
                <AlertDialog v-model:open="removing">
                    <AlertDialogTrigger as-child
                        ><Button
                            type="button"
                            variant="outline"
                            class="justify-self-start"
                            :disabled="busy || !check"
                            >{{ $t('batches.remove') }}</Button
                        ></AlertDialogTrigger
                    >
                    <AlertDialogContent>
                        <AlertDialogTitle>{{
                            $t('batches.removeTitle')
                        }}</AlertDialogTitle>
                        <AlertDialogDescription class="space-y-2">
                            <span class="block wrap-anywhere">{{
                                selectedCheckLabel
                            }}</span>
                            <span class="block">{{
                                $t('batches.removeHelp')
                            }}</span>
                        </AlertDialogDescription>
                        <BatchFeedback
                            :error="error"
                            :busy="busy"
                            :refresh="retry"
                        />
                        <div class="flex flex-wrap justify-end gap-2">
                            <AlertDialogCancel :disabled="busy">{{
                                $t('batches.cancel')
                            }}</AlertDialogCancel>
                            <Button
                                type="button"
                                variant="destructive"
                                :disabled="busy"
                                @click="membership('remove')"
                                >{{ $t('batches.remove') }}</Button
                            >
                        </div>
                    </AlertDialogContent>
                </AlertDialog>
            </section>
        </div>

        <section
            class="grid gap-4 rounded-lg border bg-card p-4"
            aria-labelledby="batch-report"
        >
            <h2 id="batch-report">{{ $t('batches.reports') }}</h2>
            <Button
                v-if="can('prepare')"
                type="button"
                class="justify-self-start"
                :disabled="busy || !checks.length"
                @click="prepare"
            >
                <Spinner v-if="busy" aria-hidden="true" />{{
                    $t('batches.prepare')
                }}
            </Button>
            <div v-if="activeReport" class="grid gap-3">
                <div class="max-w-xs">
                    <BatchSelect
                        id="batch-report-revision"
                        v-model="selectedNumber"
                        :label="$t('batches.revision')"
                        :choices="reportChoices"
                    />
                </div>
                <p class="text-sm tabular-nums text-muted-foreground">
                    {{ revisionLabel(activeReport) }} ·
                    {{ time(activeReport.generated_at) }}
                </p>
                <dl v-if="activeReport.handover" class="text-sm">
                    <dt class="text-muted-foreground">
                        {{ t('secretary.actor') }}
                    </dt>
                    <dd class="wrap-anywhere">
                        {{
                            page.props.batchHandoverNames[
                                activeReport.report_revision
                            ] ?? '—'
                        }}
                    </dd>
                </dl>
                <ReportActions
                    :key="activeReport.report_revision"
                    :batch="public_id"
                    :revision="activeReport.report_revision"
                />
            </div>
            <p v-else class="text-sm text-muted-foreground">
                {{ $t('batches.noReports') }}
            </p>
            <AlertDialog v-if="can('reopen')" v-model:open="reopening">
                <AlertDialogTrigger as-child
                    ><Button
                        type="button"
                        variant="outline"
                        class="justify-self-start"
                        :disabled="busy"
                        >{{ $t('batches.reopen') }}</Button
                    ></AlertDialogTrigger
                >
                <AlertDialogContent>
                    <AlertDialogTitle>{{
                        $t('batches.reopenTitle', { title })
                    }}</AlertDialogTitle>
                    <AlertDialogDescription>{{
                        $t('batches.reopenHelp')
                    }}</AlertDialogDescription>
                    <BatchFeedback
                        :error="error"
                        :busy="busy"
                        :refresh="retry"
                    />
                    <form class="grid gap-4" @submit.prevent="reopen">
                        <div class="grid gap-2">
                            <Label for="reopen-reason"
                                >{{ $t('batches.reason') }} *</Label
                            >
                            <Input
                                id="reopen-reason"
                                v-model="reason"
                                maxlength="500"
                                :disabled="busy"
                                required
                            />
                        </div>
                        <div class="flex flex-wrap justify-end gap-2">
                            <AlertDialogCancel :disabled="busy">{{
                                $t('batches.cancel')
                            }}</AlertDialogCancel>
                            <Button
                                variant="destructive"
                                type="submit"
                                :disabled="busy || !reason.trim()"
                                >{{ $t('batches.reopen') }}</Button
                            >
                        </div>
                    </form>
                </AlertDialogContent>
            </AlertDialog>
        </section>

        <div
            v-if="(can('submit') || can('handover')) && handovers.length"
            class="rounded-lg border bg-card p-4"
        >
            <BatchHandover
                :key="`${revision}-${effective_revision}`"
                :reports="handovers"
                :initial="can('submit')"
                :busy="busy"
                @handover="handover"
            />
        </div>
        <div
            v-if="can('amend') && publication"
            class="rounded-lg border bg-card p-4"
        >
            <BatchAmendment
                :key="publication.report.report_revision"
                :publication="publication"
                :purposes="controls.purposes"
                :busy="busy"
                @publish="amend"
            />
        </div>
        <section class="grid gap-3" aria-labelledby="batch-records">
            <h2 id="batch-records">{{ $t('batches.records') }}</h2>
            <p
                v-if="!checks.length"
                class="rounded-lg border bg-card p-4 text-muted-foreground"
            >
                {{ $t('batches.noRecords') }}
            </p>
            <template v-else>
                <div class="hidden md:block">
                    <DataTable
                        :rows="checks"
                        :columns="columns"
                        :caption="$t('batches.records')"
                        :get-row-id="(row) => row.public_id"
                    />
                </div>
                <ul class="grid gap-3 md:hidden">
                    <li
                        v-for="row in checks"
                        :key="row.public_id"
                        class="rounded-lg border bg-card p-4"
                    >
                        <p class="font-semibold">
                            {{ row.check_number }} · {{ row.member_name }}
                        </p>
                        <p class="tabular-nums">
                            {{ row.check_date }} ·
                            {{
                                row.amount_cents === null
                                    ? '—'
                                    : amount(row.amount_cents)
                            }}
                        </p>
                    </li>
                </ul>
            </template>
        </section>
    </section>
</template>
