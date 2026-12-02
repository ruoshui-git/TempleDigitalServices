<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { StatusBadge } from '@tds/design';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetClose,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import BatchSelect from '@/pages/Batches/BatchSelect.vue';
import CheckAction from './CheckAction.vue';
import Pagination from './Pagination.vue';
import VersionEvidence from './VersionEvidence.vue';
import {
    batchesUrl,
    checksUrl,
    CollectorError,
    isTyping,
    request,
    timestamp,
    type Action,
    type BatchDetail,
    type BatchOption,
    type CheckDetail,
    type GrantLink,
    type Purpose,
} from './collector';

const props = defineProps<{
    id: string;
    purposes: Purpose[];
    batches: BatchOption[];
    timeZone: string;
    shortcuts: boolean;
}>();
const emit = defineEmits<{
    close: [];
    restoreFocus: [];
    changed: [];
    select: [id: string];
}>();
const { t, locale } = useI18n();
const check = ref<CheckDetail>();
const busy = ref(false);
const loading = ref(false);
const historyLoading = ref(false);
const error = ref<CollectorError>();
const form = ref<Action>();
const version = ref<number>();
const grant = ref<GrantLink>();
const qr = ref('');
const destinationId = ref('');
let reading: AbortController | undefined;
const selectedVersion = computed(() =>
    check.value?.versions.find((item) => item.version === version.value),
);
const selectedBatch = computed(() =>
    props.batches.find(
        (batch) => batch.public_id === check.value?.batch_public_id,
    ),
);
const destinations = computed(() =>
    props.batches.filter(
        (batch) =>
            batch.status === 'open' &&
            batch.location_public_id === check.value?.location_public_id,
    ),
);
const destinationChoices = computed(() =>
    destinations.value.map((batch) => ({
        value: batch.public_id,
        label: t('batches.batchChoice', batch),
    })),
);
const destination = computed(() =>
    destinations.value.find((batch) => batch.public_id === destinationId.value),
);
watch(destinations, () => {
    if (!destination.value) destinationId.value = '';
});
const filesAllowed = computed(
    () => selectedBatch.value?.status !== 'submitted',
);
const acceptReady = computed(
    () =>
        check.value?.actions.includes('accept') &&
        check.value.custody === 'received' &&
        check.value.verification === 'verified' &&
        !(
            check.value.possible_duplicate_of_id &&
            !check.value.duplicate_dismissed
        ),
);
const operations = computed(
    () =>
        check.value?.actions.filter(
            (action) =>
                !['accept', 'receive', 'verify', 'assign_batch'].includes(
                    action,
                ),
        ) ?? [],
);

watch(
    () => props.id,
    (id) => {
        reading?.abort();
        check.value = undefined;
        error.value = undefined;
        form.value = undefined;
        grant.value = undefined;
        qr.value = '';
        destinationId.value = '';
        version.value = undefined;
        if (id) void load();
    },
);
onBeforeUnmount(() => reading?.abort());

async function load(page = 1, historyOnly = false) {
    reading?.abort();
    const controller = new AbortController();
    reading = controller;
    if (historyOnly) historyLoading.value = true;
    else loading.value = true;
    error.value = undefined;
    try {
        const { data } = await request<CheckDetail>(
            `${checksUrl}/${props.id}?page=${page}`,
            { signal: controller.signal },
        );
        if (controller.signal.aborted) return;
        if (
            !historyOnly ||
            !check.value ||
            data.revision !== check.value.revision
        ) {
            install(data);
        } else {
            check.value.history = data.history;
        }
    } catch (cause) {
        if (!controller.signal.aborted) error.value = asError(cause);
    } finally {
        if (reading === controller) {
            loading.value = false;
            historyLoading.value = false;
        }
    }
}

function install(data: CheckDetail) {
    check.value = data;
    if (!data.versions.some((item) => item.version === version.value)) {
        version.value =
            data.versions.find((item) => item.status === 'current')?.version ??
            data.versions[0]?.version;
    }
}

function asError(cause: unknown) {
    return cause instanceof CollectorError
        ? cause
        : new CollectorError('', 'E-REQUEST');
}

