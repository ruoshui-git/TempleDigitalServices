<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import Field from './Field.vue';
import FormErrors from './FormErrors.vue';
import PhotoField from './PhotoField.vue';
import PurposeFields from './PurposeFields.vue';
import ValueFields from './ValueFields.vue';
import {
    decimal,
    fieldError,
    materialKeys,
    noteKeys,
    purposeChoice,
    sides,
    type CheckDetail,
    type Errors,
    type FieldValues,
    type MaterialField,
    type Purpose,
    type Side,
} from './collector';

const props = defineProps<{
    action: CheckDetail['actions'][number];
    check: CheckDetail;
    purposes: Purpose[];
    busy: boolean;
    errors: Errors;
}>();
const emit = defineEmits<{
    submit: [path: string, body: object | FormData, method?: 'POST' | 'PATCH'];
    cancel: [];
}>();
const { t } = useI18n();
const version =
    props.check.versions.find((item) => item.status === 'pending') ??
    props.check.versions.find((item) => item.status === 'current');
const prefill = version?.values;
const values = ref<FieldValues>({
    member_name: prefill?.member_name ?? '',
    payer_name: prefill?.payer_name ?? '',
    check_number: prefill?.check_number ?? '',
    check_date: prefill?.check_date ?? '',
    amount: decimal(prefill?.amount_cents ?? null),
    contact: prefill?.contact ?? '',
    notes: prefill?.notes ?? '',
    staff_notes: prefill?.staff_notes ?? '',
});
const initial = { ...values.value };
const purposeId = ref(
    prefill?.purpose_category_id ?? (prefill?.custom_purpose ? 'custom' : ''),
);
const custom = ref(prefill?.custom_purpose ?? '');
const note = ref('');
const fields = ref<MaterialField[]>([]);
const side = ref<Side>('front');
const photo = ref<File>();
const processingPhoto = ref(false);
const intent = ref(false);
const confirm = ref(false);
const issue = ref('');
const currentActionNeedsReason = computed(() => {
    if (['edit_purpose', 'upload_photo'].includes(props.action)) {
        return ['submitted', 'on_hold'].includes(props.check.status);
    }
    return [
        'hold',
        'return',
        'cancel',
        'require_correction',
        'require_replacement',
        'issue_grant',
        'dismiss_duplicate',
    ].includes(props.action);
});
const destructive = computed(() => ['return', 'cancel'].includes(props.action));
const errorIds = {
    ...Object.fromEntries(
        [...materialKeys, ...noteKeys].map((key) => [key, 'action-' + key]),
    ),
    reason: 'action-reason',
    note: 'action-reason',
    fields: 'action-fields',
    purpose: 'action-purpose',
    purpose_category_id: 'action-purpose',
    label: 'action-purpose-custom',
    image: 'action-photo',
    intent: 'action-intent',
};

function submit() {
    const revision = props.check.revision;
    const expected = { expected_revision: revision };
    const reason = note.value.trim() || null;
    const choice = purposeChoice(purposeId.value, custom.value);
    issue.value = '';
    switch (props.action) {
        case 'receive':
            emit('submit', '/custody', { ...expected, action: 'receive' });
            break;
        case 'verify':
            emit('submit', '/verification', {
                ...expected,
                verification: 'discrepancy',
                note: reason,
            });
            break;
        case 'edit_notes':
            emit(
                'submit',
                '/notes',
                {
                    ...expected,
                    ...Object.fromEntries(
                        noteKeys.map((key) => [key, values.value[key]]),
                    ),
                },
                'PATCH',
            );
            break;
        case 'edit_purpose':
            emit(
                'submit',
                '/purpose',
                { ...expected, purpose: choice, reason },
                'PATCH',
            );
            break;
        case 'upload_photo': {
            if (!photo.value) return;
            const body = new FormData();
            body.set('image', photo.value);
            body.set('expected_revision', String(revision));
            if (reason) body.set('reason', reason);
            emit('submit', '/images/' + side.value, body);
            break;
        }
        case 'stage': {
            const changes: Record<string, string | null | typeof choice> = {};
            for (const key of materialKeys) {
                if (values.value[key] !== initial[key])
                    changes[key] = values.value[key].trim() || null;
            }
            const before =
                prefill?.purpose_category_id ??
                (prefill?.custom_purpose ? 'custom' : '');
            if (
                purposeId.value !== before ||
                custom.value !== (prefill?.custom_purpose ?? '')
            )
                changes.purpose = choice;
            if (Object.keys(changes).length === 0) {
                issue.value = t('collector.no_changes');
                return;
            }
            emit('submit', '/versions', {
                ...expected,
                action: 'stage',
                changes,
            });
            break;
        }
        case 'promote':
            emit('submit', '/versions', {
                ...expected,
                action: 'promote',
                attestation: { intent: intent.value },
            });
            break;
        case 'issue_grant':
            emit('submit', '/grants', {
                ...expected,
                kind:
                    props.check.status === 'correction_required'
                        ? 'correction'
                        : 'replacement',
                reason,
            });
            break;
        case 'dismiss_duplicate':
            emit('submit', '/duplicate/dismiss', { ...expected, reason });
            break;
        case 'require_correction':
            if (!fields.value.length) {
                issue.value = t('collector.choose_fields');
                document.getElementById('action-fields')?.focus();
                return;
            }
            emit('submit', '/transition', {
                ...expected,
                action: props.action,
                reason,
                fields: fields.value,
            });
            break;
        case 'accept':
            emit('submit', '/transition', {
                ...expected,
                action: props.action,
            });
            break;
        default:
            emit('submit', '/transition', {
                ...expected,
                action: props.action,
                reason,
            });
    }
}
</script>

