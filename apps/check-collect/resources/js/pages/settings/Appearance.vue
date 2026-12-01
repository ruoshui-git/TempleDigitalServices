<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import LocaleToggle from '@/components/LocaleToggle.vue';
</script>

<template>
    <Head :title="$t('language')" />
    <section class="space-y-4">
        <h2>{{ $t('language') }}</h2>
        <LocaleToggle />
    </section>
</template>
