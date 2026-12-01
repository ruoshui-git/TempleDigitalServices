<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { refreshBatch } from './batch-ui';

defineProps<{
    busy?: boolean;
    error: string;
    fields?: Record<string, string[]>;
    refresh?: boolean;
}>();
</script>

<template>
    <p v-if="busy" role="status" class="text-sm text-muted-foreground">
        {{ $t('batches.working') }}
    </p>
    <div
        v-if="error"
        role="alert"
        class="space-y-2 rounded-lg border border-destructive p-3 text-sm text-destructive"
    >
        <p>{{ error }}</p>
        <ul
            v-if="fields && Object.keys(fields).length"
            class="list-disc space-y-1 pl-5"
        >
            <li v-for="(messages, field) in fields" :key="field">
                <a
                    v-if="
                        [
                            'title',
                            'report_heading',
                            'notes',
                            'location_public_id',
                        ].includes(field)
                    "
                    :href="`#batch-${field}`"
                    class="underline"
                >
                    {{
                        $t(
                            field === 'title'
                                ? 'batches.batchTitle'
                                : 'batches.' + field,
                        )
                    }}
                </a>
                {{ messages.join(' ') }}
            </li>
        </ul>
        <Button
            v-if="refresh"
            variant="outline"
            type="button"
            @click="refreshBatch"
            >{{ $t('batches.refresh') }}</Button
        >
    </div>
</template>
