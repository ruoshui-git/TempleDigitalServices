<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { Screen, Text } from '@/lib/desk';

const props = defineProps<{ screen: Screen; headingTag?: 'h1' | 'h3' }>();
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
    if ('message_key' in payload)
        return t(
            'history.guidedMessages.' + payload.message_key.split('.').at(-1),
        );
    if (props.screen.type === 'welcome') return t('desk.welcomeBody');
    return null;
});
</script>

<template>
    <div class="space-y-4">
        <component :is="headingTag ?? 'h1'" class="break-words">{{
            heading
        }}</component>
        <p
            v-if="screen.type === 'external_app' && screen.payload.banner"
            class="rounded-md border bg-tds-warning-tint p-3 font-medium text-tds-warning"
        >
            <span lang="zh-CN">{{ screen.payload.banner.zh }}</span>
            <span v-if="locale === 'en'" class="block">{{
                screen.payload.banner.en
            }}</span>
        </p>
        <p v-if="body" class="whitespace-pre-wrap break-words">{{ body }}</p>
        <slot />
    </div>
</template>
