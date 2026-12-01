<script setup lang="ts">
import { ArrowLeftIcon, CheckIcon } from '@lucide/vue';
import { SignaturePad } from '@tds/design';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import CheckDetails from './CheckDetails.vue';
import type { DetailKey } from './CheckDetails.vue';
import MemberNotice from './MemberNotice.vue';
import PhotoField from './PhotoField.vue';
import ReviewDetails from './ReviewDetails.vue';
import {
    MemberError,
    draftPath,
    memberJson,
    reviewedPhoto,
    signatureBase64,
    submitCheck,
    submitKey,
    uploadPhoto,
} from './memberApi';
import type {
    MemberDraft,
    MemberFields,
    MemberSubmit,
    Review,
    Side,
} from './memberApi';

const props = defineProps<{ initialDraft: MemberDraft; correction: boolean }>();
const emit = defineEmits<{ back: [draft: MemberDraft]; submitted: [] }>();
const { locale, t } = useI18n();
const heading = useTemplateRef('heading');
const step = ref(1);
const draft = shallowRef(props.initialDraft);
const path = draftPath(draft.value.public_id);
const details = ref<Record<DetailKey, string>>({
    member_name: draft.value.values.member_name ?? '',
    payer_name: draft.value.values.payer_name ?? '',
    contact: draft.value.values.contact ?? '',
    check_number: draft.value.values.check_number ?? '',
    check_date: draft.value.values.check_date ?? '',
    amount: draft.value.values.amount ?? '',
    notes: draft.value.values.notes ?? '',
});
const purpose = ref(draft.value.values.purpose_category_id ?? '');
const fields = ref<Record<string, string[]>>({});
const errorCode = ref('');
const busy = ref(false);
const uploadSide = ref<Side>();
const progress = ref<number | null>(null);
const uploadErrors = ref<Record<Side, string>>({ front: '', back: '' });
const review = shallowRef<Review>();
const photoUrls = shallowRef<Partial<Record<Side, string>>>({});
const signature = shallowRef<Blob>();
const signatureUrl = ref('');
let attempt: { body: MemberSubmit; key: string } | undefined;
const sides = ['front', 'back'] as const;
const detailKeys = Object.keys(details.value) as DetailKey[];
const titles = ['details', 'purpose', 'photos', 'review', 'sign'];
const title = computed(() => t(`member.${titles[step.value - 1]}`));
const intent = computed(
    () =>
        review.value?.payload.intent[locale.value === 'en' ? 'en' : 'zh'] ?? '',
);
const missingPhoto = computed(() =>
    sides.some(
        (side) => draft.value.required[side] && !draft.value.photos[side],
    ),
);
const hasPurpose = computed(() =>
    draft.value.purposes.some(
        (item) =>
            item.active ||
            item.public_id === draft.value.values.purpose_category_id,
    ),
);

watch(step, async () => {
    await nextTick();
    heading.value?.focus();
    window.scrollTo(0, 0);
});

function applyError(error: unknown) {
    const failure =
        error instanceof MemberError ? error : new MemberError('E-UNEXPECTED');
    fields.value = failure.fields;
    errorCode.value = failure.code;
    if (failure.snapshot?.public_id === draft.value.public_id)
        draft.value = failure.snapshot;
    return failure;
}

function validate(key: DetailKey) {
    const value = details.value[key].trim();
    let valid = true;
    switch (key) {
        case 'member_name':
        case 'check_date':
            valid = value !== '';
            break;
        case 'check_number':
            valid = /^[0-9]{1,15}$/.test(value);
            break;
        case 'amount': {
            const decimal = /^([0-9]{1,7})(?:\.([0-9]{1,2}))?$/.exec(value);
            const cents = decimal
                ? Number(decimal[1]) * 100 +
                  Number((decimal[2] ?? '').padEnd(2, '0'))
                : 0;
            valid = cents >= 1 && cents <= 100_000_000;
            break;
        }
    }
    if (valid) delete fields.value[key];
    else fields.value[key] = [t('member.invalidField')];
}

async function action(run: () => Promise<void>) {
    if (busy.value) return;
    busy.value = true;
    errorCode.value = '';
    fields.value = {};
    try {
        await run();
    } catch (error) {
        applyError(error);
    } finally {
        busy.value = false;
    }
}

function edit(changes: Partial<MemberFields>) {
    return memberJson<MemberDraft>(path, 'PATCH', {
        expected_revision: draft.value.revision,
        ...changes,
    });
}

function saveDetails() {
    for (const key of detailKeys) validate(key);
    if (Object.keys(fields.value).length) return;
    void action(async () => {
        const changes = Object.fromEntries(
            detailKeys.map((key) => [key, details.value[key].trim()]),
        );
        if (
            detailKeys.some(
                (key) => changes[key] !== (draft.value.values[key] ?? ''),
            )
        ) {
            draft.value = await edit(changes);
        }
        step.value = 2;
    });
}

