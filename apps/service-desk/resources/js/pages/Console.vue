<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    watch,
} from 'vue';
import { useI18n } from 'vue-i18n';
import { StatusBadge } from '@tds/design';
import { TriangleAlert } from '@lucide/vue';
import { Badge } from '@/components/ui/badge';
import DeskMirror from '@/components/desk/DeskMirror.vue';
import GuidedPanel from '@/components/desk/guided/GuidedPanel.vue';
import RegistrationFieldsView from '@/components/desk/guided/RegistrationFieldsView.vue';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { createDeskPoll, DeskRequestError, deskRequest } from '@/lib/desk';
import { deskTime, readDeskPage } from '@/lib/deskPage';
import type {
    CompleteExternal,
    ConsolePage,
    DraftSnapshot,
    ExternalApp,
    Page,
    Pairing,
    Present,
    SessionEvent,
    SessionState,
    ViewScreen,
    Workstation,
} from '@/lib/desk';

const props = defineProps<ConsolePage>();
const { t, locale } = useI18n();
const page = usePage();
const admin = computed(() => page.props.auth.user?.role === 'admin');
const stations = shallowRef(props.workstations);
const selected = ref(props.selected_workstation_id ?? '');
const station = computed(() =>
    stations.value.find((item) => item.public_id === selected.value),
);
const active = computed(() => station.value?.active_session);
const lastSeen = computed(() =>
    station.value?.last_seen_at
        ? deskTime(station.value.last_seen_at, locale.value)
        : null,
);
const state = shallowRef<SessionState | null>(null);
const draft = shallowRef<DraftSnapshot | null>(null);
const busy = ref(false);
const error = ref('');
const pollFailed = ref(false);
const stationName = ref('');
const pairing = shallowRef<Pairing | null>(null);
const intervention = ref('');
const confirmation = ref<'end' | 'reset' | 'revoke' | 'takeover' | null>(null);
const choices = [
    'welcome',
    'waiting',
    'text',
    'document',
    'info_request',
    'confirmation',
    'external_app',
    'completion',
] as const;
const type = ref<(typeof choices)[number]>('text');

const headingZh = ref('');
const headingEn = ref('');
const bodyZh = ref('');
const bodyEn = ref('');
const asset = ref('');
const externalKey = ref('');
const externalApps = shallowRef<ExternalApp[]>([]);
const externalListFailed = ref(false);
const externalListRequest = new AbortController();
const activeExternalApps = computed(() =>
    externalApps.value.filter((item) => item.status === 'active'),
);
const externalScreen = computed(() => {
    const screen = state.value?.kiosk.screen;
    return screen?.type === 'external_app' ? screen : null;
});
const mockScreenId = computed(() =>
    externalScreen.value?.payload.app_key === 'mock-form' &&
    externalScreen.value.payload.phase === 'return_pending'
        ? externalScreen.value.screen_id
        : null,
);
const completedScreen = ref<string | null>(null);
let etag: string | null = null;

const titleNeeded = computed(
    () => !['welcome', 'waiting', 'external_app'].includes(type.value),
);
const bodyNeeded = computed(() =>
    ['waiting', 'text', 'confirmation', 'completion'].includes(type.value),
);
const needsReason = computed(() =>
    Boolean(admin.value && active.value && !active.value.own),
);
const visibleDraft = computed(() => {
    const current = state.value;
    return draft.value?.screen_id === current?.kiosk.screen.screen_id
        ? (draft.value?.draft ?? null)
        : (current?.draft.draft ?? null);
});
const recorded = computed(() => state.value?.response);
const mirror = computed<Extract<ViewScreen, { mode: 'mirror' }> | null>(() => {
    const screen = state.value?.kiosk.screen;
    return screen
        ? {
              mode: 'mirror',
              screen,
              draft: visibleDraft.value,
              response:
                  recorded.value?.screen_id === screen.screen_id
                      ? recorded.value.value
                      : null,
          }
        : null;
});
const canControl = computed(() => active.value?.own || admin.value);

