<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import type { Page } from '@/lib/desk';

const props = defineProps<{ records: Page<unknown> }>();
const { t } = useI18n();
const page = usePage();
const pages = computed(() =>
    Math.max(1, Math.ceil(props.records.total / props.records.per_page)),
);

function href(index: number) {
    const [path, search] = page.url.split('?');
    const query = new URLSearchParams(search);
    query.set('page', String(index));
    return `${path}?${query}`;
}
</script>

<template>
    <nav
        v-if="pages > 1 || records.page > 1"
        class="flex flex-wrap items-center gap-3"
        :aria-label="t('history.pagination')"
    >
        <Button v-if="records.page > 1" as-child variant="outline">
            <Link :href="href(records.page - 1)" preserve-scroll>{{
                t('history.previous')
            }}</Link>
        </Button>
        <p class="text-sm tabular-nums">
            {{ t('history.page', { page: records.page, pages }) }}
        </p>
        <Button v-if="records.page < pages" as-child variant="outline">
            <Link :href="href(records.page + 1)" preserve-scroll>{{
                t('history.next')
            }}</Link>
        </Button>
    </nav>
</template>
