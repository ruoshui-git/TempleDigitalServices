<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { X } from '@lucide/vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { reportUrl, useBatchDisplay } from '../Batches/batch-ui';
import type {
    CheckSlot,
    ManifestRow,
} from '../../../../../../docs/project/contracts/contracts';

const props = defineProps<{
    batch: string;
    revision: number;
    row: ManifestRow | null;
}>();
const emit = defineEmits<{ close: [] }>();
const { t, locale } = useI18n();
const { time } = useBatchDisplay();
const slot = ref<Exclude<CheckSlot, 'acknowledgment'>>('front');
const image = ref('');
const loading = ref(false);
const failed = ref(false);
const retry = ref(0);

const base = computed(() =>
    props.row
        ? `${reportUrl(props.batch, props.revision)}/rows/${props.row.check_public_id}/files`
        : '',
);
const imageSlots = computed(() => {
    const entries = ['front', 'back', 'signature'] as const;
    return entries.flatMap((side) => {
        const hash =
            side === 'signature'
                ? props.row?.evidence.signature_sha256
                : props.row?.images[side];
        return hash ? [{ side, url: `${base.value}/${side}/${hash}` }] : [];
    });
});
const imageUrl = computed(
    () => imageSlots.value.find((entry) => entry.side === slot.value)?.url,
);
const signed = computed(() => props.row?.evidence.payload);
const acknowledgment = computed(() =>
    props.row
        ? `${base.value}/acknowledgment/${props.row.acknowledgment_sha256}`
        : '',
);

watch(
    () => props.row,
    () => {
        slot.value = imageSlots.value[0]?.side ?? 'front';
    },
    { flush: 'sync' },
);

function clearImage() {
    if (image.value) URL.revokeObjectURL(image.value);
    image.value = '';
}
watch([imageUrl, retry], async ([url], _previous, onCleanup) => {
    clearImage();
    failed.value = false;
    loading.value = Boolean(url);
    if (!url) return;
    const controller = new AbortController();
    onCleanup(() => controller.abort());
    try {
        const response = await fetch(url, {
            cache: 'no-store',
            signal: controller.signal,
        });
        if (
            !response.ok ||
            !response.headers.get('Content-Type')?.startsWith('image/')
        )
            throw new Error('image');
        const file = await response.blob();
        if (!controller.signal.aborted) image.value = URL.createObjectURL(file);
    } catch {
        if (!controller.signal.aborted) failed.value = true;
    } finally {
        if (!controller.signal.aborted) loading.value = false;
    }
});
onBeforeUnmount(clearImage);
</script>

<template>
    <Dialog
        :open="row !== null"
        @update:open="
            (open) => {
                if (!open) emit('close');
            }
        "
    >
        <DialogContent
            v-if="row && signed"
            class="max-h-[90dvh] overflow-y-auto sm:max-w-3xl motion-reduce:animate-none"
            :show-close-button="false"
            @close-auto-focus.prevent
        >
            <DialogHeader class="relative min-h-12 pr-14">
                <DialogTitle>{{
                    t('secretary.recordTitle', { number: row.check_number })
                }}</DialogTitle>
                <DialogDescription
                    >{{ row.member_name }} ·
                    {{ row.check_date }}</DialogDescription
                >
                <DialogClose as-child>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="absolute top-0 right-0 size-12"
                        :aria-label="t('secretary.closeRecord')"
                    >
                        <X aria-hidden="true" />
                    </Button>
                </DialogClose>
            </DialogHeader>
            <div class="grid gap-4">
                <p
                    v-if="row.divergence.amount || row.divergence.purpose"
                    class="rounded-md border border-border bg-muted p-3 font-semibold"
                >
                    {{ t('batches.divergence') }}
                </p>
                <div v-if="imageSlots.length" class="flex flex-wrap gap-2">
                    <Button
                        v-for="entry in imageSlots"
                        :key="entry.side"
                        type="button"
                        variant="outline"
                        :aria-pressed="slot === entry.side"
                        @click="slot = entry.side"
                    >
                        {{ t('secretary.image_' + entry.side) }}
                    </Button>
                    <Button v-if="imageUrl" as-child variant="outline"
                        ><a :href="imageUrl">{{
                            t('secretary.downloadImage')
                        }}</a></Button
                    >
                </div>
                <p v-else class="text-sm text-muted-foreground">
                    {{ t('secretary.noImages') }}
                </p>
                <p v-if="loading" role="status">
                    {{ t('secretary.imageLoading') }}
                </p>
                <div
                    v-if="failed"
                    role="alert"
                    class="grid gap-2 text-destructive"
                >
                    <p>{{ t('secretary.imageError') }}</p>
                    <Button
                        type="button"
                        variant="outline"
                        class="justify-self-start"
                        @click="retry++"
                        >{{ t('secretary.retry') }}</Button
                    >
                </div>
                <a
                    v-if="image && !failed"
                    :href="image"
                    target="_blank"
                    rel="noopener"
                    class="block rounded-lg border bg-muted p-2"
                    :aria-label="
                        t('secretary.openImage', {
                            side: t('secretary.image_' + slot),
                        })
                    "
                >
                    <img
                        :src="image"
                        :alt="
                            t('secretary.imageAlt', {
                                side: t('secretary.image_' + slot),
                                number: row.check_number,
                            })
                        "
                        class="mx-auto max-h-96 w-full object-contain"
                        @error="failed = true"
                    />
                </a>

                <section
                    class="grid gap-3 border-t pt-4"
                    aria-labelledby="signed-record"
                >
                    <h2 id="signed-record">
                        {{ t('secretary.' + row.evidence.type) }}
                    </h2>
                    <p>{{ signed.intent[locale === 'en' ? 'en' : 'zh'] }}</p>
                    <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
                        <div>
                            <dt class="text-muted-foreground">
                                {{ t('batches.member') }}
                            </dt>
                            <dd>{{ signed.member_name }}</dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{ t('batches.payer') }}
                            </dt>
                            <dd>
                                {{ signed.payer_name ?? signed.member_name }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{ t('batches.amount') }}
                            </dt>
                            <dd class="tabular-nums">
                                {{ signed.amount_display }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{ t('batches.purpose') }}
                            </dt>
                            <dd>
                                <span lang="zh-CN" class="block">{{
                                    signed.purpose_label_zh
                                }}</span>
                                <span lang="en" class="block">{{
                                    signed.purpose_label_en
                                }}</span>
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{ t('secretary.signedAt') }}
                            </dt>
                            <dd class="tabular-nums">
                                {{ time(row.evidence.signed_at) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{ t('secretary.version') }}
                            </dt>
                            <dd class="tabular-nums">
                                {{ row.check_version }}
                            </dd>
                        </div>
                    </dl>
                    <div>
                        <Button as-child variant="outline"
                            ><a :href="acknowledgment">{{
                                t('secretary.acknowledgment')
                            }}</a></Button
                        >
                    </div>
                </section>
            </div>
        </DialogContent>
    </Dialog>
</template>
