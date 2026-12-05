<script setup lang="ts">
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    watch,
} from 'vue';
import { AArrowDown, AArrowUp } from '@lucide/vue';
import { useI18n } from 'vue-i18n';
import { AppShell } from '@tds/design';
import BatteryIndicator from '@/components/desk/BatteryIndicator.vue';
import ExternalKiosk from '@/components/desk/ExternalKiosk.vue';
import GuidedKiosk from '@/components/desk/guided/GuidedKiosk.vue';
import KioskFile from '@/components/desk/KioskFile.vue';
import ScreenContent from '@/components/desk/ScreenContent.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useKioskBattery } from '@/composables/useKioskBattery';
import { useKioskWakeLock } from '@/composables/useKioskWakeLock';
import {
    createDeskPoll,
    deskActionKey,
    DeskRequestError,
    deskRequest,
    kioskDocumentUrl,
} from '@/lib/desk';
import type {
    ExternalLaunch,
    ExternalWrite,
    KioskActive,
    KioskInput,
    KioskState,
} from '@/lib/desk';

const { t, locale } = useI18n();
const state = shallowRef<KioskState | null>(null);
const workstation = ref<string | null>(null);
const status = ref<'checking' | 'unpaired' | 'ready' | 'blank'>('checking');
const paired = ref(false);
const textSizes = [100, 115, 130, 150] as const;
const textStep = ref(0);
const textSize = computed(() => textSizes[textStep.value]!);
// Keep the size when the same pairing and generation are revalidated.
let textSizeContext: string | null = null;
const { battery, report: batteryReport } = useKioskBattery();
useKioskWakeLock(paired);
const pairingCode = ref('');
const name = ref('');
const phone = ref('');
const saved = ref(false);
const busy = ref(false);
const message = ref('');
const iframeUrl = ref<string | null>(null);
const screen = computed(() => state.value?.screen);
const manualInfo = computed(() => {
    const value = screen.value;
    return value?.type === 'info_request' && value.origin === 'manual'
        ? value.payload
        : null;
});
const manualConfirmation = computed(
    () =>
        screen.value?.type === 'confirmation' &&
        screen.value.origin === 'manual',
);
const file = computed(() => {
    const value = screen.value;
    return value?.type === 'document' || value?.type === 'signature'
        ? value.payload.document
        : null;
});
let etag: string | null = null;
let lastSuccess = performance.now();
let epoch = 0;
let draftSeq = 0;
let draftTimer: ReturnType<typeof setTimeout>;
let draftInFlight = false;
let dirtyDraft = false;
let writes = new AbortController();
let heartbeat: ReturnType<typeof setInterval>;

function resetInput() {
    epoch += 1;
    clearTimeout(draftTimer);
    dirtyDraft = false;
    draftInFlight = false;
    writes.abort();
    writes = new AbortController();
    draftSeq = 0;
    name.value = '';
    phone.value = '';
    saved.value = false;
    busy.value = false;
    message.value = '';
    iframeUrl.value = null;
}

function clearState() {
    resetInput();
    etag = null;
    workstation.value = null;
    state.value = null;
    history.replaceState(null, '', '/kiosk');
}

function workstationFrom(tag: string | null) {
    return /^W\/"([0-7][0-9A-HJKMNP-TV-Z]{25})\.\d+\.\d+"$/.exec(
        tag ?? '',
    )?.[1];
}

function accept(next: KioskState, identity = workstation.value): boolean {
    const previous = state.value;
    const changedWorkstation = identity !== workstation.value;
    if (
        !changedWorkstation &&
        previous &&
        (next.generation < previous.generation ||
            (next.generation === previous.generation &&
                'revision' in previous &&
                'revision' in next &&
                next.revision < previous.revision))
    )
        return false;

    const changedGeneration =
        previous && next.generation !== previous.generation;
    const changedScreen = next.screen.screen_id !== previous?.screen.screen_id;
    if (changedWorkstation || changedGeneration) clearState();
    else if (changedScreen) resetInput();

    const context = `${identity}:${next.generation}`;
    if (context !== textSizeContext) {
        textStep.value = 0;
        textSizeContext = context;
    }
    workstation.value = identity;
    if ('answered' in next && next.answered) {
        if (!saved.value) resetInput();
        saved.value = true;
    } else if (
        (changedWorkstation || changedGeneration || changedScreen) &&
        next.screen.type === 'info_request' &&
        next.screen.origin === 'manual'
    ) {
        name.value = next.screen.payload.prefill.name ?? '';
        phone.value = next.screen.payload.prefill.phone ?? '';
    }

    if ('draft_seq' in next) draftSeq = Math.max(next.draft_seq, draftSeq);
    state.value = next;
    paired.value = true;
    status.value = 'ready';
    return true;
}

