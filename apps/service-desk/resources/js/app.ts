import { watch } from 'vue';
import { installNativeValidation } from '@tds/design/nativeValidation';
import { createInertiaApp } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { initializeFlashToast } from '@/lib/flashToast';
import { initializeCsrf } from '@/lib/csrf';
import { createUiI18n } from '@/lib/i18n';

const cspNonce =
    typeof document === 'undefined'
        ? undefined
        : document.querySelector<HTMLMetaElement>('meta[name="csp-nonce"]')
              ?.nonce;
if (typeof document !== 'undefined') {
    initializeCsrf();
}

void createInertiaApp({
    defaults: { nonce: cspNonce },
    layout: (name) => {
        switch (true) {
            case name.startsWith('auth/'):
                return AuthLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    withApp: (app, { page, ssr }) => {
        const i18n = createUiI18n(page.props.locale, ssr);
        app.use(i18n);
        if (!ssr) {
            watch(
                i18n.global.locale,
                installNativeValidation((key, values) =>
                    i18n.global.t(key, values),
                ),
            );
        }
        app.directive('focus', {
            mounted: (el: HTMLElement, shouldFocus) => {
                if (shouldFocus.value !== false) {
                    el.focus();
                }
            },
        });
    },
    progress: {
        color: 'var(--tds-primary)',
    },
});

// This will listen for flash toast data from the server...
initializeFlashToast();
