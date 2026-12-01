<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { SignaturePad } from '@tds/design';
import DocumentReader from '../DocumentReader.vue';
import RegistrationFieldsView from './RegistrationFieldsView.vue';
import RegistrationForm from './RegistrationForm.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { DeskRequestError, deskRequest, kioskDocumentUrl } from '@/lib/desk';
import { postGuided } from '@/lib/guided';
import type { KioskActive, KioskInput } from '@/lib/desk';
import type {
    GuidedScreen,
    RegistrationDraft,
    RegistrationFields,
} from '@/lib/guided';

const props = defineProps<{ screen: GuidedScreen; state: KioskActive }>();
const emit = defineEmits<{
    answered: [KioskActive];
    invalidated: [DeskRequestError];
}>();
const { t, te, locale } = useI18n();
const path = `/kiosk/screens/${props.screen.screen_id}`;
const abort = new AbortController();
const busy = ref(false);
const message = ref('');
const lastPage = ref(0);
const heading = ref<HTMLHeadingElement>();
const intent = ref(false);
const showAgreement = ref(false);
let seq = props.state.draft_seq;
let draft: RegistrationDraft | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;
let savingDraft = false;

const messageKeys = {
    'sd.registration.wait_for_staff': 'guided.waitForStaff',
    'sd.registration.signed': 'guided.signed',
    'sd.registration.completed': 'guided.completed',
} as const;
const title = computed(() => {
    const screen = props.screen;
    switch (screen.type) {
        case 'info_request':
            return t(
                screen.payload.prefill.name
                    ? 'guided.correction'
                    : 'guided.registration',
            );
        case 'confirmation':
            return t('guided.confirmation');
        case 'document':
            return t('guided.reviewAgreement');
        case 'signature':
            return t('guided.signAgreement');
        default:
            return t(messageKeys[screen.payload.message_key]);
    }
});

function onError(error: unknown) {
    if (abort.signal.aborted) return;
    if (error instanceof DeskRequestError) {
        const code = error.detail?.code;
        const snapshot = error.detail?.snapshot as KioskActive | undefined;
        if (
            error.status === 401 ||
            (snapshot &&
                (snapshot.generation !== props.state.generation ||
                    snapshot.screen.screen_id !== props.screen.screen_id))
        ) {
            emit('invalidated', error);
            return;
        }
        if (snapshot) seq = Math.max(seq, snapshot.draft_seq);
        if (code !== 'E-DRAFT-SEQ') {
            const key = `guided.errors.${code}`;
            message.value = te(key)
                ? t(key)
                : error.message || t('guided.invalid');
        }
    } else {
        message.value = t('desk.networkError');
    }
}

function queueDraft(values: RegistrationDraft) {
    draft = values;
    clearTimeout(timer);
    timer = setTimeout(() => void saveDraft(), 350);
}

async function saveDraft() {
    if (!draft || savingDraft || busy.value || abort.signal.aborted) return;
    savingDraft = true;
    const values = draft;
    draft = undefined;
    try {
        const response = await deskRequest(`${path}/draft`, {
            method: 'PUT',
            data: {
                type: 'info_request',
                origin: 'guided',
                values,
                seq: Math.max(seq, props.state.draft_seq) + 1,
            },
            signal: abort.signal,
        });
        const next: { draft_seq: number } = await response.json();
        seq = Math.max(seq, next.draft_seq);
    } catch (error) {
        if (!busy.value) onError(error);
    } finally {
        savingDraft = false;
        if (draft && !busy.value && !abort.signal.aborted) queueDraft(draft);
    }
}

async function answer(data: KioskInput) {
    if (busy.value || abort.signal.aborted) return;
    busy.value = true;
    message.value = '';
    clearTimeout(timer);
    try {
        const result: KioskActive = await (
            await postGuided(
                `${path}/response`,
                { data, signal: abort.signal },
                true,
            )
        ).json();
        if (!abort.signal.aborted) emit('answered', result);
    } catch (error) {
        onError(error);
    } finally {
        if (!abort.signal.aborted) {
            busy.value = false;
            if (draft) queueDraft(draft);
        }
    }
}

function submit(values: RegistrationFields) {
    void answer({
        origin: 'guided',
        type: 'info_request',
        action: 'submit_registration',
        values,
        expected_revision: props.state.revision,
    });
}

function confirm(action: 'confirm' | 'request_correction') {
    void answer({
        origin: 'guided',
        type: 'confirmation',
        action,
        expected_revision: props.state.revision,
    });
}

