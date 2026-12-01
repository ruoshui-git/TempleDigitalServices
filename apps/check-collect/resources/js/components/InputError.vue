<script setup lang="ts">
defineProps<{
    message?: string;
}>();
</script>

<template>
    <div v-show="message">
        <p class="text-[length:var(--tds-small-size)] text-destructive">
            {{ message }}
        </p>
    </div>
</template>
