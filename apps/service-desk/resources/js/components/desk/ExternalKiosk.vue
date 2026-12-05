<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import type { ExternalScreen } from '@/lib/desk';
import ScreenContent from './ScreenContent.vue';

defineProps<{
    screen: ExternalScreen;
    iframeUrl: string | null;
    busy: boolean;
}>();
defineEmits<{ launch: []; return: [] }>();
const { t, locale } = useI18n();
</script>

<template>
    <ScreenContent :screen="screen" class="kiosk-external-content">
        <iframe
            v-if="iframeUrl"
            :src="iframeUrl"
            :title="screen.payload.names[locale === 'en' ? 'en' : 'zh']"
            sandbox="allow-forms allow-scripts allow-same-origin"
            referrerpolicy="no-referrer"
            :credentialless="
                screen.payload.app_key === 'mock-form' ? '' : undefined
            "
            class="mx-auto block min-h-36 flex-1 w-full max-w-4xl rounded-lg border bg-card"
            data-testid="external-frame"
        />
        <p
            v-else-if="
                screen.payload.phase === 'return_pending' &&
                !screen.payload.return_requested
            "
            role="status"
        >
            {{ t('external.returnPending') }}
        </p>
        <div class="flex flex-wrap justify-center gap-3">
            <Button
                v-if="
                    screen.payload.phase === 'ready' &&
                    !screen.payload.return_requested
                "
                :disabled="busy"
                @click="$emit('launch')"
            >
                {{ t('external.launch') }}
            </Button>
            <Button
                v-if="!screen.payload.return_requested"
                variant="outline"
                :disabled="busy"
                @click="$emit('return')"
            >
                {{ t('external.requestReturn') }}
            </Button>
            <p v-else role="status">
                {{ t('external.visitorReturnRequested') }}
            </p>
        </div>
    </ScreenContent>
</template>
