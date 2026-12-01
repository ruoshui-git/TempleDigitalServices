<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type {
    AuditEvent,
    AuditPage,
} from '../../../../../docs/project/contracts/contracts';

const props = defineProps<AuditPage>();
const inertia = usePage();
const { locale } = useI18n();
const timezone =
    typeof document === 'undefined'
        ? 'UTC'
        : (document.querySelector<HTMLMetaElement>(
              'meta[name="display-timezone"]',
          )?.content ?? 'UTC');
const formatter = computed(() => {
    const options = { dateStyle: 'medium', timeStyle: 'medium' } as const;
    try {
        return new Intl.DateTimeFormat(locale.value, {
            ...options,
            timeZone: timezone,
        });
    } catch {
        return new Intl.DateTimeFormat(locale.value, {
            ...options,
            timeZone: 'UTC',
        });
    }
});
const columns = [
    {
        key: 'created_at',
        value: (event: AuditEvent) =>
            formatter.value.format(
                new Date(event.created_at.replace(' ', 'T') + 'Z'),
            ),
    },
    { key: 'action', value: (event: AuditEvent) => event.action },
    {
        key: 'actor',
        value: (event: AuditEvent) =>
            [event.actor_type, event.actor_public_id].filter(Boolean).join(' '),
    },
    {
        key: 'subject',
        value: (event: AuditEvent) =>
            [event.subject_type, event.subject_public_id].join(' '),
    },
    {
        key: 'changes',
        value: (event: AuditEvent) => JSON.stringify(event.changes),
    },
    { key: 'reason_code', value: (event: AuditEvent) => event.reason_code },
    { key: 'request_id', value: (event: AuditEvent) => event.request_id },
];

const filters = [
    'actor_type',
    'action',
    'subject_type',
    'subject_public_id',
    'from',
    'to',
] as const;
const query = computed(() => new URLSearchParams(inertia.url.split('?')[1]));
function pageUrl(page: number) {
    const params = new URLSearchParams(query.value);
    params.set('page', String(page));
    return `/admin/audit?${params}`;
}
</script>

<template>
    <Head :title="$t('audit.title')" />
    <section class="space-y-6 p-4">
        <h1>{{ $t('audit.title') }}</h1>
        <form action="/admin/audit" method="get" class="space-y-4">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div v-for="filter in filters" :key="filter" class="space-y-2">
                    <Label :for="filter">{{ $t('audit.' + filter) }}</Label>
                    <Input
                        :id="filter"
                        :name="`filter[${filter}]`"
                        :default-value="query.get(`filter[${filter}]`) ?? ''"
                        :placeholder="
                            filter === 'from' || filter === 'to'
                                ? 'YYYY-MM-DD HH:mm:ss'
                                : undefined
                        "
                        maxlength="80"
                    />
                    <p
                        v-if="inertia.props.errors[`filter.${filter}`]"
                        class="text-sm text-destructive"
                    >
                        {{ inertia.props.errors[`filter.${filter}`] }}
                    </p>
                </div>
            </div>
            <div class="flex gap-2">
                <Button>{{ $t('audit.filter') }}</Button>
                <Button as-child variant="outline">
                    <a href="/admin/audit">{{ $t('audit.clear') }}</a>
                </Button>
            </div>
        </form>
        <p v-if="items.length === 0">{{ $t('audit.empty') }}</p>
        <div v-else class="overflow-x-auto">
            <table class="block w-full text-left text-sm md:table" role="table">
                <caption class="sr-only">
                    {{ $t('audit.title') }}
                </caption>
                <thead
                    class="sr-only md:not-sr-only md:table-header-group"
                    role="rowgroup"
                >
                    <tr class="border-b" role="row">
                        <th
                            v-for="{ key } in columns"
                            :key="key"
                            scope="col"
                            class="p-2"
                            role="columnheader"
                        >
                            {{ $t('audit.' + key) }}
                        </th>
                    </tr>
                </thead>
                <tbody
                    class="block space-y-3 md:table-row-group md:space-y-0"
                    role="rowgroup"
                >
                    <tr
                        v-for="(event, index) in items"
                        :key="index"
                        class="grid gap-2 rounded-md border p-3 sm:grid-cols-2 md:table-row md:rounded-none md:border-x-0 md:border-t-0 md:p-0"
                        role="row"
                    >
                        <td
                            v-for="{ key, value } in columns"
                            :key="key"
                            class="break-all tabular-nums md:p-2"
                            role="cell"
                        >
                            <span
                                aria-hidden="true"
                                class="block font-medium md:hidden"
                                >{{ $t('audit.' + key) }}</span
                            >
                            {{ value(event) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <nav
            v-if="props.page > 1 || props.page * per_page < total"
            class="flex gap-2"
            :aria-label="$t('audit.pagination')"
        >
            <Button v-if="props.page > 1" as-child variant="outline">
                <Link :href="pageUrl(props.page - 1)">{{
                    $t('audit.previous')
                }}</Link>
            </Button>
            <Button
                v-if="props.page * per_page < total"
                as-child
                variant="outline"
            >
                <Link :href="pageUrl(props.page + 1)">{{
                    $t('audit.next')
                }}</Link>
            </Button>
        </nav>
    </section>
</template>
