<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import RegistrationFieldsView from './RegistrationFieldsView.vue';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { postGuided } from '@/lib/guided';
import type { SessionState } from '@/lib/desk';
import type {
    PrepareDocument,
    RegistrationAction,
    ResumeRegistration,
    StartRegistration,
} from '@/lib/guided';

const props = defineProps<{
    state: SessionState;
    busy: boolean;
    admin: boolean;
    reason: string;
    needsReason: boolean;
    operate: (action: () => Promise<void>) => Promise<void>;
}>();
const emit = defineEmits<{ updated: [SessionState] }>();
const { t } = useI18n();
const registration = computed(() => props.state.registration);
const phase = computed(() => registration.value?.state);
const disabled = computed(
    () => props.busy || (props.needsReason && !props.reason.trim()),
);
const note = ref('');
const cancelReason = ref('');
const cancelling = ref(false);
watch(
    [
        () => registration.value?.public_id,
        () => registration.value?.submission_version,
        () => registration.value?.paused,
        phase,
    ],
    () => {
        note.value = '';
        cancelReason.value = '';
        cancelling.value = false;
    },
);
const canStart = computed(
    () => !registration.value || phase.value === 'completed',
);
const canRequestCorrection = computed(
    () =>
        phase.value === 'under_review' ||
        phase.value === 'awaiting_confirmation',
);
const correctionAction = computed(() => {
    if (phase.value === 'signed') return 'correct_signed';
    if (canRequestCorrection.value) return 'request_correction';
    if (
        phase.value === 'correction_requested' &&
        !registration.value?.review_note
    )
        return 'add_correction_note';
    return null;
});
const document = computed(() => registration.value?.document);

function base() {
    return {
        expected_revision: props.state.session.revision,
        reason: props.reason.trim() || null,
    };
}

function registrationBase() {
    const current = registration.value;
    return current
        ? { ...base(), expected_registration_revision: current.revision }
        : null;
}

function send(path: string, data: unknown, idempotent = false) {
    if (disabled.value) return;
    const session = props.state.session.public_id;
    void props.operate(async () => {
        const next: SessionState = await (
            await postGuided(path, { data }, idempotent)
        ).json();
        if (props.state.session.public_id === session) emit('updated', next);
    });
}

function start(previous: string | null = null) {
    const data: StartRegistration = {
        ...base(),
        previous_registration_id: previous,
    };
    send(
        `/console/sessions/${props.state.session.public_id}/registrations`,
        data,
    );
}

function transition(action: RegistrationAction['action']) {
    const body = registrationBase();
    if (!body || !registration.value) return;
    let data: RegistrationAction;
    if (
        action === 'request_correction' ||
        action === 'add_correction_note' ||
        action === 'correct_signed'
    ) {
        if (!note.value.trim()) return;
        data = { ...body, action, note: note.value.trim() };
    } else if (action === 'cancel') {
        if (!cancelReason.value.trim()) return;
        data = { ...body, action, cancel_reason: cancelReason.value.trim() };
    } else {
        data = { ...body, action };
    }
    cancelling.value = false;
    send(
        `/console/registrations/${registration.value.public_id}/transition`,
        data,
    );
}

function resume() {
    const data: ResumeRegistration | null = registrationBase();
    if (data && registration.value)
        send(
            `/console/registrations/${registration.value.public_id}/resume`,
            data,
        );
}

function prepare() {
    const current = registration.value;
    const body = registrationBase();
    if (!body || !current?.submission_version) return;
    const data: PrepareDocument = {
        ...body,
        submission_version: current.submission_version,
    };
    send(`/console/registrations/${current.public_id}/documents`, data, true);
}
</script>