function unpaired() {
    if (textSizeContext !== null) textStep.value = 0;
    textSizeContext = null;
    clearState();
    paired.value = false;
    status.value = 'unpaired';
    poll.pause();
}

const poll = createDeskPoll(async (signal) => {
    const version = epoch;
    try {
        const report = await batteryReport();
        if (signal.aborted || version !== epoch) return;
        const response = await deskRequest('/kiosk/state', {
            signal,
            etag: state.value ? etag : null,
            batteryReport: report,
        });
        const next: KioskState | null =
            response.status === 304 ? null : await response.json();
        if (signal.aborted || version !== epoch) return;
        const tag = response.headers.get('ETag');
        if (next) {
            const identity = workstationFrom(tag);
            if (!identity) {
                clearState();
                throw new Error('Invalid kiosk state ETag');
            }
            if (!accept(next, identity)) return;
            etag = tag;
        } else if (!state.value || tag !== etag) {
            return;
        }
        lastSuccess = performance.now();
    } catch (error) {
        if (
            version !== epoch ||
            (signal.aborted && signal.reason !== 'timeout')
        )
            return;
        if (error instanceof DeskRequestError && error.status === 401) {
            unpaired();
            return;
        }
        throw error;
    }
});

function suspend() {
    poll.pause();
    clearState();
    status.value = 'checking';
}

function revalidate() {
    if (iframeUrl.value) etag = null;
    else clearState();
    status.value = 'checking';
    lastSuccess = performance.now();
    if (document.visibilityState === 'hidden') poll.pause();
    else poll.restart();
}

async function pair() {
    const version = epoch;
    busy.value = true;
    message.value = '';
    try {
        const response = await deskRequest('/kiosk/pair', {
            method: 'POST',
            data: { code: pairingCode.value },
            signal: writes.signal,
        });
        const next: KioskState = await response.json();
        if (version !== epoch) return;
        const tag = response.headers.get('ETag');
        const identity = workstationFrom(tag);
        if (!identity) {
            revalidate();
            return;
        }
        pairingCode.value = '';
        lastSuccess = performance.now();
        accept(next, identity);
        etag = tag;
        poll.restart();
    } catch (error) {
        if (version === epoch) message.value = errorText(error);
    } finally {
        if (version === epoch) busy.value = false;
    }
}

function errorText(error: unknown) {
    return error instanceof DeskRequestError && error.message
        ? error.message
        : t('desk.networkError');
}

function handleWriteError(error: unknown) {
    if (error instanceof DeskRequestError) {
        if (error.status === 401) {
            unpaired();
            return;
        }
        const previous = state.value?.screen.screen_id;
        if (error.detail?.snapshot) {
            const next = error.detail.snapshot as KioskState;
            if (next.screen.screen_id !== previous) {
                revalidate();
                return;
            }
            accept(next);
        }
        if (
            error.detail?.code === 'E-STALE-SCREEN' &&
            previous === state.value?.screen.screen_id
        ) {
            name.value = '';
            phone.value = '';
            saved.value = true;
        }
    }
    message.value = errorText(error);
}

function queueDraft() {
    dirtyDraft = true;
    clearTimeout(draftTimer);
    draftTimer = setTimeout(() => void saveDraft(), 350);
}

async function saveDraft() {
    const current = state.value;
    if (
        !current ||
        draftInFlight ||
        !dirtyDraft ||
        busy.value ||
        saved.value ||
        !manualInfo.value
    )
        return;
    const version = epoch;
    dirtyDraft = false;
    draftInFlight = true;
    try {
        const response = await deskRequest(
            `/kiosk/screens/${current.screen.screen_id}/draft`,
            {
                method: 'PUT',
                data: {
                    seq: draftSeq + 1,
                    type: 'info_request',
                    origin: 'manual',
                    values: {
                        name: name.value || null,
                        phone: phone.value || null,
                    },
                },
                signal: writes.signal,
            },
        );
        const result: { draft_seq: number } = await response.json();
        if (version === epoch) draftSeq = Math.max(draftSeq, result.draft_seq);
    } catch (error) {
        if (version === epoch && !saved.value && !busy.value)
            handleWriteError(error);
    } finally {
        if (version === epoch) {
            draftInFlight = false;
            if (dirtyDraft) queueDraft();
        }
    }
}

