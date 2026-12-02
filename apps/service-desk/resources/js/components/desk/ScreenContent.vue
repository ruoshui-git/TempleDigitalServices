<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { Screen, Text } from '@/lib/desk';
import { screenHeading } from '@/lib/screenHeading';

const props = defineProps<{
    screen: Screen;
    headingTag?: 'h1' | 'h3';
    answered?: boolean;
}>();
const { locale, t } = useI18n();
const text = (value: Text) => value[locale.value === 'en' ? 'en' : 'zh'];

const heading = computed(() =>
    props.answered
        ? t('desk.responseSaved')
        : screenHeading(props.screen, t, locale.value),
);

const body = computed(() => {
    const { payload } = props.screen;
    if ('body' in payload) return text(payload.body);
    if ('message' in payload && payload.message) return text(payload.message);
    if ('message_key' in payload) return t('guided.stayAtDesk');
    if (props.screen.type === 'welcome') return t('desk.welcomeBody');
    return null;
});
</script>

<template>
    <div class="space-y-4">
        <component :is="headingTag ?? 'h1'" class="break-words">{{
            heading
        }}</component>
        <template v-if="!answered">
            <p
                v-if="screen.type === 'external_app' && screen.payload.banner"
                class="rounded-md border bg-tds-warning-tint p-3 font-medium text-tds-warning"
            >
                <span lang="zh-CN">{{ screen.payload.banner.zh }}</span>
                <span v-if="locale === 'en'" class="block">{{
                    screen.payload.banner.en
                }}</span>
            </p>
            <p v-if="body" class="whitespace-pre-wrap break-words">
                {{ body }}
            </p>
            <slot />
        </template>
    </div>
</template>
