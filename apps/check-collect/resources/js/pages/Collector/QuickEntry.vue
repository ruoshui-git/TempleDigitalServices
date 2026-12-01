<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Plus, ScanLine } from '@lucide/vue';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import Field from '@/components/collector/Field.vue';
import FormErrors from '@/components/collector/FormErrors.vue';
import PhotoField from '@/components/collector/PhotoField.vue';
import PurposeFields from '@/components/collector/PurposeFields.vue';
import ValueFields from '@/components/collector/ValueFields.vue';
import {
    checksUrl,
    CollectorError,
    fieldError,
    materialKeys,
    noteKeys,
    purposeChoice,
    request,
    sides,
    type CheckDetail,
    type FieldValues,
    type Location,
    type Purpose,
    type QuickEntry,
    type Side,
} from '@/components/collector/collector';

const props = defineProps<{ purposes: Purpose[]; locations: Location[] }>();
const { t } = useI18n();
const values = ref(emptyValues());
const photos = ref<Partial<Record<Side, File>>>({});
const loadingPhoto = ref<Partial<Record<Side, boolean>>>({});
const locationId = ref(props.locations[0]?.public_id ?? '');
const location = computed(() =>
    props.locations.find((item) => item.public_id === locationId.value),
);
const purposeId = ref(props.purposes[0]?.public_id ?? '');
const custom = ref('');
const custody = ref<QuickEntry['custody']>('received');
const verification =
    ref<QuickEntry['verification']['verification']>('unverified');
const note = ref('');
const accept = ref(false);
const predecessor = ref<string | null>(null);
const override = ref('');
const intent = ref(false);
const pending = ref(false);
const completed = ref<CheckDetail>();
const error = ref<CollectorError>();
const errors = computed(() => error.value?.fields ?? {});
const epoch = ref(0);
const ids = {
    ...Object.fromEntries(
        [...materialKeys, ...noteKeys, ...sides].map((key) => [
            key,
            'quick-' + key,
        ]),
    ),
    location_public_id: 'quick-location',
    purpose_category_id: 'quick-purpose',
    purpose: 'quick-purpose',
    label: 'quick-purpose-custom',
    intent: 'quick-intent',
    custody: 'quick-custody',
    verification: 'quick-verification',
    note: 'quick-discrepancy',
    reason: 'quick-override',
    replaces_check_id: 'quick-predecessor',
};

onMounted(() => {
    const params = new URLSearchParams(window.location.hash.slice(1));
    const previous = params.get('replacement');
    const scoped = params.get('location');
    if (
        previous &&
        /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(previous) &&
        props.locations.some((item) => item.public_id === scoped)
    ) {
        predecessor.value = previous;
        locationId.value = scoped!;
    }
});

watch(custody, (value) => {
    if (value !== 'received') verification.value = 'unverified';
});
watch(verification, (value) => {
    if (value !== 'verified') accept.value = false;
});

function emptyValues(): FieldValues {
    return {
        member_name: '',
        payer_name: '',
        check_number: '',
        check_date: '',
        amount: '',
        contact: '',
        notes: '',
        staff_notes: '',
    };
}

function nullable(value: string) {
    return value.trim() || null;
}

async function save() {
    if (
        pending.value ||
        !intent.value ||
        !location.value ||
        Object.values(loadingPhoto.value).some(Boolean)
    )
        return;
    pending.value = true;
    error.value = undefined;
    completed.value = undefined;
    const data: QuickEntry = {
        location_public_id: locationId.value,
        values: {
            ...values.value,
            payer_name: nullable(values.value.payer_name),
            contact: nullable(values.value.contact),
            notes: nullable(values.value.notes),
            staff_notes: nullable(values.value.staff_notes),
            purpose: purposeChoice(purposeId.value, custom.value),
        },
        custody: custody.value,
        verification:
            verification.value === 'discrepancy'
                ? { verification: 'discrepancy', note: note.value }
                : { verification: verification.value, note: null },
        accept: accept.value,
        replaces_check_id: predecessor.value,
        override: override.value.trim()
            ? { warning: 'possible_duplicate', reason: override.value }
            : null,
        attestation: { intent: true },
    };
    let body: QuickEntry | FormData = data;
    if (photos.value.front || photos.value.back) {
        const multipart = new FormData();
        multipart.set('data', JSON.stringify(data));
        for (const side of sides) {
            const file = photos.value[side];
            if (file) multipart.set(side, file);
        }
        body = multipart;
    }
    try {
        const { data: check } = await request<CheckDetail>(checksUrl, {
            method: 'POST',
            body,
        });
        completed.value = check;
        toast.success(
            t('collector.entry_saved', { number: check.check_number }),
        );
        values.value = emptyValues();
        photos.value = {};
        loadingPhoto.value = {};
        verification.value = 'unverified';
        note.value = '';
        override.value = '';
        intent.value = false;
        if (predecessor.value) clearPredecessor();
        epoch.value++;
        void nextTick(() =>
            document.getElementById('quick-member_name')?.focus(),
        );
    } catch (cause) {
        error.value =
            cause instanceof CollectorError
                ? cause
                : new CollectorError('', 'E-REQUEST');
    } finally {
        pending.value = false;
    }
}

