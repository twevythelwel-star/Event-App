/**
 * EventBite Offline Service Worker
 *
 * Scope: '/' — registered by resources/js/offline-scanner.js.
 *
 * Policy:
 *  - Navigations: network-first with a cache fallback so the app shell can still
 *    load when connectivity drops mid-session.
 *  - Static assets (same-origin GET, non-API): stale-while-revalidate runtime cache.
 *  - API calls (/api/*), auth endpoints, and ALL non-GET requests: always network.
 *    Scan data and manifests are NEVER cached here — they live encrypted in
 *    IndexedDB (see resources/js/offline-storage.js) under device-bound keys.
 */

const CACHE_NAME = 'eventbite-offline-v4';
const RUNTIME_CACHE = 'eventbite-runtime-v3';
const PRECACHE_URLS = ['/', '/offline.html', '/favicon.ico'];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => cache.addAll(PRECACHE_URLS).catch(() => {}))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(
                keys.filter((k) => k !== CACHE_NAME && k !== RUNTIME_CACHE)
                    .map((k) => caches.delete(k))
            ))
            .then(() => self.clients.claim())
    );
});

function isApiRequest(url) {
    return url.pathname.startsWith('/api/') || url.pathname.startsWith('/worker/');
}

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET') return; // never intercept writes (sync POSTs etc.)

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;
    if (isApiRequest(url)) return; // API traffic is always live; offline data lives in IndexedDB

    // Navigations: network-first, fall back to cached shell when offline.
    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request)
                .then((res) => {
                    const copy = res.clone();
                    caches.open(RUNTIME_CACHE).then((c) => c.put(request, copy));
                    return res;
                })
                .catch(() => caches.match(request)
                    .then((hit) => hit || caches.match('/offline.html').then((off) => off || caches.match('/'))))
        );
        return;
    }

    // Static assets: stale-while-revalidate.
    event.respondWith(
        caches.match(request).then((cached) => {
            const network = fetch(request).then((res) => {
                if (res.ok) {
                    const copy = res.clone();
                    caches.open(RUNTIME_CACHE).then((c) => c.put(request, copy));
                }
                return res;
            }).catch(() => cached);
            return cached || network;
        })
    );
});

// Lock-screen Web Push (Food ready, gate admission, ticket changes). The payload is end-to-end encrypted by the
// server for this browser (RFC 8291); the push service only relays it.
self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = { title: 'EventBite', body: event.data ? event.data.text() : '' };
    }
    const title = data.title || 'EventBite';
    event.waitUntil(self.registration.showNotification(title, {
        body: data.body || '',
        tag: data.tag || undefined,
        renotify: Boolean(data.tag),
        icon: '/favicon.ico',
        badge: '/favicon.ico',
        data: { url: data.url || '/' },
    }));
});

// Tapping the alert opens (or focuses) the order it is about; only same-origin URLs are followed.
self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    let target = new URL('/', self.location.origin);
    try {
        const candidate = new URL((event.notification.data && event.notification.data.url) || '/', self.location.origin);
        if (candidate.origin === self.location.origin) target = candidate;
    } catch (e) { /* keep the home page */ }

    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
        const open = windows.find((w) => w.url === target.href);
        if (open) return open.focus();
        return self.clients.openWindow(target.href);
    }));
});
