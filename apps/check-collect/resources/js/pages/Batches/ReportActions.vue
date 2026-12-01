<script setup lang="ts">
import { computed } from 'vue';
import { Archive, Download, Printer } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import BatchFeedback from './BatchFeedback.vue';
import { reportUrl, useBatchAction } from './batch-ui';

const props = defineProps<{ batch: string; revision: number }>();
const url = computed(() => reportUrl(props.batch, props.revision));
const { run, busy, error, fields } = useBatchAction();

function download() {
    return run(url.value + '/archive', {
        data: {},
        filename: `batch-${props.batch}-r${props.revision}.zip`,
    });
}
</script>

<template>
    <div class="grid gap-3">
        <div class="flex flex-wrap gap-2">
            <Button as-child variant="outline"
                ><a :href="url + '/print'" target="_blank" rel="noopener"
                    ><Printer aria-hidden="true" />{{ $t('batches.print') }}</a
                ></Button
            >
            <Button as-child variant="outline"
                ><a :href="url + '/pdf'"
                    ><Download aria-hidden="true" />{{ $t('batches.pdf') }}</a
                ></Button
            >
            <Button as-child variant="outline"
                ><a :href="url + '/xlsx'"
                    ><Download aria-hidden="true" />{{ $t('batches.xlsx') }}</a
                ></Button
            >
            <Button
                variant="outline"
                type="button"
                :disabled="busy"
                @click="download"
            >
                <Spinner v-if="busy" aria-hidden="true" /><Archive
                    v-else
                    aria-hidden="true"
                />
                {{ $t('batches.zip') }}
            </Button>
        </div>
        <BatchFeedback :busy="busy" :error="error" :fields="fields" />
    </div>
</template>
