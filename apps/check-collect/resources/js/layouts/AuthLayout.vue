<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';

defineProps<{ title?: string; description?: string }>();
</script>

<template>
    <AppLayout>
        <div
            class="mx-auto max-w-md space-y-6 rounded-lg border bg-card p-6 sm:p-8"
        >
            <header v-if="title" class="space-y-2">
                <h1>{{ $t(title) }}</h1>
                <p v-if="description" class="text-muted-foreground">
                    {{ $t(description) }}
                </p>
            </header>
            <slot />
        </div>
    </AppLayout>
</template>