const poll = createDeskPoll(async (signal) => {
    try {
        const list: Workstation[] = await (
            await deskRequest('/console/workstations', { signal })
        ).json();
        if (signal.aborted) return;
        stations.value = list;
        const id = active.value?.public_id;
        if (id) {
            if (state.value?.session.public_id !== id) {
                state.value = null;
                draft.value = null;
                etag = null;
            }
            const response = await deskRequest(
                `/console/sessions/${id}/state`,
                {
                    signal,
                    etag: state.value?.session.public_id === id ? etag : null,
                },
            );
            const next: SessionState | null =
                response.status === 304 ? null : await response.json();
            if (signal.aborted || active.value?.public_id !== id) return;
            if (next) state.value = next;
            etag = response.headers.get('ETag');
        } else {
            state.value = null;
            draft.value = null;
            etag = null;
        }
        pollFailed.value = false;
    } catch (failure) {
        if (!signal.aborted || signal.reason === 'timeout') {
            pollFailed.value = true;
            throw failure;
        }
    }
});

const draftScope = computed(() => {
    const current = state.value;
    if (
        current?.kiosk.screen.type !== 'info_request' ||
        current.session.public_id !== active.value?.public_id
    )
        return null;
    return current.kiosk.screen.screen_id;
});
const draftPoll = createDeskPoll(async (signal) => {
    const id = active.value?.public_id;
    const screenId = draftScope.value;
    if (!id || !screenId) return;
    const snapshot: DraftSnapshot = await (
        await deskRequest(`/console/sessions/${id}/draft`, { signal })
    ).json();
    if (
        !signal.aborted &&
        screenId === draftScope.value &&
        snapshot.screen_id === screenId
    )
        draft.value = snapshot;
});
watch(draftScope, (screenId) => {
    draft.value = null;
    if (screenId) draftPoll.restart();
    else draftPoll.pause();
});

watch(selected, (id) => {
    const url = new URL(window.location.href);
    url.searchParams.set('workstation', id);
    router.replace({
        url: url.pathname + url.search,
        preserveState: true,
        preserveScroll: true,
    });

    state.value = null;
    draft.value = null;
    pairing.value = null;
    error.value = '';
    intervention.value = '';
    etag = null;
    poll.restart();
});

async function loadExternalApps() {
    try {
        const result = await readDeskPage<{ apps: ExternalApp[] }>(
            '/console/external-apps',
            'External/Settings',
            ['apps'],
            page.version,
            externalListRequest.signal,
        );
        externalApps.value = result.apps;
        externalKey.value = activeExternalApps.value[0]?.key ?? '';
    } catch {
        if (!externalListRequest.signal.aborted)
            externalListFailed.value = true;
    }
}

watch(
    [mockScreenId, () => state.value?.event_seq],
    async ([screenId], _, cleanup) => {
        if (!screenId || completedScreen.value === screenId) return;
        const controller = new AbortController();
        cleanup(() => controller.abort());
        try {
            const result = await readDeskPage<{ timeline: Page<SessionEvent> }>(
                `${sessionPath()}?per_page=1&filter[type]=external.completed`,
                'History/Show',
                ['timeline'],
                page.version,
                controller.signal,
            );
            const event = result.timeline.items[0];
            if (
                !controller.signal.aborted &&
                event?.type === 'external.completed' &&
                event.data.screen_id === screenId
            )
                completedScreen.value = screenId;
        } catch {
            // The completion command remains safe to repeat if the timeline is unavailable.
        }
    },
);

onMounted(() => {
    poll.restart();
    void loadExternalApps();
});
function setPaletteOpen(open: boolean) {
    // The select list is teleported outside the Inertia application.
    document.getElementById('app')?.toggleAttribute('inert', open);
}

onBeforeUnmount(() => {
    setPaletteOpen(false);
    poll.pause();
    draftPoll.pause();
    externalListRequest.abort();
});

const path = () => `/console/workstations/${station.value?.public_id}`;
const sessionPath = () => `/console/sessions/${active.value?.public_id}`;

async function operate(action: () => Promise<void>) {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    poll.pause();
    try {
        await action();
    } catch (failure) {
        error.value =
            failure instanceof DeskRequestError && failure.message
                ? [failure.message, failure.detail?.code]
                      .filter(Boolean)
                      .join(' · ')
                : t('desk.networkError');
    } finally {
        busy.value = false;
        etag = null;
        poll.restart();
    }
}

function updateStation(current: Workstation) {
    stations.value = [
        ...stations.value.filter(
            (item) => item.public_id !== current.public_id,
        ),
        current,
    ].sort((a, b) => a.public_id.localeCompare(b.public_id));
}

