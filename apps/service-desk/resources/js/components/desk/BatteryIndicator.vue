<script setup lang="ts">
import { Battery, BatteryCharging } from '@lucide/vue';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { Workstation } from '@/lib/desk';

const props = defineProps<{
    battery: NonNullable<Workstation['battery']>;
    kiosk?: boolean;
}>();

const { t } = useI18n();
const low = computed(
    () => props.battery.level <= 20 && !props.battery.charging,
);
const label = computed(() =>
    t(
        'desk.battery.' +
            (props.battery.charging
                ? 'charging'
                : low.value
                  ? 'lowLabel'
                  : 'label'),
        {
            level: props.battery.level,
        },
    ),
);
</script>

<template>
    <span
        role="img"
        :aria-label="label"
        data-testid="battery-indicator"
        class="inline-flex items-center gap-1 rounded-full px-2 py-1 align-middle text-[length:var(--tds-small-size)] tabular-nums"
        :class="
            low
                ? 'bg-tds-warning-tint text-tds-warning'
                : 'bg-muted text-muted-foreground'
        "
    >
        <component
            :is="battery.charging ? BatteryCharging : Battery"
            class="size-4 shrink-0"
            aria-hidden="true"
        />
        {{
            t(kiosk ? 'desk.battery.percent' : 'desk.battery.level', {
                level: battery.level,
            })
        }}
        <span v-if="low">{{ t('desk.battery.low') }}</span>
    </span>
</template>
