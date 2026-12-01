<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{ expiresAt: number; collectorLink: boolean }>();
const { t, locale } = useI18n();
const warningMs = 15 * 60 * 1000;
const now = ref(Date.now());
const remaining = computed(() => props.expiresAt - now.value);
const deadline = computed(() =>
    new Intl.DateTimeFormat(locale.value, {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(props.expiresAt),
);
let timer: ReturnType<typeof setTimeout> | undefined;

function refresh() {
    clearTimeout(timer);
    now.value = Date.now();
    if (remaining.value <= 0) return;
    const delay =
        remaining.value > warningMs
            ? remaining.value - warningMs
            : remaining.value;
    timer = setTimeout(refresh, delay);
}

onMounted(() => {
    refresh();
    document.addEventListener('visibilitychange', refresh);
    window.addEventListener('pageshow', refresh);
});

onBeforeUnmount(() => {
    clearTimeout(timer);
    document.removeEventListener('visibilitychange', refresh);
    window.removeEventListener('pageshow', refresh);
});
</script>

<template>
    <div role="status" :class="remaining > warningMs ? 'sr-only' : ''">
        <p
            v-if="remaining <= warningMs"
            class="rounded-lg border border-tds-warning/30 bg-tds-warning-tint p-3 text-tds-warning"
        >
            {{
                remaining <= 0
                    ? t('member.draftExpired')
                    : t('member.draftExpiring', { deadline })
            }}
            {{
                t(
                    collectorLink
                        ? 'member.draftExpiryCollector'
                        : 'member.draftExpiryQr',
                )
            }}
        </p>
    </div>
</template>
