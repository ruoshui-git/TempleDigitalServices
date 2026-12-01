<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { MemberFields } from './memberApi';

export type DetailKey = Exclude<keyof MemberFields, 'purpose_category_id'>;

const props = defineProps<{
    errors: Record<string, string[]>;
    busy: boolean;
}>();
const model = defineModel<Record<DetailKey, string>>({ required: true });
const emit = defineEmits<{
    blur: [name: DetailKey];
    change: [name: DetailKey];
}>();
const { t, te } = useI18n();

function errorText(key: string) {
    const message = props.errors[key]?.[0];
    return message?.startsWith('member.validation.') && te(message)
        ? t(message)
        : (message ?? t('member.invalidField'));
}

const fields = [
    {
        key: 'member_name',
        required: true,
        max: 120,
        type: 'text',
        mode: 'text',
    },
    {
        key: 'payer_name',
        required: false,
        max: 120,
        type: 'text',
        mode: 'text',
    },
    {
        key: 'check_number',
        required: true,
        max: 15,
        type: 'text',
        mode: 'numeric',
    },
    {
        key: 'check_date',
        required: true,
        max: undefined,
        type: 'date',
        mode: 'text',
    },
    { key: 'amount', required: true, max: 10, type: 'text', mode: 'decimal' },
    { key: 'contact', required: false, max: 200, type: 'text', mode: 'text' },
] as const;

const errors = computed(() =>
    Object.keys(props.errors).filter(
        (key) => key === 'notes' || fields.some((field) => field.key === key),
    ),
);
</script>

<template>
    <div class="space-y-5">
        <div
            v-if="errors.length"
            role="alert"
            class="rounded-lg border border-tds-error/30 bg-tds-error-tint p-3 text-tds-error"
        >
            <p>{{ t('member.fieldPrompt') }}</p>
            <ul class="ml-5 list-disc">
                <li v-for="key in errors" :key="key">
                    <a :href="`#${key}`" class="underline">{{
                        t(`member.fields.${key}`)
                    }}</a>
                </li>
            </ul>
        </div>
        <p class="text-muted-foreground">
            <small>{{ t('member.required') }}</small>
        </p>
        <div v-for="field in fields" :key="field.key" class="space-y-2">
            <Label
                :for="field.key"
                class="inline text-[length:var(--tds-body-size)]"
            >
                {{ t(`member.fields.${field.key}`) }}
                <span v-if="field.required" aria-hidden="true">*</span>
                <small v-else class="text-muted-foreground">{{
                    t('member.optional')
                }}</small>
            </Label>
            <div class="flex items-center gap-2">
                <span v-if="field.key === 'amount'" aria-hidden="true">$</span>
                <Input
                    :id="field.key"
                    v-model="model[field.key]"
                    :name="field.key"
                    :type="field.type"
                    :inputmode="field.mode"
                    :maxlength="field.max"
                    :required="field.required"
                    :disabled="busy"
                    :aria-invalid="Boolean(props.errors[field.key])"
                    :aria-describedby="
                        props.errors[field.key]
                            ? `${field.key}-error`
                            : undefined
                    "
                    autocomplete="off"
                    class="scroll-mb-24 bg-card text-[length:var(--tds-body-size)] tabular-nums"
                    @blur="emit('blur', field.key)"
                    @update:model-value="emit('change', field.key)"
                />
            </div>
            <small
                v-if="props.errors[field.key]"
                :id="`${field.key}-error`"
                class="text-tds-error"
                >{{ errorText(field.key) }}</small
            >
        </div>
        <div class="space-y-2">
            <Label
                for="notes"
                class="inline text-[length:var(--tds-body-size)]"
            >
                {{ t('member.fields.notes') }}
                <small class="text-muted-foreground">{{
                    t('member.optional')
                }}</small>
            </Label>
            <textarea
                id="notes"
                v-model="model.notes"
                name="notes"
                rows="2"
                maxlength="500"
                :disabled="busy"
                :aria-invalid="Boolean(props.errors.notes)"
                :aria-describedby="
                    props.errors.notes ? 'notes-error' : undefined
                "
                class="block w-full scroll-mb-24 rounded-md border border-input bg-card px-3 py-2 aria-invalid:border-destructive"
                @blur="emit('blur', 'notes')"
                @input="emit('change', 'notes')"
            ></textarea>
            <small
                v-if="props.errors.notes"
                id="notes-error"
                class="text-tds-error"
                >{{ t('member.invalidField') }}</small
            >
        </div>
    </div>
</template>
