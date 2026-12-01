<script setup lang="ts">
import { CheckIcon, GlobeIcon, MapPinIcon } from '@lucide/vue';
import {
    nextTick,
    onMounted,
    shallowRef,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { registrationReference } from '@/lib/registration-reference';
import MemberNotice from './MemberNotice.vue';
import MemberWizard from './MemberWizard.vue';
import {
    draftPath,
    MemberError,
    openMemberDraft,
    redeemLink,
} from './memberApi';
import type { MemberDraft, MemberPage, OpenedDraft } from './memberApi';

const props = defineProps<{ page: MemberPage }>();
const { t, locale } = useI18n();
const main = useTemplateRef('main');
const draft = shallowRef<MemberDraft>();
const draftExpiresAt = ref<number | null>(null);
const editing = ref(false);
const busy = ref(false);
const errorCode = ref('');
const page = props.page;

watch(
    locale,
    (value) => {
        document.documentElement.lang = value;
        document.title = `支票登记 · ${t('member.product')}`;
    },
    { immediate: true },
);

function switchLanguage() {
    locale.value = locale.value === 'en' ? 'zh-CN' : 'en';
    localStorage.setItem('tds-cc-member-language', locale.value);
}

watch(editing, async () => {
    await nextTick();
    main.value?.querySelector('h1')?.focus();
    window.scrollTo(0, 0);
});

function resume(opened: OpenedDraft) {
    draft.value = opened.draft;
    draftExpiresAt.value = opened.expiresAt;
    editing.value = true;
    if (page.screen === 'landing')
        history.replaceState(
            { memberDraft: opened.draft.public_id },
            '',
            location.href,
        );
}

async function action(run: () => Promise<void>) {
    if (busy.value) return;
    errorCode.value = '';
    busy.value = true;
    try {
        await run();
    } catch (error) {
        errorCode.value =
            error instanceof MemberError ? error.code : 'E-UNEXPECTED';
    } finally {
        busy.value = false;
    }
}

function openDraft() {
    void action(async () => {
        if (draft.value) {
            editing.value = true;
            return;
        }
        if (page.screen === 'landing') {
            resume(await openMemberDraft(`/s/${page.slug}/drafts`, 'POST'));
        } else if (page.screen === 'fix') {
            resume(
                page.kind === 'replacement'
                    ? await openMemberDraft(page.start_url, 'POST')
                    : await openMemberDraft(page.draft_url, 'GET'),
            );
        }
    });
}

function goBack(value: MemberDraft) {
    draft.value = value;
    editing.value = false;
}

function receipt() {
    location.replace('/s/receipt');
}

onMounted(() => {
    if (page.screen === 'landing') {
        const id: unknown = history.state?.memberDraft;
        if (
            typeof id === 'string' &&
            /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(id)
        ) {
            void action(async () => {
                try {
                    resume(await openMemberDraft(draftPath(id), 'GET'));
                } catch (error) {
                    if (
                        error instanceof MemberError &&
                        error.code === 'E-SCOPE'
                    ) {
                        history.replaceState(null, '', location.href);
                    }
                    throw error;
                }
            });
        }
    } else if (page.screen === 'fix' && page.kind !== 'replacement') {
        openDraft();
    }
});
</script>

<template>
    <div
        data-tds-audience="member-mobile"
        class="min-h-dvh bg-tds-bg text-tds-text"
    >
        <header class="border-b border-t-4 border-t-primary bg-card">
            <div
                class="mx-auto flex max-w-[560px] flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-6"
            >
                <p class="font-semibold text-tds-brand-900">
                    <span lang="zh-CN">支票登记</span>
                    <small lang="en" class="font-medium text-muted-foreground">
                        · {{ t('member.product') }}</small
                    >
                </p>
                <Button
                    type="button"
                    variant="ghost"
                    :aria-label="t('member.changeLanguage')"
                    @click="switchLanguage"
                >
                    <GlobeIcon aria-hidden="true" />
                    <span :lang="locale === 'en' ? 'zh-CN' : 'en'">{{
                        t('member.language')
                    }}</span>
                </Button>
            </div>
        </header>

        <main
            ref="main"
            class="mx-auto max-w-[560px] px-4 pt-6 pb-12 sm:px-6 sm:pt-12"
        >
            <MemberWizard
                v-if="editing && draft"
                :initial-draft="draft"
                :expires-at="draftExpiresAt"
                :collector-link="page.screen === 'fix'"
                :correction="
                    page.screen === 'fix' && page.kind === 'correction'
                "
                :affected-fields="
                    page.screen === 'fix' && page.kind === 'correction'
                        ? page.affected_fields
                        : []
                "
                @back="goBack"
                @submitted="receipt"
            />
            <div v-else class="space-y-5 rounded-lg border bg-card p-5 sm:p-6">
                <template v-if="page.screen === 'landing'">
                    <h1 tabindex="-1" class="leading-tight">
                        {{ t('member.landing') }}
                    </h1>
                    <div
                        class="flex items-start gap-3 rounded-md border bg-tds-surface-muted p-3"
                    >
                        <MapPinIcon
                            aria-hidden="true"
                            class="mt-1 size-5 shrink-0 text-primary"
                        />
                        <div>
                            <p class="leading-snug text-muted-foreground">
                                <small>{{ t('member.location') }}</small>
                            </p>
                            <p class="wrap-anywhere font-medium">
                                {{ page.location_name }}
                            </p>
                        </div>
                    </div>
                    <p>{{ t('member.prepare') }}</p>
                    <MemberNotice :code="errorCode" />
                    <Button
                        type="button"
                        class="w-full"
                        :disabled="busy"
                        @click="openDraft"
                    >
                        <Spinner v-if="busy" aria-hidden="true" />
                        {{
                            t(
                                busy
                                    ? 'member.loading'
                                    : draft
                                      ? 'member.continue'
                                      : 'member.start',
                            )
                        }}
                    </Button>
                    <p class="text-muted-foreground">
                        <small>{{ t('member.assistance') }}</small>
                    </p>
                </template>

                <template v-else-if="page.screen === 'receipt'">
                    <div
                        class="flex size-12 items-center justify-center rounded-full bg-tds-info-tint text-tds-info"
                    >
                        <CheckIcon aria-hidden="true" class="size-6" />
                    </div>
                    <h1 tabindex="-1" class="leading-tight">
                        {{ t('member.receipt') }}
                    </h1>
                    <p>{{ t('member.receiptInstructions') }}</p>
                    <dl class="rounded-md border bg-tds-surface-muted p-3">
                        <dt class="text-muted-foreground">
                            <small>{{ t('member.reviewReference') }}</small>
                        </dt>
                        <dd class="wrap-anywhere font-mono tabular-nums">
                            {{ registrationReference(page.reference) }}
                        </dd>
                    </dl>
                </template>

                <template v-else-if="page.screen === 'continue'">
                    <h1 tabindex="-1" class="leading-tight">
                        {{ t('member.continueTitle') }}
                    </h1>
                    <p>{{ t('member.continueHelp') }}</p>
                    <MemberNotice :code="errorCode" />
                    <Button
                        type="button"
                        class="w-full"
                        :disabled="busy"
                        @click="action(redeemLink)"
                    >
                        <Spinner v-if="busy" aria-hidden="true" />
                        {{ t(busy ? 'member.working' : 'member.continue') }}
                    </Button>
                </template>

                <template v-else-if="page.screen === 'fix'">
                    <h1 tabindex="-1" class="leading-tight">
                        {{
                            t(
                                page.kind === 'correction'
                                    ? 'member.correction'
                                    : 'member.replacement',
                            )
                        }}
                    </h1>
                    <p v-if="page.kind === 'replacement'">
                        {{ t('member.replacementHelp') }}
                    </p>
                    <MemberNotice :code="errorCode" />
                    <Button
                        type="button"
                        class="w-full"
                        :disabled="busy"
                        @click="openDraft"
                    >
                        <Spinner v-if="busy" aria-hidden="true" />
                        {{
                            t(
                                busy
                                    ? 'member.loading'
                                    : errorCode
                                      ? 'member.retry'
                                      : 'member.continue',
                            )
                        }}
                    </Button>
                </template>

                <template v-else>
                    <h1 tabindex="-1" class="leading-tight">
                        {{ t('member.unavailable') }}
                    </h1>
                    <p v-if="page.code === 'E-SCOPE'">
                        {{ t('member.unavailableHelp') }}
                    </p>
                    <MemberNotice v-else :code="page.code" />
                </template>
            </div>
        </main>
    </div>
</template>

<style>
[data-tds-audience='member-mobile'] [data-slot='button'] {
    font-size: var(--tds-body-size);
}
</style>
