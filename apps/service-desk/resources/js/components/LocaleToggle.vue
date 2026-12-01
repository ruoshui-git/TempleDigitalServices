<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { Languages } from '@lucide/vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { update } from '@/routes/locale';

const { locale, t } = useI18n();
</script>

<template>
    <Form
        v-bind="update.form()"
        v-slot="{ processing }"
        :options="{ preserveScroll: true }"
    >
        <input
            type="hidden"
            name="locale"
            :value="locale === 'en' ? 'zh-CN' : 'en'"
        />
        <Button
            type="submit"
            variant="outline"
            :disabled="processing"
            data-testid="locale-toggle"
        >
            <Languages aria-hidden="true" />
            <span v-if="locale === 'en'" lang="zh-CN">{{
                t('languageName', {}, { locale: 'zh-CN' })
            }}</span>
            <span v-else lang="en">{{
                t('languageName', {}, { locale: 'en' })
            }}</span>
        </Button>
    </Form>
</template>
