<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
</script>

<template>
    <Head :title="$t('dashboard')" />
    <div class="space-y-4 p-4">
        <h1>{{ $t('dashboard') }}</h1>
        <Button v-if="$page.props.auth.user.role === 'admin'" as-child>
            <Link href="/admin/audit">{{ $t('audit.title') }}</Link>
        </Button>
    </div>
</template>
