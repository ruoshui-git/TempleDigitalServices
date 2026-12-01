import { router } from '@inertiajs/vue3';
import { createI18n } from 'vue-i18n';
import { designMessages } from '@tds/design/messages';
import en from '@/locales/en.json';
import zh from '@/locales/zh-CN.json';
import collectorEn from '@/locales/collector/en.json';
import collectorZh from '@/locales/collector/zh-CN.json';
import batchesEn from '@/locales/batches/en.json';
import batchesZh from '@/locales/batches/zh-CN.json';
import secretaryEn from '@/locales/secretary/en.json';
import secretaryZh from '@/locales/secretary/zh-CN.json';
import memberEn from '@/locales/member/en.json';
import memberZh from '@/locales/member/zh-CN.json';

export function createUiI18n(initialLocale: unknown, ssr: boolean) {
    const i18n = createI18n({
        legacy: false,
        locale: initialLocale === 'en' ? 'en' : 'zh-CN',
        fallbackLocale: 'zh-CN',
        messages: {
            'zh-CN': {
                ...zh,
                design: designMessages['zh-CN'],
                collector: collectorZh,
                batches: batchesZh,
                secretary: secretaryZh,
                member: memberZh,
            },
            en: {
                ...en,
                design: designMessages.en,
                collector: collectorEn,
                batches: batchesEn,
                secretary: secretaryEn,
                member: memberEn,
            },
        },
    });

    if (!ssr) {
        // Same-URL Inertia form responses replace history without a navigate event.
        router.on('success', ({ detail: { page } }) => {
            const locale = page.props.locale === 'en' ? 'en' : 'zh-CN';
            i18n.global.locale.value = locale;
            document.documentElement.lang = locale;
        });
    }

    return i18n;
}
