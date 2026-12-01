<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { DataTable, StatusBadge } from '@tds/design';
import type { ColumnDef } from '@tanstack/vue-table';
import { computed, h, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import BatchFeedback from './BatchFeedback.vue';
import BatchFields from './BatchFields.vue';
import BatchSelect from './BatchSelect.vue';
import { useBatchAction, useBatchDisplay } from './batch-ui';
import type { LocationChoice } from './batch-ui';
import type {
    BatchDetail,
    BatchInput,
    BatchRow,
    Page,
} from '../../../../../../docs/project/contracts/contracts';

const props = defineProps<Page<BatchRow> & { secretary?: boolean }>();
const page = usePage<{ batchLocations: LocationChoice[] }>();
const { t } = useI18n();
const { amount, time, range } = useBatchDisplay();
const list = computed(() =>
    props.secretary ? '/secretary/batches' : '/collector/batches',
);
const title = computed(() =>
    t(props.secretary ? 'secretary.title' : 'batches.title'),
);
const locations = computed(() => page.props.batchLocations ?? []);
const query = computed(() => new URLSearchParams(page.url.split('?')[1]));
const filters = reactive({
    q: '',
    status: '*',
    location_id: '*',
    date_from: '',
    date_to: '',
});
const sort = ref('-created_at');
const filtering = ref(false);
const creating = ref(false);
const { run, busy, error, fields } = useBatchAction();

watch(
    query,
    (params) => {
        for (const key of Object.keys(filters) as Array<keyof typeof filters>) {
            filters[key] =
                params.get(`filter[${key}]`) ??
                (key === 'status' || key === 'location_id' ? '*' : '');
        }
        sort.value = params.get('sort') ?? '-created_at';
    },
    { immediate: true },
);

const locationChoices = computed(() => [
    { value: '*', label: t('batches.all') },
    ...locations.value.map(({ public_id, name }) => ({
        value: public_id,
        label: name,
    })),
]);
const sortChoices = computed(() =>
    [
        '-created_at',
        'created_at',
        'title',
        'code',
        'status',
        '-amount_cents',
        'amount_cents',
        '-submitted_at',
    ].map((value) => ({ value, label: t('batches.sort_' + value) })),
);
const statuses = computed(() => [
    { value: '*', label: t('batches.all') },
    ...['open', 'prepared', 'submitted'].map((value) => ({
        value,
        label: t('batches.status_' + value),
    })),
]);

const columns = computed<ColumnDef<BatchRow>[]>(() => [
    {
        accessorKey: 'title',
        header: t('batches.batchTitle'),
        cell: ({ row }) =>
            h(
                Link,
                {
                    href: `${list.value}/${row.original.public_id}`,
                    class: 'font-semibold text-primary underline underline-offset-4',
                },
                () => row.original.title,
            ),
    },
    { accessorKey: 'code', header: t('batches.sort_code') },
    {
        accessorKey: 'status',
        header: t('batches.status'),
        cell: ({ row }) =>
            h(StatusBadge, { status: `batch.${row.original.status}` }),
    },
    {
        id: 'location',
        header: t('batches.location_public_id'),
        accessorFn: (row) =>
            locations.value.find(
                (location) => location.public_id === row.location_public_id,
            )?.name ?? '—',
    },
    {
        id: 'dates',
        header: t('batches.dates'),
        accessorFn: (row) => range(row.totals),
    },
    {
        id: 'count',
        header: t('batches.count'),
        accessorFn: (row) => row.totals.count,
    },
    {
        id: 'amount',
        header: () =>
            h(
                'span',
                { class: 'ml-auto w-full text-right' },
                t('batches.amount'),
            ),
        accessorFn: (row) => row.totals.amount_cents,
        cell: ({ row }) =>
            h(
                'span',
                { class: 'block text-right tabular-nums' },
                amount(row.original.totals.amount_cents),
            ),
    },
    {
        id: 'handover',
        header: t('batches.submittedAt'),
        accessorFn: (row) => row.submitted_at,
        cell: ({ row }) =>
            h(
                'span',
                { class: 'tabular-nums' },
                time(row.original.submitted_at),
            ),
    },
]);

function filter() {
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries(filters)) {
        if (value && value !== '*') params.set(`filter[${key}]`, value);
    }
    params.set('sort', sort.value);
    router.get(
        `${list.value}?${params}`,
        {},
        {
            preserveState: true,
            onStart: () => {
                filtering.value = true;
            },
            onFinish: () => {
                filtering.value = false;
            },
        },
    );
}

function pageUrl(target: number) {
    const params = new URLSearchParams(query.value);
    params.set('page', String(target));
    return `${list.value}?${params}`;
}

function create(data: BatchInput) {
    return run<BatchDetail>(list.value, { data }, (batch) =>
        router.visit(`${list.value}/${batch.public_id}`),
    );
}
</script>