<template>
    <form
        class="grid gap-3 rounded-lg border bg-card p-3"
        @submit.prevent="destructive ? (confirm = true) : submit()"
    >
        <h3 id="action-heading" tabindex="-1" class="font-semibold">
            {{
                t(
                    'collector.actions.' +
                        (action === 'verify' ? 'discrepancy' : action),
                )
            }}
        </h3>
        <FormErrors :errors="errors" :ids="errorIds" />
        <p v-if="issue" class="text-sm text-destructive" role="alert">
            {{ issue }}
        </p>

        <template v-if="action === 'edit_notes' || action === 'stage'">
            <ValueFields
                v-model="values"
                :keys="action === 'stage' ? materialKeys : noteKeys"
                :errors="errors"
                prefix="action-"
            />
        </template>
        <PurposeFields
            v-if="action === 'edit_purpose' || action === 'stage'"
            id="action-purpose"
            v-model:selected="purposeId"
            v-model:custom="custom"
            :purposes="purposes"
            :current="prefill?.purpose_category_id"
            :error="
                fieldError(errors, 'purpose', 'purpose_category_id', 'label')
            "
        />
        <template v-if="action === 'upload_photo'">
            <Field id="action-side" :label="t('collector.photo_side')">
                <select
                    id="action-side"
                    v-model="side"
                    class="h-9 rounded-md border bg-background px-2"
                    @change="
                        photo = undefined;
                        processingPhoto = false;
                    "
                >
                    <option v-for="item in sides" :key="item" :value="item">
                        {{ t('collector.fields.' + item) }}
                    </option>
                </select>
            </Field>
            <PhotoField
                id="action-photo"
                :key="side"
                v-model="photo"
                :side="side"
                required
                :error="fieldError(errors, 'image')"
                @loading="processingPhoto = $event"
            />
        </template>
        <fieldset
            v-if="action === 'require_correction'"
            id="action-fields"
            tabindex="-1"
            class="grid gap-1 rounded-md border p-2 sm:grid-cols-2"
        >
            <legend class="px-1 font-medium">
                {{ t('collector.affected_fields') }}
            </legend>
            <label
                v-for="key in [
                    ...materialKeys,
                    'purpose',
                    ...sides,
                ] as MaterialField[]"
                :key="key"
                class="flex min-h-[var(--tds-target)] items-center gap-2"
            >
                <input
                    v-model="fields"
                    type="checkbox"
                    :value="key"
                    class="size-4 accent-primary [min-block-size:1rem]"
                />
                {{ t('collector.fields.' + key) }}
            </label>
        </fieldset>
        <Field
            v-if="currentActionNeedsReason || action === 'verify'"
            id="action-reason"
            :label="
                t(
                    action === 'verify'
                        ? 'collector.discrepancy_note'
                        : 'collector.reason',
                )
            "
            :error="fieldError(errors, 'reason', 'note')"
            required
        >
            <template #default="{ invalid, description }">
                <textarea
                    id="action-reason"
                    v-model="note"
                    required
                    maxlength="500"
                    :aria-invalid="invalid || undefined"
                    :aria-describedby="description"
                    class="min-h-20 rounded-md border bg-background p-2"
                />
            </template>
        </Field>
        <label
            v-if="action === 'promote'"
            class="flex min-h-[var(--tds-target)] items-center gap-2"
        >
            <input
                id="action-intent"
                v-model="intent"
                type="checkbox"
                required
                class="size-4 accent-primary [min-block-size:1rem]"
            />
            <span>{{ t('collector.attestation') }}</span>
        </label>
        <div class="flex flex-wrap gap-2">
            <Button
                :variant="destructive ? 'destructive' : 'default'"
                type="submit"
                :disabled="
                    busy ||
                    processingPhoto ||
                    (action === 'upload_photo' && !photo)
                "
                ><Spinner v-if="busy" aria-hidden="true" />{{
                    t('collector.confirm')
                }}</Button
            >
            <Button
                variant="outline"
                type="button"
                :disabled="busy"
                @click="emit('cancel')"
                >{{ t('collector.back') }}</Button
            >
        </div>
        <AlertDialog v-model:open="confirm">
            <AlertDialogContent data-tds-audience="staff">
                <div class="space-y-2">
                    <AlertDialogTitle>{{
                        t('collector.confirm_check_action', {
                            action: t('collector.actions.' + action),
                            number: check.check_number ?? '—',
                            name: check.member_name ?? '—',
                        })
                    }}</AlertDialogTitle>
                    <AlertDialogDescription>{{
                        t('collector.destructive_detail')
                    }}</AlertDialogDescription>
                </div>
                <div class="flex flex-wrap justify-end gap-2">
                    <AlertDialogCancel>{{
                        t('collector.back')
                    }}</AlertDialogCancel>
                    <Button
                        type="button"
                        variant="destructive"
                        @click="
                            confirm = false;
                            submit();
                        "
                        >{{ t('collector.actions.' + action) }}</Button
                    >
                </div>
            </AlertDialogContent>
        </AlertDialog>
    </form>
</template>
