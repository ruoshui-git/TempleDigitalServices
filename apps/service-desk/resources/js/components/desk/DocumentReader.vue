<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import type {
    PDFDocumentLoadingTask,
    PDFDocumentProxy,
    RenderTask,
} from 'pdfjs-dist';
import { Button } from '@/components/ui/button';
import type { GuidedDocumentRef } from '@/lib/guided';

const props = defineProps<{
    document: GuidedDocumentRef;
    url: string;
    guided?: boolean;
}>();
const emit = defineEmits<{ reachedLastPage: [number] }>();
const { t } = useI18n();
const number = ref(1);
const rendered = ref(false);
const failed = ref(false);
const viewer = ref<HTMLDivElement>();
const canvas = ref<HTMLCanvasElement>();
const accessibleText = ref('');
const abort = new AbortController();
let task: PDFDocumentLoadingTask | undefined;
let pdf: PDFDocumentProxy | undefined;
let rendering: RenderTask | undefined;

function reportProgress() {
    const container = viewer.value;
    if (!rendered.value || !container || number.value !== props.document.pages)
        return;
    if (
        container.scrollHeight - container.scrollTop - container.clientHeight <=
        4
    ) {
        emit('reachedLastPage', number.value);
    }
}

async function render(pageNumber: number) {
    if (!pdf || abort.signal.aborted) return;
    rendered.value = false;
    accessibleText.value = '';
    emit('reachedLastPage', 0);
    number.value = pageNumber;
    try {
        const page = await pdf.getPage(pageNumber);
        await nextTick();
        const target = canvas.value;
        if (!target || abort.signal.aborted) return;
        const viewport = page.getViewport({ scale: 1.5 });
        target.width = Math.ceil(viewport.width);
        target.height = Math.ceil(viewport.height);
        rendering = page.render({ canvas: target, viewport });
        const [text] = await Promise.all([
            page.getTextContent(),
            rendering.promise,
        ]);
        if (abort.signal.aborted) return;
        accessibleText.value = text.items
            .map((item) =>
                'str' in item ? item.str + (item.hasEOL ? '\n' : ' ') : '',
            )
            .join('');
        rendered.value = true;
        await nextTick();
        if (viewer.value) viewer.value.scrollTop = 0;
        reportProgress();
    } catch {
        if (!abort.signal.aborted) failed.value = true;
    }
}

onMounted(async () => {
    try {
        const document = props.document;
        const [
            { getDocument, GlobalWorkerOptions },
            { default: worker },
            response,
        ] = await Promise.all([
            import('pdfjs-dist'),
            import('pdfjs-dist/build/pdf.worker.min.mjs?url'),
            fetch(props.url, {
                cache: 'no-store',
                signal: abort.signal,
            }),
        ]);
        if (!response.ok || abort.signal.aborted) throw new Error();
        const data = await response.arrayBuffer();
        const hash = await crypto.subtle.digest('SHA-256', data);
        const hex = Array.from(new Uint8Array(hash), (byte) =>
            byte.toString(16).padStart(2, '0'),
        ).join('');
        if (hex !== document.sha256 || abort.signal.aborted) throw new Error();
        GlobalWorkerOptions.workerSrc = worker;
        task = getDocument({ data, useWasm: false, disableFontFace: true });
        pdf = await task.promise;
        if (pdf.numPages !== document.pages) throw new Error();
        await render(1);
    } catch {
        if (!abort.signal.aborted) failed.value = true;
    }
});

onBeforeUnmount(() => {
    abort.abort();
    rendering?.cancel();
    void task?.destroy();
    if (canvas.value) {
        canvas.value.width = 0;
        canvas.value.height = 0;
    }
    accessibleText.value = '';
    pdf = undefined;
});
</script>

<template>
    <div class="space-y-3">
        <p v-if="failed" role="alert" class="text-destructive">
            {{ t(guided ? 'guided.fileError' : 'desk.documentLoadError') }}
        </p>
        <template v-else>
            <div
                class="flex flex-wrap items-center gap-2"
                :class="
                    document.pages > 1 ? 'justify-between' : 'justify-center'
                "
            >
                <Button
                    v-if="document.pages > 1"
                    type="button"
                    variant="outline"
                    :disabled="!rendered || number === 1"
                    @click="render(number - 1)"
                >
                    {{ t('guided.previousPage') }}
                </Button>
                <p role="status">
                    {{ t('guided.page', { number, total: document.pages }) }}
                </p>
                <Button
                    v-if="document.pages > 1"
                    type="button"
                    variant="outline"
                    :disabled="!rendered || number === document.pages"
                    @click="render(number + 1)"
                >
                    {{ t('guided.nextPage') }}
                </Button>
            </div>
            <div
                ref="viewer"
                role="region"
                tabindex="0"
                :aria-label="t(guided ? 'guided.pdfRegion' : 'desk.pdfRegion')"
                class="max-h-[46dvh] overflow-y-auto rounded-lg border bg-muted p-2 focus-visible:ring-2 focus-visible:ring-ring"
                @scroll.passive="reportProgress"
            >
                <p v-if="!rendered" role="status" class="p-6 text-center">
                    {{ t(guided ? 'guided.loadingPdf' : 'desk.loadingPdf') }}
                </p>
                <canvas
                    v-show="rendered"
                    ref="canvas"
                    data-testid="document-pdf-page"
                    aria-hidden="true"
                    class="mx-auto block h-auto w-full max-w-full"
                />
                <p v-if="rendered" class="sr-only">{{ accessibleText }}</p>
            </div>
        </template>
    </div>
</template>
