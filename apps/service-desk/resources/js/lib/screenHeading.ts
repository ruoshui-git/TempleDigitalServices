import type { Screen } from '@/lib/desk';

export function screenHeading(
    screen: Screen,
    translate: (key: string) => string,
    locale: string,
) {
    if (screen.origin === 'guided') {
        switch (screen.type) {
            case 'info_request':
                return translate(
                    screen.payload.prefill.name
                        ? 'guided.correction'
                        : 'guided.registration',
                );
            case 'confirmation':
                return translate('guided.confirmation');
            case 'document':
                return translate('guided.reviewAgreement');
            case 'signature':
                return translate('guided.signAgreement');
            case 'waiting':
                return translate('guided.waitForStaff');
            case 'completion':
                return translate(
                    screen.payload.message_key === 'sd.registration.signed'
                        ? 'guided.signed'
                        : 'guided.completed',
                );
        }
    }

    const language = locale === 'en' ? 'en' : 'zh';
    if ('heading' in screen.payload) return screen.payload.heading[language];
    if ('title' in screen.payload) return screen.payload.title[language];
    if (screen.type === 'external_app') return screen.payload.names[language];
    return translate('desk.screens.' + screen.type);
}