async function mutate(
    path: string,
    body: object | FormData,
    method: 'POST' | 'PATCH' = 'POST',
) {
    if (busy.value || !check.value || !props.id) return;
    const id = props.id;
    busy.value = true;
    error.value = undefined;
    grant.value = undefined;
    qr.value = '';
    try {
        if (path === '/grants') {
            const { data, response } = await request<GrantLink>(
                checksUrl + '/' + id + path,
                { method, body },
            );
            if (props.id !== id) return;
            await load();
            grant.value = data;
            qr.value = response.headers.get('X-TDS-Grant-QR') ?? '';
        } else {
            const { data } = await request<CheckDetail>(
                checksUrl + '/' + id + path,
                { method, body },
            );
            if (props.id !== id) return;
            install(data);
            if (
                [
                    '/purpose',
                    '/versions',
                    '/images/front',
                    '/images/back',
                ].includes(path)
            ) {
                version.value =
                    data.versions.find((item) => item.status === 'pending')
                        ?.version ??
                    data.versions.find((item) => item.status === 'current')
                        ?.version;
            }
        }
        form.value = undefined;
        toast.success(t('collector.saved'));
        void nextTick(() => document.getElementById('drawer-status')?.focus());
    } catch (cause) {
        if (props.id === id) {
            error.value = asError(cause);
            if (error.value.snapshot) {
                install(error.value.snapshot);
                form.value = undefined;
                emit('changed');
            }
        }
        return;
    } finally {
        busy.value = false;
    }
    emit('changed');
}

function start(action: Action) {
    if (!busy.value) {
        error.value = undefined;
        form.value = action;
        void nextTick(() => document.getElementById('action-heading')?.focus());
    }
}

async function assignBatch() {
    const record = check.value;
    const batch = destination.value;
    if (busy.value || !record?.actions.includes('assign_batch') || !batch)
        return;
    const id = record.public_id;
    busy.value = true;
    error.value = undefined;
    try {
        const { data } = await request<BatchDetail>(
            batchesUrl + '/' + batch.public_id + '/checks',
            {
                method: 'POST',
                body: {
                    expected_revision: batch.revision,
                    expected_check_revision: record.revision,
                    check_public_id: id,
                },
            },
        );
        if (props.id !== id) return;
        destinationId.value = '';
        form.value = undefined;
        const updated = data.checks.find((item) => item.public_id === id);
        if (updated) {
            install({
                ...record,
                ...updated,
                actions: record.actions.filter(
                    (action) => action !== 'assign_batch',
                ),
            });
        }
        await load();
        if (props.id !== id) return;
        toast.success(t('collector.batch_assigned'));
        void nextTick(() => document.getElementById('drawer-status')?.focus());
    } catch (cause) {
        if (props.id !== id) return;
        destinationId.value = '';
        await load();
        if (props.id === id) error.value = asError(cause);
    } finally {
        busy.value = false;
        emit('changed');
    }
}

function cancelAction() {
    const action = form.value;
    form.value = undefined;
    error.value = undefined;
    void nextTick(() =>
        document.getElementById('collector-action-' + action)?.focus(),
    );
}

function shortcut(event: KeyboardEvent) {
    if (
        !props.shortcuts ||
        event.defaultPrevented ||
        event.altKey ||
        event.ctrlKey ||
        event.metaKey ||
        event.shiftKey ||
        isTyping(event)
    )
        return;
    const key = event.key.toLowerCase();
    if (busy.value || form.value) {
        if (['j', 'k', 'a', 'h', '/'].includes(key)) event.stopPropagation();
        return;
    }
    if (key === 'a' && acceptReady.value && check.value) {
        event.preventDefault();
        void mutate('/transition', {
            expected_revision: check.value.revision,
            action: 'accept',
        });
    } else if (key === 'h' && check.value?.actions.includes('hold')) {
        event.preventDefault();
        start('hold');
    }
}
</script>

