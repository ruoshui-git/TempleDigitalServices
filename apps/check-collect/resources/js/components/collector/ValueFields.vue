<script setup lang="ts">
import { reactive } from 'vue';
import { useI18n } from 'vue-i18n';
import { Input } from '@/components/ui/input';
import Field from './Field.vue';
import { fieldError, limits, type Errors, type FieldValues } from './collector';

type Key = keyof FieldValues;
const props = defineProps<{
    keys: readonly Key[];
    prefix: string;
    errors: Errors;
}>();
const values = defineModel<FieldValues>({ required: true });
const touched = reactive<Partial<Record<Key, boolean>>>({});
const { t } = useI18n();

function localError(key: Key) {
    if (!touched[key]) return;
    const value = values.value[key].trim();
    if (key === 'member_name' && value === '')
        return t('collector.required_field');
    if (key === 'check_number' && !/^[0-9]{1,15}$/.test(value))
        return t('collector.invalid_number');
    if (key === 'check_date' && value === '')
        return t('collector.required_field');
    if (
        key === 'amount' &&
        (!/^[0-9]{1,7}(\.[0-9]{1,2})?$/.test(value) ||
            !/[1-9]/.test(value) ||
            Number(value) > 1_000_000)
    )
        return t('collector.invalid_amount');
}

function error(key: Key) {
    return localError(key) ?? fieldError(props.errors, key, `values.${key}`);
}

function required(key: Key) {
    return ['member_name', 'check_number', 'check_date', 'amount'].includes(
        key,
    );
}
</script>

<template>
    <Field
        v-for="key in keys"
        :id="prefix + key"
        :key="key"
        :label="t('collector.fields.' + key)"
        :required="required(key)"
        :optional="!required(key)"
        :error="error(key)"
    >
        <template #default="{ invalid, description }">
            <textarea
                v-if="key === 'notes' || key === 'staff_notes'"
                :id="prefix + key"
                v-model="values[key]"
                class="min-h-16 w-full rounded-md border bg-card p-2"
                :maxlength="limits[key]"
                :aria-invalid="invalid || undefined"
                :aria-describedby="description"
            />
            <div v-else class="relative">
                <span
                    v-if="key === 'amount'"
                    aria-hidden="true"
                    class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-muted-foreground"
                    >$</span
                >
                <Input
                    :id="prefix + key"
                    v-model="values[key]"
                    :type="key === 'check_date' ? 'date' : 'text'"
                    :maxlength="limits[key]"
                    :inputmode="
                        key === 'check_number'
                            ? 'numeric'
                            : key === 'amount'
                              ? 'decimal'
                              : undefined
                    "
                    :class="{ 'ps-7': key === 'amount' }"
                    :pattern="
                        key === 'check_number'
                            ? '[0-9]{1,15}'
                            : key === 'amount'
                              ? '[0-9]{1,7}(\\.[0-9]{1,2})?'
                              : undefined
                    "
                    :required="required(key)"
                    :aria-invalid="invalid || undefined"
                    :aria-describedby="description"
                    @blur="touched[key] = true"
                />
            </div>
        </template>
    </Field>
</template>
