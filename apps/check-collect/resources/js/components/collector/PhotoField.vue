<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { Input } from '@/components/ui/input';
import Field from './Field.vue';
import type { Side } from './collector';

const props = defineProps<{
    id: string;
    side: Side;
    required?: boolean;
    error?: string;
}>();
const file = defineModel<File | undefined>({ required: true });
const preview = ref('');
const issue = ref('');
const loading = ref(false);
const emit = defineEmits<{ loading: [state: boolean] }>();
let selection = 0;

watch(file, (selected) => {
    if (preview.value) URL.revokeObjectURL(preview.value);
    preview.value = selected ? URL.createObjectURL(selected) : '';
});

onBeforeUnmount(() => {
    selection++;
    if (preview.value) URL.revokeObjectURL(preview.value);
});

async function choose(event: Event) {
    const input = event.target as HTMLInputElement;
    const selected = input.files?.[0];
    const attempt = ++selection;
    issue.value = '';
    file.value = undefined;
    loading.value = true;
    emit('loading', true);
    try {
        if (!selected) return;
        if (selected.size > 8 * 1024 * 1024) {
            issue.value = 'image_size';
            input.value = '';
            return;
        }
        const resized = await resize(selected);
        if (attempt === selection) file.value = resized;
    } finally {
        if (attempt === selection) {
            loading.value = false;
            emit('loading', false);
        }
    }
}

async function resize(selected: File): Promise<File> {
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(selected.type))
        return selected;
    try {
        const image = await createImageBitmap(selected);
        try {
            const long = Math.max(image.width, image.height);
            const short = Math.min(image.width, image.height);
            if (
                long <= 2400 ||
                short < 900 ||
                image.width * image.height > 24_000_000
            )
                return selected;
            const scale = Math.max(2400 / long, 900 / short);
            const canvas = document.createElement('canvas');
            canvas.width = Math.round(image.width * scale);
            canvas.height = Math.round(image.height * scale);
            const context = canvas.getContext('2d');
            if (!context) return selected;
            context.fillStyle = 'white';
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(image, 0, 0, canvas.width, canvas.height);
            const blob = await new Promise<Blob | null>((resolve) =>
                canvas.toBlob(resolve, 'image/jpeg', 0.9),
            );
            return blob
                ? new File([blob], `${props.side}.jpg`, { type: 'image/jpeg' })
                : selected;
        } finally {
            image.close();
        }
    } catch {
        return selected;
    }
}
</script>

<template>
    <Field
        :id="id"
        :label="$t('collector.fields.' + side)"
        :required="required"
        :optional="!required"
        :error="issue ? $t('collector.' + issue) : error"
    >
        <template #default="{ invalid, description }">
            <Input
                :id="id"
                type="file"
                accept="image/jpeg,image/png,image/webp"
                :required="required"
                :aria-invalid="invalid || undefined"
                :aria-describedby="description"
                @change="choose"
            />
        </template>
    </Field>
    <p v-if="loading" role="status" class="text-sm text-muted-foreground">
        {{ $t('collector.loading') }}
    </p>
    <img
        v-if="
            preview &&
            file &&
            ['image/jpeg', 'image/png', 'image/webp'].includes(file.type)
        "
        :src="preview"
        :alt="$t('collector.fields.' + side)"
        class="mt-2 max-h-28 max-w-full rounded-md border object-contain"
    />
</template>
