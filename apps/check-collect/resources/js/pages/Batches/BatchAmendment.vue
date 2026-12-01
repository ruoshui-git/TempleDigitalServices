<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import BatchSelect from './BatchSelect.vue';
import { useBatchDisplay } from './batch-ui';
import type {
    AmendmentPublish,
    ManifestRow,
    Purpose,
    ReportView,
} from '../../../../../../docs/project/contracts/contracts';

type Delta = AmendmentPublish['deltas'][number];
const props = defineProps<{
    publication: ReportView;
    purposes: Purpose[];
    busy: boolean;
}>();
const emit = defineEmits<{ publish: [data: AmendmentPublish] }>();
const { t, locale } = useI18n();
const { amount } = useBatchDisplay();
const check = ref('');
const field = ref<Delta['field']>('notes');
const after = ref('');
const purpose = ref('');
const reason = ref('');
const deltas = ref<Delta[]>([]);
const invalid = ref(false);
const rows = computed(() => props.publication.manifest.rows);
const choices = computed(() =>
    rows.value.map((row) => ({
        value: row.check_public_id,
        label: `${row.check_number} · ${row.member_name}`,
    })),
);
const fields = computed(() =>
    (['notes', 'amount_cents', 'purpose'] as const).map((value) => ({
        value,
        label: t(`batches.change_${value}`),
    })),
);
const purposeChoices = computed(() => [
    ...props.purposes.map((entry) => ({
        value: entry.public_id,
        label: locale.value === 'en' ? entry.name_en : entry.name_zh,
    })),
    { value: '*', label: t('batches.customPurpose') },
]);
const selected = computed(() =>
    rows.value.find((row) => row.check_public_id === check.value),
);
const original = computed(() => {
    const row = selected.value;
    if (!row) return '—';
    switch (field.value) {
        case 'notes':
            return row.notes ?? '—';
        case 'amount_cents':
            return amount(row.amount_cents);
        case 'purpose':
            return locale.value === 'en'
                ? row.purpose_label_en
                : row.purpose_label_zh;
        default:
            return '—';
    }
});
watch([check, field, purpose], () => {
    after.value = '';
    invalid.value = false;
});

function delta(row: ManifestRow): Delta | undefined {
    const text = after.value.trim();
    const id = row.check_public_id;
    switch (field.value) {
        case 'notes': {
            const value = text || null;
            if (row.notes !== value)
                return {
                    check_public_id: id,
                    field: 'notes',
                    before: row.notes,
                    after: value,
                };
            return;
        }
        case 'amount_cents': {
            if (!/^\d{1,7}(\.\d{1,2})?$/.test(text)) return;
            const [units, fraction = ''] = text.split('.');
            const cents = Number(units) * 100 + Number(fraction.padEnd(2, '0'));
            if (
                cents > 0 &&
                cents <= 100_000_000 &&
                row.amount_cents !== cents
            ) {
                return {
                    check_public_id: id,
                    field: 'amount_cents',
                    before: row.amount_cents,
                    after: cents,
                };
            }
            return;
        }
        case 'purpose': {
            if (!purpose.value || (purpose.value === '*' && !text)) return;
            const {
                purpose_category_id,
                purpose_label_zh,
                purpose_label_en,
                custom_purpose,
            } = row;
            return {
                check_public_id: id,
                field: 'purpose',
                before: {
                    purpose_category_id,
                    purpose_label_zh,
                    purpose_label_en,
                    custom_purpose,
                },
                after:
                    purpose.value === '*'
                        ? { kind: 'custom', label: text }
                        : {
                              kind: 'category',
                              purpose_category_id: purpose.value,
                          },
            };
        }
    }
}

function stage() {
    if (!selected.value) return;
    const change = delta(selected.value);
    invalid.value =
        !change ||
        deltas.value.some(
            (entry) =>
                entry.check_public_id === change.check_public_id &&
                entry.field === change.field,
        );
    if (!invalid.value && change && deltas.value.length < 100) {
        deltas.value.push(change);
    }
}

