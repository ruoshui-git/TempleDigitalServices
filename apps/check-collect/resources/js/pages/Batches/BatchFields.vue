<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import BatchSelect from './BatchSelect.vue';
import type { LocationChoice } from './batch-ui';
import type { BatchInput } from '../../../../../../docs/project/contracts/contracts';

const props = defineProps<{
    existing?: BatchInput;
    locations?: LocationChoice[];
    busy: boolean;
    fields?: Record<string, string[]>;
}>();
const emit = defineEmits<{ save: [input: BatchInput] }>();
const { t } = useI18n();
const data = reactive({
    title: props.existing?.title ?? '',
    report_heading: props.existing?.report_heading ?? '',
    notes: props.existing?.notes ?? '',
    location_public_id: props.existing?.location_public_id ?? '',
});
const attempted = ref(false);
const touched = reactive({ title: false, report_heading: false });
const choices = computed(() =>
    (props.locations ?? [])
        .filter((location) => location.active)
        .map((location) => ({
            value: location.public_id,
            label: location.name,
        })),
);
const names = ['title', 'report_heading'] as const;

function save() {
    attempted.value = true;
    if (
        names.some((field) => data[field].trim() === '') ||
        !data.location_public_id
    )
        return;
    emit('save', {
        ...data,
        title: data.title.trim(),
        report_heading: data.report_heading.trim(),
        notes: data.notes.trim() || null,
    });
}
</script>

<template>
    <form class="grid gap-4" novalidate @submit.prevent="save">
        <p class="text-sm text-muted-foreground">{{ t('batches.required') }}</p>
        <BatchSelect
            v-if="!existing"
            id="batch-location_public_id"
            v-model="data.location_public_id"
            :label="t('batches.location_public_id') + ' *'"
            :choices="choices"
            :disabled="busy"
        />
        <p
            v-if="attempted && !data.location_public_id"
            class="text-sm text-destructive"
        >
            {{ t('batches.requiredField') }}
        </p>
        <div v-for="field in names" :key="field" class="grid gap-2">
            <Label :for="`batch-${field}`"
                >{{
                    t(
                        field === 'title'
                            ? 'batches.batchTitle'
                            : 'batches.' + field,
                    )
                }}
                *</Label
            >
            <Input
                :id="`batch-${field}`"
                v-model="data[field]"
                required
                maxlength="120"
                :disabled="busy"
                :aria-invalid="
                    Boolean(
                        fields?.[field] ||
                        ((attempted || touched[field]) && !data[field].trim()),
                    )
                "
                :aria-describedby="`batch-${field}-error`"
                @blur="touched[field] = true"
            />
            <p
                :id="`batch-${field}-error`"
                class="empty:hidden text-sm text-destructive"
            >
                {{
                    fields?.[field]?.[0] ??
                    ((attempted || touched[field]) && !data[field].trim()
                        ? t('batches.requiredField')
                        : '')
                }}
            </p>
        </div>
        <div class="grid gap-2">
            <Label for="batch-notes"
                >{{ t('batches.notes') }} {{ t('batches.optional') }}</Label
            >
            <textarea
                id="batch-notes"
                v-model="data.notes"
                rows="3"
                maxlength="500"
                :disabled="busy"
                class="rounded-md border border-input bg-background p-2"
            />
        </div>
        <div>
            <Button :disabled="busy" type="submit">
                <Spinner v-if="busy" aria-hidden="true" />
                {{ t(existing ? 'batches.save' : 'batches.create') }}
            </Button>
        </div>
    </form>
</template>
