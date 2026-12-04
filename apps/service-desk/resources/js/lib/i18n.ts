import { router } from '@inertiajs/vue3';
import { createI18n } from 'vue-i18n';
import { designMessages } from '@tds/design/messages';
import en from '@/locales/en.json';
import zh from '@/locales/zh-CN.json';
import guidedEn from '@/locales/guided/en.json';
import guidedZh from '@/locales/guided/zh-CN.json';
import externalEn from '@/locales/external/en.json';
import externalZh from '@/locales/external/zh-CN.json';
import historyEn from '@/locales/history/en.json';
import historyZh from '@/locales/history/zh-CN.json';
import devicesEn from '@/locales/devices/en.json';
import devicesZh from '@/locales/devices/zh-CN.json';

export function createUiI18n(initialLocale: unknown, ssr: boolean) {
    const i18n = createI18n({
        legacy: false,
        locale: initialLocale === 'en' ? 'en' : 'zh-CN',
        fallbackLocale: 'zh-CN',
        messages: {
            'zh-CN': {
                ...zh,
                design: designMessages['zh-CN'],
                guided: guidedZh,
                external: externalZh,
                history: historyZh,
                devices: devicesZh,
            },
            en: {
                ...en,
                design: designMessages.en,
                guided: guidedEn,
                external: externalEn,
                history: historyEn,
                devices: devicesEn,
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
