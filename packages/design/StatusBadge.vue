<script setup lang="ts">
import {
    CircleCheck,
    CircleMinus,
    CircleX,
    Info,
    TriangleAlert,
} from '@lucide/vue';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { Badge } from '@/components/ui/badge';
import { statusMeta, statusTone } from './status';
import type { Status } from './status';

const props = defineProps<{ status: Status }>();
const { locale } = useI18n();
const meta = computed(() => statusMeta[props.status]);
const icons = {
    neutral: CircleMinus,
    success: CircleCheck,
    warning: TriangleAlert,
    error: CircleX,
    info: Info,
};
</script>

<template>
    <Badge variant="secondary" :class="statusTone[meta.tone]">
        <component :is="icons[meta.tone]" aria-hidden="true" />
        {{ meta.label[locale === 'en' ? 'en' : 'zh-CN'] }}
    </Badge>
</template>