function publish() {
    if (reason.value.trim() === '' || deltas.value.length === 0) return;
    emit('publish', {
        expected_base_revision: props.publication.report.report_revision,
        reason: reason.value.trim(),
        deltas: deltas.value,
    });
}
</script>

<template>
    <section class="grid max-w-3xl gap-4" aria-labelledby="amend-heading">
        <h2 id="amend-heading">{{ t('batches.publishAmendment') }}</h2>
        <p class="text-sm text-muted-foreground">
            {{ t('batches.amendHelp') }}
        </p>
        <form class="grid gap-4" @submit.prevent="publish">
            <div class="grid gap-4 sm:grid-cols-2">
                <BatchSelect
                    id="amend-check"
                    v-model="check"
                    :label="t('batches.check')"
                    :choices="choices"
                    :disabled="busy"
                />
                <BatchSelect
                    id="amend-field"
                    v-model="field"
                    :label="t('batches.field')"
                    :choices="fields"
                    :disabled="busy || !check"
                />
            </div>
            <template v-if="selected">
                <p class="break-words text-sm">
                    {{ t('batches.before') }} <strong>{{ original }}</strong>
                </p>
                <BatchSelect
                    v-if="field === 'purpose'"
                    id="amend-purpose"
                    v-model="purpose"
                    :label="t('batches.after')"
                    :choices="purposeChoices"
                    :disabled="busy"
                />
                <div
                    v-if="field !== 'purpose' || purpose === '*'"
                    class="grid gap-2"
                >
                    <Label for="amend-after">{{
                        t(
                            field === 'purpose'
                                ? 'batches.customPurpose'
                                : 'batches.after',
                        )
                    }}</Label>
                    <textarea
                        v-if="field === 'notes'"
                        id="amend-after"
                        v-model="after"
                        rows="3"
                        maxlength="500"
                        :disabled="busy"
                        class="rounded-md border border-input bg-background p-2"
                    />
                    <div v-else class="relative">
                        <span
                            v-if="field === 'amount_cents'"
                            aria-hidden="true"
                            class="pointer-events-none absolute inset-y-0 left-3 grid place-content-center text-muted-foreground"
                            >$</span
                        >
                        <Input
                            id="amend-after"
                            v-model="after"
                            :inputmode="
                                field === 'amount_cents' ? 'decimal' : 'text'
                            "
                            :maxlength="field === 'amount_cents' ? 10 : 120"
                            :class="{ 'pl-7': field === 'amount_cents' }"
                            :disabled="busy"
                        />
                    </div>
                </div>
                <p v-if="invalid" role="alert" class="text-sm text-destructive">
                    {{ t('batches.invalidChange') }}
                </p>
                <div>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="busy || deltas.length >= 100"
                        @click="stage"
                        >{{ t('batches.addChange') }}</Button
                    >
                </div>
            </template>
            <ul v-if="deltas.length" class="grid gap-2">
                <li
                    v-for="(change, index) in deltas"
                    :key="change.check_public_id + change.field"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-md border p-2"
                >
                    <span
                        >{{
                            choices.find(
                                (choice) =>
                                    choice.value === change.check_public_id,
                            )?.label
                        }}
                        · {{ t('batches.change_' + change.field) }}</span
                    >
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="busy"
                        @click="deltas.splice(index, 1)"
                        >{{ t('batches.removeChange') }}</Button
                    >
                </li>
            </ul>
            <div class="grid gap-2">
                <Label for="amend-reason">{{ t('batches.reason') }} *</Label>
                <Input
                    id="amend-reason"
                    v-model="reason"
                    required
                    maxlength="500"
                    :disabled="busy"
                />
            </div>
            <div>
                <Button
                    type="submit"
                    :disabled="busy || !deltas.length || !reason.trim()"
                    ><Spinner v-if="busy" aria-hidden="true" />{{
                        t('batches.publishAmendment')
                    }}</Button
                >
            </div>
        </form>
    </section>
</template>
