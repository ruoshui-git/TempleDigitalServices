<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import type { PDFDocumentLoadingTask } from 'pdfjs-dist';
import type { ManualAssetRef } from '@/lib/desk';

const props = defineProps<{
    asset: ManualAssetRef;
    generation?: number;
    staffReviewed?: boolean;
    title: string;
}>();
const { t } = useI18n();
const image = ref<string>();
const pages = ref<HTMLDivElement>();
const failed = ref(false);
const abort = new AbortController();
let task: PDFDocumentLoadingTask | undefined;
const slot = props.asset.mime === 'application/pdf' ? 'reviewed_pdf' : 'image';
const url = props.staffReviewed
    ? `/console/documents/${props.asset.document_public_id}/files/reviewed_pdf`
    : `/kiosk/documents/${props.asset.document_public_id}/files/${slot}?generation=${props.generation}`;

onMounted(async () => {
    try {
        if (slot === 'image') {
            const response = await fetch(url, {
                cache: 'no-store',
                signal: abort.signal,
            });
            if (!response.ok) throw new Error();
            const blob = await response.blob();
            if (!abort.signal.aborted) image.value = URL.createObjectURL(blob);
            return;
        }
        const [{ getDocument, GlobalWorkerOptions }, { default: worker }] =
            await Promise.all([
                import('pdfjs-dist'),
                import('pdfjs-dist/build/pdf.worker.min.mjs?url'),
            ]);
        if (abort.signal.aborted) return;
        GlobalWorkerOptions.workerSrc = worker;
        task = getDocument({ url });
        const pdf = await task.promise;
        for (
            let number = 1;
            number <= pdf.numPages && !abort.signal.aborted;
            number++
        ) {
            const page = await pdf.getPage(number);
            if (abort.signal.aborted) break;
            const viewport = page.getViewport({ scale: 1.5 });
            const canvas = document.createElement('canvas');
            canvas.width = viewport.width;
            canvas.height = viewport.height;
            canvas.className = 'mx-auto h-auto max-w-full';
            canvas.setAttribute('aria-label', t('desk.pdfPage', { number }));
            await page.render({ canvas, viewport }).promise;
            if (!abort.signal.aborted) pages.value?.append(canvas);
        }
    } catch {
        if (!abort.signal.aborted) failed.value = true;
    }
});

onBeforeUnmount(() => {
    abort.abort();
    if (image.value) URL.revokeObjectURL(image.value);
    void task?.destroy();
});
</script>

<template>
    <p v-if="failed" role="alert">{{ t('desk.fileUnavailable') }}</p>
    <img
        v-else-if="image"
        :src="image"
        :alt="title"
        class="mx-auto max-h-[65vh] max-w-full object-contain"
    />
    <div v-else ref="pages" class="space-y-4" />
</template>