<template>
    <Head :title="title" />
    <section class="mx-auto grid w-full max-w-7xl gap-6 px-4 py-6 md:px-8">
        <header
            class="flex flex-wrap items-end justify-between gap-4 border-b pb-4"
        >
            <div class="grid gap-2">
                <nav
                    v-if="!secretary || $page.props.auth.user.role === 'admin'"
                    :aria-label="$t('batches.navigation')"
                    class="flex flex-wrap gap-4 text-sm"
                >
                    <Link
                        v-if="!secretary"
                        href="/collector/checks"
                        class="text-primary underline"
                        >{{ $t('batches.collector') }}</Link
                    >
                    <Link
                        v-if="$page.props.auth.user.role === 'admin'"
                        :href="
                            secretary
                                ? '/collector/batches'
                                : '/secretary/batches'
                        "
                        class="text-primary underline"
                    >
                        {{
                            $t(secretary ? 'batches.title' : 'secretary.title')
                        }}
                    </Link>
                </nav>
                <h1>{{ title }}</h1>
                <p class="text-muted-foreground">
                    {{
                        $t(
                            secretary
                                ? 'secretary.listDescription'
                                : 'batches.listDescription',
                        )
                    }}
                </p>
            </div>
            <Button
                v-if="
                    !secretary && locations.some((location) => location.active)
                "
                :aria-expanded="creating"
                aria-controls="create-batch"
                @click="creating = !creating"
            >
                {{ $t(creating ? 'batches.close' : 'batches.create') }}
            </Button>
        </header>

        <section
            v-if="creating"
            id="create-batch"
            class="grid max-w-2xl gap-4 rounded-lg border bg-card p-4"
            :aria-label="$t('batches.create')"
        >
            <h2>{{ $t('batches.create') }}</h2>
            <BatchFeedback :error="error" :fields="fields" />
            <BatchFields
                :locations="locations"
                :busy="busy"
                :fields="fields"
                @save="create"
            />
        </section>

        <form
            class="grid items-end gap-4 rounded-lg border bg-card p-4 sm:grid-cols-2 lg:grid-cols-4"
            @submit.prevent="filter"
        >
            <div class="grid gap-2">
                <Label for="batch-q">{{ $t('batches.search') }}</Label>
                <Input
                    id="batch-q"
                    v-model="filters.q"
                    type="search"
                    maxlength="120"
                />
            </div>
            <BatchSelect
                id="batch-location-filter"
                v-model="filters.location_id"
                :label="$t('batches.location_public_id')"
                :choices="locationChoices"
            />
            <div class="grid gap-2">
                <Label for="batch-date-from">{{ $t('batches.from') }}</Label>
                <Input
                    id="batch-date-from"
                    v-model="filters.date_from"
                    type="date"
                />
            </div>
            <div class="grid gap-2">
                <Label for="batch-date-to">{{ $t('batches.to') }}</Label>
                <Input
                    id="batch-date-to"
                    v-model="filters.date_to"
                    type="date"
                />
            </div>
            <BatchSelect
                v-if="!secretary"
                id="batch-status-filter"
                v-model="filters.status"
                :label="$t('batches.status')"
                :choices="statuses"
            />
            <BatchSelect
                id="batch-sort"
                v-model="sort"
                :label="$t('batches.sort')"
                :choices="sortChoices"
            />
            <div class="flex flex-wrap gap-2">
                <Button type="submit" variant="outline" :disabled="filtering">{{
                    $t('batches.filter')
                }}</Button>
                <Button as-child variant="ghost"
                    ><Link :href="list">{{ $t('batches.clear') }}</Link></Button
                >
            </div>
            <ul
                v-if="Object.keys($page.props.errors).length"
                role="alert"
                class="list-disc pl-5 text-sm text-destructive sm:col-span-2"
            >
                <li v-for="(message, field) in $page.props.errors" :key="field">
                    {{ message }}
                </li>
            </ul>
        </form>

        <div v-if="filtering" class="grid gap-3">
            <p role="status" class="text-sm text-muted-foreground">
                {{ $t('batches.working') }}
            </p>
            <Skeleton
                v-for="row in 3"
                :key="row"
                class="h-9 w-full"
                aria-hidden="true"
            />
        </div>
        <p
            v-else-if="!items.length"
            class="rounded-lg border bg-card px-4 py-8 text-center text-muted-foreground"
        >
            {{ $t(secretary ? 'secretary.empty' : 'batches.empty') }}
        </p>
        <template v-else>
            <div class="hidden md:block">
                <DataTable
                    :rows="items"
                    :columns="columns"
                    :caption="title"
                    :get-row-id="(row) => row.public_id"
                />
            </div>
            <ul class="grid gap-3 md:hidden">
                <li
                    v-for="row in items"
                    :key="row.public_id"
                    class="grid gap-2 rounded-lg border bg-card p-4"
                >
                    <Link
                        :href="`${list}/${row.public_id}`"
                        class="font-semibold text-primary underline underline-offset-4"
                        >{{ row.title }}</Link
                    >
                    <p class="text-sm tabular-nums text-muted-foreground">
                        {{ t('batches.sort_code') }} · {{ row.code }}
                    </p>
                    <div><StatusBadge :status="`batch.${row.status}`" /></div>
                    <p class="tabular-nums">
                        {{
                            $t('batches.countValue', {
                                count: row.totals.count,
                            })
                        }}
                        · {{ amount(row.totals.amount_cents) }} ·
                        {{ range(row.totals) }}
                    </p>
                </li>
            </ul>
        </template>
        <nav
            v-if="props.page > 1 || props.page * per_page < total"
            :aria-label="$t('batches.pagination')"
            class="flex flex-wrap items-center gap-3"
        >
            <Button v-if="props.page > 1" as-child variant="outline"
                ><Link :href="pageUrl(props.page - 1)">{{
                    $t('batches.previous')
                }}</Link></Button
            >
            <span class="tabular-nums">{{
                $t('batches.page', { page: props.page })
            }}</span>
            <Button
                v-if="props.page * per_page < total"
                as-child
                variant="outline"
                ><Link :href="pageUrl(props.page + 1)">{{
                    $t('batches.next')
                }}</Link></Button
            >
        </nav>
    </section>
</template>