function savePurpose() {
    if (!purpose.value) {
        fields.value = { purpose_category_id: [t('member.invalidField')] };
        return;
    }
    void action(async () => {
        if (purpose.value !== draft.value.values.purpose_category_id) {
            draft.value = await edit({ purpose_category_id: purpose.value });
        }
        step.value = 3;
    });
}

async function upload(side: Side, file: File) {
    if (busy.value) return;
    busy.value = true;
    uploadSide.value = side;
    progress.value = null;
    uploadErrors.value[side] = '';
    errorCode.value = '';
    try {
        const result = await uploadPhoto(draft.value, side, file, (percent) => {
            progress.value = percent;
        });
        const { sha256, mime, width, height, bytes } = result.photo;
        draft.value = {
            ...draft.value,
            revision: result.revision,
            photos: {
                ...draft.value.photos,
                [side]: { sha256, mime, width, height, bytes },
            },
        };
    } catch (error) {
        const failure =
            error instanceof MemberError
                ? error
                : new MemberError('E-UNEXPECTED');
        if (failure.snapshot?.public_id === draft.value.public_id)
            draft.value = failure.snapshot;
        uploadErrors.value[side] = failure.code;
    } finally {
        uploadSide.value = undefined;
        busy.value = false;
    }
}

function discardSignature() {
    attempt = undefined;
    signature.value = undefined;
    if (signatureUrl.value) URL.revokeObjectURL(signatureUrl.value);
    signatureUrl.value = '';
}

function confirmSignature(png: Blob) {
    discardSignature();
    signature.value = png;
    signatureUrl.value = URL.createObjectURL(png);
}

function discardReview() {
    for (const url of Object.values(photoUrls.value)) URL.revokeObjectURL(url);
    review.value = undefined;
    photoUrls.value = {};
    discardSignature();
}

function getReview() {
    void action(async () => {
        discardReview();
        const result = await memberJson<Review>(`${path}/review`, 'POST', {
            expected_revision: draft.value.revision,
        });
        const urls: Partial<Record<Side, string>> = {};
        try {
            for (const side of sides) {
                const hash = result.payload.images[side];
                if (hash)
                    urls[side] = await reviewedPhoto(
                        draft.value.public_id,
                        side,
                        hash,
                    );
            }
        } catch (error) {
            for (const url of Object.values(urls)) URL.revokeObjectURL(url);
            if (
                error instanceof MemberError &&
                error.code === 'E-REVIEW-STALE'
            ) {
                draft.value = await memberJson<MemberDraft>(path, 'GET');
            }
            throw error;
        }
        photoUrls.value = urls;
        review.value = result;
        step.value = 4;
    });
}

function back() {
    if (step.value === 1) {
        emit('back', draft.value);
        return;
    }
    if (step.value === 4) discardReview();
    if (step.value === 5) discardSignature();
    step.value--;
    fields.value = {};
    errorCode.value = '';
}

function submit() {
    const png = signature.value;
    const reviewed = review.value;
    if (!png || !reviewed) return;
    void action(async () => {
        try {
            attempt ??= {
                key: submitKey(),
                body: {
                    expected_revision: draft.value.revision,
                    signature_png: await signatureBase64(png),
                    review_digest: reviewed.review_digest,
                    intent: true,
                },
            };
            await submitCheck(path, attempt.body, attempt.key);
            emit('submitted');
        } catch (error) {
            if (error instanceof MemberError) {
                if (
                    [
                        'E-STALE-REVISION',
                        'E-REVIEW-STALE',
                        'E-ATTACHMENT-REQUIRED',
                    ].includes(error.code)
                ) {
                    discardReview();
                    step.value = 3;
                } else if (
                    ['E-SIGNATURE', 'E-IDEMP-MISMATCH'].includes(error.code)
                ) {
                    discardSignature();
                }
            }
            throw error;
        }
    });
}

onBeforeUnmount(discardReview);
</script>

