/**
 * CI-Inbox Service Worker
 *
 * Strategy (privacy first: mail content is never written to the cache):
 * - Static assets (/assets/*): stale-while-revalidate
 * - Page navigations: network first, offline page as fallback
 * - API, login, setup, everything else: network only (not intercepted)
 *
 * Bump CACHE_VERSION when the offline page or precached files change.
 */
const CACHE_VERSION = 'ci-inbox-v2';
const OFFLINE_URL = '/offline.html';
const PRECACHE = [
    OFFLINE_URL,
    '/assets/icons/icon-192.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_VERSION)
            .then((cache) => cache.addAll(PRECACHE))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => k !== CACHE_VERSION).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    // Static assets: serve from cache, refresh in background
    if (url.pathname.startsWith('/assets/')) {
        event.respondWith(
            caches.open(CACHE_VERSION).then(async (cache) => {
                const cached = await cache.match(request);
                const network = fetch(request)
                    .then((response) => {
                        if (response.ok) cache.put(request, response.clone());
                        return response;
                    })
                    .catch(() => cached);
                return cached || network;
            })
        );
        return;
    }

    // Page navigations: always fresh, offline page if the network is gone
    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(() => caches.match(OFFLINE_URL))
        );
    }
});

// ----------------------------------------------------------------------
// Push notifications (payload: {title, body, url, tag})
// ----------------------------------------------------------------------

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = { body: event.data ? event.data.text() : '' };
    }

    event.waitUntil(
        self.registration.showNotification(data.title || 'CI-Inbox', {
            body: data.body || '',
            icon: '/assets/icons/icon-192.png',
            badge: '/assets/icons/icon-192.png',
            tag: data.tag || undefined,     // one notification per thread
            renotify: Boolean(data.tag),
            data: { url: data.url || '/inbox.php' },
        })
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = new URL(event.notification.data?.url || '/inbox.php', self.location.origin).href;

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
            for (const client of windows) {
                if (client.url.startsWith(self.location.origin) && 'focus' in client) {
                    return client.navigate(target).then((c) => (c || client).focus());
                }
            }
            return self.clients.openWindow(target);
        })
    );
});
