<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { dashboard, login } from '@/routes';
</script>

<template>
    <Head title="Welcome" />
    <main class="mx-auto max-w-xl px-6 py-12">
        <Link v-if="$page.props.auth.user" :href="dashboard()">Dashboard</Link>
        <Link v-else :href="login()">Log in</Link>
    </main>
</template>