async function answer(
    action: 'submit_info' | 'confirm' | 'request_correction',
) {
    const current = state.value;
    if (!current || !('revision' in current) || busy.value) return;
    const version = epoch;
    const signal = writes.signal;
    const key = deskActionKey();
    const data: KioskInput =
        action === 'submit_info'
            ? {
                  action,
                  type: 'info_request',
                  origin: 'manual',
                  expected_revision: current.revision,
                  values: { name: name.value, phone: phone.value },
              }
            : {
                  action,
                  type: 'confirmation',
                  origin: 'manual',
                  expected_revision: current.revision,
              };
    clearTimeout(draftTimer);
    busy.value = true;
    message.value = '';
    try {
        for (let attempt = 0; ; attempt++) {
            try {
                const response = await deskRequest(
                    `/kiosk/screens/${current.screen.screen_id}/response`,
                    {
                        method: 'POST',
                        data,
                        key,
                        signal,
                    },
                );
                const next: KioskState = await response.json();
                if (version !== epoch) return;
                etag = null;
                accept(next);
                poll.restart();
                break;
            } catch (error) {
                if (version !== epoch) return;
                if (
                    !(error instanceof DeskRequestError) ||
                    error.detail?.code !== 'E-IDEMP-PENDING' ||
                    attempt >= 10
                )
                    throw error;
                await new Promise((resolve) =>
                    setTimeout(resolve, error.retryAfter * 1000),
                );
                if (signal.aborted) return;
            }
        }
    } catch (error) {
        if (version === epoch) handleWriteError(error);
    } finally {
        if (version === epoch) busy.value = false;
    }
}

function acceptGuided(result: KioskActive) {
    etag = null;
    accept(result);
    poll.restart();
}

async function externalAction(action: 'launch' | 'return-request') {
    const current = state.value;
    if (
        !current ||
        !('revision' in current) ||
        current.screen.type !== 'external_app' ||
        busy.value
    )
        return;

    const version = epoch;
    const signal = writes.signal;
    const data: ExternalWrite = { expected_revision: current.revision };
    busy.value = true;
    message.value = '';
    try {
        const response = await deskRequest(
            `/kiosk/screens/${current.screen.screen_id}/external-${action}`,
            { method: 'POST', data, signal },
        );
        const result: ExternalLaunch | KioskActive = await response.json();
        if (version !== epoch) return;
        const next = 'result' in result ? result.state : result;
        accept(next);
        etag = null;
        poll.restart();
        if ('result' in result && result.result === 'launch') {
            iframeUrl.value = result.url;
        }
    } catch (error) {
        if (version === epoch) handleWriteError(error);
    } finally {
        if (version === epoch) busy.value = false;
    }
}

watch(
    () => {
        const current = screen.value;
        return status.value === 'ready' &&
            current?.type === 'external_app' &&
            current.payload.phase === 'ready' &&
            !current.payload.return_requested
            ? current.screen_id
            : null;
    },
    (id) => {
        if (id) void externalAction('launch');
    },
    { flush: 'post' },
);

function toggleLocale() {
    locale.value = locale.value === 'en' ? 'zh-CN' : 'en';
    document.documentElement.lang = locale.value;
}

onMounted(() => {
    window.addEventListener('pageshow', revalidate);
    window.addEventListener('pagehide', suspend);
    document.addEventListener('visibilitychange', revalidate);
    heartbeat = setInterval(() => {
        if (
            status.value !== 'blank' &&
            status.value !== 'unpaired' &&
            performance.now() - lastSuccess >= 10_000
        ) {
            clearState();
            status.value = 'blank';
        }
    }, 200);
    revalidate();
});

onBeforeUnmount(() => {
    window.removeEventListener('pageshow', revalidate);
    window.removeEventListener('pagehide', suspend);
    document.removeEventListener('visibilitychange', revalidate);
    clearInterval(heartbeat);
    poll.pause();
    clearState();
});
</script>

