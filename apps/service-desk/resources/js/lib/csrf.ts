import { http } from '@inertiajs/vue3';

const tokenMeta = () =>
    document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');

/** Use on same-origin session-authenticated fetch and Precognition mutations. */
export function csrfHeaders(): Record<string, string> {
    const token = tokenMeta()?.content;
    return token ? { 'X-CSRF-TOKEN': token } : {};
}

export function initializeCsrf(): void {
    // Inertia and Precognition default to a shared XSRF cookie name.
    // Set an unused lookup name for both clients.
    http.setClient({ xsrfCookieName: '__Host-tds-unused-xsrf' });

    http.onRequest((request) => {
        if (
            !['get', 'head', 'options'].includes(
                request.method.toLowerCase(),
            ) &&
            new URL(request.url, window.location.href).origin ===
                window.location.origin
        ) {
            request.headers = { ...request.headers, ...csrfHeaders() };
        }

        return request;
    });

    http.onResponse((response) => {
        const token = response.headers['x-csrf-token'];
        const meta = tokenMeta();
        if (token && meta) {
            meta.content = token;
        }

        return response;
    });
}
