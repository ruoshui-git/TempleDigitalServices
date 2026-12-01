<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import type { ManualAssetRef } from '@/lib/desk';
import DocumentReader from './DocumentReader.vue';

const props = defineProps<{
    asset: ManualAssetRef;
    url: string;
    title: string;
}>();
const { t } = useI18n();
const image = ref<string>();
const failed = ref(false);
const abort = new AbortController();

onMounted(async () => {
    if (props.asset.mime === 'application/pdf') return;
    try {
        const response = await fetch(props.url, {
            cache: 'no-store',
            signal: abort.signal,
        });
        if (!response.ok) throw new Error();
        const blob = await response.blob();
        if (!abort.signal.aborted) image.value = URL.createObjectURL(blob);
    } catch {
        if (!abort.signal.aborted) failed.value = true;
    }
});

onBeforeUnmount(() => {
    abort.abort();
    if (image.value) URL.revokeObjectURL(image.value);
});
</script>

<template>
    <DocumentReader
        v-if="asset.mime === 'application/pdf'"
        :document="asset"
        :url="url"
    />
    <p v-else-if="failed" role="alert">{{ t('desk.fileUnavailable') }}</p>
    <img
        v-else-if="image"
        :src="image"
        :alt="title"
        class="mx-auto max-h-[65vh] max-w-full object-contain"
        @error="failed = true"
    />
</template>