<template>
    <AppShell
        audience="kiosk"
        product-chinese="服务台"
        product-english="Service Desk"
        :data-text-size="textSize"
    >
        <template #status>
            <span
                v-if="status !== 'blank'"
                class="flex flex-wrap items-center gap-1"
            >
                <span v-if="status === 'unpaired' || status === 'checking'">
                    {{ t('desk.connection.' + status) }}
                </span>
                <Button
                    variant="ghost"
                    class="kiosk-toolbar-button"
                    @click="toggleLocale"
                >
                    <span :lang="locale === 'en' ? 'zh-CN' : 'en'">{{
                        locale === 'en' ? '简体中文' : 'English'
                    }}</span>
                </Button>
                <span class="inline-flex flex-wrap items-center gap-1">
                    <BatteryIndicator v-if="battery" :battery="battery" kiosk />
                    <Button
                        variant="outline"
                        class="kiosk-toolbar-button"
                        :aria-label="t('kioskTextSize.smaller')"
                        :disabled="textStep === 0"
                        @click="textStep--"
                    >
                        <AArrowDown aria-hidden="true" />
                    </Button>
                    <Button
                        variant="outline"
                        class="kiosk-toolbar-button"
                        :aria-label="t('kioskTextSize.larger')"
                        :disabled="textStep === textSizes.length - 1"
                        @click="textStep++"
                    >
                        <AArrowUp aria-hidden="true" />
                    </Button>
                </span>
            </span>
        </template>

        <span class="sr-only" aria-live="polite" data-testid="kiosk-text-size">
            {{ t('kioskTextSize.current', { size: textSize }) }}
        </span>
        <div
            v-if="status === 'blank'"
            data-testid="heartbeat-blank"
            role="status"
            class="fixed inset-0 z-50 grid place-items-center bg-background p-6 text-center"
            :class="{ 'grid-rows-[auto_1fr]': battery }"
        >
            <BatteryIndicator
                v-if="battery"
                :battery="battery"
                class="justify-self-end"
                kiosk
            />
            <p>{{ t('desk.connection.blank') }}</p>
        </div>
        <div
            v-else
            class="grid min-h-full grid-cols-[minmax(0,1fr)] place-items-center"
            :class="{ 'kiosk-frame-layout': status === 'ready' && iframeUrl }"
            aria-live="polite"
        >
            <form
                v-if="status === 'unpaired'"
                class="w-full max-w-md space-y-4"
                @submit.prevent="pair"
            >
                <h1>{{ t('desk.pairHeading') }}</h1>
                <div class="space-y-2">
                    <Label for="pairing-code">{{ t('desk.pairCode') }}</Label>
                    <Input
                        id="pairing-code"
                        v-model="pairingCode"
                        class="uppercase"
                        maxlength="8"
                        autocomplete="off"
                        autocapitalize="characters"
                        :spellcheck="false"
                        required
                    />
                </div>
                <p v-if="message" role="alert" class="text-destructive">
                    {{ message }}
                </p>
                <Button class="w-full" :disabled="busy">{{
                    t('desk.pair')
                }}</Button>
            </form>
            <div
                v-else-if="screen && state"
                v-show="status === 'ready'"
                :key="`${workstation}:${state.generation}:${screen.screen_id}`"
                class="w-full text-center"
            >
                <ScreenContent v-if="saved" :screen="screen" answered />
                <GuidedKiosk
                    v-else-if="
                        screen.origin === 'guided' && 'revision' in state
                    "
                    :screen="screen"
                    :state="state"
                    @answered="acceptGuided"
                    @invalidated="handleWriteError"
                />
                <ExternalKiosk
                    v-else-if="screen.type === 'external_app'"
                    :screen="screen"
                    :iframe-url="iframeUrl"
                    :busy="busy"
                    @launch="externalAction('launch')"
                    @return="externalAction('return-request')"
                />
                <ScreenContent v-else :screen="screen">
                    <KioskFile
                        v-if="file"
                        :asset="file"
                        :url="kioskDocumentUrl(file, state.generation)"
                        :title="t('desk.screens.document')"
                    />
                    <form
                        v-if="manualInfo"
                        autocomplete="off"
                        class="mx-auto mt-8 w-full max-w-md space-y-6 text-start"
                        @submit.prevent="answer('submit_info')"
                    >
                        <div class="space-y-2">
                            <Label for="visitor-name">{{
                                t('desk.visitorName')
                            }}</Label>
                            <Input
                                id="visitor-name"
                                v-model="name"
                                :disabled="busy"
                                maxlength="120"
                                required
                                @update:model-value="queueDraft"
                            />
                        </div>
                        <div class="space-y-2">
                            <Label for="visitor-phone">{{
                                t('desk.visitorPhone')
                            }}</Label>
                            <Input
                                id="visitor-phone"
                                v-model="phone"
                                :disabled="busy"
                                type="tel"
                                maxlength="25"
                                required
                                @update:model-value="queueDraft"
                            />
                        </div>
                        <Button class="w-full" :disabled="busy">{{
                            t('desk.submit')
                        }}</Button>
                    </form>
                    <div
                        v-if="manualConfirmation"
                        class="flex flex-wrap justify-center gap-4"
                    >
                        <Button :disabled="busy" @click="answer('confirm')">{{
                            t('desk.confirm')
                        }}</Button>
                        <Button
                            variant="outline"
                            :disabled="busy"
                            @click="answer('request_correction')"
                            >{{ t('desk.correction') }}</Button
                        >
                    </div>
                </ScreenContent>
                <p v-if="message" role="alert" class="mt-4 text-destructive">
                    {{ message }}
                </p>
            </div>
        </div>
    </AppShell>
</template>
