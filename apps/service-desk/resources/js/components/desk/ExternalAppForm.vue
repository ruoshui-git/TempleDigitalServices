<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type {
    ExternalAppCreate,
    ExternalAppEdit,
    ExternalAppSetting,
} from '@/lib/desk';

const props = defineProps<{ app?: ExternalAppSetting }>();
const { t, locale } = useI18n();
const page = usePage();
const form = useForm({
    key: props.app?.key ?? '',
    names: { zh: props.app?.names.zh ?? '', en: props.app?.names.en ?? '' },
    mode: props.app?.mode ?? 'iframe',
    status: props.app?.status ?? 'blocked',
    note: props.app?.note ?? '',
    url: props.app?.url ?? '',
    origin: props.app?.origin ?? '',
});
const live = computed(() => props.app?.view_only ?? false);
const mockDefault = computed(
    () => props.app?.key === 'mock-form' && props.app.url === null,
);
const selectClass =
    'min-h-9 w-full rounded-md border border-input bg-background px-3 text-sm';
const title = computed(() =>
    props.app
        ? t('external.edit', {
              name: props.app.names[locale.value === 'en' ? 'en' : 'zh'],
          })
        : t('external.add'),
);

function save() {
    const base = {
        names: form.names,
        mode: form.mode,
        status: form.status,
        note: form.note.trim() || null,
    };
    if (props.app) {
        const data: ExternalAppEdit = base;
        if (!live.value) {
            if (form.url !== (props.app.url ?? '')) data.url = form.url;
            if (form.origin !== (props.app.origin ?? ''))
                data.origin = form.origin;
        }
        form.transform(() => data).patch(
            `/console/external-apps/${props.app.key}`,
            { preserveScroll: true },
        );
    } else {
        const data: ExternalAppCreate = {
            ...base,
            key: form.key,
            url: form.url,
            origin: form.origin,
        };
        form.transform(() => data).post('/console/external-apps', {
            preserveScroll: true,
            onSuccess: (page) => {
                if (
                    (page.props.apps as ExternalAppSetting[]).some(
                        (app) => app.key === data.key,
                    )
                )
                    form.reset();
            },
        });
    }
}
</script>

<template>
    <form
        class="space-y-4 rounded-lg border bg-card p-4 sm:p-6"
        @submit.prevent="save"
    >
        <h2>{{ title }}</h2>
        <InputError :message="page.props.errors.body" />
        <div v-if="!app" class="space-y-1">
            <Label for="external-key">{{ t('external.key') }}</Label>
            <Input
                id="external-key"
                v-model="form.key"
                maxlength="40"
                pattern="[a-z][a-z0-9\-]{0,39}"
                required
            />
            <InputError :message="form.errors.key" />
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <div class="space-y-1">
                <Label for="external-zh">{{ t('external.nameZh') }}</Label>
                <Input
                    id="external-zh"
                    v-model="form.names.zh"
                    maxlength="120"
                    required
                />
                <InputError :message="form.errors['names.zh']" />
            </div>
            <div class="space-y-1">
                <Label for="external-en">{{ t('external.nameEn') }}</Label>
                <Input
                    id="external-en"
                    v-model="form.names.en"
                    maxlength="120"
                    required
                />
                <InputError :message="form.errors['names.en']" />
            </div>
            <div class="space-y-1">
                <Label for="external-mode">{{
                    t('external.displayMode')
                }}</Label>
                <select
                    id="external-mode"
                    v-model="form.mode"
                    :class="selectClass"
                    :disabled="live"
                >
                    <option value="iframe">
                        {{ t('external.mode.iframe') }}
                    </option>
                    <option v-if="!live" value="top_level">
                        {{ t('external.mode.top_level') }}
                    </option>
                </select>
                <InputError :message="form.errors.mode" />
            </div>
            <div class="space-y-1">
                <Label for="external-status">{{
                    t('external.availability')
                }}</Label>
                <select
                    id="external-status"
                    v-model="form.status"
                    :class="selectClass"
                >
                    <option value="blocked">
                        {{ t('external.status.blocked') }}
                    </option>
                    <option value="active">
                        {{ t('external.status.active') }}
                    </option>
                </select>
                <InputError :message="form.errors.status" />
            </div>
        </div>
        <p v-if="live" class="text-sm text-muted-foreground">
            {{ t('external.liveConfiguration') }}
        </p>
        <template v-else>
            <p v-if="mockDefault" class="text-sm text-muted-foreground">
                {{ t('external.mockConfiguration') }}
            </p>
            <div class="space-y-1">
                <Label for="external-url">{{ t('external.url') }}</Label>
                <Input
                    id="external-url"
                    v-model="form.url"
                    type="url"
                    maxlength="2048"
                    :required="!mockDefault"
                    autocomplete="off"
                />
                <InputError :message="form.errors.url" />
            </div>
            <div class="space-y-1">
                <Label for="external-origin">{{ t('external.origin') }}</Label>
                <Input
                    id="external-origin"
                    v-model="form.origin"
                    type="url"
                    maxlength="2048"
                    :required="!mockDefault"
                    autocomplete="off"
                />
                <InputError :message="form.errors.origin" />
            </div>
        </template>
        <div class="space-y-1">
            <Label for="external-note">{{ t('external.note') }}</Label>
            <Input id="external-note" v-model="form.note" maxlength="500" />
            <InputError :message="form.errors.note" />
        </div>
        <Button :disabled="form.processing">{{ t('external.save') }}</Button>
    </form>
</template>