<template>
    <div class="space-y-5">
        <div class="space-y-2">
            <p v-if="correction" class="font-medium text-primary">
                {{ t('member.correction') }}
            </p>
            <p class="text-muted-foreground tabular-nums">
                <small>{{
                    t('member.step', { current: step, total: titles.length })
                }}</small>
            </p>
            <div aria-hidden="true" class="grid grid-cols-5 gap-2">
                <span
                    v-for="index in titles.length"
                    :key="index"
                    class="h-1 rounded-full"
                    :class="index <= step ? 'bg-primary' : 'bg-tds-border'"
                />
            </div>
        </div>
        <h1 ref="heading" tabindex="-1" class="leading-tight">{{ title }}</h1>
        <MemberNotice
            v-if="
                errorCode !== 'E-VALIDATION' ||
                !Object.keys(fields).some(
                    (key) =>
                        detailKeys.includes(key as DetailKey) ||
                        key === 'purpose_category_id',
                )
            "
            :code="errorCode"
        />

        <form
            v-if="step === 1"
            id="member-details"
            novalidate
            class="space-y-5"
            @submit.prevent="saveDetails"
        >
            <CheckDetails
                v-model="details"
                :errors="fields"
                :busy="busy"
                @blur="validate"
                @change="(key) => fields[key] && validate(key)"
            />
        </form>

        <form
            v-else-if="step === 2"
            id="member-purpose"
            class="space-y-4"
            @submit.prevent="savePurpose"
        >
            <p v-if="!hasPurpose" class="rounded-lg border bg-card p-4">
                {{ t('member.purposeUnavailable') }}
            </p>
            <fieldset v-else class="space-y-2" :disabled="busy">
                <legend class="pb-2 text-muted-foreground">
                    {{ t('member.purposeHelp') }}
                </legend>
                <label
                    v-for="item in draft.purposes"
                    :key="item.public_id"
                    class="flex min-h-(--tds-target) cursor-pointer items-center gap-3 rounded-md border bg-card px-3 has-checked:border-primary has-checked:bg-tds-brand-50"
                >
                    <input
                        v-model="purpose"
                        :value="item.public_id"
                        name="purpose_category_id"
                        type="radio"
                        class="size-5 shrink-0 accent-primary [min-block-size:0]"
                        :aria-describedby="
                            fields.purpose_category_id
                                ? 'purpose-error'
                                : undefined
                        "
                        @change="delete fields.purpose_category_id"
                    />
                    <span
                        >{{ locale === 'en' ? item.name_en : item.name_zh
                        }}{{ item.active ? '' : t('member.inactive') }}</span
                    >
                </label>
                <p
                    v-if="fields.purpose_category_id"
                    id="purpose-error"
                    role="alert"
                    class="text-tds-error"
                >
                    {{ t('member.invalidField') }}
                </p>
            </fieldset>
        </form>

        <template v-else-if="step === 3">
            <p class="text-muted-foreground">{{ t('member.photosHelp') }}</p>
            <PhotoField
                v-for="side in sides"
                :key="side"
                :side="side"
                :draft="draft"
                :busy="busy"
                :uploading="uploadSide === side"
                :progress="progress"
                :error="uploadErrors[side]"
                @upload="(file) => upload(side, file)"
            />
        </template>

        <template v-else-if="step === 4 && review">
            <p class="text-muted-foreground">{{ t('member.reviewHelp') }}</p>
            <ReviewDetails :review="review" :photos="photoUrls" />
            <p class="rounded-md border bg-card p-4">{{ intent }}</p>
        </template>

        <template v-else-if="step === 5 && review">
            <p class="text-muted-foreground">{{ t('member.signatureHelp') }}</p>
            <SignaturePad
                v-if="!signature"
                :intent="intent"
                @confirm="confirmSignature"
            />
            <div v-else class="space-y-3">
                <p>{{ intent }}</p>
                <img
                    :src="signatureUrl"
                    :alt="t('member.signatureConfirmed')"
                    class="w-full rounded-lg border bg-card"
                />
                <p
                    role="status"
                    class="flex items-center gap-2 text-tds-success"
                >
                    <CheckIcon aria-hidden="true" />{{
                        t('member.signatureConfirmed')
                    }}
                </p>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="busy"
                    @click="discardSignature"
                    >{{ t('member.redraw') }}</Button
                >
            </div>
        </template>

        <div
            class="sticky bottom-0 z-10 flex flex-wrap gap-3 border-t bg-tds-bg pt-4 pb-3 sm:static sm:pb-0"
        >
            <Button
                type="button"
                variant="outline"
                :disabled="busy"
                @click="back"
                ><ArrowLeftIcon aria-hidden="true" />{{
                    t('member.back')
                }}</Button
            >
            <Button
                v-if="step <= 2"
                type="submit"
                :form="step === 1 ? 'member-details' : 'member-purpose'"
                :disabled="busy || (step === 2 && !hasPurpose)"
                class="flex-1"
            >
                <Spinner v-if="busy" aria-hidden="true" />
                {{ t(busy ? 'member.working' : 'member.next') }}
            </Button>
            <Button
                v-else-if="step === 3"
                type="button"
                :disabled="busy || missingPhoto"
                class="flex-1"
                @click="getReview"
            >
                <Spinner v-if="busy && !uploadSide" aria-hidden="true" />
                {{ t(busy && !uploadSide ? 'member.working' : 'member.next') }}
            </Button>
            <Button
                v-else-if="step === 4"
                type="button"
                class="flex-1"
                @click="step = 5"
                >{{ t('member.reviewConfirm') }}</Button
            >
            <Button
                v-else
                type="button"
                :disabled="busy || !signature"
                :variant="signature ? 'default' : 'outline'"
                class="flex-1"
                @click="submit"
            >
                <Spinner v-if="busy" aria-hidden="true" />
                {{ t(busy ? 'member.submitting' : 'member.submit') }}
            </Button>
        </div>
    </div>
</template>
