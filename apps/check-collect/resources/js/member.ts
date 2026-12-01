import { createApp } from 'vue';
import { createI18n } from 'vue-i18n';
import { designMessages } from '@tds/design/messages';
import en from '@/locales/member/en.json';
import zh from '@/locales/member/zh-CN.json';
import MemberApp from '@/pages/Member/MemberApp.vue';
import type { MemberPage } from '@/pages/Member/memberApi';

const root = document.querySelector<HTMLElement>('#member');
if (root?.dataset.page) {
    const initialLocale =
        localStorage.getItem('tds-cc-member-language') ??
        document.documentElement.lang;
    const i18n = createI18n({
        legacy: false,
        locale: initialLocale === 'en' ? 'en' : 'zh-CN',
        fallbackLocale: 'zh-CN',
        messages: {
            'zh-CN': { member: zh, design: designMessages['zh-CN'] },
            en: { member: en, design: designMessages.en },
        },
    });
    createApp(MemberApp, { page: JSON.parse(root.dataset.page) as MemberPage })
        .use(i18n)
        .mount(root);
}
