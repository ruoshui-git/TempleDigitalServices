<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowRight, ClipboardList, Layers, Plus } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { checksUrl, batchesUrl } from '@/components/collector/collector';

defineProps<{ admin: boolean }>();
</script>

<template>
    <Head :title="$t('collector.title')" />
    <section class="mx-auto max-w-4xl space-y-6">
        <div>
            <h1 class="text-[length:var(--tds-h1-size)] font-semibold">
                {{ $t('collector.title') }}
            </h1>
            <p class="mt-1 text-muted-foreground">
                {{ $t('collector.home_summary') }}
            </p>
        </div>
        <div class="divide-y rounded-lg border bg-card px-4 sm:px-6">
            <Link
                v-for="item in [
                    { href: checksUrl, icon: ClipboardList, key: 'workspace' },
                    { href: checksUrl + '/new', icon: Plus, key: 'quick' },
                    { href: batchesUrl, icon: Layers, key: 'batches' },
                ]"
                :key="item.key"
                :href="item.href"
                class="grid grid-cols-[auto_1fr_auto] items-center gap-3 rounded-md py-4 sm:gap-4"
            >
                <component
                    :is="item.icon"
                    aria-hidden="true"
                    class="size-5 text-primary"
                />
                <div>
                    <h2 class="font-semibold">
                        {{ $t('collector.' + item.key) }}
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        {{ $t('collector.' + item.key + '_summary') }}
                    </p>
                </div>
                <ArrowRight aria-hidden="true" class="size-4 text-primary" />
            </Link>
        </div>
        <div v-if="admin" class="space-y-2">
            <h2 class="text-[length:var(--tds-h2-size)] font-semibold">
                {{ $t('collector.admin') }}
            </h2>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-for="path in [
                        'purposes',
                        'locations',
                        'audit',
                        'diagnostics',
                    ]"
                    :key="path"
                    as-child
                    variant="outline"
                    ><Link :href="'/admin/' + path">{{
                        $t('collector.' + path)
                    }}</Link></Button
                >
                <Button as-child variant="outline">
                    <Link href="/secretary/batches">{{
                        $t('secretary.title')
                    }}</Link>
                </Button>
            </div>
        </div>
    </section>
</template>