function keepSession(next: SessionState) {
    state.value = next;
    if (station.value)
        updateStation({
            ...station.value,
            generation: next.session.generation,
            active_session: {
                public_id: next.session.public_id,
                revision: next.session.revision,
                own:
                    page.props.auth.user?.public_id.toUpperCase() ===
                    next.session.employee_public_id,
            },
        });
    draft.value = next.draft;
}

function addStation() {
    void operate(async () => {
        const result = await deskRequest('/console/workstations', {
            method: 'POST',
            data: { name: stationName.value },
        });
        const next: Workstation = await result.json();
        updateStation(next);
        selected.value = next.public_id;
        stationName.value = '';
    });
}

function issuePairing() {
    void operate(async () => {
        pairing.value = await (
            await deskRequest(`${path()}/pairings`, { method: 'POST' })
        ).json();
    });
}

function start() {
    void operate(async () => {
        const result = await deskRequest(`${path()}/sessions`, {
            method: 'POST',
            data: { expected_generation: station.value?.generation },
        });
        keepSession(await result.json());
    });
}

function definePresentation(): Present | null {
    const revision = active.value?.revision;
    if (!revision) return null;
    const base = {
        expected_revision: revision,
        reason: intervention.value || null,
    };
    const heading = { zh: headingZh.value, en: headingEn.value };
    const body = { zh: bodyZh.value, en: bodyEn.value };
    switch (type.value) {
        case 'welcome':
            return { ...base, type: type.value, payload: {} };
        case 'waiting':
            return {
                ...base,
                type: type.value,
                payload: { message: body.zh || body.en ? body : null },
            };
        case 'document':
            return {
                ...base,
                type: type.value,
                payload: { document_public_id: asset.value, title: heading },
            };
        case 'external_app':
            return {
                ...base,
                type: type.value,
                payload: { app_key: externalKey.value },
            };
        case 'info_request':
            return {
                ...base,
                type: type.value,
                payload: { heading, prefill: { name: null, phone: null } },
            };
        default:
            return { ...base, type: type.value, payload: { heading, body } };
    }
}

function present() {
    const data = definePresentation();
    if (!data) return;
    void operate(async () => {
        const result = await deskRequest(`${sessionPath()}/screen`, {
            method: 'POST',
            data,
        });
        keepSession(await result.json());
    });
}

function completeExternal() {
    const current = state.value;
    const screenId = mockScreenId.value;
    if (!current || !screenId) return;
    const data: CompleteExternal = {
        expected_revision: current.session.revision,
        reason: intervention.value || null,
        screen_id: screenId,
    };
    void operate(async () => {
        const result = await deskRequest(
            `${sessionPath()}/external-completion`,
            {
                method: 'POST',
                data,
            },
        );
        keepSession(await result.json());
        completedScreen.value = screenId;
    });
}

function finish() {
    const action = confirmation.value;
    confirmation.value = null;
    if (!action) return;
    void operate(async () => {
        const expected_revision = active.value?.revision ?? null;
        const reason = intervention.value || null;
        const expected_generation = station.value?.generation;
        if (action === 'revoke') {
            await deskRequest(`${path()}/pairing`, { method: 'DELETE' });
            pairing.value = null;
            return;
        }
        if (action === 'takeover') {
            const result = await deskRequest(`${path()}/takeover`, {
                method: 'POST',
                data: { expected_revision, expected_generation, reason },
            });
            keepSession(await result.json());
        } else {
            const result = await deskRequest(
                action === 'end' ? `${sessionPath()}/end` : `${path()}/reset`,
                {
                    method: 'POST',
                    data:
                        action === 'end'
                            ? { expected_revision, reason }
                            : {
                                  expected_generation,
                                  expected_revision,
                                  reason,
                              },
                },
            );
            updateStation((await result.json()).workstation);
            state.value = null;
            draft.value = null;
        }
        intervention.value = '';
    });
}
</script>

