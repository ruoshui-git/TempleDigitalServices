<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { Review, Side } from './memberApi';

const props = defineProps<{
    review: Review;
    photos: Partial<Record<Side, string>>;
}>();
const { locale, t } = useI18n();

const values = computed(() => {
    const payload = props.review.payload;
    return {
        member_name: payload.member_name,
        payer_name: payload.payer_name,
        check_number: payload.check_number,
        check_date: payload.check_date,
        amount: payload.amount_display,
    };
});
const purposeLabels = computed(() => {
    const { purpose_label_zh: zh, purpose_label_en: en } = props.review.payload;
    const labels = [
        { lang: 'zh-CN', text: zh },
        { lang: 'en', text: en },
    ];
    return locale.value === 'en' ? labels.reverse() : labels;
});
const sides = ['front', 'back'] as const;
</script>

<template>
    <dl class="divide-y rounded-lg border bg-card px-4">
        <div
            v-for="(value, key) in values"
            v-show="value !== null"
            :key="key"
            class="flex flex-wrap justify-between gap-x-4 py-2"
        >
            <dt class="text-muted-foreground">
                {{ t(`member.fields.${key}`) }}
            </dt>
            <dd class="min-w-0 wrap-anywhere font-medium tabular-nums">
                {{ value }}
            </dd>
        </div>
        <div class="flex flex-wrap justify-between gap-x-4 py-2">
            <dt class="text-muted-foreground">
                {{ t('member.fields.purpose_category_id') }}
            </dt>
            <dd class="min-w-0 wrap-anywhere">
                <span
                    v-for="label in purposeLabels"
                    :key="label.lang"
                    :lang="label.lang"
                    class="block"
                    >{{ label.text }}</span
                >
            </dd>
        </div>
        <div class="space-y-1 py-2">
            <dt class="text-muted-foreground">
                {{ t('member.reviewReference') }}
            </dt>
            <dd class="wrap-anywhere font-mono">
                <small>{{ review.payload.check_public_id }}</small>
            </dd>
        </div>
        <div class="flex flex-wrap justify-between gap-4 py-2">
            <dt class="text-muted-foreground">
                {{ t('member.reviewVersion') }}
            </dt>
            <dd class="tabular-nums">{{ review.payload.check_version }}</dd>
        </div>
    </dl>
    <figure v-for="side in sides" :key="side" class="space-y-2">
        <figcaption class="font-medium">
            {{ t(side === 'front' ? 'member.front' : 'member.backPhoto') }}
        </figcaption>
        <template v-if="photos[side]">
            <img
                :src="photos[side]"
                :alt="t(side === 'front' ? 'member.front' : 'member.backPhoto')"
                class="w-full rounded-lg border"
            />
            <p class="leading-snug text-muted-foreground">
                <small>{{ t('member.photoHash') }}</small>
                <br />
                <small class="wrap-anywhere font-mono">{{
                    review.payload.images[side]
                }}</small>
            </p>
        </template>
        <p v-else class="text-muted-foreground">{{ t('member.noPhoto') }}</p>
    </figure>
</template>
