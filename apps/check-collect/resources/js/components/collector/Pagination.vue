<script setup lang="ts">
import { computed } from 'vue';
import { Button } from '@/components/ui/button';

const props = defineProps<{
    page: number;
    perPage: number;
    total: number;
    busy?: boolean;
}>();
const emit = defineEmits<{ change: [page: number] }>();
const last = computed(() =>
    Math.max(1, Math.ceil(props.total / props.perPage)),
);
</script>

<template>
    <nav
        v-if="last > 1 || page > 1"
        :aria-label="$t('collector.pagination')"
        class="flex flex-wrap items-center justify-between gap-2"
    >
        <p class="text-sm text-muted-foreground">
            {{ $t('collector.page', { page, last, total }) }}
        </p>
        <div class="flex gap-2">
            <Button
                type="button"
                variant="outline"
                size="sm"
                :disabled="busy || page <= 1"
                @click="emit('change', page - 1)"
                >{{ $t('collector.previous') }}</Button
            >
            <Button
                type="button"
                variant="outline"
                size="sm"
                :disabled="busy || page >= last"
                @click="emit('change', page + 1)"
                >{{ $t('collector.next') }}</Button
            >
        </div>
    </nav>
</template>