function clearPredecessor() {
    predecessor.value = null;
    history.replaceState(
        history.state,
        '',
        window.location.pathname + window.location.search,
    );
}
</script>

<template>
    <Head :title="t('collector.quick')" />
    <div class="mx-auto max-w-5xl space-y-4">
        <Button as-child variant="outline"
            ><Link :href="checksUrl"
                ><ArrowLeft aria-hidden="true" />{{
                    t('collector.workspace')
                }}</Link
            ></Button
        >
        <div>
            <h1 class="text-[length:var(--tds-h1-size)] font-semibold">
                {{ t('collector.quick') }}
            </h1>
            <p class="mt-1 text-muted-foreground">
                {{ t('collector.quick_summary') }}
            </p>
        </div>
        <p v-if="!locations.length" class="rounded-lg border bg-card p-4">
            {{ t('collector.no_locations') }}
        </p>
        <form
            v-else
            class="space-y-4"
            :aria-busy="pending"
            @submit.prevent="save"
        >
            <p class="text-sm text-muted-foreground">
                {{ t('collector.required_legend') }}
            </p>
            <p
                v-if="completed"
                role="status"
                class="rounded-lg border bg-tds-success-tint p-3 text-tds-success"
            >
                {{
                    t('collector.entry_saved', {
                        number: completed.check_number,
                    })
                }}
            </p>
            <p
                v-if="error"
                role="alert"
                class="rounded-lg border border-destructive p-3 text-destructive"
            >
                {{ error.message || t('collector.request_error') }}（{{
                    error.code
                }}）
            </p>
            <FormErrors :errors="errors" :ids="ids" />
            <div
                v-if="predecessor"
                class="flex flex-wrap items-center gap-2 rounded-lg border bg-card p-3"
            >
                <p id="quick-predecessor" class="break-all">
                    {{ t('collector.replacing', { id: predecessor }) }}
                </p>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="clearPredecessor"
                    >{{ t('collector.clear') }}</Button
                >
            </div>
            <div
                class="grid items-start gap-4 lg:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)]"
            >
                <section class="grid gap-4 rounded-lg border bg-card p-4">
                    <h2 class="text-[length:var(--tds-h2-size)] font-semibold">
                        {{ t('collector.check_data') }}
                    </h2>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <Field
                            id="quick-location"
                            :label="t('collector.location')"
                            :error="fieldError(errors, 'location_public_id')"
                            required
                        >
                            <select
                                id="quick-location"
                                v-model="locationId"
                                required
                                :disabled="Boolean(predecessor)"
                                class="h-9 w-full rounded-md border bg-background px-2"
                            >
                                <option
                                    v-for="item in locations"
                                    :key="item.public_id"
                                    :value="item.public_id"
                                >
                                    {{ item.name }}
                                </option>
                            </select>
                        </Field>
                        <PurposeFields
                            id="quick-purpose"
                            v-model:selected="purposeId"
                            v-model:custom="custom"
                            :purposes="purposes"
                            :error="
                                fieldError(
                                    errors,
                                    'purpose',
                                    'purpose_category_id',
                                    'label',
                                )
                            "
                        />
                        <ValueFields
                            :key="epoch"
                            v-model="values"
                            :keys="materialKeys"
                            :errors="errors"
                            prefix="quick-"
                        />
                    </div>
                    <details class="rounded-lg border p-3">
                        <summary class="cursor-pointer font-medium">
                            {{ t('collector.additional') }}
                        </summary>
                        <div class="mt-3 grid gap-3">
                            <ValueFields
                                v-model="values"
                                :keys="noteKeys"
                                :errors="errors"
                                prefix="quick-"
                            />
                        </div>
                    </details>
                </section>
                <section class="grid gap-4 rounded-lg border bg-card p-4">
                    <h2 class="text-[length:var(--tds-h2-size)] font-semibold">
                        {{ t('collector.physical_check') }}
                    </h2>
                    <div class="grid grid-cols-2 gap-3">
                        <Field
                            id="quick-custody"
                            :label="t('collector.fields.custody')"
                            required
                        >
                            <select
                                id="quick-custody"
                                v-model="custody"
                                class="h-9 w-full rounded-md border bg-background px-2"
                            >
                                <option value="received">
                                    {{ t('collector.received') }}
                                </option>
                                <option value="not_received">
                                    {{ t('collector.not_received') }}
                                </option>
                            </select>
                        </Field>
                        <Field
                            id="quick-verification"
                            :label="t('collector.fields.verification')"
                            required
                        >
                            <select
                                id="quick-verification"
                                v-model="verification"
                                :disabled="custody !== 'received'"
                                class="h-9 w-full rounded-md border bg-background px-2"
                            >
                                <option
                                    v-for="item in [
                                        'unverified',
                                        'verified',
                                        'discrepancy',
                                    ]"
                                    :key="item"
                                    :value="item"
                                >
                                    {{ t('collector.verification.' + item) }}
                                </option>
                            </select>
                        </Field>
                    </div>
                    <Field
                        v-if="verification === 'discrepancy'"
                        id="quick-discrepancy"
                        :label="t('collector.discrepancy_note')"
                        :error="fieldError(errors, 'note')"
                        required
                    >
                        <textarea
                            id="quick-discrepancy"
                            v-model="note"
                            required
                            maxlength="500"
                            class="min-h-20 w-full rounded-md border bg-background p-2"
                        />
                    </Field>
                    <label
                        v-if="verification === 'verified'"
                        class="flex min-h-[var(--tds-target)] items-center gap-2"
                    >
                        <input
                            v-model="accept"
                            type="checkbox"
                            class="size-4 accent-primary [min-block-size:1rem]"
                        />{{ t('collector.accept_entry') }}
                    </label>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div
                            v-for="side in sides"
                            :key="side + epoch"
                            class="min-w-0"
                        >
                            <PhotoField
                                :id="'quick-' + side"
                                v-model="photos[side]"
                                :side="side"
                                :required="location?.required[side]"
                                :error="fieldError(errors, side)"
                                @loading="loadingPhoto[side] = $event"
                            />
                        </div>
                    </div>
                    <Field
                        v-if="error?.code === 'E-DUPLICATE' || override"
                        id="quick-override"
                        :label="t('collector.duplicate_override')"
                        :error="fieldError(errors, 'reason')"
                    >
                        <textarea
                            id="quick-override"
                            v-model="override"
                            maxlength="500"
                            class="min-h-20 w-full rounded-md border bg-background p-2"
                        />
                    </Field>
                </section>
            </div>
            <div class="space-y-3 rounded-lg border bg-card p-4">
                <label
                    for="quick-intent"
                    class="flex min-h-[var(--tds-target)] items-center gap-2 font-medium"
                >
                    <input
                        id="quick-intent"
                        v-model="intent"
                        type="checkbox"
                        required
                        class="size-4 accent-primary [min-block-size:1rem]"
                    />
                    {{ t('collector.attestation') }}
                </label>
                <Button
                    type="submit"
                    :disabled="
                        pending || Object.values(loadingPhoto).some(Boolean)
                    "
                    ><Spinner v-if="pending" aria-hidden="true" /><Plus
                        v-else
                        aria-hidden="true"
                    />{{ t('collector.save_entry') }}</Button
                >
            </div>
        </form>
        <div
            v-if="!locations.length"
            class="flex items-center gap-2 text-muted-foreground"
        >
            <ScanLine aria-hidden="true" class="size-4" />{{
                t('collector.quick_blocked')
            }}
        </div>
    </div>
</template>
