<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { QrcodeSvg } from 'qrcode.vue';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { DeviceSetupPage } from '../../../../../docs/project/contracts/contracts';

const props = defineProps<DeviceSetupPage>();
const { t } = useI18n();
const fingerprint = computed(() => props.ca_sha256?.match(/.{2}/g)?.join(' '));
const stepsByPlatform = { ios: 5, android: 3, linux: 3 };
</script>

<template>
    <Head :title="t('devices.title')" />
    <div class="mx-auto w-full max-w-4xl space-y-6 p-4 sm:p-6">
        <header class="space-y-2">
            <Link href="/console" class="underline underline-offset-4">{{
                t('devices.back')
            }}</Link>
            <h1>{{ t('devices.title') }}</h1>
        </header>

        <section class="space-y-4 rounded-lg border bg-card p-4 sm:p-6">
            <p class="text-tds-warning">{{ t('devices.certificateNotice') }}</p>
            <p
                v-if="!setup_url || !ca_sha256"
                class="text-tds-warning"
                role="status"
            >
                {{ t('devices.unconfigured') }}
            </p>
            <div v-if="setup_url" class="space-y-2">
                <h2>{{ t('devices.setupLink') }}</h2>
                <QrcodeSvg
                    :value="setup_url"
                    :size="192"
                    :margin="4"
                    level="L"
                    foreground="var(--tds-text)"
                    background="var(--tds-surface)"
                    :title="t('devices.qrLabel')"
                    role="img"
                    :aria-label="t('devices.qrLabel')"
                />
                <a
                    :href="setup_url"
                    class="break-all underline underline-offset-4"
                    >{{ setup_url }}</a
                >
            </div>
            <dl class="space-y-4">
                <div v-if="fingerprint">
                    <dt class="font-semibold">
                        {{ t('devices.fingerprint') }}
                    </dt>
                    <dd class="max-w-[47ch] font-mono">{{ fingerprint }}</dd>
                </div>
                <div>
                    <dt class="font-semibold">{{ t('devices.kioskLink') }}</dt>
                    <dd>
                        <a
                            :href="kiosk_url"
                            class="break-all underline underline-offset-4"
                            >{{ kiosk_url }}</a
                        >
                    </dd>
                </div>
            </dl>
        </section>

        <section
            v-for="(steps, platform) in stepsByPlatform"
            :key="platform"
            class="space-y-3 rounded-lg border bg-card p-4 sm:p-6"
        >
            <h2>{{ t(`devices.${platform}.title`) }}</h2>
            <p v-if="platform === 'android'" class="text-tds-warning">
                {{ t('devices.android.unverified') }}
            </p>
            <ol class="list-decimal space-y-2 ps-6">
                <li v-for="step in steps" :key="step">
                    {{ t(`devices.${platform}.step${step}`) }}
                </li>
            </ol>
        </section>
    </div>
</template>
