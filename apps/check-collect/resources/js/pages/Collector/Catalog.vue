<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, Plus } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import Field from '@/components/collector/Field.vue';
import FormErrors from '@/components/collector/FormErrors.vue';
import Pagination from '@/components/collector/Pagination.vue';
import {
    fieldError,
    purposeLabel,
    sides,
    type Errors,
    type Location,
    type Page,
    type Purpose,
} from '@/components/collector/collector';

const props = defineProps<
    Page<Purpose | Location> & {
        catalog: 'purposes' | 'locations';
        sort: string;
        active: string;
    }
>();
const { locale, t } = useI18n();
const resources = computed(() => '/admin/' + props.catalog);
const purposes = computed(() => props.catalog === 'purposes');
const selection = ref<string>();
const draft = ref(blank());
const processing = ref(false);
const errors = ref<Errors>({});
const failure = ref(false);
const active = ref(props.active);
const sort = ref(props.sort);
const ids = {
    name: 'catalog-name',
    name_zh: 'catalog-name_zh',
    name_en: 'catalog-name_en',
    sort: 'catalog-sort',
    active: 'catalog-active',
    'required.front': 'catalog-front',
    'required.back': 'catalog-back',
};
watch(
    () => props.catalog,
    () => {
        selection.value = undefined;
        errors.value = {};
    },
);

function blank() {
    return {
        name: '',
        name_zh: '',
        name_en: '',
        sort: 0,
        active: true,
        required: { front: true, back: true },
    };
}

function select(record?: Purpose | Location) {
    failure.value = false;
    errors.value = {};
    selection.value = record?.public_id ?? '';
    draft.value = {
        ...blank(),
        ...record,
        required:
            record && 'required' in record
                ? { ...record.required }
                : blank().required,
    };
    void nextTick(() => document.getElementById('catalog-editor')?.focus());
}

function visit(page = 1) {
    const filter = active.value ? { active: active.value } : undefined;
    router.get(
        resources.value,
        { page, per_page: props.per_page, sort: sort.value, filter },
        { preserveScroll: true },
    );
}

function save() {
    if (selection.value === undefined || processing.value) return;
    failure.value = false;
    errors.value = {};
    const {
        name,
        name_zh,
        name_en,
        sort: order,
        active: status,
        required,
    } = draft.value;
    const data = purposes.value
        ? { name_zh, name_en, sort: order, active: status }
        : { name, active: status, required };
    const id = selection.value;
    router.visit(resources.value + (id ? '/' + id : ''), {
        method: id ? 'patch' : 'post',
        data,
        preserveState: true,
        preserveScroll: true,
        onStart: () => {
            processing.value = true;
        },
        onFinish: () => {
            processing.value = false;
        },
        onError: (fields) => {
            errors.value = Object.fromEntries(
                Object.entries(fields).map(([key, value]) => [key, [value]]),
            );
        },
        onHttpException: () => {
            failure.value = true;
            return false;
        },
        onNetworkError: () => {
            failure.value = true;
            return false;
        },
        onSuccess: (page) => {
            toast.success(
                String(page.flash.collectorSaved ?? t('collector.saved')),
            );
            selection.value = undefined;
            void nextTick(() =>
                document.getElementById('catalog-add')?.focus(),
            );
        },
    });
}
</script>

