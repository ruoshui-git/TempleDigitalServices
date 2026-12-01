<script setup lang="ts">
import { useI18n } from 'vue-i18n';

defineProps<{ code: string }>();
const { t, te } = useI18n();
</script>

<template>
    <p
        v-if="code"
        role="alert"
        class="rounded-lg border border-tds-error/30 bg-tds-error-tint p-3 text-tds-error"
    >
        {{
            t(
                te(`member.errors.${code}`)
                    ? `member.errors.${code}`
                    : 'member.errors.E-UNEXPECTED',
            )
        }}
        <small class="whitespace-nowrap">({{ code }})</small>
    </p>
</template>
