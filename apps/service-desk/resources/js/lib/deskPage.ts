/** Read selected props from a frozen Inertia page without navigating there. */
export async function readDeskPage<T>(
    path: string,
    component: string,
    properties: string[],
    version: string | null,
    signal: AbortSignal,
): Promise<T> {
    const response = await fetch(path, {
        cache: 'no-store',
        credentials: 'same-origin',
        signal,
        headers: {
            'X-Requested-With': 'XMLHttpRequest',
            Accept: 'text/html, application/xhtml+xml',
            'X-Inertia': 'true',
            'X-Inertia-Version': version ?? '',
            'X-Inertia-Partial-Component': component,
            'X-Inertia-Partial-Data': properties.join(','),
        },
    });
    if (!response.ok || response.headers.get('X-Inertia') !== 'true')
        throw new Error('Unable to read page props');
    const page: { component: string; props: T } = await response.json();
    if (page.component !== component) throw new Error('Unexpected page');
    return page.props;
}

export function deskTime(timestamp: string, locale: string) {
    const iso = timestamp.replace(' ', 'T') + 'Z';
    const timeZone =
        typeof document === 'undefined'
            ? 'UTC'
            : (document.querySelector<HTMLMetaElement>(
                  'meta[name="display-timezone"]',
              )?.content ?? 'UTC');
    const options: Intl.DateTimeFormatOptions = {
        dateStyle: 'medium',
        timeStyle: 'short',
    };
    let formatter: Intl.DateTimeFormat;
    try {
        formatter = new Intl.DateTimeFormat(locale, { ...options, timeZone });
    } catch {
        formatter = new Intl.DateTimeFormat(locale, {
            ...options,
            timeZone: 'UTC',
        });
    }
    return { iso, label: formatter.format(new Date(iso)) };
}
