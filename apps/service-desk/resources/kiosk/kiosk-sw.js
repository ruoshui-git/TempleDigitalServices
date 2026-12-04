const cachePrefix = 'tds-kiosk-offline-';
const cacheName = `${cachePrefix}v1`;
const offlinePage = '/kiosk-offline.html';

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(cacheName);
        await cache.add(new Request(offlinePage, { cache: 'reload', credentials: 'omit' }));
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const names = await caches.keys();
        await Promise.all(names.filter((name) => name.startsWith(cachePrefix) && name !== cacheName)
            .map((name) => caches.delete(name)));
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', (event) => {
    if (event.request.mode !== 'navigate') return;

    event.respondWith((async () => {
        let response;
        try {
            response = await fetch(event.request, { cache: 'no-store' });
        } catch {
            return (await caches.match(offlinePage, { cacheName })) ?? Response.error();
        }
        if ([502, 503, 504].includes(response.status)) {
            return (await caches.match(offlinePage, { cacheName })) ?? response;
        }
        return response;
    })());
});
