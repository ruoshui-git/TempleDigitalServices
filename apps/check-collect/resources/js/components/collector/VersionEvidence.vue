<script setup lang="ts">
import { computed, ref } from 'vue';
import { Download, ZoomIn, ZoomOut } from '@lucide/vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import {
    fileUrl,
    money,
    purposeLabel,
    sides,
    timestamp,
    type CheckDetail,
    type CheckSlot,
    type CheckVersion,
    type Purpose,
} from './collector';

const props = defineProps<{
    id: string;
    version: CheckVersion;
    required: CheckDetail['required'];
    filesAllowed: boolean;
    timeZone: string;
    purposes: Purpose[];
}>();
const { locale, t } = useI18n();
const zoomed = ref<CheckSlot | null>(null);
const unavailable = ref(new Set<CheckSlot>());
const evidence = computed(() => props.version.evidence);
const signed = computed(() => evidence.value?.payload);
const values = computed(() => props.version.values);
const labels = computed(() => {
    if (!signed.value) {
        const category = props.purposes.find(
            (purpose) => purpose.public_id === values.value.purpose_category_id,
        );
        return (
            values.value.custom_purpose ??
            (category ? purposeLabel(category, locale.value) : '—')
        );
    }
    return locale.value === 'en'
        ? signed.value.purpose_label_en
        : signed.value.purpose_label_zh;
});
const acknowledgedPurpose = computed(() => {
    if (!signed.value) return [];
    const items = [
        { lang: 'zh-CN', label: signed.value.purpose_label_zh },
        { lang: 'en', label: signed.value.purpose_label_en },
    ];
    return locale.value === 'en' ? items.reverse() : items;
});
</script>

