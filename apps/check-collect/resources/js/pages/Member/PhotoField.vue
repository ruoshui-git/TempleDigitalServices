<script setup lang="ts">
import { CameraIcon, ImageIcon } from '@lucide/vue';
import { computed, shallowRef, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import MemberNotice from './MemberNotice.vue';
import { photoPath } from './memberApi';
import type { MemberDraft, Side } from './memberApi';

const props = defineProps<{
    draft: MemberDraft;
    side: Side;
    busy: boolean;
    uploading: boolean;
    progress: number | null;
    error: string;
}>();
const emit = defineEmits<{ upload: [file: File] }>();
const { t } = useI18n();
const camera = useTemplateRef('camera');
const album = useTemplateRef('album');
const pending = shallowRef<File>();
const photo = computed(() => props.draft.photos[props.side]);
const label = computed(() =>
    t(props.side === 'front' ? 'member.front' : 'member.backPhoto'),
);
const url = computed(() => {
    const current = photo.value;
    return current
        ? `${photoPath(props.draft.public_id, props.side)}?v=${current.sha256}`
        : '';
});

function choose(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    pending.value = file;
    emit('upload', file);
}
</script>

<template>
    <section
        :aria-label="label"
        class="space-y-3 rounded-lg border bg-card p-4"
    >
        <div class="flex flex-wrap items-baseline justify-between gap-x-4">
            <h2 class="text-[length:var(--tds-h3-size)]">{{ label }}</h2>
            <small class="text-muted-foreground">{{
                t(
                    draft.required[side]
                        ? 'member.photoRequired'
                        : 'member.photoOptional',
                )
            }}</small>
        </div>
        <img
            v-if="photo"
            :key="url"
            :src="url"
            :alt="label"
            :width="photo.width"
            :height="photo.height"
            class="max-h-48 w-full rounded-md border bg-tds-surface-muted object-contain"
        />
        <p v-else class="text-muted-foreground">{{ t('member.noPhoto') }}</p>
        <div class="flex flex-wrap gap-2">
            <input
                ref="camera"
                type="file"
                accept="image/*"
                capture="environment"
                hidden
                :disabled="busy"
                @change="choose"
            />
            <input
                ref="album"
                type="file"
                accept="image/*"
                hidden
                :disabled="busy"
                @change="choose"
            />
            <Button
                :id="`member-photo-${side}`"
                variant="outline"
                type="button"
                :disabled="busy"
                @click="camera?.click()"
            >
                <CameraIcon aria-hidden="true" />{{ t('member.takePhoto') }}
            </Button>
            <Button
                variant="outline"
                type="button"
                :disabled="busy"
                @click="album?.click()"
            >
                <ImageIcon aria-hidden="true" />{{ t('member.choosePhoto') }}
            </Button>
        </div>
        <div aria-live="polite">
            <template v-if="uploading">
                <small>{{
                    t(
                        progress === null
                            ? 'member.processing'
                            : 'member.uploading',
                    )
                }}</small>
                <progress
                    v-if="progress !== null"
                    :aria-label="t('member.uploading')"
                    :value="progress"
                    max="100"
                    class="block h-2 w-full accent-primary"
                ></progress>
            </template>
            <small v-else-if="photo && !error" class="text-tds-success">{{
                t('member.uploaded')
            }}</small>
        </div>
        <MemberNotice :code="error" />
        <Button
            v-if="
                error &&
                pending &&
                [
                    'E-NETWORK',
                    'E-BUSY',
                    'E-STALE-REVISION',
                    'E-RATE',
                    'E-UNEXPECTED',
                ].includes(error)
            "
            type="button"
            variant="outline"
            :disabled="busy"
            @click="emit('upload', pending)"
        >
            {{ t('member.retryUpload') }}
        </Button>
    </section>
</template>