<template>
    <Sheet
        :open="Boolean(id)"
        @update:open="
            (open) => {
                if (!open && !busy) emit('close');
            }
        "
    >
        <SheetContent
            data-tds-audience="staff"
            class="w-full gap-0 overflow-y-auto border-l data-[state=open]:animate-none data-[state=closed]:animate-none sm:max-w-xl [&>button:last-child]:hidden"
            @close-auto-focus.prevent="emit('restoreFocus')"
            @keydown="shortcut"
        >
            <header
                class="sticky top-0 z-10 flex items-start justify-between gap-2 border-b bg-background px-4 py-3"
            >
                <div class="min-w-0">
                    <SheetTitle
                        class="break-words text-[length:var(--tds-h2-size)]"
                        >{{
                            check
                                ? t('collector.check_heading', {
                                      number: check.check_number ?? '—',
                                  })
                                : t('collector.check_detail')
                        }}</SheetTitle
                    >
                    <SheetDescription class="break-words">{{
                        check?.member_name ?? t('collector.drawer_summary')
                    }}</SheetDescription>
                </div>
                <SheetClose as-child>
                    <Button
                        type="button"
                        variant="outline"
                        size="icon"
                        :aria-label="t('collector.close')"
                        :disabled="busy"
                        ><X aria-hidden="true"
                    /></Button>
                </SheetClose>
            </header>
            <div class="grid gap-4 p-4" :aria-busy="busy || loading">
                <div
                    v-if="
                        error &&
                        (!form || Object.keys(error.fields).length === 0)
                    "
                    role="alert"
                    class="space-y-2 rounded-lg border border-destructive bg-card p-3 text-destructive"
                >
                    <p>
                        {{ error.message || t('collector.request_error') }}（{{
                            error.code
                        }}）
                    </p>
                    <Button
                        v-if="!check"
                        variant="outline"
                        type="button"
                        @click="load()"
                        >{{ t('collector.retry') }}</Button
                    >
                </div>
                <div v-if="loading" role="status" class="grid gap-3">
                    <span class="sr-only">{{ t('collector.loading') }}</span>
                    <Skeleton class="h-16 w-full" /><Skeleton
                        class="h-40 w-full"
                    /><Skeleton class="h-24 w-full" />
                </div>
                <template v-else-if="check">
                    <div id="drawer-status" tabindex="-1" class="space-y-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <StatusBadge :status="`check.${check.status}`" />
                            <StatusBadge
                                :status="`physical.${check.custody}`"
                            />
                            <span class="text-sm text-muted-foreground">{{
                                t(
                                    'collector.verification.' +
                                        check.verification,
                                )
                            }}</span>
                        </div>
                        <p
                            v-if="check.verification_note"
                            class="break-words text-sm"
                        >
                            {{ check.verification_note }}
                        </p>
                        <p class="text-sm text-muted-foreground">
                            {{ t('collector.source.' + check.source) }}
                            <template v-if="check.submitted_at">
                                ·
                                {{
                                    timestamp(
                                        check.submitted_at,
                                        locale,
                                        timeZone,
                                    )
                                }}</template
                            >
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <Button
                                v-if="
                                    check.possible_duplicate_of_id &&
                                    !check.duplicate_dismissed
                                "
                                variant="outline"
                                size="sm"
                                type="button"
                                @click="
                                    emit(
                                        'select',
                                        check.possible_duplicate_of_id,
                                    )
                                "
                                >{{ t('collector.review_duplicate') }}</Button
                            >
                            <Button
                                v-if="check.replaces_check_id"
                                variant="outline"
                                size="sm"
                                type="button"
                                @click="emit('select', check.replaces_check_id)"
                                >{{ t('collector.predecessor') }}</Button
                            >
                            <Button
                                v-if="check.batch_public_id"
                                as-child
                                variant="outline"
                                size="sm"
                                class="h-auto min-h-8 max-w-full whitespace-normal text-start wrap-anywhere"
                                ><Link
                                    :href="
                                        batchesUrl + '/' + check.batch_public_id
                                    "
                                    >{{
                                        selectedBatch
                                            ? t(
                                                  'batches.batchChoice',
                                                  selectedBatch,
                                              )
                                            : t('collector.batches')
                                    }}</Link
                                ></Button
                            >
                            <Button
                                v-else-if="
                                    check.actions.includes('assign_batch') &&
                                    !destinationChoices.length
                                "
                                as-child
                                variant="outline"
                                size="sm"
                                ><Link :href="batchesUrl">{{
                                    t('collector.batches')
                                }}</Link></Button
                            >
                        </div>
                        <p
                            v-if="!filesAllowed"
                            class="text-sm text-muted-foreground"
                        >
                            {{ t('collector.batch_files') }}
                        </p>
                    </div>
                    <section
                        v-if="check.actions.length"
                        class="space-y-2"
                        :aria-label="t('collector.review_actions')"
                    >
                        <h2 class="font-semibold">
                            {{ t('collector.review_actions') }}
                        </h2>
                        <div class="flex flex-wrap gap-2">
                            <Button
                                v-if="check.actions.includes('receive')"
                                variant="outline"
                                type="button"
                                size="sm"
                                :disabled="busy"
                                @click="
                                    mutate('/custody', {
                                        expected_revision: check.revision,
                                        action: 'receive',
                                    })
                                "
                                ><Spinner v-if="busy" aria-hidden="true" />{{
                                    t('collector.actions.receive')
                                }}</Button
                            >
                            <Button
                                v-if="
                                    check.actions.includes('verify') &&
                                    check.verification !== 'verified'
                                "
                                variant="outline"
                                type="button"
                                size="sm"
                                :disabled="busy"
                                @click="
                                    mutate('/verification', {
                                        expected_revision: check.revision,
                                        verification: 'verified',
                                        note: null,
                                    })
                                "
                                >{{ t('collector.actions.verify') }}</Button
                            >
                            <Button
                                v-if="
                                    check.actions.includes('verify') &&
                                    check.verification !== 'discrepancy'
                                "
                                id="collector-action-verify"
                                type="button"
                                size="sm"
                                variant="outline"
                                :disabled="busy"
                                @click="start('verify')"
                                >{{
                                    t('collector.actions.discrepancy')
                                }}</Button
                            >
                            <Button
                                v-if="check.actions.includes('accept')"
                                type="button"
                                size="sm"
                                :disabled="busy || !acceptReady"
                                :aria-keyshortcuts="shortcuts ? 'A' : undefined"
                                @click="
                                    mutate('/transition', {
                                        expected_revision: check.revision,
                                        action: 'accept',
                                    })
                                "
                                ><Spinner v-if="busy" aria-hidden="true" />{{
                                    t('collector.actions.accept')
                                }}</Button
                            >
                            <Button
                                v-for="action in operations"
                                :id="'collector-action-' + action"
                                :key="action"
                                type="button"
                                size="sm"
                                :variant="
                                    ['return', 'cancel'].includes(action)
                                        ? 'destructive'
                                        : 'outline'
                                "
                                :disabled="busy"
                                :aria-expanded="form === action"
                                :aria-keyshortcuts="
                                    action === 'hold' && shortcuts
                                        ? 'H'
                                        : undefined
                                "
                                @click="start(action)"
                                >{{ t('collector.actions.' + action) }}</Button
                            >
                            <Button
                                v-if="check.status === 'replacement_required'"
                                as-child
                                size="sm"
                                variant="outline"
                                ><Link
                                    :href="
                                        checksUrl +
                                        '/new#replacement=' +
                                        check.public_id +
                                        '&location=' +
                                        check.location_public_id
                                    "
                                    >{{
                                        t('collector.staff_replacement')
                                    }}</Link
                                ></Button
                            >
                        </div>
                        <p
                            v-if="
                                check.actions.includes('accept') && !acceptReady
                            "
                            class="text-sm text-muted-foreground"
                        >
                            {{ t('collector.accept_guard') }}
                        </p>
                        <CheckAction
                            v-if="form"
                            :key="check.public_id + form + check.revision"
                            :action="form"
                            :check="check"
                            :purposes="purposes"
                            :busy="busy"
                            :errors="error?.fields ?? {}"
                            @cancel="cancelAction"
                            @submit="mutate"
                        />
                        <template
                            v-if="
                                !form && check.actions.includes('assign_batch')
                            "
                        >
                            <form
                                v-if="destinationChoices.length"
                                class="grid gap-2"
                                @submit.prevent="assignBatch"
                            >
                                <BatchSelect
                                    id="drawer-destination-batch"
                                    v-model="destinationId"
                                    :choices="destinationChoices"
                                    :label="t('batches.destination')"
                                    :disabled="busy"
                                />
                                <Button
                                    type="submit"
                                    size="sm"
                                    class="justify-self-start"
                                    :disabled="busy || !destination"
                                    >{{ t('collector.assign_batch') }}</Button
                                >
                            </form>
                            <p v-else class="text-sm text-muted-foreground">
                                {{ t('collector.no_batch_destinations') }}
                            </p>
                        </template>
                    </section>
                    <section
                        v-if="grant"
                        class="grid justify-items-start gap-2 rounded-lg border bg-card p-3"
                        aria-live="polite"
                    >
                        <h2 class="font-semibold">
                            {{ t('collector.grant_heading') }}
                        </h2>
                        <p class="text-sm">
                            {{
                                t('collector.grant_expiry', {
                                    expiry: timestamp(
                                        grant.expires_at,
                                        locale,
                                        timeZone,
                                    ),
                                })
                            }}
                        </p>
                        <img
                            v-if="qr"
                            :src="'data:image/png;base64,' + qr"
                            :alt="t('collector.grant_qr')"
                            width="180"
                            height="180"
                        />
                        <a
                            :href="grant.url"
                            class="break-all text-primary underline"
                            target="_blank"
                            rel="noreferrer"
                            >{{ grant.url }}</a
                        >
                        <Button
                            variant="outline"
                            size="sm"
                            type="button"
                            @click="
                                grant = undefined;
                                qr = '';
                            "
                            >{{ t('collector.hide_grant') }}</Button
                        >
                    </section>
                    <section v-if="selectedVersion" class="grid gap-3">
                        <label
                            class="flex flex-wrap items-center gap-2 font-semibold"
                            for="check-version"
                            >{{ t('collector.versions') }}
                            <select
                                id="check-version"
                                v-model="version"
                                class="h-9 rounded-md border bg-card px-2 font-normal"
                            >
                                <option
                                    v-for="item in check.versions"
                                    :key="item.version"
                                    :value="item.version"
                                >
                                    {{
                                        t('collector.version', {
                                            version: item.version,
                                        })
                                    }}
                                    ·
                                    {{
                                        t(
                                            'collector.version_status.' +
                                                item.status,
                                        )
                                    }}
                                </option>
                            </select>
                        </label>
                        <VersionEvidence
                            :id="id"
                            :key="
                                selectedVersion.version + ':' + check.revision
                            "
                            :version="selectedVersion"
                            :purposes="purposes"
                            :required="check.required"
                            :files-allowed="filesAllowed"
                            :time-zone="timeZone"
                        />
                    </section>
                    <section class="space-y-2" :aria-busy="historyLoading">
                        <h2 class="font-semibold">
                            {{ t('collector.history') }}
                        </h2>
                        <p
                            v-if="historyLoading"
                            role="status"
                            class="text-sm text-muted-foreground"
                        >
                            {{ t('collector.loading') }}
                        </p>
                        <p
                            v-else-if="!check.history.items.length"
                            class="text-sm text-muted-foreground"
                        >
                            {{ t('collector.no_history') }}
                        </p>
                        <ol
                            v-else
                            class="divide-y rounded-lg border bg-card px-3"
                        >
                            <li
                                v-for="event in check.history.items"
                                :key="event.seq"
                                class="space-y-1 py-2"
                            >
                                <div
                                    class="flex flex-wrap justify-between gap-x-3"
                                >
                                    <span class="font-medium">{{
                                        t(
                                            'collector.event.' +
                                                event.action.split('.').at(-1)!,
                                        )
                                    }}</span>
                                    <time
                                        class="text-sm text-muted-foreground"
                                        >{{
                                            timestamp(
                                                event.created_at,
                                                locale,
                                                timeZone,
                                            )
                                        }}</time
                                    >
                                </div>
                                <p
                                    v-if="event.reason"
                                    class="break-words text-sm"
                                >
                                    {{ event.reason }}
                                </p>
                                <p
                                    v-if="event.affected_fields?.length"
                                    class="text-sm text-muted-foreground"
                                >
                                    {{
                                        event.affected_fields
                                            .map((field) =>
                                                t('collector.fields.' + field),
                                            )
                                            .join(' · ')
                                    }}
                                </p>
                            </li>
                        </ol>
                        <Pagination
                            :page="check.history.page"
                            :per-page="check.history.per_page"
                            :total="check.history.total"
                            :busy="historyLoading"
                            @change="load($event, true)"
                        />
                    </section>
                </template>
            </div>
        </SheetContent>
    </Sheet>
</template>
