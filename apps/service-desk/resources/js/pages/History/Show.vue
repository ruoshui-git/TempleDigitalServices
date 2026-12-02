<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import DeskMirror from '@/components/desk/DeskMirror.vue';
import HistoryPagination from '@/components/desk/HistoryPagination.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { deskTime } from '@/lib/deskPage';
import type { SessionEvent, SessionPage, ViewScreen } from '@/lib/desk';

const props = defineProps<SessionPage>();
const { t, locale } = useI18n();
const query = new URLSearchParams(usePage().url.split('?')[1]);
const type = ref(query.get('filter[type]') ?? '');
const sort = ref(query.get('sort') ?? '-seq');
const selectClass =
    'min-h-9 w-full rounded-md border border-input bg-background px-3 text-sm';
const eventTypes = [
    'session.started',
    'session.ended',
    'session.takeover',
    'workstation.reset',
    'screen.presented',
    'registration.transition',
    'kiosk.response',
    'external.launched',
    'external.return_requested',
    'external.completed',
] as const satisfies readonly SessionEvent['type'][];
const mirror = computed<Extract<ViewScreen, { mode: 'mirror' }>>(() => ({
    mode: 'mirror',
    screen: props.state.kiosk.screen,
    draft: props.state.draft.draft,
    response:
        props.state.response?.screen_id === props.state.kiosk.screen.screen_id
            ? props.state.response.value
            : null,
}));

function filter() {
    const params = new URLSearchParams({
        sort: sort.value,
        per_page: String(props.timeline.per_page),
    });
    if (type.value) params.set('filter[type]', type.value);
    router.get(
        `/console/sessions/${props.state.session.public_id}?${params}`,
        {},
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head :title="t('history.details')" />
    <section class="mx-auto max-w-6xl space-y-6 p-4 sm:p-6">
        <Link
            href="/console/sessions"
            class="text-sm underline underline-offset-4"
            >{{ t('history.title') }}</Link
        >
        <div class="space-y-2">
            <h1>{{ t('history.details') }}</h1>
            <p class="flex flex-wrap items-center gap-3">
                <span class="font-mono break-all">{{
                    state.session.public_id
                }}</span>
                <Badge variant="outline">{{
                    t('history.status.' + state.session.status)
                }}</Badge>
            </p>
            <p v-if="state.session.end_reason" class="text-sm break-words">
                {{ t('history.endReason') }} ·
                {{
                    t(
                        'history.endReasons.' + state.session.end_reason,
                        state.session.end_reason,
                    )
                }}
            </p>
        </div>

        <div class="grid items-start gap-6 lg:grid-cols-2">
            <section class="space-y-4 rounded-lg border bg-card p-4">
                <h2>{{ t('history.timeline') }}</h2>
                <form
                    class="flex flex-wrap items-end gap-3"
                    @submit.prevent="filter"
                >
                    <div class="space-y-1">
                        <Label for="timeline-type">{{
                            t('history.eventType')
                        }}</Label>
                        <select
                            id="timeline-type"
                            v-model="type"
                            :class="selectClass"
                        >
                            <option value="">{{ t('history.all') }}</option>
                            <option
                                v-for="event in eventTypes"
                                :key="event"
                                :value="event"
                            >
                                {{ t('history.events.' + event) }}
                            </option>
                        </select>
                    </div>
                    <div class="space-y-1">
                        <Label for="timeline-sort">{{
                            t('history.sort')
                        }}</Label>
                        <select
                            id="timeline-sort"
                            v-model="sort"
                            :class="selectClass"
                        >
                            <option value="-seq">
                                {{ t('history.sorts.-started_at') }}
                            </option>
                            <option value="seq">
                                {{ t('history.sorts.started_at') }}
                            </option>
                        </select>
                    </div>
                    <Button>{{ t('history.apply') }}</Button>
                </form>
                <ol v-if="timeline.items.length" class="divide-y">
                    <li
                        v-for="event in timeline.items"
                        :key="event.seq"
                        class="space-y-1 py-3"
                    >
                        <h3>{{ t('history.events.' + event.type) }}</h3>
                        <p class="text-sm text-muted-foreground">
                            <time
                                :datetime="
                                    deskTime(event.created_at, locale).iso
                                "
                                >{{
                                    deskTime(event.created_at, locale).label
                                }}</time
                            >
                            · {{ t('history.actor.' + event.actor.type) }}
                        </p>
                        <p
                            v-if="'app_key' in event.data"
                            class="font-mono text-sm"
                        >
                            {{ event.data.app_key }}
                        </p>
                        <p v-else-if="'action' in event.data" class="text-sm">
                            {{ t('desk.actions.' + event.data.action) }}
                        </p>
                        <p v-else-if="'type' in event.data" class="text-sm">
                            {{ t('desk.screens.' + event.data.type) }}
                        </p>
                        <p v-else-if="'state' in event.data" class="text-sm">
                            {{ t('history.registration.' + event.data.state) }}
                            <span v-if="event.data.paused"
                                >· {{ t('history.paused') }}</span
                            >
                        </p>
                        <p
                            v-if="'reason' in event.data && event.data.reason"
                            class="text-sm whitespace-pre-wrap wrap-anywhere"
                        >
                            {{ t('history.reason') }} · {{ event.data.reason }}
                        </p>
                    </li>
                </ol>
                <p v-else>{{ t('history.noEvents') }}</p>
                <HistoryPagination :records="timeline" />
            </section>
            <div class="space-y-6">
                <section class="space-y-4 rounded-lg border bg-card p-4">
                    <h2>{{ t('history.lastScreen') }}</h2>
                    <DeskMirror
                        :view="mirror"
                        :session-id="state.session.public_id"
                        :answered="state.kiosk.answered"
                    />
                </section>
                <section class="space-y-4 rounded-lg border bg-card p-4">
                    <h2>{{ t('history.documents') }}</h2>
                    <p v-if="!documents.length">
                        {{ t('history.noDocuments') }}
                    </p>
                    <ul v-else class="divide-y">
                        <li
                            v-for="document in documents"
                            :key="document.document_public_id"
                            class="space-y-2 py-3 text-sm"
                        >
                            <h3>
                                {{
                                    t('history.documentVersion', {
                                        version: document.version,
                                    })
                                }}
                            </h3>
                            <p class="font-mono break-all">
                                {{ document.document_public_id }}
                            </p>
                            <p>
                                {{
                                    t(
                                        'history.documentStatus.' +
                                            document.status,
                                    )
                                }}
                                ·
                                {{
                                    t('history.pages', {
                                        count: document.pages,
                                    })
                                }}
                            </p>
                            <time
                                :datetime="
                                    deskTime(document.prepared_at, locale).iso
                                "
                                >{{
                                    deskTime(document.prepared_at, locale).label
                                }}</time
                            >
                            <ul class="flex flex-wrap gap-3">
                                <li v-for="slot in document.slots" :key="slot">
                                    <a
                                        :href="`/console/documents/${document.document_public_id}/files/${slot}`"
                                        class="underline underline-offset-4"
                                    >
                                        {{ t('history.slots.' + slot) }}
                                    </a>
                                </li>
                            </ul>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </section>
</template>
