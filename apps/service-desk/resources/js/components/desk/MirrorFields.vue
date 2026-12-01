<script setup lang="ts">
import { computed, defineAsyncComponent } from 'vue';
import type { Component } from 'vue';
import { useI18n } from 'vue-i18n';
import type { RegistrationDraft, RegistrationFields } from '@/lib/desk';

const { t } = useI18n();
const props = defineProps<{ values: RegistrationDraft | RegistrationFields }>();
const renderers = import.meta.glob<{ default: Component }>(
    './guided/RegistrationFieldsView.vue',
);
const load = renderers['./guided/RegistrationFieldsView.vue'];
const guidedRenderer = load ? defineAsyncComponent(load) : null;

const fields = computed(() =>
    Object.entries(props.values).map(([name, value]) => ({
        name,
        value:
            typeof value === 'boolean'
                ? t(value ? 'history.yes' : 'history.no')
                : value && typeof value === 'object'
                  ? [value.name, value.phone].filter(Boolean).join(' · ')
                  : value,
    })),
);
</script>

<template>
    <component :is="guidedRenderer" v-if="guidedRenderer" :values="values" />
    <dl
        v-else
        class="grid grid-cols-[minmax(7rem,auto)_1fr] gap-x-4 gap-y-2 text-start text-sm"
    >
        <template v-for="field in fields" :key="field.name">
            <dt class="text-muted-foreground">
                {{ t('history.fields.' + field.name) }}
            </dt>
            <dd class="min-w-0 break-words">{{ field.value || '—' }}</dd>
        </template>
    </dl>
</template>
