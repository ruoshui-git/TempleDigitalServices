<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import BatchSelect from './BatchSelect.vue';
import { useBatchDisplay } from './batch-ui';
import type { ReportSummary } from '../../../../../../docs/project/contracts/contracts';

const props = defineProps<{
    reports: ReportSummary[];
    busy: boolean;
    initial: boolean;
}>();
const emit = defineEmits<{ handover: [revision: number] }>();
const { t } = useI18n();
const { revisionLabel } = useBatchDisplay();
const selected = ref('');
const confirmation = ref(false);
const choices = computed(() =>
    props.reports.map((report) => ({
        value: String(report.report_revision),
        label: revisionLabel(report),
    })),
);
function submit() {
    if (
        confirmation.value === true &&
        choices.value.some((choice) => choice.value === selected.value)
    ) {
        emit('handover', Number(selected.value));
    }
}
</script>

<template>
    <section class="grid max-w-2xl gap-3" aria-labelledby="handover-heading">
        <h2 id="handover-heading">
            {{
                t(
                    initial
                        ? 'batches.initialHandover'
                        : 'batches.amendedHandover',
                )
            }}
        </h2>
        <p class="text-sm text-muted-foreground">
            {{ t('batches.paperHelp') }}
        </p>
        <form class="grid gap-4" @submit.prevent="submit">
            <BatchSelect
                id="paper-revision"
                v-model="selected"
                :label="t('batches.paperRevision')"
                :choices="choices"
                :disabled="busy"
            />
            <div class="flex min-h-8 items-center gap-3">
                <Checkbox
                    id="paper-confirmation"
                    aria-labelledby="paper-confirmation-label"
                    v-model="confirmation"
                    :disabled="busy"
                />
                <Label
                    id="paper-confirmation-label"
                    for="paper-confirmation"
                    class="cursor-pointer leading-normal"
                    >{{ t('batches.confirmation') }}</Label
                >
            </div>
            <div>
                <Button
                    type="submit"
                    :disabled="busy || !selected || confirmation !== true"
                >
                    <Spinner v-if="busy" aria-hidden="true" />{{
                        t('batches.confirmHandover')
                    }}
                </Button>
            </div>
        </form>
    </section>
</template>
