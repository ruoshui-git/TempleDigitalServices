<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import HistoryPagination from '@/components/desk/HistoryPagination.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { deskTime } from '@/lib/deskPage';
import type { SessionHistoryPage } from '@/lib/desk';

const props = defineProps<SessionHistoryPage>();
const workstationNames = computed(
    () =>
        new Map(props.workstations.map((item) => [item.public_id, item.name])),
);
const { t, locale } = useI18n();
const query = new URLSearchParams(usePage().url.split('?')[1]);
const workstation = ref(query.get('filter[workstation_id]') ?? '');
const status = ref(query.get('filter[status]') ?? '');
const from = ref(query.get('filter[started_from]')?.slice(0, 10) ?? '');
const to = ref(query.get('filter[started_to]')?.slice(0, 10) ?? '');
const sort = ref(query.get('sort') ?? '-started_at');
const admin = usePage().props.auth.user?.role === 'admin';
const selectClass =
    'min-h-9 w-full rounded-md border border-input bg-background px-3 text-sm';

function filter() {
    const params = new URLSearchParams({
        sort: sort.value,
        per_page: String(props.per_page),
    });
    if (workstation.value)
        params.set('filter[workstation_id]', workstation.value);
    if (status.value) params.set('filter[status]', status.value);
    if (from.value)
        params.set('filter[started_from]', `${from.value} 00:00:00`);
    if (to.value) params.set('filter[started_to]', `${to.value} 23:59:59`);
    router.get(`/console/sessions?${params}`);
}
</script>

<template>
    <Head :title="t('history.title')" />
    <section class="mx-auto max-w-6xl space-y-6 p-4 sm:p-6">
        <Link href="/console" class="text-sm underline underline-offset-4">{{
            t('desk.console')
        }}</Link>
        <h1>{{ t('history.title') }}</h1>
        <form
            class="flex flex-wrap items-end gap-4 rounded-lg border bg-card p-4"
            @submit.prevent="filter"
        >
            <div class="space-y-1">
                <Label for="history-workstation">{{
                    t('desk.workstation')
                }}</Label>
                <select
                    id="history-workstation"
                    v-model="workstation"
                    :class="selectClass"
                >
                    <option value="">{{ t('history.all') }}</option>
                    <option
                        v-for="item in workstations"
                        :key="item.public_id"
                        :value="item.public_id"
                    >
                        {{ item.name }}
                    </option>
                </select>
            </div>
            <div class="space-y-1">
                <Label for="history-status">{{
                    t('history.sessionStatus')
                }}</Label>
                <select
                    id="history-status"
                    v-model="status"
                    :class="selectClass"
                >
                    <option value="">{{ t('history.all') }}</option>
                    <option value="active">
                        {{ t('history.status.active') }}
                    </option>
                    <option value="ended">
                        {{ t('history.status.ended') }}
                    </option>
                </select>
            </div>
            <div class="space-y-1">
                <Label for="history-from">{{ t('history.from') }}</Label>
                <Input id="history-from" v-model="from" type="date" />
            </div>
            <div class="space-y-1">
                <Label for="history-to">{{ t('history.to') }}</Label>
                <Input
                    id="history-to"
                    v-model="to"
                    type="date"
                    :min="from || undefined"
                />
            </div>
            <div class="space-y-1">
                <Label for="history-sort">{{ t('history.sort') }}</Label>
                <select id="history-sort" v-model="sort" :class="selectClass">
                    <option
                        v-for="key in [
                            '-started_at',
                            'started_at',
                            '-ended_at',
                            'ended_at',
                            'status',
                            '-status',
                        ]"
                        :key="key"
                        :value="key"
                    >
                        {{ t('history.sorts.' + key) }}
                    </option>
                </select>
            </div>
            <Button>{{ t('history.apply') }}</Button>
            <Button as-child variant="outline"
                ><Link href="/console/sessions">{{
                    t('history.clear')
                }}</Link></Button
            >
        </form>
        <div
            v-if="items.length"
            class="overflow-x-auto rounded-lg border bg-card"
        >
            <table class="w-full text-start text-sm">
                <caption class="sr-only">
                    {{ t('history.title') }}
                </caption>
                <thead class="bg-muted">
                    <tr>
                        <th scope="col" class="p-3 text-start">
                            {{ t('history.sessionId') }}
                        </th>
                        <th scope="col" class="p-3 text-start">
                            {{ t('desk.workstation') }}
                        </th>
                        <th v-if="admin" scope="col" class="p-3 text-start">
                            {{ t('history.employeeId') }}
                        </th>
                        <th scope="col" class="p-3 text-start">
                            {{ t('history.sessionStatus') }}
                        </th>
                        <th scope="col" class="p-3 text-start">
                            {{ t('history.started') }}
                        </th>
                        <th scope="col" class="p-3 text-start">
                            {{ t('history.ended') }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="item in items" :key="item.public_id">
                        <th scope="row" class="p-3 text-start font-medium">
                            <Link
                                :href="`/console/sessions/${item.public_id}`"
                                class="font-mono underline underline-offset-4"
                                >{{ item.public_id }}</Link
                            >
                        </th>
                        <td class="p-3">
                            {{
                                workstationNames.get(item.workstation_public_id)
                            }}
                        </td>
                        <td v-if="admin" class="p-3 font-mono">
                            {{ item.employee_public_id }}
                        </td>
                        <td class="p-3">
                            <Badge variant="outline">{{
                                t('history.status.' + item.status)
                            }}</Badge>
                        </td>
                        <td class="p-3">
                            <time
                                :datetime="
                                    deskTime(item.started_at, locale).iso
                                "
                                >{{
                                    deskTime(item.started_at, locale).label
                                }}</time
                            >
                        </td>
                        <td class="p-3">
                            <time
                                v-if="item.ended_at"
                                :datetime="deskTime(item.ended_at, locale).iso"
                                >{{
                                    deskTime(item.ended_at, locale).label
                                }}</time
                            >
                            <span v-else>—</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-else class="rounded-lg border bg-card p-4">
            {{ t('history.noSessions') }}
        </p>
        <HistoryPagination :records="props" />
    </section>
</template>
