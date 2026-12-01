<script setup lang="ts">
import { ConfigProvider } from 'reka-ui';
import { useI18n } from 'vue-i18n';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { Choice } from './batch-ui';

defineProps<{
    id: string;
    label: string;
    choices: Choice[];
    placeholder?: string;
    disabled?: boolean;
}>();
const value = defineModel<string>({ required: true });
const { locale } = useI18n();
const nonce =
    typeof document === 'undefined'
        ? undefined
        : document.querySelector<HTMLMetaElement>('meta[name="csp-nonce"]')
              ?.nonce;
</script>

<template>
    <div class="grid min-w-0 gap-2">
        <Label :id="`${id}-label`" :for="id">{{ label }}</Label>
        <ConfigProvider :nonce="nonce" :locale="locale">
            <Select v-model="value" :disabled="disabled">
                <SelectTrigger
                    :id="id"
                    :aria-labelledby="`${id}-label`"
                    class="w-full"
                >
                    <SelectValue
                        :placeholder="placeholder ?? $t('batches.choose')"
                    />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="choice in choices"
                        :key="choice.value"
                        :value="choice.value"
                    >
                        {{ choice.label }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </ConfigProvider>
    </div>
</template>
