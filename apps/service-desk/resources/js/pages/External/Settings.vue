<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ExternalAppForm from '@/components/desk/ExternalAppForm.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { ExternalApp, ExternalAppSetting } from '@/lib/desk';

const props = defineProps<{
    apps: ExternalApp[] | ExternalAppSetting[];
    usesDemoMockLink: boolean;
}>();
const { t, locale } = useI18n();
const page = usePage();
const admin = computed(() => page.props.auth.user?.role === 'admin');
const selection = ref<string | null>(null);
const selected = computed(() => {
    const apps: ExternalApp[] = props.apps;
    return apps.find(
        (item): item is ExternalAppSetting =>
            item.key === selection.value && 'url' in item && 'origin' in item,
    );
});
</script>

<template>
    <Head :title="t('external.settings')" />
    <section class="mx-auto max-w-5xl space-y-6 p-4 sm:p-6">
        <Link href="/console" class="text-sm underline underline-offset-4">{{
            t('desk.console')
        }}</Link>
        <h1>{{ t('external.settings') }}</h1>
        <div class="grid items-start gap-6 lg:grid-cols-2">
            <div class="space-y-4">
                <ul
                    v-if="apps.length"
                    class="divide-y rounded-lg border bg-card"
                >
                    <li
                        v-for="app in apps"
                        :key="app.key"
                        class="space-y-2 p-4"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <h2>
                                {{ app.names[locale === 'en' ? 'en' : 'zh'] }}
                            </h2>
                            <Badge
                                :variant="
                                    (
                                        'availability' in app
                                            ? app.availability === 'ready'
                                            : app.status === 'active'
                                    )
                                        ? 'secondary'
                                        : 'outline'
                                "
                            >
                                {{
                                    'availability' in app
                                        ? t(
                                              'external.availability.' +
                                                  app.availability,
                                          )
                                        : t('external.status.' + app.status)
                                }}
                            </Badge>
                        </div>
                        <p
                            v-if="'availability' in app"
                            class="text-sm text-muted-foreground"
                        >
                            {{
                                t(
                                    'external.availabilityHelp.' +
                                        app.availability,
                                )
                            }}
                        </p>
                        <p
                            v-if="app.view_only"
                            class="text-sm text-muted-foreground"
                        >
                            {{ t('external.viewOnly') }}
                        </p>
                        <p v-if="app.note" class="text-sm break-words">
                            {{ app.note }}
                        </p>
                        <Button
                            v-if="admin"
                            variant="outline"
                            @click="selection = app.key"
                        >
                            {{
                                t('external.edit', {
                                    name: app.names[
                                        locale === 'en' ? 'en' : 'zh'
                                    ],
                                })
                            }}
                        </Button>
                    </li>
                </ul>
                <p v-else class="rounded-lg border bg-card p-4">
                    {{ t('external.none') }}
                </p>
                <Button
                    v-if="admin"
                    variant="outline"
                    @click="selection = null"
                >
                    {{ t('external.add') }}
                </Button>
            </div>
            <ExternalAppForm
                v-if="admin"
                :key="selected?.key ?? 'new-app'"
                :app="selected"
                :configured-mock="
                    usesDemoMockLink && selected?.key === 'mock-form'
                "
            />
        </div>
    </section>
</template>
