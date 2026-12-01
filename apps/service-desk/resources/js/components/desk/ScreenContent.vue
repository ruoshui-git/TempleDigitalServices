<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { Screen, Text } from '@/lib/desk';

const props = defineProps<{ screen: Screen }>();
const { locale, t } = useI18n();
const text = (value: Text) => value[locale.value === 'en' ? 'en' : 'zh'];

const heading = computed(() => {
    const screen = props.screen;
    if ('heading' in screen.payload) return text(screen.payload.heading);
    if ('title' in screen.payload) return text(screen.payload.title);
    if (screen.type === 'external_app') return text(screen.payload.names);
    return t('desk.screens.' + screen.type);
});

const body = computed(() => {
    const { payload } = props.screen;
    if ('body' in payload) return text(payload.body);
    if ('message' in payload && payload.message) return text(payload.message);
    if ('banner' in payload && payload.banner) return text(payload.banner);
    if (props.screen.type === 'welcome') return t('desk.welcomeBody');
    return null;
});
</script>

<template>
    <div class="space-y-4">
        <h1 class="break-words">{{ heading }}</h1>
        <p v-if="body" class="whitespace-pre-wrap break-words">{{ body }}</p>
        <slot />
    </div>
</template>