<template>
    <Head :title="t('desk.console')" />
    <div class="space-y-6 p-4 sm:p-6">
        <header
            class="sticky top-0 z-10 flex flex-wrap items-end gap-4 rounded-lg border bg-card p-4"
        >
            <div class="me-auto space-y-2">
                <h1>{{ t('desk.console') }}</h1>
                <nav
                    class="flex flex-wrap gap-x-4 gap-y-1 text-sm"
                    :aria-label="t('desk.console')"
                >
                    <Link
                        href="/console/sessions"
                        class="underline underline-offset-4"
                        >{{ t('history.title') }}</Link
                    >
                    <Link
                        href="/console/external-apps"
                        class="underline underline-offset-4"
                        >{{ t('external.settings') }}</Link
                    >
                </nav>
            </div>
            <div v-if="stations.length" class="space-y-1">
                <Label for="desk-workstation">{{
                    t('desk.workstation')
                }}</Label>
                <Select v-model="selected" :disabled="busy">
                    <SelectTrigger id="desk-workstation" class="min-w-48"
                        ><SelectValue
                    /></SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="item in stations"
                            :key="item.public_id"
                            :value="item.public_id"
                            >{{ item.name }}</SelectItem
                        >
                    </SelectContent>
                </Select>
            </div>
            <Badge
                v-if="station?.presence === 'stale'"
                variant="secondary"
                class="bg-tds-warning-tint text-tds-warning"
            >
                <TriangleAlert aria-hidden="true" /> {{ t('desk.stale') }}
            </Badge>
            <StatusBadge v-else-if="station" :status="station.presence" />
            <small v-if="lastSeen" class="text-muted-foreground">
                {{ t('desk.lastSeen') }}
                <time :datetime="lastSeen.iso">{{ lastSeen.label }}</time>
            </small>
        </header>

        <p v-if="error" role="alert" class="text-destructive">{{ error }}</p>
        <p v-if="pollFailed" role="status" class="text-muted-foreground">
            {{ t('desk.networkError') }}
        </p>
        <div class="grid items-start gap-6 lg:grid-cols-2">
            <section
                class="space-y-6 rounded-[var(--tds-radius-panel)] border bg-card p-4 sm:p-6"
            >
                <div v-if="station" class="space-y-4">
                    <h2>{{ t('desk.session') }}</h2>
                    <div v-if="active && !canControl">
                        <p>{{ t('desk.occupied') }}</p>
                    </div>
                    <div v-if="admin && active" class="space-y-2">
                        <Label for="desk-reason"
                            >{{ t('desk.reason') }}
                            {{ needsReason ? '*' : t('desk.optional') }}</Label
                        >
                        <Input
                            id="desk-reason"
                            v-model="intervention"
                            maxlength="500"
                        />
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-if="!active"
                            :disabled="busy"
                            @click="start"
                            >{{ t('desk.start') }}</Button
                        >
                        <Button
                            v-if="active && canControl"
                            :disabled="
                                busy || (needsReason && !intervention.trim())
                            "
                            variant="destructive"
                            @click="confirmation = 'end'"
                            >{{ t('desk.end') }}</Button
                        >
                        <Button
                            v-if="!active || canControl"
                            :disabled="
                                busy || (needsReason && !intervention.trim())
                            "
                            variant="destructive"
                            @click="confirmation = 'reset'"
                            >{{ t('desk.reset') }}</Button
                        >
                        <Button
                            v-if="admin && active"
                            :disabled="busy || !intervention.trim()"
                            variant="outline"
                            @click="confirmation = 'takeover'"
                            >{{ t('desk.takeover') }}</Button
                        >
                    </div>
                </div>
                <p v-else>{{ t('desk.noStations') }}</p>

                <GuidedPanel
                    v-if="state && canControl"
                    :key="state.session.public_id"
                    :state="state"
                    :busy="busy"
                    :admin="admin"
                    :reason="intervention"
                    :needs-reason="needsReason"
                    :operate="operate"
                    @updated="keepSession"
                />

                <form
                    v-if="active?.public_id && canControl"
                    class="space-y-4 border-t pt-4"
                    @submit.prevent="present"
                >
                    <h2>{{ t('desk.present') }}</h2>
                    <div class="space-y-1">
                        <Label for="desk-screen-type">{{
                            t('desk.screenType')
                        }}</Label>
                        <Select
                            v-model="type"
                            :disabled="busy"
                            @update:open="setPaletteOpen"
                        >
                            <SelectTrigger id="desk-screen-type"
                                ><SelectValue
                            /></SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="choice in choices"
                                    :key="choice"
                                    :value="choice"
                                    >{{
                                        t('desk.screens.' + choice)
                                    }}</SelectItem
                                >
                            </SelectContent>
                        </Select>
                    </div>
                    <div
                        v-if="titleNeeded || bodyNeeded"
                        class="grid gap-4 sm:grid-cols-2"
                    >
                        <template v-if="titleNeeded">
                            <div class="space-y-1">
                                <Label for="desk-heading-zh"
                                    >{{ t('desk.headingZh') }} *</Label
                                >
                                <Input
                                    id="desk-heading-zh"
                                    v-model="headingZh"
                                    maxlength="120"
                                    required
                                />
                            </div>
                            <div class="space-y-1">
                                <Label for="desk-heading-en"
                                    >{{ t('desk.headingEn') }} *</Label
                                >
                                <Input
                                    id="desk-heading-en"
                                    v-model="headingEn"
                                    maxlength="120"
                                    required
                                />
                            </div>
                        </template>
                        <template v-if="bodyNeeded">
                            <div class="space-y-1">
                                <Label for="desk-body-zh"
                                    >{{ t('desk.bodyZh') }}
                                    {{
                                        type === 'waiting'
                                            ? t('desk.optional')
                                            : '*'
                                    }}</Label
                                >
                                <textarea
                                    id="desk-body-zh"
                                    v-model="bodyZh"
                                    :maxlength="type === 'waiting' ? 240 : 2000"
                                    :required="
                                        type !== 'waiting' || Boolean(bodyEn)
                                    "
                                    class="w-full rounded-md border bg-background p-2"
                                    rows="4"
                                />
                            </div>
                            <div class="space-y-1">
                                <Label for="desk-body-en"
                                    >{{ t('desk.bodyEn') }}
                                    {{
                                        type === 'waiting'
                                            ? t('desk.optional')
                                            : '*'
                                    }}</Label
                                >
                                <textarea
                                    id="desk-body-en"
                                    v-model="bodyEn"
                                    :maxlength="type === 'waiting' ? 240 : 2000"
                                    :required="
                                        type !== 'waiting' || Boolean(bodyZh)
                                    "
                                    class="w-full rounded-md border bg-background p-2"
                                    rows="4"
                                />
                            </div>
                        </template>
                    </div>
                    <div v-if="type === 'document'" class="space-y-1">
                        <Label for="desk-asset">{{ t('desk.asset') }} *</Label>
                        <Select
                            v-model="asset"
                            :disabled="!manual_assets.length"
                        >
                            <SelectTrigger id="desk-asset"
                                ><SelectValue :placeholder="t('desk.asset')"
                            /></SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="item in manual_assets"
                                    :key="item.document_public_id"
                                    :value="item.document_public_id"
                                >
                                    {{ item.mime }} ·
                                    {{ item.document_public_id }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <div v-if="type === 'external_app'" class="space-y-2">
                        <Label for="desk-external">{{
                            t('external.selectApp')
                        }}</Label>
                        <Select
                            v-model="externalKey"
                            :disabled="busy || !activeExternalApps.length"
                        >
                            <SelectTrigger id="desk-external"
                                ><SelectValue
                                    :placeholder="t('external.selectApp')"
                            /></SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="app in activeExternalApps"
                                    :key="app.key"
                                    :value="app.key"
                                >
                                    {{
                                        app.names[locale === 'en' ? 'en' : 'zh']
                                    }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <p
                            v-if="externalListFailed"
                            role="alert"
                            class="text-destructive"
                        >
                            {{ t('desk.networkError') }}
                        </p>
                        <p
                            v-else-if="!activeExternalApps.length"
                            class="text-muted-foreground"
                        >
                            {{ t('external.noneActive') }}
                        </p>
                    </div>
                    <Button
                        :disabled="
                            busy ||
                            (type === 'document' && !asset) ||
                            (type === 'external_app' && !externalKey) ||
                            (needsReason && !intervention.trim())
                        "
                    >
                        {{
                            t(
                                type === 'external_app'
                                    ? 'external.present'
                                    : 'desk.present',
                            )
                        }}
                    </Button>
                </form>

                <div v-if="admin" class="space-y-4 border-t pt-4">
                    <form class="space-y-2" @submit.prevent="addStation">
                        <Label for="desk-station-name">{{
                            t('desk.stationName')
                        }}</Label>
                        <div class="flex flex-wrap gap-2">
                            <Input
                                id="desk-station-name"
                                v-model="stationName"
                                class="max-w-64"
                                maxlength="120"
                                required
                            />
                            <Button variant="outline" :disabled="busy">{{
                                t('desk.addStation')
                            }}</Button>
                        </div>
                    </form>
                    <div v-if="station" class="flex flex-wrap gap-2">
                        <Button
                            :disabled="busy"
                            variant="outline"
                            @click="issuePairing"
                            >{{ t('desk.issueCode') }}</Button
                        >
                        <Button
                            :disabled="busy"
                            variant="destructive"
                            @click="confirmation = 'revoke'"
                            >{{ t('desk.revoke') }}</Button
                        >
                    </div>
                    <div v-if="pairing" role="status">
                        <p>
                            {{ t('desk.pairCode') }}
                            <output
                                class="font-mono text-lg tracking-widest"
                                data-testid="desk-pair-code"
                                >{{ pairing.code }}</output
                            >
                        </p>
                        <small>{{ t('desk.codeExpiry') }}</small>
                    </div>
                </div>
            </section>

            <section
                class="space-y-4 rounded-[var(--tds-radius-panel)] border bg-card p-4 sm:p-6"
                aria-live="polite"
            >
                <h2>{{ t('desk.mirror') }}</h2>
                <DeskMirror
                    v-if="mirror && state"
                    :view="mirror"
                    :session-id="state.session.public_id"
                />
                <p
                    v-else
                    class="rounded-[var(--tds-radius-panel)] border bg-background p-6"
                >
                    {{ t(active ? 'desk.occupied' : 'desk.screens.welcome') }}
                </p>
                <p
                    v-if="state?.registration?.state === 'awaiting_signature'"
                    role="status"
                    class="font-medium text-tds-warning"
                >
                    {{ t('desk.signatureNotice') }}
                </p>
                <div
                    v-if="
                        recorded &&
                        recorded.screen_id !== mirror?.screen.screen_id
                    "
                    class="space-y-1"
                >
                    <h3>{{ t('desk.response') }}</h3>
                    <p>{{ t('desk.actions.' + recorded.value.action) }}</p>
                    <RegistrationFieldsView
                        v-if="recorded.value.action === 'submit_registration'"
                        :values="recorded.value.values"
                    />
                    <p
                        v-else-if="recorded.value.action === 'submit_info'"
                        class="break-words"
                    >
                        {{ recorded.value.values.name }} ·
                        {{ recorded.value.values.phone }}
                    </p>
                </div>
                <div v-if="mockScreenId" class="space-y-2">
                    <p
                        v-if="completedScreen === mockScreenId"
                        role="status"
                        class="font-medium text-tds-success"
                    >
                        {{ t('external.completed') }}
                    </p>
                    <Button
                        v-else-if="canControl"
                        variant="outline"
                        :disabled="
                            busy || (needsReason && !intervention.trim())
                        "
                        @click="completeExternal"
                    >
                        {{ t('external.markCompleted') }}
                    </Button>
                </div>
                <Button v-if="state" as-child variant="outline">
                    <Link :href="sessionPath()">{{
                        t('history.viewTimeline')
                    }}</Link>
                </Button>
                <details class="space-y-2 border-t pt-3">
                    <summary class="cursor-pointer font-medium">
                        {{ t('external.veyon') }}
                    </summary>
                    <p class="text-sm text-muted-foreground">
                        {{ t('external.veyonHelp') }}
                    </p>
                    <p
                        class="flex flex-wrap items-center gap-2 text-sm font-medium"
                    >
                        <span lang="en">Start application</span>
                        <span aria-hidden="true">/</span>
                        <span lang="zh-CN">启动应用程序</span>
                        <span aria-hidden="true">→</span>
                        <code>kiosk-return</code>
                    </p>
                </details>
            </section>
        </div>
    </div>

    <AlertDialog
        :open="confirmation !== null"
        @update:open="
            (open) => {
                if (!open) confirmation = null;
            }
        "
    >
        <AlertDialogContent>
            <header class="space-y-3">
                <AlertDialogTitle>{{
                    t('desk.confirmAction', {
                        action: confirmation ? t('desk.' + confirmation) : '',
                        station: station?.name,
                    })
                }}</AlertDialogTitle>
                <AlertDialogDescription>{{
                    t('desk.confirmDescriptions.' + (confirmation ?? 'end'))
                }}</AlertDialogDescription>
            </header>
            <div class="flex flex-wrap justify-end gap-2">
                <AlertDialogCancel>{{ t('desk.cancel') }}</AlertDialogCancel>
                <Button variant="destructive" @click="finish">{{
                    t('desk.confirm')
                }}</Button>
            </div>
        </AlertDialogContent>
    </AlertDialog>
</template>
