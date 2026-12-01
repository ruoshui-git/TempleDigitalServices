<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { Input } from '@/components/ui/input';
import Field from './Field.vue';
import { purposeLabel, type Purpose } from './collector';

defineProps<{
    purposes: Purpose[];
    id: string;
    error?: string;
    current?: string | null;
}>();
const selected = defineModel<string>('selected', { required: true });
const custom = defineModel<string>('custom', { required: true });
const { locale, t } = useI18n();
</script>

<template>
    <Field
        :id="id"
        :label="t('collector.fields.purpose')"
        :error="selected === 'custom' ? undefined : error"
        required
    >
        <template #default="{ invalid, description }">
            <select
                :id="id"
                v-model="selected"
                :aria-invalid="invalid || undefined"
                :aria-describedby="description"
                required
                class="h-9 w-full rounded-md border bg-card px-2"
            >
                <option disabled value="">
                    {{ t('collector.select_purpose') }}
                </option>
                <option
                    v-for="purpose in purposes"
                    :key="purpose.public_id"
                    :value="purpose.public_id"
                    :disabled="!purpose.active && purpose.public_id !== current"
                >
                    {{ purposeLabel(purpose, locale)
                    }}{{
                        purpose.active ? '' : ' · ' + t('collector.inactive')
                    }}
                </option>
                <option value="custom">
                    {{ t('collector.custom_purpose') }}
                </option>
            </select>
        </template>
    </Field>
    <Field
        v-if="selected === 'custom'"
        :id="id + '-custom'"
        :label="t('collector.custom_purpose')"
        :error="error"
        required
    >
        <template #default="{ invalid, description }">
            <Input
                :id="id + '-custom'"
                v-model="custom"
                :aria-invalid="invalid || undefined"
                :aria-describedby="description"
                maxlength="120"
                required
            />
        </template>
    </Field>
</template>
