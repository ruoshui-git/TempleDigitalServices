<script setup lang="ts">
import type { Errors } from './collector';

defineProps<{ errors: Errors; ids: Record<string, string> }>();
</script>

<template>
    <div
        v-if="Object.keys(errors).length"
        role="alert"
        class="rounded-lg border border-destructive p-3 text-sm text-destructive"
    >
        <p class="font-medium">{{ $t('collector.fix_fields') }}</p>
        <ul class="list-inside list-disc">
            <li v-for="(messages, name) in errors" :key="name">
                <a
                    v-if="ids[name] || ids[name.split('.').at(-1)!]"
                    :href="'#' + (ids[name] || ids[name.split('.').at(-1)!])"
                    class="underline"
                    >{{ messages[0] }}</a
                >
                <span v-else>{{ messages[0] }}</span>
            </li>
        </ul>
    </div>
</template>