function acknowledge() {
    if (
        props.screen.type !== 'document' ||
        lastPage.value !== props.screen.payload.document.pages
    )
        return;
    const { document_public_id, sha256 } = props.screen.payload.document;
    void answer({
        origin: 'guided',
        type: 'document',
        action: 'acknowledge_review',
        expected_revision: props.state.revision,
        document_public_id,
        sha256,
        last_page: lastPage.value,
    });
}

async function sign(blob: Blob) {
    if (
        props.screen.type !== 'signature' ||
        !intent.value ||
        busy.value ||
        abort.signal.aborted
    )
        return;
    const { document_public_id, sha256 } = props.screen.payload.document;
    const bytes = new Uint8Array(await blob.arrayBuffer());
    if (!intent.value || busy.value || abort.signal.aborted) return;
    let binary = '';
    for (const byte of bytes) binary += String.fromCharCode(byte);
    void answer({
        origin: 'guided',
        type: 'signature',
        action: 'sign',
        expected_revision: props.state.revision,
        document_public_id,
        sha256,
        intent: true,
        signature_png: btoa(binary),
    });
}

onMounted(() => {
    window.scrollTo(0, 0);
    heading.value?.focus({ preventScroll: true });
});

onBeforeUnmount(() => {
    abort.abort();
    clearTimeout(timer);
    draft = undefined;
});
</script>

<template>
    <section
        class="mx-auto w-full space-y-5 rounded-[var(--tds-radius-panel)] border bg-card p-5 text-start sm:p-8"
        :class="screen.type === 'document' ? 'max-w-[60rem]' : 'max-w-3xl'"
    >
        <h1 ref="heading" tabindex="-1">{{ title }}</h1>
        <p
            v-if="message"
            class="rounded-md border border-destructive p-3 text-destructive"
            role="alert"
        >
            {{ message }}
        </p>
        <RegistrationForm
            v-if="screen.type === 'info_request'"
            :payload="screen.payload"
            :busy="busy"
            @draft="queueDraft"
            @submit="submit"
        />
        <template v-else-if="screen.type === 'confirmation'">
            <RegistrationFieldsView :values="screen.payload.values" />
            <div class="flex flex-wrap gap-3">
                <Button :disabled="busy" @click="confirm('confirm')">{{
                    t('guided.confirmValues')
                }}</Button>
                <Button
                    variant="outline"
                    :disabled="busy"
                    @click="confirm('request_correction')"
                    >{{ t('guided.refuse') }}</Button
                >
            </div>
        </template>
        <template v-else-if="screen.type === 'document'">
            <DocumentReader
                :document="screen.payload.document"
                :url="
                    kioskDocumentUrl(screen.payload.document, state.generation)
                "
                guided
                @reached-last-page="lastPage = $event"
            />
            <p
                class="text-[length:var(--tds-small-size)] text-muted-foreground"
            >
                {{ t('guided.reviewInstruction') }}
            </p>
            <Button
                :disabled="lastPage !== screen.payload.document.pages"
                :aria-disabled="busy || undefined"
                class="aria-disabled:opacity-50"
                @click="acknowledge"
                >{{ t('guided.acknowledge') }}</Button
            >
        </template>
        <template v-else-if="screen.type === 'signature'">
            <Button
                type="button"
                variant="outline"
                :aria-expanded="showAgreement"
                @click="showAgreement = !showAgreement"
            >
                {{
                    t(
                        showAgreement
                            ? 'guided.hideAgreement'
                            : 'guided.showAgreement',
                    )
                }}
            </Button>
            <DocumentReader
                v-if="showAgreement"
                :document="screen.payload.document"
                :url="
                    kioskDocumentUrl(screen.payload.document, state.generation)
                "
                guided
            />
            <fieldset :disabled="busy" class="space-y-4">
                <p v-if="!intent">
                    {{
                        locale === 'en'
                            ? screen.payload.intent.en
                            : screen.payload.intent.zh
                    }}
                </p>
                <div class="flex items-center gap-3">
                    <Checkbox id="guided-signing-intent" v-model="intent" />
                    <Label
                        for="guided-signing-intent"
                        class="text-[length:var(--tds-body-size)] leading-[var(--tds-body-leading)]"
                        >{{ t('guided.intentChecked') }}</Label
                    >
                </div>
                <p>{{ t('guided.signingHelp') }}</p>
                <SignaturePad
                    v-if="intent"
                    :intent="
                        locale === 'en'
                            ? screen.payload.intent.en
                            : screen.payload.intent.zh
                    "
                    @confirm="sign"
                />
            </fieldset>
        </template>
        <p v-else>{{ t('guided.stayAtDesk') }}</p>
        <p
            v-if="busy"
            role="status"
            class="text-[length:var(--tds-small-size)] text-muted-foreground"
        >
            {{ t('guided.working') }}
        </p>
    </section>
</template>