<template>
    <Head :title="t('collector.' + catalog)" />
    <div class="mx-auto max-w-5xl space-y-4">
        <Button as-child variant="outline"
            ><Link href="/dashboard"
                ><ArrowLeft aria-hidden="true" />{{
                    t('collector.title')
                }}</Link
            ></Button
        >
        <div class="flex items-center justify-between gap-2">
            <h1 class="text-[length:var(--tds-h1-size)] font-semibold">
                {{ t('collector.' + catalog) }}
            </h1>
            <Button
                id="catalog-add"
                type="button"
                :variant="selection === undefined ? 'default' : 'outline'"
                :disabled="processing"
                @click="select()"
                ><Plus aria-hidden="true" />{{ t('collector.add') }}</Button
            >
        </div>
        <nav :aria-label="t('collector.admin')" class="flex flex-wrap gap-2">
            <Button
                v-for="key in ['purposes', 'locations', 'audit', 'diagnostics']"
                :key="key"
                as-child
                :variant="key === catalog ? 'secondary' : 'outline'"
                ><Link
                    :href="'/admin/' + key"
                    :aria-current="key === catalog ? 'page' : undefined"
                    >{{ t('collector.' + key) }}</Link
                ></Button
            >
        </nav>
        <div class="grid items-start gap-4 lg:grid-cols-2">
            <div class="space-y-3">
                <form
                    class="flex flex-wrap items-end gap-2 rounded-lg border bg-card p-3"
                    @submit.prevent="visit()"
                >
                    <Field id="catalog-filter" :label="t('collector.active')">
                        <select
                            id="catalog-filter"
                            v-model="active"
                            class="h-9 rounded-md border bg-background px-2"
                        >
                            <option value="">{{ t('collector.any') }}</option>
                            <option value="true">
                                {{ t('collector.active') }}
                            </option>
                            <option value="false">
                                {{ t('collector.inactive') }}
                            </option>
                        </select>
                    </Field>
                    <Field id="catalog-order" :label="t('collector.sort')">
                        <select
                            id="catalog-order"
                            v-model="sort"
                            class="h-9 max-w-full rounded-md border bg-background px-2"
                        >
                            <template
                                v-for="key in purposes
                                    ? ['sort', 'name_zh', 'name_en']
                                    : ['name']"
                                :key="key"
                            >
                                <option :value="key">
                                    {{ t('collector.catalog_fields.' + key) }}
                                    {{ t('collector.ascending') }}
                                </option>
                                <option :value="'-' + key">
                                    {{ t('collector.catalog_fields.' + key) }}
                                    {{ t('collector.descending') }}
                                </option>
                            </template>
                        </select>
                    </Field>
                    <Button type="submit" variant="outline">{{
                        t('collector.apply')
                    }}</Button>
                </form>
                <p v-if="!items.length" class="rounded-lg border bg-card p-4">
                    {{ t('collector.catalog_empty') }}
                </p>
                <ul v-else class="divide-y rounded-lg border bg-card px-3">
                    <li
                        v-for="item in items"
                        :key="item.public_id"
                        class="flex items-center justify-between gap-2 py-3"
                    >
                        <div class="min-w-0">
                            <p class="break-words font-semibold">
                                {{
                                    'name' in item
                                        ? item.name
                                        : purposeLabel(item, locale)
                                }}
                            </p>
                            <p
                                class="break-words text-sm text-muted-foreground"
                            >
                                {{
                                    t(
                                        item.active
                                            ? 'collector.active'
                                            : 'collector.inactive',
                                    )
                                }}
                                <template v-if="'required' in item">
                                    · {{ t('collector.required_photos') }}
                                    {{
                                        sides
                                            .filter(
                                                (side) => item.required[side],
                                            )
                                            .map((side) =>
                                                t('collector.fields.' + side),
                                            )
                                            .join(' · ') || '—'
                                    }}</template
                                >
                                <template v-else> · {{ item.sort }}</template>
                            </p>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="processing"
                            :aria-label="
                                t('collector.edit_named', {
                                    name:
                                        'name' in item
                                            ? item.name
                                            : purposeLabel(item, locale),
                                })
                            "
                            @click="select(item)"
                            >{{ t('collector.edit') }}</Button
                        >
                    </li>
                </ul>
                <Pagination
                    :page="page"
                    :per-page="per_page"
                    :total="total"
                    @change="visit"
                />
            </div>
            <form
                v-if="selection !== undefined"
                class="grid gap-3 rounded-lg border bg-card p-4"
                @submit.prevent="save"
            >
                <h2
                    id="catalog-editor"
                    tabindex="-1"
                    class="text-[length:var(--tds-h2-size)] font-semibold"
                >
                    {{ t(selection ? 'collector.edit' : 'collector.add') }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{ t('collector.required_legend') }}
                </p>
                <p v-if="failure" role="alert" class="text-destructive">
                    {{ t('collector.request_error') }}（E-REQUEST）
                </p>
                <FormErrors :errors="errors" :ids="ids" />
                <Field
                    v-for="key in purposes
                        ? (['name_zh', 'name_en'] as const)
                        : (['name'] as const)"
                    :id="'catalog-' + key"
                    :key="key"
                    :label="t('collector.catalog_fields.' + key)"
                    :error="fieldError(errors, key)"
                    required
                >
                    <Input
                        :id="'catalog-' + key"
                        v-model="draft[key]"
                        required
                        maxlength="120"
                    />
                </Field>
                <Field
                    v-if="purposes"
                    id="catalog-sort"
                    :label="t('collector.catalog_fields.sort')"
                    :error="fieldError(errors, 'sort')"
                    required
                >
                    <Input
                        id="catalog-sort"
                        v-model.number="draft.sort"
                        type="number"
                        min="0"
                        max="9007199254740991"
                        required
                    />
                </Field>
                <label class="flex min-h-[var(--tds-target)] items-center gap-2"
                    ><input
                        id="catalog-active"
                        v-model="draft.active"
                        type="checkbox"
                        class="size-4 accent-primary [min-block-size:1rem]"
                    />{{ t('collector.active') }}</label
                >
                <fieldset v-if="!purposes" class="rounded-md border p-2">
                    <legend class="px-1 font-medium">
                        {{ t('collector.required_photos') }}
                    </legend>
                    <label
                        v-for="side in sides"
                        :key="side"
                        class="flex min-h-[var(--tds-target)] items-center gap-2"
                        ><input
                            :id="'catalog-' + side"
                            v-model="draft.required[side]"
                            type="checkbox"
                            class="size-4 accent-primary [min-block-size:1rem]"
                        />{{ t('collector.fields.' + side) }}</label
                    >
                </fieldset>
                <div class="flex flex-wrap gap-2">
                    <Button type="submit" :disabled="processing"
                        ><Spinner v-if="processing" aria-hidden="true" />{{
                            t('collector.save')
                        }}</Button
                    >
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="processing"
                        @click="selection = undefined"
                        >{{ t('collector.back') }}</Button
                    >
                </div>
            </form>
        </div>
    </div>
</template>
