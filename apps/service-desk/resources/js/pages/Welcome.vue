<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { dashboard, login } from '@/routes';

const page = usePage();
</script>

<template>
    <Head :title="$t('product')" />
    <div class="space-y-6">
        <h1>{{ $t('product') }}</h1>
        <Button as-child>
            <Link :href="page.props.auth.user ? dashboard() : login()">
                {{ page.props.auth.user ? $t('dashboard') : $t('login') }}
            </Link>
        </Button>
    </div>
</template>
