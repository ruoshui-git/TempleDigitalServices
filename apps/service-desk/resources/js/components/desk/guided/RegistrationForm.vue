<script setup lang="ts">
import { reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type {
    GuidedInfo,
    RegistrationDraft,
    RegistrationFields,
} from '@/lib/guided';

const props = defineProps<{ payload: GuidedInfo['payload']; busy: boolean }>();
const emit = defineEmits<{
    draft: [RegistrationDraft];
    submit: [RegistrationFields];
}>();
const { t } = useI18n();
const fields = [
    { key: 'name', type: 'text', length: 120, required: true },
    { key: 'phone', type: 'tel', length: 25, required: true },
    { key: 'email', type: 'email', length: 254, required: false },
    { key: 'address', type: 'text', length: 240, required: false },
    { key: 'emergency_name', type: 'text', length: 120, required: false },
    { key: 'emergency_phone', type: 'tel', length: 25, required: false },
] as const;
const prefill = props.payload.prefill;
const form = reactive({
    name: prefill.name ?? '',
    phone: prefill.phone ?? '',
    email: prefill.email ?? '',
    address: prefill.address ?? '',
    emergency_name: prefill.emergency_contact?.name ?? '',
    emergency_phone: prefill.emergency_contact?.phone ?? '',
    preferred_language: prefill.preferred_language,
    consent_registration: prefill.consent_registration === true,
    consent_contact: prefill.consent_contact === true,
});
const phonePattern = String.raw`(?=(?:[^0-9]*[0-9]){7})[0-9 +\(\).\-]{7,25}`;
const optional = (value: string) => value.trim() || null;
const contactName = () => optional(form.emergency_name);
const contactPhone = () => optional(form.emergency_phone);
function values(): RegistrationDraft {
    const name = contactName();
    const phone = contactPhone();
    return {
        name: optional(form.name),
        phone: optional(form.phone),
        email: optional(form.email),
        address: optional(form.address),
        preferred_language: form.preferred_language,
        emergency_contact: name || phone ? { name, phone } : null,
        consent_registration: form.consent_registration,
        consent_contact: form.consent_contact,
    };
}

watch(form, () => emit('draft', values()));

function required(key: (typeof fields)[number]['key']) {
    if (key === 'emergency_name') return Boolean(contactPhone());
    if (key === 'emergency_phone') return Boolean(contactName());
    return fields.some((field) => field.key === key && field.required);
}

function submit() {
    const data = values();
    const name = contactName();
    const phone = contactPhone();
    if (Boolean(name) !== Boolean(phone)) return;
    if (
        !data.name ||
        !data.phone ||
        !data.preferred_language ||
        !data.consent_registration
    )
        return;
    emit('submit', {
        ...data,
        name: data.name,
        phone: data.phone,
        preferred_language: data.preferred_language,
        emergency_contact: name && phone ? { name, phone } : null,
        consent_registration: true,
        consent_contact: form.consent_contact,
    });
}
</script>

<template>
    <form
        autocomplete="off"
        class="space-y-4 text-start"
        @submit.prevent="submit"
    >
        <p
            v-if="payload.correction_note"
            class="rounded-md border bg-muted p-3 wrap-anywhere"
        >
            {{ payload.correction_note }}
        </p>
        <p class="text-[length:var(--tds-small-size)] text-muted-foreground">
            {{ t('guided.requiredLegend') }}
        </p>
        <fieldset :disabled="busy" class="space-y-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <div
                    v-for="field in fields"
                    :key="field.key"
                    class="space-y-1.5"
                >
                    <Label
                        :for="'guided-' + field.key"
                        class="text-[length:var(--tds-body-size)] leading-[var(--tds-body-leading)]"
                    >
                        {{ t('guided.fields.' + field.key) }}
                        {{ required(field.key) ? '*' : t('guided.optional') }}
                    </Label>
                    <Input
                        :id="'guided-' + field.key"
                        v-model="form[field.key]"
                        :type="field.type"
                        :pattern="
                            field.type === 'tel' ? phonePattern : '.*\\S.*'
                        "
                        :data-validation-patternmismatch="
                            field.type === 'tel'
                                ? 'validation.phone'
                                : undefined
                        "
                        :maxlength="field.length"
                        :required="required(field.key)"
                    />
                </div>
                <div class="space-y-1.5">
                    <Label
                        for="guided-language"
                        class="text-[length:var(--tds-body-size)] leading-[var(--tds-body-leading)]"
                        >{{ t('guided.fields.preferred_language') }} *</Label
                    >
                    <Select
                        v-model="form.preferred_language"
                        required
                        :disabled="busy"
                    >
                        <SelectTrigger
                            id="guided-language"
                            class="w-full text-[length:var(--tds-body-size)]"
                        >
                            <SelectValue
                                :placeholder="t('guided.chooseLanguage')"
                            />
                        </SelectTrigger>
                        <SelectContent data-tds-audience="kiosk">
                            <SelectItem
                                value="zh-CN"
                                class="min-h-[var(--tds-target)] text-[length:var(--tds-body-size)]"
                                >{{ t('guided.languages.zh-CN') }}</SelectItem
                            >
                            <SelectItem
                                value="en"
                                class="min-h-[var(--tds-target)] text-[length:var(--tds-body-size)]"
                                >{{ t('guided.languages.en') }}</SelectItem
                            >
                        </SelectContent>
                    </Select>
                </div>
            </div>
            <div class="grid gap-3 sm:grid-cols-2">
                <div class="flex items-center gap-3">
                    <Checkbox
                        id="guided-registration-consent"
                        v-model="form.consent_registration"
                        required
                    />
                    <Label
                        for="guided-registration-consent"
                        class="text-[length:var(--tds-body-size)] leading-[var(--tds-body-leading)]"
                        >{{ t('guided.formConsent.registration') }} *</Label
                    >
                </div>
                <div class="flex items-center gap-3">
                    <Checkbox
                        id="guided-contact-consent"
                        v-model="form.consent_contact"
                    />
                    <Label
                        for="guided-contact-consent"
                        class="text-[length:var(--tds-body-size)] leading-[var(--tds-body-leading)]"
                        >{{ t('guided.formConsent.contact') }}
                        {{ t('guided.optional') }}</Label
                    >
                </div>
            </div>
            <Button>{{ t('guided.submit') }}</Button>
        </fieldset>
    </form>
</template>
