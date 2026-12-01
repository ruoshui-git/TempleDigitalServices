<script setup lang="ts">
defineProps<{
    id: string;
    label: string;
    error?: string;
    optional?: boolean;
    required?: boolean;
}>();
</script>

<template>
    <div class="grid min-w-0 gap-1.5">
        <label :for="id" class="font-medium">
            {{ label }} <span v-if="required" aria-hidden="true">*</span>
            <span
                v-if="optional"
                class="text-xs font-normal text-muted-foreground"
                >{{ $t('collector.optional') }}</span
            >
        </label>
        <slot
            :invalid="Boolean(error)"
            :description="error ? id + '-error' : undefined"
        />
        <p v-if="error" :id="id + '-error'" class="text-sm text-destructive">
            {{ error }}
        </p>
    </div>
</template>
