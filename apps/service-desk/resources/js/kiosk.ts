import { createApp } from 'vue';
import Kiosk from '@/components/desk/Kiosk.vue';
import { createUiI18n } from '@/lib/i18n';

createApp(Kiosk)
    .use(createUiI18n(document.documentElement.lang, false))
    .mount('#kiosk');

if (window.isSecureContext && 'serviceWorker' in navigator) {
    void navigator.serviceWorker
        .register('/kiosk-sw.js', { scope: '/kiosk' })
        .catch(() => {});
}
