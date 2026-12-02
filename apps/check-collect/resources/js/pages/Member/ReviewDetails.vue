<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { registrationReference } from '@/lib/registration-reference';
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
    if (props.review.payload.custom_purpose !== null)
        return [{ lang: undefined, text: props.review.payload.custom_purpose }];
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
        <div class="flex flex-wrap justify-between gap-4 py-2">
            <dt class="text-muted-foreground">
                {{ t('member.reviewReference') }}
            </dt>
            <dd class="font-mono tabular-nums">
                {{ registrationReference(review.payload.check_public_id) }}
            </dd>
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
        </template>
        <p v-else class="text-muted-foreground">{{ t('member.noPhoto') }}</p>
    </figure>
    <details class="rounded-lg border bg-card px-3">
        <summary
            class="min-h-(--tds-target) cursor-pointer content-center font-medium"
        >
            {{ t('member.technicalDetails') }}
        </summary>
        <dl class="space-y-2 pb-3 text-muted-foreground">
            <div>
                <dt>{{ t('member.internalId') }}</dt>
                <dd class="wrap-anywhere font-mono">
                    {{ review.payload.check_public_id }}
                </dd>
            </div>
            <div>
                <dt>{{ t('member.reviewVersion') }}</dt>
                <dd class="tabular-nums">{{ review.payload.check_version }}</dd>
            </div>
            <div>
                <dt>{{ t('member.reviewHash') }}</dt>
                <dd class="wrap-anywhere font-mono">
                    {{ review.review_digest }}
                </dd>
            </div>
            <template v-for="side in sides" :key="side">
                <div v-if="review.payload.images[side]">
                    <dt>
                        {{
                            t('member.photoHash', {
                                side: t(
                                    side === 'front'
                                        ? 'member.front'
                                        : 'member.backPhoto',
                                ),
                            })
                        }}
                    </dt>
                    <dd class="wrap-anywhere font-mono">
                        {{ review.payload.images[side] }}
                    </dd>
                </div>
            </template>
        </dl>
    </details>
</template>
