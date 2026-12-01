<script setup lang="ts">
import Pad from 'signature_pad';
import { onBeforeUnmount, onMounted, ref, useTemplateRef, useId } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';

defineProps<{ intent: string }>();
const emit = defineEmits<{ confirm: [png: Blob] }>();
const { t } = useI18n();
const canvas = useTemplateRef('canvas');
const captionId = useId();
const empty = ref(true);
const drawing = ref(false);
let pad: Pad | undefined;
let observer: ResizeObserver | undefined;
let resolution: MediaQueryList | undefined;
let previousWidth = 0;
let previousHeight = 0;
const maxPngDimension = 2048;

function resize() {
    const el = canvas.value;
    if (!el || !pad || drawing.value) return;

    const { width, height } = el.getBoundingClientRect();
    if (!width || !height) return;

    const ratio = Math.min(
        Math.max(window.devicePixelRatio || 1, 1),
        maxPngDimension / Math.max(width, height),
    );
    const pixelWidth = Math.max(1, Math.round(width * ratio));
    const pixelHeight = Math.max(1, Math.round(height * ratio));
    if (
        width === previousWidth &&
        height === previousHeight &&
        el.width === pixelWidth &&
        el.height === pixelHeight
    )
        return;

    const x = previousWidth ? width / previousWidth : 1;
    const y = previousHeight ? height / previousHeight : 1;
    const strokes = pad.toData().map((stroke) => ({
        ...stroke,
        points: stroke.points.map((point) => ({
            ...point,
            x: point.x * x,
            y: point.y * y,
        })),
    }));
    previousWidth = width;
    previousHeight = height;
    el.width = pixelWidth;
    el.height = pixelHeight;
    el.getContext('2d')?.scale(pixelWidth / width, pixelHeight / height);
    pad.fromData(strokes);
    empty.value = pad.isEmpty();
}

function watchResolution() {
    resolution?.removeEventListener('change', watchResolution);
    resolution = matchMedia(`(resolution: ${window.devicePixelRatio}dppx)`);
    resolution.addEventListener('change', watchResolution);
    resize();
}

function beginStroke() {
    drawing.value = true;
}

function endStroke() {
    drawing.value = false;
    empty.value = pad?.isEmpty() ?? true;
    resize();
}

function clear() {
    pad?.clear();
    empty.value = true;
}

function confirm() {
    if (empty.value || drawing.value) return;
    canvas.value?.toBlob((png) => {
        if (png) emit('confirm', png);
    }, 'image/png');
}

onMounted(() => {
    const el = canvas.value;
    if (!el) return;
    const style = getComputedStyle(el);
    pad = new Pad(el, {
        penColor: style.getPropertyValue('--tds-text').trim(),
        backgroundColor: style.getPropertyValue('--tds-surface').trim(),
    });
    pad.addEventListener('beginStroke', beginStroke);
    pad.addEventListener('endStroke', endStroke);
    observer = new ResizeObserver(resize);
    observer.observe(el);
    watchResolution();
});

onBeforeUnmount(() => {
    observer?.disconnect();
    resolution?.removeEventListener('change', watchResolution);
    pad?.removeEventListener('beginStroke', beginStroke);
    pad?.removeEventListener('endStroke', endStroke);
    pad?.off();
});
</script>

<template>
    <div class="space-y-3">
        <p>{{ intent }}</p>
        <figure class="overflow-hidden rounded-lg border bg-card">
            <div class="relative">
                <canvas
                    ref="canvas"
                    :aria-labelledby="captionId"
                    class="block aspect-[3/1] w-full touch-none"
                />
                <div
                    aria-hidden="true"
                    class="pointer-events-none absolute inset-x-4 bottom-1/4 border-t border-tds-neutral-400"
                />
            </div>
            <figcaption :id="captionId" class="px-4 py-2 text-muted-foreground">
                {{ t('design.signature.caption') }}
            </figcaption>
        </figure>
        <div data-signature-actions class="flex flex-wrap gap-2">
            <Button
                type="button"
                variant="outline"
                :disabled="empty || drawing"
                @click="clear"
                >{{ t('design.signature.clear') }}</Button
            >
            <Button
                type="button"
                :disabled="empty || drawing"
                @click="confirm"
                >{{ t('design.signature.confirm') }}</Button
            >
            <slot name="actions" />
        </div>
    </div>
</template>
