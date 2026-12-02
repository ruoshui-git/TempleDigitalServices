<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { ViewScreen } from '@/lib/desk';
import KioskFile from './KioskFile.vue';
import RegistrationFieldsView from './guided/RegistrationFieldsView.vue';
import ScreenContent from './ScreenContent.vue';

const props = defineProps<{
    view: Extract<ViewScreen, { mode: 'mirror' }>;
    sessionId: string;
    answered: boolean;
}>();
const { t } = useI18n();
const document = computed(() => {
    const { screen } = props.view;
    return screen.type === 'document' || screen.type === 'signature'
        ? screen.payload.document
        : null;
});
const fileUrl = computed(() => {
    const asset = document.value;
    if (!asset) return '';
    if (props.view.screen.origin === 'guided')
        return `/console/documents/${asset.document_public_id}/files/reviewed_pdf`;
    const slot = asset.mime === 'application/pdf' ? 'reviewed_pdf' : 'image';
    return `/console/sessions/${props.sessionId}/assets/${slot}`;
});
const values = computed(() => {
    const { screen, draft } = props.view;
    if (draft) return draft;
    if (screen.type === 'info_request')
        return screen.origin === 'guided'
            ? { origin: 'guided' as const, values: screen.payload.prefill }
            : { origin: 'manual' as const, values: screen.payload.prefill };
    if (screen.origin === 'guided' && screen.type === 'confirmation')
        return { origin: screen.origin, values: screen.payload.values };
    return null;
});
</script>

<template>
    <div
        class="rounded-[var(--tds-radius-panel)] border bg-background p-6"
        data-testid="desk-screen-preview"
    >
        <ScreenContent
            :screen="view.screen"
            :answered="answered"
            heading-tag="h3"
        >
            <template v-if="view.screen.type === 'external_app'">
                <p>{{ t('external.phase.' + view.screen.payload.phase) }}</p>
                <p
                    v-if="view.screen.payload.return_requested"
                    class="font-medium text-tds-warning"
                >
                    {{ t('external.returnRequested') }}
                </p>
            </template>
            <div
                v-if="document"
                class="space-y-1 text-sm text-muted-foreground"
            >
                <p>
                    {{ document.mime }}
                    <span v-if="document.pages"
                        >·
                        {{
                            t('history.pages', { count: document.pages })
                        }}</span
                    >
                </p>
                <p class="font-mono break-all">
                    {{ document.document_public_id }}
                </p>
            </div>
            <KioskFile
                v-if="document"
                :key="view.screen.screen_id"
                :asset="document"
                :title="t('desk.screens.document')"
                :url="fileUrl"
            />
            <section v-if="values" class="space-y-2">
                <h4 v-if="view.draft">
                    {{ t('desk.draft') }}
                </h4>
                <RegistrationFieldsView
                    v-if="values.origin === 'guided'"
                    :values="values.values"
                />
                <dl
                    v-else
                    class="grid grid-cols-[minmax(7rem,auto)_1fr] gap-2 text-sm"
                >
                    <dt class="text-muted-foreground">
                        {{ t('desk.visitorName') }}
                    </dt>
                    <dd class="break-words">{{ values.values.name ?? '—' }}</dd>
                    <dt class="text-muted-foreground">
                        {{ t('desk.visitorPhone') }}
                    </dt>
                    <dd class="break-words">
                        {{ values.values.phone ?? '—' }}
                    </dd>
                </dl>
            </section>
        </ScreenContent>
    </div>
    <section v-if="view.response" class="space-y-1">
        <h3>{{ t('desk.response') }}</h3>
        <p>{{ t('desk.actions.' + view.response.action) }}</p>
        <RegistrationFieldsView
            v-if="view.response.action === 'submit_registration'"
            :values="view.response.values"
        />
        <dl
            v-else-if="view.response.action === 'submit_info'"
            class="grid grid-cols-[minmax(7rem,auto)_1fr] gap-2 text-sm"
        >
            <dt class="text-muted-foreground">{{ t('desk.visitorName') }}</dt>
            <dd class="break-words">{{ view.response.values.name }}</dd>
            <dt class="text-muted-foreground">{{ t('desk.visitorPhone') }}</dt>
            <dd class="break-words">{{ view.response.values.phone }}</dd>
        </dl>
    </section>
</template>
