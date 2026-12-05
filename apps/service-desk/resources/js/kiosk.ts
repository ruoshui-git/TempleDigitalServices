import { createApp, watch } from 'vue';
import { installNativeValidation } from '@tds/design/nativeValidation';
import Kiosk from '@/components/desk/Kiosk.vue';
import { createUiI18n } from '@/lib/i18n';

document.addEventListener('contextmenu', (event) => event.preventDefault());

const i18n = createUiI18n(document.documentElement.lang, false);
watch(
    i18n.global.locale,
    installNativeValidation((key, values) => i18n.global.t(key, values)),
);
createApp(Kiosk).use(i18n).mount('#kiosk');

if (window.isSecureContext && 'serviceWorker' in navigator) {
    void navigator.serviceWorker
        .register('/kiosk-sw.js', { scope: '/kiosk' })
        .catch(() => {});
}