<template>
    <section
        class="space-y-4 border-t pt-4"
        aria-labelledby="guided-panel-heading"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="guided-panel-heading">{{ t('guided.panel') }}</h2>
            <div v-if="registration" class="flex flex-wrap gap-2">
                <Badge variant="outline">{{
                    t('guided.states.' + registration.state)
                }}</Badge>
                <Badge v-if="registration.paused" variant="secondary">{{
                    t('guided.paused')
                }}</Badge>
            </div>
        </div>
        <div v-if="canStart" class="flex flex-wrap gap-2">
            <Button :disabled="disabled" @click="start()">{{
                t('guided.start')
            }}</Button>
            <Button
                v-if="admin && phase === 'completed' && registration"
                variant="outline"
                :disabled="disabled"
                @click="start(registration.public_id)"
                >{{ t('guided.startLinked') }}</Button
            >
        </div>
        <template v-if="registration">
            <RegistrationFieldsView
                v-if="registration.submission"
                :values="registration.submission"
            />
            <p v-if="registration.review_note" class="text-sm wrap-anywhere">
                {{ registration.review_note }}
            </p>
            <div v-if="document" class="space-y-2">
                <p class="font-medium">
                    {{
                        t('guided.documentVersion', {
                            version: document.version,
                        })
                    }}
                </p>
                <ul class="flex flex-wrap gap-x-4 gap-y-2">
                    <li v-for="slot in document.slots" :key="slot">
                        <a
                            :href="`/console/documents/${document.document_public_id}/files/${slot}`"
                            class="text-primary underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring"
                            >{{ t('guided.slots.' + slot) }}</a
                        >
                    </li>
                </ul>
            </div>
            <div v-if="!canStart" class="space-y-3">
                <Button
                    v-if="registration.paused"
                    :disabled="disabled"
                    @click="resume"
                    >{{ t('guided.resume') }}</Button
                >
                <template v-else>
                    <Button
                        v-if="phase === 'under_review'"
                        :disabled="disabled"
                        @click="transition('approve')"
                        >{{ t('guided.approve') }}</Button
                    >
                    <Button
                        v-else-if="phase === 'confirmed'"
                        :disabled="disabled"
                        @click="prepare"
                        >{{ t('guided.prepare') }}</Button
                    >
                    <Button
                        v-else-if="phase === 'agreement_prepared'"
                        :disabled="disabled"
                        @click="transition('present_document')"
                        >{{ t('guided.presentAgreement') }}</Button
                    >
                    <Button
                        v-else-if="phase === 'signed'"
                        :disabled="disabled"
                        @click="transition('complete')"
                        >{{ t('guided.complete') }}</Button
                    >
                    <form
                        v-if="correctionAction"
                        class="space-y-2"
                        @submit.prevent="transition(correctionAction)"
                    >
                        <Label for="guided-staff-note"
                            >{{ t('guided.correctionNote') }} *</Label
                        >
                        <textarea
                            id="guided-staff-note"
                            v-model="note"
                            :disabled="disabled"
                            required
                            maxlength="500"
                            rows="2"
                            class="w-full rounded-md border bg-background p-2"
                        />
                        <Button
                            variant="outline"
                            :disabled="disabled || !note.trim()"
                        >
                            {{
                                t(
                                    {
                                        correct_signed: 'guided.correctSigned',
                                        request_correction:
                                            'guided.requestCorrection',
                                        add_correction_note:
                                            'guided.addCorrectionNote',
                                    }[correctionAction],
                                )
                            }}
                        </Button>
                    </form>
                </template>
                <div>
                    <Button
                        variant="destructive"
                        :disabled="disabled"
                        @click="cancelling = true"
                        >{{ t('guided.cancelRegistration') }}</Button
                    >
                </div>
            </div>
        </template>
        <AlertDialog v-model:open="cancelling">
            <AlertDialogContent>
                <AlertDialogTitle>{{
                    t('guided.cancelTitle')
                }}</AlertDialogTitle>
                <AlertDialogDescription>{{
                    t('guided.cancelDescription')
                }}</AlertDialogDescription>
                <form class="space-y-3" @submit.prevent="transition('cancel')">
                    <Label for="guided-cancel-reason"
                        >{{ t('guided.cancelReason') }} *</Label
                    >
                    <textarea
                        id="guided-cancel-reason"
                        v-model="cancelReason"
                        required
                        maxlength="500"
                        rows="2"
                        class="w-full rounded-md border bg-background p-2"
                    />
                    <div class="flex flex-wrap justify-end gap-2">
                        <AlertDialogCancel>{{
                            t('guided.keepRegistration')
                        }}</AlertDialogCancel>
                        <Button
                            variant="destructive"
                            :disabled="disabled || !cancelReason.trim()"
                            >{{ t('guided.cancelRegistration') }}</Button
                        >
                    </div>
                </form>
            </AlertDialogContent>
        </AlertDialog>
    </section>
</template>