<template>
    <section
        class="space-y-3"
        :aria-label="t('collector.version', { version: version.version })"
    >
        <dl
            class="grid grid-cols-2 gap-x-4 gap-y-2 rounded-lg border bg-card p-3"
        >
            <div
                v-for="(value, key) in {
                    member_name: signed?.member_name ?? values.member_name,
                    payer_name: signed ? signed.payer_name : values.payer_name,
                    check_number: signed?.check_number ?? values.check_number,
                    check_date: signed?.check_date ?? values.check_date,
                    amount:
                        signed?.amount_display ?? money(values.amount_cents),
                    purpose: labels,
                    contact: values.contact,
                    notes: values.notes,
                    staff_notes: values.staff_notes,
                }"
                :key="key"
                class="min-w-0"
            >
                <dt class="text-sm text-muted-foreground">
                    {{ t('collector.fields.' + key) }}
                </dt>
                <dd class="break-words whitespace-pre-wrap tabular-nums">
                    {{ value ?? '—' }}
                </dd>
            </div>
        </dl>

        <div class="grid gap-2 sm:grid-cols-2">
            <figure
                v-for="side in sides"
                :key="side"
                class="min-w-0 space-y-2 rounded-lg border bg-card p-2"
                :class="{ 'sm:col-span-2': zoomed === side }"
            >
                <figcaption
                    class="flex flex-wrap items-center justify-between gap-2"
                >
                    <span class="font-medium">{{
                        t('collector.fields.' + side)
                    }}</span>
                    <template v-if="filesAllowed && version.photos[side]">
                        <Button
                            v-if="!unavailable.has(side)"
                            type="button"
                            variant="outline"
                            size="sm"
                            :aria-pressed="zoomed === side"
                            :aria-label="
                                t(
                                    zoomed === side
                                        ? 'collector.zoom_out_slot'
                                        : 'collector.zoom_in_slot',
                                    { side: t('collector.fields.' + side) },
                                )
                            "
                            @click="zoomed = zoomed === side ? null : side"
                        >
                            <ZoomOut
                                v-if="zoomed === side"
                                aria-hidden="true"
                            /><ZoomIn v-else aria-hidden="true" />
                        </Button>
                        <Button as-child variant="outline" size="sm"
                            ><a
                                :href="
                                    fileUrl(
                                        id,
                                        side,
                                        version.version,
                                        version.photos[side].sha256,
                                    )
                                "
                                :aria-label="
                                    t('collector.download_slot', {
                                        side: t('collector.fields.' + side),
                                    })
                                "
                                ><Download aria-hidden="true" /></a
                        ></Button>
                    </template>
                </figcaption>
                <div
                    v-if="
                        filesAllowed &&
                        version.photos[side] &&
                        !unavailable.has(side)
                    "
                    :class="zoomed === side ? 'overflow-auto' : ''"
                >
                    <img
                        :src="
                            fileUrl(
                                id,
                                side,
                                version.version,
                                version.photos[side].sha256,
                            )
                        "
                        :alt="t('collector.fields.' + side)"
                        :class="
                            zoomed === side
                                ? 'w-[60rem] max-w-none'
                                : 'h-36 w-full object-contain'
                        "
                        @error="unavailable.add(side)"
                    />
                </div>
                <p v-else class="text-sm text-muted-foreground">
                    {{
                        t(
                            version.photos[side]
                                ? 'collector.file_unavailable'
                                : required[side]
                                  ? 'collector.photo_missing'
                                  : 'collector.no_photo',
                        )
                    }}
                </p>
            </figure>
        </div>

        <section class="space-y-2 rounded-lg border bg-card p-3">
            <h3 class="font-semibold">{{ t('collector.evidence') }}</h3>
            <template v-if="evidence">
                <p class="font-medium">{{ t('collector.' + evidence.type) }}</p>
                <p>
                    {{ evidence.payload.intent[locale === 'en' ? 'en' : 'zh'] }}
                </p>
                <dl>
                    <dt class="text-sm text-muted-foreground">
                        {{ t('collector.fields.purpose') }}
                    </dt>
                    <dd>
                        <span
                            v-for="item in acknowledgedPurpose"
                            :key="item.lang"
                            :lang="item.lang"
                            class="block wrap-anywhere"
                            >{{ item.label }}</span
                        >
                    </dd>
                </dl>
                <p class="text-sm text-muted-foreground">
                    {{ timestamp(evidence.signed_at, locale, timeZone) }}
                </p>
                <p class="break-all text-sm text-muted-foreground">
                    {{ t('collector.digest') }}
                    <code>{{ evidence.review_digest }}</code>
                </p>
                <img
                    v-if="
                        filesAllowed &&
                        evidence.signature_sha256 &&
                        !unavailable.has('signature')
                    "
                    :src="
                        fileUrl(
                            id,
                            'signature',
                            version.version,
                            evidence.signature_sha256,
                        )
                    "
                    :alt="t('collector.signature')"
                    class="max-h-32 w-full rounded-md border object-contain"
                    @error="unavailable.add('signature')"
                />
                <div v-if="filesAllowed" class="flex flex-wrap gap-2">
                    <Button as-child size="sm" variant="outline"
                        ><a
                            :href="
                                fileUrl(
                                    id,
                                    'acknowledgment',
                                    version.version,
                                    evidence.review_digest,
                                )
                            "
                            ><Download aria-hidden="true" />{{
                                t('collector.download_evidence')
                            }}</a
                        ></Button
                    >
                    <Button
                        v-if="evidence.signature_sha256"
                        as-child
                        size="sm"
                        variant="outline"
                        ><a
                            :href="
                                fileUrl(
                                    id,
                                    'signature',
                                    version.version,
                                    evidence.signature_sha256,
                                )
                            "
                            ><Download aria-hidden="true" />{{
                                t('collector.signature')
                            }}</a
                        ></Button
                    >
                </div>
            </template>
            <p v-else class="text-sm text-muted-foreground">
                {{ t('collector.no_evidence') }}
            </p>
        </section>
    </section>
</template>
