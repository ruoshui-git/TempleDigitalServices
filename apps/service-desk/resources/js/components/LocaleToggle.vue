<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Languages } from '@lucide/vue';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { csrfHeaders } from '@/lib/csrf';
import { update } from '@/routes/locale';

const { locale, t } = useI18n();
const processing = ref(false);
const failed = ref(false);

async function toggle() {
    processing.value = true;
    failed.value = false;
    try {
        // The locale cookie is set on the redirect. Reload the current page,
        // since the no-referrer policy can leave Laravel's back URL stale.
        const response = await fetch(update.url(), {
            method: 'POST',
            redirect: 'manual',
            headers: {
                ...csrfHeaders(),
                'Content-Type': 'application/json',
                'X-Inertia': 'true',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({
                locale: locale.value === 'en' ? 'zh-CN' : 'en',
            }),
        });
        if (response.type === 'opaqueredirect') {
            router.reload({
                onFinish: () => {
                    processing.value = false;
                },
            });
            return;
        }
    } catch {
        // An interrupted request leaves the existing locale selected.
    }
    failed.value = true;
    processing.value = false;
}
</script>

<template>
    <div>
        <Button
            type="button"
            variant="outline"
            :disabled="processing"
            data-testid="locale-toggle"
            @click="toggle"
        >
            <Languages aria-hidden="true" />
            <span v-if="locale === 'en'" lang="zh-CN">{{
                t('languageName', {}, { locale: 'zh-CN' })
            }}</span>
            <span v-else lang="en">{{
                t('languageName', {}, { locale: 'en' })
            }}</span>
        </Button>
        <p v-if="failed" role="alert" class="text-sm text-destructive">
            {{ t('desk.networkError') }}
        </p>
    </div>
</template>
