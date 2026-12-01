<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { RegistrationDraft, RegistrationFields } from '@/lib/guided';

const props = defineProps<{ values: RegistrationDraft | RegistrationFields }>();
const { t } = useI18n();
const answer = (value: boolean | null) =>
    value === null ? null : t(value ? 'guided.yes' : 'guided.no');
const rows = computed(() => {
    const values = props.values;
    return {
        name: values.name,
        phone: values.phone,
        email: values.email,
        address: values.address,
        preferred_language: values.preferred_language
            ? t('guided.languages.' + values.preferred_language)
            : null,
        emergency_name: values.emergency_contact?.name,
        emergency_phone: values.emergency_contact?.phone,
        consent_registration: answer(values.consent_registration),
        consent_contact: answer(values.consent_contact),
    };
});
</script>

<template>
    <dl
        class="grid gap-x-6 gap-y-3 rounded-lg border bg-background p-4 text-start sm:grid-cols-2"
    >
        <div v-for="(value, key) in rows" :key="key" class="min-w-0">
            <dt
                class="text-[length:var(--tds-small-size)] text-muted-foreground"
            >
                {{ t('guided.fields.' + key) }}
            </dt>
            <dd class="wrap-anywhere font-medium">{{ value ?? '—' }}</dd>
        </div>
    </dl>
</template>
